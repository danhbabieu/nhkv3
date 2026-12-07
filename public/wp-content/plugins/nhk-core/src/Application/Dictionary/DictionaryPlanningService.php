<?php
declare(strict_types=1);

namespace NHK\Core\Application\Dictionary;

use NHK\Core\Contracts\Dictionary\{DictionaryCandidateRepository, DictionaryMentionRepository};
use NHK\Core\Domain\Dictionary\{DictionaryCandidate, DictionaryCandidateState, DictionaryMention, DictionaryResolution};
use NHK\Core\Shared\Uuid\UuidCodec;
use NHK\Core\Application\Semantic\{StructuredSemanticInterpreter, UniversalInputEnvelope};

final class DictionaryPlanningService
{
    public function __construct(
        private DictionaryTermDetector $detector,
        private DictionaryResolver $resolver,
        private DictionaryCandidateRepository $candidates,
        private DictionaryMentionRepository $mentions,
        private DictionaryLinkPlanner $links,
        private $idGenerator = null,
        ?StructuredSemanticInterpreter $interpreter = null,
    ) { $this->interpreter = $interpreter ?? new StructuredSemanticInterpreter($detector); }

    private StructuredSemanticInterpreter $interpreter;

    public function preview(string $text, string $sourceKind, string $sourceId, array $context = [], array $hints = [], array $approvedLabels = []): array
    {
        return $this->run($text, $sourceKind, $sourceId, $context, $hints, $approvedLabels, false);
    }

    public function plan(string $text, string $sourceKind, string $sourceId, array $context = [], array $hints = [], array $approvedLabels = []): array
    {
        if (trim($sourceId) === '') throw new \InvalidArgumentException('DICTIONARY_SOURCE_ID_REQUIRED');
        return $this->run($text, $sourceKind, $sourceId, $context, $hints, $approvedLabels, true);
    }

