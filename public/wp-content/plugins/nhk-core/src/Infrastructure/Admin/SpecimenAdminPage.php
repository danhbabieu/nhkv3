<?php
declare(strict_types=1);

namespace NHK\Core\Infrastructure\Admin;

use NHK\Core\Application\Authority\SpecimenAdminWorkflow;
use NHK\Core\Application\Governance\ProductionSpecimenCreation;
use NHK\Core\Application\Mcp\McpDocumentationRegistry;
use NHK\Core\Application\Runtime\SemanticWritePolicyResolver;
use NHK\Core\Domain\Authority\AuthorityEntity;
use NHK\Core\Domain\Governance\ProposalState;
use NHK\Core\Infrastructure\Capture\WpdbCaptureRepository;
use NHK\Core\Infrastructure\Demo\StagingReleasePolicy;
use NHK\Core\Infrastructure\Governance\{WpdbApplyAttemptRepository, WpdbProposalRepository};
use NHK\Core\Infrastructure\Media\WpdbMediaUsageRepository;
use NHK\Core\Domain\Media\MediaUsage;
use NHK\Core\Infrastructure\Authority\WpdbAuthorityRepository;
use NHK\Core\Shared\Migration\MigrationStatus;
use NHK\Core\Shared\StagingRuntimeIdentityPolicy;
use NHK\Core\Shared\Uuid\UuidCodec;

final class SpecimenAdminPage
{
    private const SLUG = 'nhk-v3-specimens';
    private const CAPABILITY = 'nhk_ingest_articles';
    private const AUTHORITY_ACTIONS = ['plan-create', 'plan-edit', 'submit-plan', 'save-contact'];

    private static ?string $authorityFailure = null;
    private static bool $reloadCurrentSpecimen = false;

    public static function registerMenu(): void
    {
        $hook = add_submenu_page('nhk-v3', 'Hiện vật sưu tầm', 'Hiện vật sưu tầm', self::CAPABILITY, self::SLUG, [self::class, 'render']);
        if (is_string($hook)) add_action('load-' . $hook, [self::class, 'handleAuthority']);
    }

    public static function handleAuthority(): void
    {
        $action = self::input($_POST, 'operation');
        if (!in_array($action, self::AUTHORITY_ACTIONS, true)) return;
        if (!current_user_can(self::CAPABILITY)) wp_die('Bạn không có quyền quản lý hồ sơ hiện vật.');
        check_admin_referer(self::SLUG);
        try {
            if ($action === 'save-contact') {
                self::saveContact();
                return;
            }
            if (!self::writeAvailable() || ($action === 'plan-edit' && !self::stagingReady())) {
                throw new \RuntimeException('SPECIMEN_WRITE_UNAVAILABLE');
            }
            $workflow = self::workflow(new WpdbAuthorityRepository());
            $actor = (int) get_current_user_id();
            if ($action === 'submit-plan') {
                if (!current_user_can('nhk_submit_proposals') || !current_user_can('nhk_approve_proposals')) {
                    throw new \RuntimeException('SPECIMEN_APPROVAL_DENIED');
                }
                $id = self::input($_POST, 'review_id');
                $revision = (int) self::input($_POST, 'revision');
                $fingerprint = self::input($_POST, 'fingerprint');
                if (!wp_verify_nonce(self::input($_POST, 'nhk_specimen_plan_nonce'), self::planNonce($id, $revision, $fingerprint))) {
                    throw new \RuntimeException('SPECIMEN_PLAN_STALE');
                }
                $submit = static fn () => $workflow->submit($id, $actor, $revision, $fingerprint, self::checkpoint());
                if (ProductionSpecimenCreation::available()) self::submitProduction($submit);
                else $submit();
            } else {
                $editing = $action === 'plan-edit';
                $id = $workflow->plan(
                    $actor, sanitize_text_field(self::input($_POST, 'name')), self::submittedFields(!$editing), self::checkpoint(),
                    $editing ? self::input($_POST, 'specimen_id') : null,
                    $editing ? (int) self::input($_POST, 'specimen_revision') : null,
                );
            }
            if (wp_safe_redirect(self::pageUrl(['review' => $id]))) exit;
        } catch (\Throwable $error) {
            self::$authorityFailure = self::message($error);
            self::$reloadCurrentSpecimen = $error->getMessage() === 'SPECIMEN_REVISION_CHANGED';
        }
    }

    private static function workflow(WpdbAuthorityRepository $repository): SpecimenAdminWorkflow
    {
        global $wpdb;
        return new SpecimenAdminWorkflow(
            $repository, new WpdbCaptureRepository($wpdb),
            static function (array $packet): array {
                $dispatch = static fn (array $input): array => self::call('capture-ingest', $input);
                return ProductionSpecimenCreation::available() ? ProductionSpecimenCreation::dispatch($packet, $dispatch) : $dispatch($packet);
            },
            self::writeAvailable(...),
            self::recoverAppliedCreation(...),
        );
    }

