<?php
declare(strict_types=1);

namespace NHK\Core\Application\Dictionary;

use NHK\Core\Domain\Dictionary\{DictionaryConcept, LexicalEntry};

/** Bounded, read-only composition of lexical and owner-backed enrichment state. */
final class DictionaryEnrichmentAudit
{
    public function __construct(private object $entries, private object $concepts, private $coverage, private $ownerResolver, private $relatedProjection = null, private $lexicalMentions = null) {}

    /** @return array<string,mixed> */
    public function audit(int $limit, ?string $cursor = null, ?string $entryId = null, ?string $senseId = null, bool $publicOnly = true): array
    {
        $limit = max(1, min(100, $limit));
        $offset = $this->decodeCursor($cursor);
        if ($entryId !== null && method_exists($this->entries, 'findById')) {
            $entries = [$this->entries->findById($entryId)];
        } elseif ($senseId !== null && method_exists($this->entries, 'findDurableForConcept')) {
            $entries = [$this->entries->findDurableForConcept($senseId)];
        } elseif (method_exists($this->entries, 'listEntriesForAudit')) {
            $entries = $this->entries->listEntriesForAudit($limit + 1, $offset, $publicOnly);
        } else {
            $entries = $this->listEntries($limit + 1, $offset);
        }
        $hasMore = count($entries) > $limit;
        if ($hasMore) $entries = array_slice($entries, 0, $limit);
        $items = [];
        foreach ($entries as $entry) {
            if (!$entry instanceof LexicalEntry || ($entryId !== null && $entry->entryId !== $entryId)) continue;
            if ($publicOnly && $entry->status !== DictionaryConcept::APPROVED) continue;
            $senses = method_exists($this->entries, 'listSenses') ? (array) $this->entries->listSenses($entry) : [];
            $sensePackets = [];
            $forms = $this->forms(method_exists($this->entries, 'listForms') ? (array) $this->entries->listForms($entry) : []);
            foreach ($senses as $sense) {
                if (!$sense instanceof DictionaryConcept || ($senseId !== null && $sense->conceptId !== $senseId)) continue;
                if ($publicOnly && !$sense->approved()) continue;
                $reference = method_exists($this->entries, 'semanticReference') ? (array) $this->entries->semanticReference($entry->entryId, $sense->conceptId) : ['status' => 'ABSENT'];
                $persistedReference = $this->reference($reference);
                $ownerHint = $this->ownerHint($sense);
                $ownerContext = ['persisted_semantic_reference' => $persistedReference, 'semantic_reference' => $persistedReference, 'owner_hint' => $ownerHint, 'entry_id' => $entry->entryId];
                $resolved = is_callable($this->ownerResolver) ? (array) ($this->ownerResolver)($sense, $ownerContext) : (new DictionaryEnrichmentOwnerResolver())->resolve($sense, $ownerContext);
                $ownerType = trim((string) ($resolved['target']['type'] ?? ''));
                $ownerId = trim((string) ($resolved['target']['id'] ?? ''));
                $coverage = ($ownerType !== '' && $ownerId !== '' && is_callable($this->coverage)) ? (array) ($this->coverage)($ownerType, $ownerId, ['entry_id' => $entry->entryId, 'sense_id' => $sense->conceptId]) : [];
                $labels = method_exists($this->concepts, 'listLabels') ? (array) $this->concepts->listLabels($sense->conceptId, true) : [];
                $approvedLegacy = array_values(array_filter((array) ($sense->context['approved_legacy_labels'] ?? []), static fn (mixed $label): bool => is_string($label) || (is_array($label) && in_array((string) ($label['source'] ?? 'approved'), ['approved', 'legacy', 'curated'], true))));
                $mentions = (array) ($coverage['mentions'] ?? ['status' => 'UNAVAILABLE', 'count' => 0]);
                $sensePackets[] = ['sense_id' => $sense->conceptId, 'preferred_form' => $sense->preferredLabel, 'definition' => $sense->definition, 'current_revision' => $entry->revision, 'persisted_semantic_reference' => $persistedReference, 'semantic_reference' => $persistedReference, 'owner_hint' => $ownerHint, 'owner_resolution' => $resolved, 'forms' => $forms, 'approved_legacy_labels' => $this->labels($approvedLegacy, $labels), 'coverage' => $coverage, 'mentions' => $mentions, 'related_terms' => $coverage['related_terms'] ?? ['status' => 'UNAVAILABLE']];
                $sensePackets[array_key_last($sensePackets)]['sense_revision'] = $sense->revision;
                $sensePackets[array_key_last($sensePackets)]['research_needs'] = $this->researchNeeds($sense, $forms, $resolved, $persistedReference, $coverage);
            }
            if ($sensePackets !== []) $items[] = ['entry_id' => $entry->entryId, 'preferred_form' => $entry->preferredForm, 'forms_count' => count($forms), 'sense_count' => count($sensePackets), 'persisted_semantic_reference' => count($sensePackets) === 1 ? $sensePackets[0]['persisted_semantic_reference'] : ['status' => 'AMBIGUOUS'], 'semantic_reference' => count($sensePackets) === 1 ? $sensePackets[0]['persisted_semantic_reference'] : ['status' => 'AMBIGUOUS'], 'coverage' => count($sensePackets) === 1 ? $sensePackets[0]['coverage'] : [], 'mentions' => count($sensePackets) === 1 ? $sensePackets[0]['mentions'] : ['status' => 'AMBIGUOUS'], 'senses' => $sensePackets, 'classification' => $this->classify($sensePackets), 'next_action' => $this->nextAction($sensePackets)];
        }
        return ['status' => 'AVAILABLE', 'read_only' => true, 'mutated' => false, 'items' => $items, 'next_cursor' => $hasMore ? $this->encodeCursor($offset + $limit) : null, 'has_more' => $hasMore];
    }

