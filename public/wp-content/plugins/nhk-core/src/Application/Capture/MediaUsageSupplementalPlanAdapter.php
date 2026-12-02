<?php
declare(strict_types=1);

namespace NHK\Core\Application\Capture;

use NHK\Core\Application\Media\MediaUsageSupplementalPort;
use NHK\Core\Contracts\Media\MediaUsageRepository;
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Governance\CommandCanonicalizer;
use NHK\Core\Domain\Media\MediaUsage;
use NHK\Core\Shared\Uuid\UuidCodec;

/** Universal PLAN adapter for the canonical MediaUsage owner. */
final class MediaUsageSupplementalPlanAdapter implements SupplementalPlanAdapter
{
    public function __construct(
        private MediaUsageSupplementalPort $binding,
        private MediaUsageRepository $usages,
    ) {}

    public function key(): string { return 'media'; }
    public function operationFamilies(): array { return ['media:usage']; }

    public function plan(CaptureRecord $capture, array $operation): array
    {
        $input = $operation['input'] ?? null;
        if (!is_array($input)) throw new \InvalidArgumentException('SUPPLEMENTAL_MEDIA_INPUT_REQUIRED');
        $kind = strtolower(trim((string) ($input['operation'] ?? '')));
        if (!in_array($kind, ['add', 'replace', 'remove'], true)) throw new \InvalidArgumentException('SUPPLEMENTAL_MEDIA_OPERATION_UNREGISTERED');
        $mediaId = trim((string) ($input['media']['id'] ?? $input['media_ref']['media_id'] ?? ''));
        $target = is_array($input['target'] ?? null) ? $input['target'] : [];
        $targetType = strtolower(trim((string) ($target['type'] ?? '')));
        $targetId = trim((string) ($target['id'] ?? ''));
        if (!UuidCodec::isValid($mediaId) || !UuidCodec::isValid($targetId) || $targetType === '') {
            throw new \InvalidArgumentException('SUPPLEMENTAL_MEDIA_EXACT_ENDPOINTS_REQUIRED');
        }
        $media = $this->binding->resolveMediaReference(['media_id' => $mediaId]);
        $owner = $this->binding->resolveTargetReference(['type' => $targetType, 'id' => $targetId]);
        if ($owner->canonicalId !== $targetId || $owner->entityType !== $targetType) throw new \InvalidArgumentException('SUPPLEMENTAL_MEDIA_TARGET_MISMATCH');
        $currentUsages = array_values(array_filter($this->usages->listByEndpoint($targetType, $targetId), static fn (mixed $usage): bool => $usage instanceof MediaUsage && $usage->activeSlot !== 'retired'));
        $usageId = trim((string) ($input['usage_id'] ?? ''));
        $expectedUsageRevision = (int) ($input['expected_usage_revision'] ?? 0);
        $currentUsage = null;
        if (in_array($kind, ['replace', 'remove'], true)) {
            foreach ($currentUsages as $usage) if ($usage->usageId === $usageId) { $currentUsage = $usage; break; }
            if (!$currentUsage instanceof MediaUsage || $expectedUsageRevision < 1 || $currentUsage->revision !== $expectedUsageRevision) {
                throw new \InvalidArgumentException('SUPPLEMENTAL_MEDIA_USAGE_REVISION_REQUIRED');
            }
        }
        if ($kind === 'add' && trim((string) ($input['role'] ?? '')) === '') throw new \InvalidArgumentException('SUPPLEMENTAL_MEDIA_ROLE_REQUIRED');
        $normalized = [
            'operation' => $kind,
            'media' => ['id' => $media->canonicalId],
            'target' => ['type' => $owner->entityType, 'id' => $owner->canonicalId],
            'usage_id' => $usageId,
            'expected_usage_revision' => $expectedUsageRevision,
            'expected_target_revision' => $owner->revision,
            'role' => (string) ($input['role'] ?? $currentUsage?->role ?? ''),
            'placement_key' => (string) ($input['placement_key'] ?? $currentUsage?->placementKey ?? ''),
            'sort_order' => (int) ($input['sort_order'] ?? $currentUsage?->sortOrder ?? 0),
            'selection_source' => (string) ($input['selection_source'] ?? 'USER_EXPLICIT'),
            'selection_policy' => (string) ($input['selection_policy'] ?? 'PINNED'),
            'seo' => is_array($input['seo'] ?? null) ? $input['seo'] : [],
            'idempotency_key' => trim((string) ($input['idempotency_key'] ?? '')),
        ];
        if ($normalized['idempotency_key'] === '') throw new \InvalidArgumentException('SUPPLEMENTAL_MEDIA_IDEMPOTENCY_REQUIRED');
        $candidateId = 'media-usage-' . hash('sha256', CommandCanonicalizer::canonicalize([$capture->captureId, $capture->requestFingerprint, $normalized]));
        $payload = ['operation' => $normalized];
        return [
            'candidates' => [[
                'candidate_id' => $candidateId, 'owner_adapter' => 'media', 'operation_family' => 'media:usage',
                'action' => strtoupper($kind), 'candidate_key' => $mediaId . ':' . $targetType . ':' . $targetId . ':' . $normalized['role'],
                'expected_revision' => $currentUsage?->revision,
                'payload_fingerprint' => hash('sha256', CommandCanonicalizer::canonicalize($normalized)),
                'owner_payload' => $payload, 'dependencies' => [],
                'provenance' => ['kind' => 'CAPTURE_MEDIA_USAGE', 'capture_id' => $capture->captureId],
                'idempotency_key' => $normalized['idempotency_key'],
                'endpoint_bindings' => [
                    ['type' => 'media', 'id' => $media->canonicalId, 'revision' => $media->revision],
                    ['type' => $owner->entityType, 'id' => $owner->canonicalId, 'revision' => $owner->revision],
                ],
                'readback' => ['operation' => $kind, 'media_id' => $mediaId, 'target_type' => $targetType,
                    'target_id' => $targetId, 'usage_id' => $usageId, 'expected_target_revision' => $owner->revision,
                    'expected_usage_revision' => $expectedUsageRevision],
            ]],
            'obligations' => ['media_usage.canonical_readback' => [
                'state' => 'REQUIRED', 'candidate_ids' => [$candidateId],
                'capture_id' => $capture->captureId, 'target_type' => $targetType, 'target_id' => $targetId,
            ]],
        ];
    }