    public static function render(): void
    {
        if (!current_user_can(self::CAPABILITY)) wp_die('Bạn không có quyền quản lý hồ sơ hiện vật.');

        global $wpdb;
        $repository = new WpdbAuthorityRepository();
        $workflow = self::workflow($repository);
        $actor = (int) get_current_user_id();
        $authorityReady = (new MigrationStatus())->authorityStorageReady();
        $captureId = self::input($_POST, 'capture_id');
        $specimenId = self::input($_POST, 'specimen_id') ?: self::input($_GET, 'specimen_id');
        $reviewId = self::input($_GET, 'review') ?: self::input($_POST, 'review_id');
        $review = [];
        $failure = self::$authorityFailure !== null;
        $operation = self::input($_POST, 'operation');
        $capture = [];
        $plan = [];
        $notice = self::$authorityFailure ?? '';
        if ($operation !== '' && !in_array($operation, self::AUTHORITY_ACTIONS, true)) {
            check_admin_referer(self::SLUG);
            try {
                if (!UuidCodec::isValid($captureId)) throw new \InvalidArgumentException('CAPTURE_ID_REQUIRED');
                $capture = self::call('capture-get', ['id' => $captureId]);
                if (($capture['status'] ?? '') !== 'found') throw new \RuntimeException('CAPTURE_NOT_FOUND');
                if ($operation === 'plan') {
                    if (!self::stagingReady()) throw new \RuntimeException('SPECIMEN_WRITE_UNAVAILABLE');
                    $revision = (int) self::input($_POST, 'revision');
                    if ($revision !== (int) $capture['revision']) throw new \RuntimeException('CAPTURE_REVISION_CHANGED');
                    $operations = self::mediaOperations($capture, (array) ($_POST['images'] ?? []));
                    if ($operations === []) throw new \InvalidArgumentException('Chọn ít nhất một ảnh cần bổ sung.');

                    $plan = self::call('capture-supplemental-plan', [
                        'capture_id' => $captureId,
                        'expected_revision' => $revision,
                        'idempotency_key' => 'admin-specimen-' . hash('sha256', (string) wp_json_encode([$captureId, $revision, $operations])),
                        'operations' => $operations,
                        'documentation_checkpoint' => self::checkpoint(),
                    ]);
                    $notice = 'Đã lập kế hoạch để duyệt.';
                } elseif (in_array($operation, ['approve', 'apply'], true)) {
                    self::advance($captureId, $capture, $operation);
                    $capture = self::call('capture-get', ['id' => $captureId]);
                    $notice = $operation === 'approve' ? 'Đã ghi nhận phê duyệt.' : 'Đã chạy áp dụng. Kiểm tra kết quả từng thay đổi bên dưới.';
                } elseif ($operation !== 'read') {
                    throw new \InvalidArgumentException('ADMIN_OPERATION_UNKNOWN');
                }
            } catch (\Throwable $error) {
                $failure = true;
                $notice = self::message($error);
            }
        }

        if ($reviewId !== '') {
            try {
                $review = $workflow->review($reviewId, $actor);
                $specimenId = (string) ($review['target_id'] ?? '');
            } catch (\Throwable $error) {
                $failure = true;
                $notice = self::message($error);
            }
        }
        $specimenId = $specimenId !== '' ? $specimenId : self::specimenId($capture);

        echo '<div class="wrap"><h1>Hiện vật sưu tầm</h1>';
        if ($notice !== '') echo '<div class="notice ' . ($failure ? 'notice-error' : 'notice-info') . '"><p role="status">' . esc_html($notice) . '</p></div>';
        if (!$authorityReady) {
            echo '<div class="notice notice-error"><p>Kho hiện vật chưa sẵn sàng.</p></div></div>';
            return;
        }
        if ($review !== []) {
            self::renderAuthorityReview($review, $repository);
        } elseif ($specimenId !== '') {
            $entity = UuidCodec::isValid($specimenId) ? $repository->findByCanonicalId($specimenId) : null;
            if ($entity?->entityType === 'specimen' && $entity->active()) self::renderDetails($entity);
            else echo '<div class="notice notice-warning"><p>Không tìm thấy hiện vật đang hoạt động.</p></div>';
        } elseif (self::input($_GET, 'view') === 'create' || ($operation === 'plan-create' && $failure)) {
            if (self::writeAvailable()) self::renderFields();
            else echo '<p>Môi trường này chưa bật luồng tạo hiện vật.</p>';
        } else {
            self::renderInventory($repository);
            self::renderContactSettings();
        }

        if (self::stagingReady() || $captureId !== '') {
            echo '<details' . ($captureId !== '' ? ' open' : '') . '><summary>Ảnh từ hồ sơ tiếp nhận</summary>';
            self::openForm('read', $captureId);
            echo '<p><label for="nhk-capture-id">Mã hồ sơ tiếp nhận</label> ';
            echo '<input class="regular-text" id="nhk-capture-id" name="capture_id" required value="' . esc_attr($captureId) . '"></p>';
            submit_button('Mở hồ sơ', 'secondary');
            echo '</form>';
            if (self::specimenId($capture) !== '') {
                $plan = $plan ?: (array) ($capture['supplemental_plan'] ?? []);
                if ($plan !== []) self::renderPlan($captureId, $capture, $plan);
                if (self::stagingReady() && !in_array($plan['status'] ?? '', ['READY_FOR_OWNER_APPROVAL', 'OWNER_CONFIRMED', 'APPLYING', 'PARTIAL'], true)) {
                    self::renderImages($captureId, $capture);
                }
            }
            echo '</details>';
        }
        echo '</div>';
    }

