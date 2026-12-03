<?php
declare(strict_types=1);

namespace NHK\Core\Application\Capture;

use NHK\Core\Application\Governance\{GovernedProposalLifecycle, StagingAcceptanceScopeVerifier};
use NHK\Core\Contracts\Knowledge\{EvidenceRepository, KnowledgeRepository, SourceRepository};
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Governance\{CommandCanonicalizer, ProposalState};
use NHK\Core\Shared\Uuid\UuidCodec;

/** Capture-owned orchestration for the existing Knowledge, Source and Evidence owners. */
final class KnowledgeOwnerSupplementalPlanAdapter implements SupplementalPlanAdapter
{
    /** @param callable(string):bool $can @param callable():string $actor */
    public function __construct(
        private GovernedProposalLifecycle $governance,
        private StagingAcceptanceScopeVerifier $scopes,
        private KnowledgeRepository $claims,
        private SourceRepository $sources,
        private EvidenceRepository $evidence,
        private $can,
        private $actor,
    ) {}

    public function key(): string { return 'knowledge'; }
    public function operationFamilies(): array { return ['knowledge:claim_ingest', 'knowledge:source_ingest', 'knowledge:evidence_ingest']; }

    public function plan(CaptureRecord $capture, array $operation): array
    {
        $family = trim((string) ($operation['operation_family'] ?? ''));
        $input = is_array($operation['input'] ?? null) ? $operation['input'] : [];
        $idempotencyKey = trim((string) ($input['idempotency_key'] ?? ''));
        if (!in_array($family, $this->operationFamilies(), true) || $idempotencyKey === '' || strlen($idempotencyKey) > 191) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_KNOWLEDGE_OPERATION_INVALID');
        }
        [$entity, $payload, $dependencies, $endpoints, $identity] = $this->command($family, $input);
        $candidateId = 'semantic-' . hash('sha256', CommandCanonicalizer::canonicalize([
            $capture->captureId, $capture->requestFingerprint, $family, $idempotencyKey, $identity,
        ]));
        $proposal = [
            'entity_type' => $entity, 'operation' => 'ingest', 'subject_id' => $entity,
            'target_uuid' => null, 'expected_revision' => null,
            'dependency_ids' => $dependencies, 'idempotency_key' => $idempotencyKey,
            'payload' => $payload,
        ];
        $proposalFingerprint = hash('sha256', CommandCanonicalizer::canonicalize($proposal));
        return [
            'candidates' => [[
                'candidate_id' => $candidateId, 'owner_adapter' => $this->key(), 'operation_family' => $family,
                'action' => 'GOVERNED_INGEST', 'candidate_key' => $identity['stable_key'] ?? hash('sha256', CommandCanonicalizer::canonicalize($identity)),
                'expected_revision' => null, 'payload_fingerprint' => $proposalFingerprint,
                'owner_payload' => ['proposal' => $proposal, 'identity' => $identity],
                'dependencies' => array_values(array_map('strval', (array) ($input['candidate_dependencies'] ?? []))),
                'provenance' => ['kind' => 'CAPTURE_GOVERNED_SEMANTIC_INGEST', 'capture_id' => $capture->captureId],
                'idempotency_key' => $idempotencyKey, 'endpoint_bindings' => $endpoints,
                'readback' => ['entity_type' => $entity, 'identity' => $identity],
            ]],
            'obligations' => ["{$entity}.canonical_owner_readback" => [
                'state' => 'REQUIRED', 'candidate_ids' => [$candidateId], 'capture_id' => $capture->captureId,
                'entity_type' => $entity, 'identity' => $identity,
            ]],
        ];
    }

    public function apply(CaptureRecord $capture, array $candidate, array $authorization): array
    {
        if (($authorization['owner_confirmed'] ?? false) !== true || ($authorization['server_approval_verified'] ?? false) !== true
            || ($authorization['capture_id'] ?? '') !== $capture->captureId || !is_array($authorization['approval'] ?? null)) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_OWNER_CONFIRMATION_REQUIRED');
        }
        foreach (['nhk_internal_content_operations', 'nhk_create_proposals', 'nhk_submit_proposals', 'nhk_approve_proposals', 'nhk_apply_proposals'] as $capability) {
            if (!is_callable($this->can) || !(bool) ($this->can)($capability)) throw new \RuntimeException('SUPPLEMENTAL_GOVERNANCE_CAPABILITY_REQUIRED:' . $capability);
        }
        $proposalInput = $candidate['owner_payload']['proposal'] ?? null;
        $identity = is_array($candidate['owner_payload']['identity'] ?? null) ? $candidate['owner_payload']['identity'] : [];
        if (!is_array($proposalInput) || !is_array($proposalInput['payload'] ?? null)) throw new \InvalidArgumentException('SUPPLEMENTAL_SEMANTIC_FROZEN_PLAN_INVALID');
        $candidateId = (string) ($candidate['candidate_id'] ?? '');
        $planFingerprint = (string) ($authorization['plan_fingerprint'] ?? '');
        if ($candidateId === '' || !preg_match('/^[a-f0-9]{64}$/i', $planFingerprint)
            || !hash_equals((string) ($candidate['payload_fingerprint'] ?? ''), hash('sha256', CommandCanonicalizer::canonicalize($proposalInput)))) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_SEMANTIC_FROZEN_PLAN_TAMPERED');
        }
        $entity = (string) $proposalInput['entity_type'];
        $payload = (array) $proposalInput['payload'];
        if (isset($payload['endpoint_keys'])) {
            $endpoints = $this->resolveEvidenceEndpoints($payload['endpoint_keys'], $authorization['dependency_readbacks'] ?? []);
            unset($payload['endpoint_keys']);
            $payload = array_merge($payload, $endpoints);
            $proposalInput['dependency_ids'] = $endpoints['dependency_ids'];
        }
        $payload += [
            'capture_id' => $capture->captureId, 'capture_fingerprint' => $capture->requestFingerprint,
            'capture_revision' => $capture->revision, 'supplemental_plan_fingerprint' => $planFingerprint,
            'supplemental_candidate_id' => $candidateId,
            'supplemental_operation_family' => (string) $candidate['operation_family'],
        ];
        $args = $proposalInput;
        $args['payload'] = $payload;
        $args['expected_revision'] = null;
        $scopePlan = $args + [
            'supplemental_plan_fingerprint' => $planFingerprint,
            'supplemental_candidate_id' => $candidateId,
            'supplemental_operation_family' => (string) $candidate['operation_family'],
        ];
        $existing = $this->governance->findByIdempotencyKey((string) $candidate['idempotency_key']);
        if ($existing !== null) {
            $existingSemanticPayload = $existing->payload;
            foreach (['capture_revision', 'staging_acceptance'] as $authorizationField) unset($existingSemanticPayload[$authorizationField]);
            $expectedSemanticPayload = $payload;
            unset($expectedSemanticPayload['capture_revision']);
            if ($existing->entityType !== $entity || $existing->operation !== 'ingest'
                || $existing->subjectId !== $entity || ($existing->payload['capture_id'] ?? '') !== $capture->captureId
                || ($existing->payload['capture_fingerprint'] ?? '') !== $capture->requestFingerprint
                || !hash_equals(hash('sha256', CommandCanonicalizer::canonicalize($existingSemanticPayload)), hash('sha256', CommandCanonicalizer::canonicalize($expectedSemanticPayload)))) {
                throw new \RuntimeException('SUPPLEMENTAL_SEMANTIC_IDEMPOTENCY_BINDING_CONFLICT');
            }
            $proposal = $existing;
        } else {
            $scope = $this->scopes->issueForCaptureDependencyPlan($capture, $scopePlan);
            $payload['staging_acceptance'] = $scope;
            $args['payload'] = $payload;
            $proposal = $this->governance->createFromArguments($args);
        }
        if ($proposal->state === ProposalState::DRAFT) $proposal = $this->governance->submit($proposal->id);
        if ($proposal->state === ProposalState::SUBMITTED) {
            $actor = trim((string) ($this->actor)());
            if ($actor === '') throw new \RuntimeException('SUPPLEMENTAL_GOVERNANCE_ACTOR_REQUIRED');
            $proposal = $this->governance->approve($proposal->id, $proposal->contentFingerprint, $proposal->dependencyFingerprint, $actor);
        }
        if ($proposal->state !== ProposalState::APPLIED) {
            $eligibility = $this->governance->eligibility($proposal->id);
            if (($eligibility['ready'] ?? false) !== true) return ['status' => 'PARTIAL', 'reason' => 'SUPPLEMENTAL_SEMANTIC_GOVERNANCE_INELIGIBLE', 'eligibility' => $eligibility, 'proposal_id' => $proposal->id];
        }
        $receipt = $this->governance->apply($proposal->id);
        $canonicalId = trim((string) ($receipt['canonical_readback']['canonical_id'] ?? $receipt['canonical_id'] ?? ''));
        if (!UuidCodec::isValid($canonicalId)) return ['status' => 'PARTIAL', 'reason' => 'SUPPLEMENTAL_SEMANTIC_CANONICAL_READBACK_MISSING', 'owner_receipt' => $receipt];
        $verified = $this->readBack($capture, $candidate, ['canonical_id' => $canonicalId, 'owner_receipt' => $receipt]);
        return ($verified['status'] ?? '') === 'VERIFIED'
            ? ['status' => 'VERIFIED', 'proposal_id' => $proposal->id, 'canonical_readback' => $verified['canonical_readback'], 'owner_receipt' => $receipt]
            : ['status' => 'PARTIAL', 'reason' => (string) ($verified['reason'] ?? 'SUPPLEMENTAL_SEMANTIC_READBACK_FAILED'), 'owner_receipt' => $receipt];
    }

    public function readBack(CaptureRecord $capture, array $candidate, array $receipt): array
    {
        $id = trim((string) ($receipt['canonical_id'] ?? $receipt['canonical_readback']['canonical_id'] ?? ''));
        $expected = (array) ($candidate['readback'] ?? []);
        if (!UuidCodec::isValid($id) || !is_array($expected['identity'] ?? null)) return ['status' => 'BLOCKED', 'reason' => 'SUPPLEMENTAL_SEMANTIC_READBACK_BINDING_INVALID'];
        $entity = (string) ($expected['entity_type'] ?? '');
        $owner = match ($entity) {
            'knowledge' => $this->claims->findByCanonicalId($id),
            'source' => $this->sources->findByCanonicalId($id),
            'evidence' => $this->evidence->findByCanonicalId($id),
            default => null,
        };
        if ($owner === null || !$owner->active || !$this->identityMatches($entity, $owner, $expected['identity'])) return ['status' => 'BLOCKED', 'reason' => 'SUPPLEMENTAL_SEMANTIC_CANONICAL_OWNER_MISMATCH'];
        return ['status' => 'VERIFIED', 'canonical_readback' => [
            'capture_id' => $capture->captureId, 'entity_type' => $entity, 'canonical_id' => $id,
            'revision' => $owner->revision, 'active' => true, 'identity' => $expected['identity'],
        ]];
    }

    private function command(string $family, array $input): array
    {
        if ($family === 'knowledge:claim_ingest') {
            $stableKey = trim((string) ($input['stable_key'] ?? '')); $text = trim((string) ($input['text'] ?? ''));
            if ($stableKey === '' || $text === '') throw new \InvalidArgumentException('SUPPLEMENTAL_KNOWLEDGE_CLAIM_INPUT_REQUIRED');
            $payload = ['stable_key' => $stableKey, 'text' => $text, 'claim_type' => (string) ($input['claim_type'] ?? 'fact'), 'provenance' => (array) ($input['provenance'] ?? [])];
            return ['knowledge', $payload, [], [], ['stable_key' => $stableKey, 'text' => $text, 'claim_type' => $payload['claim_type']]];
        }
        if ($family === 'knowledge:source_ingest') {
            $stableKey = trim((string) ($input['stable_key'] ?? '')); $title = trim((string) ($input['title'] ?? ''));
            if ($stableKey === '' || $title === '') throw new \InvalidArgumentException('SUPPLEMENTAL_SOURCE_INPUT_REQUIRED');
            $metadata = (array) ($input['metadata'] ?? []);
            if (array_key_exists('visibility', $input)) $metadata['visibility'] = strtoupper(trim((string) $input['visibility']));
            $payload = ['stable_key' => $stableKey, 'title' => $title, 'source_type' => (string) ($input['source_type'] ?? 'website'), 'locator' => isset($input['locator']) ? (string) $input['locator'] : null, 'metadata' => $metadata];
            return ['source', $payload, [], [], ['stable_key' => $stableKey, 'title' => $title, 'source_type' => $payload['source_type'], 'locator' => $payload['locator']]];
        }
        if ($family === 'knowledge:evidence_ingest') {
            if (isset($input['endpoint_keys'])) {
                $keys = $input['endpoint_keys'];
                if (!is_array($keys) || count($keys) !== 2 || isset($input['claim_id']) || isset($input['source_id'])) {
                    throw new \InvalidArgumentException('SUPPLEMENTAL_EVIDENCE_BINDING_INVALID');
                }
                foreach (['knowledge', 'source'] as $type) {
                    if (!is_string($keys[$type] ?? null) || trim($keys[$type]) === '') {
                        throw new \InvalidArgumentException('SUPPLEMENTAL_EVIDENCE_BINDING_INVALID');
                    }
                }
                $excerpt = trim((string) ($input['excerpt'] ?? ''));
                if ($excerpt === '') throw new \InvalidArgumentException('SUPPLEMENTAL_EVIDENCE_EXCERPT_REQUIRED');
                $identity = ['endpoint_keys' => $keys, 'excerpt' => $excerpt, 'relation' => $input['relation'] ?? 'supports', 'locator' => $input['locator'] ?? null];
                $metadata = (array) ($input['metadata'] ?? []);
                if (isset($input['visibility'])) $metadata['visibility'] = strtoupper(trim((string) $input['visibility']));
                return ['evidence', $identity + ['metadata' => $metadata], [], [], $identity];
            }
            $claimId = trim((string) ($input['claim_id'] ?? '')); $sourceId = trim((string) ($input['source_id'] ?? ''));
            $claim = UuidCodec::isValid($claimId) ? $this->claims->findByCanonicalId($claimId) : null;
            $source = UuidCodec::isValid($sourceId) ? $this->sources->findByCanonicalId($sourceId) : null;
            if ($claim === null || !$claim->active || $source === null || !$source->active) throw new \InvalidArgumentException('SUPPLEMENTAL_EVIDENCE_ENDPOINT_UNRESOLVED');
            $excerpt = trim((string) ($input['excerpt'] ?? ''));
            if ($excerpt === '') throw new \InvalidArgumentException('SUPPLEMENTAL_EVIDENCE_EXCERPT_REQUIRED');
            $metadata = (array) ($input['metadata'] ?? []);
            if (array_key_exists('visibility', $input)) $metadata['visibility'] = strtoupper(trim((string) $input['visibility']));
            $payload = ['claim_id' => $claimId, 'source_id' => $sourceId, 'excerpt' => $excerpt, 'relation' => (string) ($input['relation'] ?? 'supports'), 'locator' => isset($input['locator']) ? (string) $input['locator'] : null, 'metadata' => $metadata, 'dependency_ids' => [$claimId, $sourceId], 'dependency_revisions' => [$claimId => $claim->revision, $sourceId => $source->revision]];
            return ['evidence', $payload, [$claimId, $sourceId], [
                ['type' => 'knowledge', 'id' => $claimId, 'revision' => $claim->revision],
                ['type' => 'source', 'id' => $sourceId, 'revision' => $source->revision],
            ], ['claim_id' => $claimId, 'source_id' => $sourceId, 'excerpt' => $excerpt, 'relation' => $payload['relation'], 'locator' => $payload['locator']]];
        }
        throw new \InvalidArgumentException('SUPPLEMENTAL_KNOWLEDGE_OPERATION_UNREGISTERED');
    }

    /** Resolve only verified output of the signed dependencies and guard its live revision. */
    private function resolveEvidenceEndpoints(array $keys, array $receipts): array
    {
        $ids = [];
        $revisions = [];
        foreach (['knowledge' => $this->claims, 'source' => $this->sources] as $type => $repository) {
            $owner = $repository->findByStableKey($keys[$type]);
            if ($owner === null || !$owner->active) throw new \RuntimeException('SUPPLEMENTAL_EVIDENCE_ENDPOINT_UNRESOLVED');
            $matches = array_filter($receipts, static fn (array $r): bool =>
                ($r['entity_type'] ?? '') === $type && ($r['canonical_id'] ?? '') === $owner->canonicalId
                && ($r['identity']['stable_key'] ?? '') === $keys[$type] && ($r['revision'] ?? null) === $owner->revision);
            if (count($matches) !== 1) throw new \RuntimeException('SUPPLEMENTAL_EVIDENCE_DEPENDENCY_STALE');
            $ids[$type] = $owner->canonicalId;
            $revisions[$owner->canonicalId] = $owner->revision;
        }
        return ['claim_id' => $ids['knowledge'], 'source_id' => $ids['source'],
            'dependency_ids' => array_values($ids), 'dependency_revisions' => $revisions];
    }

    private function identityMatches(string $entity, object $owner, array $identity): bool
    {
        if ($entity === 'evidence' && isset($identity['endpoint_keys'])) {
            $claim = $this->claims->findByStableKey($identity['endpoint_keys']['knowledge']);
            $source = $this->sources->findByStableKey($identity['endpoint_keys']['source']);
            if (!$claim?->active || !$source?->active) return false;
            $identity['claim_id'] = $claim->canonicalId;
            $identity['source_id'] = $source->canonicalId;
        }
        return match ($entity) {
            'knowledge' => ($owner->stableKey ?? null) === ($identity['stable_key'] ?? null)
                && ($owner->claimText ?? null) === ($identity['text'] ?? null)
                && ($owner->claimType ?? null) === ($identity['claim_type'] ?? null),
            'source' => ($owner->stableKey ?? null) === ($identity['stable_key'] ?? null)
                && ($owner->title ?? null) === ($identity['title'] ?? null)
                && ($owner->sourceType ?? null) === ($identity['source_type'] ?? null)
                && ($owner->locator ?? null) === ($identity['locator'] ?? null),
            'evidence' => ($owner->claimId ?? null) === ($identity['claim_id'] ?? null)
                && ($owner->sourceId ?? null) === ($identity['source_id'] ?? null)
                && ($owner->excerpt ?? null) === ($identity['excerpt'] ?? null)
                && ($owner->relation ?? null) === ($identity['relation'] ?? null)
                && ($owner->locator ?? null) === ($identity['locator'] ?? null),
            default => false,
        };
    }
}
