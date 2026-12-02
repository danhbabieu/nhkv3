<?php
declare(strict_types=1);

namespace NHK\Core\Application\Capture;

use NHK\Core\Application\Completion\CompletionCoordinator;
use NHK\Core\Application\Completion\OutcomeObligationCompiler;
use NHK\Core\Application\Graph\RelationshipOwnerContract;
use NHK\Core\Contracts\Capture\CaptureRepository;
use NHK\Core\Domain\Authority\CanonicalEntityTypeCatalog;
use NHK\Core\Domain\Capture\{CaptureRecord, CapturePurpose, CaptureStage, ContentIntent};
use NHK\Core\Domain\Governance\CommandCanonicalizer;
use NHK\Core\Shared\Uuid\UuidCodec;

/**
 * Capture-owned Authority operator state. It delegates planning and editorial
 * work to injected owners and never writes Authority, Graph or Proposal data.
 */
final class AuthorityCaptureService
{
    /** @param callable(array<string,mixed>,CaptureRecord):array<string,mixed> $planner @param (callable(array<string,mixed>,CaptureRecord):array<string,mixed>)|null $mixedEditorial @param (callable(CaptureRecord,array<string,mixed>,array<string>):array<string,mixed>)|null $applyPlan @param (callable(CaptureRecord,array<string,mixed>):array<string,mixed>)|null $mixedContinuation */
    public function __construct(private CaptureRepository $captures, private $planner, private $mixedEditorial = null, private $applyPlan = null, private $mixedContinuation = null, ?CompletionCoordinator $completion = null, private $scopeIssuer = null, private ?OutcomeObligationCompiler $outcomeObligationCompiler = null, private $retireStaleSupplement = null, private $reconcileSupplement = null, private $mixedCompletionReadback = null) { $this->completion = $completion ?? new CompletionCoordinator(); }

    private CompletionCoordinator $completion;

    /** @param array<string,mixed> $input */
    public function execute(array $input): CaptureRecord
    {
        $input = RelationshipOwnerContract::normalizeCapture($input);
        $key = trim((string) ($input['idempotency_key'] ?? ''));
        if ($key === '') throw new \InvalidArgumentException('Capture idempotency key is required.');
        $purpose = CapturePurposePolicy::resolve($input);
        if ($purpose === CapturePurpose::EDITORIAL) throw new \InvalidArgumentException('AUTHORITY_PURPOSE_CONFLICT');
        $intent = is_array($input['authority_intent'] ?? null) ? $input['authority_intent'] : [];
        $hasRelationshipOperations = CapturePurposePolicy::isRelationshipOnly($input);
        if (($intent['mode'] ?? '') !== 'PLAN' && !$hasRelationshipOperations) throw new \InvalidArgumentException('AUTHORITY_CONTINUATION_REQUIRED');
        $fingerprint = $this->fingerprint($input);
        $existing = $this->captures->findByIdempotencyKey($key);
        if ($existing !== null) {
            if (hash_equals($existing->requestFingerprint, $fingerprint)) return $existing;
            $previousInput = $existing->context['planning_input'] ?? null;
            if (!isset($existing->context['outcome_obligations']['request_fingerprint'])
                && is_array($previousInput)
                && hash_equals($existing->requestFingerprint, $this->fingerprint($input, false))
                && hash_equals($this->fingerprint($previousInput), $fingerprint)) return $existing;
            return $this->conflict($existing, $fingerprint);
        }

        $record = $this->captures->create(new CaptureRecord(
            UuidCodec::newV7(), $key, $fingerprint,
            CaptureStage::RECEIVED->value, 'RECEIVED', null, null, [], [
                'purpose' => $purpose->value,
                'raw_input' => trim((string) ($input['text'] ?? $input['content'] ?? '')),
                'subject_hints' => is_array($input['subject_hints'] ?? null) ? array_values($input['subject_hints']) : [],
                'observations' => is_array($input['observations'] ?? null) ? $input['observations'] : [],
                'metadata' => is_array($input['metadata'] ?? null) ? $input['metadata'] : [],
                'authority_intent' => is_array($input['authority_intent'] ?? null) ? $input['authority_intent'] : [],
                'relationship_operations' => $hasRelationshipOperations ? $input['relationship_operations'] : [],
                'documentation_checkpoint' => is_array($input['documentation_checkpoint'] ?? null) ? $input['documentation_checkpoint'] : [],
                'planning_input' => $input,
            ], [], []
        ));

        if ($hasRelationshipOperations) {
            $intent['mode'] = 'PLAN';
            $input['authority_intent'] = $intent;
        }
        $plan = ($this->planner)($input, $record);
        $editorial = [];
        if ($purpose === CapturePurpose::MIXED && !$hasRelationshipOperations && $this->requiresEditorialOwner($input, $plan)) {
            if (!is_callable($this->mixedEditorial)) throw new \RuntimeException('MIXED_EDITORIAL_OWNER_UNAVAILABLE');
            $editorial = ($this->mixedEditorial)($input, $record);
        }
        $context = $record->context;
        $context['authority_plan'] = $plan;
        $context['plan_fingerprint'] = (string) ($plan['plan_fingerprint'] ?? '');
        $context['planning_revision'] = $record->revision;
        $articleId = $editorial === [] ? null : (int) ($editorial['post_id'] ?? 0);
        if ($editorial !== [] && $articleId < 1) throw new \RuntimeException('ARTICLE_DRAFT_READBACK_UNAVAILABLE');
        if ($editorial !== []) $context['mixed_editorial'] = ['status' => 'PENDING_AUTHORITY', 'post_id' => $articleId];
        $context['outcome_obligations'] = $this->compileOutcome($record, $purpose, $input, $plan, $articleId);
        return $this->captures->save(new CaptureRecord(
            $record->captureId, $record->idempotencyKey, $record->requestFingerprint,
            CaptureStage::AUTHORITY_PLANNED->value, 'PLANNED', $articleId,
            $editorial === [] ? null : (string) ($editorial['state_token'] ?? ''),
            $record->assets, $context, ['authority_plan' => $plan], $record->phaseReceipts,
            $record->revision + 1, $record->createdAt, gmdate('Y-m-d H:i:s.u')
        ));
    }

