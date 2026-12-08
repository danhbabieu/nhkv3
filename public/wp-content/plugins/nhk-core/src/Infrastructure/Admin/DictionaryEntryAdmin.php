<?php
declare(strict_types=1);

namespace NHK\Core\Infrastructure\Admin;

use NHK\Core\Application\Dictionary\DictionaryEditorialAdmission;
use NHK\Core\Application\Dictionary\DictionaryLexicalRelationPolicy;
use NHK\Core\Application\Dictionary\DictionaryRuntime;
use NHK\Core\Application\Mcp\SingleEntryPointPolicy;
use NHK\Core\Domain\Dictionary\DictionaryConcept;
use NHK\Core\Domain\Graph\PredicateRegistry;

final class DictionaryEntryAdmin
{
    private const ACTION = 'nhk_dictionary_entry_workbench';
    private const PAGE_SIZE = 25;

    public static function render(DictionaryRuntime $runtime): void
    {
        if (!$runtime->entrySenseAvailable()) {
            echo '<p>Kho mục từ, cách gọi và nghĩa chưa sẵn sàng.</p>';
            return;
        }

        $notice = get_transient(self::receiptKey());
        if (is_array($notice)) {
            delete_transient(self::receiptKey());
            $kind = ($notice['ok'] ?? false) ? 'success' : 'warning';
            echo '<div class="notice notice-' . esc_attr($kind) . '"><p>' . esc_html($notice['message']) . '</p></div>';
            if (isset($notice['preview'])) {
                echo '<details open><summary>Hồ sơ quan hệ để duyệt</summary><textarea readonly class="large-text code" rows="12">'
                    . esc_textarea((string) wp_json_encode($notice['preview'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) . '</textarea></details>';
            }
        }

        $selected = self::field($_GET, 'entry');
        if ($selected !== '') {
            echo '<p><a href="' . esc_url(self::url()) . '">Về danh sách mục từ</a></p>';
            if (!wp_is_uuid($selected) || $runtime->entries()->findById($selected) === null) {
                echo '<p>Không tìm thấy mục từ theo UUID đã chọn.</p>';
                return;
            }
            self::renderEntry($runtime, $runtime->entries()->curatorRead($selected));
            return;
        }

        if (self::captureAvailable()) {
            echo '<details><summary>Thêm mục từ</summary>';
            self::form('CREATE');
            self::input('term', 'Thuật ngữ');
            self::area('definition', 'Định nghĩa');
            self::input('locale', 'Mã ngôn ngữ', 'vi-VN');
            self::area('attestation', 'Đoạn chứng thực có thuật ngữ và thông tin nguồn');
            self::button('Tạo bản nháp');
            echo '</details>';
        }

        $query = self::field($_GET, 'term');
        $page = max(1, min(100000, (int) self::field($_GET, 'entry_page')));
        echo '<h2>Mục từ</h2><form method="get" action="' . esc_url(admin_url('admin.php')) . '">';
        self::hidden('page', 'nhk-v3-dictionary');
        echo '<label for="nhk-entry-term">Tìm theo cách gọi chính xác</label> ';
        echo '<input id="nhk-entry-term" name="term" value="' . esc_attr($query) . '"> <button class="button">Tìm</button></form>';
        $entries = $query === ''
            ? $runtime->entries()->listEntriesForAudit(self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE, false)
            : $runtime->entries()->findPreCreateCandidates(mb_strtolower($query, 'UTF-8'));
        if ($entries === []) {
            echo '<p>Không tìm thấy mục từ.</p>';
            return;
        }
        echo '<table class="widefat striped"><thead><tr><th scope="col">Mục từ</th><th scope="col">Trạng thái</th><th scope="col">Phiên bản</th></tr></thead><tbody>';
        foreach (array_slice($entries, 0, self::PAGE_SIZE) as $entry) {
            echo '<tr><td><a href="' . esc_url(self::url(['entry' => $entry->entryId])) . '">' . esc_html($entry->preferredForm)
                . '</a></td><td>' . esc_html($entry->status) . '</td><td>' . esc_html((string) $entry->revision) . '</td></tr>';
        }
        echo '</tbody></table><p>';
        if ($query === '' && $page > 1) echo '<a href="' . esc_url(self::url(['entry_page' => $page - 1])) . '">Trang trước</a> ';
        if ($query === '' && count($entries) > self::PAGE_SIZE) echo '<a href="' . esc_url(self::url(['entry_page' => $page + 1])) . '">Trang sau</a>';
        echo '</p>';
    }

    private static function renderEntry(DictionaryRuntime $runtime, array $entry): void
    {
        $id = $entry['entry_id'];
        $revision = (int) $entry['revision'];
        $draft = $entry['status'] === DictionaryConcept::DRAFT;
        $retired = $entry['status'] === DictionaryConcept::RETIRED;
        echo '<h2>' . esc_html($entry['preferred_form']) . '</h2><p>' . esc_html($entry['status'])
            . ' · Phiên bản ' . esc_html((string) $revision) . ' · <code>' . esc_html($id) . '</code></p>';

        if ($draft && self::canEditExactly()) {
            self::form('EDIT', $id, $revision);
            self::input('preferred_form', 'Cách gọi chính', $entry['preferred_form']);
            self::button('Lưu cách gọi chính');
        }

        echo '<h3>Cách gọi và ngôn ngữ</h3><ul>';
        foreach ($entry['forms'] as $form) {
            echo '<li>' . esc_html($form['form']) . ' <small>' . esc_html($form['locale'] ?? 'Chưa ghi ngôn ngữ') . '</small></li>';
        }
        echo '</ul>';
        if ($draft && self::captureAvailable()) {
            echo '<details><summary>Thêm cách gọi hoặc bản dịch</summary>';
            self::form('ADD_FORM', $id, $revision);
            self::input('form', 'Cách gọi');
            self::input('lexical_locale', 'Mã ngôn ngữ, ví dụ en hoặc fr');
            self::area('attestation', 'Đoạn chứng thực và thông tin nguồn');
            self::button('Thêm cách gọi');
            echo '</details>';
        }

        $slug = (string) ($entry['public_identity']['slug'] ?? '');
        $detail = $slug === '' || $entry['status'] !== DictionaryConcept::APPROVED
            ? [] : $runtime->publicQuery()->detail($slug);
        $projections = [];
        if (($detail['item']['entry_id'] ?? null) === $id) {
            foreach ($detail['item']['senses'] ?? [] as $sense) $projections[$sense['sense_id']] = $sense;
        }
        echo '<h3>Nghĩa và quan hệ</h3>';
        foreach ($entry['senses'] as $sense) {
            self::renderSense($runtime, $entry, $sense, $projections[$sense['sense_id']] ?? []);
        }

        if (!$retired && self::captureAvailable()) {
            echo '<details><summary>Thêm nghĩa mới</summary>';
            self::form('ADD_SENSE', $id, $revision);
            self::area('definition', 'Định nghĩa nghĩa mới');
            self::area('attestation', 'Đoạn chứng thực và thông tin nguồn');
            self::button('Tạo nghĩa nháp');
            echo '</details>';
        }

        if (self::canReview() && wp_get_environment_type() !== 'staging') {
            echo '<details><summary>Vòng đời mục từ</summary>';
            if ($entry['status'] !== DictionaryConcept::RETIRED) {
                self::form('RETIRE', $id, $revision);
                echo '<p>Ngừng sử dụng toàn bộ mục từ. Hệ thống giữ danh tính và lịch sử.</p>';
                self::button('Ngừng sử dụng mục từ');
            } else {
                self::form('RESTORE', $id, $revision);
                self::button(self::restoredStatus($entry) === DictionaryConcept::APPROVED
                    ? 'Khôi phục mục đã duyệt' : 'Khôi phục bản nháp');
            }
            echo '<p>Duyệt từng nghĩa trong hàng đợi. Mục đã ngừng sử dụng cần được xem xét trước khi khôi phục.</p></details>';
        }

        self::renderOwnerLinks();
    }

    private static function renderSense(DictionaryRuntime $runtime, array $entry, array $sense, array $projection): void
    {
        $senseId = $sense['sense_id'];
        $reference = $sense['semantic_reference'] ?? [];
        echo '<section><h4>' . esc_html($sense['preferred_label']) . '</h4><p>' . esc_html($sense['definition'])
            . '</p><p>' . esc_html($sense['status']) . ' · Phiên bản ' . esc_html((string) $sense['revision'])
            . ' · <code>' . esc_html($senseId) . '</code></p>';
        if (isset($reference['type'], $reference['id'])) {
            $ownerUrl = esc_url((string) ($projection['canonical_owner']['url'] ?? ''));
            echo '<p>Đối tượng chuẩn <code>' . esc_html($reference['type'] . ' · ' . $reference['id']) . '</code>'
                . ($ownerUrl === '' ? '' : ' <a href="' . $ownerUrl . '">Mở hồ sơ</a>') . '</p>';
        }
        if ($entry['status'] === DictionaryConcept::DRAFT && $sense['status'] === DictionaryConcept::DRAFT && self::canEditExactly()) {
            self::form('EDIT', $entry['entry_id'], (int) $entry['revision']);
            self::hidden('sense_id', $senseId);
            self::hidden('sense_revision', (string) $sense['revision']);
            self::area('definition', 'Định nghĩa', $sense['definition']);
            self::button('Lưu định nghĩa');
        }
        if ($entry['status'] === DictionaryConcept::DRAFT && $sense['status'] === DictionaryConcept::DRAFT
            && count($entry['senses']) === 1 && self::captureAvailable()) {
            echo '<details><summary>Bổ sung định nghĩa hoặc cách dùng</summary>';
            self::form('ENRICH', $entry['entry_id'], (int) $entry['revision']);
            self::hidden('sense_id', $senseId);
            self::hidden('sense_revision', (string) $sense['revision']);
            echo '<label>Phần bổ sung <select name="enrichment_field"><option value="definition_refinement">Làm rõ định nghĩa</option>'
                . '<option value="usage_note">Ghi chú cách dùng</option><option value="lexical_context">Ngữ cảnh</option></select></label>';
            self::area('definition', 'Nội dung bổ sung');
            self::area('attestation', 'Đoạn chứng thực và thông tin nguồn');
            self::button('Lưu bổ sung');
            echo '</details>';
        }
        foreach (['media' => 'Ảnh và tư liệu', 'videos' => 'Video', 'specimens' => 'Hiện vật', 'brands' => 'Thương hiệu',
            'models' => 'Mẫu', 'articles' => 'Bài viết', 'knowledge' => 'Tri thức', 'related_terms' => 'Từ liên quan',
            'semantic_relations' => 'Quan hệ khác'] as $key => $label) {
            $section = $projection[$key] ?? [];
            $items = $section['items'] ?? (array_is_list($section) ? $section : []);
            if ($items === []) {
                if (str_starts_with((string) ($section['status'] ?? ''), 'UNAVAILABLE')) {
                    echo '<p>' . esc_html($label . ' · chưa đọc được dữ liệu của hồ sơ gốc.') . '</p>';
                }
                continue;
            }
            echo '<h5>' . esc_html($label) . '</h5><ul>';
            foreach ($items as $item) {
                if (!is_array($item)) continue;
                $title = (string) ($item['title'] ?? $item['label'] ?? $item['canonical_id'] ?? $item['id'] ?? '');
                $url = esc_url((string) ($item['url'] ?? $item['public_url'] ?? $item['path'] ?? ''));
                if ($title === '') continue;
                echo '<li>' . ($url === '' ? esc_html($title) : '<a href="' . $url . '">' . esc_html($title) . '</a>') . '</li>';
            }
            echo '</ul>';
        }
        if ($projection === []) echo '<p>Chưa có phép chiếu công khai cho nghĩa này.</p>';
        if ($entry['status'] !== DictionaryConcept::RETIRED && $sense['status'] === DictionaryConcept::DRAFT
            && self::canReview() && wp_get_environment_type() !== 'staging') {
            self::form('APPROVE_SENSE', $entry['entry_id'], (int) $entry['revision']);
            self::hidden('sense_id', $senseId);
            self::hidden('sense_revision', (string) $sense['revision']);
            self::button('Duyệt và công bố nghĩa');
        }
        if (current_user_can('nhk_view_governance') && $entry['status'] !== DictionaryConcept::RETIRED) {
            self::renderRelationForms($runtime, $entry, $sense);
        }
        echo '</section>';
    }

    private static function renderRelationForms(DictionaryRuntime $runtime, array $entry, array $sense): void
    {
        $id = $entry['entry_id'];
        $revision = (int) $entry['revision'];
        $reference = $sense['semantic_reference'] ?? [];
        if ($runtime->semanticRelationGovernance() !== null && ($reference['status'] ?? '') === 'AVAILABLE') {
            echo '<details><summary>Xem trước liên kết đối tượng chuẩn</summary>';
            self::form('PREVIEW_SEMANTIC', $id, $revision);
            self::hidden('sense_id', $sense['sense_id']);
            self::hidden('sense_revision', (string) $sense['revision']);
            self::input('predicate', 'Mã quan hệ đã đăng ký');
            self::input('target_type', 'Loại đối tượng đích đã đăng ký');
            self::input('target_id', 'UUID đối tượng đích');
            self::input('scope_code', 'Mã phạm vi');
            self::input('provenance', 'Loại nguồn gốc');
            self::input('evidence_id', 'UUID bằng chứng');
            self::button('Kiểm tra hồ sơ quan hệ');
            echo '</details>';
        }
        if ($runtime->lexicalRelationGovernance() !== null) {
            echo '<details><summary>Xem trước quan hệ giữa hai nghĩa</summary>';
            self::form('PREVIEW_LEXICAL', $id, $revision);
            self::hidden('sense_id', $sense['sense_id']);
            self::hidden('sense_revision', (string) $sense['revision']);
            self::input('target_id', 'UUID mục từ đích');
            self::input('target_sense_id', 'UUID nghĩa đích');
            echo '<label>Loại quan hệ <select name="kind">';
            foreach (DictionaryLexicalRelationPolicy::kinds() as $kind) echo '<option>' . esc_html($kind) . '</option>';
            echo '</select></label>';
            self::button('Kiểm tra quan hệ từ vựng');
            echo '</details>';
        }
    }

    private static function renderOwnerLinks(): void
    {
        echo '<h3>Quản lý dữ liệu liên quan</h3><ul>';
        foreach ([
            ['nhk-v3-media', 'Ảnh và tư liệu', 'upload_files'],
            ['nhk-v3-content#nhk-content-videos', 'Video', 'edit_posts'],
            ['nhk-v3-specimens', 'Hiện vật', 'nhk_ingest_articles'],
            ['nhk-v3-knowledge', 'Tri thức', 'nhk_view_governance'],
            ['nhk-v3-governance', 'Đề xuất và duyệt quan hệ', 'nhk_view_governance'],
        ] as [$page, $label, $capability]) {
            if (current_user_can($capability)) echo '<li><a href="' . esc_url(admin_url('admin.php?page=' . $page)) . '">' . esc_html($label) . '</a></li>';
        }
        echo '</ul>';
    }

    public static function submit(?DictionaryRuntime $runtime): void
    {
        if (!current_user_can('nhk_curate_dictionary')) wp_die('Bạn không có quyền biên tập Từ điển.');
        check_admin_referer(self::ACTION);
        if (!$runtime?->entrySenseAvailable()) wp_die('Kho Dictionary chưa sẵn sàng.');

        $operation = self::field($_POST, 'operation');
        $id = self::field($_POST, 'entry');
        $revision = (int) self::field($_POST, 'revision');
        $requestId = self::field($_POST, 'request_id');
        if (!wp_is_uuid($requestId) || ($id !== '' && !wp_is_uuid($id))) wp_die('Định danh yêu cầu không hợp lệ.');
        try {
            $entry = $id === '' ? null : $runtime->entries()->curatorRead($id);
            if ($operation !== 'CREATE' && $entry === null) throw new \RuntimeException('DICTIONARY_ENTRY_NOT_FOUND');
            if (in_array($operation, ['PREVIEW_SEMANTIC', 'PREVIEW_LEXICAL'], true)) {
                $preview = self::relationPreview($operation, $entry, $revision, $requestId);
                set_transient(self::receiptKey(), ['ok' => ($preview['status'] ?? '') === 'READY',
                    'message' => 'Kết quả kiểm tra quan hệ: ' . ($preview['status'] ?? 'UNAVAILABLE'), 'preview' => $preview], MINUTE_IN_SECONDS);
                wp_safe_redirect(self::url(['entry' => $id]));
                exit;
            }
            if ($operation === 'APPROVE_SENSE') {
                if (!self::canReview() || wp_get_environment_type() === 'staging' || $entry['status'] === DictionaryConcept::RETIRED) {
                    throw new \RuntimeException('DICTIONARY_REVIEW_REQUIRED');
                }
                $selected = self::selectedSense($entry, $revision);
                $sense = $runtime->concepts()->findById($selected['sense_id']);
                if ($sense === null) throw new \RuntimeException('DICTIONARY_SENSE_NOT_FOUND');
                $runtime->approveCuratedSense($sense->conceptId, (int) $selected['revision'], $sense->destinationType,
                    $sense->destinationId, $sense->destinationUrl, (string) ($entry['public_identity']['slug'] ?? ''));
                $result = ['entry' => $runtime->entries()->curatorRead($id)];
            } elseif (in_array($operation, ['RETIRE', 'RESTORE'], true)) {
                if (!self::canReview() || wp_get_environment_type() === 'staging') throw new \RuntimeException('DICTIONARY_REVIEW_REQUIRED');
                if (($operation === 'RESTORE') !== ($entry['status'] === DictionaryConcept::RETIRED)) {
                    throw new \RuntimeException('DICTIONARY_LIFECYCLE_STATE_CONFLICT');
                }
                $result = self::call('nhk.dictionary.entry.lifecycle', [
                    'entry_id' => $id, 'expected_revision' => $revision,
                    'status' => $operation === 'RESTORE' ? self::restoredStatus($entry) : DictionaryConcept::RETIRED,
                    'idempotency_key' => 'dictionary-admin:' . $requestId,
                ]);
            } elseif ($operation === 'EDIT') {
                if (!self::canEditExactly() || $entry['status'] !== DictionaryConcept::DRAFT) throw new \RuntimeException('DICTIONARY_DRAFT_EDIT_REQUIRED');
                if (self::field($_POST, 'sense_id') !== '' && self::selectedSense($entry, $revision)['status'] !== DictionaryConcept::DRAFT) {
                    throw new \RuntimeException('DICTIONARY_DRAFT_EDIT_REQUIRED');
                }
                $result = self::call('nhk.dictionary.entry.update', [
                    'entry_id' => $id, 'expected_entry_revision' => $revision,
                    'idempotency_key' => 'dictionary-admin:' . $requestId,
                ] + self::editPatch());
            } else {
                $result = self::capture($runtime, $operation, $entry, $revision, $requestId);
            }
            $readback = $result['entry'] ?? null;
            $id = is_array($readback) ? (string) ($readback['entry_id'] ?? $id) : $id;
            if (!wp_is_uuid($id) || !is_array($readback)) throw new \RuntimeException('DICTIONARY_ADMIN_CANONICAL_READBACK_REQUIRED');
            $runtime->invalidateLabelCache();
            set_transient(self::receiptKey(), ['ok' => true, 'message' => 'Đã xác nhận mục từ ' . $id . ' · phiên bản ' . $readback['revision']], MINUTE_IN_SECONDS);
        } catch (\RuntimeException | \InvalidArgumentException $error) {
            set_transient(self::receiptKey(), ['ok' => false, 'message' => $error->getMessage()], MINUTE_IN_SECONDS);
        }
        wp_safe_redirect(self::url(wp_is_uuid($id) ? ['entry' => $id] : []));
        exit;
    }

    private static function restoredStatus(array $entry): string
    {
        foreach ($entry['senses'] as $sense) {
            if ($sense['status'] === DictionaryConcept::APPROVED) return DictionaryConcept::APPROVED;
        }
        return DictionaryConcept::DRAFT;
    }

    private static function selectedSense(array $entry, int $revision): array
    {
        if ((int) $entry['revision'] !== $revision) throw new \RuntimeException('DICTIONARY_ENTRY_REVISION_CONFLICT');
        $id = self::field($_POST, 'sense_id');
        foreach ($entry['senses'] as $sense) {
            if ($sense['sense_id'] === $id && (int) $sense['revision'] === (int) self::field($_POST, 'sense_revision')) return $sense;
        }
        throw new \RuntimeException('DICTIONARY_SENSE_REVISION_CONFLICT');
    }

    private static function relationPreview(string $operation, array $entry, int $revision, string $requestId): array
    {
        if (!current_user_can('nhk_view_governance') || $entry['status'] === DictionaryConcept::RETIRED) {
            throw new \RuntimeException('DICTIONARY_RELATION_PREVIEW_FORBIDDEN');
        }
        $sense = self::selectedSense($entry, $revision);
        $key = 'dictionary-admin:' . $requestId;
        if ($operation === 'PREVIEW_LEXICAL') {
            return self::call('nhk.dictionary.lexical-relation.preview', [
                'operation' => 'ADD', 'source_entry_uuid' => $entry['entry_id'], 'source_sense_uuid' => $sense['sense_id'],
                'target_entry_uuid' => self::field($_POST, 'target_id'), 'target_sense_uuid' => self::field($_POST, 'target_sense_id'),
                'kind' => self::field($_POST, 'kind'), 'idempotency_key' => $key,
            ]);
        }
        $reference = $sense['semantic_reference'] ?? [];
        if (($reference['status'] ?? '') !== 'AVAILABLE') throw new \RuntimeException('DICTIONARY_CANONICAL_OWNER_REQUIRED');
        $predicate = self::field($_POST, 'predicate');
        $targetType = self::field($_POST, 'target_type');
        foreach ((new PredicateRegistry())->all() as $definition) {
            if ($definition->key === $predicate && $definition->allows($reference['type'], $targetType)) {
                return self::call('nhk.dictionary.semantic-relation.preview', [
                    'operation' => 'ADD', 'source' => ['type' => $reference['type'], 'id' => $reference['id']],
                    'target' => ['type' => $targetType, 'id' => self::field($_POST, 'target_id')],
                    'predicate' => $predicate, 'scope_code' => self::field($_POST, 'scope_code'),
                    'provenance' => self::field($_POST, 'provenance'),
                    'evidence_refs' => [['evidence_id' => self::field($_POST, 'evidence_id')]],
                    'idempotency_key' => $key,
                ]);
            }
        }
        throw new \RuntimeException('DICTIONARY_RELATION_PREDICATE_NOT_ALLOWED');
    }

    private static function editPatch(): array
    {
        $senseId = self::field($_POST, 'sense_id');
        if ($senseId === '') return ['preferred_form' => self::field($_POST, 'preferred_form')];
        return ['sense_patch' => [
            'sense_id' => $senseId, 'expected_revision' => (int) self::field($_POST, 'sense_revision'),
            'definition' => self::field($_POST, 'definition', true),
        ]];
    }

    private static function capture(DictionaryRuntime $runtime, string $operation, ?array $entry, int $revision, string $requestId): array
    {
        if (!self::captureAvailable() || !in_array($operation, ['CREATE', 'ADD_FORM', 'ADD_SENSE', 'ENRICH'], true)) {
            throw new \RuntimeException('DICTIONARY_EDITORIAL_UNAVAILABLE');
        }
        $plan = ['operation' => $operation, 'term' => $entry['preferred_form'] ?? self::field($_POST, 'term')];
        if ($entry !== null) {
            if ((int) $entry['revision'] !== $revision || $entry['status'] === DictionaryConcept::RETIRED
                || ($operation !== 'ADD_SENSE' && $entry['status'] !== DictionaryConcept::DRAFT)) {
                throw new \RuntimeException('DICTIONARY_ENTRY_REVISION_OR_STATUS_CONFLICT');
            }
            if ($operation === 'ENRICH' && self::selectedSense($entry, $revision)['status'] !== DictionaryConcept::DRAFT) {
                throw new \RuntimeException('DICTIONARY_DRAFT_EDIT_REQUIRED');
            }
            $matches = $runtime->entries()->findPreCreateCandidates($entry['normalized_preferred_form']);
            if (count($matches) !== 1 || $matches[0]->entryId !== $entry['entry_id']
                || ($operation === 'ENRICH' && count($entry['senses']) !== 1)) {
                throw new \RuntimeException('DICTIONARY_ENTRY_IDENTITY_AMBIGUOUS');
            }
        }
        $plan['context'] = array_filter(['locale' => $entry['locale'] ?? self::field($_POST, 'locale'),
            'domain' => $entry['context']['domain'] ?? 'horology']);
        if ($operation === 'ADD_FORM') {
            $plan['form'] = self::field($_POST, 'form');
            $plan['context']['lexical_locale'] = self::field($_POST, 'lexical_locale');
        } else {
            $plan['definition'] = self::field($_POST, 'definition', true);
            if ($operation === 'ENRICH') $plan['enrichment_field'] = self::field($_POST, 'enrichment_field');
        }
        $docs = self::call('nhk.documentation.bootstrap', []);
        $batch = self::call('nhk.capture.ingest', [
            'idempotency_key' => 'dictionary-admin:' . $requestId,
            'documentation_checkpoint' => array_intersect_key($docs, array_flip(['documentation_version', 'manifest_hash'])),
            'dictionary_items' => [[
                'item_key' => 'entry', 'text' => self::field($_POST, 'attestation', true), 'dictionary_owner_plan' => $plan,
            ]],
        ]);
        $item = $batch['items'][0] ?? [];
        if (!in_array($item['outcome'] ?? '', ['APPLIED', 'NEW_DRAFT', 'REUSED_EXISTING'], true)) {
            throw new \RuntimeException((string) ($item['code'] ?? $item['outcome'] ?? 'DICTIONARY_CAPTURE_RECEIPT_UNAVAILABLE'));
        }
        $readback = $item['canonical_readback'] ?? [];
        $id = (string) ($readback['entry']['entry_id'] ?? $readback['entry_id'] ?? $entry['entry_id'] ?? '');
        if (!wp_is_uuid($id) || ($entry !== null && $id !== $entry['entry_id'])) {
            throw new \RuntimeException('DICTIONARY_ADMIN_CANONICAL_READBACK_REQUIRED');
        }
        return ['entry' => $runtime->entries()->curatorRead($id)];
    }

    private static function call(string $name, array $arguments): array
    {
        $request = new \WP_REST_Request('POST', '/nhk/v1/mcp');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body((string) wp_json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => (object) $arguments]]));
        $response = rest_do_request($request);
        if (is_wp_error($response)) throw new \RuntimeException($response->get_error_message());
        $data = $response->get_data();
        $result = $data['result'] ?? [];
        if ($response->get_status() >= 400 || isset($data['error']) || ($result['isError'] ?? false)
            || !is_array($result['structuredContent'] ?? null)) {
            throw new \RuntimeException((string) ($result['structuredContent']['error']['code']
                ?? $data['error']['data']['reason_code'] ?? $data['error']['message'] ?? 'DICTIONARY_OPERATION_FAILED'));
        }
        return $result['structuredContent'];
    }

    private static function captureAvailable(): bool
    {
        $env = wp_get_environment_type();
        return $env !== 'staging' && ($env !== 'production' || DictionaryEditorialAdmission::activated());
    }

    private static function canEditExactly(): bool
    {
        return in_array(wp_get_environment_type(), ['local', 'development'], true)
            && current_user_can(SingleEntryPointPolicy::INTERNAL_CAPABILITY);
    }

    private static function canReview(): bool
    {
        return current_user_can(SingleEntryPointPolicy::INTERNAL_CAPABILITY) && current_user_can('nhk_approve_proposals');
    }

    private static function form(string $operation, string $id = '', int $revision = 0): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field(self::ACTION);
        foreach (['action' => self::ACTION, 'operation' => $operation, 'entry' => $id,
            'revision' => (string) $revision, 'request_id' => wp_generate_uuid4()] as $name => $value) self::hidden($name, $value);
    }

    private static function button(string $label): void
    {
        echo '<p><button class="button button-primary">' . esc_html($label) . '</button></p></form>';
    }

    private static function area(string $name, string $label, string $value = ''): void
    {
        echo '<p><label>' . esc_html($label) . '<br><textarea name="' . esc_attr($name)
            . '" class="large-text" rows="4" required>' . esc_textarea($value) . '</textarea></label></p>';
    }

    private static function input(string $name, string $label, string $value = ''): void
    {
        echo '<p><label>' . esc_html($label) . '<br><input name="' . esc_attr($name)
            . '" value="' . esc_attr($value) . '" required></label></p>';
    }

    private static function hidden(string $name, string $value): void
    {
        echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
    }

    private static function field(array $input, string $key, bool $multiline = false): string
    {
        if (!is_string($input[$key] ?? null)) return '';
        $value = wp_unslash($input[$key]);
        return $multiline ? sanitize_textarea_field($value) : sanitize_text_field($value);
    }

    private static function url(array $args = []): string
    {
        return add_query_arg(['page' => 'nhk-v3-dictionary'] + $args, admin_url('admin.php'));
    }

    private static function receiptKey(): string
    {
        return 'nhk_dictionary_admin_result_' . get_current_user_id();
    }
}
