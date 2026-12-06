<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Authority\AuthorityService;
use NHK\Core\Application\Entity\{EntityPageQuery, PublicEntityCollectionQuery, PublicEntityEligibilityPolicy, PublicIdentityContract, PublicRouteResolver, RelatedContentQuery};
use NHK\Core\Application\Graph\GraphService;
use NHK\Core\Application\Knowledge\EntityKnowledgeProjection;
use NHK\Core\Application\Media\PublicMediaGalleryQuery;
use NHK\Core\Contracts\Knowledge\{EvidenceRepository, KnowledgeRepository, SourceRepository};
use NHK\Core\Contracts\Media\{MediaAssetRepository, MediaRepository, MediaUsageRepository};
use NHK\Core\Contracts\Video\VideoRepository;
use NHK\Core\Domain\Authority\{CanonicalEntityTypeCatalog, EntityTypeRegistry};
use NHK\Core\Domain\Graph\{EndpointTypeRegistry, FakeEndpointResolver, NodeReference, PredicateRegistry};
use NHK\Core\Domain\Knowledge\{Evidence, KnowledgeClaim, Source};
use NHK\Core\Domain\Media\{Media, MediaAsset, MediaUsage};
use NHK\Core\Domain\Video\Video;
use NHK\Core\Infrastructure\Graph\InMemoryAuditSink;
use NHK\Core\Shared\Uuid\UuidCodec;
use NHK\Tests\Support\{InMemoryAuthorityRepository, InMemoryGraphRepository};
use PHPUnit\Framework\TestCase;

final class FrontendSemanticProjectionV2Test extends TestCase
{
    public function test_entity_template_consumes_the_reader_safe_profile_contract(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/entity.php');
        self::assertStringContainsString("['profile']", $template);
        self::assertStringContainsString("['section_order']", $template);
        self::assertStringContainsString('$visiblePayload', $template);
        self::assertStringContainsString('$hasLegacyAggregation', $template);
        self::assertStringContainsString('nhk_v3_public_copy', $template);
        self::assertStringContainsString('if ($hasLegacyAggregation): ?><a href="#cau-truc"', $template);
        $functions = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/functions.php');
        self::assertStringContainsString("'Dòng bộ máy'", $functions);
        self::assertStringContainsString("'cấu hình thành phần'", $functions);
        self::assertStringContainsString("'ký hiệu'", $functions);
    }

    public function test_claim_ledger_is_the_primary_detail_surface_when_available(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/entity.php');
        self::assertStringContainsString("if ((\$claimProjection['status'] ?? '') === 'available') \$facets = [];", $template);
        self::assertStringContainsString("\$knowledgeCount = is_numeric(\$claimProjection['claim_count'] ?? null)", $template);
        self::assertStringContainsString('href="#tri-thuc-chung-cu"', $template);
    }

    public function test_canonical_entity_detail_keeps_graph_related_projection(): void
    {
        $types = new EntityTypeRegistry(); CanonicalEntityTypeCatalog::registerInto($types);
        $authority = new AuthorityService($authorityRepo = new InMemoryAuthorityRepository(), $types);
        $brand = $authority->create('brand', 'maker-a', 'Maker A');
        $model = $authority->create('model', 'model-a', 'Model A', ['brand_uuid' => $brand->canonicalId]);
        $endpoints = new EndpointTypeRegistry();
        $endpoints->register('brand', new FakeEndpointResolver('brand', [$brand->canonicalId]));
        $endpoints->register('model', new FakeEndpointResolver('model', [$model->canonicalId]));
        $graph = new GraphService(new InMemoryGraphRepository(), $endpoints, new PredicateRegistry(), new InMemoryAuditSink());
        $graph->create(new NodeReference('brand', $brand->canonicalId), 'about', new NodeReference('model', $model->canonicalId));
        $routes = new PublicRouteResolver($authorityRepo, $types);
        $collection = new PublicEntityCollectionQuery($authorityRepo, $types, new PublicIdentityContract($types), new PublicEntityEligibilityPolicy($authorityRepo, $types, $routes), $routes);
        $related = new RelatedContentQuery($graph, $authorityRepo, $this->mediaRepository([]), $this->videoRepository([]), $types);
        $query = new EntityPageQuery($authorityRepo, $types, $related, null, $routes, $collection);
        $detail = $query->detailForEntity($brand);
        self::assertIsArray($detail);
        self::assertSame('Model A', $detail['related']['entities'][0]['title'] ?? null);
    }

