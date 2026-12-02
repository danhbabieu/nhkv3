<?php
declare(strict_types=1);

namespace NHK\Core\Application\Media;

use NHK\Core\Application\Governance\StagingAcceptanceScopeVerifier;
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Governance\CommandCanonicalizer;
use NHK\Core\Domain\Governance\ProposalState;

/** Coordinates Capture-owned MediaUsage through the existing Governance lifecycle. */
final class GovernedMediaUsageSupplementalService implements MediaUsageSupplementalPort
{
    /** @param callable(string):bool $can @param callable():string $actor @param callable(string):?array $operationReceiptReader */
    public function __construct(
        private MediaBindingService $media,
        private GovernedMediaUsageLifecycle $governance,
        private StagingAcceptanceScopeVerifier $scopes,
        private $can,
        private $actor,
        private $operationReceiptReader,
    ) {}

    public function resolveMediaReference(array $reference): \NHK\Core\Domain\Media\Media
    { return $this->media->resolveMediaReference($reference); }

    public function resolveTargetReference(array $reference): \NHK\Core\Domain\Authority\AuthorityEntity
    { return $this->media->resolveTargetReference($reference); }

    public function applyGovernedOperation(array $operation, array $authorization): array
    {
        $capture = $authorization['capture'] ?? null;
        if (!$capture instanceof CaptureRecord || ($authorization['owner_confirmed'] ?? false) !== true
            || ($authorization['server_approval_verified'] ?? false) !== true
            || !is_array($authorization['approval'] ?? null)) throw new \InvalidArgumentException('SUPPLEMENTAL_OWNER_CONFIRMATION_REQUIRED');
        foreach (['nhk_internal_content_operations', 'nhk_create_proposals', 'nhk_approve_proposals', 'nhk_apply_proposals'] as $capability) {
            if (!is_callable($this->can) || !(bool) ($this->can)($capability)) throw new \RuntimeException('SUPPLEMENTAL_GOVERNANCE_CAPABILITY_REQUIRED:' . $capability);
        }
        $governedOperation = $operation + [
            'supplemental_plan_fingerprint' => (string) ($authorization['plan_fingerprint'] ?? ''),
            'supplemental_candidate_id' => (string) ($authorization['candidate_id'] ?? ''),
        ];
        $scope = $this->scopes->issueForMediaUsageOperation($capture, $governedOperation);
        $payload = $governedOperation + [
            'capture_id' => $capture->captureId,
            'capture_fingerprint' => $capture->requestFingerprint,
            'capture_revision' => $capture->revision,
            'staging_acceptance' => $scope,
        ];
        $actor = trim((string) ($this->actor)());
        if ($actor === '') throw new \RuntimeException('SUPPLEMENTAL_GOVERNANCE_ACTOR_REQUIRED');
        $existing = $this->governance->findByIdempotencyKey((string) $payload['idempotency_key']);
        if ($existing !== null) {
            $existingOperation = $existing->payload;
            foreach (['capture_id', 'capture_fingerprint', 'capture_revision', 'supplemental_plan_fingerprint', 'supplemental_candidate_id', 'staging_acceptance'] as $authorizationField) unset($existingOperation[$authorizationField]);
            if ($existing->entityType !== 'media' || $existing->operation !== (string) $payload['operation']
                || $existing->subjectId !== (string) $payload['media']['id']
                || $existing->targetUuid !== (string) $payload['target']['id']
                || ($existing->payload['capture_id'] ?? '') !== $capture->captureId
                || ($existing->payload['capture_fingerprint'] ?? '') !== $capture->requestFingerprint
                || ($existing->payload['supplemental_plan_fingerprint'] ?? '') !== (string) ($authorization['plan_fingerprint'] ?? '')
                || ($existing->payload['supplemental_candidate_id'] ?? '') !== (string) ($authorization['candidate_id'] ?? '')
                || !hash_equals(hash('sha256', CommandCanonicalizer::canonicalize($existingOperation)), hash('sha256', CommandCanonicalizer::canonicalize($operation)))) {
                throw new \RuntimeException('SUPPLEMENTAL_MEDIA_IDEMPOTENCY_BINDING_CONFLICT');
            }
            $proposal = $existing;
        } else {
            $proposal = $this->governance->createFromArguments([
                'operation' => (string) $payload['operation'], 'entity_type' => 'media',
                'subject_id' => (string) $payload['media']['id'], 'target_uuid' => (string) $payload['target']['id'],
                'idempotency_key' => (string) $payload['idempotency_key'], 'payload' => $payload,
            ]);
        }
        if ($proposal->state === ProposalState::DRAFT) $proposal = $this->governance->submit($proposal->id);
        if ($proposal->state !== ProposalState::APPROVED) {
            $proposal = $this->governance->approve($proposal->id, $proposal->contentFingerprint, $proposal->dependencyFingerprint, $actor);
        }
        if ($proposal->state !== ProposalState::APPLIED) {
            $eligibility = $this->governance->eligibility($proposal->id);
            if (($eligibility['ready'] ?? false) !== true) return ['status' => 'BLOCKED', 'reason' => 'MEDIA_USAGE_GOVERNANCE_INELIGIBLE', 'eligibility' => $eligibility, 'proposal_id' => $proposal->id];
        }
        $result = $this->governance->apply($proposal->id);
        $readback = $result['canonical_readback'] ?? null;
        if (!is_array($readback)) return ['status' => 'PARTIAL', 'reason' => 'MEDIA_USAGE_GOVERNANCE_READBACK_MISSING', 'proposal_id' => $proposal->id, 'apply_receipt' => $result];
        if ((string) ($readback['canonical_id'] ?? '') !== (string) $payload['media']['id']) return ['status' => 'PARTIAL', 'reason' => 'MEDIA_USAGE_CANONICAL_MEDIA_READBACK_MISMATCH', 'proposal_id' => $proposal->id, 'apply_receipt' => $result];
        $operationReceipt = is_callable($this->operationReceiptReader) ? ($this->operationReceiptReader)((string) $payload['idempotency_key']) : null;
        if (!is_array($operationReceipt) || ($operationReceipt['status'] ?? '') !== 'COMPLETE'
            || !hash_equals((string) $payload['idempotency_key'], (string) ($operationReceipt['idempotency_key'] ?? ''))
            || !\NHK\Core\Shared\Uuid\UuidCodec::isValid((string) ($operationReceipt['resulting_usage_id'] ?? ''))) {
            return ['status' => 'PARTIAL', 'reason' => 'MEDIA_USAGE_OPERATION_RECEIPT_UNVERIFIED', 'proposal_id' => $proposal->id, 'apply_receipt' => $result];
        }
        return ['status' => 'COMPLETE', 'proposal_id' => $proposal->id, 'proposal_state' => 'APPLIED',
            'usage_id' => (string) $operationReceipt['resulting_usage_id'], 'readback' => $readback,
            'media_usage_operation_receipt' => $operationReceipt, 'apply_receipt' => $result, 'staging_acceptance' => $scope];
    }
}
