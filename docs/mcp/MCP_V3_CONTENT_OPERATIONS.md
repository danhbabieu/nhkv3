# MCP V3 CONTENT OPERATIONS

> **NON-NORMATIVE.** This is a runtime contract audit. If it conflicts with
> `docs/constitution/NHK_V3_CONSTITUTION.md`, the Constitution controls.

Status: runtime audit and contract-safe implementation checkpoint, 2026-09-09.

Governed Source/Knowledge/Evidence/Video ingest responses use an explicit
identity envelope: `proposal_id`, `proposal_state`, `target_uuid` and
`canonical_id`. Proposal UUIDs are never returned as canonical entity IDs, and
`canonical_id` is null before Controlled Apply plus canonical owner read-back.
Evidence ingest validates canonical active Claim/Source dependencies at request
acceptance and again at apply. Visibility is independent of lifecycle; internal
verification may read active PRIVATE/HIDDEN Evidence without changing it, while
public evidence reads remain fail-closed.


New NHK-managed image bytes follow one governed Media V3 ingest law before
durable persistence/public projection: validate the actual payload → auto-orient
→ apply the 1920px maximum-long-edge rule → contextual SEO-safe naming →
WebP/eligible derivative encoding → retain source-original `PRIVATE`/protected
→ persist eligible optimized derivatives `PUBLIC` under the same Media identity
→ read-back verification → temporary-workfile cleanup. Long edge `<= 1920px`
keeps original dimensions; larger images use proportional rounded downscale.
There is never an upscale, crop, stretch or forced square canvas.

Corrupt, fake or unreadable payloads, invalid storage paths and unavailable
required conversion fail closed. Partial attachment, mapping, asset or usage
artifacts must be cleaned up. Existing legacy files are not rewritten or
deleted.

This shared guide describes the MCP V3 runtime actually present for ChatGPT and
Codex. It does not authorize new entity types, predicates, relation types,
fields, operations, taxonomy or data population.

## First-party Media target URL resolution — 2026-09-26

The normal `nhk.capture.ingest` path accepts the registered representative
command `Dùng ảnh <Media URL> làm đại diện cho <target URL>`. URLs are
locators, never canonical identity. The resolver accepts only one active,
first-party, exact current Post or registered Authority route and fails closed
on malformed, foreign, ambiguous, inactive, stale or route-drifted input.

The compiler reuses the existing canonical Media and emits typed operations:
`wp_post` uses `featured_primary` plus native featured projection; Authority
owners use `representative` plus the registered representative projection.
MediaUsage remains the sole consumer relation owner, so one shared Media can
have independent Article and Authority usages without a Graph edge. Governance
CAS/idempotency and fresh target-specific read-back are required before the
Capture reports completion. No schema migration, data population, deployment
or live acceptance is implied.

## Single canonical submission entry point — 2026-09-09

`nhk.capture.ingest` is the only normal MCP entry point for a new submission.
It accepts text-only, knowledge-only text, text with one or more multipart
images, and the registered Video adapter. Capture resolves Content Intent before
creating an Article: `TEXT_ARTICLE` and `IMAGE_ARTICLE` create one native draft;
`VIDEO`, `KNOWLEDGE_DELTA`, `KNOWLEDGE_REPAIR` and `MEDIA_ENRICHMENT` do not create an Article
unless a valid explicit Article intent is supplied. All intents then follow the shared semantic and
final read-back boundary, with Article composition/publication only when
required by the resolved intent. `MEDIA_ENRICHMENT` requires Media
reconciliation/read-back without an Article owner.
`physical ingest when applicable → interpret → Content Intent resolution →
resolve → Graph discovery → Claim retrieval → governed semantic write-back/apply/read-back → Article composition when
required → publication gate when applicable → final read-back`.

`KNOWLEDGE_REPAIR` is a distinct, explicit existing-owner repair intent. Its
bounded `repair_plan` may contain only exact Knowledge, Source or Evidence
owners and uses one Capture-bound plan node per owner/operation. It preserves
the existing signer, capability, dependency, fingerprint, expiry, idempotency
and Governance gates; it must never be relabeled as `KNOWLEDGE_DELTA`.

Article Media reconciliation preserves the current Capture publication-unit
selection as a typed explicit binding. `USER_EXPLICIT` + `PINNED` selections
from `media_bindings[]` and `article_media_bindings[]` are merged before slot
planning and remain authoritative over historical WordPress MediaUsage,
inferred candidates and stale editorial read-back, subject to the normal hard
semantic compatibility gate. Compact Article slot maps remain read-compatible
and are normalized to the same explicit selection boundary. An explicit Media
that is semantically incompatible is rejected or kept review-required; it is
never silently replaced by historical Media.

The bounded internal read surface also exposes
`nhk.article.media-subject-reconciliation-audit` and
`nhk.article.media-subject-reconciliation-plan`. These tools inspect an exact
`wp_post` endpoint, accept only one validated ACTIVE Graph `about` target and
never infer a subject from editorial or Media text. The plan is zero-mutation
and emits the exact `nhk.proposal.create` `wp_post/subject_bind` packet with
source/blueprint expected revisions and a dependency fingerprint. Actual
persistence is only the existing Proposal → Approval → Eligibility →
Controlled Apply → canonical read-back path; the read-back includes endpoint,
Authority subject identity/revision, binding revision, dependency fingerprint,
proposal identity and mutation result. The subsequent legacy audit consumes
that persisted binding before evaluating shared EXACT or registered-COMPATIBLE
Media eligibility.

The standalone mutation tools for Media, Video, Knowledge, Source, Evidence,
Article draft/update/publish, relation and proposal creation are retained only
for internal/admin compatibility or lifecycle operations. The complete typed
Article lifecycle package (`draft.create`, `draft.update`, `publish.review`,
`publish.approve`, `publish`, `trash`, and `restore`) is connector-discoverable
as an explicit internal/admin surface, but every member remains
`internal_admin_only`, capability-gated, state-token/idempotency guarded where
applicable, and delegated to the canonical MCP transport. This exposure does
not make direct Article writing the normal submission path. All other direct
writers are marked `internal_admin_only` in the executable catalog/Ability
metadata, require `nhk_internal_content_operations`, and return
`DIRECT_WRITE_BLOCKED` with `USE_CANONICAL_CAPTURE_FLOW` when called without
that boundary. A client must not fall back to one of these writers when Capture
is unavailable. The existing Easy MCP bridge has explicit internal/admin
exposure for the Article lifecycle package, plus opt-ins for
`nhk-v3/public-url-reproject`, physical `nhk-v3/media-widget-upload`, and
Proposal lifecycle `nhk-v3/proposal-submit`, `nhk-v3/proposal-approve`, and
`nhk-v3/proposal-apply` Abilities. These remain capability guarded and are
never added by `PROJECT_BUILD`; the Article lifecycle package is enabled by the
canonical Easy MCP reconciliation, while the other internal opt-ins remain
available only after explicit internal/admin enablement. Proposal callbacks
continue to delegate to the canonical MCP transport and existing Governance
owners.

### Discovery and execution registry parity

NHK V3 intentionally has two registry projections with different jobs. The
canonical `McpToolCatalog` owns the custom `/nhk/v1/mcp` `tools/list` and
canonical `tools/call` names. `McpAbilityRegistration` owns WordPress Ability
registration and the Easy MCP projection; Easy MCP normalizes an Ability such
as `nhk-v3/article-draft-create` to its connector name
`wp_ability_nhk_v3_article_draft_create`. The Ability callback delegates back
to the canonical MCP transport; it is not a second writer.

`McpDispatchRegistry` is the explicit bridge between catalog discovery and
transport dispatch. A catalog mutation is not considered executable unless it
has a registered dispatch key, and every dispatch key must appear in the
catalog. The parity test fails closed with
`DISCOVERED_BUT_UNKNOWN_AT_CALL` or `EXECUTABLE_NOT_DISCOVERY_LISTED` when
either direction breaks. This prevents a cached or projected descriptor from
claiming a tool that the actual `tools/call` dispatcher cannot resolve.

The read-only `nhk.knowledge.writer.preview` tool is an MCP-only projection of
the existing Universal Enrichment and Editorial Intelligence pipeline. It
requires ordinary `read` capability, is `kind=read` and `governed=false`, and
returns a bounded structured preview for reader-facing use. It does not create
or mutate Capture, WordPress posts, Authority, Knowledge, Source/Evidence,
Graph, Media, Video, Proposal, Governance, Public Identity, SEO or publication
state. It is intentionally not registered as a generic WordPress Ability; MCP
catalog/dispatch availability and connector exposure remain separate facts.

`nhk.knowledge.quality-audit` is the internal/admin, capability-gated read
surface for the existing `KnowledgeQualityAuditCoordinator` and
`KnowledgeQualityAuditor`. It accepts a bounded stable-key cursor and optional
finding, subject, scope and readiness filters, and returns deterministic
aggregate counts plus privacy-safe per-claim planning output. It never exposes
claim/source/evidence text, never creates a repair operation, and never writes
Knowledge, Source, Evidence, Authority, Graph or Governance state. Missing or
unavailable WordPress/MySQL runtime remains an explicit unavailable result; it
must not be represented as an empty corpus.
Its Easy MCP Ability is an explicit read-only internal/admin opt-in
(`nhk-v3/knowledge-quality-audit`); it is not added to the public/operator
allowlist, and invocation still requires `nhk_internal_content_operations` plus
the existing governance-read capability.

### Runtime semantic-write policy — 2026-09-13

Dictionary lexical editing is a separate, default-off operational admission
under Constitution §25.2. A Production `nhk.capture.ingest` request must carry
`purpose=EDITORIAL`, `intent=KNOWLEDGE_DELTA` and one typed
`dictionary_owner_plan`; it needs `nhk_curate_dictionary` and
`NHK_DICTIONARY_EDITORIAL_ENABLED=1`. The packet excludes Authority, relation,
Article, Media, Video, publish and continuation fields. Direct Dictionary
writers retain `nhk_internal_content_operations`. This admission does not
change the `PROJECT_BUILD_FORBIDDEN_IN_PRODUCTION` result for Authority.

The same `nhk.capture.ingest` Ability accepts a bounded `dictionary_items`
array for 1..100 independently processed terms. The batch envelope contains
only `idempotency_key`, `documentation_checkpoint` and `dictionary_items`.
Each item requires a unique ASCII `item_key` (letters, digits, `.`, `_`, `-`,
at most 80 characters), non-empty `text`, and a `dictionary_owner_plan` with
one registered operation `CREATE`, `ADD_FORM`, `ADD_SENSE` or `ENRICH`. The
server derives item idempotency as `<batch-key>:<item-key>` and submits each
through the same Capture and Dictionary owner path. Batch validation rejects
duplicate keys before any item runs. Each item returns its own outcome,
Capture ID and lexical read-back when present; a failed item does not roll
back or suppress later items. The batch envelope cannot carry publish,
Authority, Graph, Article, Media or Video fields.

For the single-item form, the exact top-level fields are
`idempotency_key`, `documentation_checkpoint`, `purpose=EDITORIAL`,
`intent=KNOWLEDGE_DELTA`, `text` and `dictionary_owner_plan`. The typed plan
allows `operation`, `term`, `preferred_form`, `form`, `definition`,
`enrichment_field`, `context`. New Entry/Sense requires a non-empty definition;
`ADD_FORM` requires `form`; the operation and target are re-resolved server
side. The current batch result may report `REUSED_EXISTING`, `NEW_CANDIDATE`,
`NEW_DRAFT`, `AMBIGUOUS`, `DUPLICATE`, `REVIEW_REQUIRED`, `APPLIED` or `BLOCKED`.
`ENRICHMENT_REQUIRED` remains a planning/review outcome until the owner audit
emits an exact enrichment requirement; it must not be guessed from a missing
definition. Publication is a separate curator/reviewer lifecycle and is never
implied by this Capture schema.

