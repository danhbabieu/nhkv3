# NHK V3 Master Plan

> **NON-NORMATIVE.** This is execution evidence and implementation guidance.
> If it conflicts with `docs/constitution/NHK_V3_CONSTITUTION.md`, the
> Constitution controls.

Status is based on code and test evidence, not commit titles.

Article research preflight continuation (2026-09-03) adds the first shared
bounded semantic traversal and route-gated, evidence-aware read planning
slice. It remains partial until the complete acceptance matrix and guarded
integration evidence pass.

Latest P0 content-operations slice (2026-09-03): the Article Semantic/SEO
Research Preflight contract, Article SEO Projection contract, shared control
plane mapping and catalog-derived `McpCapabilityManifest` are present. This is
documentation plus a read-only capability boundary only; the full research
inventory/planner, editorial/taxonomy gateways and Admin parity remain open.

Media ingest policy checkpoint (2026-09-08): `nhk.media.upload-batch` is the
canonical multipart binary transport; its one-file case is batch size one.
Native WordPress attachment creation, metadata/derivative generation and
canonical read-back precede the separate governed `nhk-v3/media-ingest`
attachment-adoption boundary. `wp_upload_media_from_url` is secondary/import;
base64 `wp_upload_media` is fallback/compatibility, not the primary path.
Upload transport does not infer or apply semantic relations or
Knowledge/Source/Evidence truth during its storage phase. After governed Media
ingest and canonical read-back, Constitution §20.1 requires bounded semantic
reconciliation and application of every justified useful registered relation;
weak/speculative edges remain rejected. Code-side batch/idempotency
implementation exists; live multipart acceptance and target runtime read-back
remain pending.

Site-wide presentation checkpoint (2026-09-14): the shared read-side ordering
and relationship presentation seams now cover public entity collections,
related content, generic dossier relations, Home, Media, Video, Knowledge and
semantic Search. The profile-driven Clock Type surface presents as “Nhóm đồng
hồ” while retaining `clock_type` and `/loai-dong-ho/`; the fallback navigation
and homepage group cards are data-driven and readiness-filtered. No semantic
backfill or live mutation was performed. Full page-family migration, guarded
integration/runtime evidence, deployment and live frontend acceptance remain
open.

Video recovery runtime checkpoint (2026-09-12): the actual V3-1309 target was
proven as read-only staging, so it was not mutated. The repository now has a
bounded immutable Video editorial enrichment context/service and a deterministic
`CONTENT_COMPLETE` gate joined to technical/public/frontend completion. The
five-item first recovery wave is planned, but an isolated data-bearing
non-staging runtime and governed V3 semantic snapshot importer are not yet
provisioned; no golden restore acceptance or recovery Apply is claimed.

