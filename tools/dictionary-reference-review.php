<?php
declare(strict_types=1);

use NHK\Core\Application\Dictionary\{DictionaryReferenceReview, DictionaryRuntime};

if ($argc !== 4 || !is_file($argv[1]) || filesize($argv[1]) > 2_000_000) {
    fwrite(STDERR, "Usage: php tools/dictionary-reference-review.php INPUT.json SOURCE_VERSION RETRIEVED_AT_UTC\n");
    exit(2);
}
try {
    $export = json_decode((string) file_get_contents($argv[1]), true, 64, JSON_THROW_ON_ERROR);
    require_once dirname(__DIR__) . '/public/wp-load.php';
    $runtime = new DictionaryRuntime($GLOBALS['wpdb']);
    if (!$runtime->entrySenseAvailable()) throw new RuntimeException('DICTIONARY_ENTRY_SENSE_SCHEMA_UNAVAILABLE');
    $packet = (new DictionaryReferenceReview())->reviewGetty($export, $argv[2], $argv[3], $runtime->resolveEntrySense(...));
    echo json_encode($packet, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
