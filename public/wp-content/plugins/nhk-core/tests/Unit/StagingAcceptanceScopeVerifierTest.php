<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Governance\{CaptureChildRelationStagingAdmission, MediaBindingStagingGuard, OperationScopedStagingGuard, StagingAcceptanceScopeVerifier, VideoStagingAdmission};
use NHK\Core\Application\Media\MediaTargetNormalizer;
use NHK\Core\Contracts\Authority\AuthorityRepository;
use NHK\Core\Contracts\Video\VideoRepository;
use NHK\Core\Domain\Authority\EntityTypeRegistry;
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Graph\EndpointTypeRegistry;
use NHK\Core\Domain\Governance\{Proposal, ProposalState};
use NHK\Core\Domain\Video\Video;
use NHK\Core\Infrastructure\Graph\WpPostEndpointResolver;
use NHK\Core\Shared\Uuid\UuidCodec;
use PHPUnit\Framework\TestCase;

final class StagingAcceptanceScopeVerifierTest extends TestCase
{
    public function test_video_scope_uses_reconciled_final_plan_not_historical_capture_asset(): void
    {
        $captureId = UuidCodec::newV7();
        $oldSubject = UuidCodec::newV7();
        $finalSubject = UuidCodec::newV7();
        $videoId = UuidCodec::newV7();
        $capturePayload = [
            'canonical_id' => $videoId,
            'metadata' => [
                'source' => ['platform' => 'youtube', 'external_video_id' => 's53MqUypbKE', 'canonical_source_url' => 'https://www.youtube.com/watch?v=s53MqUypbKE'],
                'subject_resolution_packet' => ['type' => 'classification', 'id' => $oldSubject, 'revision' => 1],
            ],
        ];
        $capture = new CaptureRecord($captureId, 'capture-video', hash('sha256', 'capture-video'), 'SEMANTICS_RECONCILED', 'IN_PROGRESS', null, null, [['kind' => 'video', 'video_proposal' => ['payload' => $capturePayload]]], ['purpose' => 'EDITORIAL', 'content_intent' => ['intent' => 'VIDEO']], [], [], 40);
        $finalPayload = $capturePayload;
        // This legacy mirrored value is not command truth. Retry rebuilds a
        // fresh signed fingerprint and the verifier must recompute from the
        // normalized payload rather than compare the stale projection field.
        $finalPayload['proposal_command_fingerprint'] = hash('sha256', 'stale-command');
        $finalPayload['metadata']['subject_resolution_packet'] = ['type' => 'classification', 'id' => $finalSubject, 'revision' => 2];
        $finalPayload['metadata']['semantic_attachments'] = [['predicate' => 'about', 'target_type' => 'classification', 'target_uuid' => $finalSubject, 'evidence_refs' => [['evidence_id' => UuidCodec::newV7()]], 'confidence' => 1.0]];
        $plan = ['entity_type' => 'video', 'operation' => 'ingest', 'subject_id' => $videoId, 'payload' => $finalPayload, 'proposed_uuid' => $videoId, 'idempotency_key' => 'video-reconcile-final', 'plan_fingerprint' => hash('sha256', 'final-plan')];
        $videos = new class implements VideoRepository {
            public function findByCanonicalId(string $id): ?Video { return null; }
            public function findByExternalReference(string $platform, string $externalId): ?Video { return null; }
            public function create(Video $video): Video { return $video; }
            public function update(Video $video, int $expectedRevision): Video { return $video; }
            public function list(bool $includeInactive = false): array { return []; }
        };
        $verifier = new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static function (array $scope, CaptureRecord $capture, array $input, array $assets) use ($videos): bool { return (new VideoStagingAdmission($videos))(false, $scope, $capture, $input, $assets); }, can: static fn (): bool => true, videos: $videos);
        $scope = $verifier->issueForVideoPlan($capture, $plan);
        $proposal = new Proposal(UuidCodec::newV7(), $videoId, 'ingest', $finalPayload + ['capture_id' => $captureId, 'capture_fingerprint' => $capture->requestFingerprint, 'staging_acceptance' => $scope], 'content', null, 'dependency', ProposalState::APPROVED, idempotencyKey: 'video-reconcile-final', targetUuid: null, entityType: 'video');
        self::assertTrue($verifier->verifyProposal($scope, $proposal));
        self::assertNull($verifier->proposalFailureReason($scope, $proposal));

