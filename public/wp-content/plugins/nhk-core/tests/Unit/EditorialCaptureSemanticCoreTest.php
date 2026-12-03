<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Capture\EditorialCaptureCoordinator;
use NHK\Core\Application\Capture\ContentPreparationOrchestrator;
use NHK\Core\Application\Capture\CaptureSubjectBindingRecovery;
use NHK\Core\Application\Capture\CaptureCurrentOutcomeReducer;
use NHK\Core\Application\Dictionary\DictionaryObservationRegistry;
use NHK\Core\Application\Article\ArticleEditorialAdapter;
use NHK\Core\Application\Semantic\{ArticleComposer, CanonicalAuthoritySubjectResolver, ClaimRetrievalEngine, SubjectResolutionService, TextInputInterpreter};
use NHK\Core\Domain\Authority\{AuthorityEntity, AuthorityState, EntityTypeRegistry, CanonicalEntityTypeCatalog};
use NHK\Tests\Support\InMemoryAuthorityRepository;
use NHK\Core\Contracts\Capture\CaptureRepository;
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Shared\Uuid\UuidCodec;
use NHK\Core\Domain\Dictionary\DictionaryPreCreateResolution;
use PHPUnit\Framework\TestCase;

final class EditorialCaptureSemanticCoreTest extends TestCase
{
    protected function tearDown(): void
    {
        DictionaryObservationRegistry::register(
            static fn (string $kind, string $id, string $text, array $context = [], array $hints = []): array => ['status' => 'NOT_CONFIGURED'],
            static fn (string $kind, string $text, array $context = [], array $hints = []): array => ['status' => 'NOT_CONFIGURED'],
        );
        parent::tearDown();
    }

    public function test_text_article_fixture_preserves_unicode_heading_and_retries_without_duplicate_native_draft(): void
    {
        $repository = new InMemoryCaptureRepository();
        $draftCalls = 0;
        $draft = [];
        $subject = ['id' => '984658bf-19a6-4daa-a220-2a6c13af81ed', 'type' => 'model', 'name' => 'Odo 24', 'revision' => 1, 'match' => 'uuid_exact'];
        $adapter = ArticleEditorialAdapter::fromEngine(new ClaimRetrievalEngine(
            static fn (array $subject): array => ['status' => 'available', 'items' => []],
            static fn (array $subject, array $neighborhood): array => [],
        ));
        $coordinator = new EditorialCaptureCoordinator(
            $repository,
            static fn (array $input): array => ['items' => []],
            static function (array $input) use (&$draftCalls, &$draft): array {
                $draftCalls++;
                $draft = $input;
                return ['post_id' => 824, 'state_token' => 'state-824', 'post' => ['post_id' => 824, 'title' => $input['title'], 'excerpt' => $input['excerpt'], 'content' => $input['content']]];
            },
            new TextInputInterpreter(),
            new SubjectResolutionService(static fn (string $hint): array => $hint === '984658bf-19a6-4daa-a220-2a6c13af81ed' ? [$subject] : []),
            new ClaimRetrievalEngine(static fn (array $subject): array => ['status' => 'available', 'items' => []], static fn (array $subject, array $neighborhood): array => []),
            static fn (array $context): array => ['status' => 'PLANNED', 'writes' => []],
            new ArticleComposer(),
            static fn (array $context): array => ['status' => 'RECONCILED'],
            static fn (array $context): array => ['eligible' => false, 'blockers' => ['OWNER_PUBLICATION_REQUIRED']],
            static fn (array $context): array => ['status' => 'verified'],
            articleEditorialAdapter: $adapter,
            articlePreCreateResolver: static fn (array $context): array => ['status' => 'CREATE_DIFFERENTIATED_ARTICLE', 'decision' => 'CREATE_DIFFERENTIATED_ARTICLE'],
            articlePreCreateRequired: true,
        );
        $input = [
            'idempotency_key' => 'odo-24-danh-muon-fixture',
            'intent' => 'TEXT_ARTICLE',
            'subject_hints' => [$subject['id']],
            'title' => '“Đánh mượn” — Odo 24',
            'excerpt' => 'Mô tả cách bộ máy sử dụng côn và búa.',
            'text' => "# Cấu tạo\n\n“Đánh mượn” mô tả cách bộ máy sử dụng côn và búa tại Westminster với 6 côn.",
        ];

        $first = $coordinator->execute($input);
        $retry = $coordinator->execute($input);

        self::assertSame(824, $first->articleId, json_encode($first->toArray(), JSON_UNESCAPED_UNICODE));
        self::assertSame($first->captureId, $retry->captureId);
        self::assertSame(1, $draftCalls);
        self::assertSame($input['title'], $draft['title']);
        self::assertSame($input['excerpt'], $draft['excerpt']);
        self::assertStringContainsString('<!-- wp:heading {"level":1} -->', $draft['content']);
        self::assertStringContainsString('<h1>Cấu tạo</h1>', $draft['content']);
        self::assertStringContainsString('“Đánh mượn” mô tả cách bộ máy sử dụng côn và búa', $draft['content']);
        self::assertArrayNotHasKey('failure', $first->diagnostics);
    }

    public function test_instruction_is_not_composed_when_typed_editorial_context_is_present(): void
    {
        $result = (new ArticleComposer())->compose(
            'Tạo bài viết về Junghans W64.',
            [],
            [],
            [
                'non_semantic_context' => [
                    'instructions' => ['Tạo bài viết về Junghans W64.'],
                    'instruction_classes' => [['text' => 'Tạo bài viết về Junghans W64.', 'classification' => 'EDITORIAL_INSTRUCTION']],
                ],
                'editorial_copy' => '',
                'subject_resolution' => [
                    'status' => 'resolved',
                    'primary' => ['name' => 'Junghans W64'],
                ],
            ],
        );

        self::assertSame('Junghans W64', $result['title']);
        self::assertStringNotContainsString('Tạo bài viết về Junghans W64', $result['content']);
    }

    public function test_typed_editorial_copy_remains_composable_while_instruction_stays_context_only(): void
    {
        $result = (new ArticleComposer())->compose(
            'Tạo bài viết về Junghans W64.',
            [],
            [],
            [
                'non_semantic_context' => ['instructions' => ['Tạo bài viết về Junghans W64.']],
                'editorial_copy' => 'Đây là ghi chú biên tập về chiếc đồng hồ thực tế.',
                'subject_resolution' => [
                    'status' => 'resolved',
                    'primary' => ['name' => 'Junghans W64'],
                ],
            ],
        );

        self::assertSame('Junghans W64', $result['title']);
        self::assertStringContainsString('Đây là ghi chú biên tập', $result['content']);
        self::assertStringNotContainsString('Tạo bài viết về Junghans W64', $result['content']);
    }

    public function test_composer_projects_markdown_headings_as_wordpress_heading_blocks(): void
    {
        $result = (new ArticleComposer())->compose(
            "Mở đầu.\n\n## Thông số chính\n\nNội dung chi tiết.\n\n### Ghi chú\n\nKết luận.",
            [],
            [],
        );

        self::assertStringContainsString('<!-- wp:heading {"level":2} -->', $result['content']);
        self::assertStringContainsString('<h2>Thông số chính</h2>', $result['content']);
        self::assertStringContainsString('<!-- wp:heading {"level":3} -->', $result['content']);
        self::assertStringContainsString('<h3>Ghi chú</h3>', $result['content']);
        self::assertStringNotContainsString('## Thông số chính', $result['content']);
        self::assertStringNotContainsString('### Ghi chú', $result['content']);
    }

    public function test_text_interpretation_resolution_and_claim_retrieval_are_deterministic_and_explainable(): void
    {
        $interpreter = new TextInputInterpreter();
        $interpreted = $interpreter->interpret('Chiếc đồng hồ này có mặt số xanh và là một bản sưu tầm.', [], ['Ô Đô 36/10']);
        $resolver = new SubjectResolutionService(static fn (string $hint): array => $hint === 'Ô Đô 36/10' ? [[
            'id' => 'entity-1', 'type' => 'variant', 'name' => 'Ô Đô 36/10', 'revision' => 3,
        ]] : []);
        $resolved = $resolver->resolve($interpreted['primary_subject_hints']);
        $retriever = new ClaimRetrievalEngine(
            static fn (array $subject): array => ['status' => 'available', 'items' => [[
                'target_entity_id' => 'movement-1', 'target_entity_type' => 'movement', 'hop_count' => 1,
                'best_path' => [['source' => 'variant:entity-1', 'predicate' => 'uses_movement', 'target' => 'movement:movement-1']],
            ]]],
            static fn (array $subject, array $neighborhood): array => [[
                'id' => 'claim-1', 'revision' => 4, 'text' => 'Mặt số xanh là một đặc điểm nhận diện của cấu hình này.',
                'subject_id' => 'movement-1', 'scope' => 'variant', 'provenance' => 'CATALOG_SUPPORTED',
                'evidence_status' => 'SUPPORTED_WITHIN_SCOPE', 'relevance' => 0.9,
            ]],
        );

        $context = [
            'raw_input' => 'Chiếc đồng hồ này có mặt số xanh và là một bản sưu tầm.',
            'assets' => [], 'interpretation' => $interpreted, 'subject_resolution' => $resolved,
        ];
        $retrieved = $retriever->retrieve($context);

        self::assertSame('resolved', $resolved['status']);
        self::assertSame('claim-1', $retrieved['selected_claims'][0]['claim_id']);
        self::assertSame('CATALOG_SUPPORTED', $retrieved['selected_claims'][0]['provenance']);
        self::assertNotEmpty($retrieved['selected_claims'][0]['relation_path']);
        self::assertSame($retrieved, $retriever->retrieve($context));
    }

