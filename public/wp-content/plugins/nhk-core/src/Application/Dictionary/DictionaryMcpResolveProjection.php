<?php
declare(strict_types=1);

namespace NHK\Core\Application\Dictionary;

/**
 * Reconciles the legacy planning envelope with the canonical Entry/Sense
 * resolver for the MCP resolve projection.
 */
final class DictionaryMcpResolveProjection
{
    /** @return array<string,mixed> */
    public function project(array $preview, array $entrySense): array
    {
        $normalized = trim((string) ($entrySense['normalized_term'] ?? ''));
        $term = trim((string) ($entrySense['term'] ?? ''));
        $status = strtoupper(trim((string) ($entrySense['status'] ?? '')));

        if ($term !== '' && ($preview['status'] ?? '') === 'AVAILABLE'
            && trim((string) ($entrySense['entry_id'] ?? '')) === ''
            && in_array($status, ['UNKNOWN', 'AMBIGUOUS'], true)) {
            $preview['research_needs'] = [
                'term' => $term,
                'readiness' => $status === 'AMBIGUOUS' ? 'REVIEW_REQUIRED' : 'CANDIDATE_ONLY',
                'duplicate_check' => 'CURATOR_CHECK_REQUIRED',
                'owner_resolution' => 'OWNER_LOOKUP_REQUIRED',
                'search_plan' => [
                    ['field' => 'sense_boundary', 'question' => 'Thuật ngữ chỉ điều gì trong ngữ cảnh đồng hồ?',
                        'target_source_family' => 'Ngữ liệu đồng hồ, tài liệu kỹ thuật và cách dùng của cộng đồng',
                        'query_seed' => $term . ' đồng hồ', 'stop_condition' => 'Xác định một nghĩa trong phạm vi đã biết hoặc giữ trạng thái mơ hồ.'],
                    ['field' => 'lexical_attestation', 'question' => 'Ở đâu có thể đọc lại cách dùng?',
                        'target_source_family' => 'Catalogue, tài liệu gốc hoặc ghi nhận của thợ và người sưu tầm',
                        'query_seed' => $term, 'stop_condition' => 'Ghi được đoạn xuất hiện và locator đủ để kiểm tra lại.'],
                ],
            ];
        }

        $matchesTerm = static fn (array $row): bool =>
            ($normalized !== '' && trim((string) ($row['normalized_term'] ?? '')) === $normalized)
            || ($term !== '' && trim((string) ($row['term'] ?? '')) === $term);
        $removeTerm = static fn (array $rows): array => array_values(array_filter(
            $rows,
            static fn (mixed $row): bool => is_array($row) && !$matchesTerm($row),
        ));

        if ($status === 'AMBIGUOUS') {
            $preview['ambiguous_terms'] = $removeTerm((array) ($preview['ambiguous_terms'] ?? []));
            $preview['ambiguous_terms'][] = [
                'term' => $term,
                'normalized_term' => $normalized,
                'candidates' => $entrySense['candidates'] ?? [],
                'origin' => 'ENTRY_SENSE_RESOLVER',
            ];
            $preview['candidate_terms'] = $removeTerm((array) ($preview['candidate_terms'] ?? []));
            $preview['resolved_terms'] = $removeTerm((array) ($preview['resolved_terms'] ?? []));
            $preview['internal_link_candidates'] = $removeTerm((array) ($preview['internal_link_candidates'] ?? []));
            return $preview;
        }

        if ($status === 'RESOLVED') {
            $preview['ambiguous_terms'] = $removeTerm((array) ($preview['ambiguous_terms'] ?? []));
            $preview['candidate_terms'] = $removeTerm((array) ($preview['candidate_terms'] ?? []));
            $row = [
                'term' => $term,
                'normalized_term' => $normalized,
                'concept_id' => $entrySense['sense_id'] ?? null,
                'preferred_label' => $entrySense['preferred_label'] ?? null,
                'destination_type' => $entrySense['destination_type'] ?? null,
                'destination_id' => $entrySense['destination_id'] ?? null,
                'destination_url' => $entrySense['destination_url'] ?? null,
                'origin' => 'ENTRY_SENSE_RESOLVER',
            ];
            $rows = [];
            $replaced = false;
            foreach ((array) ($preview['resolved_terms'] ?? []) as $candidate) {
                if (!is_array($candidate)) continue;
                $candidateNormalized = trim((string) ($candidate['normalized_term'] ?? ''));
                $candidateTerm = trim((string) ($candidate['term'] ?? ''));
                if (($normalized !== '' && $candidateNormalized === $normalized) || ($term !== '' && $candidateTerm === $term)) {
                    $rows[] = $row;
                    $replaced = true;
                    continue;
                }
                $rows[] = $candidate;
            }
            if (!$replaced) $rows[] = $row;
            $preview['resolved_terms'] = $rows;
            $preview['internal_link_candidates'] = $this->replaceLinkCandidate((array) ($preview['internal_link_candidates'] ?? []), $row);
            return $preview;
        }

        if (trim((string) ($entrySense['entry_id'] ?? '')) !== '' && in_array((string) ($entrySense['reason'] ?? ''), ['DICTIONARY_ENTRY_PUBLIC_IDENTITY_MISSING', 'DICTIONARY_SEMANTIC_REFERENCE_INVALID', 'DICTIONARY_SEMANTIC_REFERENCE_UNAVAILABLE', 'DICTIONARY_SEMANTIC_DESTINATION_UNAVAILABLE'], true)) {
            $preview['resolved_terms'] = $removeTerm((array) ($preview['resolved_terms'] ?? []));
            $preview['internal_link_candidates'] = $removeTerm((array) ($preview['internal_link_candidates'] ?? []));
            $preview['ambiguous_terms'] = $removeTerm((array) ($preview['ambiguous_terms'] ?? []));
            $preview['candidate_terms'] = $removeTerm((array) ($preview['candidate_terms'] ?? []));
            $preview['exact_lexical_match'] = [
                'term' => $term,
                'entry_id' => $entrySense['entry_id'],
                'sense_id' => $entrySense['sense_id'] ?? null,
                'status' => 'PUBLIC_DESTINATION_UNAVAILABLE',
                'reason' => $entrySense['reason'],
            ];
        }

        return $preview;
    }

    /** @param list<array<string,mixed>> $links @return list<array<string,mixed>> */
    private function replaceLinkCandidate(array $links, array $row): array
    {
        $normalized = trim((string) ($row['normalized_term'] ?? ''));
        $term = trim((string) ($row['term'] ?? ''));
        $out = [];
        $replaced = false;
        foreach ($links as $link) {
            if (!is_array($link)) continue;
            $same = ($normalized !== '' && trim((string) ($link['normalized_term'] ?? '')) === $normalized) || ($term !== '' && trim((string) ($link['term'] ?? '')) === $term);
            if ($same) {
                if (!$replaced && trim((string) ($row['destination_url'] ?? '')) !== '') {
                    $out[] = ['term' => $row['term'], 'concept_id' => $row['concept_id'] ?: $row['destination_type'] . ':' . $row['destination_id'], 'url' => $row['destination_url']];
                    $replaced = true;
                }
                continue;
            }
            $out[] = $link;
        }
        if (!$replaced && trim((string) ($row['destination_url'] ?? '')) !== '') $out[] = ['term' => $row['term'], 'concept_id' => $row['concept_id'] ?: $row['destination_type'] . ':' . $row['destination_id'], 'url' => $row['destination_url']];
        return $out;
    }
}
