# NHK V3 Constitution

**Trạng thái:** Hiến pháp kiến trúc duy nhất và tối cao của NHK V3.

**Phạm vi:** cấu trúc semantic, identity, quan hệ, nguồn sự thật, governance,
public projection, WordPress editorial boundary, MCP/Admin, frontend, health và
deployment. Văn bản này không cấp quyền thay đổi dữ liệu.


## Amendment — 2026-12-09 — Phát hành tăng dần theo nhóm đã nghiệm thu

**Quyết định của chủ sở hữu.** Mỗi nhóm thay đổi độc lập đủ điều kiện
được phép commit, push và triển khai lên Production nhakho.vn theo thứ tự
TEST → COMMIT → PUSH → BACKUP → DEPLOY → VERIFY. Phê duyệt này bao phủ
phát hành thông thường. Những hạng mục còn mở trong chương trình cải tổ
không khóa nhóm đã có đủ bằng chứng nghiệm thu.

**Điều kiện.** Nhóm phát hành có source revision xác định, manifest và
artifact khớp, compatibility với schema và dữ liệu đang phục vụ, test đủ
phạm vi, baseline và bản sao lưu đã kiểm tra, phương án rollback. Sau
triển khai phải đọc lại revision, manifest, Admin, MCP, frontend, canonical
URL và nghiệp vụ liên quan. Gặp hồi quy thì khôi phục bản tương thích đã
xác minh và lưu bằng chứng trước lần phát hành kế tiếp.

**Giới hạn.** Quyền triển khai tách khỏi quyền ghi nội dung, kích hoạt
operation và quyền migration. `PROJECT_BUILD` tiếp tục bị cấm ở Production.
Thay đổi bảo mật trọng yếu, phá hủy hoặc có nguy cơ mất dữ liệu và migration
không thể đảo ngược cần phê duyệt riêng. Mọi quyền ghi vẫn chịu chính sách
theo nghiệp vụ và mức rủi ro. Quyết định này thay thế yêu cầu phê duyệt
riêng đối với từng đợt phát hành thông thường trong các mục ban hành trước.

## Amendment record — Governed specimen maintenance on nhakho.vn

**OWNER DECISION:** The owner authorizes authenticated wp-admin operators on
`https://nhakho.vn` to maintain specimen dossiers through the existing
Governance lifecycle. Initial live acceptance is limited to the existing Odo 24
Capture, Specimen and Product, the six existing images and supplied YouTube
source, and verified dossier facts. The acceptance scope is operational
evidence, never an object-specific rule in implementation.

**ADMISSION:** Each operation requires a registered canonical owner, exact
target and dependency revisions, idempotency key, separate proposal, approval
and apply capabilities, and explicit approval of the server-derived content
and dependency fingerprints. Controlled Apply produces an audit and canonical
read-back. Public completion requires verification of the actual projection.
The owner must review the exact plan fingerprint before the first live apply.

**BOUNDARY:** Production uses its own Governance admission. Staging packets
remain invalid on production. The amendment authorizes neither generic
WordPress or database writers, unverified facts, duplicate assets, unregistered
operations, nor changing deployment identity. New Specimen creation follows §25.1.
Existing admission checks remain fail-closed until the respective production
path is implemented and verified.

## Amendment record — 2026-11-29 — Isolated PHPUnit TEST Runtime

**WHY:** PHPUnit integration tests must run against an isolated disposable test
database and must never use the Demo/staging or production database. The prior
TEST identity pointed at the Demo deployment's database and could not satisfy
that separation requirement.

**WHAT LAW CHANGES:** The sole destructive PHPUnit TEST RUNTIME identity is now
`WP_ENVIRONMENT_TYPE=staging`, database `nhk_v3_test`, site/home URL
`http://nhk-v3-test.local`, and project/runtime identity `nhk-v3`. The
`staging` environment marker preserves staging-specific Governance guard paths;
the database and WordPress site are a fresh local-only TEST installation and
are physically distinct from Demo. All fields must match the shared runtime
identity policy before TestDatabaseGuard permits destructive integration work.
The Demo/staging identity remains
`staging / erourxcg_nhkv3 / https://demo.1945.vn / nhk-v3` for its separately
governed release and bounded acceptance roles; it is never an integration test
database. Staging may receive only explicitly authorized deployment-path UP
migrations and bounded governed acceptance; PHPUnit, destructive tests, DOWN,
DROP, TRUNCATE and reset are prohibited there. Development `nhk_v3` remains
non-destructive and UP-only.

**AFFECTED SUBSYSTEMS:** TestDatabaseGuard, TestRuntimeIdentityPolicy,
MigrationDatabaseGuard, staging release identity, PHPUnit bootstrap/configuration,
integration environment documentation and CI/runtime provisioning.

**COMPATIBILITY:** `nhk_v3_test` is re-authorized only with the complete local
test tuple above. Its database name alone, an environment marker alone, the
Demo identity, other staging databases and production never authorize test
operations. Staging release identity remains independently exact and cannot
authorize TestDatabaseGuard.

**DATA, MIGRATION AND ROLLOUT:** The test database must be provisioned as a
separate empty TEST datastore. No staging/production snapshot, credential or
semantic data may be copied into it. PHPUnit destructive setup and cleanup
remain guarded by TestDatabaseGuard. This amendment does not authorize semantic
acceptance writes, production cutover or deployment.

**GOVERNANCE, TEST AND DEPLOYMENT IMPLICATIONS:** Add regression coverage for
the exact local TEST tuple, rejection of Demo/staging by TestDatabaseGuard,
separate exact staging UP-migration identity, and rejection of unknown and
production identities. A local MySQL/WordPress bootstrap and guarded Integration
suite must pass before claiming runtime verification. Staging deployment
preflight continues to use its independent staging identity policy.

**DECISION OWNER / EFFECTIVE DATE:** NHK V3 Owner approval in the Phase 4
runtime-integration session, 2026-11-29.

## Amendment record — 2026-09-09 — Canonical Documentation Runtime Projection

**WHY:** Operators and mutation-capable MCP actors must receive the governing
rules from the same deployed runtime that will execute the operation. A GitHub
checkout or a separately editable database copy can describe a different
runtime and cannot be the authority for an active operation.

**WHAT LAW CHANGES:** Canonical documentation remains file-based under `docs/`
with `AGENTS.md` as an explicitly allowlisted bootstrap root document. MCP V3
provides only a read-only projection of the deployed files or an immutable
build-generated snapshot. A deterministic manifest records each allowed file's
path, status and SHA-256 plus documentation/runtime identity. No documentation
writer, database documentation store or parallel rule set is permitted.

Any actor permitted to mutate through MCP must be able to read the governing
documentation through that same MCP connection. The canonical operator startup
is `documentation-bootstrap → required ACTIVE docs → checkpoint → Capture`.
Capture rejects a missing or stale checkpoint with
`DOCUMENTATION_CHECKPOINT_REQUIRED` or `DOCUMENTATION_CHECKPOINT_STALE`; a
runtime/documentation mismatch is `DOC_RUNTIME_MISMATCH` and is never silently
served as another version.

**AFFECTED SUBSYSTEMS:** repository documentation, build/deployment package,
MCP registry/catalog/transport/Abilities, Capture orchestration, permissions,
Admin operator workflow and runtime health/preflight.

**COMPATIBILITY:** Existing documentation remains in place. Deprecated
read-only MCP documentation aliases may remain for clients, but they project
the same manifest and never create a second owner. Existing data, UUIDs,
stable keys and semantic/editorial records are not migrated or changed.

**DATA, MIGRATION AND ROLLOUT:** No database documentation table, data
population, migration, production/staging mutation or push is authorized.

**DECISION OWNER / DATE:** NHK V3 architecture approval, 2026-09-09.

## 1. Tối cao và phạm vi hiệu lực

NHK V3 tuân theo một nguyên tắc tối cao:

> **STRUCTURE FIRST. RELATIONSHIPS FIRST. DATA LATER.**

File này là nguồn chuẩn duy nhất cho luật kiến trúc NHK V3. Mọi implementation,
specification, plan, audit, README, historical note hoặc tài liệu khác chỉ là
bằng chứng, hướng dẫn triển khai hoặc lịch sử. Nếu bất kỳ nội dung nào mâu
thuẫn với file này, kết quả là CONSTITUTION_CONFLICT và file này thắng cho
đến khi có constitutional amendment hợp lệ.

Hiến pháp này không cho phép migrate, import, parse hoặc population body bài
viết cũ; không cho phép seed, sửa, backfill, merge hoặc xóa semantic record;
không cho phép ghi Graph edge; và không cho phép thay đổi V2, staging hoặc
production. Những hành động đó cần contract, governance và gate riêng.

## Amendment record — 2026-09-06 — Canonical Public URL Identity

**WHY:** Public URLs must project persisted public identity rather than re-encode
external-source identity or mutable display text. Video source identity remains
necessary for source reconciliation but must not be coupled to the canonical
public route.

**WHAT:** Canonical public routes use the persisted public `slug` owned by the
Public Identity boundary. For Video the canonical detail route is
`/video/{slug}/`. The external platform/video identifier remains source identity
for resolution, idempotency and reconciliation and is not removed or changed by
URL reprojection. URL audit is read-only; reprojection is an explicit governed
Public Identity operation with collision checks, confirmation, idempotency and
read-back.

**BOUNDARIES:** URL reprojection does not mutate semantic UUID, stable source
identity, Knowledge, Evidence or Graph truth. Media public filename metadata may
be reprojected only within its existing MediaAsset contract; this amendment does
not authorize physical file rename, attachment-path change or checksum change.
Ambiguity, collision or unavailable ownership fails closed.

**DATA, MIGRATION AND ROLLOUT:** This amendment authorizes no bulk mutation or
implicit backfill. Existing public URLs are changed only through the governed
URL-maintenance operation after audit/eligibility checks. Redirect/canonical
projection must remain one-owner and one-hop under the SEO/public route law.

**DECISION OWNER / DATE:** NHK V3 architecture approval, 2026-09-06.

## Amendment record — 2026-09-09 — Public MediaAsset Resolution Standard

**WHY:** A public image projection must remain useful for the `/thu-vien/`
gallery and standalone image viewing; selecting a small derivative such as
240×340 when a high-resolution source exists loses detail and creates a blurry
canonical asset.

**WHAT:** The canonical public `/anh/<slug>.webp` projection must be generated
from the retained source-original with `MAX_LONG_EDGE = 1920px`. If the source
long edge is at most 1920px, its original dimensions are retained; if it is
larger, both dimensions are rounded after proportional downscale so the long
edge is 1920px. The rule never upscales, crops or changes aspect ratio. Smaller
listing thumbnails may remain separate, but they are never the canonical
full-size asset. WebP encoding targets quality 82–88, with the current default
at 86, without sharpening or color changes beyond the active encoder's normal
conversion.

**DATA, MIGRATION AND ROLLOUT:** This amendment authorizes no bulk repair,
backfill, file rename, attachment-path change or existing public URL rewrite.
Projection selection fails closed when a large source exists but no eligible
source-derived public asset is available; an operator must run the governed
projection workflow and read back the resulting dimensions before publication.

**DECISION OWNER / DATE:** NHK V3 Owner decision, 2026-09-09.

## Amendment record — 2026-09-09 — Universal MCP Post-Ingest Semantic Reconciliation

**WHY:** An MCP ingest could previously be mistaken for completion when only
the input write or one bounded owner read-back had succeeded. That leaves
duplicate identity, undiscovered reusable records, missing justified Graph
relations, stale representative imagery and unsupported provenance claims
unresolved across Media, Video, Knowledge, Source, Evidence and Authority.

**WHAT LAW CHANGES:** Every MCP data ingest, regardless of domain, must run a
bounded deep semantic reconciliation after ingest. The mandatory sequence is:
`ingest → read-back → canonical search → neighborhood/Graph inspection →
duplicate/reuse analysis → relation candidate discovery → evidence/provenance
validation → apply every justified registered relation → final read-back`.
“Maximize relations” means maximize **justified useful relations**, never the
number of edges. Weak, speculative or merely convenient edges are not created.
An MCP operation is not `COMPLETE` from ingest success alone; completion
requires canonical read-back, duplicate check, semantic research, relation
reconciliation, representative-media reconciliation where applicable and final
verification. A transport-only attachment upload is an intermediate storage
outcome and must hand off to the governed Media ingest/reconciliation boundary.

Media ingest additionally performs semantic enrichment and may attach one
Media to multiple directly related canonical nodes when each use is justified.
After each Media ingest, directly related nodes missing a representative image are inspected;
the best currently available suitable image may become a temporary
representative. Representative status is a presentation choice, not an
immutable relation. A better candidate is compared by exact subject
specificity, visual coverage, technical relevance, image quality/resolution,
provenance confidence and current representative quality, in that order. The
new candidate may be promoted and the old one demoted to gallery,
`technical_detail` or evidence when it remains suitable; Media and provenance
are never deleted. A variant image must not represent a broader Brand/Model
unless its representative relevance is actually supported.

Knowledge and user input must run the same relation reconciliation against
registered Brand/Model/Variant/Movement/Component/Classification, Media,
Source, Evidence and related Knowledge targets when justified. Provenance
must preserve one of the controlled source classes
`OBSERVED_FROM_MEDIA`, `EXPLICIT_USER_KNOWLEDGE`, `CATALOG_SUPPORTED`,
`EXTERNAL_RESEARCH` or `SYSTEM_INFERENCE`. User statements and image
observations remain scoped inputs and are never promoted to universal facts
without supporting evidence.

**AFFECTED SUBSYSTEMS:** MCP/Admin orchestration, Authority, Graph, Knowledge,
Source/Evidence, Media/MediaAsset/MediaUsage, Video, Public Projection,
Governance, duplicate/reuse resolution and completion diagnostics.

**COMPATIBILITY AND PUBLIC PROJECTION:** The reconciliation layer is bounded by
registered vocabularies, endpoint/predicate allow-lists, existing traversal
limits, result budgets, dependency closure and Governance. It creates no new
entity type, field, predicate, relation type or parallel store. Relation
application remains Proposal → Human Approval → Eligibility → Controlled Apply
→ repository → audit. Preview, pending review, unavailable and partial
outcomes are not `COMPLETE`.

**DATA, MIGRATION AND ROLLOUT:** This amendment authorizes no backfill, repair,
merge, deletion, publication or production/staging mutation. Existing records
are read-only unless a separately governed operation applies a validated
relation or representative choice.

**GOVERNANCE, TEST AND DEPLOYMENT:** Every ingest adapter must expose the
reconciliation stage statuses and preserve idempotency, revisions, provenance,
diagnostics and read-back evidence. Tests must prove the ordered stages,
duplicate/reuse behavior, weak-edge rejection, multi-node Media usage,
representative promotion/demotion, provenance scope protection and the rule
that ingest success alone cannot produce `COMPLETE`.

**DECISION OWNER / DATE:** NHK V3 Owner decision, 2026-09-09.

## Amendment record — 2026-09-09 — Universal Canonical Capture Entry Point

**WHY:** Multiple valid governed writers could still be mistaken for normal
submission surfaces. That permits a new image, Video, Article, Knowledge item,
relation or publication intent to enter the system halfway through the
canonical semantic/editorial sequence.

**WHAT LAW CHANGES:** Every new content submission enters through exactly one
canonical boundary: `nhk.capture.ingest` / the Editorial Capture coordinator.
The boundary accepts text, text plus one or more images, text plus Video and
knowledge-only text, then runs `Capture → physical ingest when applicable →
interpret → Content Intent resolution → resolve → Graph discovery → Claim
retrieval → governed semantic write-back / review → Article composition when
an Article intent requires it → publication gate when applicable → final
read-back`. A new submission creates one Capture; only Article intents create a
native Article draft. Video, Media, Knowledge, Source, Evidence and
Graph retain their canonical owners and identities, but none may be entered by
a new operator submission through a direct writer.

Direct Media, Video, Knowledge, Source, Evidence, Article draft/update/publish,
relation and proposal writers may remain only as explicitly internal/admin
compatibility or lifecycle boundaries. They require the dedicated
`nhk_internal_content_operations` capability, are marked internal-only in
runtime exposure, and fail closed with `DIRECT_WRITE_BLOCKED` and
`USE_CANONICAL_CAPTURE_FLOW` without that boundary. They are never the default
operator path and may not be used to perform a partial mutation that pretends
to be a completed submission.

**COMPATIBILITY:** Existing data and existing-post maintenance remain readable
and are not migrated, duplicated or deleted. Native WordPress and domain
repositories remain owners; this amendment governs new submission entry and
does not create a second persistence owner. Admin review, Governance approval,
controlled apply and other internal lifecycle actions remain available only at
their explicit guarded boundaries.

**DECISION OWNER / DATE:** NHK V3 architecture approval, 2026-09-09.

## Amendment record — 2026-09-13 — Content Intent Before Editorial Owner Creation

**WHY:** The universal Capture boundary is correct, but creating a native
Article draft for every submission conflates editorial Article intent with
Video and Knowledge Delta intent. That creates an unwanted Article owner for
valid semantic updates and Video submissions, and incorrectly makes Article or
Media completion a dependency of non-Article work.

**WHAT LAW CHANGES:** `nhk.capture.ingest` remains the sole canonical new
submission boundary and still creates exactly one durable Capture. Before any
Article draft is created, Capture must resolve a registered Content Intent:
`VIDEO`, `IMAGE_ARTICLE`, `TEXT_ARTICLE`, `KNOWLEDGE_DELTA`,
`KNOWLEDGE_REPAIR` or `MEDIA_ENRICHMENT`. `KNOWLEDGE_REPAIR` is a distinct
existing-owner repair intent defined by the 2026-10-09 amendment below. `IMAGE_ARTICLE` and
`TEXT_ARTICLE` create at most one
native WordPress Article draft and then follow the Article/Media rules. `VIDEO` preserves or resolves the canonical
Video owner and does not create an Article unless a valid explicit Article
intent is supplied. `KNOWLEDGE_DELTA` resolves and reuses the canonical
Knowledge/Source/Evidence/Graph boundaries and does not create an Article or
require an image. Explicit valid intent wins over heuristic classification;
ambiguous or invalid intent fails closed or returns review-required state.

The intent router is orchestration only. It does not become an Article,
Video, Media or Knowledge owner, does not copy Article body into Knowledge,
does not create duplicate canonical identities and does not bypass Governance.
Article composition, MediaUsage reconciliation and publication gating run only
when an Article owner exists or the resolved intent requires one. A
`MEDIA_ENRICHMENT` intent is media-only: it accepts one or more validated
Media references, never creates an Article, and completes only after Media
semantic/readiness reconciliation and canonical Media read-back. All paths
retain idempotency, revision, provenance, typed relation, readiness and final
canonical-owner read-back invariants.

**AFFECTED SUBSYSTEMS:** Constitution and active Capture, Article, Video,
Knowledge/Source/Evidence, Media/Visual Support, MCP Content Operations,
Control Plane, SEO/Public Projection documentation and their runtime contract
tests.

**COMPATIBILITY:** Existing Captures, native Posts, Videos, Media and semantic
records remain readable and are not migrated, duplicated, deleted or repaired.
Existing Captures that already have an Article continue through their Article
owner path. The MCP `intent` field is optional for compatibility; when absent,
the router applies only the registered heuristic and otherwise returns
review-required rather than inventing an owner.

**DATA, MIGRATION AND ROLLOUT:** No database migration, backfill, seed,
production/staging mutation, live publication, push or deployment is
authorized by this amendment. New runtime behavior is covered by focused,
unit, contract and guarded integration tests.

**DECISION OWNER / DATE:** NHK V3 architecture approval, 2026-09-13.

## Amendment record — 2026-09-11 — Governed Conversational Authority Capture Modes

**WHY:** Authority planning and owner-approved canonical creation require the
same Capture operator boundary as editorial intake, while Authority-only work
must not manufacture a WordPress Post or create a parallel semantic writer.

