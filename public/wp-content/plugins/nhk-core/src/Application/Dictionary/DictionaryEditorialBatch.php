<?php
declare(strict_types=1);

namespace NHK\Core\Application\Dictionary;

/** A batch is independent Capture calls, never a shared semantic transaction. */
final class DictionaryEditorialBatch
{
    /** @param callable(array):array $runOne @return array<string,mixed> */
    public function process(array $input, callable $runOne): array
    {
        $key = trim((string) ($input['idempotency_key'] ?? ''));
        $items = $input['dictionary_items'] ?? null;
        if ($key === '' || !is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 100) throw new \InvalidArgumentException('DICTIONARY_BATCH_INPUT_INVALID');
        if (array_diff(array_keys($input), ['idempotency_key', 'documentation_checkpoint', 'dictionary_items']) !== []) throw new \InvalidArgumentException('DICTIONARY_BATCH_SCOPE_INVALID');
        $seen = [];
        foreach ($items as $item) {
            $itemKey = is_array($item) ? trim((string) ($item['item_key'] ?? '')) : '';
            if (!is_array($item) || array_diff(array_keys($item), ['item_key', 'text', 'dictionary_owner_plan']) !== []) throw new \InvalidArgumentException('DICTIONARY_BATCH_ITEM_SCOPE_INVALID');
            if ($itemKey === '' || strlen($itemKey) > 80 || preg_match('/^[a-zA-Z0-9._-]+$/', $itemKey) !== 1) throw new \InvalidArgumentException('DICTIONARY_BATCH_ITEM_KEY_INVALID');
            if (isset($seen[$itemKey])) throw new \InvalidArgumentException('DICTIONARY_BATCH_ITEM_KEY_DUPLICATE');
            $seen[$itemKey] = true;
        }
        $out = [];
        $applied = 0;
        foreach ($items as $item) {
            $itemKey = (string) $item['item_key'];
            $packet = [
                'idempotency_key' => $key . ':' . $itemKey,
                'documentation_checkpoint' => $input['documentation_checkpoint'] ?? [],
                'purpose' => 'EDITORIAL', 'intent' => 'KNOWLEDGE_DELTA',
                'text' => $item['text'] ?? null,
                'dictionary_owner_plan' => $item['dictionary_owner_plan'] ?? [],
            ];
            $shapeCode = DictionaryEditorialAdmission::shapeCode($packet);
            if ($shapeCode !== null) {
                $out[] = ['item_key' => $itemKey, 'outcome' => 'BLOCKED', 'code' => $shapeCode];
                continue;
            }
            try { $result = $runOne($packet); }
            catch (\Throwable $error) { $result = ['isError' => true, 'structuredContent' => ['error' => ['code' => $error->getMessage()]]]; }
            $body = (array) ($result['structuredContent'] ?? []);
            $code = (string) (($body['error']['code'] ?? '') ?: '');
            $owner = (array) ($body['diagnostics']['dictionary_owner_apply'] ?? []);
            $checkpoint = (array) ($body['diagnostics']['dictionary_lexical_checkpoint'] ?? []);
            $readback = (array) ($checkpoint['canonical_readback'] ?? $owner['canonical_readback'] ?? $body['canonical_readback'] ?? []);
            $status = strtoupper(trim((string) ($owner['status'] ?? $body['status'] ?? '')));
            $verifiedOwner = in_array($status, ['APPLIED', 'REUSED'], true)
                && (isset($readback['entry_id']) || isset($readback['sense_id']) || isset($readback['entry']['entry_id'])
                    || isset($readback['sense']['sense_id']) || isset($readback['concept']['sense_id']));
            $draft = strtoupper((string) ($readback['entry']['status'] ?? $readback['sense']['status'] ?? '')) === 'DRAFT';
            $observedCandidates = (array) ($body['diagnostics']['dictionary_observation']['candidate_terms'] ?? []);
            $hasCandidate = array_filter($observedCandidates, static fn (mixed $row): bool => is_array($row) && trim((string) ($row['candidate_id'] ?? '')) !== '') !== [];
            if (($result['isError'] ?? false) === true) {
                $outcome = match (true) {
                    str_contains($code, 'AMBIGUOUS') => 'AMBIGUOUS',
                    str_contains($code, 'DUPLICATE') => 'DUPLICATE',
                    str_contains($code, 'REVIEW') => 'REVIEW_REQUIRED',
                    default => 'BLOCKED',
                };
            } elseif ($verifiedOwner) {
                $outcome = $status === 'REUSED' ? 'REUSED_EXISTING' : ($draft ? 'NEW_DRAFT' : 'APPLIED');
            } elseif ($hasCandidate) {
                $outcome = 'NEW_CANDIDATE';
            } else {
                $outcome = $status === 'REVIEW_REQUIRED' ? 'REVIEW_REQUIRED' : 'BLOCKED';
                if ($code === '' && $status === 'APPLIED') $code = 'DICTIONARY_OWNER_READBACK_UNAVAILABLE';
            }
            if (in_array($outcome, ['APPLIED', 'NEW_DRAFT'], true)) ++$applied;
            $out[] = ['item_key' => $itemKey, 'outcome' => $outcome, 'capture_id' => $body['capture_id'] ?? null, 'canonical_readback' => $readback, 'code' => $code !== '' ? $code : null];
        }
        return ['status' => 'BATCH_PROCESSED', 'item_count' => count($items), 'applied_count' => $applied, 'items' => $out];
    }
}
