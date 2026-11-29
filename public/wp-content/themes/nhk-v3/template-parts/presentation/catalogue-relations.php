<?php
$groups = [];
foreach ($args['labels'] as $group => $label) {
    if (in_array($group, ['media', 'videos'], true)) continue;
    foreach ($args['sections'][$group] ?? [] as $item) {
        $url = nhk_v3_public_url($item['url'] ?? null);
        $title = trim((string) ($item['title'] ?? ''));
        if ($url === '' || $title === '') continue;
        $scope = ($item['origin']['kind'] ?? '') === 'DIRECT' ? 'Liên quan trực tiếp' : 'Tham khảo';
        $groups[$scope][$url] = [$group === 'models' ? 'Dòng máy' : $label, $title];
    }
}
if (!$groups) return;
?>
<section class="catalogue-relations">
  <h2>Tri thức liên quan</h2>
  <?php foreach (['Liên quan trực tiếp', 'Tham khảo'] as $scope): if (empty($groups[$scope])) continue; ?>
    <h3><?php echo esc_html($scope); ?></h3>
    <ul><?php foreach ($groups[$scope] as $url => [$label, $title]): ?>
      <li><a href="<?php echo esc_url($url); ?>"><span><?php echo esc_html($label); ?></span> <?php echo esc_html($title); ?></a></li>
    <?php endforeach; ?></ul>
  <?php endforeach; ?>
</section>
