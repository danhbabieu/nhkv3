<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class FrontendContractTest extends TestCase
{
    public function test_shared_catalogue_intro_has_one_gallery_and_uses_only_eligible_video_embeds(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $entity = (string) file_get_contents($theme . '/entity.php');
        $intro = (string) file_get_contents($theme . '/template-parts/presentation/catalogue-intro.php');
        self::assertStringContainsString("template-parts/presentation/catalogue-intro", $entity);
        self::assertStringNotContainsString("template-parts/presentation/specimen-gallery", $entity);
        self::assertSame(1, substr_count($intro, "template-parts/presentation/specimen-gallery"));
        self::assertStringContainsString("!empty(\$v['embed_url'])", $intro);
        self::assertStringNotContainsString('default-archive.svg', $intro);
    }

    public function test_homepage_uses_query_service_and_semantic_modules_are_not_fixture_lists(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $frontPage = (string) file_get_contents($theme . '/front-page.php');
        $query = (string) file_get_contents($theme . '/inc/class-nhk-home-page-query.php');
        self::assertStringContainsString('NHK_V3_Home_Page_Query', $frontPage);
        self::assertStringNotContainsString('new WP_Query', $frontPage);
        self::assertStringContainsString('nhk_v3_home_semantic_modules', $query);
        $sections = ['template-parts/specimen-collection', 'id="home-music-title"', 'dictionary-home', 'id="featured-title"', 'id="home-latest-title"', 'topics-section', 'home-hubs'];
        $previous = -1;
        foreach ($sections as $section) {
            $position = strpos($frontPage, $section);
            self::assertNotFalse($position, $section);
            self::assertGreaterThan($previous, $position, $section);
            $previous = $position;
        }
    }

    public function test_public_discovery_links_use_vietnamese_hubs_and_not_technical_archives(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $functions = (string) file_get_contents($theme . '/functions.php');
        $header = (string) file_get_contents($theme . '/header.php');
        $home = (string) file_get_contents($theme . '/front-page.php');
        $sidebar = (string) file_get_contents($theme . '/sidebar.php');
        $definition = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application/Presentation/PublicNavigationDefinition.php');
        self::assertStringContainsString("'label' => 'Thương hiệu'", $definition);
        self::assertStringContainsString("'label' => 'Mẫu'", $definition);
        foreach (['/thuong-hieu/', '/mau/', '/bo-may/', '/ban-nhac/', '/so-sanh/', '/linh-kien/', '/hien-vat/', '/video/'] as $path) {
            self::assertStringContainsString($path, $definition);
        }
        self::assertStringNotContainsString("home_url('/brand/')", $home);
        self::assertStringNotContainsString("home_url('/model/')", $sidebar);
    }

    public function test_music_dossier_asset_is_registered_and_mapped_to_the_entity_surface(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $functions = (string) file_get_contents($theme . '/functions.php');

        self::assertStringContainsString("'nhk-v3-music-dossier' => 'music-dossier.js'", $functions);
        self::assertStringContainsString("'entity_type' => $entityType", $functions);
    }

    public function test_search_and_dictionary_are_first_class_public_discovery_surfaces(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $index = (string) file_get_contents($theme . '/index.php');
        $search = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application/Search/SearchSemanticQuery.php');
        $dictionary = (string) file_get_contents($theme . '/dictionary.php');

        self::assertStringContainsString('$hasAnyResults', $index);
        self::assertStringContainsString('Kết quả tìm kiếm', $index);
        self::assertStringContainsString('template-parts/presentation/entity-card', $index);
        self::assertStringContainsString('representative', $search);
        self::assertStringContainsString('id="main-content"', $dictionary);
        self::assertStringContainsString("\$result['alphabet']", $dictionary);
        self::assertStringNotContainsString("range('A', 'Z')", $dictionary);
        self::assertStringContainsString('Từ điển đang được biên tập', $dictionary);
    }

    public function test_dictionary_groups_use_archive_initials_and_distinct_anchors(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $dictionary = (string) file_get_contents($theme . '/dictionary.php');

        self::assertStringContainsString("\$item['initial']", $dictionary);
        self::assertStringNotContainsString('uksort($groups', $dictionary);
        self::assertStringContainsString("'0–9' => '0-9'", $dictionary);
        self::assertStringContainsString("mb_strtolower(\$initial, 'UTF-8')", $dictionary);
    }

    public function test_dictionary_hub_consumes_archive_totals_alphabet_metadata_and_numbered_pagination(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $dictionary = (string) file_get_contents($theme . '/dictionary.php');
        $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/PublicDictionaryRoutes.php');

        self::assertStringContainsString("\$pagination['total_count']", $dictionary);
        self::assertStringContainsString("\$result['alphabet']", $dictionary);
        self::assertStringContainsString("\$pagination['page_count']", $dictionary);
        self::assertStringContainsString("'initial' =>", $dictionary);
        self::assertStringContainsString("'trang' =>", $dictionary);
        self::assertStringContainsString('rel="prev"', $dictionary);
        self::assertStringContainsString('rel="next"', $dictionary);
        self::assertStringContainsString('aria-current="page"', $dictionary);
        self::assertStringContainsString("'cursor' =>", $routes);
        self::assertStringContainsString("'page_size' => 24", $routes);
        self::assertStringContainsString('method="get"', $dictionary);
        self::assertStringContainsString('<summary>Chọn chữ cái', $dictionary);
        self::assertStringContainsString('aria-label="Duyệt theo chữ cái"', $dictionary);
        self::assertStringNotContainsString('<select id="dictionary-initial"', $dictionary);
        self::assertStringContainsString('for="dictionary-topic"', $dictionary);
        self::assertStringContainsString('Bỏ bộ lọc', $dictionary);
        self::assertStringContainsString('Hãy bỏ bớt bộ lọc', $dictionary);
        self::assertStringContainsString('nhk_v3_dictionary_destination_label', $dictionary);
    }

    public function test_dictionary_detail_renders_contract_breadcrumb_and_reader_safe_sense_links(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $dictionary = (string) file_get_contents($theme . '/dictionary.php');
        $detail = (string) file_get_contents($theme . '/template-parts/dictionary/dictionary-detail.php');

        self::assertStringContainsString('home_url(\'/tu-dien/\')); ?>">Từ điển</a>', $dictionary);
        self::assertStringContainsString("get_template_part('template-parts/dictionary/dictionary-detail'", $dictionary);
        self::assertStringContainsString('esc_html($title)', $detail);
        self::assertStringContainsString('Liên quan', $detail);
        self::assertStringContainsString('Nội dung có nhắc đến', $detail);
        self::assertStringContainsString('Về trang tra cứu từ điển', $detail);
        self::assertStringContainsString("\$renderIllustrations(\$sense['media']", $detail);
    }

    public function test_dictionary_presentation_does_not_expose_internal_label_or_scope_keys(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $dictionary = (string) file_get_contents($theme . '/template-parts/dictionary/dictionary-detail.php');

        self::assertStringContainsString('nhk_v3_dictionary_label_kind', $dictionary);
        self::assertStringNotContainsString('echo esc_html((string) $label[\'kind\'])', $dictionary);
    }

    public function test_dictionary_detail_has_reader_safe_rich_lexical_sections_and_reusable_cards(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $dictionary = (string) file_get_contents($theme . '/template-parts/dictionary/dictionary-detail.php');
        $style = (string) file_get_contents($theme . '/dictionary.css');

        foreach ([
            'Hồ sơ chính', 'Các nghĩa', 'Tri thức liên quan', 'Thương hiệu', 'Loại đồng hồ',
            'Bộ máy', 'Âm nhạc', 'Quốc gia', 'Mẫu đồng hồ', 'Biến thể', 'Hiện vật', 'Linh kiện',
            'Liên quan trực tiếp', 'Liên quan mở rộng', 'Bài viết liên quan', 'Nội dung có nhắc đến',
            'Nhóm rộng hơn', 'Dạng cụ thể', 'Gần nghĩa', 'Cùng nhóm thuật ngữ', 'Thuật ngữ liên quan',
            'template-parts/presentation/video-card', 'media-mosaic', 'figcaption',
        ] as $term) self::assertStringContainsString($term, $dictionary, $term . ' missing from Dictionary detail');

        foreach (['capture_id', 'provenance_class', 'publication_review', 'relation_backlog', 'research_sources', 'semantic_owner_status'] as $internal) {
            self::assertStringNotContainsString("['{$internal}']", $dictionary);
        }
        self::assertStringContainsString('.dictionary-filter select', $style);
        self::assertStringContainsString('.dictionary-related-grid{', $style);
        self::assertStringContainsString('@media(max-width:48rem)', $style);
    }

    public function test_clock_type_frontend_is_profile_driven_and_uses_safe_archive_metadata(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $entity = (string) file_get_contents($theme . '/entity.php');
        $index = (string) file_get_contents($theme . '/index.php');
        $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/PublicEntityRoutes.php');
        $plugin = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Plugin.php');
        self::assertStringContainsString("profile_key", $entity);
        self::assertStringContainsString("profile_badge", $index);
        self::assertStringContainsString("archiveProfile", $routes);
        self::assertStringContainsString("nhk_entity_profile", $routes);
        self::assertStringContainsString("private const REWRITE_VERSION = '13';", $plugin);
        self::assertStringNotContainsString('Đồng hồ công cộng', $entity);
        self::assertStringNotContainsString('01a09872-6af8-7890-90b7-f913fab7bee4', $entity);
    }

    public function test_public_entity_hubs_have_distinct_presentation_and_clock_type_has_no_generic_filter(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $functions = (string) file_get_contents($theme . '/functions.php');
        $entity = (string) file_get_contents($theme . '/entity.php');
        self::assertStringContainsString('nhk_v3_entity_archive_presentation', $functions);
        self::assertStringContainsString("'Sản phẩm'", $functions);
        self::assertStringContainsString('sản phẩm hoặc listing', $functions);
        self::assertStringContainsString('if ($archivePresentation[\'allow_filter\'])', $entity);
        self::assertStringContainsString('Kết quả cho', $entity);
        self::assertStringContainsString('entity-filter-reset', $entity);
        self::assertStringContainsString('Không tìm thấy', $entity);
        self::assertStringNotContainsString('Nhóm đồng hồ\' : \'Khám phá', $entity);
    }

    public function test_collector_branch_reader_uses_the_post_id_capture_from_wordpress_stable_keys(): void
    {
        $bootstrap = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Frontend/FrontendSemanticBootstrap.php');
        $match = [];

        self::assertSame(1, preg_match('/^[1-9][0-9]*:([1-9][0-9]*)$/', '1:487', $match));
        self::assertSame(487, (int) $match[1]);
        self::assertStringContainsString('$postId = (int) $match[1];', $bootstrap);
        self::assertStringNotContainsString('$postId = (int) $match[2];', $bootstrap);
    }

    public function test_discovery_consumers_are_wired_to_one_public_collection_query(): void
    {
        $plugin = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Plugin.php');
        $search = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application/Search/SearchSemanticQuery.php');
        $home = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application/Home/HomeSemanticQuery.php');
        $entityApi = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/EntityApi.php');
        self::assertStringContainsString('PublicEntityCollectionQuery', $plugin);
        self::assertStringContainsString('PublicEntityCollectionQuery', $search);
        self::assertStringContainsString('PublicEntityCollectionQuery', $home);
        self::assertStringContainsString('PublicEntityCollectionQuery', $entityApi);
    }

    public function test_technical_archives_are_redirect_inputs_and_comparison_is_so_sanh(): void
    {
        $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/PublicEntityRoutes.php');
        $comparison = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/PublicComparisonRoutes.php');
        self::assertStringContainsString("'brand' => 'thuong-hieu'", $routes);
        self::assertStringContainsString("'thuong-hieu'", $routes);
        self::assertStringContainsString('nhk_legacy_archive', $routes);
        self::assertStringContainsString("'^so-sanh/?$'", $comparison);
        self::assertStringContainsString('legacyRedirect', $comparison);
    }

    public function test_theme_seo_contract_covers_editorial_entity_media_and_video_surfaces(): void
    {
        $functions = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/functions.php');
        foreach (['pre_get_document_title', 'wp_get_canonical_url', 'og:title', 'BreadcrumbList', 'VideoObject', 'nhk_core_media_context', 'nhk_core_video_context', 'nhk_v3_normalize_seo_packet', 'nhk_v3_seo_packet'] as $contract) {
            self::assertStringContainsString($contract, $functions);
        }
        self::assertStringContainsString('PublicMediaAssetRoutes', (string) file_get_contents(dirname(__DIR__, 2) . '/src/Plugin.php'));
        $delivery = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application/Media/PublicMediaAssetDelivery.php');
        self::assertStringContainsString('findByCanonicalId($asset->mediaId)', $delivery);
        self::assertStringContainsString('$media->readiness !== \'ready\'', $delivery);
        self::assertStringContainsString('!$media->active', $delivery);
        self::assertStringContainsString("'mode' => 'archive', 'type' => \$type", (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/PublicEntityRoutes.php'));
        self::assertStringContainsString('function nhk_v3_native_seo_packet', $functions);
        self::assertStringContainsString("\$description = 'Khám phá bài viết, thương hiệu, mẫu đồng hồ và hiện vật trong kho tri thức NHK.';", $functions);
        self::assertStringContainsString('function nhk_v3_seo_head', $functions);
        $readApi = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/ReadApi.php');
        self::assertStringContainsString('!$media->active', $readApi);
        self::assertStringContainsString('!$video->active', $readApi);
    }

    public function test_public_url_consumers_use_the_shared_seo_projection_and_native_wordpress_stays_independent(): void
    {
        $root = dirname(__DIR__, 2);
        $files = [
            $root . '/src/Application/Video/VideoSeoProjection.php',
            $root . '/src/Application/Video/VideoSitemapProjection.php',
            $root . '/src/Application/Video/VideoSearchDocument.php',
            $root . '/src/Application/Search/SearchSemanticQuery.php',
            $root . '/src/Application/Entity/EntityPageQuery.php',
            $root . '/src/Application/Entity/PublicEntityCollectionQuery.php',
            $root . '/src/Application/Article/ArticleResearchPreflight.php',
            $root . '/src/Infrastructure/Http/SearchApi.php',
            $root . '/src/Infrastructure/Http/ReadApi.php',
            $root . '/src/Infrastructure/Http/PublicVideoSitemapRoutes.php',
        ];
        foreach ($files as $file) {
            $contents = (string) file_get_contents($file);
            self::assertStringContainsString('PublicSeoProjection', $contents, $file);
            self::assertStringNotContainsString('PublicRouteResolver::slug(', $contents, $file);
            self::assertStringNotContainsString('PublicRouteResolver::videoPath(', $contents, $file);
        }
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        foreach (['functions.php', 'index.php', 'entity.php', 'video.php', 'media.php', 'template-parts/article-card.php'] as $file) {
            $contents = (string) file_get_contents($theme . '/' . $file);
            self::assertStringContainsString('seo_projection', $contents, $file);
            self::assertStringNotContainsString('canonical_uuid', $contents, $file);
            self::assertStringNotContainsString('stable_key', $contents, $file);
        }
        $functions = (string) file_get_contents($theme . '/functions.php');
        self::assertStringContainsString('get_permalink()', $functions);
        self::assertStringContainsString('wp_get_canonical_url()', $functions);
        $sitemap = (string) file_get_contents($root . '/src/Infrastructure/Http/PublicVideoSitemapRoutes.php');
        self::assertStringContainsString('wp-sitemap', $sitemap);
    }

    public function test_public_consumers_do_not_rebuild_semantic_urls_or_indexability(): void
    {
        $root = dirname(__DIR__, 2);
        $files = [
            $root . '/src/Application/Entity/RelatedContentQuery.php',
            $root . '/src/Application/Home/HomeSemanticQuery.php',
            $root . '/src/Application/Search/SearchSemanticQuery.php',
            $root . '/src/Infrastructure/Http/SearchApi.php',
        ];
        foreach ($files as $file) {
            $contents = (string) file_get_contents($file);
            self::assertStringContainsString('PublicSeoProjection', $contents, $file);
            self::assertStringNotContainsString('PublicRouteResolver::videoPath(', $contents, $file);
            self::assertStringNotContainsString('home_url($path)', $contents, $file);
        }

        $theme = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/functions.php');
        self::assertStringContainsString('SeoIndexabilityPolicy', $theme);
        self::assertStringNotContainsString("\$robots['index'] = true", $theme);
        self::assertStringNotContainsString("\$robots['noindex'] = true", $theme);
        self::assertStringNotContainsString('has_post_thumbnail() ? (string) get_the_post_thumbnail_url', $theme);
    }

    public function test_semantic_route_contexts_carry_the_shared_page_seo_projection(): void
    {
        $root = dirname(__DIR__, 2);
        foreach ([
            $root . '/src/Infrastructure/Http/PublicEntityRoutes.php',
            $root . '/src/Infrastructure/Http/PublicMediaVideoRoutes.php',
        ] as $file) {
            self::assertStringContainsString('PublicSeoProjection', (string) file_get_contents($file), $file);
            self::assertStringContainsString("'seo_projection'", (string) file_get_contents($file), $file);
        }
        $videoRoutes = (string) file_get_contents($root . '/src/Infrastructure/Http/PublicMediaVideoRoutes.php');
        self::assertStringContainsString("is_array(\$video['seo_projection'] ?? null) ? \$video['seo_projection']", $videoRoutes);
    }

    public function test_theme_design_tokens_have_one_nhk_source(): void
    {
        $style = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/style.css');
        self::assertSame(1, substr_count($style, ':root{'));
        foreach (['--nhk-bg:', '--nhk-surface:', '--nhk-text:', '--nhk-muted:', '--nhk-border:', '--nhk-accent:', '--nhk-accent-secondary:', '--nhk-radius:', '--nhk-shadow:', '--nhk-content-width:', '--nhk-wide-width:'] as $token) {
            self::assertSame(1, substr_count($style, $token));
        }
        foreach (['--ink:', '--line:', '--paper:', '--max:'] as $legacyToken) {
            self::assertStringNotContainsString($legacyToken, $style);
        }
        self::assertStringContainsString('Version: 1.3.5', $style);
    }

    public function test_theme_accessibility_contract_has_skip_link_keyboard_menu_and_main_targets(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $header = (string) file_get_contents($theme . '/header.php');
        $style = (string) file_get_contents($theme . '/style.css');
        $functions = (string) file_get_contents($theme . '/functions.php');

        self::assertStringContainsString('class="skip-link"', $header);
        self::assertStringContainsString('href="#main-content"', $header);
        self::assertStringContainsString('aria-controls="primary-navigation"', $header);
        self::assertStringContainsString('aria-expanded="false"', $header);
        self::assertStringContainsString('id="primary-navigation"', $header);
        self::assertStringContainsString('.nav-toggle-label', $style);
        self::assertStringContainsString('display:none', $style);
        self::assertStringContainsString('.skip-link:focus', $style);
        self::assertStringContainsString('overflow-wrap:anywhere', $style);
        self::assertStringContainsString("'nhk-v3-navigation' => 'navigation.js'", $functions);

        foreach (['front-page.php', 'index.php', 'single.php', 'entity.php', 'knowledge.php', 'media.php', 'video.php', 'comparison.php', '404.php'] as $template) {
            self::assertStringContainsString('id="main-content"', (string) file_get_contents($theme . '/' . $template), $template . ' must expose the skip-link target');
        }
    }

    public function test_shared_presentation_layer_is_wired_across_home_and_dossiers(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $frontPage = (string) file_get_contents($theme . '/front-page.php');
        $entity = (string) file_get_contents($theme . '/entity.php');
        $functions = (string) file_get_contents($theme . '/functions.php');
        $header = (string) file_get_contents($theme . '/header.php');
        $dossier = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application/Entity/SemanticDossierQuery.php');

        self::assertStringContainsString('template-parts/presentation/entity-card', $frontPage);
        self::assertStringContainsString('template-parts/presentation/media-card', $frontPage);
        self::assertStringContainsString('template-parts/presentation/video-card', $frontPage);
        foreach (['breadcrumbs', 'entity-hero', 'local-section-nav', 'hierarchy-nav', 'visual-rail'] as $partial) {
            self::assertStringContainsString('template-parts/presentation/' . $partial, $entity);
            self::assertFileExists($theme . '/template-parts/presentation/' . $partial . '.php');
        }
        self::assertStringContainsString('EntityPresentationViewModel', $dossier);
        self::assertStringContainsString('function nhk_v3_navigation_items', $functions);
        self::assertStringContainsString("'label' => 'Loại đồng hồ'", (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application/Presentation/PublicNavigationDefinition.php'));
        self::assertStringContainsString('nhk_v3_nav_fallback()', $header);
    }

    public function test_public_navigation_exposes_canonical_groups_for_theme_consumers(): void
    {
        $definition = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application/Presentation/PublicNavigationDefinition.php');
        $functions = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/functions.php');
        $footer = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/footer.php');
        $home = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/front-page.php');

        self::assertStringContainsString('public static function groups(): array', $definition);
        self::assertStringContainsString("'primary'", $definition);
        self::assertStringContainsString("'discovery'", $definition);
        self::assertStringContainsString("'footer'", $definition);
        self::assertStringContainsString('PublicNavigationDefinition::groups()', $functions);
        self::assertStringContainsString('nhk_v3_navigation_groups()', $footer);
        self::assertStringNotContainsString('hero-index', $home);
        self::assertStringNotContainsString('array_slice(nhk_v3_navigation_items()', $footer);
    }

    public function test_mobile_navigation_has_an_explicit_keyboard_close_contract(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $header = (string) file_get_contents($theme . '/header.php');
        $navigation = (string) file_get_contents($theme . '/navigation.js');
        $style = (string) file_get_contents($theme . '/style.css');

        self::assertStringNotContainsString('aria-haspopup="dialog"', $header);
        self::assertStringContainsString("event.key === 'Escape'", $navigation);
        self::assertStringContainsString('document.body.classList.toggle', $navigation);
        self::assertStringContainsString('focusable = panel.querySelectorAll', $navigation);
        self::assertStringContainsString('nav-toggle-label{min-width:44px;min-height:44px', $style);
    }

    public function test_related_media_visuals_have_a_canonical_destination_or_are_not_actionable_cards(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $single = (string) file_get_contents($theme . '/single.php');
        $video = (string) file_get_contents($theme . '/video.php');

        self::assertStringContainsString('$mediaDestination = nhk_v3_media_content_url', $single);
        self::assertStringContainsString('$mediaDestination = nhk_v3_media_content_url', $video);
        self::assertStringContainsString("if (\$mediaDestination === '') continue", $single);
        self::assertStringContainsString("if (\$mediaDestination === '') continue", $video);
    }

    public function test_video_detail_defers_external_player_until_user_intent(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $video = (string) file_get_contents($theme . '/video.php');
        $navigation = (string) file_get_contents($theme . '/navigation.js');

        self::assertStringContainsString('data-video-embed', $video);
        self::assertStringContainsString('data-video-load', $video);
        self::assertStringNotContainsString('data-video-embed', $navigation);
        self::assertStringContainsString('data-video-embed', (string) file_get_contents($theme . '/video-player.js'));
    }

    public function test_theme_assets_are_conditionally_enqueued_by_public_surface(): void
    {
        $functions = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/functions.php');

        self::assertStringContainsString('PublicTemplateFamilyAssetManifest::forContext', $functions);
        self::assertStringContainsString("wp_register_style('nhk-v3-presentation'", $functions);
        self::assertStringContainsString("wp_register_style('nhk-v3-comparison'", $functions);
        self::assertStringContainsString("'nhk-v3-video-player' => 'video-player.js'", $functions);
        self::assertStringContainsString("nhk-v3-video-player", $functions);
    }

    public function test_music_entity_asset_family_precedes_dictionary_detail_projection(): void
    {
        $functions = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/functions.php');
        $musicFamilyGuard = "elseif (is_array(\$entityContext) && \$entityType === 'music') \$family = 'entity';";
        $dictionaryFamilyGuard = "elseif (is_array(\$dictionaryContext) || (is_array(\$entityContext) && is_array(\$entityContext['entity']['dictionary_detail'] ?? null))) \$family = 'dictionary';";

        self::assertStringContainsString($musicFamilyGuard, $functions);
        self::assertLessThan(strpos($functions, $dictionaryFamilyGuard), strpos($functions, $musicFamilyGuard));
    }

    public function test_visual_preview_ctas_are_data_driven_and_do_not_render_dead_links(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $home = (string) file_get_contents($theme . '/front-page.php');
        $query = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application/Home/HomeSemanticQuery.php');

        foreach (['clock_groups_total', 'media_total', 'videos_total'] as $total) {
            self::assertStringContainsString($total, $query);
            self::assertStringContainsString($total, $home);
        }
        self::assertStringContainsString('template-parts/presentation/media-card', $home);
        self::assertStringContainsString('template-parts/presentation/video-card', $home);
        self::assertStringContainsString('>Xem kỹ từng chi tiết qua ảnh<', $home);
        self::assertStringNotContainsString('Hình ảnh<br> <em>Xem tất cả', $home);
    }

    public function test_profile_driven_dossiers_have_central_preview_limits_for_supported_families(): void
    {
        $composer = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application/Entity/SemanticProfileComposer.php');
        foreach (['brand', 'model', 'variant', 'movement', 'music', 'component', 'classification', 'specimen', 'product'] as $family) {
            self::assertStringContainsString("'{$family}' =>", $composer);
        }
        foreach (['articles', 'media', 'videos', 'knowledge', 'specimens', 'models', 'variants'] as $limit) {
            self::assertStringContainsString("'{$limit}' =>", $composer);
        }
    }

    public function test_theme_card_and_footer_links_use_nhk_color_tokens(): void
    {
        $style = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/style.css');
        self::assertStringContainsString('a{color:var(--nhk-accent)}', $style);
        self::assertStringContainsString('.card h3 a,.semantic-card strong,.entity-card h2 a,.media-card h2 a,.knowledge-card h2 a{color:var(--nhk-text)}', $style);
        self::assertStringContainsString('.site-footer a{color:#e9e0d5}', $style);
        self::assertStringContainsString('.site-footer a:hover,.site-footer a:focus{color:var(--nhk-accent-secondary)}', $style);
    }

    public function test_editorial_featured_images_have_meaningful_alt_fallbacks(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        self::assertStringContainsString('nhk_v3_home_article_thumbnail((int) get_the_ID(), true, get_the_title())', (string) file_get_contents($theme . '/front-page.php'));
        self::assertStringContainsString("'alt' => \$featuredAlt !== '' ? \$featuredAlt : get_the_title()", (string) file_get_contents($theme . '/single.php'));
        self::assertStringContainsString("'alt' => ''", (string) file_get_contents($theme . '/template-parts/article-card.php'));
    }

    public function test_native_wordpress_writes_are_reconciled_through_the_media_bridge(): void
    {
        $plugin = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Plugin.php');
        self::assertStringContainsString('wp_after_insert_post', $plugin);
        self::assertStringContainsString('rest_after_insert_post', $plugin);
        self::assertStringContainsString("add_action('add_attachment'", $plugin);
        self::assertStringContainsString("add_action('edit_attachment'", $plugin);
        self::assertStringContainsString("add_action('rest_after_insert_attachment'", $plugin);
        self::assertStringContainsString('WordPressMediaAttachmentBridge', $plugin);
        self::assertStringContainsString('WordPressImageSitemapProvider', $plugin);
        self::assertStringContainsString('MediaWordPressBridgeMigration012::VERSION', $plugin);
    }

    public function test_theme_seo_contract_declares_archive_index_policy(): void
    {
        $functions = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/functions.php');
        self::assertStringContainsString('function nhk_v3_robots(array $robots): array', $functions);
        self::assertStringContainsString("'nhk_entity_page', 'nhk_media_page', 'nhk_video_page', 'nhk_knowledge_page'", $functions);
        self::assertStringContainsString('SeoIndexabilityPolicy', $functions);
        self::assertStringContainsString("\$robots[\$decision->indexable() && !\$mustNoindex ? 'index' : 'noindex'] = true", $functions);
        self::assertStringContainsString("add_filter('wp_robots', 'nhk_v3_robots', 20)", $functions);
        self::assertStringContainsString('nhk_v3_allow_semantic_search_pages', $functions);
        self::assertStringContainsString("add_filter('pre_handle_404', 'nhk_v3_allow_semantic_search_pages', 10, 2)", $functions);
        self::assertStringContainsString("\$canonical = home_url('/');", $functions);
        self::assertStringContainsString("\$title = \$term === '' ? 'Tìm kiếm — Đồng Hồ Nhà Kho'", $functions);
        self::assertStringContainsString("Kết quả tìm kiếm cho ' . \$term . ' trong kho tri thức NHK.", $functions);
    }

    public function test_admin_contract_associates_labels_with_operational_controls(): void
    {
        $admin = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Admin/AdminPage.php');
        self::assertStringContainsString('renderMigrationLedgerSummary', $admin);
        self::assertStringContainsString('nhk_migration_ledger', $admin);
        self::assertStringContainsString('reason_code', $admin);
        self::assertStringContainsString('details_json', $admin);
        self::assertStringContainsString('$reason === \'DOMAIN_TARGETED\'', $admin);
        self::assertStringContainsString('$reason === \'UNSUPPORTED_MEDIA_REFERENCE\'', $admin);
        self::assertStringContainsString('$reason === \'RETIRED_LEGACY_GARBAGE\'', $admin);
        self::assertStringContainsString('Explicit mapping required', $admin);
        self::assertStringContainsString('Review action', $admin);
        foreach (['aria-labelledby="nhk-entity-lookup-heading"', 'for="nhk-entity-type"', 'for="nhk-entity-key"', 'for="nhk-proposal-id"', 'aria-describedby="nhk-proposal-composer-help"', 'id="nhk-source-key"', 'id="nhk-target-key"', 'for="nhk-semantic-id"', 'id="nhk-graph-endpoint-key"', 'id="nhk-video-url"', 'value="video"', 'value="knowledge"', 'value="source"', 'value="evidence"', 'value="knowledge/evidence"', 'aria-live="polite"'] as $contract) {
            self::assertStringContainsString($contract, $admin);
        }
        self::assertStringContainsString("echo '<option value=\"video\">video</option>';", $admin);
        self::assertStringContainsString("echo '<option value=\"knowledge\">knowledge</option>';", $admin);
        self::assertStringContainsString("echo '<option value=\"source\">source</option>';", $admin);
        self::assertStringContainsString("echo '<option value=\"evidence\">evidence</option>';", $admin);
        self::assertStringContainsString('payload.operation==="ingest"&&payload.entity_type==="video"', $admin);
        self::assertStringContainsString('private static function canonicalUuid(string $value): ?string', $admin);
        self::assertStringContainsString('catch (\\Throwable)', $admin);
        self::assertStringContainsString('$canonicalUuid = self::canonicalUuid($key)', $admin);
        self::assertStringContainsString('target_uuid:(String(form.get("target_uuid")||"").trim()||null)', $admin);
        self::assertStringContainsString('Apply status', $admin);
        self::assertStringContainsString('Eligibility / block reason', $admin);
        self::assertStringContainsString('nhk-eligibility-summary', $admin);
        self::assertStringContainsString("'APPROVAL_MISSING'", $admin);
        self::assertStringContainsString("'ALREADY_APPLIED'", $admin);
        self::assertStringContainsString('typeof result.data.ready==="boolean"', $admin);
        self::assertStringContainsString('"BLOCKED: "+(result.data.reasons||[]).join(", ")', $admin);
        self::assertStringContainsString('WpdbDependencyRepository', $admin);
        self::assertStringContainsString('dependencyDisplay', $admin);
        self::assertStringContainsString('<strong>IDs:</strong>', $admin);
        self::assertStringContainsString('<strong>Binding:</strong>', $admin);
    }

    public function test_mcp_wire_smoke_is_read_only_and_covers_protocol_negotiation(): void
    {
        $tool = (string) file_get_contents(dirname(__DIR__, 4) . '/../../tools/mcp-wire-smoke.php');
        self::assertStringContainsString('CORS preflight', $tool);
        self::assertStringContainsString("'initialize'", $tool);
        self::assertStringContainsString("'tools/list'", $tool);
        self::assertStringContainsString("'notifications/initialized'", $tool);
        self::assertStringContainsString('invalid Origin rejection', $tool);
        self::assertStringContainsString("'Origin: https://invalid.example'", $tool);
        self::assertStringContainsString("'tools/call'", $tool);
        self::assertStringContainsString("nhk.semantic.resolve", $tool);
        self::assertStringContainsString("'nhk.proposal.apply'", $tool);
        self::assertStringNotContainsString('--apply', $tool);
    }

    public function test_search_template_uses_unified_search_query_boundary(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $index = (string) file_get_contents($theme . '/index.php');
        $query = (string) file_get_contents($theme . '/inc/class-nhk-search-page-query.php');
        self::assertStringContainsString('NHK_V3_Search_Page_Query', $index);
        self::assertStringContainsString('nhk_v3_search_semantic_results', $query);
        self::assertStringNotContainsString("home_url('/knowledge/claim/'", $index);
        $searchApi = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/SearchApi.php');
        self::assertStringContainsString('PublicEntityCollectionQuery', $searchApi);
        self::assertStringContainsString("'semantic_totals' => \$semanticTotals", $searchApi);
    }

    public function test_public_knowledge_read_api_exposes_reader_safe_evidence_detail(): void
    {
        $readApi = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/ReadApi.php');
        self::assertStringNotContainsString("'/knowledge/evidence/", $readApi);
        self::assertStringNotContainsString('function evidenceRead(\\WP_REST_Request $request)', $readApi);
        self::assertStringNotContainsString("'metadata' =>", $readApi);
    }

    public function test_knowledge_template_accepts_evidence_locator_fallback_without_notices(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/knowledge.php');
        self::assertStringContainsString("\$item['locator'] ?? (\$item['source_locator'] ?? null)", $template);
        self::assertStringNotContainsString("\$item['locator'] ?:", $template);
    }

    public function test_semantic_archives_render_pagination_from_query_totals(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        foreach (['media.php', 'video.php', 'knowledge.php'] as $template) {
            $contents = (string) file_get_contents($theme . '/' . $template);
            self::assertStringContainsString('entity-pagination', $contents, $template . ' must render archive pagination');
            self::assertStringContainsString('$pages', $contents, $template . ' must derive page count');
        }
    }

    public function test_pagination_marks_the_current_page_for_assistive_technology(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        foreach (['index.php', 'entity.php', 'media.php', 'video.php', 'knowledge.php'] as $template) {
            self::assertStringContainsString("aria-current=\"page\"", (string) file_get_contents($theme . '/' . $template), $template . ' must expose the current page');
        }
    }

    public function test_pagination_wraps_without_horizontal_overflow(): void
    {
        $style = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/entity.css');
        self::assertStringContainsString('.entity-pagination{', $style);
        self::assertStringContainsString('flex-wrap:wrap', $style);
        self::assertStringContainsString('max-width:100%', $style);
    }

    public function test_public_templates_do_not_expose_internal_domain_terms(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        foreach (['front-page.php', 'comparison.php', 'knowledge.php', 'media.php', 'video.php', 'entity.php', 'single.php', 'index.php'] as $template) {
            $contents = (string) file_get_contents($theme . '/' . $template);
            foreach (['Authority reference', 'Knowledge claim', 'Canonical ID', 'entity Video', 'Semantic search', 'Hồ sơ canonical', 'External references', 'media canonical', 'Kho claim canonical', 'atomic claim', 'Revision', 'dữ liệu canonical', 'Trang semantic', 'external reference', 'storage_key', 'Stable key', 'Readiness', 'Usage'] as $internalTerm) {
                self::assertStringNotContainsString($internalTerm, $contents, $template . ' exposes internal term: ' . $internalTerm);
            }
        }
        self::assertStringNotContainsString('NHK editorial archive', (string) file_get_contents($theme . '/index.php'));
        self::assertStringNotContainsString('NHK discovery', (string) file_get_contents($theme . '/comparison.php'));
    }

    public function test_public_entity_payload_values_are_reader_facing(): void
    {
        $functions = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/functions.php');
        self::assertStringContainsString('function nhk_v3_public_language_attributes', $functions);
        self::assertStringContainsString("add_filter('language_attributes', 'nhk_v3_public_language_attributes')", $functions);
        self::assertStringContainsString('function nhk_v3_public_type', $functions);
        self::assertStringContainsString('function nhk_v3_public_category_name', $functions);
        self::assertStringContainsString("'Uncategorized') === 0 ? 'Chưa phân loại'", $functions);
        self::assertStringContainsString('function nhk_v3_public_date', $functions);
        self::assertStringContainsString("' tháng '", $functions);
        self::assertStringContainsString('nhk_v3_public_date()', (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/front-page.php'));
        self::assertStringContainsString('nhk_v3_public_date((int) get_the_modified_time', (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/single.php'));
        self::assertStringContainsString('function nhk_v3_public_date', $functions);
        self::assertStringContainsString("' tháng '", $functions);
        self::assertStringContainsString('function nhk_v3_post_categories', $functions);
        self::assertStringContainsString('function nhk_v3_public_archive_title', $functions);
        self::assertStringContainsString('function nhk_v3_public_editorial_label', $functions);
        self::assertStringContainsString('nhk_v3_public_editorial_label($editorialRoute)', (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/index.php'));
        $editorialSeo = strpos($functions, "elseif (\$editorialLabel !== '')");
        $homeSeo = strpos($functions, 'elseif (is_front_page() || is_home())');
        self::assertNotFalse($editorialSeo);
        self::assertNotFalse($homeSeo);
        self::assertLessThan($homeSeo, $editorialSeo);
        self::assertStringContainsString("\$canonical = home_url('/' . \$editorialRoute . '/')", $functions);
        self::assertStringContainsString("\$title = 'Không tìm thấy trang — Đồng Hồ Nhà Kho';", $functions);
        self::assertStringContainsString("if (is_404()) {", $functions);
        self::assertStringContainsString('$mustNoindex = is_404() || is_search() || $isPaginated || (($sharedSeo[\'indexable\'] ?? true) === false);', $functions);
        self::assertStringContainsString('nhk_v3_public_archive_title()', (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/index.php'));
        self::assertStringContainsString('is_category()', $functions);
        self::assertStringContainsString('is_tag()', $functions);
        self::assertStringContainsString('is_author()', $functions);
        self::assertStringContainsString("if (is_category())", $functions);
        self::assertStringContainsString('$canonical = nhk_v3_public_url($categoryUrl)', $functions);
        self::assertStringContainsString('nhk_v3_post_categories(', (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/single.php'));
        self::assertStringContainsString("'wp_post' => 'bài viết'", $functions);
        self::assertStringContainsString('nhk_v3_public_type((string) ($item[\'type\'] ?? \'\'))', (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/entity.php'));
        self::assertStringContainsString('nhk_v3_public_type((string) ($item[\'type\'] ?? $group))', (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/index.php'));
        self::assertStringContainsString('nhk_v3_public_type((string) ($item[\'type\'] ?? \'\'))', (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/single.php'));
        self::assertStringContainsString('nhk_v3_public_type((string) ($hub[\'type\'] ?? \'\'))', (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/front-page.php'));
        self::assertStringContainsString('nhk_v3_public_type((string) $claim[\'type\'])', (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/knowledge.php'));
        self::assertStringContainsString("'catalog' => 'catalogue'", $functions);
        self::assertStringContainsString('function nhk_v3_public_value', $functions);
        self::assertStringContainsString("'canonical' => 'hồ sơ'", $functions);
        self::assertStringContainsString("'stable key' => 'mã ổn định'", $functions);
        self::assertStringContainsString("'specimen uuid' => 'Hiện vật liên kết'", $functions);
        self::assertStringContainsString("'availability' => 'Tình trạng'", $functions);
        self::assertStringContainsString("'vendor' => 'Nhà cung cấp'", $functions);
        self::assertStringContainsString("'price' => 'Giá niêm yết'", $functions);
        self::assertStringContainsString("'url' => 'Nguồn sản phẩm'", $functions);
        self::assertStringContainsString("'model uuid' => 'Mẫu liên kết'", $functions);
        self::assertStringContainsString("'brand uuid' => 'Thương hiệu liên kết'", $functions);
        self::assertStringContainsString("'serial number' => 'Số serial'", $functions);
        self::assertStringContainsString('nhk_v3_public_value($value)', (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/entity.php'));
        self::assertStringContainsString('nhk_v3_public_label((string) $key)', (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/entity.php'));
    }

    public function test_public_detail_templates_do_not_render_operational_identifiers(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        foreach (['entity.php', 'media.php', 'knowledge.php', 'video.php', 'comparison.php', 'dictionary.php'] as $template) {
            $contents = (string) file_get_contents($theme . '/' . $template);
            foreach (['Mã hồ sơ', 'Phiên bản', 'Mã video', 'entity-key', 'entity-card-key'] as $technicalLabel) {
                self::assertStringNotContainsString($technicalLabel, $contents, $template . ' renders operational identifier: ' . $technicalLabel);
            }
        }
    }

    public function test_dictionary_public_packet_and_structured_data_are_reader_safe_and_contract_driven(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $dictionary = (string) file_get_contents($theme . '/dictionary.php');
        $detail = (string) file_get_contents($theme . '/template-parts/dictionary/dictionary-detail.php');
        $composer = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application/Dictionary/DictionaryDetailPresentationComposer.php');
        $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/PublicDictionaryRoutes.php');

        foreach (['canonical_uuid', 'stable_key', 'source_id', 'raw_predicate', 'diagnostics', 'SQLSTATE', 'Evidence'] as $internal) {
            self::assertStringNotContainsString($internal, $dictionary);
            self::assertStringNotContainsString($internal, $detail);
        }
        self::assertStringContainsString("'@type' => 'DefinedTerm'", $composer);
        self::assertStringContainsString("'inDefinedTermSet'", $composer);
        self::assertStringContainsString("'meta_description'", $composer);
        self::assertStringContainsString("(\$result['status'] ?? '') === 'REDIRECT'", $routes);
        self::assertStringContainsString("\$query !== '' || \$initial !== '' || \$cursor !== null", $routes);
        self::assertStringContainsString("|| \$topic !== ''", $routes);
        self::assertStringContainsString('status_header(503)', $routes);
        self::assertStringContainsString('status_header(400)', $routes);
        self::assertStringContainsString("noindex,follow", $routes);
    }

    public function test_public_related_and_external_links_fail_closed_when_url_is_missing(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        foreach (['entity.php', 'single.php', 'video.php'] as $template) {
            $contents = (string) file_get_contents($theme . '/' . $template);
            self::assertStringNotContainsString("?? '#'", $contents, $template . ' must not render placeholder links');
            self::assertStringContainsString('nhk_v3_public_url', $contents, $template . ' must guard optional URLs');
        }
        self::assertStringContainsString("if (\$url === '') continue", (string) file_get_contents($theme . '/index.php'));
        self::assertStringContainsString('function nhk_v3_public_url', (string) file_get_contents($theme . '/functions.php'));
        self::assertStringContainsString('nhk_v3_public_url($item[\'locator\']', (string) file_get_contents($theme . '/knowledge.php'));
        self::assertStringContainsString('nhk_v3_public_url($section[\'url\']', (string) file_get_contents($theme . '/front-page.php'));
        self::assertStringContainsString('nhk_v3_public_url(get_category_link($topic))', (string) file_get_contents($theme . '/front-page.php'));
    }

    public function test_brand_detail_projects_all_registered_authority_related_groups_and_keeps_posts_separate(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/entity.php');

        foreach (['models', 'variants', 'movements', 'music', 'components', 'classifications', 'specimens', 'products'] as $group) {
            self::assertStringContainsString("'{$group}'", $template);
        }
        self::assertStringContainsString("if (\$type === 'brand') unset(\$relatedGroups['entities'])", $template);
        self::assertStringContainsString('Liên kết trực tiếp', $template);
        self::assertStringContainsString('Liên kết suy ra', $template);
    }

    public function test_public_entity_boundaries_filter_unregistered_payload_fields(): void
    {
        $contract = dirname(__DIR__, 2) . '/src/Application/Entity/PublicIdentityContract.php';
        self::assertStringContainsString('array_intersect_key($entity->payload', (string) file_get_contents($contract), $contract . ' must allowlist public entity payload fields');
    }

    public function test_public_entity_api_has_fail_closed_authority_storage_guard(): void
    {
        $entityApi = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/EntityApi.php');
        self::assertStringContainsString('authorityStorageReady()', $entityApi);
        self::assertStringContainsString("'nhk_storage_unavailable'", $entityApi);
        self::assertStringContainsString("['status' => 503]", $entityApi);
    }

    public function test_public_media_api_does_not_expose_asset_storage_metadata(): void
    {
        $readApi = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/ReadApi.php');
        $assetMethod = substr($readApi, strpos($readApi, 'private function asset'), strpos($readApi, 'private function usage') - strpos($readApi, 'private function asset'));
        foreach (["'storage_key'", "'checksum'", "'visibility'", "'metadata'"] as $field) {
            self::assertStringNotContainsString($field, $assetMethod, 'public media API exposes internal asset field: ' . $field);
        }
        self::assertStringNotContainsString("'public_url' => '/media/asset/'", $assetMethod);
    }

    public function test_public_media_serializers_do_not_expose_lifecycle_fields(): void
    {
        foreach ([
            dirname(__DIR__, 2) . '/src/Infrastructure/Http/ReadApi.php',
            dirname(__DIR__, 2) . '/src/Application/Media/MediaVideoPageQuery.php',
        ] as $path) {
            $contents = (string) file_get_contents($path);
            self::assertStringNotContainsString("'readiness' => \$media->readiness", $contents, $path . ' exposes Media readiness');
            self::assertStringNotContainsString("'active' => \$media->active", $contents, $path . ' exposes Media active state');
            self::assertStringNotContainsString("'revision' => \$media->revision", $contents, $path . ' exposes Media revision');
        }
    }

    public function test_media_detail_renders_reader_safe_image_asset_url(): void
    {
        $query = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/media.php');
        self::assertStringContainsString("str_starts_with(strtolower((string) (\$asset['mime_type'] ?? '')), 'image/')", $query);
        self::assertStringContainsString("home_url((string) \$asset['public_url'])", $query);
        self::assertStringContainsString('loading="lazy"', $query);
    }

    public function test_public_media_api_does_not_expose_provenance_blob(): void
    {
        $readApi = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/ReadApi.php');
        $mediaMethod = substr($readApi, strpos($readApi, 'private function media'), strpos($readApi, 'private function video') - strpos($readApi, 'private function media'));
        self::assertStringNotContainsString("'provenance' => \$media->provenance", $mediaMethod);
    }

    public function test_public_video_api_does_not_expose_metadata_blob(): void
    {
        $readApi = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/ReadApi.php');
        $videoMethod = substr($readApi, strpos($readApi, 'private function video'), strpos($readApi, 'private function claim') - strpos($readApi, 'private function video'));
        self::assertStringNotContainsString("'metadata' => \$video->metadata", $videoMethod);
    }

    public function test_public_media_api_does_not_expose_usage_endpoint_keys(): void
    {
        $readApi = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/ReadApi.php');
        $usageMethod = substr($readApi, strpos($readApi, 'private function usage'), strpos($readApi, 'private function evidence') - strpos($readApi, 'private function usage'));
        self::assertStringNotContainsString("'endpoint_type'", $usageMethod);
        self::assertStringNotContainsString("'endpoint_key'", $usageMethod);
    }

    public function test_public_knowledge_api_does_not_expose_provenance_metadata_blob(): void
    {
        $readApi = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/ReadApi.php');
        $claimMethod = substr($readApi, strpos($readApi, 'private function claim'), strpos($readApi, 'private function source') - strpos($readApi, 'private function claim'));
        $sourceMethod = substr($readApi, strpos($readApi, 'private function source'), strpos($readApi, 'private function asset') - strpos($readApi, 'private function source'));
        $evidenceMethod = substr($readApi, strpos($readApi, 'private function evidence'), strpos($readApi, 'private function publicEvidenceByClaim') - strpos($readApi, 'private function evidence'));
        self::assertStringNotContainsString("'provenance' => \$claim->provenance", $claimMethod);
        self::assertStringNotContainsString("'metadata' => \$source->metadata", $sourceMethod);
        self::assertStringNotContainsString("'metadata' => \$evidence->metadata", $evidenceMethod);
    }

    public function test_public_knowledge_serializers_do_not_expose_lifecycle_fields(): void
    {
        $readApi = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/ReadApi.php');
        foreach ([
            "'active' => \$claim->active", "'revision' => \$claim->revision",
            "'active' => \$source->active", "'revision' => \$source->revision",
            "'active' => \$evidence->active", "'revision' => \$evidence->revision",
        ] as $field) self::assertStringNotContainsString($field, $readApi);
        $mcp = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application/Mcp/McpReadHandler.php');
        foreach ([
            "'active' => \$claim->active", "'revision' => \$claim->revision",
            "'active' => \$source->active", "'revision' => \$source->revision",
        ] as $field) self::assertStringNotContainsString($field, $mcp);
        $publicEvidence = substr($mcp, strpos($mcp, 'private function publicEvidence'), strpos($mcp, 'private function publicEvidenceByClaim') - strpos($mcp, 'private function publicEvidence'));
        self::assertStringNotContainsString("'active' => \$evidence->active", $publicEvidence);
        self::assertStringNotContainsString("'revision' => \$evidence->revision", $publicEvidence);
        $query = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application/Knowledge/KnowledgePageQuery.php');
        self::assertStringNotContainsString("'revision' => \$claim->revision", $query);
        self::assertStringNotContainsString("'revision' => \$item->revision", $query);
    }

    public function test_public_entity_serializers_do_not_expose_lifecycle_fields(): void
    {
        foreach ([
            dirname(__DIR__, 2) . '/src/Infrastructure/Http/EntityApi.php',
            dirname(__DIR__, 2) . '/src/Application/Entity/EntityPageQuery.php',
        ] as $path) {
            $contents = (string) file_get_contents($path);
            self::assertStringNotContainsString("'active' => \$entity->active", $contents, $path . ' exposes Entity active state');
            self::assertStringNotContainsString("'revision' => \$entity->revision", $contents, $path . ' exposes Entity revision');
        }
    }

    public function test_public_search_filters_retired_media_and_video(): void
    {
        $searchApi = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/SearchApi.php');
        self::assertStringContainsString('fn (Media $item): bool => $item->active && $item->readiness === \'ready\' &&', $searchApi);
        self::assertStringContainsString('fn (Video $item): bool => $item->active && $item->hasValidPublicReference() &&', $searchApi);
        self::assertStringContainsString('hasValidPublicReference()', (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application/Media/MediaVideoPageQuery.php'));
        $readApiSource = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/ReadApi.php');
        self::assertStringContainsString('hasValidPublicReference()', $readApiSource);
        $readApi = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/ReadApi.php');
        $mcpRead = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application/Mcp/McpReadHandler.php');
        $videoMethod = substr($readApi, strpos($readApi, 'private function video'), strpos($readApi, 'private function claim') - strpos($readApi, 'private function video'));
        self::assertStringNotContainsString("'thumbnail_media_id' => \$video->thumbnailMediaId", $videoMethod);
        self::assertStringNotContainsString("'active' => \$video->active", $videoMethod);
        self::assertStringNotContainsString("'revision' => \$video->revision", $videoMethod);
        self::assertStringNotContainsString("'thumbnail_media_id' => \$video->thumbnailMediaId", $mcpRead);
    }

    public function test_raw_graph_rest_reads_are_admin_only(): void
    {
        $graphApi = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/GraphApi.php');
        self::assertStringNotContainsString("'permission_callback' => '__return_true'", $graphApi);
        self::assertStringContainsString("'permission_callback' => static fn (): bool => current_user_can('manage_options')", $graphApi);
    }

    public function test_public_semantic_search_only_indexes_allowlisted_entity_fields(): void
    {
        foreach ([
            dirname(__DIR__, 2) . '/src/Application/Search/SearchSemanticQuery.php',
            dirname(__DIR__, 2) . '/src/Application/Mcp/McpReadHandler.php',
        ] as $file) {
            if (str_ends_with($file, 'SearchSemanticQuery.php')) self::assertStringContainsString('PublicEntityCollectionQuery', (string) file_get_contents($file));
            else self::assertStringContainsString('array_intersect_key($entity->payload, array_fill_keys($definition->allowedFields, true))', (string) file_get_contents($file), $file . ' must avoid indexing private entity payload fields');
        }
    }

    public function test_public_media_readiness_gate_covers_all_discovery_boundaries(): void
    {
        foreach ([
            dirname(__DIR__, 2) . '/src/Application/Home/HomeSemanticQuery.php' => '!$item->active || $item->readiness !== \'ready\'',
            dirname(__DIR__, 2) . '/src/Application/Search/SearchSemanticQuery.php' => '$item->active && $item->readiness === \'ready\' &&',
            dirname(__DIR__, 2) . '/src/Application/Entity/RelatedContentQuery.php' => '$media->active && $media->readiness === \'ready\'',
            dirname(__DIR__, 2) . '/src/Application/Media/MediaVideoPageQuery.php' => '!$media->active || $media->readiness !== \'ready\'',
            dirname(__DIR__, 2) . '/src/Infrastructure/Http/ReadApi.php' => '!$media->active || $media->readiness !== \'ready\'',
            dirname(__DIR__, 2) . '/src/Application/Mcp/McpReadHandler.php' => '$media->active && $media->readiness === \'ready\' &&',
        ] as $file => $needle) {
            if (str_contains($file, 'SearchSemanticQuery.php')) continue;
            self::assertStringContainsString($needle, (string) file_get_contents($file), $file . ' must apply the public Media readiness boundary');
        }
    }

    public function test_public_video_reference_gate_covers_all_discovery_boundaries(): void
    {
        foreach ([
            dirname(__DIR__, 2) . '/src/Application/Home/HomeSemanticQuery.php',
            dirname(__DIR__, 2) . '/src/Application/Search/SearchSemanticQuery.php',
            dirname(__DIR__, 2) . '/src/Application/Entity/RelatedContentQuery.php',
            dirname(__DIR__, 2) . '/src/Application/Media/MediaVideoPageQuery.php',
            dirname(__DIR__, 2) . '/src/Infrastructure/Http/ReadApi.php',
            dirname(__DIR__, 2) . '/src/Application/Mcp/McpReadHandler.php',
        ] as $file) {
            self::assertStringContainsString('hasValidPublicReference()', (string) file_get_contents($file), $file . ' must apply the public Video reference boundary');
        }
    }

    public function test_post_template_uses_graph_related_query_boundary(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        self::assertStringContainsString("apply_filters('nhk_v3_post_related_content'", (string) file_get_contents($theme . '/single.php'));
        self::assertStringContainsString('function (array $value, int $postId)', (string) file_get_contents(dirname(__DIR__, 2) . '/src/Plugin.php'));
        self::assertStringContainsString('forPost', (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application/Entity/RelatedContentQuery.php'));
    }

    public function test_v2_archive_aliases_resolve_to_canonical_entity_types(): void
    {
        $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/PublicEntityRoutes.php');
        self::assertStringContainsString("'brand' => 'thuong-hieu'", $routes);
        self::assertStringContainsString("'specimen' => 'hien-vat'", $routes);
        self::assertStringContainsString('legacyArchiveRedirect', $routes);
        self::assertStringContainsString('nhk_entity_alias', $routes);
    }

    public function test_root_entity_routing_preserves_native_wordpress_resolution_and_fails_closed_on_collision(): void
    {
        $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/PublicEntityRoutes.php');
        self::assertStringContainsString('name=$matches[1]&nhk_public_entity_type=brand', $routes);
        self::assertStringContainsString('nhk_public_entity_type=classification', $routes);
        self::assertStringContainsString("profileDetailRouteKey('clock_type', '\$matches[1]')", $routes);
        self::assertStringContainsString('preserveNativeRootRoute', $routes);
        self::assertStringContainsString('return $template;', $routes);
        self::assertStringContainsString("'code' => self::ROOT_IDENTITY_CONFLICT", $routes);
        self::assertStringContainsString('get_404_template()', $routes);
        self::assertSame('entity', \NHK\Core\Infrastructure\Http\PublicEntityRoutes::classifyRootRoute(true, false));
        self::assertSame('native_wordpress', \NHK\Core\Infrastructure\Http\PublicEntityRoutes::classifyRootRoute(false, true));
        self::assertSame('not_found', \NHK\Core\Infrastructure\Http\PublicEntityRoutes::classifyRootRoute(false, false));
        self::assertSame('IDENTITY_CONFLICT', \NHK\Core\Infrastructure\Http\PublicEntityRoutes::classifyRootRoute(true, true));
    }

    public function test_native_editorial_links_use_wordpress_permalink_api(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        foreach (['front-page.php', 'sidebar.php'] as $template) {
            self::assertStringContainsString('the_permalink()', (string) file_get_contents($theme . '/' . $template), $template . ' must use the native WordPress permalink.');
        }
        self::assertStringContainsString("'url' => get_permalink(\$post)", (string) file_get_contents(dirname(__DIR__, 2) . '/src/Application/Entity/RelatedContentQuery.php'));
    }

    public function test_v2_search_alias_preserves_query_and_uses_native_wordpress_search(): void
    {
        $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/PublicEditorialRoutes.php');
        self::assertStringContainsString('legacySearchRedirect', $routes);
        self::assertStringContainsString("\$_GET['q']", $routes);
        self::assertStringContainsString("add_query_arg('s', \$term, home_url('/'))", $routes);
        $routeSmoke = (string) file_get_contents(dirname(__DIR__, 6) . '/tools/frontend-route-smoke.php');
        self::assertStringContainsString("'/tim-kiem/?q=odo' => 301", $routeSmoke);
        self::assertStringContainsString("'/tim-kiem/?q=odo' => '/?s=odo'", $routeSmoke);
        self::assertStringContainsString("'brand-alias', 'model-alias'", $routeSmoke);
        self::assertStringContainsString('explode(\'|\', substr($argument, strlen($prefix)), 2)', $routeSmoke);
        self::assertStringContainsString('optionalRedirects[$route] = $target', $routeSmoke);
    }

    public function test_comparison_surface_uses_entity_query_and_has_a_real_discovery_route(): void
    {
        $plugin = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Plugin.php');
        $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/PublicComparisonRoutes.php');
        $template = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/comparison.php');
        $home = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/front-page.php');
        self::assertStringContainsString('PublicComparisonRoutes', $plugin);
        self::assertStringContainsString("so-sanh/?$", $routes);
        self::assertStringContainsString("comparison/?$", $routes);
        self::assertStringContainsString('ComparisonPageQuery', $plugin);
        self::assertStringContainsString('name="a"', $template);
        self::assertStringContainsString('So sánh hồ sơ — Đồng Hồ Nhà Kho', (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/PublicComparisonRoutes.php'));
        self::assertStringContainsString("'/so-sanh/' => 200", (string) file_get_contents(dirname(__DIR__, 6) . '/tools/frontend-route-smoke.php'));
        $routeSmoke = (string) file_get_contents(dirname(__DIR__, 6) . '/tools/frontend-route-smoke.php');
        self::assertStringContainsString("'movement-url', 'music-url', 'component-url', 'classification-url', 'variant-url'", $routeSmoke);
        self::assertStringContainsString("'/phan-loai/' => 200", $routeSmoke);
        self::assertStringContainsString("'/phan-loai/page/2/' => 200", $routeSmoke);
        self::assertStringContainsString("'media-url', 'video-url', 'comparison-url'", $routeSmoke);
        foreach (["'/tri-thuc/page/2/' => 200", "'/goc-chia-se/page/2/' => 200", "'/media/page/2/' => 200", "'/video/page/2/' => 200", "'/knowledge/page/2/' => 200", "'/wp-sitemap.xml' => 200", "'/feed/' => 200"] as $route) {
            self::assertStringContainsString($route, $routeSmoke, 'semantic page-two route must be in smoke coverage');
        }
        self::assertStringContainsString("'/wp-sitemap.xml' => '<sitemapindex'", $routeSmoke);
        self::assertStringContainsString("'/feed/' => '<rss'", $routeSmoke);
        $functions = (string) file_get_contents(dirname(__DIR__, 4) . '/themes/nhk-v3/functions.php');
        self::assertStringContainsString('nhk_core_comparison_context', $functions);
        self::assertStringContainsString('So sánh hồ sơ — Đồng Hồ Nhà Kho', (string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Http/PublicComparisonRoutes.php'));
    }

    public function test_public_brand_spelling_policy_covers_wordpress_and_semantic_surfaces(): void
    {
        $theme = dirname(__DIR__, 4) . '/themes/nhk-v3';
        $functions = (string) file_get_contents($theme . '/functions.php');
        self::assertStringContainsString('function nhk_v3_public_brand_text', $functions);
        self::assertStringContainsString("add_filter('the_title', 'nhk_v3_public_title'", $functions);
        self::assertStringContainsString("add_filter('the_title_rss', 'nhk_v3_public_title'", $functions);
        self::assertStringContainsString("add_filter('get_the_excerpt', 'nhk_v3_public_excerpt_filter'", $functions);
        self::assertStringContainsString("add_filter('the_excerpt_rss', 'nhk_v3_public_excerpt_filter'", $functions);
        self::assertStringContainsString("add_filter('the_content', 'nhk_v3_public_content_filter'", $functions);
        self::assertStringContainsString("add_filter('the_content_feed', 'nhk_v3_public_content_filter'", $functions);
        self::assertStringContainsString("'Odo'", $functions);
        self::assertStringContainsString("'Vedette'", $functions);
        self::assertStringContainsString("'Junghans'", $functions);

        foreach (['entity.php', 'index.php', 'front-page.php', 'knowledge.php', 'media.php', 'video.php', 'comparison.php', 'single.php'] as $template) {
            self::assertStringContainsString('nhk_v3_public_brand_text', (string) file_get_contents($theme . '/' . $template), $template . ' must normalize public dynamic text');
        }
    }
}