**WHAT LAW CHANGES:** Capture has a typed purpose: `EDITORIAL`, `AUTHORITY` or
`MIXED`. `EDITORIAL` preserves the existing one-Capture/one-native-draft
behavior. `AUTHORITY` plans and applies only registered Authority/Graph work
and creates no WordPress Post. `MIXED` permits one submission to contain
editorial content and Authority intent: it owns at most one native Article/Post,
keeps the Authority plan as a dependency of semantic reconciliation, and
continues on the same Capture after canonical Authority read-back. It never
creates a second Capture or Post.

Every Authority conversation is planning-first and reuse-first. A mutation
requires explicit owner approval bound to the exact plan fingerprint and then
passes the normal Proposal → Submit → Approval policy → Eligibility →
Controlled Apply → canonical read-back sequence. Conversational Authority
automation may be `OFF`, `REVIEW_REQUIRED` or
`AUTO_APPROVE_AFTER_OWNER_CONFIRMATION`, but its effective mode is never less
restrictive than generic Governance. Owner confirmation cannot override
authentication, capability, registry, eligibility, revision or fingerprint
binding.

`subtype_of` is the registered Graph owner for true same-family Classification
hierarchy; `classified_as` is registered only for Model, Variant, Specimen and
Product sources to Classification targets. Brand and Movement are excluded.
Facet composition (for example Table Clock + France) is not a combined
Classification identity. Component/feature observations such as glass dome
remain review-scoped until registry/evidence establishes their semantic scope.

**AFFECTED SUBSYSTEMS:** Capture, Authority, Graph, Governance, Knowledge,
WordPress editorial orchestration, MCP transport/catalog, Admin policy and
read-model projections.

**COMPATIBILITY AND ROLLOUT:** A missing purpose remains `EDITORIAL` for legacy
editorial clients. Authority-only Capture is an explicit constitutional
contract amendment and is not an implementation-only optimization. Existing
classification family data must be audited before hierarchy apply; unresolved
family fails closed. No legacy semantic data, Article body or live/demo record
is populated by this amendment.

**DECISION OWNER / DATE:** NHK V3 Owner decision, 2026-09-11.

## Amendment record — 2026-09-02 — Article Ingest Boundary

**WHY:** A V3 knowledge Article request may cross the editorial and semantic
boundaries, but its completion claim must not be inferred from a WordPress write
or from an ungoverned semantic side effect.

**WHAT:** Approve the operation-level Article Ingest Contract with the sequence
`semantic preflight → WordPress draft → semantic Governance / Controlled Apply
→ read-back verification → WordPress publish`. This does not create an Article
Authority entity, a second editorial body, a Graph `article` endpoint, a new
status enum or a new operation name.

**AFFECTED SUBSYSTEMS:** WordPress editorial boundary, Authority, Knowledge,
Source/Evidence, Graph, Governance, MCP/Admin orchestration, Article ingest
readiness and documentation.

**COMPATIBILITY AND PUBLIC PROJECTION:** WordPress `wp_posts` remains the sole
source of truth for title/body and public editorial URLs. Registered semantic
entities, atomic Knowledge claims, provenance and typed relations remain owned
by their existing bounded contexts. Existing generic WordPress publication
remains independent; only a V3 knowledge Article completion claim is subject to
the coordinated contract.

**DATA, MIGRATION AND ROLLOUT:** No legacy article body is migrated, imported,
parsed or populated by this amendment. No existing semantic identity, slug,
URL, WordPress post, Graph edge or production/staging data is changed. Runtime
implementation, idempotency, WordPress revision binding, outcome vocabulary,
read-back and observability remain follow-up work under the approved contract.

**GOVERNANCE, TEST AND DEPLOYMENT:** Semantic mutation remains Proposal → Human
Approval → Eligibility → Controlled Apply → repository → audit. The Article
workflow must fail closed on registry, contract, governance, verification or
infrastructure failure and must be tested before implementation is accepted.

**DECISION OWNER / DATE:** NHK V3 architecture approval, 2026-09-02.

## Amendment record — 2026-09-04 — Governed Uploaded Media and Presentation Precedence

**WHY:** The multipart/file adapter could create a WordPress attachment without
creating or resolving the canonical Media identity, and its optimized-only
storage discarded the uploaded source. Presentation policy also did not make
the distinction between representative and evidence/technical imagery
deterministic.

**WHAT:** Owner-approved behavior requires every multipart/file upload to enter
the same governed Media V3 ingest boundary and create-or-resolve exactly one
canonical Media identity. The source-original is retained as a MediaAsset;
optimized WebP and other sizes are derivatives under that Media and never
become new semantic identities. WordPress attachment and derivatives are
storage/projection records only.

Media usage roles must distinguish `representative` from `evidence` and
`technical_detail`. Evidence/technical usage must not replace an existing
representative solely by role, recency or size; after the required suitability
comparison, a more suitable candidate may be promoted and the old one demoted
when still suitable. Multiple representative candidates use deterministic
contract precedence; upload recency is not a precedence rule. WordPress
featured image remains editorial projection state.

Article subject resolution is deterministic in this order: canonical UUID,
stable key, exact canonical name/alias. A valid explicit UUID must be honored;
ambiguity fails closed. Search/inventory and Article preflight use the same
resolution boundary. Generic Article preflight must not special-case any
WordPress Post ID; Post-specific IDs are test fixtures only.

**DATA, MIGRATION AND ROLLOUT:** No existing Media, attachment, Article,
semantic record, Graph edge or publication is repaired, backfilled, merged or
published by this amendment. Existing data remains read-only for audit.

**DECISION OWNER / DATE:** NHK V3 Owner decision, 2026-09-04.

## Amendment record — 2026-09-02 — Media Ingest, Image SEO & Article Media Law

**WHY:** Media intake was structurally separated from MediaAsset and
MediaUsage, but the repository did not yet make one enforceable intake policy,
contextual SEO contract or mandatory Article media invariant visible across
WordPress, MCP, Admin and future bulk/Product/Specimen adapters.

**WHAT:** Approve the normative Media Ingest, Image SEO and Article Media Law
in §13.1.1. Every new WordPress Post receives exactly one
`FEATURED_PRIMARY` and one `INLINE_PRIMARY` usage at creation time. A single
eligible real Media may satisfy both roles for an `IMAGE_ARTICLE`; this narrow
exception is allowed only when exactly one real image is available and does
not permit a fake second Media, placeholder substitution or repeated body
image. When two or more real images are available, normal multi-image
placement rules apply. When real Media is not
available, distinct system placeholder Media identities are bound and the
result remains incomplete. Existing Media is reused before a new identity is
created. SEO Blueprint, detail/view vocabulary, keyword vocabulary, state and
diagnostic registries are controlled runtime registries, not semantic truth.

**AFFECTED SUBSYSTEMS:** Media, MediaAsset, MediaUsage, WordPress editorial
ownership, Public Projection/SEO, Knowledge, Source/Evidence, Governance,
Product/Specimen, MCP, Admin, Article Ingest, bulk intake and diagnostics.

**COMPATIBILITY AND PUBLIC PROJECTION:** WordPress `wp_posts` remains the sole
owner of title, body, featured/content image selection and inline ordering.
MediaUsage indexes placement and contextual metadata but never replaces
editorial layout. Placeholder and private evidence assets are excluded from
preferred structured-data images and image sitemaps. A MediaUsage never
creates `depicts`, `about`, Knowledge, Evidence or Authority truth.

**DATA, MIGRATION AND ROLLOUT:** This amendment authorizes the new-post
placeholder/blueprint workflow only. It authorizes no legacy repair, body
import, bulk backfill, checksum merge, image rename of existing public assets,
Graph edge, Product–Specimen linkage or semantic inference. Existing data is
audited read-only. Public asset URLs remain stable after publication and
derivatives never become new semantic Media identities.

**GOVERNANCE, TEST AND DEPLOYMENT:** All Media semantic writes converge on the
existing Media application service and, where the operation is semantic,
Proposal → Human Approval → Eligibility → Controlled Apply → repository →
audit. Recognition/OCR is only a candidate for Evidence. Tests must prove
two distinct mandatory slots, placeholder incompleteness, reuse, contextual
alt, filename normalization, idempotent reconciliation, sitemap/structured
data exclusion and channel parity. Unknown registry values fail closed.

**DECISION OWNER / DATE:** NHK V3 architecture approval, 2026-09-02.

## Amendment record — 2026-09-02 — Video Semantic Ingest Law

**WHY:** Video had a validated external-reference foundation, but the intake,
source snapshot, semantic attachment, editorial, SEO and reconciliation rules
were not enforceable as one workflow.

**WHAT:** Approve the Video Law in §13.2 and the related contracts
`VIDEO_SEMANTIC_INGEST_CONTRACT.md`, `VIDEO_RELATIONSHIP_CONTRACT.md`,
`VIDEO_HUB_CLASSIFICATION_CONTRACT.md` and
`docs/seo/VIDEO_SEO_PROJECTION_CONTRACT.md`. YouTube identity is the pair
`platform=youtube` and `youtube_video_id`, never a URL literal. A Video cannot
be published without a valid available source, NHK editorial package, one
controlled Video Hub classification, provenance, valid embed representation and
at least one governed semantic attachment. Source changes reconcile through a
proposal and never silently overwrite NHK editorial or Graph truth.

**AFFECTED SUBSYSTEMS:** Video, Source/Evidence, Graph, Governance, MCP,
Public Projection, SEO, WordPress theme and source synchronization.

**COMPATIBILITY AND PUBLIC PROJECTION:** Existing Video remains an external
reference and does not become a local MediaAsset or WordPress Post. Existing
`nhk.video.ingest` is the governed intake adapter; its enriched packet may
carry source snapshot, editorial, classification and SEO projection data in
the dedicated Video metadata boundary. Public serializers expose only
reader-safe projection fields.

**DATA, MIGRATION AND ROLLOUT:** This amendment authorizes no import, seed,
legacy repair, Graph backfill, publication or production/staging mutation.
Source snapshot and editorial package storage reuse the existing Video metadata
boundary; any future normalized columns require a separate additive migration
review. YouTube API access is configuration-only and secrets are never stored
in source or audit output.

**GOVERNANCE, TEST AND DEPLOYMENT:** Intake creates or reconciles a governed
Proposal only. A reviewed intake with semantic attachments applies Video and
its approved Graph relations atomically through Controlled Apply; no generic
WordPress write is a Video writer. Transcript absence is a warning, not a
blocker; fabricated transcript or unsupported source metadata is forbidden.

**DECISION OWNER / DATE:** NHK V3 architecture approval, 2026-09-02.

## Amendment record — 2026-09-02 — Product / Specimen Boundary

**WHY:** Product and Specimen are different identities, but the previous
runtime contract did not completely define their ownership, lifecycle,
cardinality or semantic-completeness rules. Leaving that boundary implicit
would allow a commercial listing to become a physical identity or a physical
record to become a mutable offer.

**WHAT:** Approve the narrow Product / Specimen law in §11 and the related
Knowledge, Media, Governance and acceptance-invariant clarifications. Specimen
is the canonical identity of one physical object. Product is the canonical
identity of one commercial listing/offer/context. One Specimen may have zero to
many Products over time; one Product may reference zero or one Specimen. A
specific-object Product is semantically complete only after resolving exactly
one Specimen. A generic or pre-specimen Product may exist without a Specimen,
but never owns physical identity in its place.

**AFFECTED SUBSYSTEMS:** Authority, Product/Specimen domain contracts, Graph
relationship contracts, Knowledge, Source/Evidence, Media/MediaUsage,
Governance, MCP/Admin diagnostics and public projection.

**COMPATIBILITY AND PUBLIC PROJECTION:** Product and Specimen retain separate
canonical IDs, stable keys, lifecycle and public routes. Product may present
approved Specimen-derived context, but listing copy is not physical truth and
public projections must preserve the source/scope distinction without exposing
internal identifiers.

**DATA, MIGRATION AND ROLLOUT:** This amendment authorizes no storage shortcut,
seed, inferred link, identity merge, payload repair, Graph edge, migration or
legacy-data operation. The existing broad `about` predicate is not a
Product–Specimen ownership contract. A dedicated relation may be registered
only after its semantics, endpoints, cardinality, provenance and Governance
contract are separately reviewed. Until then, physical linkage remains an
explicit REGISTRY_GAP/CODE_GAP and all current data remains untouched.

**GOVERNANCE, TEST AND DEPLOYMENT:** Physical identity, Specimen
identification/observation/provenance and Product–Specimen semantic linkage
use Proposal → Human Approval → Eligibility → Controlled Apply → repository →
audit. Commerce-only Product edits remain ordinary commerce writes unless they
also mutate semantic truth. Tests must prove identity separation, lifecycle
survival, at-most-one linkage, completeness diagnostics, claim non-promotion
and no implicit repair.

**DECISION OWNER / DATE:** NHK V3 architecture approval, 2026-09-02.

## Amendment record — 2026-09-02 — Semantic Relationship Navigation & Related Projection

**WHY:** Canonical entities are discovery entry points, not isolated pages. The
previous law distinguished direct and derived relations, but did not state the
global traversal bound, related-result ranking, deduplication,
explainability, or the boundary between Graph truth and frontend projection
strongly enough to govern every entity page.

**WHAT:** Approve §9.1, the related-navigation invariants in §26, and the
implementation contract at
`docs/architecture/RELATED_SEMANTIC_PROJECTION_CONTRACT.md`. Every registered
canonical endpoint may start a bounded related query. Direct results are one
governed hop; derived results may use at most two governed hops, retain an
explainable path, remain derived, and never become a persisted shortcut.
Related candidates are filtered by Graph truth before editorial ranking and
projection limits are applied.

**AFFECTED SUBSYSTEMS:** Graph, Authority, Knowledge, Source/Evidence, Media,
Video, WordPress Post endpoint links, Public Projection, frontend query
services and MCP read orchestration.

**REGISTRY AND COMPATIBILITY:** This amendment adds no entity type, endpoint,
predicate, field, relation type, operation, MCP tool or data. The runtime
matrix and gaps are recorded in the related projection contract. `Article` is
an editorial workflow, not a canonical endpoint; Album/Collection remains a
semantic gap unless a later contract registers it. Existing registry
directionality limitations, missing traversal engine and current
Brand/related implementation divergence remain explicit implementation gaps;
they are not legalized by this amendment.

**DATA, MIGRATION AND ROLLOUT:** No Graph edge, Authority record, WordPress
Post, taxonomy, post meta, legacy article body, V2/live data or cache is
created, repaired, backfilled or rewritten. Related projection is read-only
and fail-closed on registry, identity, eligibility, provenance, readiness or
infrastructure failure.

**GOVERNANCE, TEST AND DEPLOYMENT:** Future implementation must use the
existing Graph read/repository boundaries and public eligibility/route policy.
It must prove direct-vs-derived precedence, two-hop bounds, directionality,
cycle prevention, path explainability, semantic filtering before latest or
featured ranking, honest empty/unavailable states and no taxonomy/post-meta
fallback before acceptance.

**DECISION OWNER / DATE:** NHK V3 architecture approval, 2026-09-02.

## Amendment record — 2026-09-03 — Public Claim & Advertising Compliance Law

**WHY:** NHK V3 publishes editorial, commercial, Media, Video and SEO copy that
may contain promotional claims. Vietnamese advertising law restricts unsupported
claims using terms such as “nhất”, “duy nhất”, “tốt nhất”, “số một” and other
expressions with equivalent meaning. A word blacklist alone is insufficient
because a synonym, euphemism, foreign-language phrase or creative spelling can
preserve the same unsupported claim meaning.

**WHAT LAW CHANGES:** Approve §18.1 and
`docs/compliance/PUBLIC_CLAIM_ADVERTISING_COMPLIANCE_CONTRACT.md` as the shared
publication constraint for public promotional/commercial copy. The policy is
meaning-based and evidence-led: objective claims must remain within supported
scope; leadership, uniqueness and absolute-superiority claims require legally
valid supporting material applicable to the exact subject, scope and period.
Unsupported claims must be genuinely narrowed into truthful descriptive copy
or blocked for human review. Language substitution that preserves the same
unsupported meaning is not a compliant rewrite.

**AFFECTED SUBSYSTEMS:** WordPress Article/editorial copy, Product commercial
copy, MediaUsage caption/alt and text overlays, image/banner/thumbnail text,
Video editorial package, Public Projection, SEO/meta/Open Graph/structured
promotional copy, comparison/card/hub copy, Source/Evidence and MCP/Admin
content orchestration.

**COMPATIBILITY AND PUBLIC PROJECTION:** This amendment creates no Authority
type, endpoint, predicate, Knowledge type, Media role, Video type or parallel
semantic owner. Existing ownership remains unchanged. Source/Evidence remains
the support/provenance owner; WordPress/Product/MediaUsage/Video retain their
copy boundaries; Public Projection/SEO must not render a claim more strongly
than supported evidence. The same claim meaning receives the same compliance
result across channels, including text embedded in images or thumbnails.

**LEGAL POLICY BASIS:** The approval is grounded in Article 8(11) of the
Vietnamese Law on Advertising and Circular 12/2026/TT-BVHTTDL, effective
2026-07-05, which clarifies equivalent expressions and lawful supporting
materials. Because law can change, automated implementation must version the
legal policy/reference used at publication time and fail closed or require human
review when the applicable rule cannot be determined reliably.

**DATA, MIGRATION AND ROLLOUT:** No existing Article, Product, Media, Video,
Knowledge, Source/Evidence, Graph edge, V2/staging/production record or public
asset is rewritten by this amendment. No automatic legacy scan/backfill is
authorized. Generated copy and AI confidence are never Evidence.

**GOVERNANCE, TEST AND DEPLOYMENT:** Future runtime enforcement must classify
material public claims, resolve canonical subject/scope, bind evidence where
required, check the maintained legal-policy version, verify the rendered output
across channels and block unresolved required claims. Tests must prove semantic
rather than keyword-only detection, scope containment, channel parity,
evidence-required behavior, safe rewrite semantics and honest unavailable/error
handling. Until runtime proof exists, this amendment is a documentation-approved
law with a CODE_GAP for automated enforcement and requires human publication
review under the shared contract.

**DECISION OWNER / DATE:** NHK V3 architecture approval, 2026-09-03.

## Amendment record — 2026-09-03 — Owner Publication Override Law

**WHY:** Publication-quality incompleteness must remain truthful and visible
without being treated as equivalent to authentication, identity, integrity or
execution failure. The project owner is the highest editorial publication
authority, but is not a security principal by implication and cannot authorize
semantic mutation outside Governance.

**WHAT LAW CHANGES:** Approve the three-outcome publication decision boundary
in §14.2. All existing publication checks still run normally. Their exact
diagnostics are classified as `PASS`, `OWNER_REVIEW_REQUIRED` or
`SYSTEM_BLOCKED`; eligible failed quality rules remain failed and may be
explicitly overridden only by an authenticated owner approval. System-blocked
failures are never overridable. Approval is bound to the exact WordPress Post,
editorial state token, publication policy version and blocker fingerprint and
expires after 30 minutes.

Every owner decision is append-only and durable in a dedicated publication
decision repository. The controlled retry-safe sequence is
`APPROVAL_RECORDED → PUBLISH_ATTEMPTED → READBACK_VERIFIED → COMPLETED / FAILED`.
WordPress read-back is mandatory before success is reported; chat provenance
does not replace authenticated application/MCP principal identity.

**AFFECTED SUBSYSTEMS:** WordPress editorial publication, Article publication
gate, MCP/Admin orchestration, diagnostic registries, state-token/CAS,
idempotency, audit and public read-back. Authority, Knowledge, Source/Evidence,
Graph, Media, MediaUsage and Governance semantic ownership remain unchanged.

