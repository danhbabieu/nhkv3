<?php
declare(strict_types=1);

namespace NHK\Core\Infrastructure\Dictionary;

use NHK\Core\Application\Dictionary\DictionaryLexicalBrowsePolicy;

/** Indexed suggestions from a current public lexical projection generation. */
final class WpdbDictionaryPrefixProjection
{
    public function __construct(private readonly object $database, private readonly string $table)
    {
        if (preg_match('/^[a-zA-Z0-9_]+$/D', $table) !== 1) throw new \InvalidArgumentException('INVALID_PROJECTION_TABLE');
    }

    public function suggest(string $prefix, int $limit = 8): array
    {
        $key = (new DictionaryLexicalBrowsePolicy())->withoutDiacritics($prefix);
        if (mb_strlen($key) < 2 || strlen($key) > 1020) return [];
        $sql = "SELECT label,identity,url FROM {$this->table}
            WHERE term_key>=UNHEX(%s) AND term_key<UNHEX(%s)
            ORDER BY term_key,identity LIMIT %d";
        $rows = $this->database->get_results($this->database->prepare(
            $sql, bin2hex($key), bin2hex($key . "\xff"), max(1, min(24, $limit)),
        ), ARRAY_A);
        if (!is_array($rows) || $this->database->last_error !== '') throw new \RuntimeException('DICTIONARY_PREFIX_PROJECTION_READ_FAILED');
        return $rows;
    }
}
