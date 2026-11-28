<?php
declare(strict_types=1);

namespace NHK\Core\Application\Completion;

use NHK\Core\Application\Capture\ContentIntentRouter;
use NHK\Core\Domain\Article\EditorialPostState;
use NHK\Core\Domain\Capture\{CaptureRecord, ContentIntent};
use NHK\Core\Domain\Governance\CommandCanonicalizer;

/** Builds a proposed successor from current owner read-back. It performs no writes. */
final class OutcomePlanSupersession
{
    public function planWithdrawInferredArticle(CaptureRecord $capture, int $expectedRevision, EditorialPostState $post): array
    {
        if ($capture->revision !== $expectedRevision) throw new \InvalidArgumentException('OUTCOME_SUPERSESSION_STALE_REVISION');

        $intent = $capture->context['content_intent'] ?? [];
        $originalRequest = $capture->context['planning_input'] ?? [];
        $authorityPlan = $capture->context['authority_plan'] ?? [];
        $requestedArticle = ContentIntent::tryFrom((string) ($originalRequest['intent'] ?? ''))?->requiresArticle() ?? false;
        if (($capture->context['purpose'] ?? '') !== 'MIXED'
            || !ContentIntentRouter::hasCatalogueOwner($authorityPlan, $originalRequest['authority_intent']['requests'] ?? [])
            || ($intent['source'] ?? '') !== 'HEURISTIC'
            || !in_array($intent['intent'] ?? '', ['IMAGE_ARTICLE', 'TEXT_ARTICLE'], true)
            || $requestedArticle) {
            throw new \InvalidArgumentException('OUTCOME_SUPERSESSION_ARTICLE_INTENT_UNVERIFIED');
        }
        if ($capture->articleId !== $post->postId || $post->postType !== 'post' || $post->status !== 'trash') {
            throw new \InvalidArgumentException('OUTCOME_SUPERSESSION_ARTICLE_LIFECYCLE_UNVERIFIED');
        }
        $original = $capture->context['outcome_obligations'] ?? [];
        if (($original['capture_id'] ?? '') !== $capture->captureId
            || ($original['request_fingerprint'] ?? '') !== $capture->requestFingerprint
            || !preg_match('/^[a-f0-9]{64}$/', (string) ($original['fingerprint'] ?? ''))
            || !is_array($original['owner_types'] ?? null) || !is_array($original['obligations'] ?? null)) {
            throw new \InvalidArgumentException('OUTCOME_SUPERSESSION_ORIGINAL_PLAN_UNVERIFIED');
        }

        $includesArticle = in_array('wp_post', $original['owner_types'], true);
        if (!$includesArticle) {
            $diagnosticPlan = $capture->diagnostics['outcome_obligations'] ?? null;
            if (!hash_equals($original['fingerprint'], (string) ($capture->context['outcome_obligation_fingerprint'] ?? ''))
                || !is_array($diagnosticPlan)
                || CommandCanonicalizer::canonicalize($diagnosticPlan) !== CommandCanonicalizer::canonicalize($original)
                || !is_array($capture->context['mixed_editorial_reconciliation'] ?? null)) {
                throw new \InvalidArgumentException('OUTCOME_SUPERSESSION_ORIGINAL_PLAN_UNVERIFIED');
            }
        }

        $owners = array_values(array_diff($original['owner_types'], ['wp_post']));
        $bindings = array_filter($original['owner_bindings'] ?? [],
            static fn (array $binding): bool => ($binding['type'] ?? '') !== 'wp_post');
        if ($owners === []) throw new \InvalidArgumentException('OUTCOME_SUPERSESSION_OWNER_REQUIRED');
        $dependencies = (array) ($original['dependency_owner_types'] ?? []);
        $removedBindings = array_keys(array_diff_key($original['owner_bindings'] ?? [], $bindings));
        if (in_array('wp_post', $dependencies, true)) {
            throw new \InvalidArgumentException('OUTCOME_SUPERSESSION_ARTICLE_DEPENDENCY_REMAINS');
        }
        if (!$includesArticle && $removedBindings !== []) {
            throw new \InvalidArgumentException('OUTCOME_SUPERSESSION_ORIGINAL_PLAN_UNVERIFIED');
        }
        foreach ($bindings as $binding) {
            if (array_intersect($removedBindings, (array) ($binding['dependencies'] ?? [])) !== []
                || in_array('wp_post', [$binding['endpoints']['source_type'] ?? '', $binding['endpoints']['target_type'] ?? ''], true)) {
                throw new \InvalidArgumentException('OUTCOME_SUPERSESSION_ARTICLE_DEPENDENCY_REMAINS');
            }
        }

        $capabilities = [];
        foreach ($owners as $type) $capabilities[$type] = ['public_capable' => in_array($type, ['specimen', 'product'], true)];
        $successor = (new OutcomeObligationCompiler())->compile($capture->captureId, [
            'intent' => 'MIXED',
            'child_intent' => in_array('media', $owners, true) ? 'MEDIA_ENRICHMENT' : '',
        ], [
            'owner_types' => $owners,
            'dependency_owner_types' => $dependencies,
            'owner_capabilities' => $capabilities,
            'owner_bindings' => $bindings,
            'request_fingerprint' => $capture->requestFingerprint,
            'public_request' => ($original['public_request'] ?? false) === true,
        ]);
        // Every dimension is inherited verbatim; only the withdrawn owner's
        // applicability changes. The new fingerprint binds this exact plan.
        if (!$includesArticle) $successor = $original;
        $successor['obligations'] = $original['obligations'];
        foreach (['canonical', 'public', 'frontend', 'homepage'] as $dimension) {
            $successor['recipe'][$dimension] = $original['obligations'][$dimension];
        }
        unset($successor['fingerprint']);

        $packet = [
            'capture_id' => $capture->captureId,
            'capture_revision' => $expectedRevision,
            'request_fingerprint' => $capture->requestFingerprint,
            'predecessor_fingerprint' => $original['fingerprint'],
            'reason' => $includesArticle ? 'INFERRED_ARTICLE_WITHDRAWN' : 'UNPLANNED_INFERRED_ARTICLE_BINDING_WITHDRAWN',
            'withdrawn_owner' => ['type' => 'wp_post', 'id' => $post->postId, 'state' => $post->status,
                'state_token' => $post->token],
            'successor' => $successor,
        ];
        $fingerprint = hash('sha256', CommandCanonicalizer::canonicalize($packet));
        $packet['fingerprint'] = $fingerprint;
        $packet['successor']['fingerprint'] = $fingerprint;
        return $packet;
    }
}
