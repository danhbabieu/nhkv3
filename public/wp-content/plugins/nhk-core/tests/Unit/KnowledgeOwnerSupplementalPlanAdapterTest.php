<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Capture\KnowledgeOwnerSupplementalPlanAdapter;
use NHK\Core\Application\Governance\{GovernedProposalLifecycle, StagingAcceptanceScopeVerifier};
use NHK\Core\Contracts\Knowledge\{EvidenceRepository, KnowledgeRepository, SourceRepository};
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Knowledge\{KnowledgeClaim, Source};
use NHK\Core\Shared\Uuid\UuidCodec;
use PHPUnit\Framework\TestCase;

final class KnowledgeOwnerSupplementalPlanAdapterTest extends TestCase
{
    public function test_evidence_candidate_binds_existing_claim_and_source_revisions(): void
    {
        $capture = $this->capture();
        $claim = new KnowledgeClaim(UuidCodec::newV7(), 'claim.example', 'Claim text', 'fact', [], true, 3);
        $source = new Source(UuidCodec::newV7(), 'source.example', 'Source title', 'website', 'https://example.test/source', ['visibility' => 'PUBLIC'], true, 5);
        $claims = $this->createMock(KnowledgeRepository::class);
        $claims->method('findByCanonicalId')->with($claim->canonicalId)->willReturn($claim);
        $sources = $this->createMock(SourceRepository::class);
        $sources->method('findByCanonicalId')->with($source->canonicalId)->willReturn($source);
        $adapter = new KnowledgeOwnerSupplementalPlanAdapter(
            $this->createMock(GovernedProposalLifecycle::class),
            new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'unit-test-signer', static fn (): bool => true),
            $claims, $sources, $this->createMock(EvidenceRepository::class), static fn (): bool => true, static fn (): string => 'owner',
        );

        $planned = $adapter->plan($capture, ['owner_adapter' => 'knowledge', 'operation_family' => 'knowledge:evidence_ingest', 'input' => [
            'claim_id' => $claim->canonicalId, 'source_id' => $source->canonicalId,
            'excerpt' => 'Grounded excerpt', 'relation' => 'supports', 'idempotency_key' => 'capture-evidence-1',
        ]]);