    /** Build the canonical Authority/Graph supplemental owner plan without persisting a second Capture plan. */
    public function previewSupplement(string $captureId, array $input): array
    {
        $record = $this->captures->findById($captureId);
        if (!$record instanceof CaptureRecord) throw new \InvalidArgumentException('CAPTURE_NOT_FOUND');
        $expectedRevision = (int) ($input['authority_intent']['expected_capture_revision'] ?? 0);
        $operations = $input['relationship_operations'] ?? [];
        $requests = $input['authority_intent']['requests'] ?? [];
        $authorityTypes = array_column(CanonicalEntityTypeCatalog::definitions(), 'type');
        foreach ($requests as $request) {
            if (!is_array($request) || !in_array($request['entity_type'] ?? '', $authorityTypes, true)) {
                throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_TYPE_UNREGISTERED');
            }
            if (!empty($request['payload_delta']) && !($request['allow_create'] ?? false)
                && !UuidCodec::isValid((string) ($request['canonical_uuid'] ?? ''))) {
                throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_EXACT_UPDATE_REQUIRED');
            }
        }
        if (($record->context['purpose'] ?? '') !== CapturePurpose::MIXED->value
            || empty($record->context['authority_result']['approved_candidate_ids'])
            || trim((string) ($input['idempotency_key'] ?? '')) === ''
            || ($operations === [] && $requests === [])) {
            throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_PLAN_INVALID');
        }
        foreach ($operations as $operation) {
            if (!is_array($operation) || ($operation['relationship_kind'] ?? 'graph') !== 'graph' || ($operation['operation'] ?? '') !== 'ADD'
                || !in_array($operation['predicate'] ?? '', ['specimen_of', 'lists_specimen'], true)
                || empty($operation['evidence_refs']) || empty($operation['provenance'])) {
                throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_GRAPH_ADD_REQUIRED');
            }
        }
        if ($expectedRevision !== $record->revision) throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_REVISION_STALE');

        $planningInput = [
            'purpose' => CapturePurpose::MIXED->value,
            'authority_intent' => ['mode' => 'PLAN'] + ($requests !== [] ? ['requests' => $requests] : []),
            'relationship_operations' => $operations,
            'documentation_checkpoint' => $input['documentation_checkpoint'] ?? [],
        ];
        $plan = $this->buildSupplement($record, $planningInput, $record->revision + 1);
        $resolvedAuthority = count($plan['reuse'] ?? []) + count($plan['create_candidates'] ?? []) + count($plan['update_candidates'] ?? []);
        foreach ((array) ($plan['update_candidates'] ?? []) as $candidate) {
            $target = (string) ($candidate['canonical_uuid'] ?? '');
            if (!UuidCodec::isValid($target) || (int) ($candidate['expected_revision'] ?? 0) < 1
                || !in_array($target, array_column($requests, 'canonical_uuid'), true)) {
                throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_EXACT_UPDATE_REQUIRED');
            }
        }
        if (($plan['blockers'] ?? []) !== [] || ($plan['ambiguities'] ?? []) !== []
            || $resolvedAuthority < count($requests)
            || count($plan['relation_candidates'] ?? []) + count($plan['relation_reuse'] ?? []) < count($operations)) {
            return ['status' => 'BLOCKED', 'supplemental_plan' => $this->reapprovalPacket($record, $plan)];
        }
        return [
            'status' => 'PLANNED', 'capture_id' => $record->captureId,
            'source_revision' => $record->revision, 'planned_capture_revision' => $record->revision + 1,
            'input' => $planningInput, 'plan' => $plan,
            'supplemental_plan' => $this->reapprovalPacket($record, $plan),
        ];
    }

