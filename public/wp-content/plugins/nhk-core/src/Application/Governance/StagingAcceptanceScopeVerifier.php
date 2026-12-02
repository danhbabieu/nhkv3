<?php
declare(strict_types=1);

namespace NHK\Core\Application\Governance;

use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Governance\{CommandCanonicalizer, Proposal};
use NHK\Core\Contracts\Video\VideoRepository;
use NHK\Core\Domain\Video\YouTubeSourceSnapshot;
use NHK\Core\Shared\Uuid\UuidCodec;
use NHK\Core\Application\Media\MediaTargetNormalizer;

/**
 * The single owner of server-issued, Capture-derived staging acceptance.
 *
 * A client may describe intent and exact references, but it cannot mint an
 * approved packet: the packet is admitted by the server, fingerprinted and
 * signed with the staging secret before any governed writer can use it.
 */
final class StagingAcceptanceScopeVerifier
{
    /** @param callable():string $environment @param callable(array<string,mixed>,CaptureRecord,array<string,mixed>,array<int,array<string,mixed>>):bool|null $admission @param callable(string):bool|null $can */
    public function __construct(
        private $environment,
        private ?string $signingSecret = null,
        private $admission = null,
        private int $ttlSeconds = 900,
        private $can = null,
        private ?VideoRepository $videos = null,
        private ?MediaTargetNormalizer $targetNormalizer = null,
    ) {}

    /** @param list<array<string,mixed>> $assets @return array<string,mixed> */
    public function issueForCapture(CaptureRecord $capture, array $input, array $assets): array
    {
        $environment = $this->environmentName();
        if (in_array($environment, ['production', 'prod'], true)) throw new \RuntimeException('STAGING_PRODUCTION_FORBIDDEN');
        if ($environment !== 'staging') throw new \RuntimeException('STAGING_SCOPE_ENVIRONMENT_REQUIRED');
        if ($this->secret() === '') throw new \RuntimeException('STAGING_SCOPE_SIGNING_KEY_REQUIRED');
        $this->requireCapability();
        if (!is_callable($this->admission)) throw new \RuntimeException('STAGING_SCOPE_ADMISSION_REQUIRED');
        $intent = strtoupper(trim((string) ($input['intent'] ?? '')));
        if (!in_array($intent, ['IMAGE_ARTICLE', 'TEXT_ARTICLE', 'MEDIA_ENRICHMENT'], true)) throw new \RuntimeException('STAGING_SCOPE_INTENT_INVALID');

        $bindings = $this->bindingEntries($input, $assets);
        if ($bindings === []) throw new \RuntimeException('STAGING_SCOPE_BINDINGS_REQUIRED');
        $mediaIds = array_values(array_unique(array_map(static fn (array $binding): string => (string) $binding['media_id'], $bindings)));
        $base = [
            'approved' => true,
            'environment' => 'staging',
            'capture_id' => $capture->captureId,
            'capture_fingerprint' => $capture->requestFingerprint,
            'capture_revision' => $capture->revision,
            'operation_family' => 'media_usage_reconciliation',
            'entity_type' => 'media',
            'operation' => 'representative_bind',
            'writer' => 'canonical_media_binding',
            'entrypoint' => 'nhk.capture.ingest',
            'intent' => $intent,
            'media_ids' => $mediaIds,
            'target' => $bindings[0]['target'],
            'bindings' => $bindings,
            'required_capabilities' => ['nhk_internal_content_operations'],
            'request_fingerprint' => $capture->requestFingerprint,
            'payload_fingerprint' => $this->payloadFingerprint($input),
            'issued_at' => gmdate('c'),
            'expires_at' => gmdate('c', time() + max(1, $this->ttlSeconds)),
        ];
        if (!(bool) ($this->admission)($base, $capture, $input, $assets)) throw new \RuntimeException('STAGING_SCOPE_NOT_ADMITTED');
        $fingerprint = hash('sha256', CommandCanonicalizer::canonicalize($base));
        return $base + ['fingerprint' => $fingerprint, 'signature' => hash_hmac('sha256', $fingerprint, $this->secret())];
    }

    /** Issue the exact Capture-owned packet for an Article MediaUsage mutation. */
    public function issueForMediaUsageOperation(CaptureRecord $capture, array $operation): array
    {
        $environment = $this->environmentName();
        if (in_array($environment, ['production', 'prod'], true)) throw new \RuntimeException('STAGING_PRODUCTION_FORBIDDEN');
        if ($environment !== 'staging') throw new \RuntimeException('STAGING_SCOPE_ENVIRONMENT_REQUIRED');
        if ($this->secret() === '') throw new \RuntimeException('STAGING_SCOPE_SIGNING_KEY_REQUIRED');
        $this->requireCapability();
        if (!is_callable($this->admission)) throw new \RuntimeException('STAGING_SCOPE_ADMISSION_REQUIRED');

        $op = strtolower(trim((string) ($operation['operation'] ?? '')));
        if (!in_array($op, ['add', 'replace', 'remove'], true)) throw new \RuntimeException('STAGING_MEDIA_USAGE_OPERATION_INVALID');
        $media = is_array($operation['media'] ?? null) ? $operation['media'] : (is_array($operation['media_ref'] ?? null) ? $operation['media_ref'] : []);
        $mediaId = trim((string) ($media['id'] ?? $media['media_id'] ?? ''));
        $target = is_array($operation['target'] ?? null) ? $operation['target'] : [];
        $targetType = strtolower(trim((string) ($target['type'] ?? '')));
        $targetId = trim((string) ($target['id'] ?? ''));
        if (!UuidCodec::isValid($mediaId) || $targetType === '') throw new \RuntimeException('STAGING_EXACT_MEDIA_USAGE_REFERENCE_REQUIRED');
        if ($this->targetNormalizer !== null) {
            try { $target = $this->targetNormalizer->normalizeRequestTarget($target); } catch (\Throwable $error) { throw new \RuntimeException('STAGING_EXACT_MEDIA_USAGE_REFERENCE_REQUIRED', 0, $error); }
            $targetType = (string) $target['type'];
            $targetId = (string) $target['id'];
        } elseif ($targetType === 'wp_post') {
            $blog = (int) ($target['blog_id'] ?? 1);
            $post = (int) ($target['post_id'] ?? $targetId);
            if ($blog < 1 || $post < 1) throw new \RuntimeException('STAGING_EXACT_MEDIA_USAGE_REFERENCE_REQUIRED');
            $target = ['type' => 'wp_post', 'id' => $blog . ':' . $post];
        } elseif (!UuidCodec::isValid($targetId)) {
            throw new \RuntimeException('STAGING_EXACT_MEDIA_USAGE_REFERENCE_REQUIRED');
        } else {
            $target = ['type' => $targetType, 'id' => $targetId];
        }
        $payload = $this->canonicalizeMediaUsageOperation(array_replace($operation, [
            'operation' => $op,
            'media' => ['id' => $mediaId],
            'target' => $target,
            'capture_id' => $capture->captureId,
            'capture_fingerprint' => $capture->requestFingerprint,
            'capture_revision' => $capture->revision,
        ]));
        $base = [
            'approved' => true, 'environment' => 'staging', 'capture_id' => $capture->captureId,
            'capture_fingerprint' => $capture->requestFingerprint, 'capture_revision' => $capture->revision,
            'operation_family' => 'media_usage_reconciliation', 'entity_type' => 'media', 'operation' => $op,
            'writer' => 'canonical_governed', 'entrypoint' => 'nhk.capture.ingest',
            'subject_id' => $mediaId, 'media_ids' => [$mediaId], 'target' => $target,
            'target_uuid' => $targetType === 'wp_post' ? null : $targetId,
            'usage_id' => (string) ($payload['usage_id'] ?? ''),
            'expected_usage_revision' => (int) ($payload['expected_usage_revision'] ?? 0),
            'idempotency_key' => (string) ($payload['idempotency_key'] ?? ''),
            'payload_fingerprint' => hash('sha256', CommandCanonicalizer::canonicalize($payload)),
            'issued_at' => gmdate('c'), 'expires_at' => gmdate('c', time() + max(1, $this->ttlSeconds)),
        ];
        if (!(bool) ($this->admission)($base, $capture, ['intent' => 'IMAGE_ARTICLE', 'media_operations' => [$payload]], [])) throw new \RuntimeException('STAGING_SCOPE_NOT_ADMITTED');
        $fingerprint = hash('sha256', CommandCanonicalizer::canonicalize($base));
        return $base + ['fingerprint' => $fingerprint, 'signature' => hash_hmac('sha256', $fingerprint, $this->secret())];
    }

