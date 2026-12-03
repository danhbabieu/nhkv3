<?php
declare(strict_types=1);

namespace NHK\Core\Application\Capture;

use NHK\Core\Domain\Capture\CaptureRecord;

/** Dispatches planning to explicitly registered canonical-owner adapters. */
final class SupplementalPlanAdapterRegistry
{
    /** @var array<string,SupplementalPlanAdapter> */
    private array $adapters = [];

    /** @param list<SupplementalPlanAdapter> $adapters */
    public function __construct(array $adapters)
    {
        foreach ($adapters as $adapter) {
            $key = trim($adapter->key());
            $families = array_values(array_unique(array_map('strval', $adapter->operationFamilies())));
            if ($key === '' || $families === [] || isset($this->adapters[$key])) throw new \InvalidArgumentException('SUPPLEMENTAL_OWNER_ADAPTER_REGISTRATION_INVALID');
            foreach ($families as $family) if (trim($family) === '') throw new \InvalidArgumentException('SUPPLEMENTAL_OPERATION_FAMILY_REGISTRATION_INVALID');
            $this->adapters[$key] = $adapter;
        }
        ksort($this->adapters, SORT_STRING);
    }

    /** @return array<string,list<string>> */
    public function operationFamilies(): array
    {
        $families = [];
        foreach ($this->adapters as $key => $adapter) {
            $items = array_values(array_unique(array_map('strval', $adapter->operationFamilies())));
            sort($items, SORT_STRING);
            $families[$key] = $items;
        }
        return $families;
    }

    /** @param list<array<string,mixed>> $operations @return array{candidates:list<array<string,mixed>>,obligations:array<string,mixed>} */
    public function plan(CaptureRecord $capture, array $operations): array
    {
        if ($operations === []) throw new \InvalidArgumentException('SUPPLEMENTAL_PLAN_EMPTY');
        $candidates = [];
        $obligations = [];
        $candidateIds = [];
        $obligationAdapters = [];
        foreach ($operations as $operation) {
            if (!is_array($operation)) throw new \InvalidArgumentException('SUPPLEMENTAL_OPERATION_INVALID');
            $adapterKey = trim((string) ($operation['owner_adapter'] ?? ''));
            $family = trim((string) ($operation['operation_family'] ?? ''));
            $adapter = $this->adapters[$adapterKey] ?? null;
            if ($adapter === null) throw new \InvalidArgumentException('SUPPLEMENTAL_OWNER_ADAPTER_UNREGISTERED');
            if (!in_array($family, $adapter->operationFamilies(), true)) throw new \InvalidArgumentException('SUPPLEMENTAL_OPERATION_FAMILY_UNREGISTERED');
            $result = $adapter->plan($capture, $operation);
            if (!is_array($result['candidates'] ?? null) || !is_array($result['obligations'] ?? null)) throw new \UnexpectedValueException('SUPPLEMENTAL_ADAPTER_RESULT_INVALID');
            foreach ($result['candidates'] as $candidate) {
                if (!is_array($candidate) || ($candidate['owner_adapter'] ?? '') !== $adapterKey
                    || ($candidate['operation_family'] ?? '') !== $family) throw new \UnexpectedValueException('SUPPLEMENTAL_ADAPTER_CANDIDATE_BINDING_INVALID');
                $candidateId = trim((string) ($candidate['candidate_id'] ?? ''));
                if ($candidateId === '' || isset($candidateIds[$candidateId])) throw new \InvalidArgumentException('SUPPLEMENTAL_CANDIDATE_DUPLICATE');
                $candidateIds[$candidateId] = true;
                $candidates[] = $candidate;
            }
            foreach ($result['obligations'] as $obligationKey => $obligation) {
                $ids = $obligation['candidate_ids'] ?? null;
                if ($ids !== null && (!is_array($ids) || !array_is_list($ids) || !$ids
                    || array_filter($ids, 'is_string') !== $ids
                    || array_diff($ids, array_column($result['candidates'], 'candidate_id')))) {
                    throw new \InvalidArgumentException('SUPPLEMENTAL_OBLIGATION_CANDIDATE_BINDING_INVALID');
                }
                if (isset($obligations[$obligationKey])) {
                    if ($obligationAdapters[$obligationKey] !== $adapterKey) {
                        throw new \InvalidArgumentException('SUPPLEMENTAL_OBLIGATION_CONFLICT');
                    }
                    $previous = $obligations[$obligationKey];
                    if ($previous !== $obligation) {
                        $previousIds = $previous['candidate_ids'] ?? null;
                        $incomingIds = $obligation['candidate_ids'] ?? null;
                        unset($previous['candidate_ids'], $obligation['candidate_ids']);
                        if ($previous !== $obligation || !is_array($previousIds) || !is_array($incomingIds)) {
                            throw new \InvalidArgumentException('SUPPLEMENTAL_OBLIGATION_CONFLICT');
                        }
                        $ids = array_values(array_unique(array_merge($previousIds, $incomingIds)));
                        sort($ids, SORT_STRING);
                        $obligation['candidate_ids'] = $ids;
                    }
                }
                $obligationAdapters[$obligationKey] = $adapterKey;
                $obligations[$obligationKey] = $obligation;
            }
        }
        $producers = [];
        foreach ($candidates as $candidate) {
            $readback = $candidate['readback'] ?? [];
            $key = $readback['identity']['stable_key'] ?? null;
            if ($candidate['owner_adapter'] === 'knowledge' && is_string($key)) {
                $producers[$readback['entity_type']][$key][] = $candidate['candidate_id'];
            }
        }
        foreach ($candidates as $index => $candidate) {
            if ($candidate['operation_family'] !== 'knowledge:evidence_ingest') continue;
            foreach ($candidate['readback']['identity']['endpoint_keys'] ?? [] as $type => $key) {
                $matches = $producers[$type][$key] ?? [];
                if (count($matches) !== 1) throw new \InvalidArgumentException('SUPPLEMENTAL_EVIDENCE_PRODUCER_UNRESOLVED');
                $candidates[$index]['dependencies'][] = $matches[0];
            }
        }
        return ['candidates' => $candidates, 'obligations' => $obligations];
    }

    /** @param array<string,mixed> $candidate @param array<string,mixed> $authorization @return array<string,mixed> */
    public function apply(CaptureRecord $capture, array $candidate, array $authorization): array
    {
        return $this->adapterFor($candidate)->apply($capture, $candidate, $authorization);
    }

    /** @param array<string,mixed> $candidate @param array<string,mixed> $receipt @return array<string,mixed> */
    public function readBack(CaptureRecord $capture, array $candidate, array $receipt): array
    {
        return $this->adapterFor($candidate)->readBack($capture, $candidate, $receipt);
    }

    /** @param array<string,mixed> $candidate */
    private function adapterFor(array $candidate): SupplementalPlanAdapter
    {
        $key = trim((string) ($candidate['owner_adapter'] ?? ''));
        $family = trim((string) ($candidate['operation_family'] ?? ''));
        $adapter = $this->adapters[$key] ?? null;
        if ($adapter === null || !in_array($family, $adapter->operationFamilies(), true)) {
            throw new \InvalidArgumentException('SUPPLEMENTAL_OWNER_ADAPTER_UNREGISTERED');
        }
        return $adapter;
    }
}
