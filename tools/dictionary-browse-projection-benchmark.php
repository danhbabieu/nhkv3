<?php
declare(strict_types=1);

use NHK\Core\Application\Dictionary\DictionaryRuntime;
use NHK\Core\Infrastructure\Dictionary\{WpdbDictionaryBrowseProjection, WpdbDictionaryPrefixProjection};
use NHK\Core\Shared\TestRuntimeIdentityPolicy;

require dirname(__DIR__) . '/public/wp-load.php';
global $wpdb;
if (!TestRuntimeIdentityPolicy::evaluateWordPress($wpdb)['allowed']
    || $wpdb->get_var('SELECT @@skip_networking') != 1) {
    fwrite(STDERR, "DICTIONARY_BENCHMARK_REQUIRES_ISOLATED_TEST\n");
    exit(3);
}

// The connection owns this disposable projection. It cannot persist after exit.
$table = 'nhk_bench_browse_projection';
$sql = "CREATE TEMPORARY TABLE {$table} (
    sort_key VARBINARY(1700) NOT NULL,
    title_key VARBINARY(1020) NOT NULL,
    identity VARBINARY(64) NOT NULL,
    initial_key VARBINARY(8) NOT NULL,
    topic VARBINARY(40) NOT NULL,
    title TEXT NOT NULL, url TEXT NOT NULL, description TEXT NOT NULL,
    PRIMARY KEY (sort_key,title_key,identity),
    KEY initial_browse (initial_key,sort_key,title_key,identity),
    KEY topic_browse (topic,sort_key,title_key,identity),
    KEY topic_initial_browse (topic,initial_key,sort_key,title_key,identity)
) ENGINE=InnoDB";
if ($wpdb->query($sql) === false) throw new RuntimeException('BENCHMARK_PROJECTION_CREATE_FAILED');
$termsTable = 'nhk_bench_browse_terms';
if ($wpdb->query("CREATE TEMPORARY TABLE {$termsTable} (
    term_key VARBINARY(1020) NOT NULL, identity VARBINARY(64) NOT NULL,
    url TEXT NOT NULL, label TEXT NOT NULL,
    PRIMARY KEY (term_key,identity)
) ENGINE=InnoDB") === false) throw new RuntimeException('BENCHMARK_TERM_PROJECTION_CREATE_FAILED');

$query = (new DictionaryRuntime($wpdb))->publicQuery();
$sampleLimit = $argv[1] ?? null;
if ($sampleLimit !== null && $sampleLimit !== '10000') throw new InvalidArgumentException('BENCHMARK_SAMPLE_LIMIT_INVALID');
$sampleRows = [];
$count = 0;
$started = hrtime(true);
$pending = [];
$pendingTerms = [];
$termCount = 0;
$flush = static function () use ($wpdb, $table, $termsTable, &$pending, &$pendingTerms): void {
    if ($pending === []) return;
    $columns = 'sort_key,title_key,identity,initial_key,topic,title,url,description';
    $tuples = implode(',', array_fill(0, count($pending), '(%s,%s,%s,%s,%s,%s,%s,%s)'));
    $statement = $wpdb->prepare("INSERT INTO {$table} ({$columns}) VALUES {$tuples}", array_merge(...$pending));
    if ($wpdb->query($statement) !== count($pending)) throw new RuntimeException('BENCHMARK_PROJECTION_INSERT_FAILED');
    $pending = [];
    if ($pendingTerms !== []) {
        $tuples = implode(',', array_fill(0, count($pendingTerms), '(%s,%s,%s,%s)'));
        $statement = $wpdb->prepare("INSERT INTO {$termsTable} (term_key,identity,url,label) VALUES {$tuples}", array_merge(...$pendingTerms));
        if ($wpdb->query($statement) !== count($pendingTerms)) throw new RuntimeException('BENCHMARK_TERMS_INSERT_FAILED');
        $pendingTerms = [];
    }
};
foreach ($query->browseProjectionRows(true) as $row) {
    foreach ($row['search_terms'] as $key => $label) {
        if (strlen((string) $key) > 1020) throw new RuntimeException('BENCHMARK_TERM_KEY_TOO_LONG');
        $pendingTerms[] = [(string) $key, $row['identity'], $row['url'], $label];
        ++$termCount;
    }
    unset($row['search_terms']);
    if (strlen($row['sort_key']) > 1700 || strlen($row['title_key']) > 1020 || strlen($row['identity']) > 64) {
        throw new RuntimeException('BENCHMARK_PROJECTION_KEY_TOO_LONG');
    }
    $pending[] = array_values($row);
    ++$count;
    if (count($pending) === 250) $flush();
    if ($sampleLimit !== null) {
        $sampleRows[] = $row;
        if ($count === (int) $sampleLimit) break;
    }
}
$flush();
$buildMs = (hrtime(true) - $started) / 1e6;
if ($sampleLimit !== null && $count !== (int) $sampleLimit) throw new RuntimeException('BENCHMARK_SAMPLE_INCOMPLETE');
usort($sampleRows, static function (array $left, array $right): int {
    foreach (['sort_key', 'title_key', 'identity'] as $field) {
        $comparison = strcmp($left[$field], $right[$field]);
        if ($comparison !== 0) return $comparison;
    }
    return 0;
});

$reader = new WpdbDictionaryBrowseProjection($wpdb, $table);
for ($i = 0, $cursor = null, $legacyCursor = null; $i < 2; ++$i) {
    $times = [];
    for ($repeat = 0; $repeat < 5; ++$repeat) {
        $started = hrtime(true);
        $result = $reader->page(24, '', '', $cursor);
        $times[] = (hrtime(true) - $started) / 1e6;
    }
    $pageStatement = $wpdb->last_query;
    $explain = $wpdb->dbh->query('EXPLAIN FORMAT=TRADITIONAL ' . $pageStatement);
    if (!$explain instanceof mysqli_result) throw new RuntimeException('BENCHMARK_EXPLAIN_FAILED');
    $plan = $explain->fetch_assoc();
    $analysis = $wpdb->dbh->query('EXPLAIN ANALYZE FORMAT=TREE ' . $pageStatement);
    if (!$analysis instanceof mysqli_result) throw new RuntimeException('BENCHMARK_EXPLAIN_ANALYZE_FAILED');
    preg_match_all('/actual time=[^\s]+ rows=(\d+)/', (string) ($analysis->fetch_row()[0] ?? ''), $observedRows);
    $legacy = $sampleLimit === null
        ? $query->archive(['page_size' => 24, 'summary_only' => true, 'cursor' => $legacyCursor])
        : ['total_count' => count($sampleRows), 'items' => array_slice($sampleRows, $i * 24, 24)];
    if (($legacy['total_count'] ?? null) !== $count || array_column($legacy['items'], 'url') !== array_column($result['items'], 'url')) {
        throw new RuntimeException('BENCHMARK_PROJECTION_PARITY_FAILED');
    }
    sort($times, SORT_NUMERIC);
    echo json_encode([
        'public_entries' => $count, 'build_ms' => round($buildMs, 2),
        'page' => $i + 1, 'page_median_ms' => round($times[2], 3),
        'access_type' => $plan['type'] ?? null, 'index' => $plan['key'] ?? null,
        'estimated_rows' => $plan['rows'] ?? null, 'actual_iterator_rows' => array_map('intval', $observedRows[1]), 'parity_basis' => $sampleLimit === null ? 'canonical_archive' : 'php_ordered_sample',
    ], JSON_THROW_ON_ERROR), PHP_EOL;
    $cursor = $result['next_cursor'];
    $legacyCursor = $legacy['pagination']['next_cursor'] ?? null;
    if ($cursor === null) break;
}

$prefix = new WpdbDictionaryPrefixProjection($wpdb, $termsTable);
$times = [];
for ($repeat = 0; $repeat < 5; ++$repeat) {
    $started = hrtime(true);
    $suggestions = $prefix->suggest('Timing gauge');
    $times[] = (hrtime(true) - $started) / 1e6;
    if (count($suggestions) !== 8 || !str_starts_with($suggestions[0]['label'] ?? '', 'Timing gauge ')) throw new RuntimeException('BENCHMARK_PREFIX_RESULT_MISSING');
}
sort($times, SORT_NUMERIC);
$explain = $wpdb->dbh->query('EXPLAIN FORMAT=TRADITIONAL ' . $wpdb->last_query);
$plan = $explain instanceof mysqli_result ? $explain->fetch_assoc() : null;
echo json_encode(['public_entries' => $count, 'term_count' => $termCount,
    'operation' => 'prefix_suggestion', 'median_ms' => round($times[2], 3),
    'access_type' => $plan['type'] ?? null, 'index' => $plan['key'] ?? null,
], JSON_THROW_ON_ERROR), PHP_EOL;
