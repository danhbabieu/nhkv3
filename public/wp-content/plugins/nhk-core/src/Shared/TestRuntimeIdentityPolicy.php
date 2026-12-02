<?php
declare(strict_types=1);

namespace NHK\Core\Shared;

final class TestRuntimeIdentityPolicy
{
    public const ENVIRONMENT = 'staging';
    public const DATABASE = 'nhk_v3_test';
    public const SITE_URL = 'http://nhk-v3-test.local';
    public const REGRESSION_DATABASE = 'nhk_v3_regression';
    public const REGRESSION_SITE_URL = 'http://nhk-v3-regression.local';
    public const PROJECT = 'nhk-v3';

    public static function databaseForRole(string $role = 'acceptance'): string
    {
        return strtolower(trim($role)) === 'regression' ? self::REGRESSION_DATABASE : self::DATABASE;
    }

    public static function siteForRole(string $role = 'acceptance'): string
    {
        return strtolower(trim($role)) === 'regression' ? self::REGRESSION_SITE_URL : self::SITE_URL;
    }

    /** @param array<string,mixed> $identity */
    public static function evaluate(array $identity): array
    {
        $environment = strtolower(trim((string) ($identity['environment'] ?? '')));
        $database = trim((string) ($identity['database'] ?? ''));
        $site = self::normalizeSite((string) ($identity['site_url'] ?? ''));
        $project = strtolower(trim((string) ($identity['project'] ?? '')));
        $runtime = strtolower(trim((string) ($identity['runtime_identity'] ?? '')));
        $role = strtolower(trim((string) ($identity['role'] ?? 'acceptance')));
        $actual = ['environment' => $environment, 'database' => $database, 'site_url' => $site, 'project' => $project, 'runtime_identity' => $runtime];
        foreach ($actual as $field => $value) if ($value === '') return ['allowed' => false, 'reason' => 'TEST_RUNTIME_IDENTITY_INCOMPLETE', 'identity' => $actual];
        if ($environment !== self::ENVIRONMENT) return ['allowed' => false, 'reason' => 'TEST_RUNTIME_ENVIRONMENT_MISMATCH', 'identity' => $actual];
        $accepted = $role === 'regression'
            ? [$database === self::REGRESSION_DATABASE, $site === self::REGRESSION_SITE_URL]
            : [$database === self::DATABASE, $site === self::SITE_URL];
        if (!$accepted[0]) return ['allowed' => false, 'reason' => 'TEST_RUNTIME_DATABASE_MISMATCH', 'identity' => $actual];
        if (!$accepted[1]) return ['allowed' => false, 'reason' => 'TEST_RUNTIME_SITE_MISMATCH', 'identity' => $actual];
        if ($project !== self::PROJECT || $runtime !== self::PROJECT) return ['allowed' => false, 'reason' => 'TEST_RUNTIME_PROJECT_MISMATCH', 'identity' => $actual];
        return ['allowed' => true, 'reason' => null, 'identity' => $actual];
    }

    public static function normalizeSite(string $site): string
    {
        $site = trim($site);
        if ($site === '') return '';
        $parts = parse_url($site);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || !in_array((string) ($parts['path'] ?? ''), ['', '/'], true)) return '';
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        return $scheme . '://' . $host . $port;
    }
}
