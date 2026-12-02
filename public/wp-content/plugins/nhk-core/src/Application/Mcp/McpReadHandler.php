<?php
declare(strict_types=1);

namespace NHK\Core\Application\Mcp;

use NHK\Core\Application\Article\ArticleReviewFreshness;
use NHK\Core\Contracts\Authority\AuthorityRepository;
use NHK\Core\Contracts\Capture\CaptureRepository;
use NHK\Core\Contracts\Knowledge\{EvidenceRepository, KnowledgeRepository, SourceRepository};
use NHK\Core\Contracts\Media\{MediaAssetRepository, MediaBindingOperationRepository, MediaRepository, MediaUsageRepository};
use NHK\Core\Contracts\Video\VideoRepository;
use NHK\Core\Domain\Authority\{AuthorityEntity, EntityTypeRegistry};
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Knowledge\{Evidence, KnowledgeClaim};
use NHK\Core\Domain\Media\{Media, MediaAsset, MediaUsage};
use NHK\Core\Domain\Video\Video;
use NHK\Core\Shared\Migration\MigrationStatus;
use NHK\Core\Shared\Uuid\UuidCodec;
use NHK\Core\Application\Media\PublicMediaAssetDelivery;
use NHK\Core\Application\Video\VideoSearchDocument;
use NHK\Core\Application\Graph\SemanticNeighborhoodQuery;
use NHK\Core\Domain\Graph\NodeReference;
use NHK\Core\Contracts\Media\WordPressMediaAttachmentIngestor;
use NHK\Core\Application\Inventory\{CanonicalInventoryService, GraphInventoryService};
use NHK\Core\Application\Graph\RelationBackfillService;
use NHK\Core\Application\Presentation\LatestFirstOrder;
use NHK\Core\Application\Capture\{CaptureCurrentOutcomeReducer, CapturePhaseReceiptReducer};
use NHK\Core\Application\Graph\RelationshipReadService;
use NHK\Core\Application\Governance\ProposalDiscoveryService;
use NHK\Core\Application\Knowledge\PublicResearchSourceDisplayPolicy;

final class McpReadHandler
{
    public function __construct(
        private AuthorityRepository $authority,
        private EntityTypeRegistry $types,
        private MediaRepository $media,
        private MediaAssetRepository $assets,
        private MediaUsageRepository $usages,
        private VideoRepository $videos,
        private KnowledgeRepository $claims,
        private EvidenceRepository $evidence,
        private ?MigrationStatus $status = null,
        private ?SourceRepository $sources = null,
        private ?PublicMediaAssetDelivery $delivery = null,
        private ?McpSemanticContextResolver $resolver = null,
        private ?WordPressMediaAttachmentIngestor $wordpressAttachments = null,
        private ?SemanticNeighborhoodQuery $neighborhood = null,
        private ?CanonicalInventoryService $canonicalInventory = null,
        private ?GraphInventoryService $graphInventory = null,
        private ?RelationBackfillService $relationBackfill = null,
        private ?MediaBindingOperationRepository $mediaBindingOperations = null,
        private ?CaptureRepository $captures = null,
        private ?RelationshipReadService $relationships = null,
        private ?ProposalDiscoveryService $proposalDiscovery = null,
        private ?PublicResearchSourceDisplayPolicy $sourceDisplayPolicy = null,
        private $mixedPublicEntityReadback = null,
        private $mixedDictionaryReadback = null,
        private $mixedFrontendReadback = null,
    ) { $this->delivery ??= PublicMediaAssetDelivery::fromEnvironment($assets, $media); $this->sourceDisplayPolicy ??= new PublicResearchSourceDisplayPolicy(); }

    public function proposalDiscover(array $input): array
    {
        if ($this->proposalDiscovery === null) return ['status' => 'unavailable', 'items' => [], 'count' => 0, 'limit' => 0];
        return $this->proposalDiscovery->discover($input);
    }

    public function entityGet(string $type, string $id): ?array
    {
        if (!$this->types->has($type) || !$this->ready('authority') || !UuidCodec::isValid($id)) return null;
        $entity = $this->authority->findByCanonicalId($id);
        return $entity && $entity->entityType === $type && $entity->active() ? $this->entity($entity) : null;
    }

    public function mediaGet(string $id): ?array
    {
        if (!$this->ready('media') || !UuidCodec::isValid($id)) return null;
        $media = $this->media->findByCanonicalId($id);
        if (!$media || !$media->active || $media->readiness !== 'ready') return null;
        $assets = array_values(array_filter($this->assets->listByMediaId($id), fn (MediaAsset $asset): bool => $asset->visibility === 'PUBLIC' && ($this->delivery === null || $this->delivery->resolve($asset->assetId) !== null)));
        $usages = array_values(array_filter($this->usages->listByMediaId($id), static fn (MediaUsage $usage): bool => $usage->activeSlot !== 'retired'));
        return ['id' => $media->canonicalId, 'stable_key' => $media->stableKey, 'name' => $media->canonicalName, 'assets' => array_map($this->publicAsset(...), $assets), 'usages' => array_map($this->publicUsage(...), $usages)];
    }

