<?php
declare(strict_types=1);

namespace NHK\Core\Infrastructure\Dictionary;

use NHK\Core\Application\Dictionary\{DictionaryHtmlLinker, DictionaryObservationRegistry, DictionaryRuntime};
use NHK\Core\Domain\Authority\AuthorityEntity;
use NHK\Core\Infrastructure\Http\PublicDictionaryRoutes;

final class DictionaryWordPressBridge
{
    /** @var array<string,array<string,mixed>> */
    private array $ownerProjectionCache = [];

    public function __construct(private DictionaryRuntime $runtime) {}

    public function register(): void
    {
        if ($this->runtime->available()) {
            (new PublicDictionaryRoutes($this->runtime->publicQuery()))->register();
            add_action('wp_sitemaps_init', function (object $sitemaps): void {
                if (isset($sitemaps->registry) && is_object($sitemaps->registry) && method_exists($sitemaps->registry, 'add_provider')) $sitemaps->registry->add_provider('dictionary', new WordPressDictionarySitemapProvider($this->runtime->publicQuery()));
            });
            add_filter('nhk_v3_search_semantic_results', [$this, 'extendSearch'], 20, 3);
            add_filter('nhk_v3_home_semantic_modules', [$this, 'extendHome'], 30, 1);
            add_filter('nhk_v3_public_dictionary_terms_for_text', [$this, 'termsForText'], 10, 2);
            add_filter('nhk_v3_public_specimen_dictionary_link', [$this, 'publicSpecimenDictionaryLink'], 10, 2);
            add_filter('the_content', [$this, 'linkContent'], 20);
            add_filter('nhk_v3_entity_detail_projection', [$this, 'attachDictionaryDetail'], 30, 2);
        }
        add_action('wp_after_insert_post', [$this, 'observePost'], 40, 3);
        add_action('add_attachment', [$this, 'observeAttachment'], 40, 1);
        add_action('edit_attachment', [$this, 'observeAttachment'], 40, 1);
    }

    /** Attach exactly one approved lexical Entry to its canonical owner without changing owner truth. */
    public function attachDictionaryDetail(array $item, AuthorityEntity $entity): array
    {
        // DictionaryRuntime marks its internal owner-dossier read to prevent a
        // recursive reverse lookup while normal entity detail projections may
        // already contain the generic dossier from earlier filters.
        if (($item['_nhk_dictionary_owner_projection'] ?? false) === true) return $item;
        $key = $entity->entityType . ':' . $entity->canonicalId;
        $projection = $this->ownerProjectionCache[$key] ??= $this->runtime->publicQuery()->detailForOwner($entity->entityType, $entity->canonicalId);
        if (($projection['status'] ?? '') === 'READY' && is_array($projection['presentation'] ?? null)) $item['dictionary_detail'] = $projection['presentation'];
        return $item;
    }

    public function publicSpecimenDictionaryLink(?array $link, AuthorityEntity $specimen): ?array
    {
        if ($specimen->entityType !== 'specimen') return $link;

        $id = $specimen->canonicalId;
        $projection = $this->ownerProjectionCache['specimen:' . $id] ??=
            $this->runtime->publicQuery()->detailForOwner('specimen', $id);
        if (($projection['status'] ?? '') !== 'READY' || empty($projection['canonical_url'])) return $link;

        return ['url' => $projection['canonical_url'], 'label' => $specimen->canonicalName];
    }

    public function preview(string $text, array $context = []): array
    {
        return $this->runtime->preview($text, 'ARTICLE', '', $context);
    }

    public function observe(string $sourceKind, string $sourceId, string $text, array $context = [], array $hints = []): array
    {
        if (!$this->runtime->available() || trim($text) === '' || trim($sourceId) === '') return ['status' => 'UNAVAILABLE', 'blocking' => false];
        return DictionaryObservationRegistry::observe($sourceKind, $sourceId, $text, $context, $hints);
    }

    public function observePost(int $postId, \WP_Post $post, bool $update): void
    {
        if (!$this->runtime->available() || $post->post_type !== 'post' || wp_is_post_revision($postId) || wp_is_post_autosave($postId)) return;
        $text = implode("\n", array_filter([(string) $post->post_title, (string) $post->post_excerpt, wp_strip_all_tags((string) $post->post_content)]));
        try { $this->observe('ARTICLE', (string) $postId, $text, ['post_id' => $postId, 'post_status' => (string) $post->post_status]); }
        catch (\Throwable $error) { do_action('nhk_v3_dictionary_observation_failure', 'ARTICLE', (string) $postId, $error->getMessage()); }
    }

