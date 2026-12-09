<?php
declare(strict_types=1);

namespace NHK\Core\Application\Authority;

use NHK\Core\Contracts\Authority\AuthorityCanonicalReader;
use NHK\Core\Contracts\Capture\CaptureRepository;
use NHK\Core\Domain\Authority\AuthorityEntity;
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Domain\Governance\CommandCanonicalizer;
use NHK\Core\Shared\Uuid\UuidCodec;

/** Builds an exact, single-owner request for the existing Capture workflow. */
final class SpecimenAdminWorkflow
{
    public const OBSERVATIONS = ['dimensions' => 'Kích thước', 'movement' => 'Bộ máy', 'configuration' => 'Cấu hình'];
    private const FIELDS = ['notes', 'technical_observations'];

    public function __construct(
        private AuthorityCanonicalReader $authority,
        private CaptureRepository $captures,
        private \Closure $captureIngest,
        private \Closure $writeAllowed,
        private ?\Closure $recoverApplied = null,
    ) {}

    public function plan(int $actor, string $name, array $fields, array $checkpoint, ?string $id = null, ?int $revision = null): string
    {
        $this->requireWrite($actor);
        $name = trim($name);
        if ($id === null && ($name === '' || mb_strlen($name, 'UTF-8') > 500)) {
            throw new \InvalidArgumentException('SPECIMEN_NAME_REQUIRED');
        }
        if (array_diff(array_keys($fields), ['notes', 'serial_number', ...array_keys(self::OBSERVATIONS)]) !== []) {
            throw new \InvalidArgumentException('SPECIMEN_FIELDS_INVALID');
        }
        foreach ($fields as $key => $value) {
            if (!is_string($value) || mb_strlen($value, 'UTF-8') > ($key === 'notes' ? 10000 : 500)) {
                throw new \InvalidArgumentException('SPECIMEN_FIELDS_INVALID');
            }
        }
        if ($id !== null && array_key_exists('serial_number', $fields)) throw new \InvalidArgumentException('SPECIMEN_FIELDS_INVALID');
        $target = $id === null ? null : $this->requireRevision($id, $revision);
        $delta = $this->delta($fields, $target);
        if ($target !== null && $delta === []) throw new \InvalidArgumentException('SPECIMEN_NO_CHANGES');
        $request = ['entity_type' => 'specimen', 'allow_create' => $target === null];
        $request += $target === null ? ['name' => $name] : ['canonical_uuid' => $target->canonicalId];
        if ($delta !== []) $request['payload_delta'] = $delta;

        $key = $this->key($actor, $request, $revision, $checkpoint);
        if ($target === null && $this->captures->findByIdempotencyKey($key) === null) {
            $this->assertSerialUnclaimed($delta['serial_number'] ?? '');
        }
        $result = ($this->captureIngest)([
            'purpose' => 'AUTHORITY',
            'idempotency_key' => $key,
            'authority_intent' => ['mode' => 'PLAN', 'requests' => [$request]],
            'metadata' => ['admin_specimen_actor' => $actor, 'admin_specimen_revision' => $revision],
            'documentation_checkpoint' => $checkpoint,
        ]);
        $captureId = (string) ($result['capture_id'] ?? '');
        if (!UuidCodec::isValid($captureId) || ($result['idempotency_key'] ?? '') !== $key
            || !in_array(($result['status'] ?? ''), ['PLANNED', 'APPROVAL_PENDING', 'APPLIED'], true)) {
            throw new \RuntimeException('SPECIMEN_PLAN_UNAVAILABLE');
        }
        return $captureId;
    }

