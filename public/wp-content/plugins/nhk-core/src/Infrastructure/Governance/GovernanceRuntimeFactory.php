<?php
declare(strict_types=1);

namespace NHK\Core\Infrastructure\Governance;

use NHK\Core\Application\Authority\{AuthorityService, SemanticMergeService};
use NHK\Core\Application\Collector\CollectorFacetMaintenanceExecutor;
use NHK\Core\Application\Governance\{AuthorityProposalExecutor, CanonicalApplyReadBackVerifier, ControlledApplyService, GovernanceAutomationPolicyRegistry, GovernanceAutomationPolicyResolver, GovernanceAutomationTypeRegistry, GovernanceService, MediaBindingStagingGuard, OperationScopedStagingGuard, ProposalEligibilityService, StagingAcceptanceScopeVerifier, VideoProposalEligibilityEvaluator, WordPressGovernanceAuthorizer};
use NHK\Core\Application\Graph\{ClassifiedAsPolicy, ClassificationHierarchyPolicy, GraphService};
use NHK\Core\Application\Knowledge\{CanonicalDependencyValidator, KnowledgeService};
use NHK\Core\Application\Media\{ArticleMediaSubjectReverseReconciliation, MediaBindingService, MediaIngestGateway, MediaOwnerCapabilityRegistry, MediaService, MediaTargetNormalizer};
use NHK\Core\Application\Video\{HistoricalVideoRelationEvidenceReconciliation, VideoCompletenessPolicy, VideoService};
use NHK\Core\Application\Semantic\{CanonicalAuthoritySubjectResolver, SubjectResolutionService};
use NHK\Core\Contracts\Governance\ProposalRepository;
use NHK\Core\Domain\Authority\{CanonicalEntityTypeCatalog, EntityTypeRegistry};
use NHK\Core\Domain\Graph\{EndpointTypeRegistry, NodeReference, PredicateRegistry};
use NHK\Core\Domain\Governance\DependencyGraph;
use NHK\Core\Infrastructure\Authority\{WpdbAuthorityRepository, WpdbSemanticMergeReceiptRepository};
use NHK\Core\Infrastructure\Database\WpdbTransactionManager;
use NHK\Core\Infrastructure\Graph\{CoreEndpointResolverRegistrar, SemanticMergeGraphAdapter, WpdbAuditSink as GraphAuditSink, WpdbGraphRepository, WpdbGraphRelationContextRepository};
use NHK\Core\Infrastructure\Governance\WpdbAuditSink as GovernanceAuditSink;
use NHK\Core\Infrastructure\Knowledge\{WpdbEvidenceRepository, WpdbKnowledgeRepository, WpdbSourceRepository};
use NHK\Core\Infrastructure\Media\{WpdbArticleMediaBlueprintRepository, WpdbMediaAssetRepository, WpdbMediaRepository, WpdbMediaUsageRepository, WordPressAttachmentUrlResolver, WordPressMediaAttachmentBridge};
use NHK\Core\Infrastructure\Video\WpdbVideoRepository;
use NHK\Core\Infrastructure\Capture\WpdbCaptureRepository;
use NHK\Core\Application\PublicIdentity\PublicIdentityService;
use NHK\Core\Infrastructure\PublicIdentity\WpdbPublicIdentityRepository;