    /**
     * Return the exact semantic operation shape used by scope issuance and
     * governed proposal verification. Authorization fields never enter this
     * payload; endpoint normalization does.
     *
     * @param array<string,mixed> $operation
     * @return array<string,mixed>
     */
    public function canonicalizeMediaUsageOperation(array $operation): array
    {
        $op = strtolower(trim((string) ($operation['operation'] ?? '')));
        if (!in_array($op, ['add', 'replace', 'remove'], true)) throw new \RuntimeException('STAGING_MEDIA_USAGE_OPERATION_INVALID');
        $media = is_array($operation['media'] ?? null) ? $operation['media'] : (is_array($operation['media_ref'] ?? null) ? $operation['media_ref'] : []);
        $mediaId = trim((string) ($media['id'] ?? $media['media_id'] ?? ''));
        $target = is_array($operation['target'] ?? null) ? $operation['target'] : [];
        $targetType = strtolower(trim((string) ($target['type'] ?? '')));
        $targetId = trim((string) ($target['id'] ?? ''));
        if (!UuidCodec::isValid($mediaId) || $targetType === '') throw new \RuntimeException('STAGING_EXACT_MEDIA_USAGE_REFERENCE_REQUIRED');
        if ($this->targetNormalizer !== null) {
            try { $target = $this->targetNormalizer->normalizeRequestTarget($target); } catch (\Throwable $error) { throw new \RuntimeException('STAGING_EXACT_MEDIA_USAGE_REFERENCE_REQUIRED', 0, $error); }
        } elseif ($targetType === 'wp_post') {
            if (preg_match('/^[1-9][0-9]*:[1-9][0-9]*$/', $targetId) !== 1) {
                $blog = (int) ($target['blog_id'] ?? 1);
                $post = (int) ($target['post_id'] ?? 0);
                if ($blog < 1 || $post < 1) throw new \RuntimeException('STAGING_EXACT_MEDIA_USAGE_REFERENCE_REQUIRED');
                $target = ['type' => 'wp_post', 'id' => $blog . ':' . $post];
            } else {
                $target = ['type' => 'wp_post', 'id' => $targetId];
            }
        } elseif (!UuidCodec::isValid($targetId)) {
            throw new \RuntimeException('STAGING_EXACT_MEDIA_USAGE_REFERENCE_REQUIRED');
        } else {
            $target = ['type' => $targetType, 'id' => $targetId];
        }
        return StagingAcceptanceScope::withoutAuthorization(array_replace($operation, [
            'operation' => $op,
            'media' => ['id' => $mediaId],
            'target' => $target,
        ]));
    }

    /** Issue one exact scope for an existing Media metadata update. */
    public function issueForMediaMetadataUpdate(CaptureRecord $capture, array $operation, string $mediaId, int $expectedRevision): array
    {
        $environment = $this->environmentName();
        if (in_array($environment, ['production', 'prod'], true)) throw new \RuntimeException('STAGING_PRODUCTION_FORBIDDEN');
        if ($environment !== 'staging') throw new \RuntimeException('STAGING_SCOPE_ENVIRONMENT_REQUIRED');
        if ($this->secret() === '') throw new \RuntimeException('STAGING_SCOPE_SIGNING_KEY_REQUIRED');
        $this->requireCapability();
        if (!is_callable($this->admission)) throw new \RuntimeException('STAGING_SCOPE_ADMISSION_REQUIRED');
        if (!UuidCodec::isValid($mediaId) || $expectedRevision < 1) throw new \RuntimeException('STAGING_MEDIA_METADATA_BINDING_REQUIRED');
        $operation['operation'] = 'update';
        $operation['media'] = ['id' => $mediaId];
        $operation['capture_id'] = $capture->captureId;
        $operation['capture_fingerprint'] = $capture->requestFingerprint;
        $payloadFingerprint = hash('sha256', CommandCanonicalizer::canonicalize($operation));
        $base = [
            'approved' => true, 'environment' => 'staging', 'capture_id' => $capture->captureId,
            'capture_fingerprint' => $capture->requestFingerprint, 'request_fingerprint' => $capture->requestFingerprint,
            'operation_family' => 'media_metadata_reconciliation', 'entity_type' => 'media', 'operation' => 'update',
            'writer' => 'canonical_governed', 'entrypoint' => 'nhk.capture.ingest', 'target_uuid' => $mediaId,
            'expected_revision' => $expectedRevision, 'payload_fingerprint' => $payloadFingerprint,
            'issued_at' => gmdate('c'), 'expires_at' => gmdate('c', time() + max(1, $this->ttlSeconds)),
        ];
        if (!(bool) ($this->admission)($base, $capture, ['intent' => 'MEDIA_ENRICHMENT', 'media_operations' => [$operation]], [])) throw new \RuntimeException('STAGING_SCOPE_NOT_ADMITTED');
        $fingerprint = hash('sha256', CommandCanonicalizer::canonicalize($base));
        return $base + ['fingerprint' => $fingerprint, 'signature' => hash_hmac('sha256', $fingerprint, $this->secret())];
    }

    /** @param array{video_id:string,expected_revision:int,expected_source_revision:?int,idempotency_key:string} $request @return array<string,mixed> */
    public function issueForVideoSourceRefresh(CaptureRecord $capture, array $request): array
    {
        $environment = $this->environmentName();
        if (in_array($environment, ['production', 'prod'], true)) throw new \RuntimeException('STAGING_PRODUCTION_FORBIDDEN');
        if ($environment !== 'staging') throw new \RuntimeException('STAGING_SCOPE_ENVIRONMENT_REQUIRED');
        if ($this->secret() === '') throw new \RuntimeException('STAGING_SCOPE_SIGNING_KEY_REQUIRED');
        $this->requireCapability();
        if (!is_callable($this->admission)) throw new \RuntimeException('STAGING_SCOPE_ADMISSION_REQUIRED');
        $videoId = trim((string) ($request['video_id'] ?? ''));
        $expectedRevision = (int) ($request['expected_revision'] ?? 0);
        $expectedSourceRevision = !array_key_exists('expected_source_revision', $request) || $request['expected_source_revision'] === null ? null : (int) $request['expected_source_revision'];
        $idempotencyKey = trim((string) ($request['idempotency_key'] ?? ''));
        if (!UuidCodec::isValid($videoId) || $expectedRevision < 1 || $idempotencyKey === '') throw new \RuntimeException('STAGING_VIDEO_SOURCE_REFRESH_BINDING_REQUIRED');
        $requestFingerprint = hash('sha256', CommandCanonicalizer::canonicalize(['video_id' => $videoId, 'expected_revision' => $expectedRevision, 'expected_source_revision' => $expectedSourceRevision, 'idempotency_key' => $idempotencyKey]));
        $base = [
            'approved' => true, 'environment' => 'staging', 'capture_id' => $capture->captureId,
            'capture_fingerprint' => $capture->requestFingerprint, 'capture_revision' => $capture->revision,
            'request_fingerprint' => $requestFingerprint,
            'operation_family' => 'video_source_refresh', 'entity_type' => 'video', 'operation' => 'source_refresh',
            'writer' => 'canonical_governed', 'entrypoint' => 'nhk.video.source.refresh', 'target_uuid' => $videoId,
            'expected_revision' => $expectedRevision, 'expected_source_revision' => $expectedSourceRevision,
            'supplemental_plan_fingerprint' => (string) ($request['supplemental_plan_fingerprint'] ?? ''),
            'supplemental_candidate_id' => (string) ($request['supplemental_candidate_id'] ?? ''),
            'idempotency_key' => $idempotencyKey, 'issued_at' => gmdate('c'), 'expires_at' => gmdate('c', time() + max(1, $this->ttlSeconds)),
        ];
        if (!(bool) ($this->admission)($base, $capture, $request, [])) throw new \RuntimeException('STAGING_SCOPE_NOT_ADMITTED');
        $fingerprint = hash('sha256', CommandCanonicalizer::canonicalize($base));
        return $base + ['fingerprint' => $fingerprint, 'signature' => hash_hmac('sha256', $fingerprint, $this->secret())];
    }

    /** @param array<string,mixed> $scope */
    public function verifyVideoSourceRefresh(array $scope, string $videoId, int $expectedRevision, ?int $expectedSourceRevision, string $idempotencyKey): bool
    {
        if (!$this->verifyPacket($scope) || ($scope['writer'] ?? '') !== 'canonical_governed') return false;
        $requestFingerprint = hash('sha256', CommandCanonicalizer::canonicalize(['video_id' => $videoId, 'expected_revision' => $expectedRevision, 'expected_source_revision' => $expectedSourceRevision, 'idempotency_key' => $idempotencyKey]));
        return ($scope['operation_family'] ?? '') === 'video_source_refresh'
            && ($scope['entity_type'] ?? '') === 'video' && ($scope['operation'] ?? '') === 'source_refresh'
            && ($scope['target_uuid'] ?? '') === $videoId && (int) ($scope['expected_revision'] ?? -1) === $expectedRevision
            && ($scope['expected_source_revision'] ?? null) === $expectedSourceRevision
            && hash_equals((string) ($scope['idempotency_key'] ?? ''), $idempotencyKey)
            && hash_equals((string) ($scope['request_fingerprint'] ?? ''), $requestFingerprint);
    }