    private function run(string $text, string $sourceKind, string $sourceId, array $context, array $hints, array $approvedLabels, bool $persist): array
    {
        $resolved = [];
        $ambiguous = [];
        $candidateTerms = [];
        $warnings = [];
        $linkItems = [];
        $lexicalContext = $this->lexicalContext($context);
        $contextHash = $this->hash($lexicalContext);

        $packet = $this->interpreter->interpret(UniversalInputEnvelope::fromArray([
            'input_type' => $sourceKind,
            'source_identity' => ['source_id' => $sourceId],
            'text' => $text,
            'metadata' => ['approved_labels' => $approvedLabels, 'lexical_hints' => $hints] + $context,
        ]))->toArray();
        $lookupVariantsByTerm = [];
        foreach ((array) ($packet['semantic_query_seeds'] ?? []) as $seed) {
            if (!is_array($seed)) continue;
            $normalized = $this->normalize((string) ($seed['normalized_form'] ?? ''));
            if ($normalized === '' || strtoupper((string) ($seed['category'] ?? '')) !== 'CONFIGURATION' || ($seed['resolver_eligible'] ?? true) !== true) continue;
            foreach (array_slice((array) ($seed['lookup_variants'] ?? []), 0, 1) as $variant) {
                $variant = $this->normalize((string) $variant);
                if ($variant !== '') $lookupVariantsByTerm[$normalized][] = $variant;
            }
            if (isset($lookupVariantsByTerm[$normalized])) $lookupVariantsByTerm[$normalized] = array_values(array_unique($lookupVariantsByTerm[$normalized]));
        }
        foreach ($this->legacyPlanningObservations((array) ($packet['lexical_spans'] ?? []), $hints, $approvedLabels) as $observation) {
            $observedNormalized = $this->normalize((string) ($observation['normalized_term'] ?? $observation['term']));
            $resolution = $this->resolver->resolve((string) $observation['term'], $lexicalContext);
            $fallbackStatus = null;
            if ($resolution->status === DictionaryResolution::UNKNOWN && ($observation['origin'] ?? '') === 'STRUCTURAL_CONFIGURATION') {
                foreach ($lookupVariantsByTerm[$this->normalize((string) ($observation['normalized_term'] ?? ''))] ?? [] as $variant) {
                    $fallback = $this->resolver->resolve($variant, $lexicalContext);
                    if ($fallback->status === DictionaryResolution::UNKNOWN) continue;
                    $fallbackStatus = $fallback->status;
                    if (in_array($fallback->status, [DictionaryResolution::RESOLVED, DictionaryResolution::AMBIGUOUS], true)) $resolution = $fallback;
                    break;
                }
            }
            $conceptId = $resolution->conceptId;
            $mentionReplay = false;

            if ($persist) {
                $locator = $this->observedLocator($text, (string) $observation['term']);
                if ($locator === null) {
                    $warnings[] = 'DICTIONARY_OBSERVED_SPAN_UNVERIFIED';
                    continue;
                }
                $mention = new DictionaryMention(
                    $this->id(),
                    $this->fingerprint($sourceKind, $sourceId, $observedNormalized, $contextHash),
                    strtoupper(trim($sourceKind)),
                    trim($sourceId),
                    $observedNormalized,
                    $contextHash,
                    $conceptId,
                    $context + ['locator' => $locator],
                    (string) $observation['strength'],
                    gmdate('Y-m-d H:i:s'),
                );
                $storedMention = $this->mentions->upsert($mention);
                $mentionReplay = $storedMention->mentionId !== $mention->mentionId;
            }

            if ($resolution->status === DictionaryResolution::RESOLVED) {
                $row = [
                    'term' => $observation['term'],
                    'normalized_term' => $observedNormalized,
                    'concept_id' => $resolution->conceptId,
                    'preferred_label' => $resolution->preferredLabel,
                    'destination_type' => $resolution->destinationType,
                    'destination_id' => $resolution->destinationId,
                    'destination_url' => $resolution->destinationUrl,
                    'origin' => $observation['origin'],
                ];
                $resolved[] = $row;
                if (trim((string) $resolution->destinationUrl) !== '') {
                    $linkItems[] = [
                        'term' => $observation['term'],
                        'concept_id' => $resolution->conceptId ?: $resolution->destinationType . ':' . $resolution->destinationId,
                        'url' => $resolution->destinationUrl,
                    ];
                }
                continue;
            }

            if ($fallbackStatus === DictionaryResolution::SUPPRESSED) $warnings[] = 'DICTIONARY_STRUCTURAL_VARIANT_SUPPRESSED';
            if ($resolution->status === DictionaryResolution::SUPPRESSED || $this->candidates->suppressed($observedNormalized, $contextHash)) {
                $warnings[] = 'DICTIONARY_TERM_SUPPRESSED';
                continue;
            }

            if ($resolution->status === DictionaryResolution::AMBIGUOUS) {
                if ($fallbackStatus === DictionaryResolution::AMBIGUOUS) $warnings[] = 'DICTIONARY_STRUCTURAL_VARIANT_AMBIGUOUS';
                $row = [
                    'candidate_id' => null,
                    'term' => $observation['term'],
                    'normalized_term' => $observedNormalized,
                    'candidates' => $resolution->candidates,
                ];
                if ($persist && !$mentionReplay) {
                    $saved = $this->candidates->upsertObservation(new DictionaryCandidate(
                        $this->id(),
                        $observedNormalized,
                        $contextHash,
                        [(string) $observation['term']],
                        DictionaryCandidateState::AMBIGUOUS,
                        $lexicalContext,
                        [['kind' => 'RESOLUTION_CANDIDATES', 'candidates' => $resolution->candidates]],
                        1,
                        gmdate('Y-m-d H:i:s'),
                        gmdate('Y-m-d H:i:s'),
                        1,
                    ));
                    $row['candidate_id'] = $saved->candidateId;
                    $row['occurrences'] = $saved->occurrences;
                }
                $ambiguous[] = $row;
                continue;
            }

            if (!$persist) {
                $candidateTerms[] = [
                    'candidate_id' => null,
                    'term' => $observation['term'],
                    'normalized_term' => $observedNormalized,
                    'state' => DictionaryCandidateState::NEEDS_REVIEW,
                    'occurrences' => null,
                    'origin' => $observation['origin'],
                ];
                continue;
            }

            $candidate = new DictionaryCandidate(
                $this->id(),
                $observedNormalized,
                $contextHash,
                [(string) $observation['term']],
                DictionaryCandidateState::NEEDS_REVIEW,
                $lexicalContext,
                [],
                1,
                gmdate('Y-m-d H:i:s'),
                gmdate('Y-m-d H:i:s'),
                1,
            );
            if ($persist && $mentionReplay) {
                $candidateTerms[] = [
                    'candidate_id' => null,
                    'term' => $observation['term'],
                    'normalized_term' => $observedNormalized,
                    'state' => DictionaryCandidateState::NEEDS_REVIEW,
                    'occurrences' => null,
                    'origin' => $observation['origin'],
                    'replayed' => true,
                ];
                continue;
            }
            $saved = $this->candidates->upsertObservation($candidate);
            $candidateTerms[] = [
                'candidate_id' => $saved->candidateId,
                'term' => $observation['term'],
                'normalized_term' => $observedNormalized,
                'state' => $saved->state,
                'occurrences' => $saved->occurrences,
                'origin' => $observation['origin'],
            ];
        }

        return [
            'status' => 'AVAILABLE',
            'mode' => $persist ? 'PERSIST' : 'PREVIEW',
            'resolved_terms' => $resolved,
            'ambiguous_terms' => $ambiguous,
            'candidate_terms' => $candidateTerms,
            'internal_link_candidates' => $this->links->plan($text, $linkItems),
            'natural_owner_command' => $packet['dictionary_owner_command'] ?? null,
            'natural_owner_commands' => $packet['dictionary_owner_commands'] ?? [],
            'semantic_assertions' => $packet['semantic_assertions'] ?? [],
            'warnings' => array_values(array_unique($warnings)),
            'blocking' => false,
        ];
    }

