<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Capture\SupplementalPlanManifest;
use NHK\Core\Shared\Uuid\UuidCodec;
use PHPUnit\Framework\TestCase;

final class UniversalSupplementalPlanManifestTest extends TestCase
{
    public function test_manifest_has_one_deterministic_fingerprint_and_dependency_order(): void
    {
        $builder = new SupplementalPlanManifest($this->adapters('authority', 'video', 'graph'));
        $captureId = UuidCodec::newV7();
        $first = $builder->build($captureId, str_repeat('a', 64), 34, str_repeat('b', 64),
            [$this->candidate('relation', 'graph', $captureId, ['video']), $this->candidate('video', 'video', $captureId), $this->candidate('specimen', 'authority', $captureId)],
            ['public' => ['state' => 'REQUIRED', 'reason' => 'REQUESTED']]);
        $reordered = $builder->build($captureId, str_repeat('a', 64), 34, str_repeat('b', 64),
            [$this->candidate('specimen', 'authority', $captureId), $this->candidate('video', 'video', $captureId), $this->candidate('relation', 'graph', $captureId, ['video'])],
            ['public' => ['state' => 'REQUIRED', 'reason' => 'REQUESTED']]);

        self::assertSame(['specimen', 'video', 'relation'], $first['execution_order']);
        self::assertSame($first['fingerprint'], $reordered['fingerprint']);
        self::assertSame($first['manifest'], $reordered['manifest']);
    }

    public function test_fingerprint_binds_capture_outcome_owner_revision_evidence_and_obligations(): void
    {
        $builder = new SupplementalPlanManifest($this->adapters('media'));
        $captureId = UuidCodec::newV7();
        $candidate = $this->candidate('media-usage', 'media', $captureId);
        $baseline = $builder->build($captureId, str_repeat('a', 64), 34, str_repeat('b', 64), [$candidate], ['frontend' => ['state' => 'REQUIRED']]);

        $candidate['expected_revision']++;
        $changed = $builder->build($captureId, str_repeat('a', 64), 34, str_repeat('b', 64), [$candidate], ['frontend' => ['state' => 'REQUIRED']]);
        self::assertNotSame($baseline['fingerprint'], $changed['fingerprint']);
    }

    public function test_manifest_retains_and_fingerprints_the_frozen_owner_payload(): void
    {
        $builder = new SupplementalPlanManifest($this->adapters('authority'));
        $captureId = UuidCodec::newV7();
        $candidate = $this->candidate('authority-write', 'authority', $captureId);
        $candidate['owner_payload'] = ['operation' => 'CREATE', 'fields' => ['name' => 'Example']];
        $first = $builder->build($captureId, str_repeat('a', 64), 34, str_repeat('b', 64), [$candidate], ['owner' => ['state' => 'REQUIRED']]);

        $candidate['owner_payload']['fields']['name'] = 'Changed example';
        $changed = $builder->build($captureId, str_repeat('a', 64), 34, str_repeat('b', 64), [$candidate], ['owner' => ['state' => 'REQUIRED']]);

        self::assertSame('Example', $first['manifest']['candidates']['authority-write']['owner_payload']['fields']['name']);
        self::assertNotSame($first['fingerprint'], $changed['fingerprint']);
    }

    public function test_unknown_adapter_and_missing_dependency_fail_closed(): void
    {
        $builder = new SupplementalPlanManifest($this->adapters('authority'));
        $captureId = UuidCodec::newV7();
        $this->expectExceptionMessage('SUPPLEMENTAL_OWNER_ADAPTER_UNREGISTERED');
        $builder->build($captureId, str_repeat('a', 64), 34, str_repeat('b', 64), [$this->candidate('x', 'unregistered', $captureId)], ['public' => ['state' => 'OPTIONAL']]);
    }

    public function test_missing_dependency_and_cycle_fail_closed(): void
    {
        $builder = new SupplementalPlanManifest($this->adapters('authority', 'graph'));
        $captureId = UuidCodec::newV7();
        try {
            $builder->build($captureId, str_repeat('a', 64), 34, str_repeat('b', 64), [$this->candidate('edge', 'graph', $captureId, ['missing'])], ['public' => ['state' => 'OPTIONAL']]);
            self::fail('Missing dependency must block the plan.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('SUPPLEMENTAL_DEPENDENCY_UNKNOWN', $exception->getMessage());
        }
        $this->expectExceptionMessage('SUPPLEMENTAL_DEPENDENCY_CYCLE');
        $builder->build($captureId, str_repeat('a', 64), 34, str_repeat('b', 64), [
            $this->candidate('a', 'authority', $captureId, ['b']), $this->candidate('b', 'graph', $captureId, ['a']),
        ], ['public' => ['state' => 'OPTIONAL']]);
    }

    private function candidate(string $id, string $adapter, string $captureId, array $dependencies = []): array
    {
        return [
            'candidate_id' => $id,
            'owner_adapter' => $adapter,
            'operation_family' => $adapter . ':registered-operation',
            'action' => 'PLAN',
            'canonical_id' => null,
            'candidate_key' => 'candidate:' . $id,
            'expected_revision' => 1,
            'payload_fingerprint' => str_repeat('c', 64),
            'owner_payload' => ['candidate' => $id],
            'dependencies' => $dependencies,
            'provenance' => ['kind' => 'EXPLICIT_CAPTURE_INPUT', 'reference' => 'evidence:' . $id],
            'idempotency_key' => 'capture-plan:' . $id,
            'endpoint_bindings' => [['type' => 'specimen', 'id' => $captureId, 'revision' => 1]],
            'readback' => ['owner' => true, 'public' => true],
        ];
    }

    /** @return array<string,list<string>> */
    private function adapters(string ...$names): array
    {
        $result = [];
        foreach ($names as $name) $result[$name] = [$name . ':registered-operation'];
        return $result;
    }
}