    public function apply(CaptureRecord $capture, array $candidate, array $authorization): array
    {
        if (($authorization['owner_confirmed'] ?? false) !== true || ($authorization['capture_id'] ?? '') !== $capture->captureId
            || !is_array($authorization['approval'] ?? null)) throw new \InvalidArgumentException('SUPPLEMENTAL_OWNER_CONFIRMATION_REQUIRED');
        $payload = $candidate['owner_payload']['operation'] ?? null;
        if (!is_array($payload)) throw new \InvalidArgumentException('SUPPLEMENTAL_MEDIA_FROZEN_OPERATION_INVALID');
        $readbackBinding = (array) ($candidate['readback'] ?? []);
        $media = $this->binding->resolveMediaReference(['media_id' => (string) ($readbackBinding['media_id'] ?? '')]);
        $target = $this->binding->resolveTargetReference(['type' => (string) ($readbackBinding['target_type'] ?? ''), 'id' => (string) ($readbackBinding['target_id'] ?? '')]);
        $endpoints = (array) ($candidate['endpoint_bindings'] ?? []);
        if (($endpoints[0]['id'] ?? '') !== $media->canonicalId || (int) ($endpoints[0]['revision'] ?? 0) !== $media->revision
            || ($endpoints[1]['id'] ?? '') !== $target->canonicalId || (int) ($endpoints[1]['revision'] ?? 0) !== $target->revision) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_DEPENDENCY_REVISION_STALE');
        }
        $result = $this->binding->applyGovernedOperation($payload, $authorization + ['capture' => $capture]);
        if (($result['status'] ?? '') !== 'COMPLETE') return ['status' => 'PARTIAL', 'reason' => 'MEDIA_USAGE_OWNER_APPLY_INCOMPLETE', 'owner_receipt' => $result];
        $readback = $this->readBack($capture, $candidate, $result);
        if (($readback['status'] ?? '') !== 'VERIFIED') return ['status' => 'PARTIAL', 'reason' => (string) ($readback['reason'] ?? 'MEDIA_USAGE_READBACK_UNVERIFIED'), 'owner_receipt' => $result];
        return ['status' => 'VERIFIED', 'canonical_readback' => $readback['canonical_readback'], 'owner_receipt' => $result];
    }

    public function readBack(CaptureRecord $capture, array $candidate, array $receipt): array
    {
        $expected = (array) ($candidate['readback'] ?? []);
        $targetType = (string) ($expected['target_type'] ?? '');
        $targetId = (string) ($expected['target_id'] ?? '');
        if ($targetType === '' || !UuidCodec::isValid($targetId)) return ['status' => 'BLOCKED', 'reason' => 'MEDIA_USAGE_TARGET_BINDING_INVALID'];
        $rows = array_values(array_filter($this->usages->listByEndpoint($targetType, $targetId), static fn (mixed $usage): bool => $usage instanceof MediaUsage));
        $operation = (string) ($expected['operation'] ?? '');
        $priorId = (string) ($expected['usage_id'] ?? '');
        if ($operation === 'remove') {
            foreach ($rows as $usage) if ($usage->usageId === $priorId && $usage->activeSlot !== 'retired') return ['status' => 'BLOCKED', 'reason' => 'MEDIA_USAGE_REMOVE_READBACK_STALE'];
            return ['status' => 'VERIFIED', 'canonical_readback' => ['capture_id' => $capture->captureId, 'operation' => 'remove', 'target_type' => $targetType, 'target_id' => $targetId, 'usage_id' => $priorId, 'active' => false]];
        }
        $ownerReceipt = is_array($receipt['owner_receipt'] ?? null) ? $receipt['owner_receipt'] : $receipt;
        $result = is_array($ownerReceipt['readback'] ?? null) ? $ownerReceipt['readback'] : [];
        $usageId = trim((string) ($result['usage_id'] ?? $ownerReceipt['usage_id'] ?? ''));
        foreach ($rows as $usage) {
            if ($usage->usageId === $usageId && $usage->mediaId === (string) ($expected['media_id'] ?? '')
                && $usage->activeSlot !== 'retired' && $usage->revision >= 1) {
                return ['status' => 'VERIFIED', 'canonical_readback' => [
                    'capture_id' => $capture->captureId, 'operation' => $operation,
                    'media_id' => $usage->mediaId, 'target_type' => $usage->endpointType,
                    'target_id' => $usage->endpointKey, 'usage_id' => $usage->usageId,
                    'role' => $usage->role, 'revision' => $usage->revision, 'active_slot' => $usage->activeSlot,
                ]];
            }
        }
        return ['status' => 'BLOCKED', 'reason' => 'MEDIA_USAGE_CANONICAL_READBACK_UNAVAILABLE'];
    }
}
