<?php
declare(strict_types=1);

namespace NHK\Core\Application\Media;

use NHK\Core\Application\Governance\GovernedProposalLifecycle;

/** Narrow adapter for the existing proposal lifecycle used by MediaUsage. */
interface GovernedMediaUsageLifecycle extends GovernedProposalLifecycle {}