final class GovernanceRuntimeFactory
{
    public static function fromWordPress(object $wpdb, ?WordPressMediaAttachmentBridge $sharedAttachmentBridge = null): GovernanceRuntime
    {
        $types = new EntityTypeRegistry();
        CanonicalEntityTypeCatalog::registerInto($types);
        $authority = new WpdbAuthorityRepository($wpdb);
        $media = new WpdbMediaRepository($wpdb);
        $assets = new WpdbMediaAssetRepository($wpdb);
        $usages = new WpdbMediaUsageRepository($wpdb);
        $videos = new WpdbVideoRepository($wpdb);
        $claims = new WpdbKnowledgeRepository($wpdb);
        $sources = new WpdbSourceRepository($wpdb);
        $evidence = new WpdbEvidenceRepository($wpdb);
        $endpoints = new EndpointTypeRegistry();
        CoreEndpointResolverRegistrar::register($endpoints, $types, $authority, $media, $videos, $claims, $sources, $evidence);
        $mediaCapabilities = MediaOwnerCapabilityRegistry::fromEndpointRegistry($endpoints);
        $mediaTargetResolver = static function (string $type, array $reference) use ($endpoints): array {
            $id = trim((string) ($reference['id'] ?? ''));
            if (!\NHK\Core\Shared\Uuid\UuidCodec::isValid($id)) return ['active' => false];
            try {
                $resolver = $endpoints->resolver($type);
                $normalized = $resolver->normalize(new NodeReference($type, $id));
                return ['canonical_id' => $normalized->endpoint_key, 'active' => $resolver->exists($normalized)];
            } catch (\Throwable) {
                return ['active' => false];
            }
        };
        $mediaAttachmentUrlResolver = new WordPressAttachmentUrlResolver(
            $wpdb,
            array_values(array_filter(array_unique(array_map(
                static function (string $url): string {
                    $parts = parse_url($url);
                    if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || trim((string) ($parts['host'] ?? '')) === '') return '';
                    return 'https://' . strtolower((string) $parts['host']) . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
                },
                array_values(array_filter([
                    function_exists('site_url') ? (string) site_url() : '',
                    function_exists('home_url') ? (string) home_url() : '',
                ])),
            )))),
        );
        $graphRepository = new WpdbGraphRepository($wpdb);
        $predicates = new PredicateRegistry();
        $classifiedAsPolicy = new ClassifiedAsPolicy();
        $graphService = new GraphService($graphRepository, $endpoints, $predicates, new GraphAuditSink(), new ClassificationHierarchyPolicy($authority, $graphRepository), $classifiedAsPolicy);
        $proposalRepository = new WpdbProposalRepository($wpdb);
        $captureRepository = new WpdbCaptureRepository($wpdb);
        $governanceAudit = new GovernanceAuditSink($wpdb);
        $transactionManager = new WpdbTransactionManager($wpdb);
        $governance = new GovernanceService($proposalRepository, $governanceAudit, $transactionManager, new WordPressGovernanceAuthorizer());
        $targetActive = static function (string $type, string $id) use ($authority, $types, $media, $videos, $claims, $sources, $evidence): bool {
            $record = $types->has($type) ? $authority->findByCanonicalId($id) : match ($type) {
                'media' => $media->findByCanonicalId($id), 'video' => $videos->findByCanonicalId($id), 'knowledge' => $claims->findByCanonicalId($id), 'source' => $sources->findByCanonicalId($id), 'evidence' => $evidence->findByCanonicalId($id), default => null,
            };
            if ($record === null) return false;
            return method_exists($record, 'active') ? (bool) $record->active() : (bool) ($record->active ?? false);
        };
        $eligibility = new ProposalEligibilityService($proposalRepository, new DependencyGraph(new WpdbDependencyRepository($wpdb)), new WpdbEligibilityReader($authority, $proposalRepository, $graphRepository, $media, $videos, $claims, $sources, $evidence), new VideoProposalEligibilityEvaluator($videos, $endpoints, new PredicateRegistry(), new CanonicalDependencyValidator($claims, $sources, $evidence), new SubjectResolutionService(new CanonicalAuthoritySubjectResolver($authority, $types)), $targetActive), $classifiedAsPolicy, $usages);
        $authorityService = new AuthorityService($authority, $types, new \NHK\Core\Infrastructure\Authority\WpdbAuditSink($governanceAudit));
        $mediaService = new MediaService($media, $assets, $usages);
        $attachmentBridge = $sharedAttachmentBridge ?? new WordPressMediaAttachmentBridge($wpdb, $mediaService, $media, $assets);
        $merge = new SemanticMergeService($authority, [new SemanticMergeGraphAdapter($graphService)], static function (string $event, object $receipt) use ($governanceAudit): void {
            $governanceAudit->recordEvent($event, 'semantic_merge', (string) ($receipt->idempotencyKey ?? ''), null, $receipt->toArray());
        }, new WpdbSemanticMergeReceiptRepository($wpdb));
        $dependencyValidator = new CanonicalDependencyValidator($claims, $sources, $evidence);
        $videoCompleteness = new \NHK\Core\Application\Video\VideoCompletenessReconciliationService($videos, $graphService, $dependencyValidator, new VideoCompletenessPolicy());
        $wpPostResolver = $endpoints->resolver('wp_post');
        $articleMediaSubjectBinding = new ArticleMediaSubjectReverseReconciliation(
            $graphService,
            $authority,
            new WpdbArticleMediaBlueprintRepository($wpdb),
            static function (NodeReference $reference) use ($wpPostResolver): ?int {
                return $wpPostResolver instanceof \NHK\Core\Contracts\Graph\EndpointRevisionReader ? $wpPostResolver->revision($reference) : null;
            },
        );
        $canonicalReadBack = new CanonicalApplyReadBackVerifier(static function (string $entityType, string $id) use ($authority, $media, $videos, $claims, $sources, $evidence, $graphRepository, $wpdb): ?array {
            $record = match ($entityType) {
                'knowledge' => $claims->findByCanonicalId($id),
                'source' => $sources->findByCanonicalId($id),
                'evidence' => $evidence->findByCanonicalId($id),
                'video' => $videos->findByCanonicalId($id),
                'media' => $media->findByCanonicalId($id),
                'relation' => $graphRepository->findByUuid($id),
                'wp_post' => (function () use ($id, $wpdb): ?object {
                    if (!preg_match('/^[1-9][0-9]*:([1-9][0-9]*)$/', $id, $match)) return null;
                    $post = function_exists('get_post') ? get_post((int) $match[1]) : null;
                    if (!is_object($post)) return null;
                    $blueprints = (new WpdbArticleMediaBlueprintRepository($wpdb))->listByPost((int) $match[1]);
                    $bindings = [];
                    foreach ($blueprints as $blueprint) {
                        if (is_array($blueprint->subjectContext['subject_binding'] ?? null)) {
                            $bindings[] = ['post_id' => $blueprint->postId, 'slot' => $blueprint->slot, 'binding_revision' => $blueprint->revision, 'subject_binding' => $blueprint->subjectContext['subject_binding']];
                        }
                    }
                    return (object) ['canonicalId' => $id, 'revision' => max(1, (int) (strtotime((string) ($post->post_modified_gmt ?? '')) ?: 1)), 'active' => (string) ($post->post_status ?? '') !== 'trash', 'article_media_subject_bindings' => $bindings];
                })(),
                default => $authority->findByCanonicalId($id),
            };
            if ($record === null) return null;
            $actualType = property_exists($record, 'entityType') ? (string) $record->entityType : $entityType;
            $active = method_exists($record, 'active') ? (bool) $record->active() : (bool) ($record->active ?? (method_exists($record, 'isActive') ? $record->isActive() : false));
            $canonicalId = (string) ($record->canonicalId ?? $record->edge_uuid ?? '');
            return ['entity_type' => $actualType, 'canonical_id' => $canonicalId, 'active' => $active, 'revision' => (int) ($record->revision ?? 0), 'snapshot' => get_object_vars($record)];
        });
        $knowledgeService = new KnowledgeService($claims, $sources, $evidence);
        $historicalEvidence = new HistoricalVideoRelationEvidenceReconciliation($knowledgeService, $claims, $sources, $evidence, $proposalRepository);
        $collectorBranchReader = static function (string $classificationId) use ($authority, $claims, $graphService): array {
            $classification = $authority->findByCanonicalId($classificationId);
            if (!$classification instanceof \NHK\Core\Domain\Authority\AuthorityEntity || $classification->entityType !== 'classification' || !$classification->active()) return ['status' => 'unavailable', 'reason' => 'CLASSIFICATION_NOT_AVAILABLE'];
            $items = []; $after = 0;
            try {
                do {
                    $page = $graphService->findIncoming(new \NHK\Core\Domain\Graph\NodeReference('classification', $classificationId), 'about', $after, 200, false, 'knowledge');
                    foreach ((array) ($page['items'] ?? []) as $edge) {
                        if (!$edge instanceof \NHK\Core\Domain\Graph\GraphEdge || !$edge->isActive()) continue;
                        $claim = $claims->findByCanonicalId($edge->source->reference->endpoint_key);
                        if ($claim !== null && $claim->active && $claim->isPublic()) $items[$claim->canonicalId] = $claim;
                    }
                    $next = $page['next_cursor'] ?? null;
                    if ($next === null) break;
                    if (!is_int($next) || $next <= $after) return ['status' => 'unavailable', 'reason' => 'BRANCH_KNOWLEDGE_CURSOR_INVALID'];
                    $after = $next;
                } while (true);
            } catch (\Throwable) { return ['status' => 'unavailable', 'reason' => 'BRANCH_KNOWLEDGE_UNAVAILABLE']; }
            return ['status' => 'available', 'claims' => array_values($items), 'classification_revision' => $classification->revision];
        };
        $collectorExecutor = new CollectorFacetMaintenanceExecutor($knowledgeService, $collectorBranchReader);
        $environment = static function (): string { return defined('WP_ENVIRONMENT_TYPE') ? strtolower((string) constant('WP_ENVIRONMENT_TYPE')) : (function_exists('wp_get_environment_type') ? strtolower((string) wp_get_environment_type()) : strtolower((string) (getenv('WP_ENVIRONMENT_TYPE') ?: 'unknown'))); };
        $scopeSecret = defined('NHK_STAGING_ACCEPTANCE_SCOPE_SECRET') ? (string) constant('NHK_STAGING_ACCEPTANCE_SCOPE_SECRET') : (string) (getenv('NHK_STAGING_ACCEPTANCE_SCOPE_SECRET') ?: '');
        $stagingScopeVerifier = new StagingAcceptanceScopeVerifier(
            $environment,
            $scopeSecret,
            static function (array $scope, \NHK\Core\Domain\Capture\CaptureRecord $capture, array $input, array $assets): bool {
                return function_exists('apply_filters') && (bool) apply_filters('nhk_v3_staging_acceptance_admission', false, $scope, $capture, $input, $assets);
            },
            can: static fn (string $capability): bool => function_exists('current_user_can') && current_user_can($capability),
            videos: $videos,
            targetNormalizer: new MediaTargetNormalizer($endpoints, $types, $authority),
        );
        $authorityScopeResolver = static function (\NHK\Core\Domain\Governance\Proposal $proposal) use ($captureRepository, $stagingScopeVerifier): ?array {
            $authorityTypes = ['brand', 'model', 'variant', 'movement', 'music', 'component', 'classification', 'specimen', 'product'];
            if (!in_array($proposal->entityType, $authorityTypes, true)) return null;
            $audit = is_array($proposal->payload['project_build_audit'] ?? null) ? $proposal->payload['project_build_audit'] : [];
            $captureId = trim((string) ($audit['capture_id'] ?? $proposal->payload['capture_id'] ?? ''));
            if ($captureId === '' || !\NHK\Core\Shared\Uuid\UuidCodec::isValid($captureId)) throw new \RuntimeException('GOVERNED_CANDIDATE_BINDING_REQUIRED');
            $capture = $captureRepository->findById($captureId);
            if (!$capture instanceof \NHK\Core\Domain\Capture\CaptureRecord) throw new \RuntimeException('PERSISTED_CAPTURE_NOT_FOUND');
            $binding = (new \NHK\Core\Application\Governance\AuthorityProposalCandidateBindingResolver())->resolve($proposal, $capture);
            $plan = is_array($capture->context['authority_plan'] ?? null) ? $capture->context['authority_plan'] : [];
            $planFingerprint = trim((string) ($audit['plan_fingerprint'] ?? $plan['plan_fingerprint'] ?? ''));
            if (!preg_match('/^[a-f0-9]{64}$/i', $planFingerprint)) throw new \RuntimeException('STAGING_PLAN_SCOPE_MISMATCH');
            $plan['plan_fingerprint'] = $planFingerprint;
            return $stagingScopeVerifier->issueForAuthorityPlan($capture, $plan, [$binding['candidate_id']]);
        };
        $semanticDependencyScopeResolver = static function (\NHK\Core\Domain\Governance\Proposal $proposal) use ($captureRepository, $stagingScopeVerifier): ?array {
            if (!in_array($proposal->entityType, ['source', 'knowledge', 'evidence'], true)) return null;
            $captureId = trim((string) ($proposal->payload['capture_id'] ?? ''));
            if ($captureId === '' || !\NHK\Core\Shared\Uuid\UuidCodec::isValid($captureId)) throw new \RuntimeException('STAGING_CAPTURE_REQUIRED');
            $capture = $captureRepository->findById($captureId);
            if (!$capture instanceof \NHK\Core\Domain\Capture\CaptureRecord) throw new \RuntimeException('STAGING_CAPTURE_NOT_FOUND');
            $plan = [
                'entity_type' => $proposal->entityType,
                'operation' => $proposal->operation,
                'subject_id' => $proposal->subjectId,
                'target_uuid' => $proposal->targetUuid,
                'expected_revision' => $proposal->expectedRevision,
                'idempotency_key' => $proposal->idempotencyKey,
                'payload' => $proposal->payload,
            ];
            return $stagingScopeVerifier->issueForCaptureDependencyPlan($capture, $plan);
        };
        $stagingScopeResolver = static function (\NHK\Core\Domain\Governance\Proposal $proposal) use ($authorityScopeResolver, $semanticDependencyScopeResolver): ?array {
            return $authorityScopeResolver($proposal) ?? $semanticDependencyScopeResolver($proposal);
        };
        // The staging resolver must not run before production admission.
        if ($environment() === 'staging') {
            $eligibility->setStagingScopeVerifier(static function (\NHK\Core\Domain\Governance\Proposal $proposal) use ($stagingScopeVerifier, $environment, $stagingScopeResolver): bool|string {
                if (strtolower(trim($environment())) !== 'staging') return true;
                $scope = $proposal->payload['staging_acceptance'] ?? null;
                if (!is_array($scope)) {
                    try { $scope = $stagingScopeResolver($proposal); }
                    catch (\Throwable $error) { return trim($error->getMessage()) ?: 'STAGING_SCOPE_REQUIRED'; }
                }
                return is_array($scope) ? ($stagingScopeVerifier->proposalFailureReason($scope, $proposal) ?? true) : 'STAGING_SCOPE_REQUIRED';
            });
            $eligibility->setStagingScopeResolver($stagingScopeResolver);
            $eligibility->setStagingScopeDiagnosticProvider([$stagingScopeVerifier, 'proposalDescriptorDiagnostic']);
        }
        $mediaBinding = new MediaBindingService($media, $assets, $usages, $authority, $types, new \NHK\Core\Infrastructure\Media\WpdbMediaBindingOperationRepository($wpdb), stagingGuard: new MediaBindingStagingGuard($environment, [$stagingScopeVerifier, 'verifyBindingRequest'], static fn (string $capability): bool => function_exists('current_user_can') && current_user_can($capability), targetNormalizer: new MediaTargetNormalizer($endpoints, $types, $authority)), capabilities: $mediaCapabilities, targetResolver: $mediaTargetResolver, targetNormalizer: new MediaTargetNormalizer($endpoints, $types, $authority), attachmentUrlResolver: $mediaAttachmentUrlResolver);
        $stagingGuard = new OperationScopedStagingGuard(
            $environment,
            static fn (string $capability): bool => function_exists('current_user_can') && current_user_can($capability),
            scopeVerifier: [$stagingScopeVerifier, 'proposalFailureReason'],
            scopeResolver: $stagingScopeResolver,
        );
        $controlledApply = new ControlledApplyService(
            $proposalRepository,
            $applyAttempts = new WpdbApplyAttemptRepository($wpdb),
            $transactionManager,
            new AuthorityProposalExecutor($authorityService, $graphService, $mediaService, new VideoService($videos), $knowledgeService, new MediaIngestGateway($mediaService, $attachmentBridge), $merge, dependencies: $dependencyValidator, completeness: new VideoCompletenessPolicy(), relationProposals: $proposalRepository, historicalEvidence: $historicalEvidence, collectorFacetExecutor: $collectorExecutor, videoCompletenessReconciliation: $videoCompleteness, classifiedAs: $classifiedAsPolicy, mediaBinding: $mediaBinding, mediaProjection: $attachmentBridge, articleMediaSubjectBinding: $articleMediaSubjectBinding, relationContexts: new WpdbGraphRelationContextRepository($wpdb)),
            $governanceAudit,
            $eligibility,
            new NoOpApplyExecutionHook(),
            new WordPressGovernanceAuthorizer(),
            $canonicalReadBack,
            $stagingGuard,
        );

