<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Capture\{AuthorityCaptureService, AuthoritySupplementalPlanAdapter};
use NHK\Core\Contracts\Capture\CaptureRepository;
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Governance\CommandCanonicalizer;
use NHK\Core\Shared\Uuid\UuidCodec;
use PHPUnit\Framework\TestCase;

final class AuthoritySupplementalPlanAdapterTest extends TestCase
{
    public function test_plan_freezes_canonical_owner_plan_and_apply_uses_governed_capture_service(): void
    {
        $captureId = UuidCodec::newV7();
        $capture = new CaptureRecord($captureId, 'key', hash('sha256', 'request'), 'SEMANTICS_RECONCILED', 'PARTIAL', context: [
            'purpose' => 'MIXED', 'authority_result' => ['approved_candidate_ids' => ['prior']],
        ], revision: 8);
        $repository = new AuthoritySupplementalAdapterRepository($capture);
        $governanceCalls = [];
        $authority = new AuthorityCaptureService(
            $repository,
            static fn (array $input, CaptureRecord $record): array => [
                'relation_candidates' => [[
                    'candidate_id' => 'graph-1', 'entity_type' => 'relation', 'action' => 'CREATE',
                    'canonical_uuid' => 'edge-1', 'expected_revision' => 1,
                ]],
                'relation_reuse' => [], 'reuse' => [], 'create_candidates' => [], 'update_candidates' => [],
                'blockers' => [], 'ambiguities' => [],
            ],
            applyPlan: static function (CaptureRecord $record, array $plan, array $approved) use (&$governanceCalls): array {
                $governanceCalls[] = [$record->captureId, $approved];
                return ['status' => 'APPLIED', 'apply_results' => [[
                    'canonical_id' => 'edge-1', 'canonical_readback' => ['canonical_id' => 'edge-1', 'revision' => 1],
                ]]];
            },
        );
        $adapter = new AuthoritySupplementalPlanAdapter($authority);
        $operation = ['owner_adapter' => 'authority', 'operation_family' => 'authority:graph', 'input' => [
            'idempotency_key' => 'supplement-a',
            'authority_intent' => ['expected_capture_revision' => 8],
            'relationship_operations' => [[
                'relationship_kind' => 'graph', 'operation' => 'ADD', 'predicate' => 'specimen_of',
                'evidence_refs' => ['evidence-1'], 'provenance' => 'capture-observation',
            ]],
        ]];

        $planned = $adapter->plan($capture, $operation);
        self::assertCount(1, $planned['candidates']);
        $candidate = $planned['candidates'][0];
        self::assertSame([$candidate['candidate_id']], $planned['obligations']['authority_graph.canonical_owner_readback']['candidate_ids']);
        self::assertSame(['graph-1'], $candidate['readback']['candidate_ids']);
        self::assertSame('authority:graph', $candidate['operation_family']);
        self::assertSame(hash('sha256', CommandCanonicalizer::canonicalize($candidate['owner_payload']['owner_plan'])), $candidate['payload_fingerprint']);

        $receipt = $adapter->apply($capture, $candidate, [
            'capture_id' => $captureId, 'capture_revision' => 9,
            'plan_fingerprint' => hash('sha256', 'aggregate'), 'owner_confirmed' => true,
            'server_approval_verified' => true,
            'approval' => ['signature' => 'signed'],
            'approved_candidate_ids' => ['graph-1'],
        ]);
        self::assertSame('VERIFIED', $receipt['status']);
        self::assertSame('edge-1', $receipt['canonical_readback']['owners'][0]['owner_id']);
        self::assertSame([[$captureId, ['graph-1']]], $governanceCalls);
        self::assertSame('VERIFIED', $adapter->readBack($capture, $candidate, $receipt)['status']);
    }

    public function test_apply_fails_closed_without_aggregate_owner_confirmation(): void
    {
        $capture = new CaptureRecord(UuidCodec::newV7(), 'key', hash('sha256', 'request'), 'SEMANTICS_RECONCILED', 'PARTIAL', context: ['purpose' => 'MIXED', 'authority_result' => ['approved_candidate_ids' => ['prior']]], revision: 8);
        $authority = new AuthorityCaptureService(new AuthoritySupplementalAdapterRepository($capture), static fn (): array => []);
        $adapter = new AuthoritySupplementalPlanAdapter($authority);
        $candidate = ['candidate_id' => 'id', 'owner_adapter' => 'authority', 'operation_family' => 'authority:graph', 'owner_payload' => []];
        $this->expectExceptionMessage('SUPPLEMENTAL_OWNER_CONFIRMATION_REQUIRED');
        $adapter->apply($capture, $candidate, []);
    }
}

final class AuthoritySupplementalAdapterRepository implements CaptureRepository
{
    public function __construct(private CaptureRecord $record) {}
    public function findByIdempotencyKey(string $key): ?CaptureRecord { return null; }
    public function findById(string $captureId): ?CaptureRecord { return $this->record->captureId === $captureId ? $this->record : null; }
    public function create(CaptureRecord $record): CaptureRecord { $this->record = $record; return $record; }
    public function save(CaptureRecord $record): CaptureRecord { $this->record = $record; return $record; }
}
