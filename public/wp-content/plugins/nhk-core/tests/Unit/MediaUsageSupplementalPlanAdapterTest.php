<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Capture\MediaUsageSupplementalPlanAdapter;
use NHK\Core\Application\Governance\StagingAcceptanceScopeVerifier;
use NHK\Core\Application\Media\MediaUsageSupplementalPort;
use NHK\Core\Contracts\Media\MediaUsageRepository;
use NHK\Core\Domain\Authority\AuthorityEntity;
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Media\{Media, MediaUsage};
use NHK\Core\Shared\Uuid\UuidCodec;
use PHPUnit\Framework\TestCase;

final class MediaUsageSupplementalPlanAdapterTest extends TestCase
{
    public function test_approved_plan_issues_capture_bound_scope_and_rechecks_canonical_usage(): void
    {
        $capture = new CaptureRecord(UuidCodec::newV7(), 'capture-key', hash('sha256', 'request'), 'SEMANTICS_RECONCILED', 'PARTIAL', revision: 6);
        $media = new Media(UuidCodec::newV7(), 'media-test', 'Fixture media', 'ready', revision: 3);
        $target = new AuthorityEntity(UuidCodec::newV7(), 'specimen', 'specimen-test', 'Fixture specimen', 1, [], revision: 4);
        $usages = new MediaUsageSupplementalAdapterRepository();
        $binding = new MediaUsageSupplementalAdapterBinding($media, $target, $usages);
        $adapter = new MediaUsageSupplementalPlanAdapter($binding, $usages);
        $operation = ['owner_adapter' => 'media', 'operation_family' => 'media:usage', 'input' => [
            'operation' => 'add', 'media' => ['id' => $media->canonicalId],
            'target' => ['type' => 'specimen', 'id' => $target->canonicalId],
            'role' => 'representative', 'placement_key' => 'cover', 'sort_order' => 0,
            'selection_source' => 'USER_EXPLICIT', 'selection_policy' => 'PINNED',
            'idempotency_key' => 'capture-media-usage-a', 'seo' => ['alt_text' => 'Ảnh hiện vật'],
        ]];

        $plan = $adapter->plan($capture, $operation);
        $technical = $operation;
        $technical['input']['role'] = 'technical_detail';
        $technical['input']['placement_key'] = 'detail';
        $technical['input']['idempotency_key'] = 'capture-media-usage-detail';
        $registry = new \NHK\Core\Application\Capture\SupplementalPlanAdapterRegistry([$adapter]);
        $combined = $registry->plan($capture, [$operation, $technical]);
        self::assertEqualsCanonicalizing(array_column($combined['candidates'], 'candidate_id'),
            $combined['obligations']['media_usage.canonical_readback']['candidate_ids']);
        $candidate = $plan['candidates'][0];
        self::assertSame(3, $candidate['endpoint_bindings'][0]['revision']);
        self::assertSame(4, $candidate['endpoint_bindings'][1]['revision']);
        $receipt = $adapter->apply($capture, $candidate, [
            'capture_id' => $capture->captureId, 'capture_revision' => 7,
            'owner_confirmed' => true, 'approval' => ['signature' => 'externally-verified'],
        ]);

        self::assertSame('VERIFIED', $receipt['status']);
        self::assertSame($capture->captureId, $binding->lastAuthorization['capture']->captureId);
        self::assertSame(['nhk_internal_content_operations', 'nhk_create_proposals', 'nhk_approve_proposals', 'nhk_apply_proposals'], $binding->requiredGovernanceCapabilities);
        self::assertSame('VERIFIED', $adapter->readBack($capture, $candidate, $receipt)['status']);
    }
}

final class MediaUsageSupplementalAdapterBinding implements MediaUsageSupplementalPort
{
    public array $lastAuthorization = [];
    public array $requiredGovernanceCapabilities = ['nhk_internal_content_operations', 'nhk_create_proposals', 'nhk_approve_proposals', 'nhk_apply_proposals'];
    public function __construct(private Media $fixtureMedia, private AuthorityEntity $fixtureTarget, private MediaUsageRepository $fixtureUsages) {}
    public function resolveMediaReference(array $reference): Media
    {
        if (($reference['id'] ?? '') !== $this->fixtureMedia->canonicalId) throw new \InvalidArgumentException('MEDIA_BINDING_MEDIA_NOT_FOUND');
        return $this->fixtureMedia;
    }
    public function resolveTargetReference(array $reference): AuthorityEntity { return $this->fixtureTarget; }
    public function applyGovernedOperation(array $request, array $authorization): array
    {
        $this->lastAuthorization = $authorization;
        $usage = new MediaUsage(UuidCodec::newV7(), $this->fixtureMedia->canonicalId, $this->fixtureTarget->entityType,
            $this->fixtureTarget->canonicalId, (string) $request['role'], (int) $request['sort_order'],
            (string) ($request['seo']['alt_text'] ?? ''), revision: 1, placementKey: (string) $request['placement_key'],
            selectionSource: (string) $request['selection_source'], selectionPolicy: (string) $request['selection_policy'], activeSlot: 'primary');
        $this->fixtureUsages->create($usage);
        return ['status' => 'COMPLETE', 'usage_id' => $usage->usageId, 'readback' => ['usage_id' => $usage->usageId]];
    }
}

final class MediaUsageSupplementalAdapterRepository implements MediaUsageRepository
{
    /** @var list<MediaUsage> */ private array $rows = [];
    public function create(MediaUsage $usage): MediaUsage { $this->rows[] = $usage; return $usage; }
    public function listByMediaId(string $mediaId, ?string $role = null): array { return array_values(array_filter($this->rows, static fn (MediaUsage $usage): bool => $usage->mediaId === $mediaId && ($role === null || $usage->role === $role))); }
    public function listByEndpoint(string $endpointType, string $endpointKey, ?string $role = null): array { return array_values(array_filter($this->rows, static fn (MediaUsage $usage): bool => $usage->endpointType === $endpointType && $usage->endpointKey === $endpointKey && ($role === null || $usage->role === $role))); }
}
