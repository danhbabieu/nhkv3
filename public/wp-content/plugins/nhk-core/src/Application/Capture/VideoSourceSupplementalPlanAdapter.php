<?php
declare(strict_types=1);

namespace NHK\Core\Application\Capture;

use NHK\Core\Application\Governance\GovernedProposalLifecycle;
use NHK\Core\Application\Governance\StagingAcceptanceScopeVerifier;
use NHK\Core\Application\Video\VideoSourceRefreshCommand;
use NHK\Core\Application\Video\VideoIntakeService;
use NHK\Core\Contracts\Video\VideoRepository;
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Governance\{CommandCanonicalizer, ProposalState};
use NHK\Core\Shared\Uuid\UuidCodec;

/** Frozen YouTube source refresh, applied only through the existing Video Governance owner. */
final class VideoSourceSupplementalPlanAdapter implements SupplementalPlanAdapter
{
    /** @param callable(string):bool $can @param callable():string $actor */
    public function __construct(
        private VideoSourceRefreshCommand $refresh,
        private VideoRepository $videos,
        private GovernedProposalLifecycle $governance,
        private StagingAcceptanceScopeVerifier $scopes,
        private $can,
        private $actor,
        private ?VideoIntakeService $intake = null,
    ) {}

    public function key(): string { return 'video'; }
    public function operationFamilies(): array { return ['video:source_refresh', 'video:create', 'video:update', 'video:reuse']; }