    private static function renderInventory(WpdbAuthorityRepository $repository): void
    {
        global $wpdb;
        $query = sanitize_text_field(self::input($_GET, 'specimen_search'));
        $after = self::input($_GET, 'after');
        if ($after !== '' && !UuidCodec::isValid($after)) $after = '';
        if ($query === '') {
            $page = $repository->pageByType('specimen', 25, $after ?: null);
        } else {
            $matches = array_filter($repository->listByType('specimen'), static fn (AuthorityEntity $entity): bool =>
                mb_stripos($entity->canonicalName, $query, 0, 'UTF-8') !== false
                || mb_stripos((string) ($entity->payload['serial_number'] ?? ''), $query, 0, 'UTF-8') !== false);
            usort($matches, static fn (AuthorityEntity $left, AuthorityEntity $right): int => strcmp($left->canonicalId, $right->canonicalId));
            $matches = array_values(array_filter($matches, static fn (AuthorityEntity $entity): bool => strcmp($entity->canonicalId, $after) > 0));
            $page = ['items' => array_slice($matches, 0, 25), 'next_cursor' => isset($matches[25]) ? $matches[24]->canonicalId : null];
        }
        if ($wpdb->last_error !== '') {
            echo '<p role="alert">Chưa thể tải danh sách hiện vật.</p>';
            return;
        }
        if (self::writeAvailable()) echo '<p><a class="button button-primary" href="' . esc_url(self::pageUrl(['view' => 'create'])) . '">Tạo hiện vật</a></p>';
        else echo '<p>Tài khoản này chưa có quyền tạo hiện vật ở đây.</p>';
        echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr(self::SLUG) . '">';
        echo '<label for="nhk-specimen-search">Tìm hiện vật theo tên</label> ';
        echo '<input type="search" id="nhk-specimen-search" name="specimen_search" value="' . esc_attr($query) . '"> ';
        submit_button('Tìm hiện vật', 'secondary', 'submit', false);
        echo '</form>';
        if ($page['items'] === []) {
            echo '<p>Không có hiện vật phù hợp.</p>';
            return;
        }
        try {
            $ids = array_map(static fn (AuthorityEntity $item): string => $item->canonicalId, $page['items']);
            $images = apply_filters('nhk_v3_specimen_admin_thumbnails', [], $ids);
        } catch (\RuntimeException) {
            $images = [];
            echo '<p role="status">Chưa tải được ảnh đại diện.</p>';
        }
        echo '<table class="widefat striped nhk-specimen-list"><thead><tr><th scope="col">Ảnh</th><th scope="col">Hiện vật</th></tr></thead><tbody>';
        foreach ($page['items'] as $entity) {
            $image = $images[$entity->canonicalId]['representative'] ?? [];
            $photo = $image['thumbnail_url'] ?? $image['url'] ?? '';
            echo '<tr><td class="nhk-specimen-list-photo">';
            if ($photo !== '') echo '<img src="' . esc_url($photo) . '" alt="" width="64" height="52" loading="lazy">';
            echo '</td><th scope="row"><a href="' . esc_url(self::pageUrl(['specimen_id' => $entity->canonicalId])) . '">' . esc_html($entity->canonicalName) . '</a></th></tr>';
        }
        echo '</tbody></table>';
        if ($after !== '') echo '<p><a href="' . esc_url(self::pageUrl(['specimen_search' => $query])) . '">Về đầu danh sách</a></p>';
        if ($page['next_cursor'] !== null) echo '<p><a href="' . esc_url(self::pageUrl(['specimen_search' => $query, 'after' => $page['next_cursor']])) . '">Xem thêm hiện vật</a></p>';
    }

    private static function renderDetails(AuthorityEntity $entity): void
    {
        echo '<p><a href="' . esc_url(self::pageUrl()) . '">Về danh sách hiện vật</a></p>';
        echo '<h2>' . esc_html($entity->canonicalName) . '</h2>';
        $request = new \WP_REST_Request('GET', '/nhk/v1/entity/specimen/' . $entity->stableKey);
        $response = rest_do_request($request);
        $data = $response->get_data();
        $url = $response->is_error() || !is_array($data) ? '' : (string) ($data['url'] ?? '');
        if (str_starts_with($url, '/hien-vat/')) echo '<p><a href="' . esc_url(home_url($url)) . '">Xem hiện vật trên web</a></p>';
        else echo '<p>Chưa xác minh được đường dẫn công khai của hiện vật.</p>';
        if (self::stagingReady() && self::writeAvailable()) self::renderFields($entity);
        else {
            $notes = (string) ($entity->payload['notes'] ?? '');
            if ($notes !== '') echo '<p>' . esc_html($notes) . '</p>';
            $technical = ['Số sê-ri' => $entity->payload['serial_number'] ?? '', ...array_intersect_key((array) ($entity->payload['technical_observations'] ?? []), array_flip(SpecimenAdminWorkflow::OBSERVATIONS))];
            $technical = array_filter($technical, static fn (mixed $value): bool => is_string($value) && $value !== '');
            if ($technical !== []) {
                echo '<details><summary>Thông tin kỹ thuật</summary><dl>';
                foreach ($technical as $label => $value) echo '<dt>' . esc_html($label) . '</dt><dd>' . esc_html($value) . '</dd>';
                echo '</dl></details>';
            }
        }
        self::renderAttachments($entity, is_array($data) && !$response->is_error() ? $data : []);
    }

    private static function renderContactSettings(): void
    {
        if (!current_user_can('manage_options')) return;
        echo '<details><summary>Kênh liên hệ</summary>';
        if (self::input($_GET, 'contact') === 'saved') echo '<p role="status">Đã lưu kênh liên hệ.</p>';
        self::openForm('save-contact', '');
        echo '<p><label for="nhk-specimen-contact">Đường dẫn nút “Hỏi về món này”</label><br>' .
            '<input class="large-text" type="url" id="nhk-specimen-contact" name="contact_url" maxlength="2048" ' .
            'value="' . esc_attr((string) get_option('nhk_specimen_contact_url', '')) . '"></p>';
        submit_button('Lưu kênh liên hệ', 'secondary');
        echo '</form></details>';
    }

