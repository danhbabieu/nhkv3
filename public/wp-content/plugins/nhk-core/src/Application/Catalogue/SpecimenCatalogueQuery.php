<?php
declare(strict_types=1);

namespace NHK\Core\Application\Catalogue;

use NHK\Core\Application\Entity\{PublicIdentityContract, PublicRouteResolver};
use NHK\Core\Application\Graph\GraphService;
use NHK\Core\Application\Presentation\LatestFirstOrder;
use NHK\Core\Contracts\Authority\{AuthorityRepository, CursorAuthorityInventoryReader};
use NHK\Core\Domain\Authority\{AuthorityEntity, EntityTypeRegistry};
use NHK\Core\Domain\Graph\{GraphEdge, NodeReference};

/** Bounded public catalogue read model for physical objects and offers. */
final class SpecimenCatalogueQuery
{
    public function __construct(
        private AuthorityRepository $authority,
        private EntityTypeRegistry $types,
        private GraphService $graph,
        private PublicRouteResolver $routes,
        private ?\Closure $knowledge = null,
        private ?\Closure $dictionary = null,
        private ?\Closure $resources = null,
        private ?\Closure $media = null,
        private ?\Closure $specimenMediaBatch = null,
    ) {}

    /** @param array<string,mixed> $filters @return array<string,mixed> */
    public function archive(string $type, int $page = 1, int $perPage = 24, array $filters = []): array
    {
        return $this->routes->withReadMemo(fn (): array => $this->readArchive($type, $page, $perPage, $filters));
    }

    private function readArchive(string $type, int $page, int $perPage, array $filters): array
    {
        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        if (!in_array($type, ['specimen', 'product'], true) || !$this->types->has($type)) return $this->empty($type, $page, $perPage, $filters, 'UNSUPPORTED_CATALOGUE_TYPE');
        $supported = $type === 'specimen'
            ? ['brand', 'model', 'variant', 'clock_type', 'include_historical', 'order', 'query']
            : ['has_specimen', 'include_historical', 'order'];
        if (array_diff(array_keys($filters), $supported) !== []) {
            return $this->empty($type, $page, $perPage, $filters, 'CATALOGUE_FACET_UNAVAILABLE');
        }
        $order = $filters['order'] ?? 'default';
        if (!in_array($order, ['default', 'updated'], true)) {
            return $this->empty($type, $page, $perPage, $filters, 'INVALID_CATALOGUE_ORDER');
        }

        $matches = [];
        $facets = [];
        $facetCounts = [];
        $seen = [];
        $filtersByFacet = [];
        foreach (['clock_type', 'brand'] as $facet) {
            $filtersByFacet[$facet] = array_diff_key($filters, [$facet => true]);
        }
        $cursor = null;
        do {
            $batch = $this->authority instanceof CursorAuthorityInventoryReader
                ? $this->authority->pageByType($type, 100, $cursor)
                : ['items' => $this->authority->listByType($type), 'next_cursor' => null];
            foreach (array_chunk($batch['items'], 100) as $entities) {
                try {
                    $this->routes->primeIdentityReads($entities);
                    $relations = $type === 'specimen' ? $this->specimenRelations($entities) : [];
                } catch (\RuntimeException) {
                    return $this->empty($type, $page, $perPage, $filters, 'CATALOGUE_DEPENDENCY_UNAVAILABLE');
                }
                foreach ($entities as $entity) {
                    if (!$entity instanceof AuthorityEntity || !$entity->active() || isset($seen[$entity->canonicalId])) continue;
                    $seen[$entity->canonicalId] = true;
                    $identity = [];
                    $item = $this->item($entity, false, $identity, $relations[$entity->canonicalId] ?? []);
                    if ($item === null) continue;
                    if ($type === 'specimen') {
                        $options = [
                            'clock_type' => $item['identity']['clock_types'],
                            'brand' => array_filter([$item['identity']['brand']]),
                        ];
                        foreach ($options as $facet => $entries) {
                            $matchesOtherFilters = $this->matchesFilters($item, $filtersByFacet[$facet], $identity);
                            foreach (array_column($entries, 'name', 'url') as $path => $name) {
                                $facets[$facet][$path] = $name;
                                $facetCounts[$facet][$path] = ($facetCounts[$facet][$path] ?? 0) + (int) $matchesOtherFilters;
                            }
                        }
                    }
                    if (!$this->matchesFilters($item, $filters, $identity)) continue;
                    $matches[$entity->canonicalId] = ['entity' => $entity, 'item' => $item];
                }
            }
            $cursor = $batch['next_cursor'];
        } while ($cursor !== null);
        $ordered = LatestFirstOrder::sort(
            array_values($matches),
            static fn (array $row): ?string => null,
            static fn (array $row): ?string => $row['entity']->createdAt,
            static fn (array $row): string => $row['entity']->canonicalId,
            updatedAt: static fn (array $row): ?string => $row['entity']->updatedAt,
            mode: $order,
        );
        $items = [];
        $pageRows = array_slice($ordered, ($page - 1) * $perPage, $perPage);
        $mediaById = null;
        if ($type === 'specimen' && $this->specimenMediaBatch !== null) {
            try {
                $mediaById = ($this->specimenMediaBatch)(array_map(static fn (array $row): string => $row['entity']->canonicalId, $pageRows));
            } catch (\RuntimeException) {
                return $this->empty($type, $page, $perPage, $filters, 'CATALOGUE_DEPENDENCY_UNAVAILABLE');
            }
        }
        foreach ($pageRows as $row) {
            $item = $row['item'];
            if ($mediaById !== null || $this->media !== null) {
                $media = $this->publicMedia($mediaById !== null ? ($mediaById[$row['entity']->canonicalId] ?? []) : ($this->media)($type, $row['entity']->canonicalId));
                $item['media'] = ['status' => $media['status'], 'representative' => $media['representative']];
            }
            $items[] = $item;
        }
        return ['status' => 'available', 'type' => $type, 'page' => $page, 'per_page' => $perPage, 'total' => count($ordered), 'filters' => $filters, 'facets' => $facets, 'facet_counts' => $facetCounts, 'items' => $items];
    }