    /** Apply a frozen owner plan after aggregate approval, retaining the native Authority/Graph Governance path. */
    public function applyUniversalSupplement(
        string $captureId,
        int $expectedCurrentRevision,
        int $plannedCaptureRevision,
        array $planningInput,
        array $frozenPlan,
        array $approvedCandidateIds,
    ): array {
        $record = $this->captures->findById($captureId);
        if (!$record instanceof CaptureRecord) throw new \InvalidArgumentException('CAPTURE_NOT_FOUND');
        if ($record->revision !== $expectedCurrentRevision) throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_REVISION_STALE');
        if (($record->context['purpose'] ?? '') !== CapturePurpose::MIXED->value || $plannedCaptureRevision < 1) {
            throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_PLAN_INVALID');
        }
        $currentPlan = $this->buildSupplement($record, $planningInput, $plannedCaptureRevision);
        $frozenFingerprint = trim((string) ($frozenPlan['plan_fingerprint'] ?? ''));
        if ($frozenFingerprint === '' || !hash_equals($frozenFingerprint, (string) ($currentPlan['plan_fingerprint'] ?? ''))) {
            throw new PlanReapprovalRequired($this->reapprovalPacket($record, $currentPlan));
        }
        $packet = $this->reapprovalPacket($record, $currentPlan);
        if (!$this->sameIds($packet['candidate_ids'], $approvedCandidateIds)) {
            throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_APPROVAL_INCOMPLETE');
        }
        if (!is_callable($this->applyPlan)) throw new \RuntimeException('AUTHORITY_PLAN_EXECUTOR_UNAVAILABLE');
        $scope = is_callable($this->scopeIssuer) && $this->requiresMutationScope($currentPlan, $approvedCandidateIds)
            ? ($this->scopeIssuer)($record, $currentPlan, $approvedCandidateIds)
            : null;
        $ownerResult = $scope === null
            ? ($this->applyPlan)($record, $currentPlan, $approvedCandidateIds)
            : ($this->applyPlan)($record, $currentPlan, $approvedCandidateIds, $scope);
        $children = $this->completionChildren($currentPlan, $approvedCandidateIds, is_array($ownerResult) ? $ownerResult : []);
        $verified = $children !== [];
        foreach ($children as $child) if (($child['dependency_state'] ?? '') !== 'COMPLETE') { $verified = false; break; }
        if (!in_array(strtoupper((string) ($ownerResult['status'] ?? '')), ['APPLIED', 'READ_BACK_VERIFIED'], true)) $verified = false;
        return [
            'status' => $verified ? 'VERIFIED' : 'PARTIAL',
            'owner_plan_fingerprint' => $frozenFingerprint,
            'canonical_readback' => $verified ? ['capture_id' => $captureId, 'owners' => $children] : null,
            'owner_receipt' => $ownerResult,
        ];
    }

    /** Persist exact Authority and Graph requests beside the original Capture plan. */
    public function planSupplement(string $captureId, array $input): array
    {
        $record = $this->captures->findById($captureId);
        if (!$record instanceof CaptureRecord) throw new \InvalidArgumentException('CAPTURE_NOT_FOUND');
        $expectedRevision = (int) ($input['authority_intent']['expected_capture_revision'] ?? 0);
        $previous = $record->context['authority_supplemental_plan'] ?? null;
        $operations = $input['relationship_operations'] ?? [];
        $requests = $input['authority_intent']['requests'] ?? [];
        $authorityTypes = array_column(CanonicalEntityTypeCatalog::definitions(), 'type');
        foreach ($requests as $request) {
            if (!is_array($request) || !in_array($request['entity_type'] ?? '', $authorityTypes, true)) {
                throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_TYPE_UNREGISTERED');
            }
            if (!empty($request['payload_delta']) && !($request['allow_create'] ?? false)
                && !UuidCodec::isValid((string) ($request['canonical_uuid'] ?? ''))) {
                throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_EXACT_UPDATE_REQUIRED');
            }
        }
        $key = trim((string) ($input['idempotency_key'] ?? ''));
        if (($record->context['purpose'] ?? '') !== CapturePurpose::MIXED->value
            || empty($record->context['authority_result']['approved_candidate_ids'])
            || $key === '' || ($operations === [] && $requests === [])) {
            throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_PLAN_INVALID');
        }
        foreach ($operations as $operation) {
            if (($operation['relationship_kind'] ?? 'graph') !== 'graph' || ($operation['operation'] ?? '') !== 'ADD'
                || !in_array($operation['predicate'] ?? '', ['specimen_of', 'lists_specimen'], true)
                || empty($operation['evidence_refs']) || empty($operation['provenance'])) {
                throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_GRAPH_ADD_REQUIRED');
            }
        }

        $planningInput = [
            'purpose' => CapturePurpose::MIXED->value,
            'authority_intent' => ['mode' => 'PLAN'] + ($requests !== [] ? ['requests' => $requests] : []),
            'relationship_operations' => $operations,
            'documentation_checkpoint' => $input['documentation_checkpoint'] ?? [],
        ];
        if (is_array($previous) && ($previous['idempotency_key'] ?? '') === $key) {
            if ($previous['input'] !== $planningInput) throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_IDEMPOTENCY_CONFLICT');
            return $this->supplementalPacket($record, $previous);
        }
        if ($expectedRevision !== $record->revision) throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_REVISION_STALE');

        $plan = $this->buildSupplement($record, $planningInput, $record->revision + 1);
        $resolvedAuthority = count($plan['reuse'] ?? []) + count($plan['create_candidates'] ?? []) + count($plan['update_candidates'] ?? []);
        foreach ((array) ($plan['update_candidates'] ?? []) as $candidate) {
            $target = (string) ($candidate['canonical_uuid'] ?? '');
            if (!UuidCodec::isValid($target) || (int) ($candidate['expected_revision'] ?? 0) < 1
                || !in_array($target, array_column($requests, 'canonical_uuid'), true)) {
                throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_EXACT_UPDATE_REQUIRED');
            }
        }
        if (($plan['blockers'] ?? []) !== [] || ($plan['ambiguities'] ?? []) !== []
            || $resolvedAuthority < count($requests)
            || count($plan['relation_candidates'] ?? []) + count($plan['relation_reuse'] ?? []) < count($operations)) {
            return ['status' => 'BLOCKED', 'supplemental_plan' => $this->reapprovalPacket($record, $plan)];
        }
        if (isset($previous['result'])) {
            if (!is_callable($this->retireStaleSupplement)
                || !($this->retireStaleSupplement)($record, $previous)) {
                throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_PLAN_ALREADY_SUBMITTED');
            }
        }
        $supplement = ['idempotency_key' => $key, 'capture_revision' => $record->revision + 1, 'input' => $planningInput, 'plan' => $plan];
        if (isset($previous['result'])) {
            $supplement['superseded'] = [
                'plan_fingerprint' => $previous['plan']['plan_fingerprint'],
                'result' => $previous['result'],
                'prior' => $previous['superseded'] ?? null,
            ];
        }
        $saved = $this->saveSupplement($record, $supplement);
        return $this->supplementalPacket($saved, $supplement);
    }