    private static function saveContact(): void
    {
        if (!current_user_can('manage_options')) throw new \RuntimeException('SPECIMEN_APPROVAL_DENIED');
        $raw = self::input($_POST, 'contact_url');
        $url = esc_url_raw($raw, ['https']);
        if ($raw !== '' && (!str_starts_with($url, 'https://') || wp_parse_url($url, PHP_URL_HOST) === null
            || wp_parse_url($url, PHP_URL_USER) !== null || strlen($url) > 2048)) {
            throw new \InvalidArgumentException('SPECIMEN_CONTACT_INVALID');
        }
        update_option('nhk_specimen_contact_url', $url, false);
        if ((string) get_option('nhk_specimen_contact_url', '') !== $url) {
            throw new \RuntimeException('SPECIMEN_CONTACT_NOT_SAVED');
        }
        if (wp_safe_redirect(self::pageUrl(['contact' => 'saved']))) exit;
    }

    private static function renderAttachments(AuthorityEntity $entity, array $detail): void
    {
        $canPropose = current_user_can('nhk_internal_content_operations') && current_user_can('nhk_create_proposals') && current_user_can('nhk_view_governance');
        global $wpdb;
        $covers = array_values(array_filter((new WpdbMediaUsageRepository($wpdb))->listByEndpoint('specimen', $entity->canonicalId),
            static fn (MediaUsage $usage): bool => $usage->role === 'representative' && $usage->activeSlot !== 'retired'));
        $coverReady = $wpdb->last_error === '' && count($covers) <= 1;
        $cover = $coverReady ? ($covers[0] ?? null) : null;
        echo '<section class="nhk-specimen-editor" data-nhk-specimen-editor data-specimen-id="' . esc_attr($entity->canonicalId) .
            '" data-specimen-name="' . esc_attr($entity->canonicalName) . '" data-specimen-revision="' . esc_attr((string) $entity->revision) .
            '" data-cover-usage="' . esc_attr($cover?->usageId ?? '') . '" data-cover-revision="' . esc_attr((string) ($cover?->revision ?? 0)) .
            '" data-cover-media="' . esc_attr($cover?->mediaId ?? '') . '" data-cover-placement="' . esc_attr($cover?->placementKey ?? '') . '" data-queue-url="' .
            esc_url(add_query_arg('page', 'nhk-v3-governance', admin_url('admin.php'))) . '">';
        echo '<h3>Ảnh và video</h3>';
        $media = (array) ($detail['media'] ?? []);
        $pictures = array_merge([$media['representative'] ?? null], (array) ($media['gallery'] ?? []));
        $seen = [];
        foreach ($pictures as $image) {
            $photo = $image['thumbnail_url'] ?? $image['url'] ?? '';
            if ($photo === '' || isset($seen[$photo])) continue;
            $seen[$photo] = true;
            echo '<img class="nhk-specimen-editor-photo" src="' . esc_url($photo) . '" alt="' . esc_attr($image['alt'] ?? '') . '" width="96" height="76" loading="lazy">';
        }
        if ($canPropose && current_user_can('upload_files')) {
            echo '<form data-specimen-upload><label for="nhk-specimen-files">Tải ảnh lên</label> ' .
                '<input type="file" id="nhk-specimen-files" name="files[]" accept="image/jpeg,image/png,image/gif,image/webp" multiple required> ' .
                '<button class="button">Tải ảnh</button></form>';
            self::renderAttachmentPicker('media', 'Tìm ảnh trong thư viện', 'Chọn ảnh', $coverReady);
            if (!$coverReady) echo '<p role="status">Cần đối chiếu ảnh đại diện hiện tại trước khi thay.</p>';
        }
        if ($canPropose) self::renderAttachmentPicker('video', 'Tìm video theo tên hoặc mã YouTube', 'Chọn video');
        echo '<p data-specimen-result role="status"></p><ul data-specimen-receipts></ul>';

        $links = [];
        foreach (['brand', 'model', 'variant'] as $kind) {
            $item = $detail['identity'][$kind] ?? [];
            if (!empty($item['name']) && !empty($item['url'])) $links[$item['url']] = $item['name'];
        }
        if ($links !== []) {
            echo '<h3>Đồng hồ liên quan</h3><ul>';
            foreach ($links as $url => $name) echo '<li><a href="' . esc_url(home_url($url)) . '">' . esc_html($name) . '</a></li>';
            echo '</ul>';
        }
        echo '</section>';
    }

    private static function renderAttachmentPicker(string $type, string $label, string $selection, bool $coverReady = false): void
    {
        $prefix = 'nhk-specimen-' . $type;
        echo '<form data-specimen-search="' . esc_attr($type) . '"><label for="' . esc_attr($prefix . '-query') . '">' .
            esc_html($label) . '</label> <input type="search" name="query" id="' . esc_attr($prefix . '-query') .
            '" minlength="2" maxlength="120" required> <button class="button">Tìm</button></form>';
        echo '<form data-specimen-bind="' . esc_attr($type) . '" hidden><label for="' . esc_attr($prefix . '-selection') . '">' .
            esc_html($selection) . '</label> <select name="entity" id="' . esc_attr($prefix . '-selection') . '" required></select> ';
        if ($type === 'media') {
            echo '<label for="nhk-specimen-photo-role">Dùng làm</label> <select id="nhk-specimen-photo-role" name="role">' .
                '<option value="gallery">Ảnh trong bộ</option>';
            if ($coverReady) echo '<option value="representative">Ảnh đại diện</option>';
            echo '</select> ';
        }
        echo '<button class="button">' . ($type === 'media' ? 'Gửi gắn ảnh' : 'Gửi gắn video') . '</button></form>';
    }

