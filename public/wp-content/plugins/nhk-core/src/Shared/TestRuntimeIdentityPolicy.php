<?php
declare(strict_types=1);

namespace NHK\Core\Shared;

final class TestRuntimeIdentityPolicy
{
    public const ENVIRONMENT = 'staging';
    public const DATABASE = 'nhk_v3_test';
    public const SITE_URL = 'http://nhk-v3-test.local';
    public const PROJECT = 'nhk-v3';

    /** Verify the connected WordPress instance, including the real MySQL transport. */
    public static function evaluateWordPress(?object $databaseConnection): array
    {
        $connection = $databaseConnection instanceof \wpdb ? $databaseConnection->dbh : null;
        if (!$connection instanceof \mysqli || !class_exists(\NHK\Core\Plugin::class)) {
            return ['allowed' => false, 'reason' => 'TEST_RUNTIME_CONNECTION_UNAVAILABLE'];
        }

        $decision = self::evaluate([
            'environment' => defined('WP_ENVIRONMENT_TYPE') ? constant('WP_ENVIRONMENT_TYPE') : '',
            'database' => $databaseConnection->get_var('SELECT DATABASE()'),
            'site_url' => function_exists('home_url') ? home_url('/') : '',
            'project' => defined('NHK_PROJECT_ID') ? constant('NHK_PROJECT_ID') : '',
            'runtime_identity' => defined('NHK_RUNTIME_PROJECT') ? constant('NHK_RUNTIME_PROJECT') : '',
        ]);
        if (!$decision['allowed']) return $decision;

        if (!defined('DB_NAME') || constant('DB_NAME') !== self::DATABASE) {
            return ['allowed' => false, 'reason' => 'TEST_RUNTIME_DATABASE_CONFIG_MISMATCH'];
        }
        if (!function_exists('site_url') || self::normalizeSite(site_url('/')) !== self::SITE_URL) {
            return ['allowed' => false, 'reason' => 'TEST_RUNTIME_SITE_MISMATCH'];
        }
        if (!self::isLocalDatabaseTransport($connection->host_info)) {
            return ['allowed' => false, 'reason' => 'TEST_RUNTIME_CONNECTION_NOT_LOCAL'];
        }
        return $decision;
    }

    public static function isLocalDatabaseTransport(string $hostInfo): bool
    {
        return preg_match('/^(?:localhost via UNIX socket|(?:127\.0\.0\.1|::1) via TCP\/IP)$/iD', $hostInfo) === 1;
    }

    /** @param array<string,mixed> $identity */
    public static function evaluate(array $identity): array
    {
        $environment = strtolower(trim((string) ($identity['environment'] ?? '')));
        $database = trim((string) ($identity['database'] ?? ''));
        $site = self::normalizeSite((string) ($identity['site_url'] ?? ''));
        $project = strtolower(trim((string) ($identity['project'] ?? '')));
        $runtime = strtolower(trim((string) ($identity['runtime_identity'] ?? '')));
        $actual = ['environment' => $environment, 'database' => $database, 'site_url' => $site, 'project' => $project, 'runtime_identity' => $runtime];
        foreach ($actual as $field => $value) if ($value === '') return ['allowed' => false, 'reason' => 'TEST_RUNTIME_IDENTITY_INCOMPLETE', 'identity' => $actual];
        if ($environment !== self::ENVIRONMENT) return ['allowed' => false, 'reason' => 'TEST_RUNTIME_ENVIRONMENT_MISMATCH', 'identity' => $actual];
        if ($database !== self::DATABASE) return ['allowed' => false, 'reason' => 'TEST_RUNTIME_DATABASE_MISMATCH', 'identity' => $actual];
        if ($site !== self::SITE_URL) return ['allowed' => false, 'reason' => 'TEST_RUNTIME_SITE_MISMATCH', 'identity' => $actual];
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
