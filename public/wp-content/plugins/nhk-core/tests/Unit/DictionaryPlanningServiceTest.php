<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Dictionary\{DictionaryLinkPlanner, DictionaryPlanningService, DictionaryResolver, DictionaryTermDetector};
use NHK\Core\Contracts\Dictionary\{DictionaryCandidateRepository, DictionaryMentionRepository};
use NHK\Core\Domain\Dictionary\{DictionaryCandidate, DictionaryCandidateState, DictionaryMention};
use PHPUnit\Framework\TestCase;

final class DictionaryPlanningServiceTest extends TestCase
{
    public function test_planning_service_preserves_explicit_lexical_locale_separately_from_source_locale(): void
    {
        $candidateRepo = new class implements DictionaryCandidateRepository {
            public function upsertObservation(DictionaryCandidate $candidate): DictionaryCandidate { return $candidate; }
            public function suppressed(string $normalizedTerm, string $contextHash): bool { return false; }
            public function listForReview(int $limit = 100): array { return []; }
            public function findById(string $candidateId): ?DictionaryCandidate { return null; }
            public function saveDecision(DictionaryCandidate $candidate, int $expectedRevision): DictionaryCandidate { return $candidate; }
        };
        $mentions = new class implements DictionaryMentionRepository {
            public function upsert(DictionaryMention $mention): DictionaryMention { return $mention; }
            public function listBySource(string $sourceKind, string $sourceId): array { return []; }
        };
        $resolver = new DictionaryResolver(
            static fn (string $term, array $context): array => $term === 'anniversary clock' ? [['concept_id' => 'sense-400', 'preferred_label' => 'Anniversary clock', 'locale' => 'en']] : [],
            static fn (): array => [], static fn (): array => [], static fn (): array => [], static fn (): bool => false,
        );
        $service = new DictionaryPlanningService(new DictionaryTermDetector(), $resolver, $candidateRepo, $mentions, new DictionaryLinkPlanner());

        $sourceOnly = $service->preview('Anniversary clock', 'ARTICLE', 'article-source', ['source_locale' => 'vi-VN'], ['Anniversary clock']);
        $explicitVi = $service->preview('Anniversary clock', 'ARTICLE', 'article-vi', ['source_locale' => 'vi-VN', 'lexical_locale' => 'vi-VN'], ['Anniversary clock']);
        $explicitEn = $service->preview('Anniversary clock', 'ARTICLE', 'article-en', ['source_locale' => 'vi-VN', 'lexical_locale' => 'en'], ['Anniversary clock']);

        self::assertCount(1, $sourceOnly['resolved_terms']);
        self::assertCount(1, $explicitVi['candidate_terms']);
        self::assertCount(1, $explicitEn['resolved_terms']);
    }
    public function test_unknown_hint_creates_one_private_candidate_and_mention_without_blocking(): void
    {
        $candidateRepo = new class implements DictionaryCandidateRepository {
            public array $items = [];
            public function upsertObservation(DictionaryCandidate $candidate): DictionaryCandidate { $this->items[] = $candidate; return $candidate; }
            public function suppressed(string $normalizedTerm, string $contextHash): bool { return false; }
            public function listForReview(int $limit = 100): array { return $this->items; }
            public function findById(string $candidateId): ?DictionaryCandidate { return null; }
            public function saveDecision(DictionaryCandidate $candidate, int $expectedRevision): DictionaryCandidate { return $candidate; }
        };
        $mentionRepo = new class implements DictionaryMentionRepository {
            public array $items = [];
            public function upsert(DictionaryMention $mention): DictionaryMention { $this->items[] = $mention; return $mention; }
            public function listBySource(string $sourceKind, string $sourceId): array { return $this->items; }
        };
        $resolver = new DictionaryResolver(static fn (): array => [], static fn (): array => [], static fn (): array => [], static fn (): array => [], static fn (): bool => false);
        $service = new DictionaryPlanningService(new DictionaryTermDetector(), $resolver, $candidateRepo, $mentionRepo, new DictionaryLinkPlanner());

        $plan = $service->plan(
            'Chiếc máy sử dụng Côn   lòng máng trắng cho bộ chuông.',
            'ARTICLE',
            '55',
            ['domain' => 'clock'],
            ['côn lòng máng trắng'],
        );

        self::assertCount(1, $plan['candidate_terms']);
        self::assertSame('côn lòng máng trắng', $plan['candidate_terms'][0]['normalized_term']);
        self::assertCount(1, $candidateRepo->items);
        self::assertCount(1, $mentionRepo->items);
        self::assertSame('clock', $mentionRepo->items[0]->context['domain']);
        $locator = $mentionRepo->items[0]->context['locator'];
        self::assertSame(strlen('Chiếc máy sử dụng '), $locator['byte_offset']);
        self::assertSame('Côn   lòng máng trắng', $locator['observed_text']);
        self::assertFalse($plan['blocking']);
        self::assertSame([], $plan['internal_link_candidates']);
    }

