# Specimen / Product Relationship Contract

Status: ACTIVE local implementation contract — 2026-10-09

This contract extends the existing Authority, Graph, GraphRelationContext and
Governance owners. It does not create a new owner, relation table, payload
shortcut or runtime authorization.

## Canonical relations

| Predicate | Source → target | Active cardinality | Evidence |
|---|---|---:|---|
| `specimen_of` | `specimen` → `model` or `variant` | one active target across both target types | required |
| `lists_specimen` | `product` → `specimen` | one active target per Product; many historical Products per Specimen | required |

`specimen_of` is the physical identity edge. A Variant target derives Model and
Brand only through the existing `variant_of` → `model_of` chain. `model_uuid` on
Specimen remains compatibility evidence and is never Graph truth. No direct
Specimen → Brand edge is created.

`lists_specimen` connects a commercial listing to one concrete object. Sold,
expired or archived Products retain their historical edge and never delete the
Specimen. Multi-object listings and ambiguous candidate matches remain blocked.
An active listing conflict is a typed review/block outcome, not an automatic
retirement or reassignment.

## Governance and context

New/replacement relations require exact endpoint UUIDs, endpoint revisions,
scope, registered provenance, canonical Evidence references, approval binding
and idempotency. Apply uses the existing Proposal → approval → eligibility →
Controlled Apply → GraphRelationContext → canonical read-back lifecycle.
Retire/reclassify/reassign operations preserve the existing edge/context rows;
they never hard-delete semantic history.

The local code includes `SpecimenProductRelationPolicy` and a forward-only
registry-data migration (`SpecimenProductRelationMigration026`). The migration
is intentionally prepared but not wired into automatic runtime migration in
this checkpoint.

## Capture and public read

Resolved Capture continuation may use a server-owned
`ResolvedSubjectReconciliationPacket` bound to Capture ID, request fingerprint,
Capture revision, idempotency key, exact resolved subject, Evidence references
and expiry. A stale or changed packet fails closed. The supplied ÔĐô 36/8 case
is not mutated locally and remains runtime acceptance work.

`SpecimenCatalogueQuery` reuses Authority, Graph and Public Identity/route
boundaries for bounded deterministic `/hien-vat/` and `/san-pham/` reads. Public
items omit UUIDs, stable keys, revisions and internal diagnostics. Knowledge,
Dictionary and Media/Video are read through their existing owner callbacks and
retain their own scope/visibility gates.

## Supplemental Graph approval on an existing MIXED Capture

An existing MIXED Capture with a recorded Authority approval accepts
`nhk.capture.ingest` in `authority_intent.mode=PLAN` with its current
`expected_capture_revision`, an addendum idempotency key, and exact Graph
`ADD` operations for `specimen_of` and/or `lists_specimen`. This route
does not create an Authority entity or a Capture. Endpoint identity, active
revision, Evidence and provenance are resolved by the existing Graph
planner. A blocked preview does not persist a plan.

The server stores a supplemental packet separately from the original plan
and approval. Its fingerprint binds the Capture identity, original request
fingerprint, planned Capture revision, normalized operations, Graph
candidates and dependency revisions, including active Evidence revisions.
The original request, plan, approval and outcome remain historical facts.

`APPLY_APPROVED_PLAN` must submit the supplemental fingerprint, the complete
candidate ID set and the exact revision returned by PLAN. The owner replans
before submission. An unresolved or changed dependency prevents submission.
An unsubmitted plan can be replaced by a new request with a fresh key and
current revision. Replays of an already submitted exact packet return its
stored result. Proposal approval, eligibility, controlled apply and
canonical Graph read-back are required independently. A submitted plan
alone supplies no Outcome Completion or public/frontend receipt.

When a submitted supplemental proposal's staging scope can no longer be
verified against the configured signer, a fresh plan may supersede it.
Existing applied edges are read as reuse candidates. Governance cancels
only the nonterminal proposals tied to the previous supplemental
fingerprint. The Capture preserves the previous outcome for audit. No
proposal may be cancelled through this route without a configured staging
signer and the required capabilities. A replay of the current approved
packet refreshes Graph receipts through the canonical Graph owner after
Controlled Apply, without replaying writes.

## Catalogue intake and optional commercial data

Specimen and Product creation accept an omitted commercial state, price,
currency, and transaction information. An omitted state stays unspecified
and does not produce an active-sale label or participate as an active offer
in commercial conflict checks. An explicit historical state continues to
preserve the governed listing edge and canonical URLs.

For MIXED Capture, the structured Authority requests and resolved candidate
types establish catalogue intake. Article creation requires an explicit
`TEXT_ARTICLE` or `IMAGE_ARTICLE` intent in this workflow. Free text,
catalogue photos and publication of the canonical entity do not imply an
Article. Standalone text or image Article Capture keeps its own routing.
Continue an existing catalogue Capture using its original owner identities
and canonical receipt history.
