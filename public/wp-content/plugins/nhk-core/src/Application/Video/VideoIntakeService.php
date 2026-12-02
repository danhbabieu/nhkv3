<?php
declare(strict_types=1);

namespace NHK\Core\Application\Video;

use NHK\Core\Application\Entity\PublicRouteResolver;
use NHK\Core\Contracts\Video\VideoRepository;
use NHK\Core\Application\Semantic\EditorialContextPack;
use NHK\Core\Domain\Video\{VideoEditorialEnrichmentContext, VideoIntakePreview, VideoSourceRights, YouTubeVideoIdentity};
use NHK\Core\Domain\Video\VideoException;
use NHK\Core\Shared\Uuid\UuidCodec;

final class VideoIntakeService
{
    public function __construct(
        private YouTubeSourceAdapter $source,
        private VideoRepository $videos,
        private VideoHubClassifier $classifier,
        private VideoRelationCandidatePlanner $relations,
        private VideoEditorialGenerator $editorial,
        private VideoCompletenessPolicy $completeness,
        private VideoSeoProjection $seo,
        private ?VideoInternalSemanticResearcher $researcher = null,
        /** @var callable(array<string,mixed>):list<\NHK\Core\Domain\Knowledge\KnowledgeEnrichmentCandidate>|null */
        private $knowledgeEnrichment = null,
        private ?VideoEditorialAdapter $sharedEditorial = null,
    ) {
    }

