<?php
declare(strict_types=1);

namespace NHK\Tests\Support;

/** A temporary native editorial fixture for isolated WordPress integration tests. */
final class NativePublishedPostFixture
{
    /** @return array{id:int,slug:string,title:string,content:string,excerpt:string,permalink:string} */
    public static function create(): array
    {
        global $wpdb;
        TestDatabaseGuard::assertDestructiveAllowed((string) $wpdb->get_var('SELECT DATABASE()'));
        $suffix = bin2hex(random_bytes(8));
        $title = 'NHK integration editorial ' . $suffix;
        $content = 'Temporary native editorial fixture ' . $suffix . '.';
        $excerpt = 'Temporary editorial excerpt ' . $suffix . '.';
        $id = wp_insert_post([
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_title' => $title,
            'post_name' => 'nhk-integration-' . $suffix,
            'post_content' => $content,
            'post_excerpt' => $excerpt,
        ], true);
        if (is_wp_error($id) || (int) $id < 1) throw new \RuntimeException('NATIVE_TEST_POST_FIXTURE_CREATE_FAILED');
        $post = get_post((int) $id);
        if (!$post instanceof \WP_Post || $post->post_status !== 'publish' || $post->post_type !== 'post') {
            wp_delete_post((int) $id, true);
            throw new \RuntimeException('NATIVE_TEST_POST_FIXTURE_READBACK_FAILED');
        }
        return [
            'id' => (int) $id,
            'slug' => (string) $post->post_name,
            'title' => (string) $post->post_title,
            'content' => (string) $post->post_content,
            'excerpt' => (string) $post->post_excerpt,
            'permalink' => (string) get_permalink((int) $id),
        ];
    }

    public static function delete(int $postId): void
    {
        if ($postId < 1) return;
        global $wpdb;
        TestDatabaseGuard::assertDestructiveAllowed((string) $wpdb->get_var('SELECT DATABASE()'));
        wp_delete_post($postId, true);
    }
}
