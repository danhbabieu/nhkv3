<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Dictionary\DictionaryEditorialBatch;
use PHPUnit\Framework\TestCase;

final class DictionaryEditorialBatchTest extends TestCase
{
    public function test_one_failed_item_does_not_erase_or_block_other_items(): void
    {
        $calls = [];
        $result = (new DictionaryEditorialBatch())->process([
            'idempotency_key' => 'lexical-batch-1',
            'documentation_checkpoint' => ['manifest_hash' => str_repeat('a', 64), 'documentation_version' => str_repeat('b', 64)],
            'dictionary_items' => [
                ['item_key' => 'first', 'text' => 'Từ thứ nhất', 'dictionary_owner_plan' => ['operation' => 'CREATE', 'term' => 'Từ thứ nhất', 'definition' => 'Nghĩa thứ nhất.']],
                ['item_key' => 'bad', 'text' => 'Từ lỗi', 'dictionary_owner_plan' => ['operation' => 'CREATE', 'term' => 'Từ lỗi', 'definition' => 'Nghĩa lỗi.']],
                ['item_key' => 'last', 'text' => 'Từ cuối', 'dictionary_owner_plan' => ['operation' => 'ENRICH', 'term' => 'Từ cuối', 'definition' => 'Nghĩa bổ sung.']],
            ],
        ], static function (array $packet) use (&$calls): array {
            $calls[] = $packet['idempotency_key'];
            if (str_ends_with($packet['idempotency_key'], ':bad')) return ['isError' => true, 'structuredContent' => ['error' => ['code' => 'DICTIONARY_PRE_CREATE_REVIEW_REQUIRED']]];
            return ['isError' => false, 'structuredContent' => ['status' => 'APPLIED', 'capture_id' => $packet['idempotency_key'], 'canonical_readback' => ['entry_id' => $packet['idempotency_key']]]];
        });

        self::assertSame(['lexical-batch-1:first', 'lexical-batch-1:bad', 'lexical-batch-1:last'], $calls);
        self::assertSame(['APPLIED', 'REVIEW_REQUIRED', 'APPLIED'], array_column($result['items'], 'outcome'));
        self::assertSame(2, $result['applied_count']);
    }

    public function test_batch_rejects_duplicate_item_keys_before_any_write(): void
    {
        $this->expectExceptionMessage('DICTIONARY_BATCH_ITEM_KEY_DUPLICATE');
        (new DictionaryEditorialBatch())->process(['idempotency_key' => 'x', 'documentation_checkpoint' => [], 'dictionary_items' => [
            ['item_key' => 'same', 'dictionary_owner_plan' => []],
            ['item_key' => 'same', 'dictionary_owner_plan' => []],
        ]], static fn (array $packet): array => throw new \LogicException('must not call'));
    }

    public function test_batch_does_not_treat_capture_readback_as_dictionary_write_proof(): void
    {
        $input = ['idempotency_key' => 'batch-capture-receipt', 'documentation_checkpoint' => [], 'dictionary_items' => [[
            'item_key' => 'one', 'text' => 'Côn', 'dictionary_owner_plan' => ['operation' => 'CREATE', 'term' => 'Côn', 'definition' => 'Một cách gọi.'],
        ]]];
        $result = (new DictionaryEditorialBatch())->process($input, static fn (): array => ['structuredContent' => [
            'status' => 'APPLIED', 'capture_id' => 'capture-only', 'canonical_readback' => ['canonical_id' => 'capture-only'],
        ]]);

        self::assertSame('BLOCKED', $result['items'][0]['outcome']);
        self::assertSame('DICTIONARY_OWNER_READBACK_UNAVAILABLE', $result['items'][0]['code']);
        self::assertSame(0, $result['applied_count']);
    }

    public function test_batch_classifies_verified_draft_and_private_candidate_separately(): void
    {
        $items = [
            ['item_key' => 'draft', 'text' => 'Bản nháp', 'dictionary_owner_plan' => ['operation' => 'CREATE', 'term' => 'Bản nháp', 'definition' => 'Nghĩa nháp.']],
            ['item_key' => 'candidate', 'text' => 'Ứng viên', 'dictionary_owner_plan' => ['operation' => 'CREATE', 'term' => 'Ứng viên', 'definition' => 'Nghĩa chờ.']],
        ];
        $result = (new DictionaryEditorialBatch())->process(['idempotency_key' => 'batch-classify', 'documentation_checkpoint' => [], 'dictionary_items' => $items], static function (array $packet): array {
            if (str_ends_with($packet['idempotency_key'], ':draft')) return ['isError' => false, 'structuredContent' => [
                'status' => 'REVIEW_REQUIRED', 'diagnostics' => ['dictionary_owner_apply' => ['status' => 'APPLIED'], 'dictionary_lexical_checkpoint' => ['canonical_readback' => ['entry' => ['status' => 'DRAFT', 'entry_id' => 'draft-id']]]],
            ]];
            return ['isError' => false, 'structuredContent' => ['status' => 'REVIEW_REQUIRED', 'diagnostics' => ['dictionary_observation' => ['candidate_terms' => [['candidate_id' => 'candidate-id']]]]]];
        });
        self::assertSame(['NEW_DRAFT', 'NEW_CANDIDATE'], array_column($result['items'], 'outcome'));
        self::assertSame(1, $result['applied_count']);
    }
}