    private static function renderFields(?AuthorityEntity $entity = null): void
    {
        echo '<h2>' . ($entity === null ? 'Tạo hiện vật' : 'Chỉnh sửa thông tin') . '</h2>';
        self::openForm($entity === null ? 'plan-create' : 'plan-edit', '');
        if ($entity === null) {
            self::textField('name', 'Tên hiện vật', self::input($_POST, 'name'), true);
        } else {
            echo '<input type="hidden" name="specimen_id" value="' . esc_attr($entity->canonicalId) . '">' .
                '<input type="hidden" name="specimen_revision" value="' . esc_attr((string) $entity->revision) . '">';
        }
        $submitted = self::$reloadCurrentSpecimen ? [] : $_POST;
        $notes = is_string($submitted['notes'] ?? null) ? self::input($submitted, 'notes') : (string) ($entity?->payload['notes'] ?? '');
        echo '<p><label for="nhk-specimen-notes">Giới thiệu hiện vật</label></p>';
        echo '<textarea id="nhk-specimen-notes" name="notes" maxlength="10000" class="large-text" rows="6">' . esc_textarea($notes) . '</textarea>';
        if ($entity === null) echo '<p>Ảnh và video có thể bổ sung sau khi tạo hiện vật.</p>';
        $technicalOpen = array_filter(array_intersect_key($submitted, array_flip(['serial_number', ...array_keys(SpecimenAdminWorkflow::OBSERVATIONS)])), static fn (mixed $value): bool => is_string($value) && $value !== '') !== [];
        echo '<details' . ($technicalOpen ? ' open' : '') . '><summary>Thông tin kỹ thuật (tùy chọn)</summary>';
        if ($entity === null) self::textField('serial_number', 'Số sê-ri', self::input($submitted, 'serial_number'));
        $observations = $entity?->payload['technical_observations'] ?? [];
        if (is_array($observations)) {
            foreach (SpecimenAdminWorkflow::OBSERVATIONS as $key => $label) {
                $value = $observations[$label] ?? '';
                if (!is_string($value)) continue;
                self::textField($key, $label, is_string($submitted[$key] ?? null) ? self::input($submitted, $key) : $value);
            }
        } else {
            echo '<p>Dữ liệu kỹ thuật cũ cần được đối chiếu trước khi sửa.</p>';
        }
        echo '</details>';
        submit_button($entity === null ? 'Xem lại trước khi tạo' : 'Xem lại thay đổi');
        echo '</form>';
    }

    private static function textField(string $name, string $label, string $value, bool $required = false): void
    {
        $fieldId = 'nhk-specimen-' . $name;
        echo '<p><label for="' . esc_attr($fieldId) . '">' . esc_html($label) . '</label><br>';
        echo '<input class="regular-text" maxlength="500" id="' . esc_attr($fieldId) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '"' . ($required ? ' required' : '') . '></p>';
    }

    private static function submittedFields(bool $creating): array
    {
        $fields = [];
        foreach (['notes', ...array_keys(SpecimenAdminWorkflow::OBSERVATIONS), ...($creating ? ['serial_number'] : [])] as $field) {
            if (!array_key_exists($field, $_POST)) continue;
            if (!is_string($_POST[$field])) throw new \InvalidArgumentException('SPECIMEN_FIELDS_INVALID');
            $value = self::input($_POST, $field);
            $fields[$field] = $field === 'notes' ? sanitize_textarea_field($value) : sanitize_text_field($value);
        }
        if (!isset($fields['notes'])) throw new \InvalidArgumentException('SPECIMEN_FIELDS_INVALID');
        return $fields;
    }

    private static function pageUrl(array $args = []): string
    {
        return add_query_arg(['page' => self::SLUG] + $args, admin_url('admin.php'));
    }

