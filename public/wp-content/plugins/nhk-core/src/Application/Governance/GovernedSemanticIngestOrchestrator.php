<?php
declare(strict_types=1);

namespace NHK\Core\Application\Governance;

use NHK\Core\Application\Completion\CompletionCoordinator;
use NHK\Core\Contracts\Governance\GovernanceAuditSink;
use NHK\Core\Contracts\Governance\GovernedLifecycle;
use NHK\Core\Domain\Governance\AutomationMode;

final class GovernedSemanticIngestOrchestrator
{
    private CompletionCoordinator $completion;
    private string $currentOwnerType = '';
    /** @param callable(array<string,mixed>):bool $approvalPolicy
     *  @param callable(string):array<string,mixed> $apply */
    public function __construct(
        private GovernedLifecycle $governance,
        private $approvalPolicy,
        private $apply,
        private ?GovernanceAutomationPolicyResolver $policyResolver = null,
        private $projection = null,
        private ?GovernanceAuditSink $audit = null,
        ?CompletionCoordinator $completion = null,
        private $articlePublication = null,
    ) { $this->completion = $completion ?? new CompletionCoordinator(); }

    /** @param list<array<string,mixed>> $nodes @return list<array<string,mixed>> */
    public function run(array $nodes): array
    {
        $results = [];
        $verified = [];
        foreach ($nodes as $node) {
            $nodeOwner = strtolower(trim((string) ($node['entity_type'] ?? '')));
            $nodeTarget = is_array($node['target'] ?? null) ? $node['target'] : [];
            // MediaUsage is owned by MediaBindingService, but an Article
            // mutation still publishes through the Article owner boundary.
            $this->currentOwnerType = $nodeOwner === 'media' && strtolower(trim((string) ($nodeTarget['type'] ?? ''))) === 'wp_post'
                ? 'wp_post'
                : $nodeOwner;
            foreach ((array) ($node['dependency_ids'] ?? []) as $dependencyId) {
                if (!isset($verified[(string) $dependencyId])) throw new \RuntimeException('DEPENDENCY_NOT_VERIFIED');
            }
            $proposal = $this->governance->createFromArguments($node);
            // A continuation may rebuild the same governed command after its
            // original proposal already applied. Re-enter only the canonical
            // apply/read-back boundary; submitting or approving an APPLIED
            // proposal would manufacture a false transition failure.
            if ($proposal->state->value === 'applied') {
                $applied = ($this->apply)($proposal->id);
                if (!is_array($applied['canonical_readback'] ?? null)) {
                    throw new \RuntimeException('CANONICAL_READBACK_VERIFICATION_FAILED');
                }
                $verified[$proposal->id] = true;
                $results[] = $this->result($proposal->id, null, 'applied', 'canonical_readback', 'applied', $applied);
                continue;
            }
            $this->governance->submit($proposal->id);
            $review = $this->governance->review($proposal->id);
            $mode = $this->policyResolver?->resolveForNode($node);
            if (($review['state'] ?? '') !== 'submitted') {
                if ($mode !== null) {
                    $results[] = $this->blocked($proposal->id, $mode, 'review', ['REVIEW_STATE_INVALID'], (string) ($review['state'] ?? ''));
                    continue;
                }
                throw new \RuntimeException('MANUAL_APPROVAL_REQUIRED');
            }
            if ($mode === AutomationMode::REVIEW_REQUIRED || ($mode === null && !(bool) ($this->approvalPolicy)($review))) {
                if ($mode !== null) {
                    $results[] = $this->result($proposal->id, $mode, 'awaiting_review', 'review', 'submitted');
                    continue;
                }
                throw new \RuntimeException('MANUAL_APPROVAL_REQUIRED');
            }
            $approved = $this->governance->approve($proposal->id, $proposal->contentFingerprint, $proposal->dependencyFingerprint, $mode !== null ? '0' : 'orchestrator');
            $this->audit?->recordEvent('GovernanceAutomationApproved', 'proposal', $approved->id, 0, ['actor_kind' => 'system', 'mode' => $mode?->value ?? 'legacy']);
            $eligibility = $this->governance->eligibility($approved->id);
            if (!($eligibility['ready'] ?? false)) {
                if ($mode !== null) {
                    $results[] = $this->blocked($approved->id, $mode, 'eligibility', array_values(array_map('strval', (array) ($eligibility['reasons'] ?? ['DEPENDENCY_NOT_ELIGIBLE']))), 'approved');
                    continue;
                }
                throw new \RuntimeException('DEPENDENCY_NOT_ELIGIBLE');
            }
            if ($mode === AutomationMode::AUTO_APPROVE) {
                $results[] = $this->result($approved->id, $mode, 'ready_to_apply', 'eligibility', 'approved');
                continue;
            }
            try {
                $applied = ($this->apply)($approved->id);
            } catch (\Throwable $error) {
                if ($mode !== null) {
                    $results[] = $this->blocked($approved->id, $mode, 'apply', [$error->getMessage()], 'approved');
                    continue;
                }
                throw $error;
            }
            if (!is_array($applied['canonical_readback'] ?? null)) {
                if ($mode !== null) {
                    $results[] = $this->blocked($approved->id, $mode, 'canonical_readback', ['CANONICAL_READBACK_VERIFICATION_FAILED'], 'approved');
                    continue;
                }
                throw new \RuntimeException('CANONICAL_READBACK_VERIFICATION_FAILED');
            }
            $this->audit?->recordEvent('GovernanceAutomationApplied', 'proposal', $approved->id, 0, ['actor_kind' => 'system', 'mode' => $mode?->value ?? 'legacy']);
            if ($mode === AutomationMode::AUTO_PUBLISH) {
                if ($this->currentOwnerType === 'wp_post') {
                    if (!is_callable($this->articlePublication)) {
                        $results[] = $this->blocked($approved->id, $mode, 'article_publication', ['ARTICLE_PUBLICATION_BOUNDARY_UNAVAILABLE'], 'applied', $applied);
                        continue;
                    }
                    try {
                        $frontend = ($this->articlePublication)($approved, $applied);
                    } catch (\Throwable $error) {
                        $results[] = $this->blocked($approved->id, $mode, 'article_publication', [$error->getMessage()], 'applied', $applied);
                        continue;
                    }
                    if (!is_array($frontend) || ($frontend['frontend_available'] ?? false) !== true) {
                        $results[] = $this->blocked($approved->id, $mode, 'article_publication', ['ARTICLE_PUBLICATION_GATE_BLOCKED'], 'applied', $applied, is_array($frontend) ? $frontend : []);
                        continue;
                    }
                    $this->audit?->recordEvent('GovernanceAutomationPublished', 'proposal', $approved->id, 0, ['actor_kind' => 'system', 'mode' => $mode->value, 'publication_boundary' => 'OwnerPublicationApplicationService+ArticlePublicationGate']);
                    $results[] = $this->result($approved->id, $mode, 'published', 'article_publication', 'applied', $applied, $frontend);
                    continue;
                }
                if ($this->projection === null) {
                    $results[] = $this->blocked($approved->id, $mode, 'projection', ['PROJECTION_VERIFIER_UNAVAILABLE'], 'applied', $applied);
                    continue;
                }
                try {
                    $frontend = ($this->projection)($applied, $this->currentOwnerType, (string) ($applied['canonical_id'] ?? $applied['canonical_readback']['canonical_id'] ?? ''));
                } catch (\Throwable $error) {
                    $results[] = $this->blocked($approved->id, $mode, 'projection', [$error->getMessage()], 'applied', $applied);
                    continue;
                }
                if (!is_array($frontend) || ($frontend['frontend_available'] ?? false) !== true) {
                    $results[] = $this->blocked($approved->id, $mode, 'frontend', ['FRONTEND_NOT_AVAILABLE'], 'applied', $applied, is_array($frontend) ? $frontend : []);
                    continue;
                }
                $this->audit?->recordEvent('GovernanceAutomationPublished', 'proposal', $approved->id, 0, ['actor_kind' => 'system', 'mode' => $mode->value]);
                $results[] = $this->result($approved->id, $mode, 'published', 'frontend', 'applied', $applied, $frontend);
                continue;
            }
            $verified[$approved->id] = true;
            $results[] = $this->result($approved->id, $mode, 'applied', 'canonical_readback', 'applied', $applied);
        }
        return $results;
    }

