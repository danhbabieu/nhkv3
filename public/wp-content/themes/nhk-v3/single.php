<?php
/* Native WordPress permalink/canonical remains authoritative; dossier is read-only context projection. */
get_header();
$fallback = get_theme_file_uri('/assets/default-archive.svg');
$nhkReaderType = static function (array $item): string {
    if (trim((string) ($item['profile_key'] ?? '')) === '') return nhk_v3_public_type((string) ($item['type'] ?? ''));
    return nhk_v3_public_type((string) ($item['type'] ?? ''), (string) $item['profile_key']);
};
$relationLabels = ['brands' => 'Thương hiệu', 'models' => 'Mẫu đồng hồ', 'variants' => 'Biến thể', 'movements' => 'Bộ máy', 'music' => 'Bản nhạc', 'components' => 'Linh kiện', 'classifications' => 'Phân loại', 'specimens' => 'Hiện vật', 'products' => 'Sản phẩm', 'articles' => 'Bài viết liên quan', 'media' => 'Hình ảnh', 'videos' => 'Video'];
?>
<main id="main-content" class="site-main article-shell article-v2">
<?php while (have_posts()): the_post();
  $postId = get_the_ID();
  $articleSeo = nhk_v3_article_media_seo($postId);
  $featuredAlt = trim((string) ($articleSeo['alt'] ?? ''));
  $postDossier = apply_filters('nhk_v3_post_dossier', [], $postId);
  $postDossier = is_array($postDossier) && ($postDossier['status'] ?? '') === 'AVAILABLE' ? $postDossier : null;
  $mediaProjection = apply_filters('nhk_v3_article_media_gallery', ['representative' => null, 'evidence' => [], 'gallery' => []], $postId);
  $mediaProjection = is_array($mediaProjection) ? $mediaProjection : ['representative' => null, 'evidence' => [], 'gallery' => []];
  $representative = is_array($postDossier['primary_media'] ?? null) ? $postDossier['primary_media'] : (is_array($mediaProjection['representative'] ?? null) ? $mediaProjection['representative'] : null);
  $gallery = is_array($postDossier['media_gallery'] ?? null) ? $postDossier['media_gallery'] : (is_array($mediaProjection['gallery'] ?? null) ? $mediaProjection['gallery'] : []);
  $representativeKey = trim((string) ($representative['media_id'] ?? $representative['asset_id'] ?? ''));
  if ($representativeKey !== '') $gallery = array_values(array_filter($gallery, static fn (mixed $item): bool => !is_array($item) || trim((string) ($item['media_id'] ?? $item['asset_id'] ?? '')) !== $representativeKey));
  $relationSections = is_array($postDossier['relation_sections'] ?? null) ? $postDossier['relation_sections'] : [];
  $legacyRelated = $postDossier === null ? apply_filters('nhk_v3_post_related_content', ['entities' => [], 'articles' => [], 'media' => [], 'videos' => []], $postId) : [];
  $legacyRelated = is_array($legacyRelated) ? $legacyRelated : [];
  $dictionaryTerms = apply_filters('nhk_v3_public_dictionary_terms_for_text', [], get_the_title() . ' ' . wp_strip_all_tags((string) get_the_content(null, false, $postId)));
  $dictionaryTerms = is_array($dictionaryTerms) ? $dictionaryTerms : [];
  $articleDiscovery = nhk_v3_contextual_discovery_items('article', array_fill_keys(array_keys(array_filter($relationSections)), true));
  $articleModules = nhk_v3_contextual_discovery_content_modules($relationSections, 'article');
  $hasReadingContext = $articleModules !== [] || $dictionaryTerms !== [] || $articleDiscovery !== [];
