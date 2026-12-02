<?php
declare(strict_types=1);

namespace NHK\Core\Application\Governance;

use NHK\Core\Domain\Governance\Proposal;

/** Application boundary for the existing proposal Governance lifecycle. */
interface GovernedProposalLifecycle
{
    public function createFromArguments(array $arguments): Proposal;
    public function findByIdempotencyKey(string $key): ?Proposal;
    public function submit(string $id): Proposal;
    public function approve(string $id, string $contentFingerprint, string $dependencyFingerprint, string $actor): Proposal;
    public function eligibility(string $id): array;
    public function apply(string $id): array;
}
