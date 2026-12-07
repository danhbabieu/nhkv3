<?php
declare(strict_types=1);
if (!defined('ABSPATH')) exit;

$context = is_array($GLOBALS['nhk_core_dictionary_context'] ?? null) ? $GLOBALS['nhk_core_dictionary_context'] : [];
$mode = (string) ($context['mode'] ?? '');
$result = is_array($context['result'] ?? null) ? $context['result'] : [];
$presentation = is_array($result['presentation'] ?? null) ? $result['presentation'] : [];
$archiveStatus = (string) ($result['status'] ?? 'UNAVAILABLE');
$search = trim((string) ($result['query'] ?? ''));
$activeInitial = trim((string) ($result['initial'] ?? ''));
$items = array_values(array_filter((array) ($result['items'] ?? []), static fn (mixed $item): bool => is_array($item) && trim((string) ($item['title'] ?? '')) !== '' && trim((string) ($item['url'] ?? '')) !== ''));
$pagination = is_array($result['pagination'] ?? null) ? $result['pagination'] : [];
$total = isset($pagination['total_count']) && $pagination['total_count'] !== null ? (int) $pagination['total_count'] : null;
$alphabet = array_values(array_filter((array) ($result['alphabet'] ?? []), static fn (mixed $bucket): bool => is_array($bucket) && trim((string) ($bucket['key'] ?? '')) !== ''));
$topic = (string) ($result['topic'] ?? '');
$topics = (array) ($result['topics'] ?? []);
$suggestions = (array) ($result['suggestions'] ?? []);
$groups = [];
if ($search !== '' && $items !== []) $groups['results'] = $items;
else foreach ($items as $item) $groups[(string) ($item['initial'] ?? '#')][] = $item;

get_header();
?>
<main id="main-content" class="site-main nhk-dictionary">
    <div class="breadcrumbs" aria-label="Đường dẫn"><ol>
        <li><a href="<?php echo esc_url(home_url('/')); ?>">Trang chủ</a></li>
        <?php if ($mode === 'detail' && $presentation !== []): ?><li><a href="<?php echo esc_url(home_url('/tu-dien/')); ?>">Từ điển</a></li><li><span><?php echo esc_html((string) ($presentation['identity']['title'] ?? '')); ?></span></li>
        <?php else: ?><li><span>Từ điển</span></li><?php endif; ?>
    </ol></div>

