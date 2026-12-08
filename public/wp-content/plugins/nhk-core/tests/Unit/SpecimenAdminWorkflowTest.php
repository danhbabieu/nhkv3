<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Authority\{AuthorityIntentPlanner, SpecimenAdminWorkflow};
use NHK\Core\Application\Capture\AuthorityCaptureService;
use NHK\Core\Contracts\Authority\{AuthorityCanonicalReader, AuthorityRepository};
use NHK\Core\Contracts\Capture\CaptureRepository;
use NHK\Core\Domain\Authority\{AuthorityEntity, CanonicalEntityTypeCatalog, EntityTypeRegistry};
use NHK\Core\Domain\Capture\CaptureRecord;
use NHK\Core\Shared\Uuid\UuidCodec;
use PHPUnit\Framework\TestCase;

final class SpecimenAdminWorkflowTest extends TestCase
{
    private const CHECKPOINT = ['documentation_version' => 'version', 'manifest_hash' => 'manifest'];

    public function test_create_is_a_single_replayable_capture_and_exact_governance_submission(): void
    {
        [$workflow, $authority, $captures, $submitted] = $this->runtime();
        $id = $workflow->plan(10, 'Hiện vật thử nghiệm', ['notes' => 'Giới thiệu', 'serial_number' => 'X1'], self::CHECKPOINT);
        self::assertSame($id, $workflow->plan(10, 'Hiện vật thử nghiệm', ['notes' => 'Giới thiệu', 'serial_number' => 'X1'], self::CHECKPOINT));
        self::assertCount(1, $captures->records);
        self::assertNull($captures->findById($id)->articleId);
        self::assertSame([], $authority->rows);
        $review = $workflow->review($id, 10);
        self::assertSame('CREATE', $review['candidate']['action']);
        self::assertSame('specimen', $review['candidate']['entity_type']);
        self::assertSame(['notes' => 'Giới thiệu', 'serial_number' => 'X1'], $review['candidate']['entity_payload']);
        $workflow->submit($id, 10, $review['revision'], $review['fingerprint'], self::CHECKPOINT);
        $workflow->submit($id, 10, $review['revision'], $review['fingerprint'], self::CHECKPOINT);
        self::assertCount(1, $submitted->rows);
        self::assertSame([$review['candidate']['candidate_id']], $submitted->rows[0]['ids']);
        self::assertSame('APPROVAL_PENDING', $workflow->review($id, 10)['status']);
        self::assertSame([], $authority->rows);
        $this->expectExceptionMessage('SPECIMEN_PLAN_STALE');
        $workflow->submit($id, 10, $review['revision'], str_repeat('a', 64), self::CHECKPOINT);
    }

    public function test_edit_can_submit_the_exact_payload_for_the_existing_specimen(): void
    {
        $item = $this->specimen();
        [$workflow, , , $submitted] = $this->runtime([$item]);
        $id = $workflow->plan(10, '', ['movement' => 'Bộ máy 8 gông', 'notes' => 'Giới thiệu mới'], self::CHECKPOINT, $item->canonicalId, 3);
        $review = $workflow->review($id, 10);
        self::assertSame(['notes' => 'Giới thiệu mới'], $review['candidate']['payload_patch']);
        $workflow->submit($id, 10, $review['revision'], $review['fingerprint'], self::CHECKPOINT);
        self::assertSame([$review['candidate']['candidate_id']], $submitted->rows[0]['ids']);
        self::assertSame('APPROVAL_PENDING', $workflow->review($id, 10)['status']);
    }

    public function test_edit_preserves_existing_identity_and_unedited_data_and_rejects_new_revision(): void
    {
        $item = $this->specimen();
        [$workflow, $authority, $captures, $submitted] = $this->runtime([$item]);
        $id = $workflow->plan(10, '', ['notes' => 'Mới', 'dimensions' => '', 'configuration' => 'Thông tin mới'], self::CHECKPOINT, $item->canonicalId, 3);
        $review = $workflow->review($id, 10);
        self::assertSame('UPDATE', $review['candidate']['action']);
        self::assertSame($item->canonicalId, $review['candidate']['canonical_uuid']);
        self::assertSame(3, $review['candidate']['expected_revision']);
        self::assertSame(['Bộ máy' => ['typed' => true], 'Cấu hình' => 'Thông tin mới'], $review['candidate']['entity_payload']['technical_observations']);
        self::assertSame($item->payload['physical_provenance'], $review['candidate']['entity_payload']['physical_provenance']);
        $authority->rows = [new AuthorityEntity($item->canonicalId, 'specimen', $item->stableKey, $item->canonicalName, 1, $item->payload, revision: 4)];

        $this->expectExceptionMessage('SPECIMEN_REVISION_CHANGED');
        try {
            $workflow->submit($id, 10, $review['revision'], $review['fingerprint'], self::CHECKPOINT);
        } finally {
            self::assertSame([], $submitted->rows);
        }
    }

    public function test_duplicate_name_cannot_be_approved_as_an_edit(): void
    {
        $item = $this->specimen();
        [$workflow, , , $submitted] = $this->runtime([$item]);
        $id = $workflow->plan(10, $item->canonicalName, ['notes' => 'Nội dung khác'], self::CHECKPOINT);
        $review = $workflow->review($id, 10);
        self::assertNull($review['candidate']);
        self::assertSame($item->canonicalId, $review['reused'][0]['canonical_uuid']);
        $this->expectExceptionMessage('SPECIMEN_PLAN_BLOCKED');
        try {
            $workflow->submit($id, 10, $review['revision'], $review['fingerprint'], self::CHECKPOINT);
        } finally {
            self::assertSame([], $submitted->rows);
        }
    }