        $changedPayload = $proposal->payload;
        $changedPayload['title'] = 'changed after approval';
        $stale = new Proposal($proposal->id, $proposal->subjectId, $proposal->operation, $changedPayload, $proposal->contentFingerprint, $proposal->expectedRevision, $proposal->dependencyFingerprint, $proposal->state, idempotencyKey: $proposal->idempotencyKey, targetUuid: $proposal->targetUuid, entityType: $proposal->entityType);
        self::assertSame('STAGING_VIDEO_PAYLOAD_MISMATCH', $verifier->proposalFailureReason($scope, $stale));
        $diagnostic = $verifier->proposalDescriptorDiagnostic($scope, $stale);
        self::assertSame(0, $diagnostic['SIGNED_NORMALIZED_DESCRIPTOR']['expected_revision']);
        self::assertSame(0, $diagnostic['VERIFIED_NORMALIZED_DESCRIPTOR']['expected_revision']);
        self::assertNotEmpty($diagnostic['DESCRIPTOR_DIFF']);
        self::assertArrayHasKey('signed_hash', $diagnostic['DESCRIPTOR_DIFF'][0]);
        self::assertArrayNotHasKey('payload', $diagnostic['SIGNED_NORMALIZED_DESCRIPTOR']);
    }

    public function test_capture_child_relation_scope_is_exact_and_non_transferable(): void
    {
        $captureId = UuidCodec::newV7();
        $subjectId = UuidCodec::newV7();
        $capture = new CaptureRecord($captureId, 'article-child', hash('sha256', 'article-child'), 'SEMANTICS_RECONCILED', 'IN_PROGRESS', 611, null, [], ['purpose' => 'EDITORIAL', 'content_intent' => ['intent' => 'IMAGE_ARTICLE']], ['subject_resolution' => ['primary' => ['type' => 'model', 'id' => $subjectId, 'revision' => 3]]], [], 4);
        $payload = ['source_type' => 'wp_post', 'source_uuid' => '1:611', 'target_type' => 'model', 'target_uuid' => $subjectId, 'target_revision' => 3, 'source_revision' => 2, 'predicate' => 'about', 'origin' => 'CAPTURE_ARTICLE_SUBJECT_BINDING', 'capture_id' => $captureId, 'capture_revision' => 4];
        $plan = ['entity_type' => 'relation', 'operation' => 'relation_create', 'subject_id' => 'relation', 'payload' => $payload, 'idempotency_key' => 'capture:article-about:1:611:model:' . $subjectId];
        $verifier = new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (array $scope, CaptureRecord $capture, array $input, array $assets): bool => (new CaptureChildRelationStagingAdmission())(false, $scope, $capture, $input, $assets), can: static fn (): bool => true);
        $scope = $verifier->issueForCaptureChildRelation($capture, $plan);
        $proposal = new Proposal(UuidCodec::newV7(), '1:611', 'relation_create', $payload + ['staging_acceptance' => $scope], 'content', null, 'dependency', ProposalState::APPROVED, idempotencyKey: $plan['idempotency_key'], targetUuid: null, entityType: 'relation');
        self::assertTrue($verifier->verifyProposal($scope, $proposal));
        $wrongPayload = $proposal->payload;
        $wrongPayload['source_uuid'] = '1:612';
        $wrong = new Proposal($proposal->id, '1:612', 'relation_create', $wrongPayload, $proposal->contentFingerprint, null, $proposal->dependencyFingerprint, $proposal->state, idempotencyKey: $proposal->idempotencyKey, entityType: 'relation');
        self::assertFalse($verifier->verifyProposal($scope, $wrong));
    }

    public function test_standalone_relation_without_scope_remains_fail_closed(): void
    {
        $guard = new OperationScopedStagingGuard(static fn (): string => 'staging', static fn (): bool => true);
        $proposal = new Proposal(UuidCodec::newV7(), '1:611', 'relation_create', ['source_type' => 'wp_post', 'source_uuid' => '1:611', 'target_type' => 'model', 'target_uuid' => UuidCodec::newV7(), 'predicate' => 'about', 'source_revision' => 1, 'target_revision' => 1], 'content', null, 'dependency', ProposalState::APPROVED, idempotencyKey: 'standalone-relation', entityType: 'relation');
        $this->expectExceptionMessage('STAGING_SCOPE_REQUIRED');
        $guard->assertAllowed($proposal);
    }

    public function test_media_usage_mutation_without_exact_reference_fails_closed_with_guard_exact_target_reason(): void
    {
        $captureId = UuidCodec::newV7();
        $mediaId = UuidCodec::newV7();
        $guard = new MediaBindingStagingGuard(
            static fn (): string => 'staging',
            static fn (array $scope, array $request): bool => true,
            static fn (): bool => true,
        );

        // The direct binding guard has its own established vocabulary. The
        // server-issued Capture packet path below uses the scope-specific
        // STAGING_SCOPE_EXACT_REFERENCE_REQUIRED diagnostic.
        $this->expectExceptionMessage('STAGING_EXACT_TARGET_REQUIRED');
        $guard([
            'capture_id' => $captureId,
            'media' => ['id' => $mediaId],
            'target' => ['type' => 'model', 'id' => 'guessed-target'],
            'operation' => 'replace',
            'staging_acceptance' => [
                'approved' => true,
                'capture_id' => $captureId,
                'operation_family' => 'media_usage_reconciliation',
                'entity_type' => 'media',
                'operation' => 'replace',
                'writer' => 'canonical_governed',
                'media_ids' => [$mediaId],
                'target' => ['type' => 'model', 'id' => 'guessed-target'],
            ],
        ]);
    }

    public function test_capture_scope_issuer_rejects_noncanonical_binding_reference(): void
    {
        [$capture, $input, $assets] = $this->fixture();
        $input['media_bindings'][0]['media_ref']['media_id'] = 'guessed-media-id';
        $verifier = $this->verifier();

        $this->expectExceptionMessage('STAGING_SCOPE_EXACT_REFERENCE_REQUIRED');
        $verifier->issueForCapture($capture, $input, $assets);
    }

    public function test_media_usage_scope_issuer_rejects_missing_exact_media_or_target_reference(): void
    {
        $capture = new CaptureRecord(UuidCodec::newV7(), 'exact-reference', hash('sha256', 'exact-reference'), 'MEDIA_RECONCILED', 'IN_PROGRESS');
        $verifier = new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (): bool => true, can: static fn (): bool => true);

        $this->expectExceptionMessage('STAGING_EXACT_MEDIA_USAGE_REFERENCE_REQUIRED');
        $verifier->issueForMediaUsageOperation($capture, [
            'operation' => 'replace',
            'media' => ['id' => 'not-a-canonical-media-id'],
            'target' => ['type' => 'model', 'id' => UuidCodec::newV7()],
        ]);
    }

    public function test_dynamic_scope_is_derived_from_the_capture_request_without_static_media_ids(): void
    {
        [$capture, $input, $assets] = $this->fixture();
        $verifier = $this->verifier();
        $packet = $verifier->issueForCapture($capture, $input, $assets);

        self::assertSame($capture->captureId, $packet['capture_id']);
        self::assertSame($capture->requestFingerprint, $packet['capture_fingerprint']);
        self::assertSame([$input['media_bindings'][0]['media_ref']['media_id']], $packet['media_ids']);
        self::assertSame($input['media_bindings'][0]['target'], $packet['target']);
        self::assertArrayNotHasKey('allowed_media_ids', $packet);
        self::assertTrue($verifier->verifyBindingRequest($packet, $this->bindingRequest($capture, $input, $packet)));
    }

    public function test_representative_scope_verifies_uuid_against_current_canonical_revision(): void
    {
        [$capture, $input, $assets] = $this->fixture();
        $target = $input['media_bindings'][0]['target'];
        $entity = new \NHK\Core\Domain\Authority\AuthorityEntity(
            $target['id'], $target['type'], 'nhk:classification:clock-type', 'Fixture target', 1, [], revision: 3,
        );
        $authority = $this->createMock(AuthorityRepository::class);
        $authority->method('findByCanonicalId')->with($entity->canonicalId)->willReturn($entity);
        $types = new EntityTypeRegistry();
        \NHK\Core\Domain\Authority\CanonicalEntityTypeCatalog::registerInto($types);
        $endpoints = new EndpointTypeRegistry();
        $endpoints->register($entity->entityType, new \NHK\Core\Infrastructure\Graph\AuthorityEndpointResolver($types, $authority));
        $normalizer = new MediaTargetNormalizer($endpoints, $types, $authority);
        $verifier = new StagingAcceptanceScopeVerifier(
            static fn (): string => 'staging',
            'test-secret',
            static fn (): bool => true,
            can: static fn (): bool => true,
            targetNormalizer: $normalizer,
        );
        $packet = $verifier->issueForCapture($capture, $input, $assets);
        $request = $this->bindingRequest($capture, $input, $packet);

        self::assertSame(3, $packet['bindings'][0]['target']['revision']);
        self::assertTrue($verifier->verifyBindingRequest($packet, $request));
        $request['target']['revision'] = 2;
        self::assertFalse($verifier->verifyBindingRequest($packet, $request));
    }

    public function test_capture_owned_article_media_replace_gets_exact_wp_post_scope(): void
    {
        $capture = new CaptureRecord(UuidCodec::newV7(), 'article-media-capture', hash('sha256', 'article-media-capture'), 'MEDIA_RECONCILED', 'IN_PROGRESS', 617, null, [], ['purpose' => 'EDITORIAL', 'content_intent' => ['intent' => 'IMAGE_ARTICLE']], [], [], 7);
        $mediaId = UuidCodec::newV7();
        $operation = [
            'operation' => 'replace',
            'idempotency_key' => 'capture:617:featured-replace',
            'media' => ['id' => $mediaId],
            'target' => ['type' => 'wp_post', 'blog_id' => 1, 'post_id' => 617],
            'usage_id' => UuidCodec::newV7(),
            'expected_usage_revision' => 3,
            'role' => 'featured_primary',
            'placement_key' => 'featured_primary',
            'selection_source' => 'USER_EXPLICIT',
            'selection_policy' => 'PINNED',
        ];
        $verifier = new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (): bool => true, can: static fn (): bool => true);
        $scope = $verifier->issueForMediaUsageOperation($capture, $operation);
        $payload = array_replace($operation, [
            'media' => ['id' => $mediaId],
            'target' => ['type' => 'wp_post', 'id' => '1:617'],
            'capture_id' => $capture->captureId,
            'capture_fingerprint' => $capture->requestFingerprint,
            'capture_revision' => $capture->revision,
            'staging_acceptance' => $scope,
        ]);
        $proposal = new Proposal(UuidCodec::newV7(), $mediaId, 'replace', $payload, 'content', null, 'dependency', ProposalState::APPROVED, idempotencyKey: $operation['idempotency_key'], targetUuid: null, entityType: 'media');

        self::assertSame('wp_post', $scope['target']['type']);
        self::assertSame('1:617', $scope['target']['id']);
        self::assertTrue($verifier->verifyProposal($scope, $proposal));
    }

    public function test_exact_media_usage_replace_scope_is_accepted_by_media_binding_apply_guard(): void
    {
        $capture = new CaptureRecord(UuidCodec::newV7(), 'article-media-apply-guard', hash('sha256', 'article-media-apply-guard'), 'MEDIA_RECONCILED', 'IN_PROGRESS', 618, null, [], ['purpose' => 'EDITORIAL', 'content_intent' => ['intent' => 'MEDIA_ENRICHMENT']], [], [], 7);
        $mediaId = UuidCodec::newV7();
        $operation = [
            'operation' => 'replace',
            'idempotency_key' => 'capture:618:featured-replace',
            'media' => ['id' => $mediaId],
            'target' => ['type' => 'wp_post', 'blog_id' => 1, 'post_id' => 618],
            'usage_id' => UuidCodec::newV7(),
            'expected_usage_revision' => 1,
            'role' => 'featured_primary',
            'placement_key' => 'featured_primary',
            'selection_source' => 'USER_EXPLICIT',
            'selection_policy' => 'PINNED',
        ];
        $verifier = new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (): bool => true, can: static fn (): bool => true);
        $scope = $verifier->issueForMediaUsageOperation($capture, $operation);
        $request = array_replace($operation, [
            'target' => ['type' => 'wp_post', 'id' => '1:618'],
            'capture_id' => $capture->captureId,
            'capture_fingerprint' => $capture->requestFingerprint,
            'capture_revision' => $capture->revision,
            'staging_acceptance' => $scope,
        ]);

        self::assertTrue($verifier->verifyBindingRequest($scope, $request));
        $guard = new MediaBindingStagingGuard(
            static fn (): string => 'staging',
            [$verifier, 'verifyBindingRequest'],
            static fn (): bool => true,
        );
        $applyRequest = array_replace($request, [
            'governed_apply' => true,
            'proposal_id' => UuidCodec::newV7(),
            'proposal_fingerprint' => str_repeat('a', 64),
        ]);
        $guard($applyRequest);
    }

    public function test_media_usage_scope_verifies_the_same_normalized_target_payload_used_at_apply(): void
    {
        $capture = new CaptureRecord(UuidCodec::newV7(), 'article-media-normalized', hash('sha256', 'article-media-normalized'), 'MEDIA_RECONCILED', 'IN_PROGRESS', 617, null, [], ['purpose' => 'EDITORIAL', 'content_intent' => ['intent' => 'MEDIA_ENRICHMENT']], [], [], 7);
        $mediaId = UuidCodec::newV7();
        $operation = [
            'operation' => 'replace',
            'idempotency_key' => 'capture:617:normalized-replace',
            'media' => ['id' => $mediaId],
            'target' => ['type' => 'wp_post', 'id' => '1:617'],
            'usage_id' => UuidCodec::newV7(),
            'expected_usage_revision' => 3,
            'role' => 'featured_primary',
            'placement_key' => 'featured_primary',
            'selection_source' => 'USER_EXPLICIT',
            'selection_policy' => 'PINNED',
        ];
        $types = new EntityTypeRegistry();
        $endpoints = new EndpointTypeRegistry();
        $endpoints->register('wp_post', new WpPostEndpointResolver(static fn (int $id): ?object => $id === 617 ? (object) ['post_status' => 'publish', 'post_modified_gmt' => '2026-09-28 00:00:00'] : null, static fn (): int => 1));
        $authority = new class implements AuthorityRepository {
            public function findByCanonicalId(string $id): ?\NHK\Core\Domain\Authority\AuthorityEntity { return null; }
            public function findByStableKey(string $type, string $key): ?\NHK\Core\Domain\Authority\AuthorityEntity { return null; }
            public function create(\NHK\Core\Domain\Authority\AuthorityEntity $entity): \NHK\Core\Domain\Authority\AuthorityEntity { return $entity; }
            public function update(\NHK\Core\Domain\Authority\AuthorityEntity $entity, int $expectedRevision): \NHK\Core\Domain\Authority\AuthorityEntity { return $entity; }
            public function rekey(\NHK\Core\Domain\Authority\AuthorityEntity $entity, string $oldStableKey, string $newStableKey, int $expectedRevision): \NHK\Core\Domain\Authority\AuthorityEntity { return $entity; }
            public function listByType(string $type, bool $includeRetired = false): array { return []; }
        };
        $normalizer = new MediaTargetNormalizer($endpoints, $types, $authority);
        $verifier = new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (): bool => true, can: static fn (): bool => true, targetNormalizer: $normalizer);
        $scope = $verifier->issueForMediaUsageOperation($capture, $operation);
        $canonicalOperation = $verifier->canonicalizeMediaUsageOperation($operation);
        $payload = $canonicalOperation + ['capture_id' => $capture->captureId, 'capture_fingerprint' => $capture->requestFingerprint, 'capture_revision' => $capture->revision, 'staging_acceptance' => $scope];
        $proposal = new Proposal(UuidCodec::newV7(), $mediaId, 'replace', $payload, 'content', null, 'dependency', ProposalState::APPROVED, idempotencyKey: $operation['idempotency_key'], targetUuid: null, entityType: 'media');

        self::assertSame($scope['target'], $canonicalOperation['target']);
        self::assertTrue($verifier->verifyProposal($scope, $proposal));
    }

    public function test_direct_media_usage_writer_rejects_payload_tampering_under_valid_capture_scope(): void
    {
        $capture = new CaptureRecord(UuidCodec::newV7(), 'article-media-guard', hash('sha256', 'article-media-guard'), 'MEDIA_RECONCILED', 'IN_PROGRESS', 618, null, [], ['purpose' => 'EDITORIAL', 'content_intent' => ['intent' => 'IMAGE_ARTICLE']], [], [], 7);
        $mediaId = UuidCodec::newV7();
        $operation = [
            'operation' => 'replace', 'idempotency_key' => 'capture:618:featured-replace', 'media' => ['id' => $mediaId],
            'target' => ['type' => 'wp_post', 'blog_id' => 1, 'post_id' => 618], 'usage_id' => UuidCodec::newV7(),
            'expected_usage_revision' => 3, 'role' => 'featured_primary', 'placement_key' => 'featured_primary',
            'selection_source' => 'USER_EXPLICIT', 'selection_policy' => 'PINNED',
        ];
        $verifier = new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (): bool => true, can: static fn (): bool => true);
        $scope = $verifier->issueForMediaUsageOperation($capture, $operation);
        $guard = new MediaBindingStagingGuard(
            static fn (): string => 'staging',
            static fn (array $scope, array $request): bool => true,
            static fn (): bool => true,
        );

        $this->expectExceptionMessage('STAGING_MEDIA_USAGE_PAYLOAD_MISMATCH');
        $guard(array_replace($operation, [
            'target' => ['type' => 'wp_post', 'id' => '1:618'],
            'capture_id' => $capture->captureId,
            'staging_acceptance' => $scope,
            'placement_key' => 'tampered-placement',
        ]));
    }

    public function test_media_usage_scope_rejects_every_identity_and_execution_field_tamper(): void
    {
        $capture = new CaptureRecord(UuidCodec::newV7(), 'article-media-tamper-matrix', hash('sha256', 'article-media-tamper-matrix'), 'MEDIA_RECONCILED', 'IN_PROGRESS', 618, null, [], ['purpose' => 'EDITORIAL', 'content_intent' => ['intent' => 'IMAGE_ARTICLE']], [], [], 7);
        $mediaId = UuidCodec::newV7();
        $operation = [
            'operation' => 'replace', 'idempotency_key' => 'capture:618:featured-replace', 'media' => ['id' => $mediaId],
            'target' => ['type' => 'wp_post', 'blog_id' => 1, 'post_id' => 618], 'usage_id' => UuidCodec::newV7(),
            'expected_usage_revision' => 3, 'role' => 'featured_primary', 'placement_key' => 'featured_primary',
            'selection_source' => 'USER_EXPLICIT', 'selection_policy' => 'PINNED',
        ];
        $verifier = new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (): bool => true, can: static fn (): bool => true);
        $scope = $verifier->issueForMediaUsageOperation($capture, $operation);
        $guard = new MediaBindingStagingGuard(static fn (): string => 'staging', static fn (array $scope, array $request): bool => true, static fn (): bool => true);

        $mutations = [
            'media' => ['media' => ['id' => UuidCodec::newV7()]],
            'target' => ['target' => ['type' => 'wp_post', 'id' => '1:619']],
            'usage' => ['usage_id' => UuidCodec::newV7()],
            'revision' => ['expected_usage_revision' => 4],
            'role' => ['role' => 'inline_supporting'],
            'idempotency' => ['idempotency_key' => 'capture:618:other-operation'],
        ];
        foreach ($mutations as $label => $mutation) {
            try {
                $guard(array_replace($operation, $mutation, [
                    'target' => $mutation['target'] ?? ['type' => 'wp_post', 'id' => '1:618'],
                    'capture_id' => $capture->captureId,
                    'staging_acceptance' => $scope,
                ]));
                self::fail('Tampered staging payload was accepted: ' . $label);
            } catch (\RuntimeException $error) {
                self::assertNotSame('', $error->getMessage(), $label);
            }
        }
    }

    public function test_media_metadata_scope_binds_exact_capture_media_revision_and_payload(): void
    {
        $capture = new CaptureRecord(UuidCodec::newV7(), 'media-metadata-scope', hash('sha256', 'media-metadata-scope'), 'RECEIVED', 'IN_PROGRESS');
        $mediaId = UuidCodec::newV7();
        $operation = ['operation' => 'update', 'media_ref' => ['id' => $mediaId], 'name' => 'Bộ máy Odo 36/10', 'expected_revision' => 4];
        $verifier = new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (): bool => true, can: static fn (): bool => true);
        $scope = $verifier->issueForMediaMetadataUpdate($capture, $operation, $mediaId, 4);
        $payload = array_replace($operation, ['operation' => 'update', 'media' => ['id' => $mediaId], 'capture_id' => $capture->captureId, 'capture_fingerprint' => $capture->requestFingerprint, 'staging_acceptance' => $scope]);
        $proposal = new Proposal(UuidCodec::newV7(), $mediaId, 'update', $payload, 'content', 4, 'dependency', ProposalState::APPROVED, idempotencyKey: 'media-metadata-scope', entityType: 'media');

        self::assertTrue($verifier->verifyProposal($scope, $proposal));
        $tampered = $payload;
        $tampered['name'] = 'Tampered';
        $wrong = new Proposal($proposal->id, $proposal->subjectId, $proposal->operation, $tampered, $proposal->contentFingerprint, $proposal->expectedRevision, $proposal->dependencyFingerprint, $proposal->state, idempotencyKey: $proposal->idempotencyKey, entityType: 'media');
        self::assertFalse($verifier->verifyProposal($scope, $wrong));
    }

    public function test_dynamic_scope_binds_target_stable_key_and_revision(): void
    {
        [$capture, $input, $assets] = $this->fixture();
        $input['media_bindings'][0]['target']['stable_key'] = 'nhk:classification:clock-type.random-a';
        $input['media_bindings'][0]['target']['revision'] = 7;
        $packet = $this->verifier()->issueForCapture($capture, $input, $assets);

        self::assertSame('nhk:classification:clock-type.random-a', $packet['target']['stable_key']);
        self::assertSame(7, $packet['target']['revision']);

        $request = $this->bindingRequest($capture, $input, $packet);
        $request['target']['stable_key'] = 'nhk:classification:clock-type.tampered';
        self::assertFalse($this->verifier()->verifyBindingRequest($packet, $request));
    }

    public function test_dynamic_scope_rejects_changed_payload_fingerprint(): void
    {
        [$capture, $input, $assets] = $this->fixture();
        $packet = $this->verifier()->issueForCapture($capture, $input, $assets);
        self::assertArrayHasKey('request_fingerprint', $packet);
        self::assertArrayHasKey('payload_fingerprint', $packet);

        $request = $this->bindingRequest($capture, $input, $packet);
        $request['selection_policy'] = 'AUTO';
        self::assertFalse($this->verifier()->verifyBindingRequest($packet, $request));
    }

    public function test_image_article_reissues_stale_scope_for_compatible_existing_media_retry(): void
    {
        [$baseCapture, $input, $assets] = $this->fixture();
        $input['intent'] = 'IMAGE_ARTICLE';
        $verifier = new StagingAcceptanceScopeVerifier(
            static fn (): string => 'staging',
            'test-secret',
            static fn (): bool => true,
            can: static fn (): bool => true,
        );
        $old = $verifier->issueForCapture($baseCapture, $input, $assets);
        $old['expires_at'] = gmdate('c', time() - 60);
        $capture = new CaptureRecord(
            $baseCapture->captureId,
            $baseCapture->idempotencyKey,
            $baseCapture->requestFingerprint,
            $baseCapture->stage,
            $baseCapture->status,
            context: ['staging_acceptance' => $old],
            diagnostics: ['failure_history' => [['code' => 'MEDIA_ASSET_STORAGE_KEY_UNAVAILABLE']]],
        );

        $fresh = $verifier->forCapture($capture, $input, $assets);

        self::assertIsArray($fresh);
        self::assertNotSame($old['expires_at'], $fresh['expires_at']);
        self::assertSame($capture->captureId, $fresh['capture_id']);
        self::assertSame(['media_usage_reconciliation'], [$fresh['operation_family']]);
        self::assertCount(1, $fresh['bindings']);
        self::assertSame($input['media_bindings'][0]['media_ref']['media_id'], $fresh['bindings'][0]['media_id']);
        self::assertTrue($verifier->verifyBindingRequest($fresh, $this->bindingRequest($capture, $input, $fresh)));
        self::assertSame('MEDIA_ASSET_STORAGE_KEY_UNAVAILABLE', $capture->diagnostics['failure_history'][0]['code']);
    }

    public function test_client_supplied_approved_scope_without_server_signature_is_rejected(): void
    {
        [$capture, $input] = $this->fixture();
        $request = $this->bindingRequest($capture, $input, [
            'approved' => true,
            'environment' => 'staging',
            'capture_id' => $capture->captureId,
            'capture_fingerprint' => $capture->requestFingerprint,
        ]);

        self::assertFalse($this->verifier()->verifyBindingRequest($request['staging_acceptance'], $request));
    }

    public function test_scope_issuance_requires_authenticated_internal_capability(): void
    {
        [$capture, $input, $assets] = $this->fixture();
        $verifier = new StagingAcceptanceScopeVerifier(
            static fn (): string => 'staging',
            'test-secret',
            static fn (): bool => true,
            can: static fn (string $capability): bool => false,
        );

        $this->expectExceptionMessage('STAGING_CAPABILITY_REQUIRED:nhk_internal_content_operations');
        $verifier->issueForCapture($capture, $input, $assets);
    }

    public function test_scope_fingerprint_is_immutable_and_wrong_media_target_operation_capture_are_blocked(): void
    {
        [$capture, $input, $assets] = $this->fixture();
        $verifier = $this->verifier();
        $packet = $verifier->issueForCapture($capture, $input, $assets);
        $cases = [
            static function (array $request): array { $request['staging_acceptance']['media_ids'][0] = UuidCodec::newV7(); return $request; },
            static function (array $request): array { $request['media']['id'] = UuidCodec::newV7(); return $request; },
            static function (array $request): array { $request['target']['id'] = UuidCodec::newV7(); return $request; },
            static function (array $request): array { $request['operation'] = 'media_ingest'; return $request; },
            static function (array $request): array { $request['capture_id'] = UuidCodec::newV7(); return $request; },
        ];
        foreach ($cases as $mutate) {
            $request = $mutate($this->bindingRequest($capture, $input, $packet));
            self::assertFalse($verifier->verifyBindingRequest($request['staging_acceptance'], $request));
        }
    }

    public function test_production_and_unadmitted_scope_are_blocked(): void
    {
        [$capture, $input, $assets] = $this->fixture();
        $production = new StagingAcceptanceScopeVerifier(static fn (): string => 'production', 'test-secret', static fn (): bool => true);
        $this->expectExceptionMessage('STAGING_PRODUCTION_FORBIDDEN');
        $production->issueForCapture($capture, $input, $assets);
    }

    public function test_authority_plan_scope_is_server_issued_and_binds_exact_candidate(): void
    {
        $capture = new CaptureRecord(UuidCodec::newV7(), 'authority-scope', hash('sha256', 'authority-scope'), 'AUTHORITY_PLANNED', 'PLANNED', null, null, [], ['purpose' => 'AUTHORITY', 'planning_input' => ['purpose' => 'AUTHORITY', 'authority_intent' => ['mode' => 'PLAN']]], [], []);
        $candidateId = 'brand-jaeger';
        $plan = ['plan_fingerprint' => hash('sha256', 'plan'), 'create_candidates' => [['candidate_id' => $candidateId, 'action' => 'CREATE', 'entity_type' => 'brand']]];
        $scope = (new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (): bool => true))->issueForAuthorityPlan($capture, $plan, [$candidateId]);
        $proposal = new Proposal(UuidCodec::newV7(), 'brand', 'create', ['candidate_id' => $candidateId, 'project_build_audit' => ['capture_id' => $capture->captureId, 'plan_fingerprint' => $plan['plan_fingerprint']], 'staging_acceptance' => $scope], 'content', null, 'dependency', ProposalState::APPROVED, idempotencyKey: 'authority-scope', entityType: 'brand');

        self::assertTrue((new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (): bool => true))->verifyProposal($scope, $proposal));
        $wrongPayload = $proposal->payload;
        $wrongPayload['candidate_id'] = 'other-candidate';
        $wrongProposal = new Proposal($proposal->id, $proposal->subjectId, $proposal->operation, $wrongPayload, $proposal->contentFingerprint, $proposal->expectedRevision, $proposal->dependencyFingerprint, $proposal->state, idempotencyKey: $proposal->idempotencyKey, entityType: $proposal->entityType);
        self::assertFalse((new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (): bool => true))->verifyProposal($scope, $wrongProposal));
    }

    public function test_score_admission_scope_uses_its_registered_family_and_exact_music_revision(): void
    {
        $capture = new CaptureRecord(UuidCodec::newV7(), 'music-score-scope', hash('sha256', 'music-score-scope'), 'AUTHORITY_PLANNED', 'PLANNED', null, null, [], ['purpose' => 'AUTHORITY', 'planning_input' => ['purpose' => 'AUTHORITY']], [], []);
        $musicId = UuidCodec::newV7();
        $candidateId = 'score-admit-westminster';
        $plan = ['plan_fingerprint' => hash('sha256', 'score-plan'), 'update_candidates' => [[
            'candidate_id' => $candidateId, 'action' => 'SCORE_ADMIT', 'entity_type' => 'music',
            'canonical_uuid' => $musicId, 'expected_revision' => 7,
            'score_admission' => ['score_edition_id' => UuidCodec::newV7(), 'edition_key' => 'westminster-v2'],
        ]]];
        $scope = (new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (): bool => true))->issueForAuthorityPlan($capture, $plan, [$candidateId]);

        self::assertSame('music_score_admission', $scope['operation_family']);
        self::assertSame('score_admit', $scope['candidate_bindings'][0]['operation']);
        self::assertSame($musicId, $scope['candidate_bindings'][0]['target_uuid']);
        self::assertSame(7, $scope['candidate_bindings'][0]['expected_revision']);
    }

    public function test_mixed_authority_scope_binds_only_mutating_candidates(): void
    {
        $capture = new CaptureRecord(UuidCodec::newV7(), 'authority-mixed-scope', hash('sha256', 'authority-mixed-scope'), 'AUTHORITY_PLANNED', 'PLANNED', null, null, [], ['purpose' => 'AUTHORITY', 'planning_input' => ['purpose' => 'AUTHORITY']], [], []);
        $reuseId = 'music-reuse';
        $updateId = 'music-update';
        $target = UuidCodec::newV7();
        $plan = [
            'plan_fingerprint' => hash('sha256', 'mixed-authority-plan'),
            'reuse' => [['candidate_id' => $reuseId, 'action' => 'REUSE', 'entity_type' => 'music', 'canonical_uuid' => $target, 'canonical_revision' => 2]],
            'update_candidates' => [['candidate_id' => $updateId, 'action' => 'UPDATE', 'entity_type' => 'music', 'canonical_uuid' => $target, 'expected_revision' => 2]],
        ];
        $scope = (new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (): bool => true))->issueForAuthorityPlan($capture, $plan, [$reuseId, $updateId]);

        self::assertSame([$updateId], $scope['approved_candidate_ids']);
        self::assertSame([$updateId], array_column($scope['candidate_bindings'], 'candidate_id'));
    }

    public function test_reuse_only_plan_does_not_reuse_a_previous_mutation_scope(): void
    {
        $captureId = UuidCodec::newV7();
        $capture = new CaptureRecord($captureId, 'authority-reuse-scope', hash('sha256', 'authority-reuse-scope'), 'AUTHORITY_PLANNED', 'PLANNED', null, null, [], ['purpose' => 'AUTHORITY'], [], []);
        $plan = ['plan_fingerprint' => hash('sha256', 'reuse-only-plan'), 'reuse' => [['candidate_id' => 'music-reuse', 'action' => 'REUSE', 'entity_type' => 'music', 'canonical_uuid' => UuidCodec::newV7(), 'canonical_revision' => 2]]];
        $capture = new CaptureRecord($captureId, $capture->idempotencyKey, $capture->requestFingerprint, $capture->stage, $capture->status, context: [
            'purpose' => 'AUTHORITY',
            'staging_acceptance' => ['operation_family' => 'governed_authority_plan', 'plan_fingerprint' => $plan['plan_fingerprint'], 'candidate_bindings' => [['candidate_id' => 'old-update']], 'approved' => true, 'environment' => 'staging'],
        ]);

        $this->expectExceptionMessage('STAGING_CANDIDATE_SCOPE_REQUIRED');
        (new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (): bool => true))->issueForAuthorityPlan($capture, $plan, ['music-reuse']);
    }

    public function test_relation_scope_binds_both_endpoints_and_revisions(): void
    {
        $capture = new CaptureRecord(UuidCodec::newV7(), 'relation-scope', hash('sha256', 'relation-scope'), 'AUTHORITY_PLANNED', 'PLANNED', null, null, [], ['purpose' => 'AUTHORITY', 'planning_input' => []], [], []);
        $candidateId = 'relation-candidate-exact';
        $source = UuidCodec::newV7();
        $target = UuidCodec::newV7();
        $plan = ['plan_fingerprint' => hash('sha256', 'relation-plan'), 'relation_candidates' => [[
            'candidate_id' => $candidateId,
            'action' => 'CREATE',
            'entity_type' => 'relation',
            'source_type' => 'classification',
            'source_uuid' => $source,
            'source_revision' => 1,
            'predicate' => 'about',
            'target_type' => 'knowledge',
            'target_uuid' => $target,
            'target_revision' => 1,
        ]]];
        $verifier = new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (): bool => true);
        $scope = $verifier->issueForAuthorityPlan($capture, $plan, [$candidateId]);
        self::assertSame($source, $scope['candidate_bindings'][0]['source_uuid']);
        self::assertSame($target, $scope['candidate_bindings'][0]['target_uuid']);
        self::assertSame(1, $scope['candidate_bindings'][0]['source_revision']);
        self::assertSame(1, $scope['candidate_bindings'][0]['target_revision']);
        $proposal = new Proposal(UuidCodec::newV7(), $source, 'relation_create', [
            'candidate_id' => $candidateId,
            'source_type' => 'classification', 'source_uuid' => $source,
            'predicate' => 'about', 'target_type' => 'knowledge', 'target_uuid' => $target,
            'source_revision' => 1, 'target_revision' => 1,
            'project_build_audit' => ['capture_id' => $capture->captureId, 'plan_fingerprint' => $plan['plan_fingerprint']],
            'staging_acceptance' => $scope,
        ], 'content', null, 'dependency', ProposalState::APPROVED, idempotencyKey: 'relation-scope', entityType: 'relation');
        self::assertTrue($verifier->verifyProposal($scope, $proposal));
    }

    public function test_video_update_scope_binds_capture_target_operation_and_revision(): void
    {
        $videoId = UuidCodec::newV7();
        $capture = new CaptureRecord(UuidCodec::newV7(), 'video-scope', hash('sha256', 'video-scope'), 'SEMANTICS_RECONCILED', 'IN_PROGRESS', null, null, [[
            'kind' => 'video',
            'video_proposal' => ['payload' => ['canonical_id' => $videoId ?? '', 'metadata' => ['source' => ['platform' => 'youtube', 'external_video_id' => 'dQw4w9WgXcQ', 'canonical_source_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'], 'subject_resolution_packet' => ['status' => 'RESOLVED', 'type' => 'classification', 'id' => $videoId ?? '', 'revision' => 1]]]],
        ]]);
        $updatePayload = ['capture_id' => $capture->captureId, 'capture_fingerprint' => $capture->requestFingerprint, 'canonical_id' => $videoId, 'metadata' => $capture->assets[0]['video_proposal']['payload']['metadata']];
        $plan = ['entity_type' => 'video', 'operation' => 'update', 'subject_id' => $videoId, 'target_uuid' => $videoId, 'expected_revision' => 5, 'payload' => $updatePayload, 'fingerprint' => hash('sha256', 'video-plan')];
        $verifier = $this->verifier();
        $scope = $verifier->issueForVideoPlan($capture, $plan);
        $proposal = new Proposal(UuidCodec::newV7(), $videoId, 'update', $updatePayload + ['staging_acceptance' => $scope], 'content', 5, 'dependency', ProposalState::APPROVED, idempotencyKey: 'video-scope', targetUuid: $videoId, entityType: 'video');

        self::assertTrue($verifier->verifyProposal($scope, $proposal));
        $tampered = $proposal->payload;
        $tampered['capture_fingerprint'] = hash('sha256', 'wrong-capture');
        $wrong = new Proposal($proposal->id, $proposal->subjectId, $proposal->operation, $tampered, $proposal->contentFingerprint, $proposal->expectedRevision, $proposal->dependencyFingerprint, $proposal->state, idempotencyKey: $proposal->idempotencyKey, targetUuid: $proposal->targetUuid, entityType: $proposal->entityType);
        self::assertFalse($verifier->verifyProposal($scope, $wrong));
    }

    public function test_video_ingest_scope_binds_exact_source_subject_and_create_semantics(): void
    {
        $captureId = UuidCodec::newV7();
        $videoId = UuidCodec::newV7();
        $subjectId = UuidCodec::newV7();
        $capture = new CaptureRecord($captureId, 'video-ingest', hash('sha256', 'video-ingest'), 'SEMANTICS_RECONCILED', 'IN_PROGRESS', null, null, [[
            'kind' => 'video',
            'video_proposal' => ['payload' => [
                'canonical_id' => $videoId,
                'metadata' => [
                    'source' => [
                        'platform' => 'youtube',
                        'external_video_id' => '2EMuIG2RfTg',
                        'canonical_source_url' => 'https://www.youtube.com/watch?v=2EMuIG2RfTg',
                    ],
                    'subject_resolution_packet' => ['status' => 'RESOLVED', 'type' => 'classification', 'id' => $subjectId, 'revision' => 1],
                ],
            ]],
        ]], ['purpose' => 'EDITORIAL', 'content_intent' => ['intent' => 'VIDEO']], [], []);
        $plan = [
            'entity_type' => 'video',
            'operation' => 'ingest',
            'subject_id' => $subjectId,
            'proposed_uuid' => $videoId,
            'fingerprint' => hash('sha256', 'video-ingest-plan'),
            'proposal_command_fingerprint' => hash('sha256', 'video-ingest-command'),
        ];

        $scope = $this->verifier()->issueForVideoPlan($capture, $plan);

        self::assertSame('nhk.capture.ingest', $scope['canonical_entrypoint']);
        self::assertSame('ingest', $scope['operation']);
        self::assertSame('ingest', $scope['create_semantics']);
        self::assertSame('youtube', $scope['platform']);
        self::assertSame('2EMuIG2RfTg', $scope['external_video_id']);
        self::assertSame($videoId, $scope['proposed_uuid']);
        self::assertSame($subjectId, $scope['subject']['uuid']);
        self::assertArrayHasKey('proposal_command_fingerprint', $scope);
        self::assertArrayHasKey('signature', $scope);
    }

    public function test_video_ingest_scope_is_bound_to_final_payload_after_evidence_attachment_rebuild(): void
    {
        $captureId = UuidCodec::newV7();
        $videoId = UuidCodec::newV7();
        $subjectId = UuidCodec::newV7();
        $payload = [
            'canonical_id' => $videoId,
            'capture_id' => $captureId,
            'metadata' => [
                'source' => ['platform' => 'youtube', 'external_video_id' => 's53MqUypbKE', 'canonical_source_url' => 'https://www.youtube.com/watch?v=s53MqUypbKE'],
                'subject_resolution_packet' => ['type' => 'classification', 'id' => $subjectId, 'revision' => 1],
                'semantic_attachments' => [[
                    'predicate' => 'about', 'target_type' => 'classification', 'target_uuid' => $subjectId,
                    'evidence_refs' => [['evidence_id' => UuidCodec::newV7()]],
                ]],
            ],
        ];
        $capture = new CaptureRecord($captureId, 'video-final-payload', hash('sha256', 'video-final-payload'), 'SEMANTICS_RECONCILED', 'IN_PROGRESS', null, null, [[
            'kind' => 'video', 'video_proposal' => ['entity_type' => 'video', 'operation' => 'ingest', 'payload' => $payload],
        ]], ['purpose' => 'EDITORIAL', 'content_intent' => ['intent' => 'VIDEO']], [], []);
        $plan = ['entity_type' => 'video', 'operation' => 'ingest', 'subject_id' => $videoId, 'proposed_uuid' => $videoId, 'payload' => $payload, 'fingerprint' => hash('sha256', 'plan')];
        $videos = new class implements \NHK\Core\Contracts\Video\VideoRepository {
            public function findByCanonicalId(string $id): ?\NHK\Core\Domain\Video\Video { return null; }
            public function findByExternalReference(string $platform, string $externalVideoId): ?\NHK\Core\Domain\Video\Video { return null; }
            public function create(\NHK\Core\Domain\Video\Video $video): \NHK\Core\Domain\Video\Video { return $video; }
            public function update(\NHK\Core\Domain\Video\Video $video, int $expectedRevision): \NHK\Core\Domain\Video\Video { return $video; }
            public function list(bool $includeInactive = false): array { return []; }
        };
        $verifier = new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (): bool => true, can: static fn (): bool => true, videos: $videos);
        $scope = $verifier->issueForVideoPlan($capture, $plan);
        $proposal = new Proposal(UuidCodec::newV7(), $videoId, 'ingest', $payload + ['capture_fingerprint' => $capture->requestFingerprint, 'staging_acceptance' => $scope], 'content', null, 'dependency', ProposalState::APPROVED, idempotencyKey: 'video-final-payload', targetUuid: $videoId, entityType: 'video');
        self::assertTrue($verifier->verifyProposal($scope, $proposal));

        $tampered = $proposal->payload;
        $tampered['metadata']['semantic_attachments'][0]['evidence_refs'][0]['evidence_id'] = UuidCodec::newV7();
        $wrong = new Proposal($proposal->id, $proposal->subjectId, $proposal->operation, $tampered, $proposal->contentFingerprint, null, $proposal->dependencyFingerprint, $proposal->state, idempotencyKey: $proposal->idempotencyKey, targetUuid: $videoId, entityType: 'video');
        self::assertFalse($verifier->verifyProposal($scope, $wrong));
    }

    public function test_video_scope_ignores_retrieval_timestamps_and_snapshot_hash_but_binds_semantic_source_facts(): void
    {
        $captureId = UuidCodec::newV7();
        $videoId = UuidCodec::newV7();
        $subjectId = UuidCodec::newV7();
        $payload = [
            'canonical_id' => $videoId,
            'metadata' => [
                'source' => [
                    'platform' => 'youtube',
                    'external_video_id' => 'dQw4w9WgXcQ',
                    'canonical_source_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
                    'source_title' => 'Odo 36/10',
                    'fetched_at' => '2026-09-21T01:00:00Z',
                    'source_hash' => str_repeat('a', 64),
                    'thumbnail_selection' => [
                        'variant' => 'maxresdefault',
                        'url' => 'https://i.ytimg.com/vi/dQw4w9WgXcQ/maxresdefault.jpg',
                        'width' => 1280,
                        'height' => 720,
                        'probed_at' => '2026-09-21T01:00:01Z',
                        'probe_hash' => str_repeat('b', 64),
                    ],
                ],
                'subject_resolution_packet' => ['type' => 'variant', 'id' => $subjectId, 'revision' => 2],
            ],
        ];
        $capture = new CaptureRecord($captureId, 'video-volatility', hash('sha256', 'video-volatility'), 'SEMANTICS_RECONCILED', 'IN_PROGRESS', assets: [['kind' => 'video', 'video_proposal' => ['payload' => $payload]]], context: ['purpose' => 'EDITORIAL', 'content_intent' => ['intent' => 'VIDEO']]);
        $videos = new class implements \NHK\Core\Contracts\Video\VideoRepository {
            public function findByCanonicalId(string $id): ?\NHK\Core\Domain\Video\Video { return null; }
            public function findByExternalReference(string $platform, string $externalVideoId): ?\NHK\Core\Domain\Video\Video { return null; }
            public function create(\NHK\Core\Domain\Video\Video $video): \NHK\Core\Domain\Video\Video { return $video; }
            public function update(\NHK\Core\Domain\Video\Video $video, int $expectedRevision): \NHK\Core\Domain\Video\Video { return $video; }
            public function list(bool $includeInactive = false): array { return []; }
        };
        $verifier = new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (): bool => true, can: static fn (): bool => true, videos: $videos);
        $scope = $verifier->issueForVideoPlan($capture, ['entity_type' => 'video', 'operation' => 'ingest', 'subject_id' => $videoId, 'proposed_uuid' => $videoId, 'payload' => $payload, 'plan_fingerprint' => hash('sha256', 'volatility-plan')]);
        $retryPayload = $payload;
        $retryPayload['metadata']['source']['fetched_at'] = '2026-09-21T02:00:00Z';
        $retryPayload['metadata']['source']['source_hash'] = str_repeat('c', 64);
        $retryPayload['metadata']['source']['thumbnail_selection']['probed_at'] = '2026-09-21T02:00:01Z';
        $proposal = new Proposal(UuidCodec::newV7(), $videoId, 'ingest', $retryPayload + ['capture_id' => $captureId, 'capture_fingerprint' => $capture->requestFingerprint, 'staging_acceptance' => $scope], 'content', null, 'dependency', ProposalState::APPROVED, idempotencyKey: 'video-volatility', entityType: 'video');

        self::assertTrue($verifier->verifyProposal($scope, $proposal));
        $semanticChange = $proposal->payload;
        $semanticChange['metadata']['source']['source_title'] = 'Different source title';
        $tampered = new Proposal($proposal->id, $proposal->subjectId, $proposal->operation, $semanticChange, $proposal->contentFingerprint, $proposal->expectedRevision, $proposal->dependencyFingerprint, $proposal->state, idempotencyKey: $proposal->idempotencyKey, entityType: $proposal->entityType);
        self::assertSame('STAGING_VIDEO_PAYLOAD_MISMATCH', $verifier->proposalFailureReason($scope, $tampered));
    }

    /** @return array{0:CaptureRecord,1:array<string,mixed>,2:list<array<string,mixed>>} */
    private function fixture(): array
    {
        $capture = new CaptureRecord(UuidCodec::newV7(), 'dynamic-scope', hash('sha256', 'dynamic-scope'), 'ASSETS_STORED', 'IN_PROGRESS');
        $mediaId = UuidCodec::newV7();
        $targetId = UuidCodec::newV7();
        $input = ['intent' => 'MEDIA_ENRICHMENT', 'media_bindings' => [[
            'media_ref' => ['media_id' => $mediaId],
            'target' => ['type' => 'classification', 'id' => $targetId, 'stable_key' => 'nhk:classification:clock-type'],
            'role' => 'representative',
            'selection_source' => 'USER_EXPLICIT',
            'selection_policy' => 'PINNED',
        ]]];
        return [$capture, $input, [['media_id' => $mediaId, 'attachment_id' => 576, 'attachment_readback_status' => 'verified']]];
    }

    private function verifier(): StagingAcceptanceScopeVerifier
    {
        return new StagingAcceptanceScopeVerifier(static fn (): string => 'staging', 'test-secret', static fn (): bool => true, can: static fn (): bool => true, videos: new class implements VideoRepository {
            public function findByCanonicalId(string $id): ?Video { return new Video($id, 'youtube', 'dQw4w9WgXcQ', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', revision: 5); }
            public function findByExternalReference(string $platform, string $externalId): ?Video { return null; }
            public function create(Video $video): Video { return $video; }
            public function update(Video $video, int $expectedRevision): Video { return $video; }
            public function list(bool $includeRetired = false): array { return []; }
        });
    }

    /** @param array<string,mixed> $input @param array<string,mixed> $packet @return array<string,mixed> */
    private function bindingRequest(CaptureRecord $capture, array $input, array $packet): array
    {
        $binding = $input['media_bindings'][0];
        return ['capture_id' => $capture->captureId, 'capture_fingerprint' => $capture->requestFingerprint, 'payload_fingerprint' => $packet['payload_fingerprint'] ?? '', 'operation' => 'representative_bind', 'media' => ['id' => $binding['media_ref']['media_id']], 'target' => $binding['target'], 'role' => $binding['role'], 'selection_source' => $binding['selection_source'], 'selection_policy' => $binding['selection_policy'], 'staging_acceptance' => $packet];
    }
}
