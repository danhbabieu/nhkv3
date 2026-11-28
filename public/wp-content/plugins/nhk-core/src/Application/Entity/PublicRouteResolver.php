<?php
declare(strict_types=1);

namespace NHK\Core\Application\Entity;

use NHK\Core\Application\Graph\StructuralContextQuery;
use NHK\Core\Application\PublicIdentity\{CanonicalPublicSlugPolicy, PublicIdentityReadRegistry};
use NHK\Core\Contracts\PublicIdentity\PublicIdentityRepository;
use NHK\Core\Contracts\Authority\AuthorityRepository;
use NHK\Core\Domain\Authority\{AuthorityEntity, EntityTypeRegistry};
use NHK\Core\Shared\Uuid\UuidCodec;

final class PublicRouteResolver
{
    /** @var array<string,string> */
    private const NAMESPACES = [
        'movement' => 'bo-may', 'music' => 'ban-nhac', 'component' => 'linh-kien',
        'classification' => 'phan-loai', 'specimen' => 'hien-vat', 'product' => 'san-pham',
    ];

    /** @var list<string> */
    private const RESERVED_ROOTS = [
        'thuong-hieu', 'mau', 'tri-thuc', 'tu-dien', 'so-sanh', 'bo-may', 'ban-nhac', 'linh-kien', 'phan-loai',
        'hien-vat', 'san-pham', 'video', 'goc-chia-se', 'thu-vien', 'media', 'anh', 'loai-dong-ho',
        'wp-admin', 'wp-json', 'wp-content', 'wp-includes', 'feed', 'search', 'sitemap', 'category', 'tag', 'author', 'knowledge',
        'brand', 'model', 'movement', 'music', 'component', 'classification', 'specimen', 'product', 'comparison',
    ];

    /**
     * @param \Closure(string):bool|null $nativeRootExists Optional WordPress
     *        boundary probe. The application remains usable without WP in
     *        unit tests and non-HTTP consumers.
     */
    public function __construct(private AuthorityRepository $authority, private EntityTypeRegistry $types, private ?StructuralContextQuery $contexts = null, private ?\Closure $nativeRootExists = null, private ?PublicIdentityRepository $publicIdentities = null, private ?EntityProfileResolver $profiles = null) {}

    private ?array $readMemo = null;

    /** Share canonical reads only for the duration of one read-only projection. */
    public function withReadMemo(callable $read): mixed
    {
        if ($this->readMemo !== null) return $read();

        $this->readMemo = ['types' => [], 'identities' => []];
        try {
            return $read();
        } finally {
            $this->readMemo = null;
        }
    }

    /** @return list<AuthorityEntity> */
    private function entitiesByType(string $type): array
    {
        if ($this->readMemo === null) return $this->authority->listByType($type);

        return $this->readMemo['types'][$type] ??= $this->authority->listByType($type);
    }

    /** @param list<AuthorityEntity> $entities */
    public function primeIdentityReads(array $entities): void
    {
        $repository = $this->publicIdentities ?? PublicIdentityReadRegistry::repository();
        if ($this->readMemo === null || !is_callable([$repository, 'findCurrentByOwnerIds'])) return;

        $pending = [];
        foreach ($entities as $entity) {
            $type = $entity->entityType;
            // Model and Variant path hydration can require structural parent reads.
            if (!in_array($type, ['specimen', 'brand', 'classification'], true)) continue;
            $id = $entity->canonicalId;
            if (!array_key_exists($type . ':' . $id, $this->readMemo['identities'])) $pending[$type][$id] = $id;
        }
        foreach ($pending as $type => $ids) {
            $records = $repository->findCurrentByOwnerIds('authority', $type, array_values($ids));
            foreach ($ids as $id) $this->readMemo['identities'][$type . ':' . $id] = $records[$id] ?? null;
        }
    }

    public function types(): EntityTypeRegistry { return $this->types; }

