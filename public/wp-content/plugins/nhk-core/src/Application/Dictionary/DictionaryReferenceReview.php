<?php
declare(strict_types=1);

namespace NHK\Core\Application\Dictionary;

use NHK\Core\Domain\Dictionary\DictionaryLanguageTag;

final class DictionaryReferenceReview
{
    public const LICENSE = 'https://opendatacommons.org/licenses/by/1-0/';

    /**
     * Reads a bounded Getty AAT SPARQL JSON export. The export must be scoped
     * by the selected AAT ancestor, returned in every row as ?scope.
     * The lookup only reads NHK and returns possible matches for review.
     */
    public function reviewGetty(array $export, string $version, string $retrievedAt, callable $lookup): array
    {
        $rows = $export['results']['bindings'] ?? null;
        $retrieved = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $retrievedAt);
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 1000
            || trim($version) === '' || strlen($version) > 128
            || $retrieved === false || $retrieved->format('Y-m-d\TH:i:s\Z') !== $retrievedAt) {
            throw new \InvalidArgumentException('DICTIONARY_REFERENCE_EXPORT_INVALID');
        }

        $records = [];
        foreach ($rows as $row) {
            if (!is_array($row)) throw new \InvalidArgumentException('DICTIONARY_REFERENCE_ROW_INVALID');
            $concept = self::conceptUri($row['concept'] ?? null);
            $scope = self::conceptUri($row['scope'] ?? null);
            $label = self::literal($row['label'] ?? null, 255);
            if ($concept === null || $scope === null || $label === null) {
                throw new \InvalidArgumentException('DICTIONARY_REFERENCE_ROW_INVALID');
            }
            $record = $records[$concept] ?? ['scope_roots' => [], 'forms' => [], 'scope_notes' => [], 'broader' => []];
            $record['scope_roots'][$scope] = $scope;
            $record['forms'][$label['locale'] . ':' . $label['text']] = $label;
            if (isset($row['note'])) {
                $note = self::literal($row['note'], 4000);
                if ($note === null) throw new \InvalidArgumentException('DICTIONARY_REFERENCE_SCOPE_NOTE_INVALID');
                $record['scope_notes'][$note['locale'] . ':' . $note['text']] = $note;
            }
            if (isset($row['broader'])) {
                $parent = self::conceptUri($row['broader']);
                if ($parent === null || $parent === $concept) throw new \InvalidArgumentException('DICTIONARY_REFERENCE_PARENT_INVALID');
                $record['broader'][$parent] = $parent;
            }
            $records[$concept] = $record;
        }

        ksort($records);
        $items = [];
        foreach ($records as $concept => $record) {
            foreach ($record as &$values) {
                ksort($values);
                $values = array_values($values);
            }
            unset($values);
            $matches = [];
            foreach ($record['forms'] as $form) {
                $matches[] = $form + ['result' => $lookup($form['text'], ['lexical_locale' => $form['locale']])];
            }
            $items[] = $record + [
                'external_uri' => $concept,
                'source_fingerprint' => hash('sha256', json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
                'matches' => $matches,
                'review_status' => 'REVIEW_REQUIRED',
            ];
        }
        return [
            'source' => 'Getty Art & Architecture Thesaurus',
            'source_version' => $version,
            'retrieved_at' => $retrievedAt,
            'license_url' => self::LICENSE,
            'attribution' => 'Contains information from the J. Paul Getty Trust, Getty Research Institute, Art & Architecture Thesaurus, which is made available under the ODC Attribution License',
            'read_only' => true,
            'items' => $items,
        ];
    }

    private static function conceptUri(mixed $binding): ?string
    {
        if (!is_array($binding)) return null;
        $uri = $binding['value'] ?? null;
        return ($binding['type'] ?? '') === 'uri' && is_string($uri)
            && preg_match('~^https?://vocab\.getty\.edu/aat/([0-9]{9})$~D', $uri, $match) === 1
            ? 'http://vocab.getty.edu/aat/' . $match[1] : null;
    }

    private static function literal(mixed $binding, int $maxLength): ?array
    {
        if (!is_array($binding)) return null;
        $value = $binding['value'] ?? null;
        $language = $binding['xml:lang'] ?? null;
        $locale = is_string($language) ? DictionaryLanguageTag::canonicalize($language) : null;
        if (($binding['type'] ?? '') !== 'literal' || !is_string($value) || trim($value) === ''
            || mb_strlen($value) > $maxLength || $locale === null) return null;
        return ['text' => $value, 'locale' => $locale];
    }
}
