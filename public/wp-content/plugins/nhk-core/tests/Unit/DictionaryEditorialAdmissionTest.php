<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Dictionary\DictionaryEditorialAdmission;
use PHPUnit\Framework\TestCase;

final class DictionaryEditorialAdmissionTest extends TestCase
{
    private function packet(): array
    {
        return [
            'idempotency_key' => 'dictionary-test-1',
            'documentation_checkpoint' => ['manifest_hash' => str_repeat('a', 64), 'documentation_version' => str_repeat('b', 64)],
            'purpose' => 'EDITORIAL',
            'intent' => 'KNOWLEDGE_DELTA',
            'text' => 'Bổ sung mục từ quả lắc thử nghiệm.',
            'dictionary_owner_plan' => ['operation' => 'CREATE', 'term' => 'quả lắc thử nghiệm', 'definition' => 'Một thuật ngữ thử nghiệm.'],
        ];
    }

    public function test_exact_dictionary_capture_requires_activation_and_curator_capability_in_production(): void
    {
        $packet = $this->packet();
        self::assertSame('DICTIONARY_EDITORIAL_NOT_ENABLED', DictionaryEditorialAdmission::decision($packet, 'production', false, static fn (string $cap): bool => true)['code']);
        self::assertSame('DICTIONARY_EDITORIAL_CAPABILITY_REQUIRED', DictionaryEditorialAdmission::decision($packet, 'production', true, static fn (string $cap): bool => false)['code']);
        self::assertTrue(DictionaryEditorialAdmission::decision($packet, 'production', true, static fn (string $cap): bool => $cap === 'nhk_curate_dictionary')['allowed']);
    }

    public function test_staging_does_not_accept_a_production_editorial_activation_as_scope(): void
    {
        self::assertSame('DICTIONARY_STAGING_SCOPE_REQUIRED', DictionaryEditorialAdmission::decision(
            $this->packet(), 'staging', true, static fn (): bool => true,
        )['code']);
    }

    public function test_dictionary_packet_requires_explicit_editorial_purpose_and_knowledge_delta_intent(): void
    {
        $packet = $this->packet();
        unset($packet['purpose']);
        self::assertSame('DICTIONARY_EDITORIAL_SCOPE_INVALID', DictionaryEditorialAdmission::decision($packet, 'production', true, static fn (string $cap): bool => true)['code']);
        $packet = $this->packet();
        unset($packet['intent']);
        self::assertSame('DICTIONARY_EDITORIAL_SCOPE_INVALID', DictionaryEditorialAdmission::decision($packet, 'production', true, static fn (string $cap): bool => true)['code']);
    }

    public function test_dictionary_capture_rejects_authority_article_and_publication_smuggling(): void
    {
        $packet = $this->packet();
        foreach ([
            ['purpose' => 'AUTHORITY'],
            ['authority_intent' => ['mode' => 'PLAN']],
            ['relationship_operations' => [['operation' => 'ADD']]],
            ['publish' => true],
            ['intent' => 'TEXT_ARTICLE'],
            ['video' => ['url' => 'https://example.test/video']],
            ['media_ids' => ['00000000-0000-4000-8000-000000000001']],
            ['capture_id' => '00000000-0000-4000-8000-000000000001'],
        ] as $delta) {
            self::assertSame('DICTIONARY_EDITORIAL_SCOPE_INVALID', DictionaryEditorialAdmission::decision(array_replace($packet, $delta), 'production', true, static fn (string $cap): bool => true)['code']);
        }
    }

    public function test_editorial_scope_preserves_supported_context_and_rejects_unknown_or_malformed_fields(): void
    {
        $packet = $this->packet();
        $packet['dictionary_owner_plan']['context'] = ['usage_scope' => ['Giới sưu tầm'], 'usage_notes' => ['Cách gọi trong trao đổi.']];
        self::assertNull(DictionaryEditorialAdmission::shapeCode($packet));
        foreach ([
            ['semantic_reference' => ['type' => 'component']],
            ['provenance' => ['source' => 'Verified']],
            ['domain' => ['scope' => 'horology']],
            ['usage_notes' => 'Dạng không được hỗ trợ'],
        ] as $context) {
            $packet['dictionary_owner_plan']['context'] = $context;
            self::assertSame('DICTIONARY_EDITORIAL_SCOPE_INVALID', DictionaryEditorialAdmission::shapeCode($packet));
        }
    }

    public function test_untyped_capture_is_not_dictionary_editorial_admission(): void
    {
        $packet = $this->packet();
        unset($packet['dictionary_owner_plan']);
        self::assertFalse(DictionaryEditorialAdmission::isRequest($packet));
    }

    public function test_natural_dictionary_command_requires_an_explicit_typed_packet(): void
    {
        self::assertTrue(DictionaryEditorialAdmission::isUntypedNaturalCommand(['text' => 'Tạo mục từ côn hoa thị với định nghĩa là tên gọi bộ côn.']));
        self::assertFalse(DictionaryEditorialAdmission::isUntypedNaturalCommand($this->packet()));
        self::assertFalse(DictionaryEditorialAdmission::isUntypedNaturalCommand(['text' => 'Bài viết về đồng hồ Odo.']));
    }

    public function test_production_candidate_observation_is_capability_and_activation_gated(): void
    {
        self::assertFalse(DictionaryEditorialAdmission::mayPersistObservation('production', false, static fn (string $cap): bool => true));
        self::assertFalse(DictionaryEditorialAdmission::mayPersistObservation('production', true, static fn (string $cap): bool => false));
        self::assertTrue(DictionaryEditorialAdmission::mayPersistObservation('production', true, static fn (string $cap): bool => $cap === 'nhk_curate_dictionary'));
        self::assertTrue(DictionaryEditorialAdmission::mayPersistObservation('staging', false, static fn (string $cap): bool => false));
    }
}
