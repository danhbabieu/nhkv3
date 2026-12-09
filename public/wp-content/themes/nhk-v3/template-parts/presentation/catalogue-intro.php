<?php
$payload = $args['payload'];
$isSpecimen = $args['type'] === 'specimen';
$name = (string) ($args['identity']['name'] ?? '');
$states = ['listed' => 'Đang chào bán', 'sold' => 'Đã bán', 'expired' => 'Đã hết hạn', 'archived' => 'Đã lưu trữ'];
$facts = [];
$physical = $args['type'] === 'specimen' ? $payload : ($args['specimen_details'] ?? []);
$observations = is_array($physical['technical_observations'] ?? null) ? $physical['technical_observations'] : [];
// Display labelled observations verbatim. Never infer dimensions from a photograph or a model.
foreach (['Kích thước', 'Bộ máy'] as $label) {
    if (is_string($observations[$label] ?? null) && trim($observations[$label]) !== '') $facts[$label] = trim($observations[$label]);
}
$configuration = is_string($observations['Cấu hình'] ?? null) ? trim($observations['Cấu hình']) : '';
$prefix = $args['type'] === 'product' ? ['lists_specimen'] : [];
$factPaths = [
    'brands' => [['specimen_of', 'model_of']],
    'models' => [['specimen_of'], ['specimen_of', 'variant_of']],
    'variants' => [['specimen_of']],
    'movements' => [['specimen_of', 'uses_movement']],
    'music' => [['observed_playing_music']],
    'classifications' => [['classified_as']],
];
$linkedFacts = [];
foreach ($factPaths as $group => $paths) {
    $allowed = array_map(static fn(array $path): array => [...$prefix, ...$path], $paths);
    foreach ($args['relations'][$group] ?? [] as $item) {
        if (!in_array($item['origin']['predicates'] ?? [], $allowed, true)) continue;
        $url = nhk_v3_public_url($item['url'] ?? null);
        $title = trim((string) ($item['title'] ?? ''));
        if ($url !== '' && $title !== '') $linkedFacts[$group][$url] = $title;
    }
}
$classifications = $linkedFacts['classifications'] ?? [];
$eyebrow = $classifications ? implode(' · ', $classifications) : $args['label'];
foreach ($isSpecimen ? [] : ['vendor' => 'Nhà cung cấp'] as $key => $label) {
    if (is_scalar($payload[$key] ?? null) && trim((string) $payload[$key]) !== '') $facts[$label] = $payload[$key];
}
if (!$isSpecimen && isset($payload['price']) && is_numeric($payload['price'])) {
    $facts['Giá niêm yết'] = number_format_i18n((float) $payload['price'], floor((float) $payload['price']) == $payload['price'] ? 0 : 2) . ' ' . ($payload['currency'] ?? '');
}
$state = $isSpecimen ? '' : ($states[$payload['offer_state'] ?? ''] ?? '');
$description = trim((string) ($args['type'] === 'product' ? (trim((string) ($payload['listing_copy'] ?? '')) ?: ($physical['notes'] ?? '')) : ($payload['notes'] ?? '')));
$videos = array_values(array_filter($args['relations']['videos'] ?? [], static fn($v): bool => is_array($v) && !empty($v['embed_url']) && !empty($v['title'])));
?>
<header class="catalogue-intro<?php if ($isSpecimen) echo ' catalogue-intro--specimen'; ?>">
  <?php get_template_part('template-parts/presentation/specimen-gallery', null, ['primary' => $args['primary'], 'gallery' => $args['gallery'], 'name' => $name]); ?>
  <div class="catalogue-identity">
    <p class="eyebrow"><?php echo esc_html($eyebrow); ?></p>
    <h1><?php echo esc_html($name); ?></h1>
    <?php if ($isSpecimen && $description !== ''): ?><div class="specimen-description"><?php echo wpautop(esc_html($description)); ?></div><?php endif; ?>
    <?php if ($isSpecimen):
        $contactUrl = esc_url_raw((string) get_option('nhk_specimen_contact_url', ''), ['https']);
        if ($contactUrl === '') {
            $contact = get_page_by_path('lien-he');
            if ($contact && is_post_publicly_viewable($contact)) {
                $contactUrl = add_query_arg(['hien_vat' => rawurlencode($name), 'url_hien_vat' => rawurlencode(nhk_v3_public_url($args['identity']['url'] ?? null))], get_permalink($contact));
            }
        }
        if ($contactUrl !== ''): ?>
      <a class="catalogue-contact" href="<?php echo esc_url($contactUrl); ?>">Hỏi về món này</a>
      <?php endif; ?>
    <?php endif; ?>
    <?php if ($configuration !== '' && (!$isSpecimen || $description === '')): ?><p class="catalogue-configuration"><?php echo esc_html($configuration); ?></p><?php endif; ?>
    <?php if ($facts !== [] || array_intersect_key($linkedFacts, array_fill_keys(['brands', 'models', 'variants', 'movements', 'music'], true)) || ($isSpecimen && $configuration !== '' && $description !== '')): ?>
    <?php if ($isSpecimen): ?><details class="specimen-technical"><summary>Thông tin kỹ thuật</summary><?php endif; ?>
    <dl class="catalogue-facts">
      <?php if ($isSpecimen && $configuration !== '' && $description !== ''): ?><dt>Cấu hình</dt><dd><?php echo esc_html($configuration); ?></dd><?php endif; ?>
      <?php foreach (['brands' => 'Thương hiệu', 'models' => 'Dòng máy', 'variants' => 'Phiên bản', 'dimensions' => 'Kích thước', 'movements' => 'Bộ máy', 'music' => 'Bản nhạc'] as $group => $label):
          $items = $linkedFacts[$group] ?? [];
          if (isset($facts[$label]) && !$items): ?>
            <dt><?php echo esc_html($label); ?></dt><dd><?php echo esc_html($facts[$label]); ?></dd>
          <?php elseif ($items): ?>
            <dt><?php echo esc_html($label); ?></dt><dd><?php
                $links = [];
                foreach ($items as $url => $title) $links[] = '<a href="' . esc_url($url) . '">' . esc_html($title) . '</a>';
                echo implode(', ', $links);
            ?></dd>
          <?php endif; unset($facts[$label]); ?>
      <?php endforeach; ?>
      <?php foreach ($facts as $label => $value): ?><dt><?php echo esc_html($label); ?></dt><dd><?php echo esc_html((string) $value); ?></dd><?php endforeach; ?>
    </dl>
    <?php if ($isSpecimen): ?></details><?php endif; ?>
    <?php endif; ?>
    <?php if ($state !== ''): ?><p><?php echo esc_html($state); ?></p><?php endif; ?>
    <?php if (!$isSpecimen): $contact = get_page_by_path('lien-he'); if ($contact && is_post_publicly_viewable($contact)): ?>
      <a class="catalogue-contact" href="<?php echo esc_url(get_permalink($contact)); ?>">Trao đổi về hiện vật →</a>
    <?php endif; endif; ?>
  </div>
