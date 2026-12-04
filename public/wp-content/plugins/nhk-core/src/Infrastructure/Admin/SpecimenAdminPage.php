<?php
declare(strict_types=1);

namespace NHK\Core\Infrastructure\Admin;

use NHK\Core\Application\Mcp\McpDocumentationRegistry;
use NHK\Core\Infrastructure\Authority\WpdbAuthorityRepository;
use NHK\Core\Shared\Uuid\UuidCodec;

final class SpecimenAdminPage
{
    private const SLUG = 'nhk-v3-specimens';
    private const CAPABILITY = 'nhk_ingest_articles';

    public static function registerMenu(): void
    {
        add_submenu_page('nhk-v3', 'Hiện vật sưu tầm', 'Hiện vật sưu tầm', self::CAPABILITY, self::SLUG, [self::class, 'render']);
    }

    public static function render(): void
    {
        if (!current_user_can(self::CAPABILITY)) wp_die('Bạn không có quyền quản lý hồ sơ hiện vật.');

        $captureId = self::input($_POST, 'capture_id');
        $operation = self::input($_POST, 'operation');
        $capture = [];
        $plan = [];
        $notice = '';
        if ($operation !== '') {
            check_admin_referer(self::SLUG);
            try {
                if (!UuidCodec::isValid($captureId)) throw new \InvalidArgumentException('CAPTURE_ID_REQUIRED');
                $capture = self::call('capture-get', ['id' => $captureId]);
                if (($capture['status'] ?? '') !== 'found') throw new \RuntimeException('CAPTURE_NOT_FOUND');
                if ($operation === 'plan') {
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
                } elseif ($operation === 'propose-details') {
                    $proposal = self::proposeDetails($capture);
                    $notice = 'Đề xuất đã lưu: ' . (string) $proposal['id'];
                } elseif (in_array($operation, ['approve', 'apply'], true)) {
                    self::advance($captureId, $capture, $operation);
                    $capture = self::call('capture-get', ['id' => $captureId]);
                    $notice = $operation === 'approve' ? 'Đã ghi nhận phê duyệt.' : 'Đã chạy áp dụng. Kiểm tra kết quả từng thay đổi bên dưới.';
                } elseif ($operation !== 'read') {
                    throw new \InvalidArgumentException('ADMIN_OPERATION_UNKNOWN');
                }
            } catch (\Throwable $error) {
                $notice = $error->getMessage();
            }
        }

        echo '<div class="wrap"><h1>Hiện vật sưu tầm</h1>';
        if ($notice !== '') echo '<p role="status">' . esc_html($notice) . '</p>';
        self::openForm('read', $captureId);
        echo '<p><label for="nhk-capture-id">Mã hồ sơ tiếp nhận</label> ';
        echo '<input class="regular-text" id="nhk-capture-id" name="capture_id" required value="' . esc_attr($captureId) . '"></p>';
        submit_button('Mở hồ sơ', 'secondary');
        echo '</form>';
        if (self::specimenId($capture) !== '') {
            $plan = $plan ?: (array) ($capture['supplemental_plan'] ?? []);
            self::renderDetails($captureId, $capture);
            if ($plan !== []) self::renderPlan($captureId, $capture, $plan);
            if (!in_array($plan['status'] ?? '', ['READY_FOR_OWNER_APPROVAL', 'OWNER_CONFIRMED', 'APPLYING', 'PARTIAL'], true)) {
                self::renderImages($captureId, $capture);
            }
        }
        echo '</div>';
    }