    /** Read-only operator projection of one Capture; request secrets remain private. */
    public function captureGet(string $id): array
    {
        if (!UuidCodec::isValid($id)) throw new \InvalidArgumentException('Capture id must be a canonical UUID.');
        if ($this->captures === null) return ['status' => 'unavailable', 'reason' => 'CAPTURE_READBACK_UNAVAILABLE', 'capture_id' => $id];
        $capture = $this->captures->findById($id);
        if ($capture === null) return ['status' => 'not_found', 'reason' => 'CAPTURE_NOT_FOUND', 'capture_id' => $id, 'retry' => ['eligible' => false, 'reason' => 'CAPTURE_NOT_FOUND']];
        $context = $capture->context;
        $diagnostics = $capture->diagnostics;
        $packet = is_array($context['subject_resolution_packet'] ?? null)
            ? $context['subject_resolution_packet']
            : (is_array($diagnostics['subject_resolution_packet'] ?? null) ? $diagnostics['subject_resolution_packet'] : null);
        $completion = is_array($diagnostics['completion'] ?? null) ? $diagnostics['completion'] : [];
        $completion = $this->reconcileCurrentCaptureCompletion($capture, $completion);
        $currentDecision = CaptureCurrentOutcomeReducer::currentDecision($capture);
        if (($context['purpose'] ?? '') === 'MIXED' && $capture->articleId === null) {
            $completion = $this->reconcileMixedOwners($capture, $completion, $currentDecision['blockers']);
        } else {
            $completion['blockers'] = $currentDecision['blockers'];
        }
        $preparation = is_array($diagnostics['content_preparation'] ?? null) ? $diagnostics['content_preparation'] : [];
        $review = null;
        if (strtoupper(trim((string) ($preparation['status'] ?? ''))) === 'REVIEW_REQUIRED') {
            $reasons = array_values(array_filter(array_map('strval', (array) ($preparation['review_reasons'] ?? [])), static fn (string $reason): bool => trim($reason) !== ''));
            $subjectReview = array_intersect($reasons, ['PRIMARY_SUBJECT_AMBIGUOUS', 'SUBJECT_CONFLICT_REVIEW_REQUIRED', 'FINAL_SUBJECT_PACKET_INVALID']) !== [];
            $review = [
                'status' => 'REVIEW_REQUIRED',
                'reasons' => $reasons,
                'blockers' => array_values(array_map('strval', (array) ($preparation['blockers'] ?? []))),
                'candidates' => is_array($preparation['candidates'] ?? null) ? array_values($preparation['candidates']) : [],
                'continuation' => [
                    'entrypoint' => 'nhk.capture.ingest',
                    'input' => $subjectReview ? 'subject_reconciliation' : 'capture_continuation',
                ],
            ];
        }
        $articleReview = CapturePhaseReceiptReducer::latest((array) ($capture->phaseReceipts['ARTICLE_PRE_CREATE_REVIEW'] ?? []));
        $articleReviewCode = strtoupper(trim((string) ($articleReview['failure_code'] ?? '')));
        $resolution = is_array($diagnostics['article_resolution'] ?? null) ? $diagnostics['article_resolution'] : [];
        $research = is_array($resolution['research'] ?? null) ? $resolution['research'] : [];
        $overlap = is_array($research['overlap_analysis'] ?? null) ? $research['overlap_analysis'] : (is_array($resolution['overlap'] ?? null) ? $resolution['overlap'] : []);
        if (($articleReview['status'] ?? '') === 'REVIEW_REQUIRED' && $articleReviewCode !== '' && ($overlap['classification'] ?? '') === 'SUBSTANTIAL_OVERLAP') {
            $stale = ArticleReviewFreshness::isReevaluatable($capture, $diagnostics);
            $review = ['status' => 'REVIEW_REQUIRED', 'current' => !$stale, 'freshness' => $stale ? 'STALE_REVIEW_REEVALUATABLE' : 'CURRENT_REVIEW_REQUIRED', 'failure_code' => $articleReviewCode, 'candidates' => array_values((array) ($overlap['candidates'] ?? [])), 'reason' => (string) ($overlap['reason'] ?? 'Current Article overlap requires review.'), 'continuation' => ['entrypoint' => 'nhk.capture.ingest', 'input' => 'capture_continuation']];
        }
        $children = \NHK\Core\Application\Completion\CompletionCoordinator::effectiveChildren(
            array_values(array_filter((array) ($completion['children'] ?? []), 'is_array')),
        );
        $ownersByIdentity = [];
        foreach ($children as $child) {
            $owner = [
                'owner_type' => (string) ($child['owner_type'] ?? ''),
                'owner_id' => (string) ($child['owner_id'] ?? ''),
                'status' => (string) ($child['status'] ?? (($child['complete'] ?? false) === true ? 'COMPLETE' : 'INCOMPLETE')),
            ];
            $identity = strtolower(trim($owner['owner_type'])) . '|' . trim($owner['owner_id']);
            $ownersByIdentity[$identity] = $owner;
        }
        $owners = array_values($ownersByIdentity);
        $media = [];
        foreach ($capture->assets as $asset) {
            if (!is_array($asset)) continue;
            $mediaId = trim((string) ($asset['media_id'] ?? ''));
            if ($mediaId !== '') $media[$mediaId] = ['media_id' => $mediaId, 'attachment_id' => (int) ($asset['attachment_id'] ?? 0), 'status' => (string) ($asset['attachment_readback_status'] ?? '')];
        }
        $videos = [];
        foreach ($capture->assets as $asset) {
            if (!is_array($asset) || ($asset['kind'] ?? '') !== 'video') continue;
            $videoId = trim((string) ($asset['video_id'] ?? $asset['canonical_id'] ?? $asset['video_proposal']['payload']['canonical_id'] ?? ''));
            if ($videoId !== '') $videos[] = ['id' => $videoId, 'status' => (string) ($asset['status'] ?? '')];
        }
        $articleMediaPlan = is_array($diagnostics['media_usage'] ?? null)
            ? $diagnostics['media_usage']
            : (is_array($diagnostics['media_enrichment'] ?? null) ? $diagnostics['media_enrichment'] : []);
        $blogId = function_exists('get_current_blog_id') ? max(1, (int) get_current_blog_id()) : 1;
        $canonicalUsageReadback = $capture->articleId === null ? [] : array_map($this->usage(...), array_values(array_filter(
            $this->usages->listByEndpoint('wp_post', $blogId . ':' . $capture->articleId),
            static fn (MediaUsage $usage): bool => $usage->activeSlot !== 'retired',
        )));
        $contentIntent = is_array($context['content_intent'] ?? null) ? $context['content_intent'] : [];
        return [
            // `status` describes the read result. Keep the persisted Capture
            // lifecycle state separate so PARTIAL/REVIEW_REQUIRED cannot
            // overwrite FOUND and become indistinguishable from transport
            // absence.
            'status' => 'found',
            'capture_id' => $capture->captureId,
            'purpose' => (string) ($context['purpose'] ?? 'EDITORIAL'),
            'intent' => is_array($context['content_intent'] ?? null) ? $context['content_intent'] : null,
            'revision' => $capture->revision, 'stage' => $capture->stage, 'capture_status' => $capture->status,
            'lifecycle_state' => $currentDecision['lifecycle_state'],
            'subject_resolution_packet' => $packet,
            'article' => $capture->articleId === null ? null : ['post_id' => $capture->articleId, 'state' => (string) ($diagnostics['publication']['status'] ?? '')],
            'article_id' => $capture->articleId,
            'post_id' => $capture->articleId,
            'content_intent' => (string) ($contentIntent['intent'] ?? ''),
            'article_media_plan' => $articleMediaPlan,
            'per_media_disposition' => array_values(array_filter((array) ($articleMediaPlan['media_dispositions'] ?? $articleMediaPlan['article_media_dispositions'] ?? []), 'is_array')),
            'canonical_usage_readback' => $canonicalUsageReadback,
            'projection_state' => ['publication' => $diagnostics['publication'] ?? null, 'final_read_back' => $diagnostics['final_read_back'] ?? null],
            'frontend_public_state' => ['public' => $completion['public_state'] ?? null, 'frontend' => $completion['frontend_state'] ?? null],
            'frontend_receipts' => array_values(array_filter(array_map(
                static fn (array $child): ?array => $child['canonical_readback']['frontend_receipt'] ?? null,
                $children,
            ))),
            'video' => array_values(array_unique($videos, SORT_REGULAR)), 'media' => array_values($media),
            'media_bindings' => is_array($context['media_bindings'] ?? null) ? array_values(array_map(static fn (mixed $binding): array => is_array($binding) ? [
                'target' => $binding['target'] ?? null, 'role' => $binding['role'] ?? null, 'selection_source' => $binding['selection_source'] ?? null, 'selection_policy' => $binding['selection_policy'] ?? null,
            ] : [], $context['media_bindings'])) : [],
            'owners' => $owners,
            'review' => $review,
            'blockers' => array_values(array_map('strval', (array) ($completion['blockers'] ?? $diagnostics['blockers'] ?? []))),
            'warnings' => array_values(array_map('strval', (array) ($diagnostics['publication']['warnings'] ?? $diagnostics['warnings'] ?? []))),
            'required_owners' => $completion['required_owners'] ?? [], 'missing_required_owners' => $completion['missing_required_owners'] ?? [],
            'publication' => is_array($diagnostics['publication'] ?? null) ? ['eligible' => ($diagnostics['publication']['eligible'] ?? false) === true, 'status' => (string) ($diagnostics['publication']['status'] ?? ''), 'blockers' => array_values(array_map('strval', (array) ($diagnostics['publication']['blockers'] ?? [])))] : null,
            'enrichment' => ['complete' => ($completion['complete'] ?? false) === true, 'deep_enrichment' => $diagnostics['deep_enrichment']['status'] ?? null, 'missing' => $completion['missing_required_owners'] ?? []],
            'result_packet' => $this->resultPacket($capture, $completion, $diagnostics),
            'supplemental_plan' => $this->supplementalPlanReadback($context),
            'retry' => ['eligible' => $currentDecision['retry']['eligible'], 'reason' => $currentDecision['retry']['reason'], 'capture_id' => $capture->captureId],
        ];
    }