    public function test_suppressed_unknown_term_does_not_recreate_candidate(): void
    {
        $candidateRepo = new class implements DictionaryCandidateRepository {
            public int $writes = 0;
            public function upsertObservation(DictionaryCandidate $candidate): DictionaryCandidate { $this->writes++; return $candidate; }
            public function suppressed(string $normalizedTerm, string $contextHash): bool { return $normalizedTerm === 'máy đẹp'; }
            public function listForReview(int $limit = 100): array { return []; }
            public function findById(string $candidateId): ?DictionaryCandidate { return null; }
            public function saveDecision(DictionaryCandidate $candidate, int $expectedRevision): DictionaryCandidate { return $candidate; }
        };
        $mentionRepo = new class implements DictionaryMentionRepository {
            public function upsert(DictionaryMention $mention): DictionaryMention { return $mention; }
            public function listBySource(string $sourceKind, string $sourceId): array { return []; }
        };
        $resolver = new DictionaryResolver(static fn (): array => [], static fn (): array => [], static fn (): array => [], static fn (): array => [], static fn (): bool => true);
        $service = new DictionaryPlanningService(new DictionaryTermDetector(), $resolver, $candidateRepo, $mentionRepo, new DictionaryLinkPlanner());

        $plan = $service->plan('Máy đẹp và sạch.', 'ARTICLE', '55', [], ['Máy đẹp']);

        self::assertSame([], $plan['candidate_terms']);
        self::assertSame(0, $candidateRepo->writes);
        self::assertContains('DICTIONARY_TERM_SUPPRESSED', $plan['warnings']);
    }

    public function test_resolved_approved_term_produces_canonical_link_candidate(): void
    {
        $candidateRepo = new class implements DictionaryCandidateRepository {
            public function upsertObservation(DictionaryCandidate $candidate): DictionaryCandidate { throw new \RuntimeException('candidate write not expected'); }
            public function suppressed(string $normalizedTerm, string $contextHash): bool { return false; }
            public function listForReview(int $limit = 100): array { return []; }
            public function findById(string $candidateId): ?DictionaryCandidate { return null; }
            public function saveDecision(DictionaryCandidate $candidate, int $expectedRevision): DictionaryCandidate { return $candidate; }
        };
        $mentionRepo = new class implements DictionaryMentionRepository {
            public array $items = [];
            public function upsert(DictionaryMention $mention): DictionaryMention { $this->items[] = $mention; return $mention; }
            public function listBySource(string $sourceKind, string $sourceId): array { return $this->items; }
        };
        $resolver = new DictionaryResolver(
            static fn (string $term): array => $term === 'westminster' ? [['concept_id' => 'concept-w', 'preferred_label' => 'Westminster', 'destination_type' => 'music', 'destination_id' => 'music-w', 'destination_url' => '/ban-nhac/westminster/']] : [],
            static fn (): array => [], static fn (): array => [], static fn (): array => [], static fn (): bool => false,
        );
        $service = new DictionaryPlanningService(new DictionaryTermDetector(), $resolver, $candidateRepo, $mentionRepo, new DictionaryLinkPlanner());

        $plan = $service->plan('Bản Westminster được nhắc trong bài.', 'ARTICLE', '55', [], ['Westminster']);

        self::assertCount(1, $plan['resolved_terms']);
        self::assertCount(1, $plan['internal_link_candidates']);
        self::assertSame('/ban-nhac/westminster/', $plan['internal_link_candidates'][0]['url']);
        self::assertCount(1, $mentionRepo->items);
    }

