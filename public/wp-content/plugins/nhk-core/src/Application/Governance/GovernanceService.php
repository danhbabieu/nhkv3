<?php
declare(strict_types=1);

namespace NHK\Core\Application\Governance;

use NHK\Core\Contracts\Governance\{GovernanceAuditSink, GovernanceAuthorizer, ProposalRepository};
use NHK\Core\Domain\Governance\{Proposal, ProposalState, ProposalSubjectBindingValidator};
use NHK\Core\Domain\Governance\CommandCanonicalizer;
use NHK\Core\Governance\Exception\{InvalidProposalTransition, ProposalBindingConflict, ProposalIdempotencyConflict, ProposalNotFound};
use NHK\Core\Contracts\Shared\TransactionManager;

final class GovernanceService
{
    public function __construct(private ProposalRepository $repository, private ?GovernanceAuditSink $audit = null, private ?TransactionManager $transactions = null, private ?GovernanceAuthorizer $authorizer = null) {}

    public function create(Proposal $proposal): Proposal
    {
        $this->authorizer?->require('nhk_create_proposals');
        ProposalSubjectBindingValidator::assertValid($proposal);
        if ($proposal->idempotencyKey === '') throw new ProposalBindingConflict('Idempotency key is required.');
        $byKey = $this->repository->findByIdempotencyKey($proposal->idempotencyKey);
        if ($byKey !== null) {
            if ($this->sameCommand($byKey, $proposal)) return $byKey;
            throw new ProposalIdempotencyConflict('Idempotency key is already bound to different content.');
        }
        $existing = $this->repository->find($proposal->id);
        if ($existing !== null) {
            if ($this->sameCommand($existing, $proposal)) return $existing;
            throw new ProposalBindingConflict('Proposal id is already bound to different content.');
        }
        $saved = $this->repository->create($proposal);
        $this->audit?->record('created', $saved);
        return $saved;
    }

    public function review(string $id): Proposal
    {
        $this->authorizer?->require('nhk_view_governance');
        return $this->get($id);
    }

    public function findByIdempotencyKey(string $key): ?Proposal
    {
        return $this->repository->findByIdempotencyKey($key);
    }

    public function submit(string $id): Proposal
    {
        $this->authorizer?->require('nhk_submit_proposals');
        return $this->withLockedProposal($id, function (Proposal $proposal): Proposal {
            if ($proposal->state !== ProposalState::DRAFT) throw new InvalidProposalTransition('Only draft proposals can be submitted.');
            return $this->transition($proposal, ProposalState::SUBMITTED, $proposal->actor, 'submitted');
        });
    }

    public function approve(string $id, string $contentFingerprint, string $dependencyFingerprint, string $actor): Proposal
    {
        $this->authorizer?->require('nhk_approve_proposals');
        $approve = function () use ($id, $contentFingerprint, $dependencyFingerprint, $actor): Proposal {
            $proposal = $this->repository->findForUpdate($id) ?? throw new ProposalNotFound('Proposal not found.');
            if (!in_array($proposal->state, [ProposalState::DRAFT, ProposalState::SUBMITTED], true)) throw new InvalidProposalTransition('Only draft or submitted proposals can be approved.');
            ProposalSubjectBindingValidator::assertValid($proposal);
            if ($proposal->contentFingerprint !== $contentFingerprint || $proposal->dependencyFingerprint !== $dependencyFingerprint) throw new ProposalBindingConflict('Approval binding no longer matches the proposal.');
            $saved = $this->transition($proposal, ProposalState::APPROVED, $actor, 'approved');
            $this->repository->recordApproval($saved, $actor);
            return $saved;
        };
        return $this->transactions ? $this->transactions->transactional($approve) : $approve();
    }

    public function reject(string $id, string $actor): Proposal
    {
        $this->authorizer?->require('nhk_approve_proposals');
        return $this->withLockedProposal($id, function (Proposal $proposal) use ($actor): Proposal {
            if (!in_array($proposal->state, [ProposalState::DRAFT, ProposalState::SUBMITTED], true)) throw new InvalidProposalTransition('Only draft or submitted proposals can be rejected.');
            return $this->transition($proposal, ProposalState::REJECTED, $actor, 'rejected');
        });
    }