    /** Return only the owner-reviewable current manifest and safe receipt summaries. */
    private function supplementalPlanReadback(array $context): ?array
    {
        $state = $context['universal_supplemental_plan'] ?? null;
        $current = is_array($state) ? ($state['current'] ?? null) : null;
        if (!is_array($current)) return null;
        $projection = array_intersect_key($current, array_flip([
            'status', 'fingerprint', 'manifest', 'capture_revision', 'created_at', 'approved_at',
        ]));
        $history = [];
        foreach ((array) ($state['history'] ?? []) as $entry) {
            if (!is_array($entry)) continue;
            $history[] = array_intersect_key($entry, array_flip(['status', 'fingerprint', 'capture_revision', 'created_at', 'superseded_at']));
        }
        if ($history !== []) $projection['history'] = $history;
        $candidateReceipts = [];
        foreach ((array) ($current['candidate_receipts'] ?? []) as $candidateId => $receipt) {
            if (!is_array($receipt)) continue;
            $item = array_intersect_key($receipt, array_flip(['status', 'reason', 'verified_at']));
            $canonicalReadback = $this->safeSupplementalReadback($receipt['receipt']['canonical_readback'] ?? null);
            if ($canonicalReadback !== []) $item['canonical_readback'] = $canonicalReadback;
            $candidateReceipts[(string) $candidateId] = $item;
        }
        if ($candidateReceipts !== []) $projection['candidate_receipts'] = $candidateReceipts;
        $completion = $current['completion_receipt'] ?? null;
        if (is_array($completion)) {
            $safeCompletion = array_intersect_key($completion, array_flip(['status', 'reason', 'obligation', 'verified_at']));
            $obligations = [];
            foreach ((array) ($completion['obligations'] ?? []) as $key => $receipt) {
                if (!is_array($receipt)) continue;
                $obligations[(string) $key] = array_intersect_key($receipt, array_flip(['status', 'reason', 'verified_at']));
            }
            if ($obligations !== []) $safeCompletion['obligations'] = $obligations;
            $projection['completion_receipt'] = $safeCompletion;
        }
        return $projection;
    }

    /** @return array<string|int,mixed> */
    private function safeSupplementalReadback(mixed $value, int $depth = 0, int &$budget = 128): array
    {
        if (!is_array($value) || $depth > 5 || $budget <= 0) return [];
        $allowed = [
            'status', 'canonical_id', 'owner_type', 'owner_id', 'id', 'revision', 'url', 'public_url', 'route',
            'media_id', 'usage_id', 'video_id', 'claim_id', 'source_id', 'evidence_id', 'entry_id', 'sense_id',
            'relation_uuid', 'edge_id', 'predicate', 'frontend_verified', 'public_eligible', 'readiness', 'public_identity',
        ];
        $safe = [];
        foreach ($value as $key => $item) {
            if ($budget-- <= 0) break;
            if (is_string($key) && !in_array($key, $allowed, true)) continue;
            if (is_array($item)) {
                $nested = $this->safeSupplementalReadback($item, $depth + 1, $budget);
                if ($nested !== []) $safe[$key] = $nested;
            } elseif (is_scalar($item) || $item === null) {
                $safe[$key] = $item;
            }
        }
        return $safe;
    }

    public function mixedCompletionReadback(CaptureRecord $capture): array
    {
        if (($capture->context['purpose'] ?? '') !== 'MIXED' || $capture->articleId !== null) return [];
        return $this->reconcileMixedOwners($capture, (array) ($capture->diagnostics['completion'] ?? []),
            CaptureCurrentOutcomeReducer::currentDecision($capture)['blockers']);
    }

