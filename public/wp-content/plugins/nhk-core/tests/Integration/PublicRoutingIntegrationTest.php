<?php
declare(strict_types=1);

namespace NHK\Tests\Integration;

use NHK\Tests\Support\TestDatabaseGuard;
use NHK\Tests\Support\NativePublishedPostFixture;
use PHPUnit\Framework\TestCase;

final class PublicRoutingIntegrationTest extends TestCase
{
    /** @var array<string,string> */
    private array $server = [];
    /** @var array{id:int,slug:string,title:string,content:string,excerpt:string,permalink:string} */
    private array $fixture = [];
    private string $originalPermalinkStructure = '';

    protected function setUp(): void
    {
        if (getenv('NHK_WP_TEST_PATH') === false) self::markTestSkipped('Set NHK_WP_TEST_PATH=public for WordPress integration tests.');
        require_once rtrim((string) getenv('NHK_WP_TEST_PATH'), '/') . '/wp-load.php';
        TestDatabaseGuard::selectTestDatabase();
        TestDatabaseGuard::requireTestDatabase();
        foreach (['REQUEST_URI', 'PHP_SELF', 'SCRIPT_NAME'] as $key) if (isset($_SERVER[$key])) $this->server[$key] = (string) $_SERVER[$key];
        $this->originalPermalinkStructure = (string) get_option('permalink_structure', '');
        update_option('permalink_structure', '/%postname%/');
        global $wp_rewrite;
        $wp_rewrite->set_permalink_structure('/%postname%/');
        flush_rewrite_rules(false);
        $this->fixture = NativePublishedPostFixture::create();
    }

    protected function tearDown(): void
    {
        foreach (['REQUEST_URI', 'PHP_SELF', 'SCRIPT_NAME'] as $key) {
            if (isset($this->server[$key])) $_SERVER[$key] = $this->server[$key];
            else unset($_SERVER[$key]);
        }
        NativePublishedPostFixture::delete((int) ($this->fixture['id'] ?? 0));
        update_option('permalink_structure', $this->originalPermalinkStructure);
        global $wp_rewrite;
        $wp_rewrite->set_permalink_structure($this->originalPermalinkStructure);
        flush_rewrite_rules(false);
    }

    public function test_published_native_post_keeps_native_root_permalink_resolution(): void
    {
        $postId = (int) $this->fixture['id'];
        $slug = (string) $this->fixture['slug'];
        $post = get_post($postId);
        self::assertInstanceOf(\WP_Post::class, $post);
        self::assertSame('publish', $post->post_status);
        self::assertSame('post', $post->post_type);

        $wp = $this->runRequest('/' . $slug . '/');

        self::assertStringContainsString('name=', $wp->matched_query, 'The root bridge must retain a native WP slug query.');
        self::assertSame($slug, $wp->query_vars['name'] ?? null);
        self::assertSame($postId, get_queried_object_id());
        self::assertTrue(is_singular('post'));
        self::assertFalse(is_404());
        self::assertArrayNotHasKey('nhk_core_entity_context', $GLOBALS);
    }

    private function runRequest(string $path): \WP
    {
        $_SERVER['REQUEST_URI'] = $path;
        $_SERVER['PHP_SELF'] = '/index.php';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $wp = new \WP();
        $wp->main();
        return $wp;
    }
}