**COMPATIBILITY AND PUBLIC PROJECTION:** `PASS` proceeds without a second
confirmation when the owner requested publication. `OWNER_REVIEW_REQUIRED`
stops automatic publication and exposes concise exact diagnostics for owner
review. `SYSTEM_BLOCKED` exposes the root cause and no override affordance.
Failed diagnostics are never relabeled as passes, and public URL success is
returned only after native WordPress publication and read-back verification.

**DATA, MIGRATION AND ROLLOUT:** The decision store is additive. No legacy
Article body, V2/staging/production record, semantic record, Graph edge,
public identity or existing receipt is rewritten. Post-specific behavior is
forbidden; Post 87/Sonodo is acceptance evidence only.

**GOVERNANCE, TEST AND DEPLOYMENT:** Owner approval never fabricates Evidence
or Knowledge, suppresses diagnostics, mutates Authority/Graph, bypasses
Governance, or overrides authentication, authorization, security, integrity,
identity ambiguity, route collision, CAS conflict or unreliable infrastructure.
Tests must prove stale post/token/blocker/policy rejection, 30-minute expiry,
wrong-principal rejection, deterministic fingerprints, append-only audit,
retry/idempotency safety, mandatory read-back and MCP/Admin outcome parity.

**DECISION OWNER / DATE:** NHK V3 architecture approval, 2026-09-03.

## Amendment record — 2026-09-07 — Canonical projection, Admin and Video frontend law

**WHY:** The implemented Unified Admin Workbench and canonical Video frontend
now provide enough verified structure to make the cross-surface rules explicit.
Without one current statement, later agents could mistake an external source
URL for a frontend destination, use raw governance identifiers in normal Admin
flows, treat PRIVATE provenance as a total public-knowledge block, or create a
second semantic writer.

**WHAT LAW CHANGES:** The canonical public chain is:

    Authority → Graph → canonical projection/read model → frontend

WordPress is a presentation/runtime integration layer. It remains the sole
owner of editorial Post fields and URLs, but WordPress Posts/attachments are
not semantic authority for Authority, Graph, Knowledge, Source, Evidence, Media
or Video. Every semantic mutation, including Video, Media and relation changes,
uses `Proposal → Submit → Review/Approve → Eligibility → Controlled Apply →
canonical read-back`. Direct database semantic mutation, duplicate writers,
parallel semantic stores, fake success and frontend fact inference outside a
canonical projection are prohibited.

Every public-capable canonical resource requires Public Identity before a
canonical frontend URL is emitted. Allocation/persistence uses the governed
Public Identity service, is deterministic/idempotent under its contract,
collision-checked and read back. WordPress post IDs, external platform IDs and
frontend-generated identity are never canonical identity.

Every eligible canonical Video has a first-party page at `/video/{slug}/`.
External platform URLs are source, provenance, embed-provider or external
reference data only. “Xem trên web” opens the first-party page; “Mở nguồn gốc”
opens the external source. Video pages read canonical projection/read models,
Graph/public eligibility and public-safe knowledge/provenance; they do not
derive facts in templates.

Source/Evidence `PRIVATE` does not prohibit a public-safe projection. A
projection is public only after policy/eligibility and may contain only the
allowlisted fields `text`, `type`, `facet`, `scope` (or the exact registered
canonical equivalents). It must not expose raw Source, private Evidence
excerpt/metadata, canonical private IDs, or reconstruct a private payload.
Relations remain subject to Graph/public eligibility independently.

Normal Admin workflows are guided and do not require proposal UUID, Evidence
UUID, fingerprint, expected revision or raw JSON. Those values belong only in
Kỹ thuật/Nâng cao. Admin is a control plane over the existing owners and
Governance; it is not a writer or semantic store.

Frontend completion is separately classified as `Canonical Applied`,
`Projection Available`, `Frontend Available` or `Frontend Blocked`.
`Frontend Available` requires canonical route resolution and successful
read-back, not merely an Apply PASS. Video acceptance additionally requires
HTTP 200, player, canonical metadata, eligible public relations, public-safe
knowledge, no private Source/Evidence leak and correct Admin first-party link.

Image/Media remains deliberately narrower: Admin Hình ảnh is the canonical
Media management workspace and V3 manages Media read-back, relations and
provenance there. A standalone public Image/Media page is not an approved
invariant; any future route requires a separate architectural approval.

**AFFECTED SUBSYSTEMS:** Public Identity, Graph, Projection, Frontend, Video,
Media, Knowledge, Source/Evidence, Governance, MCP and Admin.

**COMPATIBILITY AND PUBLIC PROJECTION:** Persisted Video source data may be
normalized in the application/query layer across the current canonical
`metadata.source` shape and supported backward-compatible shapes; this does
not duplicate semantic data or make `source_snapshot` a second owner.

**DATA, MIGRATION AND ROLLOUT:** This amendment changes documentation law
only. It authorizes no migration, seed, backfill, runtime mutation, route
allocation, Graph write or visibility change.

**DECISION OWNER / DATE:** NHK V3 architecture approval, 2026-09-07.

## Amendment record — 2026-09-11 — Visual Support Requirement law

**WHY:** A node-level representative image rule is insufficient when a
Knowledge note, Article, Video, Media annotation or public projection names a
specific technical/recognition feature that needs its own illustration. The
system must retain that missing need and let a later canonical Capture Media
resolve it without rewriting every consumer.

**WHAT LAW CHANGES:** `VisualSupportRequirement` is an application-level
persistent requirement ledger, not an Authority entity, Knowledge Claim,
Source/Evidence, Graph edge, Media identity or Article/Video page. It stores
exact subject/scope/facet/registered feature and visual intent with
`MISSING`, `RESOLVED` or `REVIEW_REQUIRED` state, provenance/context,
idempotency, revision and optional Media binding. `MediaUsage` owns the
contextual usage after binding; one canonical Media may serve many valid
requirements and consumers.

When the requirement is created, the application resolves the canonical
subject, searches indexed canonical Media/MediaUsage and validates exact
scope, facet, feature and context before reporting missing. Filename, keyword,
same brand/model, gallery, checksum or visual similarity is not sufficient.
After every canonical Media ingest/read-back, including Capture, a bounded
reverse lookup searches missing/review requirements, validates exact context,
ranks suitability, binds/reconciles MediaUsage, invokes existing projection
invalidation and performs final read-back. A better candidate may replace an
older binding only with optimistic revision and retained provenance history.

Visual support only says that a Media is suitable to illustrate a detail in a
context. It never promotes an observation to Claim/Evidence or creates a
Graph edge, and a specimen-scoped observation never broadens to Variant,
Model or Brand. `RESOLVED` is independent of public eligibility: private,
review, placeholder, unavailable or ineligible Media are omitted from public
projection and no placeholder may pretend to satisfy the requirement.

Representative image coverage and semantic feature technical/contextual
illustration are separate diagnostics. WordPress `wp_posts` remains the
editorial body owner; projections resolve visual bindings dynamically and do
not copy image URLs into every Article body.

**AFFECTED SUBSYSTEMS:** Media, Knowledge, Article, Video, Source/Evidence,
Graph, Projection, Public Dossier, SEO, MCP, Capture, Governance and Admin.

**COMPATIBILITY:** Existing representative roles, MediaUsage, Knowledge
facets/scopes, Media detail registry and Projection Dependency Index remain
owners. The new ledger is additive and does not add a Graph predicate or
semantic entity type. Existing missing-representative diagnostics remain valid
but must not be interpreted as feature-level visual support.

**DATA, MIGRATION AND ROLLOUT:** Migration 019 is UP-only and creates an
indexed `nhk_visual_support_requirements` ledger. No legacy backfill or live
semantic mutation is authorized by this amendment. Capture is the only normal
intake boundary; no direct MCP writer exists.

**DECISION OWNER / DATE:** NHK V3 architecture approval, 2026-09-11.

## 2. Ranh giới trách nhiệm tối cao

Mỗi subsystem chỉ sở hữu trách nhiệm được nêu dưới đây:

| Subsystem | Trách nhiệm canonical |
|---|---|
| WordPress native Post | Nội dung biên tập, tiêu đề, body, featured/content images, tác giả, ngày, category, archive, search, RSS, sitemap và permalink editorial |
| Authority | Identity và lifecycle của canonical semantic entity |
| Graph | Quan hệ semantic typed giữa các endpoint đã đăng ký |
| Knowledge | Atomic claim/fact/research statement |
| Source/Evidence | Identity nguồn và đơn vị provenance/support cho claim hoặc quan hệ theo contract |
| Media | Semantic identity của media |
| MediaAsset | Binary và derivative metadata, storage/delivery boundary |
| MediaUsage | Placement/context và role sử dụng Media |
| Video | Canonical external-video reference |
| Specimen | Identity của một hiện vật vật lý cụ thể |
| Product | Identity của listing/offer và ngữ cảnh thương mại |
| Governance | Durable semantic mutation, approval, eligibility, apply và audit |
| Public Projection | Read model, route, SEO và presentation của sự thật đã được phép hiển thị |

Không subsystem nào được âm thầm thay thế hoặc nhân bản trách nhiệm của
subsystem khác.

## 3. Từ vựng canonical

Một thuật ngữ chỉ có một nghĩa trong NHK V3.

### 3.1 Identity và presentation

- **Authority:** boundary sở hữu canonical semantic entity.
- **Canonical Entity:** đối tượng semantic bền vững thuộc một type đã đăng ký.
- **Canonical ID:** UUID ở domain/API boundary, bất biến trong suốt vòng đời.
- **Stable Key:** alternate durable identifier có scope theo entity type; cấp một
  lần và không tái sinh âm thầm.
- **Display Name:** tên phục vụ trình bày; có thể đổi mà không đổi identity.
- **Public Slug:** định danh route public đã được cấp và quản trị; không phải
  canonical semantic identity.
- **Alias:** tên hoặc key thay thế phục vụ resolution, không tạo identity mới.
- **Historic Slug:** public slug cũ được giữ để redirect một hop tới slug hiện
  hành.

Alias không phải Historic Slug: alias phục vụ resolution, còn Historic Slug là
route identity cũ có redirect policy riêng.

### 3.2 Graph và quan hệ

- **Graph Node:** endpoint được đăng ký trong EndpointTypeRegistry.
- **Graph Edge:** bản ghi quan hệ typed trong Semantic Graph.
- **Predicate:** quan hệ đã đăng ký, có allow-list source/target và cardinality.
- **Structural Relation:** quan hệ xác định lineage/cấu trúc, như Model→Brand.
- **Semantic Relation:** quan hệ mô tả capability, configuration hoặc association.
- **Provenance Relation:** association cần nguồn/bằng chứng theo contract.
- **Direct Relation:** fact được lưu trực tiếp như canonical Graph edge.
- **Derived Relation:** association được suy ra từ direct edges theo policy; không
  phải edge persistence mới.

### 3.3 Tri thức và tài nguyên

- **Knowledge Claim:** một claim/fact/research statement atomic; không phải bài
  viết dài và không phải WordPress body.
- **Source:** canonical identity của nguồn.
- **Evidence:** đơn vị hỗ trợ, phản biện hoặc qualify một claim và gắn với Source.
- **Media:** semantic media object.
- **MediaAsset:** binary hoặc derivative của Media.
- **MediaUsage:** vị trí, endpoint context và vai trò của Media.
- **Video:** canonical external reference gồm platform, external ID, URL và
  metadata được phép.
- **Variant Configuration:** fact mô tả một cấu hình hoặc offering cụ thể ở
  scope Variant; không tự tạo entity, field hoặc quan hệ mới nếu registry/
  contract chưa đăng ký.
- **Specimen Observation:** observation gắn với đúng một Specimen và evidence
  của observation đó; không tự promotion thành fact của Variant hoặc Model.
- **WordPress Post:** nội dung biên tập native, có thể liên hệ semantic object
  nhưng không trở thành nơi chứa duplicate semantic truth.
- **VisualSupportRequirement:** application-level ledger for an exact semantic
  subject/scope/facet/feature visual need; it is not semantic truth, Claim,
  Evidence, Graph, Media identity or a public image record.

### 3.4 Visibility, mutation và projection

- **Public Eligibility:** quyết định có cấu trúc về việc entity/read model có
  được xuất hiện ở public hay không; gồm blockers và warnings.
- **Governance:** boundary điều khiển semantic write.
- **Proposal:** command semantic đã bind subject, operation, payload, revision,
  dependency và idempotency.
- **Controlled Apply:** execution sau approval và eligibility, trong transaction,
  có audit và retry semantics.
- **Projection:** read model/presentation; không phải canonical storage.

## 4. Registry và nguyên tắc fail-closed

EntityTypeRegistry, EndpointTypeRegistry, PredicateRegistry và các contract
runtime là executable boundary. Chỉ type, endpoint, predicate, field,
attribute, knowledge profile và operation đã đăng ký mới tồn tại trong V3.

Implementation, fixture, UI, dữ liệu lịch sử hoặc nhu cầu query không tự cấp
quyền tạo khái niệm mới. Không được:

- tạo entity type, endpoint type, predicate, relation type hoặc canonical field
  ngoài registry;
- nhận predicate free-form từ input;
- tạo relation persistence song song với Graph;
- nhét semantic relation vào blob, postmeta hoặc bảng module riêng;
- dùng alias, display name, checksum hoặc URL như canonical identity;
- biến implementation gap thành silent fallback có semantic meaning.

Unknown type, endpoint, predicate, field, operation, target hoặc format phải
fail-closed và trả diagnostic typed. Ambiguity không được giải quyết bằng đoán.

Khi registry chưa đủ để biểu diễn cấu trúc đã được xác nhận, ghi nhận
REGISTRY_GAP; khi code chưa thực hiện luật, ghi CODE_GAP; khi record cũ
chưa phù hợp, ghi DATA_COMPATIBILITY_GAP. Không hạ luật để khớp code cũ.

## 5. Authority và entity architecture

Authority là nơi duy nhất sở hữu identity/lifecycle của canonical semantic
entity. Canonical ID là UUID (UUIDv7 cho record mới; codec phải round-trip legacy
UUID khi contract yêu cầu). Stable Key có scope (entity_type, stable_key) và
bất biến sau khi cấp. Database surrogate ID chỉ là storage optimization.

Mỗi entity phải giữ canonical name, schema version, payload allow-list, state,
revision và identity theo contract. Rename, update, retire và reactivate không
được đổi canonical ID hoặc stable key. Payload unknown fields, malformed UUID,
invalid URL, invalid state và revision không hợp lệ phải bị từ chối hoặc loại bỏ
ở boundary theo contract.

### 5.1 Authority type catalogue

Authority chỉ có chín family hiện được phép dùng:

| Type | Nghĩa canonical |
|---|---|
| brand | Thương hiệu |
| model | Dòng/model thuộc một Brand |
| variant | Biến thể thuộc một Model |
| movement | Bộ máy/tổ hợp kỹ thuật có thể dùng chung |
| music | Tác phẩm/chương trình âm thanh có thể dùng chung |
| component | Linh kiện hoặc technical assembly có identity tái sử dụng |
| classification | Nhóm mô tả/cấu hình tái sử dụng |
| specimen | Một hiện vật vật lý cụ thể |
| product | Một listing/offer thương mại |

Không tạo thêm Authority type chỉ vì V2, UI hoặc một field cũ có tên tương tự.
Knowledge, Source, Evidence, Media và Video có domain identity riêng; chúng
không tự động trở thành Authority type.

## 6. Brand Backbone — luật cấu trúc tối cao

Brand là semantic backbone của product/technical lineage. Backbone bảo toàn
ngữ cảnh Brand, không biến toàn hệ thành một cây cứng và không buộc shared
entity phải có Brand owner.

Canonical storage direction luôn là **child → parent**:

    Model   --model_of-->   Brand
    Variant --variant_of--> Model

Cardinality bắt buộc:

- một Model có **đúng một** active canonical Brand parent;
- một Brand có 0..N Model;
- một Variant có **đúng một** active canonical Model parent;
- một Model có 0..N Variant;
- Brand context của Variant được suy ra qua variant_of rồi model_of;
- tuyệt đối không persist Variant → Brand shortcut;
- reverse Brand→Model và Model→Variant là query traversal, không phải reverse
  edge được lưu thêm.

model_of và variant_of phải là predicates đã đăng ký với source/target và
cardinality tương ứng. Nếu registry chưa có, đó là REGISTRY_GAP; không được
thay bằng about, payload shortcut hoặc relation đặc biệt.

Payload model.brand_uuid và variant.model_uuid, nếu còn tồn tại trong runtime,
chỉ là transitional compatibility evidence cho tới khi Graph-owned structural
truth được cut over qua governed decision. Code coi các field đó là canonical
Graph ownership là CONSTITUTION_CONFLICT.

## 7. Shared entity independence

Movement, Music, Component và Classification là reusable semantic entities.
Chúng không cần Brand parent và có thể dùng xuyên nhiều Brand.

Sự xuất hiện trong Brand page không có nghĩa là ownership bởi Brand. Brand page
chỉ được tổng hợp chúng qua direct/derived relation path hợp lệ. Không persist:

- Movement → Brand chỉ để điều hướng;
- Music → Brand chỉ vì được hiển thị trên Brand page;
- Component → Brand chỉ vì xuất hiện trong một record;
- Classification → Brand chỉ vì dùng làm filter;
- bất kỳ ancestor shortcut nào khác chưa được registry và contract phê duyệt.

Một adjective không tự trở thành Component. Một filter label không tự trở thành
Classification. Một technical object không được hạ thành Classification chỉ vì
UI dễ hơn.

## 8. Graph và relationship law

Semantic Graph là hệ quan hệ duy nhất. Mỗi edge phải có Graph Node source/target
hợp lệ, predicate đã đăng ký, active/retired state, revision và canonical edge
identity. Predicate rule phải nằm trong code registry, không phải mutable JSON
rule trong database.

Graph service phải kiểm tra endpoint normalization/existence, source/target
allow-list, self-relation, cardinality, duplicate, revision, state và audit.

- exact active triple create là idempotent;
- retired edge không tự resurrect; reactivate phải là operation tường minh;
- cardinality conflict không được tự retire edge cũ;
- revision mismatch là typed conflict;
- node còn edge không được hard-delete;
- query mặc định chỉ trả active edge, retired phải được yêu cầu tường minh;
- reverse query dùng cùng Graph, không tạo reverse persistence;
- edge không chứa body, payload domain khác, Media metadata hoặc Evidence blob.

Mọi relation mutation phải qua Governance. Raw Graph operational read có thể
được giới hạn cho Admin; public projection chỉ trả reader-safe object, label và
path cần thiết.

### 8.1 Các predicate kỹ thuật được phê duyệt

Các predicate dưới đây là vocabulary V3 đã được quyết định; predicate chưa có
trong runtime được phân loại ở Appendix B, không được tự invent thêm:

| Predicate | Source → Target | Cardinality | Scope |
|---|---|---|---|
| model_of | Model → Brand | outbound ONE / inbound MANY | Structural parentage |
| variant_of | Variant → Model | outbound ONE / inbound MANY | Structural parentage |
| uses_movement | Variant → Movement | MANY / MANY | Variant documented/configured use |
| supports_music | Movement → Music | MANY / MANY | Movement capability |
| configured_with_music | Variant → Music | MANY / MANY | Variant configuration/offering |
| observed_playing_music | Specimen → Music | MANY / MANY | One physical-object observation |

Evidence phải phù hợp đúng scope. Không suy ra các predicate này từ tên, binary,
rod count, hammer count, case style, visual similarity hoặc Brand.

## 9. Direct, derived và explainability

Direct fact được lưu ở cấp semantic nhỏ nhất mà bằng chứng hỗ trợ. Derived
association chỉ là kết quả traversal theo policy đã phê duyệt.

Ví dụ hợp lệ:

    Variant --variant_of--> Model --model_of--> Brand
    Variant --uses_movement--> Movement --supports_music--> Music

Music hiển thị trên Brand page qua đường thứ hai là DERIVED; Music gắn trực
tiếp với Variant bằng configured_with_music là DIRECT ở Variant scope.