    /** @param array<string,mixed> $plan @return array<string,mixed> */
    public function issueForCaptureDependencyPlan(CaptureRecord $capture, array $plan): array
    {
        $environment = $this->environmentName();
        if (in_array($environment, ['production', 'prod'], true)) throw new \RuntimeException('STAGING_PRODUCTION_FORBIDDEN');
        if ($environment !== 'staging') throw new \RuntimeException('STAGING_SCOPE_ENVIRONMENT_REQUIRED');
        if ($this->secret() === '') throw new \RuntimeException('STAGING_SCOPE_SIGNING_KEY_REQUIRED');
        $this->requireCapability();
        if (!is_callable($this->admission)) throw new \RuntimeException('STAGING_SCOPE_ADMISSION_REQUIRED');
        // Parent provenance is server-derived from the persisted Capture. The
        // caller supplies only the child command; Capture revision remains
        // signed scope metadata and is not part of the child command hash.
        $plan['payload'] = is_array($plan['payload'] ?? null) ? $plan['payload'] : [];
        $descriptor = StagingOperationDescriptor::fromPlan($plan, $capture->captureId, $capture->requestFingerprint);
        $policy = (new GovernedOperationPolicyRegistry())->find($descriptor->entityType, $descriptor->operation);
        if ($policy === null || !$policy->captureStagingAllowed || !in_array($descriptor->entityType, ['source', 'knowledge', 'evidence'], true)) throw new \RuntimeException('STAGING_DEPENDENCY_OPERATION_INVALID');
        $family = $descriptor->operationFamily;
        $payloadFingerprint = $descriptor->payloadFingerprint;
        $dependencyRevisions = StagingOperationDescriptor::dependencyRevisions($descriptor->payload['dependency_revisions'] ?? []);
        $dependencyIds = array_values(array_unique(array_map('strval', array_merge((array) ($descriptor->payload['dependency_ids'] ?? []), array_keys($dependencyRevisions)))));
        $planFingerprint = hash('sha256', CommandCanonicalizer::canonicalize(StagingOperationDescriptor::withoutAuthorization($plan)));
        $base = [
            'approved' => true, 'environment' => 'staging', 'capture_id' => $capture->captureId,
            'capture_fingerprint' => $capture->requestFingerprint, 'capture_revision' => $capture->revision, 'request_fingerprint' => $capture->requestFingerprint,
            'semantic_write_policy' => 'PROJECT_BUILD', 'operation_family' => $family,
            'entity_type' => $descriptor->entityType, 'operation' => $descriptor->operation, 'writer' => 'canonical_governed',
            'entrypoint' => 'nhk.capture.ingest', 'canonical_entrypoint' => 'nhk.capture.ingest',
            'subject_id' => $descriptor->subjectId, 'canonical_owner_id' => $descriptor->targetUuid ?? $descriptor->proposedUuid ?? $descriptor->subjectId,
            'canonical_owner_revision' => $descriptor->expectedRevision ?? 0, 'expected_revision' => $descriptor->expectedRevision ?? 0,
            'plan_fingerprint' => $planFingerprint, 'proposal_command_fingerprint' => $payloadFingerprint,
            'payload_fingerprint' => $payloadFingerprint,
            'content_fingerprint' => $payloadFingerprint,
            'supplemental_plan_fingerprint' => (string) ($plan['supplemental_plan_fingerprint'] ?? ''),
            'supplemental_candidate_id' => (string) ($plan['supplemental_candidate_id'] ?? ''),
            'supplemental_operation_family' => (string) ($plan['supplemental_operation_family'] ?? ''),
            'dependency_ids' => $dependencyIds,
            'dependency_revisions' => $dependencyRevisions,
            'dependency_fingerprint' => $descriptor->dependencyFingerprint,
            'required_capabilities' => ['nhk_internal_content_operations', 'nhk_apply_proposals'],
            'idempotency_key' => $descriptor->idempotencyKey,
            'issued_at' => gmdate('c'), 'expires_at' => gmdate('c', time() + max(1, $this->ttlSeconds)),
        ];
        if (!(bool) ($this->admission)($base, $capture, (array) ($capture->context['planning_input'] ?? []), [])) throw new \RuntimeException('STAGING_SCOPE_NOT_ADMITTED');
        $fingerprint = hash('sha256', CommandCanonicalizer::canonicalize($base));
        return $base + ['fingerprint' => $fingerprint, 'signature' => hash_hmac('sha256', $fingerprint, $this->secret())];
    }

    /** Issue a non-transferable scope for the required Article subject edge. */
    public function issueForCaptureChildRelation(CaptureRecord $capture, array $plan): array
    {
        if ($this->environmentName() !== 'staging') throw new \RuntimeException('STAGING_SCOPE_ENVIRONMENT_REQUIRED');
        if ($this->secret() === '') throw new \RuntimeException('STAGING_SCOPE_SIGNING_KEY_REQUIRED');
        $this->requireCapability();
        if (!is_callable($this->admission)) throw new \RuntimeException('STAGING_SCOPE_ADMISSION_REQUIRED');
        $payload = is_array($plan['payload'] ?? null) ? $plan['payload'] : [];
        $sourceType = trim((string) ($payload['source_type'] ?? ''));
        $sourceId = trim((string) ($payload['source_uuid'] ?? ''));
        $targetType = trim((string) ($payload['target_type'] ?? ''));
        $targetId = trim((string) ($payload['target_uuid'] ?? ''));
        $predicate = trim((string) ($payload['predicate'] ?? ''));
        $sourceRevision = (int) ($payload['source_revision'] ?? 0);
        $targetRevision = (int) ($payload['target_revision'] ?? 0);
        if ($sourceType === '' || $sourceId === '' || $targetType === '' || $targetId === '' || $predicate === '' || $sourceRevision < 1 || $targetRevision < 1) {
            throw new \RuntimeException('STAGING_CAPTURE_CHILD_BINDING_INVALID');
        }
        $relationPolicy = (new GovernedOperationPolicyRegistry())->find('relation', 'relation_create');
        if ($relationPolicy === null || !$relationPolicy->captureStagingAllowed) throw new \RuntimeException('STAGING_CAPTURE_CHILD_OPERATION_INVALID');
        $payload['capture_id'] = $capture->captureId;
        $payload['capture_revision'] = $capture->revision;
        $payload['source_revision'] = $sourceRevision;
        $payload['target_revision'] = $targetRevision;
        $payload = StagingOperationDescriptor::withoutAuthorization($payload);
        $payloadFingerprint = hash('sha256', CommandCanonicalizer::canonicalize($payload));
        $base = [
            'approved' => true, 'environment' => 'staging', 'capture_id' => $capture->captureId,
            'capture_fingerprint' => $capture->requestFingerprint, 'capture_revision' => $capture->revision,
            'purpose' => (string) ($capture->context['purpose'] ?? 'EDITORIAL'),
            'intent' => (string) ($capture->context['content_intent']['intent'] ?? 'IMAGE_ARTICLE'),
            'operation_family' => 'capture_child_relation', 'entity_type' => 'relation', 'operation' => 'relation_create',
            'writer' => 'canonical_governed', 'entrypoint' => 'nhk.capture.ingest',
            'source_type' => $sourceType, 'source_id' => $sourceId,
            'predicate' => $predicate, 'target_type' => $targetType, 'target_id' => $targetId,
            'source_revision' => $sourceRevision, 'target_revision' => $targetRevision,
            'expected_revision' => null, 'payload_fingerprint' => $payloadFingerprint,
            'proposal_command_fingerprint' => $payloadFingerprint,
            'idempotency_key' => (string) ($plan['idempotency_key'] ?? ''),
            'proposal_payload' => $payload,
            'issued_at' => gmdate('c'), 'expires_at' => gmdate('c', time() + max(1, $this->ttlSeconds)),
        ];
        if (!(bool) ($this->admission)($base, $capture, (array) ($capture->context['planning_input'] ?? []), [])) throw new \RuntimeException('STAGING_SCOPE_NOT_ADMITTED');
        $fingerprint = hash('sha256', CommandCanonicalizer::canonicalize($base));
        return $base + ['fingerprint' => $fingerprint, 'signature' => hash_hmac('sha256', $fingerprint, $this->secret())];
    }