    public function test_media_gallery_projects_a_real_public_image_without_inventing_a_media_detail_url(): void
    {
        $root = sys_get_temp_dir() . '/nhk-gallery-' . bin2hex(random_bytes(4));
        mkdir($root);
        $bytes = 'image-bytes'; file_put_contents($root . '/front.jpg', $bytes);
        $media = new Media($mediaId = UuidCodec::newV7(), 'front', 'Ảnh mặt trước', 'ready');
        $asset = new MediaAsset(UuidCodec::newV7(), $mediaId, 'derivative', 'front.jpg', hash('sha256', $bytes), 'image/jpeg', strlen($bytes), 1200, 800, 'PUBLIC', ['canonical_filename' => 'front.jpg', 'attachment_readback_status' => 'verified']);
        try {
            $mediaRepo = $this->mediaRepository([$media]);
            $assetRepo = $this->assetRepository([$asset]);
            $gallery = new PublicMediaGalleryQuery($mediaRepo, $assetRepo);
            $item = $gallery->archive(1, 12)['items'][0] ?? [];
            self::assertSame('Ảnh mặt trước', $item['title'] ?? null);
            self::assertStringContainsString('/anh/front.webp', (string) ($item['image_url'] ?? ''));
            self::assertArrayNotHasKey('url', $item);
            self::assertArrayNotHasKey('media_id', $item);
        } finally {
            @unlink($root . '/front.jpg'); @rmdir($root);
        }
    }

    public function test_media_gallery_projects_public_asset_locator_without_per_card_binary_validation(): void
    {
        $root = sys_get_temp_dir() . '/nhk-gallery-missing-' . bin2hex(random_bytes(4));
        mkdir($root);
        $mediaId = UuidCodec::newV7();
        $media = new Media($mediaId, 'missing', 'Ảnh stale', 'ready');
        $asset = new MediaAsset(UuidCodec::newV7(), $mediaId, 'derivative', 'missing.webp', hash('sha256', 'missing'), 'image/webp', 7, 1200, 800, 'PUBLIC', ['canonical_filename' => 'missing.webp', 'attachment_readback_status' => 'missing']);
        try {
            $gallery = new PublicMediaGalleryQuery($this->mediaRepository([$media]), $this->assetRepository([$asset]));
            $item = $gallery->archive(1, 12)['items'][0] ?? [];
            self::assertNull($item['image_url'] ?? null);
            self::assertFalse($item['has_real_image'] ?? true);
        } finally {
            @rmdir($root);
        }
    }

    public function test_home_latest_article_thumbnails_use_bounded_wordpress_assets(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $template = (string) file_get_contents($theme . '/front-page.php');
        $functions = (string) file_get_contents($theme . '/functions.php');

        self::assertStringContainsString("nhk_v3_home_article_thumbnail((int) \$item['post_id'], false", $template);
        self::assertStringContainsString('get_post_thumbnail_id($postId)', $functions);
        self::assertStringContainsString('wp_get_attachment_image_src($attachmentId, $size)', $functions);
        self::assertStringContainsString('wp_get_attachment_metadata($attachmentId)', $functions);
        self::assertStringContainsString('max($width, $height) > $limit', $functions);
    }