    private function buildSupplement(CaptureRecord $record, array $input, int $revision): array
    {
        $input['_supplemental_planning_revision'] = $revision;
        $plan = ($this->planner)($input, $record);
        // Hash the complete normalized plan after Graph candidates and their
        // canonical dependency revisions have been added by the owner.
        $plan['plan_fingerprint'] = hash('sha256', CommandCanonicalizer::canonicalize([
            $record->captureId, $record->requestFingerprint, $revision, $input, $plan,
        ]));
        return $plan;
    }

    private function supplementalPacket(CaptureRecord $record, array $supplement): array
    {
        return [
            'status' => isset($supplement['result']) ? 'SUBMITTED' : 'PLANNED',
            'capture_revision' => $record->revision,
            'supplemental_plan' => $this->reapprovalPacket($record, $supplement['plan']),
            'result' => $supplement['result'] ?? null,
        ];
    }

    private function saveSupplement(CaptureRecord $record, array $supplement, ?array $completion = null): CaptureRecord
    {
        $diagnostics = $record->diagnostics;
        $phaseReceipts = $record->phaseReceipts;
        if ($completion !== null) {
            $diagnostics['completion'] = $completion;
            $phaseReceipts = CapturePhaseReceiptReducer::append($phaseReceipts, 'FINAL_READBACK', [
                'status' => 'COMPLETED', 'result' => 'VERIFIED', 'revision' => $record->revision,
            ]);
        }
        return $this->captures->save(new CaptureRecord(
            $record->captureId, $record->idempotencyKey, $record->requestFingerprint, $record->stage, $completion === null ? $record->status : 'COMPLETE',
            $record->articleId, $record->articleStateToken, $record->assets,
            array_replace($record->context, ['authority_supplemental_plan' => $supplement]),
            $diagnostics, $phaseReceipts, $record->revision + 1, $record->createdAt, gmdate('Y-m-d H:i:s.u'),
        ));
    }

    private function approveSupplement(CaptureRecord $record, array $supplement, array $intent, array $approvedIds): CaptureRecord
    {
        $packet = $this->reapprovalPacket($record, $supplement['plan']);
        if (!$this->sameIds($packet['candidate_ids'], $approvedIds)) throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_APPROVAL_INCOMPLETE');
        if (isset($supplement['result'])) {
            if (!is_callable($this->reconcileSupplement)) return $record;
            $receipts = ($this->reconcileSupplement)($record, $supplement);
            if ($receipts !== ($supplement['graph_readback'] ?? [])) {
                $supplement['graph_readback'] = $receipts;
                $record = $this->saveSupplement($record, $supplement);
            }
            if ($record->status === 'COMPLETE' || !is_callable($this->mixedCompletionReadback)) return $record;
            $completion = ($this->mixedCompletionReadback)($record);
            return ($completion['complete'] ?? false) === true
                ? $this->saveSupplement($record, $supplement, $completion)
                : $record;
        }
        if ((int) ($intent['expected_capture_revision'] ?? 0) !== $record->revision
            || $supplement['capture_revision'] !== $record->revision) throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_REVISION_STALE');
        $plan = $this->buildSupplement($record, $supplement['input'], $record->revision);
        if (!hash_equals($packet['plan_fingerprint'], $plan['plan_fingerprint'])) {
            throw new PlanReapprovalRequired($this->reapprovalPacket($record, $plan));
        }
        if (!is_callable($this->applyPlan)) throw new \RuntimeException('AUTHORITY_PLAN_EXECUTOR_UNAVAILABLE');
        $scope = is_callable($this->scopeIssuer) && $this->requiresMutationScope($plan, $approvedIds)
            ? ($this->scopeIssuer)($record, $plan, $approvedIds)
            : null;
        $supplement['result'] = $scope === null
            ? ($this->applyPlan)($record, $plan, $approvedIds)
            : ($this->applyPlan)($record, $plan, $approvedIds, $scope);
        return $this->saveSupplement($record, $supplement);
    }