    /**
     * Project exact current owners from a non-Article MIXED Capture. Receipt
     * history provides locators; only canonical owner reads verify them.
     */
    private function reconcileMixedOwners(CaptureRecord $capture, array $completion, array $blockers): array
    {
        $plan = $capture->context['outcome_obligations'] ?? [];
        if (($plan['capture_id'] ?? '') !== $capture->captureId
            || ($plan['request_fingerprint'] ?? '') !== $capture->requestFingerprint) return $completion;

        $children = (array) ($completion['children'] ?? []);
        $required = (array) ($completion['required_owners'] ?? []);
        foreach ((array) ($plan['owner_bindings'] ?? []) as $binding) {
            $type = (string) ($binding['type'] ?? '');
            $key = (string) ($binding['stable_key'] ?? '');
            if (!$this->types->has($type) || $key === '') continue;
            $owner = $this->authority->findByStableKey($type, $key);
            $verified = $owner !== null && $owner->active()
                && (!isset($binding['id']) || $binding['id'] === $owner->canonicalId);
            $ownerId = $verified ? $owner->canonicalId : (string) ($binding['id'] ?? '');
            $required[] = ['owner_type' => $type, 'owner_id' => $ownerId];
            if (!$verified) continue;
            $public = is_callable($this->mixedPublicEntityReadback) ? ($this->mixedPublicEntityReadback)($owner) : null;
            $frontend = $public !== null && is_callable($this->mixedFrontendReadback)
                ? ($this->mixedFrontendReadback)($owner, $public) : null;
            $children[] = [
                'owner_type' => $type, 'owner_id' => $ownerId, 'current_outcome' => true,
                'public_eligible' => $public !== null,
                'frontend_verified' => is_array($frontend),
                'outcome_obligations' => $plan,
                'canonical_readback' => ['canonical_id' => $ownerId, 'revision' => $owner->revision,
                    'frontend_receipt' => is_array($frontend) ? $frontend + ['capture_id' => $capture->captureId, 'capture_revision' => $capture->revision] : null],
            ];
        }
        foreach ((array) ($capture->context['authority_supplemental_plan']['graph_readback'] ?? []) as $receipt) {
            $edge = $receipt['canonical_readback'] ?? [];
            $id = (string) ($edge['edge_uuid'] ?? '');
            if (!UuidCodec::isValid($id)) continue;
            $required[] = ['owner_type' => 'relation', 'owner_id' => $id];
            $current = $this->relationships?->get($id, 'graph')['relationship'] ?? [];
            if ($current !== $edge || ($current['state'] ?? '') !== 'ACTIVE') continue;
            $children[] = [
                'owner_type' => 'relation', 'owner_id' => $id, 'current_outcome' => true,
                'canonical_readback' => ['canonical_id' => $id, 'revision' => $current['revision']],
                'relation_or_usage_state' => 'COMPLETE', 'owner_role' => 'semantic_dependency',
            ];
        }
        // The signed binding holds the original target; the owner still has
        // to confirm the active usage and its deliverable asset.
        $assetIds = array_column($capture->assets, 'media_id');
        foreach ((array) ($capture->context['media_binding_staging_acceptance']['bindings'] ?? []) as $binding) {
            $mediaId = (string) ($binding['media_id'] ?? '');
            if (!in_array($mediaId, $assetIds, true)) continue;
            $required[] = ['owner_type' => 'media', 'owner_id' => $mediaId];
            $target = $binding['target'] ?? [];
            $media = $this->mediaGet($mediaId);
            if (($media['assets'] ?? []) === []) continue;
            foreach ($this->usages->listByEndpoint((string) ($target['type'] ?? ''), (string) ($target['id'] ?? '')) as $usage) {
                if ($usage->mediaId !== $mediaId || $usage->activeSlot !== 'representative') continue;
                $children[] = [
                    'owner_type' => 'media', 'owner_id' => $mediaId, 'current_outcome' => true,
                    'canonical_readback' => ['canonical_id' => $mediaId, 'usage_id' => $usage->usageId],
                    'relation_or_usage_state' => 'COMPLETE', 'owner_role' => 'semantic_dependency',
                ];
                break;
            }
        }
        // A completed media enrichment carries authoritative public receipts
        // in the final read-back. Reconcile those receipts into the operator
        // projection so a stale completion child cannot reintroduce a public
        // eligibility blocker on a later Capture continuation. Frontend is
        // intentionally promoted only when an explicit frontend receipt is
        // present; HTTP/public projection alone is not design acceptance.
        $finalReadback = is_array($capture->diagnostics['final_read_back'] ?? null)
            ? $capture->diagnostics['final_read_back'] : [];
        $publicReceiptIds = [];
        foreach ((array) ($finalReadback['public'] ?? []) as $receipt) {
            if (!is_array($receipt) || strtolower(trim((string) ($receipt['status'] ?? ''))) !== 'verified') continue;
            $ownerId = trim((string) ($receipt['target_id'] ?? $receipt['owner_id'] ?? ''));
            $mediaId = trim((string) ($receipt['media_id'] ?? ''));
            if ($ownerId !== '') $publicReceiptIds[$ownerId] = true;
            if ($mediaId !== '') $publicReceiptIds[$mediaId] = true;
        }
        $frontendReceiptIds = [];
        foreach ((array) ($finalReadback['frontend'] ?? []) as $receipt) {
            if (!is_array($receipt) || strtolower(trim((string) ($receipt['status'] ?? ''))) !== 'verified') continue;
            $ownerId = trim((string) ($receipt['target_id'] ?? $receipt['owner_id'] ?? ''));
            $mediaId = trim((string) ($receipt['media_id'] ?? ''));
            if ($ownerId !== '') $frontendReceiptIds[$ownerId] = true;
            if ($mediaId !== '') $frontendReceiptIds[$mediaId] = true;
        }
        if ($publicReceiptIds !== [] || $frontendReceiptIds !== []) {
            foreach ($children as $index => $child) {
                if (!is_array($child)) continue;
                $ownerId = trim((string) ($child['owner_id'] ?? ''));
                if ($ownerId === '') continue;
                if (isset($publicReceiptIds[$ownerId])) $children[$index]['public_eligible'] = true;
                if (isset($frontendReceiptIds[$ownerId])) $children[$index]['frontend_verified'] = true;
            }
        }
        $supplement = $capture->context['authority_supplemental_plan']['plan'] ?? [];
        foreach (array_merge($supplement['relation_candidates'] ?? [], $supplement['relation_reuse'] ?? []) as $candidate) {
            foreach ((array) ($candidate['evidence_revisions'] ?? []) as $id => $revision) {
                $required[] = ['owner_type' => 'evidence', 'owner_id' => $id];
                $citation = $this->evidence->findByCanonicalId($id);
                if ($citation === null || !$citation->active || $citation->revision !== $revision) continue;
                $required[] = ['owner_type' => 'knowledge', 'owner_id' => $citation->claimId];
                $claim = $this->claims->findByCanonicalId($citation->claimId);
                if ($claim === null || !$claim->active) continue;
                $children[] = [
                    'owner_type' => 'evidence', 'owner_id' => $id, 'current_outcome' => true,
                    'canonical_readback' => ['canonical_id' => $id, 'revision' => $citation->revision],
                    'owner_role' => 'semantic_dependency',
                ];
                $children[] = [
                    'owner_type' => 'knowledge', 'owner_id' => $claim->canonicalId, 'current_outcome' => true,
                    'canonical_readback' => ['canonical_id' => $claim->canonicalId],
                    'owner_role' => 'semantic_dependency',
                ];
            }
        }
        $lexical = $capture->diagnostics['dictionary_owner_apply']['canonical_readback'] ?? [];
        $senseId = (string) ($lexical['sense']['sense_id'] ?? '');
        if (UuidCodec::isValid($senseId)) {
            $required[] = ['owner_type' => 'dictionary', 'owner_id' => $senseId];
            $term = (string) ($lexical['entry']['preferred_form'] ?? '');
            $specimenIds = array_column(array_filter($required, static fn (array $owner): bool => $owner['owner_type'] === 'specimen'), 'owner_id');
            $row = is_callable($this->mixedDictionaryReadback) ? ($this->mixedDictionaryReadback)($term, $senseId, $specimenIds) : null;
            if (is_array($row)) {
                $children[] = [
                    'owner_type' => 'dictionary', 'owner_id' => $senseId, 'current_outcome' => true,
                    'canonical_readback' => ['canonical_id' => $senseId, 'destination_id' => $row['destination_id']],
                    'owner_role' => 'semantic_dependency',
                ];
            }
        }
        foreach ((array) ($plan['owner_types'] ?? []) as $type) {
            if (!in_array($type, array_column($required, 'owner_type'), true)) {
                $required[] = ['owner_type' => $type, 'owner_id' => ''];
            }
        }
        $required = array_values(array_unique($required, SORT_REGULAR));
        // Owner and surface blockers are recomputed from current evidence.
        // Other blockers (including unresolved Governance) remain in force.
        $blockers = array_values(array_diff($blockers, [
            'REQUIRED_OWNER_READBACK_UNVERIFIED',
            'PUBLIC_ELIGIBILITY_NOT_VERIFIED',
            'FRONTEND_READBACK_NOT_VERIFIED',
        ]));
        $aggregate = (new \NHK\Core\Application\Completion\CompletionCoordinator())->aggregateCapture(
            $capture->captureId,
            $children,
            ['required_owners' => $required, 'blockers' => $blockers, 'outcome_obligations' => $plan],
        );
        // Preserve the distinction between a verified public receipt and a
        // still-pending frontend receipt in the aggregate surface state. The
        // canonical final read-back is authoritative for public eligibility;
        // design acceptance remains blocked until an explicit frontend
        // receipt is recorded.
        if ($publicReceiptIds !== []) {
            $aggregate['blockers'] = array_values(array_diff((array) ($aggregate['blockers'] ?? []), ['PUBLIC_ELIGIBILITY_NOT_VERIFIED']));
            $aggregate['public_state'] = 'READY';
        }
        if ($frontendReceiptIds !== []) {
            $aggregate['blockers'] = array_values(array_diff((array) ($aggregate['blockers'] ?? []), ['FRONTEND_READBACK_NOT_VERIFIED']));
            $aggregate['frontend_state'] = 'VERIFIED';
        }
        $aggregate['complete'] = ($aggregate['canonical_state'] ?? '') === 'COMPLETE'
            && ($aggregate['missing_required_owners'] ?? []) === []
            && ($aggregate['blockers'] ?? []) === []
            && array_reduce((array) ($aggregate['children'] ?? []), static fn (bool $ok, array $child): bool => $ok && ($child['complete'] ?? false) === true, true);
        $aggregate['status'] = ($aggregate['complete'] ?? false) === true ? 'COMPLETE' : ($aggregate['status'] ?? 'PARTIAL');
        return $aggregate;
    }

