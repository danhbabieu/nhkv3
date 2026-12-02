<?php
declare(strict_types=1);

namespace NHK\Core\Application\Capture;

use NHK\Core\Domain\Governance\CommandCanonicalizer;
use NHK\Core\Shared\Uuid\UuidCodec;

/** Builds a deterministic Capture-level approval manifest; it never applies an owner operation. */
final class SupplementalPlanManifest
{
    /** @param array<string,list<string>> $registeredOperationFamilies Adapter key to its registered operation families. */
    public function __construct(private array $registeredOperationFamilies) {}

    /** @param list<array<string,mixed>> $candidates @param array<string,mixed> $obligations @return array<string,mixed> */
    public function build(
        string $captureId,
        string $requestFingerprint,
        int $captureRevision,
        string $outcomePlanFingerprint,
        array $candidates,
        array $obligations,
    ): array {
        if (!UuidCodec::isValid($captureId)) throw new \InvalidArgumentException('SUPPLEMENTAL_CAPTURE_ID_INVALID');
        if (!preg_match('/^[a-f0-9]{64}$/i', $requestFingerprint)
            || !preg_match('/^[a-f0-9]{64}$/i', $outcomePlanFingerprint)
            || $captureRevision < 1) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_CAPTURE_BINDING_INVALID');
        }
        if ($candidates === [] || $obligations === []) throw new \InvalidArgumentException('SUPPLEMENTAL_PLAN_EMPTY');

        $normalized = [];
        foreach ($candidates as $candidate) {
            $candidate = $this->normalizeCandidate($candidate);
            $id = $candidate['candidate_id'];
            if (isset($normalized[$id])) throw new \InvalidArgumentException('SUPPLEMENTAL_CANDIDATE_DUPLICATE');
            $normalized[$id] = $candidate;
        }
        ksort($normalized, SORT_STRING);
        $order = $this->topologicalOrder($normalized);

        $manifest = [
            'manifest_version' => 1,
            'capture_id' => $captureId,
            'request_fingerprint' => strtolower($requestFingerprint),
            'capture_revision' => $captureRevision,
            'outcome_plan_fingerprint' => strtolower($outcomePlanFingerprint),
            'candidates' => $normalized,
            'execution_order' => $order,
            'obligations' => $obligations,
        ];
        $fingerprint = hash('sha256', CommandCanonicalizer::canonicalize($manifest));
        return ['manifest' => $manifest, 'fingerprint' => $fingerprint, 'execution_order' => $order];
    }

    /** @param array<string,mixed> $candidate @return array<string,mixed> */
    private function normalizeCandidate(array $candidate): array
    {
        $id = trim((string) ($candidate['candidate_id'] ?? ''));
        $adapter = trim((string) ($candidate['owner_adapter'] ?? ''));
        $family = trim((string) ($candidate['operation_family'] ?? ''));
        if ($id === '' || $adapter === '' || $family === '' || !isset($this->registeredOperationFamilies[$adapter])) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_OWNER_ADAPTER_UNREGISTERED');
        }
        if (!in_array($family, $this->registeredOperationFamilies[$adapter], true)) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_OPERATION_FAMILY_UNREGISTERED');
        }
        $canonicalId = isset($candidate['canonical_id']) ? trim((string) $candidate['canonical_id']) : '';
        $candidateKey = isset($candidate['candidate_key']) ? trim((string) $candidate['candidate_key']) : '';
        $revision = $candidate['expected_revision'] ?? null;
        if (($canonicalId === '' && $candidateKey === '')
            || ($canonicalId !== '' && (!is_int($revision) || $revision < 1))
            || ($revision !== null && (!is_int($revision) || $revision < 1))) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_CANDIDATE_IDENTITY_INVALID');
        }
        $payloadFingerprint = strtolower(trim((string) ($candidate['payload_fingerprint'] ?? '')));
        if (!preg_match('/^[a-f0-9]{64}$/', $payloadFingerprint)) throw new \InvalidArgumentException('SUPPLEMENTAL_PAYLOAD_FINGERPRINT_INVALID');
        $idempotencyKey = trim((string) ($candidate['idempotency_key'] ?? ''));
        $provenance = $candidate['provenance'] ?? null;
        $ownerPayload = $candidate['owner_payload'] ?? null;
        $readback = $candidate['readback'] ?? null;
        $dependencies = $candidate['dependencies'] ?? [];
        $endpoints = $candidate['endpoint_bindings'] ?? [];
        if ($idempotencyKey === '' || !is_array($provenance) || $provenance === []
            || !is_array($ownerPayload) || !is_array($readback) || $readback === [] || !is_array($dependencies) || !array_is_list($dependencies)
            || !is_array($endpoints) || !array_is_list($endpoints)) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_CANDIDATE_BINDING_INCOMPLETE');
        }
        $dependencies = array_values(array_unique(array_map('strval', $dependencies)));
        sort($dependencies, SORT_STRING);
        foreach ($endpoints as $endpoint) {
            if (!is_array($endpoint) || trim((string) ($endpoint['type'] ?? '')) === ''
                || trim((string) ($endpoint['id'] ?? '')) === ''
                || !is_int($endpoint['revision'] ?? null) || $endpoint['revision'] < 1) {
                throw new \InvalidArgumentException('SUPPLEMENTAL_ENDPOINT_BINDING_INVALID');
            }
        }
        return [
            'candidate_id' => $id,
            'owner_adapter' => $adapter,
            'operation_family' => $family,
            'action' => strtoupper(trim((string) ($candidate['action'] ?? ''))),
            'canonical_id' => $canonicalId !== '' ? $canonicalId : null,
            'candidate_key' => $candidateKey !== '' ? $candidateKey : null,
            'expected_revision' => $revision,
            'payload_fingerprint' => $payloadFingerprint,
            'owner_payload' => $ownerPayload,
            'dependencies' => $dependencies,
            'provenance' => $provenance,
            'idempotency_key' => $idempotencyKey,
            'endpoint_bindings' => array_values($endpoints),
            'readback' => $readback,
        ];
    }

    /** @param array<string,array<string,mixed>> $candidates @return list<string> */
    private function topologicalOrder(array $candidates): array
    {
        $indegree = array_fill_keys(array_keys($candidates), 0);
        $dependents = array_fill_keys(array_keys($candidates), []);
        foreach ($candidates as $id => $candidate) {
            foreach ($candidate['dependencies'] as $dependency) {
                if (!isset($candidates[$dependency])) throw new \InvalidArgumentException('SUPPLEMENTAL_DEPENDENCY_UNKNOWN');
                if ($dependency === $id) throw new \InvalidArgumentException('SUPPLEMENTAL_DEPENDENCY_CYCLE');
                $indegree[$id]++;
                $dependents[$dependency][] = $id;
            }
        }
        $ready = [];
        foreach ($indegree as $id => $degree) if ($degree === 0) $ready[] = $id;
        sort($ready, SORT_STRING);
        $order = [];
        while ($ready !== []) {
            $id = array_shift($ready);
            $order[] = $id;
            foreach ($dependents[$id] as $dependent) {
                if (--$indegree[$dependent] === 0) {
                    $ready[] = $dependent;
                    sort($ready, SORT_STRING);
                }
            }
        }
        if (count($order) !== count($candidates)) throw new \InvalidArgumentException('SUPPLEMENTAL_DEPENDENCY_CYCLE');
        return $order;
    }
}