The deployed runtime resolves semantic mutation policy from
`NHK_SEMANTIC_WRITE_POLICY`; a missing or invalid value is `READ_ONLY`. The
supported values are `READ_ONLY`, `PROJECT_BUILD` and
`LOCKED_OPERATIONAL`. The policy is runtime state, independent of URL identity,
and is exposed read-only as `semantic_write_policy` and
`project_build_enabled` in runtime identity/bootstrap.

`READ_ONLY` blocks semantic mutation. `PROJECT_BUILD` admits the canonical
`nhk.capture.ingest` Authority path only when the authenticated actor has
`nhk_project_build_semantic` and the deployment environment is allowlisted;
it still requires the existing Proposal, Approval, Eligibility, Controlled
Apply and canonical read-back Governance lifecycle. This capability does not
replace approval, apply, publication, Media, Video, Graph or internal
lifecycle capabilities. `LOCKED_OPERATIONAL` disables Project Build-only
convenience behavior while preserving normal operational Governance policy.

Production always rejects configured `PROJECT_BUILD` with
`PROJECT_BUILD_FORBIDDEN_IN_PRODUCTION`. Existing direct/internal writers
remain protected by `DIRECT_WRITE_BLOCKED` and `USE_CANONICAL_CAPTURE_FLOW`.
Project Build does not bypass Governance, perform legacy backfill or change
canonical UUID, stable-key, Graph, Knowledge or Public Identity ownership.

### Scoped Public URL maintenance — 2026-09-14

`nhk.public-url.audit` remains read-only and accepts an optional exact
`owner_id` UUID. An unscoped audit may be `BLOCKED` because another owner is
unresolved; that global result is not scoped eligibility evidence. A scoped
audit plans only the registered Public URL owner selected by that UUID, so a
clean owner may be eligible while unrelated global blockers remain.

The Easy MCP-facing `nhk-v3/public-url-reproject` Ability requires
`owner_id`, `idempotency_key` and `pre_public_confirmed=true`. Omission of
`owner_id` is invalid and never means “reproject everything”. The lifecycle is
`audit(owner) → clean scoped receipt → explicit owner confirmation → scoped
reprojection → canonical read-back`. The service re-plans immediately before
apply, verifies collision/idempotency/revision guards and delegates to the
existing Public Identity maintenance service. It can change only the selected
owner; it never rekeys semantic UUID/stable-key or rewrites other identities.

The Ability remains `internal_admin_only` and independently requires
`nhk_internal_content_operations` and `nhk_manage_public_urls`. `PROJECT_BUILD`
does not grant either capability, and URL maintenance remains an internal/admin
lifecycle operation rather than a generic writer or Governance bypass.

The operational lock-down is config-only: freeze new build mutations, audit
canonical inventory and duplicates, review unresolved proposals, verify Graph
integrity and Public Identity collisions, take a backup/snapshot, then switch
`NHK_SEMANTIC_WRITE_POLICY` to `locked_operational` (or `read_only`). Existing
UUIDs, stable keys, Graph, routes and Knowledge remain unchanged.

### Governed Conversational Authority — 2026-09-11

`nhk.capture.ingest` is also the sole normal operator boundary for Authority
intent. Its typed `purpose` is `EDITORIAL`, `AUTHORITY` or `MIXED`; an omitted
purpose remains legacy `EDITORIAL`. `AUTHORITY` persists one Capture-owned plan
and creates no WordPress Post. `MIXED` permits at most one native Post and
holds editorial/Knowledge reconciliation on the same Capture until Authority
canonical read-back. It never creates a second Capture or Post.

With `authority_intent.mode=PLAN`, the server-owned
`AuthorityIntentPlanner` returns machine-readable `reuse`, create/update/
relation candidates, composed facets, ambiguities, blockers and an exact plan
fingerprint. Resolution is UUID → scoped stable key → exact canonical name →
registered alias → bounded lexical review. Existing active Authority is reused;
fuzzy matches, retired identities and unsupported scope remain review/blocker
diagnostics. A description such as “glass dome” is not automatically a Model,
clock type or subtype.

With `authority_intent.mode=APPLY_APPROVED_PLAN`, the packet must carry the
exact `approved_plan_fingerprint` and `approved_candidate_ids`, plus the
existing `capture_id`. The server replans and refuses any changed dependency
with `PLAN_REAPPROVAL_REQUIRED` before Proposal creation. Partial approval is
allowed only for the exact selected candidates and their dependency closure.
Apply remains Proposal → Submit → Approval policy → Eligibility → Controlled
Apply → Authority/Graph canonical read-back → duplicate verification. The
Authority policy (`OFF`, `REVIEW_REQUIRED`,
`AUTO_APPROVE_AFTER_OWNER_CONFIRMATION`) is intersected with generic Governance
at the stricter mode; owner confirmation never bypasses Governance.

Classification hierarchy uses Graph-owned `subtype_of` only for ACTIVE,
same-family, cycle-free Classification endpoints. Classification membership
uses `classified_as` only from Model, Variant, Specimen or Product to
Classification; Brand and Movement are excluded. “Table Clock + France” is a
facet composition, not a combined Classification identity. Legacy family data
is audited before hierarchy apply and unresolved family fails closed.

Structured Authority updates use the canonical optional
`authority_intent.requests[]` packet. Each request carries the registered
`entity_type`, an optional exact `canonical_uuid` and/or canonical name, an
optional family, an optional registry-validated `payload_delta` object and the
server-checked `allow_create` flag. When present, this packet is preserved
through Ability/Easy MCP normalization and Capture replan; it is the sole
source for the requested Authority delta, so raw text cannot override its
target. `subject_hints[]` remains locator-only: exact UUID/name/alias
resolution may reuse an active canonical entity, while ambiguity, retired
targets, malformed deltas and UUID/type mismatch fail closed and never create
an Authority candidate.

Exact Authority Graph relation intent uses the separate optional
`authority_intent.relations[]` packet. Each item requires only the canonical
`source_uuid`, registered `predicate` and canonical `target_uuid`; the server
resolves endpoint types, active state and current revisions through the
endpoint and Predicate registries. Client-supplied endpoint types/revisions
are not required or trusted by this path. `requests[]` expresses Authority
entity create/update intent; `relations[]` expresses exact Graph relation
intent. Both remain planning input only until the existing Capture-bound
staging admission and Proposal → Submit → Approval → Eligibility → Controlled
Apply lifecycle succeeds. Duplicate requests are normalized and ambiguous,
unknown, inactive, cardinality-conflicting or unsupported endpoints fail
closed.

## 1. MCP architecture

The endpoint is `/wp-json/nhk/v1/mcp`, using JSON-RPC 2.0 and Streamable HTTP.
`McpTransport` validates protocol and arguments, `McpReadHandler` performs
reader-safe orchestration, and governed writes use `McpGovernanceHandler` plus
Governance's submit → approve → eligibility → controlled apply lifecycle.

MCP is transport/orchestration only. Application and Domain validate canonical
identity, registry membership, revisions, idempotency, provenance, readiness
and Graph rules. WordPress `wp_posts` remains title/body/author/date/category,
URL and publish truth.

Modern requests use protocol `2026-07-28`; `Accept` must include both
`application/json` and `text/event-stream`. Malformed arguments fail before
dispatch. Governed tools require their capability. Initialized notifications
return HTTP 202 with no body.

### Universal post-ingest reconciliation and completion

Every MCP ingest operation, including Media, Video, Knowledge, Source, Evidence
and Authority entity ingest, must continue through the Constitution's bounded
post-ingest reconciliation. The canonical order is:

```text
ingest
→ read-back
→ canonical search
→ neighborhood/Graph inspection
→ duplicate/reuse analysis
→ relation candidate discovery
→ evidence/provenance validation
→ apply every justified useful registered relation
→ final read-back
```

The reconciliation is bounded by the active registries, endpoint/predicate
allow-lists, traversal/result budgets, dependency closure and Governance. It
maximizes justified useful relations, not relation count; weak, speculative,
duplicate or convenience-only candidates remain unapplied with diagnostics.
Canonical search must happen before minting a new identity, claim, Source,
Evidence, Video or Media; it means owner-bound canonical search/reuse, not only
the public discovery result from `nhk.search`. A transport-only attachment upload is an intermediate
storage result; it must hand off to governed Media semantic ingest before the
overall operation can be complete.

`COMPLETE` is reserved for a result with canonical read-back, duplicate check,
semantic research, relation reconciliation, representative-media
reconciliation where applicable and final verification. Ingest success,
proposal creation, preview, partial success, pending review or attachment
creation alone is never `COMPLETE`.

### Editorial Capture and Semantic Enrichment

The NHK image uploader sends one complete `text` USER_TEXT task description
plus an additive `asset_inputs[]` packet. Each item carries only ordered
physical lineage: `client_file_id` and `ordinal`. The packet is input
context, not canonical Media metadata, Authority identity or Knowledge truth.
The server preserves one Capture and associates the lineage with the verified
Media asset by ordinal; it must not create one Capture or Article per item.
The uploader does not semantically parse the task text.

`nhk.capture.ingest` is the shared editorial boundary for one user submission.
It persists one Capture identity and idempotency key, stores the raw editorial
intent and subject hints, accepts text-only, multipart images or the registered
Video adapter, creates one native WordPress draft only for `IMAGE_ARTICLE` or
`TEXT_ARTICLE`, adopts each verified image attachment into canonical Media,
preserves Video as a distinct governed owner,
interprets text into scoped candidates, resolves Authority subjects, retrieves
bounded Claims through the Graph neighborhood, composes the draft, reconciles
`MediaUsage`, runs the publication gate and performs final native read-back.
Replays resume the same Capture and must not create a second Post or re-upload
an already completed physical phase.

In addition to native `files[]` and already-adopted `media_ids`, Capture may
receive `existing_media_urls[]` for already-present first-party WordPress
attachments. This is a locator adapter only: HTTPS/approved-origin validation,
exact WordPress attachment/derivative metadata resolution and local attachment
read-back happen before the same governed Media adoption boundary. The adapter
does not fetch the URL, use fuzzy filename matching, create an attachment or
become a second Media writer. `existing_media_urls[]`, `media_ids[]` and
`files[]` are mutually exclusive physical input forms for one packet.

For exact Media-to-entity work, Capture also accepts typed `media_bindings[]`.
Each item identifies `media_ref` (`item_index` for a newly ingested item or an
existing canonical `media_id`), an exact registered `target`, the
`representative` role, explicit `selection_source`/`selection_policy`, and
contextual SEO. After physical read-back, this branch delegates directly to
`MediaBindingService`; `MEDIA_ENRICHMENT` does not require an Article and the
typed fast path skips NLP, Claim retrieval and Graph traversal.

`nhk.media.bind` is the high-level governed existing-Media operation. It accepts
canonical UUID, stable key, exact attachment ID or approved exact first-party
URL locators and never downloads or re-imports a URL. `nhk.media.binding.get`
reads the durable receipt by operation ID or idempotency key. A retry with the
same fingerprint resumes the receipt; a changed payload returns
`IDEMPOTENCY_CONFLICT`.