    private static function renderDetails(string $captureId, array $capture): void
    {
        $specimen = self::specimen($capture);
        if ($specimen === null) return;
        echo '<h2>' . esc_html($specimen->canonicalName) . '</h2>';
        if (!current_user_can('nhk_create_proposals') || !current_user_can('nhk_internal_content_operations')) return;
        self::openForm('propose-details', $captureId);
        echo '<input type="hidden" name="specimen_revision" value="' . esc_attr((string) $specimen->revision) . '">';
        echo '<p><label for="nhk-specimen-notes">Giới thiệu hiện vật</label></p>';
        echo '<textarea id="nhk-specimen-notes" name="notes" class="large-text" rows="4">' . esc_textarea((string) ($specimen->payload['notes'] ?? '')) . '</textarea>';
        foreach (['dimensions' => 'Kích thước', 'movement' => 'Bộ máy', 'configuration' => 'Cấu hình'] as $key => $label) {
            $value = $specimen->payload['technical_observations'][$label] ?? '';
            echo '<p><label for="nhk-specimen-' . esc_attr($key) . '">' . esc_html($label) . '</label> ';
            echo '<input class="regular-text" id="nhk-specimen-' . esc_attr($key) . '" name="' . esc_attr($key) . '" value="' . esc_attr(is_string($value) ? $value : '') . '"></p>';
        }
        submit_button('Tạo đề xuất chỉnh thông tin');
        echo '<p><a href="' . esc_url(admin_url('admin.php?page=nhk-v3-governance')) . '">Mở hàng đợi duyệt dữ liệu</a></p></form>';
    }

    private static function specimen(array $capture): ?\NHK\Core\Domain\Authority\AuthorityEntity
    {
        global $wpdb;
        $id = self::specimenId($capture);
        if ($id === '') return null;
        $entity = (new WpdbAuthorityRepository($wpdb))->findByCanonicalId($id);
        return $entity?->entityType === 'specimen' ? $entity : null;
    }

    private static function proposeDetails(array $capture): array
    {
        $specimen = self::specimen($capture);
        if ($specimen === null || (int) self::input($_POST, 'specimen_revision') !== $specimen->revision) {
            throw new \RuntimeException('Hồ sơ đã thay đổi. Mở lại hồ sơ trước khi tạo đề xuất.');
        }
        $payload = $specimen->payload;
        foreach (['notes', 'dimensions', 'movement', 'configuration'] as $field) {
            if (!is_string($_POST[$field] ?? null)) throw new \InvalidArgumentException('Thiếu trường thông tin hiện vật.');
        }
        $notes = sanitize_textarea_field(self::input($_POST, 'notes'));
        if ($notes !== '' || isset($payload['notes'])) $payload['notes'] = $notes;
        foreach (['dimensions' => 'Kích thước', 'movement' => 'Bộ máy', 'configuration' => 'Cấu hình'] as $key => $label) {
            $value = sanitize_text_field(self::input($_POST, $key));
            if ($value !== '') $payload['technical_observations'][$label] = $value;
            elseif (is_string($payload['technical_observations'][$label] ?? null)) unset($payload['technical_observations'][$label]);
        }
        if ($payload === $specimen->payload) throw new \InvalidArgumentException('Chưa có thay đổi để lưu.');
        $request = new \WP_REST_Request('POST', '/nhk/v1/governance/proposals');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body((string) wp_json_encode([
            'operation' => 'update', 'entity_type' => 'specimen',
            'subject_id' => $specimen->canonicalId, 'target_uuid' => $specimen->canonicalId,
            'expected_revision' => $specimen->revision,
            'payload' => ['entity_payload' => $payload, 'capture_id' => $capture['capture_id']],
        ]));
        $response = rest_do_request($request);
        $result = $response->get_data();
        if ($response->is_error() || !is_array($result) || !UuidCodec::isValid((string) ($result['id'] ?? ''))) {
            throw new \RuntimeException(is_array($result) ? (string) ($result['message'] ?? 'Không tạo được đề xuất.') : 'Không tạo được đề xuất.');
        }
        return $result;
    }

    private static function advance(string $captureId, array $capture, string $operation): void
    {
        $capability = $operation === 'approve' ? 'nhk_approve_proposals' : 'nhk_apply_proposals';
        if (!current_user_can($capability)) throw new \RuntimeException('Bạn chưa có quyền thực hiện thao tác này.');
        if (wp_get_environment_type() !== 'staging') throw new \RuntimeException('Runtime này chưa hỗ trợ ký kế hoạch qua màn hình hiện vật.');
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
        if (wp_get_environment_type() !== 'staging') {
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
        if ($operation !== 'read') echo '<input type="hidden" name="capture_id" value="' . esc_attr($captureId) . '">';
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