    private static function renderAuthorityReview(array $review, WpdbAuthorityRepository $repository): void
    {
        echo '<p><a href="' . esc_url(self::pageUrl()) . '">Về danh sách hiện vật</a></p><h2>Kế hoạch hiện vật</h2>';
        if ($review['proposal_ids'] !== []) {
            self::renderGovernanceResult($review['proposal_ids'][0], $repository);
            return;
        }
        $candidate = $review['candidate'];
        if ($candidate === null) {
            echo '<p>Chưa thể gửi duyệt. Kiểm tra hồ sơ đã có hoặc thông tin còn mâu thuẫn.</p>';
            foreach ($review['reused'] as $existing) {
                $id = (string) ($existing['canonical_uuid'] ?? '');
                if (($existing['entity_type'] ?? '') === 'specimen' && UuidCodec::isValid($id)) {
                    echo '<p><a href="' . esc_url(self::pageUrl(['specimen_id' => $id])) . '">' . esc_html((string) $existing['canonical_name']) . '</a></p>';
                }
            }
            return;
        }
        echo '<h3>' . esc_html((string) ($candidate['canonical_name'] ?? $candidate['proposed_canonical_name'] ?? '')) . '</h3>';
        $labels = ['notes' => 'Giới thiệu', 'serial_number' => 'Số sê-ri'];
        $before = (array) ($candidate['before'] ?? []);
        $after = (array) ($candidate['entity_payload'] ?? []);
        echo '<dl>';
        foreach ($labels as $key => $label) self::renderChange($label, $before[$key] ?? '', $after[$key] ?? '');
        foreach (SpecimenAdminWorkflow::OBSERVATIONS as $label) {
            self::renderChange($label, $before['technical_observations'][$label] ?? '', $after['technical_observations'][$label] ?? '');
        }
        echo '</dl>';
        if (!self::writeAvailable() || !current_user_can('nhk_submit_proposals') || !current_user_can('nhk_approve_proposals')) return;
        self::openForm('submit-plan', '');
        foreach (['review_id' => $review['id'], 'revision' => $review['revision'], 'fingerprint' => $review['fingerprint']] as $key => $value) {
            echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr((string) $value) . '">';
        }
        wp_nonce_field(self::planNonce($review['id'], $review['revision'], $review['fingerprint']), 'nhk_specimen_plan_nonce', false);
        submit_button(ProductionSpecimenCreation::available() ? 'Xác nhận tạo hiện vật' : 'Xác nhận kế hoạch này và gửi duyệt');
        echo '</form>';
    }

    private static function renderChange(string $label, mixed $before, mixed $after): void
    {
        if ($before === $after || !is_string($before) || !is_string($after)) return;
        echo '<dt><strong>' . esc_html($label) . '</strong></dt>';
        if ($before !== '') echo '<dd>Trước · ' . nl2br(esc_html($before)) . '</dd>';
        echo '<dd>' . ($after === '' ? 'Đã bỏ nội dung' : 'Sau · ' . nl2br(esc_html($after))) . '</dd>';
    }

    private static function recoverAppliedCreation(string $captureId, string $fingerprint, array $candidate, int $actor): ?string
    {
        if ((new SemanticWritePolicyResolver())->environment() !== 'production' || ($candidate['action'] ?? '') !== 'CREATE') return null;
        $proposal = (new WpdbProposalRepository())->findByIdempotencyKey('authority-plan:' . $fingerprint . ':' . $candidate['candidate_id']);
        $audit = $proposal?->payload['project_build_audit'] ?? [];
        if ($proposal?->state !== ProposalState::APPLIED || $proposal->entityType !== 'specimen'
            || $proposal->operation !== 'create' || $proposal->actor !== (string) $actor
            || ($audit['capture_id'] ?? '') !== $captureId || ($audit['plan_fingerprint'] ?? '') !== $fingerprint
            || isset($proposal->payload['staging_acceptance'])) return null;

        return (new WpdbApplyAttemptRepository())->findSuccessful($proposal->id)?->resultEntityUuid !== null ? $proposal->id : null;
    }

    private static function renderGovernanceResult(string $proposalId, WpdbAuthorityRepository $repository): void
    {
        if (!current_user_can('nhk_view_governance')) return;
        $proposal = (new WpdbProposalRepository())->find($proposalId);
        if ($proposal === null || $proposal->entityType !== 'specimen' || !in_array($proposal->operation, ['create', 'update'], true)) {
            echo '<p role="alert">Chưa đọc lại được đề xuất.</p>';
            return;
        }
        if ($proposal->state !== ProposalState::APPLIED) {
            $message = match ($proposal->state) {
                ProposalState::SUBMITTED => 'Đề xuất đang chờ duyệt.',
                ProposalState::APPROVED => 'Đề xuất đã duyệt, đang chờ áp dụng.',
                ProposalState::REJECTED => 'Đề xuất đã bị từ chối.',
                ProposalState::CANCELLED, ProposalState::SUPERSEDED => 'Đề xuất đã ngừng xử lý.',
                default => 'Đề xuất đang ở trạng thái nháp.',
            };
            echo '<p>' . esc_html($message) . '</p><p><a href="' .
                esc_url(add_query_arg(['page' => 'nhk-v3-governance', 'search' => $proposalId], admin_url('admin.php'))) . '">Mở đề xuất trong hàng đợi</a></p>';
            return;
        }
        $resultId = (new WpdbApplyAttemptRepository())->findSuccessful($proposalId)?->resultEntityUuid;
        if ($resultId !== null && ($proposal->operation === 'create' || $resultId === $proposal->targetUuid)) {
            $entity = $repository->findByCanonicalId($resultId);
            if ($entity?->entityType === 'specimen' && $entity->active()) {
                echo '<p>Đã áp dụng và đọc lại hiện vật.</p>';
                self::renderDetails($entity);
                return;
            }
        }
        echo '<p role="alert">Đề xuất đã áp dụng. Chưa xác minh được hiện vật sau khi lưu.</p>';
    }

    private static function stagingReady(): bool
    {
        $project = defined('NHK_PROJECT_ID') ? (string) constant('NHK_PROJECT_ID') : StagingRuntimeIdentityPolicy::PROJECT;
        $identity = [
            'project' => $project,
            'runtime_identity' => defined('NHK_RUNTIME_PROJECT') ? (string) constant('NHK_RUNTIME_PROJECT') : $project,
            'environment' => wp_get_environment_type(), 'database' => defined('DB_NAME') ? DB_NAME : '',
            'site_url' => home_url('/'), 'siteurl' => site_url('/'),
        ];
        return StagingRuntimeIdentityPolicy::evaluate($identity)['allowed']
            && StagingReleasePolicy::validateRuntimeHealth($identity) === null;
    }