    public function plan(CaptureRecord $capture, array $operation): array
    {
        $family = trim((string) ($operation['operation_family'] ?? ''));
        if (in_array($family, ['video:create', 'video:update', 'video:reuse'], true)) {
            return $this->planIntake($capture, $operation, $family);
        }
        $input = is_array($operation['input'] ?? null) ? $operation['input'] : [];
        $videoId = trim((string) ($input['video_id'] ?? ''));
        $expectedRevision = (int) ($input['expected_revision'] ?? 0);
        $expectedSourceRevision = array_key_exists('expected_source_revision', $input) && $input['expected_source_revision'] !== null
            ? (int) $input['expected_source_revision'] : null;
        $idempotencyKey = trim((string) ($input['idempotency_key'] ?? ''));
        if (!UuidCodec::isValid($videoId) || $expectedRevision < 1 || $idempotencyKey === '') throw new \InvalidArgumentException('SUPPLEMENTAL_VIDEO_SOURCE_BINDING_REQUIRED');
        $preview = $this->refresh->preview($videoId, $expectedRevision, $expectedSourceRevision, $idempotencyKey);
        if (($preview['status'] ?? '') !== 'READY' || !is_array($preview['payload'] ?? null)) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_VIDEO_SOURCE_PREVIEW_UNAVAILABLE:' . (string) ($preview['reason'] ?? $preview['status'] ?? 'UNKNOWN'));
        }
        $payload = (array) $preview['payload'];
        $sourceKey = (string) ($payload['source_key'] ?? '');
        $snapshot = is_array($payload['source_snapshot'] ?? null) ? $payload['source_snapshot'] : [];
        $candidateId = 'video-source-' . hash('sha256', CommandCanonicalizer::canonicalize([
            $capture->captureId, $capture->requestFingerprint, $videoId, $preview['proposal_fingerprint'],
        ]));
        return [
            'candidates' => [[
                'candidate_id' => $candidateId, 'owner_adapter' => $this->key(), 'operation_family' => 'video:source_refresh',
                'action' => 'SOURCE_REFRESH', 'canonical_id' => $videoId, 'expected_revision' => $expectedRevision,
                'payload_fingerprint' => (string) $preview['proposal_fingerprint'],
                'owner_payload' => ['preview' => $preview], 'dependencies' => [],
                'provenance' => ['kind' => 'CAPTURE_VIDEO_SOURCE_REFRESH', 'capture_id' => $capture->captureId,
                    'source' => (string) ($snapshot['canonical_source_url'] ?? '')],
                'idempotency_key' => $idempotencyKey,
                'endpoint_bindings' => [['type' => 'video', 'id' => $videoId, 'revision' => $expectedRevision]],
                'readback' => ['video_id' => $videoId, 'source_key' => $sourceKey,
                    'source_snapshot_hash' => (string) ($snapshot['source_snapshot_hash'] ?? ''),
                    'source_revision' => (int) ($snapshot['source_revision'] ?? 0),
                    'video_revision' => $expectedRevision + (($payload['no_op'] ?? false) === true ? 0 : 1)],
            ]],
            'obligations' => ['video.source_refresh.canonical_readback' => [
                'state' => 'REQUIRED', 'candidate_ids' => [$candidateId],
                'capture_id' => $capture->captureId, 'video_id' => $videoId,
            ]],
        ];
    }

    public function apply(CaptureRecord $capture, array $candidate, array $authorization): array
    {
        if (in_array((string) ($candidate['operation_family'] ?? ''), ['video:create', 'video:update', 'video:reuse'], true)) {
            return $this->applyIntake($capture, $candidate, $authorization);
        }
        if (($authorization['owner_confirmed'] ?? false) !== true || ($authorization['server_approval_verified'] ?? false) !== true
            || ($authorization['capture_id'] ?? '') !== $capture->captureId || !is_array($authorization['approval'] ?? null)) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_OWNER_CONFIRMATION_REQUIRED');
        }
        foreach (['nhk_internal_content_operations', 'nhk_create_proposals', 'nhk_approve_proposals', 'nhk_apply_proposals'] as $capability) {
            if (!is_callable($this->can) || !(bool) ($this->can)($capability)) throw new \RuntimeException('SUPPLEMENTAL_GOVERNANCE_CAPABILITY_REQUIRED:' . $capability);
        }
        $preview = $candidate['owner_payload']['preview'] ?? null;
        if (!is_array($preview) || ($preview['status'] ?? '') !== 'READY' || !is_array($preview['payload'] ?? null)) throw new \InvalidArgumentException('SUPPLEMENTAL_VIDEO_FROZEN_PREVIEW_INVALID');
        if (!hash_equals((string) ($candidate['payload_fingerprint'] ?? ''), (string) ($preview['proposal_fingerprint'] ?? ''))
            || !hash_equals((string) ($preview['proposal_fingerprint'] ?? ''), hash('sha256', CommandCanonicalizer::canonicalize((array) $preview['payload'])))) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_VIDEO_FROZEN_PREVIEW_TAMPERED');
        }
        $videoId = (string) ($preview['video_id'] ?? '');
        $expectedRevision = (int) ($preview['expected_revision'] ?? 0);
        $expectedSourceRevision = $preview['expected_source_revision'] ?? null;
        $key = (string) ($preview['idempotency_key'] ?? '');
        $planFingerprint = (string) ($authorization['plan_fingerprint'] ?? '');
        $candidateId = (string) ($candidate['candidate_id'] ?? '');
        if ($planFingerprint === '' || $candidateId === '') throw new \InvalidArgumentException('SUPPLEMENTAL_VIDEO_PLAN_BINDING_REQUIRED');
        $frozenPayload = (array) $preview['payload'];
        $existing = $this->governance->findByIdempotencyKey($key);
        if ($existing !== null) {
            $existingFrozenPayload = $existing->payload;
            foreach (['capture_id', 'capture_fingerprint', 'capture_revision', 'staging_acceptance', 'supplemental_plan_fingerprint', 'supplemental_candidate_id'] as $authorizationField) unset($existingFrozenPayload[$authorizationField]);
            if ($existing->entityType !== 'video' || $existing->operation !== 'source_refresh'
                || $existing->subjectId !== $videoId || $existing->targetUuid !== $videoId
                || ($existing->payload['capture_id'] ?? '') !== $capture->captureId
                || ($existing->payload['capture_fingerprint'] ?? '') !== $capture->requestFingerprint
                || ($existing->payload['supplemental_plan_fingerprint'] ?? '') !== $planFingerprint
                || ($existing->payload['supplemental_candidate_id'] ?? '') !== $candidateId
                || !hash_equals(hash('sha256', CommandCanonicalizer::canonicalize($existingFrozenPayload)), hash('sha256', CommandCanonicalizer::canonicalize($frozenPayload)))) {
                throw new \RuntimeException('SUPPLEMENTAL_VIDEO_IDEMPOTENCY_BINDING_CONFLICT');
            }
            $proposal = $existing;
            if ($proposal->state !== ProposalState::APPLIED) {
                $video = $this->videos->findByCanonicalId($videoId);
                if ($video === null || $video->revision !== $expectedRevision) return ['status' => 'PARTIAL', 'reason' => 'SUPPLEMENTAL_VIDEO_REVISION_STALE'];
            }
        } else {
            $video = $this->videos->findByCanonicalId($videoId);
            if ($video === null || $video->revision !== $expectedRevision) return ['status' => 'PARTIAL', 'reason' => 'SUPPLEMENTAL_VIDEO_REVISION_STALE'];
            $scope = $this->scopes->issueForVideoSourceRefresh($capture, [
                'video_id' => $videoId, 'expected_revision' => $expectedRevision,
                'expected_source_revision' => $expectedSourceRevision, 'idempotency_key' => $key,
                'supplemental_plan_fingerprint' => $planFingerprint, 'supplemental_candidate_id' => $candidateId,
            ]);
            $payload = $frozenPayload + [
                'capture_id' => $capture->captureId, 'capture_fingerprint' => $capture->requestFingerprint,
                'capture_revision' => $capture->revision, 'supplemental_plan_fingerprint' => $planFingerprint,
                'supplemental_candidate_id' => $candidateId, 'staging_acceptance' => $scope,
            ];
            $proposal = $this->governance->createFromArguments([
                'operation' => 'source_refresh', 'entity_type' => 'video', 'subject_id' => $videoId,
                'target_uuid' => $videoId, 'expected_revision' => $expectedRevision,
                'idempotency_key' => $key, 'payload' => $payload,
            ]);
        }
        if ($proposal->state === ProposalState::DRAFT) $proposal = $this->governance->submit($proposal->id);
        if ($proposal->state === ProposalState::SUBMITTED) {
            $actor = trim((string) ($this->actor)());
            if ($actor === '') throw new \RuntimeException('SUPPLEMENTAL_GOVERNANCE_ACTOR_REQUIRED');
            $proposal = $this->governance->approve($proposal->id, $proposal->contentFingerprint, $proposal->dependencyFingerprint, $actor);
        }
        if ($proposal->state !== ProposalState::APPLIED) {
            $eligibility = $this->governance->eligibility($proposal->id);
            if (($eligibility['ready'] ?? false) !== true) return ['status' => 'PARTIAL', 'reason' => 'SUPPLEMENTAL_VIDEO_GOVERNANCE_INELIGIBLE', 'eligibility' => $eligibility, 'proposal_id' => $proposal->id];
        }
        $applyReceipt = $this->governance->apply($proposal->id);
        $canonicalReadback = $applyReceipt['canonical_readback'] ?? null;
        if (!is_array($canonicalReadback) || ($canonicalReadback['canonical_id'] ?? '') !== $videoId) {
            return ['status' => 'PARTIAL', 'reason' => 'SUPPLEMENTAL_VIDEO_GOVERNANCE_READBACK_UNAVAILABLE', 'owner_receipt' => $applyReceipt];
        }
        $receipt = ['status' => 'VERIFIED', 'proposal_id' => $proposal->id,
            'canonical_readback' => $canonicalReadback, 'owner_receipt' => $applyReceipt,
            'source_snapshot_hash' => (string) ($candidate['readback']['source_snapshot_hash'] ?? '')];
        $verified = $this->readBack($capture, $candidate, $receipt);
        return ($verified['status'] ?? '') === 'VERIFIED'
            ? array_replace($receipt, ['canonical_readback' => $verified['canonical_readback']])
            : ['status' => 'PARTIAL', 'reason' => (string) ($verified['reason'] ?? 'VIDEO_SOURCE_READBACK_UNVERIFIED'), 'owner_receipt' => $applyReceipt];
    }

    public function readBack(CaptureRecord $capture, array $candidate, array $receipt): array
    {
        if (in_array((string) ($candidate['operation_family'] ?? ''), ['video:create', 'video:update', 'video:reuse'], true)) {
            $expected = (array) ($candidate['readback'] ?? []);
            $videoId = (string) ($expected['video_id'] ?? '');
            $video = $this->videos->findByCanonicalId($videoId);
            if ($video === null || !$video->active || $video->canonicalUrl !== (string) ($expected['canonical_url'] ?? '')
                || $video->externalVideoId !== (string) ($expected['external_video_id'] ?? '')) {
                return ['status' => 'BLOCKED', 'reason' => 'VIDEO_CANONICAL_READBACK_UNVERIFIED'];
            }
            return ['status' => 'VERIFIED', 'canonical_readback' => [
                'capture_id' => $capture->captureId, 'video_id' => $video->canonicalId,
                'video_revision' => $video->revision, 'platform' => $video->platform,
                'external_video_id' => $video->externalVideoId, 'canonical_url' => $video->canonicalUrl,
            ]];
        }
        $expected = (array) ($candidate['readback'] ?? []);
        $videoId = (string) ($expected['video_id'] ?? '');
        $video = $this->videos->findByCanonicalId($videoId);
        if ($video === null || !$video->active || $video->revision !== (int) ($expected['video_revision'] ?? 0)) return ['status' => 'BLOCKED', 'reason' => 'VIDEO_CANONICAL_REVISION_READBACK_MISMATCH'];
        $sourceKey = (string) ($expected['source_key'] ?? '');
        $source = is_array($video->metadata[$sourceKey] ?? null) ? $video->metadata[$sourceKey] : [];
        if ($sourceKey === '' || !hash_equals((string) ($expected['source_snapshot_hash'] ?? ''), (string) ($source['source_snapshot_hash'] ?? ''))
            || (int) ($source['source_revision'] ?? 0) !== (int) ($expected['source_revision'] ?? 0)) return ['status' => 'BLOCKED', 'reason' => 'VIDEO_SOURCE_SNAPSHOT_READBACK_MISMATCH'];
        return ['status' => 'VERIFIED', 'canonical_readback' => [
            'capture_id' => $capture->captureId, 'video_id' => $video->canonicalId,
            'video_revision' => $video->revision, 'source_key' => $sourceKey,
            'source_revision' => (int) $source['source_revision'],
            'source_snapshot_hash' => (string) $source['source_snapshot_hash'],
            'external_video_id' => $video->externalVideoId, 'canonical_url' => $video->canonicalUrl,
        ]];
    }

    /** @return array{candidates:list<array<string,mixed>>,obligations:array<string,mixed>} */
    private function planIntake(CaptureRecord $capture, array $operation, string $family): array
    {
        if ($this->intake === null) throw new \RuntimeException('SUPPLEMENTAL_VIDEO_INTAKE_UNAVAILABLE');
        $input = is_array($operation['input'] ?? null) ? $operation['input'] : [];
        $url = trim((string) ($input['url'] ?? ''));
        $subject = is_array($input['resolved_subject'] ?? null) ? $input['resolved_subject'] : null;
        if ($url === '' || !is_array($subject) || trim((string) ($subject['id'] ?? '')) === '' || trim((string) ($subject['type'] ?? '')) === '') {
            throw new \InvalidArgumentException('SUPPLEMENTAL_VIDEO_SUBJECT_BINDING_REQUIRED');
        }
        try {
            $preview = $this->intake->preview(
                $url,
                (string) ($input['user_hint'] ?? ''),
                isset($input['intended_category']) ? (string) $input['intended_category'] : null,
                is_array($input['intended_relations'] ?? null) ? $input['intended_relations'] : [],
                (string) ($input['editorial_instruction'] ?? ''),
                $subject,
                (string) ($input['editorial_title'] ?? ''),
                (string) ($input['compliance_note'] ?? ''),
                false,
                $capture->captureId,
                $capture->revision,
                (string) ($input['content_purpose'] ?? 'specimen_intro'),
            );
        } catch (\NHK\Core\Domain\Video\VideoException $exception) {
            $diagnostics = $exception->diagnostics;
            $quality = is_array($diagnostics['quality'] ?? null) ? $diagnostics['quality'] : (is_array($diagnostics['quality_report'] ?? null) ? $diagnostics['quality_report'] : []);
            $blockers = array_values(array_unique(array_map('strval', array_merge(
                (array) ($quality['blockers'] ?? $diagnostics['quality_blockers'] ?? []),
                (array) ($diagnostics['seo_blockers'] ?? []),
                (array) ($diagnostics['terminal']['codes'] ?? []),
            ))));
            throw new \InvalidArgumentException($exception->getMessage() . ($blockers === [] ? '' : ':' . implode(',', $blockers)), 0, $exception);
        }
        $args = $this->intake->proposalArguments($preview, (string) ($input['idempotency_key'] ?? ('capture:' . $capture->captureId . ':video:' . hash('sha256', $url))));
        $payload = (array) ($args['payload'] ?? []);
        $videoId = (string) ($args['subject_id'] ?? '');
        $existing = $this->videos->findByExternalReference((string) (($payload['metadata']['source']['platform'] ?? 'youtube')), (string) ($payload['metadata']['source']['external_video_id'] ?? ''));
        if ($family === 'video:create' && $existing !== null) throw new \InvalidArgumentException('SUPPLEMENTAL_VIDEO_DUPLICATE_EXTERNAL_REFERENCE');
        if ($family === 'video:update' && ($existing === null || $existing->canonicalId !== $videoId)) throw new \InvalidArgumentException('SUPPLEMENTAL_VIDEO_UPDATE_TARGET_MISMATCH');
        $candidateId = 'video-' . $family . '-' . hash('sha256', CommandCanonicalizer::canonicalize([$capture->captureId, $capture->requestFingerprint, $args['idempotency_key'], $payload]));
        $source = is_array($payload['metadata']['source'] ?? null) ? $payload['metadata']['source'] : [];
        $action = $family === 'video:reuse' ? 'REUSE' : strtoupper(str_replace('video:', '', $family));
        $existingRevision = (int) ($args['expected_revision'] ?? 0);
        $isExistingOwner = $videoId !== '' && $existingRevision > 0;
        $candidateKey = $isExistingOwner ? '' : 'video-external:' . hash('sha256', CommandCanonicalizer::canonicalize([
            (string) ($source['platform'] ?? 'youtube'),
            (string) ($source['external_video_id'] ?? ''),
        ]));
        $endpointBindings = [[
            'type' => (string) $subject['type'],
            'id' => (string) $subject['id'],
            'revision' => (int) ($subject['revision'] ?? 0),
        ]];
        if ($isExistingOwner) $endpointBindings[] = ['type' => 'video', 'id' => $videoId, 'revision' => $existingRevision];
        return ['candidates' => [[
            'candidate_id' => $candidateId, 'owner_adapter' => $this->key(), 'operation_family' => $family,
            'action' => $action, 'canonical_id' => $isExistingOwner ? $videoId : null, 'candidate_key' => $candidateKey !== '' ? $candidateKey : null,
            'expected_revision' => $isExistingOwner ? $existingRevision : null,
            'payload_fingerprint' => hash('sha256', CommandCanonicalizer::canonicalize($payload)),
            'owner_payload' => ['proposal_arguments' => $args, 'preview' => $preview->toArray()], 'dependencies' => [],
            'provenance' => ['kind' => 'CAPTURE_VIDEO_INTAKE', 'capture_id' => $capture->captureId, 'source' => (string) ($source['canonical_source_url'] ?? '')],
            'idempotency_key' => (string) $args['idempotency_key'],
            'endpoint_bindings' => $endpointBindings,
            'readback' => ['video_id' => $videoId, 'canonical_url' => (string) ($payload['url'] ?? ''), 'external_video_id' => (string) ($source['external_video_id'] ?? '')],
        ]], 'obligations' => ['video.canonical_readback' => ['state' => 'REQUIRED', 'candidate_ids' => [$candidateId], 'capture_id' => $capture->captureId, 'video_id' => $videoId]]];
    }

    private function applyIntake(CaptureRecord $capture, array $candidate, array $authorization): array
    {
        if (($authorization['owner_confirmed'] ?? false) !== true || ($authorization['server_approval_verified'] ?? false) !== true) throw new \InvalidArgumentException('SUPPLEMENTAL_OWNER_CONFIRMATION_REQUIRED');
        foreach (['nhk_internal_content_operations', 'nhk_create_proposals', 'nhk_approve_proposals', 'nhk_apply_proposals'] as $capability) if (!is_callable($this->can) || !(bool) ($this->can)($capability)) throw new \RuntimeException('SUPPLEMENTAL_GOVERNANCE_CAPABILITY_REQUIRED:' . $capability);
        $args = (array) ($candidate['owner_payload']['proposal_arguments'] ?? []);
        $family = (string) ($candidate['operation_family'] ?? '');
        if ($family === 'video:reuse') return ['status' => 'VERIFIED', 'canonical_readback' => $this->readBack($capture, $candidate, [])['canonical_readback'] ?? []];
        $planFingerprint = (string) ($authorization['plan_fingerprint'] ?? '');
        // Build the exact governed payload before signing the scope. The
        // proposal verifier recomputes its descriptor from this payload;
        // signing the pre-binding payload would make the later supplemental
        // fields look like tampering even though they are server-owned.
        $payload = (array) ($args['payload'] ?? []);
        $payload += [
            'capture_id' => $capture->captureId,
            'capture_fingerprint' => $capture->requestFingerprint,
            'capture_revision' => $capture->revision,
            'supplemental_plan_fingerprint' => $planFingerprint,
            'supplemental_candidate_id' => (string) ($candidate['candidate_id'] ?? ''),
        ];
        $scope = $this->scopes->issueForVideoPlan($capture, [
            'operation' => (string) ($args['operation'] ?? 'ingest'), 'entity_type' => 'video',
            // The signed descriptor must carry the exact Proposal owner and
            // idempotency binding.  Omitting these fields made the packet
            // appear valid while verification compared an empty subject/key
            // against the approved command and failed closed with a scope
            // mismatch during supplemental CREATE.
            'subject_id' => (string) ($args['subject_id'] ?? ''),
            'idempotency_key' => (string) ($args['idempotency_key'] ?? ''),
            'target_uuid' => $args['target_uuid'] ?? null, 'expected_revision' => (int) ($args['expected_revision'] ?? 0),
            'proposed_uuid' => (string) ($args['subject_id'] ?? ''), 'plan_fingerprint' => $planFingerprint,
            'supplemental_plan_fingerprint' => $planFingerprint,
            'supplemental_candidate_id' => (string) ($candidate['candidate_id'] ?? ''),
            'supplemental_operation_family' => $family,
            'payload' => $payload,
        ]);
        $payload['staging_acceptance'] = $scope;
        $existing = $this->governance->findByIdempotencyKey((string) ($args['idempotency_key'] ?? ''));
        $proposal = $existing ?? $this->governance->createFromArguments(array_replace($args, ['payload' => $payload]));
        if ($proposal->state === ProposalState::DRAFT) $proposal = $this->governance->submit($proposal->id);
        if ($proposal->state === ProposalState::SUBMITTED) $proposal = $this->governance->approve($proposal->id, $proposal->contentFingerprint, $proposal->dependencyFingerprint, (string) ($this->actor)());
        if ($proposal->state !== ProposalState::APPLIED) { $eligibility = $this->governance->eligibility($proposal->id); if (($eligibility['ready'] ?? false) !== true) return ['status' => 'PARTIAL', 'reason' => 'SUPPLEMENTAL_VIDEO_GOVERNANCE_INELIGIBLE', 'eligibility' => $eligibility]; }
        $receipt = $this->governance->apply($proposal->id);
        $read = $this->readBack($capture, $candidate, ['canonical_readback' => $receipt['canonical_readback'] ?? []]);
        return ($read['status'] ?? '') === 'VERIFIED' ? ['status' => 'VERIFIED', 'proposal_id' => $proposal->id, 'owner_receipt' => $receipt, 'canonical_readback' => $read['canonical_readback']] : ['status' => 'PARTIAL', 'reason' => (string) ($read['reason'] ?? 'VIDEO_CANONICAL_READBACK_UNVERIFIED'), 'owner_receipt' => $receipt];
    }
}
