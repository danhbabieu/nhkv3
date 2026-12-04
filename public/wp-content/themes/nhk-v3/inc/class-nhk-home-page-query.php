<?php
declare(strict_types=1);

final class NHK_V3_Home_Page_Query
{
    /** @return array{featured:list<WP_Post>,latest:list<WP_Post>,latest_feed:list<array<string,mixed>>,sidebar:list<WP_Post>,sections:list<array<string,mixed>>,topics:list<WP_Term>,semantic:array<string,list<array<string,mixed>>>} */
    public function read(): array
    {
        $stickyIds = array_values(array_filter(array_map('intval', (array) get_option('sticky_posts'))));
        $featured = $stickyIds === [] ? [] : $this->posts([
            'posts_per_page' => 3,
            'post__in' => $stickyIds,
            'orderby' => 'post__in',
        ]);
        $featuredIds = array_column($featured, 'ID');
        $latest = $this->posts(['posts_per_page' => 4, 'post__not_in' => $featuredIds]);
        $shownIds = array_merge($featuredIds, array_column($latest, 'ID'));
        $sections = [];
        foreach (['ho-so-chuyen-sau', 'kinh-nghiem-thuc-hanh', 'goc-chia-se', 'tri-thuc-dong-ho'] as $slug) {
            $category = get_category_by_slug($slug);
            if (!$category) continue;
            $url = get_category_link($category);
            if (is_wp_error($url)) continue;
            $posts = $this->posts(['cat' => $category->term_id, 'posts_per_page' => 3, 'post__not_in' => $shownIds]);
            if ($posts === []) continue;
            $sections[] = ['label' => $category->name, 'url' => $url, 'posts' => $posts];
            $shownIds = array_merge($shownIds, array_column($posts, 'ID'));
        }
        $topics = array_values(array_filter(get_categories(['hide_empty' => true, 'number' => 6, 'orderby' => 'count', 'order' => 'DESC']), static fn (WP_Term $term): bool => $term->count > 0));
        $semantic = apply_filters('nhk_v3_home_semantic_modules', [], ['music', 'dictionary', 'hubs', 'clock_groups', 'media', 'videos']);
        $semantic = is_array($semantic) ? $semantic : ['entities' => [], 'media' => [], 'videos' => []];
        $latestFeed = [];
        foreach ($latest as $post) {
            $thumbnailId = has_post_thumbnail($post) ? (int) get_post_thumbnail_id($post) : 0;
            $image = $thumbnailId > 0 ? wp_get_attachment_image_src($thumbnailId, 'medium') : false;
            $width = is_array($image) ? (int) ($image[1] ?? 0) : 0; $height = is_array($image) ? (int) ($image[2] ?? 0) : 0;
            $articleItem = ['type' => 'article', 'label' => 'Bài viết', 'title' => get_the_title($post), 'url' => get_permalink($post), 'timestamp' => get_post_time('c', true, $post), 'created_at' => get_post_time('c', true, $post), 'summary' => wp_trim_words(wp_strip_all_tags((string) ($post->post_excerpt ?: $post->post_content)), 24), 'image_url' => is_array($image) ? (string) ($image[0] ?? '') : null, 'attachment_id' => $thumbnailId ?: null, 'image_srcset' => $thumbnailId > 0 && function_exists('wp_get_attachment_image_srcset') ? (string) wp_get_attachment_image_srcset($thumbnailId, 'medium') : '', 'image_sizes' => $thumbnailId > 0 && function_exists('wp_get_attachment_image_sizes') ? (string) wp_get_attachment_image_sizes($thumbnailId, 'medium') : '', 'orientation' => $height > $width ? 'portrait' : ($height === $width && $width > 0 ? 'square' : ($width > 0 ? 'landscape' : 'unknown')), 'width' => $width ?: null, 'height' => $height ?: null, 'tie_breaker' => 'post:' . (string) $post->ID];
            if (class_exists('NHK\\Core\\Application\\Presentation\\HomepageVisualPolicy')) $articleItem = (new \NHK\Core\Application\Presentation\HomepageVisualPolicy())->resolve($articleItem);
            $latestFeed[] = $articleItem;
        }
        if (class_exists('NHK\\Core\\Application\\Presentation\\LatestFirstOrder')) $latestFeed = \NHK\Core\Application\Presentation\LatestFirstOrder::sort($latestFeed, static fn (array $item): ?string => (string) ($item['timestamp'] ?? ''), static fn (array $item): ?string => (string) ($item['created_at'] ?? ''), static fn (array $item): string => (string) ($item['tie_breaker'] ?? ''));
        else usort($latestFeed, static function (array $a, array $b): int { $at = strtotime((string) ($a['timestamp'] ?? '')) ?: PHP_INT_MIN; $bt = strtotime((string) ($b['timestamp'] ?? '')) ?: PHP_INT_MIN; $ac = strtotime((string) ($a['created_at'] ?? '')) ?: PHP_INT_MIN; $bc = strtotime((string) ($b['created_at'] ?? '')) ?: PHP_INT_MIN; return $bt <=> $at ?: $bc <=> $ac ?: strcmp((string) ($b['tie_breaker'] ?? ''), (string) ($a['tie_breaker'] ?? '')); });
        foreach ($latestFeed as &$item) {
            unset($item['tie_breaker'], $item['created_at']);
        }
        return ['featured' => $featured, 'latest' => $latest, 'latest_feed' => array_slice($latestFeed, 0, 12), 'sidebar' => array_slice($latest, 0, 4), 'sections' => $sections, 'topics' => $topics, 'semantic' => $semantic];
    }

    /** @return list<WP_Post> */
    private function posts(array $args): array
    {
        return (new WP_Query(array_merge(['post_type' => 'post', 'post_status' => 'publish', 'ignore_sticky_posts' => true, 'no_found_rows' => true, 'has_password' => false, 'orderby' => ['date' => 'DESC', 'ID' => 'DESC']], $args))->posts ?: []);
    }
}
