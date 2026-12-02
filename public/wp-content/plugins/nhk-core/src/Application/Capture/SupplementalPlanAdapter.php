<?php
declare(strict_types=1);

namespace NHK\Core\Application\Capture;

use NHK\Core\Domain\Capture\CaptureRecord;

/** Read-only planner for an existing canonical owner boundary. */
interface SupplementalPlanAdapter
{
    public function key(): string;
    /** @return list<string> */
    public function operationFamilies(): array;
    /** @param array<string,mixed> $operation @return array{candidates:list<array<string,mixed>>,obligations:array<string,mixed>} */
    public function plan(CaptureRecord $capture, array $operation): array;
    /** @param array<string,mixed> $candidate @param array<string,mixed> $authorization @return array<string,mixed> */
    public function apply(CaptureRecord $capture, array $candidate, array $authorization): array;
    /** @param array<string,mixed> $candidate @param array<string,mixed> $receipt @return array<string,mixed> */
    public function readBack(CaptureRecord $capture, array $candidate, array $receipt): array;
}
