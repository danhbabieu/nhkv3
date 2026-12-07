<?php
declare(strict_types=1);

namespace NHK\Core\Application\Dictionary;

/** Read-only lexical browse normalization; public slugs remain a separate policy. */
final class DictionaryLexicalBrowsePolicy
{
    // CLDR Vietnamese index includes F, J, W and Z for international terms.
    private const LETTERS = 'A Ă Â B C D Đ E Ê F G H I J K L M N O Ô Ơ P Q R S T U Ư V W X Y Z';
    private const TONES = ["\u{0300}", "\u{0309}", "\u{0303}", "\u{0301}", "\u{0323}"];
    private const VOWELS = [
        'aàảãáạ', 'ăằẳẵắặ', 'âầẩẫấậ', 'eèẻẽéẹ', 'êềểễếệ', 'iìỉĩíị',
        'oòỏõóọ', 'ôồổỗốộ', 'ơờởỡớợ', 'uùủũúụ', 'ưừửữứự', 'yỳỷỹýỵ',
    ];
    private const LETTER_SHAPES = [
        "a\u{0306}" => 'ă', "a\u{0302}" => 'â', "e\u{0302}" => 'ê',
        "o\u{0302}" => 'ô', "o\u{031B}" => 'ơ', "u\u{031B}" => 'ư',
    ];

    /** @return list<array{key:string,label:string,count:int,available:bool}> */
    public function emptyAlphabet(): array
    {
        $out = [['key' => 'ALL', 'label' => 'Tất cả', 'count' => 0, 'available' => true]];
        foreach (['0–9', ...explode(' ', self::LETTERS)] as $key) $out[] = ['key' => $key, 'label' => $key, 'count' => 0, 'available' => false];
        return $out;
    }

    public function normalize(string $value): string
    {
        $value = trim($value);
        if ($value === '') return '';
        if (class_exists('Normalizer')) $value = (string) \Normalizer::normalize($value, \Normalizer::FORM_C);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    public function searchKey(string $value): string
    {
        return (new DictionaryTermNormalizer())->normalize($this->normalize($value));
    }

    public function withoutDiacritics(string $value): string
    {
        $value = $this->searchKey($value);
        if (function_exists('remove_accents')) return str_replace('đ', 'd', remove_accents($value));
        if (class_exists('Normalizer')) $value = (string) \Normalizer::normalize($value, \Normalizer::FORM_D);
        $value = preg_replace('/\p{M}+/u', '', $value) ?? $value;
        static $map = null;
        if ($map === null) {
            $map = ['đ' => 'd'];
            foreach (self::VOWELS as $set) {
                $letters = mb_str_split($set, 1, 'UTF-8');
                $base = match ($letters[0]) {
                    'ă', 'â' => 'a', 'ê' => 'e', 'ô', 'ơ' => 'o', 'ư' => 'u',
                    default => $letters[0],
                };
                foreach ($letters as $letter) $map[$letter] = $base;
            }
        }
        return strtr($value, $map);
    }

    public function initial(string $value): string
    {
        preg_match('/^\P{M}\p{M}*/u', $this->normalize($value), $matches);
        [$letter] = $this->letterAndTone($matches[0] ?? '');
        $base = mb_strtoupper($letter, 'UTF-8');
        if (preg_match('/^[0-9]$/', $base)) return '0–9';
        return in_array($base, explode(' ', self::LETTERS), true) ? $base : '#';
    }

    public function sortKey(string $value): string
    {
        static $ranks = null;
        $ranks ??= array_flip(explode(' ', mb_strtolower(self::LETTERS, 'UTF-8')));
        $initial = $this->initial($value);
        $bucket = match ($initial) { '0–9' => '0', '#' => '2', default => '1' };
        preg_match_all('/\P{M}\p{M}*|\p{M}+/u', $this->normalize($value), $matches);
        $primary = '';
        $tones = '';
        foreach ($matches[0] ?? [] as $char) {
            [$letter, $tone] = $this->letterAndTone($char);
            $primary .= isset($ranks[$letter]) ? sprintf('b%02d', $ranks[$letter]) : 'a' . bin2hex($letter) . '.';
            $tones .= $tone;
        }
        return $bucket . $primary . '!' . $tones;
    }

    /** @return array{string,int} */
    private function letterAndTone(string $char): array
    {
        static $composed = [];
        if ($composed === []) {
            foreach (self::VOWELS as $forms) {
                $letters = mb_str_split($forms, 1, 'UTF-8');
                foreach (self::TONES as $index => $mark) {
                    $composed[$letters[$index + 1]] = $letters[0] . $mark;
                }
            }
        }

        $char = strtr($char, $composed);
        $tone = 0;
        foreach (self::TONES as $index => $mark) {
            if (!str_contains($char, $mark)) continue;
            $char = str_replace($mark, '', $char);
            $tone = $index + 1;
        }
        return [strtr($char, self::LETTER_SHAPES), $tone];
    }

    public function normalizeInitial(?string $initial): ?string
    {
        $initial = trim((string) $initial);
        if ($initial === '' || strtoupper($initial) === 'ALL' || $initial === 'Tất cả') return '';
        if ($initial === '0-9' || $initial === '0–9') return '0–9';
        if ($initial === '#') return '#';
        $base = $this->initial($initial);
        return in_array($base, explode(' ', self::LETTERS), true) ? $base : null;
    }

    /** @param array<string,mixed> $left @param array<string,mixed> $right */
    public function compare(array $left, array $right): int
    {
        $sort = strcmp((string) ($left['_browse_sort_key'] ?? ''), (string) ($right['_browse_sort_key'] ?? ''));
        if ($sort !== 0) return $sort;
        $label = strcmp($this->searchKey((string) ($left['title'] ?? '')), $this->searchKey((string) ($right['title'] ?? '')));
        if ($label !== 0) return $label;
        return strcmp((string) ($left['entry_id'] ?? $left['concept_id'] ?? ''), (string) ($right['entry_id'] ?? $right['concept_id'] ?? ''));
    }
}