    /** Keep the legacy mutation-compatible planner bounded to explicit lexical context. */
    private function legacyPlanningObservations(array $observations, array $hints, array $approvedLabels): array
    {
        $labels = array_values(array_filter(array_map(fn (mixed $value): string => $this->normalize((string) $value), array_merge($hints, $approvedLabels))));
        return array_values(array_filter($observations, static function (mixed $observation) use ($labels): bool {
            if (!is_array($observation)) return false;
            if (($observation['resolver_eligible'] ?? true) !== true) return false;
            if ($labels === []) return true;
            if (!is_array($observation) || ($observation['origin'] ?? '') !== 'DOMAIN_PHRASE') return true;
            $term = (string) ($observation['normalized_term'] ?? '');
            foreach ($labels as $label) if ($term === $label || str_contains($term, $label) || str_contains($label, $term)) return true;
            return false;
        }));
    }

    private function normalize(string $value): string
    {
        $value = function_exists('mb_strtolower') ? mb_strtolower(trim($value), 'UTF-8') : strtolower(trim($value));
        return preg_replace('/\s+/u', ' ', $value) ?? $value;
    }

    private function id(): string
    {
        if (is_callable($this->idGenerator)) return (string) ($this->idGenerator)();
        if (class_exists(UuidCodec::class)) return UuidCodec::newV7();
        $hex = bin2hex(random_bytes(16));
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3) . '-a' . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
    }

    private function lexicalContext(array $context): array
    {
        $bounded = [];
        foreach (['locale', 'lexical_locale', 'domain', 'usage_scope', 'region', 'community', 'scope', 'term_type'] as $key) {
            if (!array_key_exists($key, $context)) continue;
            $value = $context[$key];
            if (is_string($value)) {
                $value = trim($value);
                if ($value !== '') $bounded[$key] = $value;
            } elseif (is_array($value) && $value !== []) {
                $bounded[$key] = $value;
            }
        }
        if (is_array($context['subject'] ?? null)) {
            $type = trim((string) ($context['subject']['type'] ?? ''));
            $id = trim((string) ($context['subject']['id'] ?? ''));
            if ($type !== '' || $id !== '') $bounded['subject'] = array_filter(['type' => $type, 'id' => $id], static fn (string $value): bool => $value !== '');
        }
        return $this->sort($bounded);
    }

    private function hash(array $context): string
    {
        return hash('sha256', json_encode($this->sort($context), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
    }

    private function sort(mixed $value): mixed
    {
        if (!is_array($value)) return $value;
        if (!array_is_list($value)) ksort($value);
        foreach ($value as $key => $item) $value[$key] = $this->sort($item);
        return $value;
    }

    /** @return array{kind:string,byte_offset:int,byte_length:int,observed_text:string}|null */
    private function observedLocator(string $text, string $term): ?array
    {
        $words = preg_split('/\s+/u', trim($term), -1, PREG_SPLIT_NO_EMPTY);
        if (!$words) return null;
        $window = implode('\s+', array_map(static fn (string $word): string => preg_quote($word, '/'), $words));
        if (preg_match('/(?<![\p{L}\p{M}\p{N}_])' . $window . '(?![\p{L}\p{M}\p{N}_])/iu', $text, $match, PREG_OFFSET_CAPTURE) !== 1) return null;
        [$observed, $offset] = $match[0];
        if (strlen($observed) > 512) return null;
        return ['kind' => 'OBSERVED_TEXT_SPAN', 'byte_offset' => $offset, 'byte_length' => strlen($observed), 'observed_text' => $observed];
    }

    private function fingerprint(string $kind, string $id, string $term, string $contextHash): string
    {
        return hash('sha256', strtoupper(trim($kind)) . "\0" . trim($id) . "\0" . $term . "\0" . $contextHash);
    }
}