    private static function writeAvailable(): bool
    {
        if (ProductionSpecimenCreation::available()) return true;
        return self::stagingReady() && current_user_can('nhk_create_proposals')
            && current_user_can('nhk_internal_content_operations')
            && (new SemanticWritePolicyResolver())->decision(true, current_user_can(...))['allowed'];
    }

    private static function planNonce(string $id, int $revision, string $fingerprint): string
    {
        return self::SLUG . ':' . $id . ':' . $revision . ':' . $fingerprint;
    }

    private static function submitProduction(callable $submit): void
    {
        global $wpdb;
        // Serialize the duplicate recheck through Apply across production Admin requests.
        $lock = hash('sha256', DB_NAME . ':' . $wpdb->prefix . ':nhk-specimen-create');
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') {
            throw new \RuntimeException('SPECIMEN_CREATE_BUSY');
        }
        try {
            $submit();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private static function message(\Throwable $error): string
    {
        return match ($error->getMessage()) {
            'SPECIMEN_WRITE_UNAVAILABLE' => 'Môi trường hoặc tài khoản này chưa được phép tạo và chỉnh sửa hiện vật.',
            'SPECIMEN_REVISION_CHANGED', 'SPECIMEN_PLAN_STALE', 'PLAN_REAPPROVAL_REQUIRED' => 'Hồ sơ hoặc kế hoạch đã thay đổi. Hãy mở lại bản hiện tại.',
            'SPECIMEN_APPROVAL_DENIED' => 'Bạn chưa có quyền xác nhận và gửi kế hoạch.',
            'SPECIMEN_PLAN_NOT_FOUND' => 'Không tìm thấy kế hoạch của tài khoản này.',
            'SPECIMEN_PLAN_BLOCKED' => 'Kế hoạch chưa đủ điều kiện để gửi duyệt.',
            'SPECIMEN_NAME_REQUIRED' => 'Nhập tên hiện vật, tối đa 500 ký tự.',
            'SPECIMEN_FIELDS_INVALID' => 'Kiểm tra các trường thông tin và độ dài nội dung.',
            'SPECIMEN_NO_CHANGES' => 'Thông tin hiện vật chưa có thay đổi.',
            'SPECIMEN_OBSERVATIONS_NEED_REVIEW' => 'Dữ liệu kỹ thuật cũ cần được đối chiếu trước khi sửa.',
            'SPECIMEN_CONTACT_NOT_SAVED' => 'Chưa xác minh được kênh liên hệ đã lưu.',
            'SPECIMEN_CONTACT_INVALID' => 'Nhập đường dẫn liên hệ bắt đầu bằng https://.',
            'SPECIMEN_CREATE_BUSY' => 'Một hồ sơ khác đang được lưu. Hãy thử lại sau.',
            'SPECIMEN_SERIAL_NEEDS_REVIEW' => 'Có hồ sơ dùng số sê-ri này. Hãy tìm theo số sê-ri và đối chiếu hiện vật trước khi tiếp tục.',
            default => preg_match('/^[A-Z][A-Z0-9_]{2,100}$/D', $error->getMessage()) === 1
                ? 'Chưa hoàn thành thao tác (' . $error->getMessage() . ').'
                : 'Chưa hoàn thành thao tác. Hãy kiểm tra trạng thái trong hàng đợi duyệt.',
        };
    }

    private static function advance(string $captureId, array $capture, string $operation): void
    {
        $capability = $operation === 'approve' ? 'nhk_approve_proposals' : 'nhk_apply_proposals';
        if (!current_user_can($capability)) throw new \RuntimeException('Bạn chưa có quyền thực hiện thao tác này.');
        if (!self::stagingReady()) throw new \RuntimeException('Runtime này chưa hỗ trợ ký kế hoạch qua màn hình hiện vật.');
        if (self::specimenId($capture) === '') throw new \InvalidArgumentException('SPECIMEN_SUBJECT_REQUIRED');
        $plan = (array) ($capture['supplemental_plan'] ?? []);
        $revision = (int) self::input($_POST, 'revision');
        $fingerprint = self::input($_POST, 'fingerprint');
        if ($revision !== (int) $capture['revision'] || $fingerprint === '' || !hash_equals((string) ($plan['fingerprint'] ?? ''), $fingerprint)) {
            throw new \RuntimeException('Kế hoạch đã thay đổi. Mở lại hồ sơ để xem bản hiện tại.');
        }
        $input = ['capture_id' => $captureId, 'expected_revision' => $revision, 'fingerprint' => $fingerprint, 'documentation_checkpoint' => self::checkpoint()];
        if ($operation === 'approve') {
            $input['approved_candidate_ids'] = array_keys((array) ($plan['manifest']['candidates'] ?? []));
            $input['confirmed'] = true;
        }
        self::call('capture-supplemental-' . $operation, $input);
    }

    private static function checkpoint(): array
    {
        return array_intersect_key((new McpDocumentationRegistry())->bootstrap(), array_flip(['documentation_version', 'manifest_hash']));
    }

    private static function renderPlan(string $captureId, array $capture, array $plan): void
    {
        $fingerprint = (string) ($plan['fingerprint'] ?? '');
        $status = (string) ($plan['status'] ?? '');
        echo '<h2>Kế hoạch thay đổi</h2><p><code>' . esc_html($fingerprint) . '</code> · ' . esc_html($status) . '</p><ul>';
        foreach ((array) ($plan['manifest']['candidates'] ?? []) as $key => $candidate) {
            $input = $candidate['owner_payload']['operation'] ?? [];
            $receipt = $plan['candidate_receipts'][$key] ?? [];
            $label = implode(' · ', array_filter([(string) ($candidate['operation_family'] ?? ''), (string) ($input['role'] ?? ''), (string) ($input['media']['id'] ?? ''), (string) ($receipt['status'] ?? ''), (string) ($receipt['reason'] ?? '')]));
            echo '<li>' . esc_html($label) . '</li>';
        }
        echo '</ul>';
        if (isset($plan['completion_receipt']['status'])) echo '<p>Kết quả kiểm chứng: ' . esc_html((string) $plan['completion_receipt']['status']) . '</p>';
        if (!self::stagingReady()) {
            echo '<p>Runtime hiện tại chưa hỗ trợ ký và áp dụng từ màn hình này.</p>';
            return;
        }
        $operation = match ($status) {
            'READY_FOR_OWNER_APPROVAL' => 'approve',
            'OWNER_CONFIRMED', 'PARTIAL' => 'apply',
            default => '',
        };
        if ($operation === '' || !current_user_can($operation === 'approve' ? 'nhk_approve_proposals' : 'nhk_apply_proposals')) return;
        self::openForm($operation, $captureId);
        echo '<input type="hidden" name="revision" value="' . esc_attr((string) ($plan['persisted_capture_revision'] ?? max((int) ($plan['capture_revision'] ?? 0), (int) $capture['revision']))) . '">';
        echo '<input type="hidden" name="fingerprint" value="' . esc_attr($fingerprint) . '">';
        submit_button($operation === 'approve' ? 'Phê duyệt kế hoạch này' : 'Áp dụng kế hoạch đã duyệt');
        echo '</form>';
    }

    private static function renderImages(string $captureId, array $capture): void
    {
        echo '<h3>Ảnh đã tiếp nhận</h3>';
        self::openForm('plan', $captureId);
        echo '<input type="hidden" name="revision" value="' . esc_attr((string) $capture['revision']) . '">';
        $images = self::verifiedImages($capture);
        if ($images === []) echo '<p>Hồ sơ chưa có ảnh đã xác minh.</p>';
        foreach ($images as $image) {
            $id = (int) ($image['attachment_id'] ?? 0);
            $media = (string) $image['media_id'];
            echo '<p><label>' . wp_get_attachment_image($id, 'thumbnail') . ' ';
            echo esc_html(get_the_title($id)) . ' <select name="images[' . esc_attr($media) . ']">';
            echo '<option value="">Giữ nguyên</option><option value="gallery">Thêm vào gallery</option><option value="technical_detail">Thêm làm ảnh kỹ thuật</option></select></label></p>';
        }
        if ($images !== []) submit_button('Lập kế hoạch bổ sung ảnh');
        echo '</form>';
    }

    private static function openForm(string $operation, string $captureId): void
    {
        echo '<form method="post"><input type="hidden" name="operation" value="' . esc_attr($operation) . '">';
        if ($operation !== 'read' && $captureId !== '') echo '<input type="hidden" name="capture_id" value="' . esc_attr($captureId) . '">';
        wp_nonce_field(self::SLUG);
    }

    private static function specimenId(array $capture): string
    {
        $subject = $capture['subject_resolution_packet'] ?? [];
        $id = (string) ($subject['canonical_subject_id'] ?? '');
        return ($subject['entity_type'] ?? '') === 'specimen' && UuidCodec::isValid($id) ? $id : '';
    }

    private static function verifiedImages(array $capture): array
    {
        return array_values(array_filter((array) ($capture['media'] ?? []), static fn ($image): bool =>
            is_array($image) && ($image['status'] ?? '') === 'verified'
            && UuidCodec::isValid((string) ($image['media_id'] ?? ''))));
    }

    public static function mediaOperations(array $capture, array $roles): array
    {
        $specimen = self::specimenId($capture);
        if ($specimen === '') throw new \InvalidArgumentException('SPECIMEN_SUBJECT_REQUIRED');
        $operations = [];
        foreach (self::verifiedImages($capture) as $index => $image) {
            $media = $image['media_id'];
            $role = $roles[$media] ?? '';
            if (!in_array($role, ['gallery', 'technical_detail'], true)) continue;
            $placement = 'specimen-photo:' . $media;
            $operations[] = ['owner_adapter' => 'media', 'operation_family' => 'media:usage', 'input' => [
                'operation' => 'add', 'media' => ['id' => $media], 'target' => ['type' => 'specimen', 'id' => $specimen],
                'role' => $role, 'placement_key' => $placement, 'sort_order' => $index,
                'idempotency_key' => 'admin-specimen-media-' . hash('sha256', implode(':', [$specimen, $media, $role, (string) $index])),
            ]];
        }
        return $operations;
    }

    private static function call(string $name, array $input): array
    {
        $ability = function_exists('wp_get_ability') ? wp_get_ability('nhk-v3/' . $name) : null;
        if ($ability === null) throw new \RuntimeException('Không tìm thấy thao tác trong runtime NHK.');
        $result = $ability->execute($input);
        if (is_wp_error($result)) throw new \RuntimeException($result->get_error_message());
        if (!is_array($result)) throw new \RuntimeException('NHK không trả về kết quả hợp lệ.');
        return $result;
    }

    private static function input(array $source, string $key): string
    {
        return is_string($source[$key] ?? null) ? trim(wp_unslash($source[$key])) : '';
    }
}