    public function test_composer_keeps_claim_trace_without_dumping_raw_claims(): void
    {
        $result = (new ArticleComposer())->compose(
            'Một ghi chú ngắn về chiếc đồng hồ.',
            [['media_id' => 'media-1', 'observation' => 'Góc chụp cho thấy mặt số xanh.']],
            [['claim_id' => 'claim-1', 'revision' => 2, 'text' => 'Cấu hình này dùng bộ máy được ghi nhận trong hồ sơ.', 'relation_path' => [], 'provenance' => 'CATALOG_SUPPORTED']],
        );

        self::assertStringContainsString('Một ghi chú ngắn', $result['content']);
        self::assertStringNotContainsString('Cấu hình này dùng bộ máy được ghi nhận trong hồ sơ.', $result['content']);
        self::assertSame('claim-1', $result['claim_trace'][0]['claim_id']);
        self::assertSame(2, $result['claim_trace'][0]['claim_revision']);
    }

    public function test_composer_does_not_project_internal_claim_text_into_public_copy(): void
    {
        $result = (new ArticleComposer())->compose(
            'Một bài viết công khai về đồng hồ tháp.',
            [],
            [['claim_id' => 'claim-internal', 'revision' => 1, 'text' => 'Knowledge facets và Model/Variant/Specimen là cấu trúc nội bộ.', 'relation_path' => [], 'provenance' => 'CATALOG_SUPPORTED', 'evidence_status' => 'SUPPORTED_WITHIN_SCOPE']],
        );

        self::assertStringContainsString('Một bài viết công khai', $result['content']);
        self::assertStringNotContainsString('Knowledge facets', $result['content']);
        self::assertSame([], $result['claim_trace']);
    }

    public function test_non_video_article_rejects_video_derived_claims_and_source_boilerplate(): void
    {
        $result = (new ArticleComposer())->compose(
            'Một bài viết về mẫu đồng hồ.',
            [],
            [[
                'claim_id' => 'video-derived-claim',
                'revision' => 1,
                'text' => 'The source identifies this Video as concerning canonical Odo 24.',
                'provenance' => 'CATALOG_SUPPORTED',
                'source_domain' => 'video',
                'editorial_role' => 'video_derived',
            ]],
            ['content_intent' => ['intent' => 'IMAGE_ARTICLE']],
        );

        self::assertStringNotContainsString('The source identifies this Video', $result['content']);
        self::assertSame([], $result['claim_trace']);
    }

    public function test_repeated_resume_replaces_same_managed_claim_section_instead_of_appending(): void
    {
        $claims = [
            ['claim_id' => 'claim-1', 'revision' => 2, 'text' => 'Cấu hình này dùng bộ máy được ghi nhận trong hồ sơ.', 'relation_path' => [], 'provenance' => 'CATALOG_SUPPORTED'],
            ['claim_id' => 'claim-1', 'revision' => 2, 'text' => 'Cấu hình này dùng bộ máy được ghi nhận trong hồ sơ.', 'relation_path' => [], 'provenance' => 'CATALOG_SUPPORTED'],
        ];

        $composer = new ArticleComposer();
        $first = $composer->compose('Ghi chú ban đầu.', [], $claims);
        $second = $composer->compose($first['content'] . "\n\nBổ sung biên tập.", [], $claims, ['prior_composition' => $first]);
        $third = $composer->compose($second['content'] . "\n\nBổ sung lần ba.", [], $claims, ['prior_composition' => $second]);

        self::assertStringNotContainsString('Trong bối cảnh hồ sơ đã được kiểm chứng', $third['content']);
        self::assertStringNotContainsString('[trong phạm vi đã kiểm chứng]', $third['content']);
        self::assertCount(1, array_filter(
            preg_split('/\n\n/u', $third['content']) ?: [],
            static fn (string $paragraph): bool => str_contains($paragraph, 'người sưu tầm đối chiếu'),
        ));
        self::assertCount(1, array_filter(
            $third['managed_sections'] ?? [],
            static fn (array $section): bool => ($section['semantic_key'] ?? '') === 'claim-context:claim-1:2',
        ));
        self::assertStringContainsString('Bổ sung lần ba.', $third['content']);
    }

    public function test_managed_claim_has_structural_identity_and_dependency_fingerprint(): void
    {
        $result = (new ArticleComposer())->compose(
            'Ghi chú biên tập.',
            [],
            [['claim_id' => 'claim-1', 'revision' => 2, 'text' => 'Cấu hình này dùng bộ máy được ghi nhận trong hồ sơ.', 'provenance' => 'CATALOG_SUPPORTED']],
            ['dependency_context' => ['media_usage' => [['id' => 'usage-1', 'revision' => 3]]]],
        );

        self::assertStringContainsString('nhk-managed-section', $result['content']);
        self::assertSame('nhk-managed-' . hash('sha256', 'claim-context:claim-1:2'), $result['managed_sections'][0]['section_id']);
        self::assertSame(64, strlen($result['managed_sections'][0]['dependency_fingerprint']));
    }

    public function test_material_human_edit_inside_managed_section_fails_closed_and_does_not_reproject(): void
    {
        $claims = [['claim_id' => 'claim-1', 'revision' => 2, 'text' => 'Cấu hình này dùng bộ máy được ghi nhận trong hồ sơ.', 'provenance' => 'CATALOG_SUPPORTED']];
        $composer = new ArticleComposer();
        $first = $composer->compose('Ghi chú biên tập.', [], $claims);
        $edited = str_replace('Một điểm đáng chú ý để người sưu tầm đối chiếu', 'Biên tập viên đã sửa nội dung', $first['content']);

        $this->expectException(\NHK\Core\Application\Semantic\ManagedArticleSectionConflict::class);
        $composer->compose($edited . "\n\nĐoạn do biên tập viên thêm.", [], $claims, ['prior_composition' => $first]);
    }

    public function test_explicit_title_and_excerpt_survive_text_continuation(): void
    {
        $result = (new ArticleComposer())->compose(
            'Text continuation begins with a different sentence.',
            [],
            [],
            ['title' => 'Đồng hồ Odo 36/8 mặt số nổi, thùng kính chuông hiếm gặp', 'excerpt' => 'Tóm tắt đã được duyệt từ bản gốc.'],
        );

        self::assertSame('Đồng hồ Odo 36/8 mặt số nổi, thùng kính chuông hiếm gặp', $result['title']);
        self::assertSame('Tóm tắt đã được duyệt từ bản gốc.', $result['excerpt']);
    }

    public function test_text_only_capture_does_not_emit_media_observation_prose(): void
    {
        $result = (new ArticleComposer())->compose(
            'Người dùng ghi nhận cấu hình này thường gặp ở thực địa.',
            [[
                'text' => 'Đây là tri thức người dùng cung cấp.',
                'provenance' => 'EXPLICIT_USER_KNOWLEDGE',
                'media_id' => '',
            ]],
            [],
            ['asset_count' => 0],
        );

        self::assertStringNotContainsString('Quan sát từ tư liệu gửi kèm cho thấy', $result['content']);
        self::assertStringContainsString('Người dùng ghi nhận', $result['content']);
    }

    public function test_capture_subject_resolution_uses_registered_identity_not_unrelated_fallback(): void
    {
        $repository = new InMemoryAuthorityRepository();
        $types = new EntityTypeRegistry();
        CanonicalEntityTypeCatalog::registerInto($types);
        $modelId = 'fdf5bfd5-d3f4-4281-a39e-77c9271bcf4a';
        $repository->create(new AuthorityEntity(
            $modelId,
            'model',
            'nhk:model:odo.30',
            'Odo 30',
            1,
            ['aliases' => ['Máy Odo 30']],
            AuthorityState::ACTIVE,
            1,
        ));

        $resolver = new CanonicalAuthoritySubjectResolver($repository, $types);

        self::assertSame($modelId, $resolver->resolve($modelId)[0]['id']);
        self::assertSame('uuid_exact', $resolver->resolve($modelId)[0]['match']);
        self::assertSame($modelId, $resolver->resolve('nhk:model:odo.30')[0]['id']);
        self::assertSame($modelId, $resolver->resolve('Máy Odo 30')[0]['id']);
        self::assertSame([], $resolver->resolve('Odo 36'));
    }