    public function cancel(string $id, string $actor): Proposal
    {
        $this->authorizer?->require('nhk_submit_proposals');
        return $this->withLockedProposal($id, function (Proposal $proposal) use ($actor): Proposal {
            if(in_array($proposal->state,[ProposalState::APPLIED,ProposalState::REJECTED,ProposalState::CANCELLED,ProposalState::SUPERSEDED],true))throw new InvalidProposalTransition('Terminal proposals cannot be cancelled.');
            return $this->transition($proposal,ProposalState::CANCELLED,$actor,'cancelled');
        });
    }

    public function supersede(string $id, string $replacementId, string $actor): Proposal
    {
        $this->authorizer?->require('nhk_submit_proposals');
        return $this->withLockedProposal($id, function (Proposal $proposal) use ($replacementId, $actor): Proposal {
            if(in_array($proposal->state,[ProposalState::APPLIED,ProposalState::REJECTED,ProposalState::CANCELLED,ProposalState::SUPERSEDED],true))throw new InvalidProposalTransition('Terminal proposals cannot be superseded.');
            $this->get($replacementId);
            return $this->transition($proposal,ProposalState::SUPERSEDED,$actor,'superseded',$replacementId);
        });
    }

    public function markApplied(string $id, int $actualRevision, string $contentFingerprint, string $dependencyFingerprint): Proposal
    {
        $this->authorizer?->require('nhk_apply_proposals');
        return $this->withLockedProposal($id, function (Proposal $proposal) use ($actualRevision, $contentFingerprint, $dependencyFingerprint): Proposal {
            if ($proposal->state !== ProposalState::APPROVED) throw new InvalidProposalTransition('Only approved proposals can be applied.');
            if ($actualRevision !== $proposal->expectedRevision || $contentFingerprint !== $proposal->contentFingerprint || $dependencyFingerprint !== $proposal->dependencyFingerprint) {
                throw new ProposalBindingConflict('Approved proposal is stale or has changed dependencies.');
            }
            return $this->transition($proposal, ProposalState::APPLIED, $proposal->decisionActor, 'applied');
        });
    }

    private function get(string $id): Proposal
    {
        return $this->repository->find($id) ?? throw new ProposalNotFound('Proposal not found.');
    }

    /** @param callable(Proposal): Proposal $callback */
    private function withLockedProposal(string $id, callable $callback): Proposal
    {
        $work = fn (): Proposal => $callback($this->repository->findForUpdate($id) ?? throw new ProposalNotFound('Proposal not found.'));
        return $this->transactions ? $this->transactions->transactional($work) : $work();
    }

    private function sameCommand(Proposal $left, Proposal $right): bool
    {
        // A replay may carry a freshly signed/expired staging envelope. That
        // envelope is execution metadata, not a new domain command. Compare
        // the canonical command and all revision/endpoint bindings instead.
        // This keeps true payload or stale-revision changes fail-closed.
        return $left->subjectId === $right->subjectId
            && $left->operation === $right->operation
            && $left->targetUuid === $right->targetUuid
            && $left->expectedRevision === $right->expectedRevision
            && $left->dependencyFingerprint === $right->dependencyFingerprint
            && $this->sameContentBinding($left, $right)
            && CommandCanonicalizer::canonicalizeForReplay($left->payload)
                === CommandCanonicalizer::canonicalizeForReplay($right->payload);
    }

    private function sameContentBinding(Proposal $left, Proposal $right): bool
    {
        $leftHex = preg_match('/^[a-f0-9]{64}$/i', $left->contentFingerprint) === 1;
        $rightHex = preg_match('/^[a-f0-9]{64}$/i', $right->contentFingerprint) === 1;
        // Hex fingerprints are generated from the canonical command and may
        // legitimately change when only a signed staging envelope is renewed.
        // Human/legacy opaque bindings remain strict and are never ignored.
        return ($leftHex && $rightHex) || $left->contentFingerprint === $right->contentFingerprint;
    }

    private function transition(Proposal $proposal, ProposalState $state, ?string $actor, string $event, ?string $supersededBy = null): Proposal
    {
        $next = $proposal->transition($state, $actor, gmdate('Y-m-d H:i:s.u'), $supersededBy);
        $saved = $this->repository->save($next);
        $this->audit?->record($event, $saved);
        return $saved;
    }
}
