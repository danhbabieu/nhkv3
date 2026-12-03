# Universal Supplemental Plan design

## Intent

Issue one reviewable, Capture-owned plan for cross-domain completion after the
original Capture plan has been applied. The plan must preserve independent
canonical owners while giving the owner one deterministic approval fingerprint.

## Goals and constraints

- Bind Capture ID, request fingerprint, current Capture revision, current
  Outcome Plan fingerprint, canonical owner identities/revisions, candidate
  payload digests, provenance, dependencies, idempotency keys, topological
  execution order and read-back obligations into one manifest fingerprint.
- Persist only orchestration state through the Capture repository. Do not write
  semantic records while planning or bypass any owner's Proposal, Approval,
  Eligibility, Controlled Apply or canonical read-back contract.
- Preserve predecessor plans, receipts and audit history. Replanning is an
  explicit successor; exact retries are idempotent.
- Keep Dictionary on its lexical curation boundary and Video source refresh on
  its governed Video boundary. Media, Knowledge, Source/Evidence, Authority and
  Graph retain their own canonical services.
- Include public dossier and frontend checks as read-only obligations, never as
  proof inferred from a saved plan.
- Reject unknown owners/operation families, stale revisions, unresolved
  dependencies, cycles, changed payloads and missing evidence.

## Approaches

1. **One Capture manifest with owner adapters (selected).** A deterministic
   coordinator collects exact plans from registered owner adapters and persists
   the aggregate in the current Capture. This matches the approved one-fingerprint
   requirement while preserving owner lifecycle boundaries and resumability.
2. **One generic multi-owner proposal.** Rejected because it would blur ownership
   and replace existing Governance lifecycles.
3. **Client-composed fingerprints.** Rejected because the client cannot bind
   canonical revisions, dependencies or server-issued signatures authoritatively.

## Architecture

The Capture coordinator validates a manifest assembled from server-side
registered adapters, orders candidates by dependency, and hashes the normalized
complete manifest. Planning may persist that manifest and its receipt in the
existing Capture record with optimistic revision. Approval is exact to that
fingerprint. Apply resumes candidates in deterministic order; each adapter
revalidates its frozen payload and invokes its owner's normal governed command.
Each candidate has its own idempotency and canonical read-back receipt, so
partial recovery does not require a cross-owner database transaction.

Evidence planning accepts an exact Claim and Source UUID pair, or an
`endpoint_keys` map containing their Knowledge and Source stable keys. For the
latter form each typed key must match exactly one producer in the same manifest.
The manifest binds both producers as dependencies. Before submitting Evidence
to Governance, the adapter matches each producer receipt against the active
canonical owner and revision, then signs the concrete Evidence command.

## Acceptance

Unit and integration regression cover dependency ordering, cycles, signature
binding, revision drift, replay, partial recovery, owner boundary preservation,
and read-back obligations. The live plan is not ready until the current runtime
returns the exact persisted manifest and one fingerprint for owner review.

## Non-goals

No semantic mutation, Article creation, direct database operation, fixture
allowlist, object-specific behavior or weakening of existing governance gates.
