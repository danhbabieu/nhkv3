# Universal Supplemental Plan Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Produce one Capture-owned, reviewable cross-owner manifest with a single server-derived approval fingerprint and canonical owner receipts.

**Architecture:** A deterministic manifest builder validates and orders exact candidates. Registered adapters delegate planning and application to canonical owners. Capture persists the aggregate with revision CAS and audit history; no aggregate database transaction spans owners.

**Tech Stack:** PHP 8.2+, WordPress, PHPUnit 11, existing Capture repository, Governance services, MCP tool catalog/transport.

**Spec:** `docs/superpowers/specs/2026-11-29-universal-supplemental-plan-design.md`

## Global Constraints

- Use existing registered entity types and operation families only.
- Planning never writes semantic owners.
- Approval binds every candidate and dependency revision in one fingerprint.
- Apply routes through each canonical owner's existing Governance lifecycle.
- Preserve history and idempotency; never replace owner read-back with orchestration assertions.
- No Capture-specific UUID, names, IDs or policy exceptions in implementation.

## Review Focus

- Unknown owner or operation family is rejected before Capture persistence.
- Stale Capture or owner revision requires a newly reviewed fingerprint.
- Cyclic, missing or ambiguous dependencies cannot be approved.
- Exact replay returns the stored plan/receipt without advancing revisions.
- A partial apply resumes only unapplied candidates under unchanged bindings.

---

### Task 1: Deterministic manifest builder

**Files:** `SupplementalPlanManifest.php`, `SupplementalPlanManifestTest.php`.

- [x] Add a typed manifest builder that validates candidate identity, payload digest, dependencies and read-back obligations.
- [x] Test deterministic topological order, unknown dependency rejection, cycle rejection and fingerprint sensitivity to owner revision/provenance.
- [x] Run focused PHPUnit test.

### Task 2: Capture persistence and read-back

**Files:** `UniversalSupplementalPlanService.php`, `CaptureRecord` integration, `McpReadHandler.php`, focused tests.

- [x] Persist plan/approval/receipt history by Capture optimistic revision, with exact idempotent replay.
- [x] Return the full current manifest through canonical Capture read-back while redacting secrets.
- [x] Test preservation of predecessor plan and receipts across supersession.

### Task 3: Owner adapters and governed continuation

**Files:** adapter interface/registry and existing Authority, Media, Video, Knowledge, Source/Evidence, Dictionary and Graph owner integration points.

- [ ] Add one adapter per currently registered operation family; adapters produce frozen owner plans and revalidate before apply.
- [ ] Keep VideoSource refresh and Dictionary Entry/Sense on their native owner lifecycles.
- [x] Test Capture-level approval signature, revision/candidate binding, apply receipt and idempotent canonical read-back using a test adapter. Owner-level Governance adapter and partial-recovery tests remain open.

### Task 4: MCP exposure and live review packet

**Files:** `McpToolCatalog.php`, `McpTransport.php`, `Plugin.php`, integration tests, execution state.

- [ ] Expose PLAN/APPROVE/APPLY through the canonical Capture boundary and require fresh documentation checkpoint and capability checks.
- [ ] Run focused/full regression, PHP lint, preflight, `git diff --check`, and secret review.
- [ ] Deploy only after release gates; read the same Capture back through MCP and report one live fingerprint for owner approval before any apply.
