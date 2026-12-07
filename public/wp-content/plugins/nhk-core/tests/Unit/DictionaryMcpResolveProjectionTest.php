<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Dictionary\DictionaryMcpResolveProjection;
use PHPUnit\Framework\TestCase;

final class DictionaryMcpResolveProjectionTest extends TestCase
{
    public function test_unknown_term_has_research_questions_without_claiming_a_database_wide_duplicate_check(): void
    {
        $packet = (new DictionaryMcpResolveProjection())->project(
            ['status' => 'AVAILABLE', 'candidate_terms' => []],
            ['status' => 'UNKNOWN', 'term' => 'Vách giọt mưa', 'normalized_term' => 'vách giọt mưa'],
        );
        self::assertSame('CANDIDATE_ONLY', $packet['research_needs']['readiness']);
        self::assertSame('CURATOR_CHECK_REQUIRED', $packet['research_needs']['duplicate_check']);
        self::assertSame(['sense_boundary', 'lexical_attestation'], array_column($packet['research_needs']['search_plan'], 'field'));
    }

    public function test_standalone_entry_resolution_replaces_legacy_concept_destination_with_entry_route(): void
    {
        $result = (new DictionaryMcpResolveProjection())->project(
            $this->preview([[
                'term' => 'Kính rào',
                'normalized_term' => 'kính rào',
                'concept_id' => 'sense-1',
                'destination_type' => 'dictionary',
                'destination_id' => 'concept-1',
                'destination_url' => null,
            ]]),
            ['status' => 'RESOLVED', 'term' => 'Kính rào', 'normalized_term' => 'kính rào', 'entry_id' => 'entry-1', 'sense_id' => 'sense-1', 'preferred_label' => 'Kính rào', 'destination_type' => 'dictionary', 'destination_id' => 'entry-1', 'destination_url' => '/tu-dien/kinh-rao/'],
        );

        self::assertSame('entry-1', $result['resolved_terms'][0]['destination_id']);
        self::assertSame('/tu-dien/kinh-rao/', $result['resolved_terms'][0]['destination_url']);
    }

    public function test_delegated_resolution_keeps_owner_destination_and_missing_public_identity_is_removed(): void
    {
        $delegated = (new DictionaryMcpResolveProjection())->project(
            $this->preview([['term' => 'Côn hoa thị', 'normalized_term' => 'côn hoa thị', 'concept_id' => 'sense-2', 'destination_type' => 'dictionary', 'destination_id' => 'concept-2', 'destination_url' => null]]),
            ['status' => 'RESOLVED', 'term' => 'Côn hoa thị', 'normalized_term' => 'côn hoa thị', 'entry_id' => 'entry-2', 'sense_id' => 'sense-2', 'preferred_label' => 'Côn hoa thị', 'destination_type' => 'component', 'destination_id' => 'component-1', 'destination_url' => '/linh-kien/con-hoa-thi/'],
        );
        self::assertSame('component', $delegated['resolved_terms'][0]['destination_type']);
        self::assertSame('/linh-kien/con-hoa-thi/', $delegated['resolved_terms'][0]['destination_url']);

        $blocked = (new DictionaryMcpResolveProjection())->project(
            $this->preview([['term' => 'Không còn công khai', 'normalized_term' => 'không còn công khai', 'concept_id' => 'concept-3', 'destination_type' => 'dictionary', 'destination_id' => 'concept-3', 'destination_url' => null]]),
            ['status' => 'UNKNOWN', 'term' => 'Không còn công khai', 'normalized_term' => 'không còn công khai', 'entry_id' => 'entry-3', 'reason' => 'DICTIONARY_ENTRY_PUBLIC_IDENTITY_MISSING'],
        );
        self::assertSame([], $blocked['resolved_terms']);
        self::assertSame('entry-3', $blocked['exact_lexical_match']['entry_id']);
        self::assertSame('DICTIONARY_ENTRY_PUBLIC_IDENTITY_MISSING', $blocked['exact_lexical_match']['reason']);
        self::assertArrayNotHasKey('destination_url', $blocked['exact_lexical_match']);
    }

    public function test_polysemy_replaces_legacy_single_owner_and_removes_automatic_link(): void
    {
        $legacy = ['term' => 'Bộ gõ', 'normalized_term' => 'bộ gõ', 'destination_id' => 'legacy'];
        $preview = $this->preview([$legacy]);
        $preview['internal_link_candidates'] = [$legacy + ['url' => '/linh-kien/cu/']];
        $alternatives = [['sense_id' => 'sense-1'], ['sense_id' => 'sense-2']];
        $result = (new DictionaryMcpResolveProjection())->project(
            $preview,
            ['status' => 'AMBIGUOUS', 'term' => 'Bộ gõ', 'normalized_term' => 'bộ gõ', 'candidates' => $alternatives],
        );
        self::assertSame([], $result['internal_link_candidates']);
        self::assertSame([], $result['resolved_terms']);
        self::assertSame($alternatives, $result['ambiguous_terms'][0]['candidates']);
    }

    /** @param list<array<string,mixed>> $rows */
    private function preview(array $rows): array
    {
        return ['status' => 'AVAILABLE', 'mode' => 'PREVIEW', 'resolved_terms' => $rows, 'candidate_terms' => [], 'ambiguous_terms' => [], 'internal_link_candidates' => [], 'warnings' => [], 'blocking' => false];
    }
}