    public function test_replay_of_same_capture_term_does_not_increase_candidate_or_mention_occurrence(): void
    {
        $candidateRepo = new class implements DictionaryCandidateRepository {
            public int $writes = 0;
            public function upsertObservation(DictionaryCandidate $candidate): DictionaryCandidate { $this->writes++; return $candidate; }
            public function suppressed(string $normalizedTerm, string $contextHash): bool { return false; }
            public function listForReview(int $limit = 100): array { return []; }
            public function findById(string $candidateId): ?DictionaryCandidate { return null; }
            public function saveDecision(DictionaryCandidate $candidate, int $expectedRevision): DictionaryCandidate { return $candidate; }
        };
        $mentionRepo = new class implements DictionaryMentionRepository {
            public int $writes = 0;
            private ?DictionaryMention $stored = null;
            public function upsert(DictionaryMention $mention): DictionaryMention
            {
                $this->writes++;
                return $this->stored ??= $mention;
            }
            public function listBySource(string $sourceKind, string $sourceId): array { return $this->stored === null ? [] : [$this->stored]; }
        };
        $resolver = new DictionaryResolver(static fn (): array => [], static fn (): array => [], static fn (): array => [], static fn (): array => [], static fn (): bool => false);
        $service = new DictionaryPlanningService(new DictionaryTermDetector(), $resolver, $candidateRepo, $mentionRepo, new DictionaryLinkPlanner());

        $first = $service->plan('Côn hoa thị được người sưu tầm nhắc đến.', 'CAPTURE', 'capture-1', ['domain' => 'clock'], ['Côn hoa thị']);
        $second = $service->plan('Côn hoa thị được người sưu tầm nhắc đến.', 'CAPTURE', 'capture-1', ['domain' => 'clock'], ['Côn hoa thị']);

        self::assertCount(1, $first['candidate_terms']);
        self::assertCount(1, $second['candidate_terms']);
        self::assertSame(1, $candidateRepo->writes);
        self::assertSame(2, $mentionRepo->writes);
        self::assertTrue($second['candidate_terms'][0]['replayed'] ?? false);
    }

    public function test_ambiguous_term_is_persisted_for_review_and_never_linked(): void
    {
        $candidateRepo = new class implements DictionaryCandidateRepository {
            public array $items = [];
            public function upsertObservation(DictionaryCandidate $candidate): DictionaryCandidate { $this->items[] = $candidate; return $candidate; }
            public function suppressed(string $normalizedTerm, string $contextHash): bool { return false; }
            public function listForReview(int $limit = 100): array { return $this->items; }
            public function findById(string $candidateId): ?DictionaryCandidate { return null; }
            public function saveDecision(DictionaryCandidate $candidate, int $expectedRevision): DictionaryCandidate { return $candidate; }
        };
        $mentionRepo = new class implements DictionaryMentionRepository {
            public function upsert(DictionaryMention $mention): DictionaryMention { return $mention; }
            public function listBySource(string $sourceKind, string $sourceId): array { return []; }
        };
        $resolver = new DictionaryResolver(
            static fn (): array => [['concept_id' => 'a', 'destination_url' => '/a/'], ['concept_id' => 'b', 'destination_url' => '/b/']],
            static fn (): array => [], static fn (): array => [], static fn (): array => [], static fn (): bool => false,
        );
        $service = new DictionaryPlanningService(new DictionaryTermDetector(), $resolver, $candidateRepo, $mentionRepo, new DictionaryLinkPlanner());

        $plan = $service->plan('Côn là cách gọi đang cần ngữ cảnh.', 'ARTICLE', '55', [], ['Côn']);

        self::assertCount(1, $plan['ambiguous_terms']);
        self::assertSame([], $plan['internal_link_candidates']);
        self::assertFalse($plan['blocking']);
        self::assertCount(1, $candidateRepo->items);
        self::assertSame(DictionaryCandidateState::AMBIGUOUS, $candidateRepo->items[0]->state);
        self::assertNotEmpty($candidateRepo->items[0]->suggestions);
    }