        $automationTypes = GovernanceAutomationTypeRegistry::all($types);
        $reconciliationPolicies = new GovernanceAutomationPolicyResolver($automationTypes, new WpOptionAutomationPolicyStorage($automationTypes, registeredKeys: GovernanceAutomationPolicyRegistry::keys($automationTypes)));
        $publicIdentityRepository = new WpdbPublicIdentityRepository($wpdb);
        $publicIdentityService = new PublicIdentityService($publicIdentityRepository, static fn (string $slug): bool => false);
        $videoReconciliation = new \NHK\Core\Application\Video\VideoProposalReconciliationService(
            $proposalRepository,
            new \NHK\Core\Application\Governance\CanonicalGovernedLifecycleAdapter($governance, $eligibility),
            $governance,
            $eligibility,
            static fn (string $id): array => $controlledApply->apply($id),
            $videos,
            $sources,
            $claims,
            $evidence,
            new \NHK\Core\Application\Capture\CaptureVideoProvenancePlanner(),
            new SubjectResolutionService(new CanonicalAuthoritySubjectResolver($authority, $types)),
            $reconciliationPolicies,
            static fn (string $capability): bool => !function_exists('current_user_can') || current_user_can($capability),
            static fn (): string => function_exists('get_current_user_id') ? (string) get_current_user_id() : 'video-reconciler',
            null,
            $publicIdentityService,
            $publicIdentityRepository,
            static function (string $proposalId) use ($applyAttempts): bool { return $applyAttempts->findSuccessful($proposalId) !== null; },
        );

        return new GovernanceRuntime($proposalRepository, $governance, $eligibility, $controlledApply, $videoReconciliation, $automationTypes, $mediaBinding, $stagingScopeVerifier, $articleMediaSubjectBinding);
    }
}
