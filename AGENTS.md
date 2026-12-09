# NHK V3 Autonomous Engineering Rules

## Constitution — mandatory first read

Before any NHK V3 architectural or implementation work, every Codex session MUST
read the following chain directly and in order:

AGENTS.md
→ docs/constitution/READ_FIRST.md
→ docs/constitution/NHK_V3_CONSTITUTION.md
→ relevant normative contracts

The session MUST also read the canonical Constitution directly:

docs/constitution/NHK_V3_CONSTITUTION.md

This is the only normative Constitution. Specs, plans, audits, execution state,
parity matrices, READMEs and historical V2 material are subordinate evidence or
implementation guidance. If any source conflicts with the Constitution, mark it
CONSTITUTION_CONFLICT; do not weaken the Constitution to legalize code.

`docs/constitution/READ_FIRST.md` is a non-normative router only; it is not a
second Constitution. For Article Ingest work, read
`docs/architecture/ARTICLE_INGEST_CONTRACT.md` and the relevant MCP contracts
after the Constitution.

## Scope and workspace

- Official workspace: /Users/imac24-2125d/Developer/nhk-v3
- Repository: https://github.com/danhbabieu/nhkv3.git
- Default branch: main
- This repository is the only implementation workspace for NHK V3.

## Non-negotiable architecture

- Structure first. Relationships first. Data later.
- WordPress native wp_posts is the sole source of truth for editorial title,
  body, author, dates, categories, archives, homepage, search, RSS, sitemap and
  editorial URLs.
- Authority owns canonical semantic entities; Knowledge owns atomic claims;
  Source/Evidence owns provenance/support; Graph is the single relation system;
  Governance owns durable semantic mutations; Media, MediaAsset, MediaUsage and
  Video retain distinct boundaries.
- Specimen means one concrete physical object. Product means a listing/offer and
  is never the physical object's identity.
- Runtime registries/contracts are executable boundaries. Never invent an entity
  type, endpoint type, predicate, relation type, canonical field, attribute,
  operation or knowledge profile from fixtures, UI, V2 or legacy structures.
- Preserve canonical UUID/stable-key, optimistic revision, typed relation,
  provenance, readiness, idempotency, public identity and fail-closed
  invariants.

## Data and database safety

- Do not migrate, import, parse or populate legacy article bodies under the
  current Constitution scope.
- Do not mutate V2 data. Production Specimen maintenance is subject to the
  governed Specimen amendment. Bounded Dictionary lexical editorial work
  requires Constitution §25.2 runtime acceptance and explicit activation.
- Staging semantic mutation is normally forbidden, except for an explicitly user-approved, bounded NHK V3 live acceptance on existing objects.
- A staging acceptance mutation is allowed only when all of the following are true:
  - fresh documentation bootstrap passes;
  - the deployed build identity has been verified;
  - exact existing object IDs are supplied;
  - a duplicate/read-only audit is completed first;
  - only canonical NHK V3 governed workflows are used;
  - no generic WordPress writer, direct database write, or Governance bypass is used;
  - the operation is idempotent and canonical read-back is performed after mutation;
  - if runtime state differs from the approved scope, stop fail-closed.
- `STAGING_ACCEPTANCE_SCOPE` is the bounded, fail-closed project-local
  authorization contract for an explicitly approved staging run. It is scoped
  by exact existing IDs and operation families; it never grants unrestricted
  semantic writes or direct-writer access.
- No object-specific staging allowlist is part of repository policy. Every
  staging acceptance must use a server-issued, signed exact packet bound to the
  current Capture/request, registered operation family, canonical IDs, stable
  keys/revisions, dependency closure, capability, expiry and idempotency.
  Missing or stale runtime state remains fail-closed.

- Staging Conversational Authority acceptance is permitted only through the
  canonical Capture → exact server-owned Plan → explicit owner confirmation →
  server-signed bounded scope → Governance lifecycle for registered Authority
  operations. The runtime binds every transaction to its exact Capture/request,
  current plan, selected candidates, dependency closure, endpoint UUIDs and
  revisions, registered predicates, expiry and HMAC. No object-specific
  Capture, name, request, plan or candidate allowlist belongs in repository
  policy; production remains fail-closed.
- Historical acceptance identifiers may remain in dated execution evidence or
  fixtures only; they are never repository authorization.

- Capture continuation, Media binding, Authority and Video acceptance use the
  same bounded packet law. Direct compatibility operations remain internal-only;
  no generic WordPress writer, direct SQL/DB, Governance bypass, duplicate
  binary, new semantic owner or hard delete is authorized by this policy.



