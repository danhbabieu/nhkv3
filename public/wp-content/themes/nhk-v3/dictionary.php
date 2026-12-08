<?php
declare(strict_types=1);
if (!defined('ABSPATH')) exit;

$context = is_array($GLOBALS['nhk_core_dictionary_context'] ?? null) ? $GLOBALS['nhk_core_dictionary_context'] : [];
$mode = (string) ($context['mode'] ?? '');
$result = is_array($context['result'] ?? null) ? $context['result'] : [];
$presentation = is_array($result['presentation'] ?? null) ? $result['presentation'] : [];
$archiveStatus = (string) ($result['status'] ?? 'UNAVAILABLE');
$search = (string) ($result['query'] ?? '');
$activeInitial = (string) ($result['initial'] ?? '');
$topic = (string) ($result['topic'] ?? '');
$items = array_values(array_filter((array) ($result['items'] ?? []), static fn (mixed $item): bool =>
    is_array($item) && trim((string) ($item['title'] ?? '')) !== '' && nhk_v3_public_url($item['url'] ?? null) !== ''
));
$pagination = (array) ($result['pagination'] ?? []);
$total = $pagination['total_count'] ?? null;
$page = (int) ($pagination['page'] ?? 1);
$pageCount = (int) ($pagination['page_count'] ?? 0);
$alphabet = (array) ($result['alphabet'] ?? []);
$topics = (array) ($result['topics'] ?? []);
$suggestions = (array) ($result['suggestions'] ?? []);
$archiveUrl = home_url('/tu-dien/');
$browseUrl = static function (array $overrides = []) use ($archiveUrl, $search, $activeInitial, $topic): string {
    $filters = array_replace(['q' => $search, 'initial' => $activeInitial, 'topic' => $topic], $overrides);
    $filters = array_filter($filters, static fn (string $value): bool => $value !== '');

    return add_query_arg(array_map('rawurlencode', $filters), $archiveUrl);
};
$pageUrl = static fn (int $number): string => $browseUrl(['trang' => $number > 1 ? (string) $number : '']) . '#ket-qua-tu-dien';
$activeFilters = [];
foreach ($alphabet as $letter) {
    if ($activeInitial !== '' && ($letter['key'] ?? '') === $activeInitial) {
        $activeFilters['initial'] = match ($activeInitial) {
            '0–9' => 'Chữ số 0–9',
            '#' => 'Ký tự khác',
            default => 'Chữ ' . $letter['label'],
        };
        break;
    }
}
foreach ($topics as $group) {
    if ($topic !== '' && ($group['key'] ?? '') === $topic) {
        $activeFilters['topic'] = (string) $group['label'];
        break;
    }
}
$groups = [];
foreach ($items as $item) {
    $key = $search !== '' ? 'Kết quả tra cứu' : (string) ($item['initial'] ?? '#');
    $groups[$key][] = $item;
}

get_header();
?>
<main id="main-content" class="site-main nhk-dictionary">
    <div class="breadcrumbs" aria-label="Đường dẫn"><ol>
        <li><a href="<?php echo esc_url(home_url('/')); ?>">Trang chủ</a></li>
        <?php if ($mode === 'detail' && $presentation !== []): ?><li><a href="<?php echo esc_url(home_url('/tu-dien/')); ?>">Từ điển</a></li><li><span><?php echo esc_html((string) ($presentation['identity']['title'] ?? '')); ?></span></li>
        <?php else: ?><li><span>Từ điển</span></li><?php endif; ?>
    </ol></div>

