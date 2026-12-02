<?php
declare(strict_types=1);

namespace NHK\Core\Application\Governance;

use NHK\Core\Domain\Capture\CaptureRecord;

/** Admission for exact Source/Knowledge/Evidence children of a Video Capture. */
final class CaptureDependencyStagingAdmission
{
    private string $lastReason = 'NOT_EVALUATED';

    public function reason(): string
    {
        return $this->lastReason;
    }

    public function __invoke(bool $admitted, array $scope, CaptureRecord $capture, array $input, array $assets): bool
    {
        if ($admitted) { $this->lastReason = 'ALREADY_ADMITTED'; return true; }
        $this->lastReason = 'DEPENDENCY_SCOPE_INVALID';
        $contextIntent = is_array($capture->context['content_intent'] ?? null) ? $capture->context['content_intent'] : [];
        $planningInput = is_array($capture->context['planning_input'] ?? null) ? $capture->context['planning_input'] : [];
        $intent = strtoupper(trim((string) ($contextIntent['intent'] ?? $planningInput['intent'] ?? $input['intent'] ?? '')));
        $hasSupplementalBinding = trim((string) ($scope['supplemental_plan_fingerprint'] ?? '')) !== ''
            || trim((string) ($scope['supplemental_candidate_id'] ?? '')) !== ''
            || trim((string) ($scope['supplemental_operation_family'] ?? '')) !== '';
        $supplemental = $this->supplementalCandidate($scope, $capture);
        if ($hasSupplementalBinding && !$supplemental) { $this->lastReason = 'SUPPLEMENTAL_CANDIDATE_BINDING_INVALID'; return false; }
        if (!in_array($intent, ['VIDEO', 'KNOWLEDGE_DELTA', 'KNOWLEDGE_REPAIR'], true) && !$supplemental) { $this->lastReason = 'CAPTURE_CONTENT_INTENT_NOT_VIDEO'; return false; }
        $isSupplementalVideo = $supplemental && ($scope['entity_type'] ?? '') === 'video' && ($scope['operation_family'] ?? '') === 'governed_video_plan';
        $policy = (new GovernedOperationPolicyRegistry())->find((string) ($scope['entity_type'] ?? ''), (string) ($scope['operation'] ?? ''));
        if ($policy === null || !$policy->captureStagingAllowed
            || ($scope['approved'] ?? false) !== true
            || ($scope['environment'] ?? '') !== 'staging'
            || ($scope['semantic_write_policy'] ?? '') !== 'PROJECT_BUILD'
            || ($scope['entrypoint'] ?? '') !== 'nhk.capture.ingest'
            || ($scope['capture_id'] ?? '') !== $capture->captureId
            || ($scope['capture_fingerprint'] ?? '') !== $capture->requestFingerprint
            || (int) ($scope['capture_revision'] ?? 0) !== $capture->revision
            || ($scope['operation_family'] ?? '') !== $policy->operationFamily
            || (!in_array((string) ($scope['entity_type'] ?? ''), ['source', 'knowledge', 'evidence'], true) && !$isSupplementalVideo)) { $this->lastReason = 'DEPENDENCY_OPERATION_NOT_ALLOWED'; return false; }
        if (($scope['supplemental_plan_fingerprint'] ?? '') !== '' || ($scope['supplemental_candidate_id'] ?? '') !== '' || ($scope['supplemental_operation_family'] ?? '') !== '') {
            if (!$supplemental) { $this->lastReason = 'SUPPLEMENTAL_CANDIDATE_BINDING_INVALID'; return false; }
        }
        if (preg_match('/^[a-f0-9]{64}$/i', (string) ($scope['plan_fingerprint'] ?? '')) !== 1
            || preg_match('/^[a-f0-9]{64}$/i', (string) ($scope['proposal_command_fingerprint'] ?? '')) !== 1
            || preg_match('/^[a-f0-9]{64}$/i', (string) ($scope['payload_fingerprint'] ?? '')) !== 1) { $this->lastReason = 'DEPENDENCY_FINGERPRINT_INVALID'; return false; }
        $operation = (string) ($scope['operation'] ?? '');
        if ($policy->revisionPolicy === 'CURRENT_REQUIRED' ? (int) ($scope['expected_revision'] ?? 0) < 1 : (int) ($scope['expected_revision'] ?? 0) !== 0) { $this->lastReason = $policy->revisionPolicy === 'CURRENT_REQUIRED' ? 'TARGET_REVISION_REQUIRED' : 'CREATE_REVISION_NOT_ZERO'; return false; }
        $this->lastReason = 'ADMITTED';
        return true;
    }

    private function supplementalCandidate(array $scope, CaptureRecord $capture): bool
    {
        $fingerprint = strtolower(trim((string) ($scope['supplemental_plan_fingerprint'] ?? '')));
        $candidateId = trim((string) ($scope['supplemental_candidate_id'] ?? ''));
        $family = trim((string) ($scope['supplemental_operation_family'] ?? ''));
        if (!preg_match('/^[a-f0-9]{64}$/', $fingerprint) || $candidateId === '' || $family === '') return false;
        $state = is_array($capture->context['universal_supplemental_plan'] ?? null) ? $capture->context['universal_supplemental_plan'] : [];
        $current = is_array($state['current'] ?? null) ? $state['current'] : [];
        if (!in_array((string) ($current['status'] ?? ''), ['OWNER_CONFIRMED', 'APPLYING', 'PARTIAL'], true)
            || !hash_equals((string) ($current['fingerprint'] ?? ''), $fingerprint)) return false;
        $confirmation = is_array($current['owner_confirmation'] ?? null) ? $current['owner_confirmation'] : [];
        if (!hash_equals((string) ($confirmation['plan_fingerprint'] ?? ''), $fingerprint)) return false;
        $candidates = (array) ($current['manifest']['candidates'] ?? []);
        $candidate = $candidates[$candidateId] ?? null;
        if (!is_array($candidate) || !hash_equals((string) ($candidate['operation_family'] ?? ''), $family)) return false;
        $entity = (string) ($scope['entity_type'] ?? '');
        $operation = (string) ($scope['operation'] ?? '');
        $expectedFamily = match ($entity . ':' . $operation) {
            'knowledge:ingest' => 'knowledge:claim_ingest',
            'source:ingest' => 'knowledge:source_ingest',
            'evidence:ingest' => 'knowledge:evidence_ingest',
            'video:ingest' => $family,
            'video:create' => $family,
            'video:update' => $family,
            'video:reuse' => $family,
            default => '',
        };
        $ownerAllowed = in_array($entity, ['knowledge', 'source', 'evidence'], true)
            ? ($candidate['owner_adapter'] ?? '') === 'knowledge'
            : ($candidate['owner_adapter'] ?? '') === 'video';
        return $ownerAllowed && $family === $expectedFamily;
    }
}
