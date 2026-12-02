<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Semantic\{ClaimRetrievalEngine, EditorialClaimRetrievalService, EditorialKnowledgeSelector, EnrichmentPack, UniversalEnrichmentCore, UniversalInputEnvelope};
use PHPUnit\Framework\TestCase;

final class UniversalEnrichmentCoreTest extends TestCase
{
    public function test_content_relation_and_knowledge_branches_are_independent_and_deterministic(): void
    {
        $core = $this->core(static fn (array $request): array => [['candidate_id' => 'relation-1']]);
        $input = UniversalInputEnvelope::fromArray([
            'owner_or_source_type' => 'generic_source',
            'body' => 'A documented fact.',
            'subject_resolution' => ['primary' => ['id' => 'subject-1', 'type' => 'model']],
            'relations' => [['predicate' => 'about', 'target_id' => 'target-1']],
        ]);

        $left = $core->enrich($input, ['profile' => 'media', 'topic' => 'fact', 'relations' => [['predicate' => 'about']]]);
        $right = $core->enrich($input, ['profile' => 'media', 'topic' => 'fact', 'relations' => [['predicate' => 'about']]]);

        self::assertInstanceOf(EnrichmentPack::class, $left);
        $leftArray = $left->toArray();
        $rightArray = $right->toArray();
        unset($leftArray['content']['pack'], $rightArray['content']['pack']);
        self::assertSame($leftArray, $rightArray);
        self::assertSame('AVAILABLE', $left->toArray()['relations']['status']);
        self::assertSame('NOT_REQUESTED', $left->toArray()['knowledge']['status']);
        self::assertSame('AVAILABLE', $left->toArray()['content']['status']);
    }

    public function test_sparse_content_is_local_and_does_not_claim_knowledge_or_relation_success(): void
    {
        $core = $this->core();
        $pack = $core->enrich(UniversalInputEnvelope::fromArray(['owner_or_source_type' => 'media_image', 'title' => 'Sparse']), ['profile' => 'media', 'topic' => 'Sparse']);

        self::assertContains('SHARED_CONTENT_CONTEXT_SPARSE', $pack->toArray()['content']['diagnostics']);
        self::assertSame('NOT_REQUESTED', $pack->toArray()['knowledge']['status']);
        self::assertSame('NOT_REQUESTED', $pack->toArray()['relations']['status']);
    }

    public function test_content_purpose_survives_shared_enrichment_boundary(): void
    {
        $core = $this->core();
        $pack = $core->enrich(UniversalInputEnvelope::fromArray([
            'owner_or_source_type' => 'video',
            'raw_input' => 'Trải nghiệm âm thanh thực tế của hiện vật.',
            'subject_resolution' => ['primary' => ['id' => 'subject-1', 'type' => 'specimen']],
        ]), ['profile' => 'video', 'topic' => 'Hiện vật NHK', 'content_purpose' => 'audio_experience']);

        self::assertSame('audio_experience', $pack->toArray()['content']['pack']->toArray()['input_context']['content_purpose']);
    }

    public function test_model_and_future_owner_profiles_use_shared_enrichment_without_editorial_composer(): void
    {
        $core = $this->core();
        $pack = $core->enrich(UniversalInputEnvelope::fromArray([
            'owner_or_source_type' => 'future_owner',
            'title' => 'A future owner subject',
            'subject_resolution' => ['primary' => ['id' => 'subject-1', 'type' => 'model']],
        ]), ['profile' => 'future_owner', 'topic' => 'A future owner subject']);

        $content = $pack->toArray()['content'];
        self::assertSame('AVAILABLE', $content['status']);
        self::assertSame('future_owner', $content['owner_profile']);
        self::assertNotEmpty($content['selected_claims']);
        self::assertSame('generic', $content['pack']->toArray()['profile']['profile']);
    }

    private function core(?callable $relations = null): UniversalEnrichmentCore
    {
        $engine = new ClaimRetrievalEngine(
            static fn (array $subject): array => ['status' => 'available', 'items' => []],
            static fn (array $subject, array $neighborhood): array => [[
                'claim_id' => 'claim-1', 'revision' => 1, 'text' => 'A documented fact.', 'subject_id' => $subject['id'], 'subject_type' => $subject['type'], 'scope' => 'model', 'provenance' => 'SOURCE_EXPLICIT', 'evidence_status' => 'SUPPORTED_WITHIN_SCOPE',
            ]],
        );
        return new UniversalEnrichmentCore(new EditorialClaimRetrievalService($engine), new EditorialKnowledgeSelector(), null, null, $relations);
    }
}
