<?php
declare(strict_types=1);

namespace NHKTests\Unit;

use NHK\Core\Application\Authority\{AuthorityService, ProductSpecimenListingPolicy};
use NHK\Core\Application\Catalogue\SpecimenCatalogueQuery;
use NHK\Core\Application\Entity\PublicRouteResolver;
use NHK\Core\Application\Graph\GraphService;
use NHK\Core\Domain\Authority\CanonicalEntityTypeCatalog;
use NHK\Core\Domain\Authority\EntityTypeRegistry;
use NHK\Core\Domain\Graph\{EndpointTypeRegistry, FakeEndpointResolver, NodeReference, PredicateRegistry};
use NHK\Core\Graph\Exception\{InvalidRelationTargetType, RelationCardinalityViolation};
use NHK\Core\Infrastructure\Graph\InMemoryAuditSink;
use NHK\Core\Shared\Uuid\UuidCodec;
use NHK\Tests\Support\InMemoryAuthorityRepository;
use NHK\Tests\Support\InMemoryGraphRepository;
use PHPUnit\Framework\TestCase;

final class SpecimenCatalogueRelationshipTest extends TestCase
{
    public function test_specimen_identity_is_one_active_model_or_variant_and_never_a_direct_brand_edge(): void
    {
        $model = '550e8400-e29b-41d4-a716-446655440001';
        $variant = '550e8400-e29b-41d4-a716-446655440002';
        $specimen = '550e8400-e29b-41d4-a716-446655440003';
        $graph = $this->graph([$model, $variant, $specimen]);

        $graph->create(new NodeReference('specimen', $specimen), 'specimen_of', new NodeReference('model', $model));
        self::assertSame(1, count($graph->findOutgoing(new NodeReference('specimen', $specimen), 'specimen_of')['items']));

        $this->expectException(RelationCardinalityViolation::class);
        $graph->create(new NodeReference('specimen', $specimen), 'specimen_of', new NodeReference('variant', $variant));
    }

    public function test_specimen_identity_rejects_brand_and_product_can_list_only_one_specimen(): void
    {
        $specimen = '550e8400-e29b-41d4-a716-446655440003';
        $brand = '550e8400-e29b-41d4-a716-446655440004';
        $product = '550e8400-e29b-41d4-a716-446655440005';
        $other = '550e8400-e29b-41d4-a716-446655440006';
        $graph = $this->graph([$specimen, $brand, $product, $other]);

        try {
            $graph->create(new NodeReference('specimen', $specimen), 'specimen_of', new NodeReference('brand', $brand));
            self::fail('A Specimen must not point directly to a Brand.');
        } catch (InvalidRelationTargetType) {
            self::assertTrue(true);
        }

        $graph->create(new NodeReference('product', $product), 'lists_specimen', new NodeReference('specimen', $specimen));
        $this->expectException(RelationCardinalityViolation::class);
        $graph->create(new NodeReference('product', $product), 'lists_specimen', new NodeReference('specimen', $other));
    }

    public function test_many_specimens_can_share_one_variant_without_cloning_the_variant(): void
    {
        $variant = UuidCodec::newV7();
        $specimens = array_map(static fn (): string => UuidCodec::newV7(), range(1, 100));
        $graph = $this->graph(array_merge([$variant], $specimens));

        foreach ($specimens as $specimen) {
            $graph->create(new NodeReference('specimen', $specimen), 'specimen_of', new NodeReference('variant', $variant));
        }

        self::assertCount(100, $graph->findIncoming(new NodeReference('variant', $variant), 'specimen_of', 0, 200)['items']);
    }