Mỗi derived result phải giải thích được DIRECT hoặc DERIVED và, khi thực tế
cho phép, trả relation path. Presence trên projection không được bị hiểu thành
ownership. Không materialize transitive edge chỉ để frontend dễ query.

### 9.1 Điều hướng quan hệ ngữ nghĩa và phép chiếu nội dung liên quan

Mọi canonical entity và mọi Graph endpoint đã đăng ký là một điểm bắt đầu hợp
lệ của Semantic Graph navigation. Một trang public có thể không có related
 item, nhưng không được mặc định là ngõ cụt và không được tạo quan hệ để làm
 đầy giao diện.

Related candidate chỉ được lấy từ active Graph edge có source/target endpoint,
predicate, direction, identity, provenance và public/readiness policy hợp lệ.
Direct Related là một hop. Derived Related được phép tối đa **2 hop**
(`MAX_HOPS = 2`); không recursive traversal, không graph explosion, không
materialize transitive edge và không persist derived result thành Authority
relation.

Traversal phải dùng đúng source/target allow-list và directionality của
PredicateRegistry cùng traversal policy đã được contract phê duyệt. Query
incoming để đọc child của một child→parent edge không tự tạo inverse predicate;
`A → B` không mặc định có nghĩa `B → A` cho semantic traversal. Predicate
không có traversal/inverse rule rõ ràng là implementation gap và phải fail
closed cho đường đi chưa được phép.

Mỗi result phải giữ được ở application/query boundary: source canonical
identity, target canonical identity, `DIRECT` hoặc `DERIVED`, `hop_count`, best
path, các alternative paths nếu có, predicate của từng hop và provenance khi
contract hỗ trợ. Public serialization chỉ được expose reader-safe title,
label, route và path explanation phù hợp; không leak internal UUID, stable key,
lifecycle hoặc raw Graph storage.

Khi nhiều path tới cùng target, query layer phải deduplicate theo canonical
identity, chọn best path theo ranking contract và giữ alternative paths khi
reader/admin contract cho phép. Direct luôn đứng trước derived tương đương.
Frontend chỉ quyết định section, layout, title, limit, pagination và thứ tự
trình bày; Authority/Graph không nhận UI concern.

Các mode `RELATED`, `FEATURED` và `LATEST` đều lọc candidate theo Graph trước.
`RELATED` ưu tiên direct rồi derived; `FEATURED` chỉ dùng quality/editorial
signal đã có contract; `LATEST` chỉ sort theo thời gian trong tập candidate
semantic đã lọc. Limit, pagination, diversity và cache là projection/query
concerns, không phải Authority fact.

Không dùng WordPress category/tag, post meta, hard-coded ID, display name,
slug, checksum hoặc raw semantic SQL làm semantic fallback. Không có relation
thật thì trả empty thành công; dependency không sẵn sàng, identity mơ hồ,
registry/Graph lỗi hoặc public eligibility thất bại phải trả trạng thái
unavailable/conflict/gap tương ứng, không giả thành empty hoặc related.

Brand, Model, Movement, Variant, Knowledge, WordPress Post/Article workflow,
Media, Video, Specimen, Product và mọi endpoint canonical khác chịu cùng luật
này. Album/Collection chỉ xuất hiện khi một entity/endpoint/predicate contract
được đăng ký riêng; tên section hoặc field `music.album` không tạo identity.

## 10. Fact-scope law

Mọi assertion kỹ thuật phải có scope hẹp nhất mà evidence thực sự hỗ trợ:

- General Entity Fact;
- Brand Fact;
- Model Fact;
- Variant Fact;
- Movement Fact;
- Specimen Observation.

Fact ở scope hẹp không tự động được nâng lên scope rộng. Một Specimen có một
component không chứng minh Variant có component đó; Variant có một cấu hình
không chứng minh toàn Model; Movement support không chứng minh mọi Variant hoặc
Specimen phát cùng Music.

Promotion scope chỉ được thực hiện khi có evidence phù hợp, canonical target,
revision/idempotency và Governance approval. Không có automatic
Specimen observation → Variant → Model promotion.

### 10.1 Music

Music là canonical reusable work/program. Ba fact sau độc lập và không được
promotion ngầm:

1. supports_music: capability ở Movement scope;
2. configured_with_music: documented configuration ở Variant scope;
3. observed_playing_music: observation của một Specimen.

Không infer Music chỉ từ số côn/thanh, số búa, Brand, kiểu thùng, hình ảnh hoặc
visual similarity.

## 11. Specimen và Product

**Specimen** là canonical semantic identity của **một physical object duy
nhất**. Specimen sở hữu physical-object truth, gồm physical identity, serial
hoặc physical identifying evidence, physical provenance, technical
observations, condition observations mô tả chính object đó, identification tới
Brand/Model/Variant trong mức evidence hỗ trợ và object-specific semantic
evidence. Evidence không đủ specificity thì hệ thống không được ép object lên
một type/identity chi tiết hơn.

**Product** là canonical identity của **một commercial listing/offer/commerce
context duy nhất**. Product sở hữu commercial truth, gồm listing identity,
listing title/copy ở ngữ cảnh thương mại, offer state, asking/sale-price
context, availability, inventory/listing state, commercial lifecycle,
listing start/end timestamps và sale/listing presentation context.

Product không trở thành canonical physical identity; Specimen không trở thành
canonical listing/offer identity. Product không được sở hữu hoặc định nghĩa
lại physical serial identity, canonical technical observation, physical
provenance, specimen-level condition identity hoặc Brand/Model/Variant
identification của physical object chỉ vì listing copy nói như vậy. Specimen
không được sở hữu listing price, offer status, listing availability, listing
lifecycle, sales-copy identity hoặc commercial inventory state.

Cardinality cố định:

- một Specimen có **0..N Product theo thời gian**; object có thể chưa từng
  được list, được list một lần, relist hoặc có nhiều Product lịch sử;
- một Product có **0..1 Specimen**; Product không thể đồng thời đại diện cho
  hai Specimen;
- một listing đại diện cho nhiều physical object không phải là quan hệ
  Product–một-Specimen hợp lệ; không invent commerce model đó trong amendment
  này.

Nếu Product tuyên bố đại diện cho một physical object cụ thể, Product phải
resolve tới đúng một Specimen trước khi được coi là semantically complete.
Product generic, catalog-like hoặc pre-specimen có thể tồn tại không có
Specimen nếu Product contract hiện hành cho phép, nhưng không được dùng Product
để thay thế physical identity. Diagnostic reader phải phân biệt ít nhất
`PRODUCT_WITH_SPECIMEN`, `PRODUCT_WITHOUT_SPECIMEN_ALLOWED`,
`PRODUCT_REQUIRES_SPECIMEN` và `PRODUCT_SPECIMEN_CONFLICT` hoặc các reason code
canonical tương đương hiện hành.

Expiring, archiving hoặc deleting Product không được xóa Specimen. Thay đổi
price, availability, listing title hoặc commerce state không tạo Specimen mới.
Tạo Product thứ hai cho cùng Specimen không tạo physical identity thứ hai.
Merge Product không tự merge Specimen; merge/reassignment Specimen là
high-impact identity operation được Governance riêng phê duyệt.

Specimen condition observation mô tả condition vật lý của object. Product
condition copy chỉ là commercial presentation. Product có thể project/reference
condition hiện hành của Specimen, nhưng copy không được silently overwrite
observation canonical. Khi listing text xung đột evidence của Specimen, hệ
thống giữ nguyên Specimen và tạo diagnostic/proposal theo Governance.

Product copy không phải Knowledge Claim. Commercial description không tự động
trở thành Knowledge, Source/Evidence hoặc semantic relation. Claim về Brand,
Model, Variant, Movement, Music, Component, condition, provenance, production
date hoặc technical configuration chỉ được promotion qua evidence → Proposal →
Human Approval → Eligibility → Controlled Apply → canonical semantic state.

Media vẫn thuộc Media/MediaAsset/MediaUsage law hiện hành. Media dùng trên
Specimen page, Product listing hoặc editorial Post không tự chứng minh semantic
depiction hay ownership; listing image chỉ được nói là ảnh của canonical
Specimen khi có relation/evidence hợp lệ. Product–Specimen association cũng chỉ
được persist khi đã có một relation mechanism được đăng ký với semantics,
canonical owner, endpoints, cardinality, provenance và Governance rõ ràng.
Không dùng `specimen_uuid` trong Product payload hoặc broad `about` để âm thầm
định nghĩa quan hệ đó; nếu chưa có mechanism hợp lệ, ghi REGISTRY_GAP/CODE_GAP
và fail closed, không tạo/sửa/sync hai bản truth.

## 12. Knowledge, Source và Evidence

Knowledge lưu atomic claim/fact/research statement, không lưu bài viết dài và
không thay WordPress body. Claim có canonical ID, stable key, claim type,
revision, lifecycle và provenance theo contract.

Source lưu canonical source identity, loại nguồn và locator/metadata được phép.
Evidence là đơn vị cụ thể gắn Claim với Source, có thể supports, contradicts
hoặc qualifies theo contract. Source tồn tại không chứng minh mọi claim của
entity đó. Evidence phải hỗ trợ assertion/relation cụ thể.

Commercial Product copy remains outside Knowledge. A listing statement is not
an atomic canonical fact merely because it names a Brand, Model, Variant,
condition, provenance or technical attribute. Promotion from Product copy into
Knowledge or a semantic relation requires the existing evidence and Governance
chain; a Product update must never silently mutate Specimen, Knowledge, Source,
Evidence or Graph truth.

Public claim/source/evidence phải qua active/public/verification policy và
reader-safe serialization. Raw metadata/provenance internals và lifecycle fields
không tự động trở thành public copy. Source/Evidence không mặc định có standalone
SEO page; chúng xuất hiện như provenance trong projection đã đủ điều kiện.

### 12.1 Provenance source classes and post-ingest reconciliation

Mọi observation, claim, candidate relation và representative decision phải giữ
provenance ở scope thực tế của nó. Các source class được kiểm soát là
`OBSERVED_FROM_MEDIA`, `EXPLICIT_USER_KNOWLEDGE`, `CATALOG_SUPPORTED`,
`EXTERNAL_RESEARCH` và `SYSTEM_INFERENCE`. Đây là provenance classification
trong contract hiện hành, không phải Source type, Knowledge type hoặc Graph
predicate mới.

`OBSERVED_FROM_MEDIA` mô tả điều quan sát được từ Media; nó không tự chứng minh
identity hay fact phổ quát. `EXPLICIT_USER_KNOWLEDGE` giữ nguyên statement của
user; nó không tự trở thành universal fact. `CATALOG_SUPPORTED` và
`EXTERNAL_RESEARCH` phải trỏ tới Source/Evidence phù hợp khi contract yêu cầu.
`SYSTEM_INFERENCE` chỉ mô tả suy luận có thể giải thích từ các canonical fact;
không đủ một mình để tạo fact hoặc Graph edge mới. Mọi promotion scope phải
giữ chủ thể, facet, thời gian, phạm vi và độ tin cậy evidence đúng như nguồn.

Sau mọi MCP ingest, hệ thống phải reconcile với canonical Knowledge, Source,
Evidence và Graph lân cận theo §20.1. Không được nâng user statement hoặc image
observation thành Brand/Model/Variant/Movement/Component/Classification fact
hay universal claim nếu evidence không hỗ trợ.

## 13. Media và Video

### 13.1 Media

Media identity, MediaAsset binary/derivative và MediaUsage placement là ba
boundary khác nhau:

    một Media semantic identity
    → một hoặc nhiều Asset/derivative
    → nhiều Usage/placement

Checksum chỉ tạo duplicate candidate cho review. Nó không chứng minh semantic
identity và không được auto-merge Media. Attachment không tự là Media; Asset
không mặc định là Graph endpoint; MediaAsset không mặc định có standalone
indexable SEO page.

Public binary delivery phải kiểm tra parent Media, active/ready state, visibility,
MIME allow-list, storage containment, size và checksum. Thiếu policy hoặc nguồn
binary thì fail-closed, không sinh broken URL.

Product listing use of Media does not transfer physical Media identity to
Product or prove that the asset depicts a referenced Specimen. Such depiction
or object-specific use remains a MediaUsage/Graph/evidence fact under its
registered contract.

### 13.1.1 Media Ingest, Image SEO và Article Media Law

`Media`, `MediaAsset` và `MediaUsage` là ba identity/persistence boundary
không thể hoán đổi:

- `Media` là canonical semantic identity của một media object.
- `MediaAsset` là binary gốc hoặc derivative cùng technical/storage metadata.
- `MediaUsage` là một placement/context/role của Media.

Upload không phải semantic truth. SEO metadata và keyword group không phải
semantic truth. `MediaUsage` không phải `depicts`; placeholder không phải real
Media evidence. Dùng Media trên Post, Product, Specimen hoặc Knowledge surface
không tự tạo `depicts`, `about`, Knowledge Claim, Evidence, identification,
Brand/Model/Variant/Movement relation hay bất kỳ Graph edge nào. Những sự thật
đó vẫn phải theo Graph, provenance và Governance contract hiện hành.

Source-original upload phải được giữ lại như một `MediaAsset` dưới cùng
canonical Media identity với WebP/responsive derivatives. Derivative chỉ là
delivery optimization; không được xóa hoặc thay thế source-original.
Source-original luôn `PRIVATE`; chỉ derivative đã validate, đọc lại được và
được policy cho phép mới có thể `PUBLIC`. Hai visibility này không tạo hai
semantic Media identity.

Mọi image payload phải được kiểm tra thực sự trước khi ghi durable state:
MIME allow-list, image structure/dimensions, byte read-back, checksum và
storage containment phải nhất quán với payload. Corrupt, giả ảnh, thiếu byte,
không đọc lại được hoặc path ngoài storage root phải fail-closed. Failure
không được để lại Media, MediaAsset, MediaUsage, attachment mapping hay file
orphan; nếu một infrastructure step đã tạo artifact trước khi failure, flow
phải rollback/cleanup artifact đó trước khi trả non-success.

#### Controlled Media Ingest boundary

Mọi Media write phải hội tụ tại canonical Media application boundary dùng
chung validator, policy, registry, persistence và diagnostics. WordPress/Admin,
MCP, Article Ingest, bulk upload, Product và Specimen chỉ là adapters/orches-
tration. `wp_insert_attachment`, `set_post_thumbnail`, `update_post_meta` và
raw block mutation chỉ được xuất hiện bên dưới adapter hạ tầng được gọi từ
boundary này khi chúng phục vụ editorial state; chúng không được tạo semantic
Media write path song song. Governance vẫn bắt buộc cho semantic mutation.

Canonical role registry tối thiểu có `FEATURED_PRIMARY`, `INLINE_PRIMARY` và
`INLINE_SUPPORTING`; các role legacy đã có contract chỉ được giữ lại trong
chính registry. Detail/view type và diagnostic/state vocabulary cũng là
controlled registries; input registry value không hợp lệ phải fail closed.

Role intent phải phân biệt `representative`, `evidence` và `technical_detail`.
Representative selection dùng precedence deterministic đã được contract hóa;
upload recency không phải tie-breaker. Evidence/technical detail không tự
động thay thế representative đang tồn tại. Representative là lựa chọn
presentation/editorial, không phải semantic ownership.

Entity projection phải expose representative và evidence theo đúng contract:
representative là một lựa chọn deterministic từ candidate hợp lệ; evidence và
technical detail là tập reader-safe riêng, không được promote thành
representative hoặc semantic authority chỉ vì attachment/placement của chúng.

Bulk ingest dùng một workflow batch context. Batch chỉ giữ provenance,
uploader, source, default context, count và ingest status; batch không phải
Authority entity, Graph truth hoặc bằng chứng. Mỗi Media trong batch vẫn độc
lập reviewable; default Specimen/Post/Product context chỉ là suggestion.

#### Article media invariant and reconciliation

Mỗi **new WordPress Post**, ngay sau native Post creation, phải có:

- đúng một `FEATURED_PRIMARY`;
- đúng một `INLINE_PRIMARY`;
- hai slot có thể cùng trỏ tới một canonical Media identity chỉ trong
  exception `IMAGE_ARTICLE` có đúng một eligible real Media;
- `INLINE_SUPPORTING` từ 0..N.

Invariant này áp dụng từ lúc Post được tạo, không đợi publish. WordPress vẫn là
owner của `featured_media`, block ordering và editorial placement. MediaUsage
chỉ index và giải thích placement. Create/update reconciliation phải
idempotent; khi editor bỏ slot bắt buộc, hệ thống chọn replacement hợp lệ hoặc
bind placeholder, không để usage bắt buộc biến mất. Exception single-real-image
không được tạo Media giả, placeholder thứ hai hoặc lặp lại ảnh trong body chỉ
để đạt cardinality. Nếu hai slot cùng cần placeholder, chúng vẫn phải dùng hai
Media identity placeholder khác nhau, không được tính là real Media completeness
và phải tạo incomplete diagnostic.

Before creating a Media, the policy searches reusable active Media using
subject/context, detail/view, rights/public eligibility, resolution, aspect
suitability and other available editorial evidence. Checksum chỉ là duplicate
candidate, không phải semantic merge proof. Không copy binary chỉ để đổi alt.

#### Placeholder, evidence and Product/Specimen reuse

System placeholder Media là reusable system records. Placeholder không được
làm Evidence, Graph relation, image-sitemap member hoặc preferred structured-
data image; nó luôn phát ra incomplete warning. `SERIAL`, `LOGO`, `MODEL_MARK`,
`STAMP`, `LABEL`, `ENGRAVING` và các detail type tương đương chỉ làm Evidence
candidate. OCR/recognition/visual matching không được đổi canonical
Specimen/Model/Variant/Movement; promotion vẫn là Evidence → Proposal → Human
Approval → Eligibility → Controlled Apply.

Ảnh của một physical object anchor semantically ở Specimen khi có contract và
Governance-approved fact. Product dùng cùng Media qua MediaUsage; Product
không sở hữu physical image truth và xóa Product không xóa Specimen/Media.
Commercial composite có binary/semantic identity riêng khi contract yêu cầu,
không overwrite original và không mạnh hơn original Evidence. Nếu chưa có
predicate `derived-from`, ghi gap, không invent predicate.

#### Media semantic enrichment and representative reconciliation

Sau mỗi Media ingest đã đọc lại được, hệ thống phải chạy semantic enrichment
bounded và inspection các node trực tiếp liên quan qua Graph/canonical
neighborhood. Một Media có thể có nhiều MediaUsage và relation tới nhiều node
khi từng relation/usage có căn cứ riêng; không tạo edge chỉ vì cùng ảnh có thể
dùng tiện lợi ở nhiều trang.

Mọi node trực tiếp liên quan đang thiếu representative image phải được đưa vào
representative review. Ảnh tốt nhất hiện có chỉ được dùng làm representative tạm thời khi
vẫn đạt representative relevance; đây là lựa chọn `BEST CURRENTLY AVAILABLE`,
không phải immutable relation. Khi có ảnh phù hợp hơn, hệ thống phải compare
suitability, promote ảnh mới và demote ảnh cũ về gallery,
`technical_detail` hoặc evidence nếu ảnh cũ còn phù hợp. Không xóa Media cũ,
MediaAsset cũ hay provenance.

Thứ tự chọn representative là: **exact subject specificity → visual coverage
→ technical relevance → image quality/resolution → provenance confidence →
current representative quality**. Ảnh cấp Variant không được làm
representative cho Brand/Model rộng hơn chỉ để lấp khoảng trống khi
representative relevance không đủ. Evidence/technical detail vẫn không tự
trở thành semantic identity hoặc relation.

#### Image SEO and public asset law

Media-level metadata gồm title, normalized public filename, dimensions, MIME,
aspect ratio, focal point, rights/source state, checksum và derivatives.
MediaUsage-level metadata gồm role, endpoint context, contextual alt/caption,
keyword groups, position, crop, preferred status và SEO completeness. Cùng một
Media có thể có alt/caption khác nhau cho Article, Product và Specimen; không
ép một global alt vào mọi context.