    public function observeAttachment(int $attachmentId): void
    {
        if (!$this->runtime->available()) return;
        $post = get_post($attachmentId);
        if (!$post instanceof \WP_Post || $post->post_type !== 'attachment') return;
        $alt = (string) get_post_meta($attachmentId, '_wp_attachment_image_alt', true);
        $filename = function_exists('get_attached_file') ? basename((string) get_attached_file($attachmentId)) : '';
        $text = implode("\n", array_filter([(string) $post->post_title, (string) $post->post_excerpt, (string) $post->post_content, $alt, $filename]));
        try { $this->observe('MEDIA', (string) $attachmentId, $text, ['attachment_id' => $attachmentId, 'weak_sources' => ['title', 'alt', 'filename']]); }
        catch (\Throwable $error) { do_action('nhk_v3_dictionary_observation_failure', 'MEDIA', (string) $attachmentId, $error->getMessage()); }
    }

    public function extendSearch(array $groups, string $term, int $page = 1): array
    {
        if (!$this->runtime->available()) { $groups['_availability']['dictionary'] = 'UNAVAILABLE'; return $groups; }
        $term = trim($term);
        $items = [];
        if ($term !== '') foreach ((array) ($this->runtime->publicQuery()->archive(['query' => $term, 'page_size' => 500])['items'] ?? []) as $item) {
            if (!is_array($item) || empty($item['url'])) continue;
            $haystack = [(string) ($item['title'] ?? ''), (string) ($item['description'] ?? '')];
            foreach ((array) ($item['search_labels'] ?? $item['labels'] ?? []) as $label) if (is_array($label)) $haystack[] = (string) ($label['label'] ?? '');
            if (!$this->matches($term, $haystack)) continue;
            $items[] = ['type' => 'dictionary', 'title' => (string) $item['title'], 'url' => (string) $item['url'], 'description' => (string) ($item['description'] ?? ''), 'term_type' => (string) ($item['term_type'] ?? '')];
        }
        $groups['dictionary'] = $items;
        $groups['_totals']['dictionary'] = count($items);
        $groups['_availability']['dictionary'] = 'AVAILABLE';
        return $groups;
    }

    public function extendHome(array $modules): array
    {
        $modules['dictionary'] = [];
        if (!$this->runtime->available()) return $modules;
        foreach ((array) ($this->runtime->publicQuery()->archive(['page_size' => 12])['items'] ?? []) as $item) {
            if (!is_array($item) || empty($item['url']) || trim((string) ($item['title'] ?? '')) === '') continue;
            $modules['dictionary'][] = [
                'title' => (string) $item['title'],
                'url' => (string) $item['url'],
                'description' => (string) ($item['description'] ?? ''),
                'term_type' => (string) ($item['term_type'] ?? ''),
            ];
            if (count($modules['dictionary']) >= 8) break;
        }
        return $modules;
    }

    /**
     * Lexical-only lookup for a rendered page. This does not assert a semantic
     * relation; it only returns already approved Dictionary concepts whose
     * public label literally occurs in the supplied visitor-facing text.
     */
    public function termsForText(array $value, string $text): array
    {
        if (!$this->runtime->available() || trim($text) === '') return $value;
        $seen = [];
        foreach ((array) ($this->runtime->publicQuery()->archive(['page_size' => 500])['items'] ?? []) as $item) {
            if (!is_array($item) || empty($item['url'])) continue;
            $labels = [(string) ($item['title'] ?? '')];
            foreach ((array) ($item['search_labels'] ?? $item['labels'] ?? []) as $label) if (is_array($label)) $labels[] = (string) ($label['label'] ?? '');
            $matched = false;
            foreach ($labels as $label) {
                $label = trim($label);
                if ($label !== '' && (function_exists('mb_stripos') ? mb_stripos($text, $label) : stripos($text, $label)) !== false) { $matched = true; break; }
            }
            if (!$matched) continue;
            $key = (string) $item['url'];
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $value[] = ['title' => (string) ($item['title'] ?? ''), 'url' => $key, 'description' => (string) ($item['description'] ?? '')];
            if (count($value) >= 8) break;
        }
        return $value;
    }

    public function linkContent(string $content): string
    {
        if (!$this->runtime->available() || !function_exists('is_singular') || !is_singular('post')) return $content;
        if (function_exists('in_the_loop') && !in_the_loop()) return $content;
        if (function_exists('is_main_query') && !is_main_query()) return $content;
        $current = function_exists('get_permalink') ? (string) get_permalink() : '';
        $terms = array_values(array_filter($this->runtime->publicTerms(), static fn (array $term): bool => $current === '' || rtrim((string) $term['url'], '/') !== rtrim($current, '/')));
        return (new DictionaryHtmlLinker())->link($content, $terms);
    }

    private function matches(string $term, array $values): bool
    {
        foreach ($values as $value) if ((function_exists('mb_stripos') ? mb_stripos((string) $value, $term) : stripos((string) $value, $term)) !== false) return true;
        return false;
    }
}
