<?php
declare(strict_types=1);

namespace NHK\Core\Application\Capture;

use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Governance\CommandCanonicalizer;

/** Routes one aggregate Authority/Graph candidate through the existing Capture Governance executor. */
final class AuthoritySupplementalPlanAdapter implements SupplementalPlanAdapter
{
    public function __construct(private AuthorityCaptureService $authority) {}

    public function key(): string { return 'authority'; }
    public function operationFamilies(): array { return ['authority:graph']; }

    public function plan(CaptureRecord $capture, array $operation): array
    {
        $input = $operation['input'] ?? null;
        if (!is_array($input)) throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_INPUT_REQUIRED');
        $preview = $this->authority->previewSupplement($capture->captureId, $input);
        if (($preview['status'] ?? '') !== 'PLANNED' || !is_array($preview['plan'] ?? null)) {
            throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_PLAN_BLOCKED');
        }
        $ownerPlan = $preview['plan'];
        $packet = $preview['supplemental_plan'] ?? [];
        $ownerCandidateIds = array_values(array_map('strval', (array) ($packet['candidate_ids'] ?? [])));
        sort($ownerCandidateIds, SORT_STRING);
        if ($ownerCandidateIds === []) throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_CANDIDATES_EMPTY');
        $payload = ['input' => (array) ($preview['input'] ?? []), 'owner_plan' => $ownerPlan, 'owner_candidate_ids' => $ownerCandidateIds];
        $candidateId = 'authority-graph-' . hash('sha256', CommandCanonicalizer::canonicalize([
            $capture->captureId, $capture->requestFingerprint, $preview['planned_capture_revision'] ?? 0, $payload,
        ]));
        $endpointBindings = [];
        foreach ((array) ($packet['candidates'] ?? []) as $ownerCandidate) {
            if (!is_array($ownerCandidate)) continue;
            $id = trim((string) ($ownerCandidate['canonical_uuid'] ?? $ownerCandidate['canonical_id'] ?? ''));
            $type = trim((string) ($ownerCandidate['entity_type'] ?? ''));
            if ($id !== '' && $type !== '') $endpointBindings[] = [
                'type' => $type, 'id' => $id,
                'revision' => max(1, (int) ($ownerCandidate['expected_revision'] ?? $ownerCandidate['canonical_revision'] ?? 1)),
            ];
        }
        return [
            'candidates' => [[
                'candidate_id' => $candidateId,
                'owner_adapter' => $this->key(),
                'operation_family' => 'authority:graph',
                'action' => 'GOVERNED_PLAN_APPLY',
                'candidate_key' => hash('sha256', CommandCanonicalizer::canonicalize($ownerCandidateIds)),
                'expected_revision' => (int) ($preview['planned_capture_revision'] ?? 0),
                'payload_fingerprint' => hash('sha256', CommandCanonicalizer::canonicalize($ownerPlan)),
                'owner_payload' => $payload,
                'dependencies' => [],
                'provenance' => ['kind' => 'CAPTURE_OWNER_PLAN', 'capture_id' => $capture->captureId],
                'idempotency_key' => (string) ($input['idempotency_key'] ?? ''),
                'endpoint_bindings' => $endpointBindings,
                'readback' => ['owner_plan_fingerprint' => (string) ($ownerPlan['plan_fingerprint'] ?? ''), 'candidate_ids' => $ownerCandidateIds],
            ]],
            'obligations' => [
                'authority_graph.canonical_owner_readback' => [
                    'state' => 'REQUIRED', 'capture_id' => $capture->captureId,
                    'owner_plan_fingerprint' => (string) ($ownerPlan['plan_fingerprint'] ?? ''),
                    'candidate_ids' => $ownerCandidateIds,
                ],
            ],
        ];
    }

    public function apply(CaptureRecord $capture, array $candidate, array $authorization): array
    {
        if (($authorization['owner_confirmed'] ?? false) !== true
            || ($authorization['capture_id'] ?? '') !== $capture->captureId
            || ($authorization['server_approval_verified'] ?? false) !== true
            || !is_array($authorization['approval'] ?? null)
            || !is_array($candidate['owner_payload'] ?? null)) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_OWNER_CONFIRMATION_REQUIRED');
        }
        $payload = $candidate['owner_payload'];
        $input = $payload['input'] ?? null;
        $plan = $payload['owner_plan'] ?? null;
        $ownerIds = array_values(array_map('strval', (array) ($payload['owner_candidate_ids'] ?? [])));
        if (!is_array($input) || !is_array($plan) || $ownerIds === []) {
            throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_FROZEN_PLAN_INVALID');
        }
        $expectedPlanFingerprint = (string) ($candidate['readback']['owner_plan_fingerprint'] ?? '');
        if ($expectedPlanFingerprint === '' || !hash_equals($expectedPlanFingerprint, (string) ($plan['plan_fingerprint'] ?? ''))) {
            throw new \InvalidArgumentException('AUTHORITY_SUPPLEMENTAL_FROZEN_PLAN_TAMPERED');
        }
        $result = $this->authority->applyUniversalSupplement(
            $capture->captureId,
            $capture->revision,
            (int) ($authorization['capture_revision'] ?? 0),
            $input,
            $plan,
            $ownerIds,
        );
        if (($result['status'] ?? '') !== 'VERIFIED' || !is_array($result['canonical_readback'] ?? null)) {
            return ['status' => 'PARTIAL', 'reason' => 'AUTHORITY_GRAPH_CANONICAL_READBACK_INCOMPLETE', 'owner_receipt' => $result];
        }
        return [
            'status' => 'VERIFIED', 'canonical_readback' => $result['canonical_readback'],
            'owner_receipt' => $result['owner_receipt'] ?? [],
            'owner_plan_fingerprint' => $result['owner_plan_fingerprint'] ?? '',
        ];
    }

    public function readBack(CaptureRecord $capture, array $candidate, array $receipt): array
    {
        $readback = $receipt['canonical_readback'] ?? null;
        $expected = (string) ($candidate['readback']['owner_plan_fingerprint'] ?? '');
        if (!is_array($readback) || ($readback['capture_id'] ?? '') !== $capture->captureId
            || $expected === '' || !hash_equals($expected, (string) ($receipt['owner_plan_fingerprint'] ?? ''))) {
            return ['status' => 'BLOCKED', 'reason' => 'AUTHORITY_GRAPH_CANONICAL_READBACK_UNVERIFIED'];
        }
        $owners = array_values(array_filter((array) ($readback['owners'] ?? []), static fn ($owner): bool => is_array($owner)
            && ($owner['dependency_state'] ?? '') === 'COMPLETE'
            && trim((string) ($owner['owner_id'] ?? '')) !== ''
            && is_array($owner['canonical_readback'] ?? null)));
        $required = count((array) ($candidate['readback']['candidate_ids'] ?? []));
        if ($required === 0 || count($owners) !== $required) return ['status' => 'BLOCKED', 'reason' => 'AUTHORITY_GRAPH_OWNER_READBACK_INCOMPLETE'];
        return ['status' => 'VERIFIED', 'canonical_readback' => $readback];
    }
}
