<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Capture\DictionarySupplementalPlanAdapter;
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Dictionary\{DictionaryCandidate, DictionaryCandidateState};
use NHK\Core\Shared\Uuid\UuidCodec;
use PHPUnit\Framework\TestCase;

final class DictionarySupplementalPlanAdapterTest extends TestCase
{
    public function test_plan_requires_candidate_mention_from_exact_source(): void
    {
        $candidate = new DictionaryCandidate(UuidCodec::newV7(), 'dong-ho', hash('sha256', 'scope'), ['đồng hồ'], DictionaryCandidateState::NEEDS_REVIEW, ['locale' => 'vi-VN']);
        $mention = (object) ['sourceKind' => 'KNOWLEDGE', 'sourceId' => UuidCodec::newV7(), 'normalizedTerm' => 'dong-ho'];
        $adapter = new DictionarySupplementalPlanAdapter(
            static fn (string $id): ?DictionaryCandidate => $id === $candidate->candidateId ? $candidate : null,
            static fn (string $id, int $limit): array => [$mention],
            static fn (array $input): array => [], static fn (DictionaryCandidate $row): array => ['status' => 'VERIFIED'],
            static fn (string $capability): bool => true,
        );
        $planned = $adapter->plan($this->capture(), ['owner_adapter' => 'dictionary', 'operation_family' => 'dictionary:candidate_review', 'input' => [
            'candidate_id' => $candidate->candidateId, 'expected_revision' => 1, 'decision' => 'CREATE_ENTRY_WITH_SENSE',
            'source_kind' => 'KNOWLEDGE', 'source_id' => $mention->sourceId, 'definition' => 'Meaning', 'idempotency_key' => 'dictionary-capture-1',
        ]]);
        self::assertCount(1, $planned['candidates']);
        self::assertSame($candidate->candidateId, $planned['candidates'][0]['canonical_id']);
        self::assertSame(1, $planned['candidates'][0]['expected_revision']);
        self::assertSame($mention->sourceId, $planned['candidates'][0]['provenance']['source_id']);
    }

    public function test_plan_rejects_candidate_not_mentioned_by_exact_source(): void
    {
        $candidate = new DictionaryCandidate(UuidCodec::newV7(), 'dong-ho', hash('sha256', 'scope'), ['đồng hồ'], DictionaryCandidateState::NEEDS_REVIEW);
        $adapter = new DictionarySupplementalPlanAdapter(
            static fn (): DictionaryCandidate => $candidate, static fn (): array => [],
            static fn (): array => [], static fn (): array => [], static fn (): bool => true,
        );
        $this->expectExceptionMessage('SUPPLEMENTAL_DICTIONARY_CAPTURE_SOURCE_MENTION_NOT_FOUND');
        $adapter->plan($this->capture(), ['owner_adapter' => 'dictionary', 'operation_family' => 'dictionary:candidate_review', 'input' => [
            'candidate_id' => $candidate->candidateId, 'expected_revision' => 1, 'decision' => 'CREATE_ENTRY_WITH_SENSE',
            'source_kind' => 'KNOWLEDGE', 'source_id' => UuidCodec::newV7(), 'idempotency_key' => 'dictionary-capture-2',
        ]]);
    }

    public function test_apply_uses_owner_review_and_verifies_candidate_readback(): void
    {
        $sourceId = UuidCodec::newV7();
        $current = new DictionaryCandidate(UuidCodec::newV7(), 'dong-ho', hash('sha256', 'scope'), ['đồng hồ'], DictionaryCandidateState::NEEDS_REVIEW, ['locale' => 'vi-VN']);
        $mention = (object) ['sourceKind' => 'KNOWLEDGE', 'sourceId' => $sourceId, 'normalizedTerm' => 'dong-ho'];
        $reviewInput = null;
        $adapter = new DictionarySupplementalPlanAdapter(
            static function (string $id) use (&$current): ?DictionaryCandidate { return $id === $current->candidateId ? $current : null; },
            static fn (string $id, int $limit): array => [$mention],
            static function (array $input) use (&$current, &$reviewInput): array {
                $reviewInput = $input;
                $current = new DictionaryCandidate($current->candidateId, $current->normalizedTerm, $current->contextHash, $current->rawForms,
                    DictionaryCandidateState::RESOLVED_EXISTING, $current->context, ['review_decision' => ['entry_id' => UuidCodec::newV7()]], 1, '', '', 2);
                return ['candidate' => ['id' => $current->candidateId]];
            },
            static fn (DictionaryCandidate $candidate, string $decision, array $receipt): array => ['status' => 'VERIFIED', 'candidate_id' => $candidate->candidateId, 'decision' => $decision],
            static fn (string $capability): bool => true,
        );
        $capture = $this->capture();
        $candidate = $adapter->plan($capture, ['owner_adapter' => 'dictionary', 'operation_family' => 'dictionary:candidate_review', 'input' => [
            'candidate_id' => $current->candidateId, 'expected_revision' => 1, 'decision' => 'ATTACH',
            'concept_id' => UuidCodec::newV7(), 'source_kind' => 'KNOWLEDGE', 'source_id' => $sourceId,
            'idempotency_key' => 'dictionary-capture-apply',
        ]])['candidates'][0];
        $result = $adapter->apply($capture, $candidate, [
            'capture_id' => $capture->captureId, 'owner_confirmed' => true, 'server_approval_verified' => true,
            'plan_fingerprint' => hash('sha256', 'approved-plan'), 'candidate_id' => $candidate['candidate_id'], 'approval' => ['signature' => 'verified-server-side'],
        ]);

        self::assertSame('VERIFIED', $result['status']);
        self::assertSame(2, $result['canonical_readback']['candidate_revision']);
        self::assertStringStartsWith('capture-supplemental:', $reviewInput['idempotency_key']);
    }

    private function capture(): CaptureRecord
    {
        return new CaptureRecord(UuidCodec::newV7(), 'capture-dictionary', hash('sha256', 'capture-dictionary'), 'SEMANTICS_RECONCILED', 'PARTIAL', context: ['purpose' => 'MIXED'], revision: 9);
    }
}