The Capture tool is capability-gated by `nhk_ingest_articles`; its optional
`files[]` are native multipart parts and never base64, paths or JSON bytes.
The text-only path is valid and still runs interpretation, subject resolution,
Claim retrieval and publication checks. User statements and image observations
remain scoped input/candidate provenance; they do not become universal Claims,
Evidence or Graph edges implicitly. Existing-Capture continuation semantic
write-back is executed only by the bounded Capture-owned Governance
orchestrator, which requires proposal lifecycle, approval policy, eligibility,
Controlled Apply and canonical read-back. Pending review resumes the same
addendum/idempotency key; it cannot create duplicate semantic records. New
submissions still return review-only semantic candidates until their governed
workflow is explicitly continued.

Capture input vocabulary and typed packets have one executable schema owner in
the MCP Tool Catalog. WordPress Ability schemas and Easy MCP/tools-list
descriptors are read-only projections of that catalog; they must not maintain
independent intent enums or packet fields. The schema identity is deterministic
and changes when the canonical input schema changes. Descriptor parity across
MCP, Ability and connector discovery is therefore a deployment/runtime gate.
The existing-Knowledge repair packet uses this same projection path and does
not create a separate connector schema.

The resolved Capture subject is one immutable typed handoff packet for all
child coordinators. Video, Claim and Media components consume that packet and
must not independently broaden or reinterpret the primary subject. Historical
Media selection starts only after subject resolution and requires persisted
semantic scope proof; an absent eligible Media is an honest incomplete state,
not permission for global fallback.

The same tool also accepts an optional `capture_id` to continue one existing
Capture with a text addendum or the registered asset follow-up mode
`followup_mode=ATTACH_ASSETS`. The original request/fingerprint is immutable;
the addendum has its own idempotency key, appends an auditable Capture revision,
and records the resulting Capture revision in both the audit event and addendum
ledger. Rejected addenda retain only sanitized text/subject hints/observations/
metadata; file metadata and paths are never persisted. Asset follow-up stores
only a safe canonical Media manifest and per-file contextual hint. The
addendum reuses the same native Post and reruns bounded semantic resolution,
Governance/review and Article reconciliation. Text-only addenda reject files;
explicit asset follow-up reuses the same Capture/Post, adopts only its new
verified assets and never uses unscoped/global Media when no
new asset is supplied; an existing Media is reusable only when its persisted
subject scope matches the resolved canonical subject. Same-key/same-payload
retries are idempotent; same-key payload changes return a conflict.

Article continuation is section-aware rather than append-only. The current
user-authored text remains owned by the native WordPress Post, while managed
derived sections are reconciled by deterministic semantic identity. Public
Article/Video/SEO textual projections reject structured internal workflow
tokens and identifiers with `PUBLIC_INTERNAL_JARGON_LEAK`; machine context is
kept in the Capture/research trace. A governance-only replay of an existing
Capture addendum binds to the persisted addendum fingerprint and restores its
stored editorial/provenance payload before rerunning the same guarded
reconciliation; it is not treated as a changed addendum and cannot lose a
Source packet between approval attempts.

### Cross-domain convergence receipt — 2026-09-13

The Capture coordinator remains orchestration-only while the completion receipt
declares the owner branches required by the resolved intent. A branch is not
complete from an optimistic phase flag: its canonical owner read-back must be
present and verified. The receipt records `required_owners`,
`missing_required_owners`, per-owner completion packets and bounded
`resume_hints`; a child failure after another owner succeeds is `PARTIAL`, never
`COMPLETE`. For `KNOWLEDGE_DELTA`, Article and image branches are not required;
for `MEDIA_ENRICHMENT`, the Media branch is required and the Article branch is not;
each reconciled canonical Media ID is emitted as a non-empty required owner and
must match a verified Media read-back; an unresolved owner ID remains missing
and fails closed. A committed MediaUsage/binding receipt alone cannot replace
that Media owner read-back. Retrying a Capture after a committed binding reuses
the idempotent binding receipt and re-enters final read-back without creating a
second MediaUsage. For Article intents the native Post is required, and `IMAGE_ARTICLE` also
requires the canonical Media branch. This is a completion/read-back boundary,
not a new semantic owner or mutation path.

An explicit child resume is available only for the registered Video child:
`resume_children: ["video"]`. It requires an existing `capture_id`, carries no
replacement `video` payload, rehydrates the immutable original Video identity
and remains idempotent on the same Capture/Post/external identity. A text-only
addendum does not implicitly resume unchanged Video work, and an addendum that
contains a replacement `video` payload remains rejected with
`CAPTURE_ADDENDUM_VIDEO_NOT_ALLOWED`.

For a Capture with images, the orchestration unit is
`Capture → attachments → attachment read-back → canonical Media adoption →
Media interpretation → subject resolution → bounded Graph/Claim retrieval →
semantic write-back → MediaUsage/representative reconciliation → Article
composition → publication review → optional publish → final read-back`. One
Capture normally owns one Article; each asset retains its own contextual
caption, alt, description, observations and relation candidates. Existing
Media is resolved by canonical UUID/stable key and receives usage deltas rather
than a duplicate identity. Publication review must inspect current canonical
state/token and refresh once after a concurrent native write; it must not replay
stale inline or representative planning.

Composition exposes an editorial claim trace rather than a raw claim dump. Each
selected claim records its canonical ID/revision, subject, bounded relation path,
editorial role and evidence/provenance status. `OBSERVED_FROM_MEDIA`,
`EXPLICIT_USER_KNOWLEDGE` and `CANONICAL_CLAIM` remain distinct input classes;
only a governed semantic operation may turn a candidate into durable Claim,
Evidence or Graph state.

Text-only example:

```json
{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"nhk.capture.ingest","arguments":{"idempotency_key":"capture-2026-09-09-001","text":"Một ghi chú về chiếc đồng hồ.","subject_hints":["Ô Đô 36/10"]}}}
```

For images, send the same tool call as multipart with top-level `files[]` and
keep binary parts out of `arguments`; optional per-file metadata belongs in
`items[]`. A replay uses the same idempotency key and unchanged payload.

For a multi-image packet, `metadata.description` is submission/batch context
only. It MUST NOT be used implicitly as the canonical title, alt text, caption
or description of every Media. `items[i]` is aligned to `files[i]` by stable
ordinal and may carry an explicit `media` object with per-item `title`,
`alt_text`, `caption`, `description` and `seo_slug`. Ordered natural-language
descriptions may be mapped one-to-one only when the parser can prove matching
cardinality; ambiguous or incomplete lists retain batch context and fail closed
to neutral item metadata/review rather than inventing descriptions. The
ordered manifest preserves the Media identity, checksum and ordinal for each
physical file.

Existing Media metadata correction is a separate governed `media_operations[]`
item with `operation=update`, an exact `media_ref`, expected Media revision and
the bounded canonical metadata delta. It uses the same Proposal → Governance →
Controlled Apply → canonical read-back lifecycle; it never rewrites the binary,
stable key, attachment identity or MediaUsage rows.

The standalone internal/admin capability `nhk.media.update` is the connector
projection of that same existing-Media repair boundary. It requires an exact
Media locator, an explicit expected revision and idempotency key, and returns a
governed Proposal until the normal approval/apply/read-back lifecycle completes.

### Documentation bootstrap surface

The normal read-only MCP catalog exposes `nhk.documentation.bootstrap`,
`nhk.documentation.get` and `nhk.documentation.list`. Bootstrap returns the
runtime version, documentation version, deterministic manifest hash, generated
time, entry-point paths, and bounded content for READ_FIRST, the Documentation
Status Index and Execution State. List and Get resolve only manifest-allowlisted
repository-relative paths; Get supports bounded line ranges and returns the
file hash plus manifest identity. They never browse arbitrary filesystem paths
or read source/config/secrets.

The old `nhk.docs.bootstrap` and `nhk.docs.get` names remain read-only
deprecated compatibility aliases only. They do not define a second rule set.

Documentation truth and runtime truth remain separate: the bootstrap's
`canonical_contract` describes what the Constitution/contracts require, while
`runtime_status` describes what the current MCP catalog registers. The
manifest's documentation version, runtime version and hash must be coherent;
otherwise the machine-readable `DOC_RUNTIME_MISMATCH` outcome is returned.
When a deployment artifact does not contain repo-level `/docs`, the release
build must generate the plugin documentation snapshot from canonical repo docs;
the snapshot is not a separately edited source of truth. Mutation requires a
current `documentation_checkpoint` containing the bootstrap's manifest hash and
documentation version; a redeploy makes it stale and fails closed with
`DOCUMENTATION_CHECKPOINT_STALE`.

### TEST semantic acceptance closeout — 2026-10-05

The authorized TEST MCP path is live-verified for the Capture-bound semantic
workflow: proposal discovery, Source/Knowledge/Evidence proposal eligibility,
controlled apply, canonical read-back, semantic relation preview/apply/read,
exact idempotent replay and cleanup controlled retirement. Minimal semantic
proposals carry `payload.capture_id`; persisted Capture fingerprint/revision
metadata is server-derived and bound by the signed staging packet. This does
not broaden the operator surface or authorize direct writers.

The verified relation lifecycle was `ADD → READ → idempotent replay → RETIRE →
READ → REACTIVATE → READ`, including GraphRelationContext read-back. TEST-only
synthetic records and the relation were retired after verification. Production
and `Côn hoa thị` were not touched.


### Storage & Reuse Map — 2026-09-04

| DATA | CANONICAL OWNER / STORAGE | DOWNSTREAM REUSE RULE | MUST NOT HAPPEN |
|---|---|---|---|
| Article title/body/excerpt/editorial order | WordPress `wp_posts` | reuse Post identity/state token and native read-back | copy body into Knowledge, receipt or Graph storage |
| Media identity | `Media` | reuse canonical UUID/stable key/revision | merge/mint identity from checksum, filename or URL alone |
| Uploaded source bytes | source-original `MediaAsset` | retain privately/protected under the same Media | discard because a WebP/public derivative exists |
| WebP/thumbnail/responsive image | derivative asset / WordPress attachment projection | reuse under the same Media | create another semantic Media identity |
| Image role/alt/caption/order | `MediaUsage` + WordPress editorial placement | reuse same Media with contextual usage | treat usage as Knowledge/Evidence/Graph truth |
| Video | canonical Video external reference | reuse platform + external ID and governed attachments | download MP4 or create a WordPress Post implicitly |
| Video-derived fact candidate | Living Knowledge planning packet | preserve explicit validated `about` target; otherwise narrowest fail-closed subject | auto-write Knowledge/Evidence/Graph from hint/transcript |
| Knowledge claim | `Knowledge` | reuse canonical UUID/stable key/revision | duplicate claim because new prose repeats it |
| Provenance/support | `Source` + `Evidence` | reuse canonical source/evidence chain | treat generated prose, OCR, caption or transcript as Evidence by itself |
| Typed semantic relation | Graph | reuse registered endpoint IDs + predicate | infer relation from placement/upload/prose alone |

### Physical catalogue relation descriptors — 2026-10-09

The executable `PredicateRegistry` exposes the bounded catalogue predicates
`specimen_of` (Specimen → Model or Variant) and `lists_specimen` (Product →
Specimen). MCP/admin relation descriptors must use the existing semantic
relation preview/apply/read lifecycle with the exact endpoint UUIDs, current
revisions, scope, approved provenance, Evidence references, proposal
fingerprint and idempotency key. The predicates are not payload fields and are
not writable through generic Product, WordPress, taxonomy or `about` paths.