| Phase | Status | Evidence / next gate |
|---|---|---|
| P0 Bootstrap | ACCEPTED/CLOSED | Repository and V3 boundaries established. |
| P1 Legacy Audit | ACCEPTED/CLOSED | `09_P1_SOURCE_AUDIT.md`, `07_LEGACY_INHERITANCE_MATRIX.md`. |
| P2 Graph Core | ACCEPTED/CLOSED | `12_P2_ACCEPTANCE_MATRIX.md`. |
| P3 Authority Core | ACCEPTED/CLOSED | `14_P3_ACCEPTANCE_MATRIX.md`, `15_P3_INTEGRATION_ACCEPTANCE.md`. |
| P4 Governance Core | ACCEPTED/CLOSED | All acceptance rows pass; Migration003 UP-only applied to `nhk_v3`; health is 3/3. |
| P5 Canonical Domain Foundation | ACCEPTED/CLOSED | Nine registry-backed canonical types, typed and type-specific payload format validation, generic persistence/lifecycle/update and Graph endpoint resolution are covered by unit/integration evidence; public Entity REST/MCP/theme reads enforce active/type/allowlisted-payload gates and omit lifecycle fields. |
| P6 Media + Video | IN PROGRESS | Media identity/asset/usage and external Video persistence plus public archive/detail vertical slices are implemented; governed Media and Video ingest now use the same Controlled Apply boundary, public Media serializers use lifecycle-free reader-safe fields and only serialize PUBLIC assets resolved by binary integrity delivery, while WP runtime and V2 data gates remain. |
| P7 Knowledge + Source + Evidence + Post Graph | IN PROGRESS | Atomic claims, provenance, persistence, optimistic lifecycle mutations and Post semantic links are implemented; governed Knowledge/Source/Evidence ingest is proven through Controlled Apply, public reads omit lifecycle/provenance metadata and enforce active/public claim-source gates, while V2 field-level and public provenance policy remain open. |
| P8 Admin + MCP operational layer | IN PROGRESS | NHK Admin console now includes semantic/Graph lookup for Media, Video, Knowledge Claim, Source and Evidence plus governed proposal composer with explicit label/id associations; proposal detail visibly reports state, revisions, direct dependency UUIDs and binding, latest Apply status and an eligibility/block-reason summary before the operator requests full reason codes; relation mutations, eligibility/Controlled Apply across canonical repositories, semantic read/search APIs, governed `nhk.media.ingest`/`nhk.video.ingest`/`nhk.knowledge.ingest`/`nhk.source.ingest`/`nhk.evidence.ingest` and capability-gated local Streamable HTTP MCP transport are wired; standard modern `initialize`, header-only `tools/list`/`tools/call` and initialized notification are accepted with mismatch guards, and WordPress REST CORS allows the MCP protocol assertion headers; external adapter mapping/deployment interoperability and runtime QA remain pending. |
| P9 Frontend/UI parity | IN PROGRESS | Responsive NHK editorial theme now includes HomePageQuery discovery, grouped semantic search, read-only Authority comparison, featured/latest/topics/semantic modules, canonical entity/related, Post Graph-derived related groups, Media gallery and Video archive/detail surfaces with SEO metadata; skip-link/main targets, keyboard-visible menu ARIA state, focus-visible styling, decorative image handling, long-key wrapping and NHK link contrast are contract-tested; desktop visual inspection, a 32-combination 390px/768px route/page-state sweep and nine additional mobile route screenshots pass, while active Video detail remains data-gated; read-only V2 reference QA revalidated 12 Tri thức cards, 15 Brand/Model cards and honest empty states, with Tinhte used only for dense-feed/featured/quick-view interaction patterns. |
| P10 V2 → V3 Data Migration | IN PROGRESS | Versioned V2 normalize/export, guarded backup/restore, Migration006 ledger, Migration007 Evidence metadata, Migration008 MediaAsset metadata/visibility, Migration009 non-canonical projection context, governed native-post/entity/Knowledge URL redirects and resumable apply are implemented; policy-normalized local-dev checkpoint imported 3,961 rows including 1,581 bounded projection contexts, field-level PRIVATE MediaAsset metadata, 367 Knowledge redirects, 370 entity redirects, 34 native-post redirects, two safe URL no-ops and Source/Evidence citation rows, while 27 explicitly classified URL candidates, MediaAsset delivery/privacy policy and domain-targeted posts remain gated; V2 media usage inventory is zero. |
| P11 Reconciliation + parity + cutover readiness | IN PROGRESS / NOT READY | `CUTOVER_READINESS_REPORT.md` records implemented evidence and explicit blockers; latest guarded suite is 93 tests/509 assertions (241 tests/1,415 assertions combined), all-nine-type core route smoke is 34/34, opt-in real Authority detail smoke is 41/41, and MCP wire smoke passes; Proposal optional target UUID validation including empty optional normalization, nullable optional UUID schema/runtime semantics, shared strict public UUID boundary across REST/MCP/theme, Graph-related content and case-compatible REST/rewrite routes, strict MCP argument/schema enforcement with linked Proposal fields, non-empty required strings, domain enum validation, domain-shaped stable-key patterns and URI validation with guarded malformed-input rejection, semantic `format=uuid` validation and recursively complete Media asset/usage packets including non-empty storage/MIME/endpoint keys, MediaAsset PRIVATE-by-default construction/hydration/schema, repository-wide fail-closed domain hydration, Media/Video fail-closed JSON hydration, Authority fail-closed payload/state/revision hydration, and Admin proposal visibility for state, direct dependencies, eligibility/block reason and Apply status including inline reason-code rendering are covered; read-only domain candidate audit covers all 742 skipped domain posts without automatic mapping; count/semantic/UI/logic reconciliation is still gated by V2 data and WordPress runtime. |

