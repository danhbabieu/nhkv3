<?php
declare(strict_types=1);

namespace NHK\Core\Application\Governance;

use NHK\Core\Application\Runtime\{SemanticWritePolicy, SemanticWritePolicyResolver};
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Governance\{CommandCanonicalizer, Proposal};

/** Admission owned by one authenticated wp-admin POST, never by the input packet. */
final class ProductionSpecimenCreation
{
    private static ?self $active = null;
    private ?array $candidate = null;

    private function __construct(private array $packet, private int $actor) {}

    public static function available(): bool
    {
        $writePolicy = new SemanticWritePolicyResolver();
        if (!defined('NHK_PRODUCTION_ADMIN_SPECIMEN_CREATION') || constant('NHK_PRODUCTION_ADMIN_SPECIMEN_CREATION') !== true
            || !function_exists('is_admin') || !is_admin() || (defined('REST_REQUEST') && REST_REQUEST)
            || $writePolicy->environment() !== 'production'
            || $writePolicy->resolve() === SemanticWritePolicy::PROJECT_BUILD
            || untrailingslashit(home_url('/')) !== 'https://nhakho.vn'
            || untrailingslashit(site_url('/')) !== 'https://nhakho.vn'
            || get_current_user_id() < 1 || !current_user_can('manage_options')
            || !current_user_can('nhk_ingest_articles') || !current_user_can('nhk_internal_content_operations')) return false;
        $operators = defined('NHK_PRODUCTION_ADMIN_SPECIMEN_OPERATOR_IDS') ? constant('NHK_PRODUCTION_ADMIN_SPECIMEN_OPERATOR_IDS') : [];
        if (!is_array($operators) || !in_array((int) get_current_user_id(), $operators, true)) return false;
        foreach (['nhk_create_proposals', 'nhk_submit_proposals', 'nhk_approve_proposals', 'nhk_apply_proposals'] as $capability) {
            if (!current_user_can($capability)) return false;
        }
        return true;
    }

    public static function dispatch(array $packet, callable $dispatch): array
    {
        if (self::$active !== null || !self::available() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
            || !check_admin_referer('nhk-v3-specimens')) throw new \RuntimeException('PRODUCTION_SPECIMEN_ADMIN_REQUIRED');
        $intent = $packet['authority_intent'] ?? [];
        $requests = $intent['requests'] ?? [];
        $planning = ($intent['mode'] ?? '') === 'PLAN';
        if (($packet['purpose'] ?? '') !== 'AUTHORITY'
            || ($planning && (count($requests) !== 1 || ($requests[0]['entity_type'] ?? '') !== 'specimen'
                || ($requests[0]['allow_create'] ?? false) !== true || isset($requests[0]['canonical_uuid'])))
            || (!$planning && ($intent['mode'] ?? '') !== 'APPLY_APPROVED_PLAN')) {
            throw new \RuntimeException('PRODUCTION_SPECIMEN_CREATE_ONLY');
        }
        self::$active = new self($packet, (int) get_current_user_id());
        try {
            return $dispatch($packet);
        } finally {
            self::$active = null;
        }
    }

    public static function permitsPacket(array $packet): bool
    {
        if (self::$active === null || !self::available()) return false;
        // The transport normalizes empty relationship fields before admission.
        $packet = array_filter($packet, static fn (mixed $value): bool => $value !== []);
        return self::same(self::$active->packet, $packet);
    }

    public static function bindPlan(CaptureRecord $capture, array $plan, array $ids): void
    {
        $active = self::$active;
        $intent = $active?->packet['authority_intent'] ?? [];
        $candidates = $plan['create_candidates'] ?? [];
        $candidate = $candidates[0] ?? [];
        if ($active === null || !self::available() || ($intent['mode'] ?? '') !== 'APPLY_APPROVED_PLAN'
            || ($active->packet['capture_id'] ?? '') !== $capture->captureId
            || ($intent['expected_capture_revision'] ?? null) !== $capture->revision
            || ($intent['approved_plan_fingerprint'] ?? '') !== ($plan['plan_fingerprint'] ?? null)
            || ($capture->context['metadata']['admin_specimen_actor'] ?? null) !== $active->actor
            || $capture->articleId !== null || $capture->assets !== [] || isset($capture->context['authority_supplemental_plan'])
            || count($candidates) !== 1 || $ids !== [$candidate['candidate_id'] ?? null]
            || ($candidate['action'] ?? '') !== 'CREATE' || ($candidate['entity_type'] ?? '') !== 'specimen'
            || !empty($candidate['dependencies']) || !empty($plan['reuse']) || !empty($plan['update_candidates'])
            || !empty($plan['relation_candidates']) || !empty($plan['relation_reuse']) || !empty($plan['blockers'])
            || !empty($plan['ambiguities']) || !empty($plan['article'])) {
            throw new \RuntimeException('PRODUCTION_SPECIMEN_PLAN_NOT_ADMITTED');
        }
        $active->candidate = $candidate;
    }

    public static function hasBoundPlan(): bool
    {
        return self::$active?->candidate !== null && self::available();
    }

    public static function assertProposal(Proposal $proposal): void
    {
        $active = self::$active;
        $candidate = $active?->candidate;
        $audit = $proposal->payload['project_build_audit'] ?? [];
        $fingerprint = $active?->packet['authority_intent']['approved_plan_fingerprint'] ?? '';
        $candidateId = $candidate['candidate_id'] ?? '';
        if ($candidate === null || !self::available() || $proposal->entityType !== 'specimen' || $proposal->operation !== 'create'
            || $proposal->subjectId !== 'specimen' || $proposal->targetUuid !== null || $proposal->expectedRevision !== null
            || $proposal->actor !== (string) $active->actor || $proposal->decisionActor !== (string) $active->actor
            || isset($proposal->payload['staging_acceptance']) || !empty($proposal->payload['dependency_ids'])
            || ($audit['capture_id'] ?? '') !== ($active->packet['capture_id'] ?? '')
            || ($audit['plan_fingerprint'] ?? '') !== $fingerprint
            || $proposal->idempotencyKey !== 'authority-plan:' . $fingerprint . ':' . $candidateId
            || ($proposal->payload['candidate_id'] ?? '') !== $candidateId
            || ($proposal->payload['stable_key'] ?? '') !== ($candidate['stable_key'] ?? $candidate['proposed_stable_key'] ?? $candidate['stable_key_preview'] ?? null)
            || ($proposal->payload['name'] ?? '') !== ($candidate['canonical_name'] ?? $candidate['name'] ?? $candidate['proposed_canonical_name'] ?? null)
            || !self::same($proposal->payload['entity_payload'] ?? [], $candidate['entity_payload'] ?? [])) {
            throw new \RuntimeException('PRODUCTION_SPECIMEN_ADMIN_SCOPE_REQUIRED');
        }
    }

    private static function same(array $left, array $right): bool
    {
        return CommandCanonicalizer::canonicalize($left) === CommandCanonicalizer::canonicalize($right);
    }
}