    public function test_exact_odo_36_10_hint_resolves_the_existing_variant_identity(): void
    {
        $repository = new InMemoryAuthorityRepository();
        $types = new EntityTypeRegistry();
        CanonicalEntityTypeCatalog::registerInto($types);
        $variantId = '95873bfe-d978-4eda-a5a2-ce9ba79625df';
        $repository->create(new AuthorityEntity(
            $variantId,
            'variant',
            'nhk:variant:odo.36.10',
            'Đồng hồ Odo 36/10',
            1,
            ['aliases' => ['Odo 36/10']],
            revision: 2,
        ));

        $resolved = (new CanonicalAuthoritySubjectResolver($repository, $types))->resolve('Odo 36/10');

        self::assertCount(1, $resolved);
        self::assertSame($variantId, $resolved[0]['id']);
        self::assertSame('variant', $resolved[0]['type']);
        self::assertSame('nhk:variant:odo.36.10', $resolved[0]['stable_key']);
        self::assertSame('Đồng hồ Odo 36/10', $resolved[0]['name']);
        self::assertSame(2, $resolved[0]['revision']);
    }

    public function test_exact_variant_reference_beats_generic_parent_model_for_odo_36_8(): void
    {
        $repository = new InMemoryAuthorityRepository();
        $types = new EntityTypeRegistry();
        CanonicalEntityTypeCatalog::registerInto($types);
        $modelId = 'c01c109c-5d39-401e-a16e-6d61a0a52f50';
        $variantId = '852da54d-457a-4397-a16d-52d9452ba766';
        $repository->create(new AuthorityEntity($modelId, 'model', 'nhk:model:odo.36', 'Odo 36', 1, ['aliases' => []]));
        $repository->create(new AuthorityEntity($variantId, 'variant', 'nhk:variant:odo.36.8', 'Đồng hồ Odo 36/8', 1, ['reference' => '36/8', 'aliases' => []]));

        $resolver = new CanonicalAuthoritySubjectResolver($repository, $types);
        $resolution = (new SubjectResolutionService($resolver))->resolve(['Odo 36', 'Odo 36/8', '36/8']);

        self::assertSame('resolved', $resolution['status']);
        self::assertSame($variantId, $resolution['primary']['id']);
        self::assertSame('nhk:variant:odo.36.8', $resolution['primary']['stable_key']);
        self::assertSame([], $resolution['unresolved']);
        self::assertSame([$variantId], array_column($resolution['subjects'], 'id'));
        self::assertSame($variantId, $resolver->resolve('36/8')[0]['id']);
    }

    public function test_capture_resolution_gives_explicit_uuid_precedence_over_prose_hints(): void
    {
        $variantId = '95873bfe-d978-4eda-a5a2-ce9ba79625df';
        $resolution = (new SubjectResolutionService(fn (string $hint): array => match ($hint) {
            $variantId => [['id' => $variantId, 'type' => 'variant', 'name' => 'Đồng hồ Odo 36/10', 'revision' => 2]],
            'Odo 36' => [['id' => 'c01c109c-5d39-401e-a16e-6d61a0a52f50', 'type' => 'model', 'name' => 'Odo 36', 'revision' => 4]],
            default => [],
        }))->resolve([$variantId, 'Odo 36']);

        self::assertSame($variantId, $resolution['primary']['id']);
        self::assertSame([$variantId], array_column($resolution['subjects'], 'id'));
    }

    public function test_unresolved_explicit_uuid_does_not_fall_back_to_a_weaker_subject_hint(): void
    {
        $explicitId = '7b9e1f7a-4b44-4a4a-9a26-0b665f41a5f0';
        $hintId = '8c0f2e8b-5c55-4b5b-8b37-1c776f52b6a1';
        $resolution = (new SubjectResolutionService(static fn (string $value): array => $value === 'Fallback Subject'
            ? [['id' => $hintId, 'type' => 'model', 'name' => 'Fallback Subject', 'revision' => 1]]
            : []))->resolveSources([
                'canonical_uuid' => [$explicitId],
                'subject_hints' => ['Fallback Subject'],
            ]);

        self::assertSame('unresolved', $resolution['status']);
        self::assertNull($resolution['primary']);
        self::assertSame([], $resolution['subjects']);
        self::assertContains('SUBJECT_NOT_FOUND', $resolution['diagnostics']);
    }

    public function test_source_ranked_resolution_keeps_explicit_model_primary_over_body_music_mention(): void
    {
        $modelId = '11111111-1111-4111-8111-111111111111';
        $musicId = '22222222-2222-4222-8222-222222222222';
        $resolution = (new SubjectResolutionService(static fn (string $hint): array => match ($hint) {
            'Explicit Model' => [['id' => $modelId, 'type' => 'model', 'name' => 'Explicit Model', 'revision' => 2]],
            'Known Music' => [['id' => $musicId, 'type' => 'music', 'name' => 'Known Music', 'revision' => 3]],
            default => [],
        }))->resolveSources([
            'subject_hints' => ['Explicit Model'],
            'body_mentions' => ['Known Music'],
        ]);

        self::assertSame('resolved', $resolution['status']);
        self::assertSame($modelId, $resolution['primary']['id']);
        self::assertSame('explicit_subject_hint', $resolution['primary_source']);
    }

    public function test_source_ranked_resolution_does_not_promote_body_entity_when_explicit_hint_is_unknown(): void
    {
        $musicId = '33333333-3333-4333-8333-333333333333';
        $resolution = (new SubjectResolutionService(static fn (string $hint): array => $hint === 'Known Music'
            ? [['id' => $musicId, 'type' => 'music', 'name' => 'Known Music', 'revision' => 1]]
            : []))->resolveSources([
                'subject_hints' => ['Unknown Explicit Subject'],
                'body_mentions' => ['Known Music'],
            ]);

        self::assertSame('unresolved', $resolution['status']);
        self::assertNull($resolution['primary']);
        self::assertContains('SUBJECT_EXPLICIT_HINT_UNRESOLVED', $resolution['diagnostics']);
        self::assertSame([], $resolution['subjects']);
    }

    public function test_source_ranked_resolution_preserves_explicit_hint_order(): void
    {
        $firstId = '44444444-4444-4444-8444-444444444444';
        $secondId = '55555555-5555-4555-8555-555555555555';
        $resolution = (new SubjectResolutionService(static fn (string $hint): array => match ($hint) {
            'First Subject' => [['id' => $firstId, 'type' => 'model', 'name' => 'First Subject', 'revision' => 1]],
            'Second Subject' => [['id' => $secondId, 'type' => 'model', 'name' => 'Second Subject', 'revision' => 1]],
            default => [],
        }))->resolveSources(['subject_hints' => ['First Subject', 'Second Subject']]);

        self::assertSame($firstId, $resolution['primary']['id']);
        self::assertSame([$firstId, $secondId], array_column($resolution['subjects'], 'id'));
    }

    public function test_source_ranked_resolution_packet_round_trips_without_reselecting_subject(): void
    {
        $subjectId = '66666666-6666-4666-8666-666666666666';
        $resolution = (new SubjectResolutionService(static fn (string $hint): array => $hint === 'Stable Subject'
            ? [['id' => $subjectId, 'type' => 'variant', 'name' => 'Stable Subject', 'stable_key' => 'nhk:variant:stable.subject', 'revision' => 4]]
            : []))->resolveSources(['stable_key' => 'Stable Subject']);

        $packet = \NHK\Core\Domain\Capture\SubjectResolutionPacket::fromResolution($resolution);
        $rehydrated = \NHK\Core\Domain\Capture\SubjectResolutionPacket::fromArray($packet->toArray());

        self::assertNotNull($rehydrated);
        self::assertSame($packet->canonicalSubjectId, $rehydrated->canonicalSubjectId);
        self::assertSame($packet->entityType, $rehydrated->entityType);
        self::assertSame($packet->stableKey, $rehydrated->stableKey);
        self::assertSame('stable_key', $packet->primarySource);
        self::assertSame($packet->primarySource, $rehydrated->primarySource);
        self::assertSame('stable_key', $resolution['primary_source']);
    }

    public function test_explicit_uuid_conflicting_classification_fails_closed_without_replacing_selected_identity(): void
    {
        $wrong = '01a07614-832d-7f27-959c-74eb0cd63f3e';
        $right = '46891b45-730b-403f-a484-6fb2539bc433';
        $model = '43d84522-69da-4088-a994-559aeb1546ad';
        $resolution = (new SubjectResolutionService(fn (string $hint): array => match ($hint) {
            $wrong => [['id' => $wrong, 'type' => 'classification', 'name' => 'Đồng hồ chim cúc cu', 'match' => 'uuid_exact', 'compatibility' => ['family' => 'clock_type']]],
            'Đồng hồ vai bò' => [['id' => $right, 'type' => 'classification', 'name' => 'Đồng hồ vai bò', 'match' => 'exact_name_or_alias', 'compatibility' => ['family' => 'clock_type']]],
            'Junghans W64' => [['id' => $model, 'type' => 'model', 'name' => 'Junghans W64', 'match' => 'exact_name_or_alias']],
            default => [],
        }))->resolve([$wrong, 'Junghans W64', 'Đồng hồ vai bò']);

        self::assertSame('conflict', $resolution['status']);
        self::assertSame($wrong, $resolution['primary']['id']);
        self::assertSame([$wrong], array_column($resolution['subjects'], 'id'));
        self::assertContains('SUBJECT_CONFLICT_REVIEW_REQUIRED', $resolution['diagnostics']);
        self::assertNotEmpty($resolution['conflicts']);
    }