`specimen_of` permits one active identity target across Model and Variant; a
replacement is high-impact and retains the retired edge. `lists_specimen`
permits one active specimen per Product while retaining historical Product
links. A multi-object listing, missing exact-object Evidence, stale revision or
unresolved Capture subject returns a blocker and remains non-public. The
catalogue read model exposes only Public Identity, direct/derived labels and
eligible routes; UUIDs, stable keys, revisions and internal packets are not
public output. The canonical owning contract is
`docs/architecture/SPECIMEN_PRODUCT_RELATIONSHIP_CONTRACT.md`.

Every write must be read back from its owning store. MCP never becomes a second
canonical store, and Admin/WordPress adapters never become parallel semantic
writers.

### How a fresh agent chooses a writer

1. Resolve the requested resource through the runtime registry using canonical
   UUID, stable key, then exact canonical name/alias. Ambiguity or an unknown
   type fails closed.
2. Use the bounded owner: native WordPress Article/category gateway for
   editorial data; Authority APIs for registered Authority types;
   `MediaIngestGateway` for Media/MediaAsset/MediaUsage; `nhk.video.ingest` plus
   Video Governance for Video; Claim/Source/Evidence ingest for Knowledge; and
   GraphService only for registered relations.
3. For semantic writes, use Proposal → submit → approve → eligibility → apply
   and read back the result. Never use generic Post, CPT, taxonomy or postmeta
   writers as semantic fallback.
4. If no registered owner or operation exists, return the applicable
   `REGISTRY_GAP`, `CODE_GAP` or `SEMANTIC_GAP`; never invent a writer.

After the owner write, every ingest adapter invokes the universal reconciliation
sequence above. The adapter must carry forward its canonical read-back,
candidate set, duplicate/reuse findings, provenance/evidence checks, relation
apply results and final read-back status. It must not report `COMPLETE` while a
required stage is pending, unavailable, ambiguous or only proposed.

## 2. Tool catalog thực tế

`McpToolCatalog::tools()` exposes the exact current registered tool list.
`kind=mutation` implies `governed=true`; the current list includes the
capability-gated `nhk.capture.ingest` boundary. The executable catalog and
fresh wire discovery, not a dated tool count, are the authority for current
availability; local HTTP wire smoke remains an environment check.

| TOOL | DOMAIN | READ/WRITE | GOVERNED | REVISION | GRAPH | STATUS |
|---|---|---|---|---|---|---|
| `nhk.search` | native Post + public semantic search | READ | No | N/A | No | READY, bounded/public |
| `nhk.semantic.resolve` | Authority context | READ | No | N/A | No raw edge | READY; ambiguity fails closed |
| `nhk.article.preflight` | Existing WP Post + semantic bundle | READ | No | N/A | Registry/Graph read only | READY; reconcile preflight |
| `nhk.article.ingest` | Article operation receipt + governed semantic delta | WRITE | Yes | Receipt + semantic revisions | Controlled Apply only | READY for reconcile; create/update fail closed |
| `nhk.capture.ingest` | Editorial Capture + bounded semantic enrichment | WRITE | Yes | Capture revision + Article draft token when Article intent requires it | Bounded neighborhood read; relation writes remain governed | Capture-bound semantic eligibility/apply/replay/cleanup verified on TEST; production remains unverified |
| `nhk.entity.get` | Authority | READ | No | N/A | No raw edge | READY for registered type + UUID |
| `nhk.media.get` | Media + public assets + active MediaUsage read-back | READ | No | N/A | No raw edge | READY for active ready Media/public assets |
| `nhk.media.binding.get` | Durable Media binding receipt | READ | No | N/A | No raw edge | READY; operation ID or idempotency key |
| `nhk.media.bind` | Exact Media → registered Entity `representative` MediaUsage | WRITE / INTERNAL | Yes | Durable staged receipt, Usage revision and final read-back | No Graph edge; contextual SEO on Usage | READY for exact locators; pinned representative protected from system auto |
| `nhk.media.ingest` | Media/MediaAsset/MediaUsage or governed WordPress image attachment | WRITE / INTERNAL | Yes | Both paths enter the governed Media service; file path creates/resolves one Media, retains PRIVATE source-original and projects PUBLIC derivatives/attachment | Usage is placement; attachment is storage/projection only | Internal/admin compatibility boundary; new submissions use Capture |
| `nhk.media.attachment.get` | WordPress image attachment | READ | No | N/A | No semantic inference | READY for read-back |
| `nhk.video.ingest` | Video external reference + semantic intake preview | WRITE / INTERNAL | Yes | Apply creates revision | Approved attachment candidates apply through Graph | Internal/admin compatibility boundary; new submissions use Capture; optional Knowledge output is planning-only |
| `nhk.video.get` | Video | READ | No | N/A | No raw edge | READY for active valid public reference |
| `nhk.video.frontend.reconcile` | Existing canonical Video → frontend read-back | WRITE / INTERNAL lifecycle check | Yes | No owner, identity, editorial or SEO write; exact owner-bound read-back only | `MediaVideoPageQuery` detail/archive + `HomeSemanticQuery` homepage source | READY only when projection, route and required listing read-backs pass; otherwise `REVIEW_REQUIRED` |
| `nhk.knowledge.get` | Knowledge + public evidence | READ | No | N/A | No raw edge | READY for active/public chain |
| `nhk.knowledge.writer.preview` | Universal Enrichment + Editorial Intelligence read preview | READ | No | N/A | Bounded semantic read only | READY through `/nhk/v1/mcp` and the generic Easy MCP Ability projection |
| `nhk.knowledge.quality-audit` | Canonical Knowledge quality audit and repair planning preview | READ / INTERNAL | No | Stable-key cursor | No writes; planning-only candidates | READY in catalog/Ability contract; full-corpus result remains runtime-gated |
| `nhk.source.get` | Source + public evidence | READ | No | N/A | No raw edge | READY for active/public chain |
| `nhk.evidence.get` | Evidence + public endpoints | READ | No | N/A | No raw edge | READY for active/public chain |
| `nhk.dictionary.search` / `nhk.dictionary.concept.get` | Dictionary approved lexical truth | READ | No | N/A | No raw edge | READY in executable catalog; unavailable is explicit when storage is not ready |
| `nhk.dictionary.resolve` | Dictionary lexical resolve/plan | READ | No | N/A | No raw edge | READY through the existing planner; ambiguity remains reviewable |
| `nhk.dictionary.candidate.list` | Private Dictionary review queue | READ | No | N/A | No raw edge | READY; candidates are never public truth |
| `nhk.dictionary.candidate.get` / `nhk.dictionary.mentions.list` | Candidate detail and mention/source context | READ | No | N/A | No raw edge | READY; source context is lexical provenance only |
| `nhk.dictionary.concept.create` / `nhk.dictionary.concept.update` / `nhk.dictionary.concept.lifecycle` | Dictionary Concept lexical curation | WRITE / INTERNAL | Yes | Expected concept revision + idempotency + audit/read-back | No Graph write | READY through `nhk_curate_dictionary` + `nhk_internal_content_operations`; lifecycle retires/reactivates, never hard-deletes |
| `nhk.dictionary.entry.get` | Bounded curator read of one exact Entry, Forms and mapped Sense revisions | READ | No | Exact Entry UUID; private unrelated owner payloads excluded | No semantic owner/Graph write | PRESENT in local catalog; deployed connector exposure remains unverified |
| `nhk.dictionary.entry.create-with-sense` | Create one Entry with its first durable Sense | WRITE / INTERNAL | Yes | Preferred form + non-empty definition + idempotency; research completeness still follows Dictionary §6.1 | No semantic owner/Graph write | PRESENT in current catalog; target-runtime connector exposure must still be verified |
| `nhk.dictionary.entry.update` / `nhk.dictionary.entry.lifecycle` | Guarded Entry-owned curation and soft lifecycle | WRITE / INTERNAL | Yes | Separate Entry/Sense CAS, idempotency, transaction, collision checks and canonical read-back; no hard delete | No semantic owner/Graph write | PRESENT locally; requires `nhk_curate_dictionary` + `nhk_internal_content_operations`; deployed connector exposure remains unverified |
| `nhk.dictionary.entry.form.add` | Add one non-colliding Form to an existing Entry | WRITE / INTERNAL | Yes | Entry revision/CAS + idempotency | No semantic owner/Graph write | PRESENT in current catalog; same-Sense decision remains curator-controlled |
| `nhk.dictionary.entry.sense.add` | Attach an existing durable Sense to an Entry | WRITE / INTERNAL | Yes | Entry revision/CAS + existing Sense UUID + idempotency | No semantic owner/Graph write | PRESENT in current catalog; no implicit grouping/merge |
| `nhk.dictionary.enrichment.audit` / `nhk.dictionary.enrichment.plan` / `nhk.dictionary.enrichment.apply` | Entry/Sense lexical and owner-backed completeness/enrichment | READ / PLAN / INTERNAL APPLY | Apply only | Bounded audit; reviewed plan fingerprint; CAS/idempotency/read-back on apply | Existing owners remain authoritative | PRESENT in current catalog; apply never substitutes for missing owner truth |
| `nhk.dictionary.label.save` | Dictionary Label lexical curation | WRITE / INTERNAL | Yes | Expected concept revision + idempotency + audit/read-back | No Graph write | READY through governed Dictionary boundary |
| `nhk.dictionary.candidate.review` | Candidate review/attach/create-draft | WRITE / INTERNAL | Yes | Expected candidate revision + idempotency | No semantic owner creation | READY; attach reuses existing Concept/owner and remains curator-controlled |
| `nhk.dictionary.relation.handoff` | Dictionary relation intent packet | READ / INTERNAL | Existing Governance apply required | Idempotency packet; owner revisions | Never writes Graph directly | READY as `REVIEW_REQUIRED` handoff; Graph predicate/edge remains in existing Governance registry/lifecycle |
| `nhk.dictionary.backfill.dry_run` | Bounded lexical observation scan | READ | No | N/A | No raw edge | READY read-only; no bulk backfill/apply is implied |
| `nhk.dictionary.profile` | Dictionary live profile, coverage, readiness and bounded public preview | READ | No | N/A | No raw edge | READY in catalog; target runtime counts/read-back remain gated |
| `nhk.knowledge.ingest` | Knowledge claim | WRITE | Yes | Apply/revision governed | No edge by ingest | READY |
| `nhk.source.ingest` | Source | WRITE | Yes | Apply/revision governed | No edge by ingest | READY |
| `nhk.evidence.ingest` | Evidence | WRITE | Yes | Apply/revision governed | Claim/Source boundary | READY |
| `nhk.proposal.create` | Governance envelope | WRITE | Yes | `expected_revision` | `relation_create` allowed | PARTIAL; final validation at apply |
| `nhk.proposal.submit` | Governance | WRITE | Yes | Proposal revision | N/A | READY |
| `nhk.proposal.review` | Governance | READ | capability-gated | N/A | N/A | READY; returns approval bindings |
| `nhk.proposal.approve` | Governance | WRITE | Yes | Fingerprints bind approval | N/A | READY |
| `nhk.proposal.reject` | Governance | WRITE | Yes | Proposal revision | N/A | READY |
| `nhk.proposal.eligibility` | Governance check | READ | capability-gated | Revision/dependencies | N/A | READY |
| `nhk.proposal.apply` | Governance + target | WRITE | Yes | Controlled Apply | GraphService | READY for implemented branches |