    /** @param array<string,mixed> $plan @param list<string> $candidateIds @return array<string,mixed> */
    public function issueForAuthorityPlan(CaptureRecord $capture, array $plan, array $candidateIds): array
    {
        $environment = $this->environmentName();
        if (in_array($environment, ['production', 'prod'], true)) throw new \RuntimeException('STAGING_PRODUCTION_FORBIDDEN');
        if ($environment !== 'staging') throw new \RuntimeException('STAGING_SCOPE_ENVIRONMENT_REQUIRED');
        if ($this->secret() === '') throw new \RuntimeException('STAGING_SCOPE_SIGNING_KEY_REQUIRED');
        $this->requireCapability();
        if (!is_callable($this->admission)) throw new \RuntimeException('STAGING_SCOPE_ADMISSION_REQUIRED');
        $planFingerprint = trim((string) ($plan['plan_fingerprint'] ?? ''));
        if (!preg_match('/^[a-f0-9]{64}$/i', $planFingerprint)) throw new \RuntimeException('STAGING_PLAN_FINGERPRINT_REQUIRED');
        $existing = is_array($capture->context['staging_acceptance'] ?? null) ? $capture->context['staging_acceptance'] : null;
        if ($existing !== null && ($existing['operation_family'] ?? '') === 'governed_authority_plan' && ($existing['plan_fingerprint'] ?? '') === $planFingerprint && $this->verifyPacket($existing)) {
            $known = array_map(static fn (array $binding): string => (string) ($binding['candidate_id'] ?? ''), array_values(array_filter((array) ($existing['candidate_bindings'] ?? []), 'is_array')));
            $requestedMutationIds = $this->mutationCandidateIds($plan, $candidateIds);
            if ($requestedMutationIds !== [] && array_diff($requestedMutationIds, $known) === []) return $existing;
        }
        $all = [];
        foreach (['reuse', 'create_candidates', 'update_candidates', 'relation_candidates', 'relation_reuse'] as $bucket) foreach ((array) ($plan[$bucket] ?? []) as $candidate) {
            if (!is_array($candidate) || !in_array((string) ($candidate['candidate_id'] ?? ''), $candidateIds, true) || strtoupper((string) ($candidate['action'] ?? 'CREATE')) === 'REUSE') continue;
            $isRelation = isset($candidate['predicate']) || isset($candidate['source_type']);
            $operation = $isRelation ? match (strtoupper((string) ($candidate['operation'] ?? 'ADD'))) { 'REMOVE' => 'relation_retire', 'REACTIVATE' => 'relation_reactivate', 'REPLACE' => 'relation_replace', default => 'relation_create' } : (strtolower((string) ($candidate['action'] ?? 'create')) === 'create' ? 'create' : strtolower((string) ($candidate['action'] ?? 'update')));
            $entityType = $isRelation ? 'relation' : (string) ($candidate['entity_type'] ?? '');
            $subjectId = $isRelation ? (string) ($candidate['source_uuid'] ?? $candidate['source_id'] ?? '') : ($operation === 'create' ? $entityType : (string) ($candidate['canonical_uuid'] ?? $candidate['target_uuid'] ?? ''));
            $targetUuid = !$isRelation && !in_array($operation, ['create', 'ingest'], true) ? trim((string) ($candidate['canonical_uuid'] ?? $candidate['target_uuid'] ?? '')) : '';
            $dependencies = array_values(array_unique(array_filter(array_map('strval', (array) ($candidate['dependencies'] ?? [])))));
            $binding = $isRelation
                ? [
                    'candidate_id' => (string) $candidate['candidate_id'],
                    'entity_type' => 'relation',
                    'operation' => $operation,
                    'subject_id' => $subjectId,
                    'source_type' => (string) ($candidate['source_type'] ?? ''),
                    'source_uuid' => $subjectId,
                    'source_revision' => max(1, (int) ($candidate['source_revision'] ?? 0)),
                    'predicate' => (string) ($candidate['predicate'] ?? ''),
                    'target_type' => (string) ($candidate['target_type'] ?? ''),
                    'target_uuid' => (string) ($candidate['target_uuid'] ?? ''),
                    'target_revision' => max(1, (int) ($candidate['target_revision'] ?? 0)),
                    'expected_revision' => null,
                ]
                : ['candidate_id' => (string) $candidate['candidate_id'], 'entity_type' => $entityType, 'operation' => $operation, 'subject_id' => $subjectId, 'target_uuid' => $targetUuid, 'expected_revision' => !in_array($operation, ['create', 'ingest'], true) ? max(1, (int) ($candidate['expected_revision'] ?? $candidate['canonical_revision'] ?? 1)) : null];
            if ($isRelation && $operation !== 'relation_create') {
                $binding['current_relation_id'] = (string) ($candidate['current_relation_id'] ?? '');
                $binding['expected_edge_revision'] = (int) ($candidate['expected_edge_revision'] ?? 0);
            }
            $binding['dependencies'] = $dependencies;
            $binding['dependency_fingerprint'] = hash('sha256', CommandCanonicalizer::canonicalize($dependencies));
            $binding['candidate_payload_fingerprint'] = hash('sha256', CommandCanonicalizer::canonicalize($candidate));
            $binding['binding_fingerprint'] = hash('sha256', CommandCanonicalizer::canonicalize($binding));
            $all[] = $binding;
        }
        if ($all === []) throw new \RuntimeException('STAGING_CANDIDATE_SCOPE_REQUIRED');
        $selectedIds = $this->mutationCandidateIds($plan, $candidateIds);
        sort($selectedIds, SORT_STRING);
        $base = [
            'approved' => true, 'environment' => 'staging', 'capture_id' => $capture->captureId,
            'capture_fingerprint' => $capture->requestFingerprint, 'request_fingerprint' => $capture->requestFingerprint,
            'operation_family' => $this->authorityPlanFamily($plan, $candidateIds), 'writer' => 'canonical_governed',
            'entrypoint' => 'nhk.capture.ingest', 'intent' => (string) ($capture->context['purpose'] ?? 'AUTHORITY'),
            'capture_revision' => $capture->revision,
            'plan_fingerprint' => $planFingerprint, 'approved_candidate_ids' => $selectedIds,
            'candidate_bindings' => $all,
            'dependency_fingerprint' => hash('sha256', CommandCanonicalizer::canonicalize(array_map(static fn (array $binding): array => [$binding['candidate_id'] ?? '', $binding['dependencies'] ?? []], $all))),
            'issued_at' => gmdate('c'), 'expires_at' => gmdate('c', time() + max(1, $this->ttlSeconds)),
        ];
        $input = is_array($capture->context['planning_input'] ?? null) ? $capture->context['planning_input'] : [];
        if (!(bool) ($this->admission)($base, $capture, $input, [])) throw new \RuntimeException('STAGING_SCOPE_NOT_ADMITTED');
        $fingerprint = hash('sha256', CommandCanonicalizer::canonicalize($base));
        return $base + ['fingerprint' => $fingerprint, 'signature' => hash_hmac('sha256', $fingerprint, $this->secret())];
    }

    /** @param array<string,mixed> $plan @param list<string> $candidateIds @return list<string> */
    private function mutationCandidateIds(array $plan, array $candidateIds): array
    {
        $selected = array_fill_keys(array_map('strval', $candidateIds), true);
        $mutationIds = [];
        foreach (['reuse', 'create_candidates', 'update_candidates', 'relation_candidates', 'relation_reuse'] as $bucket) {
            foreach ((array) ($plan[$bucket] ?? []) as $candidate) {
                if (!is_array($candidate)) continue;
                $candidateId = (string) ($candidate['candidate_id'] ?? '');
                if ($candidateId !== '' && isset($selected[$candidateId]) && strtoupper((string) ($candidate['action'] ?? 'CREATE')) !== 'REUSE') $mutationIds[] = $candidateId;
            }
        }
        return array_values(array_unique($mutationIds));
    }

    /** @param array<string,mixed> $plan @param list<string> $candidateIds */
    private function authorityPlanFamily(array $plan, array $candidateIds): string
    {
        foreach (['reuse', 'create_candidates', 'update_candidates', 'relation_candidates', 'relation_reuse'] as $bucket) {
            foreach ((array) ($plan[$bucket] ?? []) as $candidate) {
                if (!is_array($candidate) || !in_array((string) ($candidate['candidate_id'] ?? ''), $candidateIds, true)) continue;
                if (strtoupper((string) ($candidate['action'] ?? '')) === 'SCORE_ADMIT') return 'music_score_admission';
            }
        }
        return 'governed_authority_plan';
    }