    public function test_catalogue_keeps_specimen_and_product_routes_and_projects_only_public_identity(): void
    {
        $repository = new InMemoryAuthorityRepository();
        $types = new EntityTypeRegistry();
        CanonicalEntityTypeCatalog::registerInto($types);
        $authority = new AuthorityService($repository, $types);
        $brand = $authority->create('brand', 'brand-a', 'Brand A');
        $model = $authority->create('model', 'model-a', 'Model A', ['brand_uuid' => $brand->canonicalId]);
        $variant = $authority->create('variant', 'variant-a', 'Variant A', ['model_uuid' => $model->canonicalId]);
        $specimen = $authority->create('specimen', 'object-a', 'Object A', ['serial_number' => 'SN-A', 'acquired_at' => '2020-01-01', 'notes' => 'Ảnh và câu chuyện của chiếc đồng hồ']);
        $product = $authority->create('product', 'listing-a', 'Listing A', ['offer_state' => 'listed', 'price' => 100]);
        $graph = $this->graph(array_map(static fn ($entity): string => $entity->canonicalId, [$brand, $model, $variant, $specimen, $product]));
        $graph->create(new NodeReference('model', $model->canonicalId), 'model_of', new NodeReference('brand', $brand->canonicalId));
        $graph->create(new NodeReference('variant', $variant->canonicalId), 'variant_of', new NodeReference('model', $model->canonicalId));
        $graph->create(new NodeReference('specimen', $specimen->canonicalId), 'specimen_of', new NodeReference('variant', $variant->canonicalId));
        $graph->create(new NodeReference('product', $product->canonicalId), 'lists_specimen', new NodeReference('specimen', $specimen->canonicalId));

        $query = new SpecimenCatalogueQuery($repository, $types, $graph, new PublicRouteResolver($repository, $types), media: static fn (): array => ['representative' => ['url' => 'https://cdn.example/object-a.jpg', 'alt' => 'Object A']]);
        $specimenItem = $query->detail('specimen', 'object-a');
        $productItem = $query->detail('product', 'listing-a');

        self::assertSame('/hien-vat/object-a/', $specimenItem['url']);
        self::assertArrayNotHasKey('serial_number', $specimenItem['payload']);
        self::assertArrayNotHasKey('acquired_at', $specimenItem['payload']);
        self::assertSame('SN-A', $repository->findByCanonicalId($specimen->canonicalId)->payload['serial_number']);
        self::assertSame('Ảnh và câu chuyện của chiếc đồng hồ', $query->archive('specimen')['items'][0]['summary']);
        self::assertSame('/san-pham/listing-a/', $productItem['url']);
        self::assertSame('Variant A', $specimenItem['identity']['variant']['name']);
        self::assertSame('Brand A', $specimenItem['identity']['brand']['name']);
        self::assertSame('/hien-vat/object-a/', $productItem['specimen']['url']);
        self::assertSame('https://cdn.example/object-a.jpg', $specimenItem['media']['representative']['url']);
        self::assertStringNotContainsString($specimen->canonicalId, (string) json_encode([$specimenItem, $productItem]));
        self::assertStringNotContainsString($product->canonicalId, (string) json_encode([$specimenItem, $productItem]));
    }