<?php if ($mode === 'hub'): ?>
    <header class="archive-intro dictionary-intro">
        <h1>Từ điển đồng hồ cổ</h1>
        <p class="section-deck">Tra tên kỹ thuật, tên quốc tế và cách gọi của người sưu tầm.</p>
        <form class="dictionary-search" role="search" aria-label="Tìm thuật ngữ đồng hồ" method="get" action="<?php echo esc_url($archiveUrl); ?>">
            <label for="dictionary-search-input">Tìm trong từ điển</label>
            <div class="dictionary-search-row">
                <input id="dictionary-search-input" name="q" type="search" value="<?php echo esc_attr($search); ?>" placeholder="Ví dụ: bánh thoát, côn hoa thị">
                <button type="submit">Tra cứu</button>
            </div>
            <?php if (!in_array($archiveStatus, ['UNAVAILABLE', 'CONFLICT'], true)): ?>
                <?php if ($activeInitial !== ''): ?>
                    <input type="hidden" name="initial" value="<?php echo esc_attr($activeInitial); ?>">
                <?php endif; ?>
                <?php if ($topics !== []): ?>
                    <div class="dictionary-filters">
                        <div class="dictionary-filter">
                            <label for="dictionary-topic">Nhóm</label>
                            <select id="dictionary-topic" name="topic">
                                <option value="">Mọi nhóm</option>
                                <?php foreach ($topics as $group): ?>
                                    <option value="<?php echo esc_attr((string) $group['key']); ?>" <?php selected($topic, $group['key']); ?>><?php echo esc_html((string) $group['label']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button class="dictionary-apply-filters" type="submit">Áp dụng</button>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </form>

        <?php if ($alphabet !== [] && !in_array($archiveStatus, ['UNAVAILABLE', 'CONFLICT'], true)): ?>
            <details class="dictionary-letter-picker" open>
                <summary>Chọn chữ cái<?php if (isset($activeFilters['initial'])): ?> <span>· <?php echo esc_html($activeFilters['initial']); ?></span><?php endif; ?></summary>
                <nav aria-label="Duyệt theo chữ cái">
                    <ul class="dictionary-alphabet">
                        <?php foreach ($alphabet as $letter):
                            $key = (string) ($letter['key'] ?? '');
                            if ($key === '') continue;
                            $initial = $key === 'ALL' ? '' : $key;
                            $current = $initial === $activeInitial;
                            $label = (string) ($letter['label'] ?? $key);
                            $count = (int) ($letter['count'] ?? 0);
                            $accessibleLabel = match ($key) {
                                'ALL' => 'Tất cả chữ cái',
                                '0–9' => 'Chữ số 0–9',
                                '#' => 'Ký tự khác',
                                default => 'Chữ ' . $label,
                            };
                            ?>
                            <li<?php if ($key === 'ALL' || $key === '#'): ?> class="dictionary-letter-wide"<?php endif; ?>>
                                <?php if ($current): ?>
                                    <span aria-current="true" aria-label="<?php echo esc_attr($accessibleLabel); ?>"><?php echo esc_html($label); ?></span>
                                <?php elseif ($key === 'ALL' || ($letter['available'] ?? false)): ?>
                                    <a href="<?php echo esc_url($browseUrl(['initial' => $initial])); ?>" aria-label="<?php echo esc_attr($accessibleLabel . ($key === 'ALL' ? '' : ', ' . $count . ' mục')); ?>"><?php echo esc_html($label); ?></a>
                                <?php else: ?>
                                    <span class="dictionary-letter-empty" aria-label="<?php echo esc_attr($accessibleLabel . ', chưa có mục phù hợp'); ?>"><?php echo esc_html($label); ?></span>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </nav>
            </details>
        <?php endif; ?>
    </header>

    <?php if (in_array($archiveStatus, ['UNAVAILABLE', 'CONFLICT'], true)):
        $pageMissing = ($result['reason'] ?? '') === 'DICTIONARY_PAGE_OUT_OF_RANGE';
        ?>
        <div class="empty dictionary-empty" role="status">
            <h2><?php echo $pageMissing ? 'Trang này không còn trong kết quả' : ($archiveStatus === 'CONFLICT' ? 'Liên kết tra cứu đã thay đổi' : 'Từ điển tạm thời chưa khả dụng'); ?></h2>
            <?php if ($pageMissing): ?>
                <p><a href="<?php echo esc_url($browseUrl()); ?>">Về trang đầu của kết quả</a></p>
            <?php else: ?>
                <p><a href="<?php echo esc_url($archiveUrl); ?>">Về trang tra cứu từ điển</a></p>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="dictionary-browse-summary" id="ket-qua-tu-dien" tabindex="-1">
            <p>
                <?php if ($search !== ''): ?>Kết quả cho “<?php echo esc_html($search); ?>”<?php if ($total !== null): ?> · <?php echo esc_html((string) $total); ?> thuật ngữ<?php endif; ?>
                <?php elseif ($total !== null): ?><?php echo esc_html((string) $total); ?> thuật ngữ
                <?php else: ?>Danh sách thuật ngữ<?php endif; ?>
            </p>
            <?php if ($pageCount > 1): ?>
                <p class="dictionary-page-range"><?php echo esc_html(sprintf('Mục %d–%d trong %d', $pagination['first_item'], $pagination['last_item'], $total)); ?></p>
            <?php endif; ?>
            <?php if ($activeFilters !== []): ?>
                <ul class="dictionary-active-filters" aria-label="Bộ lọc đang áp dụng">
                    <?php foreach ($activeFilters as $filter => $label): ?>
                        <li><a href="<?php echo esc_url($browseUrl([$filter => ''])); ?>" aria-label="<?php echo esc_attr('Bỏ bộ lọc ' . $label); ?>">
                            <?php echo esc_html($label); ?> <span aria-hidden="true">×</span>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>

        <?php if ($groups === []): ?>
            <div class="empty dictionary-empty">
                <?php if ($search !== '' || $activeFilters !== []): ?>
                    <h2>Chưa có kết quả phù hợp</h2>
                    <p><?php echo $activeFilters !== [] ? 'Hãy bỏ bớt bộ lọc hoặc thử một cách gọi khác.' : 'Hãy thử một cách gọi khác.'; ?></p>
                    <?php if ($suggestions !== []): ?>
                        <ul aria-label="Gợi ý chính tả">
                            <?php foreach ($suggestions as $suggestion): $title = (string) $suggestion['title']; ?>
                                <li><a href="<?php echo esc_url($browseUrl(['q' => $title])); ?>"><?php echo esc_html($title); ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                <?php else: ?>
                    <h2>Từ điển đang được biên tập</h2>
                    <p>Chưa có thuật ngữ đã được phát hành công khai.</p>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="dictionary-groups">
                <?php foreach ($groups as $initial => $group):
                    $anchor = $search !== '' ? 'ket-qua-tra-cuu' : match ($initial) {
                        '0–9' => '0-9',
                        '#' => 'other',
                        default => mb_strtolower($initial, 'UTF-8'),
                    };
                    ?>
                    <section class="dictionary-group" id="<?php echo esc_attr('dictionary-' . $anchor); ?>">
                        <h2<?php if ($search !== ''): ?> class="screen-reader-text"<?php endif; ?>><?php echo esc_html($initial === '#' ? 'Khác' : (string) $initial); ?></h2>
                        <ul class="dictionary-grid">
                            <?php foreach ($group as $item):
                                $destination = ($item['destination_mode'] ?? '') === 'DELEGATED'
                                    ? nhk_v3_dictionary_destination_label((string) ($item['destination_type'] ?? ''))
                                    : '';
                                $description = trim((string) ($item['description'] ?? ''));
                                $senseCount = count((array) ($item['senses'] ?? []));
                                ?>
                                <li class="dictionary-card">
                                    <h3>
                                        <a href="<?php echo esc_url(nhk_v3_public_url($item['url'])); ?>"><?php echo esc_html((string) $item['title']); ?></a>
                                    </h3>
                                    <?php if ($destination !== ''): ?><p class="dictionary-result-meta"><?php echo esc_html($destination); ?></p><?php endif; ?>
                                    <?php if ($description !== ''): ?><p><?php echo esc_html(wp_trim_words($description, 24)); ?></p>
                                    <?php elseif ($senseCount > 1): ?><p><?php echo esc_html(sprintf('%d nghĩa', $senseCount)); ?></p><?php endif; ?>
                                    <?php if (!empty($item['matched_form'])): ?>
                                        <p class="dictionary-result-meta"><?php echo esc_html('Khớp cách gọi “' . $item['matched_form'] . '”'); ?></p>
                                    <?php elseif (($item['match_in_definition'] ?? false) === true): ?>
                                        <p class="dictionary-result-meta">Khớp trong phần giải nghĩa</p>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </section>
                <?php endforeach; ?>
            </div>
            <?php if ($pageCount > 1):
                $candidates = $pageCount <= 5 ? range(1, $pageCount) : [1, $page - 1, $page, $page + 1, $pageCount];
                if ($pageCount > 5 && $page <= 2) $candidates[] = 3;
                if ($pageCount > 5 && $page >= $pageCount - 1) $candidates[] = $pageCount - 2;
                $visiblePages = array_unique(array_filter($candidates, static fn (int $number): bool => $number >= 1 && $number <= $pageCount));
                sort($visiblePages, SORT_NUMERIC);
                ?>
                <nav class="dictionary-pagination" aria-label="Phân trang từ điển">
                    <?php if ($page > 1): ?><a class="dictionary-page-prev" href="<?php echo esc_url($pageUrl($page - 1)); ?>" rel="prev"><span aria-hidden="true">‹</span> Trước</a><?php endif; ?>
                    <p class="dictionary-page-position"><?php echo esc_html(sprintf('Trang %d/%d', $page, $pageCount)); ?></p>
                    <ul class="dictionary-page-numbers">
                        <?php $previous = 0; foreach ($visiblePages as $number): ?>
                            <?php if ($number > $previous + 1): ?><li class="dictionary-page-gap" aria-hidden="true">…</li><?php endif; ?>
                            <li>
                                <?php if ($number === $page): ?>
                                    <span aria-current="page" aria-label="<?php echo esc_attr('Trang ' . $number); ?>"><?php echo esc_html((string) $number); ?></span>
                                <?php else: ?>
                                    <a href="<?php echo esc_url($pageUrl($number)); ?>" aria-label="<?php echo esc_attr('Trang ' . $number); ?>"><?php echo esc_html((string) $number); ?></a>
                                <?php endif; ?>
                            </li>
                        <?php $previous = $number; endforeach; ?>
                    </ul>
                    <?php if ($page < $pageCount): ?><a class="dictionary-page-next" href="<?php echo esc_url($pageUrl($page + 1)); ?>" rel="next">Sau <span aria-hidden="true">›</span></a><?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
<?php elseif ($mode === 'detail' && $presentation !== []): ?>
    <?php get_template_part('template-parts/dictionary/dictionary-detail', null, ['packet' => $presentation]); ?>
<?php else: ?><div class="empty"><h1>Không thể tải từ điển</h1><p>Trang này hiện chưa sẵn sàng.</p></div><?php endif; ?>
</main>
<?php get_footer(); ?>
