<?php
declare(strict_types=1);

use NHK\Core\Application\Dictionary\DictionaryPublicQuery;
use NHK\Core\Contracts\Dictionary\DictionaryConceptRepository;
use NHK\Core\Domain\Dictionary\DictionaryConcept;
use NHK\Core\Domain\Dictionary\DictionaryLabel;
use NHK\Core\Domain\Dictionary\LexicalEntry;

require dirname(__DIR__) . '/vendor/autoload.php';

// Synthetic streaming repository. This measures the public PHP projection and
// ranking without creating terms or writing to a WordPress database.
$concepts = new class implements DictionaryConceptRepository {
    public function findById(string $conceptId): ?DictionaryConcept { return null; }
    public function findApprovedByNormalizedLabel(string $normalizedLabel, array $context = []): array { return []; }
    public function listApproved(int $limit = 500): array { return []; }
    public function listLabels(string $conceptId, bool $includeInactive = false): array { return []; }
    public function createConcept(DictionaryConcept $concept): DictionaryConcept { throw new LogicException('READ_ONLY'); }
    public function updateConcept(DictionaryConcept $concept, int $expectedRevision): DictionaryConcept { throw new LogicException('READ_ONLY'); }
    public function addLabel(DictionaryLabel $label): DictionaryLabel { throw new LogicException('READ_ONLY'); }
    public function saveLabel(DictionaryLabel $label, string $previousNormalizedLabel, int $expectedConceptRevision): DictionaryLabel { throw new LogicException('READ_ONLY'); }

    public function readApprovedArchiveCandidates(int $limit, ?string $cursor, string $query): array
    {
        return ['rows' => [], 'next_cursor' => null];
    }
};

foreach ([10000, 50000] as $size) {
    $entries = new class($size) {
        public function __construct(private readonly int $size) {}

        public function readArchiveCandidates(int $limit, ?string $cursor, string $query): array
        {
            $start = (int) $cursor;
            $end = min($this->size, $start + $limit);
            $rows = [];
            for ($index = $start; $index < $end; ++$index) {
                $term = $index === $this->size - 1 ? 'Con lắc' : sprintf('Cụm bánh răng mẫu %05d', $index);
                $id = (string) $index;
                $sense = new DictionaryConcept($id, $term, 'Cụm có bánh răng dùng trong cơ cấu truyền động.', DictionaryConcept::APPROVED);
                $entry = new LexicalEntry($id, $term, mb_strtolower($term), DictionaryConcept::APPROVED, 'vi-VN', ['public_slug' => 'mau-' . $id], 1, [$id]);
                $rows[] = ['entry' => $entry, 'senses' => [$sense], 'forms' => [], 'labels' => [$id => []]];
            }
            return ['rows' => $rows, 'next_cursor' => $end < $this->size ? (string) $end : null];
        }
    };
    $archive = new DictionaryPublicQuery($concepts, null, null, $entries, static fn (): bool => true);
    $operations = [
        'browse' => [[], $size],
        'exact' => [['query' => 'con lac'], 1],
        'typo' => [['query' => 'con lacx'], 0],
    ];
    foreach ($operations as $operation => [$request, $expected]) {
        $times = [];
        for ($iteration = 0; $iteration < 3; ++$iteration) {
            $start = hrtime(true);
            $result = $archive->archive($request);
            $times[] = (hrtime(true) - $start) / 1e6;
            if (($result['total_count'] ?? null) !== $expected) throw new RuntimeException('BENCHMARK_RESULT_MISMATCH');
            if ($operation === 'typo' && ($result['suggestions'][0]['title'] ?? null) !== 'Con lắc') throw new RuntimeException('BENCHMARK_SUGGESTION_MISSING');
        }
        sort($times, SORT_NUMERIC);
        echo json_encode(['entries' => $size, 'operation' => $operation, 'median_ms' => round($times[1], 1),
            'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1), 'includes_database' => false], JSON_THROW_ON_ERROR), PHP_EOL;
    }
}
