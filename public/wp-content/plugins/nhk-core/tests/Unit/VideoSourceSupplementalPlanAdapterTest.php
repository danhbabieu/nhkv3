<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Capture\VideoSourceSupplementalPlanAdapter;
use NHK\Core\Application\Governance\{GovernedProposalLifecycle, GovernanceService, StagingAcceptanceScopeVerifier};
use NHK\Core\Application\Video\VideoSourceRefreshCommand;
use NHK\Core\Contracts\Video\VideoRepository;
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Governance\{CommandCanonicalizer, Proposal, ProposalState};
use NHK\Core\Domain\Video\Video;
use NHK\Core\Shared\Uuid\UuidCodec;
use PHPUnit\Framework\TestCase;

final class VideoSourceSupplementalPlanAdapterTest extends TestCase
{
    public function test_video_adapter_registers_governed_create_update_and_reuse_families(): void
    {
        [, , , , , $adapter] = $this->fixture();
        self::assertSame(['video:source_refresh', 'video:create', 'video:update', 'video:reuse'], $adapter->operationFamilies());
    }

    public function test_plan_freezes_source_snapshot_without_semantic_or_governance_writes(): void
    {
        [$capture, $video, $repository, $command, $proposals, $adapter] = $this->fixture();
        $plan = $adapter->plan($capture, ['owner_adapter' => 'video', 'operation_family' => 'video:source_refresh', 'input' => [
            'video_id' => $video->canonicalId, 'expected_revision' => 4, 'expected_source_revision' => 2,
            'idempotency_key' => 'capture-video-refresh-test',
        ]]);
        self::assertCount(1, $plan['candidates']);
        self::assertSame(4, $plan['candidates'][0]['endpoint_bindings'][0]['revision']);
        self::assertSame('READY', $plan['candidates'][0]['owner_payload']['preview']['status']);
        self::assertSame([], $proposals->items);
        self::assertSame(4, $repository->findByCanonicalId($video->canonicalId)?->revision);
    }

    public function test_apply_reuses_frozen_source_and_calls_governance_lifecycle(): void
    {
        [$capture, $video, $repository, , , $unusedAdapter] = $this->fixture();
        $lifecycle = new VideoSupplementalLifecycleStub($repository);
        $scopes = new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'unit-test-signer', static fn (): bool => true, 600, static fn (): bool => true);
        $adapter = new VideoSourceSupplementalPlanAdapter(
            new VideoSourceRefreshCommand($repository, new GovernanceService(new VideoSupplementalProposalRepository()), static fn (): array => throw new \RuntimeException('apply must not refetch')),
            $repository, $lifecycle, $scopes, static fn (): bool => true, static fn (): string => 'test-owner',
        );
        $candidate = $unusedAdapter->plan($capture, ['owner_adapter' => 'video', 'operation_family' => 'video:source_refresh', 'input' => [
            'video_id' => $video->canonicalId, 'expected_revision' => 4, 'expected_source_revision' => 2,
            'idempotency_key' => 'capture-video-refresh-test',
        ]])['candidates'][0];
        $receipt = $adapter->apply($capture, $candidate, [
            'capture_id' => $capture->captureId, 'capture_revision' => 6, 'owner_confirmed' => true,
            'server_approval_verified' => true, 'plan_fingerprint' => hash('sha256', 'aggregate-plan'),
            'candidate_id' => $candidate['candidate_id'], 'approval' => ['signature' => 'server-verified'],
        ]);
        self::assertSame('VERIFIED', $receipt['status']);
        self::assertSame(ProposalState::APPLIED->value, $lifecycle->proposal?->state->value);
        self::assertTrue($scopes->verifyProposal($lifecycle->proposal->payload['staging_acceptance'], $lifecycle->proposal));
        self::assertSame($candidate['readback']['source_snapshot_hash'], $receipt['canonical_readback']['source_snapshot_hash']);
        $replay = $adapter->apply($capture, $candidate, [
            'capture_id' => $capture->captureId, 'capture_revision' => 7, 'owner_confirmed' => true,
            'server_approval_verified' => true, 'plan_fingerprint' => hash('sha256', 'aggregate-plan'),
            'candidate_id' => $candidate['candidate_id'], 'approval' => ['signature' => 'server-verified'],
        ]);
        self::assertSame('VERIFIED', $replay['status']);
        self::assertSame(5, $repository->findByCanonicalId($video->canonicalId)?->revision);
    }

    /** @return array{CaptureRecord,Video,VideoSupplementalRepository,VideoSourceRefreshCommand,VideoSupplementalProposalRepository,VideoSourceSupplementalPlanAdapter} */
    private function fixture(): array
    {
        $capture = new CaptureRecord(UuidCodec::newV7(), 'capture-video', hash('sha256', 'video-request'), 'SEMANTICS_RECONCILED', 'PARTIAL', context: ['purpose' => 'MIXED'], revision: 5);
        $video = new Video(UuidCodec::newV7(), 'youtube', 'abc12345678', 'https://www.youtube.com/watch?v=abc12345678', 'Editorial title', [
            'source' => ['platform' => 'youtube', 'external_video_id' => 'abc12345678', 'canonical_source_url' => 'https://www.youtube.com/watch?v=abc12345678', 'source_revision' => 2, 'source_title' => 'Old source'],
        ], revision: 4);
        $repository = new VideoSupplementalRepository($video);
        $proposals = new VideoSupplementalProposalRepository();
        $command = new VideoSourceRefreshCommand($repository, new GovernanceService($proposals), static fn (): array => ['source_title' => 'Fresh source', 'availability' => 'available']);
        $scopes = new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'unit-test-signer', static fn (): bool => true, 600, static fn (): bool => true);
        $adapter = new VideoSourceSupplementalPlanAdapter($command, $repository, new VideoSupplementalLifecycleStub($repository), $scopes, static fn (): bool => true, static fn (): string => 'test-owner');
        return [$capture, $video, $repository, $command, $proposals, $adapter];
    }
}

