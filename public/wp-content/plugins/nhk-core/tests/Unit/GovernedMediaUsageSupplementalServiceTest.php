<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Governance\StagingAcceptanceScopeVerifier;
use NHK\Core\Application\Media\{GovernedMediaUsageLifecycle, GovernedMediaUsageSupplementalService, MediaBindingService};
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Governance\{Proposal, ProposalState};
use NHK\Core\Shared\Uuid\UuidCodec;
use PHPUnit\Framework\TestCase;

final class GovernedMediaUsageSupplementalServiceTest extends TestCase
{
    public function test_signed_capture_operation_flows_through_submit_approve_eligibility_and_controlled_apply(): void
    {
        $capture = new CaptureRecord(UuidCodec::newV7(), 'capture', hash('sha256', 'request'), 'SEMANTICS_RECONCILED', 'PARTIAL', revision: 8);
        $operation = ['operation' => 'add', 'media' => ['id' => UuidCodec::newV7()], 'target' => ['type' => 'specimen', 'id' => UuidCodec::newV7()], 'role' => 'representative', 'placement_key' => 'cover', 'sort_order' => 0, 'selection_source' => 'USER_EXPLICIT', 'selection_policy' => 'PINNED', 'idempotency_key' => 'supplement-media-test', 'seo' => ['alt_text' => 'Ảnh']];
        $created = new Proposal(UuidCodec::newV7(), $operation['media']['id'], 'add', [], hash('sha256', 'content'), null, hash('sha256', 'dependencies'), entityType: 'media', targetUuid: $operation['target']['id'], idempotencyKey: $operation['idempotency_key']);
        $submitted = $created->transition(ProposalState::SUBMITTED);
        $approved = $submitted->transition(ProposalState::APPROVED, 'owner');
        $governance = $this->createMock(GovernedMediaUsageLifecycle::class);
        $governance->expects(self::once())->method('createFromArguments')->with(self::callback(static function (array $args) use ($capture): bool {
            return ($args['entity_type'] ?? '') === 'media'
                && ($args['payload']['capture_id'] ?? '') === $capture->captureId
                && ($args['payload']['staging_acceptance']['capture_id'] ?? '') === $capture->captureId
                && ($args['payload']['staging_acceptance']['writer'] ?? '') === 'canonical_governed';
        }))->willReturnCallback(static function (array $args) use ($created): Proposal {
            return new Proposal($created->id, $created->subjectId, $created->operation, $args['payload'], $created->contentFingerprint, null, $created->dependencyFingerprint, actor: 'owner', idempotencyKey: $created->idempotencyKey, targetUuid: $created->targetUuid, entityType: 'media');
        });
        $governance->expects(self::once())->method('submit')->with($created->id)->willReturn($submitted);
        $governance->expects(self::once())->method('approve')->with($created->id, self::anything(), self::anything(), 'owner')->willReturn($approved);
        $governance->expects(self::once())->method('eligibility')->with($created->id)->willReturn(['ready' => true]);
        $usageId = UuidCodec::newV7();
        $governance->expects(self::once())->method('apply')->with($created->id)->willReturn(['proposal_id' => $created->id, 'canonical_readback' => ['canonical_id' => $operation['media']['id'], 'snapshot' => []]]);
        $media = new MediaBindingService(self::createMock(\NHK\Core\Contracts\Media\MediaRepository::class), self::createMock(\NHK\Core\Contracts\Media\MediaAssetRepository::class), self::createMock(\NHK\Core\Contracts\Media\MediaUsageRepository::class), self::createMock(\NHK\Core\Contracts\Authority\AuthorityRepository::class), new \NHK\Core\Domain\Authority\EntityTypeRegistry());
        $scopes = new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-signing-secret', static fn (): bool => true, 600, static fn (): bool => true);
        $service = new GovernedMediaUsageSupplementalService($media, $governance, $scopes, static fn (): bool => true, static fn (): string => 'owner', static fn (string $key): array => ['status' => 'COMPLETE', 'idempotency_key' => $key, 'resulting_usage_id' => $usageId]);
        $result = $service->applyGovernedOperation($operation, ['capture' => $capture, 'owner_confirmed' => true, 'server_approval_verified' => true, 'approval' => ['signature' => 'verified-by-caller']]);
        self::assertSame('COMPLETE', $result['status']);
        self::assertSame('APPLIED', $result['proposal_state']);
        self::assertSame($usageId, $result['usage_id']);
    }

    public function test_missing_governance_capability_fails_before_proposal_creation(): void
    {
        $capture = new CaptureRecord(UuidCodec::newV7(), 'capture', hash('sha256', 'request'), 'SEMANTICS_RECONCILED', 'PARTIAL', revision: 1);
        $governance = $this->createMock(GovernedMediaUsageLifecycle::class);
        $governance->expects(self::never())->method('createFromArguments');
        $media = new MediaBindingService(self::createMock(\NHK\Core\Contracts\Media\MediaRepository::class), self::createMock(\NHK\Core\Contracts\Media\MediaAssetRepository::class), self::createMock(\NHK\Core\Contracts\Media\MediaUsageRepository::class), self::createMock(\NHK\Core\Contracts\Authority\AuthorityRepository::class), new \NHK\Core\Domain\Authority\EntityTypeRegistry());
        $scopes = new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-signing-secret', static fn (): bool => true, 600, static fn (): bool => true);
        $service = new GovernedMediaUsageSupplementalService($media, $governance, $scopes, static fn (string $cap): bool => $cap !== 'nhk_apply_proposals', static fn (): string => 'owner', static fn (): ?array => null);
        $this->expectExceptionMessage('SUPPLEMENTAL_GOVERNANCE_CAPABILITY_REQUIRED:nhk_apply_proposals');
        $service->applyGovernedOperation([], ['capture' => $capture, 'owner_confirmed' => true, 'server_approval_verified' => true, 'approval' => []]);
    }
}
