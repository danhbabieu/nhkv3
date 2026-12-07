<?php
declare(strict_types=1);

namespace NHK\Core\Application\Semantic;

use NHK\Core\Contracts\Authority\AuthorityRepository;
use NHK\Core\Domain\Authority\{AuthorityEntity, EntityTypeRegistry};
use NHK\Core\Shared\Uuid\UuidCodec;

/** Read-only Capture subject resolver using the registered identity order. */
final class CanonicalAuthoritySubjectResolver
{
    public const IDENTIFIER_PREFIX_MATCH = 'exact_canonical_prefix';

    public function __construct(private AuthorityRepository $authority, private EntityTypeRegistry $types) {}

    /** @return list<array<string,mixed>> */
    public function __invoke(string $hint): array
    {
        return $this->resolve($hint);
    }

    /** @return list<array<string,mixed>> */
    public function resolve(string $hint): array
    {
        $hint = trim($hint);
        if ($hint === '') return [];

        if (UuidCodec::isValid($hint)) {
            $entity = $this->authority->findByCanonicalId($hint);
            return $entity instanceof AuthorityEntity && $entity->active() ? [$this->packet($entity, 'uuid_exact')] : [];
        }

        $stableMatches = [];
        foreach ($this->types->all() as $definition) {
            $entity = $this->authority->findByStableKey($definition->type, $hint);
            if ($entity instanceof AuthorityEntity && $entity->active()) $stableMatches[$entity->canonicalId] = $this->packet($entity, 'stable_key_exact');
        }
        if ($stableMatches !== []) return array_values($stableMatches);

        $needle = $this->normalize($hint);
        if ($needle === '') return [];
        $matches = [];
        foreach ($this->types->all() as $definition) foreach ($this->authority->listByType($definition->type) as $entity) {
            $match = $this->matchName($entity, $needle);
            if ($match !== null) $matches[$entity->canonicalId] = $this->packet($entity, $match);
        }
        return array_values($matches);
    }

    /** @param list<string> $hints @return list<array<string,mixed>> */
    public function resolveComposite(array $hints): array
    {
        $hints = array_values(array_unique(array_filter(array_map(fn (mixed $hint): string => $this->normalize((string) $hint), $hints))));
        if ($hints === []) return [];
        $matches = [];
        foreach ($this->types->all() as $definition) foreach ($this->authority->listByType($definition->type) as $entity) {
            if (!$entity instanceof AuthorityEntity || !$entity->active()) continue;
            $fields = [$this->normalize($entity->canonicalName), $this->normalize($entity->stableKey)];
            foreach ((array) ($entity->payload['aliases'] ?? []) as $alias) if (is_string($alias)) $fields[] = $this->normalize($alias);
            foreach (['reference', 'designation'] as $field) if (trim((string) ($entity->payload[$field] ?? '')) !== '') $fields[] = $this->normalize((string) $entity->payload[$field]);
            $valid = true;
            foreach ($hints as $hint) { $found = false; foreach ($fields as $field) if ($field !== '' && ($field === $hint || str_contains($field, $hint))) { $found = true; break; } if (!$found) { $valid = false; break; } }
            if ($valid) {
                $combined = $this->normalize(implode(' ', $hints));
                // Composite exactness belongs to canonical identity fields;
                // an alias remains weaker evidence than the canonical name.
                $exact = $combined !== '' && in_array($combined, [
                    $this->normalize($entity->canonicalName),
                    $this->normalize($entity->stableKey),
                ], true);
                $matches[$entity->canonicalId] = $this->packet($entity, $exact ? 'composite_exact_identity' : 'composite_expanded_match');
            }
        }
        return array_values($matches);
    }

    /** @return list<array<string,mixed>> */
    public function resolveForType(string $type, array $query): array
    {
        if (!$this->types->has($type)) return [];
        $explicit = trim((string) ($query['canonical_uuid'] ?? $query['id'] ?? $query['uuid'] ?? ''));
        if ($explicit !== '') {
            if (!UuidCodec::isValid($explicit)) return [];
            $entity = $this->authority->findByCanonicalId($explicit);
            return $entity instanceof AuthorityEntity && $entity->entityType === $type && $entity->active() ? [$this->packet($entity, 'uuid_exact')] : [];
        }
        $stableKey = trim((string) ($query['stable_key'] ?? ''));
        if ($stableKey !== '') {
            $entity = $this->authority->findByStableKey($type, $stableKey);
            if ($entity instanceof AuthorityEntity && $entity->active()) return [$this->packet($entity, 'stable_key_exact')];
        }
        return $this->resolveTypedName($type, (string) ($query['name'] ?? $query['value'] ?? ''));
    }

    private function hasAlias(AuthorityEntity $entity, string $needle): bool
    {
        foreach ((array) ($entity->payload['aliases'] ?? []) as $alias) if (is_string($alias) && $this->normalize($alias) === $needle) return true;
        return false;
    }

    /** @return list<array<string,mixed>> */
    private function resolveTypedName(string $type, string $hint): array
    {
        $needle = $this->normalize($hint);
        if ($needle === '') return [];
        $matches = [];
        foreach ($this->authority->listByType($type) as $entity) {
            $match = $this->matchName($entity, $needle);
            if ($match !== null) $matches[$entity->canonicalId] = $this->packet($entity, $match);
        }
        return array_values($matches);
    }

