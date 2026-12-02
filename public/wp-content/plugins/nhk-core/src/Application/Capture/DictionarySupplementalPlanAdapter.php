<?php
declare(strict_types=1);

namespace NHK\Core\Application\Capture;

use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Dictionary\{DictionaryCandidate, DictionaryCandidateState};
use NHK\Core\Domain\Governance\CommandCanonicalizer;

/** Capture orchestration for the existing Dictionary curator candidate workflow. */
final class DictionarySupplementalPlanAdapter implements SupplementalPlanAdapter
{
    /** @param callable(string):?DictionaryCandidate $candidateReader
     *  @param callable(string,int):array $mentionsReader
     *  @param callable(array):array $review
     *  @param callable(string):array $canonicalReadback
     *  @param callable(string):bool $can */
    public function __construct(private $candidateReader, private $mentionsReader, private $review, private $canonicalReadback, private $can) {}

    public function key(): string { return 'dictionary'; }
    public function operationFamilies(): array { return ['dictionary:candidate_review']; }

    public function plan(CaptureRecord $capture, array $operation): array
    {
        $input = is_array($operation['input'] ?? null) ? $operation['input'] : [];
        $candidateId = trim((string) ($input['candidate_id'] ?? ''));
        $revision = (int) ($input['expected_revision'] ?? 0);
        $decision = strtoupper(trim((string) ($input['decision'] ?? '')));
        $idempotencyKey = trim((string) ($input['idempotency_key'] ?? ''));
        $sourceKind = strtoupper(trim((string) ($input['source_kind'] ?? '')));
        $sourceId = trim((string) ($input['source_id'] ?? ''));
        if ($candidateId === '' || $revision < 1 || $idempotencyKey === '' || $sourceKind === '' || $sourceId === ''
            || !in_array($decision, ['ATTACH', 'CREATE_DRAFT', 'CREATE_ENTRY_WITH_SENSE', 'ADD_SENSE_TO_ENTRY', 'ADD_FORM_TO_ENTRY'], true)) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_DICTIONARY_REVIEW_BINDING_REQUIRED');
        }
        $candidate = is_callable($this->candidateReader) ? ($this->candidateReader)($candidateId) : null;
        if (!$candidate instanceof DictionaryCandidate || $candidate->revision !== $revision
            || !in_array($candidate->state, [DictionaryCandidateState::NEEDS_REVIEW, DictionaryCandidateState::AMBIGUOUS], true)) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_DICTIONARY_CANDIDATE_STALE_OR_NOT_REVIEWABLE');
        }
        $mentions = is_callable($this->mentionsReader) ? ($this->mentionsReader)($candidateId, 100) : [];
        $sourceMatched = false;
        foreach (is_array($mentions) ? $mentions : [] as $mention) {
            if (is_object($mention) && strtoupper((string) ($mention->sourceKind ?? '')) === $sourceKind
                && (string) ($mention->sourceId ?? '') === $sourceId
                && (string) ($mention->normalizedTerm ?? '') === $candidate->normalizedTerm) { $sourceMatched = true; break; }
        }
        if (!$sourceMatched) throw new \InvalidArgumentException('SUPPLEMENTAL_DICTIONARY_CAPTURE_SOURCE_MENTION_NOT_FOUND');
        $input['decision'] = $decision;
        $snapshot = ['candidate_id' => $candidate->candidateId, 'normalized_term' => $candidate->normalizedTerm,
            'context_hash' => $candidate->contextHash, 'raw_forms' => $candidate->rawForms, 'state' => $candidate->state,
            'context' => $candidate->context, 'suggestions' => $candidate->suggestions, 'revision' => $candidate->revision,
            'source_kind' => $sourceKind, 'source_id' => $sourceId];
        $candidateIdInPlan = 'dictionary-' . hash('sha256', CommandCanonicalizer::canonicalize([$capture->captureId, $capture->requestFingerprint, $snapshot, $input]));
        $fingerprint = hash('sha256', CommandCanonicalizer::canonicalize(['snapshot' => $snapshot, 'input' => $input]));
        return [
            'candidates' => [[
                'candidate_id' => $candidateIdInPlan, 'owner_adapter' => $this->key(), 'operation_family' => 'dictionary:candidate_review',
                'action' => $decision, 'canonical_id' => $candidate->candidateId, 'expected_revision' => $revision,
                'payload_fingerprint' => $fingerprint, 'owner_payload' => ['candidate' => $snapshot, 'review' => $input],
                'dependencies' => array_values(array_map('strval', (array) ($input['candidate_dependencies'] ?? []))),
                'provenance' => ['kind' => 'CAPTURE_DICTIONARY_CANDIDATE', 'capture_id' => $capture->captureId,
                    'source_kind' => $sourceKind, 'source_id' => $sourceId],
                'idempotency_key' => $idempotencyKey,
                'endpoint_bindings' => [],
                'readback' => ['candidate_id' => $candidate->candidateId, 'expected_revision' => $revision + 1,
                    'decision' => $decision, 'source_kind' => $sourceKind, 'source_id' => $sourceId],
            ]],
            'obligations' => ['dictionary.curation_readback' => ['state' => 'REQUIRED', 'candidate_ids' => [$candidateIdInPlan],
                'capture_id' => $capture->captureId, 'candidate_id' => $candidate->candidateId]],
        ];
    }

    public function apply(CaptureRecord $capture, array $candidate, array $authorization): array
    {
        if (($authorization['owner_confirmed'] ?? false) !== true || ($authorization['server_approval_verified'] ?? false) !== true
            || ($authorization['capture_id'] ?? '') !== $capture->captureId || !is_array($authorization['approval'] ?? null)) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_OWNER_CONFIRMATION_REQUIRED');
        }
        foreach (['nhk_internal_content_operations', 'nhk_curate_dictionary'] as $capability) {
            if (!is_callable($this->can) || !(bool) ($this->can)($capability)) throw new \RuntimeException('SUPPLEMENTAL_DICTIONARY_CAPABILITY_REQUIRED:' . $capability);
        }
        $review = is_array($candidate['owner_payload']['review'] ?? null) ? $candidate['owner_payload']['review'] : [];
        $snapshot = is_array($candidate['owner_payload']['candidate'] ?? null) ? $candidate['owner_payload']['candidate'] : [];
        $planFingerprint = trim((string) ($authorization['plan_fingerprint'] ?? ''));
        $candidateId = trim((string) ($candidate['candidate_id'] ?? ''));
        if (!preg_match('/^[a-f0-9]{64}$/i', $planFingerprint) || $candidateId === ''
            || !hash_equals((string) ($candidate['payload_fingerprint'] ?? ''), hash('sha256', CommandCanonicalizer::canonicalize(['snapshot' => $snapshot, 'input' => $review])))) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_DICTIONARY_FROZEN_PLAN_TAMPERED');
        }
        $current = is_callable($this->candidateReader) ? ($this->candidateReader)((string) ($snapshot['candidate_id'] ?? '')) : null;
        if (!$current instanceof DictionaryCandidate || $current->revision !== (int) ($snapshot['revision'] ?? 0)
            || $current->state !== (string) ($snapshot['state'] ?? '')) return ['status' => 'PARTIAL', 'reason' => 'SUPPLEMENTAL_DICTIONARY_CANDIDATE_REVISION_STALE'];
        $review['idempotency_key'] = 'capture-supplemental:' . hash('sha256', CommandCanonicalizer::canonicalize([$capture->captureId, $planFingerprint, $candidateId, (string) ($review['idempotency_key'] ?? '')]));
        $result = is_callable($this->review) ? ($this->review)($review) : null;
        if (!is_array($result)) return ['status' => 'PARTIAL', 'reason' => 'SUPPLEMENTAL_DICTIONARY_REVIEW_UNAVAILABLE'];
        $receipt = ['status' => 'VERIFIED', 'owner_result' => $result, 'canonical_id' => (string) ($snapshot['candidate_id'] ?? '')];
        $readback = $this->readBack($capture, $candidate, $receipt);
        return ($readback['status'] ?? '') === 'VERIFIED'
            ? ['status' => 'VERIFIED', 'canonical_readback' => $readback['canonical_readback'], 'owner_receipt' => $result]
            : ['status' => 'PARTIAL', 'reason' => (string) ($readback['reason'] ?? 'SUPPLEMENTAL_DICTIONARY_READBACK_FAILED'), 'owner_receipt' => $result];
    }

    public function readBack(CaptureRecord $capture, array $candidate, array $receipt): array
    {
        $expected = is_array($candidate['readback'] ?? null) ? $candidate['readback'] : [];
        $id = trim((string) ($expected['candidate_id'] ?? ''));
        $current = is_callable($this->candidateReader) ? ($this->candidateReader)($id) : null;
        if (!$current instanceof DictionaryCandidate || $current->revision !== (int) ($expected['expected_revision'] ?? 0)) return ['status' => 'BLOCKED', 'reason' => 'SUPPLEMENTAL_DICTIONARY_CANDIDATE_READBACK_MISMATCH'];
        $decision = is_array($current->suggestions['review_decision'] ?? null) ? $current->suggestions['review_decision'] : [];
        $expectedState = match ((string) ($expected['decision'] ?? '')) {
            'ATTACH', 'ADD_SENSE_TO_ENTRY', 'ADD_FORM_TO_ENTRY' => DictionaryCandidateState::RESOLVED_EXISTING,
            'CREATE_ENTRY_WITH_SENSE', 'CREATE_DRAFT' => in_array((string) ($decision['resolution']['action'] ?? ''), ['REUSE_EXISTING'], true) ? DictionaryCandidateState::RESOLVED_EXISTING : DictionaryCandidateState::PROPOSED_NEW,
            default => '',
        };
        if ($expectedState === '' || $current->state !== $expectedState) return ['status' => 'BLOCKED', 'reason' => 'SUPPLEMENTAL_DICTIONARY_DECISION_READBACK_MISMATCH'];
        $ownerReceipt = is_array($receipt['owner_receipt'] ?? null) ? $receipt['owner_receipt'] : (is_array($receipt['owner_result'] ?? null) ? $receipt['owner_result'] : []);
        $owner = is_callable($this->canonicalReadback) ? ($this->canonicalReadback)($current, (string) ($expected['decision'] ?? ''), $ownerReceipt) : [];
        if (!is_array($owner) || ($owner['status'] ?? '') !== 'VERIFIED') return ['status' => 'BLOCKED', 'reason' => 'SUPPLEMENTAL_DICTIONARY_OWNER_READBACK_UNVERIFIED'];
        return ['status' => 'VERIFIED', 'canonical_readback' => [
            'capture_id' => $capture->captureId, 'candidate_id' => $id, 'candidate_revision' => $current->revision,
            'candidate_state' => $current->state, 'decision' => $expected['decision'], 'owner' => $owner,
        ]];
    }
}