    public function review(string $captureId, int $actor): array
    {
        $record = $this->capture($captureId, $actor);
        $request = $record->context['authority_intent']['requests'][0];
        $plan = (array) ($record->context['authority_plan'] ?? []);
        $candidate = $this->candidate($plan, $request, $record->context['metadata']['admin_specimen_revision'] ?? null);
        $approval = (array) ($record->context['authority_result']['result'] ?? []);
        $fingerprint = (string) ($plan['plan_fingerprint'] ?? '');
        $proposalIds = array_values(array_filter((array) ($approval['proposal_ids'] ?? []), static fn (mixed $id): bool => is_string($id) && UuidCodec::isValid($id)));
        if ($proposalIds === [] && $candidate !== null && $this->recoverApplied !== null) {
            $applied = ($this->recoverApplied)($record->captureId, $fingerprint, $candidate, $actor);
            if (is_string($applied) && UuidCodec::isValid($applied)) $proposalIds = [$applied];
        }

        return [
            'id' => $record->captureId,
            'revision' => $record->revision,
            'fingerprint' => $fingerprint,
            'candidate' => $candidate,
            'reused' => (array) ($plan['reuse'] ?? []),
            'status' => $record->status,
            'proposal_ids' => $proposalIds,
            'target_id' => $request['canonical_uuid'] ?? null,
        ];
    }

    public function submit(string $captureId, int $actor, int $revision, string $fingerprint, array $checkpoint): void
    {
        $this->requireWrite($actor);
        $review = $this->review($captureId, $actor);
        if (!preg_match('/^[a-f0-9]{64}$/D', $fingerprint)
            || !hash_equals($review['fingerprint'], $fingerprint)) {
            throw new \InvalidArgumentException('SPECIMEN_PLAN_STALE');
        }
        if ($review['proposal_ids'] !== []) return;
        if ($review['revision'] !== $revision) throw new \InvalidArgumentException('SPECIMEN_PLAN_STALE');
        $candidate = $review['candidate'];
        if ($candidate === null) throw new \InvalidArgumentException('SPECIMEN_PLAN_BLOCKED');
        if ($review['target_id'] !== null) {
            $this->requireRevision($review['target_id'], (int) ($candidate['expected_revision'] ?? 0));
        } else {
            $this->assertSerialUnclaimed($candidate['entity_payload']['serial_number'] ?? '');
        }

        $result = ($this->captureIngest)([
            'capture_id' => $captureId,
            'idempotency_key' => 'admin-specimen-submit:' . hash('sha256', $captureId . ':' . $fingerprint),
            'purpose' => 'AUTHORITY',
            'authority_intent' => [
                'mode' => 'APPLY_APPROVED_PLAN',
                'approved_plan_fingerprint' => $fingerprint,
                'approved_candidate_ids' => [$candidate['candidate_id']],
                'expected_capture_revision' => $revision,
            ],
            'documentation_checkpoint' => $checkpoint,
        ]);
        if (!in_array(($result['status'] ?? ''), ['APPLIED', 'APPROVAL_PENDING'], true)
            || $this->review($captureId, $actor)['proposal_ids'] === []) {
            throw new \RuntimeException('SPECIMEN_SUBMISSION_UNVERIFIED');
        }
    }

    private function requireWrite(int $actor): void
    {
        if ($actor < 1 || !($this->writeAllowed)()) throw new \RuntimeException('SPECIMEN_WRITE_UNAVAILABLE');
    }

    private function key(int $actor, array $request, ?int $revision, array $checkpoint): string
    {
        return 'admin-specimen:' . hash('sha256', CommandCanonicalizer::canonicalize([$actor, $request, $revision, $checkpoint]));
    }

    private function capture(string $id, int $actor): CaptureRecord
    {
        $record = UuidCodec::isValid($id) ? $this->captures->findById($id) : null;
        $intent = $record?->context['authority_intent'] ?? [];
        $metadata = $record?->context['metadata'] ?? [];
        $requests = $intent['requests'] ?? [];
        if ($record === null || $record->articleId !== null || isset($record->context['authority_supplemental_plan'])
            || ($record->context['purpose'] ?? '') !== 'AUTHORITY'
            || ($metadata['admin_specimen_actor'] ?? null) !== $actor || ($intent['mode'] ?? '') !== 'PLAN'
            || !is_array($requests) || !array_is_list($requests) || count($requests) !== 1 || ($requests[0]['entity_type'] ?? '') !== 'specimen'
            || !hash_equals($record->idempotencyKey, $this->key($actor, $requests[0], $metadata['admin_specimen_revision'] ?? null, (array) ($record->context['documentation_checkpoint'] ?? [])))) {
            throw new \InvalidArgumentException('SPECIMEN_PLAN_NOT_FOUND');
        }
        return $record;
    }