    /** @param list<array<string,mixed>> $intendedRelations @param array<string,mixed>|null $resolvedSubject */
    public function preview(string $url, string $userHint = '', ?string $intendedCategory = null, array $intendedRelations = [], string $editorialInstruction = '', ?array $resolvedSubject = null, string $editorialTitle = '', string $complianceNote = '', bool $allowDeferredEvidence = false, string $attemptId = '', int $attemptNo = 0, string $contentPurpose = 'specimen_intro'): VideoIntakePreview
    {
        if (!VideoEditorialQualityPolicy::supportsPurpose($contentPurpose)) throw new VideoException('VIDEO_CONTENT_PURPOSE_INVALID');
        if ($intendedCategory !== null && !array_key_exists($intendedCategory, VideoHubClassifier::hubs())) {
            throw new VideoException('VIDEO_INTENDED_CATEGORY_INVALID');
        }
        $resolution = $this->source->resolve($url);
        $snapshot = $resolution->snapshot->toArray();
        $chapters = (new VideoChapterParser())->parse((string) ($snapshot['source_description'] ?? ''), isset($snapshot['duration_seconds']) ? (int) $snapshot['duration_seconds'] : null);
        $existing = $this->videos->findByExternalReference($snapshot['platform'], $snapshot['external_video_id']);
        $videoId = $existing?->canonicalId ?? UuidCodec::newV7();
        if ($existing instanceof \NHK\Core\Domain\Video\Video && $existing->active && $existing->hasValidPublicReference()) {
            return $this->reuseExisting($existing, $snapshot, $attemptId, $attemptNo);
        }
        $research = $this->researcher?->research(implode("\n", array_filter([$snapshot['source_title'] ?? '', $snapshot['source_description'] ?? '', $userHint]))) ?? ['resolved' => [], 'ambiguous' => [], 'missing' => []];
        $effectiveSubject = $resolvedSubject ?? $this->researchSubject($research, $intendedRelations);
        $relations = $intendedRelations;
        $handoffTarget = null;
        if (is_array($effectiveSubject) && trim((string) ($effectiveSubject['id'] ?? '')) !== '' && trim((string) ($effectiveSubject['type'] ?? '')) !== '') {
            $handoffTarget = ['id' => (string) $effectiveSubject['id'], 'type' => (string) $effectiveSubject['type']];
            $relations = array_values(array_filter($relations, static function (mixed $relation) use ($handoffTarget): bool {
                if (!is_array($relation) || (string) ($relation['predicate'] ?? 'about') !== 'about') return true;
                return (string) ($relation['target_id'] ?? '') === $handoffTarget['id'] && (string) ($relation['target_type'] ?? '') === $handoffTarget['type'];
            }));
        }
        foreach ($research['resolved'] as $match) {
            if ($handoffTarget !== null && ((string) ($match['id'] ?? '') !== $handoffTarget['id'] || (string) ($match['type'] ?? '') !== $handoffTarget['type'])) continue;
            if (!is_array($match['evidence_refs'] ?? null) || $match['evidence_refs'] === []) continue;
            $relations[] = [
                'target_id' => $match['id'], 'target_type' => $match['type'], 'predicate' => 'about',
                'origin' => $userHint !== '' && str_contains($this->lower($userHint), $this->lower((string) $match['name'])) ? 'EXPLICIT_USER_RELATION' : 'INFERRED_RELATION',
                'evidence_refs' => array_values($match['evidence_refs']),
                'reason' => 'Resolved against existing NHK canonical identity.', 'confidence' => $userHint !== '' ? 0.9 : 0.7,
            ];
        }
        $candidateObjects = $this->relations->plan($videoId, $relations, $allowDeferredEvidence);
        $candidatePayloads = array_map(static fn (\NHK\Core\Domain\Video\VideoRelationCandidate $candidate): array => $candidate->toProposalPayload(), $candidateObjects);
        $intendedTargets = array_values(array_map(
            static fn (\NHK\Core\Domain\Video\VideoRelationCandidate $candidate): array => ['id' => $candidate->targetId, 'type' => $candidate->targetType],
            array_filter($candidateObjects, static fn (\NHK\Core\Domain\Video\VideoRelationCandidate $candidate): bool => $candidate->predicate === 'about' && $candidate->origin === 'EXPLICIT_USER_RELATION'),
        ));
        if ($handoffTarget !== null) $intendedTargets[] = $handoffTarget;
        $intendedTargets = array_values(array_unique(array_map(static fn (array $target): string => $target['type'] . ':' . $target['id'], $intendedTargets)));
        $intendedTargets = array_values(array_map(static function (string $key): array { [$type, $id] = explode(':', $key, 2); return ['id' => $id, 'type' => $type]; }, $intendedTargets));
        $resolvedSubjects = [];
        foreach ($candidateObjects as $candidate) {
            if ($candidate->predicate !== 'about') continue;
            $resolvedSubjects[$candidate->targetType . ':' . strtolower($candidate->targetId)] = [
                'id' => $candidate->targetId,
                'type' => $candidate->targetType,
                'name' => '',
                'match' => 'governed_relation_candidate',
            ];
        }
        if (is_array($effectiveSubject) && UuidCodec::isValid((string) ($effectiveSubject['id'] ?? '')) && trim((string) ($effectiveSubject['type'] ?? '')) !== '') {
            $key = (string) $effectiveSubject['type'] . ':' . strtolower((string) $effectiveSubject['id']);
            $resolvedSubjects[$key] = array_replace(['match' => 'resolved_subject'], $effectiveSubject);
        }
        $resolvedSubjects = array_values($resolvedSubjects);
        $subjectResolution = [
            'status' => $resolvedSubjects === [] ? 'unresolved' : 'resolved',
            'primary' => count($resolvedSubjects) === 1 ? $resolvedSubjects[0] : null,
            'subjects' => $resolvedSubjects,
            'resolved' => $resolvedSubjects,
        ];
        $category = $this->classifier->classify(['source_title' => $snapshot['source_title'] ?? '', 'source_description' => $snapshot['source_description'] ?? '', 'tags' => $snapshot['tags'] ?? [], 'user_hint' => $userHint]);
        if ($intendedCategory !== null) {
            $category['primary'] = ['key' => $intendedCategory, 'label' => VideoHubClassifier::hubs()[$intendedCategory], 'primary' => true, 'score' => 0];
            $category['categories'] = [$category['primary']];
            $category['warnings'] = array_values(array_filter(
                (array) ($category['warnings'] ?? []),
                static fn (string $warning): bool => $warning !== 'CATEGORY_UNRESOLVED',
            ));
        }
        $enrichmentContext = [
            'source_facts' => trim((string) ($snapshot['source_title'] ?? '')) !== '' ? [['text' => (string) $snapshot['source_title']]] : [],
            'canonical_context' => is_array($effectiveSubject) && trim((string) ($effectiveSubject['name'] ?? '')) !== '' ? [['text' => (string) $effectiveSubject['name'], 'entity_id' => (string) ($effectiveSubject['id'] ?? ''), 'entity_type' => (string) ($effectiveSubject['type'] ?? '')]] : [],
        ];
        $shared = null;
        if ($this->sharedEditorial !== null) {
            $publicIdentity = is_array($existing?->metadata['public_identity'] ?? null) ? $existing->metadata['public_identity'] : [];
            $shared = $this->sharedEditorial->prepare([
                'source' => $snapshot,
                'raw_input' => $userHint !== '' ? $userHint : (string) ($snapshot['source_title'] ?? ''),
                'user_hint' => $userHint,
                'editorial_instruction' => $editorialInstruction,
                'content_purpose' => $contentPurpose,
                'editorial_title' => $editorialTitle,
                'subject_resolution' => ['primary' => $effectiveSubject],
                'public_identity' => $publicIdentity,
                'public_identity_deferred' => $existing === null,
                'relations' => $relations,
                'attempt_id' => $attemptId,
                'attempt_no' => $attemptNo,
            ]);
            if (strtoupper((string) ($shared['status'] ?? '')) === 'BLOCKED') {
                $quality = is_object($shared['quality_report'] ?? null) && method_exists($shared['quality_report'], 'toArray')
                    ? $shared['quality_report']->toArray()
                    : [];
                $seoBlockers = is_object($shared['seo_plan'] ?? null) ? array_values(array_map('strval', (array) $shared['seo_plan']->blockers)) : [];
                $qualityBlockers = array_values(array_map('strval', (array) ($quality['blockers'] ?? [])));
                $contentDiagnostic = is_object($shared['seo_plan'] ?? null) && is_array($shared['seo_plan']->diagnostics ?? null)
                    ? (($shared['seo_plan']->diagnostics['content_sufficient'] ?? null) === true ? 'content=1' : 'content=0')
                    : '';
                $packDiagnostic = is_array($shared['shared_result']['pack']->inputContext ?? null)
                    ? 'raw=' . strlen(trim((string) (($shared['shared_result']['pack']->inputContext['raw_input'] ?? '')))) . ',purpose=' . (string) (($shared['shared_result']['pack']->inputContext['content_purpose'] ?? ''))
                    : '';
                throw new VideoException(
                    VideoEditorialOutcome::failureCode($shared) . (($qualityBlockers !== [] || $seoBlockers !== [] || $contentDiagnostic !== '' || $packDiagnostic !== '') ? ':' . implode(',', array_values(array_unique(array_filter(array_merge($qualityBlockers, $seoBlockers, [$contentDiagnostic, $packDiagnostic]))))) : ''),
                    0,
                    null,
                    VideoEditorialFailureDiagnostics::project([
                        'content' => is_array($shared['shared_enrichment'] ?? null) ? $shared['shared_enrichment'] : [],
                        'quality_report' => $quality,
                        'quality_decision' => $shared['quality_decision'] ?? '',
                        'seo_blockers' => is_object($shared['seo_plan'] ?? null) ? $shared['seo_plan']->blockers : [],
                        'repair_rounds' => $shared['repair_rounds'] ?? 0,
                        'quality_re_evaluations' => $shared['quality_re_evaluations'] ?? [],
                        'constraint_findings' => $shared['constraint_findings'] ?? [],
                    ]),
                );
            }
            $sharedResult = is_array($shared['shared_result'] ?? null) ? $shared['shared_result'] : [];
            if (is_array($sharedResult['relations']['candidates'] ?? null) && $sharedResult['relations']['candidates'] !== []) $candidatePayloads = array_values(array_filter($sharedResult['relations']['candidates'], 'is_array'));
            $draft = $shared['draft'];
            $knowledgeMapping = ($sharedResult['pack'] ?? null) instanceof EditorialContextPack
                ? (new VideoEditorialKnowledgeMapper())->map($sharedResult['pack'])
                : ['facts' => [], 'related_knowledge' => [], 'claim_dependencies' => []];
            $editorial = [
                'title' => $draft->title,
                'summary' => $draft->summary,
                'body' => $draft->body,
                'claim_trace' => $draft->claimTrace,
                'why_this_matters' => 'Giúp người xem bắt đầu từ video và nhận biết đúng chủ đề đang được trình bày.',
                'context' => $enrichmentContext['source_facts'],
                'facts' => $knowledgeMapping['facts'],
                'related_knowledge' => $knowledgeMapping['related_knowledge'],
                'compliance_context' => ['source' => 'shared_editorial_quality_gate'],
            ];
            $contentQuality = ['status' => $shared['quality_report']->readiness === 'READY' ? 'CONTENT_COMPLETE' : 'NEEDS_REVIEW', 'blockers' => $shared['quality_report']->blockers, 'warnings' => $shared['quality_report']->warnings];
            $seoData = ['title' => $shared['seo_plan']->title, 'description' => $shared['seo_plan']->metaDescription];
        } else {
            $editorial = $this->editorial->generate($snapshot, $userHint, $editorialInstruction, $effectiveSubject, $editorialTitle, $complianceNote, $enrichmentContext);
            $contentQuality = (new VideoEditorialQualityPolicy())->evaluate($editorial, VideoEditorialEnrichmentContext::fromArray($enrichmentContext));
            $seoData = ['title' => $editorial['title'], 'description' => $editorial['summary']];
        }
        $package = [
            'intake_version' => 1,
            'source' => array_merge($snapshot, ['identity_valid' => true, 'provenance' => ['kind' => 'YOUTUBE_SOURCE', 'locator' => $snapshot['canonical_source_url']]]),
            'transcript_policy' => $resolution->transcript->kind,
            'editorial' => array_replace($editorial, ['content_purpose' => $contentPurpose]),
            'content_purpose' => $contentPurpose,
            'category' => $category,
            'semantic_attachments' => $candidatePayloads,
            'subject_resolution_packet' => $effectiveSubject,
            'subject_resolution' => $subjectResolution,
            'seo' => $seoData,
            'content_quality' => is_object($contentQuality) ? $contentQuality->toArray() : $contentQuality,
            'embed_url' => YouTubeVideoIdentity::privacyEmbedUrl((string) $snapshot['external_video_id']),
            'provenance' => ['source_url' => $snapshot['canonical_source_url'], 'user_hint' => $userHint !== '' ? ['value' => $userHint, 'kind' => 'USER_HINT'] : null],
            'source_rights' => VideoSourceRights::PUBLIC_EXTERNAL_REFERENCE,
            'chapters' => $chapters,
        ];
        if (is_array($shared)) {
            $package['content_quality'] = $contentQuality;
            $package['editorial_claim_dependencies'] = $shared['fingerprint_claims'];
            $package['shared_enrichment'] = $shared['shared_enrichment'] ?? [];
        }
        $package['knowledge_enrichment'] = $this->knowledgeEnrichmentPacket($research, $snapshot, $resolution, $userHint, $intendedTargets);
        if ($resolution->diagnostic !== null) $package['source_diagnostic'] = $resolution->diagnostic;
        $complete = $this->completeness->evaluate($package);
        $package['completeness'] = ['publishable' => $complete->publishable, 'blockers' => $complete->blockers, 'warnings' => $complete->warnings];
        $watchPath = PublicRouteResolver::videoPath((string) $editorial['title'], (string) $snapshot['external_video_id']) ?? '/video/' . strtolower((string) $snapshot['external_video_id']) . '/';
        $package['seo_projection'] = $this->seo->project($package, $watchPath);
        $warnings = array_values(array_unique(array_merge($complete->blockers, $complete->warnings, $category['warnings'] ?? [], $resolution->diagnostic !== null ? [$resolution->diagnostic] : [])));
        $internalDiagnostics = is_array($shared) && is_object($shared['quality_report'] ?? null) && is_array($shared['quality_report']->diagnostics ?? null) ? $shared['quality_report']->diagnostics : [];
        $internalDiagnostics['attempt_id'] = $attemptId;
        $internalDiagnostics['attempt_no'] = $attemptNo;
        return new VideoIntakePreview($videoId, $existing === null ? 'ingest' : 'update', $existing?->revision ?? 0, $package, $warnings, $research['ambiguous'], $internalDiagnostics);
    }