    public function test_clock_type_filters_use_canonical_ids_without_requiring_a_model(): void
    {
        $repository = new InMemoryAuthorityRepository();
        $types = new EntityTypeRegistry();
        CanonicalEntityTypeCatalog::registerInto($types);
        $authority = new AuthorityService($repository, $types);
        $wall = $authority->create('classification', 'wall', 'Treo tường', ['family' => 'clock_type']);
        $table = $authority->create('classification', 'table', 'Để bàn', ['family' => 'clock_type']);
        $cuckoo = $authority->create('classification', 'cuckoo', 'Đồng hồ chim cúc cu', ['family' => 'clock_type']);
        $anniversary = $authority->create('classification', 'anniversary', 'Đồng hồ 400 ngày', ['family' => 'clock_type']);
        $perpetual = $authority->create('classification', 'perpetual', 'Đồng hồ vĩnh cửu', ['family' => 'clock_type']);
        $first = $authority->create('specimen', 'object-a', 'Object A');
        $second = $authority->create('specimen', 'object-b', 'Object B');
        $brand = $authority->create('brand', 'brand', 'Brand');
        $model = $authority->create('model', 'model', 'Model', ['brand_uuid' => $brand->canonicalId]);
        $graph = $this->graph([$wall->canonicalId, $table->canonicalId, $first->canonicalId, $second->canonicalId, $brand->canonicalId, $model->canonicalId, $cuckoo->canonicalId, $anniversary->canonicalId, $perpetual->canonicalId]);
        $graph->create(new NodeReference('specimen', $second->canonicalId), 'specimen_of', new NodeReference('model', $model->canonicalId));
        $graph->create(new NodeReference('model', $model->canonicalId), 'model_of', new NodeReference('brand', $brand->canonicalId));
        foreach ([[$first, $wall], [$first, $table], [$first, $cuckoo], [$second, $table], [$second, $anniversary], [$second, $perpetual]] as [$specimen, $classification]) {
            $graph->create(new NodeReference('specimen', $specimen->canonicalId), 'classified_as', new NodeReference('classification', $classification->canonicalId));
        }
        $query = new SpecimenCatalogueQuery($repository, $types, $graph, new PublicRouteResolver($repository, $types));
        $page = $query->archive('specimen', 1, 1, ['clock_type' => [$wall->canonicalId, $table->canonicalId]]);
        self::assertSame(2, $page['total']);
        $tablePath = array_search('Để bàn', $page['facets']['clock_type'], true);
        self::assertIsString($tablePath);
        self::assertSame(2, $page['facet_counts']['clock_type'][$tablePath] ?? null);
        $filtered = $query->archive('specimen', filters: ['brand' => $brand->canonicalId, 'clock_type' => $wall->canonicalId]);
        self::assertSame(1, $filtered['facet_counts']['clock_type'][$tablePath] ?? null);

        foreach ([[$cuckoo, 'Object A'], [$anniversary, 'Object B'], [$perpetual, 'Object B']] as [$classification, $name]) {
            self::assertSame($name, $query->archive('specimen', filters: ['clock_type' => $classification->canonicalId])['items'][0]['name']);
        }
        self::assertCount(1, $page['items']);
        self::assertSame('Object A', $query->archive('specimen', filters: ['clock_type' => $wall->canonicalId])['items'][0]['name']);
        self::assertSame('Object B', $query->archive('specimen', filters: ['clock_type' => $table->canonicalId, 'brand' => $brand->canonicalId])['items'][0]['name']);
        self::assertSame(0, $query->archive('specimen', filters: ['clock_type' => $wall->canonicalId, 'brand' => $brand->canonicalId])['total']);
        self::assertSame(0, $query->archive('specimen', filters: ['clock_type' => 'Treo tường'])['total']);
        self::assertSame('unavailable', $query->archive('specimen', filters: ['origin' => 'France'])['status']);
    }

    public function test_catalogue_pages_beyond_fifty_and_preserves_specimen_url_after_sale(): void
    {
        $repository = new InMemoryAuthorityRepository();
        $types = new EntityTypeRegistry();
        CanonicalEntityTypeCatalog::registerInto($types);
        $authority = new AuthorityService($repository, $types);
        $keys = [];
        for ($number = 1; $number <= 51; $number++) {
            $specimen = new \NHK\Core\Domain\Authority\AuthorityEntity(
                UuidCodec::newV7(), 'specimen', 'object-' . $number, 'Object ' . $number, 1, [],
                createdAt: gmdate('c', $number),
            );
            $repository->create($specimen);
            $keys[] = $specimen->canonicalId;
        }
        $offer = $authority->create('product', 'listing', 'Listing', []);
        $graph = $this->graph([...$keys, $offer->canonicalId]);
        $graph->create(new NodeReference('product', $offer->canonicalId), 'lists_specimen', new NodeReference('specimen', $keys[0]));
        $reads = 0;
        $query = new SpecimenCatalogueQuery($repository, $types, $graph, new PublicRouteResolver($repository, $types),
            media: static function () use (&$reads): array {
                $reads++;
                return [];
            },
        );
        $first = $query->archive('specimen', 1, 12);
        self::assertSame(51, $first['total']);
        self::assertSame('Object 51', $first['items'][0]['name']);
        self::assertSame(12, $reads);
        self::assertSame('Object 1', $query->archive('specimen', 2, 50)['items'][0]['name']);

        $before = $query->detail('specimen', 'object-1');
        self::assertNull($before['products'][0]['state']);
        self::assertFalse($before['products'][0]['historical']);
        $repository->update(new \NHK\Core\Domain\Authority\AuthorityEntity(
            $offer->canonicalId, 'product', 'listing', 'Listing', 1, ['offer_state' => 'sold'],
        ), $offer->revision);
        $after = $query->detail('specimen', 'object-1');
        self::assertSame($before['url'], $after['url']);
        self::assertSame('sold', $after['products'][0]['state']);
        self::assertTrue($after['products'][0]['historical']);
    }