    public function path(AuthorityEntity $entity): ?string
    {
        if (!$this->types->has($entity->entityType) || !$entity->active()) return null;
        if ($entity->entityType === 'brand') {
            $slug = $this->publicSlug($entity);
            return $slug === null || !$this->rootRouteAvailable($entity, $slug) ? null : '/' . $slug . '/';
        }
        if ($entity->entityType === 'model') {
            $context = $this->context($entity);
            $brand = $context === null ? $this->parent($entity, 'brand_uuid', 'brand') : ($context->brandId === null || $context->reasons !== [] ? null : $this->authority->findByCanonicalId($context->brandId));
            if (!$brand || $brand->entityType !== 'brand' || !$brand->active()) return null;
            $slug = $this->publicSlug($entity, $brand->canonicalId);
            $parentPath = $this->path($brand);
            return $slug !== null && $parentPath !== null ? $parentPath . $slug . '/' : null;
        }
        if ($entity->entityType === 'variant') {
            $context = $this->context($entity);
            $model = $context === null ? $this->parent($entity, 'model_uuid', 'model') : ($context->modelId === null || $context->reasons !== [] ? null : $this->authority->findByCanonicalId($context->modelId));
            if (!$model || $model->entityType !== 'model' || !$model->active()) return null;
            $slug = $this->publicSlug($entity, $model->canonicalId);
            $parentPath = $this->path($model);
            return $slug !== null && $parentPath !== null ? $parentPath . $slug . '/' : null;
        }
        if ($this->isCanonicalClockType($entity)) {
            $persistedPath = $this->persistedPath($entity);
            if ($persistedPath !== null) return $persistedPath;
            $stored = $this->persistedSlug($entity);
            $slug = $stored ?? $this->publicSlug($entity);
            $routeSlug = $stored !== null ? $slug : $this->clockTypeRouteSlug($slug);
            return $routeSlug === null || !$this->rootRouteAvailable($entity, $routeSlug) ? null : '/' . $routeSlug . '/';
        }
        $namespace = self::NAMESPACES[$entity->entityType] ?? null;
        $slug = $namespace === null ? null : $this->publicSlug($entity);
        return $namespace === null || $slug === null ? null : '/' . $namespace . '/' . $slug . '/';
    }

    public function archivePath(string $type): ?string
    {
        if ($type === 'brand') return '/thuong-hieu/';
        if ($type === 'model') return '/mau/';
        if ($type === 'variant') return null;
        $namespace = self::NAMESPACES[$type] ?? null;
        return $namespace === null ? null : '/' . $namespace . '/';
    }

    public function archivePathForProfile(string $profileKey): ?string
    {
        $definition = (new EntityProfileRegistry())->get($profileKey);
        if (!$definition instanceof EntityProfileDefinition) return null;
        $path = trim((string) ($definition->archiveNavigationIntent['archive_path'] ?? ''), " /");
        return $path === '' ? null : '/' . $path . '/';
    }

    public static function existingSemanticPath(string $type, string $id): ?string
    {
        if (!UuidCodec::isValid($id)) return null;
        return match ($type) {
            'media', 'knowledge', 'video' => null,
            default => null,
        };
    }