    /**
     * Rebuild the read projection from current canonical owner/usage state.
     * Persisted phase receipts remain audit history; they are not a source of
     * truth for an Article or its MediaUsage after a later owner update.
     *
     * @param array<string,mixed> $completion
     * @return array<string,mixed>
     */
    private function reconcileCurrentCaptureCompletion(\NHK\Core\Domain\Capture\CaptureRecord $capture, array $completion): array
    {
        $intent = strtoupper(trim((string) (($capture->context['content_intent']['intent'] ?? ''))));
        $articleId = $capture->articleId;
        if ($articleId === null || !in_array($intent, ['IMAGE_ARTICLE', 'TEXT_ARTICLE'], true)) return $completion;

        $children = \NHK\Core\Application\Completion\CompletionCoordinator::effectiveChildren(
            array_values(array_filter((array) ($completion['children'] ?? []), 'is_array')),
        );
        $blogId = function_exists('get_current_blog_id') ? max(1, (int) get_current_blog_id()) : 1;
        $postKey = $blogId . ':' . $articleId;
        $currentUsages = array_values(array_filter(
            $this->usages->listByEndpoint('wp_post', $postKey),
            static fn (\NHK\Core\Domain\Media\MediaUsage $usage): bool => $usage->activeSlot !== 'retired',
        ));
        $hasEmptyPostOwner = false;
        foreach ((array) ($completion['required_owners'] ?? []) as $required) {
            if (is_array($required) && strtolower(trim((string) ($required['owner_type'] ?? $required['type'] ?? ''))) === 'wp_post' && trim((string) ($required['owner_id'] ?? $required['id'] ?? '')) === '') {
                $hasEmptyPostOwner = true;
                break;
            }
        }
        $activeMediaIds = [];
        $activeRoles = [];
        foreach ($currentUsages as $usage) {
            $activeMediaIds[$usage->mediaId] = true;
            $activeRoles[$usage->role] = true;
        }
        $captureMediaIds = [];
        foreach ($capture->assets as $asset) {
            if (!is_array($asset)) continue;
            $mediaId = trim((string) ($asset['media_id'] ?? ''));
            if ($mediaId !== '') $captureMediaIds[$mediaId] = true;
        }
        $mediaUsageComplete = $this->captureMediaUsageComplete($captureMediaIds, $activeMediaIds, diagnostics: $capture->diagnostics);

        $requiredOwners = [];
        foreach ((array) ($completion['required_owners'] ?? []) as $required) {
            if (!is_array($required)) continue;
            $type = strtolower(trim((string) ($required['owner_type'] ?? $required['type'] ?? '')));
            if ($type === '') continue;
            $id = trim((string) ($required['owner_id'] ?? $required['id'] ?? ''));
            if ($type === 'wp_post') $id = (string) $articleId;
            $requiredOwners[] = ['owner_type' => $type, 'owner_id' => $id];
        }
        if (!array_filter($requiredOwners, static fn (array $owner): bool => $owner['owner_type'] === 'wp_post')) {
            $requiredOwners[] = ['owner_type' => 'wp_post', 'owner_id' => (string) $articleId];
        }
        if ($intent === 'IMAGE_ARTICLE') {
            foreach (array_keys($captureMediaIds) as $mediaId) {
                $requiredOwners[] = ['owner_type' => 'media', 'owner_id' => $mediaId];
            }
        }
        $requiredOwners = array_values(array_unique($requiredOwners, SORT_REGULAR));

        foreach ($children as $index => $child) {
            $wrapped = is_array($child['completion'] ?? null);
            $packet = $wrapped ? $child['completion'] : $child;
            if (!is_array($packet)) continue;
            $type = strtolower(trim((string) ($packet['owner_type'] ?? '')));
            $ownerId = trim((string) ($packet['owner_id'] ?? ''));
            if ($type === 'wp_post' && ($ownerId === '' || $ownerId === (string) $articleId)) {
                $packet['owner_id'] = (string) $articleId;
                $packet['canonical_readback'] = ['id' => $articleId];
                $packet['current_outcome'] = true;
                if ($activeRoles !== [] && $mediaUsageComplete) {
                    $packet['relation_or_usage_state'] = 'COMPLETE';
                    $packet['blockers'] = $this->withoutStaleArticleMediaBlockers((array) ($packet['blockers'] ?? []));
                } elseif (!$mediaUsageComplete) {
                    $packet['relation_or_usage_state'] = 'PARTIAL';
                    $packet['blockers'] = array_values(array_unique([...array_map('strval', (array) ($packet['blockers'] ?? [])), 'MEDIAUSAGE_INCOMPLETE']));
                }
            } elseif ($type === 'media' && $ownerId !== '' && isset($activeMediaIds[$ownerId]) && $mediaUsageComplete) {
                $packet['canonical_readback'] = ['canonical_id' => $ownerId];
                $packet['relation_or_usage_state'] = 'COMPLETE';
                $packet['current_outcome'] = true;
                $packet['blockers'] = $this->withoutStaleArticleMediaBlockers((array) ($packet['blockers'] ?? []));
            } elseif ($type === 'media' && $ownerId !== '' && isset($activeMediaIds[$ownerId])) {
                $packet['relation_or_usage_state'] = 'PARTIAL';
                $packet['blockers'] = array_values(array_unique([...array_map('strval', (array) ($packet['blockers'] ?? [])), 'MEDIAUSAGE_INCOMPLETE']));
            }
            $children[$index] = $wrapped ? ['completion' => $packet, 'current_outcome' => true] : $packet;
        }
        $childMediaIds = [];
        foreach ($children as $child) {
            $packet = is_array($child['completion'] ?? null) ? $child['completion'] : $child;
            if (is_array($packet) && strtolower(trim((string) ($packet['owner_type'] ?? ''))) === 'media') {
                $childMediaIds[trim((string) ($packet['owner_id'] ?? ''))] = true;
            }
        }
        foreach (array_keys($activeMediaIds) as $mediaId) {
            if (isset($childMediaIds[$mediaId])) continue;
            $currentMedia = $this->media->findByCanonicalId($mediaId);
            $publicReady = $currentMedia instanceof \NHK\Core\Domain\Media\Media
                && $currentMedia->active
                && $currentMedia->readiness === 'ready'
                && array_filter($this->assets->listByMediaId($mediaId), static fn (\NHK\Core\Domain\Media\MediaAsset $asset): bool => $asset->visibility === 'PUBLIC') !== [];
            $children[] = [
                'owner_type' => 'media',
                'owner_id' => $mediaId,
                'canonical_readback' => ['canonical_id' => $mediaId],
                'dependency_state' => 'COMPLETE',
                'relation_or_usage_state' => 'COMPLETE',
                'public_eligible' => $publicReady,
                'frontend_verified' => $publicReady,
                'current_outcome' => true,
            ];
        }

        $aggregate = (new \NHK\Core\Application\Completion\CompletionCoordinator())->aggregateCapture(
            $capture->captureId,
            $children,
            [
                'canonical_readback' => ['canonical_id' => $capture->captureId],
                'required_owners' => $requiredOwners,
                'blockers' => $this->withoutStaleArticleMediaBlockers((array) ($completion['blockers'] ?? [])),
                'outcome_obligations' => is_array($capture->diagnostics['outcome_obligations'] ?? null) ? $capture->diagnostics['outcome_obligations'] : (array) ($capture->context['outcome_obligations'] ?? []),
            ],
        );
        return $aggregate;
    }