Mỗi mandatory Article usage có một SEO Blueprint ngay lúc hoặc ngay sau Post
creation, kể cả khi đang dùng placeholder. Blueprint ghi subject/context,
preferred view, controlled keyword groups, planned title/filename/alt intent,
aspect, minimum dimensions, focal expectation và replacement/completeness
state. Keyword group chỉ hỗ trợ Blueprint/title/alt/caption/filename; không
tạo `meta keywords`, Knowledge, Classification, Authority hoặc Graph edge và
không được stuffing.

Original camera filename không được trở thành public SEO filename tự động.
Filename phải descriptive, short, ASCII-safe, stable, collision-safe và dùng
contextual subject/view/unique suffix. Sau khi public URL của MediaAsset được
thiết lập, display-name, Brand/Model/Variant hoặc keyword change không được
ép rename/move asset. Derivative là asset khác cùng Media, không phải Media
semantic mới. Featured real image là preferred structured-data image khi
public policy cho phép; placeholder/private/temporary evidence không phải.
Real public Media mới đủ điều kiện image sitemap; UUID/stable key không vào
public URL hoặc sitemap. SEO-critical imagery dùng semantic `img`/`picture`
với `srcset`, `sizes`, width, height và meaningful contextual alt; loading policy
phù hợp vị trí editorial.

Public canonical image resolution is a separate projection invariant. The
canonical source-derived asset must have a long edge no greater than 1920px.
For a source long edge at most 1920px, dimensions remain unchanged; for a
larger source, dimensions are `round(dimension × 1920 / source_long_edge)`.
The operation never upscales, crops, stretches or forces a square canvas. A
240×340 or other thumbnail derivative may be used for listings but must not
replace the canonical full-size asset. The current WebP quality target is
82–88 (default 86); no extra sharpening or intentional color alteration is
allowed. Gallery clicks must open the canonical `/anh/<slug>.webp` URL.

Article media state tối thiểu phải phân biệt `MEDIA_COMPLETE`,
`MEDIA_INCOMPLETE_FEATURED`, `MEDIA_INCOMPLETE_INLINE`, `MEDIA_PLACEHOLDER`,
`MEDIA_METADATA_INCOMPLETE`, `MEDIA_LOW_RESOLUTION` và
`MEDIA_RELATION_UNVERIFIED`/`MEDIA_RIGHTS_UNVERIFIED` theo identifier được
runtime registry hiện hành chấp nhận. Diagnostics phải dùng một vocabulary
chung giữa Admin, MCP, Article Ingest và tests.

### 13.2 Video

Video là canonical external reference gồm platform, external video ID, canonical
URL và reader-safe metadata. URL được normalize trước khi identity/reference
được chấp nhận. Runtime hiện tại hỗ trợ YouTube contract; reference không hợp lệ,
ID/URL mâu thuẫn hoặc platform chưa hỗ trợ phải fail-closed.

Video không mặc định được tải thành local MP4 hoặc biến thành MediaAsset. Thumbnail
Media nếu có là typed reference riêng. Relation của Video mô tả nội dung mà Video
yêu cầu; derived Brand visibility dùng Graph traversal, không dùng fake ownership.

#### Video Law

1. Video là semantic content first-class và giữ canonical UUID trong NHK; YouTube
   chỉ là external source.
2. YouTube identity là `platform=youtube` + `youtube_video_id`. Watch, short,
   embed, `youtu.be` và playlist URL có cùng video ID phải resolve cùng identity;
   tracking query không tạo bản ghi mới.
3. Video không được publish nếu thiếu semantic attachment hợp lệ. Hub category
   chỉ là editorial/navigation classification và không thay thế Graph relation.
4. Một Video phải có tối đa một primary Hub và secondary Hub chỉ khi có đủ
   tín hiệu; tám Hub bị khóa trong `VIDEO_HUB_CLASSIFICATION_CONTRACT.md`.
5. Source snapshot, transcript, user hint và NHK editorial package giữ provenance
   riêng. YouTube title/description/tags không tự trở thành NHK body, taxonomy
   hoặc Graph truth.
6. Transcript chỉ được dùng khi authorized hoặc user-supplied; captions có sẵn
   không chứng minh transcript có thể tải. Không có transcript là warning.
7. Mọi relation candidate phải trỏ canonical UUID, dùng predicate đã đăng ký và
   có evidence reference. `AI_SAYS_SO` không đủ làm evidence duy nhất.
8. SEO chỉ project semantic truth đã có; không tạo Graph edge để làm SEO và
   không khai báo VideoObject data không có thật.
9. Source change tạo snapshot/reconciliation signal hoặc Proposal; không
   overwrite NHK editorial, semantic relation hoặc Authority history âm thầm.
10. Deleted/private/region-blocked/embed-disabled source giữ Video identity,
    provenance và history; public watch/sitemap áp dụng unavailable policy.
11. Canonical public Video route là `/video/{slug}/`, với `slug` được persist
    bởi Public Identity boundary. External video ID vẫn là source identity và
    không được nhúng bắt buộc vào canonical public route. Audit URL là read-only;
    reprojection phải explicit, governed, collision-safe, idempotent và không
    đổi semantic UUID, Knowledge, Evidence hoặc Graph truth.

## 14. WordPress editorial law

WordPress native wp_posts là nguồn sự thật duy nhất cho editorial title, body,
featured/content images, author, date, category, archive, search, RSS, sitemap
và editorial URL. Editorial publication của Post cũng thuộc native WordPress
boundary.

Post có thể liên hệ nhiều semantic entity qua Graph/application service. Post
about một Brand không chứng minh mọi object trong body thuộc Brand. Body không
được copy vào Knowledge để làm semantic truth, không được nhét vào Graph edge,
và không được tạo Article Authority hoặc Article Projection body path.

WordPress editorial create/update/publish hoạt động độc lập với Semantic
Controlled Apply. Governance kiểm soát semantic mutation; nó không biến việc
biên tập và xuất bản một native Post thành semantic apply bắt buộc.

### 14.1 Coordinated Article Ingest Boundary

V3 knowledge Article là một workflow ở cấp operation, không phải một Authority
entity. Không tạo Article Authority, Article body, body projection thứ hai,
Graph `article` endpoint hoặc semantic identity cho bài viết. WordPress native
`wp_posts` vẫn sở hữu title, body, editorial metadata và public URL.

Khi request có intent tạo/cập nhật/xuất bản V3 knowledge Article hoặc Post kèm
semantic claims/relations, completion chỉ hợp lệ sau khi Article Ingest Contract
đã hoàn tất, theo thứ tự: semantic registry resolution và preflight; ghi Post ở
trạng thái draft; semantic Proposal/Governance/Controlled Apply; read-back
verification; rồi mới đủ điều kiện publish WordPress. Generic WordPress
create/update/publish không tự trở thành Article Ingest và không được báo là
workflow V3 knowledge hoàn tất.

Nếu semantic required stage thất bại hoặc unavailable, kết quả phải là explicit
non-success, retryable, unavailable, conflict hoặc outcome tương đương được
định nghĩa bởi Article Ingest Contract đã phê duyệt. Amendment này không tự
đặt thêm enum status/operation.

Một fact canonical chỉ có một owner. Article, FAQ, Search và hub chỉ được reuse
registered Authority, Knowledge, Source/Evidence và Graph data; không tạo FAQ
entity hoặc semantic type mới bằng workflow Article.

#### Single entry point for new submissions

Mọi Article mới hoặc Post mới có semantic intent phải bắt đầu tại Editorial
Capture. `nhk.capture.ingest` là cổng canonical duy nhất cho text, image, Video
và knowledge-only input; nó tạo Capture, resolve Content Intent rồi mới tạo
native draft khi intent yêu cầu và gọi các owner semantic/editorial theo thứ
tự đã định. `nhk.article.ingest`, draft writer và
publication writer chỉ còn là boundary internal/admin cho lifecycle đã có hoặc
được Capture gọi nội bộ, không phải entry point cho submission mới.

Alias/model/component/classification trong bài phải resolve qua registry. Không
dùng prose, title, body, URL, slug, checksum hoặc display name làm semantic
identity. Post endpoint dùng `wp_post` với stable key `<blog_id>:<post_id>`;
không có `article` Graph endpoint.

### 14.2 Owner Publication Override Law

All current publication rules run normally before any publication decision.
No failed rule may silently disappear. The publication boundary has exactly
three practical outcomes:

- `PASS`: all mandatory checks pass, so an existing owner publication intent
  may proceed without another approval.
- `OWNER_REVIEW_REQUIRED`: one or more registered overridable quality rules
  fail, automatic publication stops, and the exact failed diagnostics are
  returned for explicit authenticated owner review. Approval permits native
  publication with exceptions; it does not change the failed rules.
- `SYSTEM_BLOCKED`: publication cannot safely or reliably proceed and has no
  owner override path.

Typical `OWNER_REVIEW_REQUIRED` diagnostics include missing inline Media,
image resolution below editorial preference, incomplete MediaUsage, SEO/FAQ/
category/internal-link/structured-data enhancement gaps, pending semantic
reconciliation or read-back where the applicable policy explicitly permits
review, Knowledge/Evidence completeness warnings and future quality rules
registered as overridable. Authentication, authorization, security, unknown
or ambiguous target, confirmed public identity/route collision, corrupted CAS
or editorial state, infrastructure failure, programming/runtime failure and
inability to determine whether publication occurred are `SYSTEM_BLOCKED`.

`RULE FAILURE != AUTOMATIC PUBLICATION PROHIBITION` for eligible publication-
quality rules. The classifier evaluates every diagnostic with precedence
`SYSTEM_BLOCKED` over `OWNER_REVIEW_REQUIRED` over `PASS`. Every diagnostic
must have a deterministic registry entry containing its code, classification,
owner message, remediation hint and policy version. Unknown, malformed or
policy-incompatible diagnostics fail closed as `SYSTEM_BLOCKED`.

The owner is the highest editorial publication approval authority, but owner
approval never overrides authentication, authorization, security, system
integrity, identity ambiguity, route collision, CAS/state safety or reliable
execution. It never marks failed rules as `PASS`, suppresses diagnostics,
fabricates Evidence/Knowledge, mutates Authority/Graph outside Governance or
authorizes a forbidden semantic mutation. Semantic Proposal → Human Approval
→ Eligibility → Controlled Apply remains unchanged.

An approval is valid only for the exact WordPress Post, editorial state token,
publication policy version and deterministic blocker fingerprint evaluated for
that request, and expires after 30 minutes. A changed Post state/token, policy
version or blocker set requires fresh owner review. Owner/principal identity
comes from the authenticated application/MCP principal; chat conversation and
turn references are additional provenance only.

Every decision is append-only in a dedicated durable publication-decision
repository, not hidden in the generic operation receipt, and records the Post,
decision, gate outcome, exact overridden diagnostics, blocker fingerprint,
state token, policy version, authenticated principal, approval provenance and
timestamps/expiry. Publication proceeds as the retry-safe state sequence
`APPROVAL_RECORDED → PUBLISH_ATTEMPTED → READBACK_VERIFIED → COMPLETED / FAILED`.
Native WordPress read-back is mandatory before a public URL or successful
publication result is returned. Repeated idempotent requests return the
durable result and cannot duplicate decisions or publication side effects.

## 15. Identity, slug, alias và URL

Canonical ID, stable key, display name, public slug, alias và historic slug là
các khái niệm khác nhau. Stable key/UUID không bao giờ xuất hiện trong canonical
public URL.

Public slug phải ổn định sau khi được cấp rõ ràng. Đổi Display Name không được
ngầm thay entity hoặc ngầm đổi canonical URL. Đổi slug là operation explicit,
được Governance/audit và phải lưu historic slug.

Public Identity là một lớp identity riêng của resource được phép public, không
phải bản thân Authority/Video/Media semantic identity. Bản ghi này bind owner
canonical identity, registered resource/route type, current public slug,
collision scope, optimistic revision/CAS, historic route history và route-policy
version khi contract yêu cầu. UUID, stable key, title, display name, filename,
WordPress post ID và URL không được làm stable semantic identity hoặc nguồn
authority của slug.

Public route resolver phải đọc Public Identity đã persist và resource-specific
URL policy. Không được transliterate `canonical_name` ở mỗi request để tạo URL
canonical. Vietnamese normalization chỉ là pure text normalization; nó không
quyết định route, identity, relation, URL ownership hay SEO policy. Đổi display
name không đổi `current_slug`; đổi public slug là governed, audited,
revision-bound operation.

Public Identity hiện là constitutional target nhưng persistence/allocator/history
chưa runtime-proven ở mọi resource. Khi boundary chưa có, phải ghi
`PUBLIC_IDENTITY_STORAGE_GAP` và `CODE_GAP`; không mô tả read-time derivation là
public identity bền vững.

Historic URL redirect trực tiếp một hop bằng HTTP 301 tới canonical URL hiện
hành. Không tạo redirect chain. Ambiguous slug, alias collision, parent collision
hoặc native WordPress route collision phải fail-closed; không redirect bằng guess.

Historic route phải resolve exact owner → current Public Identity → current
canonical URL. URL cũ không được trả 200, redirect qua UUID/stable-key URL hoặc
qua historic slug trung gian. Native WordPress route ownership luôn thắng tại
collision boundary. Article là ngoại lệ có chủ đích: native `wp_posts` giữ
editorial `post_name`/permalink và không bị ép vào semantic Public Identity.

Shared Vietnamese normalizer phải deterministic, environment-independent và có
ít nhất các kết quả: `Ô Đô`→`odo`, `Đồng hồ cổ`→`dong-ho-co`, `được`→`duoc`,
`người Việt`→`nguoi-viet`, `sưu tập`→`suu-tap`, `Âm thanh điểm nhạc`→
`am-thanh-diem-nhac`, `Vì sao người Việt gọi là 54?`→
`vi-sao-nguoi-viet-goi-la-54`, `Ô Đô 36/10 – Gai-Carillon`→
`odo-36-10-gai-carillon`. New-upload filename normalization consumes this
text contract but never makes filename a semantic identity; legacy physical
files are not bulk-renamed.

Nếu runtime chỉ derive slug từ Display Name mà chưa có persisted public identity
và history, trạng thái đó là PUBLIC_IDENTITY_STORAGE_GAP. Không được mô tả
render-time derivation như durable public identity.

## 16. Public eligibility và transitional compatibility

Có một underlying Public Eligibility Policy dùng cho homepage, hub, detail,
search, REST, card, sitemap, canonical metadata và preview. Policy trả:

    eligible: bool
    blockers: list<reason-code>
    warnings: list<reason-code>

Empty dataset chỉ là empty state sau query thành công với zero eligible result.
Malformed row có thể bị omit theo bounded row-data contract. Storage/runtime/
programming/hydration failure không được biến thành empty collection.

Model và Variant trong transition có thể public khi có đúng một payload parent
rõ ràng, hợp lệ, unique, active và giải được tới ancestor cần thiết, dù canonical
Graph edge chưa có. Khi đó thêm warning DATA_COMPATIBILITY_GAP; payload này
không trở thành Graph truth.

Parent missing, malformed, inactive hoặc unresolved là blocker
STRUCTURAL_PARENT_MISSING. Conflicting hoặc multiple candidate là blocker
STRUCTURAL_PARENT_AMBIGUOUS. Khi Graph-backed structural cutover được governed
phê duyệt, active model_of/variant_of là nguồn canonical cho structural reads;
cutover không xảy ra như side effect của route/query.

Movement, Music, Component và Classification không cần Brand để eligible. Media,
Video, Knowledge, Source và Evidence dùng active/readiness/public contracts riêng
của chúng nhưng phải được nối vào cùng nguyên tắc public failure/diagnostic.

## 17. Public routes, hubs và menu

### 17.1 Canonical hubs

Các hub public canonical là:

    /thuong-hieu/   /mau/         /bo-may/       /ban-nhac/
    /linh-kien/     /phan-loai/   /tri-thuc/     /hien-vat/
    /san-pham/      /video/       /so-sanh/

Detail routes:

    Brand:         /{brand-slug}/
    Model:         /{brand-slug}/{model-slug}/
    Variant:       /{brand-slug}/{model-slug}/{variant-slug}/
    Movement:      /bo-may/{slug}/
    Music:         /ban-nhac/{slug}/
    Component:     /linh-kien/{slug}/
    Classification: /phan-loai/{slug}/
    Specimen:      /hien-vat/{slug}/
    Product:       /san-pham/{slug}/
    Video:         /video/{slug}/

Mẫu hub là discovery only; không tạo Model canonical detail thứ hai. Variant
không cần global enumeration hub mặc định; được discover qua Model/Brand context.
Comparison là query-driven surface giữa hai public Authority references, không
có persisted comparison identity.

Knowledge Claim, Source, Evidence và Media không tự có standalone indexable SEO
page. MediaAsset chỉ có delivery URL khi policy cho phép. WordPress Post dùng
native editorial permalink.

### 17.2 Legacy route và menu

Technical roots /brand/, /model/, /variant/, /movement/, /music/, /component/,
/classification/, /specimen/, /product/ và /comparison/ không phải canonical.
Nếu legacy route còn cần tương thích, nó chỉ được redirect một hop tới final
Vietnamese destination hoặc trả honest 404 theo route ledger. Không đưa technical
route vào menu, canonical tag, sitemap, breadcrumb, card hay search result.

Menu dùng ngôn ngữ người đọc, không dùng registry. Primary menu hiện định hướng:
Tri thức, Thương hiệu, Mẫu, Bộ máy, Bản nhạc, So sánh, Linh kiện, Hiện vật,
Video. Classification và Product không tự động vào primary menu chỉ vì type đã
đăng ký; Góc chia sẻ chỉ hiện khi có editorial section thật.

## 18. Public collection, projection và SEO

Public flow canonical là:

    Authority/domain read
    → Public Identity
    → Public Eligibility
    → Public Route
    → Collection/Detail Read Model
    → Presentation

Homepage, semantic hubs, entity pages, search, REST lists/details, cards,
breadcrumb, canonical tag, OpenGraph URL và sitemap phải dùng cùng identity,
eligibility và route result. Template không tự tạo slug, parent, state, routeability,
visibility hoặc metric.

Public projection phải:

- dùng real query/application services, không raw DB từ template;
- hide module khi dependency không available;
- hiển thị empty state chỉ cho successful zero-result;
- ghi rõ DIRECT/DERIVED và path khi một association được tổng hợp;
- không expose internal Authority, Proposal, Knowledge Claim hoặc storage terms
  trong visitor-facing copy;
- canonicalize one URL per public entity và loại UUID/stable key khỏi indexable URL.
- public brand copy phải dùng đúng display spelling đã được Constitution/contract
  phê duyệt; alias né tránh hoặc sai chính tả không được phát ra ở visible text,
  public metadata hoặc JSON-LD.

Canonical route, canonical tag, OpenGraph URL, breadcrumb, sitemap, search và
internal link phải nhất quán. Search result và archive page không được tạo
canonical duplicate page; page 2+ có thể noindex,follow theo SEO policy nhưng
vẫn link được tới canonical content.

### 18.1 Public Claim & Advertising Compliance Law

Mọi public promotional/commercial copy phải tuân theo cùng một claim policy,
bất kể nó xuất hiện trong WordPress Article, Product listing, MediaUsage
caption/alt, image/banner/thumbnail text, Video editorial package, SEO title/meta,
Open Graph, structured promotional copy, public card, hub hoặc comparison.

Policy đánh giá **nghĩa của claim**, không chỉ dò một danh sách từ. Một cách viết
khác, synonym, euphemism, foreign-language phrase hoặc creative spelling vẫn bị
xử lý như cùng một claim nếu nó tiếp tục khẳng định vị thế dẫn đầu, tính độc bản
hoặc tính tuyệt đối.

Ba lớp claim tối thiểu:

