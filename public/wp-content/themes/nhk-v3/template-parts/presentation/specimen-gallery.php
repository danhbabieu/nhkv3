<?php
$images = [];
foreach ([$args['primary'] ?? null, ...(array) ($args['gallery'] ?? [])] as $item) {
    if (!is_array($item)) continue;
    $visual = nhk_v3_media_presentation($item, false);
    $key = (string) ($item['media_id'] ?? '') ?: $visual['url'];
    if ($visual['url'] !== '' && !isset($images[$key])) {
        $images[$key] = ['item' => $item, 'visual' => $visual];
    }
}
if ($images === []) return;
$images = array_values($images);
?>
<section id="hinh-anh" class="dossier-section nhk-album specimen-gallery" data-nhk-album aria-labelledby="specimen-gallery-heading">
  <h2 class="screen-reader-text" id="specimen-gallery-heading">Hình ảnh hiện vật</h2>
  <div class="album-stage">
    <?php foreach ($images as $index => ['item' => $item, 'visual' => $visual]): ?>
      <?php $alt = (string) (($item['alt'] ?? '') ?: ($args['name'] ?? '')); ?>
      <figure class="album-slide<?php echo $index === 0 ? ' is-active' : ''; ?>" data-album-slide>
        <a href="<?php echo esc_url($visual['url']); ?>" data-album-open>
          <img src="<?php echo esc_url($visual['url']); ?>" alt="<?php echo esc_attr($alt); ?>" loading="<?php echo $index === 0 ? 'eager' : 'lazy'; ?>" decoding="async"
            <?php if ($visual['width'] > 0 && $visual['height'] > 0): ?>width="<?php echo esc_attr((string) $visual['width']); ?>" height="<?php echo esc_attr((string) $visual['height']); ?>"<?php endif; ?>
            <?php if ($visual['srcset'] !== ''): ?>srcset="<?php echo esc_attr($visual['srcset']); ?>"<?php endif; ?>
            <?php if ($visual['sizes'] !== ''): ?>sizes="<?php echo esc_attr($visual['sizes']); ?>"<?php endif; ?>>
        </a>
        <?php if (!empty($item['caption'])): ?><figcaption><?php echo esc_html($item['caption']); ?></figcaption><?php endif; ?>
      </figure>
    <?php endforeach; ?>
  </div>
  <?php if (count($images) > 1): ?>
    <div class="specimen-gallery-thumbnails">
      <?php foreach ($images as $index => ['item' => $item, 'visual' => $visual]): ?>
        <button type="button" data-album-select="<?php echo esc_attr((string) $index); ?>"
          aria-label="<?php echo esc_attr('Xem ảnh ' . ($index + 1)); ?>">
          <span class="catalogue-thumb-number" aria-hidden="true"><?php echo $index + 1; ?></span>
          <img src="<?php echo esc_url(nhk_v3_media_presentation($item)['url']); ?>" alt="" loading="lazy" decoding="async">
        </button>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
  <p class="catalogue-gallery-note"><?php echo count($images); ?> hình ảnh · Bấm để phóng to</p>
  <span class="catalogue-gallery-count" data-album-status aria-live="polite"><?php echo esc_html('Ảnh 1 / ' . count($images)); ?></span>
  <dialog data-album-dialog aria-label="Ảnh hiện vật phóng to">
    <button type="button" data-album-close>Đóng</button>
    <?php if (count($images) > 1): ?>
      <button type="button" data-album-dialog-prev aria-label="Ảnh trước">←</button>
      <button type="button" data-album-dialog-next aria-label="Ảnh tiếp">→</button>
    <?php endif; ?>
    <figure><img data-album-dialog-image alt=""><figcaption data-album-dialog-caption></figcaption></figure>
  </dialog>
</section>