    /** Continue the persisted Capture with an exact, structured approval packet. */
    public function continueWithApproval(string $captureId, array $input): CaptureRecord
    {
        $record = $this->captures->findById($captureId);
        if (!$record instanceof CaptureRecord) throw new \InvalidArgumentException('CAPTURE_NOT_FOUND');
        $purpose = CapturePurpose::tryFrom((string) ($record->context['purpose'] ?? ''));
        if (!in_array($purpose, [CapturePurpose::AUTHORITY, CapturePurpose::MIXED], true)) throw new \InvalidArgumentException('CAPTURE_PURPOSE_NOT_AUTHORITY');
        $intent = is_array($input['authority_intent'] ?? null) ? $input['authority_intent'] : [];
        if (($intent['mode'] ?? '') !== 'APPLY_APPROVED_PLAN') throw new \InvalidArgumentException('AUTHORITY_APPROVAL_PACKET_REQUIRED');
        $approvedFingerprint = trim((string) ($intent['approved_plan_fingerprint'] ?? ''));
        $approvedIds = array_values(array_unique(array_filter(array_map('strval', (array) ($intent['approved_candidate_ids'] ?? [])))));
        if (!preg_match('/^[a-f0-9]{64}$/i', $approvedFingerprint) || $approvedIds === []) throw new \InvalidArgumentException('AUTHORITY_APPROVAL_PACKET_INVALID');
        $supplement = $record->context['authority_supplemental_plan'] ?? null;
        if ($supplement === null && isset($intent['expected_capture_revision'])
            && (int) $intent['expected_capture_revision'] !== $record->revision) {
            throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_REVISION_STALE');
        }
        if (is_array($supplement) && ($supplement['plan']['plan_fingerprint'] ?? '') === $approvedFingerprint) {
            return $this->approveSupplement($record, $supplement, $intent, $approvedIds);
        }
        $previous = is_array($record->context['authority_result'] ?? null) ? $record->context['authority_result'] : [];
        // A completed apply is replay-safe. Pending/review results must be
        // replanned so policy, registry and documentation changes can force
        // PLAN_REAPPROVAL_REQUIRED before any proposal write.
        if (($previous['approved_plan_fingerprint'] ?? '') === $approvedFingerprint
            && $this->sameIds((array) ($previous['approved_candidate_ids'] ?? []), $approvedIds)
            && (($previous['result']['status'] ?? '') === 'APPLIED' || $record->stage === CaptureStage::AUTHORITY_APPLIED->value)) return $record;
        $planningInput = is_array($record->context['planning_input'] ?? null) ? $record->context['planning_input'] : ['text' => (string) ($record->context['raw_input'] ?? ''), 'purpose' => $purpose->value];
        $planningInput['purpose'] = $purpose->value;
        $planningIntent = is_array($planningInput['authority_intent'] ?? null) ? $planningInput['authority_intent'] : [];
        $planningIntent['mode'] = 'PLAN';
        $planningInput['authority_intent'] = $planningIntent;
        $plan = ($this->planner)($planningInput, $record);
        $currentFingerprint = (string) ($plan['plan_fingerprint'] ?? '');
        if ($currentFingerprint === '' || !hash_equals($approvedFingerprint, $currentFingerprint)) {
            throw new PlanReapprovalRequired($this->reapprovalPacket($record, $plan));
        }
        if (!is_callable($this->applyPlan)) throw new \RuntimeException('AUTHORITY_PLAN_EXECUTOR_UNAVAILABLE');
        $outcome = (array) ($record->context['outcome_obligations'] ?? []);
        if (isset($outcome['owner_bindings'])) {
            $currentOutcome = $this->compileOutcome($record, $purpose, $planningInput, $plan, $record->articleId);
            $revisionBoundApproval = isset($intent['expected_capture_revision'])
                && (int) $intent['expected_capture_revision'] === $record->revision
                && hash_equals($approvedFingerprint, $currentFingerprint);
            if (!hash_equals((string) $outcome['fingerprint'], $currentOutcome['fingerprint'])
                && !$revisionBoundApproval) {
                throw new PlanReapprovalRequired($this->reapprovalPacket($record, $plan));
            }
        }
        $scope = is_callable($this->scopeIssuer) && $this->requiresMutationScope($plan, $approvedIds)
            ? ($this->scopeIssuer)($record, $plan, $approvedIds)
            : null;
        $result = $scope === null ? ($this->applyPlan)($record, $plan, $approvedIds) : ($this->applyPlan)($record, $plan, $approvedIds, $scope);
        $children = $this->completionChildren($plan, $approvedIds, $result);
        $missingCandidates = array_diff(array_keys($outcome['owner_bindings'] ?? []), $approvedIds);
        $missingTypes = array_diff($outcome['owner_types'] ?? [], array_column($children, 'owner_type'));
        $result['completion'] = $this->completion->aggregateCapture($record->captureId, $children, [
            'outcome_obligations' => $outcome,
            'blockers' => $missingCandidates !== [] || $missingTypes !== [] ? ['REQUIRED_OWNER_READBACK_UNVERIFIED'] : [],
        ]);
        $context = $record->context;
        if ($scope !== null) $context['staging_acceptance'] = $scope;
        $saveBase = $record;
        $context['authority_result'] = ['approved_plan_fingerprint' => $approvedFingerprint, 'approved_candidate_ids' => $approvedIds, 'result' => $result];
        $status = strtoupper((string) ($result['status'] ?? '')) === 'APPLIED' ? 'APPLIED' : 'APPROVAL_PENDING';
        $relationshipOnly = CapturePurposePolicy::isRelationshipOnly(
            is_array($record->context['planning_input'] ?? null) ? $record->context['planning_input'] : [],
        );
        $authorityOnlyCatalogue = ContentIntentRouter::hasCatalogueOwner($plan, (array) ($planningInput['authority_intent']['requests'] ?? []))
            && trim((string) ($planningInput['intent'] ?? '')) === ''
            && array_intersect_key(array_filter($planningInput), array_flip([
                'files', 'media_ids', 'existing_media_urls', 'media_bindings', 'media_operations', 'video', 'dictionary_owner_plan', 'provenance_packets',
            ])) === [] && empty($planningInput['metadata']['provenance_packets']);
        if ($purpose === CapturePurpose::MIXED && !$relationshipOnly && !$authorityOnlyCatalogue
            && $status === 'APPLIED' && is_callable($this->mixedContinuation)) {
            $reconciliation = ($this->mixedContinuation)($record, $result);
            // The editorial coordinator may advance the same Capture while
            // reconciling the existing Post. Carry that canonical record
            // forward so this Authority result cannot overwrite its newer
            // revision/context.
            if (($reconciliation['capture_record'] ?? null) instanceof CaptureRecord) {
                $saveBase = $reconciliation['capture_record'];
                unset($reconciliation['capture_record']);
                $context = $saveBase->context;
                $context['authority_result'] = ['approved_plan_fingerprint' => $approvedFingerprint, 'approved_candidate_ids' => $approvedIds, 'result' => $result];
            }
            $context['mixed_editorial_reconciliation'] = $reconciliation;
        }
        return $this->captures->save(new CaptureRecord(
            $saveBase->captureId, $saveBase->idempotencyKey, $saveBase->requestFingerprint,
            $status === 'APPLIED' ? CaptureStage::AUTHORITY_APPLIED->value : CaptureStage::AUTHORITY_PLANNED->value,
            $status, $saveBase->articleId, $saveBase->articleStateToken, $saveBase->assets, $context,
            $saveBase->diagnostics + ['authority_apply' => $result], $saveBase->phaseReceipts,
            $saveBase->revision + 1, $saveBase->createdAt, gmdate('Y-m-d H:i:s.u')
        ));
    }