    private function matchName(AuthorityEntity $entity, string $needle): ?string
    {
        if ($this->normalize($entity->canonicalName) === $needle) return 'exact_canonical_name';
        if ($this->hasAlias($entity, $needle)) return 'exact_alias';

        // A bounded identifier suffix may identify a canonical owner only
        // after the canonical record/name boundary confirms it. This is
        // discovery-safe: generic fuzzy search is not promoted to identity,
        // and multiple suffix owners remain ambiguous to the caller.
        $canonicalName = $this->normalize($entity->canonicalName);
        $reference = $this->normalize((string) ($entity->payload['reference'] ?? ''));
        if ($reference !== '' && $reference === $needle) return $entity->entityType === 'variant' ? 'exact_variant_reference' : 'exact_identifier_reference';
        if ($this->isBoundedIdentifier($needle) && $this->matchesIdentifierSuffix($canonicalName, $needle)) {
            return $entity->entityType === 'variant' && str_contains($needle, '/') ? 'exact_variant_name_reference' : 'exact_identifier_suffix';
        }
        if ($this->matchesCanonicalPrefixWithIdentifier($canonicalName, $needle)) return self::IDENTIFIER_PREFIX_MATCH;
        $phoneticNeedle = $this->phoneticNormalize($needle);
        $phoneticName = $this->phoneticNormalize($canonicalName);
        if ($phoneticNeedle !== $needle && $this->isBoundedIdentifier($phoneticNeedle) && $this->matchesIdentifierSuffix($phoneticName, $phoneticNeedle)) return 'phonetic_identifier_suffix';

        return null;
    }

    /** @return array<string,mixed> */
    private function packet(AuthorityEntity $entity, string $match): array
    {
        $parentIds = [];
        foreach (['brand_uuid', 'model_uuid', 'parent_uuid', 'brand_id', 'model_id', 'parent_id'] as $key) {
            $value = trim((string) ($entity->payload[$key] ?? ''));
            if ($value !== '' && UuidCodec::isValid($value)) $parentIds[] = $value;
        }

        return [
            'id' => $entity->canonicalId,
            'type' => $entity->entityType,
            'stable_key' => $entity->stableKey,
            'name' => $entity->canonicalName,
            'revision' => $entity->revision,
            'match' => $match,
            'match_class' => match ($match) {
                'uuid_exact' => 'EXACT_CANONICAL_IDENTITY',
                'stable_key_exact' => 'EXACT_STABLE_KEY',
                'exact_canonical_name' => 'EXACT_CANONICAL_NAME',
                'exact_alias', 'exact_identifier_reference', 'exact_identifier_suffix', 'exact_variant_reference', 'exact_variant_name_reference', self::IDENTIFIER_PREFIX_MATCH, 'phonetic_identifier_suffix' => 'EXACT_NORMALIZED_NAME_OR_ALIAS',
                'composite_exact_identity' => 'EXACT_COMPOSITE_IDENTITY',
                'composite_expanded_match' => 'PARTIAL_OR_EXPANDED_MATCH',
                default => 'STRUCTURAL_COMPATIBLE_CONTEXT',
            },
            'compatibility' => [
                'parent_ids' => array_values(array_unique($parentIds)),
                'family' => trim((string) ($entity->payload['family'] ?? $entity->payload['classification_family'] ?? '')),
            ],
        ];
    }

    private function normalize(string $value): string
    {
        $value = trim($value);
        $value = str_replace(['⁄', '∕'], '/', $value);
        $value = preg_replace('/\s*\/\s*/u', '/', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        return function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
    }

    private function isBoundedIdentifier(string $value): bool
    {
        return preg_match('/\d/u', $value) === 1 && preg_match('/^[\p{L}\p{N}][\p{L}\p{N} .\/-]*$/u', $value) === 1;
    }

    private function matchesIdentifierSuffix(string $canonicalName, string $needle): bool
    {
        $nameTokens = preg_split('/\s+/u', $canonicalName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $needleTokens = preg_split('/\s+/u', $needle, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($nameTokens === [] || $needleTokens === [] || end($nameTokens) !== end($needleTokens)) return false;
        $cursor = 0;
        foreach ($needleTokens as $needleToken) {
            $found = false;
            while ($cursor < count($nameTokens)) {
                if ($nameTokens[$cursor] === $needleToken) { $found = true; $cursor++; break; }
                $cursor++;
            }
            if (!$found) return false;
        }
        return true;
    }

    private function phoneticNormalize(string $value): string
    {
        if (function_exists('transliterator_transliterate')) {
            $value = (string) transliterator_transliterate('Any-Latin; Latin-ASCII', $value);
        } elseif (function_exists('iconv')) {
            $value = (string) (iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) ?: $value);
        }
        return $this->normalize($value);
    }

    private function matchesCanonicalPrefixWithIdentifier(string $canonicalName, string $needle): bool
    {
        if ($needle === '' || !str_starts_with($canonicalName, $needle . ' ')) return false;
        $remainder = trim(substr($canonicalName, strlen($needle)));
        return $this->isBoundedIdentifier($remainder);
    }
}