Historical assertions expecting smaller tool counts are obsolete. The current
catalog also includes the typed Category and native Article draft/publication
operations present in `McpToolCatalog`; the exact live catalog must still be
confirmed through a fresh tool discovery/wire smoke before relying on a count.
Article ingest is capability-gated by `nhk_ingest_articles`, while Article
preflight is read-gated.

Dictionary is deliberately a lexical owner only. Factual claims belong to
Knowledge, canonical identity belongs to Authority, and semantic relations
belong to Graph through the existing Governance proposal/approval/apply path.
The Dictionary handoff tool emits a validated source/target/predicate packet;
it does not persist a Graph edge or invent a predicate.


**Dictionary creation/research completeness:** before any new Dictionary
`CREATE_DRAFT`, `CREATE_ENTRY_WITH_SENSE` or equivalent curated new-item
action, operators and agents must apply §6.1 of
`DICTIONARY_LEXICAL_KNOWLEDGE_CONTRACT.md`. The structural MCP input schema is
a write boundary, not a completeness definition. Research must first report the
existing-identity/duplicate result, bounded Sense meaning, required lexical
attestation, canonical-owner resolution, missing required/recommended fields,
a gap-driven search plan and readiness. Missing required research or ambiguity
keeps the item in Candidate/review/draft state; it must not be presented as a
complete or public-ready Dictionary item merely because a low-level create call
can succeed.

The current catalog contains both the compatibility
Concept/Label/Candidate/Mention boundary and guarded internal/admin Entry/Sense
curation. Candidate review currently recognizes `ATTACH`, `CREATE_DRAFT`,
`CREATE_ENTRY_WITH_SENSE`, `ADD_SENSE_TO_ENTRY`, `ADD_FORM_TO_ENTRY`,
`AMBIGUOUS`, `REJECT`, `IGNORE` and `DO_NOT_SUGGEST`. The catalog also
contains `nhk.dictionary.entry.create-with-sense`,
`nhk.dictionary.entry.form.add`, `nhk.dictionary.entry.sense.add` and the
bounded enrichment/materialization operations. These are internal/admin
curation boundaries; new normal content intake still follows Capture and target
runtime/connector availability must be discovered rather than assumed.

The Entry/Sense architecture documented in
`docs/architecture/DICTIONARY_ENTRY_SENSE_ARCHITECTURE.md` is therefore no
longer read-only design vocabulary. `LexicalEntry`/`LexicalEntryForm` and
Entry↔existing-Concept/Sense runtime seams exist, while the old Concept UUID
remains the durable Sense identity during compatibility. This does not authorize
automatic grouping, rekey, merge or semantic-owner creation. Preferred-wording
synchronization, full destination coverage and other gaps remain governed by
the active Dictionary contracts and current runtime evidence.

The approved target keeps every Migration015 UUID and uses the safe default
`1 old Concept → 1 compatibility Entry → 1 Sense`; no rekey, auto-merge,
implicit semantic backfill, delete or reset is authorized. Any future grouping
is explicit and human-governed.

Dictionary is not a Graph endpoint. The current Dictionary Media read seam is
`DictionaryRuntime → EntityMediaProjection->forEntity('dictionary_concept',
conceptId)` when stored MediaUsage exists, while the normal governed write seam
is `MediaTargetNormalizer → MediaTargetRegistry → Graph EndpointTypeRegistry`.
The governed Dictionary Media binding write path is therefore an
IMPLEMENTATION GAP, not a new endpoint. Video may produce lexical
Mention/Candidate from authorized metadata/transcript, but no
`Video --about--> DictionaryConcept` is allowed.

The contract target permits Entity / Knowledge / Article destinations. Current
Knowledge lookup exists, but curation approval and delegated revalidation do
not yet cover Knowledge completely. Knowledge delegation is an
IMPLEMENTATION GAP and is not READY.

## 3. Use-case capability matrix

| USE CASE | CURRENT CAPABILITY | STATUS |
|---|---|---|
| Find canonical entity | Authority resolver; `nhk.search` for bounded public discovery; UUID-only reads for other domains | PARTIAL |
| Read canonical entity | Entity/domain `get` tools | READY for exposed boundaries |
| Create/update entity | Ingest or generic governed proposal; no typed update tool | PARTIAL |
| Read Source/Evidence | `nhk.source.get`, `nhk.evidence.get` | READY |
| Create Knowledge claim | `nhk.knowledge.ingest` + lifecycle | READY |
| Read/create relation | Governed `relation_create`; raw Graph inventory and relation dry-run are read-only MCP tools; relation creation remains governed | PARTIAL / IMPLEMENTATION_GAP |
| Create/update/publish Post | typed Article draft create/update plus gated publish/trash/restore boundary; exact live catalog/runtime still requires discovery/read-back | PARTIAL / RUNTIME-GATED |
| Capture editorial text/images | `nhk.capture.ingest` | PR1 routes `TEXT_ARTICLE`/`IMAGE_ARTICLE` to Article; `VIDEO`/`KNOWLEDGE_DELTA`/`KNOWLEDGE_REPAIR` remain non-Article unless explicitly overridden; publication remains owner-policy gated |
| Upload/find Media | governed metadata ingest plus direct multipart image attachment and attachment read-back | READY for current image contract |
| Attach MediaUsage | nested in Media ingest only | PARTIAL |
| Product / Specimen | registered Authority types via generic paths | PARTIAL |
| Album | no V3 contract | SEMANTIC_GAP |
| Video | governed ingest, UUID read, YouTube identity, optional thumbnail UUID, optional read-only Knowledge planning | READY for current contract |
| Publish | semantic Apply is separate; Article publication uses its typed publication gate | PARTIAL / RUNTIME-GATED |
| Read-back | domain reads plus native WP/Graph REST checks | PARTIAL |
| Frontend verification | existing route smoke/browser QA, not an MCP tool | PARTIAL |

## 4. Post workflow

The existing read-only `nhk.article.preflight` surface also accepts optional
`research_topic` and `research_subject` fields. When present, it delegates to
the shared Article Semantic/SEO Research Preflight and returns a planning
packet; it performs no Post, taxonomy, semantic, Graph, Media, Video or
Governance write. The research path uses the shared bounded two-hop Graph
reader, Post semantic-reference projection, bounded Knowledge → Evidence →
Source inventory and public route/eligibility boundary. Without
`research_topic`, the reconciliation contract below is unchanged.

For Phase 1, `nhk.article.preflight` and `nhk.article.ingest` support
reconciliation of an existing WordPress Post: read and fingerprint the target,
preflight the explicit semantic bundle, create deterministic child proposals,
wait for Governance approval, apply eligible children, and read back semantic
and editorial state. A generic WordPress write by itself cannot be reported as
a completed V3 knowledge Article workflow.

The typed Article editorial boundary covers native WordPress draft creation and
bounded partial update of an existing draft or already-public Post. Creation is
idempotent via the existing Article operation receipt repository, never stores
body in the receipt, and returns a native state token plus
`DRAFT_INCOMPLETE_FOR_PUBLICATION`. Update requires a matching native state
token, updates only supplied editorial fields, preserves omitted fields and
public identity, and never accepts a status transition. The typed Article
publication boundary is the only V3 publication writer: it requires the current
draft token and verified pre-publication evidence, validates native `wp_post`
slug/permalink deterministically, calls `ArticlePublicationGate` before the
native status transition, then reads the published Post back and performs final
public/frontend verification. A draft does not need anonymous HTTP 200 before
publication. Owner-review approval remains separate from system-blocked
failures. Trash/restore uses the same CAS/receipt boundary and never
permanently deletes a Post. Typed Category operations remain native taxonomy
truth and never Graph truth.

The publication boundary is enforced by `ArticlePublicationGate`. Publication
readiness is separate from enrichment completeness: `TEXT_ARTICLE` may pass
without Media, while `IMAGE_ARTICLE` requires its submitted Media branch.
Optional featured/inline Media, visual support, SEO image and related-content
gaps are returned as `warnings`, `missing_enrichments` or `deferred_repairs`,
not publication blockers. For `TEXT_ARTICLE`, missing featured, inline or
real-image support is warning-only and no placeholder Media is created;
`IMAGE_ARTICLE` retains its stricter submitted-media requirements. Native route
invalidity, collision, resolver disagreement, canonical mismatch, CAS,
Governance, compliance and private/corrupt asset failures remain hard blockers
before publish. After native status/read-back succeeds, failed or unavailable
public/frontend verification returns bounded `PARTIAL`/`verification_required`
state and never triggers a duplicate Post. Article body/excerpt stays only in
WordPress editorial storage; receipts, Knowledge and Graph never become a
second Article-body store.

Governed MediaUsage removal checks the exact target, Usage ID and revision
before retiring the Usage. If its referenced Media no longer exists, the
requested absent final state still converges idempotently and final read-back
shows no active binding; the system never fabricates Media. Capture subject
resolution remains canonical-first and ambiguous primary-subject resolution is
review-required before Article creation.

The minimum Article/Media runtime acceptance is the real-file chain:
`file → governed ingest/adoption → attachment → one Media identity →
MediaAsset/MediaUsage read-back → representative/evidence projection → Article
preflight`. A static catalog or focused unit pass is not evidence that this
WordPress/runtime chain has passed.

## 5. Authority workflow

Resolve by canonical UUID, then stable key, then exact canonical name/alias.
Ambiguous matches return candidates and are never auto-resolved. Reads use
`nhk.entity.get`; only registry-allowed fields are returned. Writes use an
existing Governance operation and require target revision for updates/lifecycle.

| TYPE | GRAPH | ALLOWED PAYLOAD FIELDS |
|---|---:|---|
| `brand` | yes | `aliases`, `description`, `country`, `founded_year` |
| `model` | yes | `brand_uuid`, `aliases`, `description`, `launch_year` |
| `variant` | yes | `model_uuid`, `aliases`, `description`, `reference` |
| `movement` | yes | `manufacturer`, `caliber`, `description`, `frequency_hz`, `jewels` |
| `music` | yes | `artist`, `album`, `description`, `release_year` |
| `component` | yes | `kind`, `manufacturer`, `description` |
| `classification` | yes | `family`, `description` |
| `specimen` | yes | `model_uuid`, `serial_number`, `acquired_at`, `notes`, `physical_provenance`, `technical_observations`, `condition_observations` |
| `product` | yes | `vendor`, `url`, `price`, `currency`, `availability`, `listing_title`, `listing_copy`, `offer_state`, `inventory_state`, `listing_start_at`, `listing_end_at`, `commercial_lifecycle`, `condition_copy` |

## 6. Knowledge / Source / Evidence workflow

The three ingest tools create proposals. Submit, approve with returned
fingerprints, check eligibility and apply. Evidence requires existing Claim and
Source UUIDs. Closed runtime profiles are: claim types `fact`, `specification`,
`history`, `technical`, `provenance`, `other`; source types `publication`,
`website`, `archive`, `catalog`, `interview`, `other`; evidence relations
`supports`, `contradicts`, `qualifies`; visibility `PUBLIC`, `PRIVATE`, `HIDDEN`.
Public reads require active records and a public evidence chain.

Repeated Article prose, Video hints/transcripts and Media annotations must first
resolve against canonical Knowledge. `same_claim` does not require a duplicate
claim. `add_evidence` requires an existing canonical Claim and Source plus their
revision closure. Generated text, OCR, caption, alt and transcript text are
never Evidence merely because they are available to MCP.