    public function test_existing_serial_blocks_before_capture_creation(): void
    {
        [$workflow, , $captures] = $this->runtime([$this->specimen()]);
        $this->expectExceptionMessage('SPECIMEN_SERIAL_NEEDS_REVIEW');
        try {
            $workflow->plan(10, 'Tên khác', ['serial_number' => ' abc123 '], self::CHECKPOINT);
        } finally {
            self::assertSame([], $captures->records);
        }
    }

    public function test_missing_permission_prevents_capture_creation(): void
    {
        [$workflow, , $captures] = $this->runtime(allowed: false);
        $this->expectExceptionMessage('SPECIMEN_WRITE_UNAVAILABLE');
        try {
            $workflow->plan(10, 'Hiện vật thử nghiệm', [], self::CHECKPOINT);
        } finally {
            self::assertSame([], $captures->records);
        }
    }

    public function test_wrong_actor_cannot_open_plan_and_stale_plan_cannot_submit(): void
    {
        [$workflow, , , $submitted] = $this->runtime();
        $id = $workflow->plan(10, 'Hiện vật thử nghiệm', [], self::CHECKPOINT);
        $review = $workflow->review($id, 10);
        try {
            $workflow->review($id, 11);
            self::fail('Another operator could open the plan.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('SPECIMEN_PLAN_NOT_FOUND', $e->getMessage());
        }
        $this->expectExceptionMessage('SPECIMEN_PLAN_STALE');
        try {
            $workflow->submit($id, 10, $review['revision'] - 1, $review['fingerprint'], self::CHECKPOINT);
        } finally {
            self::assertSame([], $submitted->rows);
        }
    }

    private function specimen(): AuthorityEntity
    {
        return new AuthorityEntity(UuidCodec::newV7(), 'specimen', 'specimen:physical-item', 'Đồng hồ thử nghiệm', 1, [
            'notes' => 'Cũ',
            'serial_number' => 'ABC123',
            'physical_provenance' => ['note' => 'Tư liệu sẵn có'],
            'technical_observations' => ['Kích thước' => 'Cũ', 'Bộ máy' => ['typed' => true]],
        ], revision: 3);
    }

    private function runtime(array $rows = [], bool $allowed = true): array
    {
        $authority = new class($rows) implements AuthorityCanonicalReader, AuthorityRepository {
            public function __construct(public array $rows) {}
            public function create(AuthorityEntity $entity): AuthorityEntity { throw new \LogicException('Unexpected direct create.'); }
            public function update(AuthorityEntity $entity, int $expectedRevision): AuthorityEntity { throw new \LogicException('Unexpected direct update.'); }
            public function rekey(AuthorityEntity $entity, string $oldStableKey, string $newStableKey, int $expectedRevision): AuthorityEntity { throw new \LogicException('Unexpected direct rekey.'); }
            public function findByCanonicalId(string $id): ?AuthorityEntity
            {
                foreach ($this->rows as $entity) if ($entity->canonicalId === $id) return $entity;
                return null;
            }
            public function findByStableKey(string $type, string $key): ?AuthorityEntity
            {
                foreach ($this->listByType($type, true) as $entity) if ($entity->stableKey === $key) return $entity;
                return null;
            }
            public function listByType(string $type, bool $includeRetired = false): array
            {
                return array_values(array_filter($this->rows, static fn (AuthorityEntity $entity): bool =>
                    $entity->entityType === $type && ($includeRetired || $entity->active())));
            }
        };
        $captures = new class implements CaptureRepository {
            public array $records = [];
            public function findByIdempotencyKey(string $key): ?CaptureRecord
            {
                foreach ($this->records as $record) if ($record->idempotencyKey === $key) return $record;
                return null;
            }
            public function findById(string $captureId): ?CaptureRecord { return $this->records[$captureId] ?? null; }
            public function create(CaptureRecord $record): CaptureRecord { return $this->save($record); }
            public function save(CaptureRecord $record): CaptureRecord { return $this->records[$record->captureId] = $record; }
        };
        $types = new EntityTypeRegistry();
        CanonicalEntityTypeCatalog::registerInto($types);
        $planner = new AuthorityIntentPlanner($authority, $types);
        $submitted = (object) ['rows' => []];
        $service = new AuthorityCaptureService(
            $captures,
            static fn (array $input, CaptureRecord $record): array => $planner->plan($input, [
                'capture_id' => $record->captureId, 'capture_revision' => (int) ($record->context['planning_revision'] ?? $record->revision),
            ]),
            applyPlan: static function (CaptureRecord $record, array $plan, array $ids) use ($submitted): array {
                $submitted->rows[] = ['plan' => $plan, 'ids' => $ids];
                return ['status' => 'REVIEW_REQUIRED', 'proposal_ids' => [UuidCodec::newV7()]];
            },
        );
        $workflow = new SpecimenAdminWorkflow(
            $authority, $captures,
            static fn (array $input): array => isset($input['capture_id'])
                ? $service->continueWithApproval($input['capture_id'], $input)->toArray()
                : $service->execute($input)->toArray(),
            static fn (): bool => $allowed,
        );
        return [$workflow, $authority, $captures, $submitted];
    }
}
