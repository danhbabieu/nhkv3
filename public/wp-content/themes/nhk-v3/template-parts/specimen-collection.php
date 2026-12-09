<?php
$archive = (bool) ($args['archive'] ?? false);
$requested = $_GET['nhk_specimens'] ?? '1';
$step = is_scalar($requested) ? max(1, min(5, (int) $requested)) : 1;
$limit = $archive ? 24 : min(50, 12 * $step);
$page = $archive ? max(1, (int) ($args['page'] ?? 1)) : 1;
$catalogue = $archive
    ? $args['catalogue']
    : apply_filters('nhk_v3_specimen_catalogue', ['status' => 'unavailable'], $page, $limit, $_GET);
$selection = $catalogue['selection'] ?? ['clock_type' => [], 'brand' => [], 'order' => 'default'];
$items = $catalogue['items'] ?? [];
$hasFilter = !empty($selection['clock_type']) || !empty($selection['brand']) || trim((string) ($selection['nhk_entity_q'] ?? '')) !== '';
$groups = $catalogue['facets']['clock_type'] ?? [];
$archiveUrl = home_url('/hien-vat/');
$action = $archive ? $archiveUrl : home_url('/');
?>
<section id="hien-vat-suu-tam" class="specimen-collection" aria-labelledby="specimen-collection-title">
  <div class="section-head">
    <?php if ($archive): ?><h1 id="specimen-collection-title">Hiện vật sưu tầm</h1>
    <?php else: ?><h2 id="specimen-collection-title">Hiện vật sưu tầm</h2>
    <a href="<?php echo esc_url($archiveUrl); ?>">Xem tất cả hiện vật</a><?php endif; ?>
  </div>
  <?php if ($groups !== []): ?>
    <nav class="topic-cloud" aria-label="Khám phá theo loại đồng hồ">
      <?php foreach ($groups as $url => $name): ?>
        <a href="<?php echo esc_url(add_query_arg('clock_type', $url, $archiveUrl)); ?>"><?php echo esc_html($name); ?></a>
      <?php endforeach; ?>
    </nav>
  <?php endif; ?>
  <?php if ($archive && ($catalogue['status'] ?? '') === 'available'): ?>
    <form method="get" action="<?php echo esc_url($action . '#hien-vat-suu-tam'); ?>">
      <?php foreach (['clock_type' => 'Loại đồng hồ', 'brand' => 'Thương hiệu'] as $facet => $label): ?>
        <?php if (!empty($catalogue['facets'][$facet])): ?>
          <fieldset>
            <legend><?php echo esc_html($label); ?></legend>
            <?php foreach ($catalogue['facets'][$facet] as $path => $name): ?>
              <label><input type="checkbox" name="<?php echo esc_attr($facet); ?>[]" value="<?php echo esc_attr($path); ?>" <?php checked(in_array($path, $selection[$facet], true)); ?>> <?php echo esc_html($name); ?></label>
            <?php endforeach; ?>
          </fieldset>
        <?php endif; ?>
      <?php endforeach; ?>
      <label>Tìm hiện vật <input type="search" name="nhk_entity_q" value="<?php echo esc_attr($selection['nhk_entity_q'] ?? ''); ?>"></label>
      <label>Thứ tự
        <select name="order">
          <option value="default">Mới nhất</option>
          <option value="updated" <?php selected($selection['order'], 'updated'); ?>>Mới cập nhật</option>
        </select>
      </label>
      <button type="submit">Lọc hiện vật</button>
      <a href="<?php echo esc_url($action . '#hien-vat-suu-tam'); ?>">Xóa bộ lọc</a>
    </form>
  <?php endif; ?>
  <?php if (($catalogue['status'] ?? '') !== 'available'): ?>
    <p>Kho hiện vật tạm thời chưa thể tải.</p>
  <?php elseif ($items === []): ?>
    <p><?php echo $hasFilter ? 'Không tìm thấy hiện vật phù hợp.' : 'Chưa có hiện vật để trưng bày.'; ?></p>
  <?php else: ?>
    <div class="specimen-collection-grid">
      <?php foreach ($items as $item): ?>
        <?php
        $image = $item['media']['representative'] ?? [];
        $imageUrl = $image['thumbnail_url'] ?? $image['url'] ?? '';
        $name = (string) $item['name'];
        $summary = wp_trim_words((string) ($item['summary'] ?? ''), 25);
        $url = nhk_v3_public_url($item['url'] ?? null);
        ?>
        <article class="specimen-collection-card">
          <a href="<?php echo esc_url($url); ?>">
            <?php if ($imageUrl !== ''): ?>
              <img src="<?php echo esc_url($imageUrl); ?>" alt="" loading="lazy" decoding="async">
            <?php endif; ?>
            <?php if ($archive): ?><h2><?php echo esc_html($name); ?></h2><?php else: ?><h3><?php echo esc_html($name); ?></h3><?php endif; ?>
          </a>
          <?php if ($summary !== ''): ?><p><?php echo esc_html($summary); ?></p><?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
    <?php if (!$archive && $limit < min(50, (int) $catalogue['total'])): ?>
      <a href="<?php echo esc_url(add_query_arg($selection + ['nhk_specimens' => $step + 1], $action) . '#hien-vat-suu-tam'); ?>">Tải thêm hiện vật</a>
    <?php endif; ?>
    <?php if ($archive && ($page > 1 || $page * $limit < $catalogue['total'])): ?>
      <nav aria-label="Phân trang hiện vật">
        <?php foreach ([$page - 1 => 'Trang trước', $page + 1 => 'Trang sau'] as $target => $label): ?>
          <?php if ($target < 1 || ($target > $page && $page * $limit >= $catalogue['total'])) continue; ?>
          <?php $destination = $target === 1 ? $archiveUrl : home_url('/hien-vat/page/' . $target . '/'); ?>
          <a href="<?php echo esc_url(add_query_arg($selection, $destination)); ?>"><?php echo esc_html($label); ?></a>
        <?php endforeach; ?>
      </nav>
    <?php endif; ?>

  <?php endif; ?>
</section>