final class VideoSupplementalRepository implements VideoRepository
{
    public function __construct(private Video $video) {}
    public function findByCanonicalId(string $id): ?Video { return $id === $this->video->canonicalId ? $this->video : null; }
    public function findByExternalReference(string $platform, string $externalId): ?Video { return $platform === $this->video->platform && $externalId === $this->video->externalVideoId ? $this->video : null; }
    public function create(Video $video): Video { return $this->video = $video; }
    public function update(Video $video, int $expectedRevision): Video { if ($this->video->revision !== $expectedRevision) throw new \RuntimeException('VIDEO_REVISION_CONFLICT'); return $this->video = $video; }
    public function list(bool $includeRetired = false): array { return [$this->video]; }
}

final class VideoSupplementalProposalRepository implements \NHK\Core\Contracts\Governance\ProposalRepository
{
    /** @var list<Proposal> */ public array $items = [];
    public function create(Proposal $proposal): Proposal { return $this->items[] = $proposal; }
    public function find(string $id): ?Proposal { foreach ($this->items as $item) if ($item->id === $id) return $item; return null; }
    public function findByIdempotencyKey(string $key): ?Proposal { foreach ($this->items as $item) if ($item->idempotencyKey === $key) return $item; return null; }
    public function save(Proposal $proposal): Proposal { foreach ($this->items as $key => $item) if ($item->id === $proposal->id) return $this->items[$key] = $proposal; return $this->create($proposal); }
    public function findForUpdate(string $id): ?Proposal { return $this->find($id); }
    public function recordApproval(Proposal $proposal, string $actor): void {}
    public function latestApproval(string $proposalId): ?array { return null; }
    public function findLatestVideoIngest(string $videoId): ?Proposal { return null; }
}

final class VideoSupplementalLifecycleStub implements GovernedProposalLifecycle
{
    public ?Proposal $proposal = null;
    public function __construct(private VideoRepository $videos) {}
    public function findByIdempotencyKey(string $key): ?Proposal { return $this->proposal?->idempotencyKey === $key ? $this->proposal : null; }
    public function createFromArguments(array $arguments): Proposal
    {
        $this->proposal = new Proposal(UuidCodec::newV7(), (string) $arguments['subject_id'], (string) $arguments['operation'], (array) $arguments['payload'], hash('sha256', CommandCanonicalizer::canonicalize($arguments['payload'])), (int) $arguments['expected_revision'], hash('sha256', 'deps'), entityType: 'video', targetUuid: (string) $arguments['target_uuid'], idempotencyKey: (string) $arguments['idempotency_key']);
        return $this->proposal;
    }
    public function submit(string $id): Proposal { return $this->proposal = $this->proposal->transition(ProposalState::SUBMITTED); }
    public function approve(string $id, string $contentFingerprint, string $dependencyFingerprint, string $actor): Proposal { return $this->proposal = $this->proposal->transition(ProposalState::APPROVED, $actor); }
    public function eligibility(string $id): array { return ['ready' => true, 'reasons' => []]; }
    public function apply(string $id): array
    {
        if ($this->proposal->state === ProposalState::APPLIED) {
            $current = $this->videos->findByCanonicalId($this->proposal->subjectId);
            return ['canonical_readback' => ['canonical_id' => $current->canonicalId, 'revision' => $current->revision, 'active' => $current->active]];
        }
        $payload = $this->proposal->payload;
        $current = $this->videos->findByCanonicalId($this->proposal->subjectId);
        $sourceKey = (string) $payload['source_key'];
        $metadata = $current->metadata;
        $metadata[$sourceKey] = $payload['source_snapshot'];
        $updated = new Video($current->canonicalId, $current->platform, $current->externalVideoId, $current->canonicalUrl, $current->title, $metadata, $current->thumbnailMediaId, $current->active, $current->revision + 1);
        $this->videos->update($updated, $current->revision);
        $this->proposal = $this->proposal->transition(ProposalState::APPLIED, 'test-owner');
        return ['canonical_readback' => ['canonical_id' => $updated->canonicalId, 'revision' => $updated->revision, 'active' => true]];
    }
}
