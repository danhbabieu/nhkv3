<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Shared\TestRuntimeIdentityPolicy;
use PHPUnit\Framework\TestCase;

final class TestRuntimeIdentityPolicyTest extends TestCase
{
    public function test_isolated_test_runtime_is_allowed(): void
    {
        self::assertTrue(TestRuntimeIdentityPolicy::evaluate($this->identity(
            environment: 'staging',
            database: 'nhk_v3_test',
            site_url: 'http://nhk-v3-test.local',
        ))['allowed']);
    }

    public function test_isolated_test_database_uses_staging_guards_without_demo_identity(): void
    {
        self::assertTrue(TestRuntimeIdentityPolicy::evaluate($this->identity(
            environment: 'staging',
            database: 'nhk_v3_test',
            site_url: 'http://nhk-v3-test.local',
        ))['allowed']);
    }

    public function test_demo_staging_identity_is_not_a_phpunit_test_runtime(): void
    {
        self::assertFalse(TestRuntimeIdentityPolicy::evaluate($this->identity(
            environment: 'staging', database: 'erourxcg_nhkv3', site_url: 'https://demo.1945.vn',
        ))['allowed']);
    }

    public function test_authorized_test_runtime_is_allowed(): void
    {
        self::assertTrue(TestRuntimeIdentityPolicy::evaluate($this->identity())['allowed']);
    }

    public function test_former_regression_tuple_cannot_authorize_any_test_role(): void
    {
        foreach (['acceptance', 'regression'] as $role) {
            $result = TestRuntimeIdentityPolicy::evaluate($this->identity(
                database: 'nhk_v3_regression',
                site_url: 'http://nhk-v3-regression.local',
            ) + ['role' => $role]);
            self::assertSame('TEST_RUNTIME_DATABASE_MISMATCH', $result['reason']);
        }
    }

    public function test_integration_requires_a_local_mysql_transport(): void
    {
        self::assertTrue(TestRuntimeIdentityPolicy::isLocalDatabaseTransport('Localhost via UNIX socket'));
        self::assertTrue(TestRuntimeIdentityPolicy::isLocalDatabaseTransport('127.0.0.1 via TCP/IP'));
        self::assertFalse(TestRuntimeIdentityPolicy::isLocalDatabaseTransport('demo.1945.vn via TCP/IP'));
        self::assertFalse(TestRuntimeIdentityPolicy::isLocalDatabaseTransport('localhost.example via TCP/IP'));
        self::assertSame('TEST_RUNTIME_CONNECTION_UNAVAILABLE', TestRuntimeIdentityPolicy::evaluateWordPress(null)['reason']);
    }

    public function test_same_database_on_wrong_site_is_blocked(): void
    {
        self::assertFalse(TestRuntimeIdentityPolicy::evaluate($this->identity(site_url: 'https://other.example'))['allowed']);
    }

    public function test_test_site_path_is_not_part_of_the_authorized_identity(): void
    {
        self::assertFalse(TestRuntimeIdentityPolicy::evaluate($this->identity(site_url: 'http://nhk-v3-test.local/unrelated'))['allowed']);
    }

    public function test_same_site_on_wrong_database_is_blocked(): void
    {
        self::assertFalse(TestRuntimeIdentityPolicy::evaluate($this->identity(database: 'other_db'))['allowed']);
    }

    public function test_production_environment_is_blocked(): void
    {
        self::assertFalse(TestRuntimeIdentityPolicy::evaluate($this->identity(environment: 'production'))['allowed']);
    }

    public function test_unknown_staging_runtime_is_blocked(): void
    {
        self::assertFalse(TestRuntimeIdentityPolicy::evaluate($this->identity(database: 'other_db', site_url: 'https://other.example'))['allowed']);
    }

    public function test_missing_identity_fields_are_blocked(): void
    {
        self::assertFalse(TestRuntimeIdentityPolicy::evaluate([])['allowed']);
    }

    public function test_test_database_on_non_test_site_is_blocked(): void
    {
        self::assertFalse(TestRuntimeIdentityPolicy::evaluate($this->identity(
            environment: 'local', database: 'nhk_v3_test', site_url: 'https://demo.1945.vn',
        ))['allowed']);
    }

    private function identity(string $environment = 'staging', string $database = 'nhk_v3_test', string $site_url = 'http://nhk-v3-test.local'): array
    {
        return ['environment' => $environment, 'database' => $database, 'site_url' => $site_url, 'project' => 'nhk-v3', 'runtime_identity' => 'nhk-v3'];
    }
}