    public function test_entity_knowledge_projection_groups_only_public_subject_scoped_claims_with_public_evidence(): void
    {
        $subjectId = UuidCodec::newV7();
        $source = new Source(UuidCodec::newV7(), 'source-a', 'Tư liệu A', 'archive', 'box-1', ['visibility' => 'PUBLIC']);
        $publicClaim = new KnowledgeClaim($claimId = UuidCodec::newV7(), 'claim-a', 'Khác biệt nằm ở tỷ số truyền phía bộ thoát.', 'technical', ['metadata' => ['subject_id' => $subjectId, 'facet' => 'movement', 'scope' => 'movement']]);
        $otherClaim = new KnowledgeClaim(UuidCodec::newV7(), 'claim-b', 'Không thuộc chủ thể này.', 'fact', ['metadata' => ['subject_id' => UuidCodec::newV7(), 'facet' => 'identity', 'scope' => 'movement']]);
        $privateClaim = new KnowledgeClaim(UuidCodec::newV7(), 'claim-c', 'Chưa xác minh.', 'fact', ['metadata' => ['subject_id' => $subjectId, 'facet' => 'recognition', 'scope' => 'movement', 'verification_status' => 'UNVERIFIED']]);
        $evidence = new Evidence(UuidCodec::newV7(), $claimId, $source->canonicalId, 'supports', 'Trích đoạn hỗ trợ', 'p.1', true, 1, ['visibility' => 'PUBLIC']);
        $projection = new EntityKnowledgeProjection($this->knowledgeRepository([$publicClaim, $otherClaim, $privateClaim]), $this->evidenceRepository([$evidence]), $this->sourceRepository([$source]));
        $result = $projection->forSubject($subjectId);
        self::assertSame('AVAILABLE', $result['status']);
        self::assertCount(1, $result['facets']['movement'] ?? []);
        self::assertSame('Khác biệt nằm ở tỷ số truyền phía bộ thoát.', $result['facets']['movement'][0]['text'] ?? null);
        self::assertSame('Tư liệu A', $result['facets']['movement'][0]['evidence'][0]['source_title'] ?? null);
        self::assertArrayNotHasKey('canonical_id', $result['facets']['movement'][0]);
        self::assertArrayNotHasKey('recognition', $result['facets']);
    }