After a Knowledge, Source or Evidence ingest read-back, the adapter must run
canonical search, neighborhood/Graph inspection, duplicate/reuse analysis and
relation candidate discovery against the registered Authority, Media,
Source/Evidence and related Knowledge context. Each candidate keeps its
provenance class (`OBSERVED_FROM_MEDIA`, `EXPLICIT_USER_KNOWLEDGE`,
`CATALOG_SUPPORTED`, `EXTERNAL_RESEARCH` or `SYSTEM_INFERENCE`) and must pass
subject/scope evidence validation before a governed relation apply. User input
and Media observation remain scoped evidence/input; they are not universal
facts without supporting Source/Evidence.

## 7. Graph workflow and runtime matrix

Graph is the only relation persistence. Relation create, retire and reactivate
are governed operations through `GraphService`. The read-only
`nhk.graph.inventory` tool enumerates stored edges with typed endpoints,
direction, lifecycle and diagnostics; `nhk.relation.backfill.dry_run` scans the
canonical/Graph snapshot without mutation. Raw Graph REST remains
administrator-only.

Full boot registers 15 endpoint types: `wp_post`; Authority `brand`, `model`,
`variant`, `movement`, `music`, `component`, `classification`, `specimen`,
`product`; and `media`, `video`, `knowledge`, `source`, `evidence`.

| SOURCE | PREDICATE | TARGET | CARDINALITY | DIRECT/DERIVED | EVIDENCE | GOVERNED OPERATION | MCP READ TOOL | MCP WRITE TOOL |
|---|---|---|---|---|---|---|---|---|
| all 15 endpoint types | `about` | all 15 endpoint types | outbound MANY / inbound MANY | DIRECT | none enforced in edge; provenance separate | `relation_create`, `relation_retire`, `relation_reactivate` | `nhk.graph.inventory`, `nhk.relation.backfill.dry_run` | `nhk.proposal.create` + lifecycle |
| `media` | `depicts` | all 15 endpoint types | outbound MANY / inbound MANY | DIRECT | none enforced in edge; provenance separate | `relation_create`, `relation_retire`, `relation_reactivate` | none; admin REST only | `nhk.proposal.create` + lifecycle |
| `model` | `model_of` | `brand` | outbound ONE / inbound MANY | DIRECT | canonical endpoints; provenance where the relation operation requires it | `relation_create`, `relation_retire`, `relation_reactivate` | none; admin REST only | `nhk.proposal.create` + lifecycle |
| `variant` | `variant_of` | `model` | outbound ONE / inbound MANY | DIRECT | canonical endpoints; provenance where the relation operation requires it | `relation_create`, `relation_retire`, `relation_reactivate` | none; admin REST only | `nhk.proposal.create` + lifecycle |
| `variant` | `uses_movement` | `movement` | outbound MANY / inbound MANY | DIRECT | canonical endpoints and documented/configured-use evidence | `relation_create`, `relation_retire`, `relation_reactivate` | none; admin REST only | `nhk.proposal.create` + lifecycle |
| `movement` | `supports_music` | `music` | outbound MANY / inbound MANY | DIRECT | canonical endpoints and capability evidence | `relation_create`, `relation_retire`, `relation_reactivate` | none; admin REST only | `nhk.proposal.create` + lifecycle |
| `variant` | `configured_with_music` | `music` | outbound MANY / inbound MANY | DIRECT | canonical endpoints and configuration evidence | `relation_create`, `relation_retire`, `relation_reactivate` | none; admin REST only | `nhk.proposal.create` + lifecycle |
| `specimen` | `observed_playing_music` | `music` | outbound MANY / inbound MANY | DIRECT | concrete-object observation provenance/evidence | `relation_create`, `relation_retire`, `relation_reactivate` | none; admin REST only | `nhk.proposal.create` + lifecycle |

Only predicates currently registered by runtime may be used. Documentation or
historical fixture text never authorizes an additional relation. No derived
relation, Album relation or predicate-specific evidence rule may be invented.
Post-ingest reconciliation applies every registered relation candidate that is
useful and justified, and deliberately rejects weak/speculative edges.

### 7.1 Related semantic navigation read gap

The approved application contract for related navigation is
`docs/architecture/RELATED_SEMANTIC_PROJECTION_CONTRACT.md`. It requires a
bounded, registry-driven read over registered endpoints, direct/derived
classification, a maximum of two hops, direction-aware traversal, path
explainability, deduplication and public eligibility/readiness before
serialization.

`nhk.entity.neighborhood` now exposes the shared bounded query for registered
profiles. Raw Graph REST remains administrator-only, and the Capture boundary
delegates to the same application query contract rather than exposing raw
edges. The query returns reader-safe paths, deduplicated targets and a maximum
of two hops; unsupported profiles/bounds fail closed. No taxonomy, post meta,
hard-coded ID or generic WordPress read may substitute for the governed Graph
query.

## 8. Media workflow

Media identity, MediaAsset binary metadata and MediaUsage placement are
separate. The existing metadata path of `nhk.media.ingest` accepts current
stable key/name/readiness, asset packet and usage packet; Controlled Apply
delegates through the shared `MediaIngestGateway` to `MediaService::ingest`.
Asset metadata includes storage key, optional original filename, checksum, MIME,
size, dimensions and visibility. Usage includes endpoint type/key, controlled
role, order and contextual SEO fields. Article roles are `featured_primary`,
`inline_primary` and `inline_supporting`; the five existing generic roles
remain in the same registry. `nhk.media.get` returns active ready Media, public
deliverable assets and reader-safe usage. Each active usage includes its
stable `usage_id`, current `media_id`, exact `target_type`/`target_id`,
`role`, `placement_key`, `sort_order`, `active` state and current `revision`.
For governed `nhk.media.usage` `replace` or `remove`, callers must first read
the exact active usage from `nhk.media.get`, then send its `usage_id` and
returned `revision` as `expected_usage_revision`; clients must never guess the
revision. The revision belongs to the MediaUsage row, not the Media, target
owner or WordPress Post revision. A stale value fails closed with
`TARGET_REVISION_CHANGED`.

`nhk.media.upload-batch` is the primary multipart transport for one or more
images. It accepts `files[]`, an idempotency key, optional batch metadata and
per-file hints, then returns an ordered manifest with attachment/Media IDs,
checksum, dimensions, MIME, byte size, read-back status and typed per-item
errors. One file uses the same implementation with batch size one. Partial
failure is retained per item and replay uses the same idempotency binding;
different payload under the same key is a deterministic conflict. The custom
`/nhk/v1/mcp` endpoint carries the binary parts. The same contract is exported
as the `nhk-v3/media-upload-batch` WordPress Ability with a top-level `files[]`
binary parameter so connector discovery can expose it. The canonical Capture
descriptor additionally exports `_meta["openai/fileParams"] = ["files"]`;
this identifies the native multipart argument without changing the text-only
schema or putting bytes, base64 or client filesystem paths into Ability JSON.

The thin NHK Ability callback preserves native `$_FILES` parts when the Ability
adapter receives them and delegates to `/nhk/v1/mcp`. Easy MCP 1.7.16 and
1.7.17's stock dynamic Ability serializer emits only `inputSchema` and
annotations, while its MCP transport accepts `application/json` only. NHK
therefore keeps two independent compatibility gates: UI/resource projection
supports Easy MCP 1.7.16, 1.7.17 and 1.7.18 for `tools/list`, MCP Apps
metadata, `resources/list`, `resources/read` and
`ui://nhk/image-upload/v4.html`; the legacy native multipart proxy supports
only 1.7.16 and 1.7.17. Easy MCP 1.7.18 remains upstream-owned for native AI
client file transport, so `shouldHandle()`, `interceptMultipartCapture()` and
old `$_FILES` normalization are disabled for that version. Easy MCP remains
the owner of authentication, token scope and permission checks; the adapter
never adds a writer or changes the canonical Capture boundary. Unknown Easy
MCP versions fail closed, and the adapter must be removed or disabled when
upstream native file-parameter support is verified. Its bounded diagnostics
distinguish `EASY_MCP_NATIVE_FILE_COMPAT_ACTIVE`,
`EASY_MCP_UI_RESOURCE_COMPAT_ACTIVE` and `EASY_MCP_VERSION_UNSUPPORTED`. It is
not permission to use a direct Media or WordPress writer.

The canonical lifecycle is multipart batch → native WordPress attachment
creation with the 1920px public sizing policy →
`wp_generate_attachment_metadata()` and derivatives → canonical
attachment read-back / `nhk.media.attachment.get` → governed
`nhk-v3/media-ingest` attachment adoption/binding → MediaAsset → Media →
MediaUsage. The upload transport phase does not infer or apply Knowledge,
Source, Evidence, Graph relations or Model/Variant truth; after canonical Media
ingest read-back, the universal post-ingest reconciliation is mandatory. The
source-original remains a private/protected MediaAsset and WordPress
derivatives remain derivatives under the same Media identity.

The path classification is fixed: `nhk.media.upload-batch` is
PRIMARY/RECOMMENDED multipart transport; `wp_upload_media_from_url` is
SECONDARY/IMPORT for already-public HTTPS files; `wp_upload_media` base64 is
FALLBACK/COMPATIBILITY only and is not the production-primary path for many
images. Any legacy direct multipart branch on `nhk.media.ingest` is a bounded
compatibility adapter; it does not replace the batch transport or merge the
transport and semantic boundaries.

Same idempotency key plus the same binary payload reuses the canonical result;
same key with a different payload returns `IDEMPOTENCY_CONFLICT`. Filename
equality is not identity and checksum is not global semantic dedup. A batch is
not all-or-nothing: successful items remain, failed items carry their own
errors, `partial_success` is explicit and failed items may be retried. If
runtime acceptance is not freshly proven, status is
`IMPLEMENTED_CODE_SIDE / LIVE_ACCEPTANCE_PENDING`.

`nhk.media.attachment.get` reads back attachment projection state including the
attachment ID, canonical URL, sanitized filename, MIME, dimensions, filesize and
derivatives. Checksum is a duplicate candidate only; it never merges canonical
identities. A suitable existing Media should be reused before creating another
semantic identity.

### ChatGPT image widget transport — 2026-09-13

The MCP Apps image widget is a presentation/transport adapter, not a Media or
Capture owner. `nhk.media.upload-widget.open` renders
`ui://nhk/image-upload/v4.html`; the resource uses the ChatGPT host file APIs to
obtain a temporary `download_url` and `file_id`, then calls the internal
`nhk.media.widget-upload` transport tool. Each item must be the structured
provided-file object with `download_url` and `file_id` (plus optional
`mime_type`, `file_name`, stable `ordinal` and per-file `media` hints). The
optional ordered `items[]` packet is matched to `files[]` by `client_file_id`
or ordinal and carries the canonical per-item metadata. The object shape is trusted only as the
capability-gated tool's input contract. The centralized materializer treats
the URL as an untrusted network destination and independently enforces HTTPS
port 443, no credentials, hostname normalization, A+AAAA public-IP
resolution, pinned TLS connections, no ambient proxy/credential headers,
streaming limits, bounded redirect revalidation and actual image MIME/decoder
checks. Opaque IDs, local paths, base64 and URL-only inputs are rejected.
ChatGPT storage hostnames and regions are diagnostic evidence only; they are
not a source-code authorization list.

