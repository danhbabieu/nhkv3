<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Capture\CapturePurposePolicy;
use NHK\Core\Application\Capture\{AuthorityCaptureService, PlanReapprovalRequired};
use NHK\Core\Contracts\Capture\CaptureRepository;
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Capture\CapturePurpose;
use PHPUnit\Framework\TestCase;

final class ConversationalAuthorityCaptureTest extends TestCase
{
    public function test_legacy_editorial_packet_defaults_to_editorial(): void
    {
        self::assertSame(CapturePurpose::EDITORIAL, CapturePurposePolicy::resolve([]));
        self::assertSame(CapturePurpose::EDITORIAL, CapturePurposePolicy::resolve(['text' => 'Bài viết editorial.']));
    }

    public function test_authority_intent_requires_authority_or_mixed_purpose(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('AUTHORITY_PURPOSE_REQUIRED');

        CapturePurposePolicy::resolve(['authority_intent' => ['mode' => 'PLAN'], 'text' => 'Tạo thương hiệu Hermle.']);
    }

    public function test_apply_packet_requires_an_existing_capture_continuation(): void
    {
        $service = new AuthorityCaptureService(new AuthorityCaptureRepository(), static fn (array $input, CaptureRecord $capture): array => []);

        $this->expectExceptionMessage('AUTHORITY_CONTINUATION_REQUIRED');
        $service->execute(['idempotency_key' => 'apply-without-capture', 'purpose' => 'AUTHORITY', 'text' => 'Tạo thương hiệu Hermle.', 'authority_intent' => ['mode' => 'APPLY_APPROVED_PLAN', 'approved_plan_fingerprint' => str_repeat('a', 64), 'approved_candidate_ids' => ['candidate-hermle']]]);
    }

    public function test_editorial_purpose_with_authority_intent_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('AUTHORITY_PURPOSE_CONFLICT');