    /** @param array<string,bool> $captureMediaIds @param array<string,bool> $activeMediaIds @param array<string,mixed> $diagnostics */
    private function captureMediaUsageComplete(array $captureMediaIds, array $activeMediaIds, array $diagnostics): bool
    {
        if ($captureMediaIds === []) return true;
        foreach (array_keys($captureMediaIds) as $mediaId) {
            if (!isset($activeMediaIds[$mediaId])) return false;
        }
        $enrichment = is_array($diagnostics['media_usage'] ?? null) ? $diagnostics['media_usage'] : (is_array($diagnostics['media_enrichment'] ?? null) ? $diagnostics['media_enrichment'] : []);
        $dispositions = array_values(array_filter((array) ($enrichment['media_dispositions'] ?? $enrichment['article_media_dispositions'] ?? []), 'is_array'));
        if ($dispositions === []) return false;
        $dispositionMediaIds = [];
        foreach ($dispositions as $disposition) {
            if (strtoupper(trim((string) ($disposition['status'] ?? ''))) !== 'APPLIED') return false;
            $mediaId = trim((string) ($disposition['media_id'] ?? ''));
            if ($mediaId === '') return false;
            $dispositionMediaIds[$mediaId] = true;
        }
        foreach (array_keys($captureMediaIds) as $mediaId) if (!isset($dispositionMediaIds[$mediaId]) || !isset($activeMediaIds[$mediaId])) return false;
        return true;
    }

    /** @param array<string,mixed> $completion @param array<string,mixed> $diagnostics @return array<string,mixed> */
    private function resultPacket(CaptureRecord $capture, array $completion, array $diagnostics): array
    {
        $complete = ($completion['complete'] ?? false) === true;
        $knowledgeStatus = strtoupper(trim((string) (($diagnostics['semantic_write_back']['status'] ?? $diagnostics['knowledge']['status'] ?? ''))));
        $publicStatus = strtolower(trim((string) (($diagnostics['final_read_back']['status'] ?? $diagnostics['publication']['status'] ?? ''))));
        return [
            'status' => $complete ? 'COMPLETE' : (strtoupper($capture->status) === 'REVIEW_REQUIRED' ? 'REVIEW_REQUIRED' : 'PARTIAL'),
            'summary' => $complete ? 'Đã hoàn tất xử lý Capture.' : 'Capture đã được tiếp nhận nhưng còn bước cần hoàn tất.',
            'article' => ['status' => $capture->articleId === null ? 'Chưa tạo bài viết.' : 'Đã tạo bài viết.'],
            'media' => ['status' => $complete ? 'Đã xử lý liên kết ảnh theo trạng thái chuẩn.' : 'Còn ảnh hoặc liên kết ảnh cần hoàn tất.'],
            'knowledge' => ['status' => in_array($knowledgeStatus, ['APPLIED', 'COMPLETED', 'REUSED', 'IDEMPOTENT'], true) ? 'Đã xử lý tri thức.' : 'Tri thức chưa hoàn tất hoặc không được yêu cầu.'],
            'public' => ['status' => $publicStatus === 'verified' ? 'Đã kiểm tra hiển thị công khai.' : 'Chưa xác nhận hiển thị công khai.'],
            'next_step' => $complete ? null : 'Tiếp tục Capture bằng cùng idempotency key.',
        ];
    }

    /** @param list<mixed> $blockers @return list<string> */
    private function withoutStaleArticleMediaBlockers(array $blockers): array
    {
        return array_values(array_unique(array_filter(array_map('strval', $blockers), static fn (string $blocker): bool => !in_array($blocker, [
            'MEDIAUSAGE_INCOMPLETE',
            'ARTICLE_MEDIA_FEATURED_MISSING',
            'ARTICLE_MEDIA_INLINE_MISSING',
            'REQUIRED_OWNER_READBACK_UNVERIFIED',
        ], true))));
    }

    public function mediaAttachmentGet(int $attachmentId): ?array
    {
        return $this->wordpressAttachments?->read($attachmentId);
    }

    public function mediaBindingGet(string $operationId = '', string $idempotencyKey = ''): ?array
    {
        $operation = $operationId !== ''
            ? $this->mediaBindingOperations?->findByOperationId($operationId)
            : $this->mediaBindingOperations?->findByIdempotencyKey($idempotencyKey);
        return $operation?->toArray();
    }

    public function videoGet(string $id): ?array
    {
        if (!$this->ready('video') || !UuidCodec::isValid($id)) return null;
        $video = $this->videos->findByCanonicalId($id);
        return $video && $video->active && $video->hasValidPublicReference() ? ['id' => $video->canonicalId, 'platform' => $video->platform, 'external_id' => $video->externalVideoId, 'url' => $video->canonicalUrl, 'title' => $video->title] : null;
    }