    public function test_catalogue_route_reads_are_reused_only_inside_one_read_scope(): void
    {
        $types = new EntityTypeRegistry();
        CanonicalEntityTypeCatalog::registerInto($types);
        $brand = new \NHK\Core\Domain\Authority\AuthorityEntity(UuidCodec::newV7(), 'brand', 'brand', 'Brand', 1, []);
        $repository = $this->createMock(\NHK\Core\Contracts\Authority\AuthorityRepository::class);
        $repository->expects(self::exactly(2))->method('listByType')->willReturnCallback(
            static fn (string $type): array => $type === 'brand' ? [$brand] : [],
        );
        $identities = $this->createMock(\NHK\Core\Contracts\PublicIdentity\PublicIdentityRepository::class);
        $identities->expects(self::exactly(2))->method('findCurrentByOwner')->willReturn(null);
        $routes = new PublicRouteResolver($repository, $types, publicIdentities: $identities);

        for ($request = 0; $request < 2; ++$request) {
            $routes->withReadMemo(static function () use ($routes, $brand): void {
                self::assertSame($brand, $routes->resolve('brand', ['brand']));
                self::assertSame($brand, $routes->resolve('brand', ['brand']));
            });
        }
    }

    public function test_specimen_card_media_is_fetched_in_one_batch_for_the_selected_page(): void
    {
        $repository = new InMemoryAuthorityRepository();
        $types = new EntityTypeRegistry();
        CanonicalEntityTypeCatalog::registerInto($types);
        $authority = new AuthorityService($repository, $types);
        $first = $authority->create('specimen', 'batch-one', 'Batch one');
        $second = $authority->create('specimen', 'batch-two', 'Batch two');
        $graph = $this->graph([$first->canonicalId, $second->canonicalId]);
        $calls = [];
        $query = new SpecimenCatalogueQuery(
            $repository, $types, $graph, new PublicRouteResolver($repository, $types),
            media: static fn () => throw new \LogicException('Unexpected per-card media lookup'),
            specimenMediaBatch: static function (array $ids) use (&$calls): array {
                $calls[] = $ids;
                return [];
            },
        );
        $result = $query->archive('specimen', 1, 1);
        self::assertCount(1, $result['items']);
        self::assertSame(2, $result['total']);
        self::assertCount(1, $calls);
        self::assertCount(1, $calls[0]);
        self::assertNull($result['items'][0]['media']['representative']);
    }

    public function test_active_listing_conflict_is_read_only_and_historical_offer_is_allowed(): void
    {
        $policy = new ProductSpecimenListingPolicy();

        self::assertSame('blocked', $policy->assess([['active' => true, 'offer_state' => 'listed']], 'listed')['status']);
        self::assertSame('allowed', $policy->assess([['active' => true, 'offer_state' => 'listed']], null)['status']);
        self::assertSame('allowed', $policy->assess([['active' => true, 'offer_state' => 'listed']], 'sold')['status']);
        self::assertSame('allowed', $policy->assess([['active' => false, 'offer_state' => 'listed']], 'listed')['status']);
    }

    /** @param list<string> $keys */
    private function graph(array $keys): GraphService
    {
        $types = new EndpointTypeRegistry();
        foreach (['brand', 'model', 'variant', 'specimen', 'product', 'classification'] as $type) {
            $types->register($type, new FakeEndpointResolver($type, $keys));
        }
        return new GraphService(new InMemoryGraphRepository(), $types, new PredicateRegistry(), new InMemoryAuditSink(), classifiedAs: new \NHK\Core\Application\Graph\ClassifiedAsPolicy());
    }
}