?>
  <p class="breadcrumb"><a href="<?php echo esc_url(home_url('/')); ?>">NHK</a> <span>/</span> <?php echo nhk_v3_post_categories(', '); ?></p>
  <div class="article-context-layout">
    <article class="article">
      <header class="article-header">
        <p class="eyebrow"><?php echo nhk_v3_post_categories(' · '); ?></p>
        <h1><?php the_title(); ?></h1>
        <p class="standfirst"><?php echo esc_html(nhk_v3_excerpt()); ?></p>
        <div class="article-meta"><?php echo esc_html(get_the_author()); ?> · <?php echo esc_html(nhk_v3_public_date()); ?><?php if (get_the_modified_time('U') !== get_the_time('U')): ?> · Cập nhật <?php echo esc_html(nhk_v3_public_date((int) get_the_modified_time('U'))); ?><?php endif; ?></div>
        <?php if ($hasReadingContext): ?><a class="text-link" href="#article-reading-context">Khám phá thêm từ bài viết này</a><?php endif; ?>
      </header>

      <figure class="article-featured">
        <?php if (has_post_thumbnail()): ?>
          <?php the_post_thumbnail('large', ['loading' => 'eager', 'fetchpriority' => 'high', 'alt' => $featuredAlt !== '' ? $featuredAlt : get_the_title()]); ?>
          <?php if (get_the_post_thumbnail_caption()): ?><figcaption><?php echo esc_html(get_the_post_thumbnail_caption()); ?></figcaption><?php endif; ?>
        <?php elseif (trim((string) ($representative['url'] ?? '')) !== ''): ?>
          <img src="<?php echo esc_url((string) $representative['url']); ?>" alt="<?php echo esc_attr((string) (($representative['alt'] ?? '') ?: get_the_title())); ?>" loading="eager" fetchpriority="high"<?php echo !empty($representative['width']) ? ' width="' . esc_attr((string) $representative['width']) . '"' : ''; ?><?php echo !empty($representative['height']) ? ' height="' . esc_attr((string) $representative['height']) . '"' : ''; ?><?php echo trim((string) ($representative['srcset'] ?? '')) !== '' ? ' srcset="' . esc_attr((string) $representative['srcset']) . '"' : ''; ?><?php echo trim((string) ($representative['sizes'] ?? '')) !== '' ? ' sizes="' . esc_attr((string) $representative['sizes']) . '"' : ''; ?>>
        <?php else: ?>
          <img class="fallback-visual" src="<?php echo esc_url($fallback); ?>" alt="" width="1200" height="750">
        <?php endif; ?>
      </figure>

      <div class="article-content"><?php the_content(); ?></div>

      <?php
      $galleryImages = array_values(array_filter($gallery, static fn($item): bool => is_array($item) && trim((string) ($item['url'] ?? '')) !== ''));
      if ($galleryImages !== []):
      ?>
      <section class="article-media-gallery" aria-labelledby="article-gallery-title">
        <div class="section-head"><div><p class="eyebrow">Hình ảnh liên quan trực tiếp</p><h2 id="article-gallery-title">Ảnh trong hồ sơ bài viết</h2></div></div>
        <p class="album-story">Bộ ảnh được sắp theo thứ tự tư liệu của bài viết. Mỗi khung hình đi kèm chú thích riêng để người đọc theo dõi mạch nội dung từ tổng thể đến từng chi tiết.</p>
        <div class="nhk-album" data-nhk-album tabindex="0" aria-label="Album ảnh trong bài viết">
          <div class="album-stage">
            <?php foreach ($galleryImages as $index => $item):
              $alt = trim((string) ($item['alt'] ?? '')) ?: get_the_title();
              $caption = trim((string) ($item['caption'] ?? '')) ?: $alt;
              if ($caption === '') $caption = 'Ảnh tư liệu trong bài viết.';
              $visual = nhk_v3_media_presentation(is_array($item) ? $item : [], true);
              $fullUrl = trim((string) ($item['url'] ?? $item['image_url'] ?? ''));
              $thumbnailUrl = $visual['url'] !== '' ? $visual['url'] : $fullUrl;
            ?>
              <figure class="album-slide<?php echo $index === 0 ? ' is-active' : ''; ?>" data-album-slide aria-hidden="<?php echo $index === 0 ? 'false' : 'true'; ?>">
                <a href="<?php echo esc_url($fullUrl); ?>" data-album-open data-full-src="<?php echo esc_url($fullUrl); ?>" aria-label="Mở ảnh <?php echo esc_attr((string) ($index + 1)); ?> ở kích thước đầy đủ">
                  <img src="<?php echo esc_url($thumbnailUrl); ?>" alt="<?php echo esc_attr($alt); ?>" loading="<?php echo $index === 0 ? 'eager' : 'lazy'; ?>"<?php if (!empty($item['width'])): ?> width="<?php echo esc_attr((string) $item['width']); ?>"<?php endif; ?><?php if (!empty($item['height'])): ?> height="<?php echo esc_attr((string) $item['height']); ?>"<?php endif; ?><?php if (trim((string) ($item['srcset'] ?? '')) !== ''): ?> srcset="<?php echo esc_attr((string) $item['srcset']); ?>" sizes="<?php echo esc_attr((string) ($item['sizes'] ?? '100vw')); ?>"<?php endif; ?>>
                </a>
                <figcaption><strong><?php echo esc_html(trim((string) ($item['title'] ?? '')) ?: ('Ảnh ' . ($index + 1))); ?></strong><span> · <?php echo esc_html((string) ($index + 1)); ?> / <?php echo esc_html((string) count($galleryImages)); ?></span><?php echo esc_html($caption); ?></figcaption>
              </figure>
            <?php endforeach; ?>
          </div>
          <div class="album-controls">
            <button type="button" data-album-prev aria-label="Xem ảnh trước">← Ảnh trước</button>
            <span class="album-status" data-album-status aria-live="polite">Ảnh 1 / <?php echo esc_html((string) count($galleryImages)); ?></span>
            <button type="button" data-album-next aria-label="Xem ảnh tiếp theo">Ảnh tiếp →</button>
          </div>
          <dialog data-album-dialog aria-modal="true" aria-label="Xem ảnh lớn">
            <button type="button" data-album-close aria-label="Đóng ảnh lớn">Đóng</button>
            <button type="button" data-album-dialog-prev aria-label="Ảnh trước">←</button>
            <figure><img data-album-dialog-image alt=""><figcaption data-album-dialog-caption></figcaption></figure>
            <button type="button" data-album-dialog-next aria-label="Ảnh tiếp theo">→</button>
          </dialog>
        </div>
      </section>
      <?php endif; ?>

      <?php $faq = nhk_v3_article_faq($postId); if ($faq !== []): ?>
      <section class="article-faq" aria-labelledby="article-faq-title">
        <p class="eyebrow">Giải đáp</p><h2 id="article-faq-title">Câu hỏi thường gặp</h2>
        <?php foreach ($faq as $item): ?><details><summary><?php echo esc_html($item['question']); ?></summary><p><?php echo esc_html($item['answer']); ?></p></details><?php endforeach; ?>
      </section>
      <?php endif; ?>
    </article>

    <?php if ($hasReadingContext): ?>
    <aside id="article-reading-context" class="context-rail article-rail" aria-label="Khám phá thêm từ bài viết này" tabindex="-1">
      <?php get_template_part('template-parts/presentation/contextual-discovery', null, ['modules' => $articleModules, 'context' => 'article']); ?>
      <?php if ($dictionaryTerms !== []): ?><div class="context-box"><p class="eyebrow">Từ điển trong bài</p><ul class="context-list"><?php foreach ($dictionaryTerms as $term): $url = nhk_v3_public_url($term['url'] ?? null); if ($url === '') continue; ?><li><a href="<?php echo esc_url($url); ?>"><strong><?php echo esc_html((string) ($term['title'] ?? '')); ?></strong><?php if (($term['description'] ?? '') !== ''): ?><span><?php echo esc_html(wp_trim_words((string) $term['description'], 13)); ?></span><?php endif; ?></a></li><?php endforeach; ?></ul></div><?php endif; ?>
      <?php if ($articleDiscovery !== []): ?><div class="context-box"><p class="eyebrow">Khám phá thêm</p><nav aria-label="Khám phá theo bài viết"><?php foreach ($articleDiscovery as $item): ?><a href="<?php echo esc_url(home_url($item['path'])); ?>"><?php echo esc_html($item['label']); ?> <span aria-hidden="true">→</span></a><?php endforeach; ?></nav></div><?php endif; ?>
    </aside>
    <?php endif; ?>
  </div>

  <?php if ($postDossier !== null): foreach ($relationLabels as $group => $heading): $items = is_array($relationSections[$group] ?? null) ? $relationSections[$group] : []; if ($items === []) continue; ?>
    <section class="post-related relation-group-<?php echo esc_attr($group); ?>">
      <div class="section-head"><div><p class="eyebrow">Ngữ cảnh bài viết</p><h2><?php echo esc_html($heading); ?></h2></div></div>
      <?php if ($group === 'videos'): ?><div class="video-card-grid"><?php foreach ($items as $item): get_template_part('template-parts/presentation/video-card', null, ['item' => $item]); endforeach; ?></div>
      <?php elseif ($group === 'media'): ?><div class="media-mosaic related-media-grid"><?php foreach ($items as $item): $visual = nhk_v3_media_presentation(is_array($item) ? $item : []); $mediaDestination = nhk_v3_media_content_url(is_array($item) ? $item : []); if ($visual['url'] === '') continue; if ($mediaDestination === '') continue; ?><figure class="media-figure"><a href="<?php echo esc_url($mediaDestination); ?>"><img src="<?php echo esc_url($visual['url']); ?>" alt="<?php echo esc_attr((string) ($item['alt'] ?? $item['title'] ?? '')); ?>" loading="lazy" decoding="async"<?php if ($visual['srcset'] !== ''): ?> srcset="<?php echo esc_attr($visual['srcset']); ?>"<?php endif; ?><?php if ($visual['sizes'] !== ''): ?> sizes="<?php echo esc_attr($visual['sizes']); ?>"<?php endif; ?>></a><figcaption><?php echo esc_html((string) ($item['title'] ?? 'Hình ảnh')); ?> · <?php echo esc_html(($item['origin']['kind'] ?? '') === 'DIRECT' ? 'liên quan trực tiếp' : 'liên quan mở rộng'); ?></figcaption></figure><?php endforeach; ?></div>
      <?php else: ?><div class="related-grid"><?php foreach ($items as $item): $url = nhk_v3_public_url($item['url'] ?? null); if ($url === '') continue; ?><a class="related-card" href="<?php echo esc_url($url); ?>"><span class="related-type"><?php echo esc_html(($item['origin']['kind'] ?? '') === 'DIRECT' ? 'Liên quan trực tiếp' : 'Mở rộng từ quan hệ nền'); ?></span><strong><?php echo esc_html(nhk_v3_public_brand_text((string) ($item['title'] ?? ''))); ?></strong><?php $via = is_array($item['origin']['via_types'] ?? null) ? $item['origin']['via_types'] : []; if ($via !== []): ?><small>Qua <?php echo esc_html(implode(' → ', array_map('nhk_v3_public_type', $via))); ?></small><?php endif; ?></a><?php endforeach; ?></div><?php endif; ?>
    </section>
  <?php endforeach; elseif (array_filter($legacyRelated)): ?>
    <section class="post-related"><div class="section-head"><div><p class="eyebrow">Liên quan</p><h2>Nội dung có liên hệ</h2></div></div><div class="related-grid"><?php foreach (['entities','articles','videos'] as $group): foreach ((array) ($legacyRelated[$group] ?? []) as $item): $url = nhk_v3_public_url($item['url'] ?? null); if ($url === '') continue; ?><a class="related-card" href="<?php echo esc_url($url); ?>"><span class="related-type"><?php echo esc_html($nhkReaderType($item)); ?></span><strong><?php echo esc_html(nhk_v3_public_brand_text((string) ($item['title'] ?? ''))); ?></strong></a><?php endforeach; endforeach; ?></div></section>
  <?php endif; ?>
<?php endwhile; ?>
</main>
<?php get_footer(); ?>
