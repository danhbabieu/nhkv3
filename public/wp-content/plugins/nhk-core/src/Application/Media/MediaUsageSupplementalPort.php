<?php
declare(strict_types=1);

namespace NHK\Core\Application\Media;

use NHK\Core\Domain\Authority\AuthorityEntity;
use NHK\Core\Domain\Media\Media;

/** Exact read/apply surface needed by Capture's Universal MediaUsage adapter. */
interface MediaUsageSupplementalPort
{
    public function resolveMediaReference(array $reference): Media;
    public function resolveTargetReference(array $reference): AuthorityEntity;
    /** Submit, approve, check eligibility and apply through canonical Governance. */
    public function applyGovernedOperation(array $operation, array $authorization): array;
}