- Development database is `nhk_v3`. The authorized isolated NHK V3 TEST
  RUNTIME is an explicit identity tuple: `WP_ENVIRONMENT_TYPE=staging`,
  database `nhk_v3_test`, site/home URL `http://nhk-v3-test.local` and
  runtime/project identity `nhk-v3`. This database/site are locally isolated;
  the staging environment marker preserves staging-specific Governance guards.
- nhk_v3 permits health, smoke checks, schema inspection, non-destructive
  additions and UP migrations only. Never run DOWN, DROP, TRUNCATE or reset
  there.
- Destructive integration operations are allowed only on that exact TEST
  RUNTIME identity, guarded by TestDatabaseGuard. Environment-only or
  arbitrary staging authorization is forbidden.
- The separate Demo/staging identity is `staging / erourxcg_nhkv3 /
  https://demo.1945.vn / nhk-v3`; it is never a PHPUnit database and never
  permits destructive tests, DOWN, DROP, TRUNCATE or reset. Its own staging
  release policy remains exact.
- Never seed entities, backfill Graph edges, repair identity, assign public
  slugs or alter semantic records unless the separately governed contract and
  user-authorized task explicitly allow it.

## Workflow and quality gates

- Inspect git status before work and preserve existing changes. Never use
  git reset --hard, git clean -fd, git checkout -- ., or destructive restore.
- Read docs/architecture/V3_EXECUTION_STATE.md before each checkpoint and update
  it after the checkpoint. Read docs/architecture/V2_V3_PARITY_MATRIX.md before
  claiming parity.
- Use the smallest constitution-compliant vertical slice. Add relevant tests,
  run PHP lint, migration checks for schema changes, git diff --check and a
  secret review before a checkpoint commit.
- Do not downgrade tests or hide failures with broad catches that report
  success. Empty data, unavailable runtime, hydration loss and infrastructure
  failure must remain distinguishable.
- Do not commit local env files, credentials, dumps containing secrets, private
  keys, tokens or API secrets.
- Frontend work must follow the frontend law in the single Constitution:
  Vietnamese-first public copy, controlled typography/tokens, accessible
  semantic HTML, responsive layouts, real query services and honest empty/error
  states.

## Stop conditions

Stop and ask the user before irreversible real-data deletion, destructive
production migration, modifying V2 production, changing a locked architectural
invariant, resolving severe identity ambiguity, merging identities, proceeding
through unresolved CONSTITUTION_CONFLICT, or continuing without required
external credentials/infrastructure.

Independent Production releases on nhakho.vn follow TEST → COMMIT → PUSH →
BACKUP → DEPLOY → VERIFY under the 2026-12-09 incremental-delivery
amendment. Record compatibility, verified backup, rollback and runtime
read-back for each release. Routine releases are preapproved. Material
security changes, irreversible migrations and changes that could lose
data require separate approval. Runtime write activation is distinct
from deploying code. Pushes and merges remain subject to platform policy.

V2 and demo.1945.vn may be read-only behavioral, structural, route and sample
references. They are not schema authority, normative architecture or
authorization to migrate article bodies. Tinhte may inform information
architecture and interaction patterns only; do not copy its branding, assets,
markup, styles or proprietary content.

## Autonomous execution

The repository may proceed through approved phases automatically only while the
work remains inside the Constitution. Continue through coherent vertical slices
with evidence, tests, lint, diff checks, secret review, execution-state updates
and logical commits. Human gates remain binding, including final production
changes outside the incremental release authority, destructive real-data
operations, identity-risking merges, missing credentials and unresolved
constitutional conflicts.

The public experience is an editorial NHK discovery surface: Posts remain
editorial truth while Authority, Knowledge, Graph, Media and Video are queried
through application services. Public UI must not expose internal terms, fixtures,
unavailable modules or invented metrics/content. Projection work must not create
semantic types, relations or fields outside the runtime registry/contract.

## General intake operations

- Fix root causes through shared contracts and canonical workflows. Do not
  hardcode IDs, names, posts, or one-case exceptions, and do not repair data
  by direct database edits. Cover equivalent cases with regression tests.
- Catalogue intake creates Specimen and Product with optional commercial
  attributes. Preserve missing states as unspecified, and require explicit
  Article intent before adding an Article to catalogue intake.
- Reuse existing Capture and owner identities through Governance when
  continuing an intake. Refer to the Specimen / Product Relationship Contract.
