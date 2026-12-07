<?php
declare(strict_types=1);

namespace NHK\Core\Domain\Dictionary;

final class DictionaryLanguageTag
{
    /**
     * Editorial language tags use the BCP 47 language, script, region and
     * variant subtags. Private-use and extension subtags are outside this profile.
     */
    public static function canonicalize(string $tag): ?string
    {
        $tag = trim($tag);
        if (strlen($tag) > 32 || preg_match(
            '/^(?<language>[a-z]{2,8})(?:-(?<script>[a-z]{4}))?(?:-(?<region>[a-z]{2}|[0-9]{3}))?(?<variants>(?:-(?:[a-z0-9]{5,8}|[0-9][a-z0-9]{3}))*)$/iD',
            $tag, $parts,
        ) !== 1) return null;

        $variants = $parts['variants'] !== '' ? explode('-', strtolower(substr($parts['variants'], 1))) : [];
        if (count(array_unique($variants)) !== count($variants)) return null;
        return implode('-', array_filter([
            strtolower($parts['language']),
            ucfirst(strtolower($parts['script'])),
            strtoupper($parts['region']),
            ...$variants,
        ], static fn (string $part): bool => $part !== ''));
    }

    public static function matches(?string $stored, string $requested): bool
    {
        $stored = self::canonicalize($stored ?? '');
        $requested = self::canonicalize($requested);
        if ($stored === null || $requested === null) return false;
        return $stored === $requested || (!str_contains($requested, '-') && str_starts_with($stored, $requested . '-'));
    }
}