1. **Descriptive/editorial:** mô tả đặc điểm, observation hoặc ý kiến được đóng
   khung trung thực mà không khẳng định vị thế dẫn đầu/độc bản/tuyệt đối.
2. **Objective promotional:** assertion có thể kiểm chứng về performance,
   origin, age, rarity, material, configuration, provenance, condition, ranking,
   award, market position hoặc thuộc tính khách quan khác; phải được evidence hỗ
   trợ đúng subject và scope khi contract yêu cầu.
3. **Superiority/uniqueness/absolute:** assertion hoặc hàm ý về dẫn đầu, sole
   status, unmatched quality, absolute superiority, market ranking hoặc meaning
   tương đương; bắt buộc có legally valid evidence đáp ứng quy định quảng cáo áp
   dụng tại thời điểm publish.

Evidence phải support đúng **subject, scope, geography/category/comparison set,
period và meaning** được phát ra. Evidence của một Specimen không được mở rộng
thành Variant/Model/Brand/market claim; evidence của một award/category hoặc
một period không tự cho phép claim không giới hạn về category, market hoặc time.
Generated copy, Product listing text, source-platform marketing copy, AI
inference/confidence và visual similarity không tự là Evidence.

Khi claim bắt buộc evidence nhưng evidence không đủ, Public Projection phải:

- rewrite thành một descriptive claim hẹp hơn và thực sự thay đổi meaning; hoặc
- block publication/projection cho human review.

Không được “lách” bằng cách chỉ thay vocabulary trong khi giữ nguyên unsupported
leadership/uniqueness/absolute meaning.

Source/Evidence giữ canonical provenance/support ownership. WordPress, Product,
MediaUsage và Video vẫn giữ copy ownership hiện hành. Compliance là publication
constraint, không phải semantic owner mới và không tạo Authority type,
predicate, Knowledge type, Media role, Video type hoặc Graph edge.

Automated enforcement phải dùng maintained legal-policy/reference version,
ghi nhận policy version/date dùng cho quyết định và fail closed hoặc chuyển
human review nếu pháp lý áp dụng không resolve được đáng tin cậy. Legal-policy
lookup/runtime failure không được biến thành compliance pass.

## 19. Governance và Controlled Apply

Mọi semantic durable mutation đi theo:

    Proposal
    → Human Approval
    → Eligibility
    → Controlled Apply
    → Authority/Graph/domain repository
    → durable audit

Proposal phải bind subject, operation, canonical payload/content fingerprint,
expected revision, dependency-closure fingerprint và idempotency key. Approval
chỉ có giá trị khi binding còn khớp. Apply phải kiểm tra target existence, revision,
dependencies, capability, endpoint/predicate/field contract và transaction.

Apply thành công là một atomic semantic transaction cùng attempt/success audit.
Failure rollback semantic mutation và proposal transition; FAILED attempt được
ghi bounded trong transaction riêng. Retry re-evaluates eligibility. Apply lại
proposal APPLIED phải idempotent và không mutate lần hai.

Không có admin shortcut, direct SQL, MCP shortcut hoặc compatibility adapter nào
được bypass registry, revision, provenance, idempotency, permission, audit hay
Graph boundary. Semantic merge, reassignment, retirement và structural parent
change là high-impact mutation; phải đánh giá identity, alias, Graph, Knowledge,
Media, Source/Evidence, Specimen/Product, slug, redirect, SEO và MCP trước khi
apply. Canonical entity không bị hard-delete tùy tiện.

Native WordPress editorial publish là ngoại lệ có chủ đích: vẫn thuộc Post
boundary và không cần semantic Governance apply.

Product price, availability, listing copy and ordinary offer-state edits are
commerce-only when they do not change semantic truth. Any Product–Specimen
linkage, physical identification, Specimen observation, provenance or other
canonical semantic mutation must use the full Governance chain. A commercial
edit that conflicts with physical evidence produces a diagnostic/proposal; it
does not directly update Authority, Knowledge, Source/Evidence or Graph.

## 20. MCP và Admin

MCP/Admin là orchestration/diagnostic surface, không phải canonical owner. MCP
chỉ expose operation đã có contract và Governance; không tạo type/predicate/field
mới, không tạo persistence path thứ hai và không bypass capability.

Read surface phải dùng reader-safe serializers, canonical UUID validation, active/
public/readiness policy và ambiguity diagnostics. Mutation tools phải capability-
gated và dùng đúng Proposal → Approval → Eligibility → Controlled Apply.

Admin phải hiển thị, khi contract có, identity, state, revision, blockers,
warnings, relation path, compatibility gaps, proposal binding, apply status và
reason codes. Diagnostic visibility khác public visibility: Admin không được che
record invalid/ineligible bằng cách biến chúng thành “không tồn tại”.

Raw Graph REST có thể là administrator-only operational read; public API không
được leak endpoint keys, edge state/revisions hoặc storage identifiers nếu không
được contract cho phép. WordPress Abilities chỉ là discoverability bridge của
existing read contracts, không phải persistence hoặc write bypass.

### 20.0.1 Canonical documentation runtime projection

`docs/` is the sole canonical documentation owner. The runtime may read these
files directly or read the immutable generated snapshot produced by the build,
but it must expose a deterministic manifest and verify file hashes before
serving content. The reader uses an explicit allowlist only: it never exposes
directory browsing, arbitrary filesystem paths, secrets, configuration,
private keys or symlink escapes. `documentation-bootstrap`,
`documentation-list` and `documentation-get` are read-only MCP surfaces; no
documentation mutation operation exists.

The manifest's `runtime_version`, `documentation_version` and `manifest_hash`
must describe the same deployed package. A mismatch is a machine-readable
`DOC_RUNTIME_MISMATCH`. A mutation-capable MCP principal must also pass the
documentation read permission. The canonical Capture operator carries the
bootstrap checkpoint; when the deployed manifest changes, the mutation fails
closed with `DOCUMENTATION_CHECKPOINT_STALE` until the operator bootstraps
again.

## Amendment record — 2026-09-30 — Universal Structured Semantic Intake & Synthesis Law

**WHY:** NHK V3 receives linguistic input from Articles, Knowledge text,
Video metadata/transcripts, Media context, spoken-language transcripts and
human hints. Lexical detection, semantic resolution, trust evaluation and
editorial synthesis must share one bounded planning law without creating a
second semantic store or an AI-owned truth boundary.

**WHAT LAW CHANGES:** Every unstructured or semi-structured linguistic input
must pass through a structured, read/planning-only interpretation boundary
before semantic identity resolution, enrichment, delta proposal or editorial
synthesis. The canonical conceptual sequence is:

`RAW INPUT → INTERPRET → STRUCTURED SPANS/CANDIDATES → RESOLVE → REUSE → EVALUATE → DELTA PLANNING → GOVERNANCE IF MUTATION → SYNTHESIS/PUBLIC PROJECTION IF READ PATH`.

The interpretation result is an ephemeral planning representation. It is not a
canonical identity, Authority type, Graph endpoint, Knowledge record,
Dictionary owner, Source, Evidence or Article semantic owner. It never stores
raw Article body as Knowledge and never authorizes a write. `nhk.capture.ingest`
remains the only normal entry point for a new submission; this law does not
create a parallel intake pipeline.

The following distinctions are constitutional invariants:

`DETECTED ≠ TRUE`; `RESOLVED ≠ RELATED`; `RELATED ≠ FACT`; `FACT ≠ UNIVERSAL`;
`MENTION ≠ EVIDENCE`; `GENERATED PROSE ≠ KNOWLEDGE`; `GENERATED PROSE ≠ EVIDENCE`;
`LEXICAL MATCH ≠ SEMANTIC IDENTITY`; `GRAPH REACHABILITY ≠ APPLICABILITY`;
`FREQUENCY ≠ AUTHORITY`; `CONFIDENCE ≠ APPROVAL`; `UNKNOWN ≠ FALSE`.

Ambiguous identity, unsupported scope, insufficient provenance/evidence and
unresolved owner selection fail closed. Narrow scope must not silently widen.
Search and canonical reuse precede any new candidate or delta proposal.
`RAW TEXT → DIRECT SEMANTIC WRITE` and
`GENERATED TEXT → AUTOMATIC KNOWLEDGE` are forbidden. Transcript/ASR
confidence, OCR, captions, generated copy and lexical frequency are signals
only; source and derived lineage must remain distinguishable so generated or
derived output cannot inflate corroboration or create a feedback loop.

This amendment consolidates and is implemented through the existing Universal
Capture, Article Ingest, Knowledge/Source/Evidence, Dictionary, Graph,
Governance, Media and Video contracts. Those contracts retain their owners,
registered vocabularies, scope rules and mutation gates.

**COMPATIBILITY AND STATUS:** Existing canonical data, URLs, identities,
ownership and runtime behavior are unchanged. This amendment authorizes no
schema, migration, backfill, mutation, deployment, new predicate, endpoint,
entity type or pipeline. The shared interpretation contract is
`LAW APPROVED / DOCUMENTED`; that status must not be read as proof that a full
universal packet/interpreter runtime already exists. Dictionary and the current
Capture/Living Knowledge stages are implementation slices that may adopt the
shared contract incrementally.

**DECISION OWNER / DATE:** NHK V3 architecture approval, 2026-09-30.

## Amendment record — 2026-10-09 — Existing-owner Knowledge Repair Content Intent

**WHY:** The executable Capture and Governance contracts already provide a
bounded repair lifecycle for existing Knowledge, Source and Evidence owners,
but the normative Content Intent list did not name that lifecycle. Treating a
repair plan as `KNOWLEDGE_DELTA` would conflate new semantic delta planning with
identity-bound cleanup and weaken the fail-closed repair guards.

**APPROVAL:** Explicit architectural approval was given by the Constitutional
Owner in the implementation decision dated 2026-10-09. The approving authority
is recorded by role because no personal name was supplied in the approval
record.

**WHAT LAW CHANGES:** Add `KNOWLEDGE_REPAIR` as a distinct registered Content
Intent. It is limited to existing canonical Knowledge, Source and Evidence
owners, exact UUID/revision targets, and bounded `repair_plan` operations. It
does not create an Article, Media, Authority or new semantic identity and does
not change the meaning or admission rules of `KNOWLEDGE_DELTA`.

Repair remains one Capture-bound lifecycle. Each owner/operation is planned as
an idempotent node with canonical owner revision, dependency closure and
dependency revisions. Knowledge operations use the registered
`knowledge_delta` Governance family; Source/Evidence operations use
`source_evidence_reconciliation`. These family names do not authorize
relabeling the top-level Content Intent.

The existing single server signer remains the only packet issuer. A mutation
requires server-issued signed scope bound to Capture/request identity,
canonical owner IDs and revisions, dependency closure, content/dependency
fingerprints, registered operation family, capabilities, idempotency and
expiry, followed by Proposal → Human Approval → Eligibility → Controlled Apply
→ canonical read-back. Missing capability, packet/HMAC/expiry failure,
identity/dependency/revision drift, ambiguous repair identity, or retry
prohibition fails closed.

`KNOWLEDGE_REPAIR` forbids physical assets, subject inference and Capture retry.
`resume_mode=RETRY` cannot be used to reopen a terminal or authorization
failure, replay physical ingest or change the original request. A completed
replay is read-only; a governed continuation uses its own idempotency and
fingerprint binding.

**AFFECTED SUBSYSTEMS:** Constitution, Capture Content Intent routing, MCP
catalog/schema, Knowledge/Source/Evidence contracts, Governance staging scope,
canonical documentation snapshot, runtime contract tests and operator release
gates.

**COMPATIBILITY AND ROLLOUT:** Existing `KNOWLEDGE_DELTA` behavior, canonical
identities, revisions, provenance and public projections remain unchanged.
No migration, backfill, seed, merge, hard delete or automatic repair is
authorized by this record. Existing repair implementation is admitted only
through the exact registered Capture/Governance lifecycle.

**GOVERNANCE, TEST AND DEPLOYMENT:** Tests must prove mixed five-owner repair
composition, operation-family separation, provenance, dependency closure,
revision drift, capability binding, HMAC expiry, idempotency, retry
prohibition, failure atomicity and canonical read-back. Staging requires the
normal release gate and a fresh server-issued packet; production remains
fail-closed and Public completion remains blocked until all required obligations
are verified.

**DECISION OWNER / EFFECTIVE DATE:** Constitutional Owner, 2026-10-09.

### 20.0.2 Canonical submission entry point

Runtime phải expose đúng một entry point cho submission mới:
`nhk.capture.ingest`. Các direct mutation tools/Abilities không được trình bày
như luồng mặc định; chúng phải mang nhãn `internal_admin_only`, yêu cầu
`nhk_internal_content_operations` ngoài capability nghiệp vụ hiện có và fail
closed nếu được gọi từ bề mặt không đủ quyền. Lỗi phải giữ mã
`DIRECT_WRITE_BLOCKED` và hướng dẫn `USE_CANONICAL_CAPTURE_FLOW`.

Admin Workbench phải đưa Capture lên làm màn hình tạo mới duy nhất. Proposal,
relation, Media, Video, Knowledge và native Article controls chỉ nằm trong
workspace kỹ thuật/lifecycle có guard riêng. Không có adapter nào được dùng
để tạo mutation nửa vời rồi báo hoàn thành thay cho Capture.

### 20.1 Universal MCP post-ingest reconciliation law

Mọi dữ liệu đi qua MCP ingest, gồm Media, Video, Knowledge, Source, Evidence
và mọi Authority entity, đều phải chạy một bounded deep semantic reconciliation
sau ingest. Bounded nghĩa là dùng đúng runtime registry, endpoint/predicate
allow-list, canonical search limits, neighborhood/Graph traversal limits,
dependency closure, evidence lookup budget và Governance policy hiện hành;
không recursive crawl, không graph explosion và không suy đoán ngoài contract.

Trình tự bắt buộc, không được bỏ qua hoặc đổi chỗ, là:

    ingest
    → read-back
    → canonical search
    → neighborhood/Graph inspection
    → duplicate/reuse analysis
    → relation candidate discovery
    → evidence/provenance validation
    → apply mọi relation hợp lý đã registered và justified
    → final read-back

`apply mọi relation hợp lý` nghĩa là apply toàn bộ relation hữu ích **có căn
cứ**, khi target canonical đã resolve duy nhất, predicate/endpoint được đăng
ký, scope phù hợp, evidence/provenance đủ, revision/idempotency còn hợp lệ và
Governance cho phép. “Maximize relations” không có nghĩa maximize relation
count. Weak, speculative, duplicate, convenience-only, visual-similarity-only
hoặc unsupported Graph edge phải bị loại và giữ diagnostic/candidate nếu cần.

Canonical search phải tìm record có thể reuse trước khi tạo identity hoặc
claim mới. Neighborhood/Graph inspection phải kiểm tra direct relation, các
đường derived được contract cho phép, target readiness/public policy và các
relation lân cận có thể bị ảnh hưởng. Duplicate/reuse analysis áp dụng cho
identity, claim, source/evidence, Video, Media và representative candidate;
checksum, tên, URL hoặc prose lặp lại chỉ là tín hiệu, không phải bằng chứng
merge.

Với Knowledge hoặc user input, reconciliation phải xem xét các target đã đăng
ký gồm Brand, Model, Variant, Movement, Component, Classification, Media,
Source, Evidence và Knowledge liên quan. Với Media, phải chạy semantic
enrichment, representative-media reconciliation và reverse reconciliation của
`VisualSupportRequirement` theo §13.1.1 và
`VISUAL_SUPPORT_REQUIREMENT_CONTRACT.md`. Với Video,
Knowledge enrichment planning vẫn phải giữ scope/provenance và chỉ apply qua
Governance riêng; preview không phải canonical completion.

Một MCP operation không được báo `COMPLETE` chỉ vì ingest thành công. Chỉ được
`COMPLETE` khi canonical read-back, duplicate check, semantic research,
relation reconciliation, representative-media reconciliation (khi áp dụng),
final verification và các gate của owner đã pass. Ingest bị pending review,
partial, unavailable, conflict hoặc chỉ là attachment transport là outcome
trung gian, không phải `COMPLETE`.

## 21. Health, hydration và deployment

Một database hợp lệ không được xuất hiện như empty chỉ vì runtime dependency,
autoload, bootstrap hoặc query infrastructure lỗi.

Health phải phân biệt ít nhất:

1. STORAGE — database và migration readiness;
2. RUNTIME — Composer/autoload và mandatory runtime classes;
3. HYDRATION — row có thể thành domain object không mất dữ liệu;
4. APPLICATION — service/query composition;
5. REST/PUBLIC PROJECTION — endpoint và read model.

Row-data malformed có thể fail-closed với bounded reason và omit row. Error,
TypeError, missing class, autoload failure, database/infrastructure failure và
unexpected programming exception phải surface loudly; tuyệt đối không catch
rộng để báo empty success.

Release là một gói coherent gồm source code, composer.lock, installed runtime,
configuration contract, schema compatibility và bootstrap verification. Composer
dependency completeness là deployment invariant. Read-only preflight phải fail
trước traffic nếu dependency, bootstrap, migration state, Authority hydration hoặc
REST initialization không đạt. nhk_v3 chỉ được health/smoke/schema addition/
UP migration. Destructive integration chỉ được trên explicit allowlisted
isolated TEST RUNTIME identity qua TestDatabaseGuard:
`staging / nhk_v3_test / http://nhk-v3-test.local / nhk-v3`. Demo/staging
`staging / erourxcg_nhkv3 / https://demo.1945.vn / nhk-v3` is a separate
release/acceptance identity and is never eligible for PHPUnit, destructive
tests, DOWN, DROP, TRUNCATE or reset. Production and every unknown identity fail
closed.

## 22. Frontend UX law

Public experience là Vietnamese-first, editorial, dễ đọc và discovery-oriented.
Internal class name, registry key, UUID, stable key, Proposal, Authority và
Knowledge Claim không bắt buộc xuất hiện trong visitor copy.

- Normal H1: khoảng 30–36px mobile và 40–48px desktop; H2 24–32px.
- Body: 16–18px, line-height khoảng 1.6–1.75.
- Không dùng display heading quá lớn kiểu SaaS hoặc blanket weight 800/900.
- Typography, spacing, container, grid, image ratio, radius, color và shadow
  dùng token tập trung; template không tạo override ad hoc.
- Reading width khoảng 720–800px; discovery wide container có tối đa hai cột
  desktop và một cột màn hình nhỏ.
- Card có gap, aspect ratio, bounded text và một action rõ ràng.
- Semantic HTML, heading order, keyboard focus, touch-sized control, contrast,
  alt text có nghĩa, lazy loading below-fold và không overflow ngang là bắt buộc.
- Empty module bị ẩn; page zero-result dùng một empty state trung thực.
- Public label phải là tiếng Việt tự nhiên; code/database name giữ canonical
  technical name khi cần chính xác.

## 23. Empty, error và ambiguity law

Các trạng thái sau khác nhau và phải được biểu diễn khác nhau:

- empty dataset: query thành công, zero eligible result;
- unavailable: dependency/storage/module chưa sẵn sàng;
- invalid row: row bị bounded hydrator loại bỏ;
- identity conflict: nhiều identity/candidate không thể chọn duy nhất;
- relationship conflict: target, direction, cardinality hoặc revision conflict;
- infrastructure/programming failure: lỗi phải surface, không thành empty.

Ambiguous identity, alias, slug, parent, relation target hoặc evidence path luôn
fail-closed. Hệ thống trả candidate/diagnostic/proposal theo contract, không guess.

## 24. Conflict và gap taxonomy

Dùng reason code chính xác, không gom thành error chung:

