<?php
declare(strict_types=1);

namespace NHK\Core\Application\Capture;

use NHK\Core\Contracts\Capture\CaptureRepository;
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Governance\CommandCanonicalizer;
use NHK\Core\Application\Governance\StagingAcceptanceScopeVerifier;

/** Persists a cross-owner review plan; canonical owners are not mutated here. */
final class UniversalSupplementalPlanService
{
    public function __construct(
        private CaptureRepository $captures,
        private SupplementalPlanAdapterRegistry $adapters,
        private SupplementalPlanManifest $manifestBuilder,
        private ?StagingAcceptanceScopeVerifier $approvalVerifier = null,
        private $outcomeVerifier = null,
    ) {}

    /** @param list<array<string,mixed>> $operations @return array<string,mixed> */
    public function plan(string $captureId, int $expectedRevision, string $idempotencyKey, array $operations): array
    {
        $capture = $this->captures->findById($captureId);
        if (!$capture instanceof CaptureRecord) throw new \InvalidArgumentException('CAPTURE_NOT_FOUND');
        if (($capture->context['purpose'] ?? '') !== 'MIXED') throw new \InvalidArgumentException('SUPPLEMENTAL_CAPTURE_PURPOSE_INVALID');
        $key = trim($idempotencyKey);
        if ($key === '' || strlen($key) > 191) throw new \InvalidArgumentException('SUPPLEMENTAL_IDEMPOTENCY_KEY_INVALID');
        $inputFingerprint = hash('sha256', CommandCanonicalizer::canonicalize(['operations' => $operations]));
        $state = is_array($capture->context['universal_supplemental_plan'] ?? null) ? $capture->context['universal_supplemental_plan'] : [];
        $current = is_array($state['current'] ?? null) ? $state['current'] : null;
        if ($current !== null && ($current['idempotency_key'] ?? '') === $key) {
            if (!hash_equals((string) ($current['input_fingerprint'] ?? ''), $inputFingerprint)) throw new \InvalidArgumentException('SUPPLEMENTAL_IDEMPOTENCY_CONFLICT');
            return $this->packet($current, true);
        }
        if ($capture->revision !== $expectedRevision) throw new \InvalidArgumentException('SUPPLEMENTAL_CAPTURE_REVISION_STALE');
        $outcome = $capture->context['outcome_obligations'] ?? null;
        if (!is_array($outcome) || ($outcome['capture_id'] ?? '') !== $capture->captureId
            || ($outcome['request_fingerprint'] ?? '') !== $capture->requestFingerprint
            || !preg_match('/^[a-f0-9]{64}$/i', (string) ($outcome['fingerprint'] ?? ''))) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_OUTCOME_PLAN_UNVERIFIED');
        }
        $ownerPlan = $this->adapters->plan($capture, $operations);
        $nextRevision = $capture->revision + 1;
        $manifest = $this->manifestBuilder->build(
            $capture->captureId, $capture->requestFingerprint, $nextRevision, (string) $outcome['fingerprint'],
            $ownerPlan['candidates'], $ownerPlan['obligations'],
        );
        $createdAt = gmdate('Y-m-d\TH:i:s\Z');
        $entry = [
            'status' => 'READY_FOR_OWNER_APPROVAL', 'idempotency_key' => $key,
            'input_fingerprint' => $inputFingerprint, 'planned_from_revision' => $capture->revision,
            'capture_revision' => $nextRevision, 'last_internal_revision' => $nextRevision, 'created_at' => $createdAt,
            'operations' => $operations, 'manifest' => $manifest['manifest'],
            'fingerprint' => $manifest['fingerprint'], 'approval' => null, 'candidate_receipts' => [],
        ];
        $history = array_values(array_filter((array) ($state['history'] ?? []), 'is_array'));
        if ($current !== null) {
            $current['superseded_at'] = $createdAt;
            $history[] = $current;
        }
        $context = array_replace($capture->context, ['universal_supplemental_plan' => ['current' => $entry, 'history' => $history]]);
        $receipts = CapturePhaseReceiptReducer::append($capture->phaseReceipts, 'SUPPLEMENTAL_PLAN', [
            'status' => 'COMPLETED', 'result' => 'READY_FOR_OWNER_APPROVAL', 'fingerprint' => $entry['fingerprint'],
            'planned_from_revision' => $capture->revision, 'revision' => $nextRevision,
        ]);
        $saved = $this->captures->save(new CaptureRecord(
            $capture->captureId, $capture->idempotencyKey, $capture->requestFingerprint,
            $capture->stage, $capture->status, $capture->articleId, $capture->articleStateToken,
            $capture->assets, $context, $capture->diagnostics, $receipts, $nextRevision,
            $capture->createdAt, gmdate('Y-m-d H:i:s.u'),
        ));
        return $this->packet($entry, false) + ['persisted_capture_revision' => $saved->revision];
    }

    /** @param list<string> $approvedCandidateIds @return array<string,mixed> */
    public function confirm(
        string $captureId,
        int $expectedRevision,
        string $fingerprint,
        array $approvedCandidateIds,
        bool $confirmed,
        string $actorId,
    ): array {
        $capture = $this->requireCapture($captureId);
        if (!$confirmed) throw new \InvalidArgumentException('SUPPLEMENTAL_OWNER_CONFIRMATION_REQUIRED');
        if ($expectedRevision !== $capture->revision) throw new \InvalidArgumentException('SUPPLEMENTAL_CAPTURE_REVISION_STALE');
        $state = $this->currentPlan($capture);
        $entry = $state['current'];
        if (!hash_equals((string) ($entry['fingerprint'] ?? ''), strtolower(trim($fingerprint)))) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_APPROVAL_FINGERPRINT_MISMATCH');
        }
        $candidateIds = array_values(array_map('strval', array_keys((array) ($entry['manifest']['candidates'] ?? []))));
        sort($candidateIds, SORT_STRING);
        $approvedCandidateIds = array_values(array_unique(array_map('strval', $approvedCandidateIds)));
        sort($approvedCandidateIds, SORT_STRING);
        if ($candidateIds === [] || $candidateIds !== $approvedCandidateIds) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_APPROVAL_CANDIDATE_SET_MISMATCH');
        }
        $actorId = trim($actorId);
        if ($actorId === '') throw new \InvalidArgumentException('SUPPLEMENTAL_APPROVAL_ACTOR_REQUIRED');
        if ($this->approvalVerifier === null) throw new \RuntimeException('SUPPLEMENTAL_APPROVAL_SIGNER_UNAVAILABLE');
        $existing = is_array($entry['owner_confirmation'] ?? null) ? $entry['owner_confirmation'] : null;
        if ($existing !== null && hash_equals((string) ($existing['fingerprint'] ?? ''), $fingerprint)
            && ($existing['candidate_ids'] ?? []) === $candidateIds && ($existing['actor_id'] ?? '') === $actorId) {
            return ['status' => 'CONFIRMED', 'fingerprint' => $fingerprint, 'capture_revision' => $capture->revision, 'replay' => true];
        }
        if ($existing !== null) throw new \InvalidArgumentException('SUPPLEMENTAL_OWNER_CONFIRMATION_ALREADY_RECORDED');
        $confirmation = [
            'capture_id' => $capture->captureId,
            'request_fingerprint' => $capture->requestFingerprint,
            'plan_fingerprint' => $fingerprint,
            'plan_capture_revision' => (int) ($entry['capture_revision'] ?? 0),
            'confirmed_at_revision' => $capture->revision,
            'candidate_ids' => $candidateIds,
            'actor_id' => $actorId,
            'confirmed_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        $approval = $this->approvalVerifier->issueForUniversalSupplementalPlanApproval(
            $capture, (array) ($entry['manifest'] ?? []), $fingerprint, $actorId,
        );
        $entry['status'] = 'OWNER_CONFIRMED';
        $entry['owner_confirmation'] = $confirmation;
        $entry['approval'] = $approval;
        return $this->saveState($capture, $state, $entry, 'SUPPLEMENTAL_OWNER_CONFIRMATION', 'OWNER_CONFIRMED')
            + ['status' => 'CONFIRMED', 'fingerprint' => $fingerprint, 'approval' => $approval, 'replay' => false];
    }

    /** @return array<string,mixed> */
    public function apply(string $captureId, int $expectedRevision, string $fingerprint): array
    {
        $capture = $this->requireCapture($captureId);
        if ($expectedRevision !== $capture->revision) throw new \InvalidArgumentException('SUPPLEMENTAL_CAPTURE_REVISION_STALE');
        $state = $this->currentPlan($capture);
        $entry = $state['current'];
        if (!hash_equals((string) ($entry['fingerprint'] ?? ''), strtolower(trim($fingerprint)))) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_APPLY_FINGERPRINT_MISMATCH');
        }
        $confirmation = is_array($entry['owner_confirmation'] ?? null) ? $entry['owner_confirmation'] : [];
        $approval = is_array($entry['approval'] ?? null) ? $entry['approval'] : [];
        if (!in_array(($entry['status'] ?? ''), ['OWNER_CONFIRMED', 'APPLYING', 'PARTIAL', 'APPLIED'], true)
            || !hash_equals((string) ($confirmation['plan_fingerprint'] ?? ''), $fingerprint)
            || !hash_equals((string) ($confirmation['capture_id'] ?? ''), $capture->captureId)
            || !hash_equals((string) ($confirmation['request_fingerprint'] ?? ''), $capture->requestFingerprint)) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_OWNER_CONFIRMATION_REQUIRED');
        }
        if ($this->approvalVerifier === null) throw new \RuntimeException('SUPPLEMENTAL_APPROVAL_SIGNER_UNAVAILABLE');
        if (!$this->approvalVerifier->verifyUniversalSupplementalPlanApproval(
            $approval, $capture, (array) ($entry['manifest'] ?? []), $fingerprint,
            (string) ($confirmation['actor_id'] ?? ''),
        )) throw new \InvalidArgumentException('SUPPLEMENTAL_APPROVAL_SIGNATURE_INVALID');
        $manifest = (array) ($entry['manifest'] ?? []);
        $candidates = (array) ($manifest['candidates'] ?? []);
        $receipts = is_array($entry['candidate_receipts'] ?? null) ? $entry['candidate_receipts'] : [];
        foreach ((array) ($manifest['execution_order'] ?? []) as $candidateId) {
            $candidateId = (string) $candidateId;
            $candidate = $candidates[$candidateId] ?? null;
            if (!is_array($candidate)) throw new \UnexpectedValueException('SUPPLEMENTAL_CANDIDATE_MISSING');
            if (isset($receipts[$candidateId]) && ($receipts[$candidateId]['status'] ?? '') === 'VERIFIED') {
                // Persisted Capture receipts wrap the owner adapter receipt.
                // Re-read the exact owner packet so replay uses the same
                // canonical contract as the first apply, rather than passing
                // Capture bookkeeping fields into an adapter.
                $ownerReceipt = is_array($receipts[$candidateId]['receipt'] ?? null)
                    ? $receipts[$candidateId]['receipt']
                    : $receipts[$candidateId];
                $verified = $this->adapters->readBack($capture, $candidate, $ownerReceipt);
                if (($verified['status'] ?? '') !== 'VERIFIED') {
                    $receipts[$candidateId] = ['status' => 'BLOCKED', 'reason' => (string) ($verified['reason'] ?? 'CANONICAL_READBACK_UNVERIFIED')];
                    $entry['candidate_receipts'] = $receipts;
                    $entry['status'] = 'PARTIAL';
                    $saved = $this->saveState($capture, $state, $entry, 'SUPPLEMENTAL_APPLY', 'PARTIAL');
                    return ['status' => 'PARTIAL', 'fingerprint' => $fingerprint, 'capture_revision' => $saved['persisted_capture_revision'], 'candidate_receipts' => $receipts];
                }
                continue;
            }
            $dependencies = array_values(array_map('strval', (array) ($candidate['dependencies'] ?? [])));
            $dependencyReadbacks = [];
            foreach ($dependencies as $dependency) {
                if (($receipts[$dependency]['status'] ?? '') !== 'VERIFIED') {
                    $receipts[$candidateId] = ['status' => 'BLOCKED', 'reason' => 'SUPPLEMENTAL_DEPENDENCY_NOT_VERIFIED'];
                    continue 2;
                }
                $dependencyReadbacks[$dependency] = $receipts[$dependency]['receipt']['canonical_readback'] ?? [];
            }
            $entry['status'] = 'APPLYING';
            $result = $this->adapters->apply($capture, $candidate, [
                'capture_id' => $capture->captureId, 'request_fingerprint' => $capture->requestFingerprint,
                'capture_revision' => (int) ($manifest['capture_revision'] ?? 0), 'plan_fingerprint' => $fingerprint,
                'candidate_id' => $candidateId, 'dependency_readbacks' => $dependencyReadbacks,
                'owner_confirmed' => true, 'confirmed_by' => (string) ($confirmation['actor_id'] ?? ''),
                'approval' => $approval, 'server_approval_verified' => true,
                'idempotency_key' => (string) ($candidate['idempotency_key'] ?? ''),
            ]);
            if (($result['status'] ?? '') === 'VERIFIED' && is_array($result['canonical_readback'] ?? null)) {
                $receipts[$candidateId] = ['status' => 'VERIFIED', 'receipt' => $result, 'verified_at' => gmdate('Y-m-d\TH:i:s\Z')];
            } else {
                $receipts[$candidateId] = ['status' => 'BLOCKED', 'reason' => (string) ($result['reason'] ?? $result['status'] ?? 'OWNER_APPLY_UNVERIFIED')];
            }
            $entry['candidate_receipts'] = $receipts;
            $entry['status'] = 'PARTIAL';
            $saved = $this->saveState($capture, $state, $entry, 'SUPPLEMENTAL_APPLY', (string) $receipts[$candidateId]['status']);
            $capture = $this->requireCapture($captureId);
            $state = $this->currentPlan($capture);
            $entry = $state['current'];
            $receipts = is_array($entry['candidate_receipts'] ?? null) ? $entry['candidate_receipts'] : [];
        }
        $complete = true;
        foreach ($candidates as $candidateId => $_candidate) {
            if (($receipts[$candidateId]['status'] ?? '') !== 'VERIFIED') { $complete = false; break; }
        }
        $entry['candidate_receipts'] = $receipts;
        $completion = ['status' => 'BLOCKED', 'reason' => 'SUPPLEMENTAL_CANDIDATE_READBACK_INCOMPLETE'];
        if ($complete) {
            if (!is_callable($this->outcomeVerifier)) {
                $completion = ['status' => 'BLOCKED', 'reason' => 'SUPPLEMENTAL_OUTCOME_VERIFIER_UNAVAILABLE'];
                $complete = false;
            } else {
                $verified = ($this->outcomeVerifier)($capture, $manifest, $receipts);
                $completion = $this->validateCompletion($manifest, $verified);
                $complete = ($completion['status'] ?? '') === 'VERIFIED';
            }
        }
        $entry['completion_receipt'] = $completion;
        $nextStatus = $complete ? 'APPLIED' : 'PARTIAL';
        if (($entry['status'] ?? '') === $nextStatus) {
            return ['status' => $nextStatus, 'fingerprint' => $fingerprint, 'capture_revision' => $capture->revision, 'persisted_capture_revision' => $capture->revision, 'candidate_receipts' => $receipts, 'completion' => $completion, 'replay' => true];
        }
        $entry['status'] = $nextStatus;
        $saved = $this->saveState($capture, $state, $entry, 'SUPPLEMENTAL_APPLY', $complete ? 'APPLIED' : 'PARTIAL');
        return ['status' => $complete ? 'APPLIED' : 'PARTIAL', 'fingerprint' => $fingerprint, 'capture_revision' => $saved['persisted_capture_revision'], 'persisted_capture_revision' => $saved['persisted_capture_revision'], 'candidate_receipts' => $receipts, 'completion' => $completion];
    }

    /** Re-verify persisted owner receipts through their canonical owner adapters without mutating Capture. */
    public function readBack(string $captureId, string $fingerprint): array
    {
        $capture = $this->requireCapture($captureId);
        $state = $this->currentPlan($capture);
        $entry = $state['current'];
        $fingerprint = strtolower(trim($fingerprint));
        if ($fingerprint === '' || !hash_equals((string) ($entry['fingerprint'] ?? ''), $fingerprint)) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_READBACK_FINGERPRINT_MISMATCH');
        }
        $manifest = (array) ($entry['manifest'] ?? []);
        if (($manifest['capture_id'] ?? '') !== $capture->captureId
            || ($manifest['request_fingerprint'] ?? '') !== $capture->requestFingerprint) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_READBACK_CAPTURE_BINDING_MISMATCH');
        }
        $candidateReceipts = is_array($entry['candidate_receipts'] ?? null) ? $entry['candidate_receipts'] : [];
        $readbacks = [];
        foreach ((array) ($manifest['execution_order'] ?? []) as $candidateId) {
            $candidateId = (string) $candidateId;
            $candidate = $manifest['candidates'][$candidateId] ?? null;
            $receipt = $candidateReceipts[$candidateId] ?? null;
            if (!is_array($candidate) || !is_array($receipt) || ($receipt['status'] ?? '') !== 'VERIFIED'
                || !is_array($receipt['receipt'] ?? null)) {
                $readbacks[$candidateId] = ['status' => 'BLOCKED', 'reason' => 'SUPPLEMENTAL_OWNER_RECEIPT_UNAVAILABLE'];
                continue;
            }
            $readbacks[$candidateId] = $this->adapters->readBack($capture, $candidate, $receipt['receipt']);
        }
        $completion = is_array($entry['completion_receipt'] ?? null) ? $entry['completion_receipt'] : ['status' => 'PENDING'];
        $complete = count($readbacks) === count((array) ($manifest['candidates'] ?? []))
            && ($completion['status'] ?? '') === 'VERIFIED';
        foreach ($readbacks as $readback) if (($readback['status'] ?? '') !== 'VERIFIED') { $complete = false; break; }
        return [
            'status' => $complete ? 'VERIFIED' : 'PARTIAL',
            'capture_id' => $capture->captureId,
            'capture_revision' => $capture->revision,
            'fingerprint' => $fingerprint,
            'plan_status' => (string) ($entry['status'] ?? ''),
            'candidate_readbacks' => $readbacks,
            'completion_receipt' => $completion,
        ];
    }

    private function requireCapture(string $captureId): CaptureRecord
    {
        $capture = $this->captures->findById($captureId);
        if (!$capture instanceof CaptureRecord) throw new \InvalidArgumentException('CAPTURE_NOT_FOUND');
        return $capture;
    }

    /** @return array{current:array<string,mixed>,history:list<array<string,mixed>>} */
    private function currentPlan(CaptureRecord $capture): array
    {
        $state = $capture->context['universal_supplemental_plan'] ?? null;
        $current = is_array($state) ? ($state['current'] ?? null) : null;
        if (!is_array($current)) throw new \InvalidArgumentException('SUPPLEMENTAL_PLAN_NOT_FOUND');
        return ['current' => $current, 'history' => array_values(array_filter((array) ($state['history'] ?? []), 'is_array'))];
    }

    /** @param array<string,mixed> $state @param array<string,mixed> $entry @return array<string,mixed> */
    private function saveState(CaptureRecord $capture, array $state, array $entry, string $phase, string $result): array
    {
        $entry['last_internal_revision'] = $capture->revision + 1;
        $receipts = CapturePhaseReceiptReducer::append($capture->phaseReceipts, $phase, [
            'status' => 'COMPLETED', 'result' => $result, 'fingerprint' => (string) ($entry['fingerprint'] ?? ''),
            'revision' => $capture->revision + 1,
        ]);
        $context = array_replace($capture->context, ['universal_supplemental_plan' => ['current' => $entry, 'history' => $state['history']]]);
        $saved = $this->captures->save(new CaptureRecord(
            $capture->captureId, $capture->idempotencyKey, $capture->requestFingerprint, $capture->stage,
            $capture->status, $capture->articleId, $capture->articleStateToken, $capture->assets,
            $context, $capture->diagnostics, $receipts, $capture->revision + 1, $capture->createdAt, gmdate('Y-m-d H:i:s.u'),
        ));
        return ['persisted_capture_revision' => $saved->revision];
    }

    /** @param array<string,mixed> $entry @return array<string,mixed> */
    private function packet(array $entry, bool $replay): array
    {
        return [
            'status' => $entry['status'], 'capture_revision' => (int) ($entry['capture_revision'] ?? 0),
            'fingerprint' => (string) ($entry['fingerprint'] ?? ''), 'manifest' => $entry['manifest'] ?? [], 'replay' => $replay,
        ];
    }

    /** @param array<string,mixed> $manifest @param mixed $result @return array<string,mixed> */
    private function validateCompletion(array $manifest, mixed $result): array
    {
        if (!is_array($result) || ($result['status'] ?? '') !== 'VERIFIED' || !is_array($result['obligations'] ?? null)) {
            return ['status' => 'BLOCKED', 'reason' => 'SUPPLEMENTAL_OUTCOME_READBACK_UNVERIFIED'];
        }
        $actual = $result['obligations'];
        foreach ((array) ($manifest['obligations'] ?? []) as $key => $obligation) {
            if (!is_array($obligation)) return ['status' => 'BLOCKED', 'reason' => 'SUPPLEMENTAL_OBLIGATION_INVALID'];
            $state = strtoupper(trim((string) ($obligation['state'] ?? '')));
            if (!in_array($state, ['REQUIRED', 'CONDITIONAL'], true)) continue;
            $receipt = $actual[$key] ?? null;
            if (!is_array($receipt)) return ['status' => 'BLOCKED', 'reason' => 'SUPPLEMENTAL_REQUIRED_OBLIGATION_UNVERIFIED', 'obligation' => (string) $key];
            $receiptStatus = strtoupper(trim((string) ($receipt['status'] ?? '')));
            if ($receiptStatus === 'VERIFIED') continue;
            if ($state === 'CONDITIONAL' && $receiptStatus === 'NOT_APPLICABLE'
                && trim((string) ($receipt['reason'] ?? '')) !== '') continue;
            return ['status' => 'BLOCKED', 'reason' => 'SUPPLEMENTAL_REQUIRED_OBLIGATION_UNVERIFIED', 'obligation' => (string) $key];
        }
        return ['status' => 'VERIFIED', 'obligations' => $actual, 'verified_at' => gmdate('Y-m-d\\TH:i:s\\Z')];
    }
}