    private function reuseExisting(\NHK\Core\Domain\Video\Video $video, array $source, string $attemptId, int $attemptNo): VideoIntakePreview
    {
        $metadata = is_array($video->metadata) ? $video->metadata : [];
        $package = $metadata;
        $package['source'] = array_merge(is_array($metadata['source'] ?? null) ? $metadata['source'] : [], $source, [
            'identity_valid' => true,
            'provenance' => ['kind' => 'YOUTUBE_SOURCE', 'locator' => $video->canonicalUrl],
        ]);
        $package['canonical_readback'] = [
            'canonical_id' => $video->canonicalId,
            'platform' => $video->platform,
            'external_video_id' => $video->externalVideoId,
            'revision' => $video->revision,
            'active' => $video->active,
        ];
        $package['reuse'] = ['status' => 'REUSED_VERIFIED', 'editorial_generation' => 'NOT_REQUIRED'];
        $package['content_quality'] = ['status' => 'CONTENT_COMPLETE', 'blockers' => [], 'source' => 'CANONICAL_OWNER_READBACK'];
        $package['completeness'] = ['publishable' => true, 'blockers' => [], 'warnings' => []];
        return new VideoIntakePreview($video->canonicalId, 'update', $video->revision, $package, [], [], [
            'reuse' => 'EXACT_CANONICAL_EXTERNAL_IDENTITY',
            'attempt_id' => $attemptId,
            'attempt_no' => $attemptNo,
        ]);
    }