</header>
<?php if ($videos): ?>
<section class="catalogue-video"><h2>Trải nghiệm âm thanh thực tế</h2>
  <?php foreach ($videos as $index => $video): ?>
    <details <?php if ($index === 0) echo 'open'; ?> name="catalogue-videos">
      <summary><?php echo esc_html($video['title']); ?></summary>
      <div class="video-frame" data-video-player><button type="button" class="video-load" data-video-load data-video-embed="<?php echo esc_url($video['embed_url']); ?>" aria-label="<?php echo esc_attr('Phát video ' . $video['title']); ?>">
        <?php if (!empty($video['thumbnail_url'])): ?><img src="<?php echo esc_url($video['thumbnail_url']); ?>" alt=""><?php endif; ?>
        <span class="play-mark" aria-hidden="true">▶</span>
      </button></div>
      <a href="<?php echo esc_url(nhk_v3_public_url($video['url'])); ?>">Xem video hiện vật →</a>
    </details>
  <?php endforeach; ?>
</section>
<?php endif; ?>
<?php if (!$isSpecimen && $description !== ''): ?><section class="catalogue-description"><h2>Thông tin sản phẩm</h2><?php echo wpautop(esc_html($description)); ?></section><?php endif; ?>
<?php
$details = [];
$primaryUrl = nhk_v3_media_presentation($args['primary'] ?? [], false)['url'];
foreach ($args['gallery'] as $item) {
    if (($item['role'] ?? '') !== 'technical_detail') continue;
    $image = nhk_v3_media_presentation($item, false);
    if ($image['url'] !== '' && $image['url'] !== $primaryUrl) $details[$image['url']] = $item;
}
?>
<?php if ($details): ?>
<section class="catalogue-technical"><h2>Khám phá chi tiết kỹ thuật</h2><div>
  <?php foreach ($details as $url => $item): ?>
    <?php $preview = nhk_v3_media_presentation($item)['url']; ?>
    <figure><a href="<?php echo esc_url($url); ?>"><img loading="lazy" decoding="async" src="<?php echo esc_url($preview ?: $url); ?>" alt="<?php echo esc_attr(($item['alt'] ?? '') ?: $name); ?>"></a>
      <?php $caption = trim((string) (($item['caption'] ?? '') ?: ($item['title'] ?? ''))); if ($caption !== ''): ?><figcaption><?php echo esc_html($caption); ?></figcaption><?php endif; ?>
    </figure>
  <?php endforeach; ?>
</div></section>
<?php endif; ?>