    private function compileOutcome(CaptureRecord $record, CapturePurpose $purpose, array $input, array $plan, ?int $articleId): array
    {
        $authorityTypes = array_column(CanonicalEntityTypeCatalog::definitions(), 'type');
        $capabilities = $articleId > 0 ? ['wp_post' => ['public_capable' => true]] : [];
        $bindings = [];
        $governanceRequested = false;
        $relationsRequired = false;
        foreach (['reuse', 'create_candidates', 'update_candidates', 'relation_candidates', 'relation_reuse'] as $bucket) {
            foreach ($plan[$bucket] ?? [] as $candidate) {
                $id = (string) ($candidate['candidate_id'] ?? '');
                $type = (string) ($candidate['entity_type'] ?? '');
                if ($id === '' || (!in_array($type, $authorityTypes, true) && $type !== 'relation')) continue;
                $capabilities[$type] = ['public_capable' => $type !== 'relation'];
                $governanceRequested = $governanceRequested || !in_array($bucket, ['reuse', 'relation_reuse'], true);
                $relationsRequired = $relationsRequired || $type === 'relation';
                $bindings[$id] = [
                    'type' => $type,
                    'id' => $candidate['canonical_uuid'] ?? $candidate['canonical_id'] ?? null,
                    'revision' => $candidate['expected_revision'] ?? $candidate['canonical_revision'] ?? null,
                    'stable_key' => $candidate['proposed_stable_key'] ?? $candidate['stable_key'] ?? null,
                    'dependencies' => $candidate['dependencies'] ?? [],
                    'endpoints' => $type === 'relation' ? array_intersect_key($candidate, array_flip([
                        'source_type', 'source_uuid', 'source_candidate_id', 'source_revision',
                        'target_type', 'target_uuid', 'target_candidate_id', 'target_revision',
                        'predicate', 'scope_code', 'evidence_refs',
                    ])) : [],
                ];
            }
        }
        $childIntent = ContentIntent::tryFrom((string) ($input['intent'] ?? ''));
        if ($purpose === CapturePurpose::MIXED) {
            $child = match ($childIntent) {
                ContentIntent::MEDIA_ENRICHMENT => 'media',
                ContentIntent::VIDEO => 'video',
                ContentIntent::KNOWLEDGE_DELTA, ContentIntent::KNOWLEDGE_REPAIR => 'knowledge',
                default => null,
            };
            if ($child !== null) $capabilities[$child] = ['public_capable' => $child !== 'knowledge'];
            $governanceRequested = $governanceRequested || in_array($child, ['video', 'knowledge'], true);
        }

        return ($this->outcomeObligationCompiler ?? new OutcomeObligationCompiler())->compile($record->captureId, [
            'intent' => $purpose->value,
            'child_intent' => $childIntent?->value,
            'mode' => 'PLAN',
        ], [
            'owner_types' => array_keys($capabilities),
            'owner_capabilities' => $capabilities,
            'owner_bindings' => $bindings,
            'request_fingerprint' => $record->requestFingerprint,
            'governance_requested' => $governanceRequested,
            'relations_required' => $relationsRequired || ($childIntent === ContentIntent::VIDEO && ($input['publish'] ?? false) === true),
            'publish' => ($input['publish'] ?? false) === true,
        ]);
    }

