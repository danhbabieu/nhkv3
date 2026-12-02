<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Capture\{SupplementalPlanAdapter, SupplementalPlanAdapterRegistry, SupplementalPlanManifest, UniversalSupplementalPlanService};
use NHK\Core\Contracts\Capture\CaptureRepository;
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Application\Governance\StagingAcceptanceScopeVerifier;
use NHK\Core\Shared\Uuid\UuidCodec;
use PHPUnit\Framework\TestCase;

final class UniversalSupplementalPlanServiceTest extends TestCase
{
    public function test_plan_persists_one_manifest_with_revision_binding_and_history(): void
    {
        $repo = new UniversalSupplementalCaptureRepository($this->capture());
        $service = $this->service($repo);
        $first = $service->plan($repo->record->captureId, 4, 'first-plan', [$this->operation()]);
        self::assertSame('READY_FOR_OWNER_APPROVAL', $first['status']);
        self::assertSame(5, $first['persisted_capture_revision']);
        self::assertSame(5, $repo->record->context['universal_supplemental_plan']['current']['manifest']['capture_revision']);

        $second = $service->plan($repo->record->captureId, 5, 'second-plan', [$this->operation('candidate-b')]);
        self::assertSame(6, $second['persisted_capture_revision']);
        self::assertCount(1, $repo->record->context['universal_supplemental_plan']['history']);
        self::assertSame($first['fingerprint'], $repo->record->context['universal_supplemental_plan']['history'][0]['fingerprint']);
    }

    public function test_exact_idempotent_replay_does_not_advance_capture_revision(): void
    {
        $repo = new UniversalSupplementalCaptureRepository($this->capture());
        $service = $this->service($repo);
        $first = $service->plan($repo->record->captureId, 4, 'same-plan', [$this->operation()]);
        $replay = $service->plan($repo->record->captureId, 1, 'same-plan', [$this->operation()]);
        self::assertTrue($replay['replay']);
        self::assertSame($first['fingerprint'], $replay['fingerprint']);
        self::assertSame(5, $repo->record->revision);
    }

    public function test_same_idempotency_key_with_changed_input_is_rejected(): void
    {
        $repo = new UniversalSupplementalCaptureRepository($this->capture());
        $service = $this->service($repo);
        $service->plan($repo->record->captureId, 4, 'same-plan', [$this->operation()]);
        $this->expectExceptionMessage('SUPPLEMENTAL_IDEMPOTENCY_CONFLICT');
        $service->plan($repo->record->captureId, 5, 'same-plan', [$this->operation('changed-candidate')]);
    }