    public function test_operational_instructions_are_non_semantic_and_classified(): void
    {
        $interpreted = (new TextInputInterpreter())->interpret(implode('. ', [
            'Hãy reuse đúng Video cũ',
            'Không tạo Article mới',
            'Sửa semantic target sang Đồng hồ vai bò',
            'Đưa video vào loại đồng hồ vai bò',
        ]));

        self::assertSame([], $interpreted['user_claim_candidates']);
        self::assertCount(4, $interpreted['non_semantic_context']['instructions']);
        self::assertSame(['WORKFLOW_INSTRUCTION', 'WORKFLOW_INSTRUCTION', 'WORKFLOW_INSTRUCTION', 'WORKFLOW_INSTRUCTION'], array_column($interpreted['non_semantic_context']['instruction_classes'], 'classification'));
    }

    public function test_user_knowledge_is_atomized_and_keeps_scope_and_attribution_diagnostics(): void
    {
        $interpreted = (new TextInputInterpreter())->interpret(implode("\n", [
            'Odo 36/10 là dòng được nhiều người yêu thích.',
            'Cấu hình 10 côn 10 búa, chơi 2 bài nhạc.',
            'Chiếc đồng hồ trong video được xác nhận là nguyên bản.',
            'Người dùng đánh giá âm thanh tốt.',
            'Cách gọi nữ hoàng âm thanh là nhận xét của cộng đồng.',
        ]), [], ['Odo 36/10']);

        self::assertCount(5, $interpreted['user_claim_candidates']);
        self::assertSame('EXPLICIT_USER_KNOWLEDGE', $interpreted['user_claim_candidates'][0]['provenance']);
        self::assertSame('variant', $interpreted['user_claim_candidates'][1]['scope']);
        self::assertSame('specimen_observation', $interpreted['user_claim_candidates'][2]['scope']);
        self::assertTrue($interpreted['user_claim_candidates'][3]['attributed']);
        self::assertTrue($interpreted['user_claim_candidates'][4]['review_required']);
    }

    public function test_compliance_instruction_is_context_only_and_not_a_knowledge_candidate(): void
    {
        $interpreted = (new TextInputInterpreter())->interpret(
            "Đồng hồ này có 8 côn đồng nguyên bản.\nKhông coi cụm \"được ưa chuộng nhất\" là fact vì chưa có Evidence.",
            [],
            ['852da54d-457a-4397-a16d-52d9452ba766'],
            ['compliance_note' => 'Không project unsupported superiority claim.'],
        );

        self::assertCount(1, $interpreted['user_claim_candidates']);
        self::assertSame('Đồng hồ này có 8 côn đồng nguyên bản.', $interpreted['user_claim_candidates'][0]['text']);
        self::assertSame('variant', $interpreted['user_claim_candidates'][0]['scope']);
        self::assertSame('configuration', $interpreted['user_claim_candidates'][0]['facet']);
        self::assertContains('Không coi cụm "được ưa chuộng nhất" là fact vì chưa có Evidence.', $interpreted['non_semantic_context']['compliance_notes']);
        self::assertContains('Không project unsupported superiority claim.', $interpreted['non_semantic_context']['compliance_notes']);
    }

    public function test_processing_instruction_wording_is_not_promoted_to_knowledge_candidate(): void
    {
        $instruction = "Các từ 'chuẩn mực' và 'sang trọng' chỉ là cảm nhận, không nâng thành fact.";
        $interpreted = (new TextInputInterpreter())->interpret(
            "Âm thanh chậm rãi, ngân nga, dễ nghe.\n{$instruction}",
            [],
            ['Variant A'],
        );

        self::assertCount(1, $interpreted['user_claim_candidates']);
        self::assertSame('Âm thanh chậm rãi, ngân nga, dễ nghe.', $interpreted['user_claim_candidates'][0]['text']);
        self::assertContains($instruction, $interpreted['non_semantic_context']['compliance_notes']);
        self::assertNotContains($instruction, array_column($interpreted['user_claim_candidates'], 'text'));
    }

    public function test_capture_publication_gate_receives_locked_subject_packet(): void
    {
        $repository = new InMemoryCaptureRepository();
        $seenResolution = null;
        $variant = ['id' => 'variant-a', 'type' => 'variant', 'stable_key' => 'nhk:variant:a', 'name' => 'Variant A', 'revision' => 3, 'match' => 'uuid_exact'];
        $coordinator = new EditorialCaptureCoordinator(
            $repository,
            static fn (array $input): array => ['items' => []],
            static fn (array $input): array => ['post_id' => 701, 'state_token' => 'token-701', 'post' => ['post_id' => 701]],
            new TextInputInterpreter(),
            new SubjectResolutionService(static fn (string $hint): array => $hint === 'Variant A' ? [$variant] : []),
            new ClaimRetrievalEngine(static fn (array $subject): array => ['status' => 'available', 'items' => []], static fn (array $subject, array $neighborhood): array => []),
            static fn (array $context): array => ['status' => 'PLANNED', 'writes' => []],
            new ArticleComposer(),
            static fn (array $context): array => ['status' => 'RECONCILED'],
            static function (array $context) use (&$seenResolution): array {
                $seenResolution = $context['subject_resolution'];
                return ['eligible' => false, 'blockers' => ['OWNER_PUBLICATION_REQUIRED']];
            },
            static fn (array $context): array => ['status' => 'verified'],
        );

        $result = $coordinator->execute(['idempotency_key' => 'capture-subject-publication-handoff', 'text' => 'Variant A.', 'subject_hints' => ['Variant A']]);

        self::assertSame('READY_FOR_PUBLICATION', $result->stage, json_encode($result->toArray(), JSON_UNESCAPED_UNICODE));
        self::assertIsArray($seenResolution);
        self::assertSame($variant, $seenResolution['primary']);
    }

    public function test_governance_preserves_interpreted_scope_and_facet_in_knowledge_payload(): void
    {
        $variant = UuidCodec::newV7();
        $proposal = new \NHK\Core\Domain\Governance\Proposal(UuidCodec::newV7(), $variant, 'ingest', [], 'content', null, 'dependency', \NHK\Core\Domain\Governance\ProposalState::DRAFT, idempotencyKey: 'capture:scope-facet', entityType: 'knowledge');
        $governance = $this->createMock(\NHK\Core\Contracts\Governance\GovernedLifecycle::class);
        $governance->expects(self::once())->method('createFromArguments')->with(self::callback(static function (array $arguments): bool {
            $metadata = $arguments['payload']['provenance']['metadata'] ?? [];
            return ($metadata['facet'] ?? '') === 'configuration' && ($metadata['scope'] ?? '') === 'variant';
        }))->willReturn($proposal);
        $governance->expects(self::exactly(2))->method('review')->willReturnOnConsecutiveCalls(
            ['state' => 'draft', 'entity_type' => 'knowledge', 'content_fingerprint' => 'content', 'dependency_fingerprint' => 'dependency'],
            ['state' => 'submitted', 'entity_type' => 'knowledge', 'content_fingerprint' => 'content', 'dependency_fingerprint' => 'dependency'],
        );
        $governance->method('submit')->willReturn($proposal);
        $service = new \NHK\Core\Application\Capture\GovernedCaptureContinuationService($governance, static fn (string $id): array => [], new \NHK\Core\Application\Governance\GovernanceAutomationPolicyResolver(['knowledge'], new class implements \NHK\Core\Contracts\Governance\AutomationPolicyStorage { public function read(): array { return []; } public function write(array $policies): void {} }), static fn (string $capability): bool => true);

        $result = $service->execute('capture-scope-facet', 'capture:scope-facet', [
            'subject_resolution' => ['resolved' => [['id' => $variant, 'type' => 'variant']]],
            'interpretation' => ['user_claim_candidates' => [['text' => 'Có 8 côn đồng nguyên bản.', 'provenance' => 'EXPLICIT_USER_KNOWLEDGE', 'scope' => 'variant', 'facet' => 'configuration']], 'structured_interpretation_packet' => ['semantic_assertions' => [['text' => 'Có 8 côn đồng nguyên bản.']], 'dictionary_owner_commands' => []]],
        ]);

        self::assertSame('REVIEW_REQUIRED', $result['status']);
    }