P11 latest checkpoint: KnowledgeClaim provenance hydration is fail-closed for
malformed or non-array persistence rows; guarded integration is 75 tests / 449
assertions and combined coverage is 215 tests / 1,295 assertions.

Current verification supersedes the historical checkpoint counts above: the
guarded suite is 94 tests / 517 assertions and the combined current evidence is
247 tests / 1,451 assertions from the Unit suite plus guarded integration
evidence. V2 Video migration and its dry-run now canonicalize supported
YouTube URL forms, require the canonical UUID boundary, validate apply-backed
domain identities, reject non-Knowledge Evidence targets and record URL/external-ID
disagreement as a review conflict. MCP Source/Evidence ingest now exposes an
explicit visibility enum and rejects conflicting declarations before Governance.

Governance proposal `command_json` hydration is also fail-closed for malformed
or non-array rows; latest combined coverage is 216 tests / 1,297 assertions.

Proposal hydration additionally fails closed for invalid durable fields such as
non-positive revisions; latest combined coverage is 217 tests / 1,298 assertions.

NHK Admin entity/proposal UUID lookups now canonicalize through the shared
codec and reject malformed values before repository access; latest combined
coverage is 217 tests / 1,301 assertions.

V2 migration identity validation now applies the shared codec and strict RFC
4122 checks across semantic and URL targets; invalid UUID-shaped records are
reason-coded `INVALID_IDENTITY`, with latest coverage at 218 tests / 1,305
assertions combined.

Dry-run relation and URL target validation now uses the same strict UUID
boundary before reporting mapped candidates; latest coverage is 219 tests /
1,308 assertions combined.

Fresh local-dev MCP wire and frontend route smoke revalidation passed on the
canonical host; the read-only domain-target audit remains 742 explicit mapping
review candidates.

ApplyAttempt repository reads now omit malformed durable rows before Controlled
Apply/Admin consumption; latest combined verification is 220 tests / 1,309
assertions.

Dependency repository reads now omit invalid UUID rows before closure/cycle
evaluation; latest combined verification is 221 tests / 1,310 assertions.

Graph edge hydration now fails closed for malformed persisted edge/node/state
data before Post Graph and relation APIs consume it; latest combined
verification is 222 tests / 1,312 assertions.

MediaAsset hydration now fails closed for malformed persisted domain rows before
public delivery/query consumption; latest combined verification is 223 tests /
1,314 assertions.

Media identity hydration now fails closed for malformed persisted domain rows
before public Media query consumption; latest combined verification is 224 tests
/ 1,316 assertions.

Video identity hydration now fails closed for malformed persisted domain rows
before public Video/query consumption; latest combined verification is 225 tests
/ 1,318 assertions.

Repository-wide persistence hydration now also fails closed for malformed
Authority, Knowledge Source/Claim/Evidence and MediaUsage domain rows; latest
verification is 141 Unit tests / 852 assertions and 87 guarded Integration
tests / 476 assertions (228 / 1,328 combined).

Governance Proposal and ApplyAttempt hydration now also omits out-of-range
numeric state rows instead of coercing them to defaults; latest combined
verification is 229 tests / 1,330 assertions.

Raw numeric state validation is now strict across Authority, Media, Video and
Knowledge persistence hydrators; malformed state values are omitted before
domain construction.

Public REST, MCP, theme detail queries and asset delivery now share strict
canonical UUID validation; UUID-shaped but invalid inputs fail closed before
WPDB conversion. Latest combined verification is 236 tests / 1,357 assertions.