    public function test_lexical_quality_does_not_resolve_ambiguous_vach_terms(): void
    {
        $candidateRepo = new class implements DictionaryCandidateRepository {
            public function upsertObservation(DictionaryCandidate $candidate): DictionaryCandidate { return $candidate; }
            public function suppressed(string $normalizedTerm, string $contextHash): bool { return false; }
            public function listForReview(int $limit = 100): array { return []; }
            public function findById(string $candidateId): ?DictionaryCandidate { return null; }
            public function saveDecision(DictionaryCandidate $candidate, int $expectedRevision): DictionaryCandidate { return $candidate; }
        };
        $mentionRepo = new class implements DictionaryMentionRepository {
            public function upsert(DictionaryMention $mention): DictionaryMention { return $mention; }
            public function listBySource(string $sourceKind, string $sourceId): array { return []; }
        };
        $resolver = new DictionaryResolver(
            static fn (string $term): array => in_array($term, ['vách trơn', 'vách hở'], true)
                ? [['concept_id' => 'component-' . $term, 'destination_url' => '/component/'], ['concept_id' => 'classification-' . $term, 'destination_url' => '/classification/']]
                : [],
            static fn (): array => [], static fn (): array => [], static fn (): array => [], static fn (): bool => false,
        );
        $service = new DictionaryPlanningService(new DictionaryTermDetector(), $resolver, $candidateRepo, $mentionRepo, new DictionaryLinkPlanner());

        foreach (['vách trơn', 'vách hở'] as $term) {
            $plan = $service->preview('Mô tả ' . $term . ' trong tài liệu.', 'KNOWLEDGE', 'k1', [], [$term]);
            self::assertCount(1, $plan['ambiguous_terms']);
            self::assertSame($term, $plan['ambiguous_terms'][0]['normalized_term']);
            self::assertSame([], $plan['internal_link_candidates']);
        }
    }

    public function test_source_specific_fields_do_not_fragment_candidate_context(): void
    {
        $candidateRepo = new class implements DictionaryCandidateRepository {
            public array $items = [];
            public function upsertObservation(DictionaryCandidate $candidate): DictionaryCandidate { $this->items[] = $candidate; return $candidate; }
            public function suppressed(string $normalizedTerm, string $contextHash): bool { return false; }
            public function listForReview(int $limit = 100): array { return $this->items; }
            public function findById(string $candidateId): ?DictionaryCandidate { return null; }
            public function saveDecision(DictionaryCandidate $candidate, int $expectedRevision): DictionaryCandidate { return $candidate; }
        };
        $mentionRepo = new class implements DictionaryMentionRepository {
            public array $items = [];
            public function upsert(DictionaryMention $mention): DictionaryMention { $this->items[] = $mention; return $mention; }
            public function listBySource(string $sourceKind, string $sourceId): array { return $this->items; }
        };
        $resolver = new DictionaryResolver(static fn (): array => [], static fn (): array => [], static fn (): array => [], static fn (): array => [], static fn (): bool => false);
        $service = new DictionaryPlanningService(new DictionaryTermDetector(), $resolver, $candidateRepo, $mentionRepo, new DictionaryLinkPlanner());

        $service->plan('Có cụm “côn lòng máng”.', 'ARTICLE', '101', ['post_id' => 101, 'post_status' => 'publish', 'domain' => 'clock'], ['côn lòng máng']);
        $service->plan('Lại nhắc “côn lòng máng”.', 'ARTICLE', '202', ['post_id' => 202, 'post_status' => 'draft', 'domain' => 'clock'], ['côn lòng máng']);

        self::assertCount(2, $candidateRepo->items);
        self::assertSame($candidateRepo->items[0]->contextHash, $candidateRepo->items[1]->contextHash);
        self::assertSame(['domain' => 'clock'], $candidateRepo->items[0]->context);
        self::assertSame(['domain' => 'clock'], $candidateRepo->items[1]->context);
        self::assertNotSame($mentionRepo->items[0]->sourceId, $mentionRepo->items[1]->sourceId);
    }

    public function test_structural_planning_reuses_shared_lookup_hint_only_after_primary_unknown(): void
    {
        $candidateRepo = new class implements DictionaryCandidateRepository {
            public function upsertObservation(DictionaryCandidate $candidate): DictionaryCandidate { return $candidate; }
            public function suppressed(string $normalizedTerm, string $contextHash): bool { return false; }
            public function listForReview(int $limit = 100): array { return []; }
            public function findById(string $candidateId): ?DictionaryCandidate { return null; }
            public function saveDecision(DictionaryCandidate $candidate, int $expectedRevision): DictionaryCandidate { return $candidate; }
        };
        $mentionRepo = new class implements DictionaryMentionRepository {
            public function upsert(DictionaryMention $mention): DictionaryMention { return $mention; }
            public function listBySource(string $sourceKind, string $sourceId): array { return []; }
        };
        $lookups = [];
        $resolver = new DictionaryResolver(
            static function (string $term) use (&$lookups): array {
                $lookups[] = $term;
                return $term === 'côn 8 búa' ? [['concept_id' => 'sense-8-8', 'preferred_label' => 'Côn 8 búa', 'destination_url' => '/tu-dien/con-8-bua/']] : [];
            },
            static fn (): array => [], static fn (): array => [], static fn (): array => [], static fn (): bool => false,
        );
        $service = new DictionaryPlanningService(new DictionaryTermDetector(), $resolver, $candidateRepo, $mentionRepo, new DictionaryLinkPlanner());

        $plan = $service->preview('8 côn 8 búa', 'KNOWLEDGE', 'k-8-8', [], [
            ['kind' => 'STRUCTURAL_UNIT', 'term' => 'côn'], ['kind' => 'STRUCTURAL_UNIT', 'term' => 'búa'],
        ]);

        self::assertSame(['8 côn 8 búa', 'côn 8 búa'], $lookups);
        self::assertSame('sense-8-8', $plan['resolved_terms'][0]['concept_id']);
        self::assertSame([], $plan['candidate_terms']);
    }