    public function test_capture_creates_one_draft_for_multiple_assets_and_retries_without_duplicates(): void
    {
        $repository = new InMemoryCaptureRepository();
        $events = [];
        $coordinator = new EditorialCaptureCoordinator(
            $repository,
            static function (array $input) use (&$events): array { $events[] = 'physical'; return ['items' => [
                ['client_file_id' => 'a', 'attachment_id' => 11, 'media_id' => 'media-a', 'attachment_readback_status' => 'verified'],
                ['client_file_id' => 'b', 'attachment_id' => 12, 'media_id' => 'media-b', 'attachment_readback_status' => 'verified'],
            ]]; },
            static function (array $input) use (&$events): array { $events[] = 'draft'; return ['post_id' => 55, 'state_token' => 'token-55', 'post' => ['post_id' => 55]]; },
            new TextInputInterpreter(),
            new SubjectResolutionService(static fn (string $hint): array => []),
            new ClaimRetrievalEngine(static fn (array $subject): array => ['status' => 'available', 'items' => []], static fn (array $subject, array $neighborhood): array => []),
            static function (array $context) use (&$events): array { $events[] = 'semantic'; return ['status' => 'PLANNED', 'writes' => []]; },
            new ArticleComposer(),
            static function (array $context) use (&$events): array { $events[] = 'usage'; return ['status' => 'RECONCILED']; },
            static function (array $context): array { return ['eligible' => false, 'blockers' => ['OWNER_PUBLICATION_REQUIRED']]; },
            static function (array $context): array { return ['status' => 'verified']; },
        );
        $input = ['idempotency_key' => 'capture-1', 'text' => 'Một ghi chú về hai góc chụp.', 'subject_hints' => [], 'files' => ['a', 'b']];

        $first = $coordinator->execute($input);
        $replay = $coordinator->execute($input);

        self::assertSame(55, $first->articleId, json_encode($first->toArray(), JSON_UNESCAPED_UNICODE));
        self::assertCount(2, $first->assets);
        self::assertSame($first->captureId, $replay->captureId);
        self::assertSame(1, substr_count(implode(',', $events), 'physical'));
        self::assertSame(1, substr_count(implode(',', $events), 'draft'));
        self::assertSame('READY_FOR_PUBLICATION', $first->stage);
        self::assertContains('OWNER_PUBLICATION_REQUIRED', $first->diagnostics['publication']['blockers']);
    }

    public function test_same_capture_retry_does_not_duplicate_article_video_or_claim_work(): void
    {
        $repository = new InMemoryCaptureRepository();
        $counts = ['draft' => 0, 'video' => 0, 'claims' => 0, 'semantic' => 0];
        $variant = ['id' => '852da54d-457a-4397-a16d-52d9452ba766', 'type' => 'variant', 'stable_key' => 'nhk:variant:odo.36.8', 'name' => 'Đồng hồ Odo 36/8', 'revision' => 1, 'match' => 'exact_variant_name_reference'];
        $coordinator = new EditorialCaptureCoordinator(
            $repository,
            static fn (array $input): array => ['items' => []],
            static function (array $input) use (&$counts): array { $counts['draft']++; return ['post_id' => 408, 'state_token' => 'token-408', 'post' => ['post_id' => 408]]; },
            new TextInputInterpreter(),
            new SubjectResolutionService(static fn (string $hint): array => $hint === 'Odo 36/8' ? [$variant] : []),
            new ClaimRetrievalEngine(
                static function (array $subject) use (&$counts): array { $counts['claims']++; return ['status' => 'available', 'items' => []]; },
                static function (array $subject, array $neighborhood) use (&$counts): array { $counts['claims']++; return []; },
            ),
            static function (array $context) use (&$counts): array { $counts['semantic']++; return ['status' => 'PLANNED', 'writes' => []]; },
            new ArticleComposer(),
            static fn (array $context): array => ['status' => 'RECONCILED'],
            static fn (array $context): array => ['eligible' => false, 'blockers' => ['OWNER_PUBLICATION_REQUIRED']],
            static fn (array $context): array => ['status' => 'verified'],
            null,
            null,
            null,
            null,
            static function (array $context) use (&$counts): array {
                $counts['video']++;
                return ['items' => [['kind' => 'video', 'video_id' => 'X7QFsESWIvY', 'video_proposal' => ['entity_type' => 'video']]]];
            },
        );
        $input = ['idempotency_key' => 'capture-odo-36-8-replay', 'text' => 'Đồng hồ Odo 36/8.', 'subject_hints' => ['Odo 36/8'], 'video' => ['url' => 'https://www.youtube.com/watch?v=X7QFsESWIvY']];

        $first = $coordinator->execute($input);
        $replay = $coordinator->execute($input);

        self::assertSame($first->captureId, $replay->captureId);
        self::assertNull($replay->articleId);
        self::assertSame(['draft' => 0, 'video' => 1, 'claims' => 4, 'semantic' => 2], $counts);
    }

    public function test_video_input_uses_capture_and_preserves_distinct_video_owner_context(): void
    {
        $repository = new InMemoryCaptureRepository();
        $seen = [];
        $coordinator = new EditorialCaptureCoordinator(
            $repository,
            static fn (array $input): array => ['items' => [['kind' => 'video', 'video_id' => 'video-1', 'video_proposal' => ['entity_type' => 'video']]]],
            static fn (array $input): array => ['post_id' => 58, 'state_token' => 'token-58', 'post' => ['post_id' => 58]],
            new TextInputInterpreter(),
            new SubjectResolutionService(static fn (string $hint): array => []),
            new ClaimRetrievalEngine(static fn (array $subject): array => ['status' => 'available', 'items' => []], static fn (array $subject, array $neighborhood): array => []),
            static function (array $context) use (&$seen): array { $seen = $context['assets']; return ['status' => 'REVIEW_REQUIRED', 'writes' => $context['assets']]; },
            new ArticleComposer(),
            static fn (array $context): array => ['status' => 'RECONCILED'],
            static fn (array $context): array => ['eligible' => false, 'blockers' => ['OWNER_PUBLICATION_REQUIRED']],
            static fn (array $context): array => ['status' => 'verified'],
        );

        $result = $coordinator->execute(['idempotency_key' => 'capture-video-1', 'text' => 'Ghi chú về Video.', 'video' => ['url' => 'https://youtu.be/video-1']]);

        self::assertSame('READY_FOR_PUBLICATION', $result->stage);
        self::assertSame(58, $result->articleId);
        self::assertSame('video', $seen[0]['kind']);
        self::assertSame('video-1', $seen[0]['video_id']);
    }

    public function test_text_article_subject_lock_does_not_enter_video_enrichment(): void
    {
        $repository = new InMemoryCaptureRepository();
        $events = [];
        $mediaContexts = [];
        $variant = [
            'id' => '95873bfe-d978-4eda-a5a2-ce9ba79625df',
            'type' => 'variant',
            'stable_key' => 'nhk:variant:odo.36.10',
            'name' => 'Đồng hồ Odo 36/10',
            'revision' => 2,
            'match' => 'exact_name_or_alias',
        ];
        $coordinator = new EditorialCaptureCoordinator(
            $repository,
            static fn (array $input): array => ['items' => []],
            static fn (array $input): array => ['post_id' => 355, 'state_token' => 'token-355', 'post' => ['post_id' => 355]],
            new TextInputInterpreter(),
            new SubjectResolutionService(fn (string $hint): array => $hint === 'Odo 36/10' ? [$variant] : []),
            new ClaimRetrievalEngine(static fn (array $subject): array => ['status' => 'available', 'items' => []], static fn (array $subject, array $neighborhood): array => []),
            static function (array $context): array { return ['status' => 'REVIEW_REQUIRED', 'writes' => []]; },
            new ArticleComposer(),
            static function (array $context) use (&$mediaContexts): array { $mediaContexts[] = $context; return ['status' => 'RECONCILED']; },
            static fn (array $context): array => ['eligible' => false, 'blockers' => ['OWNER_PUBLICATION_REQUIRED']],
            static fn (array $context): array => ['status' => 'verified'],
            null,
            null,
            null,
            null,
            static function (array $context) use (&$events): array {
                $events[] = $context;
                return ['items' => [['kind' => 'video', 'video_id' => 'video-odo-36-10', 'video_proposal' => ['entity_type' => 'video']]]];
            },
        );

        $result = $coordinator->execute([
            'idempotency_key' => 'capture-odo-36-10-handoff',
            'intent' => 'TEXT_ARTICLE',
            'text' => 'Odo 36/10 có 10 côn 10 búa và chơi 2 bài nhạc.',
            'subject_hints' => ['Odo 36/10'],
            'video' => ['url' => 'https://www.youtube.com/watch?v=oRfvArkX8NA', 'user_hint' => 'Odo 36/10'],
        ]);

        self::assertSame('READY_FOR_PUBLICATION', $result->stage);
        self::assertCount(0, $events);
        self::assertSame($variant, $mediaContexts[0]['subject_resolution']['primary']);
        self::assertSame($variant['id'], $mediaContexts[0]['subject_resolution_packet']['canonical_subject_id']);
        self::assertSame($variant['type'], $mediaContexts[0]['subject_resolution_packet']['entity_type']);
    }