Graph endpoint resolvers now use the shared strict UUID codec for Authority,
Media, Video, Knowledge, Source and Evidence references, including nil UUID
rejection.

MCP `tools/list` schemas now declare the same canonical UUID shape for public
read, evidence-ingest and Proposal ID fields; runtime validation remains the
authoritative nil/malformed-ID guard.

MCP transport now enforces required fields, types, numeric bounds, UUID
patterns, `format=uuid`, nested item types and `additionalProperties=false`
before tool dispatch; invalid calls return JSON-RPC `-32602`, while Proposal
create declares its linked-target/dependency and binding fields. Latest
combined verification is 237 tests / 1,368 assertions.

Domain constructors and migration/dependency readers now use the same shared
UUID validator rather than duplicated shape-only checks.

Fresh read-only revalidation confirms MCP wire smoke and frontend route smoke
remain green (34/34 routes); the current dry-run remains 3,961 mapped / 1,012
skipped / 0 conflicts, with 742 domain-target candidates awaiting governed
decisions.

An independent no-write rerun against the retained full V2 export reproduced
those migration totals and the 742-candidate domain audit; no V2/live data was
modified.

The 764 non-editorial domain-post records now have a reproducible read-only
classification: 742 `STRUCTURE_REFERENCE`, 21 attachment `REQUIRES_REVIEW`
and one `RETIRE` `wp_global_styles` record. No identity mapping, redirect or
body import is applied. Each item also carries a bounded target/identity/
relation/action/retirement policy packet for governed review; no policy is
applied automatically.

Admin/REST/MCP proposal creation now treats an empty optional target UUID as
null while retaining strict validation for non-empty values; the REST path is
covered by guarded integration and the MCP path by unit coverage.

## Locked direction

WordPress owns article content; Authority owns canonical entities; Knowledge
owns atomic claims; one Graph connects semantic endpoints; Governance controls
durable semantic mutation; Media is first-class; Video is an external reference.
V2 implementation and schema are reference material, not a template.

Approved Article Ingest boundary (2026-09-02): for a V3 knowledge Article
workflow, coordinate semantic registry resolution/preflight, WordPress draft,
governed semantic apply, read-back verification and WordPress publish. This is
an operation-level contract; it does not add Article/FAQ entities, a second
body, a Graph endpoint, status enum or operation name. The coordinator,
WordPress revision binding, cross-boundary idempotency and outcome contract are
implementation gaps for a later reviewed slice.

## Autonomous delivery direction

The remaining phases are executed as tested vertical slices and are not paused
for per-phase confirmation. The public target is functional, data and UI/UX
parity or better with V2, while retaining the clean V3 boundaries. The NHK
frontend is a discovery-oriented editorial surface with warm, restrained,
classic visual cues and modern responsive interaction. It uses real query and
application services, never hard-coded public fixtures or raw database access
from templates.

P6 must finish Media/MediaAsset/MediaUsage and canonical external Video
persistence plus shared Graph endpoint coverage. P7 adds Knowledge, Source and
Evidence and Post semantic links, including governed claim/source/evidence
mutation lifecycles. P8 adds daily-operational Admin and governed
read/mutation APIs including MCP. P9 builds the responsive frontend and route
inventory. P10 performs read-only V2 inventory and dry-run first, then only a
backup-gated resumable migration. P11 reconciles counts, semantics, routes,
logic, UI, SEO and URLs and produces Cutover Readiness; production cutover
remains human-gated.

## 2026-12-03 local consolidation

The missing typed Dictionary Capture routing is consolidated onto main with
canonical REUSE, explicit-intent conflict protection and persisted lexical-only
replay. Current Supplemental PLAN, Media continuation, Video frozen snapshots
and shared Product dossier remain the selected implementations. Focused
regression covers the original Article-routing failure and the existing-entry
reuse path. Deployment and live outcome acceptance retain their own gates.
