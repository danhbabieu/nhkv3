<?php
declare(strict_types=1);

namespace NHK\Core\Infrastructure\Dictionary;

/**
 * Page reader for an immutable, derived browse generation. Lifecycle and
 * invalidation belong to the publisher. Callers must supply a current generation.
 */
final class WpdbDictionaryBrowseProjection
{
    private readonly string $table;

    public function __construct(private readonly object $database, string $table)
    {
        if (preg_match('/^[a-zA-Z0-9_]+$/D', $table) !== 1) throw new \InvalidArgumentException('INVALID_PROJECTION_TABLE');
        $this->table = $table;
    }

    public function page(int $limit, string $initial = '', string $topic = '', ?array $after = null): array
    {
        if ($after !== null) {
            foreach (['sort_key', 'title_key', 'identity'] as $key) {
                if (!is_string($after[$key] ?? null) || $after[$key] === '') throw new \InvalidArgumentException('INVALID_PROJECTION_CURSOR');
            }
        }
        $sql = "SELECT sort_key,title_key,identity,initial_key,topic,title,url,description FROM {$this->table}";
        $filters = [];
        $parameters = [];
        if ($initial !== '') {
            $filters[] = 'initial_key=%s';
            $parameters[] = $initial;
        }
        if ($topic !== '') {
            $filters[] = 'topic=%s';
            $parameters[] = $topic;
        }
        if ($after !== null) {
            $filters[] = '(sort_key>%s OR (sort_key=%s AND title_key>%s) OR (sort_key=%s AND title_key=%s AND identity>%s))';
            array_push($parameters, $after['sort_key'], $after['sort_key'], $after['title_key'], $after['sort_key'], $after['title_key'], $after['identity']);
        }
        if ($filters !== []) $sql .= ' WHERE ' . implode(' AND ', $filters);
        $sql .= ' ORDER BY sort_key,title_key,identity LIMIT %d';
        $limit = max(1, min(500, $limit));
        $parameters[] = $limit + 1;
        $statement = $this->database->prepare($sql, ...$parameters);
        $rows = $this->database->get_results($statement, ARRAY_A);
        if (!is_array($rows) || $this->database->last_error !== '') {
            throw new \RuntimeException('DICTIONARY_BROWSE_PROJECTION_READ_FAILED');
        }
        $hasMore = count($rows) > $limit;
        if ($hasMore) array_pop($rows);
        $cursor = $hasMore ? array_intersect_key($rows[array_key_last($rows)], array_flip(['sort_key', 'title_key', 'identity'])) : null;
        return ['items' => $rows, 'next_cursor' => $cursor];
    }
}