    /** @return array<string,mixed> */
    public function proposalArguments(VideoIntakePreview $preview, ?string $idempotencyKey = null): array
    {
        $package = $preview->package;
        return [
            'operation' => $preview->operation,
            'entity_type' => 'video',
            'subject_id' => $preview->videoId,
            'target_uuid' => $preview->operation === 'update' ? $preview->videoId : null,
            'expected_revision' => $preview->expectedRevision,
            'idempotency_key' => $idempotencyKey ?: 'video-intake-' . hash('sha256', (string) ($package['source']['canonical_source_url'] ?? '') . '|' . json_encode($package['provenance'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'payload' => [
                'canonical_id' => $preview->videoId,
                'url' => (string) ($package['source']['canonical_source_url'] ?? ''),
                'title' => (string) ($package['editorial']['title'] ?? ''),
                'metadata' => $package,
                'thumbnail_media_id' => '',
            ],
        ];
    }

    private function lower(string $value): string { return function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value); }

    /** @param array<string,mixed> $research @param list<array<string,mixed>> $relations @return array<string,mixed>|null */
    private function researchSubject(array $research, array $relations): ?array
    {
        $explicit = [];
        foreach ($relations as $relation) {
            if (!is_array($relation) || strtolower(trim((string) ($relation['predicate'] ?? 'about'))) !== 'about') continue;
            $id = trim((string) ($relation['target_id'] ?? ''));
            $type = strtolower(trim((string) ($relation['target_type'] ?? '')));
            if (UuidCodec::isValid($id) && $type !== '') $explicit[$type . ':' . strtolower($id)] = ['id' => $id, 'type' => $type];
        }
        if (count($explicit) === 1) return array_values($explicit)[0];
        if (count($explicit) > 1) return null;

        $resolved = array_values(array_filter((array) ($research['resolved'] ?? []), static fn (mixed $item): bool => is_array($item) && UuidCodec::isValid((string) ($item['id'] ?? '')) && trim((string) ($item['type'] ?? '')) !== ''));
        // Classification is a valid Video about-target (not a fallback
        // taxonomy). Preserve an explicitly resolved classification so the
        // Capture handoff can reach enrichment and governed attachment
        // planning without being downgraded to an unsupported subject.
        foreach (['classification', 'specimen', 'variant', 'model', 'movement', 'brand'] as $type) {
            $ambiguousMatches = array_values(array_filter((array) ($research['ambiguous'] ?? []), static fn (mixed $item): bool => is_array($item) && strtolower(trim((string) ($item['type'] ?? ''))) === $type));
            if ($ambiguousMatches !== []) return null;
            $matches = array_values(array_filter($resolved, static fn (array $item): bool => strtolower((string) ($item['type'] ?? '')) === $type));
            if (count($matches) === 1) return $matches[0];
            if (count($matches) > 1) return null;
        }
        return null;
    }

    /** @return array<string,mixed> */
    private function knowledgeEnrichmentPacket(array $research, array $snapshot, VideoSourceResolution $resolution, string $userHint, array $intendedTargets = []): array
    {
        if ($this->knowledgeEnrichment === null) return ['status' => 'not_requested', 'subject' => null, 'candidates' => [], 'diagnostics' => [], 'proposal_ready' => false, 'unresolved_reasons' => []];
        try {
            $result = ($this->knowledgeEnrichment)([
                'resolved' => $research['resolved'],
                'ambiguous' => $research['ambiguous'],
                'intended_targets' => $intendedTargets,
                'source' => $snapshot,
                'transcript' => $resolution->toArray()['transcript'] ?? null,
                'transcript_policy' => $resolution->transcript,
                'user_hint' => $userHint !== '' ? ['value' => $userHint, 'kind' => 'USER_HINT'] : null,
            ]);
            if (!is_array($result)) throw new \UnexpectedValueException('Knowledge enrichment seam returned an invalid packet.');
            if (array_key_exists('candidates', $result)) {
                if (array_filter($result['candidates'], static fn (mixed $candidate): bool => $candidate instanceof \NHK\Core\Domain\Knowledge\KnowledgeEnrichmentCandidate) !== []) {
                    $result['candidates'] = array_values(array_map($this->serializeKnowledgeCandidate(...), $result['candidates']));
                }
                $result['candidates'] = $this->removeUserHintKnowledgeCandidates((array) $result['candidates'], $result);
                return array_merge(['status' => 'available', 'subject' => null, 'diagnostics' => [], 'proposal_ready' => false, 'unresolved_reasons' => []], $result);
            }
            $candidates = array_values(array_map($this->serializeKnowledgeCandidate(...), $result));
            $packet = ['diagnostics' => []];
            $candidates = $this->removeUserHintKnowledgeCandidates($candidates, $packet);
            return ['status' => 'available', 'subject' => null, 'candidates' => $candidates, 'diagnostics' => $packet['diagnostics'], 'proposal_ready' => (bool) array_filter($candidates, static fn (array $candidate): bool => ($candidate['proposal_ready'] ?? false) === true), 'unresolved_reasons' => $candidates === [] ? [] : ['GOVERNED_REVIEW_REQUIRED']];
        } catch (\Throwable $error) {
            return ['status' => 'unavailable', 'subject' => null, 'candidates' => [], 'diagnostics' => ['KNOWLEDGE_ENRICHMENT_PLANNER_FAILED:' . $error->getMessage()], 'proposal_ready' => false, 'unresolved_reasons' => ['ENRICHMENT_UNAVAILABLE']];
        }
    }

    /** @return array<string,mixed> */
    private function serializeKnowledgeCandidate(mixed $candidate): array
    {
        if (!$candidate instanceof \NHK\Core\Domain\Knowledge\KnowledgeEnrichmentCandidate) throw new \UnexpectedValueException('Knowledge enrichment seam returned an invalid candidate.');
        $profile = $candidate->profile->toMetadata();
        $ready = $candidate->classification === 'new_claim' || ($candidate->classification === 'add_evidence' && ($candidate->provenance['source_id'] ?? '') !== '' && ($candidate->provenance['source_revision'] ?? null) !== null);
        return ['classification' => $candidate->classification, 'subject_id' => $candidate->subjectId, 'facet' => $profile['facet'], 'scope' => $profile['scope'], 'profile' => $profile, 'observation' => $candidate->observation, 'provenance' => $candidate->provenance, 'provenance_summary' => ['origin' => $candidate->provenance['origin'] ?? null, 'source_id' => $candidate->provenance['source_id'] ?? null, 'source_revision' => $candidate->provenance['source_revision'] ?? null, 'locator' => $candidate->provenance['locator'] ?? null], 'proposal_ready' => $ready, 'is_generated' => $candidate->isGenerated, 'is_evidence' => $candidate->isEvidence];
    }

    /** @param list<array<string,mixed>> $candidates @param array<string,mixed> $packet @return list<array<string,mixed>> */
    private function removeUserHintKnowledgeCandidates(array $candidates, array &$packet): array
    {
        $filtered = array_values(array_filter($candidates, static fn (array $candidate): bool => strtoupper(trim((string) (($candidate['provenance']['origin'] ?? '')))) !== 'USER_HINT'));
        if (count($filtered) !== count($candidates)) {
            $packet['diagnostics'] = array_values(array_unique(array_merge((array) ($packet['diagnostics'] ?? []), ['USER_HINT_NOT_KNOWLEDGE'])));
        }
        return $filtered;
    }
}