    public function test_structural_fallback_preserves_original_mention_provenance(): void
    {
        $candidateRepo = new class implements DictionaryCandidateRepository {
            public function upsertObservation(DictionaryCandidate $candidate): DictionaryCandidate { return $candidate; }
            public function suppressed(string $normalizedTerm, string $contextHash): bool { return false; }
            public function listForReview(int $limit = 100): array { return []; }
            public function findById(string $candidateId): ?DictionaryCandidate { return null; }
            public function saveDecision(DictionaryCandidate $candidate, int $expectedRevision): DictionaryCandidate { return $candidate; }
        };
        $mentionRepo = new class implements DictionaryMentionRepository {
            public array $items = [];
            public function upsert(DictionaryMention $mention): DictionaryMention { $this->items[] = $mention; return $mention; }
            public function listBySource(string $sourceKind, string $sourceId): array { return $this->items; }
        };
        $resolver = new DictionaryResolver(
            static fn (string $term): array => $term === 'côn 8 búa' ? [['concept_id' => 'sense-88', 'destination_url' => '/tu-dien/con-8-bua/']] : [],
            static fn (): array => [], static fn (): array => [], static fn (): array => [], static fn (): bool => false,
        );
        $service = new DictionaryPlanningService(new DictionaryTermDetector(), $resolver, $candidateRepo, $mentionRepo, new DictionaryLinkPlanner());

        $plan = $service->plan('8 côn 8 búa', 'ARTICLE', 'article-88');

        self::assertSame('8 côn 8 búa', $mentionRepo->items[0]->normalizedTerm);
        self::assertSame('8 côn 8 búa', $plan['resolved_terms'][0]['normalized_term']);
        self::assertSame('sense-88', $plan['resolved_terms'][0]['concept_id']);
    }

    public function test_structural_fallback_ambiguity_is_not_reported_as_reuse(): void
    {
        $candidateRepo = new class implements DictionaryCandidateRepository {
            public function upsertObservation(DictionaryCandidate $candidate): DictionaryCandidate { return $candidate; }
            public function suppressed(string $normalizedTerm, string $contextHash): bool { return false; }
            public function listForReview(int $limit = 100): array { return []; }
            public function findById(string $candidateId): ?DictionaryCandidate { return null; }
            public function saveDecision(DictionaryCandidate $candidate, int $expectedRevision): DictionaryCandidate { return $candidate; }
        };
        $mentions = new class implements DictionaryMentionRepository {
            public function upsert(DictionaryMention $mention): DictionaryMention { return $mention; }
            public function listBySource(string $sourceKind, string $sourceId): array { return []; }
        };
        $resolver = new DictionaryResolver(
            static fn (string $term): array => $term === 'côn 8 búa' ? [['concept_id' => 'a'], ['concept_id' => 'b']] : [],
            static fn (): array => [], static fn (): array => [], static fn (): array => [], static fn (): bool => false,
        );
        $plan = (new DictionaryPlanningService(new DictionaryTermDetector(), $resolver, $candidateRepo, $mentions, new DictionaryLinkPlanner()))->preview('8 côn 8 búa', 'ARTICLE', 'article-ambiguous');

        self::assertCount(1, $plan['ambiguous_terms']);
        self::assertContains('DICTIONARY_STRUCTURAL_VARIANT_AMBIGUOUS', $plan['warnings']);
        self::assertNotContains('STRUCTURAL_VARIANT_REUSED', $plan['warnings']);
    }
}