        CapturePurposePolicy::resolve([
            'purpose' => 'EDITORIAL',
            'authority_intent' => ['mode' => 'PLAN'],
            'text' => 'Tạo thương hiệu Hermle.',
        ]);
    }

    public function test_authority_and_mixed_purpose_are_closed_values(): void
    {
        self::assertSame(CapturePurpose::AUTHORITY, CapturePurposePolicy::resolve([
            'purpose' => 'AUTHORITY',
            'authority_intent' => ['mode' => 'PLAN'],
        ]));
        self::assertSame(CapturePurpose::MIXED, CapturePurposePolicy::resolve([
            'purpose' => 'MIXED',
            'authority_intent' => ['mode' => 'PLAN'],
            'text' => 'Hermle có nội dung editorial.',
        ]));
    }

    public function test_invalid_purpose_is_fail_closed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('AUTHORITY_PURPOSE_CONFLICT');

        CapturePurposePolicy::resolve(['purpose' => 'CLOCK_TYPE', 'text' => 'Không hợp lệ.']);
    }

    public function test_authority_capture_plans_without_creating_a_wordpress_post(): void
    {
        $captures = new AuthorityCaptureRepository();
        $plannerCalls = 0;
        $service = new AuthorityCaptureService(
            $captures,
            static function (array $input, CaptureRecord $capture) use (&$plannerCalls): array {
                ++$plannerCalls;
                return ['reuse' => [], 'create_candidates' => [['candidate_id' => 'candidate-brand-hermle']], 'plan_fingerprint' => str_repeat('a', 64)];
            },
        );

        $input = ['idempotency_key' => 'authority-hermle', 'purpose' => 'AUTHORITY', 'text' => 'Tạo thương hiệu Hermle.', 'authority_intent' => ['mode' => 'PLAN']];
        $first = $service->execute($input);
        $replay = $service->execute($input);

        self::assertSame(CapturePurpose::AUTHORITY->value, $first->context['purpose']);
        self::assertSame('AUTHORITY_PLANNED', $first->stage);
        self::assertSame('PLANNED', $first->status);
        self::assertNull($first->articleId);
        self::assertSame($first->captureId, $replay->captureId);
        self::assertSame(1, $plannerCalls);
    }

    public function test_authority_rename_candidate_survives_capture_persistence_and_reload(): void
    {
        $captures = new AuthorityCaptureRepository();
        $candidate = [
            'candidate_id' => 'candidate-rename', 'action' => 'RENAME', 'operation' => 'rename',
            'entity_type' => 'classification', 'canonical_uuid' => '54fae8ec-e7fd-4130-a9da-7469bcaacd29',
            'expected_revision' => 1, 'requested_delta' => ['name' => 'Mặt bát giác nằm'],
            'capture_id' => 'capture-bound', 'plan_fingerprint' => str_repeat('a', 64),
        ];
        $service = new AuthorityCaptureService($captures, static fn (array $input, CaptureRecord $capture): array => [
            'reuse' => [], 'create_candidates' => [], 'update_candidates' => [$candidate],
            'relation_candidates' => [], 'plan_fingerprint' => str_repeat('a', 64),
        ]);

        $planned = $service->execute([
            'idempotency_key' => 'rename-capture', 'purpose' => 'AUTHORITY',
            'authority_intent' => ['mode' => 'PLAN'],
        ]);
        $reloaded = $captures->findById($planned->captureId);

        self::assertNotNull($reloaded);
        self::assertSame($candidate, $reloaded->context['authority_plan']['update_candidates'][0]);
        self::assertSame($planned->captureId, $reloaded->captureId);
    }

    public function test_mixed_capture_creates_at_most_one_editorial_post_on_replay(): void
    {
        $captures = new AuthorityCaptureRepository();
        $posts = 0;
        $service = new AuthorityCaptureService(
            $captures,
            static fn (array $input, CaptureRecord $capture): array => ['reuse' => [], 'create_candidates' => [], 'plan_fingerprint' => str_repeat('b', 64)],
            static function (array $input, CaptureRecord $capture) use (&$posts): array {
                ++$posts;
                return ['post_id' => 501, 'state_token' => 'editorial-state'];
            },
        );

        $input = ['idempotency_key' => 'mixed-hermle', 'purpose' => 'MIXED', 'text' => 'Hermle có nội dung editorial.', 'authority_intent' => ['mode' => 'PLAN']];
        $first = $service->execute($input);
        $replay = $service->execute($input);

        self::assertSame(CapturePurpose::MIXED->value, $first->context['purpose']);
        self::assertSame(501, $first->articleId);
        self::assertSame($first->captureId, $replay->captureId);
        self::assertSame(1, $posts);
    }

    public function test_structured_catalogue_plan_creates_no_article_without_explicit_intent(): void
    {
        foreach (['specimen', 'product'] as $type) {
            $service = new AuthorityCaptureService(
                new AuthorityCaptureRepository(),
                static fn (): array => ['create_candidates' => [['candidate_id' => $type,
                    'entity_type' => $type, 'proposed_stable_key' => 'fixture-' . $type]], 'plan_fingerprint' => str_repeat('c', 64)],
                static fn (): array => throw new \LogicException('An Article draft must not be created'),
            );
            $capture = $service->execute(['purpose' => 'MIXED', 'idempotency_key' => 'fixture-' . $type,
                'text' => 'Giới thiệu hồ sơ. Chi tiết nguồn đang cập nhật.', 'authority_intent' => ['mode' => 'PLAN']]);
            self::assertNull($capture->articleId);
            self::assertContains($type, $capture->context['outcome_obligations']['owner_types']);
        }
    }

    public function test_mixed_catalogue_outcome_binds_planned_owners_and_requires_public_readback(): void
    {
        $candidates = [
            ['candidate_id' => 'specimen', 'entity_type' => 'specimen', 'action' => 'CREATE', 'proposed_stable_key' => 'nhk:specimen:fixture'],
            ['candidate_id' => 'product', 'entity_type' => 'product', 'action' => 'CREATE', 'dependencies' => ['specimen']],
        ];
        $service = new AuthorityCaptureService(
            new AuthorityCaptureRepository(),
            static fn (): array => ['create_candidates' => $candidates, 'plan_fingerprint' => str_repeat('a', 64)],
        );

        $capture = $service->execute(['idempotency_key' => 'mixed-catalogue-public', 'purpose' => 'MIXED',
            'intent' => 'MEDIA_ENRICHMENT', 'authority_intent' => ['mode' => 'PLAN'], 'publish' => true]);
        $outcome = $capture->context['outcome_obligations'];

        self::assertSame(['media', 'product', 'specimen'], $outcome['owner_types']);
        self::assertSame(['specimen'], $outcome['owner_bindings']['product']['dependencies']);
        self::assertSame('nhk:specimen:fixture', $outcome['owner_bindings']['specimen']['stable_key']);
        self::assertSame('REQUIRED', $outcome['obligations']['governance']['class']);
        self::assertSame('REQUIRED', $outcome['obligations']['public']['class']);
        self::assertSame('REQUIRED', $outcome['obligations']['frontend']['class']);
        self::assertNull($capture->articleId);
    }

    public function test_mixed_knowledge_delta_does_not_require_an_article_draft(): void
    {
        $captures = new AuthorityCaptureRepository();
        $editorialCalls = 0;
        $service = new AuthorityCaptureService(
            $captures,
            static fn (array $input, CaptureRecord $capture): array => [
                'reuse' => [],
                'create_candidates' => [['candidate_id' => 'candidate-knowledge-subject']],
                'plan_fingerprint' => str_repeat('d', 64),
            ],
            static function () use (&$editorialCalls): array {
                ++$editorialCalls;
                throw new \LogicException('KNOWLEDGE_DELTA must not invoke the Article owner');
            },
        );

        $planned = $service->execute([
            'idempotency_key' => 'mixed-knowledge-delta',
            'purpose' => 'MIXED',
            'intent' => 'KNOWLEDGE_DELTA',
            'text' => 'ÔĐô 24 có cấu hình côn và búa cần bổ sung.',
            'subject_hints' => ['ÔĐô 24'],
            'authority_intent' => ['mode' => 'PLAN'],
        ]);

        self::assertNull($planned->articleId);
        self::assertSame('PLANNED', $planned->status);
        self::assertSame(0, $editorialCalls);
    }

    public function test_mixed_knowledge_delta_reconciles_on_same_capture_after_authority_apply(): void
    {
        $captures = new AuthorityCaptureRepository();
        $editorialCalls = 0;
        $continuationCalls = 0;
        $service = new AuthorityCaptureService(
            $captures,
            static fn (array $input, CaptureRecord $capture): array => [
                'reuse' => [[
                    'candidate_id' => 'candidate-knowledge-subject',
                    'action' => 'REUSE',
                    'entity_type' => 'model',
                    'canonical_uuid' => '11111111-1111-4111-8111-111111111111',
                    'canonical_revision' => 2,
                ]],
                'plan_fingerprint' => str_repeat('e', 64),
            ],
            static function () use (&$editorialCalls): array {
                ++$editorialCalls;
                throw new \LogicException('KNOWLEDGE_DELTA must not invoke the Article owner');
            },
            static fn (CaptureRecord $capture, array $plan, array $ids): array => [
                'status' => 'APPLIED',
                'reused_candidates' => [[
                    'candidate_id' => 'candidate-knowledge-subject',
                    'canonical_readback' => [
                        'canonical_id' => '11111111-1111-4111-8111-111111111111',
                        'revision' => 2,
                    ],
                ]],
            ],
            static function (CaptureRecord $capture, array $result) use (&$continuationCalls): array {
                ++$continuationCalls;
                return ['status' => 'RECONCILED', 'capture_id' => $capture->captureId];
            },
        );

        $planned = $service->execute([
            'idempotency_key' => 'mixed-knowledge-delta-apply',
            'purpose' => 'MIXED',
            'intent' => 'KNOWLEDGE_DELTA',
            'text' => 'FFR có cấu hình côn và búa cần bổ sung.',
            'subject_hints' => ['FFR'],
            'authority_intent' => ['mode' => 'PLAN'],
        ]);
        $applied = $service->continueWithApproval($planned->captureId, [
            'authority_intent' => [
                'mode' => 'APPLY_APPROVED_PLAN',
                'approved_plan_fingerprint' => str_repeat('e', 64),
                'approved_candidate_ids' => ['candidate-knowledge-subject'],
            ],
        ]);

        self::assertNull($applied->articleId);
        self::assertSame('APPLIED', $applied->status);
        self::assertSame(0, $editorialCalls);
        self::assertSame(1, $continuationCalls);
        self::assertSame('RECONCILED', $applied->context['mixed_editorial_reconciliation']['status']);
    }

    public function test_relationship_only_capture_never_invokes_editorial_owner_for_any_admission_purpose(): void
    {
        foreach ([null, 'AUTHORITY', 'MIXED'] as $ordinal => $purpose) {
            $captures = new AuthorityCaptureRepository();
            $editorialCalls = 0;
            $mixedContinuationCalls = 0;
            $service = new AuthorityCaptureService(
                $captures,
                static fn (array $input, CaptureRecord $capture): array => [
                    'relation_candidates' => [[
                        'candidate_id' => 'relationship-add',
                        'entity_type' => 'relation',
                        'action' => 'CREATE',
                        'source_type' => 'model',
                        'source_uuid' => 'source-' . $ordinal,
                        'predicate' => 'model_of',
                        'target_type' => 'brand',
                        'target_uuid' => 'target-' . $ordinal,
                    ]],
                    'relation_reuse' => [],
                    'plan_fingerprint' => str_repeat((string) ($ordinal + 1), 64),
                ],
                static function () use (&$editorialCalls): array {
                    ++$editorialCalls;
                    throw new \LogicException('relationship-only Capture must not create an Article');
                },
                static fn (CaptureRecord $capture, array $plan, array $ids): array => [
                    'status' => 'APPLIED',
                    'proposal_ids' => ['proposal-' . $ordinal],
                    'apply_results' => [['canonical_id' => 'edge-' . $ordinal, 'canonical_readback' => ['canonical_id' => 'edge-' . $ordinal, 'revision' => 1]]],
                    'canonical_readback' => ['canonical_id' => 'edge-' . $ordinal, 'revision' => 1],
                ],
                static function () use (&$mixedContinuationCalls): array {
                    ++$mixedContinuationCalls;
                    throw new \LogicException('relationship-only Capture must not continue editorial reconciliation');
                },
            );
            $input = [
                'idempotency_key' => 'relationship-only-purpose-' . $ordinal,
                'relationship_operations' => [['operation' => 'ADD']],
            ];
            if ($purpose !== null) $input['purpose'] = $purpose;

            $planned = $service->execute($input);
            $applied = $service->continueWithApproval($planned->captureId, [
                'authority_intent' => [
                    'mode' => 'APPLY_APPROVED_PLAN',
                    'approved_plan_fingerprint' => $planned->context['plan_fingerprint'],
                    'approved_candidate_ids' => ['relationship-add'],
                ],
            ]);

            self::assertNull($planned->articleId);
            self::assertNull($applied->articleId);
            self::assertSame('APPLIED', $applied->status);
            self::assertSame(0, $editorialCalls);
            self::assertSame(0, $mixedContinuationCalls);
            self::assertSame('COMPLETE', $applied->context['authority_result']['result']['completion']['canonical_state']);
            self::assertTrue($applied->context['authority_result']['result']['completion']['canonical_readback_verified']);
            self::assertTrue($applied->context['authority_result']['result']['completion']['complete']);
        }
    }

    public function test_entity_reuse_only_skips_staging_scope_and_completes_from_reuse_readback(): void
    {
        $captures = new AuthorityCaptureRepository();
        $canonicalId = '143ee093-5bc0-409f-a4ce-af559d18f16f';
        $plannerCalls = 0;
        $scopeCalls = 0;
        $applyCalls = 0;
        $service = new AuthorityCaptureService(
            $captures,
            static function (array $input, CaptureRecord $capture) use (&$plannerCalls, $canonicalId): array {
                ++$plannerCalls;
                return [
                'reuse' => [[
                    'candidate_id' => 'candidate-sonodo',
                    'action' => 'REUSE',
                    'entity_type' => 'music',
                    'canonical_uuid' => $canonicalId,
                    'canonical_revision' => 3,
                ]],
                'create_candidates' => [], 'update_candidates' => [], 'relation_candidates' => [], 'relation_reuse' => [],
                'plan_fingerprint' => str_repeat('a', 64),
                ];
            },
            null,
            static function (CaptureRecord $capture, array $plan, array $ids) use (&$applyCalls, $canonicalId): array {
                ++$applyCalls;
                return [
                    'status' => 'APPLIED', 'proposal_ids' => [], 'apply_results' => [], 'idempotent' => true,
                    'reused_candidates' => [[
                        'candidate_id' => 'candidate-sonodo', 'entity_type' => 'music', 'status' => 'REUSED_VERIFIED',
                        'canonical_id' => $canonicalId,
                        'canonical_readback' => ['canonical_id' => $canonicalId, 'entity_type' => 'music', 'revision' => 3],
                        'idempotent' => true,
                    ]],
                ];
            },
            null,
            null,
            static function () use (&$scopeCalls): array {
                ++$scopeCalls;
                throw new \LogicException('reuse-only plan must not issue a staging scope');
            },
        );

        $planned = $service->execute([
            'idempotency_key' => 'reuse-only-sonodo', 'purpose' => 'AUTHORITY',
            'authority_intent' => ['mode' => 'PLAN'],
        ]);
        $applied = $service->continueWithApproval($planned->captureId, [
            'authority_intent' => [
                'mode' => 'APPLY_APPROVED_PLAN',
                'approved_plan_fingerprint' => str_repeat('a', 64),
                'approved_candidate_ids' => ['candidate-sonodo'],
            ],
        ]);

        self::assertSame(0, $scopeCalls);
        self::assertSame(1, $applyCalls);
        self::assertSame('APPLIED', $applied->status);
        self::assertSame('AUTHORITY_APPLIED', $applied->stage);
        self::assertSame([], $applied->context['authority_result']['result']['proposal_ids']);
        self::assertTrue($applied->context['authority_result']['result']['idempotent']);
        self::assertSame($canonicalId, $applied->context['authority_result']['result']['reused_candidates'][0]['canonical_id']);
        self::assertTrue($applied->context['authority_result']['result']['completion']['canonical_readback_verified']);
        self::assertTrue($applied->context['authority_result']['result']['completion']['complete']);
        $replay = $service->continueWithApproval($planned->captureId, ['authority_intent' => [
            'mode' => 'APPLY_APPROVED_PLAN', 'approved_plan_fingerprint' => str_repeat('a', 64), 'approved_candidate_ids' => ['candidate-sonodo'],
        ]]);
        self::assertSame($applied->revision, $replay->revision);
        self::assertSame(2, $plannerCalls);
        self::assertSame(1, $applyCalls);
    }

    public function test_mixed_reuse_and_update_still_issues_scope_for_the_mutation(): void
    {
        $captures = new AuthorityCaptureRepository();
        $scopeCalls = 0;
        $scopeSeenByApply = null;
        $service = new AuthorityCaptureService(
            $captures,
            static fn (array $input, CaptureRecord $capture): array => [
                'reuse' => [['candidate_id' => 'candidate-reuse', 'action' => 'REUSE', 'entity_type' => 'music', 'canonical_uuid' => '143ee093-5bc0-409f-a4ce-af559d18f16f']],
                'create_candidates' => [],
                'update_candidates' => [['candidate_id' => 'candidate-update', 'action' => 'UPDATE', 'entity_type' => 'music', 'canonical_uuid' => '143ee093-5bc0-409f-a4ce-af559d18f16f']],
                'relation_candidates' => [], 'relation_reuse' => [], 'plan_fingerprint' => str_repeat('b', 64),
            ],
            null,
            static function (CaptureRecord $capture, array $plan, array $ids, ?array $scope = null) use (&$scopeSeenByApply): array {
                $scopeSeenByApply = $scope;
                return ['status' => 'APPLIED', 'proposal_ids' => ['proposal-update'], 'apply_results' => [['canonical_id' => '143ee093-5bc0-409f-a4ce-af559d18f16f', 'canonical_readback' => ['canonical_id' => '143ee093-5bc0-409f-a4ce-af559d18f16f']]]];
            },
            null,
            null,
            static function () use (&$scopeCalls): array {
                ++$scopeCalls;
                return ['approved' => true, 'operation_family' => 'governed_authority_plan'];
            },
        );

        $planned = $service->execute(['idempotency_key' => 'mixed-reuse-update', 'purpose' => 'AUTHORITY', 'authority_intent' => ['mode' => 'PLAN']]);
        $service->continueWithApproval($planned->captureId, ['authority_intent' => [
            'mode' => 'APPLY_APPROVED_PLAN', 'approved_plan_fingerprint' => str_repeat('b', 64),
            'approved_candidate_ids' => ['candidate-reuse', 'candidate-update'],
        ]]);

        self::assertSame(1, $scopeCalls);
        self::assertSame(['approved' => true, 'operation_family' => 'governed_authority_plan'], $scopeSeenByApply);
    }

    public function test_relation_reuse_only_keeps_idempotent_completion_without_scope_or_proposal(): void
    {
        $captures = new AuthorityCaptureRepository();
        $scopeCalls = 0;
        $edgeId = 'edge-sonodo-brand';
        $service = new AuthorityCaptureService(
            $captures,
            static fn (array $input, CaptureRecord $capture): array => [
                'reuse' => [], 'create_candidates' => [], 'update_candidates' => [], 'relation_candidates' => [],
                'relation_reuse' => [[
                    'candidate_id' => 'relation-reuse-sonodo', 'action' => 'REUSE', 'entity_type' => 'relation',
                    'canonical_id' => $edgeId, 'revision' => 4, 'source_type' => 'music', 'target_type' => 'brand', 'predicate' => 'about',
                ]],
                'plan_fingerprint' => str_repeat('d', 64),
            ],
            null,
            static fn (CaptureRecord $capture, array $plan, array $ids): array => [
                'status' => 'APPLIED', 'proposal_ids' => [], 'apply_results' => [], 'idempotent' => true,
                'reused_candidates' => [[
                    'candidate_id' => 'relation-reuse-sonodo', 'entity_type' => 'relation', 'status' => 'REUSED_VERIFIED',
                    'canonical_id' => $edgeId, 'canonical_readback' => ['canonical_id' => $edgeId, 'entity_type' => 'relation', 'revision' => 4],
                ]],
                'reused_relations' => [['candidate_id' => 'relation-reuse-sonodo']],
            ],
            null,
            null,
            static function () use (&$scopeCalls): array {
                ++$scopeCalls;
                throw new \LogicException('relation reuse must not issue a staging scope');
            },
        );

        $planned = $service->execute(['idempotency_key' => 'relation-reuse-only', 'purpose' => 'AUTHORITY', 'authority_intent' => ['mode' => 'PLAN']]);
        $applied = $service->continueWithApproval($planned->captureId, ['authority_intent' => [
            'mode' => 'APPLY_APPROVED_PLAN', 'approved_plan_fingerprint' => str_repeat('d', 64), 'approved_candidate_ids' => ['relation-reuse-sonodo'],
        ]]);

        self::assertSame(0, $scopeCalls);
        self::assertSame([], $applied->context['authority_result']['result']['proposal_ids']);
        self::assertTrue($applied->context['authority_result']['result']['idempotent']);
        self::assertTrue($applied->context['authority_result']['result']['completion']['complete']);
        self::assertSame('COMPLETE', $applied->context['authority_result']['result']['completion']['canonical_state']);
    }

    public function test_supplemental_authority_plan_preserves_existing_capture_and_commercial_omissions(): void
    {
        $service = new AuthorityCaptureService(
            new AuthorityCaptureRepository(),
            static function (array $input): array {
                $request = $input['authority_intent']['requests'][0] ?? null;
                return ['plan_fingerprint' => str_repeat('a', 64), 'create_candidates' => $request === null ? [] : [[
                    'candidate_id' => 'new-offer', 'entity_type' => $request['entity_type'],
                    'entity_payload' => $request['payload_delta'] ?? [],
                ]]];
            },
            static fn (): array => ['post_id' => 55],
            static fn (): array => ['status' => 'APPLIED'],
        );
        $initial = $service->execute(['idempotency_key' => 'mixed-base', 'purpose' => 'MIXED', 'authority_intent' => ['mode' => 'PLAN']]);
        $existing = $service->continueWithApproval($initial->captureId, ['authority_intent' => [
            'mode' => 'APPLY_APPROVED_PLAN', 'approved_plan_fingerprint' => str_repeat('a', 64),
            'approved_candidate_ids' => ['original-candidate'],
        ]]);
        $input = ['idempotency_key' => 'mixed-offer', 'authority_intent' => [
            'mode' => 'PLAN', 'expected_capture_revision' => $existing->revision,
            'requests' => [['entity_type' => 'product', 'name' => 'Hồ sơ chào bán thử nghiệm', 'allow_create' => true]],
        ]];
        $plan = $service->planSupplement($existing->captureId, $input);
        self::assertSame($plan, $service->planSupplement($existing->captureId, $input));
        self::assertSame($existing->captureId, $plan['supplemental_plan']['capture_id']);
        self::assertSame([], $plan['supplemental_plan']['candidates'][0]['entity_payload']);
        self::assertNotSame(str_repeat('a', 64), $plan['supplemental_plan']['plan_fingerprint']);
    }

    public function test_supplemental_graph_plan_preserves_original_authority_approval_and_replays_once(): void
    {
        $captures = new AuthorityCaptureRepository();
        $applies = 0;
        $service = new AuthorityCaptureService(
            $captures,
            static function (array $input): array {
                if (!isset($input['_supplemental_planning_revision'])) return ['plan_fingerprint' => str_repeat('a', 64)];
                return ['plan_fingerprint' => str_repeat('b', 64), 'relation_candidates' => [
                    ['candidate_id' => 'edge-a', 'entity_type' => 'relation', 'predicate' => 'lists_specimen'],
                ]];
            },
            static fn (): array => ['post_id' => 55],
            static function () use (&$applies): array {
                ++$applies;
                return ['status' => 'APPLIED'];
            },
        );
        $original = $service->execute(['purpose' => 'MIXED', 'idempotency_key' => 'original', 'authority_intent' => ['mode' => 'PLAN']]);
        $original = $service->continueWithApproval($original->captureId, ['authority_intent' => [
            'mode' => 'APPLY_APPROVED_PLAN', 'approved_candidate_ids' => ['original-candidate'], 'approved_plan_fingerprint' => str_repeat('a', 64),
        ]]);
        $supplementInput = [
            'idempotency_key' => 'supplement', 'authority_intent' => ['expected_capture_revision' => $original->revision],
            'relationship_operations' => [['operation' => 'ADD', 'predicate' => 'lists_specimen',
                'provenance' => 'EXPLICIT_USER_KNOWLEDGE', 'evidence_refs' => [['evidence_id' => \NHK\Core\Shared\Uuid\UuidCodec::newV7()]]]],
        ];
        $preview = $service->previewSupplement($original->captureId, $supplementInput);
        self::assertSame($original->revision, $captures->findById($original->captureId)?->revision, 'Owner preview must not persist a second Capture plan.');
        $packet = $service->planSupplement($original->captureId, $supplementInput);
        self::assertSame($preview['supplemental_plan']['plan_fingerprint'], $packet['supplemental_plan']['plan_fingerprint']);
        $approval = ['authority_intent' => ['mode' => 'APPLY_APPROVED_PLAN', 'expected_capture_revision' => $packet['capture_revision'],
            'approved_plan_fingerprint' => $packet['supplemental_plan']['plan_fingerprint'], 'approved_candidate_ids' => ['edge-a']]];
        $applied = $service->continueWithApproval($original->captureId, $approval);
        $replayed = $service->continueWithApproval($original->captureId, $approval);

        self::assertSame(2, $applies);
        self::assertSame($applied->revision, $replayed->revision);
        self::assertSame($original->requestFingerprint, $applied->requestFingerprint);
        self::assertSame($original->context['authority_result'], $applied->context['authority_result']);
        self::assertSame('APPLIED', $applied->context['authority_supplemental_plan']['result']['status']);
    }

    public function test_initial_authority_approval_accepts_matching_capture_revision_guard(): void
    {
        $captures = new AuthorityCaptureRepository();
        $service = new AuthorityCaptureService(
            $captures,
            static fn (): array => ['create_candidates' => [['candidate_id' => 'candidate-revision']], 'plan_fingerprint' => str_repeat('c', 64)],
            null,
            static fn (): array => ['status' => 'APPLIED'],
        );
        $planned = $service->execute([
            'purpose' => 'AUTHORITY',
            'idempotency_key' => 'revision-bound-approval',
            'authority_intent' => ['mode' => 'PLAN'],
        ]);

        $applied = $service->continueWithApproval($planned->captureId, [
            'authority_intent' => [
                'mode' => 'APPLY_APPROVED_PLAN',
                'expected_capture_revision' => $planned->revision,
                'approved_plan_fingerprint' => str_repeat('c', 64),
                'approved_candidate_ids' => ['candidate-revision'],
            ],
        ]);

        self::assertSame('APPLIED', $applied->status);
        self::assertSame($planned->revision + 1, $applied->revision);
    }

    public function test_same_approval_is_replanned_when_pending_policy_contract_changes(): void
    {
        $captures = new AuthorityCaptureRepository();
        $calls = 0;
        $service = new AuthorityCaptureService(
            $captures,
            static function (array $input, CaptureRecord $capture) use (&$calls): array {
                ++$calls;
                return ['reuse' => [], 'create_candidates' => [['candidate_id' => 'candidate-hermle']], 'plan_fingerprint' => $calls === 1 ? str_repeat('a', 64) : str_repeat('b', 64)];
            },
            null,
            static function (): array { return ['status' => 'APPLIED']; },
        );
        $first = $service->execute(['idempotency_key' => 'pending-policy-change', 'purpose' => 'AUTHORITY', 'text' => 'Tạo thương hiệu Hermle.', 'authority_intent' => ['mode' => 'PLAN']]);

        try {
            $service->continueWithApproval($first->captureId, ['authority_intent' => ['mode' => 'APPLY_APPROVED_PLAN', 'approved_plan_fingerprint' => str_repeat('a', 64), 'approved_candidate_ids' => ['candidate-hermle']]]);
            self::fail('Expected a fresh reapproval packet.');
        } catch (PlanReapprovalRequired $error) {
            self::assertSame('PLAN_REAPPROVAL_REQUIRED', $error->getMessage());
            self::assertSame($first->captureId, $error->packet['capture_id']);
            self::assertSame(str_repeat('b', 64), $error->packet['plan_fingerprint']);
            self::assertSame(['candidate-hermle'], $error->packet['candidate_ids']);
            self::assertArrayHasKey('candidates', $error->packet);
            self::assertArrayHasKey('dependencies', $error->packet);
            self::assertSame([], $error->packet['blockers']);
        }
    }

    public function test_mixed_approval_invokes_same_capture_reconciliation_after_apply(): void
    {
        $captures = new AuthorityCaptureRepository();
        $reconciled = [];
        $service = new AuthorityCaptureService(
            $captures,
            static fn (array $input, CaptureRecord $capture): array => ['reuse' => [], 'create_candidates' => [['candidate_id' => 'candidate-hermle']], 'plan_fingerprint' => str_repeat('c', 64)],
            static fn (array $input, CaptureRecord $capture): array => ['post_id' => 901, 'state_token' => 'draft-token'],
            static fn (CaptureRecord $capture, array $plan, array $ids): array => ['status' => 'APPLIED', 'canonical_readback' => ['brand' => 'verified']],
            static function (CaptureRecord $capture, array $result) use (&$reconciled): array {
                $reconciled[] = [$capture->captureId, $result['status']];
                $continued = new CaptureRecord($capture->captureId, $capture->idempotencyKey, $capture->requestFingerprint, 'COMPOSED', 'PARTIAL', $capture->articleId, $capture->articleStateToken, $capture->assets, $capture->context + ['editorial_reconciled' => true], $capture->diagnostics, $capture->phaseReceipts, $capture->revision + 3, $capture->createdAt, $capture->updatedAt);
                return ['status' => 'RECONCILED_ON_SAME_CAPTURE', 'post_id' => $capture->articleId, 'capture_record' => $continued];
            },
        );
        $first = $service->execute(['idempotency_key' => 'mixed-reconciliation', 'purpose' => 'MIXED', 'text' => 'Hermle có nội dung editorial.', 'authority_intent' => ['mode' => 'PLAN']]);
        $done = $service->continueWithApproval($first->captureId, ['authority_intent' => ['mode' => 'APPLY_APPROVED_PLAN', 'approved_plan_fingerprint' => str_repeat('c', 64), 'approved_candidate_ids' => ['candidate-hermle']]]);

        self::assertSame('RECONCILED_ON_SAME_CAPTURE', $done->context['mixed_editorial_reconciliation']['status']);
        self::assertSame([[$first->captureId, 'APPLIED']], $reconciled);
        self::assertTrue($done->context['editorial_reconciled']);
        self::assertSame(6, $done->revision);
        self::assertSame(901, $done->articleId);
    }

    public function test_changed_typed_relation_request_with_same_idempotency_key_is_a_capture_conflict(): void
    {
        $captures = new AuthorityCaptureRepository();
        $service = new AuthorityCaptureService($captures, static fn (array $input, CaptureRecord $capture): array => [
            'relation_candidates' => [['candidate_id' => 'relation-' . ($input['authority_intent']['relation_intents'][0]['target_uuid'] ?? '')]],
            'plan_fingerprint' => str_repeat('d', 64),
        ]);
        $base = ['source_type' => 'classification', 'source_uuid' => '01a07cbc-3595-7e63-8c1b-5b308c644125', 'predicate' => 'about', 'target_type' => 'knowledge', 'target_uuid' => '01a08156-c400-7739-a40f-61185cd62fcd'];
        $input = ['idempotency_key' => 'typed-relation-conflict', 'purpose' => 'AUTHORITY', 'text' => '', 'authority_intent' => ['mode' => 'PLAN', 'relation_intents' => [$base]]];
        $first = $service->execute($input);
        $changed = $input;
        $changed['authority_intent']['relation_intents'][0]['target_uuid'] = '01a08156-c400-7739-a40f-61185cd62fce';
        $conflict = $service->execute($changed);

        self::assertSame($first->captureId, $conflict->captureId);
        self::assertSame('IDEMPOTENCY_CONFLICT', $conflict->status);
        self::assertSame('CAPTURE_IDEMPOTENCY_KEY_REUSED', $conflict->diagnostics['failure']['code']);
    }

    public function test_typed_relation_intent_is_preserved_across_approval_replan(): void
    {
        $captures = new AuthorityCaptureRepository();
        $seen = [];
        $intent = ['source_type' => 'classification', 'source_uuid' => '01a07cbc-3595-7e63-8c1b-5b308c644125', 'predicate' => 'about', 'target_type' => 'knowledge', 'target_uuid' => '01a08156-c400-7739-a40f-61185cd62fcd'];
        $service = new AuthorityCaptureService(
            $captures,
            static function (array $input, CaptureRecord $capture) use (&$seen, $intent): array {
                $seen[] = $input['authority_intent']['relation_intents'];
                return ['relation_candidates' => [['candidate_id' => 'typed-relation']], 'plan_fingerprint' => str_repeat('e', 64)];
            },
            null,
            static fn (CaptureRecord $capture, array $plan, array $ids): array => ['status' => 'APPLIED'],
        );
        $input = ['idempotency_key' => 'typed-relation-replan', 'purpose' => 'AUTHORITY', 'text' => 'prose must not alter relation', 'authority_intent' => ['mode' => 'PLAN', 'relation_intents' => [$intent]]];
        $first = $service->execute($input);
        $service->continueWithApproval($first->captureId, ['authority_intent' => ['mode' => 'APPLY_APPROVED_PLAN', 'approved_plan_fingerprint' => str_repeat('e', 64), 'approved_candidate_ids' => ['typed-relation']]]);

        self::assertCount(2, $seen);
        self::assertSame($seen[0], $seen[1]);
        self::assertSame($intent, $seen[1][0]);
    }
}

final class AuthorityCaptureRepository implements CaptureRepository
{
    /** @var array<string,CaptureRecord> */
    private array $records = [];

    public function findByIdempotencyKey(string $key): ?CaptureRecord { return $this->records[$key] ?? null; }

    public function findById(string $captureId): ?CaptureRecord
    {
        foreach ($this->records as $record) if ($record->captureId === $captureId) return $record;
        return null;
    }

    public function create(CaptureRecord $record): CaptureRecord { return $this->records[$record->idempotencyKey] ??= $record; }

    public function save(CaptureRecord $record): CaptureRecord { return $this->records[$record->idempotencyKey] = $record; }
}