The widget tool delegates to `ImageIngestEntrypoint`, the existing native
WordPress attachment lifecycle and canonical Media adoption/read-back. It
returns only attachment/Media read-back fields and a safe opaque client
`file_id` when one is available; session-scoped URI transport references and
signed URLs are not returned in model-visible content. The widget state keeps
`modelContent.uploaded_media`, private upload status and authorized
`imageIds`, plus a machine-readable `batch_context` containing `batch_id`,
ordered Media IDs, per-item status/attachment identity, the raw short user
context, `media_commit_status` and `enrichment_status`. The widget also sends
that batch context through `ui/update-model-context` when the host advertises
the capability, so the next ChatGPT turn can reuse the exact ordered Media
IDs without filename or public-URL guessing.

The widget has two distinct phases. `Tải ảnh lên` performs only the fast
physical Media commit and canonical attachment/Media read-back; it does not
call Capture, research, SEO, Graph, Knowledge, Article or publication work.
Its result is `MEDIA_COMMITTED`/`COMPLETE` with enrichment `NOT_RUN`, or an
explicit partial per-item manifest. Retrying a partial batch submits only the
failed children under a new bounded child idempotency key and retains the
successful children. `Tạo bài viết` is a separate collapsible
handoff: its short `Ngữ cảnh bộ ảnh` stays contextual metadata, while the
Article title and long-form text map to `Capture.title` and `Capture.text`.
It calls the existing `nhk.capture.ingest` with `intent=IMAGE_ARTICLE` and
the already returned ordered `media_ids`; it never uploads the bytes again.
An incomplete batch cannot be handed off as an Article, and a downstream
Article/enrichment failure does not invalidate already committed Media.

The same widget tools are also registered on the WordPress Ability surface as
`nhk-v3/media-widget-upload` and `nhk-v3/media-upload-widget-open`. The upload
Ability remains `internal_admin_only` and delegates to the existing
`/nhk/v1/mcp` transport; the open Ability is read-only and points to the same
UI resource. For Easy MCP 1.7.18, NHK registers a native `Base_Resource` into
the exact `Resource_Registry` instance owned by `Easy_MCP_AI\\MCP\\Server`, so
Easy MCP owns both resource discovery and resource-read serialization. The
legacy 1.7.16/1.7.17 response projection remains only as a compatibility
fallback. The Easy MCP compatibility boundary projects the open Ability's
serialized `tools/list` descriptor with `_meta.ui.resourceUri` and the
serialized `tools/list` descriptor with `_meta.ui.resourceUri` and the
`openai/outputTemplate` compatibility alias; `resources/list` and
`resources/read` expose the same URI as `text/html;profile=mcp-app`. The
existing `nhk-v3/media-ingest` and
`nhk-v3/media-upload-batch` internal guards and hidden metadata are unchanged.

`nhk.capture.ingest` accepts optional ordered `media_ids` for already-ingested
active Media with a verified WordPress attachment binding. The resolver reads
back every attachment and fails closed on unknown, duplicate or unbound Media;
it does not download, create an attachment or create a Media. `files[]` and
`media_ids[]` are mutually exclusive for one physical input packet. The
registered `ATTACH_ASSETS` continuation may reuse these Media IDs while
preserving the existing Capture/Post and MediaUsage reconciliation boundary.

Article Ingest reconciliation uses the same `ArticleMediaCoordinator` as the
WordPress post-created adapter. It returns media state, mandatory-slot
diagnostics and Blueprint information without copying or reordering Post body
content. `nhk.article.preflight` previews media state read-only. A missing real
image binds a distinct system placeholder and remains incomplete.

Media detail types, SEO keyword groups, state values and diagnostic reason codes
are controlled registries owned by NHK Core. This MCP document does not define
their semantics; the sole source of law is the Constitution and runtime
registries.

### 8.1 Media semantic enrichment and representative reconciliation

After every governed Media ingest/read-back, inspect the canonical semantic
neighborhood and run bounded enrichment. A single Media may be reused through
multiple contextual usages and justified relations to multiple canonical nodes;
each usage/relation must have its own supported subject/context and must not be
created merely to increase Graph count.

Inspect every directly related node that lacks an image. The best currently
available image may become a temporary representative only when its
representative relevance is sufficient. Selection is deterministic in this
order: exact subject specificity → visual coverage → technical relevance →
image quality/resolution → provenance confidence → current representative
quality. A Variant-level image must not fill a broader Brand/Model slot when
representative relevance is insufficient.

When a more suitable candidate appears, compare suitability, promote the new
representative and demote the old one to gallery, `technical_detail` or
evidence when still suitable. Never delete the old Media, MediaAsset or
provenance. Representative status is `BEST CURRENTLY AVAILABLE`, a mutable
presentation choice rather than an immutable relation.

## 9. Product / Specimen

The approved Constitution amendment separates the two registered Authority
types. Specimen is the canonical identity of one physical object and owns
serial/physical evidence, provenance, observations, condition and
evidence-supported identification. Product is the canonical identity of one
commercial listing/offer/context and owns listing copy, offer state, price,
availability, inventory/listing state and commercial lifecycle.

Cardinality is Specimen `0..N` Products over time and Product `0..1` Specimen.
A Product that claims one specific physical object is semantically complete
only with exactly one Specimen; generic/pre-specimen Product may remain
unlinked when the current Product contract permits it. Product copy is not
Knowledge or physical truth, and commerce edits do not mutate Specimen.

The current runtime has no dedicated approved Product–Specimen persistence
relation. The former `specimen_uuid` Product field is no longer registered, and
broad `about` remains insufficient as an ownership contract. This is recorded
as `REGISTRY_GAP`/`CODE_GAP`; no relation, payload repair, inferred Specimen or
backfill is performed. A future relation requires explicit semantics,
endpoints, cardinality, provenance and Governance review.

## 10. Album

Album has no canonical V3 entity type, Authority registry entry, Graph endpoint,
predicate, repository, service, MCP tool or public contract. `music.album` is a
field, not an Album entity; generic gallery/collection language does not
establish one.

This is `SEMANTIC_GAP`. Do not create an Album entity, taxonomy, relation or
projection. A future contract must first choose its owner and identity boundary.

## 11. Video

Video identity is the validated external reference. The domain supports YouTube
watch, short, embed and `youtu.be` forms and stores one canonical watch URL plus
platform/external ID. Optional thumbnail Media is a typed field, not an
implicit Graph edge. No local MP4 is downloaded.

`nhk.video.ingest` may additionally return a bounded `knowledge_enrichment`
planning packet. When an already-validated explicit `about` target is supplied,
that canonical target is authoritative for both the relation candidate and the
enrichment subject; text research must not silently broaden Variant → Model or
Brand. `USER_HINT` is context rather than Evidence. Transcript text must be
atomically extracted through an approved read-only extractor and is never one
large canonical claim. Generated editorial prose is never Evidence.

At the current Video boundary no NHK Source is created implicitly. A repeated
observation may resolve `same_claim`; `add_evidence` is proposal-ready only with
canonical `source_id` + `source_revision`. The planning packet never submits,
approves or applies Knowledge/Evidence and never creates Graph predicates.

After a governed Video ingest has produced a canonical owner read-back, the
universal post-ingest reconciliation still runs: canonical search,
neighborhood/Graph inspection, duplicate/reuse analysis, relation candidate
discovery, evidence/provenance validation, governed application of every useful
registered relation and final Video/Graph read-back. The optional Knowledge
enrichment packet remains planning-only unless its own governed operation is
applied; a preview or source snapshot is never `COMPLETE`.

The runtime smoke for `SaLpWgitdSE` / Odo 36/10 verifies the target handoff:
explicit `about → variant 95873bfe-d978-4eda-a5a2-ce9ba79625df` remains the
enrichment subject and candidate scope. That smoke performed no Knowledge,
Evidence or Graph mutation.

## 12. Governance

There is no standalone `OperationRegistry`; the effective allowlist is in the
executor/domain services:

| DOMAIN | EXISTING OPERATIONS |
|---|---|
| Authority | `create`, `ingest`, `rekey`, `rename`, `update`, `retire`, `reactivate` |
| Media | `ingest` |
| Video | `ingest`, `update`, `retire`, `reactivate` |
| Knowledge/Source/Evidence | `create`, `ingest`, `update`, `retire`, `reactivate` |
| Graph | `relation_create`, `relation_retire`, `relation_reactivate` |
| MCP proposal lifecycle | `create`, `submit`, `approve`, `reject`, `eligibility`, `apply` |

Generic proposal strings are not authorization; final validation occurs at
apply. Every semantic write retains capability checks, expected revision,
fingerprints, idempotency, audit and controlled transaction. The MCP proposal
schema rejects unsupported operations before proposal persistence; this is an
input boundary, not a new operation registry.

For `relation_create`, the governed proposal binder resolves the current
revision of both typed endpoints and stores `source_revision` and
`target_revision` in the binding payload. Missing revision data fails closed;
`expected_revision=1` is never used as an endpoint fallback. Eligibility
continues to compare both bound revisions and blocks with
`TARGET_REVISION_CHANGED` when either endpoint changes before apply. Authority
`nhk.entity.get` and semantic search expose the canonical revision needed by
this contract.

## 13. Error codes and fail-closed behavior

`-32600` invalid JSON-RPC request; `-32601` unknown method/tool; `-32602`
invalid/missing argument, including an unsupported proposal operation; `-32003`
origin or capability denied; `-32020` Streamable HTTP/header mismatch; `-32022`
unsupported protocol version. Typed domain/governance failures return an MCP
`isError=true` result. Null reads, ambiguity, unavailable readiness and
revision/idempotency conflicts are not success and must not be retried with
altered content under the same key.

## 14. Read-back verification

After apply, use `result_entity_uuid`: Authority → `nhk.entity.get`; governed
Media metadata → `nhk.media.get`; Video → `nhk.video.get`;
Knowledge/Source/Evidence → matching read tool. Direct file attachment ingest
must use `nhk.media.attachment.get` with the returned `attachment_id` for
WordPress projection read-back. Graph requires administrator-only Graph REST.
Post requires native WordPress read/browser verification. Verify canonical
identity, active state, visibility, revision result, relation direction and
public projection; then perform the final read-back after all justified relation
and representative changes. Apply or ingest success alone does not prove
public availability or permit `COMPLETE`.

## 15. End-to-end example

For “Biên soạn và đưa bài lên web, xây chặt các quan hệ liên quan”:

```text
1. nhk.semantic.resolve
   Resolve canonical subject; stop on missing, conflict or ambiguity.
2. nhk.entity.get, nhk.knowledge.get, nhk.source.get, nhk.evidence.get
   Reuse canonical facts/evidence; do not copy the Article body into semantic storage.
3. Typed Article draft create/update boundary
   Create/update native WordPress draft with idempotency/state-token CAS.
4. knowledge/source/evidence.ingest when new semantic truth is actually required
   Submit -> approve with fingerprints -> eligibility -> apply.
5. nhk.proposal.create with operation=relation_create
   Use only registered predicates/endpoints; run the same governed lifecycle.
6. nhk.media.ingest / nhk.video.ingest
   Reuse current Media/Video identities and their storage/planning contracts.
7. Read back each owning domain, WordPress Post and Graph; verify identity,
   revisions, visibility, relation direction and public projection.
8. Typed Article publication gate
   Publish only after semantic, media, compliance and rendered verification gates pass.
```

Standalone MediaUsage writes, raw Graph reads, Album and Product–Specimen
canonical-fact shortcuts remain blocked or gated. Direct image attachment intake
is only an adapter into the governed Media identity/storage boundary and does
not expand semantic write authority.

## 16. WordPress Abilities MCP bridge

On WordPress 6.9+, the plugin registers existing read tools and the minimum
governed Video workflow as public Abilities under category
`nhk-v3-content-operations`. This is a discoverability adapter, not a second
persistence or transport path, and it is feature-detected on older WordPress
versions.