    public function test_stale_capture_revision_and_unregistered_adapter_fail_closed(): void
    {
        $repo = new UniversalSupplementalCaptureRepository($this->capture());
        $service = $this->service($repo);
        try {
            $service->plan($repo->record->captureId, 3, 'stale-plan', [$this->operation()]);
            self::fail('Stale revision must fail.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('SUPPLEMENTAL_CAPTURE_REVISION_STALE', $exception->getMessage());
        }
        $this->expectExceptionMessage('SUPPLEMENTAL_OWNER_ADAPTER_UNREGISTERED');
        $service->plan($repo->record->captureId, 4, 'unknown-plan', [['owner_adapter' => 'unknown', 'operation_family' => 'unknown']]);
    }

    public function test_owner_confirmation_is_bound_to_exact_fingerprint_candidate_set_and_revision(): void
    {
        $repo = new UniversalSupplementalCaptureRepository($this->capture());
        $service = $this->service($repo);
        $plan = $service->plan($repo->record->captureId, 4, 'approval-plan', [$this->operation()]);

        $confirmation = $service->confirm(
            $repo->record->captureId, 5, $plan['fingerprint'], ['candidate-a'], true, 'owner-7'
        );

        self::assertSame('CONFIRMED', $confirmation['status']);
        self::assertSame(6, $confirmation['persisted_capture_revision']);
        $entry = $repo->record->context['universal_supplemental_plan']['current'];
        self::assertSame('universal_supplemental_plan', $entry['approval']['operation_family']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $entry['approval']['signature']);
        self::assertTrue($this->approvalVerifier()->verifyUniversalSupplementalPlanApproval(
            $entry['approval'], $repo->record, $entry['manifest'], $plan['fingerprint'], 'owner-7'
        ));
        self::assertSame(['candidate-a'], $repo->record->context['universal_supplemental_plan']['current']['owner_confirmation']['candidate_ids']);
    }

    public function test_controlled_apply_uses_owner_confirmation_then_records_canonical_receipt(): void
    {
        $repo = new UniversalSupplementalCaptureRepository($this->capture());
        $adapter = new UniversalSupplementalTestAdapter();
        $service = $this->service($repo, $adapter);
        $plan = $service->plan($repo->record->captureId, 4, 'apply-plan', [$this->operation()]);
        $confirmation = $service->confirm($repo->record->captureId, 5, $plan['fingerprint'], ['candidate-a'], true, 'owner-7');

        $result = $service->apply($repo->record->captureId, 6, $plan['fingerprint']);

        self::assertSame('APPLIED', $result['status']);
        self::assertSame(8, $result['persisted_capture_revision']);
        self::assertSame(1, $adapter->applyCalls);
        self::assertSame(['candidate_id' => 'candidate-a'], $adapter->lastAppliedCandidate['owner_payload']);
        self::assertSame(hash('sha256', 'candidate-a'), $adapter->lastAppliedCandidate['payload_fingerprint']);
        self::assertSame('VERIFIED', $repo->record->context['universal_supplemental_plan']['current']['candidate_receipts']['candidate-a']['status']);
        $readback = $service->readBack($repo->record->captureId, $plan['fingerprint']);
        self::assertSame('VERIFIED', $readback['status']);
        self::assertSame('VERIFIED', $readback['candidate_readbacks']['candidate-a']['status']);
        $replay = $service->apply($repo->record->captureId, 8, $plan['fingerprint']);
        self::assertTrue($replay['replay']);
        self::assertSame(8, $repo->record->revision);
        self::assertSame(1, $adapter->applyCalls);
    }

    public function test_apply_replay_passes_unwrapped_owner_receipt_to_adapter_readback(): void
    {
        $repo = new UniversalSupplementalCaptureRepository($this->capture());
        $adapter = new ReceiptShapeSupplementalTestAdapter();
        $registry = new SupplementalPlanAdapterRegistry([$adapter]);
        $service = new UniversalSupplementalPlanService(
            $repo, $registry, new SupplementalPlanManifest($registry->operationFamilies()),
            $this->approvalVerifier(),
            static fn (CaptureRecord $capture, array $manifest, array $receipts): array => [
                'status' => 'VERIFIED', 'obligations' => ['canonical' => ['status' => 'VERIFIED']],
            ],
        );
        $plan = $service->plan($repo->record->captureId, 4, 'receipt-shape-plan', [$this->operation()]);
        $service->confirm($repo->record->captureId, 5, $plan['fingerprint'], ['candidate-a'], true, 'owner-7');

        $first = $service->apply($repo->record->captureId, 6, $plan['fingerprint']);
        $replay = $service->apply($repo->record->captureId, $first['persisted_capture_revision'], $plan['fingerprint']);

        self::assertSame('APPLIED', $first['status']);
        self::assertSame('APPLIED', $replay['status']);
        self::assertTrue($replay['replay']);
        self::assertSame(1, $adapter->applyCalls);
        self::assertGreaterThanOrEqual(1, $adapter->ownerReceiptReadbackCalls);
    }

    public function test_changed_manifest_is_rejected_before_owner_confirmation(): void
    {
        $repo = new UniversalSupplementalCaptureRepository($this->capture());
        $service = $this->service($repo);
        $plan = $service->plan($repo->record->captureId, 4, 'approval-plan', [$this->operation()]);
        $this->expectExceptionMessage('SUPPLEMENTAL_APPROVAL_FINGERPRINT_MISMATCH');
        $service->confirm($repo->record->captureId, 5, str_repeat('a', 64), ['candidate-a'], true, 'owner-7');
    }

    public function test_controlled_apply_cannot_start_without_capture_owner_confirmation(): void
    {
        $repo = new UniversalSupplementalCaptureRepository($this->capture());
        $service = $this->service($repo);
        $plan = $service->plan($repo->record->captureId, 4, 'apply-plan', [$this->operation()]);
        $this->expectExceptionMessage('SUPPLEMENTAL_OWNER_CONFIRMATION_REQUIRED');
        $service->apply($repo->record->captureId, 5, $plan['fingerprint']);
    }

    public function test_canonical_readback_is_bound_to_current_manifest_fingerprint(): void
    {
        $repo = new UniversalSupplementalCaptureRepository($this->capture());
        $service = $this->service($repo);
        $plan = $service->plan($repo->record->captureId, 4, 'readback-plan', [$this->operation()]);
        $this->expectExceptionMessage('SUPPLEMENTAL_READBACK_FINGERPRINT_MISMATCH');
        $service->readBack($repo->record->captureId, str_repeat('a', 64));
    }

    public function test_candidate_readback_alone_does_not_complete_required_outcome_obligations(): void
    {
        $repo = new UniversalSupplementalCaptureRepository($this->capture());
        $adapter = new UniversalSupplementalTestAdapter();
        $registry = new SupplementalPlanAdapterRegistry([$adapter]);
        $service = new UniversalSupplementalPlanService($repo, $registry, new SupplementalPlanManifest($registry->operationFamilies()), $this->approvalVerifier());
        $plan = $service->plan($repo->record->captureId, 4, 'apply-plan', [$this->operation()]);
        $service->confirm($repo->record->captureId, 5, $plan['fingerprint'], ['candidate-a'], true, 'owner-7');

        $result = $service->apply($repo->record->captureId, 6, $plan['fingerprint']);

        self::assertSame('PARTIAL', $result['status']);
        self::assertSame('SUPPLEMENTAL_OUTCOME_VERIFIER_UNAVAILABLE', $result['completion']['reason']);
        self::assertNotSame('APPLIED', $repo->record->context['universal_supplemental_plan']['current']['status']);
        self::assertSame('PARTIAL', $service->readBack($repo->record->captureId, $plan['fingerprint'])['status']);
    }

    public function test_missing_required_obligation_receipt_keeps_apply_partial(): void
    {
        $repo = new UniversalSupplementalCaptureRepository($this->capture());
        $adapter = new UniversalSupplementalTestAdapter();
        $registry = new SupplementalPlanAdapterRegistry([$adapter]);
        $verifier = static fn (): array => ['status' => 'VERIFIED', 'obligations' => []];
        $service = new UniversalSupplementalPlanService($repo, $registry, new SupplementalPlanManifest($registry->operationFamilies()), $this->approvalVerifier(), $verifier);
        $plan = $service->plan($repo->record->captureId, 4, 'apply-plan', [$this->operation()]);
        $service->confirm($repo->record->captureId, 5, $plan['fingerprint'], ['candidate-a'], true, 'owner-7');

        $result = $service->apply($repo->record->captureId, 6, $plan['fingerprint']);

        self::assertSame('PARTIAL', $result['status']);
        self::assertSame('SUPPLEMENTAL_REQUIRED_OBLIGATION_UNVERIFIED', $result['completion']['reason']);
        self::assertSame('canonical', $result['completion']['obligation']);
    }

    public function test_signature_rejects_revision_or_manifest_tampering(): void
    {
        $repo = new UniversalSupplementalCaptureRepository($this->capture());
        $service = $this->service($repo);
        $plan = $service->plan($repo->record->captureId, 4, 'approval-plan', [$this->operation()]);
        $service->confirm($repo->record->captureId, 5, $plan['fingerprint'], ['candidate-a'], true, 'owner-7');
        $entry = $repo->record->context['universal_supplemental_plan']['current'];
        $tampered = $entry['manifest'];
        $tampered['obligations']['tampered'] = true;
        self::assertFalse($this->approvalVerifier()->verifyUniversalSupplementalPlanApproval(
            $entry['approval'], $repo->record, $tampered, $plan['fingerprint'], 'owner-7'
        ));
        $stale = new CaptureRecord(
            $repo->record->captureId, $repo->record->idempotencyKey, $repo->record->requestFingerprint,
            $repo->record->stage, $repo->record->status, $repo->record->articleId, $repo->record->articleStateToken,
            $repo->record->assets, $repo->record->context, $repo->record->diagnostics, $repo->record->phaseReceipts,
            $repo->record->revision + 1, $repo->record->createdAt, $repo->record->updatedAt,
        );
        self::assertFalse($this->approvalVerifier()->verifyUniversalSupplementalPlanApproval(
            $entry['approval'], $stale, $entry['manifest'], $plan['fingerprint'], 'owner-7'
        ));
    }

    private function service(UniversalSupplementalCaptureRepository $repo, ?UniversalSupplementalTestAdapter $adapter = null): UniversalSupplementalPlanService
    {
        $adapter ??= new UniversalSupplementalTestAdapter();
        $registry = new SupplementalPlanAdapterRegistry([$adapter]);
        $verifier = static function (CaptureRecord $capture, array $manifest, array $receipts): array {
            return ['status' => 'VERIFIED', 'obligations' => array_fill_keys(array_keys((array) ($manifest['obligations'] ?? [])), ['status' => 'VERIFIED'])];
        };
        return new UniversalSupplementalPlanService($repo, $registry, new SupplementalPlanManifest($registry->operationFamilies()), $this->approvalVerifier(), $verifier);
    }

    private function approvalVerifier(): StagingAcceptanceScopeVerifier
    {
        return new StagingAcceptanceScopeVerifier(
            static fn (): string => 'staging', 'test-signing-secret', static fn (): bool => true,
            900, static fn (string $capability): bool => true,
        );
    }

    private function capture(): CaptureRecord
    {
        $id = UuidCodec::newV7();
        $requestFingerprint = hash('sha256', 'capture-request');
        $outcomeFingerprint = hash('sha256', 'outcome-plan');
        return new CaptureRecord($id, 'capture-idempotency', $requestFingerprint, 'SEMANTICS_RECONCILED', 'PARTIAL', context: [
            'purpose' => 'MIXED',
            'outcome_obligations' => ['capture_id' => $id, 'request_fingerprint' => $requestFingerprint, 'fingerprint' => $outcomeFingerprint],
        ], revision: 4);
    }

    private function operation(string $candidateId = 'candidate-a'): array
    {
        return ['owner_adapter' => 'authority', 'operation_family' => 'authority:plan', 'candidate_id' => $candidateId];
    }
}

final class UniversalSupplementalTestAdapter implements SupplementalPlanAdapter
{
    public int $applyCalls = 0;
    public array $lastAppliedCandidate = [];
    public function key(): string { return 'authority'; }
    public function operationFamilies(): array { return ['authority:plan']; }
    public function plan(CaptureRecord $capture, array $operation): array
    {
        $candidateId = (string) ($operation['candidate_id'] ?? 'candidate-a');
        return [
            'candidates' => [[
                'candidate_id' => $candidateId, 'owner_adapter' => 'authority', 'operation_family' => 'authority:plan',
                'action' => 'CREATE', 'candidate_key' => 'entity:' . $candidateId, 'expected_revision' => null,
                'payload_fingerprint' => hash('sha256', $candidateId), 'dependencies' => [],
                'owner_payload' => ['candidate_id' => $candidateId],
                'provenance' => ['kind' => 'EXPLICIT_CAPTURE_INPUT'], 'idempotency_key' => 'owner:' . $candidateId,
                'endpoint_bindings' => [['type' => 'specimen', 'id' => $capture->captureId, 'revision' => 1]],
                'readback' => ['canonical_owner' => true],
            ]],
            'obligations' => ['canonical' => ['state' => 'REQUIRED']],
        ];
    }
    public function apply(CaptureRecord $capture, array $candidate, array $authorization): array
    {
        $this->applyCalls++;
        $this->lastAppliedCandidate = $candidate;
        return ['status' => 'VERIFIED', 'canonical_readback' => ['owner' => $candidate['owner_adapter'], 'id' => $candidate['candidate_id']]];
    }
    public function readBack(CaptureRecord $capture, array $candidate, array $receipt): array
    {
        return ['status' => 'VERIFIED', 'canonical_readback' => $receipt['canonical_readback'] ?? []];
    }
}

final class ReceiptShapeSupplementalTestAdapter implements SupplementalPlanAdapter
{
    public int $applyCalls = 0;
    public int $ownerReceiptReadbackCalls = 0;
    public function key(): string { return 'authority'; }
    public function operationFamilies(): array { return ['authority:plan']; }
    public function plan(CaptureRecord $capture, array $operation): array
    {
        return ['candidates' => [[
            'candidate_id' => 'candidate-a', 'owner_adapter' => 'authority', 'operation_family' => 'authority:plan',
            'candidate_key' => 'candidate-a', 'payload_fingerprint' => hash('sha256', 'candidate-a'), 'dependencies' => [],
            'owner_payload' => [], 'provenance' => ['kind' => 'TEST_RECEIPT_SHAPE'], 'readback' => ['canonical_owner' => true],
            'idempotency_key' => 'owner:candidate-a', 'endpoint_bindings' => [],
        ]], 'obligations' => ['canonical' => ['state' => 'REQUIRED', 'candidate_ids' => ['candidate-a']]]];
    }
    public function apply(CaptureRecord $capture, array $candidate, array $authorization): array
    {
        $this->applyCalls++;
        return ['status' => 'VERIFIED', 'owner_marker' => 'canonical-owner', 'canonical_readback' => ['id' => 'canonical-id']];
    }
    public function readBack(CaptureRecord $capture, array $candidate, array $receipt): array
    {
        if (($receipt['owner_marker'] ?? '') !== 'canonical-owner') return ['status' => 'BLOCKED', 'reason' => 'OWNER_RECEIPT_WRAPPER_NOT_UNWRAPPED'];
        $this->ownerReceiptReadbackCalls++;
        return ['status' => 'VERIFIED', 'canonical_readback' => $receipt['canonical_readback']];
    }
}

final class UniversalSupplementalCaptureRepository implements CaptureRepository
{
    public function __construct(public CaptureRecord $record) {}
    public function findByIdempotencyKey(string $key): ?CaptureRecord { return null; }
    public function findById(string $captureId): ?CaptureRecord { return $captureId === $this->record->captureId ? $this->record : null; }
    public function create(CaptureRecord $record): CaptureRecord { $this->record = $record; return $record; }
    public function save(CaptureRecord $record): CaptureRecord
    {
        if ($record->captureId !== $this->record->captureId || $record->revision !== $this->record->revision + 1) throw new \RuntimeException('CAPTURE_CAS_CONFLICT');
        $this->record = $record;
        return $record;
    }
}