    private function listEntries(int $limit, int $offset): array
    {
        if (!method_exists($this->entries, 'listEntries')) return [];
        try {
            $reflection = new \ReflectionMethod($this->entries, 'listEntries');
            $result = $reflection->getNumberOfParameters() >= 2 ? $this->entries->listEntries($limit, $offset) : $this->entries->listEntries($limit + $offset);
            return $offset > 0 && $reflection->getNumberOfParameters() < 2 ? array_slice((array) $result, $offset) : (array) $result;
        } catch (\Throwable $error) {
            throw new \RuntimeException('DICTIONARY_ENRICHMENT_ENTRY_READ_FAILED', 0, $error);
        }
    }

    private function researchNeeds(DictionaryConcept $sense, array $forms, array $owner, array $reference, array $coverage): array
    {
        $mentions = is_callable($this->lexicalMentions) ? ($this->lexicalMentions)($sense->conceptId) : null;
        $context = $sense->context;
        $hasContext = array_filter(array_intersect_key($context, array_flip(['domain', 'usage_scope', 'region', 'community', 'scope', 'usage_note', 'usage_notes']))) !== [];
        $hasAlternate = array_filter($forms, static fn (array $form): bool => in_array($form['kind'], ['ALTERNATE', 'COLLOQUIAL', 'TECHNICAL', 'PHONETIC'], true)) !== [];
        $ownerState = (string) ($owner['classification'] ?? '');
        $referenceState = (string) ($reference['status'] ?? 'INVALID');
        $fields = [
            'definition' => trim($sense->definition) !== '' ? 'FOUND' : 'MISSING',
            'lexical_attestation' => $mentions === null ? 'UNAVAILABLE' : ($mentions === [] ? 'INSUFFICIENT_EVIDENCE' : 'FOUND'),
            'usage_context' => $hasContext ? 'FOUND' : 'NOT_RESEARCHED',
            'alternate_forms' => $hasAlternate ? 'FOUND' : 'NOT_RESEARCHED',
            'canonical_owner' => match (true) {
                $ownerState === 'AMBIGUOUS' || $referenceState === 'AMBIGUOUS' => 'CONFLICT',
                in_array($referenceState, ['INVALID', 'STALE'], true) => 'INSUFFICIENT_EVIDENCE',
                in_array($referenceState, ['AVAILABLE', 'PRESENT_VALID'], true) && $ownerState === 'EXACT_UNIQUE' => 'FOUND',
                default => 'INSUFFICIENT_EVIDENCE',
            },
        ];
        foreach (['media', 'video', 'articles'] as $type) {
            $packet = $coverage[$type] ?? [];
            $fields[$type] = match ((string) ($packet['status'] ?? '')) {
                'AVAILABLE_WITH_ITEMS' => 'FOUND',
                'AVAILABLE' => ($packet['count'] ?? 0) > 0 ? 'FOUND' : 'NOT_FOUND',
                'EMPTY', 'AVAILABLE_EMPTY' => 'NOT_FOUND',
                'AMBIGUOUS' => 'CONFLICT',
                'BLOCKED' => 'INSUFFICIENT_EVIDENCE',
                default => 'UNAVAILABLE',
            };
        }
        $questions = [
            'definition' => ['Nghĩa chuyên ngành nào đã được dùng?', 'Tài liệu kỹ thuật, catalogue, tư liệu lịch sử', 'Có định nghĩa ngắn với phạm vi xác định.'],
            'lexical_attestation' => ['Có thể đọc lại cách dùng ở đâu?', 'Mention, tài liệu gốc, ghi nhận của thợ hoặc cộng đồng', 'Có nguồn và vị trí xuất hiện có thể đọc lại.'],
            'usage_context' => ['Từ được dùng trong ngữ cảnh nào?', 'Tài liệu kỹ thuật và ngữ liệu cộng đồng', 'Xác định phạm vi dùng hoặc ghi rõ chưa đủ căn cứ.'],
            'alternate_forms' => ['Cách gọi khác nào có cùng nghĩa đã xác định?', 'Catalogue, ngữ liệu cùng ngôn ngữ hoặc tài liệu đối chiếu', 'Xác nhận cùng nghĩa hoặc kết thúc khi không có căn cứ.'],
            'canonical_owner' => ['Hồ sơ nào có đúng danh tính canonical?', 'Dictionary, Authority, Knowledge và Public Identity', 'Xác định một hồ sơ, mục từ độc lập hoặc chuyển duyệt khi còn mâu thuẫn.'],
            'media' => ['Có ảnh minh họa phù hợp đã được phép hiển thị?', 'Media và MediaUsage NHK', 'Tìm được ảnh đúng đối tượng hoặc kết thúc khi không có.'],
            'video' => ['Có video minh họa phù hợp?', 'Video NHK', 'Tìm được video đúng đối tượng hoặc kết thúc khi không có.'],
            'articles' => ['Có bài viết liên quan hữu ích?', 'Bài viết WordPress NHK', 'Tìm được bài phù hợp hoặc kết thúc khi không có.'],
        ];
        $searchPlan = [];
        foreach ($fields as $field => $status) {
            if ($status === 'FOUND' || $status === 'UNAVAILABLE') continue;
            [$question, $source, $stop] = $questions[$field];
            $searchPlan[] = ['field' => $field, 'question' => $question, 'target_source_family' => $source, 'query_seed' => $sense->preferredLabel, 'stop_condition' => $stop];
        }
        return ['fields' => $fields, 'search_plan' => $searchPlan];
    }