    public function test_entity_knowledge_projection_hides_vietnamese_sources_and_reports_blocked_only_claims(): void
    {
        $subjectId = UuidCodec::newV7();
        $blockedSource = new Source(UuidCodec::newV7(), 'source-vn', 'Nguồn Việt Nam', 'website', 'https://vangvong.com/reference', ['visibility' => 'PUBLIC']);
        $internationalSource = new Source(UuidCodec::newV7(), 'source-intl', 'Junghans Archive', 'archive', 'https://junghunsarchiv.de/en/catalogues', ['visibility' => 'PUBLIC']);
        $blockedClaim = new KnowledgeClaim(UuidCodec::newV7(), 'claim-blocked', 'Claim chỉ có nguồn bị loại.', 'fact', ['metadata' => ['subject_id' => $subjectId, 'facet' => 'identity', 'scope' => 'entity']]);
        $mixedClaim = new KnowledgeClaim(UuidCodec::newV7(), 'claim-mixed', 'Claim có nguồn quốc tế.', 'fact', ['metadata' => ['subject_id' => $subjectId, 'facet' => 'chronology', 'scope' => 'entity']]);
        $blockedEvidence = new Evidence(UuidCodec::newV7(), $blockedClaim->canonicalId, $blockedSource->canonicalId, 'supports', 'Vietnamese excerpt', null, true, 1, ['visibility' => 'PUBLIC']);
        $mixedBlockedEvidence = new Evidence(UuidCodec::newV7(), $mixedClaim->canonicalId, $blockedSource->canonicalId, 'supports', 'Blocked excerpt', null, true, 1, ['visibility' => 'PUBLIC']);
        $mixedInternationalEvidence = new Evidence(UuidCodec::newV7(), $mixedClaim->canonicalId, $internationalSource->canonicalId, 'supports', 'International excerpt', null, true, 1, ['visibility' => 'PUBLIC']);

        $result = (new EntityKnowledgeProjection(
            $this->knowledgeRepository([$blockedClaim, $mixedClaim]),
            $this->evidenceRepository([$blockedEvidence, $mixedBlockedEvidence, $mixedInternationalEvidence]),
            $this->sourceRepository([$blockedSource, $internationalSource]),
        ))->forSubject($subjectId);

        self::assertCount(1, $result['facets']['chronology'] ?? []);
        self::assertArrayNotHasKey('identity', $result['facets']);
        self::assertSame(1, $result['coverage']['public_source_policy_blocked_claim_count']);
        self::assertContains('PUBLIC_SOURCE_DISPLAY_POLICY_BLOCKED', $result['warnings']);
        self::assertSame('Junghans Archive', $result['facets']['chronology'][0]['evidence'][0]['source_title']);
        self::assertStringNotContainsString('vangvong.com', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function test_entity_knowledge_projection_excludes_workflow_and_source_locator_claims_from_public_output(): void
    {
        $subjectId = UuidCodec::newV7();
        $claims = [
            new KnowledgeClaim(UuidCodec::newV7(), 'workflow-a', 'Source: https://www.greatstmarys.org/bells (Bells, Great St Mary\'s).', 'fact', ['metadata' => ['subject_id' => $subjectId, 'facet' => 'history', 'scope' => 'entity']]),
            new KnowledgeClaim(UuidCodec::newV7(), 'workflow-b', 'Source: https://www.cam.ac.uk/news/dedication-of-new-bells-at-great-st-marys .', 'fact', ['metadata' => ['subject_id' => $subjectId, 'facet' => 'history', 'scope' => 'entity']]),
            new KnowledgeClaim(UuidCodec::newV7(), 'workflow-c', 'Source: https://www.parliament.uk/about/living-heritage/building/palace/big-ben/building-clock-tower/constructing-the-most-accurate-clock-in-the-world/ .', 'fact', ['metadata' => ['subject_id' => $subjectId, 'facet' => 'history', 'scope' => 'entity']]),
            new KnowledgeClaim(UuidCodec::newV7(), 'workflow-d', 'Đây là hồ sơ KNOWLEDGE_DELTA có nguồn quốc tế; không tạo Music hay Article.', 'fact', ['metadata' => ['subject_id' => $subjectId, 'facet' => 'identity', 'scope' => 'entity']]),
            new KnowledgeClaim(UuidCodec::newV7(), 'workflow-e', 'Tách thành claim nguyên tử, tái sử dụng Source/Knowledge đã có, giữ Source/Evidence theo scope.', 'fact', ['metadata' => ['subject_id' => $subjectId, 'facet' => 'identity', 'scope' => 'entity']]),
            new KnowledgeClaim(UuidCodec::newV7(), 'supported', 'Cambridge Chimes được ghi nhận trong một source-scoped attribution.', 'history', ['metadata' => ['subject_id' => $subjectId, 'facet' => 'identity', 'scope' => 'entity']]),
        ];

        $result = (new EntityKnowledgeProjection($this->knowledgeRepository($claims), $this->evidenceRepository([]), $this->sourceRepository([])))->forSubject($subjectId);
        $texts = array_merge(...array_values($result['facets'] ?? []));
        self::assertCount(1, $texts);
        self::assertSame('Cambridge Chimes được ghi nhận trong một source-scoped attribution.', $texts[0]['text']);
    }

    private function mediaRepository(array $items): MediaRepository
    {
        return new class($items) implements MediaRepository {
            public function __construct(private array $items) {}
            public function findByCanonicalId(string $id): ?Media { foreach ($this->items as $item) if ($item->canonicalId === $id) return $item; return null; }
            public function findByStableKey(string $key): ?Media { foreach ($this->items as $item) if ($item->stableKey === $key) return $item; return null; }
            public function create(Media $media): Media { return $media; }
            public function update(Media $media, int $expectedRevision): Media { return $media; }
            public function list(bool $includeRetired = false): array { return $this->items; }
        };
    }

    private function assetRepository(array $items): MediaAssetRepository
    {
        return new class($items) implements MediaAssetRepository {
            public function __construct(private array $items) {}
            public function findByAssetId(string $id): ?MediaAsset { foreach ($this->items as $item) if ($item->assetId === $id) return $item; return null; }
            public function create(MediaAsset $asset): MediaAsset { return $asset; }
            public function update(MediaAsset $asset, int $expectedRevision = 1): MediaAsset { return $asset; }
            public function listByMediaId(string $mediaId): array { return array_values(array_filter($this->items, static fn(MediaAsset $item): bool => $item->mediaId === $mediaId)); }
            public function findByChecksum(string $checksum): array { return []; }
        };
    }

    private function usageRepository(array $items): MediaUsageRepository
    {
        return new class($items) implements MediaUsageRepository {
            public function __construct(private array $items) {}
            public function create(MediaUsage $usage): MediaUsage { return $usage; }
            public function listByMediaId(string $mediaId, ?string $role = null): array { return []; }
            public function listByEndpoint(string $endpointType, string $endpointKey, ?string $role = null): array { return []; }
        };
    }

    private function videoRepository(array $items): VideoRepository
    {
        return new class($items) implements VideoRepository {
            public function __construct(private array $items) {}
            public function findByCanonicalId(string $id): ?Video { foreach ($this->items as $item) if ($item->canonicalId === $id) return $item; return null; }
            public function findByExternalReference(string $platform, string $id): ?Video { return null; }
            public function create(Video $video): Video { return $video; }
            public function update(Video $video, int $expectedRevision): Video { return $video; }
            public function list(bool $includeRetired = false): array { return $this->items; }
        };
    }

    private function knowledgeRepository(array $items): KnowledgeRepository
    {
        return new class($items) implements KnowledgeRepository {
            public function __construct(private array $items) {}
            public function findByCanonicalId(string $id): ?KnowledgeClaim { foreach ($this->items as $item) if ($item->canonicalId === $id) return $item; return null; }
            public function findByStableKey(string $stableKey): ?KnowledgeClaim { return null; }
            public function create(KnowledgeClaim $claim): KnowledgeClaim { return $claim; }
            public function update(KnowledgeClaim $claim, int $expectedRevision): KnowledgeClaim { return $claim; }
            public function list(bool $includeRetired = false): array { return $this->items; }
        };
    }

    private function evidenceRepository(array $items): EvidenceRepository
    {
        return new class($items) implements EvidenceRepository {
            public function __construct(private array $items) {}
            public function findByCanonicalId(string $id): ?Evidence { foreach ($this->items as $item) if ($item->canonicalId === $id) return $item; return null; }
            public function create(Evidence $evidence): Evidence { return $evidence; }
            public function update(Evidence $evidence, int $expectedRevision): Evidence { return $evidence; }
            public function listByClaim(string $claimId, bool $includeRetired = false): array { return array_values(array_filter($this->items, static fn(Evidence $item): bool => $item->claimId === $claimId)); }
            public function listBySource(string $sourceId, bool $includeRetired = false): array { return array_values(array_filter($this->items, static fn(Evidence $item): bool => $item->sourceId === $sourceId)); }
        };
    }

    private function sourceRepository(array $items): SourceRepository
    {
        return new class($items) implements SourceRepository {
            public function __construct(private array $items) {}
            public function findByCanonicalId(string $id): ?Source { foreach ($this->items as $item) if ($item->canonicalId === $id) return $item; return null; }
            public function findByStableKey(string $stableKey): ?Source { return null; }
            public function create(Source $source): Source { return $source; }
            public function update(Source $source, int $expectedRevision): Source { return $source; }
            public function list(bool $includeRetired = false): array { return $this->items; }
        };
    }
}