- CONSTITUTION_CONFLICT: code, tài liệu, migration hoặc contract khác luật này;
- REGISTRY_GAP: luật cần type/endpoint/predicate/field/operation chưa đăng ký;
- CODE_GAP: registry có hoặc luật rõ nhưng code chưa thực hiện;
- DATA_COMPATIBILITY_GAP: data hợp lệ theo lịch sử nhưng chưa đủ contract mới;
- IDENTITY_CONFLICT: canonical identity, alias, slug hoặc stable key collision;
- RELATIONSHIP_CONFLICT: direction, endpoint, cardinality, revision hoặc target
  conflict;
- PUBLIC_IDENTITY_STORAGE_GAP: public slug/history chưa có durable contract;
- PUBLIC_ELIGIBILITY_FAILURE: public surfaces dùng policy khác nhau;
- SEMANTIC_GAP: domain concept chưa có owner/identity/contract hợp lệ.

Khi ghi CONSTITUTION_CONFLICT, phải nêu file/module/operation, điều khoản bị
vi phạm, registry/contract hiện hành, hành vi thực tế, rủi ro và architectural
decision cần có. Không tự sửa Hiến pháp để hợp thức hóa implementation.

### 24.1 Deterministic adversarial outcomes

Các trường hợp biên sau đây có kết quả kiến trúc cố định:

| Tình huống | Kết quả bắt buộc |
|---|---|
| Một Brand có nhiều Model; một Model có nhiều Variant | Hợp lệ nếu mỗi Model chỉ có một Brand parent và mỗi Variant chỉ có một Model parent; reverse collections là traversal |
| Một Movement được nhiều Brand dùng; một Music được nhiều Movement support | Hợp lệ; shared entity không có Brand owner ngầm và quan hệ MANY/MANY giữ nguyên scope |
| Variant cấu hình Music nhưng Specimen quan sát khác Music | Cả hai fact cùng tồn tại ở scope riêng; không promotion, overwrite hoặc suy ngược |
| Specimen có observation riêng | Giữ ở Specimen Observation với evidence; không biến thành Variant/Model/Brand fact |
| Knowledge Claim có Source nhưng Evidence không đủ | Không đủ điều kiện public/verified hoặc apply theo contract; giữ diagnostic/provenance gap, không nâng claim thành sự thật |
| Model thiếu, mơ hồ hoặc conflicting parent | Fail-closed với STRUCTURAL_PARENT_MISSING hoặc STRUCTURAL_PARENT_AMBIGUOUS; không đoán, không dùng payload shortcut làm Graph truth |
| Brand đổi tên hoặc public slug đổi | Giữ Canonical ID và Stable Key; rename không tự đổi slug; slug change là operation explicit, giữ Historic Slug và redirect một hop |
| Alias collision hoặc Historic Slug collision | Fail-closed với IDENTITY_CONFLICT; alias không được dùng như historic redirect |
| Merge/reassignment entity | High-impact semantic mutation; cần Governance, identity/Graph/provenance/redirect review và durable audit, không hard-delete hoặc tự merge |
| Một Specimen xuất hiện trong nhiều Product; Product biến mất | Hợp lệ theo thời gian; Product là listing/offer, Specimen vẫn giữ physical identity |
| Specific-object Product không có Specimen | Semantically incomplete/blocked; không tự tạo Specimen hoặc suy ra physical identity |
| Generic/pre-specimen Product không có Specimen | Chỉ hợp lệ khi Product contract hiện hành cho phép; Product vẫn không sở hữu physical identity |
| Product price/availability/title thay đổi | Commerce-only nếu không đổi semantic truth; không tạo, đổi hoặc xóa Specimen |
| Product copy mâu thuẫn Specimen evidence | Giữ nguyên Specimen; tạo diagnostic/proposal theo Governance, không silently overwrite |
| Product–Specimen link dùng field hoặc broad `about` chưa được chọn owner | REGISTRY_GAP/CODE_GAP; fail closed, không persist hoặc đồng bộ hai bản truth |
| Database hợp lệ nhưng runtime dependency thiếu | Health là RUNTIME/BOOTSTRAP failure; surface failure, không trả empty semantic data |
| Homepage và hub cho membership khác nhau | PUBLIC_ELIGIBILITY_FAILURE; dùng cùng policy, identity, route và blocker/warning, không sửa bằng template |
| Derived Music xuất hiện trên Brand page | Chỉ được hiển thị như DERIVED với relation path; không tạo Brand→Music shortcut |
| Shortcut trùng với derived path | Không persist shortcut; giữ một direct path và giải thích derived traversal |
| Legacy V2 field không có V3 contract | REGISTRY_GAP hoặc DATA_COMPATIBILITY_GAP; không phát minh type/field/relation và không migrate tự động |
| Generic WordPress Post publish | Hợp lệ độc lập ở Post boundary; không được báo là V3 knowledge Article hoàn tất nếu thiếu Article Ingest contract |
| Semantic MCP/Admin mutation | Chỉ Proposal → Human Approval → Eligibility → Controlled Apply → repository → audit; bypass là CONSTITUTION_CONFLICT |
| Public promotional claim khẳng định dẫn đầu/độc bản/tuyệt đối nhưng thiếu legally valid supporting evidence | Không publish claim đó; phải evidence-bind đúng scope, rewrite thực sự hẹp hơn hoặc block human review. Đổi synonym nhưng giữ nguyên meaning không làm claim hợp lệ |
| Claim evidence chỉ support một Specimen/category/period nhưng public copy mở rộng ra Variant/Brand/market/all-time | Scope violation; giữ evidence ở scope thật, không publish claim mở rộng |
| Compliance/legal-policy dependency unavailable | Surface unavailable/review-required state; không coi là compliance pass |

## 25. Change control

### 25.1 Tạo hiện vật qua WordPress Admin — 2026-12-06

**WHY:** Chủ sở hữu duyệt việc thêm hiện vật từ Admin theo mô hình lưu trữ
đang dùng cho Odo 24.

**WHAT LAW CHANGES:** Production được phép tiếp nhận yêu cầu tạo đúng một
Specimen từ WordPress Admin thông qua Capture, khi đường vận hành này đã qua
nghiệm thu và được bật riêng. Quyền dành cho người vận hành được cấp phép.
Capture phải kiểm tra trùng trước khi tạo và đưa kế hoạch chính xác vào
Governance để duyệt, kiểm điều kiện, áp dụng và đọc lại. Quy tắc chặn
`PROJECT_BUILD` trên production vẫn có hiệu lực.

**AFFECTED SUBSYSTEMS:** Admin Workbench, Capture, Authority, Governance,
Media và trang chi tiết hiện vật. Ảnh hoặc video được tiếp nhận qua các owner
và quyền hiện hành của chúng.

**COMPATIBILITY AND DATA:** Specimen vẫn lưu trong Authority của WordPress,
hiển thị bằng mẫu `/hien-vat/` chung. Không tạo Page, Post, Product hoặc bản
ghi thay thế ngầm. Không đổi schema, dữ liệu hiện hữu hoặc URL hiện hữu.

**GOVERNANCE, TEST AND DEPLOYMENT:** Kiểm thử từ Admin qua Capture đến khi
đọc lại được Specimen và URL; chứng minh quyền thiếu, hồ sơ trùng, kế hoạch
cũ và yêu cầu ngoài phạm vi đều bị chặn. Gửi lại cùng yêu cầu phải dùng lại
kết quả. Bản sửa luật không tự bật quyền ghi trên máy chủ.

**DECISION OWNER / EFFECTIVE DATE:** Chủ sở hữu NHK V3, 2026-12-06.

### 25.2 Biên tập Dictionary trên Production — 2026-12-06

**WHY:** Người biên tập cần ghi nhận thuật ngữ từ Human/Chat và làm giàu lớp
từ vựng mà không phải kích hoạt quyền xây dựng hệ thống `PROJECT_BUILD`, tạo
Article/Knowledge giả, hoặc biến một từ thành sự thật semantic.

**WHAT LAW CHANGES:** Production được phép tiếp nhận lệnh biên tập Dictionary
lexical qua đúng một Capture với `purpose=EDITORIAL`, `intent=KNOWLEDGE_DELTA`
và `dictionary_owner_plan` typed, khi runtime bật riêng
`NHK_DICTIONARY_EDITORIAL_ENABLED` và actor có `nhk_curate_dictionary`.
Admission phải kiểm tra toàn bộ gói trước khi tạo Capture/Candidate/Mention;
không chấp nhận Authority intent, Graph relation, Article, Media, Video,
publication hoặc continuation trong gói này. Các lệnh từ vựng dạng text tự do
trên Production phải được chuyển thành gói typed đã kiểm tra trước khi ghi.

**OWNER AND LIFECYCLE:** Dictionary chỉ sở hữu Candidate, Mention, Entry,
Form, Sense và định nghĩa từ vựng. Search first, exact resolution, reuse,
pre-create duplicate check, per-item idempotency, revision/CAS, provenance,
audit, duplicate recheck và canonical read-back là điều kiện bắt buộc.
Candidate và draft không công khai. Duyệt/xuất bản là quyền và chặng riêng;
không suy ra từ quyền biên tập. Association tới Authority, Knowledge, Article,
Media hoặc Video phải qua owner/operation đã đăng ký, không qua writer phụ.
Batch là tập các Capture độc lập để một mục lỗi không mất các mục hợp lệ.

**BOUNDARIES:** `PROJECT_BUILD` vẫn bị cấm trên Production. Amendment này
không mở Authority semantic mutation, writer WordPress chung, SQL trực tiếp,
Governance bypass, hard delete hoặc quyền quản trị toàn hệ thống. Direct
Dictionary writer vẫn internal/admin. Không có migration/backfill tự động.

**GOVERNANCE, TEST AND DEPLOYMENT:** Quyền này mặc định tắt. Test phải chứng
minh phạm vi gói, thiếu quyền, replay, CAS, duplicate/ambiguity, private/public
separation và read-back. TEST acceptance, release report, phê duyệt cutover
cuối cùng và Production acceptance bounded là các gate riêng. Amendment này
không tự cấp quyền triển khai hay ghi dữ liệu Production.

**DECISION OWNER / EFFECTIVE DATE:** Chủ sở hữu NHK V3, 2026-12-06.

Hiến pháp chỉ được thay đổi bằng explicit architectural review. Mỗi amendment
phải ghi:

- WHY — lý do và evidence;
- WHAT LAW CHANGES — điều khoản cũ/mới;
- subsystem bị ảnh hưởng;
- compatibility và public projection impact;
- data/migration impact;
- Governance, test và deployment implications;
- decision owner và ngày hiệu lực.

Spec, plan, audit và implementation checkpoint không được tự trở thành
constitutional amendment. Không một data fixture, V2 behavior, UI request hoặc
runtime convenience nào tự sửa luật.

## 26. Acceptance invariants bắt buộc

### 26.1 Semantic rekey và Media file isolation

`SEMANTIC REKEY != MEDIA FILE RENAME`. A semantic stable-key operation such as
`nhk:*:o-do...` → `nhk:*:odo...` must not implicitly mutate
`_wp_attached_file`, `_wp_attachment_metadata`, physical upload filenames,
derivative filenames or inline editorial URLs. A separately authorized
basename normalization is an atomic Media operation with preflight,
filesystem/metadata and derivative inventory, collision detection, HTTP
read-back, checksum verification and fail-closed rollback.

The DB↔filesystem audit classifications are `OK`, `DB_CANONICAL_FS_LEGACY`,
`DB_LEGACY_FS_CANONICAL`, `BOTH_IDENTICAL`, `BOTH_DIFFERENT`,
`MISSING_ORIGINAL`, `MISSING_DERIVATIVE`, `METADATA_MISMATCH`,
`ORPHAN_ATTACHMENT` and `ORPHAN_FILE`. Both-different fails closed/manual
review, and serialized WordPress metadata is never changed by blanket SQL
replacement.

Normative body của Hiến pháp kết thúc bằng các invariant có thể chuyển thành
machine test:

1. Có đúng một canonical Brand parent active cho mỗi Model.
2. Có đúng một canonical Model parent active cho mỗi Variant.
3. Không có Variant → Brand structural shortcut được persist.
4. Movement, Music, Component và Classification không cần Brand parent.
5. Không automatic promotion từ Specimen observation lên Variant/Model.
6. Không infer Music từ rod/hammer count, Brand, case style hoặc visual similarity.
7. Direct và Derived luôn phân biệt được; Derived có path giải thích được.
8. Unknown predicate/type/endpoint/field/operation fail-closed.
9. Ambiguous identity/slug/alias/parent/target fail-closed.
10. Stable key và UUID không xuất hiện trong canonical public URL.
11. Một Public Eligibility Policy underlying dùng cho hub/detail/search/REST/card/
    SEO/sitemap/preview.
12. Public eligible entity có membership, URL, detail và REST/search nhất quán.
13. Infrastructure/programming failure không bị đổi thành empty success.
14. Semantic writes luôn qua Governance và Controlled Apply.
15. Generic WordPress editorial publication remains independent from semantic
apply. A V3 knowledge Article workflow may report completion only after the
approved coordinated Article Ingest Contract has satisfied all required
editorial, semantic and verification stages.
16. Technical legacy routes không phải canonical và redirect tối đa một hop.
17. Media, MediaAsset và MediaUsage không bị gộp identity/persistence.
18. Product không trở thành Specimen identity.
19. Specimen không trở thành Product listing identity.
20. Một Specimen có thể có 0..N Product theo thời gian; một Product có tối đa
    một Specimen.
21. Specific-object Product không có đúng một Specimen là semantically
    incomplete/blocked; Product generic/pre-specimen chỉ được phép nếu contract
    hiện hành cho phép.
22. Product commerce update không tạo, xóa hoặc thay thế Specimen identity.
23. Product copy không tự promote thành Knowledge, Source/Evidence hoặc
    semantic relation.
24. Specimen condition/technical/provenance truth không bị Product copy
    silently overwrite.
25. Product–Specimen relationship persistence không được implicit; thiếu
    relation contract phải fail closed với gap/diagnostic.
26. Mọi canonical entity/Graph endpoint đã đăng ký có thể là điểm bắt đầu của
    Semantic Graph navigation.
27. Related content phải bắt nguồn từ governed Graph relationship; taxonomy,
    post meta, hard-coded ID và raw semantic SQL không thay thế Graph.
28. Derived related content chỉ được traverse tối đa hai governed hops.
29. Derived result phải giữ trạng thái derived và không được persist thành
    fake direct Authority edge chỉ vì presentation.
30. Direct relation luôn thắng derived relation tương đương sau deduplication.
31. Frontend projection không được mutate semantic truth hoặc ghi UI concern
    vào Authority/Graph.
32. Mọi derived result phải explainable bằng traversal path và predicate của
    từng hop.
33. Traversal phải tôn trọng directionality, inverse/traversal policy và
    allow-list của registry; chiều ngược không được suy đoán.
34. Relation filtering phải hoàn tất trước latest/featured/editorial ranking
    và trước limit/pagination của projection.
35. Related query phải bounded, chống cycle/graph explosion, deduplicate theo
    canonical identity và phân biệt honest empty với unavailable/error.
36. Public projection phải chuẩn hóa các brand alias đã được xác nhận về đúng
    display spelling duy nhất; policy này chỉ áp dụng ở presentation boundary,
    không sửa `wp_posts`, semantic record, alias, source/evidence hay legacy body.
37. Constitution này là nguồn normative duy nhất.
38. Media, MediaAsset và MediaUsage giữ identity/persistence riêng biệt.
39. Batch context không phải semantic entity và không tạo Graph truth.
40. Mọi new WordPress Post có đúng một FEATURED_PRIMARY và một INLINE_PRIMARY.
41. Hai mandatory Article slot chỉ được dùng chung một real Media trong
    narrow single-real-image IMAGE_ARTICLE exception.
42. Thiếu real Media dùng placeholder và phát incomplete diagnostic.
43. Placeholder không phải Evidence, Graph truth, sitemap member hoặc preferred structured-data image.
44. Suitable existing Media được reuse trước khi tạo semantic Media mới.
45. Public MediaAsset filename được normalize trước persistence; public URL ổn định sau khi thiết lập.
46. Derivative không tạo semantic Media identity mới.
47. Keyword Group không phải Knowledge, Graph, Classification, Authority hoặc `meta keywords`.
48. Contextual alt/caption thuộc MediaUsage và có thể khác nhau theo usage.
49. MediaUsage không tự tạo `depicts` hoặc semantic relation.
50. Recognition/OCR/image matching chỉ là Evidence candidate cho tới Governance apply.
51. Product và Specimen dùng chung Media qua MediaUsage nhưng Product không sở hữu physical truth.
52. WordPress native Post vẫn sở hữu featured/content selection và editorial ordering.
53. Admin, MCP, Article Ingest, bulk, Product và Specimen dùng chung canonical Media write boundary.
54. Không có parallel semantic Media write bypass.
55. Article media reconciliation idempotent và không để mandatory usage absent.
56. Structured data/image sitemap chỉ chọn real public Media theo cùng preferred-image policy.
57. Legacy Media/Post audit chỉ read-only; không tự repair, rename, infer hoặc backfill.
58. Public promotional/commercial claim được đánh giá theo meaning, không chỉ keyword.
59. Objective promotional claim không được mạnh hơn canonical fact/evidence và scope thực tế hỗ trợ.
60. Leadership, uniqueness hoặc absolute-superiority claim không được public nếu thiếu legally valid supporting evidence đáp ứng policy pháp lý hiện hành.
61. Rewrite compliance phải thay đổi unsupported meaning; synonym/euphemism/creative spelling không phải bypass.
62. Một claim có cùng meaning phải nhận cùng compliance result trên Article, Product, Media/image text, Video, SEO/meta/Open Graph và các public projection khác.
63. Generated copy, Product listing text, source-platform marketing copy hoặc AI confidence không tự trở thành Evidence.
64. Compliance/legal-policy dependency failure không được biến thành compliance pass; phải fail closed hoặc human review theo contract.
65. Publication gate luôn chạy đầy đủ trước classification; không failed rule nào bị silently suppressed.
66. Publication chỉ có đúng ba practical outcomes: `PASS`, `OWNER_REVIEW_REQUIRED` và `SYSTEM_BLOCKED`, với precedence system-blocked rồi owner-review rồi pass.
67. `PASS` không cần second confirmation; `OWNER_REVIEW_REQUIRED` cần explicit authenticated owner approval; `SYSTEM_BLOCKED` không thể override.
68. Owner approval không đổi failed diagnostic thành PASS, không suppress diagnostic, không fabricate Evidence/Knowledge và không bypass Semantic Governance.
69. Owner approval bind exact WordPress Post, editorial state token, blocker fingerprint và policy version; đổi một trong các giá trị đó hoặc quá 30 phút đều invalidate approval.
70. Owner/principal identity đến từ authenticated application/MCP principal; chat turn/conversation chỉ là provenance bổ sung.
71. Mọi publication diagnostic có registry entry deterministic gồm code, classification, owner message, remediation hint và policy version; unknown/malformed/incompatible diagnostic fail closed.
72. Mọi Owner publication decision được ghi append-only trong dedicated durable repository với gate snapshot, overridden codes, principal/provenance, expiry, publish attempt, read-back và final outcome.
73. Publication exception flow phải verify native WordPress read-back trước khi báo success/public URL; uncertain transition không được fake success hoặc blind retry.
74. Retry/idempotency không được duplicate Owner decision hoặc native publication side effect; semantic Governance behavior không bị thay đổi.
75. Multipart/file Media ingest đi qua governed Media V3 boundary và create-or-resolve đúng một canonical Media identity.
76. Source-original và mọi derivative cùng thuộc một Media; derivative không xóa source-original và không tạo Media identity mới.
77. Representative, evidence và technical-detail intent là các role phân biệt; evidence/technical detail không tự động thay representative.
78. Representative candidate selection là deterministic và không dùng upload recency làm precedence.
79. Explicit canonical UUID được resolve trước stable key rồi exact canonical name/alias; ambiguity fail closed.
80. Generic Article preflight không special-case WordPress Post ID; concrete IDs chỉ được dùng trong test fixtures.
81. Mọi MCP ingest phải chạy bounded post-ingest semantic reconciliation theo đúng thứ tự ingest → read-back → canonical search → neighborhood/Graph inspection → duplicate/reuse analysis → relation candidate discovery → evidence/provenance validation → apply mọi relation hữu ích có căn cứ → final read-back.
82. “Maximize relations” chỉ là maximize justified useful relations; weak/speculative/convenience-only edges không được tạo.
83. MCP ingest không được báo `COMPLETE` nếu chỉ ingest thành công; completion cần canonical read-back, duplicate check, semantic research, relation reconciliation, representative-media reconciliation khi áp dụng và final verification.
84. Media ingest phải semantic-enrich; một Media có thể có nhiều usage/relation tới nhiều node khi từng quan hệ được chứng minh hợp lý.
85. Sau Media ingest, node trực tiếp liên quan thiếu representative image phải được representative-reconcile; visual feature thiếu technical/contextual support phải được reconcile qua VisualSupportRequirement ledger riêng.
86. Representative là `BEST CURRENTLY AVAILABLE`, không immutable; ảnh phù hợp hơn có thể promote và ảnh cũ có thể demote nếu còn phù hợp, không xóa Media hoặc provenance.
87. Representative selection ưu tiên exact subject specificity → visual coverage → technical relevance → image quality/resolution → provenance confidence → current representative quality; Variant image không lấp Brand/Model rộng hơn nếu thiếu representative relevance.
88. Knowledge và user input phải relation-reconcile với các target canonical liên quan đã registered, gồm Authority types, Media, Source, Evidence và Knowledge.
89. Provenance source class phải được giữ rõ: `OBSERVED_FROM_MEDIA`, `EXPLICIT_USER_KNOWLEDGE`, `CATALOG_SUPPORTED`, `EXTERNAL_RESEARCH`, `SYSTEM_INFERENCE`.
90. User statement và image observation không được nâng thành universal fact nếu evidence không hỗ trợ đúng subject và scope.
91. Mọi new submission chỉ có một canonical entry point là Editorial Capture; direct writer không phải đường vận hành mặc định.
92. Text-only, image, multi-image, Video và knowledge-only input đều phải đi qua cùng Capture orchestration boundary.
93. Direct Media/Video/Knowledge/Source/Evidence/Article/Graph/publication mutation chỉ được internal/admin với capability guard riêng hoặc bị block fail-closed.
94. Direct mutation bị block phải trả `DIRECT_WRITE_BLOCKED` và `USE_CANONICAL_CAPTURE_FLOW`, không tạo partial semantic/editorial side effect.
95. Một submission mới tạo đúng một Capture; chỉ `IMAGE_ARTICLE` và `TEXT_ARTICLE` tạo native Article draft, còn `VIDEO`, `KNOWLEDGE_DELTA`, `KNOWLEDGE_REPAIR` và `MEDIA_ENRICHMENT` không tạo Article nếu không có explicit Article intent; physical Media/Video identities vẫn do owner riêng sở hữu.
96. Publication là chặng cuối của Capture; direct publish không phải entry point cho submission mới.
97. Một visually explainable semantic feature có requirement exact, và requirement thiếu ảnh được giữ durable ở `MISSING` hoặc `REVIEW_REQUIRED`.
98. Feature-level technical/contextual visual support không bị đồng nhất với node-level representative image.
99. Canonical Media read-back chạy bounded reverse lookup để có thể resolve requirement cũ; query không scan toàn database.
100. Visual support không tự tạo Claim, Source/Evidence hoặc Graph edge, và không broaden specimen observation lên scope cha.
101. Một Media identity có thể được reuse cho nhiều requirement/consumer hợp lệ qua MediaUsage; replay không duplicate requirement/usage.
102. Semantic `RESOLVED` không đồng nghĩa public displayed; public projection chỉ chọn public-safe derivative và fail closed với missing/private/review/placeholder/ineligible.
103. Projection dependency/revision của visual binding được invalidated/rebuilt khi binding thay đổi; Article body không trở thành semantic store.