    private function sameIds(array $left, array $right): bool
    {
        $left = array_values(array_unique(array_map('strval', $left))); $right = array_values(array_unique(array_map('strval', $right)));
        sort($left, SORT_STRING); sort($right, SORT_STRING); return $left === $right;
    }

    /**
     * MIXED may carry a Knowledge/Video/Media child, but those intents do not
     * own a WordPress Article. Omitted/legacy intent keeps the historical
     * editorial owner behavior.
     *
     * @param array<string,mixed> $input
     */
    private function requiresEditorialOwner(array $input, array $plan): bool
    {
        $value = strtoupper(trim((string) ($input['intent'] ?? '')));
        if ($value === '') return !ContentIntentRouter::hasCatalogueOwner($plan, (array) ($input['authority_intent']['requests'] ?? []));
        $intent = ContentIntent::tryFrom($value);
        if ($intent === null) throw new \InvalidArgumentException('CONTENT_INTENT_INVALID');
        return $intent->requiresArticle();
    }

    /** @param array<string,mixed> $plan @param list<string> $approvedIds */
    private function requiresMutationScope(array $plan, array $approvedIds): bool
    {
        $candidates = [];
        foreach (['reuse', 'create_candidates', 'update_candidates', 'relation_candidates', 'relation_reuse'] as $bucket) {
            foreach ((array) ($plan[$bucket] ?? []) as $candidate) {
                if (is_array($candidate)) $candidates[(string) ($candidate['candidate_id'] ?? '')] = $candidate;
            }
        }
        foreach ($approvedIds as $candidateId) {
            $candidate = $candidates[(string) $candidateId] ?? null;
            if (!is_array($candidate) || strtoupper((string) ($candidate['action'] ?? '')) !== 'REUSE') return true;
        }
        return false;
    }

    /** @return array<string,mixed> */
    private function reapprovalPacket(CaptureRecord $record, array $plan): array
    {
        $candidates = [];
        foreach (['reuse', 'create_candidates', 'update_candidates', 'relation_candidates', 'relation_reuse'] as $bucket) {
            foreach ((array) ($plan[$bucket] ?? []) as $candidate) {
                if (!is_array($candidate) || trim((string) ($candidate['candidate_id'] ?? '')) === '') continue;
                $candidates[] = $candidate;
            }
        }
        $ids = array_values(array_unique(array_map(static fn (array $candidate): string => (string) $candidate['candidate_id'], $candidates)));
        sort($ids, SORT_STRING);
        return [
            'capture_id' => $record->captureId,
            'plan_fingerprint' => (string) ($plan['plan_fingerprint'] ?? ''),
            'candidate_ids' => $ids,
            'candidates' => $candidates,
            'dependencies' => array_values(array_filter(array_map(static fn (array $candidate): array => [
                'candidate_id' => (string) ($candidate['candidate_id'] ?? ''),
                'dependencies' => array_values(array_map('strval', (array) ($candidate['dependencies'] ?? []))),
            ], $candidates), static fn (array $dependency): bool => $dependency['candidate_id'] !== '')),
            'blockers' => (array) ($plan['blockers'] ?? []),
        ];
    }