    private function reference(array $reference): array { $status = strtoupper(trim((string) ($reference['status'] ?? 'ABSENT'))); return ['status' => in_array($status, ['AVAILABLE', 'PRESENT_VALID', 'ABSENT', 'STALE', 'INVALID', 'AMBIGUOUS'], true) ? $status : 'INVALID', 'type' => $reference['type'] ?? null, 'id' => $reference['id'] ?? null, 'revision' => $reference['revision'] ?? null, 'source' => $reference['source'] ?? null]; }
    private function ownerHint(DictionaryConcept $sense): ?array
    {
        $hint = $sense->context['owner_hint'] ?? $sense->context['semantic_reference'] ?? null;
        if (!is_array($hint) || trim((string) ($hint['type'] ?? '')) === '' || trim((string) ($hint['id'] ?? '')) === '') {
            if ($sense->destinationType === null || $sense->destinationId === null || trim($sense->destinationType) === '' || trim($sense->destinationId) === '') return null;
            $hint = ['type' => $sense->destinationType, 'id' => $sense->destinationId, 'revision' => null, 'source' => 'LEGACY_CONCEPT_SNAPSHOT'];
        }
        return ['type' => trim((string) $hint['type']), 'id' => trim((string) $hint['id']), 'revision' => $hint['revision'] ?? null, 'source' => $hint['source'] ?? 'CONTEXT'];
    }
    private function forms(array $forms): array
    {
        $mapped = array_map(static fn (mixed $form): ?array => is_object($form)
            ? ['form' => (string) ($form->form ?? ''), 'kind' => (string) ($form->kind ?? 'ALTERNATE'), 'locale' => $form->locale ?? null]
            : (is_array($form) ? ['form' => (string) ($form['form'] ?? ''), 'kind' => (string) ($form['kind'] ?? 'ALTERNATE'), 'locale' => $form['locale'] ?? null] : null), $forms);
        return array_values(array_filter($mapped, static fn (?array $form): bool => $form !== null && trim($form['form']) !== ''));
    }
    private function labels(array $legacy, array $labels): array { $out = $legacy; foreach ($labels as $label) if (is_object($label)) $out[] = ['label' => $label->label, 'kind' => $label->kind, 'locale' => $label->locale, 'source' => 'approved']; elseif (is_array($label)) $out[] = $label; return $out; }
    private function classify(array $senses): string { foreach ($senses as $sense) { $status = $sense['semantic_reference']['status']; if ($status === 'AMBIGUOUS' || $sense['owner_resolution']['classification'] === 'AMBIGUOUS') return 'AMBIGUOUS'; if ($status === 'INVALID' || $status === 'STALE') return 'BLOCKED'; if ($status === 'ABSENT') return 'OWNER_GAP'; foreach ((array) ($sense['coverage'] ?? []) as $packet) if (($packet['status'] ?? '') === 'UNAVAILABLE' || ($packet['status'] ?? '') === 'BLOCKED') return 'OWNER_GAP'; if ($sense['forms'] === [] && $sense['approved_legacy_labels'] !== []) return 'LEXICAL_GAP'; } return 'COMPLETE'; }
    private function nextAction(array $senses): string { $classification = $this->classify($senses); return ['COMPLETE' => 'NONE', 'LEXICAL_GAP' => 'PLAN_FORMS', 'OWNER_GAP' => 'REVIEW_OWNER', 'AMBIGUOUS' => 'REVIEW_REQUIRED', 'BLOCKED' => 'BLOCKED'][$classification] ?? 'REVIEW_REQUIRED'; }
    private function encodeCursor(int $offset): string { return rtrim(strtr(base64_encode((string) $offset), '+/', '-_'), '='); }
    private function decodeCursor(?string $cursor): int { if ($cursor === null || $cursor === '') return 0; $decoded = base64_decode(strtr($cursor, '-_', '+/'), true); return is_string($decoded) && ctype_digit($decoded) ? max(0, (int) $decoded) : 0; }
}