| ABILITY | MCP SOURCE |
|---|---|
| `nhk-v3/search` | `nhk.search` |
| `nhk-v3/semantic-resolve` | `nhk.semantic.resolve` |
| `nhk-v3/entity-get` | `nhk.entity.get` |
| `nhk-v3/media-get` | `nhk.media.get` |
| `nhk-v3/video-get` | `nhk.video.get` |
| `nhk-v3/knowledge-get` | `nhk.knowledge.get` |
| `nhk-v3/source-get` | `nhk.source.get` |
| `nhk-v3/evidence-get` | `nhk.evidence.get` |

Each reuses the existing input schema, capability callback and reader-safe
metadata. The governed bridge additionally exposes the registered Video and
Proposal lifecycle Abilities. Those callbacks delegate to the custom MCP
transport, preserving capability mapping and lifecycle. No Ability name in this
document authorizes a writer unless it is visible in fresh runtime discovery.

### Article publication continuation Ability surface

For an existing Capture-owned Article that has reached
`READY_FOR_PUBLICATION`, the bridge exposes exactly these publication lifecycle
continuation Abilities for authenticated client discovery:

- `nhk-v3/article-publish-review` → `nhk.article.publish.review`
- `nhk-v3/article-publish-approve` → `nhk.article.publish.approve`
- `nhk-v3/article-publish` → `nhk.article.publish`

They remain `nhk_internal_content_operations`-guarded and are not a normal
operator submission path. Their callbacks delegate to the canonical MCP
transport, then `EditorialDraftGateway` and
`OwnerPublicationApplicationService`; the `ArticlePublicationGate`, owner
decision/audit, state-token CAS, idempotency and native/public read-backs remain
mandatory. This surface does not expose a low-level WordPress writer and does
not create a Capture or Article.

The supported local/runtime continuation CLI is
`public/wp-content/plugins/nhk-core/bin/nhk-core-publication.php`. It accepts
only an existing Capture ID, its bound Article ID, an idempotency key and a
canonical publication-evidence JSON file. It reads the current Capture and
native Article state, bootstraps the runtime documentation checkpoint, and
delegates `run`, `review`, `approve` or `publish` to the same three MCP Ability
names above. It cannot accept Article content, allocate an Article slug, create
semantic records, or call a WordPress writer directly. `run` requires explicit
`--affirmation="Đăng"` for an owner-review result and reports PASS only after
the canonical service returns a durable publication receipt and both native
and rendered-public read-back pass.

## 17. Article Ingest implementation status

`nhk.article.ingest` accepts `reconcile` and bounded `update` for an existing
`wp_post`. `update` does not create a Post and does not expose arbitrary native
WordPress fields: title, body, excerpt, slug, category IDs and featured
attachment identity are allowlisted and protected by the current editorial
state-token CAS. Category/featured mutations are read back before completion.
For a Capture-owned Article, the normal operator continuation remains
`nhk.capture.ingest`/the existing Capture addendum path; this Article surface is
the internal/admin lifecycle owner used by that orchestration.

The Article coordinator, durable receipt, deterministic child proposal planner,
read-only editorial token, verification reader and diagnostic reader are
implemented under the approved operation-level contract. The receipt table is
`nhk_article_operations` with a unique idempotency key and optimistic receipt
revision. Same-key/different-fingerprint requests return `IDEMPOTENCY_CONFLICT`
without changing the original receipt. Partial semantic apply is recorded and
retries skip already-applied children; no compensation is attempted.

The receipt never stores the full Article body. Native WordPress draft and
publication transitions remain bounded by the typed editorial gateway and
publication gate; semantic changes remain separate governed operations.
`V2MigrationService.php` is a separate migration path and Article Ingest must
never call it. Any reachable Article path that copies legacy `post_content` into
semantic storage or mutates Graph outside Governance is
`CONSTITUTION_CONFLICT`.


A generic WordPress write, Media upload or Video preview alone cannot be
reported as a complete V3 knowledge Article workflow. Required-stage failure
must remain an explicit non-success, retryable, unavailable, conflict or
contract-defined outcome.

## Ô Đô governance binding incident — 2026-09-04

The live capability schema exposes `merge`; the old statement that merge is
unavailable is historical only. The current live diagnostic is blocked because
proposal-create with pinned-dial source UUID
`32f43d4b-d6c8-4223-a89b-cc47f30cda77` persisted `subject_id="component"`.

The diagnostic was rejected and no merge/apply occurred. The required fix is
to bind the canonical source UUID through both the local and remote governance
transport paths and re-verify before any owner-approved merge.

## Current public projection and frontend completion law — 2026-09-07

MCP/Admin read orchestration follows `Authority → Graph → canonical
projection/read model → frontend`. A successful semantic Apply is not a
frontend success. Consumers distinguish `Canonical Applied`, `Projection
Available`, `Frontend Available` and `Frontend Blocked`; the last requires
canonical route resolution and read-back.

For Video the route is `/video/{slug}/`. External platform URLs remain source,
provenance and embed references only. Public-safe knowledge may be returned
when its canonical projection passes policy and contains only the registered
safe fields; raw PRIVATE Source/Evidence and private metadata/IDs remain
excluded. Relations still require Graph/public eligibility independently.

`Canonical read-back ≠ Frontend read-back`. `Frontend VERIFIED` requires a
valid derived `VideoFrontendProjection` plus read-back from the exact source
queried by `/video/` and the homepage. Existing canonical owners may be
re-reconciled through `nhk.video.frontend.reconcile`; the operation is
deterministic and does not re-ingest, retry Capture, allocate a new Public
Identity, create a WP Post or write directly to the database. Missing or
invalid projection remains `REVIEW_REQUIRED`, never a false-positive
`VERIFIED`.

### Visual support post-ingest sequence — 2026-09-11

After canonical Media ingest/read-back, Capture's existing application
boundary invokes bounded reverse reconciliation of indexed MISSING and
REVIEW_REQUIRED VisualSupportRequirement rows. It validates exact
subject/scope/facet/feature/intent, reuses one canonical Media through
MediaUsage, invalidates affected projection dependencies and performs final
read-back. This is not a new MCP writer. Missing feature illustration is
distinct from missing representative image; visual suitability never promotes
Evidence/Claim and public output omits private/review/ineligible Media.

### Dictionary Entry/Sense read boundary — 2026-10-03

The first Entry/Sense code slice is application-internal and read-only. The
additive Migration024 tables are not exposed as MCP mutation operations. A
future MCP read operation may delegate to the same resolver, but current
`nhk.dictionary.*` operations remain backward compatible and unchanged. The
resolver path is `normalized Form → Entry → approved Concept-as-Sense →
revalidated owner route`; multiple viable Senses remain ambiguous. It does not
register Dictionary endpoints or predicates, copy Knowledge/Evidence payloads,
or create Media/Video relations. The local source checkpoint now provides
`nhk.dictionary.entry.get`, guarded `entry.update` and `entry.lifecycle`.
Entry wording is Entry-owned, one active PREFERRED projection is maintained,
Sense patches use independent Sense CAS, and lifecycle retirement is soft.
These are source-level capabilities only; deployment and connector read-back
are not claimed here.

Dictionary Entry/Sense materialization exposes bounded read-only
`nhk.dictionary.materialization.profile` and
`nhk.dictionary.materialization.plan` operations. The internal/admin
`nhk.dictionary.materialization.apply` operation requires an exact reviewed
plan fingerprint, idempotency key and current Concept revisions, and permits
only independent `1 Concept → 1 Entry → existing Concept-as-Sense` items.
It never merges equal labels, creates Graph edges, copies Knowledge/Evidence
or performs bulk backfill. Unavailable WordPress/MySQL runtime remains an
explicit unavailable result, not an empty inventory.

## Dictionary Entry/Sense schema readiness

nhk.dictionary.profile reports migration.current, migration.target,
readiness.entry_sense_schema_ready and readiness.runtime_mode. When Migration015
is ready but Migration024 is absent, the mode is COMPATIBILITY_CONCEPT_MODE;
Concept search/resolve/profile continue and no Entry/Sense SQL is issued.
Entry/Sense writes fail closed with DICTIONARY_ENTRY_SENSE_SCHEMA_UNAVAILABLE.

The canonical deployment operation is the existing maintenance boundary:
php public/wp-content/plugins/nhk-core/bin/nhk-core-maintenance.php --operation=migration-up --pack=<pack> --run-id=<run-id> --source-revision=<40-hex-revision>
It delegates to Plugin::runPendingMigrations(), uses MigrationDatabaseGuard and
verifies all three Migration024 tables before success. It is never run from a
frontend request.

## Dictionary semantic enrichment contract-first checkpoint — 2026-10-05

The canonical design is
`docs/architecture/DICTIONARY_SEMANTIC_ENRICHMENT_PROJECTION_CONTRACT.md`.
This checkpoint changes no MCP tool, Ability, schema, predicate registry or
runtime data. Future exposure must reuse the existing internal/admin
Governance boundary and must fail closed unless the exact registry, capability,
scope, Evidence, revision and idempotency packet is present.

The future operation set is bounded to read/preview/propose/approve/apply,
retire/reactivate and read-back for Graph semantic relations and Dictionary
lexical relations. Public Dictionary reads use dynamic registered facets only;
they never expose private Evidence, internal IDs or duplicated owner payload.
Generic predicate writers, Dictionary Graph endpoints, hard-delete and
`Côn hoa thị`-specific operations are prohibited.

## Universal semantic recovery boundary — 2026-10-09

Capture remains the sole semantic entry point through `nhk.capture.ingest`.
Retry reuses the Capture UUID, request fingerprint and idempotency key together
with the latest continuation state; a changed server-owned
`SemanticClaimCandidateGuard::POLICY_VERSION` is part of the
`CaptureDecisionDependencyFingerprint`. A policy change may open one bounded,
recoverable re-evaluation. The coordinator persists the current fingerprint
for both `REVIEW_REQUIRED` and `FAILED_RETRYABLE`; an unchanged current
fingerprint denies another retry.

Phase receipts are append-only and superseded failures remain historical. A
completed Capture, hard or terminal failure, authorization/capability failure,
Governance rejection or denial, identity failure, idempotency conflict or CAS
conflict remains fail-closed. `GOVERNANCE_APPROVAL_REQUIRED` is owner review,
not an automatic denial. Completion still requires a governed proposal,
controlled apply and canonical read-back; no direct writer, arbitrary payload
mutation or deployment is authorized by this recovery boundary.

### Universal input classification — 2026-10-09

`nhk.capture.ingest` applies the shared segment classifier before building
semantic plans. Source locators are retained as source context, not Claims;
operational/editorial instructions and Media metadata are non-semantic input;
unverified inference remains review-required; and raw explicit user facts keep
their explicit provenance. Mixed packets are split without allowing a URL,
instruction or metadata label to contaminate a neighboring factual candidate.
The classifier does not grant a write capability or bypass the existing
Proposal → Approval/Eligibility → Controlled Apply → read-back path.

### Catalogue Capture and explicit Article intent

A MIXED Capture with structured Specimen or Product requests or canonical
catalogue candidates does not infer an Article from prose, photos, or
`publish=true`. Specify `TEXT_ARTICLE` or `IMAGE_ARTICLE` to request an
Article. Catalogue continuations use their persisted request and canonical
owner identity and retain the existing Governance lifecycle. An offer
without price, sale status, or transaction data keeps those fields omitted.