    /** @param array<string,mixed> $plan @return array<string,mixed> */
    public function issueForVideoPlan(CaptureRecord $capture, array $plan): array
    {
        $environment = $this->environmentName();
        if (in_array($environment, ['production', 'prod'], true)) throw new \RuntimeException('STAGING_PRODUCTION_FORBIDDEN');
        if ($environment !== 'staging') throw new \RuntimeException('STAGING_SCOPE_ENVIRONMENT_REQUIRED');
        if ($this->secret() === '') throw new \RuntimeException('STAGING_SCOPE_SIGNING_KEY_REQUIRED');
        $this->requireCapability();
        if (!is_callable($this->admission)) throw new \RuntimeException('STAGING_SCOPE_ADMISSION_REQUIRED');
        $descriptor = StagingOperationDescriptor::fromPlan($plan, $capture->captureId, $capture->requestFingerprint);
        $operation = $descriptor->operation;
        $entityType = $descriptor->entityType;
        // Video owner identity and resolved semantic subject are separate
        // bindings. `subject_id` is the Proposal owner UUID; it must never be
        // reused as the Authority/semantic subject locator.
        $targetUuid = trim((string) ($plan['target_uuid'] ?? ''));
        $expectedRevision = $descriptor->expectedRevision ?? 0;
        $planFingerprint = trim((string) ($plan['plan_fingerprint'] ?? $plan['fingerprint'] ?? ''));
        $policy = (new GovernedOperationPolicyRegistry())->find($entityType, $operation);
        if ($entityType !== 'video' || $policy === null || !$policy->captureStagingAllowed) throw new \RuntimeException('STAGING_VIDEO_OPERATION_INVALID');
        if (!preg_match('/^[a-f0-9]{64}$/i', $planFingerprint)) throw new \RuntimeException('STAGING_VIDEO_BINDING_REQUIRED');
        // The Capture snapshot is only the immutable parent authorization
        // boundary. Reconciliation may have rebuilt the final Video command
        // after canonical Source/Claim/Evidence read-back, so all executable
        // Video bindings must be derived from that exact final plan rather
        // than from the historical Capture asset payload.
        $finalPayload = is_array($plan['payload'] ?? null) ? $plan['payload'] : [];
        // Bind the child command to the exact persisted Capture snapshot used
        // to issue this scope. Receipt/reconciliation saves must not be able
        // to move the parent revision between issue and verification.
        $videoPayload = $finalPayload !== [] ? $finalPayload : $this->videoPayload($capture);
        if ($videoPayload === []) throw new \RuntimeException('STAGING_VIDEO_PLAN_REQUIRED');
        $videoPayload['capture_revision'] = $capture->revision;
        $plan['payload'] = $videoPayload;
        // Rebuild the descriptor after the server-owned Capture revision has
        // been inserted; the signed command and verifier must hash the same
        // final payload.
        $descriptor = StagingOperationDescriptor::fromPlan($plan, $capture->captureId, $capture->requestFingerprint);
        $metadata = is_array($videoPayload['metadata'] ?? null) ? $videoPayload['metadata'] : [];
        $source = is_array($metadata['source'] ?? null) ? $metadata['source'] : (is_array($metadata['source_snapshot'] ?? null) ? $metadata['source_snapshot'] : []);
        $platform = strtolower(trim((string) ($plan['platform'] ?? $source['platform'] ?? '')));
        $externalId = trim((string) ($plan['external_video_id'] ?? $source['external_video_id'] ?? ''));
        $sourceUrl = trim((string) ($plan['canonical_source_url'] ?? $source['canonical_source_url'] ?? ''));
        if ($platform === 'youtube') {
            try { $sourceSnapshot = YouTubeSourceSnapshot::fromArray(['platform' => $platform, 'external_video_id' => $externalId, 'canonical_source_url' => $sourceUrl]); } catch (\Throwable) { throw new \RuntimeException('STAGING_VIDEO_SOURCE_INVALID'); }
            $platform = $sourceSnapshot->platform;
            $externalId = $sourceSnapshot->externalVideoId;
            $sourceUrl = $sourceSnapshot->canonicalSourceUrl;
        }
        $subjectPacket = is_array($metadata['subject_resolution_packet'] ?? null) ? $metadata['subject_resolution_packet'] : [];
        $subjectId = trim((string) ($subjectPacket['id'] ?? ''));
        $subjectType = strtolower(trim((string) ($subjectPacket['type'] ?? '')));
        $proposedUuid = trim((string) ($plan['proposed_uuid'] ?? $videoPayload['canonical_id'] ?? $targetUuid));
        if (!UuidCodec::isValid($proposedUuid) || !UuidCodec::isValid($subjectId) || $subjectType === '') throw new \RuntimeException('STAGING_VIDEO_BINDING_REQUIRED');
        if ($operation === 'update') {
            if (!UuidCodec::isValid($targetUuid) || $expectedRevision < 1) throw new \RuntimeException('STAGING_VIDEO_BINDING_REQUIRED');
            if ($this->videos !== null) {
                $canonical = $this->videos->findByCanonicalId($targetUuid);
                if ($canonical === null || $canonical->revision !== $expectedRevision) throw new \RuntimeException('TARGET_REVISION_CHANGED');
            }
        } else {
            if ($expectedRevision !== 0) throw new \RuntimeException('STAGING_VIDEO_BINDING_REQUIRED');
            if ($this->videos === null) throw new \RuntimeException('STAGING_VIDEO_DUPLICATE_AUDIT_REQUIRED');
            if ($this->videos->findByExternalReference($platform, $externalId) !== null) throw new \RuntimeException('STAGING_VIDEO_DUPLICATE');
        }
        // The command fingerprint must cover the final Video payload (after
        // canonical Evidence read-back and semantic_attachments rebuild), not
        // the surrounding orchestration plan. This is the value the Proposal
        // verifier can recompute immediately before Controlled Apply.
        $proposalCommandFingerprint = $descriptor->payloadFingerprint;
        $base = [
            'approved' => true, 'environment' => 'staging', 'capture_id' => $capture->captureId,
            'capture_fingerprint' => $capture->requestFingerprint, 'capture_revision' => $capture->revision, 'request_fingerprint' => $capture->requestFingerprint,
            'semantic_write_policy' => 'PROJECT_BUILD', 'operation_family' => 'governed_video_plan',
            'entity_type' => 'video', 'operation' => $operation, 'writer' => 'canonical_governed',
            'entrypoint' => 'nhk.capture.ingest', 'canonical_entrypoint' => 'nhk.capture.ingest',
            'target_uuid' => $operation === 'update' ? $targetUuid : null, 'proposed_uuid' => $proposedUuid,
            'create_semantics' => $descriptor->createSemantics, 'expected_revision' => $expectedRevision,
            'platform' => $platform, 'external_video_id' => $externalId, 'canonical_source_url' => $sourceUrl,
            'supplemental_plan_fingerprint' => (string) ($plan['supplemental_plan_fingerprint'] ?? ''),
            'supplemental_candidate_id' => (string) ($plan['supplemental_candidate_id'] ?? ''),
            'supplemental_operation_family' => (string) ($plan['supplemental_operation_family'] ?? ''),
            'subject' => ['type' => $subjectType, 'uuid' => $subjectId, 'revision' => max(0, (int) ($subjectPacket['revision'] ?? $plan['subject_revision'] ?? 0))],
            'plan_fingerprint' => $planFingerprint, 'proposal_command_fingerprint' => $proposalCommandFingerprint,
            'signed_normalized_descriptor' => $descriptor->diagnosticValue(),
            'signed_normalized_semantic_payload' => $descriptor->semanticPayloadDiagnostic(),
            'dependency_ids' => array_values(array_map('strval', (array) ($descriptor->payload['dependency_ids'] ?? []))),
            'dependency_fingerprint' => $descriptor->dependencyFingerprint,
            'issued_at' => gmdate('c'), 'expires_at' => gmdate('c', time() + max(1, $this->ttlSeconds)),
        ];
        $input = is_array($capture->context['planning_input'] ?? null) ? $capture->context['planning_input'] : [];
        $admissionAssets = [[ 'kind' => 'video', 'video_proposal' => ['payload' => $videoPayload] ]];
        if (!(bool) ($this->admission)($base, $capture, $input, $admissionAssets)) {
            $reason = is_object($this->admission) && method_exists($this->admission, 'reason') ? (string) $this->admission->reason() : '';
            throw new \RuntimeException('STAGING_SCOPE_NOT_ADMITTED' . ($reason !== '' ? ':' . $reason : ''));
        }
        $fingerprint = hash('sha256', CommandCanonicalizer::canonicalize($base));
        return $base + ['fingerprint' => $fingerprint, 'signature' => hash_hmac('sha256', $fingerprint, $this->secret())];
    }

    /** @return array<string,mixed> */
    private function videoPayload(CaptureRecord $capture): array
    {
        $assets = array_values(array_filter($capture->assets, static fn (mixed $asset): bool => is_array($asset) && ($asset['kind'] ?? '') === 'video'));
        if (count($assets) !== 1 || !is_array($assets[0]['video_proposal'] ?? null)) throw new \RuntimeException('STAGING_VIDEO_PLAN_REQUIRED');
        $payload = $assets[0]['video_proposal']['payload'] ?? [];
        if (!is_array($payload)) throw new \RuntimeException('STAGING_VIDEO_PLAN_REQUIRED');
        return $payload;
    }

    /** @param array<string,mixed> $value @return array<string,mixed> */
    private function withoutAuthorization(array $value): array
    {
        return StagingOperationDescriptor::withoutAuthorization($value);
    }

    /** @param list<array<string,mixed>> $assets @return array<string,mixed>|null */
    public function forCapture(CaptureRecord $capture, array $input, array $assets): ?array
    {
        if ($this->environmentName() !== 'staging') return null;
        $existing = $capture->context['media_binding_staging_acceptance'] ?? $capture->context['staging_acceptance'] ?? null;
        if (is_array($existing) && ($existing['operation_family'] ?? '') === 'governed_authority_plan') {
            // A sibling Authority packet does not authorize Media. Admit a fresh
            // packet for an existing Capture asset and its resolved subject.
            $bindings = $this->bindingEntries($input, $assets);
            $subject = $capture->context['subject_resolution_packet'] ?? [];
            $mediaIds = array_column($capture->assets, 'media_id');
            if (($existing['capture_id'] ?? '') !== $capture->captureId
                || ($existing['capture_fingerprint'] ?? '') !== $capture->requestFingerprint
                || ($subject['status'] ?? '') !== 'resolved'
                || $bindings === []) throw new \RuntimeException('STAGING_SCOPE_REPLAY_MISMATCH');
            foreach ($bindings as $binding) {
                if (($binding['target']['id'] ?? '') !== ($subject['canonical_subject_id'] ?? '')
                    || !in_array($binding['media_id'], $mediaIds, true)) throw new \RuntimeException('STAGING_SCOPE_REPLAY_MISMATCH');
            }
            return $this->issueForCapture($capture, $input, $assets);
        }
        $existing = is_array($existing) ? $existing : null;
        if ($existing !== null) {
            if (strtoupper(trim((string) ($existing['intent'] ?? ''))) !== strtoupper(trim((string) ($input['intent'] ?? '')))) {
                throw new \RuntimeException('STAGING_SCOPE_REPLAY_MISMATCH');
            }
            $reissue = false;
            foreach ((array) ($input['media_bindings'] ?? []) as $index => $binding) {
                $request = $this->bindingRequest($capture, $binding, $assets, (int) $index, $existing);
                if ($this->verifyBindingRequest($existing, $request)) continue;
                if (!$this->bindingRequestCompatibleWithPersistedScope($existing, $request, (int) $index)) throw new \RuntimeException('STAGING_SCOPE_REPLAY_MISMATCH');
                $reissue = true;
            }
            // The Capture request and exact binding identity are immutable,
            // but the signed scope is ephemeral. Reissue only after the
            // current canonical admission checks the same request again.
            return $reissue ? $this->issueForCapture($capture, $input, $assets) : $existing;
        }
        return $this->issueForCapture($capture, $input, $assets);
    }

