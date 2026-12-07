<?php
declare(strict_types=1);

use NHK\Core\Application\Dictionary\DictionaryRuntime;
use NHK\Core\Shared\TestRuntimeIdentityPolicy;

if ($argc !== 4 || !ctype_digit($argv[1])) {
    fwrite(STDERR, "Usage: php tools/dictionary-runtime-benchmark.php MINIMUM_ENTRIES ENGLISH_FORM TYPO_HEADWORD\n");
    exit(2);
}

define('SAVEQUERIES', true);
require dirname(__DIR__) . '/public/wp-load.php';
global $wpdb;
if (!TestRuntimeIdentityPolicy::evaluateWordPress($wpdb)['allowed']
    || $wpdb->get_var('SELECT @@skip_networking') != 1) {
    fwrite(STDERR, "DICTIONARY_BENCHMARK_REQUIRES_ISOLATED_TEST\n");
    exit(3);
}

$runtime = new DictionaryRuntime($wpdb);
$query = $runtime->publicQuery();
$browse = $query->archive(['page_size' => 24]);
$size = (int) ($browse['total_count'] ?? 0);
$cursor = $browse['pagination']['next_cursor'] ?? null;
if ($size < (int) $argv[1] || !is_string($cursor)) throw new RuntimeException('DICTIONARY_BENCHMARK_FIXTURE_INCOMPLETE');

$operations = [
    'browse' => [fn () => $query->archive(['page_size' => 24]), fn (array $result): bool => ($result['total_count'] ?? null) === $size],
    'page_2' => [fn () => $query->archive(['page_size' => 24, 'cursor' => $cursor]),
        fn (array $result): bool => ($result['total_count'] ?? null) === $size && $result['items'][0]['entry_id'] !== $browse['items'][0]['entry_id']],
    'exact_foreign_form' => [fn () => $query->archive(['query' => $argv[2]]), fn (array $result): bool => ($result['total_count'] ?? null) === 1],
    'spelling' => [fn () => $query->archive(['query' => $argv[3]]),
        static fn (array $result): bool => ($result['status'] ?? null) === 'EMPTY' && ($result['suggestions'] ?? []) !== []],
    'topic' => [fn () => $query->archive(['topic' => 'component']),
        static fn (array $result): bool => in_array($result['status'] ?? '', ['AVAILABLE', 'EMPTY'], true)],
    'exact_resolver' => [fn () => $runtime->resolveEntrySense($argv[2], ['lexical_locale' => 'en-GB']),
        static fn (array $result): bool => ($result['status'] ?? null) === 'RESOLVED'],
];

foreach ($operations as $operation => [$run, $passes]) {
    $samples = [];
    for ($iteration = 0; $iteration < 3; ++$iteration) {
        $wpdb->queries = [];
        memory_reset_peak_usage();
        $start = hrtime(true);
        $result = $run();
        $elapsed = (hrtime(true) - $start) / 1e6;
        if (!$passes($result)) throw new RuntimeException('DICTIONARY_BENCHMARK_RESULT_MISMATCH:' . $operation);
        $samples[] = [
            'runtime_ms' => round($elapsed, 1),
            'mysql_ms' => round(array_sum(array_column($wpdb->queries, 1)) * 1000, 1),
            'queries' => count($wpdb->queries),
            'peak_mib' => round(memory_get_peak_usage(true) / 1048576, 1),
        ];
    }
    usort($samples, static fn (array $a, array $b): int => $a['runtime_ms'] <=> $b['runtime_ms']);
    echo json_encode(['public_entries' => $size, 'operation' => $operation, 'median' => $samples[1]], JSON_THROW_ON_ERROR) . PHP_EOL;
}