    public function test_fresh_video_user_hint_becomes_one_subject_handoff_before_semantic_reconciliation(): void
    {
        $repository = new InMemoryCaptureRepository();
        $variant = [
            'id' => '852da54d-457a-4397-a16d-52d9452ba766',
            'type' => 'variant',
            'stable_key' => 'nhk:variant:odo.36.8',
            'name' => 'Đồng hồ Odo 36/8',
            'revision' => 1,
            'match' => 'exact_name_or_alias',
        ];
        $seen = [];
        $coordinator = new EditorialCaptureCoordinator(
            $repository,
            static fn (array $input): array => ['items' => []],
            static fn (array $input): array => ['post_id' => 453, 'state_token' => 'state-453'],
            new TextInputInterpreter(),
            new SubjectResolutionService(static fn (string $hint): array => []),
            new ClaimRetrievalEngine(static fn (array $subject): array => ['status' => 'available', 'items' => []], static fn (array $subject, array $neighborhood): array => []),
            static function (array $context) use (&$seen): array {
                $seen['semantic'] = $context['subject_resolution'];
                $seen['assets'] = $context['assets'];
                return ['status' => 'REVIEW_REQUIRED', 'writes' => []];
            },
            new ArticleComposer(),
            static fn (array $context): array => ['status' => 'RECONCILED'],
            static fn (array $context): array => ['eligible' => false, 'blockers' => ['OWNER_PUBLICATION_REQUIRED']],
            static fn (array $context): array => ['status' => 'verified'],
            null,
            null,
            null,
            null,
            static function (array $context) use ($variant): array {
                $packet = $variant;
                return ['status' => 'verified', 'video_preview' => ['package' => ['subject_resolution_packet' => $packet]], 'items' => [[
                    'kind' => 'video',
                    'video_id' => 'video-fresh-handoff',
                    'video_preview' => ['package' => ['subject_resolution_packet' => $packet]],
                    'video_proposal' => ['entity_type' => 'video', 'operation' => 'ingest', 'payload' => ['metadata' => ['subject_resolution_packet' => $packet]]],
                ]]];
            },
        );

        $result = $coordinator->execute([
            'idempotency_key' => 'capture-video-fresh-subject-handoff',
            'intent' => 'VIDEO',
            'text' => 'Bản ghi từ video.',
            'video' => ['url' => 'https://youtu.be/dQw4w9WgXcQ', 'user_hint' => 'Video ghi lại Đồng hồ Odo 36/8 đang chạy.'],
        ]);

        self::assertNull($result->articleId);
        self::assertSame($variant['id'], $seen['semantic']['primary']['id']);
        self::assertSame($variant['id'], $seen['assets'][0]['video_proposal']['payload']['metadata']['subject_resolution_packet']['id']);
        self::assertSame($variant['id'], $result->diagnostics['subjects']['primary']['id']);
    }

    public function test_interrupted_video_preview_persists_adapter_subject_packet_for_capture_recovery(): void
    {
        $repository = new InMemoryCaptureRepository();
        $classification = [
            'id' => '5c1cb4f1-3e5f-4c0e-9b4c-3dc6d7f1e4f7',
            'type' => 'classification',
            'stable_key' => 'nhk:classification:mantel-clock',
            'name' => 'Đồng hồ để bàn',
            'revision' => 4,
            'match' => 'video_classification_exact',
        ];
        $enrichmentCalls = 0;
        $coordinator = new EditorialCaptureCoordinator(
            captures: $repository,
            physicalIngest: static fn (array $input): array => ['items' => []],
            draftCreator: static fn (array $input): array => ['post_id' => 0],
            interpreter: new TextInputInterpreter(),
            subjects: new SubjectResolutionService(static fn (string $hint): array => []),
            claims: new ClaimRetrievalEngine(static fn (array $subject): array => ['status' => 'available', 'items' => []], static fn (array $subject, array $neighborhood): array => []),
            semanticWriteBack: static fn (array $context): array => ['status' => 'REVIEW_REQUIRED', 'writes' => []],
            composer: new ArticleComposer(),
            mediaReconcile: static fn (array $context): array => ['status' => 'RECONCILED'],
            publicationGate: static fn (array $context): array => ['eligible' => false, 'blockers' => ['OWNER_PUBLICATION_REQUIRED']],
            finalReadBack: static fn (array $context): array => ['status' => 'verified'],
            videoEnrichment: static function (array $context) use ($classification, &$enrichmentCalls): array {
                $enrichmentCalls++;
                return [
                    'status' => 'verified',
                    'video_preview' => ['package' => ['subject_resolution_packet' => $classification]],
                    'items' => [[
                        'kind' => 'video',
                        'video_id' => 'aBcDeFgHiJk',
                        'video_preview' => ['package' => ['subject_resolution_packet' => $classification]],
                        'video_proposal' => ['entity_type' => 'video', 'operation' => 'ingest', 'payload' => ['metadata' => []]],
                    ]],
                ];
            },
            contentPreparation: new ContentPreparationOrchestrator(new SubjectResolutionService(static fn (string $hint): array => [])),
            subjectBinding: new CaptureSubjectBindingRecovery($repository),
        );

        $result = $coordinator->execute([
            'idempotency_key' => 'capture-interrupted-preview-subject-handoff',
            'intent' => 'VIDEO',
            'text' => 'Bản ghi video về đồng hồ để bàn.',
            'video' => ['url' => 'https://youtu.be/aBcDeFgHiJk'],
        ]);
        $replay = $coordinator->execute([
            'idempotency_key' => 'capture-interrupted-preview-subject-handoff',
            'intent' => 'VIDEO',
            'text' => 'Bản ghi video về đồng hồ để bàn.',
            'video' => ['url' => 'https://youtu.be/aBcDeFgHiJk'],
        ]);

        self::assertSame('resolved', $result->diagnostics['subject_resolution_packet']['status'] ?? null, json_encode($result->toArray(), JSON_UNESCAPED_UNICODE));
        self::assertSame($classification['id'], $result->context['subject_resolution_packet']['canonical_subject_id'] ?? null);
        self::assertSame($classification['id'], $result->diagnostics['subjects']['primary']['id'] ?? null);
        self::assertSame($classification['id'], $result->assets[0]['video_proposal']['payload']['metadata']['subject_resolution_packet']['canonical_subject_id'] ?? null);
        self::assertTrue(CaptureCurrentOutcomeReducer::retryEligibility($result)['eligible'], json_encode(CaptureCurrentOutcomeReducer::currentDecision($result), JSON_UNESCAPED_UNICODE));
        self::assertSame($result->captureId, $replay->captureId);
        self::assertCount(1, $replay->assets);
        self::assertSame(1, $enrichmentCalls);
    }

    public function test_fresh_video_subject_handoff_mismatch_fails_explicitly(): void
    {
        $repository = new InMemoryCaptureRepository();
        $variant = ['id' => '852da54d-457a-4397-a16d-52d9452ba766', 'type' => 'variant', 'name' => 'Odo 36/8'];
        $other = ['id' => '95873bfe-d978-4eda-a5a2-ce9ba79625df', 'type' => 'variant', 'name' => 'Odo 36/10'];
        $coordinator = new EditorialCaptureCoordinator(
            $repository,
            static fn (array $input): array => ['items' => []],
            static fn (array $input): array => ['post_id' => 454, 'state_token' => 'state-454'],
            new TextInputInterpreter(),
            new SubjectResolutionService(static fn (string $hint): array => $hint === 'Odo 36/8' ? [$variant] : []),
            new ClaimRetrievalEngine(static fn (array $subject): array => ['status' => 'available', 'items' => []], static fn (array $subject, array $neighborhood): array => []),
            static fn (array $context): array => ['status' => 'REVIEW_REQUIRED', 'writes' => []],
            new ArticleComposer(),
            static fn (array $context): array => ['status' => 'RECONCILED'],
            static fn (array $context): array => ['eligible' => false, 'blockers' => ['OWNER_PUBLICATION_REQUIRED']],
            static fn (array $context): array => ['status' => 'verified'],
            null,
            null,
            null,
            null,
            static function () use ($other): array {
                return ['status' => 'verified', 'video_preview' => ['package' => ['subject_resolution_packet' => $other]], 'items' => []];
            },
        );

        $result = $coordinator->execute(['idempotency_key' => 'capture-video-handoff-mismatch', 'text' => 'Bản ghi.', 'video' => ['url' => 'https://youtu.be/abcDEF12346', 'user_hint' => 'Odo 36/8']]);

        self::assertSame('FAILED_RETRYABLE', $result->status);
        self::assertStringContainsString('VIDEO_SUBJECT_HANDOFF_INVARIANT_FAILED', $result->diagnostics['failure']['code']);
    }