    /** @param array<string,mixed> $scope @param array<string,mixed> $request */
    private function bindingRequestCompatibleWithPersistedScope(array $scope, array $request, int $index): bool
    {
        if (($scope['capture_id'] ?? '') !== ($request['capture_id'] ?? '')
            || ($scope['capture_fingerprint'] ?? '') !== ($request['capture_fingerprint'] ?? '')
            || ($request['operation'] ?? '') !== 'representative_bind') return false;
        $binding = is_array($scope['bindings'][$index] ?? null) ? $scope['bindings'][$index] : null;
        if ($binding === null) return false;
        $target = $this->representativeTarget($request);
        if ($target === null) return false;
        $persistedTarget = is_array($binding['target'] ?? null) ? $binding['target'] : [];
        foreach (['type', 'id', 'stable_key', 'revision'] as $key) {
            if (array_key_exists($key, $persistedTarget) && (string) ($target[$key] ?? '') !== (string) $persistedTarget[$key]) return false;
        }
        return (string) ($request['media']['id'] ?? '') === (string) ($binding['media_id'] ?? '')
            && strtoupper((string) ($request['role'] ?? '')) === strtoupper((string) ($binding['role'] ?? ''))
            && strtoupper((string) ($request['selection_source'] ?? '')) === strtoupper((string) ($binding['selection_source'] ?? ''))
            && strtoupper((string) ($request['selection_policy'] ?? '')) === strtoupper((string) ($binding['selection_policy'] ?? ''));
    }

    /** @param array<string,mixed> $scope @param array<string,mixed> $request */
    public function verifyBindingRequest(array $scope, array $request): bool
    {
        if (!$this->verifyPacket($scope)) return false;
        if (!hash_equals((string) $scope['capture_id'], trim((string) ($request['capture_id'] ?? '')))) return false;
        if (!hash_equals((string) ($scope['capture_fingerprint'] ?? ''), trim((string) ($request['capture_fingerprint'] ?? $scope['capture_fingerprint'] ?? '')))) return false;
        $operation = strtolower(trim((string) ($request['operation'] ?? $scope['operation'] ?? '')));
        if (in_array($operation, ['add', 'replace', 'remove'], true)) {
            if (($scope['writer'] ?? '') !== 'canonical_governed' || ($scope['operation'] ?? '') !== $operation) return false;
            $mediaId = trim((string) ($request['media']['id'] ?? ''));
            $scopeMediaIds = array_values(array_map('strval', (array) ($scope['media_ids'] ?? [])));
            $requestTarget = is_array($request['target'] ?? null) ? $request['target'] : [];
            $scopeTarget = is_array($scope['target'] ?? null) ? $scope['target'] : [];
            if (!UuidCodec::isValid($mediaId) || !in_array($mediaId, $scopeMediaIds, true) || !$this->sameTarget($requestTarget, $scopeTarget)) return false;
            if (in_array($operation, ['replace', 'remove'], true)
                && ((string) ($scope['usage_id'] ?? '') !== (string) ($request['usage_id'] ?? '')
                    || (int) ($scope['expected_usage_revision'] ?? 0) !== (int) ($request['expected_usage_revision'] ?? 0))) return false;
            $payload = array_replace($request, [
                'operation' => $operation,
                'media' => ['id' => $mediaId],
                'target' => $requestTarget,
                'capture_id' => (string) ($scope['capture_id'] ?? ''),
                'capture_fingerprint' => (string) ($scope['capture_fingerprint'] ?? ''),
            ]);
            unset($payload['staging_acceptance']);
            $payload = StagingAcceptanceScope::withoutAuthorization($payload);
            return hash_equals((string) ($scope['payload_fingerprint'] ?? ''), hash('sha256', CommandCanonicalizer::canonicalize($payload)));
        }
        if (($scope['writer'] ?? '') !== 'canonical_media_binding' || $operation !== 'representative_bind') return false;
        if (!isset($scope['payload_fingerprint'], $request['payload_fingerprint']) || !hash_equals((string) $scope['payload_fingerprint'], trim((string) $request['payload_fingerprint']))) return false;
        $mediaId = trim((string) ($request['media']['id'] ?? ''));
        $target = $this->representativeTarget($request);
        if ($target === null) return false;
        $request['target'] = $target;
        foreach ((array) ($scope['bindings'] ?? []) as $binding) {
            if (!is_array($binding)) continue;
            if ($mediaId === (string) ($binding['media_id'] ?? '')
                && $this->sameTarget($target, (array) ($binding['target'] ?? []))
                && strtoupper((string) ($request['role'] ?? '')) === strtoupper((string) ($binding['role'] ?? ''))
                && strtoupper((string) ($request['selection_source'] ?? '')) === (string) ($binding['selection_source'] ?? '')
                && strtoupper((string) ($request['selection_policy'] ?? '')) === (string) ($binding['selection_policy'] ?? '')
                && $this->bindingFingerprintMatches($request, $binding)) return true;
        }
        return false;
    }

    /** @return array<string,mixed>|null */
    private function representativeTarget(array $request): ?array
    {
        $target = is_array($request['target'] ?? null) ? $request['target'] : [];
        if (array_intersect(['name', 'filename', 'url', 'match', 'similarity', 'fuzzy', 'locator'], array_keys($target)) !== []) return null;
        if ($this->targetNormalizer === null) return $target;
        try { $normalized = $this->targetNormalizer->normalizeRequestTarget($target); }
        catch (\Throwable) { return null; }
        foreach (['stable_key', 'revision'] as $key) {
            if (array_key_exists($key, $target) && (string) $target[$key] !== (string) ($normalized[$key] ?? '')) return null;
        }
        unset($normalized['canonical_uuid']);
        return $normalized;
    }

    /** @param array<string,mixed> $scope */
    public function verifyProposal(array $scope, Proposal $proposal): bool
    {
        return $this->proposalFailureReason($scope, $proposal) === null;
    }

    /** Return a safe, machine-readable reason when the exact signed scope fails. */
    public function proposalFailureReason(array $scope, Proposal $proposal): ?string
    {
        if (!$this->verifyPacket($scope) || ($scope['writer'] ?? '') !== 'canonical_governed') return 'STAGING_SCOPE_NOT_APPROVED';
        try {
            StagingAcceptanceScope::assertProposal($proposal, $scope);
            return null;
        } catch (\Throwable $error) {
            $reason = trim($error->getMessage());
            return preg_match('/^[A-Z][A-Z0-9_]{2,100}$/', $reason) === 1 ? $reason : 'STAGING_SCOPE_NOT_APPROVED';
        }
    }

