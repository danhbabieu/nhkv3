<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Completion\OutcomePlanSupersession;
use NHK\Core\Domain\Article\EditorialPostState;
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Shared\Uuid\UuidCodec;
use PHPUnit\Framework\TestCase;

final class OutcomePlanSupersessionTest extends TestCase
{
    public function test_plan_preserves_history_and_obligations_with_deterministic_revision_binding(): void
    {
        [$capture, $post] = $this->fixture();
        $planner = new OutcomePlanSupersession();
        $plan = $planner->planWithdrawInferredArticle($capture, 7, $post);

        self::assertSame($plan, $planner->planWithdrawInferredArticle($capture, 7, $post));
        self::assertSame(['media', 'specimen'], $plan['successor']['owner_types']);
        self::assertSame(['wp_post', 'media', 'specimen'], $capture->context['outcome_obligations']['owner_types']);
        self::assertSame($capture->context['outcome_obligations']['obligations'], $plan['successor']['obligations']);
        self::assertSame($post->token, $plan['withdrawn_owner']['state_token']);
        self::assertSame(7, $plan['capture_revision']);
        self::assertNotSame($plan['predecessor_fingerprint'], $plan['fingerprint']);
    }

    public function test_detaches_unplanned_inferred_article_without_changing_the_canonical_authority_plan(): void
    {
        [$capture, $post] = $this->fixture();
        $context = $capture->context;
        $original = $context['outcome_obligations'];
        $original['owner_types'] = ['media', 'specimen'];
        unset($original['owner_bindings']['article']);
        $original['recipe'] = array_intersect_key($original['obligations'], array_flip(['canonical', 'public', 'frontend', 'homepage']));
        $context['outcome_obligations'] = $original;
        $context['outcome_obligation_fingerprint'] = $original['fingerprint'];
        $context['mixed_editorial_reconciliation'] = ['status' => 'RECONCILED'];
        $persisted = new CaptureRecord($capture->captureId, $capture->idempotencyKey, $capture->requestFingerprint,
            $capture->stage, $capture->status, $post->postId, context: $context,
            diagnostics: ['outcome_obligations' => $original], revision: 7);

        $planner = new OutcomePlanSupersession();
        $packet = $planner->planWithdrawInferredArticle($persisted, 7, $post);
        self::assertSame('UNPLANNED_INFERRED_ARTICLE_BINDING_WITHDRAWN', $packet['reason']);
        $successor = $packet['successor'];
        $successor['fingerprint'] = $original['fingerprint'];
        ksort($original);
        ksort($successor);
        self::assertSame($original, $successor);

        $context['outcome_obligation_fingerprint'] = str_repeat('f', 64);
        $conflicted = new CaptureRecord($capture->captureId, $capture->idempotencyKey, $capture->requestFingerprint,
            $capture->stage, $capture->status, $post->postId, context: $context,
            diagnostics: ['outcome_obligations' => $original], revision: 7);
        $this->expectExceptionMessage('OUTCOME_SUPERSESSION_ORIGINAL_PLAN_UNVERIFIED');
        $planner->planWithdrawInferredArticle($conflicted, 7, $post);
    }

    public function test_stale_revision_is_rejected(): void
    {
        [$capture, $post] = $this->fixture();
        $this->expectExceptionMessage('OUTCOME_SUPERSESSION_STALE_REVISION');
        (new OutcomePlanSupersession())->planWithdrawInferredArticle($capture, 6, $post);
    }

    public function test_explicit_article_cannot_be_withdrawn_by_inference_correction(): void
    {
        [$capture, $post] = $this->fixture(requestedIntent: 'TEXT_ARTICLE');
        $this->expectExceptionMessage('OUTCOME_SUPERSESSION_ARTICLE_INTENT_UNVERIFIED');
        (new OutcomePlanSupersession())->planWithdrawInferredArticle($capture, 7, $post);
    }

    public function test_nonwithdrawn_article_is_rejected(): void
    {
        [$capture, $post] = $this->fixture(postStatus: 'draft');
        $this->expectExceptionMessage('OUTCOME_SUPERSESSION_ARTICLE_LIFECYCLE_UNVERIFIED');
        (new OutcomePlanSupersession())->planWithdrawInferredArticle($capture, 7, $post);
    }

    private function fixture(string $requestedIntent = '', string $postStatus = 'trash'): array
    {
        $id = UuidCodec::newV7();
        $request = str_repeat('a', 64);
        $required = ['class' => 'REQUIRED', 'reason' => 'FIXTURE'];
        $post = new EditorialPostState(22, '1:22', 'post', $postStatus, 'Draft', '', '', '', '', 0, 0);
        $capture = new CaptureRecord($id, 'capture-fixture', $request, 'SEMANTICS_RECONCILED', 'PARTIAL', 22, context: [
            'purpose' => 'MIXED',
            'content_intent' => ['intent' => 'IMAGE_ARTICLE', 'source' => 'HEURISTIC'],
            'planning_input' => ['intent' => $requestedIntent],
            'authority_plan' => ['create_candidates' => [['entity_type' => 'specimen']]],
            'outcome_obligations' => [
                'capture_id' => $id, 'request_fingerprint' => $request, 'fingerprint' => str_repeat('b', 64),
                'owner_types' => ['wp_post', 'media', 'specimen'],
                'owner_bindings' => ['article' => ['type' => 'wp_post'], 'object' => ['type' => 'specimen']],
                'obligations' => array_fill_keys(['canonical', 'public', 'frontend', 'homepage', 'relations', 'governance', 'publication'], $required),
            ],
        ], revision: 7);
        return [$capture, $post];
    }
}