---

# Appendix A — CONSTITUTIONAL DECISION REGISTER

Appendix này là một phần của cùng file và ghi quyết định cuối cùng; các file
khác không được dùng như decision authority song song.

| Decision | Rationale | Consequence |
|---|---|---|
| Structure first / relationships first / data later | Sai cấu trúc và quan hệ gây duplicate identity, không thể sửa an toàn bằng population | Chốt registry, cardinality và scope trước mọi data operation |
| Authority owns canonical entities | Cần một owner duy nhất cho identity/lifecycle | UI, Post, Graph và MCP không được làm entity owner thứ hai |
| Brand backbone | Model/Variant cần lineage rõ nhưng shared domains không phải Brand asset | Model→Brand và Variant→Model là structural direct edges; Variant→Brand derived |
| Child→parent storage | Một hướng canonical tránh reverse duplication | Query incoming để điều hướng; không lưu reverse edges |
| Direct vs Derived | Presence trong projection không đồng nghĩa ownership | Read models trả origin/path; không materialize shortcut |
| Semantic relationship navigation | Mọi canonical endpoint là điểm vào của mạng tri thức, nhưng Graph truth và presentation có boundary khác nhau | Related query dùng Graph governed, tối đa 2 hop, direct thắng derived, path phải giải thích được và không tạo fake edge |
| Music has three scopes | Capability, configuration và physical observation là ba sự thật khác nhau | Không promotion hoặc infer từ count/visual/Brand |
| Specimen is physical identity | Một object có nhiều observation/listing theo thời gian | Product không thay thế Specimen |
| Product is offer identity | Commerce context thay đổi và relist được | Product–Specimen chỉ dùng khi contract chọn owner/semantics rõ |
| Product/Specimen cardinality | Tách durable physical identity khỏi commerce lifecycle mutable | Specimen 1 → 0..N Product theo thời gian; Product → 0..1 Specimen; relist không duplicate Specimen |
| Product semantic completeness | Specific-object listing cần một physical subject xác định; generic/pre-specimen listing không được giả physical identity | Product cụ thể không có đúng một Specimen bị block/incomplete; Product generic chỉ được phép khi contract hiện hành cho phép |
| Product commercial claims | Listing copy không phải canonical fact | Không tự promote Product copy thành Knowledge, Source/Evidence hoặc Graph relation; promotion qua evidence và Governance |
| Media distinctions | Semantic meaning, binary và placement có lifecycle khác nhau | Media/Asset/Usage tách persistence; checksum không merge |
| Canonical Media Ingest boundary | Every intake channel must enforce the same Media policy and diagnostics | Admin, MCP, Article Ingest, bulk, Product and Specimen adapters delegate to one application boundary; no parallel semantic write path |
| Article media invariant | New editorial Posts need honest visual completeness from creation | Exactly one FEATURED_PRIMARY and one INLINE_PRIMARY; one eligible real Media may fill both only for single-real-image IMAGE_ARTICLE, otherwise normal multi-image rules apply; placeholders remain incomplete |
| Reuse before duplicate | Existing semantic Media should survive context reuse without identity multiplication | Match editorial evidence before creating Media; checksum is only a duplicate candidate |
| Contextual image SEO | Alt/caption and SEO intent vary by page context | Blueprint and contextual metadata live at MediaUsage scope; keyword groups never become semantic truth or meta keywords |
| Placeholder semantics | Editorial creation must remain available without fabricating SEO or evidence completeness | Placeholder is reusable system Media, excluded from sitemap/structured-data preference and always diagnostic |
| Stable asset filename/URL | Semantic naming changes must not break public asset delivery | Normalize before public persistence; derivatives remain under the same Media; established public URLs do not move for SEO/name changes |
| Media detail/view vocabulary | Image view classifications support review without becoming entities | One controlled registry; detail types such as SERIAL or MOVEMENT_FRONT are metadata/candidate signals only |
| Batch is workflow context | Bulk intake needs traceability without creating semantic relations | Batch stores workflow metadata and suggestions; each Media is independently reviewable and no edge is inferred |
| Knowledge vs Post | Claim atomic khác narrative editorial body | Post giữ body/URL; Knowledge giữ claim; Graph chỉ liên hệ |
| Coordinated Article Ingest | V3 knowledge Article completion crosses editorial and semantic boundaries | Approved operation-level contract: semantic preflight → WordPress draft → governed semantic apply → read-back → WordPress publish; no Article entity/body/endpoint |
| No Article semantic entity | Article is an editorial workflow, not a canonical semantic owner | Reuse registered Authority, Knowledge, Source/Evidence and Graph records; do not invent Article/FAQ types |
| Public identity distinctions | Rename không được thay semantic identity hoặc URL ngoài ý muốn | Slug durable, history và redirect là governed contract |
| Vietnamese hubs | Public IA dành cho người đọc, không leak registry | Technical roots chỉ là compatibility inputs |
| Eligibility parity | Một entity không được có membership khác nhau giữa surface | Một underlying policy và blocker/warning rõ ràng |
| Governance | Semantic mutation cần approval, revision, idempotency và audit | Controlled Apply là write boundary; Post publish vẫn độc lập |
| Product/Specimen boundary | Physical object identity và commercial offer identity có lifecycle/cardinality khác nhau | Specimen 1 → 0..N Product; Product → 0..1 Specimen; no implicit physical identity, claim promotion or repair |
| Public claim & advertising compliance | Promotional wording can create unsupported legal/objective claims even when semantic records are otherwise correct | Meaning-based cross-channel publication gate; objective claims stay within evidence scope; leadership/uniqueness/absolute claims require valid support; unsupported meaning is rewritten narrowly or blocked |
| Owner publication override | Eligible publication-quality incompleteness must be distinguishable from unsafe identity, security and execution failure | Exactly `PASS`, `OWNER_REVIEW_REQUIRED` and `SYSTEM_BLOCKED`; explicit authenticated owner approval may accept only eligible failures, bound to Post/state/policy/blocker fingerprint for 30 minutes, with append-only decision audit and mandatory WordPress read-back |
| Universal MCP post-ingest reconciliation | Ingest success alone cannot prove identity reuse, semantic neighborhood, justified relations, provenance or representative suitability | Every MCP ingest follows the bounded nine-stage reconciliation sequence; completion requires final verification; relation maximization is justified-useful, not edge-count maximization |
| Deployment health | Runtime failure không được bị che thành empty data | Preflight, layered health và dependency completeness là release gate |

# Appendix B — CURRENT IMPLEMENTATION STATUS (NON-NORMATIVE STATUS SNAPSHOT)

Snapshot này là evidence tại 2026-09-02. Nó không sửa hoặc hạ bất kỳ luật nào
ở trên. Khi runtime thay đổi, cập nhật snapshot và evidence; nếu luật thay đổi,
phải dùng Change Control.

| Law / concern | Current status | Classification | Evidence |
|---|---|---|---|
| Authority type registry | Chín type brand, model, variant, movement, music, component, classification, specimen, product đã load qua CanonicalEntityTypeCatalog | COMPLIANT | public/wp-content/plugins/nhk-core/src/Domain/Authority/CanonicalEntityTypeCatalog.php |
| Graph endpoint registry | Full boot đăng ký wp_post, chín Authority type, media, video, knowledge, source, evidence — 15 endpoint types | COMPLIANT | CoreEndpointResolverRegistrar.php; MCP_V3_CONTENT_OPERATIONS.md |
| Graph predicates | Runtime hiện có about, depicts và sáu predicate kỹ thuật: model_of, variant_of, uses_movement, supports_music, configured_with_music, observed_playing_music | COMPLIANT vocabulary; DATA GAP physical rows | PredicateRegistry.php; Brand relationship evidence; không có physical backfill trong checkpoint này |
| Semantic relationship navigation | Canonical endpoints may be navigation entry points; direct/derived, path, ranking, projection và bounded traversal law đã được phê duyệt | PARTIAL / CODE_GAP; directionality and traversal policy gaps remain | RELATED_SEMANTIC_PROJECTION_CONTRACT.md; RelatedContentQuery.php; BrandAggregationQuery.php |
| Brand structural storage | Registry/cardinality đã có; payload brand_uuid/model_uuid vẫn được PublicRouteResolver dùng; physical structural rows chưa được backfill | CODE_GAP, CONSTITUTION_CONFLICT nếu payload bị coi là canonical, DATA_COMPATIBILITY_GAP cho rows | PublicRouteResolver.php, StructuralContextQuery.php, BRAND_BACKBONE_STRUCTURAL_CONTRACT_EVIDENCE_2026-09-02.md |
| Direct/derived Brand aggregation | Read-only Brand aggregation trả DIRECT/DERIVED và path; không tạo shortcut edge | IMPLEMENTED | BrandAggregationQuery.php; current execution state |
| Public identity | Slug vẫn derive từ canonical_name lúc đọc; chưa có persisted public-slug/history contract | PUBLIC_IDENTITY_STORAGE_GAP, CODE_GAP | PublicIdentityContract.php, PublicRouteResolver.php, V3_PUBLIC_ENTITY_IDENTITY_MATRIX.md |
| Public eligibility | Production composition wires PublicEntityCollectionQuery into home, search, entity routes và REST; legacy/fallback query branches vẫn tồn tại và cần convergence proof | CODE_GAP / PUBLIC_ELIGIBILITY_FAILURE candidate | Plugin.php, PublicEntityCollectionQuery.php, EntityPageQuery.php, EntityApi.php |
| Transitional parent handling | Clear active payload parent can remain eligible with DATA_COMPATIBILITY_GAP; missing/conflicting parent blocks; no edge mutation | PARTIAL but contract-visible | PublicEntityEligibilityPolicy.php, StructuralContextQuery.php |
| Technical public routes | Vietnamese hubs/detail routes and one-hop archive redirects are implemented in code; live stored-menu and some runtime evidence remain gated | PARTIAL runtime evidence | PublicEntityRoutes.php, V3_PUBLIC_HUB_MATRIX.md, V3_MENU_ROUTE_AUDIT_2026-09-02.md |
| Knowledge/Source/Evidence | Separate domain records, active/public reader-safe gates, governed ingest and evidence chain exist; final public provenance policy remains open | IMPLEMENTED with publication gate | KnowledgeClaim.php, Source.php, Evidence.php, MCP_V3_CONTENT_OPERATIONS.md |
| Media/Asset/Usage | Separate domain/persistence objects, contextual usage SEO, guarded delivery, Article slots, placeholders and Blueprint storage are implemented; byte upload and final publication policy remain limited/open | IMPLEMENTED with policy gap | Media.php, MediaAsset.php, MediaUsage.php, MediaUsageRoleRegistry.php, ArticleMediaCoordinator.php, PublicMediaAssetDelivery.php |
| Video | Validated YouTube external-reference identity, canonical watch URL and optional thumbnail reference; no local MP4 behavior | IMPLEMENTED for current contract | Video.php, VideoService.php, MCP_V3_CONTENT_OPERATIONS.md |
| Product/Specimen ownership | Human-approved law separates physical identity and commerce identity; lifecycle, cardinality, completeness, condition and claim boundaries are explicit | PARTIAL / REGISTRY_GAP | This amendment; Product/Specimen tests; no dedicated approved Product–Specimen relation mechanism yet; existing `specimen_uuid`/broad `about` path is not canonical |
| Public claim & advertising compliance | Constitution and shared contract approved; READ_FIRST, Article Ingest and Video SEO documentation point to the same cross-channel policy; automated claim classification/evidence/legal-policy enforcement across all surfaces is not yet runtime-proven | CODE_GAP / HUMAN_REVIEW_REQUIRED | PUBLIC_CLAIM_ADVERTISING_COMPLIANCE_CONTRACT.md; ARTICLE_INGEST_CONTRACT.md; VIDEO_SEO_PROJECTION_CONTRACT.md; READ_FIRST.md |
| Album | No Authority type, endpoint, predicate, repository, service or public contract | SEMANTIC_GAP | MCP content-operations audit |
| WordPress Post boundary | Native Post remains editorial title/body/author/date/category/URL truth; no Article Authority body path is approved | COMPLIANT | 01_EDITORIAL_CONTENT_BOUNDARY.md historical evidence; Plugin.php and public route contracts |
| Article Ingest boundary | Constitutionally approved operation-level workflow; reconcile coordinator, receipt diagnostics and MCP preflight/ingest media policy are implemented, while create/update cross-boundary idempotency, WordPress revision binding and final outcome contract remain open | PARTIAL / CODE_GAP | ArticleIngestCoordinator.php, ArticleMediaCoordinator.php, ArticleOperationReceipt.php, MCP_V3_CONTENT_OPERATIONS.md |
| Universal MCP post-ingest reconciliation | Constitutional sequence and completion gate approved; per-domain runtime orchestration, relation candidate coverage, representative promotion/demotion and final completion evidence remain to be verified | CODE_GAP / RUNTIME-GATED | Constitution §20.1; MCP_V3_CONTENT_OPERATIONS.md; current domain contracts |
| Governance | Proposal binding, approval, eligibility, Controlled Apply, capability checks, revision, idempotency and durable audit are implemented for current operations | COMPLIANT for registered operations | ControlledApplyService.php, ProposalEligibilityService.php, MCP catalog |
| MCP catalog | Exactly 36 tools; governed writes remain capability-gated; the registered read and mutation abilities are exposed on supported WordPress versions | IMPLEMENTED for current catalog | McpToolCatalog.php, McpAbilityRegistration.php, MCP_V3_CONTENT_OPERATIONS.md |
| Hydration/health | Bounded malformed-row omission and layered health/preflight exist; runtime/DB evidence varies by environment | IMPLEMENTED with environment gates | AuthorityRowHydrator.php, HealthCheck.php, tools/deployment-preflight.php |
| Deployment | Root Composer lock/autoload and read-only preflight are release requirements; staging/server verification remains externally gated | PARTIAL evidence | P0_DEPLOYMENT_PREFLIGHT.md, V3_EXECUTION_STATE.md |
| Frontend law | Vietnamese-first theme tokens, responsive/accessibility/SEO constraints and route/read-model boundaries are implemented or contract-tested; visual/runtime gates remain recorded | IMPLEMENTED with open QA gates | V3_FRONTEND_DESIGN_CONTRACT.md, frontend route evidence |

Known current counts and environment results are maintained in
docs/architecture/V3_EXECUTION_STATE.md; that file is non-normative evidence
and must not redefine this snapshot's law.

# Appendix C — V2 RETIREMENT NOTES (NON-NORMATIVE)

V2 material was inspected read-only as historical/domain evidence. It has no
normative authority and is not a runtime dependency of this Constitution.

| Concept found in historical material | V3 disposition | Reason |
|---|---|---|
| Stable/canonical identity separation, revision, expected revision, idempotency, approval binding, audit actor, source provenance, typed relation validation, reverse query, pagination | RETAIN as V3 law | These are expressed here using V3 owners and registries |
| Media semantic identity separate from attachment/binary/usage | RETAIN as V3 law | Prevents binary dedupe from becoming semantic merge |
| Video external reference without implicit local MP4 | RETAIN as V3 law | Matches current external-reference contract |
| Article Authority body and Article→Projection→Post pipeline | RETIRE / SUPERSEDE | WordPress native Post owns editorial body and URL |
| Fragmented relation stores, module-specific relation registries and reverse-edge duplication | RETIRE / SUPERSEDE | Graph is the single relation system |
| Closed enum used as type authority, legacy God service and compatibility write path | RETIRE / REWRITE | Runtime registry, bounded services and Governance are authoritative |
| Legacy merge/cleanup/purge and automatic semantic backfill | RETIRE | Identity and relationship changes require explicit governed decisions |
| V2 route/branding/markup as implementation authority | RETIRE | Historical behavior may inform evidence; it cannot define V3 law |
| Legacy article-body import/parse/population | OUT OF SCOPE | Constitution forbids it in the current scope |

The active repository may retain clearly labeled V2 read-only inventories,
parity matrices, migration ledgers and audit evidence where they are required to
explain current status. They are subordinate evidence only. No engineer may
interpret their historical requirement language as permission to override this
Constitution.