    /** @return array<string,mixed> */
    private function result(string $proposalId, ?AutomationMode $mode, string $status, string $gate, string $state, array $apply = [], array $frontend = []): array
    {
        $result = ['status' => $status, 'mode' => $mode?->value ?? 'LEGACY', 'gate_reached' => $gate, 'proposal_id' => $proposalId, 'proposal_state' => $state, 'blockers' => []];
        if ($apply !== []) $result += ['canonical_id' => $apply['canonical_readback']['canonical_id'] ?? null, 'canonical_readback' => $apply['canonical_readback'], 'apply' => $apply];
        if ($frontend !== []) $result['frontend'] = $frontend;
        $result['completion'] = $this->completion->finalize($this->currentOwnerType, (string) ($result['canonical_id'] ?? ''), [
            'proposal_state' => $state,
            'canonical_readback' => $result['canonical_readback'] ?? null,
            'public_eligible' => ($frontend['public_eligible'] ?? $frontend['eligible'] ?? $frontend['frontend_available'] ?? null),
            'frontend_verified' => ($frontend['frontend_available'] ?? null),
            'blockers' => $result['blockers'],
        ]);
        return $result;
    }

    /** @return array<string,mixed> */
    private function blocked(string $proposalId, AutomationMode $mode, string $gate, array $blockers, string $state, array $apply = [], array $frontend = []): array
    {
        $result = $this->result($proposalId, $mode, 'blocked', $gate, $state, $apply, $frontend);
        $result['blockers'] = $blockers;
        $result['completion'] = $this->completion->finalize($this->currentOwnerType, (string) ($result['canonical_id'] ?? ''), [
            'proposal_state' => $state,
            'canonical_readback' => $result['canonical_readback'] ?? null,
            'public_eligible' => ($frontend['public_eligible'] ?? $frontend['eligible'] ?? $frontend['frontend_available'] ?? null),
            'frontend_verified' => ($frontend['frontend_available'] ?? null),
            'blockers' => $blockers,
        ]);
        return $result;
    }
}