    public function knowledgeGet(string $id): ?array
    {
        if (!$this->ready('knowledge') || !UuidCodec::isValid($id)) return null;
        $claim = $this->claims->findByCanonicalId($id);
        return $claim && $claim->active && $claim->isPublic() ? ['id' => $claim->canonicalId, 'stable_key' => $claim->stableKey, 'text' => $claim->claimText, 'type' => $claim->claimType, 'evidence' => array_map($this->publicEvidence(...), $this->publicEvidenceByClaim($id))] : null;
    }

    public function sourceGet(string $id): ?array
    {
        if (!$this->ready('knowledge') || $this->sources === null || !UuidCodec::isValid($id)) return null;
        $source = $this->sources->findByCanonicalId($id);
        if (!$source || !$source->active || !$source->isPublic() || !$this->sourceDisplayPolicy->allows($source)) return null;
        $evidence = array_values(array_filter($this->evidence->listBySource($id), function (Evidence $item) use ($source): bool {
            if (!$item->active || !$item->isPublic()) return false;
            $claim = $this->claims->findByCanonicalId($item->claimId);
            return $claim !== null && $claim->active && $claim->isPublic() && $this->sourceDisplayPolicy->allows($source);
        }));
        return ['id' => $source->canonicalId, 'stable_key' => $source->stableKey, 'title' => $source->title, 'type' => $source->sourceType, 'locator' => $source->locator, 'evidence' => array_map($this->publicEvidence(...), $evidence)];
    }

    public function evidenceGet(string $id): ?array
    {
        if (!$this->ready('knowledge') || $this->sources === null || !UuidCodec::isValid($id)) return null;
        $item = $this->evidence->findByCanonicalId($id);
        if (!$item || !$item->active || !$item->isPublic()) return null;
        $claim = $this->claims->findByCanonicalId($item->claimId);
        $source = $this->sources->findByCanonicalId($item->sourceId);
        if (!$claim || !$claim->active || !$claim->isPublic() || !$source || !$source->active || !$source->isPublic() || !$this->sourceDisplayPolicy->allows($source)) return null;
        return $this->publicEvidence($item) + ['source_title' => $source->title, 'source_type' => $source->sourceType, 'source_locator' => $source->locator];
    }

    public function semanticResolve(array $context): array
    {
        if ($this->resolver === null) throw new \InvalidArgumentException('Semantic context resolver is unavailable.');
        return $this->resolver->resolve($context);
    }

    public function canonicalInventory(array $filters, int $limit = 50, ?string $after = null): array
    {
        if ($this->canonicalInventory === null) return ['status' => 'unavailable', 'reason' => 'CANONICAL_INVENTORY_UNAVAILABLE'];
        $page = $this->canonicalInventory->inventory($filters, $limit, $after);
        return $page->reason !== null ? ['status' => 'unavailable', 'reason' => $page->reason] : ['status' => 'available'] + $page->toArray();
    }

    public function graphInventory(array $filters, int $limit = 50, ?string $after = null): array
    {
        if ($this->graphInventory === null) return ['status' => 'unavailable', 'reason' => 'GRAPH_INVENTORY_UNAVAILABLE'];
        $report = $this->graphInventory->inventory($filters, $limit, $after);
        return $report->reason !== null ? ['status' => 'unavailable', 'reason' => $report->reason] : ['status' => 'available'] + $report->toArray();
    }

    public function relationshipRegistry(): array { return $this->relationships?->registry() ?? ['status' => 'unavailable', 'reason' => 'RELATIONSHIP_REGISTRY_UNAVAILABLE']; }
    public function relationshipList(array $filters, int $limit = 50, ?string $after = null): array { return $this->relationships?->list($filters, $limit, $after) ?? ['status' => 'unavailable', 'reason' => 'RELATIONSHIP_READ_UNAVAILABLE']; }
    public function relationshipGet(string $id, ?string $kind = null, array $context = []): array { return $this->relationships?->get($id, $kind, $context) ?? ['status' => 'unavailable', 'reason' => 'RELATIONSHIP_READ_UNAVAILABLE']; }
    public function relationshipPreview(array $input): array { return $this->relationships?->preview($input) ?? ['status' => 'unavailable', 'reason' => 'RELATIONSHIP_PREVIEW_UNAVAILABLE']; }

    public function relationBackfillDryRun(array $records): array
    {
        if ($this->relationBackfill === null) return ['status' => 'unavailable', 'reason' => 'RELATION_DRY_RUN_UNAVAILABLE'];
        return ['status' => 'available', 'read_only' => true] + $this->relationBackfill->dryRun($records)->toArray();
    }

    /** @return array{status:string,items:list<array<string,mixed>>,reason?:string} */
    public function entityNeighborhood(string $type, string $id, string $profile, int $maxHops = 2, int $limit = 50): array
    {
        if ($this->neighborhood === null || !UuidCodec::isValid($id)) return ['status' => 'unavailable', 'items' => [], 'reason' => 'GRAPH_RESEARCH_UNAVAILABLE'];
        return $this->neighborhood->query(new NodeReference($type, $id), $profile, $maxHops, $limit);
    }