    public function test_invalid_media_blueprint_is_system_blocked_not_retryable(): void
    {
        $repository = new InMemoryCaptureRepository();
        $coordinator = new EditorialCaptureCoordinator(
            $repository,
            static fn (array $input): array => ['items' => []],
            static fn (array $input): array => ['post_id' => 355, 'state_token' => 'token-355', 'post' => ['post_id' => 355]],
            new TextInputInterpreter(),
            new SubjectResolutionService(static fn (string $hint): array => []),
            new ClaimRetrievalEngine(static fn (array $subject): array => ['status' => 'available', 'items' => []], static fn (array $subject, array $neighborhood): array => []),
            static fn (array $context): array => ['status' => 'REVIEW_REQUIRED', 'writes' => []],
            new ArticleComposer(),
            static function (array $context): array { throw new \InvalidArgumentException('Article Media Blueprint is invalid.'); },
            static fn (array $context): array => ['eligible' => false, 'blockers' => ['OWNER_PUBLICATION_REQUIRED']],
            static fn (array $context): array => ['status' => 'verified'],
        );

        $result = $coordinator->execute(['idempotency_key' => 'capture-invalid-blueprint', 'text' => 'Ghi chú.']);

        self::assertSame('SYSTEM_BLOCKED', $result->status);
        self::assertSame('ARTICLE_MEDIA_BLUEPRINT_IS_INVALID_', $result->diagnostics['failure']['code']);
    }

