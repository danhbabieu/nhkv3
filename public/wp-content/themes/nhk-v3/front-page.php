<?php
$home = (new NHK_V3_Home_Page_Query())->read();
$GLOBALS['nhk_v3_home_data'] = $home;
$semantic = is_array($home['semantic'] ?? null) ? $home['semantic'] : [];
$latestFeed = array_values(array_filter((array) ($home['latest_feed'] ?? []), static fn (array $item): bool => ($item['type'] ?? '') === 'article'));
$fallback = get_theme_file_uri('/assets/default-archive.svg');
get_header();
?>
<main id="main-content" class="site-main home-page-v2">
  <h1 class="screen-reader-text">Đồng Hồ Nhà Kho</h1>
  <?php get_template_part('template-parts/specimen-collection'); ?>

  <?php $music = array_filter((array) ($semantic['music'] ?? []), static fn (array $item): bool => nhk_v3_public_url($item['url'] ?? null) !== ''); ?>
  <?php if ($music !== []): ?>
  <section class="home-semantic-section" aria-labelledby="home-music-title">
    <div class="section-head"><h2 id="home-music-title">Bản nhạc đồng hồ</h2><a class="text-link" href="<?php echo esc_url(home_url('/ban-nhac/')); ?>">Xem danh sách bản nhạc →</a></div>
    <nav class="topic-cloud" aria-labelledby="home-music-title"><?php foreach ($music as $item): ?><a href="<?php echo esc_url($item['url']); ?>"><?php echo esc_html(nhk_v3_public_brand_text((string) $item['title'])); ?></a><?php endforeach; ?></nav>
  </section>
  <?php endif; ?>

  <?php $dictionary = is_array($semantic['dictionary'] ?? null) ? $semantic['dictionary'] : []; if ($dictionary !== []): ?>
  <section class="home-semantic-section dictionary-home">
    <div class="section-head"><div><p class="eyebrow">Từ điển</p><h2>Cách gọi trong giới sưu tầm</h2></div><a class="text-link" href="<?php echo esc_url(home_url('/tu-dien/')); ?>">Mở từ điển →</a></div>
    <div class="dictionary-grid"><?php foreach ($dictionary as $item): $url = nhk_v3_public_url($item['url'] ?? null); if ($url === '') continue; ?><a href="<?php echo esc_url($url); ?>"><strong><?php echo esc_html((string) ($item['title'] ?? '')); ?></strong><?php if (($item['description'] ?? '') !== ''): ?><span><?php echo esc_html(wp_trim_words((string) $item['description'], 18)); ?></span><?php endif; ?></a><?php endforeach; ?></div>
  </section>
  <?php endif; ?>

  <?php if (!empty($home['featured'])): $featured = $home['featured']; global $post; $post = $featured[0]; setup_postdata($post); ?>
  <section class="featured-section" aria-labelledby="featured-title">
    <div class="section-head"><div><h2 id="featured-title">Bài nổi bật</h2></div></div>
    <div class="featured-layout">
      <article class="featured-lead">
        <a class="featured-image" href="<?php the_permalink(); ?>">
          <?php if (has_post_thumbnail()): the_post_thumbnail('medium_large', ['loading' => 'lazy', 'alt' => get_the_title()]); else: ?><img class="fallback-visual" src="<?php echo esc_url($fallback); ?>" alt="" width="1200" height="750" loading="lazy"><?php endif; ?>
        </a>
        <div class="featured-body"><p class="eyebrow"><?php $cats = get_the_category(); echo esc_html(nhk_v3_public_category_name((string) ($cats[0]->name ?? 'Bài viết'))); ?></p><h3><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h3><p><?php echo esc_html(nhk_v3_excerpt()); ?></p><div class="meta"><span><?php echo esc_html(get_the_author()); ?></span><time datetime="<?php echo esc_attr(get_the_date('c')); ?>"><?php echo esc_html(nhk_v3_public_date()); ?></time></div></div>
      </article>
      <div class="featured-support">
        <?php foreach (array_slice($featured, 1) as $post): setup_postdata($post); ?>
          <article class="support-card"><a class="support-card-link" href="<?php the_permalink(); ?>"><?php if (has_post_thumbnail()): ?><span class="support-card-image"><?php the_post_thumbnail('thumbnail', ['loading' => 'lazy', 'alt' => get_the_title()]); ?></span><?php endif; ?><span class="support-card-body"><span class="eyebrow"><?php $cats = get_the_category(); echo esc_html(nhk_v3_public_category_name((string) ($cats[0]->name ?? 'Bài viết'))); ?></span><span class="support-card-title"><?php the_title(); ?></span><time datetime="<?php echo esc_attr(get_the_date('c')); ?>"><?php echo esc_html(nhk_v3_public_date()); ?></time></span></a></article>
        <?php endforeach; ?>
      </div>
    </div>
  </section>
  <?php wp_reset_postdata(); endif; ?>

  <?php if ($latestFeed !== []): ?>
  <section class="home-latest-feed" aria-labelledby="home-latest-title">
    <div class="section-head"><div><p class="eyebrow">Theo dõi Nhà Kho</p><h2 id="home-latest-title">Bài viết mới nhất</h2></div></div>
    <div class="latest-feed-list">
      <?php foreach (array_slice($latestFeed, 0, 4) as $item): $url = nhk_v3_public_url($item['url'] ?? null); if ($url === '') continue; $attachmentId = (int) ($item['attachment_id'] ?? 0); $imageUrl = trim((string) ($item['image_url'] ?? '')); $imageSrcset = trim((string) ($item['image_srcset'] ?? $item['srcset'] ?? '')); $imageSizes = trim((string) ($item['image_sizes'] ?? $item['sizes'] ?? '')); $imageWidth = max(1, (int) ($item['width'] ?? 0)); $imageHeight = max(1, (int) ($item['height'] ?? 0)); ?>
        <article class="latest-feed-card latest-feed-row">
          <a class="latest-feed-card-link" href="<?php echo esc_url($url); ?>">
            <span class="latest-feed-card-thumb" aria-hidden="true">
              <?php if ($attachmentId > 0 && function_exists('wp_get_attachment_image')): ?>
                <?php echo wp_get_attachment_image((int) $item['attachment_id'], 'medium', false, ['class' => 'latest-feed-card-image', 'loading' => 'lazy', 'sizes' => $imageSizes !== '' ? $imageSizes : '(max-width: 767px) 104px, 120px']); ?>
              <?php elseif ($imageUrl !== ''): ?>
                <img class="latest-feed-card-image" src="<?php echo esc_url($imageUrl); ?>" alt="" width="<?php echo esc_attr((string) $imageWidth); ?>" height="<?php echo esc_attr((string) $imageHeight); ?>"<?php if ($imageSrcset !== ''): ?> srcset="<?php echo esc_attr($imageSrcset); ?>"<?php endif; ?><?php if ($imageSizes !== ''): ?> sizes="<?php echo esc_attr($imageSizes); ?>"<?php endif; ?> loading="lazy" decoding="async">
              <?php else: ?><img class="latest-feed-card-image fallback-visual" src="<?php echo esc_url($fallback); ?>" alt="" width="640" height="400" loading="lazy" decoding="async"><?php endif; ?>
            </span>
            <span class="latest-feed-row-body"><span class="latest-feed-row-meta"><span class="latest-feed-badge"><?php echo esc_html((string) ($item['label'] ?? 'Nội dung')); ?></span></span><span class="latest-feed-card-title"><?php echo esc_html((string) ($item['title'] ?? '')); ?></span><?php if (trim((string) ($item['summary'] ?? '')) !== ''): ?><span class="latest-feed-card-summary"><?php echo esc_html((string) ($item['summary'] ?? '')); ?></span><?php endif; ?></span>
          </a>
        </article>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php if (!empty($home['topics'])): ?>
  <section class="home-semantic-section topics-section"><div class="section-head"><div><p class="eyebrow">Chuyên mục</p><h2>Tìm bài theo chủ đề</h2></div></div><div class="topic-cloud"><?php foreach ($home['topics'] as $topic): $topicUrl = nhk_v3_public_url(get_category_link($topic)); if ($topicUrl === '') continue; ?><a href="<?php echo esc_url($topicUrl); ?>"><?php echo esc_html(nhk_v3_public_category_name((string) $topic->name)); ?><span><?php echo esc_html((string) $topic->count); ?></span></a><?php endforeach; ?></div></section>
  <?php endif; ?>

  <?php $renderableHomeSections = []; foreach (($home['sections'] ?? []) as $section) { $sectionUrl = nhk_v3_public_url($section['url'] ?? null); if ($sectionUrl === '' || empty($section['posts']) || !is_array($section['posts'])) continue; $renderableHomeSections[] = [$section, $sectionUrl]; } if ($renderableHomeSections !== []): ?>
  <div class="home-sections">
    <section class="home-feed">
      <?php foreach ($renderableHomeSections as [$section, $sectionUrl]): ?>
        <section class="home-section"><div class="section-head"><div><h2><?php echo esc_html($section['label']); ?></h2></div><a class="text-link" href="<?php echo esc_url($sectionUrl); ?>">Xem thêm →</a></div><div class="post-grid compact"><?php foreach ($section['posts'] as $post): setup_postdata($post); get_template_part('template-parts/article-card'); endforeach; wp_reset_postdata(); ?></div></section>
      <?php endforeach; ?>
    </section>
  </div>
  <?php endif; ?>

  <?php $hubs = is_array($semantic['hubs'] ?? null) ? $semantic['hubs'] : []; if ($hubs !== []): ?>
  <section class="home-semantic-section home-hubs">
    <div class="section-head"><div><p class="eyebrow">Tra cứu</p><h2>Bạn muốn tìm hiểu phần nào của chiếc đồng hồ?</h2></div></div>
    <div class="home-hub-grid">
      <?php foreach ($hubs as $hub): $url = nhk_v3_public_url($hub['url'] ?? null); if ($url === '') continue; $hubLabel = trim((string) ($hub['label'] ?? '')) ?: nhk_v3_public_type((string) ($hub['type'] ?? '')); ?>
      <a class="hub-card" href="<?php echo esc_url($url); ?>">
        <span><?php echo esc_html($hubLabel); ?></span>
        <strong><?php echo esc_html((string) ($hub['total'] ?? 0)); ?> hồ sơ</strong>
      </a>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php $clockGroups = is_array($semantic['clock_groups'] ?? null) ? $semantic['clock_groups'] : []; if ($clockGroups !== []): ?>
  <section class="home-semantic-section clock-groups-home">
    <div class="section-head"><div><p class="eyebrow">Nhóm đồng hồ</p><h2>Khám phá theo nhóm đồng hồ</h2></div><?php if ((int) ($semantic['clock_groups_total'] ?? count($clockGroups)) > count($clockGroups)): ?><a class="text-link" href="<?php echo esc_url(home_url('/loai-dong-ho/')); ?>">Khám phá tất cả nhóm đồng hồ →</a><?php endif; ?></div>
    <div class="visual-card-grid clock-group-grid">
      <?php foreach ($clockGroups as $item): get_template_part('template-parts/presentation/entity-card', null, ['item' => ['title' => $item['title'] ?? '', 'url' => $item['url'] ?? null, 'image_url' => $item['image_url'] ?? null, 'image_alt' => $item['image_alt'] ?? '', 'description' => $item['description'] ?? '', 'profile_label' => 'Nhóm đồng hồ']]); endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php $mediaItems = is_array($semantic['media'] ?? null) ? $semantic['media'] : []; if ($mediaItems !== []): ?>
  <section class="home-semantic-section visual-archive-section">
    <div class="section-head"><div><p class="eyebrow">Ảnh tư liệu</p><h2>Xem kỹ từng chi tiết qua ảnh</h2></div><?php if ((int) ($semantic['media_total'] ?? count($mediaItems)) > count($mediaItems)): ?><a class="text-link" href="<?php echo esc_url(home_url('/thu-vien/')); ?>">Mở thư viện →</a><?php endif; ?></div>
    <div class="media-mosaic"><?php foreach ($mediaItems as $item): get_template_part('template-parts/presentation/media-card', null, ['item' => $item]); endforeach; ?></div>
  </section>
  <?php endif; ?>

  <?php $videos = is_array($semantic['videos'] ?? null) ? $semantic['videos'] : []; if ($videos !== []): ?>
  <section class="home-semantic-section">
    <div class="section-head"><div><p class="eyebrow">Video</p><h2>Xem và nghe hiện vật</h2></div><?php if ((int) ($semantic['videos_total'] ?? count($videos)) > count($videos)): ?><a class="text-link" href="<?php echo esc_url(home_url('/video/')); ?>">Xem tất cả →</a><?php endif; ?></div>
    <div class="video-card-grid"><?php foreach ($videos as $item): get_template_part('template-parts/presentation/video-card', null, ['item' => $item]); endforeach; ?></div>
  </section>
  <?php endif; ?>

  <?php $homeDiscoveryExcluded = []; if ($mediaItems !== []) $homeDiscoveryExcluded[] = 'media'; if ($videos !== []) $homeDiscoveryExcluded[] = 'videos'; $homeDiscovery = array_values(array_filter(nhk_v3_contextual_discovery_items('homepage'), static fn(array $item): bool => !in_array($item['label'], array_map(static fn(string $key): string => ['media' => 'Hình ảnh', 'videos' => 'Video'][$key] ?? '', $homeDiscoveryExcluded), true))); if ($homeDiscovery !== []): ?><section class="home-semantic-section contextual-discovery" aria-labelledby="home-discovery-title"><div class="section-head"><div><p class="eyebrow">Khám phá thêm</p><h2 id="home-discovery-title">Tư liệu cho người sưu tầm</h2></div></div><nav class="topic-cloud" aria-label="Khám phá thêm trên trang chủ"><?php foreach ($homeDiscovery as $item): ?><a href="<?php echo esc_url(home_url($item['path'])); ?>"><?php echo esc_html($item['label']); ?><span aria-hidden="true">→</span></a><?php endforeach; ?></nav></section><?php endif; ?>
</main>
<?php get_footer(); ?>