<?php if ($mode === 'hub'): ?>
    <header class="archive-intro"><h1>Từ điển đồng hồ cổ</h1><p class="section-deck">Tra cứu thuật ngữ kỹ thuật, tên gọi quốc tế và cách gọi trong giới sưu tầm đồng hồ.</p>
        <form class="dictionary-search" role="search" aria-label="Tìm thuật ngữ đồng hồ" method="get" action="<?php echo esc_url(home_url('/tu-dien/')); ?>"><label for="dictionary-search-input">Tìm trong từ điển</label><div><input id="dictionary-search-input" name="q" type="search" value="<?php echo esc_attr($search); ?>" placeholder="Tìm thuật ngữ..."><button type="submit">Tra cứu</button></div><?php if ($topic !== ''): ?><input type="hidden" name="topic" value="<?php echo esc_attr($topic); ?>"><?php endif; ?></form>
    </header>
    <?php if (in_array($archiveStatus, ['UNAVAILABLE', 'CONFLICT'], true)): ?>
        <div class="empty dictionary-empty" role="status">
            <h2><?php echo $archiveStatus === 'CONFLICT' ? 'Liên kết tra cứu đã thay đổi' : 'Từ điển tạm thời chưa khả dụng'; ?></h2>
            <p><a href="<?php echo esc_url(home_url('/tu-dien/')); ?>">Về trang tra cứu từ điển</a></p>
        </div>
    <?php else: ?>
    <div class="dictionary-browse-summary" role="status" aria-live="polite">
        <?php if ($search !== ''): ?><p>Kết quả cho “<?php echo esc_html($search); ?>”<?php if ($total !== null): ?> · <?php echo esc_html((string) $total); ?> thuật ngữ<?php endif; ?></p>
        <?php elseif ($activeInitial !== '' && $total !== null): ?><p><?php echo esc_html((string) $total); ?> thuật ngữ bắt đầu bằng <?php echo esc_html($activeInitial); ?></p>
        <?php elseif ($total !== null): ?><p><?php echo esc_html((string) $total); ?> thuật ngữ</p><?php else: ?><p>Danh sách thuật ngữ</p><?php endif; ?>
    </div>
    <?php if ($topics !== []): ?>
        <nav class="topic-cloud" aria-label="Nhóm chuyên ngành">
            <?php foreach (array_merge([['key' => '', 'label' => 'Mọi nhóm']], $topics) as $group):
                $groupKey = (string) $group['key'];
                $groupUrl = add_query_arg(['topic' => $groupKey !== '' ? $groupKey : false, 'q' => $search !== '' ? rawurlencode($search) : false], home_url('/tu-dien/'));
                ?>
                <a href="<?php echo esc_url($groupUrl); ?>"<?php if ($groupKey === $topic): ?> aria-current="true"<?php endif; ?>><?php echo esc_html((string) $group['label']); ?></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
    <nav class="dictionary-alphabet" aria-label="Tra cứu theo chữ cái">
        <?php foreach ($alphabet as $bucket): $key = (string) ($bucket['key'] ?? ''); $label = (string) ($bucket['label'] ?? $key); $count = (int) ($bucket['count'] ?? 0); $available = (bool) ($bucket['available'] ?? false); $active = ($activeInitial === '' && $key === 'ALL') || ($activeInitial !== '' && $key === $activeInitial); $href = add_query_arg(['initial' => $key === 'ALL' ? false : rawurlencode($key), 'q' => $search === '' ? false : rawurlencode($search), 'topic' => $topic !== '' ? $topic : false], home_url('/tu-dien/')); ?>
            <?php if (!$available && !$active): ?><span class="is-disabled" aria-disabled="true" title="Chưa có thuật ngữ"><?php echo esc_html($label); ?></span>
            <?php else: ?><a href="<?php echo esc_url((string) $href); ?>"<?php if ($active): ?> aria-current="true" class="is-active"<?php endif; ?>><?php echo esc_html($label); ?><?php if ($count > 0): ?><small><?php echo esc_html((string) $count); ?></small><?php endif; ?></a><?php endif; ?>
        <?php endforeach; ?>
    </nav>
    <?php if ($items === []): ?><div class="empty dictionary-empty"><h2><?php echo $search !== '' || $activeInitial !== '' || $topic !== '' ? 'Chưa có kết quả phù hợp' : 'Từ điển đang được biên tập'; ?></h2><p><?php echo $search !== '' ? 'Hãy thử một cách gọi khác.' : 'Chưa có thuật ngữ đã được phát hành công khai.'; ?></p>
        <?php if ($suggestions !== []): ?><ul aria-label="Gợi ý chính tả"><?php foreach ($suggestions as $suggestion): $title = (string) $suggestion['title']; ?>
            <li><a href="<?php echo esc_url(add_query_arg(['q' => rawurlencode($title), 'topic' => $topic !== '' ? $topic : false], home_url('/tu-dien/'))); ?>"><?php echo esc_html($title); ?></a></li>
        <?php endforeach; ?></ul><?php endif; ?>
    </div>
    <?php else: ?><div class="dictionary-groups"><?php foreach ($groups as $initial => $group): ?><section id="dictionary-<?php echo esc_attr(match ($initial) { '0–9' => '0-9', '#' => 'other', default => mb_strtolower($initial, 'UTF-8') }); ?>" class="dictionary-group"><div class="section-head"><div><h2><?php echo esc_html((string) ($search === '' ? $initial : 'Thuật ngữ phù hợp')); ?></h2></div></div><div class="dictionary-grid"><?php foreach ($group as $item): ?><article class="dictionary-card"><div class="dictionary-card-body"><h3><a href="<?php echo esc_url(nhk_v3_public_url($item['url'] ?? null)); ?>"><?php echo esc_html((string) $item['title']); ?></a></h3><?php if (trim((string) ($item['description'] ?? '')) !== ''): ?><p><?php echo esc_html(wp_trim_words((string) $item['description'], 24)); ?></p><?php endif; ?></div></article><?php endforeach; ?></div></section><?php endforeach; ?></div>
        <?php if (($pagination['has_next'] ?? false) && trim((string) ($pagination['next_cursor'] ?? '')) !== ''): ?><nav class="dictionary-pagination" aria-label="Phân trang từ điển"><a href="<?php echo esc_url((string) add_query_arg(array_filter(['q' => rawurlencode($search), 'topic' => $topic, 'initial' => $activeInitial !== '' ? rawurlencode($activeInitial) : null, 'cursor' => (string) $pagination['next_cursor']]), home_url('/tu-dien/'))); ?>">Trang sau <span aria-hidden="true">→</span></a></nav><?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>
<?php elseif ($mode === 'detail' && $presentation !== []): ?>
    <?php get_template_part('template-parts/dictionary/dictionary-detail', null, ['packet' => $presentation]); ?>
<?php else: ?><div class="empty"><h1>Không thể tải từ điển</h1><p>Trang này hiện chưa sẵn sàng.</p></div><?php endif; ?>
</main>
<?php get_footer(); ?>
