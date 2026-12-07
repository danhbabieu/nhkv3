<?php
declare(strict_types=1);

namespace NHK\Core\Application\Dictionary;

use NHK\Core\Application\Semantic\StructuredInterpretationPacket;
use NHK\Core\Domain\Dictionary\DictionaryResolution;

/** Read-only Dictionary planning over the shared structured packet. */
final class DictionarySeedPlanner
{
    public function __construct(private DictionaryResolver $resolver) {}

    /** @param StructuredInterpretationPacket|array<string,mixed> $packet @param array<string,mixed> $options @return array<string,mixed> */
    public function plan(StructuredInterpretationPacket|array $packet, array $options = []): array
    {
        $value = $packet instanceof StructuredInterpretationPacket ? $packet->toArray() : $packet;
        $sourceContext = is_array($value['source_context'] ?? null) ? $value['source_context'] : [];
        $sourceFamily = trim((string) ($options['source_family'] ?? $sourceContext['source_identifier'] ?? $sourceContext['source_kind'] ?? 'unknown')) ?: 'unknown';
        $context = is_array($options['context'] ?? null) ? $options['context'] : [];
        $lookupBudget = isset($options['max_lookup_cost']) ? max(1, min(128, (int) $options['max_lookup_cost'])) : null;
        $lookupCalls = 0;
        $maxSeeds = isset($options['max_seeds']) ? max(1, min(128, (int) $options['max_seeds'])) : null;
        $seedOffset = max(0, (int) ($options['seed_offset'] ?? 0));
        $uniqueSeeds = [];
        $seedGroups = [];
        foreach ((array) ($value['semantic_query_seeds'] ?? []) as $seed) {
            if (!is_array($seed)) continue;
            $category = strtoupper(trim((string) ($seed['category'] ?? 'LEXICAL_OBSERVATION')));
            if (array_key_exists('resolver_eligible', $seed) && $seed['resolver_eligible'] !== true && !in_array($category, ['EDITORIAL_SIGNAL', 'NOISE'], true)) continue;
            $normalized = trim((string) ($seed['normalized_form'] ?? ''));
            if ($normalized === '') continue;
            if (!isset($uniqueSeeds[$normalized])) $uniqueSeeds[$normalized] = $seed;
            $seedGroups[$normalized][] = $seed;
        }
        $orderedKeys = array_keys($uniqueSeeds);
        $selectedKeys = $maxSeeds === null
            ? array_slice($orderedKeys, $seedOffset)
            : array_slice($orderedKeys, $seedOffset, $maxSeeds);
        $truncatedSeeds = max(0, count($orderedKeys) - $seedOffset - count($selectedKeys));
        $items = [];
        $bounded = $truncatedSeeds > 0;

        foreach ($selectedKeys as $normalized) foreach ($seedGroups[$normalized] as $seed) {
            $category = strtoupper(trim((string) ($seed['category'] ?? 'LEXICAL_OBSERVATION')));
            if (!isset($items[$normalized])) {
                $items[$normalized] = [
                    'normalized_form' => $normalized,
                    'category' => $category,
                    'locale' => (string) ($seed['locale'] ?? $value['locale'] ?? 'vi-VN'),
                    'raw_forms' => [],
                    'source_families' => [],
                    'occurrences' => 0,
                    'classification' => null,
                    'resolution' => [],
                    'resolution_status' => 'UNRESOLVED',
                    'resolved_destination_type' => null,
                    'resolved_destination_id' => null,
                    'resolved_dictionary_concept_id' => null,
                    'ambiguity_count' => 0,
                    'suggested_action' => null,
                    'diagnostics' => [],
                ];
                $items[$normalized]['resolution'] = ['status' => 'UNRESOLVED', 'concept_id' => null, 'destination_ids' => []];
            }
            $raw = trim((string) ($seed['raw_span'] ?? $normalized));
            if ($raw !== '' && !in_array($raw, $items[$normalized]['raw_forms'], true)) $items[$normalized]['raw_forms'][] = $raw;
            if (!in_array($sourceFamily, $items[$normalized]['source_families'], true)) $items[$normalized]['source_families'][] = $sourceFamily;
            $items[$normalized]['occurrences'] += max(1, (int) ($seed['occurrences'] ?? 1));
            if ((array) ($seed['diagnostics'] ?? []) !== []) $items[$normalized]['diagnostics'] = array_values(array_unique(array_merge($items[$normalized]['diagnostics'], array_map('strval', (array) $seed['diagnostics']))));
        }

        $resolvedOwners = [];
        $prefixOwners = [];
        foreach ($items as &$item) {
            if ($item['category'] === 'EDITORIAL_SIGNAL') {
                $item['classification'] = 'EDITORIAL_ONLY';
                $item['suggested_action'] = 'SUPPRESS_EDITORIAL';
                continue;
            }
            if ($item['category'] === 'NOISE') {
                $item['classification'] = 'NOISE';
                $item['suggested_action'] = 'SUPPRESS_NOISE';
                continue;
            }
            if ($lookupBudget !== null && $lookupCalls >= $lookupBudget) {
                $drop = false;
                foreach (array_keys($items) as $key) {
                    if ($key === $item['normalized_form']) $drop = true;
                    if ($drop) unset($items[$key]);
                }
                break;
            }
            $resolutionContext = $context + ['source_locale' => $item['locale']];
            $resolution = $this->resolver->resolve((string) ($item['raw_forms'][0] ?? $item['normalized_form']), $resolutionContext);
            $lookupCalls++;
            $fallbackStatus = null;
            if ($resolution->status === DictionaryResolution::UNKNOWN) {
                $variants = $this->lookupVariants($seedGroups[$item['normalized_form']] ?? []);
                if ($variants !== [] && $lookupBudget !== null && $lookupCalls >= $lookupBudget) {
                    $drop = false;
                    foreach (array_keys($items) as $key) {
                        if ($key === $item['normalized_form']) $drop = true;
                        if ($drop) unset($items[$key]);
                    }
                    break;
                }
                foreach ($variants as $variant) {
                    if ($lookupBudget !== null && $lookupCalls >= $lookupBudget) break;
                    $fallback = $this->resolver->resolve($variant, $resolutionContext);
                    $lookupCalls++;
                    if ($fallback->status === DictionaryResolution::UNKNOWN) continue;
                    $fallbackStatus = $fallback->status;
                    if (in_array($fallback->status, [DictionaryResolution::RESOLVED, DictionaryResolution::AMBIGUOUS], true)) $resolution = $fallback;
                    if ($fallback->status === DictionaryResolution::RESOLVED) $item['diagnostics'][] = 'STRUCTURAL_VARIANT_REUSED';
                    if ($fallback->status === DictionaryResolution::AMBIGUOUS) $item['diagnostics'][] = 'DICTIONARY_STRUCTURAL_VARIANT_AMBIGUOUS';
                    if ($fallback->status === DictionaryResolution::SUPPRESSED) $item['diagnostics'][] = 'DICTIONARY_STRUCTURAL_VARIANT_SUPPRESSED';
                    break;
                }
            }
            $item['resolution'] = [
                'status' => $resolution->status,
                'concept_id' => $resolution->status === DictionaryResolution::RESOLVED ? $resolution->conceptId : null,
                'preferred_label' => $resolution->status === DictionaryResolution::RESOLVED ? $resolution->preferredLabel : null,
                'destination_type' => $resolution->status === DictionaryResolution::RESOLVED ? $resolution->destinationType : null,
                'destination_id' => $resolution->status === DictionaryResolution::RESOLVED ? $resolution->destinationId : null,
                'destination_ids' => $resolution->status === DictionaryResolution::RESOLVED && $resolution->destinationId !== null ? [$resolution->destinationId] : [],
            ];
            $item['resolution_status'] = $resolution->status;
            $item['resolved_destination_type'] = $resolution->destinationType;
            $item['resolved_destination_id'] = $resolution->destinationId;
            $item['resolved_dictionary_concept_id'] = $resolution->conceptId;
            $item['ambiguity_count'] = $resolution->status === DictionaryResolution::AMBIGUOUS ? count($resolution->candidates) : 0;
            if ($resolution->status === DictionaryResolution::RESOLVED && $resolution->destinationId !== null) {
                $resolvedOwners[$resolution->destinationId] = true;
            } elseif ($resolution->status === DictionaryResolution::UNKNOWN && $resolution->candidates !== []) {
                $prefixOwners[$item['normalized_form']] = array_column($resolution->candidates, 'destination_id');
                if ($prefixOwners[$item['normalized_form']] === []) {
                    $prefixOwners[$item['normalized_form']] = array_column($resolution->candidates, 'id');
                }
            }
            $item['classification'] = match ($resolution->status) {
                DictionaryResolution::RESOLVED => $this->normalize((string) ($resolution->preferredLabel ?? '')) !== '' && $this->normalize((string) ($resolution->preferredLabel ?? '')) !== $item['normalized_form'] ? 'ALIAS_TO_EXISTING' : 'RESOLVED_EXISTING',
                DictionaryResolution::AMBIGUOUS => 'AMBIGUOUS',
                DictionaryResolution::SUPPRESSED => 'SUPPRESSED',
                default => 'NEW_LEXICAL_CANDIDATE',
            };
            $item['suggested_action'] = match ($item['classification']) {
                'RESOLVED_EXISTING' => 'REUSE_EXISTING',
                'ALIAS_TO_EXISTING' => 'ADD_ALIAS_CANDIDATE',
                'AMBIGUOUS' => 'REVIEW_AMBIGUITY',
                'SUPPRESSED' => 'SUPPRESS_NOISE',
                default => 'NEW_CONCEPT_CANDIDATE',
            };
            if ($resolution->status === DictionaryResolution::AMBIGUOUS) $item['diagnostics'][] = 'AMBIGUOUS_CANONICAL_OWNER';
            $item['diagnostics'] = array_values(array_unique($item['diagnostics']));
        }
        unset($item);

        // If the full identifier already has an owner in the same source,
        // avoid treating its incomplete name fragment as a new concept.
        foreach ($prefixOwners as $normalized => $ids) {
            if (array_intersect_key($resolvedOwners, array_fill_keys($ids, true)) === []) continue;
            $items[$normalized]['classification'] = 'CONTEXT_REVIEW_REQUIRED';
            $items[$normalized]['suggested_action'] = 'REVIEW_SCOPE';
            $items[$normalized]['diagnostics'][] = 'PARTIAL_CANONICAL_NAME_IN_SAME_SOURCE';
        }

        $rows = array_values($items);
        $budgetTruncated = $lookupBudget !== null && $lookupCalls >= $lookupBudget && count($rows) < count($selectedKeys)
            ? count($selectedKeys) - count($rows)
            : 0;
        $bounded = $bounded || $budgetTruncated > 0;
        $aggregate = ['total' => count($rows), 'counts_by_classification' => []];
        foreach ($rows as $row) $aggregate['counts_by_classification'][$row['classification']] = ($aggregate['counts_by_classification'][$row['classification']] ?? 0) + 1;
        ksort($aggregate['counts_by_classification']);
        $diagnostics = ['deduplication' => 'normalized_form', 'source_family' => $sourceFamily, 'resolver_lookup_count' => $lookupCalls];
        if ($bounded) {
            $diagnostics['bounded_seed_limit'] = $maxSeeds;
            $diagnostics['truncated_seed_count'] = $truncatedSeeds + $budgetTruncated;
            if (isset($options['max_lookup_cost'])) $diagnostics['bounded_lookup_cost'] = $lookupBudget;
            if ($budgetTruncated > 0) $diagnostics['budget_exhausted'] = true;
        }
        if ($seedOffset > 0 || $maxSeeds !== null || $lookupBudget !== null) {
            $diagnostics['seed_offset'] = $seedOffset;
            $diagnostics['processed_seed_count'] = count($rows);
            $diagnostics['total_unique_seed_count'] = count($orderedKeys);
            $hasMore = count($rows) < count($selectedKeys) || $truncatedSeeds > 0 || $budgetTruncated > 0;
            $diagnostics['has_more_seeds'] = $hasMore;
            $diagnostics['next_seed_offset'] = $hasMore ? $seedOffset + count($rows) : null;
        }
        return ['status' => 'READ_ONLY_PLAN', 'read_only' => true, 'mutated' => false, 'items' => $rows, 'aggregate' => $aggregate, 'diagnostics' => $diagnostics];
    }

    /** @param list<array<string,mixed>> $seeds @return list<string> */
    private function lookupVariants(array $seeds): array
    {
        $variants = [];
        foreach ($seeds as $seed) {
            if (strtoupper(trim((string) ($seed['category'] ?? ''))) !== 'CONFIGURATION' || ($seed['resolver_eligible'] ?? true) !== true) continue;
            foreach ((array) ($seed['lookup_variants'] ?? []) as $variant) {
                $variant = trim((string) $variant);
                if ($variant !== '' && !in_array($variant, $variants, true)) $variants[] = $variant;
            }
        }
        return array_slice($variants, 0, 1);
    }

    private function normalize(string $value): string
    {
        $value = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
        return preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);
    }
}
