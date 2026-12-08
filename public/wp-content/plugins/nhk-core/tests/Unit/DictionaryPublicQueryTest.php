<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Dictionary\DictionaryPublicQuery;
use NHK\Core\Contracts\Dictionary\DictionaryConceptRepository;
use NHK\Core\Domain\Dictionary\{DictionaryConcept, DictionaryLabel};
use NHK\Core\Domain\Dictionary\LexicalEntry;
use NHK\Core\Infrastructure\Dictionary\WpdbDictionaryEntryRepository;
use NHK\Core\Shared\Uuid\UuidCodec;
use PHPUnit\Framework\TestCase;

final class DictionaryPublicQueryTest extends TestCase
{
    public function test_public_search_ranks_preferred_exact_before_alias_and_definition_matches(): void
    {
        $preferred = new DictionaryConcept('c1', 'Côn', 'Bộ phận hình nón.', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'con']);
        $alias = new DictionaryConcept('c2', 'Bộ máy', 'Côn là cách gọi trong giới sưu tầm.', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'bo-may']);
        $repo = $this->repository([$preferred, $alias], [
            'c1' => [new DictionaryLabel('c1', 'Côn', 'côn', DictionaryLabel::PREFERRED)],
            'c2' => [new DictionaryLabel('c2', 'Côn máy', 'côn máy', DictionaryLabel::COLLOQUIAL)],
        ]);

        $items = (new DictionaryPublicQuery($repo))->hub(500, 'côn')['items'];

        self::assertSame('Côn', $items[0]['title']);
        self::assertSame(['Côn'], array_column(array_slice($items, 0, 1), 'title'));
    }

    public function test_public_archive_search_paginates_exact_title_then_alias_then_definition(): void
    {
        $exact = new DictionaryConcept('c1', 'Con lắc', 'Bộ phận dao động.', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'con-lac']);
        $alias = new DictionaryConcept('c2', 'Bộ dao động', 'Một tên gọi khác.', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'bo-dao-dong']);
        $description = new DictionaryConcept('c3', 'Bù nhiệt', 'Đặc điểm của con lắc.', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'bu-nhiet']);
        $query = new DictionaryPublicQuery($this->repository([$description, $alias, $exact], [
            'c2' => [new DictionaryLabel('c2', 'Con lắc', 'con lắc', DictionaryLabel::ALTERNATE)],
        ]));
        $first = $query->archive(['query' => 'Con lắc', 'page_size' => 1]);
        $second = $query->archive(['query' => 'Con lắc', 'page_size' => 1, 'cursor' => $first['pagination']['next_cursor']]);
        $last = $query->archive(['query' => 'Con lắc', 'page_size' => 1, 'cursor' => $second['pagination']['next_cursor']]);

        self::assertSame('Con lắc', $first['query']);
        self::assertSame(['Con lắc'], array_column($first['items'], 'title'));
        self::assertSame(['Bộ dao động'], array_column($second['items'], 'title'));
        self::assertSame(['Bù nhiệt'], array_column($last['items'], 'title'));
        self::assertArrayNotHasKey('matched_form', $first['items'][0]);
        self::assertSame('Con lắc', $second['items'][0]['matched_form']);
        self::assertTrue($last['items'][0]['match_in_definition']);
        self::assertFalse($last['pagination']['has_next']);
        self::assertSame(['Con lắc', 'Bộ dao động', 'Bù nhiệt'], array_column($query->archive(['query' => 'con lac'])['items'], 'title'));
    }

    public function test_archive_filters_by_verified_topic_and_offers_spelling_without_resolving_it(): void
    {
        $components = [
            new DictionaryConcept('c1', 'Con lắc', 'Bộ phận dao động.', DictionaryConcept::APPROVED, 'component', 'p1', '/linh-kien/con-lac/'),
            new DictionaryConcept('c2', 'Bánh thoát', 'Bộ phận điều tiết.', DictionaryConcept::APPROVED, 'component', 'p2', '/linh-kien/banh-thoat/'),
        ];
        $movement = new DictionaryConcept('m1', 'Máy dây cót', 'Bộ máy.', DictionaryConcept::APPROVED, 'movement', 'p3', '/bo-may/may-day-cot/');
        $query = new DictionaryPublicQuery($this->repository([...$components, $movement], []), null, static fn ($type, $id, $url) => $url);
        $first = $query->archive(['topic' => 'component', 'page_size' => 1]);
        self::assertSame(2, $first['total_count']);
        self::assertTrue($first['pagination']['has_next']);
        self::assertSame('CONFLICT', $query->archive(['topic' => 'movement', 'cursor' => $first['pagination']['next_cursor']])['status']);
        $typo = $query->archive(['query' => 'con lacx', 'topic' => 'component']);
        self::assertSame('EMPTY', $typo['status']);
        self::assertSame([['title' => 'Con lắc']], $typo['suggestions']);
        self::assertSame([], $query->archive(['query' => 'con lacx', 'topic' => 'movement'])['suggestions']);
        self::assertSame([], $query->archive(['query' => 'Con lắc'])['suggestions']);
    }

    public function test_numeric_entry_search_resolves_preferred_and_all_forms(): void
    {
        $sense = new DictionaryConcept('400-sense', '400 ngày', 'Loại đồng hồ.', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => '400-ngay']);
        $repo = $this->repository([$sense], ['400-sense' => []]);
        $entries = new class($sense) {
            public function __construct(private DictionaryConcept $sense) {}
            public function listEntries(int $limit = 500): array { return [new LexicalEntry('400-entry', '400 ngày', '400 ngày', DictionaryConcept::APPROVED, 'vi-VN', ['public_slug' => '400-ngay'], 1, [$this->sense->conceptId])]; }
            public function listSenses(LexicalEntry $entry, array $context = []): array { return [$this->sense]; }
            public function listForms(LexicalEntry $entry): array { return [
                new \NHK\Core\Domain\Dictionary\LexicalEntryForm($entry->entryId, '400 ngày', '400 ngày', 'PREFERRED'),
                new \NHK\Core\Domain\Dictionary\LexicalEntryForm($entry->entryId, '400-Day Clock', '400-day clock', 'ALTERNATE'),
                new \NHK\Core\Domain\Dictionary\LexicalEntryForm($entry->entryId, 'Jahresuhr/400', 'jahresuhr/400', 'ALTERNATE'),
                new \NHK\Core\Domain\Dictionary\LexicalEntryForm($entry->entryId, 'Anniversary clock', 'anniversary clock', 'TECHNICAL'),
            ]; }
        };
        $query = new DictionaryPublicQuery($repo, null, null, $entries);

        foreach (['400', '400 ngày', '400-Day Clock', 'Anniversary clock', 'Jahresuhr/400'] as $term) {
            $items = $query->hub(500, $term)['items'];
            self::assertCount(1, $items, $term);
            self::assertSame('400 ngày', $items[0]['title'], $term);
        }
    }

    public function test_detail_packet_exposes_structured_semantic_sections_without_graph_mutation(): void
    {
        $sense = new DictionaryConcept('sense-400', '400 ngày', 'Loại đồng hồ.', DictionaryConcept::APPROVED, 'classification', 'owner-400', '/loai-dong-ho/400-ngay/', ['public_slug' => '400-ngay']);
        $repo = $this->repository([$sense], ['sense-400' => []]);
        $entries = new class($sense) {
            public function __construct(private DictionaryConcept $sense) {}
            public function listEntries(int $limit = 500): array { return [new LexicalEntry('entry-400', '400 ngày', '400 ngày', DictionaryConcept::APPROVED, 'vi-VN', ['public_slug' => '400-ngay'], 1, [$this->sense->conceptId])]; }
            public function listSenses(LexicalEntry $entry, array $context = []): array { return [$this->sense]; }
            public function listForms(LexicalEntry $entry): array { return []; }
        };
        $projection = static fn (string $type, string $id): array => [
            'identity' => ['type' => $type, 'id' => $id, 'title' => 'Đồng hồ 400 ngày', 'url' => '/loai-dong-ho/400-ngay/'],
            'knowledge' => ['items' => [['id' => 'knowledge-1']]],
            'relation_sections' => ['brands' => [['title' => 'Junghans']], 'models' => [], 'specimens' => [], 'media' => [['title' => 'Ảnh']], 'videos' => [['title' => 'Video']], 'articles' => [['title' => 'Bài viết']]],
        ];
        $query = new DictionaryPublicQuery($repo, null, null, $entries, null, $projection);

        $item = $query->detail('400-ngay')['item'];

        self::assertSame('Đồng hồ 400 ngày', $item['canonical_owner']['title']);
        self::assertSame([['id' => 'knowledge-1']], $item['knowledge']['items']);
        self::assertSame('Junghans', $item['brands']['items'][0]['title']);
        self::assertSame('Ảnh', $item['media']['items'][0]['title']);
        self::assertSame([], $item['mentions']['groups']);
    }

    public function test_public_search_supports_visible_alias_and_hidden_lookup_without_exposing_hidden_label(): void
    {
        $concept = new DictionaryConcept('c1', 'Cylindre à picots', 'Bộ thoát.', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'cylindre-a-picots']);
        $repo = $this->repository([$concept], [
            'c1' => [
                new DictionaryLabel('c1', 'Quả lô gai', 'quả lô gai', DictionaryLabel::ALTERNATE),
                new DictionaryLabel('c1', 'Pinned cylinder', 'pinned cylinder', DictionaryLabel::HIDDEN),
            ],
        ]);

        $visible = (new DictionaryPublicQuery($repo))->hub(500, 'Quả lô gai')['items'];
        $hidden = (new DictionaryPublicQuery($repo))->hub(500, 'Pinned cylinder')['items'];

        self::assertSame('Cylindre à picots', $visible[0]['title']);
        self::assertCount(1, $hidden);
        self::assertNotContains('Pinned cylinder', array_column($hidden[0]['labels'], 'label'));
    }

    public function test_archive_does_not_disclose_a_hidden_match_or_lose_an_active_other_letter(): void
    {
        $concept = new DictionaryConcept('c1', '時計', 'Dụng cụ đo thời gian.', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'clock']);
        $repo = $this->repository([$concept], [
            'c1' => [new DictionaryLabel('c1', 'Cách gọi nội bộ', 'cách gọi nội bộ', DictionaryLabel::HIDDEN)],
        ]);
        $query = new DictionaryPublicQuery($repo);

        $match = $query->archive(['query' => 'cach goi noi bo']);
        self::assertSame('時計', $match['items'][0]['title']);
        self::assertNull($match['items'][0]['matched_form']);
        $empty = $query->archive(['query' => 'khong tim thay', 'initial' => '#']);
        self::assertSame('EMPTY', $empty['status']);
        self::assertContains('#', array_column($empty['alphabet'], 'key'));
    }

    public function test_hub_delegates_existing_owner_and_keeps_dedicated_dictionary_route_only_when_needed(): void
    {
        $owner = new DictionaryConcept('c1', 'Westminster', 'Bản nhạc được tra cứu.', DictionaryConcept::APPROVED, 'music', 'music-1', '/ban-nhac/westminster/', ['category' => 'music']);
        $local = new DictionaryConcept('c2', 'Vai bò', 'Tên gọi dân gian tại Việt Nam.', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'vai-bo', 'term_type' => 'COLLOQUIAL']);
        $repo = $this->repository([$owner, $local], [
            'c1' => [new DictionaryLabel('c1', 'Westminster', 'westminster', DictionaryLabel::PREFERRED)],
            'c2' => [new DictionaryLabel('c2', 'Vai bò', 'vai bò', DictionaryLabel::PREFERRED), new DictionaryLabel('c2', 'đồng hồ vai bò', 'đồng hồ vai bò', DictionaryLabel::COLLOQUIAL)],
        ]);

        $packet = (new DictionaryPublicQuery($repo, static fn (string $id): ?array => $id === 'c2' ? ['url' => '/media/vai-bo.webp', 'alt' => 'Vai bò'] : null))->hub();
        $items = [];
        foreach ($packet['items'] as $item) $items[$item['title']] = $item;

        self::assertSame('/ban-nhac/westminster/', $items['Westminster']['url']);
        self::assertFalse($items['Westminster']['dedicated']);
        self::assertSame('/tu-dien/vai-bo/', $items['Vai bò']['url']);
        self::assertTrue($items['Vai bò']['dedicated']);
        self::assertSame('/media/vai-bo.webp', $items['Vai bò']['image']['url']);
    }

    public function test_detail_does_not_create_duplicate_page_for_owner_delegated_concept(): void
    {
        $owner = new DictionaryConcept('c1', 'Westminster', 'Bản nhạc được tra cứu.', DictionaryConcept::APPROVED, 'music', 'music-1', '/ban-nhac/westminster/', ['public_slug' => 'westminster']);
        $repo = $this->repository([$owner], ['c1' => []]);

        $result = (new DictionaryPublicQuery($repo))->detail('westminster');

        self::assertSame('REDIRECT', $result['status']);
        self::assertSame('/ban-nhac/westminster/', $result['destination_url']);
    }

    public function test_delegated_owner_uses_revalidated_current_url_instead_of_stale_snapshot(): void
    {
        $owner = new DictionaryConcept('c1', 'Westminster', 'Bản nhạc được tra cứu.', DictionaryConcept::APPROVED, 'music', 'music-1', '/ban-nhac/cu/', ['public_slug' => 'westminster']);
        $repo = $this->repository([$owner], ['c1' => [new DictionaryLabel('c1', 'Westminster', 'westminster', DictionaryLabel::PREFERRED)]]);
        $query = new DictionaryPublicQuery($repo, null, static fn (?string $type, ?string $id, ?string $url): ?string => '/ban-nhac/westminster/');

        $packet = $query->hub();

        if (count($packet['items']) !== 1) self::fail(json_encode($packet, JSON_UNESCAPED_UNICODE));
        self::assertSame('/ban-nhac/westminster/', $packet['items'][0]['url']);
        self::assertFalse($packet['items'][0]['indexable']);
    }

    public function test_entry_mode_keeps_delegated_compatibility_term_and_projects_owner_route(): void
    {
        $concept = new DictionaryConcept('compat-component', 'Côn hoa thị', 'Thuật ngữ linh kiện.', DictionaryConcept::APPROVED, 'component', 'component-1', '/legacy/con-hoa-thi/', ['public_slug' => 'con-hoa-thi']);
        $repo = $this->repository([$concept], ['compat-component' => []]);
        $entries = new class {
            public function listEntries(int $limit = 500): array { return []; }
        };
        $query = new DictionaryPublicQuery($repo, null, static fn (string $type, string $id, ?string $url): ?string => '/linh-kien/con-hoa-thi/', $entries);

        $items = $query->hub()['items'];

        self::assertCount(1, $items);
        self::assertSame('/linh-kien/con-hoa-thi/', $items[0]['url']);
        self::assertFalse($items[0]['indexable']);
    }

    public function test_standalone_kim_cuong_entries_keep_dedicated_indexable_dictionary_routes(): void
    {
        $terms = ['Kính kim cương', 'Kính rào', 'ÔĐô 30 kim cương', 'ÔĐô 36 kim cương'];
        $senses = [];
        foreach ($terms as $index => $term) $senses[$index] = new DictionaryConcept('standalone-' . $index, $term, 'Định nghĩa độc lập.', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'standalone-' . $index]);
        $repo = $this->repository($senses, []);
        $entries = new class($senses) {
            public function __construct(private array $senses) {}
            public function listEntries(int $limit = 500): array
            {
                return array_map(fn (DictionaryConcept $sense, int $index): LexicalEntry => new LexicalEntry('standalone-entry-' . $index, $sense->preferredLabel, 'standalone-' . $index, DictionaryConcept::APPROVED, 'vi-VN', ['public_slug' => 'standalone-' . $index], 1, [$sense->conceptId]), $this->senses, array_keys($this->senses));
            }
            public function listSenses(LexicalEntry $entry, array $context = []): array { foreach ($this->senses as $sense) if (in_array($sense->conceptId, $entry->senseIds, true)) return [$sense]; return []; }
            public function listForms(LexicalEntry $entry): array { return []; }
        };

        $items = (new DictionaryPublicQuery($repo, null, null, $entries))->hub()['items'];

        self::assertSame($terms, array_column($items, 'title'));
        foreach ($items as $item) {
            self::assertTrue($item['dedicated']);
            self::assertTrue($item['indexable']);
        }
    }

    public function test_delegated_entry_hub_item_uses_validated_owner_route(): void
    {
        $sense = new DictionaryConcept('entry-component-sense', 'Côn hoa thị', '', DictionaryConcept::APPROVED, null, null, null, []);
        $repo = $this->repository([$sense], ['entry-component-sense' => []]);
        $entries = new class($sense) {
            public function __construct(private DictionaryConcept $sense) {}
            public function listEntries(int $limit = 500): array { return [new LexicalEntry('entry-component', 'Côn hoa thị', 'côn hoa thị', DictionaryConcept::APPROVED, 'vi-VN', ['public_slug' => 'con-hoa-thi'], 1, [$this->sense->conceptId])]; }
            public function listSenses(LexicalEntry $entry, array $context = []): array { return [$this->sense]; }
            public function listForms(LexicalEntry $entry): array { return []; }
            public function semanticReference(string $entryId, string $senseId): array { return ['status' => 'AVAILABLE', 'type' => 'component', 'id' => 'component-1', 'source' => 'MAPPING']; }
        };
        $query = new DictionaryPublicQuery($repo, null, static fn (string $type, string $id, ?string $url): ?string => '/linh-kien/con-hoa-thi/', $entries);

        $item = $query->hub()['items'][0];

        self::assertSame('/linh-kien/con-hoa-thi/', $item['url']);
        self::assertFalse($item['dedicated']);
        self::assertFalse($item['indexable']);
    }

    public function test_delegated_entry_detail_points_to_canonical_owner_without_competing_dictionary_page(): void
    {
        $sense = new DictionaryConcept('entry-component-detail-sense', 'Côn hoa thị', '', DictionaryConcept::APPROVED, null, null, null, []);
        $repo = $this->repository([$sense], ['entry-component-detail-sense' => []]);
        $entries = new class($sense) {
            public function __construct(private DictionaryConcept $sense) {}
            public function listEntries(int $limit = 2000): array { return [new LexicalEntry('entry-component-detail', 'Côn hoa thị', 'côn hoa thị', DictionaryConcept::APPROVED, 'vi-VN', ['public_slug' => 'con-hoa-thi'], 1, [$this->sense->conceptId])]; }
            public function listSenses(LexicalEntry $entry, array $context = []): array { return [$this->sense]; }
            public function listForms(LexicalEntry $entry): array { return []; }
            public function semanticReference(string $entryId, string $senseId): array { return ['status' => 'AVAILABLE', 'type' => 'component', 'id' => 'component-1', 'source' => 'MAPPING']; }
        };
        $query = new DictionaryPublicQuery($repo, null, static fn (string $type, string $id, ?string $url): ?string => '/linh-kien/con-hoa-thi/', $entries);

        $result = $query->detail('con-hoa-thi');

        self::assertSame('READY', $result['status']);
        self::assertSame('/linh-kien/con-hoa-thi/', $result['item']['url']);
        self::assertFalse($result['item']['dedicated']);
        self::assertFalse($result['item']['indexable']);
        self::assertFalse($result['indexable']);
    }

    public function test_ambiguous_compatibility_terms_remain_visible_without_auto_selecting_owner(): void
    {
        $first = new DictionaryConcept('vach-cam-component', 'Vách cam', 'Nghĩa linh kiện.', DictionaryConcept::APPROVED, 'component', 'component-1', '/linh-kien/vach-cam/', []);
        $second = new DictionaryConcept('vach-cam-classification', 'Vách cam', 'Nghĩa phân loại.', DictionaryConcept::APPROVED, 'classification', 'classification-1', '/phan-loai/vach-cam/', []);
        $repo = $this->repository([$first, $second], ['vach-cam-component' => [], 'vach-cam-classification' => []]);
        $entries = new class {
            public function listEntries(int $limit = 500): array { return []; }
        };

        $items = (new DictionaryPublicQuery($repo, null, null, $entries))->hub(500, 'Vách cam')['items'];

        self::assertCount(2, $items);
        self::assertSame([null, null], array_column($items, 'url'));
        self::assertSame([true, true], array_column($items, 'ambiguous'));
    }

    public function test_retired_durable_entry_is_not_reintroduced_by_compatibility_projection(): void
    {
        $concept = new DictionaryConcept('retired-sense', 'Thuật ngữ cũ', 'Không còn công khai.', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'thuat-ngu-cu']);
        $retired = new LexicalEntry('retired-entry', 'Thuật ngữ cũ', 'thuat-ngu-cu', DictionaryConcept::RETIRED, 'vi-VN', ['public_slug' => 'thuat-ngu-cu'], 2, [$concept->conceptId]);
        $repo = $this->repository([$concept], ['retired-sense' => []]);
        $entries = new class($retired) {
            public function __construct(private LexicalEntry $retired) {}
            public function listEntries(int $limit = 500): array { return []; }
            public function findDurableForConcept(string $conceptId): ?LexicalEntry { return $this->retired; }
        };

        self::assertSame(0, (new DictionaryPublicQuery($repo, null, null, $entries))->hub()['count']);
    }

    public function test_entry_hub_and_detail_render_multiple_senses_without_collapsing_them(): void
    {
        $first = new DictionaryConcept('11111111-1111-7111-8111-111111111111', 'Côn máy', 'Nghĩa máy', DictionaryConcept::APPROVED, 'model', '22222222-2222-7222-8222-222222222222', '/dong-ho/may/', ['domain' => 'máy']);
        $second = new DictionaryConcept('33333333-3333-7333-8333-333333333333', 'Côn bút', 'Nghĩa bút', DictionaryConcept::APPROVED, null, null, null, ['domain' => 'bút']);
        $repo = $this->repository([$first, $second], ['11111111-1111-7111-8111-111111111111' => [], '33333333-3333-7333-8333-333333333333' => []]);
        $entries = new class($first, $second) {
            public function __construct(private DictionaryConcept $first, private DictionaryConcept $second) {}
            public function listEntries(int $limit = 500): array { return [new LexicalEntry('44444444-4444-7444-8444-444444444444', 'Côn', 'côn', DictionaryConcept::APPROVED, 'vi-VN', ['public_slug' => 'con'], 1, [$this->first->conceptId, $this->second->conceptId])]; }
            public function listSenses(LexicalEntry $entry, array $context = []): array { return [$this->first, $this->second]; }
        };
        $query = new DictionaryPublicQuery($repo, null, static fn (?string $type, ?string $id, ?string $url): ?string => $url, $entries);
        $packet = $query->hub();
        if (count($packet['items']) !== 1) self::fail(json_encode($packet, JSON_UNESCAPED_UNICODE));
        self::assertCount(2, $packet['items'][0]['senses']);
        self::assertSame('/tu-dien/con/', $packet['items'][0]['url']);
        self::assertSame('READY', $query->detail('con')['status']);
    }

    public function test_multi_sense_entry_keeps_semantic_projection_inside_each_sense(): void
    {
        $first = new DictionaryConcept('s1', 'Côn', 'Nghĩa máy', DictionaryConcept::APPROVED, 'model', 'm1', '/mau/m1/', ['domain' => 'máy']);
        $second = new DictionaryConcept('s2', 'Côn', 'Nghĩa bút', DictionaryConcept::APPROVED, 'component', 'c1', '/linh-kien/c1/', ['domain' => 'bút']);
        $repo = $this->repository([$first, $second], ['s1' => [], 's2' => []]);
        $entries = new class($first, $second) {
            public function __construct(private DictionaryConcept $first, private DictionaryConcept $second) {}
            public function listEntries(int $limit = 500): array { return [new LexicalEntry('entry-côn', 'Côn', 'côn', DictionaryConcept::APPROVED, 'vi-VN', ['public_slug' => 'con'], 1, ['s1', 's2'])]; }
            public function listSenses(LexicalEntry $entry, array $context = []): array { return [$this->first, $this->second]; }
        };
        $projection = static fn (string $type, string $id): array => [
            'identity' => ['type' => $type, 'id' => $id, 'title' => $id],
            'knowledge' => ['items' => [['id' => 'k-' . $id]]],
            'relation_sections' => [],
        ];

        $item = (new DictionaryPublicQuery($repo, null, null, $entries, null, $projection))->detail('con')['item'];

        self::assertNull($item['canonical_owner']);
        self::assertSame([], $item['knowledge']['items']);
        self::assertSame('m1', $item['senses'][0]['canonical_owner']['id']);
        self::assertSame('c1', $item['senses'][1]['canonical_owner']['id']);
        self::assertSame('k-m1', $item['senses'][0]['knowledge']['items'][0]['id']);
        self::assertSame('k-c1', $item['senses'][1]['knowledge']['items'][0]['id']);
    }

    public function test_entry_sense_mapping_overrides_legacy_concept_destination_for_public_projection(): void
    {
        $sense = new DictionaryConcept('sense-map', '400 ngày', 'Loại đồng hồ.', DictionaryConcept::APPROVED, 'classification', 'legacy-owner', '/legacy/', ['public_slug' => '400-ngay']);
        $repo = $this->repository([$sense], ['sense-map' => []]);
        $entries = new class($sense) {
            public function __construct(private DictionaryConcept $sense) {}
            public function listEntries(int $limit = 500): array { return [new LexicalEntry('entry-map', '400 ngày', '400 ngày', DictionaryConcept::APPROVED, 'vi-VN', ['public_slug' => '400-ngay'], 4, [$this->sense->conceptId])]; }
            public function listSenses(LexicalEntry $entry, array $context = []): array { return [$this->sense]; }
            public function semanticReference(string $entryId, string $senseId): array { return ['status' => 'AVAILABLE', 'type' => 'classification', 'id' => 'mapped-owner', 'revision' => 9, 'source' => 'MAPPING']; }
        };
        $seen = [];
        $projection = static function (string $type, string $id) use (&$seen): array {
            $seen[] = [$type, $id];
            return ['identity' => ['type' => $type, 'id' => $id, 'title' => $id], 'knowledge' => ['items' => []], 'relation_sections' => []];
        };

        (new DictionaryPublicQuery($repo, null, null, $entries, null, $projection))->detail('400-ngay');

        self::assertSame([['classification', 'mapped-owner']], $seen);
    }

    public function test_entry_detail_fails_closed_when_public_slug_matches_multiple_entries(): void
    {
        $first = new DictionaryConcept('c1', 'Côn máy', 'Nghĩa máy', DictionaryConcept::APPROVED);
        $second = new DictionaryConcept('c2', 'Côn bút', 'Nghĩa bút', DictionaryConcept::APPROVED);
        $repo = $this->repository([$first, $second], ['c1' => [], 'c2' => []]);
        $entries = new class($first, $second) {
            public function __construct(private DictionaryConcept $first, private DictionaryConcept $second) {}
            public function listEntries(int $limit = 500): array
            {
                return [
                    new LexicalEntry('e1', 'Côn máy', 'côn máy', DictionaryConcept::APPROVED, 'vi-VN', ['public_slug' => 'con'], 1, [$this->first->conceptId]),
                    new LexicalEntry('e2', 'Côn bút', 'côn bút', DictionaryConcept::APPROVED, 'vi-VN', ['public_slug' => 'con'], 1, [$this->second->conceptId]),
                ];
            }
            public function listSenses(LexicalEntry $entry, array $context = []): array
            {
                return [$entry->entryId === 'e1' ? $this->first : $this->second];
            }
        };

        $query = new DictionaryPublicQuery($repo, null, null, $entries);

        self::assertSame('AMBIGUOUS', $query->detail('con')['status']);
    }

    public function test_missing_entry_sense_schema_uses_concept_compatibility_without_calling_entry_repository(): void
    {
        $concept = new DictionaryConcept('c1', 'Vai bò', 'Tên gọi dân gian.', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'vai-bo']);
        $repo = $this->repository([$concept], ['c1' => [new DictionaryLabel('c1', 'Vai bò', 'vai-bo', DictionaryLabel::PREFERRED)]]);
        $entries = new class {
            public function listEntries(int $limit = 500): array { throw new \LogicException('entry repository must not be queried'); }
        };

        $query = new DictionaryPublicQuery($repo, null, null, $entries, static fn (): bool => false);
        $packet = $query->hub();

        self::assertSame('AVAILABLE', $packet['status']);
        self::assertSame('Vai bò', $packet['items'][0]['title']);
        self::assertSame('/tu-dien/vai-bo/', $packet['items'][0]['url']);
        self::assertSame('READY', $query->detail('vai-bo')['status']);
    }

    public function test_entry_with_empty_destination_fields_is_public_standalone(): void
    {
        $concept = new DictionaryConcept('c-empty', 'Bộ nhớ cơ khí', 'Nghĩa độc lập.', DictionaryConcept::APPROVED, '', '', '', []);
        $repo = $this->repository([$concept], ['c-empty' => []]);
        $entries = new class($concept) {
            public function __construct(private DictionaryConcept $concept) {}
            public function listEntries(int $limit = 500): array
            {
                return [new LexicalEntry('e-empty', 'Bộ nhớ cơ khí', 'bộ nhớ cơ khí', DictionaryConcept::APPROVED, 'vi-VN', ['public_slug' => 'bo-nho-co-khi'], 1, [$this->concept->conceptId])];
            }
            public function listSenses(LexicalEntry $entry, array $context = []): array { return [$this->concept]; }
        };

        $query = new DictionaryPublicQuery($repo, null, static fn (?string $type, ?string $id, ?string $url): ?string => null, $entries);

        self::assertSame(1, $query->hub()['count']);
        self::assertSame('READY', $query->detail('bo-nho-co-khi')['status']);
    }

    public function test_persisted_entry_hydration_includes_active_sense_ids(): void
    {
        if (!defined('ARRAY_A')) define('ARRAY_A', 'ARRAY_A');
        $entryId = '11111111-1111-7111-8111-111111111111';
        $senseId = '22222222-2222-7222-8222-222222222222';
        $database = new class($entryId, $senseId) {
            public string $prefix = 'wp_';
            public function __construct(private string $entryId, private string $senseId) {}
            public function prepare(string $query, mixed ...$args): string { return $query; }
            public function get_row(string $query, mixed $output): array
            {
                return ['entry_uuid' => UuidCodec::toBinary($this->entryId), 'preferred_form' => 'Côn', 'normalized_preferred_form' => 'côn', 'status' => DictionaryConcept::APPROVED, 'locale' => 'vi-VN', 'context_json' => '{}', 'revision' => 1];
            }
            public function get_results(string $query, mixed $output): array { return [['concept_uuid' => UuidCodec::toBinary($this->senseId)]]; }
        };
        $concepts = $this->repository([new DictionaryConcept($senseId, 'Côn', 'Nghĩa', DictionaryConcept::APPROVED)], []);

        $entry = (new WpdbDictionaryEntryRepository($database, $concepts))->findDurableForConcept($senseId);

        self::assertInstanceOf(LexicalEntry::class, $entry);
        self::assertSame([$senseId], $entry->senseIds);
    }

    public function test_persisted_entry_repository_reads_mapping_level_semantic_reference(): void
    {
        if (!defined('ARRAY_A')) define('ARRAY_A', 'ARRAY_A');
        $entryId = '11111111-1111-7111-8111-111111111111';
        $senseId = '22222222-2222-7222-8222-222222222222';
        $database = new class($entryId, $senseId) {
            public string $prefix = 'wp_';
            public function __construct(private string $entryId, private string $senseId) {}
            public function prepare(string $query, mixed ...$args): string { return $query; }
            public function get_row(string $query, mixed $output): array
            {
                if (str_contains($query, 'semantic_reference_type')) return ['semantic_reference_type' => 'classification', 'semantic_reference_id' => 'mapped-owner', 'semantic_reference_revision' => 9];
                return ['entry_uuid' => UuidCodec::toBinary($this->entryId), 'preferred_form' => 'Côn', 'normalized_preferred_form' => 'côn', 'status' => DictionaryConcept::APPROVED, 'locale' => 'vi-VN', 'context_json' => '{}', 'revision' => 1];
            }
            public function get_results(string $query, mixed $output): array { return [['concept_uuid' => UuidCodec::toBinary($this->senseId)]]; }
        };
        $concepts = $this->repository([new DictionaryConcept($senseId, 'Côn', 'Nghĩa', DictionaryConcept::APPROVED)], []);

        $reference = (new WpdbDictionaryEntryRepository($database, $concepts))->semanticReference($entryId, $senseId);

        self::assertSame('AVAILABLE', $reference['status']);
        self::assertSame('classification', $reference['type']);
        self::assertSame('mapped-owner', $reference['id']);
        self::assertSame(9, $reference['revision']);
        self::assertSame('MAPPING', $reference['source']);
    }

    public function test_archive_reports_exact_total_and_full_alphabet_counts_across_pages(): void
    {
        $labels = ['Áo', 'Dây tóc', 'Đồng hồ', '400 ngày', 'Ébauche'];
        $senses = [];
        $entriesList = [];
        foreach ($labels as $index => $label) {
            $sense = new DictionaryConcept('archive-sense-' . $index, $label, 'Định nghĩa ' . $label, DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'archive-' . $index]);
            $senses[$sense->conceptId] = $sense;
            $entriesList[] = new LexicalEntry('archive-entry-' . $index, $label, mb_strtolower($label, 'UTF-8'), DictionaryConcept::APPROVED, 'vi-VN', ['public_slug' => 'archive-' . $index], 1, [$sense->conceptId]);
        }
        $repo = $this->repository(array_values($senses), array_fill_keys(array_keys($senses), []));
        $entries = new class($entriesList, $senses) {
            public function __construct(private array $entries, private array $senses) {}
            public function listEntries(int $limit = 500): array { return $this->entries; }
            public function listSenses(LexicalEntry $entry, array $context = []): array { return [$this->senses[$entry->senseIds[0]]]; }
            public function listForms(LexicalEntry $entry): array { return []; }
        };

        $query = new DictionaryPublicQuery($repo, null, null, $entries);
        $first = $query->archive(['page_size' => 2]);
        $second = $query->archive(['page_size' => 2, 'cursor' => $first['pagination']['next_cursor']]);

        self::assertSame('AVAILABLE', $first['status']);
        self::assertTrue($first['pagination']['total_exact']);
        self::assertSame(5, $first['pagination']['total_count']);
        self::assertSame(2, count($first['items']));
        self::assertSame(
            explode(' ', 'ALL 0–9 A Ă Â B C D Đ E Ê F G H I J K L M N O Ô Ơ P Q R S T U Ư V W X Y Z'),
            array_column($first['alphabet'], 'key'),
        );
        self::assertSame(5, $second['pagination']['total_count']);
        self::assertSame([], array_intersect(array_column($first['items'], 'entry_id'), array_column($second['items'], 'entry_id')));
        self::assertSame(1, array_values(array_filter($first['alphabet'], static fn (array $bucket): bool => $bucket['key'] === 'A'))[0]['count']);
        self::assertSame(1, array_values(array_filter($first['alphabet'], static fn (array $bucket): bool => $bucket['key'] === 'Đ'))[0]['count']);
        self::assertSame(1, array_values(array_filter($first['alphabet'], static fn (array $bucket): bool => $bucket['key'] === '0–9'))[0]['count']);
    }

    public function test_archive_uses_vietnamese_order_for_headwords_groups_and_filters(): void
    {
        $terms = [
            '400 ngày' => '0–9', 'Áo' => 'A', 'Ắc' => 'Ă', 'Âm' => 'Â', 'Búa' => 'B',
            'Ca' => 'C', 'Cà' => 'C', 'Cả' => 'C', 'Cã' => 'C', 'Cá' => 'C', 'Cạ' => 'C',
            'Căn' => 'C', 'Cân' => 'C', 'Dây' => 'D', 'Đồng' => 'Đ', 'Ébauche' => 'E', 'Ếch' => 'Ê',
            'Ong' => 'O', 'Ốc' => 'Ô', 'Ớt' => 'Ơ', 'Úp' => 'U', 'Ứng' => 'Ư', '時計' => '#',
        ];
        $concepts = [];
        foreach (array_reverse(array_keys($terms)) as $index => $title) {
            $concepts[] = new DictionaryConcept('ordered-' . $index, $title, 'Định nghĩa.', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'ordered-' . $index]);
        }
        $query = new DictionaryPublicQuery($this->repository($concepts, []));

        $read = [];
        $cursor = null;
        do {
            $packet = $query->archive(['page_size' => 3, 'cursor' => $cursor]);
            self::assertSame('AVAILABLE', $packet['status']);
            array_push($read, ...$packet['items']);
            $cursor = $packet['pagination']['next_cursor'];
        } while ($cursor !== null && count($read) < count($terms));

        self::assertNull($cursor);
        self::assertSame(array_keys($terms), array_column($read, 'title'));
        self::assertSame(array_values($terms), array_column($read, 'initial'));
        foreach (["a\u{0323}\u{0306}" => 'Ắc', 'Â' => 'Âm', 'd' => 'Dây', 'đ' => 'Đồng', 'ê' => 'Ếch', 'ô' => 'Ốc', 'ơ' => 'Ớt', 'ư' => 'Ứng', '#' => '時計'] as $initial => $title) {
            self::assertSame([$title], array_column($query->archive(['initial' => $initial])['items'], 'title'));
        }
    }

    public function test_archive_normalizes_nfc_nfd_and_keeps_d_and_d_stroke_buckets_distinct(): void
    {
        $labels = ["A\u{0301}o", 'Dây', 'Đồng', '400 ngày', '時計'];
        $senses = [];
        $entriesList = [];
        foreach ($labels as $index => $label) {
            $sense = new DictionaryConcept('browse-sense-' . $index, $label, 'Định nghĩa', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'browse-' . $index]);
            $senses[$sense->conceptId] = $sense;
            $entriesList[] = new LexicalEntry('browse-entry-' . $index, $label, mb_strtolower($label, 'UTF-8'), DictionaryConcept::APPROVED, 'vi-VN', ['public_slug' => 'browse-' . $index], 1, [$sense->conceptId]);
        }
        $repo = $this->repository(array_values($senses), array_fill_keys(array_keys($senses), []));
        $entries = new class($entriesList, $senses) {
            public function __construct(private array $entries, private array $senses) {}
            public function listEntries(int $limit = 500): array { return $this->entries; }
            public function listSenses(LexicalEntry $entry, array $context = []): array { return [$this->senses[$entry->senseIds[0]]]; }
        };

        $query = new DictionaryPublicQuery($repo, null, null, $entries);
        $all = $query->archive(['page_size' => 20]);

        self::assertSame(5, $all['pagination']['total_count']);
        $counts = [];
        foreach ($all['alphabet'] as $bucket) $counts[$bucket['key']] = $bucket['count'];
        self::assertSame(1, $counts['A']);
        self::assertSame(1, $counts['D']);
        self::assertSame(1, $counts['Đ']);
        self::assertSame(1, $counts['0–9']);
        self::assertSame(1, $counts['#']);
        self::assertCount(1, $query->archive(['initial' => 'D', 'page_size' => 20])['items']);
        self::assertCount(1, $query->archive(['initial' => 'Đ', 'page_size' => 20])['items']);
    }

    public function test_numbered_archive_matches_cursor_order_and_exposes_other_letter_availability(): void
    {
        $terms = ['Củ côn', 'Cà', 'Cân', 'Dây', 'Đĩa', 'Côn'];
        $concepts = [];
        foreach ($terms as $index => $title) {
            $concepts[] = new DictionaryConcept('number-' . $index, $title, 'Định nghĩa chung.', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'number-' . $index]);
        }
        $query = new DictionaryPublicQuery($this->repository($concepts, []));
        $scope = ['initial' => 'C', 'query' => 'chung', 'page_size' => 3];
        $first = $query->archive($scope);
        $second = $query->archive($scope + ['page' => 2]);
        $legacy = $query->archive($scope + ['cursor' => $first['pagination']['next_cursor']]);
        self::assertSame(['Cà', 'Cân', 'Côn'], array_column($first['items'], 'title'));
        self::assertSame(['Củ côn'], array_column($second['items'], 'title'));
        self::assertSame($legacy, $second);
        self::assertSame(2, $second['pagination']['page']);
        self::assertSame(2, $second['pagination']['page_count']);
        self::assertSame(4, $second['pagination']['first_item']);
        self::assertSame(4, $second['pagination']['last_item']);
        $counts = array_column($first['alphabet'], 'count', 'key');
        self::assertSame(4, $counts['C']);
        self::assertSame(1, $counts['D']);
        self::assertSame(1, $counts['Đ']);
        self::assertSame(0, $counts['Ô']);
        self::assertSame('DICTIONARY_PAGE_OUT_OF_RANGE', $query->archive($scope + ['page' => 3])['reason']);
        self::assertSame('DICTIONARY_PAGE_INVALID', $query->archive(['page' => 0])['reason']);
        self::assertSame('DICTIONARY_PAGE_CURSOR_CONFLICT', $query->archive($scope + ['page' => 2, 'cursor' => $first['pagination']['next_cursor']])['reason']);
        self::assertSame('EMPTY', $query->archive(['initial' => 'Ô', 'page' => 1])['status']);
    }

    public function test_archive_cursor_is_bound_to_query_and_initial(): void
    {
        $sense = new DictionaryConcept('cursor-sense', 'Côn', 'Định nghĩa', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'con']);
        $other = new DictionaryConcept('cursor-other-sense', 'Dây', 'Định nghĩa', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'day']);
        $repo = $this->repository([$sense, $other], ['cursor-sense' => [], 'cursor-other-sense' => []]);
        $entries = new class($sense, $other) {
            public function __construct(private DictionaryConcept $sense, private DictionaryConcept $other) {}
            public function listEntries(int $limit = 500): array { return [new LexicalEntry('cursor-entry', 'Côn', 'côn', DictionaryConcept::APPROVED, 'vi-VN', ['public_slug' => 'con'], 1, [$this->sense->conceptId]), new LexicalEntry('cursor-other-entry', 'Dây', 'day', DictionaryConcept::APPROVED, 'vi-VN', ['public_slug' => 'day'], 1, [$this->other->conceptId])]; }
            public function listSenses(LexicalEntry $entry, array $context = []): array { return [$entry->entryId === 'cursor-entry' ? $this->sense : $this->other]; }
        };
        $query = new DictionaryPublicQuery($repo, null, null, $entries);
        $cursor = $query->archive(['page_size' => 1])['pagination']['next_cursor'];

        self::assertSame('CONFLICT', $query->archive(['query' => 'khác', 'cursor' => $cursor])['status']);
        self::assertSame('CONFLICT', $query->archive(['initial' => 'D', 'cursor' => $cursor])['status']);
        self::assertSame('CONFLICT', $query->archive(['cursor' => 'not-a-valid-cursor'])['status']);
    }

    public function test_archive_keeps_runtime_failure_distinct_from_empty(): void
    {
        $repo = $this->repository([], []);
        $entries = new class {
            public function listEntries(int $limit = 500): array { throw new \RuntimeException('read failed'); }
        };
        $query = new DictionaryPublicQuery($repo, null, null, $entries, static fn (): bool => true);

        self::assertSame('UNAVAILABLE', $query->archive(['page_size' => 20])['status']);
        self::assertSame('EMPTY', (new DictionaryPublicQuery($repo, null, null, new class { public function listEntries(int $limit = 500): array { return []; } }, static fn (): bool => true))->archive(['page_size' => 20])['status']);
    }

    public function test_archive_batch_reader_avoids_entry_proportional_hydration_queries(): void
    {
        $sense = new DictionaryConcept('batch-sense', 'Côn', 'Định nghĩa', DictionaryConcept::APPROVED, null, null, null, ['public_slug' => 'con']);
        $repo = new class($sense) implements DictionaryConceptRepository {
            public function __construct(private DictionaryConcept $sense) {}
            public function readApprovedArchiveCandidates(int $limit = 100, ?string $cursor = null, string $query = ''): array { return ['rows' => [], 'next_cursor' => null]; }
            public function findById(string $conceptId): ?DictionaryConcept { return $conceptId === $this->sense->conceptId ? $this->sense : null; }
            public function findApprovedByNormalizedLabel(string $normalizedLabel, array $context = []): array { return []; }
            public function listApproved(int $limit = 500): array { return []; }
            public function listLabels(string $conceptId, bool $includeInactive = false): array { throw new \LogicException('per-item label query'); }
            public function createConcept(DictionaryConcept $concept): DictionaryConcept { return $concept; }
            public function updateConcept(DictionaryConcept $concept, int $expectedRevision): DictionaryConcept { return $concept; }
            public function addLabel(DictionaryLabel $label): DictionaryLabel { return $label; }
            public function saveLabel(DictionaryLabel $label, string $previousNormalizedLabel, int $expectedConceptRevision): DictionaryLabel { return $label; }
        };
        $entries = new class($sense) {
            public int $batches = 0;
            public array $formLoads = [];
            public function __construct(private DictionaryConcept $sense) {}
            public function readArchiveCandidates(int $limit = 100, ?string $cursor = null, string $query = '', bool $includeLexicalForms = true): array
            {
                $this->batches++;
                $this->formLoads[] = $includeLexicalForms;
                if ($this->batches > 1) return ['rows' => [], 'next_cursor' => null];
                return ['rows' => [['kind' => 'ENTRY', 'entry' => new LexicalEntry('batch-entry', 'Côn', 'côn', DictionaryConcept::APPROVED, 'vi-VN', ['public_slug' => 'con'], 1, [$this->sense->conceptId]), 'senses' => [$this->sense], 'forms' => [], 'labels' => [$this->sense->conceptId => []]]], 'next_cursor' => 'batch-2'];
            }
            public function listForms(LexicalEntry $entry): array { throw new \LogicException('per-entry form query'); }
        };

        $result = (new DictionaryPublicQuery($repo, null, null, $entries))->archive(['page_size' => 20, 'summary_only' => true]);

        self::assertSame('AVAILABLE', $result['status']);
        self::assertSame(1, $result['pagination']['total_count']);
        self::assertSame(2, $entries->batches);
        self::assertSame([false, false], $entries->formLoads);
        $entries->batches = 0;
        $entries->formLoads = [];
        (new DictionaryPublicQuery($repo, null, null, $entries))->archive(['query' => 'côn', 'summary_only' => true]);
        self::assertSame([true, true], $entries->formLoads);
    }

    private function repository(array $concepts, array $labels): DictionaryConceptRepository
    {
        return new class($concepts, $labels) implements DictionaryConceptRepository {
            public function __construct(private array $concepts, private array $labels) {}
            public function findById(string $conceptId): ?DictionaryConcept { foreach ($this->concepts as $concept) if ($concept->conceptId === $conceptId) return $concept; return null; }
            public function findApprovedByNormalizedLabel(string $normalizedLabel, array $context = []): array { return []; }
            public function listApproved(int $limit = 500): array { return array_slice($this->concepts, 0, $limit); }
            public function listLabels(string $conceptId, bool $includeInactive = false): array { return $this->labels[$conceptId] ?? []; }
            public function createConcept(DictionaryConcept $concept): DictionaryConcept { return $concept; }
            public function updateConcept(DictionaryConcept $concept, int $expectedRevision): DictionaryConcept { return $concept; }
            public function addLabel(DictionaryLabel $label): DictionaryLabel { return $label; }
            public function saveLabel(DictionaryLabel $label, string $previousNormalizedLabel, int $expectedConceptRevision): DictionaryLabel { return $label; }
        };
    }
}