        self::assertCount(1, $planned['candidates']);
        self::assertSame([
            ['type' => 'knowledge', 'id' => $claim->canonicalId, 'revision' => 3],
            ['type' => 'source', 'id' => $source->canonicalId, 'revision' => 5],
        ], $planned['candidates'][0]['endpoint_bindings']);
        self::assertSame([$claim->canonicalId, $source->canonicalId], $planned['candidates'][0]['owner_payload']['proposal']['dependency_ids']);
    }

    public function test_unresolved_evidence_endpoint_fails_closed_during_planning(): void
    {
        $claims = $this->createMock(KnowledgeRepository::class);
        $claims->method('findByCanonicalId')->willReturn(null);
        $adapter = new KnowledgeOwnerSupplementalPlanAdapter(
            $this->createMock(GovernedProposalLifecycle::class),
            new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'unit-test-signer', static fn (): bool => true),
            $claims, $this->createMock(SourceRepository::class), $this->createMock(EvidenceRepository::class),
            static fn (): bool => true, static fn (): string => 'owner',
        );
        $this->expectExceptionMessage('SUPPLEMENTAL_EVIDENCE_ENDPOINT_UNRESOLVED');
        $adapter->plan($this->capture(), ['owner_adapter' => 'knowledge', 'operation_family' => 'knowledge:evidence_ingest', 'input' => [
            'claim_id' => UuidCodec::newV7(), 'source_id' => UuidCodec::newV7(),
            'excerpt' => 'Grounded excerpt', 'idempotency_key' => 'capture-evidence-invalid',
        ]]);
    }

    public function test_one_manifest_orders_new_claim_and_source_before_evidence(): void
    {
        $capture = $this->capture();
        $adapter = new KnowledgeOwnerSupplementalPlanAdapter(
            $this->createStub(GovernedProposalLifecycle::class),
            new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'unit-test-signer', static fn (): bool => true),
            $this->createStub(KnowledgeRepository::class), $this->createStub(SourceRepository::class),
            $this->createStub(EvidenceRepository::class), static fn (): bool => true, static fn (): string => 'owner',
        );
        $registry = new \NHK\Core\Application\Capture\SupplementalPlanAdapterRegistry([$adapter]);
        $operations = [];
        foreach ([
            'evidence_ingest' => ['excerpt' => 'Observed feature', 'endpoint_keys' => ['knowledge' => 'claim.key', 'source' => 'source.key']],
            'claim_ingest' => ['stable_key' => 'claim.key', 'text' => 'Observed feature'],
            'source_ingest' => ['stable_key' => 'source.key', 'title' => 'Observation'],
        ] as $family => $input) {
            $operations[] = ['owner_adapter' => 'knowledge', 'operation_family' => 'knowledge:' . $family,
                'input' => $input + ['idempotency_key' => $family]];
        }
        $plan = $registry->plan($capture, $operations);
        $manifest = (new \NHK\Core\Application\Capture\SupplementalPlanManifest($registry->operationFamilies()))->build(
            $capture->captureId, $capture->requestFingerprint, 8, hash('sha256', 'outcome'),
            $plan['candidates'], $plan['obligations'],
        );
        self::assertSame($plan['candidates'][0]['candidate_id'], $manifest['execution_order'][2]);
        self::assertCount(2, $plan['candidates'][0]['dependencies']);
        $this->expectExceptionMessage('SUPPLEMENTAL_EVIDENCE_PRODUCER_UNRESOLVED');
        $registry->plan($capture, array_slice($operations, 0, 2));
    }

    public function test_evidence_apply_rejects_a_stale_producer_receipt_before_governance(): void
    {
        $capture = $this->capture();
        $claim = new KnowledgeClaim(UuidCodec::newV7(), 'claim.key', 'Observed feature', 'fact', [], true, 2);
        $claims = $this->createStub(KnowledgeRepository::class);
        $claims->method('findByStableKey')->willReturn($claim);
        $governance = $this->createMock(GovernedProposalLifecycle::class);
        $governance->expects(self::never())->method('createFromArguments');
        $adapter = new KnowledgeOwnerSupplementalPlanAdapter($governance,
            new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'unit-test-signer', static fn (): bool => true),
            $claims, $this->createStub(SourceRepository::class), $this->createStub(EvidenceRepository::class),
            static fn (): bool => true, static fn (): string => 'owner');
        $plan = $adapter->plan($capture, ['operation_family' => 'knowledge:evidence_ingest',
            'input' => ['endpoint_keys' => ['knowledge' => 'claim.key', 'source' => 'source.key'],
                'excerpt' => 'Observed feature', 'idempotency_key' => 'evidence.key']]);
        $this->expectExceptionMessage('SUPPLEMENTAL_EVIDENCE_DEPENDENCY_STALE');
        $adapter->apply($capture, $plan['candidates'][0], ['capture_id' => $capture->captureId,
            'owner_confirmed' => true, 'server_approval_verified' => true, 'approval' => [],
            'plan_fingerprint' => hash('sha256', 'manifest'), 'dependency_readbacks' => [[
                'entity_type' => 'knowledge', 'canonical_id' => $claim->canonicalId,
                'identity' => ['stable_key' => 'claim.key'], 'revision' => 1,
            ]]]);
    }

    private function capture(): CaptureRecord
    {
        return new CaptureRecord(UuidCodec::newV7(), 'capture-semantic', hash('sha256', 'capture-semantic'), 'SEMANTICS_RECONCILED', 'PARTIAL', context: ['purpose' => 'MIXED'], revision: 7);
    }
}