    public static function videoPath(string $title, string $externalId): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $externalId)) return null;
        $slug = self::slug($title);
        return $slug !== '' ? '/video/' . $slug . '/' : null;
    }

    /** @param list<string> $segments */
    public function resolve(string $type, array $segments): ?AuthorityEntity
    {
        if (!$this->types->has($type) || $segments === []) return null;
        $slugs = array_values(array_filter(array_map(static fn (mixed $value): string => self::slug((string) $value), $segments), static fn (string $value): bool => $value !== ''));
        if (count($slugs) !== count($segments)) return null;
        if ($type === 'brand' && count($slugs) === 1) return $this->unique($type, $slugs[0]);
        if ($type === 'model' && count($slugs) === 2) {
            $brand = $this->unique('brand', $slugs[0]);
            return $brand ? $this->uniqueChild('model', $slugs[1], $brand->canonicalId) : null;
        }
        if ($type === 'variant' && count($slugs) === 3) {
            $brand = $this->unique('brand', $slugs[0]);
            $model = $brand ? $this->uniqueChild('model', $slugs[1], $brand->canonicalId) : null;
            return $model ? $this->uniqueChild('variant', $slugs[2], $model->canonicalId) : null;
        }
        // The semantic type is supplied by the route owner; the slug never
        // infers it. A one-segment Classification resolution is retained for
        // persisted pre-namespace Clock-Type identities, while new derived
        // identities use the profile prefix above.
        if ($type === 'classification' && count($slugs) === 1) return $this->uniqueClockType($slugs[0]);
        if (isset(self::NAMESPACES[$type], $slugs[1]) && count($slugs) === 2 && $slugs[0] === self::NAMESPACES[$type]) return $this->unique($type, $slugs[1]);
        return null;
    }

    public static function slug(string $value): string
    {
        return CanonicalPublicSlugPolicy::normalize($value);
    }

    /** @return list<string> */
    public static function reservedRoots(): array { return self::RESERVED_ROOTS; }
    public static function namespaceFor(string $type): ?string { return self::NAMESPACES[$type] ?? null; }

    public static function routePrefixForProfile(string $profileKey): ?string
    {
        $definition = (new EntityProfileRegistry())->get($profileKey);
        if (!$definition instanceof EntityProfileDefinition) return null;
        $prefix = trim((string) ($definition->rootDetailRouteIntent['route_prefix'] ?? ''), " /\t\n\r\0\x0B");
        return $prefix === '' ? null : $prefix;
    }

    /** @return list<string> */
    public static function routeSegments(string $type, string $slug): array
    {
        $slug = trim($slug);
        $clockPrefix = self::routePrefixForProfile('clock_type');
        if ($type === 'classification' && $clockPrefix !== null && str_starts_with($slug, $clockPrefix)) return [$slug];
        $namespace = self::namespaceFor($type);
        return $namespace === null ? [$slug] : [$namespace, $slug];
    }

    private function nativeRootExists(string $slug): bool
    {
        if ($this->nativeRootExists !== null) return (bool) ($this->nativeRootExists)($slug);
        if (!function_exists('get_posts')) return false;
        if (function_exists('get_page_by_path')) {
            $page = get_page_by_path($slug, OBJECT, 'page');
            if ($page instanceof \WP_Post && function_exists('is_post_publicly_viewable') && is_post_publicly_viewable($page)) return true;
        }
        foreach (get_post_types(['publicly_queryable' => true], 'names') as $postType) {
            if ($postType === 'page') continue;
            $posts = get_posts(['name' => $slug, 'post_type' => $postType, 'post_status' => 'publish', 'numberposts' => 1, 'no_found_rows' => true, 'fields' => 'ids']);
            if ($posts !== []) return true;
        }
        return false;
    }

    private function unique(string $type, string $slug): ?AuthorityEntity
    {
        $matches = array_values(array_filter($this->entitiesByType($type), fn (AuthorityEntity $item): bool => $item->active() && $this->publicSlug($item) === $slug));
        return count($matches) === 1 ? $matches[0] : null;
    }

    private function uniqueClockType(string $slug): ?AuthorityEntity
    {
        $matches = array_values(array_filter($this->entitiesByType('classification'), fn (AuthorityEntity $item): bool => $item->active() && $this->isCanonicalClockType($item) && $this->routeSlugForEntity($item) === $slug));
        return count($matches) === 1 ? $matches[0] : null;
    }

    private function uniqueChild(string $type, string $slug, string $parentId): ?AuthorityEntity
    {
        $matches = array_values(array_filter($this->entitiesByType($type), fn (AuthorityEntity $item): bool => $item->active() && $this->parentForRoute($item) === $parentId && $this->publicSlug($item, $parentId) === $slug));
        return count($matches) === 1 ? $matches[0] : null;
    }

    private function publicSlug(AuthorityEntity $entity, ?string $parentId = null): ?string
    {
        $stored = $this->persistedSlug($entity);
        if ($stored !== null) return $stored;
        foreach ($this->candidateSlugs($entity) as $candidate) {
            if ($this->candidateAvailable($entity, $candidate, $parentId)) return $candidate;
        }
        return null;
    }

    private function persistedSlug(AuthorityEntity $entity): ?string
    {
        $identity = $this->persistedIdentity($entity);
        $stored = is_array($identity) ? trim((string) ($identity['current_slug'] ?? '')) : '';
        return $stored !== '' && CanonicalPublicSlugPolicy::isCanonical($stored) ? $stored : null;
    }

    private function persistedPath(AuthorityEntity $entity): ?string
    {
        $identity = $this->persistedIdentity($entity);
        $path = is_array($identity) ? trim((string) ($identity['current_path'] ?? '')) : '';
        return preg_match('#^/[a-z0-9]+(?:[/-][a-z0-9]+)*/$#', $path) === 1 ? $path : null;
    }

    /** @return array<string,mixed>|null */
    private function persistedIdentity(AuthorityEntity $entity): ?array
    {
        $repository = $this->publicIdentities ?? PublicIdentityReadRegistry::repository();
        if ($repository === null) return null;
        $key = $entity->entityType . ':' . $entity->canonicalId;
        if ($this->readMemo !== null && array_key_exists($key, $this->readMemo['identities'])) {
            return $this->readMemo['identities'][$key];
        }
        try {
            $identity = $repository->findCurrentByOwner('authority', $entity->canonicalId, $entity->entityType);
            if ($this->readMemo !== null) $this->readMemo['identities'][$key] = $identity;
            return $identity;
        } catch (\Throwable) {
            // Demo compatibility fallback only; semantic identity is never changed.
        }
        return null;
    }

    private function candidateAvailable(AuthorityEntity $entity, string $candidate, ?string $parentId): bool
    {
        foreach ($this->entitiesByType($entity->entityType) as $other) {
            if (!$other->active() || $other->canonicalId === $entity->canonicalId) continue;
            if ($parentId !== null && $this->parentForRoute($other) !== $parentId) continue;
            if (in_array($candidate, $this->candidateSlugs($other), true)) return false;
        }
        return true;
    }

    /** @return list<string> */
    private function candidateSlugs(AuthorityEntity $entity): array
    {
        $name = $entity->canonicalName;
        if ($this->isCanonicalClockType($entity)) {
            $definition = (new EntityProfileRegistry())->get('clock_type');
            $prefix = is_object($definition) ? (string) ($definition->rootDetailRouteIntent['strip_lexical_prefix'] ?? '') : '';
            if ($prefix !== '' && str_starts_with($name, $prefix)) $name = substr($name, strlen($prefix));
        }
        return CanonicalPublicSlugPolicy::candidates($name, $this->meaningfulCollisionValues($entity));
    }

    private function isCanonicalClockType(AuthorityEntity $entity): bool
    {
        if ($entity->entityType !== 'classification') return false;
        $resolution = ($this->profiles ??= new EntityProfileResolver())->resolveProfile($entity);
        return $resolution->profileKey === 'clock_type' && $resolution->status === 'RESOLVED';
    }

    private function clockTypeRouteSlug(?string $slug): ?string
    {
        if ($slug === null || $slug === '') return null;
        $prefix = self::routePrefixForProfile('clock_type');
        return $prefix === null || str_starts_with($slug, $prefix) ? $slug : $prefix . $slug;
    }

    private function routeSlugForEntity(AuthorityEntity $entity): ?string
    {
        if ($entity->entityType === 'brand') return $this->publicSlug($entity);
        if (!$this->isCanonicalClockType($entity)) return null;
        $stored = $this->persistedSlug($entity);
        return $stored ?? $this->clockTypeRouteSlug($this->publicSlug($entity));
    }

    private function rootRouteAvailable(AuthorityEntity $entity, string $slug): bool
    {
        if ($slug === '' || in_array($slug, self::RESERVED_ROOTS, true) || $this->nativeRootExists($slug)) return false;
        foreach (['brand', 'classification'] as $type) {
            foreach ($this->entitiesByType($type) as $other) {
                if (!$other->active() || $other->canonicalId === $entity->canonicalId) continue;
                if ($this->routeSlugForEntity($other) === $slug) return false;
            }
        }
        return true;
    }

    /** @return list<string> */
    private function meaningfulCollisionValues(AuthorityEntity $entity): array
    {
        $fields = match ($entity->entityType) {
            'brand' => ['founded_year', 'country'],
            'model' => ['launch_year'],
            'variant' => ['reference'],
            'movement' => ['caliber', 'manufacturer'],
            'music' => ['release_year', 'artist', 'album'],
            'component' => ['kind', 'manufacturer'],
            'classification' => ['family'],
            'specimen' => ['serial_number', 'acquired_at'],
            'product' => ['vendor', 'listing_title'],
            default => [],
        };
        $values = [];
        foreach ($fields as $field) {
            $value = $entity->payload[$field] ?? null;
            if (!is_scalar($value)) continue;
            $value = trim((string) $value);
            if ($value !== '') $values[] = $value;
        }
        return $values;
    }

    private function parent(AuthorityEntity $entity, string $field, string $type): ?AuthorityEntity
    {
        $id = (string) ($entity->payload[$field] ?? '');
        return UuidCodec::isValid($id) ? (($parent = $this->authority->findByCanonicalId($id)) && $parent->entityType === $type && $parent->active() ? $parent : null) : null;
    }

    private function context(AuthorityEntity $entity): ?\NHK\Core\Application\Graph\StructuralContext
    {
        if ($this->contexts === null) return null;
        return $entity->entityType === 'model' ? $this->contexts->forModel($entity->canonicalId) : $this->contexts->forVariant($entity->canonicalId);
    }

    private function parentForRoute(AuthorityEntity $entity): ?string
    {
        $context = $this->context($entity);
        if ($context !== null) return $entity->entityType === 'model' ? $context->brandId : $context->modelId;
        return (string) ($entity->payload[$entity->entityType === 'model' ? 'brand_uuid' : 'model_uuid'] ?? '') ?: null;
    }
}