    private function assertSerialUnclaimed(string $serial): void
    {
        if (trim($serial) === '') return;
        $serial = mb_strtolower(trim($serial), 'UTF-8');
        foreach ($this->authority->listByType('specimen', true) as $item) {
            $existing = $item->payload['serial_number'] ?? '';
            if (is_string($existing) && mb_strtolower(trim($existing), 'UTF-8') === $serial) {
                throw new \InvalidArgumentException('SPECIMEN_SERIAL_NEEDS_REVIEW');
            }
        }
    }

    private function requireRevision(string $id, ?int $expected): AuthorityEntity
    {
        $row = UuidCodec::isValid($id) ? $this->authority->findByCanonicalId($id) : null;
        if ($row === null || $row->entityType !== 'specimen' || !$row->active() || $row->revision !== $expected) {
            throw new \InvalidArgumentException('SPECIMEN_REVISION_CHANGED');
        }
        return $row;
    }

    private function delta(array $fields, ?AuthorityEntity $target): array
    {
        $before = $target?->payload ?? [];
        $delta = [];
        foreach (['notes', 'serial_number'] as $field) {
            if (!array_key_exists($field, $fields)) continue;
            $value = trim($fields[$field]);
            if ($value !== ($before[$field] ?? '')) $delta[$field] = $value;
        }
        $observations = $before['technical_observations'] ?? [];
        if (!is_array($observations)) {
            if (array_intersect_key($fields, self::OBSERVATIONS) !== []) {
                throw new \InvalidArgumentException('SPECIMEN_OBSERVATIONS_NEED_REVIEW');
            }
            return $delta;
        }
        foreach (self::OBSERVATIONS as $field => $label) {
            if (!array_key_exists($field, $fields)) continue;
            $value = trim($fields[$field]);
            if (isset($observations[$label]) && !is_string($observations[$label])) continue;
            if ($value === '') unset($observations[$label]);
            else $observations[$label] = $value;
        }
        if ($observations !== ($before['technical_observations'] ?? [])) $delta['technical_observations'] = $observations;
        return $delta;
    }

    private function candidate(array $plan, array $request, ?int $revision): ?array
    {
        if (!empty($plan['blockers']) || !empty($plan['ambiguities']) || !empty($plan['article'])
            || !empty($plan['relation_candidates']) || !empty($plan['relation_reuse'])) return null;
        $creating = ($request['allow_create'] ?? false) === true;
        $creates = (array) ($plan['create_candidates'] ?? []);
        $updates = (array) ($plan['update_candidates'] ?? []);
        if (count($creates) !== ($creating ? 1 : 0) || count($updates) !== ($creating ? 0 : 1)) return null;
        $selected = ($creating ? $creates : $updates)[0] ?? [];
        $delta = (array) ($request['payload_delta'] ?? []);
        $payload = (array) ($selected['entity_payload'] ?? []);
        if (($selected['entity_type'] ?? '') !== 'specimen' || empty($selected['candidate_id'])
            || !empty($selected['dependencies']) || ($selected['action'] ?? '') !== ($creating ? 'CREATE' : 'UPDATE')) return null;
        if ($creating) {
            return empty($plan['reuse']) && ($selected['proposed_canonical_name'] ?? '') === $request['name']
                && CommandCanonicalizer::canonicalize($payload) === CommandCanonicalizer::canonicalize($delta) ? $selected : null;
        }
        if (($selected['canonical_uuid'] ?? '') !== ($request['canonical_uuid'] ?? '')
            || ($selected['expected_revision'] ?? null) !== $revision
            || array_diff(array_keys((array) ($selected['payload_patch'] ?? [])), self::FIELDS) !== []
            || CommandCanonicalizer::canonicalize($selected['payload_patch'] ?? []) !== CommandCanonicalizer::canonicalize($delta)) return null;
        return $selected;
    }
}