    /** @return list<array<string,mixed>> */
    private function completionChildren(array $plan, array $approvedIds, array $result): array
    {
        $candidates = [];
        foreach (['reuse', 'create_candidates', 'update_candidates', 'relation_candidates', 'relation_reuse'] as $bucket) {
            foreach ((array) ($plan[$bucket] ?? []) as $candidate) {
                if (is_array($candidate)) $candidates[(string) ($candidate['candidate_id'] ?? '')] = $candidate;
            }
        }
        $reused = [];
        foreach ((array) ($result['reused_candidates'] ?? []) as $reusedCandidate) {
            if (is_array($reusedCandidate) && trim((string) ($reusedCandidate['candidate_id'] ?? '')) !== '') $reused[(string) $reusedCandidate['candidate_id']] = $reusedCandidate;
        }
        $children = [];
        $applyCursor = 0;
        foreach ($approvedIds as $candidateId) {
            $candidate = $candidates[(string) $candidateId] ?? [];
            if (!is_array($candidate)) continue;
            $type = strtolower(trim((string) ($candidate['entity_type'] ?? 'relation')));
            $canonicalId = trim((string) ($candidate['canonical_uuid'] ?? $candidate['canonical_id'] ?? ''));
            $apply = null;
            $isReuse = strtoupper((string) ($candidate['action'] ?? 'REUSE')) === 'REUSE';
            $canonicalReadback = null;
            if ($isReuse) {
                $reuse = $reused[(string) $candidateId] ?? [];
                $canonicalReadback = is_array($reuse['canonical_readback'] ?? null) ? $reuse['canonical_readback'] : (is_array($candidate['canonical_readback'] ?? null) ? $candidate['canonical_readback'] : null);
                if ($canonicalReadback === null && $canonicalId !== '') {
                    $revision = max(1, (int) ($candidate['canonical_revision'] ?? $candidate['revision'] ?? 0));
                    $canonicalReadback = ['canonical_id' => $canonicalId, 'entity_type' => $type, 'revision' => $revision, 'active' => true];
                }
                $canonicalId = trim((string) (($canonicalReadback['canonical_id'] ?? '') ?: $canonicalId));
            }
            if (!$isReuse) {
                $applyRows = (array) ($result['apply_results'] ?? []);
                $apply = is_array($applyRows[$applyCursor] ?? null) ? $applyRows[$applyCursor] : [];
                ++$applyCursor;
            }
            if (is_array($apply)) {
                $canonicalId = trim((string) ($apply['canonical_id'] ?? $apply['result_entity_uuid'] ?? ($apply['canonical_readback']['canonical_id'] ?? $canonicalId)));
                $canonicalReadback = is_array($apply['canonical_readback'] ?? null) ? $apply['canonical_readback'] : null;
            }
            $verified = is_array($canonicalReadback) && trim((string) ($canonicalReadback['canonical_id'] ?? $canonicalReadback['id'] ?? '')) !== '';
            $children[] = [
                'owner_type' => $type,
                'owner_id' => $canonicalId,
                'canonical_readback' => $canonicalReadback,
                'dependency_state' => $verified ? 'COMPLETE' : 'PARTIAL',
                'relation_or_usage_state' => $type === 'relation' ? ($verified ? 'COMPLETE' : 'PARTIAL') : 'NOT_APPLICABLE',
                'public_projection_owner' => false,
                'blockers' => $verified ? [] : ['AUTHORITY_CANONICAL_READBACK_UNAVAILABLE'],
            ];
        }
        return $children;
    }

    /** @param array<string,mixed> $input */
    private function fingerprint(array $input, bool $bindOutcome = true): string
    {
        return hash('sha256', CommandCanonicalizer::canonicalize([
            'idempotency_key' => (string) ($input['idempotency_key'] ?? ''),
            'purpose' => strtoupper(trim((string) ($input['purpose'] ?? ''))),
            'text' => trim((string) ($input['text'] ?? $input['content'] ?? '')),
            'subject_hints' => is_array($input['subject_hints'] ?? null) ? array_values($input['subject_hints']) : [],
            'observations' => is_array($input['observations'] ?? null) ? $input['observations'] : [],
            'metadata' => is_array($input['metadata'] ?? null) ? $input['metadata'] : [],
            'authority_intent' => is_array($input['authority_intent'] ?? null) ? $input['authority_intent'] : [],
            'relationship_operations' => is_array($input['relationship_operations'] ?? null) ? $input['relationship_operations'] : [],
            'documentation_checkpoint' => is_array($input['documentation_checkpoint'] ?? null) ? $input['documentation_checkpoint'] : [],
        ] + ($bindOutcome ? array_intersect_key($input, array_flip([
            'intent', 'publish', 'title', 'excerpt', 'media', 'media_bindings', 'media_operations',
            'media_ids', 'items', 'existing_media_urls', 'video',
        ])) : [])));
    }

    private function conflict(CaptureRecord $record, string $fingerprint): CaptureRecord
    {
        return new CaptureRecord($record->captureId, $record->idempotencyKey, $record->requestFingerprint, $record->stage, 'IDEMPOTENCY_CONFLICT', $record->articleId, $record->articleStateToken, $record->assets, $record->context, $record->diagnostics + ['failure' => ['code' => 'CAPTURE_IDEMPOTENCY_KEY_REUSED', 'request_fingerprint' => $fingerprint]], $record->phaseReceipts, $record->revision, $record->createdAt, $record->updatedAt);
    }
}