    public function test_multipart_fingerprint_binds_file_content_without_array_cast_warnings(): void
    {
        $repository = new InMemoryCaptureRepository();
        $coordinator = new EditorialCaptureCoordinator(
            $repository,
            static fn (array $input): array => ['items' => []],
            static fn (array $input): array => ['post_id' => 56, 'state_token' => 'token-56', 'post' => ['post_id' => 56]],
            new TextInputInterpreter(),
            new SubjectResolutionService(static fn (string $hint): array => []),
            new ClaimRetrievalEngine(static fn (array $subject): array => ['status' => 'available', 'items' => []], static fn (array $subject, array $neighborhood): array => []),
            static fn (array $context): array => ['status' => 'REVIEW_REQUIRED', 'writes' => []],
            new ArticleComposer(),
            static fn (array $context): array => ['status' => 'RECONCILED'],
            static fn (array $context): array => ['eligible' => false, 'blockers' => ['OWNER_PUBLICATION_REQUIRED']],
            static fn (array $context): array => ['status' => 'verified'],
        );

        $firstPath = tempnam(sys_get_temp_dir(), 'nhk-capture-');
        $secondPath = tempnam(sys_get_temp_dir(), 'nhk-capture-');
        self::assertIsString($firstPath);
        self::assertIsString($secondPath);
        file_put_contents($firstPath, 'first image');
        file_put_contents($secondPath, 'second image');
        $input = static fn (string $path): array => [
            'idempotency_key' => 'capture-multipart-fingerprint',
            'text' => 'Multipart fingerprint test.',
            'files' => ['files' => [
                'name' => ['capture.jpg'],
                'size' => [filesize($path)],
                'tmp_name' => [$path],
            ]],
        ];

        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        });
        try {
            $first = $coordinator->execute($input($firstPath));
        } finally {
            restore_error_handler();
        }
        $conflict = $coordinator->execute($input($secondPath));
        @unlink($firstPath);
        @unlink($secondPath);

        self::assertSame('READY_FOR_PUBLICATION', $first->stage);
        self::assertSame('IDEMPOTENCY_CONFLICT', $conflict->status);
        self::assertSame('CAPTURE_IDEMPOTENCY_KEY_REUSED', $conflict->diagnostics['failure']['code']);
    }

    public function test_publication_state_token_refresh_converges_without_replaying_stale_plan(): void
    {
        $repository = new InMemoryCaptureRepository();
        $publicationCalls = 0;
        $publisherToken = '';
        $coordinator = new EditorialCaptureCoordinator(
            $repository,
            static fn (array $input): array => ['items' => []],
            static fn (array $input): array => ['post_id' => 57, 'state_token' => 'token-old', 'post' => ['post_id' => 57]],
            new TextInputInterpreter(),
            new SubjectResolutionService(static fn (string $hint): array => []),
            new ClaimRetrievalEngine(static fn (array $subject): array => ['status' => 'available', 'items' => []], static fn (array $subject, array $neighborhood): array => []),
            static fn (array $context): array => ['status' => 'REVIEW_REQUIRED', 'writes' => []],
            new ArticleComposer(),
            static fn (array $context): array => ['status' => 'RECONCILED'],
            static function (array $context) use (&$publicationCalls): array {
                $publicationCalls++;
                return $publicationCalls === 1
                    ? ['eligible' => false, 'blockers' => ['EDITORIAL_CAS_REQUIRED']]
                    : ['eligible' => true, 'blockers' => [], 'state_token' => 'token-current'];
            },
            static fn (array $context): array => ['status' => 'verified'],
            null,
            null,
            static function (array $context) use (&$publisherToken): array {
                $publisherToken = (string) ($context['expected_state_token'] ?? '');
                return ['ok' => true, 'post' => ['status' => 'publish']];
            },
        );

        $result = $coordinator->execute(['idempotency_key' => 'capture-publication-refresh', 'text' => 'Bài đã được xác minh.', 'publish' => true]);

        self::assertSame('PUBLISHED', $result->stage);
        self::assertSame(2, $publicationCalls);
        self::assertSame('token-current', $publisherToken);
    }

    public function test_dictionary_owner_apply_waits_for_checkpoint_and_survives_later_subject_review(): void
    {
        $ownerCalls = 0;
        $this->registerNaturalDictionaryPlan($ownerCalls);
        $wrong = '11111111-1111-4111-8111-111111111111';
        $right = '22222222-2222-4222-8222-222222222222';
        $coordinator = $this->captureCoordinator(
            new SubjectResolutionService(fn (string $hint): array => match ($hint) {
                $wrong => [['id' => $wrong, 'type' => 'model', 'name' => 'Wrong subject', 'revision' => 1]],
                'Right subject' => [['id' => $right, 'type' => 'model', 'name' => 'Right subject', 'revision' => 1]],
                default => [],
            }),
        );

        $result = $coordinator->execute([
            'idempotency_key' => 'capture-dictionary-checkpoint',
            'text' => 'Bổ sung vào từ điển kính rào nghĩa là một chi tiết.',
            'canonical_uuid' => $wrong,
            'subject_hints' => ['Right subject'],
        ]);

        self::assertSame('REVIEW_REQUIRED', $result->status, json_encode($result->toArray(), JSON_UNESCAPED_UNICODE));
        self::assertSame('APPLIED', $result->diagnostics['dictionary_owner_apply']['status'] ?? null, json_encode($result->toArray(), JSON_UNESCAPED_UNICODE));
        self::assertSame('SUBJECT_CONFLICT_REVIEW_REQUIRED', $result->diagnostics['failure_code'] ?? null);
        self::assertSame('COMPLETED', $result->phaseReceipts['DICTIONARY_OWNER_APPLIED']['latest']['status']);
        self::assertSame(1, $ownerCalls);
        self::assertSame('AVAILABLE', $result->diagnostics['dictionary_observation']['status']);
    }

    public function test_dictionary_owner_apply_is_not_replayed_after_checkpoint_review(): void
    {
        $ownerCalls = 0;
        $this->registerNaturalDictionaryPlan($ownerCalls);
        $wrong = '33333333-3333-4333-8333-333333333333';
        $right = '44444444-4444-4444-8444-444444444444';
        $coordinator = $this->captureCoordinator(
            new SubjectResolutionService(fn (string $hint): array => match ($hint) {
                $wrong => [['id' => $wrong, 'type' => 'model', 'name' => 'Wrong subject', 'revision' => 1]],
                'Right subject' => [['id' => $right, 'type' => 'model', 'name' => 'Right subject', 'revision' => 1]],
                default => [],
            }),
        );
        $input = ['idempotency_key' => 'capture-dictionary-replay', 'text' => 'Bổ sung vào từ điển kính rào nghĩa là một chi tiết.', 'canonical_uuid' => $wrong, 'subject_hints' => ['Right subject']];

        $first = $coordinator->execute($input);
        $second = $coordinator->execute($input);

        self::assertSame('APPLIED', $first->diagnostics['dictionary_owner_apply']['status']);
        self::assertSame('APPLIED', $second->diagnostics['dictionary_owner_apply']['status']);
        self::assertSame(1, $ownerCalls);
        self::assertSame('COMPLETED', $second->phaseReceipts['DICTIONARY_OWNER_APPLIED']['latest']['status']);
    }

    public function test_dictionary_owner_apply_does_not_run_when_capture_fails_before_checkpoint(): void
    {
        $ownerCalls = 0;
        $this->registerNaturalDictionaryPlan($ownerCalls);
        $coordinator = new EditorialCaptureCoordinator(
            new InMemoryCaptureRepository(),
            static fn (array $input): array => throw new \RuntimeException('PHYSICAL_INGEST_FAILED'),
            static fn (array $input): array => ['post_id' => 99],
            new TextInputInterpreter(),
            new SubjectResolutionService(static fn (string $hint): array => []),
            new ClaimRetrievalEngine(static fn (array $subject): array => ['status' => 'available', 'items' => []], static fn (array $subject, array $neighborhood): array => []),
            static fn (array $context): array => ['status' => 'PLANNED', 'writes' => []],
            new ArticleComposer(),
            static fn (array $context): array => ['status' => 'RECONCILED'],
            static fn (array $context): array => ['eligible' => false, 'blockers' => ['OWNER_PUBLICATION_REQUIRED']],
            static fn (array $context): array => ['status' => 'verified'],
        );

        $result = $coordinator->execute(['idempotency_key' => 'capture-dictionary-before-checkpoint', 'text' => 'Bổ sung vào từ điển kính rào nghĩa là một chi tiết.']);

        self::assertSame(0, $ownerCalls);
        self::assertArrayNotHasKey('dictionary_owner_apply', $result->diagnostics);
    }

    public function test_standalone_dictionary_create_does_not_require_subject_or_create_article_knowledge_or_graph(): void
    {
        $ownerCalls = 0;
        $definition = 'Từ tượng thanh dùng trong giới chơi đồng hồ cơ để mô phỏng tiếng chuông có hai âm luân phiên hoặc hai tiếng nối tiếp; không tự xác định bản nhạc hay cấu hình bộ gõ.';
        $this->registerNaturalDictionaryPlan($ownerCalls, 'Bính boong', $definition);
        $draftCalls = 0;
        $knowledgeCalls = 0;
        $coordinator = new EditorialCaptureCoordinator(
            new InMemoryCaptureRepository(),
            static fn (array $input): array => ['items' => []],
            static function (array $input) use (&$draftCalls): array { ++$draftCalls; return ['post_id' => 99, 'state_token' => 'token-99', 'post' => ['post_id' => 99]]; },
            new TextInputInterpreter(),
            new SubjectResolutionService(static fn (string $hint): array => []),
            new ClaimRetrievalEngine(static fn (array $subject): array => ['status' => 'available', 'items' => []], static fn (array $subject, array $neighborhood): array => []),
            static function (array $context) use (&$knowledgeCalls): array { ++$knowledgeCalls; return ['status' => 'APPLIED', 'writes' => []]; },
            new ArticleComposer(),
            static fn (array $context): array => ['status' => 'RECONCILED'],
            static fn (array $context): array => ['eligible' => false, 'blockers' => ['OWNER_PUBLICATION_REQUIRED']],
            static fn (array $context): array => ['status' => 'verified'],
        );

        $input = [
            'idempotency_key' => 'capture-binh-boong-create',
            'text' => 'Bính boong là tiếng chuông có hai âm luân phiên.',
            'dictionary_owner_plan' => [
                'operation' => 'CREATE',
                'term' => 'Bính boong',
                'definition' => $definition,
            ],
        ];
        $result = $coordinator->execute($input);
        $replay = $coordinator->execute($input);

        self::assertSame('APPLIED', $result->diagnostics['dictionary_owner_apply']['status'] ?? null, json_encode($result->toArray(), JSON_UNESCAPED_UNICODE));
        self::assertSame('entry-readback', $result->diagnostics['dictionary_owner_apply']['canonical_readback']['entry_id'] ?? null);
        self::assertSame(1, $ownerCalls);
        self::assertSame('entry-readback', $replay->diagnostics['dictionary_owner_apply']['canonical_readback']['entry_id'] ?? null);
        self::assertSame($result->diagnostics['dictionary_owner_apply']['canonical_readback'], $replay->diagnostics['dictionary_owner_apply']['canonical_readback']);
        self::assertSame(0, $draftCalls);
        self::assertSame(0, $knowledgeCalls);
        self::assertSame('COMPLETE', $result->status, json_encode($result->toArray(), JSON_UNESCAPED_UNICODE));
        self::assertNotContains('PRIMARY_SUBJECT_AMBIGUOUS', (array) ($result->diagnostics['failure_code'] ?? ''));
        self::assertSame('DRAFT', $result->diagnostics['dictionary_owner_apply']['canonical_readback']['status'] ?? 'DRAFT');
    }

    public function test_typed_dictionary_create_reuses_canonical_existing_entry_without_article_or_mutation(): void
    {
        $ownerCalls = 0;
        $candidate = ['entry_id' => 'existing-entry', 'entry_revision' => 3, 'sense_id' => 'existing-sense', 'sense_revision' => 2];
        $resolution = DictionaryPreCreateResolution::fromDecision(DictionaryPreCreateResolution::REUSE_EXISTING, 'kính rào', [], [$candidate], [], ['reason' => 'EXACT_REUSE_FIRST']);
        DictionaryObservationRegistry::register(
            static fn (string $kind, string $id, string $text, array $context = [], array $hints = []): array => ['status' => 'AVAILABLE', 'blocking' => false],
            static fn (string $kind, string $text, array $context = [], array $hints = []): array => ['status' => 'AVAILABLE'],
            static fn (string $kind, string $id, string $text, array $context = [], array $observation = []): array => [
                'status' => 'READY', 'operation' => 'REUSE', 'term' => 'kính rào', 'context' => [], 'pre_create_resolution' => $resolution->toArray(),
            ],
            static function (array $plan, string $key) use (&$ownerCalls, $candidate): array {
                if (($plan['operation'] ?? '') !== 'REUSE') { ++$ownerCalls; throw new \LogicException('Reuse must not call a Dictionary mutation.'); }
                return ['status' => 'REUSED', 'dictionary_mutation' => false, 'canonical_readback' => $candidate];
            },
        );
        $coordinator = $this->captureCoordinator(new SubjectResolutionService(static fn (string $hint): array => []));
        $input = [
            'idempotency_key' => 'typed-dictionary-existing-entry',
            'text' => 'Kính rào là một chi tiết.',
            'dictionary_owner_plan' => ['operation' => 'CREATE', 'term' => 'kính rào', 'definition' => 'một chi tiết'],
        ];
        $result = $coordinator->execute($input);
        $replay = $coordinator->execute($input);

        self::assertSame('REUSED', $result->diagnostics['dictionary_owner_apply']['status'] ?? null, json_encode($result->toArray(), JSON_UNESCAPED_UNICODE));
        self::assertSame($candidate, $result->diagnostics['dictionary_owner_apply']['canonical_readback']);
        self::assertSame($result->diagnostics['dictionary_owner_apply'], $replay->diagnostics['dictionary_owner_apply']);
        self::assertSame(0, $ownerCalls);
        self::assertNull($result->articleId);
        self::assertSame('SKIPPED', $result->diagnostics['semantic_write_back']['status']);
        self::assertSame('COMPLETE', $result->status);
    }

    private function registerNaturalDictionaryPlan(int &$ownerCalls, string $term = 'kính rào', string $definition = 'một chi tiết'): void
    {
        $resolution = DictionaryPreCreateResolution::fromDecision(DictionaryPreCreateResolution::CREATE_NEW, $term, [], [], [], ['reason' => 'TEST_SERVER_PLAN']);
        DictionaryObservationRegistry::register(
            static fn (string $kind, string $id, string $text, array $context = [], array $hints = []): array => ['status' => 'AVAILABLE', 'blocking' => false],
            static fn (string $kind, string $text, array $context = [], array $hints = []): array => ['status' => 'AVAILABLE'],
            static function (string $kind, string $id, string $text, array $context = [], array $observation = []) use ($resolution, $term, $definition): array {
                return ['status' => 'READY', 'operation' => 'CREATE', 'term' => $term, 'preferred_form' => $term, 'definition' => $definition, 'context' => [], 'expected_revision' => 0, 'pre_create_resolution' => $resolution->toArray()];
            },
            static function (array $plan, string $key) use (&$ownerCalls): array { ++$ownerCalls; return ['status' => 'APPLIED', 'dictionary_mutation' => true, 'canonical_readback' => ['entry_id' => 'entry-readback', 'sense_ids' => ['sense-readback'], 'revision' => 2]]; },
        );
    }

    private function captureCoordinator(SubjectResolutionService $subjects): EditorialCaptureCoordinator
    {
        return new EditorialCaptureCoordinator(
            new InMemoryCaptureRepository(),
            static fn (array $input): array => ['items' => []],
            static fn (array $input): array => ['post_id' => 99, 'state_token' => 'token-99', 'post' => ['post_id' => 99]],
            new TextInputInterpreter(),
            $subjects,
            new ClaimRetrievalEngine(static fn (array $subject): array => ['status' => 'available', 'items' => []], static fn (array $subject, array $neighborhood): array => []),
            static fn (array $context): array => ['status' => 'PLANNED', 'writes' => []],
            new ArticleComposer(),
            static fn (array $context): array => ['status' => 'RECONCILED'],
            static fn (array $context): array => ['eligible' => false, 'blockers' => ['OWNER_PUBLICATION_REQUIRED']],
            static fn (array $context): array => ['status' => 'verified'],
        );
    }
}

final class InMemoryCaptureRepository implements CaptureRepository
{
    /** @var array<string,CaptureRecord> */
    public array $records = [];

    public function findByIdempotencyKey(string $key): ?CaptureRecord { return $this->records[$key] ?? null; }
    public function findById(string $captureId): ?CaptureRecord { foreach ($this->records as $record) if ($record->captureId === $captureId) return $record; return null; }
    public function create(CaptureRecord $record): CaptureRecord { return $this->records[$record->idempotencyKey] ??= $record; }
    public function save(CaptureRecord $record): CaptureRecord { return $this->records[$record->idempotencyKey] = $record; }
}