    public function search(string $term, int $page = 1, int $perPage = 20): array
    {
        $term = trim($term); $length = function_exists('mb_strlen') ? mb_strlen($term) : strlen($term);
        if ($length < 2 || $length > 120) throw new \InvalidArgumentException('Search term must contain 2–120 characters.');
        $page = max(1, $page); $perPage = min(50, max(1, $perPage));
        $posts = [];
        if (class_exists('WP_Query')) {
            $query = new \WP_Query(['post_type' => 'post', 'post_status' => 'publish', 's' => $term, 'posts_per_page' => $perPage, 'paged' => $page, 'ignore_sticky_posts' => true, 'orderby' => ['date' => 'DESC', 'ID' => 'DESC']]);
            $posts = array_map(static fn (\WP_Post $post): array => ['type' => 'post', 'id' => (string) $post->ID, 'title' => get_the_title($post), 'url' => get_permalink($post), 'excerpt' => wp_trim_words(wp_strip_all_tags(get_the_excerpt($post)), 28), 'date' => get_the_date('c', $post)], $query->posts);
            $postTotal = (int) $query->found_posts;
        } else $postTotal = 0;
        $groups = ['posts' => $posts, 'entities' => [], 'media' => [], 'videos' => [], 'knowledge' => []];
        if ($this->ready('authority')) foreach ($this->types->all() as $definition) foreach (LatestFirstOrder::sort($this->authority->listByType($definition->type), static fn (AuthorityEntity $entity): ?string => null, static fn (AuthorityEntity $entity): ?string => $entity->createdAt, static fn (AuthorityEntity $entity): string => $entity->canonicalId) as $entity) { $publicPayload = array_intersect_key($entity->payload, array_fill_keys($definition->allowedFields, true)); if ($entity->active() && $this->matches($term, $entity->canonicalName, $entity->stableKey, $this->json($publicPayload))) $groups['entities'][] = ['type' => $entity->entityType, 'id' => $entity->canonicalId, 'title' => $entity->canonicalName, 'stable_key' => $entity->stableKey, 'revision' => $entity->revision]; }
        if ($this->ready('media')) foreach (LatestFirstOrder::sort($this->media->list(), static fn (Media $media): ?string => null, static fn (Media $media): ?string => $media->createdAt, static fn (Media $media): string => $media->canonicalId) as $media) if ($media->active && $media->readiness === 'ready' && $this->matches($term, $media->canonicalName, $media->stableKey)) $groups['media'][] = ['type' => 'media', 'id' => $media->canonicalId, 'title' => $media->canonicalName, 'stable_key' => $media->stableKey];
        if ($this->ready('video')) { $videoSearch = new VideoSearchDocument($this->authority); foreach (LatestFirstOrder::sort($this->videos->list(), fn (Video $video): ?string => $this->videoPublishedAt($video), fn (Video $video): ?string => $video->createdAt, fn (Video $video): string => $video->canonicalId) as $video) if ($videoSearch->isDiscoverable($video) && $this->matches($term, ...$videoSearch->values($video))) $groups['videos'][] = ['type' => 'video', 'id' => $video->canonicalId, 'title' => $videoSearch->title($video), 'platform' => $video->platform, 'url' => $video->canonicalUrl]; }
        if ($this->ready('knowledge')) foreach (LatestFirstOrder::sort($this->claims->list(), static fn (KnowledgeClaim $claim): ?string => null, static fn (KnowledgeClaim $claim): ?string => $claim->createdAt, static fn (KnowledgeClaim $claim): string => $claim->canonicalId) as $claim) if ($claim->active && $claim->isPublic() && $this->matches($term, $claim->claimText, $claim->stableKey)) $groups['knowledge'][] = ['type' => 'knowledge', 'id' => $claim->canonicalId, 'title' => $claim->claimText, 'stable_key' => $claim->stableKey];
        $semanticTotals = [];
        $semanticOffset = ($page - 1) * $perPage;
        foreach (['entities', 'media', 'videos', 'knowledge'] as $group) {
            $semanticTotals[$group] = count($groups[$group]);
            $groups[$group] = array_slice($groups[$group], $semanticOffset, $perPage);
        }
        return ['query' => $term, 'page' => $page, 'per_page' => $perPage, 'post_total' => $postTotal, 'semantic_totals' => $semanticTotals, 'groups' => $groups];
    }

    private function ready(string $domain): bool
    {
        if (!$this->status) return true;
        return match ($domain) { 'authority' => $this->status->authorityStorageReady(), 'media' => $this->status->mediaStorageReady(), 'video' => $this->status->videoStorageReady(), 'knowledge' => $this->status->knowledgeStorageReady(), default => false };
    }
    private function matches(string $term, string ...$values): bool { foreach ($values as $value) if ((function_exists('mb_stripos') ? mb_stripos($value, $term) : stripos($value, $term)) !== false) return true; return false; }
    private function json(array $value): string { return function_exists('wp_json_encode') ? (string) wp_json_encode($value) : (string) json_encode($value); }
    private function videoPublishedAt(Video $video): ?string { $metadata = is_array($video->metadata) ? $video->metadata : []; $source = is_array($metadata['source_snapshot'] ?? null) ? $metadata['source_snapshot'] : (is_array($metadata['source'] ?? null) ? $metadata['source'] : []); return isset($source['published_at']) && is_string($source['published_at']) ? $source['published_at'] : null; }
    private function entity(AuthorityEntity $entity): array { $definition = $this->types->get($entity->entityType); $payload = array_intersect_key($entity->payload, array_fill_keys($definition->allowedFields, true)); return ['id' => $entity->canonicalId, 'type' => $entity->entityType, 'stable_key' => $entity->stableKey, 'name' => $entity->canonicalName, 'revision' => $entity->revision, 'payload' => $payload]; }
    private function asset(MediaAsset $asset): array { return ['id' => $asset->assetId, 'kind' => $asset->kind, 'storage_key' => $asset->storageKey, 'checksum' => $asset->checksum, 'mime_type' => $asset->mimeType, 'byte_size' => $asset->byteSize, 'width' => $asset->width, 'height' => $asset->height, 'visibility' => $asset->visibility, 'metadata' => $asset->metadata]; }
    private function usage(MediaUsage $usage): array { return ['id' => $usage->usageId, 'media_id' => $usage->mediaId, 'endpoint_type' => $usage->endpointType, 'endpoint_key' => $usage->endpointKey, 'role' => $usage->role, 'sort_order' => $usage->sortOrder, 'alt' => $usage->altText, 'caption' => $usage->caption, 'keyword_groups' => $usage->keywordGroups, 'selection_source' => $usage->selectionSource, 'selection_policy' => $usage->selectionPolicy, 'active_slot' => $usage->activeSlot, 'active' => $usage->activeSlot !== 'retired']; }
    private function publicAsset(MediaAsset $asset): array { return ['id' => $asset->assetId, 'kind' => $asset->kind, 'mime_type' => $asset->mimeType, 'byte_size' => $asset->byteSize, 'width' => $asset->width, 'height' => $asset->height, 'public_url' => '/media/asset/' . $asset->assetId . '/']; }
    private function publicUsage(MediaUsage $usage): array { return ['id' => $usage->usageId, 'media_id' => $usage->mediaId, 'target_type' => $usage->endpointType, 'target_id' => $usage->endpointKey, 'role' => $usage->role, 'placement_key' => $usage->placementKey, 'sort_order' => $usage->sortOrder, 'active' => $usage->activeSlot !== 'retired', 'revision' => $usage->revision]; }
    private function evidence(Evidence $evidence): array { return ['id' => $evidence->canonicalId, 'claim_id' => $evidence->claimId, 'source_id' => $evidence->sourceId, 'relation' => $evidence->relation, 'excerpt' => $evidence->excerpt, 'locator' => $evidence->locator, 'metadata' => $evidence->metadata, 'active' => $evidence->active, 'revision' => $evidence->revision]; }
    private function publicEvidence(Evidence $evidence): array { return ['id' => $evidence->canonicalId, 'claim_id' => $evidence->claimId, 'source_id' => $evidence->sourceId, 'relation' => $evidence->relation, 'excerpt' => $evidence->excerpt, 'locator' => $evidence->locator]; }
    private function publicEvidenceByClaim(string $claimId): array { return array_values(array_filter($this->evidence->listByClaim($claimId), function (Evidence $item): bool { if (!$item->active || !$item->isPublic() || $this->sources === null) return false; $source = $this->sources->findByCanonicalId($item->sourceId); $claim = $this->claims->findByCanonicalId($item->claimId); return $source !== null && $source->active && $source->isPublic() && $this->sourceDisplayPolicy->allows($source) && $claim !== null && $claim->active && $claim->isPublic(); })); }
}