    /**
     * Bounded evidence for an eligibility diagnostic. No payload, signature or
     * secret is returned; values are represented by types and hashes only.
     *
     * @return array<string,mixed>
     */
    public function proposalDescriptorDiagnostic(array $scope, Proposal $proposal): array
    {
        if (($scope['operation_family'] ?? '') !== 'governed_video_plan') return [];
        $verified = StagingOperationDescriptor::fromProposal($proposal, $scope);
        $signed = is_array($scope['signed_normalized_descriptor'] ?? null) ? $scope['signed_normalized_descriptor'] : null;
        return [
            'SCOPE_EXPECTED_REVISION' => (int) ($scope['expected_revision'] ?? 0),
            'PROPOSAL_EXPECTED_REVISION' => (int) ($proposal->expectedRevision ?? 0),
            'SIGNED_NORMALIZED_DESCRIPTOR' => $signed,
            'VERIFIED_NORMALIZED_DESCRIPTOR' => $verified->diagnosticValue(),
            'DESCRIPTOR_DIFF' => $signed === null ? [['path' => 'signed_normalized_descriptor', 'signed_type' => 'missing', 'verified_type' => 'object', 'signed_hash' => hash('sha256', 'missing'), 'verified_hash' => hash('sha256', CommandCanonicalizer::canonicalize($verified->diagnosticValue()))]] : self::safeDiagnosticDiff($signed, $verified->diagnosticValue()),
            'SIGNED_NORMALIZED_SEMANTIC_PAYLOAD' => is_array($scope['signed_normalized_semantic_payload'] ?? null) ? $scope['signed_normalized_semantic_payload'] : null,
            'VERIFIED_NORMALIZED_SEMANTIC_PAYLOAD' => $verified->semanticPayloadDiagnostic(),
            'PAYLOAD_DIFF' => self::safePayloadDiff($scope, $verified),
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function safePayloadDiff(array $scope, StagingOperationDescriptor $verified): array
    {
        $signed = is_array($scope['signed_normalized_semantic_payload'] ?? null) ? $scope['signed_normalized_semantic_payload'] : null;
        $verifiedFields = is_array($verified->semanticPayloadDiagnostic()['fields'] ?? null) ? $verified->semanticPayloadDiagnostic()['fields'] : [];
        if ($signed === null) return [['path' => 'signed_normalized_semantic_payload', 'signed_type' => 'missing', 'verified_type' => 'object', 'signed_hash' => hash('sha256', 'missing'), 'verified_hash' => hash('sha256', CommandCanonicalizer::canonicalize($verified->semanticPayloadDiagnostic())), 'presence' => ['signed' => false, 'verified' => true]]];
        $signedFields = is_array($signed['fields'] ?? null) ? $signed['fields'] : [];
        $signedByPath = [];
        foreach ($signedFields as $field) if (is_array($field) && isset($field['path'])) $signedByPath[(string) $field['path']] = $field;
        $verifiedByPath = [];
        foreach ($verifiedFields as $field) if (is_array($field) && isset($field['path'])) $verifiedByPath[(string) $field['path']] = $field;
        $diff = [];
        foreach (array_unique(array_merge(array_keys($signedByPath), array_keys($verifiedByPath))) as $path) {
            $left = $signedByPath[$path] ?? null;
            $right = $verifiedByPath[$path] ?? null;
            if ($left !== null && $right !== null && ($left['type'] ?? null) === ($right['type'] ?? null) && ($left['hash'] ?? null) === ($right['hash'] ?? null)) continue;
            $diff[] = [
                'path' => (string) $path,
                'signed_type' => (string) ($left['type'] ?? 'missing'),
                'verified_type' => (string) ($right['type'] ?? 'missing'),
                'signed_hash' => (string) ($left['hash'] ?? hash('sha256', '<missing>')),
                'verified_hash' => (string) ($right['hash'] ?? hash('sha256', '<missing>')),
                'presence' => ['signed' => $left !== null, 'verified' => $right !== null],
            ];
            if (count($diff) >= 64) break;
        }
        return $diff;
    }

    /** @param array<string,mixed> $signed @param array<string,mixed> $verified @return list<array<string,string>> */
    private static function safeDiagnosticDiff(array $signed, array $verified): array
    {
        $diff = [];
        foreach (array_unique(array_merge(array_keys($signed), array_keys($verified)), SORT_REGULAR) as $key) {
            $signedExists = array_key_exists($key, $signed);
            $verifiedExists = array_key_exists($key, $verified);
            $signedValue = $signedExists ? $signed[$key] : '<missing>';
            $verifiedValue = $verifiedExists ? $verified[$key] : '<missing>';
            if ($signedExists && $verifiedExists && $signedValue === $verifiedValue) continue;
            $diff[] = ['path' => (string) $key, 'signed_type' => get_debug_type($signedValue), 'verified_type' => get_debug_type($verifiedValue), 'signed_hash' => self::diagnosticHash($signedValue), 'verified_hash' => self::diagnosticHash($verifiedValue)];
        }
        return $diff;
    }

    private static function diagnosticHash(mixed $value): string
    {
        return hash('sha256', is_array($value) ? CommandCanonicalizer::canonicalize($value) : get_debug_type($value) . ':' . (string) $value);
    }

    /** @param array<string,mixed> $scope */
    public function isCurrentAuthorityScope(array $scope): bool
    {
        if ($this->environmentName() !== 'staging' || $this->secret() === '') {
            throw new \RuntimeException('STAGING_SCOPE_RENEWAL_UNAVAILABLE');
        }
        $this->requireCapability();
        return ($scope['operation_family'] ?? '') === 'governed_authority_plan' && $this->verifyPacket($scope);
    }

    public function canRenewChildRelationScope(array $scope): bool
    {
        if ($this->environmentName() !== 'staging' || $this->secret() === '') return false;
        $this->requireCapability();
        return ($scope['operation_family'] ?? '') === 'capture_child_relation' && !$this->verifyPacket($scope);
    }

    /** Issue and verify an exact, actor-bound Capture recovery approval. */
    public function approveOutcomeSupersession(CaptureRecord $capture, array $plan, string $actor): string
    {
        $this->requireCapability();
        if ($this->environmentName() !== 'staging' || $this->secret() === '' || !is_callable($this->can) || !(bool) ($this->can)('nhk_approve_proposals') || $actor === '' || $actor === '0'
            || $plan['capture_id'] !== $capture->captureId || $plan['capture_revision'] !== $capture->revision
            || $plan['request_fingerprint'] !== $capture->requestFingerprint) {
            throw new \RuntimeException('OUTCOME_SUPERSESSION_SCOPE_NOT_APPROVED');
        }
        $scope = [
            'approved' => true, 'environment' => 'staging', 'capture_id' => $capture->captureId,
            'capture_fingerprint' => $capture->requestFingerprint, 'capture_revision' => $capture->revision,
            'operation_family' => 'capture_outcome_supersession', 'actor' => $actor,
            'plan_fingerprint' => $plan['fingerprint'], 'required_capabilities' => ['nhk_approve_proposals', 'nhk_internal_content_operations'],
            'expires_at' => gmdate('c', time() + max(1, $this->ttlSeconds)),
        ];
        $scope['fingerprint'] = hash('sha256', CommandCanonicalizer::canonicalize($scope));
        $scope['signature'] = hash_hmac('sha256', $scope['fingerprint'], $this->secret());
        if (!$this->verifyPacket($scope)) throw new \RuntimeException('OUTCOME_SUPERSESSION_SCOPE_NOT_APPROVED');
        return $scope['fingerprint'];
    }

    private function verifyPacket(array $scope): bool
    {
        if ($this->environmentName() !== 'staging' || $this->secret() === '' || ($scope['approved'] ?? false) !== true) return false;
        if (($scope['environment'] ?? '') !== 'staging' || !UuidCodec::isValid((string) ($scope['capture_id'] ?? '')) || !preg_match('/^[a-f0-9]{64}$/i', (string) ($scope['capture_fingerprint'] ?? ''))) return false;
        $expires = strtotime((string) ($scope['expires_at'] ?? ''));
        if ($expires === false || $expires < time()) return false;
        $fingerprint = (string) ($scope['fingerprint'] ?? '');
        $signature = (string) ($scope['signature'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/i', $fingerprint) || !preg_match('/^[a-f0-9]{64}$/i', $signature)) return false;
        $unsigned = $scope;
        unset($unsigned['fingerprint'], $unsigned['signature']);
        $calculated = hash('sha256', CommandCanonicalizer::canonicalize($unsigned));
        return hash_equals($fingerprint, $calculated) && hash_equals($signature, hash_hmac('sha256', $fingerprint, $this->secret()));
    }

    /** @param array<string,mixed> $binding @param list<array<string,mixed>> $assets @return array<string,mixed> */
    private function bindingRequest(CaptureRecord $capture, array $binding, array $assets, int $index, array $scope): array
    {
        $mediaId = $this->mediaId($binding, $assets);
        $target = is_array($binding['target'] ?? null) ? $binding['target'] : [];
        $scoped = is_array($scope['bindings'][$index] ?? null) ? $scope['bindings'][$index] : [];
        return ['capture_id' => $capture->captureId, 'capture_fingerprint' => $capture->requestFingerprint, 'payload_fingerprint' => (string) ($scope['payload_fingerprint'] ?? ''), 'operation' => 'representative_bind', 'media' => ['id' => $mediaId], 'target' => $target, 'role' => (string) ($binding['role'] ?? 'representative'), 'selection_source' => (string) ($binding['selection_source'] ?? 'USER_EXPLICIT'), 'selection_policy' => (string) ($binding['selection_policy'] ?? 'PINNED'), 'scope_binding' => $scoped];
    }

    /** @param list<array<string,mixed>> $assets @return list<array<string,mixed>> */
    private function bindingEntries(array $input, array $assets): array
    {
        $entries = [];
        foreach ((array) ($input['media_bindings'] ?? []) as $binding) {
            if (!is_array($binding)) throw new \RuntimeException('STAGING_SCOPE_BINDING_INVALID');
            $source = strtoupper(trim((string) ($binding['selection_source'] ?? 'USER_EXPLICIT')));
            $policy = strtoupper(trim((string) ($binding['selection_policy'] ?? ($source === 'SYSTEM_AUTO' ? 'AUTO' : 'PINNED'))));
            if ($source === 'SYSTEM_AUTO' || $policy === 'AUTO') throw new \RuntimeException('MEDIA_BINDING_GOVERNANCE_REQUIRED');
            if ($source !== 'USER_EXPLICIT' || $policy !== 'PINNED') throw new \RuntimeException('STAGING_SCOPE_SELECTION_INVALID');
            $mediaId = $this->mediaId($binding, $assets);
            $target = is_array($binding['target'] ?? null) ? $binding['target'] : [];
            $targetType = strtolower(trim((string) ($target['type'] ?? '')));
            $targetId = trim((string) ($target['id'] ?? ''));
            if ($this->targetNormalizer !== null) {
                try { $target = $this->targetNormalizer->normalizeRequestTarget($target); } catch (\Throwable) { throw new \RuntimeException('STAGING_SCOPE_EXACT_REFERENCE_REQUIRED'); }
                $targetType = (string) $target['type'];
                $targetId = (string) $target['id'];
            }
            $exactTarget = $targetType === 'wp_post'
                ? preg_match('/^[1-9][0-9]*:[1-9][0-9]*$/', $targetId) === 1
                : UuidCodec::isValid($targetId);
            if (!UuidCodec::isValid($mediaId) || !$exactTarget || $targetType === '') throw new \RuntimeException('STAGING_SCOPE_EXACT_REFERENCE_REQUIRED');
            $entry = ['media_id' => $mediaId, 'target' => ['type' => $targetType, 'id' => $targetId], 'role' => 'representative', 'selection_source' => 'USER_EXPLICIT', 'selection_policy' => 'PINNED'];
            foreach (['stable_key', 'revision'] as $key) if (array_key_exists($key, $target)) $entry['target'][$key] = $key === 'revision' ? max(1, (int) $target[$key]) : trim((string) $target[$key]);
            $entry['binding_fingerprint'] = hash('sha256', CommandCanonicalizer::canonicalize($entry));
            $entries[] = $entry;
        }
        return $entries;
    }

    /** @param array<string,mixed> $binding @param list<array<string,mixed>> $assets */
    private function mediaId(array $binding, array $assets): string
    {
        $reference = is_array($binding['media_ref'] ?? null) ? $binding['media_ref'] : [];
        if (trim((string) ($reference['media_id'] ?? '')) !== '') return trim((string) $reference['media_id']);
        $asset = $assets[(int) ($reference['item_index'] ?? -1)] ?? null;
        return is_array($asset) ? trim((string) ($asset['media_id'] ?? '')) : '';
    }

    /** @param array<string,mixed> $left @param array<string,mixed> $right */
    private function sameTarget(array $left, array $right): bool
    {
        foreach (['stable_key', 'revision'] as $key) {
            if (array_key_exists($key, $right) && (string) ($left[$key] ?? '') !== (string) $right[$key]) return false;
        }
        return strtolower(trim((string) ($left['type'] ?? ''))) === strtolower(trim((string) ($right['type'] ?? '')))
            && trim((string) ($left['id'] ?? '')) === trim((string) ($right['id'] ?? ''))
            && array_intersect(['name', 'filename', 'url', 'match', 'similarity', 'fuzzy', 'locator'], array_keys($left)) === [];
    }

    /** @param array<string,mixed> $request @param array<string,mixed> $binding */
    private function bindingFingerprintMatches(array $request, array $binding): bool
    {
        $expected = (string) ($binding['binding_fingerprint'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/i', $expected)) return false;
        $actual = [
            'media_id' => trim((string) ($request['media']['id'] ?? '')),
            'target' => is_array($request['target'] ?? null) ? $request['target'] : [],
            'role' => strtolower(trim((string) ($request['role'] ?? ''))),
            'selection_source' => strtoupper(trim((string) ($request['selection_source'] ?? ''))),
            'selection_policy' => strtoupper(trim((string) ($request['selection_policy'] ?? ''))),
        ];
        return hash_equals($expected, hash('sha256', CommandCanonicalizer::canonicalize($actual)))
            || hash_equals($expected, hash('sha256', CommandCanonicalizer::canonicalize([
                'media_id' => $actual['media_id'], 'target' => $actual['target'], 'role' => 'representative',
                'selection_source' => 'USER_EXPLICIT', 'selection_policy' => 'PINNED',
            ])));
    }

    /** @param array<string,mixed> $input */
    private function payloadFingerprint(array $input): string
    {
        unset($input['staging_acceptance']);
        return hash('sha256', CommandCanonicalizer::canonicalize($input));
    }

    private function environmentName(): string { return strtolower(trim((string) ($this->environment)())); }

    /** Sign one exact Capture-owned universal plan acknowledgement. This packet approves the manifest for owner review; each owner still needs its own Governance scope and Controlled Apply lifecycle. */
    public function issueForUniversalSupplementalPlanApproval(CaptureRecord $capture, array $manifest, string $planFingerprint, string $actor): array
    {
        $environment = $this->environmentName();
        if (in_array($environment, ['production', 'prod'], true)) throw new \RuntimeException('STAGING_PRODUCTION_FORBIDDEN');
        if ($environment !== 'staging') throw new \RuntimeException('STAGING_SCOPE_ENVIRONMENT_REQUIRED');
        if ($this->secret() === '') throw new \RuntimeException('STAGING_SCOPE_SIGNING_KEY_REQUIRED');
        $this->requireCapability();
        if (is_callable($this->can) && !(bool) ($this->can)('nhk_approve_proposals')) throw new \RuntimeException('STAGING_CAPABILITY_REQUIRED:nhk_approve_proposals');

        $actor = trim($actor);
        $planFingerprint = strtolower(trim($planFingerprint));
        $candidates = is_array($manifest['candidates'] ?? null) ? $manifest['candidates'] : [];
        $candidateIds = array_values(array_map('strval', array_keys($candidates)));
        sort($candidateIds, SORT_STRING);
        if ($actor === '' || $candidateIds === []
            || ($manifest['capture_id'] ?? '') !== $capture->captureId
            || ($manifest['request_fingerprint'] ?? '') !== $capture->requestFingerprint
            || (int) ($manifest['capture_revision'] ?? 0) !== $capture->revision
            || !preg_match('/^[a-f0-9]{64}$/', $planFingerprint)
            || !preg_match('/^[a-f0-9]{64}$/i', (string) ($manifest['outcome_plan_fingerprint'] ?? ''))) {
            throw new \RuntimeException('SUPPLEMENTAL_APPROVAL_BINDING_INVALID');
        }
        $dependencies = [];
        foreach ($candidates as $candidateId => $candidate) {
            if (!is_array($candidate) || (string) ($candidate['candidate_id'] ?? '') !== (string) $candidateId) throw new \RuntimeException('SUPPLEMENTAL_APPROVAL_CANDIDATE_INVALID');
            $dependencies[] = [(string) $candidateId, array_values(array_map('strval', (array) ($candidate['dependencies'] ?? [])))];
        }
        $dependencyFingerprint = hash('sha256', CommandCanonicalizer::canonicalize($dependencies));
        $base = [
            'approved' => true,
            'environment' => 'staging',
            'capture_id' => $capture->captureId,
            'capture_fingerprint' => $capture->requestFingerprint,
            'capture_revision' => $capture->revision,
            'operation_family' => 'universal_supplemental_plan',
            'entrypoint' => 'nhk.capture.supplemental.approve',
            'actor' => $actor,
            'plan_fingerprint' => $planFingerprint,
            'manifest_fingerprint' => hash('sha256', CommandCanonicalizer::canonicalize($manifest)),
            'dependency_fingerprint' => $dependencyFingerprint,
            'candidate_ids' => $candidateIds,
            'outcome_plan_fingerprint' => (string) $manifest['outcome_plan_fingerprint'],
            'required_capabilities' => ['nhk_approve_proposals', 'nhk_internal_content_operations'],
            'issued_at' => gmdate('c'),
            'expires_at' => gmdate('c', time() + max(1, $this->ttlSeconds)),
        ];
        $fingerprint = hash('sha256', CommandCanonicalizer::canonicalize($base));
        return $base + ['fingerprint' => $fingerprint, 'signature' => hash_hmac('sha256', $fingerprint, $this->secret())];
    }

    /** Verify the signed acknowledgement against the current persisted Capture plan and its last coordinator-owned revision. */
    public function verifyUniversalSupplementalPlanApproval(array $scope, CaptureRecord $capture, array $manifest, string $planFingerprint, string $actor): bool
    {
        if (!$this->verifyPacket($scope) || ($scope['operation_family'] ?? '') !== 'universal_supplemental_plan'
            || ($scope['entrypoint'] ?? '') !== 'nhk.capture.supplemental.approve'
            || ($scope['capture_id'] ?? '') !== $capture->captureId
            || ($scope['capture_fingerprint'] ?? '') !== $capture->requestFingerprint
            || !hash_equals((string) ($scope['actor'] ?? ''), trim($actor))
            || !hash_equals((string) ($scope['plan_fingerprint'] ?? ''), strtolower(trim($planFingerprint)))
            || !hash_equals((string) ($scope['manifest_fingerprint'] ?? ''), hash('sha256', CommandCanonicalizer::canonicalize($manifest)))
            || ($manifest['capture_id'] ?? '') !== $capture->captureId
            || ($manifest['request_fingerprint'] ?? '') !== $capture->requestFingerprint
            || (int) ($manifest['capture_revision'] ?? 0) !== (int) ($scope['capture_revision'] ?? 0)
            || !hash_equals((string) ($scope['outcome_plan_fingerprint'] ?? ''), (string) ($manifest['outcome_plan_fingerprint'] ?? ''))) return false;

        $state = $capture->context['universal_supplemental_plan'] ?? null;
        $current = is_array($state) ? ($state['current'] ?? null) : null;
        if (!is_array($current) || (int) ($current['last_internal_revision'] ?? 0) !== $capture->revision
            || !hash_equals((string) ($current['fingerprint'] ?? ''), strtolower(trim($planFingerprint)))
            || !is_array($current['approval'] ?? null)
            || !hash_equals((string) ($current['approval']['signature'] ?? ''), (string) ($scope['signature'] ?? ''))) return false;

        $candidateIds = array_values(array_map('strval', array_keys((array) ($manifest['candidates'] ?? []))));
        sort($candidateIds, SORT_STRING);
        $scopeIds = array_values(array_unique(array_map('strval', (array) ($scope['candidate_ids'] ?? []))));
        sort($scopeIds, SORT_STRING);
        if ($candidateIds !== $scopeIds) return false;
        $dependencies = [];
        foreach ((array) ($manifest['candidates'] ?? []) as $candidateId => $candidate) {
            if (!is_array($candidate) || (string) ($candidate['candidate_id'] ?? '') !== (string) $candidateId) return false;
            $dependencies[] = [(string) $candidateId, array_values(array_map('strval', (array) ($candidate['dependencies'] ?? [])))];
        }
        return hash_equals((string) ($scope['dependency_fingerprint'] ?? ''), hash('sha256', CommandCanonicalizer::canonicalize($dependencies)));
    }

    private function secret(): string { return trim((string) ($this->signingSecret ?? '')); }

    private function requireCapability(): void
    {
        if (is_callable($this->can) && !(bool) ($this->can)('nhk_internal_content_operations')) throw new \RuntimeException('STAGING_CAPABILITY_REQUIRED:nhk_internal_content_operations');
    }
}
