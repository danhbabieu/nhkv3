<?php
declare(strict_types=1);

namespace NHK\Tests\Support;

use NHK\Core\Shared\TestRuntimeIdentityPolicy;
use PHPUnit\Framework\TestCase;

final class TestDatabaseGuard
{
    public static function isInitialized(?object $wpdb): bool
    {
        return $wpdb !== null;
    }

    public static function requireTestDatabase(): void
    {
        self::assertAuthorizedRuntime();
    }

    public static function selectTestDatabase(): void
    {
        self::assertAuthorizedRuntime();
        wp_cache_flush();
    }

    public static function assertDestructiveAllowed(string $database): void
    {
        if ($database !== TestRuntimeIdentityPolicy::DATABASE) {
            throw new \RuntimeException('Destructive test operation rejected outside the isolated NHK V3 TEST runtime.');
        }
        self::assertAuthorizedRuntime();
    }

    public static function assertAuthorizedRuntime(): void
    {
        global $wpdb;
        $decision = TestRuntimeIdentityPolicy::evaluateWordPress($wpdb ?? null);
        if (!$decision['allowed']) {
            TestCase::fail('Unauthorized NHK V3 test runtime: ' . $decision['reason']);
        }
    }
}