    /** @param array<string,mixed> $filters @return array<string,mixed>|null */
    public function detail(string $type, string $stableKey, array $filters = []): ?array
    {
        if (!in_array($type, ['specimen', 'product'], true) || !$this->types->has($type)) return null;
        $entity = $this->authority->findByStableKey($type, trim($stableKey));
        return $entity instanceof AuthorityEntity && $entity->active() ? $this->item($entity, true) : null;
    }

    private function specimenRelations(array $specimens): array
    {
        $keys = array_map(static fn (AuthorityEntity $entity): string => $entity->canonicalId, $specimens);
        $identities = $this->graph->outgoingTargetsForKeys('specimen', $keys, 'specimen_of');
        $classifications = $this->graph->outgoingTargetsForKeys('specimen', $keys, 'classified_as');
        $byType = [];
        foreach (array_merge(...array_values($identities), ...array_values($classifications)) as $reference) {
            $byType[$reference->endpoint_type][$reference->endpoint_key] = true;
        }
        $variantParents = $this->parentBatch(array_keys($byType['variant'] ?? []), 'variant', 'variant_of', 'model');
        $modelKeys = array_unique(array_merge(array_keys($byType['model'] ?? []), array_values($variantParents)));
        $brandParents = $this->parentBatch($modelKeys, 'model', 'model_of', 'brand');
        $entityKeys = array_merge($modelKeys, array_keys($byType['variant'] ?? []), array_keys($byType['classification'] ?? []), array_values($brandParents));
        $entities = [];
        if (is_callable([$this->authority, 'findManyByCanonicalId'])) {
            $entities = $this->authority->findManyByCanonicalId($entityKeys);
        } else {
            foreach (array_unique($entityKeys) as $key) {
                $entity = $this->authority->findByCanonicalId($key);
                if ($entity !== null) $entities[$key] = $entity;
            }
        }
        $this->routes->primeIdentityReads(array_values($entities));
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = [
                'specimen_of' => $identities[$key],
                'classified_as' => $classifications[$key],
                'entities' => $entities,
                'variant_parents' => $variantParents,
                'brand_parents' => $brandParents,
            ];
        }
        return $result;
    }

    private function parentBatch(array $keys, string $type, string $predicate, string $parentType): array
    {
        $parents = [];
        foreach (array_chunk($keys, 100) as $batch) {
            foreach ($this->graph->outgoingTargetsForKeys($type, $batch, $predicate) as $key => $references) {
                if (count($references) === 1 && $references[0]->endpoint_type === $parentType) {
                    $parents[$key] = $references[0]->endpoint_key;
                }
            }
        }
        return $parents;
    }

    private function activeEntity(?AuthorityEntity $entity, string $type): ?AuthorityEntity
    {
        return $entity !== null && $entity->entityType === $type && $entity->active() ? $entity : null;
    }

    /** @return array<string,mixed> */
    private function item(AuthorityEntity $entity, bool $detail, array &$identity = [], array $relations = []): ?array
    {
        $url = $this->routes->path($entity);
        if ($url === null) return null;
        $payload = (new PublicIdentityContract($this->types))->payload($entity);
        $item = ['type' => $entity->entityType, 'name' => $entity->canonicalName, 'url' => $url];
        if ($detail || $entity->entityType === 'product') $item['payload'] = $payload;
        if ($entity->entityType === 'specimen') {
            $item['identity'] = $this->identityContext($entity, $identity, $relations);
            if (!$detail && is_string($payload['notes'] ?? null)) {
                $item['summary'] = mb_substr(trim(strip_tags($payload['notes'])), 0, 600, 'UTF-8');
            }
            if ($detail) $item['products'] = $this->productHistory($entity, true);
        } else {
            $item['specimen'] = $this->listedSpecimen($entity);
            $item['commercial'] = [
                'offer_state' => $payload['offer_state'] ?? null,
                'availability' => $payload['availability'] ?? null,
                'currency' => $payload['currency'] ?? null,
                'price' => $payload['price'] ?? null,
            ];
        }
        if ($detail) {
            $item['knowledge'] = $this->knowledge ? (($this->knowledge)($entity->entityType, $entity->canonicalId) ?: []) : ['status' => 'unavailable'];
            $item['dictionary'] = $this->dictionary ? (($this->dictionary)($entity->entityType, $entity->canonicalId) ?: []) : ['status' => 'unavailable'];
            $item['resources'] = $this->resources ? (($this->resources)($entity->entityType, $entity->canonicalId) ?: []) : ['status' => 'unavailable'];
        }
        if ($detail && $this->media !== null) $item['media'] = $this->publicMedia(($this->media)($entity->entityType, $entity->canonicalId));
        return $item;
    }

    /** @return array<string,mixed> */
    private function identityContext(AuthorityEntity $specimen, array &$identity, array $relations): array
    {
        $clockTypes = $this->classificationContext($identity, $relations['classified_as'] ?? $this->outgoingTargets($specimen, 'classified_as'), $relations['entities'] ?? null);
        $result = ['status' => 'unresolved', 'model' => null, 'variant' => null, 'brand' => null, 'clock_types' => $clockTypes];
        $targets = $relations['specimen_of'] ?? $this->outgoingTargets($specimen, 'specimen_of');
        if ($targets === []) return $result;
        if (count($targets) !== 1) return array_replace($result, ['status' => 'ambiguous']);
        $reference = $targets[0];
        $target = isset($relations['entities']) ? ($relations['entities'][$reference->endpoint_key] ?? null) : $this->authority->findByCanonicalId($reference->endpoint_key);
        if (!$target instanceof AuthorityEntity || !$target->active() || $target->entityType !== $reference->endpoint_type || !in_array($target->entityType, ['model', 'variant'], true)) {
            return array_replace($result, ['status' => 'unavailable']);
        }
        $variant = $target->entityType === 'variant' ? $target : null;
        if (isset($relations['entities'])) {
            $entities = $relations['entities'];
            $model = $variant === null ? $target : $this->activeEntity($entities[$relations['variant_parents'][$variant->canonicalId] ?? ''] ?? null, 'model');
            $brand = $model === null ? null : $this->activeEntity($entities[$relations['brand_parents'][$model->canonicalId] ?? ''] ?? null, 'brand');
        } else {
            $model = $variant === null ? $target : $this->parentByGraph($variant, 'variant_of', 'model');
            $brand = $model === null ? null : $this->parentByGraph($model, 'model_of', 'brand');
        }
        foreach (['model' => $model, 'variant' => $variant, 'brand' => $brand] as $facet => $entity) {
            if ($entity !== null) $identity[$facet] = [$entity->canonicalId];
        }
        return array_replace($result, [
            'status' => 'resolved',
            'target_relation' => 'DIRECT',
            'model' => $this->publicEntity($model, $variant === null ? 'DIRECT' : 'DERIVED'),
            'variant' => $this->publicEntity($variant, 'DIRECT'),
            'brand' => $this->publicEntity($brand, 'DERIVED'),
        ]);
    }

    /** @return list<array<string,mixed>> */
    public function publicProductHistory(AuthorityEntity $specimen): array
    {
        return $specimen->entityType === 'specimen' && $specimen->active() ? $this->productHistory($specimen, true) : [];
    }

    /** @return list<array<string,mixed>> */
    private function productHistory(AuthorityEntity $specimen, bool $includeHistorical): array
    {
        $items = [];
        foreach ($this->incoming($specimen, 'lists_specimen') as $edge) {
            $product = $this->authority->findByCanonicalId($edge->source->reference->endpoint_key);
            if (!$product instanceof AuthorityEntity || $product->entityType !== 'product' || !$product->active()) continue;
            $url = $this->routes->path($product);
            if ($url === null) continue;
            $state = strtolower(trim((string) ($product->payload['offer_state'] ?? $product->payload['availability'] ?? ''))) ?: null;
            if (!$includeHistorical && in_array($state, ['sold', 'archived', 'expired', 'retired'], true)) continue;
            $items[] = ['name' => $product->canonicalName, 'url' => $url, 'state' => $state, 'historical' => in_array($state, ['sold', 'archived', 'expired'], true)];
        }
        usort($items, static fn (array $left, array $right): int => [$left['name'], $left['url']] <=> [$right['name'], $right['url']]);
        return $items;
    }

    /** @return array<string,mixed>|null */
    private function listedSpecimen(AuthorityEntity $product): ?array
    {
        $edge = $this->firstOutgoing($product, 'lists_specimen');
        if ($edge === null) return null;
        $specimen = $this->authority->findByCanonicalId($edge->target->reference->endpoint_key);
        return $specimen instanceof AuthorityEntity && $specimen->active() ? ['name' => $specimen->canonicalName, 'url' => $this->routes->path($specimen), 'relation' => 'DIRECT'] : null;
    }

    /** @return list<array<string,mixed>> */
    /** @return list<NodeReference> */
    private function outgoingTargets(AuthorityEntity $entity, string $predicate): array
    {
        return array_map(static fn (GraphEdge $edge): NodeReference => $edge->target->reference, $this->outgoing($entity, $predicate));
    }

    private function classificationContext(array &$identity, array $targets, ?array $entities): array
    {
        $items = [];
        foreach ($targets as $reference) {
            if ($reference->endpoint_type !== 'classification') continue;
            $classification = $entities === null ? $this->authority->findByCanonicalId($reference->endpoint_key) : ($entities[$reference->endpoint_key] ?? null);
            if ($classification === null || $classification->entityType !== 'classification' || ($classification->payload['family'] ?? null) !== 'clock_type') continue;
            $public = $this->publicEntity($classification, 'DIRECT');
            if ($public === null) continue;
            $identity['clock_type'][] = $classification->canonicalId;
            $items[$classification->canonicalId] = $public;
        }
        return array_values($items);
    }

    private function parentByGraph(AuthorityEntity $child, string $predicate, string $type): ?AuthorityEntity
    {
        $edge = $this->firstOutgoing($child, $predicate);
        if ($edge === null || $edge->target->reference->endpoint_type !== $type) return null;
        $parent = $this->authority->findByCanonicalId($edge->target->reference->endpoint_key);
        return $parent instanceof AuthorityEntity && $parent->active() ? $parent : null;
    }

    /** @return array<string,mixed>|null */
    private function publicEntity(?AuthorityEntity $entity, ?string $relation): ?array
    {
        if (!$entity || !$entity->active()) return null;
        $path = $this->routes->path($entity);
        return $path === null ? null : ['type' => $entity->entityType, 'name' => $entity->canonicalName, 'url' => $path] + ($relation === null ? [] : ['relation' => $relation]);
    }

    private function firstOutgoing(AuthorityEntity $entity, string $predicate): ?GraphEdge
    {
        try { $items = $this->graph->findOutgoing(new NodeReference($entity->entityType, $entity->canonicalId), $predicate, 0, 200, false)['items'] ?? []; return ($items[0] ?? null) instanceof GraphEdge ? $items[0] : null; } catch (\Throwable) { return null; }
    }

    /** @return list<GraphEdge> */
    private function outgoing(AuthorityEntity $entity, string $predicate): array
    {
        try { return array_values(array_filter((array) ($this->graph->findOutgoing(new NodeReference($entity->entityType, $entity->canonicalId), $predicate, 0, 200, false)['items'] ?? []), static fn (mixed $edge): bool => $edge instanceof GraphEdge)); } catch (\Throwable) { return []; }
    }

    /** @return list<GraphEdge> */
    private function incoming(AuthorityEntity $entity, string $predicate): array
    {
        try { return array_values(array_filter((array) ($this->graph->findIncoming(new NodeReference($entity->entityType, $entity->canonicalId), $predicate, 0, 200, false)['items'] ?? []), static fn (mixed $edge): bool => $edge instanceof GraphEdge)); } catch (\Throwable) { return []; }
    }

    private function matchesFilters(array $item, array $filters, array $identity): bool
    {
        if (($item['type'] ?? '') === 'product' && ($filters['include_historical'] ?? false) !== true) {
            $state = strtolower(trim((string) ($item['commercial']['offer_state'] ?? $item['commercial']['availability'] ?? '')));
            if (in_array($state, ['sold', 'archived', 'expired', 'retired'], true)) return false;
        }
        foreach (['brand', 'model', 'variant', 'clock_type'] as $facet) {
            $selection = $filters[$facet] ?? [];
            if ($selection === '' || $selection === []) continue;
            $values = is_array($selection) ? $selection : [$selection];
            $values = array_filter($values, static fn (mixed $value): bool => is_string($value));
            if (array_intersect($identity[$facet] ?? [], $values) === []) return false;
        }
        $query = $filters['query'] ?? '';
        if (!is_string($query) || ($query !== '' && mb_stripos($item['name'], $query) === false)) return false;
        if (($filters['has_specimen'] ?? null) !== null && (($item['specimen'] ?? null) !== null) !== (bool) $filters['has_specimen']) return false;
        return true;
    }

    private function empty(string $type, int $page, int $perPage, array $filters, string $reason): array
    {
        return ['status' => 'unavailable', 'reason' => $reason, 'type' => $type, 'page' => $page, 'per_page' => $perPage, 'total' => 0, 'filters' => $filters, 'items' => []];
    }

    /** @return array<string,mixed> */
    private function publicMedia(mixed $value): array
    {
        if (!is_array($value)) return ['status' => 'unavailable', 'representative' => null, 'evidence' => [], 'gallery' => []];
        $project = static function (mixed $entry): ?array {
            if (!is_array($entry) || trim((string) ($entry['url'] ?? '')) === '') return null;
            return ['url' => (string) $entry['url'], 'thumbnail_url' => $entry['thumbnail_url'] ?? null, 'alt' => (string) ($entry['alt'] ?? ''), 'role' => (string) ($entry['role'] ?? ''), 'title' => (string) ($entry['title'] ?? ''), 'caption' => (string) ($entry['caption'] ?? '')];
        };
        return ['status' => 'available', 'representative' => $project($value['representative'] ?? null), 'evidence' => array_values(array_filter(array_map($project, (array) ($value['evidence'] ?? [])))), 'gallery' => array_values(array_filter(array_map($project, (array) ($value['gallery'] ?? []))))];
    }
}
