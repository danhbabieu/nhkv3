<?php
declare(strict_types=1);

namespace NHK\Core\Application\Mcp;

use NHK\Core\Domain\Capture\ContentIntent;

final class McpToolCatalog
{
    /** @return list<array{name:string,description:string,inputSchema:array,kind:string,governed:bool,surface:string,dispatch:?string,connectorMeta?:array}> */
    public static function tools(): array
    {
        return [
            self::tool('nhk.documentation.bootstrap', 'Read the compact bootstrap of the canonical documentation deployed with this runtime.', [], []),
            self::tool('nhk.documentation.get', 'Read an allowlisted canonical documentation file by path with bounded line pagination.', [
                'path' => ['type' => 'string', 'minLength' => 1], 'start_line' => ['type' => 'integer', 'minimum' => 1], 'line_count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => McpDocumentationRegistry::MAX_LINE_COUNT],
            ], ['path']),
            self::tool('nhk.documentation.list', 'List only canonical documentation files present in the deployed manifest.', [
                'status' => ['type' => 'string', 'enum' => ['ACTIVE', 'SUPERSEDED', 'HISTORICAL', 'DEPRECATED']], 'domain' => ['type' => 'string'], 'path_prefix' => ['type' => 'string'],
            ], []),
            self::tool('nhk.docs.bootstrap', 'Read the compact canonical NHK V3 documentation bootstrap and current MCP runtime status.', [], []),
            self::tool('nhk.docs.get', 'Read one allowlisted canonical NHK V3 document by document key.', ['document_key' => ['type' => 'string', 'enum' => McpDocumentationRegistry::documentKeys()]], ['document_key']),
            self::tool('nhk.dictionary.search', 'Read approved Dictionary concepts and labels; private candidates are never exposed.', ['q' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 160], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]], ['q']),
            self::tool('nhk.dictionary.resolve', 'Resolve one lexical term through the existing Dictionary planning boundary.', ['term' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255], 'context' => ['type' => 'object'], 'hints' => ['type' => 'array', 'items' => ['type' => 'object']]], ['term']),
            self::tool('nhk.dictionary.concept.get', 'Read one Dictionary concept with approved labels and current destination.', ['concept_id' => self::uuidField()], ['concept_id']),
            self::tool('nhk.dictionary.candidate.list', 'Read the bounded Dictionary curator candidate queue with deterministic cursor pagination.', ['state' => ['type' => 'string', 'maxLength' => 32], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'cursor' => ['type' => 'string', 'maxLength' => 4096]], []),
            self::tool('nhk.dictionary.candidate.get', 'Read one private Dictionary candidate with bounded source provenance.', ['candidate_id' => self::uuidField(), 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'offset' => ['type' => 'integer', 'minimum' => 0]], ['candidate_id']),
            self::tool('nhk.dictionary.mentions.list', 'Read lexical mentions and source context for one owned source.', ['source_kind' => ['type' => 'string', 'minLength' => 1], 'source_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]], ['source_kind', 'source_id']),
            self::tool('nhk.dictionary.concept.create', 'Create a lexical draft concept; this never creates Authority, Knowledge or Graph truth.', ['preferred_label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255], 'definition' => ['type' => 'string', 'maxLength' => 4000], 'context' => ['type' => 'object'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]], ['preferred_label', 'idempotency_key'], true),
            self::tool('nhk.dictionary.entry.create-with-sense', 'Create one Dictionary Entry with its first durable Dictionary Sense; internal lexical curation only.', ['preferred_form' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255], 'definition' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4000], 'context' => ['type' => 'object'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]], ['preferred_form', 'definition', 'idempotency_key'], true),
            self::tool('nhk.dictionary.entry.form.add', 'Add a non-colliding lookup form to an Entry using Entry revision/CAS.', ['entry_id' => self::uuidField(), 'expected_revision' => ['type' => 'integer', 'minimum' => 1], 'form' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255], 'context' => ['type' => 'object'], 'kind' => ['type' => 'string'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]], ['entry_id', 'expected_revision', 'form', 'idempotency_key'], true),
            self::tool('nhk.dictionary.entry.sense.add', 'Attach an existing durable Dictionary Sense to an Entry using Entry revision/CAS.', ['entry_id' => self::uuidField(), 'expected_revision' => ['type' => 'integer', 'minimum' => 1], 'concept_id' => self::uuidField(), 'context' => ['type' => 'object'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]], ['entry_id', 'expected_revision', 'concept_id', 'idempotency_key'], true),
            self::tool('nhk.dictionary.concept.update', 'Update a lexical concept with optimistic revision and read-back.', ['concept_id' => self::uuidField(), 'expected_revision' => ['type' => 'integer', 'minimum' => 1], 'preferred_label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255], 'definition' => ['type' => 'string', 'maxLength' => 4000], 'context' => ['type' => 'object'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]], ['concept_id', 'expected_revision', 'preferred_label', 'idempotency_key'], true),
            self::tool('nhk.dictionary.concept.lifecycle', 'Retire or explicitly reactivate a lexical concept without hard delete.', ['concept_id' => self::uuidField(), 'expected_revision' => ['type' => 'integer', 'minimum' => 1], 'status' => ['type' => 'string', 'enum' => ['DRAFT', 'APPROVED', 'RETIRED']], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]], ['concept_id', 'expected_revision', 'status', 'idempotency_key'], true),
            self::tool('nhk.dictionary.label.save', 'Add or update one lexical label using the concept revision boundary.', ['concept_id' => self::uuidField(), 'expected_revision' => ['type' => 'integer', 'minimum' => 1], 'previous_normalized_label' => ['type' => 'string', 'maxLength' => 191], 'label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255], 'normalized_label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191], 'kind' => ['type' => 'string', 'enum' => ['PREFERRED', 'ALTERNATE', 'COLLOQUIAL', 'TECHNICAL', 'PHONETIC', 'HIDDEN']], 'locale' => ['type' => ['string', 'null'], 'maxLength' => 32], 'active' => ['type' => 'boolean'], 'context' => ['type' => 'object'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]], ['concept_id', 'expected_revision', 'label', 'normalized_label', 'kind', 'idempotency_key'], true),
            self::tool('nhk.dictionary.candidate.review', 'Review a private Dictionary candidate or attach it to an approved lexical concept.', ['candidate_id' => self::uuidField(), 'expected_revision' => ['type' => 'integer', 'minimum' => 1], 'decision' => ['type' => 'string', 'enum' => ['ATTACH', 'CREATE_DRAFT', 'CREATE_ENTRY_WITH_SENSE', 'ADD_SENSE_TO_ENTRY', 'ADD_FORM_TO_ENTRY', 'AMBIGUOUS', 'REJECT', 'IGNORE', 'DO_NOT_SUGGEST']], 'concept_id' => self::uuidField(true), 'entry_id' => self::uuidField(true), 'entry_expected_revision' => ['type' => 'integer', 'minimum' => 1], 'preferred_label' => ['type' => 'string', 'maxLength' => 255], 'definition' => ['type' => 'string', 'maxLength' => 4000], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]], ['candidate_id', 'expected_revision', 'decision', 'idempotency_key'], true),
            self::tool('nhk.dictionary.relation.handoff', 'Prepare a Dictionary-to-owner relation handoff packet for the existing Governance lifecycle; never writes Graph directly.', ['concept_id' => self::uuidField(), 'owner_type' => ['type' => 'string', 'minLength' => 1], 'owner_id' => self::uuidField(), 'predicate' => ['type' => 'string', 'minLength' => 1], 'target_type' => ['type' => 'string', 'minLength' => 1], 'target_id' => self::uuidField(), 'provenance' => ['type' => 'object'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]], ['concept_id', 'owner_type', 'owner_id', 'predicate', 'target_type', 'target_id', 'idempotency_key']),
            self::tool('nhk.dictionary.backfill.dry_run', 'Run a read-only bounded Dictionary scan over supplied source observations.', ['sources' => ['type' => 'array', 'maxItems' => 500, 'items' => ['type' => 'object']]], ['sources']),
            self::tool('nhk.dictionary.profile', 'Read Dictionary live profile, coverage, readiness and bounded public preview.', ['concept_id' => self::uuidField(true), 'slug' => ['type' => ['string', 'null'], 'maxLength' => 191]], []),
            self::tool('nhk.dictionary.enrichment.audit', 'Read-only bounded audit of public Dictionary Entry/Sense lexical and owner-backed enrichment coverage.', ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'cursor' => ['type' => 'string', 'maxLength' => 191], 'entry_id' => self::uuidField(true), 'sense_id' => self::uuidField(true), 'public_only' => ['type' => 'boolean']], []),
            self::tool('nhk.dictionary.enrichment.plan', 'Create a deterministic read-only Dictionary enrichment plan from a bounded audit snapshot.', ['audit' => ['type' => 'object'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'cursor' => ['type' => 'string', 'maxLength' => 191], 'entry_id' => self::uuidField(true), 'sense_id' => self::uuidField(true), 'public_only' => ['type' => 'boolean']], []),
            self::tool('nhk.dictionary.enrichment.apply', 'Apply only an exact reviewed Dictionary lexical enrichment plan with CAS, idempotency and read-back.', ['plan' => ['type' => 'object'], 'approved_plan_fingerprint' => ['type' => 'string', 'minLength' => 64, 'maxLength' => 64], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]], ['plan', 'approved_plan_fingerprint', 'idempotency_key'], true),
            self::tool('nhk.dictionary.materialization.profile', 'Read a bounded Entry/Sense materialization inventory; never writes or merges Concepts.', ['concept_id' => self::uuidField(true), 'concept_ids' => ['type' => 'array', 'maxItems' => 100, 'items' => self::uuidField()], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500]], []),
            self::tool('nhk.dictionary.materialization.plan', 'Create a deterministic, read-only Entry/Sense materialization plan with conflicts and grouping review candidates.', ['concept_id' => self::uuidField(true), 'concept_ids' => ['type' => 'array', 'maxItems' => 100, 'items' => self::uuidField()], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500]], []),
            self::tool('nhk.dictionary.materialization.apply', 'Apply only an exact curator-reviewed one-Concept-to-one-Entry materialization plan; grouping is never implicit.', ['plan' => ['type' => 'object'], 'approved_plan_fingerprint' => ['type' => 'string', 'minLength' => 64, 'maxLength' => 64], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]], ['plan', 'approved_plan_fingerprint', 'idempotency_key'], true),
            self::tool('nhk.dictionary.semantic-relation.read', 'Read bounded canonical Graph semantic relation state; no payload is copied into Dictionary.', ['edge_uuid' => self::uuidField(true), 'source_type' => ['type'=>'string'], 'source_id' => self::uuidField(true)], []),
            self::tool('nhk.dictionary.semantic-relation.preview', 'Preview a governed bounded semantic relation operation with registry, scope, evidence and revision bindings.', ['operation' => ['type'=>'string','enum'=>['ADD','REPLACE','RETIRE','REACTIVATE']], 'source' => ['type'=>'object','properties'=>['type'=>['type'=>'string'],'id'=>self::uuidField()],'required'=>['type','id'],'additionalProperties'=>false], 'target' => ['type'=>'object','properties'=>['type'=>['type'=>'string'],'id'=>self::uuidField()],'required'=>['type','id'],'additionalProperties'=>false], 'predicate' => ['type'=>'string'], 'scope_code' => ['type'=>'string'], 'provenance' => ['type'=>'string'], 'evidence_refs' => ['type'=>'array','items'=>['type'=>'object','properties'=>['evidence_id'=>self::uuidField()],'required'=>['evidence_id'],'additionalProperties'=>false]], 'edge_uuid' => self::uuidField(true), 'expected_edge_revision' => ['type'=>'integer'], 'idempotency_key' => ['type'=>'string']], ['operation','source','target','predicate','scope_code','provenance','evidence_refs','idempotency_key']),
            self::tool('nhk.dictionary.semantic-relation.apply', 'Apply only an exact approved semantic relation plan through Governance and canonical read-back.', ['plan' => ['type'=>'object'], 'approved_plan_fingerprint' => ['type'=>'string','minLength'=>64,'maxLength'=>64], 'idempotency_key' => ['type'=>'string']], ['plan','approved_plan_fingerprint','idempotency_key'], true),
            self::tool('nhk.dictionary.lexical-relation.read', 'Read bounded Dictionary-owned lexical relation state by relation UUID or idempotency key.', ['relation_uuid' => self::uuidField(true), 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]], []),
            self::tool('nhk.dictionary.lexical-relation.preview', 'Preview a governed Entry/Sense lexical relation operation.', ['operation' => ['type'=>'string','enum'=>['ADD','REPLACE','RETIRE','REACTIVATE']], 'source_entry_uuid' => self::uuidField(), 'target_entry_uuid' => self::uuidField(), 'source_sense_uuid' => self::uuidField(true), 'target_sense_uuid' => self::uuidField(true), 'kind' => ['type'=>'string'], 'relation_uuid' => self::uuidField(true), 'expected_revision' => ['type'=>'integer','minimum'=>1], 'idempotency_key' => ['type'=>'string']], ['operation','source_entry_uuid','target_entry_uuid','kind','idempotency_key']),
            self::tool('nhk.dictionary.lexical-relation.apply', 'Apply only an exact approved lexical relation plan through Governance and canonical read-back.', ['plan' => ['type'=>'object'], 'approved_plan_fingerprint' => ['type'=>'string','minLength'=>64,'maxLength'=>64], 'idempotency_key' => ['type'=>'string']], ['plan','approved_plan_fingerprint','idempotency_key'], true),
            self::tool('nhk.dictionary.entry.get', 'Read one bounded Dictionary Entry curator model with exact Entry and Sense revisions.', ['entry_id' => self::uuidField()], ['entry_id']),
            self::tool('nhk.dictionary.entry.update', 'Update Entry-owned wording/context and optionally one exact Sense with separate CAS revisions.', ['entry_id' => self::uuidField(), 'expected_entry_revision' => ['type' => 'integer', 'minimum' => 1], 'preferred_form' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255], 'locale' => ['type' => ['string', 'null'], 'maxLength' => 32], 'entry_context' => ['type' => 'object'], 'sense_patch' => ['type' => 'object', 'properties' => ['sense_id' => self::uuidField(), 'expected_revision' => ['type' => 'integer', 'minimum' => 1], 'preferred_label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255], 'definition' => ['type' => 'string', 'maxLength' => 4000], 'context' => ['type' => 'object']], 'required' => ['sense_id', 'expected_revision'], 'additionalProperties' => false], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]], ['entry_id', 'expected_entry_revision', 'idempotency_key'], true),
            self::tool('nhk.dictionary.entry.lifecycle', 'Retire or explicitly reactivate a Dictionary Entry without hard delete.', ['entry_id' => self::uuidField(), 'expected_revision' => ['type' => 'integer', 'minimum' => 1], 'status' => ['type' => 'string', 'enum' => ['DRAFT', 'APPROVED', 'RETIRED']], 'reason' => ['type' => 'string', 'maxLength' => 1000], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]], ['entry_id', 'expected_revision', 'status', 'idempotency_key'], true),
            self::tool('nhk.search', 'Search native editorial posts and active semantic records with bounded pagination.', ['q' => ['type' => 'string'], 'page' => ['type' => 'integer', 'minimum' => 1], 'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50]], ['q']),
            self::tool('nhk.canonical.inventory', 'Read-only inventory of canonical records with filtering before bounded pagination.', ['filters' => ['type' => 'object'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'after' => ['type' => 'string']], []),
            self::tool('nhk.graph.inventory', 'Read-only inventory of all Graph edges with endpoint diagnostics.', ['filters' => ['type' => 'object'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'after' => ['type' => 'string']], []),
            self::tool('nhk.relationship.registry', 'Read-only projection of the executable endpoint and predicate registries.', [], []),
            self::tool('nhk.relationship.list', 'Read-only bounded relationship listing dispatched to the selected canonical owner.', ['filters' => self::relationshipListFiltersField(), 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200], 'after' => ['type' => 'string']], []),
            self::tool('nhk.relationship.get', 'Read one canonical owner relationship without mutation.', ['__schema' => ['type' => 'object', 'oneOf' => self::relationshipGetVariants()]], []),
            self::tool('nhk.relationship.preview', 'Read-only deterministic owner-aware relationship preview.', ['__schema' => ['type' => 'object', 'oneOf' => self::relationshipPreviewVariants()]], []),
            self::tool('nhk.relation.backfill.dry_run', 'Read-only relation backfill scan with fail-closed machine-readable statuses.', ['records' => ['type' => 'array', 'items' => ['type' => 'object']]], ['records']),
            self::tool('nhk.relation.backfill.apply', 'Apply an authenticated, explicitly confirmed batch of deterministic relation candidates through Governance.', ['candidates' => ['type' => 'array', 'items' => ['type' => 'object']], 'approval_confirmed' => ['type' => 'boolean']], ['candidates', 'approval_confirmed'], true),
            self::tool('nhk.semantic.resolve', 'Resolve read-only Authority context by UUID, stable key or exact name/alias; ambiguous matches remain candidates.', ['context' => ['type' => 'object']], ['context']),
            self::tool('nhk.entity.neighborhood', 'Read a bounded semantic neighborhood from canonical Graph relations.', ['type' => ['type' => 'string', 'minLength' => 1], 'id' => self::uuidField(), 'profile' => ['type' => 'string', 'enum' => ['brand', 'model', 'variant', 'classification', 'specimen']], 'max_hops' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 2], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50]], ['type', 'id', 'profile']),
            self::tool('nhk.article.preflight', 'Read-only preflight for an existing WordPress Post semantic reconciliation.', self::articleProperties(false), ['intent']),
            self::tool('nhk.article.media-legacy-audit', 'Read-only bounded audit of historical Article SYSTEM_AUTO MediaUsage. Returns deterministic findings and eligible-only replacement evidence; it never mutates MediaUsage or creates Governance records.', [
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
                'cursor' => ['type' => 'string', 'maxLength' => 191],
            ], []),
            self::tool('nhk.article.media-legacy-repair-plan', 'Zero-mutation revalidation of one Article Media audit finding. Emits an exact governed nhk.media.usage operation only when current CAS, subject binding and candidate eligibility still match; it never creates or applies a Proposal.', [
                'finding' => ['type' => 'object', 'properties' => [
                    'usage_id' => self::uuidField(),
                    'endpoint_type' => ['type' => 'string', 'const' => 'wp_post'],
                    'endpoint_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                    'fingerprint' => ['type' => 'string', 'minLength' => 64, 'maxLength' => 64],
                    'dependency_fingerprint' => ['type' => 'string', 'minLength' => 64, 'maxLength' => 64],
                    'expected_usage_revision' => ['type' => 'integer', 'minimum' => 1],
                    'subject_id' => ['type' => 'string', 'maxLength' => 191],
                    'subject_revision' => ['type' => 'string', 'maxLength' => 64],
                ], 'required' => ['usage_id', 'endpoint_type', 'endpoint_key', 'fingerprint', 'dependency_fingerprint', 'expected_usage_revision', 'subject_id', 'subject_revision'], 'additionalProperties' => false],
            ], ['finding']),
            self::tool('nhk.article.media-subject-reconciliation-audit', 'Read-only bounded reverse reconciliation preview. It reads exactly one ACTIVE Graph wp_post about relation and never infers Article subject identity from editorial text or Media metadata.', [
                'endpoint_type' => ['type' => 'string', 'const' => 'wp_post'],
                'endpoint_key' => ['type' => 'string', 'pattern' => '^[1-9][0-9]*:[1-9][0-9]*$'],
            ], ['endpoint_type', 'endpoint_key']),
            self::tool('nhk.article.media-subject-reconciliation-plan', 'Zero-mutation Article Media subject-binding plan. Emits an exact wp_post subject_bind Proposal packet only when one ACTIVE Graph about target, its Authority revision, Blueprint revisions and dependency fingerprint are valid.', [
                'endpoint_type' => ['type' => 'string', 'const' => 'wp_post'],
                'endpoint_key' => ['type' => 'string', 'pattern' => '^[1-9][0-9]*:[1-9][0-9]*$'],
            ], ['endpoint_type', 'endpoint_key']),
            self::tool('nhk.knowledge.writer.preview', 'NHK Knowledge Writer read-only preview: enriches the request through Universal Enrichment before drafting a reader-facing response from resolved canonical subjects and eligible existing Knowledge; it does not publish or mutate canonical data.', [
                'subject' => ['type' => 'object', 'properties' => [
                    'type' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                    'entity_type' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                    'canonical_uuid' => self::uuidField(), 'uuid' => self::uuidField(),
                    'stable_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 160],
                    'query' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
                    'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
                ], 'minProperties' => 1, 'additionalProperties' => false],
                'instruction' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1000],
                'purpose' => ['type' => 'string', 'enum' => ['concise_answer', 'collector_explanation', 'article_section', 'video_description', 'media_caption', 'media_alt', 'entity_summary', 'technical_explanation']],
                'requested_facets' => ['type' => 'array', 'maxItems' => 12, 'items' => ['type' => 'string', 'enum' => \NHK\Core\Domain\Knowledge\KnowledgeFacetProfile::FACETS]],
                'depth' => ['type' => 'string', 'enum' => ['concise', 'deep']],
                'observations' => ['type' => 'array', 'maxItems' => 12, 'items' => ['type' => 'object', 'properties' => ['value' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500]], 'required' => ['value'], 'additionalProperties' => false]],
                'output_constraints' => ['type' => 'object', 'properties' => [
                    'format' => ['type' => 'string', 'enum' => ['text']],
                    'language' => ['type' => 'string', 'enum' => ['vi']],
                    'max_chars' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 4000],
                ], 'additionalProperties' => false],
            ], ['instruction']),
            self::tool('nhk.knowledge.quality-audit', 'Read-only bounded Knowledge quality audit over canonical claims. Returns privacy-safe findings, aggregate counts, deterministic cursors and planning-only repair candidates; it never mutates Knowledge, Evidence, Source or any semantic owner.', [
                'cursor' => ['type' => 'string', 'maxLength' => 191],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                'finding_filters' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string', 'enum' => ['KEEP_CANONICAL', 'DUPLICATE_OR_REUSE', 'PROCESS_CONTAMINATION', 'EDITORIAL_FRAGMENT', 'SCOPE_PROBLEM', 'PROVENANCE_GAP', 'EVIDENCE_GAP', 'ATOMIZATION_NEEDED', 'SUBJECT_UNRESOLVED', 'SUBJECT_AMBIGUOUS', 'DICTIONARY_CANDIDATE', 'RELATION_CANDIDATE', 'CONTRADICTION_REVIEW', 'QUALIFICATION_REVIEW', 'DERIVED_CONTENT_CONTAMINATION', 'INTERNAL_WORKFLOW_KNOWLEDGE', 'UNRESOLVED']]],
                'subject_id' => self::uuidField(true),
                'scope' => ['type' => 'string', 'enum' => ['entity', 'brand', 'model', 'variant', 'movement', 'specimen', 'specimen_observation', 'observation', 'editorial_experience', 'hypothesis', 'unresolved']],
                'readiness' => ['type' => 'string', 'enum' => ['READY', 'PARTIAL', 'BLOCKED']],
                'include_items' => ['type' => 'boolean'],
                'include_repair_candidates' => ['type' => 'boolean'],
            ], []),
            self::tool('nhk.dictionary.seed-audit', 'Read-only bounded Dictionary Seed v1 audit over shared structured semantic interpretation; returns privacy-safe lexical planning output and never approves or mutates a semantic owner.', [
                'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 12000],
                'source_scope' => ['type' => 'string', 'enum' => ['KNOWLEDGE', 'ARTICLE', 'ALL']],
                'cursor' => ['type' => 'string', 'maxLength' => 512],
                'source_kind' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                'source_id' => ['type' => 'string', 'maxLength' => 191],
                'source_family' => ['type' => 'string', 'maxLength' => 191],
                'locale' => ['type' => 'string', 'maxLength' => 32],
                'hints' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'object']],
                'context' => ['type' => 'object'],
                'classification_filters' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string']],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10000],
            ], []),
            self::tool('nhk.dictionary.duplicate-audit', 'Read-only bounded audit of duplicate Dictionary Entry/Form/Sense identities. It never merges, retires or repairs records.', [
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000],
                'cursor' => ['type' => 'string', 'maxLength' => 512],
            ], []),
            self::tool('nhk.system-wide.duplicate-audit', 'Read-only bounded duplicate audit across canonical owners. It never merges, retires, deletes, rekeys or applies reconciliation candidates.', [
                'owner' => ['type' => 'string', 'enum' => \NHK\Core\Application\Audit\SystemWideDuplicateAuditCoordinator::OWNERS],
                'cursor' => ['type' => 'string', 'maxLength' => 4096],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
                'include_retired' => ['type' => 'boolean'],
            ], []),
            self::tool('nhk.article.ingest', 'Resume governed reconciliation or a bounded update of an existing Article using the same idempotency key.', self::articleProperties(true), ['idempotency_key', 'intent'], true),
            self::tool('nhk.capture.ingest', 'Capture new editorial input or continue one existing Capture; classify intent before creating an Article, preserve canonical owners, reconcile typed MediaUsage bindings even without an Article, resolve bounded semantic context when required and return the current read-back.', [
                'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                'capture_id' => self::uuidField(),
                'resume_mode' => ['type' => 'string', 'enum' => ['RETRY']],
                'followup_mode' => ['type' => 'string', 'enum' => ['ATTACH_ASSETS'], 'description' => 'Required when files are attached to an existing Capture. Legacy text-only addenda continue to reject files.'],
                'resume_children' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 1,
                    'items' => ['type' => 'string', 'enum' => ['video']],
                ],
                'subject_reconciliation' => [
                    'type' => 'object',
                    'properties' => [
                        'confirmed' => ['type' => 'boolean'],
                        'candidate_uuid' => self::uuidField(),
                    ],
                    'required' => ['confirmed', 'candidate_uuid'],
                    'additionalProperties' => false,
                ],
                'purpose' => ['type' => 'string', 'enum' => ['EDITORIAL', 'AUTHORITY', 'MIXED']],
                'intent' => ['type' => 'string', 'enum' => ContentIntent::values()],
                'dictionary_owner_plan' => [
                    'type' => 'object',
                    'properties' => [
                        'operation' => ['type' => 'string', 'enum' => ['CREATE', 'ADD_FORM', 'ADD_SENSE', 'ENRICH']],
                        'term' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                        'preferred_form' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                        'form' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                        'entry_id' => self::uuidField(),
                        'sense_id' => self::uuidField(),
                        'concept_id' => self::uuidField(),
                        'semantic_type' => ['type' => 'string', 'maxLength' => 64],
                        'semantic_id' => self::uuidField(true),
                        'definition' => ['type' => 'string', 'maxLength' => 4000],
                        'enrichment_field' => ['type' => 'string', 'enum' => ['definition_refinement', 'usage_note', 'lexical_context']],
                        'context' => ['type' => 'object'],
                    ],
                    'required' => ['operation'],
                    'additionalProperties' => false,
                ],
                'dictionary_items' => [
                    'type' => 'array', 'minItems' => 1, 'maxItems' => 100,
                    'items' => ['type' => 'object', 'properties' => [
                        'item_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 80, 'pattern' => '^[a-zA-Z0-9._-]+$'],
                        'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 20000],
                        'dictionary_owner_plan' => ['type' => 'object', 'properties' => [
                            'operation' => ['type' => 'string', 'enum' => ['CREATE', 'ADD_FORM', 'ADD_SENSE', 'ENRICH']],
                            'term' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                            'preferred_form' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                            'form' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                            'definition' => ['type' => 'string', 'maxLength' => 4000],
                            'enrichment_field' => ['type' => 'string', 'enum' => ['definition_refinement', 'usage_note', 'lexical_context']],
                            'context' => ['type' => 'object'],
                        ], 'required' => ['operation'], 'additionalProperties' => false],
                    ], 'required' => ['item_key', 'text', 'dictionary_owner_plan'], 'additionalProperties' => false],
                ],
                'dry_run' => ['type' => 'boolean'],
                'relationship_operations' => [
                    'type' => 'array', 'minItems' => 1, 'maxItems' => 50,
                    'items' => ['type' => 'object', 'properties' => self::relationshipOperationProperties(), 'oneOf' => self::relationshipOperationVariants(true), 'additionalProperties' => false],
                ],
                'knowledge_repair' => ['type' => 'object', 'properties' => [
                    'canonical_knowledge_uuid' => self::uuidField(), 'expected_revision' => ['type' => 'integer', 'minimum' => 1], 'operation' => ['type' => 'string', 'enum' => ['update', 'retire']],
                    'delta' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 10000], 'claim_type' => ['type' => 'string', 'enum' => ['fact', 'specification', 'history', 'technical', 'provenance', 'other']]], 'additionalProperties' => false],
                    'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000], 'provenance' => ['type' => 'object'], 'cleanup_class' => ['type' => 'string', 'enum' => \NHK\Core\Application\Capture\KnowledgeRepairIntent::CLEANUP_CLASSES],
                ], 'required' => ['canonical_knowledge_uuid', 'expected_revision', 'operation', 'reason', 'provenance', 'cleanup_class'], 'additionalProperties' => false],
                'repair_plan' => [
                    'type' => 'object',
                    'properties' => [
                        'operations' => [
                            'type' => 'array', 'minItems' => 1, 'maxItems' => 50,
                            'items' => ['type' => 'object', 'properties' => [
                                'entity_type' => ['type' => 'string', 'enum' => ['knowledge', 'source', 'evidence']],
                                'owner_type' => ['type' => 'string', 'enum' => ['knowledge', 'source', 'evidence']],
                                'operation' => ['type' => 'string', 'enum' => ['update', 'retire']],
                                'canonical_owner_id' => self::uuidField(true),
                                'canonical_id' => self::uuidField(true),
                                'canonical_knowledge_uuid' => self::uuidField(true),
                                'target_uuid' => self::uuidField(true),
                                'expected_revision' => ['type' => 'integer', 'minimum' => 1],
                                'canonical_owner_revision' => ['type' => 'integer', 'minimum' => 1],
                                'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000],
                                'provenance' => ['type' => 'object'],
                                'cleanup_class' => ['type' => 'string', 'enum' => \NHK\Core\Application\Capture\KnowledgeRepairIntent::CLEANUP_CLASSES],
                                'payload' => ['type' => 'object'],
                                'dependency_ids' => ['type' => 'array', 'maxItems' => 50, 'items' => self::uuidField()],
                                'dependency_revisions' => ['type' => 'object'],
                                'classification' => ['type' => 'string', 'maxLength' => 64],
                            ], 'required' => ['operation'], 'additionalProperties' => false],
                        ],
                        'knowledge' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'object']],
                        'knowledge_repairs' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'object']],
                        'source_evidence' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'object']],
                        'source_evidence_reconciliation' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'object']],
                    ],
                    'required' => ['operations'],
                    'additionalProperties' => false,
                ],
                'authority_intent' => [
                    'type' => 'object',
                    'properties' => [
                        'mode' => ['type' => 'string', 'enum' => ['PLAN', 'APPLY_APPROVED_PLAN']],
                        'expected_capture_revision' => ['type' => 'integer', 'minimum' => 1],
                        'requests' => [
                            'type' => 'array',
                            'minItems' => 1,
                            'maxItems' => 20,
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'entity_type' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                                    'canonical_uuid' => self::uuidField(),
                                    'name' => ['type' => 'string', 'maxLength' => 500],
                                    'family' => ['type' => 'string', 'maxLength' => 64],
                                    'payload_delta' => ['type' => 'object'],
                                    'allow_create' => ['type' => 'boolean'],
                                ],
                                'required' => ['entity_type'],
                                'additionalProperties' => false,
                            ],
                        ],
                        'relation_intents' => [
                            'type' => 'array',
                            'minItems' => 1,
                            'maxItems' => 50,
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'source_type' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                                    'source_uuid' => self::uuidField(),
                                    'predicate' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                                    'target_type' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                                    'target_uuid' => self::uuidField(),
                                    'provenance' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                                    'reason' => ['type' => 'string', 'maxLength' => 2000],
                                ],
                                'required' => ['source_type', 'source_uuid', 'predicate', 'target_type', 'target_uuid'],
                                'additionalProperties' => false,
                            ],
                        ],
                        'relations' => [
                            'type' => 'array',
                            'minItems' => 1,
                            'maxItems' => 50,
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'source_uuid' => self::uuidField(),
                                    'predicate' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                                    'target_uuid' => self::uuidField(),
                                ],
                                'required' => ['source_uuid', 'predicate', 'target_uuid'],
                                'additionalProperties' => false,
                            ],
                        ],
                        'approved_plan_fingerprint' => ['type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$'],
                        'approved_candidate_ids' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]],
                    ],
                    'required' => ['mode'],
                    'additionalProperties' => false,
                ],
                'text' => ['type' => 'string', 'maxLength' => 20000],
                'description' => ['type' => 'string', 'maxLength' => 20000],
                'shared_description' => ['type' => 'string', 'maxLength' => 20000],
                'title' => ['type' => 'string', 'maxLength' => 500],
                'excerpt' => ['type' => 'string', 'maxLength' => 1000],
                'subject_hints' => ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1]],
                'observations' => ['type' => 'array', 'items' => ['type' => 'object']],
                'metadata' => ['type' => 'object'],
                'media' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string', 'maxLength' => 500],
                        'alt_text' => ['type' => 'string', 'maxLength' => 500],
                        'caption' => ['type' => 'string', 'maxLength' => 1000],
                        'description' => ['type' => 'string', 'maxLength' => 2000],
                        'seo_slug' => ['type' => 'string', 'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$'],
                    ],
                    'additionalProperties' => false,
                ],
                'items' => ['type' => 'array', 'items' => ['type' => 'object']],
                'asset_inputs' => ['type' => 'array', 'maxItems' => 20, 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'client_file_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                        'ordinal' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 19],
                        // Deprecated compatibility fields: historical packets
                        // may be read, but the normal uploader never emits them.
                        'name' => ['type' => 'string', 'maxLength' => 500, 'deprecated' => true],
                        'feature_requests' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500], 'deprecated' => true],
                    ],
                    'required' => ['client_file_id', 'ordinal'],
                    'additionalProperties' => false,
                ]],
                'media_ids' => ['type' => 'array', 'items' => self::uuidField()],
                'existing_media_urls' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'string', 'format' => 'uri', 'minLength' => 1]],
                'media_bindings' => ['type' => 'array', 'maxItems' => 20, 'items' => self::mediaBindingField()],
                'media_operations' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'object', 'properties' => [
                    'operation' => ['type' => 'string', 'enum' => ['update', 'add', 'replace', 'remove', 'representative_bind', 'set_featured']],
                    'media_ref' => ['type' => 'object', 'properties' => ['id' => self::uuidField(), 'stable_key' => ['type' => 'string'], 'attachment_id' => ['type' => 'integer', 'minimum' => 1], 'url' => ['type' => 'string', 'format' => 'uri']], 'additionalProperties' => false],
                    'media' => ['type' => 'object'],
                    'target' => ['type' => 'object', 'properties' => ['type' => ['type' => 'string'], 'id' => ['type' => 'string'], 'blog_id' => ['type' => 'integer', 'minimum' => 1], 'post_id' => ['type' => 'integer', 'minimum' => 1], 'stable_key' => ['type' => 'string'], 'url' => ['type' => 'string', 'format' => 'uri']], 'additionalProperties' => false],
                    'usage_id' => self::uuidField(), 'expected_usage_revision' => ['type' => 'integer', 'minimum' => 1], 'expected_revision' => ['type' => 'integer', 'minimum' => 1],
                    'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255], 'readiness' => ['type' => 'string', 'enum' => ['draft', 'ready', 'blocked']], 'provenance' => ['type' => 'object'],
                    'role' => ['type' => 'string'], 'placement_key' => ['type' => 'string', 'maxLength' => 191],
                    'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191], 'seo' => ['type' => 'object'],
                ], 'required' => ['operation', 'target'], 'additionalProperties' => false]],
                'publish' => ['type' => 'boolean'],
                'governance' => [
                    'type' => 'object',
                    'properties' => [
                        'approval_confirmed' => ['type' => 'boolean'],
                        'proposal_ids' => ['type' => 'array', 'items' => self::uuidField()],
                    ],
                    'additionalProperties' => false,
                ],
                'documentation_checkpoint' => [
                    'type' => 'object',
                    'properties' => [
                        'manifest_hash' => ['type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$'],
                        'documentation_version' => ['type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$'],
                    ],
                    'required' => ['manifest_hash', 'documentation_version'],
                    'additionalProperties' => false,
                ],
                'video' => [
                    'type' => 'object',
                    'properties' => [
                        'url' => ['type' => 'string', 'format' => 'uri', 'minLength' => 1],
                        'title' => ['type' => 'string'],
                        'metadata' => ['type' => 'object'],
                        'user_hint' => ['type' => 'string', 'maxLength' => 20000],
                        'intended_category' => ['type' => 'string', 'enum' => ['01', '02', '03', '04', '05', '06', '07', '08']],
                        'editorial_instruction' => ['type' => 'string', 'maxLength' => 20000],
                        'intended_relations' => ['type' => 'array', 'items' => ['type' => 'object']],
                    ],
                    'required' => ['url'],
                    'additionalProperties' => false,
                ],
                'files' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 20, 'items' => [
                    'type' => 'object',
                    'description' => 'OpenAI ChatGPT uploaded file reference. The connector supplies a temporary download URL and opaque file ID; the server materializes bytes into a native temporary file.',
                    'properties' => [
                        'download_url' => ['type' => 'string', 'format' => 'uri'],
                        'file_id' => ['type' => 'string', 'minLength' => 1],
                        'mime_type' => ['type' => 'string'],
                        'file_name' => ['type' => 'string'],
                    ],
                    'required' => ['download_url', 'file_id'],
                    'additionalProperties' => false,
                ]],
            ], ['idempotency_key', 'documentation_checkpoint'], true, ['openai/fileParams' => ['files']]),
            self::tool('nhk.capture.get', 'Read one existing Capture by canonical UUID, including bounded subject, owner, Media, readiness and retry diagnostics without exposing request secrets.', ['id' => self::uuidField()], ['id']),
            self::tool('nhk.capture.supplemental.read', 'Re-read a persisted supplemental plan and verify its owner receipts against canonical owners without mutating the Capture.', [
                'capture_id' => self::uuidField(),
                'fingerprint' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                'documentation_checkpoint' => ['type' => 'object', 'properties' => [
                    'manifest_hash' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                    'documentation_version' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                ], 'required' => ['manifest_hash', 'documentation_version'], 'additionalProperties' => false],
            ], ['capture_id', 'fingerprint', 'documentation_checkpoint']),
            self::tool('nhk.capture.supplemental.plan', 'Build and persist one Capture-owned cross-owner plan from registered canonical owner planners. Planning does not mutate semantic owners.', [
                'capture_id' => self::uuidField(),
                'expected_revision' => ['type' => 'integer', 'minimum' => 1],
                'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                'operations' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'owner_adapter' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
                        'operation_family' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
                        'input' => ['type' => 'object'],
                    ],
                    'required' => ['owner_adapter', 'operation_family', 'input'],
                    'additionalProperties' => false,
                ]],
                'documentation_checkpoint' => ['type' => 'object', 'properties' => [
                    'manifest_hash' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                    'documentation_version' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                ], 'required' => ['manifest_hash', 'documentation_version'], 'additionalProperties' => false],
            ], ['capture_id', 'expected_revision', 'idempotency_key', 'operations', 'documentation_checkpoint'], true),
            self::tool('nhk.capture.supplemental.approve', 'Record the authenticated owner confirmation for the exact persisted Capture supplemental fingerprint and full candidate set.', [
                'capture_id' => self::uuidField(),
                'expected_revision' => ['type' => 'integer', 'minimum' => 1],
                'fingerprint' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                'approved_candidate_ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]],
                'confirmed' => ['type' => 'boolean'],
                'documentation_checkpoint' => ['type' => 'object', 'properties' => [
                    'manifest_hash' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                    'documentation_version' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                ], 'required' => ['manifest_hash', 'documentation_version'], 'additionalProperties' => false],
            ], ['capture_id', 'expected_revision', 'fingerprint', 'approved_candidate_ids', 'confirmed', 'documentation_checkpoint'], true),
            self::tool('nhk.capture.supplemental.apply', 'Apply an owner-confirmed Capture supplemental plan through its registered canonical owner lifecycles and persist canonical read-back receipts.', [
                'capture_id' => self::uuidField(),
                'expected_revision' => ['type' => 'integer', 'minimum' => 1],
                'fingerprint' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                'documentation_checkpoint' => ['type' => 'object', 'properties' => [
                    'manifest_hash' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                    'documentation_version' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                ], 'required' => ['manifest_hash', 'documentation_version'], 'additionalProperties' => false],
            ], ['capture_id', 'expected_revision', 'fingerprint', 'documentation_checkpoint'], true),
            self::tool('nhk.capture.recover', 'Resume one existing Capture by canonical UUID and optimistic revision using the server-owned persisted request identity; never accepts or returns the original idempotency key.', [
                'capture_id' => self::uuidField(),
                'expected_revision' => ['type' => 'integer', 'minimum' => 1],
                'outcome_supersession' => [
                    'type' => 'object',
                    'properties' => [
                        'mode' => ['type' => 'string', 'enum' => ['PLAN', 'APPLY']],
                        'post_id' => ['type' => 'integer', 'minimum' => 1],
                        'confirmed' => ['type' => 'boolean'],
                        'approved_plan_fingerprint' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                    ],
                    'required' => ['mode', 'post_id'], 'additionalProperties' => false,
                ],
                'resume_children' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 1, 'items' => ['type' => 'string', 'enum' => ['video']]],
                'subject_reconciliation' => [
                    'type' => 'object',
                    'properties' => [
                        'confirmed' => ['type' => 'boolean'],
                        'candidate_uuid' => self::uuidField(),
                        'authority' => ['type' => 'string', 'enum' => ['USER_CONFIRMED_SUBJECT_RECONCILIATION', 'GOVERNED_SUBJECT_RECONCILIATION']],
                        'canonical_candidate' => [
                            'type' => 'object',
                            'properties' => [
                                'id' => self::uuidField(),
                                'type' => ['type' => 'string', 'enum' => ['brand', 'model', 'variant', 'movement', 'music', 'component', 'classification', 'specimen', 'product']],
                                'stable_key' => ['type' => 'string', 'minLength' => 1],
                                'name' => ['type' => 'string', 'minLength' => 1],
                                'revision' => ['type' => 'integer', 'minimum' => 1],
                                'match' => ['type' => 'string', 'minLength' => 1],
                            ],
                            'required' => ['id', 'type', 'stable_key', 'name', 'revision'],
                            'additionalProperties' => false,
                        ],
                    ],
                    'required' => ['confirmed', 'candidate_uuid'],
                    'additionalProperties' => false,
                ],
                'documentation_checkpoint' => [
                    'type' => 'object',
                    'properties' => ['manifest_hash' => ['type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$'], 'documentation_version' => ['type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$']],
                    'required' => ['manifest_hash', 'documentation_version'],
                    'additionalProperties' => false,
                ],
            ], ['capture_id', 'expected_revision', 'documentation_checkpoint'], true),
            self::tool('nhk.category.resolve', 'Resolve a native WordPress Category by ID, exact slug or exact name.', ['selector' => ['type' => 'object']], ['selector']),
            self::tool('nhk.category.create', 'Create or resolve one native WordPress Category idempotently.', ['name' => ['type' => 'string', 'minLength' => 1], 'slug' => ['type' => 'string'], 'parent' => ['type' => 'integer', 'minimum' => 0]], ['name'], true),
            self::tool('nhk.category.update', 'Update one native WordPress Category with optional state fingerprint CAS.', ['id' => ['type' => 'integer', 'minimum' => 1], 'changes' => ['type' => 'object'], 'expected_fingerprint' => ['type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$']], ['id', 'changes'], true),
            self::tool('nhk.category.assign', 'Assign a native Category to a WordPress Post.', ['post_id' => ['type' => 'integer', 'minimum' => 1], 'category_id' => ['type' => 'integer', 'minimum' => 1]], ['post_id', 'category_id'], true),
            self::tool('nhk.category.unassign', 'Remove a native Category from a WordPress Post.', ['post_id' => ['type' => 'integer', 'minimum' => 1], 'category_id' => ['type' => 'integer', 'minimum' => 1]], ['post_id', 'category_id'], true),
            self::tool('nhk.category.delete', 'Guardedly delete an unused native WordPress Category.', ['id' => ['type' => 'integer', 'minimum' => 1], 'allow_reassign' => ['type' => 'boolean']], ['id'], true),
            self::tool('nhk.article.draft.create', 'Create one differentiated native WordPress draft only after Article identity and overlap resolution; never publishes and returns publication blockers.', ['idempotency_key' => ['type' => 'string', 'minLength' => 1], 'title' => ['type' => 'string'], 'content' => ['type' => 'string'], 'excerpt' => ['type' => 'string'], 'author' => ['type' => 'integer', 'minimum' => 0], 'research' => ['type' => 'object'], 'subject_resolution' => ['type' => 'object']], ['idempotency_key'], true),
            self::tool('nhk.article.draft.update', 'Optimistically update one eligible native WordPress draft with a state token.', ['post_id' => ['type' => 'integer', 'minimum' => 1], 'fields' => ['type' => 'object'], 'expected_state_token' => ['type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$']], ['post_id', 'fields', 'expected_state_token'], true),
            self::tool('nhk.article.publish', 'Publish one native WordPress Post only after the ArticlePublicationGate passes.', ['post_id' => ['type' => 'integer', 'minimum' => 1], 'expected_state_token' => ['type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1], 'evidence' => ['type' => 'object']], ['post_id', 'expected_state_token', 'idempotency_key', 'evidence'], true),
            self::tool('nhk.article.publish.review', 'Evaluate one native WordPress Post and return PASS, OWNER_REVIEW_REQUIRED or SYSTEM_BLOCKED before publication.', ['post_id' => ['type' => 'integer', 'minimum' => 1], 'expected_state_token' => ['type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1], 'evidence' => ['type' => 'object']], ['post_id', 'expected_state_token', 'idempotency_key', 'evidence'], true),
            self::tool('nhk.article.publish.approve', 'Approve the exact eligible publication exception and continue controlled native publication.', ['post_id' => ['type' => 'integer', 'minimum' => 1], 'expected_state_token' => ['type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1], 'decision_id' => ['type' => 'string', 'minLength' => 1], 'affirmation' => ['type' => 'string', 'minLength' => 1], 'evidence' => ['type' => 'object']], ['post_id', 'expected_state_token', 'idempotency_key', 'decision_id', 'affirmation', 'evidence'], true),
            self::tool('nhk.article.trash', 'Move one native WordPress Post to trash with state-token CAS.', ['post_id' => ['type' => 'integer', 'minimum' => 1], 'expected_state_token' => ['type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1]], ['post_id', 'expected_state_token', 'idempotency_key'], true),
            self::tool('nhk.article.restore', 'Restore one trashed native WordPress Post to draft with state-token CAS.', ['post_id' => ['type' => 'integer', 'minimum' => 1], 'expected_state_token' => ['type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1]], ['post_id', 'expected_state_token', 'idempotency_key'], true),
            self::tool('nhk.entity.get', 'Read one active Authority entity by type and UUID.', ['type' => ['type' => 'string', 'minLength' => 1], 'id' => self::uuidField()], ['type', 'id']),
            self::tool('nhk.media.get', 'Read one active Media identity, public assets and active MediaUsage read-back. Each usage includes usage_id, media_id, target_type/target_id, role, placement_key, sort_order, active and the current revision; use that revision as expected_usage_revision for replace/remove.', ['id' => self::uuidField()], ['id']),
            self::tool('nhk.media.update', 'Create a governed Proposal to repair bounded metadata on one existing canonical Media. The binary, Media identity, MediaAsset records and MediaUsage rows are never replaced or rewritten.', [
                'media_ref' => ['type' => 'object', 'properties' => [
                    'id' => self::uuidField(),
                    'stable_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                    'attachment_id' => ['type' => 'integer', 'minimum' => 1],
                ], 'minProperties' => 1, 'additionalProperties' => false],
                'expected_revision' => ['type' => 'integer', 'minimum' => 1],
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'readiness' => ['type' => 'string', 'enum' => ['draft', 'ready', 'blocked']],
                'provenance' => ['type' => 'object'],
                'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
            ], ['media_ref', 'expected_revision', 'idempotency_key'], true),
            self::tool('nhk.media.binding.get', 'Read one durable Media binding operation receipt by operation_id or idempotency_key.', ['operation_id' => self::uuidField(), 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]], []),
            self::tool('nhk.media.bind', 'Bind an existing canonical Media to one exact Authority Entity as a contextual representative usage with durable idempotency and final read-back. USER_EXPLICIT/PINNED uses the placement boundary; SYSTEM_AUTO/AUTO is wrapped in the shared Governance representative_bind Proposal flow.', [
                'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                'media' => ['type' => 'object', 'properties' => ['id' => self::uuidField(), 'stable_key' => ['type' => 'string'], 'attachment_id' => ['type' => 'integer', 'minimum' => 1], 'url' => ['type' => 'string', 'format' => 'uri']], 'additionalProperties' => false],
                'target' => ['type' => 'object', 'properties' => ['type' => ['type' => 'string', 'minLength' => 1], 'id' => self::uuidField(), 'stable_key' => ['type' => 'string']], 'required' => ['type'], 'additionalProperties' => false],
                'role' => ['type' => 'string', 'enum' => ['representative']],
                'selection_source' => ['type' => 'string', 'enum' => ['USER_EXPLICIT', 'SYSTEM_AUTO']],
                'selection_policy' => ['type' => 'string', 'enum' => ['PINNED', 'AUTO']],
                'seo' => ['type' => 'object', 'properties' => ['alt_text' => ['type' => 'string', 'maxLength' => 1000], 'caption' => ['type' => 'string', 'maxLength' => 2000], 'title' => ['type' => 'string', 'maxLength' => 255]], 'additionalProperties' => false],
            ], ['idempotency_key', 'media', 'target'], true),
            self::tool('nhk.media.usage', 'Create one governed MediaUsage add, replace, remove or representative binding operation. For replace/remove, first call nhk.media.get and use the exact active usage_id plus its current revision as expected_usage_revision; never guess the revision. The target is exact; policy, proposal, eligibility, Controlled Apply and canonical read-back remain the shared Governance pipeline.', [
                'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                'operation' => ['type' => 'string', 'enum' => ['add', 'replace', 'remove', 'representative_bind']],
                'media' => ['type' => 'object', 'properties' => ['id' => self::uuidField()], 'required' => ['id'], 'additionalProperties' => false],
                'target' => ['type' => 'object', 'properties' => ['type' => ['type' => 'string', 'minLength' => 1], 'id' => ['type' => 'string', 'minLength' => 1], 'post_id' => ['type' => 'integer', 'minimum' => 1], 'blog_id' => ['type' => 'integer', 'minimum' => 1], 'stable_key' => ['type' => 'string']], 'required' => ['type'], 'additionalProperties' => false],
                'usage_id' => self::uuidField(),
                'expected_usage_revision' => ['type' => 'integer', 'minimum' => 1],
                'role' => ['type' => 'string', 'enum' => ['featured_primary', 'inline_primary', 'inline_supporting', 'representative', 'evidence', 'technical_detail']],
                'placement_key' => ['type' => 'string', 'maxLength' => 191],
                'selection_source' => ['type' => 'string', 'enum' => ['USER_EXPLICIT', 'SYSTEM_AUTO']],
                'selection_policy' => ['type' => 'string', 'enum' => ['PINNED', 'AUTO']],
                'seo' => ['type' => 'object'],
            ], ['idempotency_key', 'operation', 'media', 'target'], true),
            self::tool('nhk.media.upload-batch', 'Upload one or more image files through the canonical multipart WordPress attachment and governed Media boundary.', [
                'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                'files' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 20, 'items' => [
                    'type' => 'object',
                    'format' => 'binary',
                    'description' => 'Native multipart file part. Binary bytes are transported out-of-band; base64 and paths are not accepted.',
                ]],
                'metadata' => ['type' => 'object'],
                'items' => ['type' => 'array', 'items' => ['type' => 'object']],
            ], ['idempotency_key', 'files'], true),
            self::tool('nhk.media.widget-upload', 'Materialize a structured ChatGPT provided-file reference through the canonical image attachment and Media boundary. The file object is authenticated by the capability-gated transport; its download URL is independently checked for HTTPS, public pinned destinations and image safety. This tool does not perform semantic reconciliation.', [
                'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                'files' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 20, 'items' => [
                    'type' => 'object',
                    'description' => 'OpenAI ChatGPT uploaded file reference. The server accepts only a trusted HTTPS download URL and file ID.',
                    'properties' => [
                        'download_url' => ['type' => 'string', 'format' => 'uri'],
                        'file_id' => ['type' => 'string', 'minLength' => 1],
                        'mime_type' => ['type' => 'string'],
                        'file_name' => ['type' => 'string'],
                        'ordinal' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 19],
                        'media' => ['type' => 'object', 'properties' => [
                            'title' => ['type' => 'string', 'maxLength' => 255],
                            'alt_text' => ['type' => 'string', 'maxLength' => 1000],
                            'caption' => ['type' => 'string', 'maxLength' => 2000],
                            'description' => ['type' => 'string', 'maxLength' => 2000],
                        ], 'additionalProperties' => false],
                    ],
                    'required' => ['download_url', 'file_id'],
                    'additionalProperties' => false,
                ]],
                'metadata' => [
                    'type' => 'object',
                    'properties' => ['description' => ['type' => 'string', 'maxLength' => 500]],
                    'additionalProperties' => false,
                ],
                'items' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 20, 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'client_file_id' => ['type' => 'string', 'minLength' => 1],
                        'filename' => ['type' => 'string', 'maxLength' => 191],
                        'sort_order' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 19],
                        'ordinal' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 19],
                        'media' => ['type' => 'object', 'properties' => [
                            'title' => ['type' => 'string', 'maxLength' => 500],
                            'alt_text' => ['type' => 'string', 'maxLength' => 1000],
                            'caption' => ['type' => 'string', 'maxLength' => 2000],
                            'description' => ['type' => 'string', 'maxLength' => 2000],
                            'seo_slug' => ['type' => 'string', 'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$'],
                        ], 'additionalProperties' => false],
                    ],
                    'additionalProperties' => false,
                ]],
            ], ['idempotency_key', 'files'], true),
            self::tool('nhk.media.upload-widget.open', 'Open the NHK image uploader UI. Upload results remain physical Media records until a canonical Capture flow reuses their Media IDs.', [], [], false, ['ui' => ['resourceUri' => 'ui://nhk/image-upload/v4.html', 'visibility' => ['model', 'app']], 'openai/outputTemplate' => 'ui://nhk/image-upload/v4.html']),
            self::tool('nhk.media.ingest', 'Ingest governed Media metadata, or bind one already-uploaded WordPress image attachment into the canonical Media lifecycle without semantic inference.', [
                'stable_key' => ['type' => 'string', 'minLength' => 1, 'pattern' => '^[a-z0-9][a-z0-9._:-]{0,190}$'],
                'name' => ['type' => 'string', 'minLength' => 1],
                'readiness' => ['type' => 'string', 'enum' => ['draft', 'ready', 'blocked']],
                'provenance' => ['type' => 'object'],
                'assets' => ['type' => 'array', 'items' => self::mediaAssetField()],
                'usages' => ['type' => 'array', 'items' => self::mediaUsageField()],
                'file' => [
                    'type' => 'object',
                    'format' => 'binary',
                    'description' => 'Direct multipart file attachment. Send a file parameter; base64 and data URLs are not accepted.',
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'type' => ['type' => 'string'],
                        'size' => ['type' => 'integer', 'minimum' => 0],
                    ],
                    'additionalProperties' => false,
                ],
                'filename' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                'max_width' => ['type' => 'integer', 'minimum' => 1, 'maximum' => \NHK\Core\Application\Media\PublicImageSizingPolicy::MAX_LONG_EDGE],
                'max_height' => ['type' => 'integer', 'minimum' => 1, 'maximum' => \NHK\Core\Application\Media\PublicImageSizingPolicy::MAX_LONG_EDGE],
                'quality' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ], ['name'], true),
            self::tool('nhk.media.attachment.get', 'Read back one WordPress image attachment and its generated derivatives after file ingest.', ['attachment_id' => ['type' => 'integer', 'minimum' => 1]], ['attachment_id']),
            self::tool('nhk.video.ingest', 'Create a governed canonical external Video reference from a validated YouTube URL.', [
                'url' => ['type' => 'string', 'format' => 'uri', 'minLength' => 1],
                'title' => ['type' => 'string'],
                'metadata' => ['type' => 'object'],
                'thumbnail_media_id' => self::uuidField(true),
                'user_hint' => ['type' => 'string', 'maxLength' => 20000],
                'intended_category' => ['type' => 'string', 'enum' => ['01', '02', '03', '04', '05', '06', '07', '08']],
                'editorial_instruction' => ['type' => 'string', 'maxLength' => 20000],
                'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                'intended_relations' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'target_id' => self::uuidField(),
                            'target_type' => ['type' => 'string', 'minLength' => 1],
                            'predicate' => ['type' => 'string', 'enum' => ['about']],
                            'origin' => ['type' => 'string', 'enum' => ['EXPLICIT_USER_RELATION']],
                            'evidence_refs' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'object', 'properties' => ['evidence_id' => self::uuidField()], 'required' => ['evidence_id'], 'additionalProperties' => false]],
                            'reason' => ['type' => 'string'],
                            'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                        ],
                        'required' => ['target_id', 'target_type', 'evidence_refs'],
                        'additionalProperties' => false,
                    ],
                ],
            ], ['url'], true),
            self::tool('nhk.video.source.refresh', 'Create a bounded governed Proposal to refresh only the persisted YouTube source snapshot for one canonical Video. No Video identity, editorial or relation fields are accepted.', [
                'video_id' => self::uuidField(),
                'expected_revision' => ['type' => 'integer', 'minimum' => 1],
                'expected_source_revision' => ['type' => 'integer', 'minimum' => 0],
                'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
            ], ['video_id', 'expected_revision', 'idempotency_key'], true),
            self::tool('nhk.video.get', 'Read one active canonical external Video reference.', ['id' => self::uuidField()], ['id']),
            self::tool('nhk.video.frontend.reconcile', 'Reconcile one existing canonical Video against the frontend projection and the exact archive/detail/home read sources. This never ingests, retries Capture or creates a Video/Public Identity.', [
                'video_owner_id' => self::uuidField(),
                'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                'confirmed' => ['type' => 'boolean'],
            ], ['video_owner_id', 'idempotency_key', 'confirmed'], true),
            self::tool('nhk.knowledge.get', 'Read one active Knowledge claim with public evidence.', ['id' => self::uuidField()], ['id']),
            self::tool('nhk.source.get', 'Read one active public Knowledge source with public evidence.', ['id' => self::uuidField()], ['id']),
            self::tool('nhk.evidence.get', 'Read one active public Knowledge evidence citation.', ['id' => self::uuidField()], ['id']),
            self::tool('nhk.knowledge.ingest', 'Create a governed atomic Knowledge claim with provenance.', [
                'stable_key' => ['type' => 'string', 'minLength' => 1, 'pattern' => '^[a-z0-9][a-z0-9._:-]{0,190}$'],
                'text' => ['type' => 'string', 'minLength' => 1],
                'claim_type' => ['type' => 'string', 'enum' => ['fact', 'specification', 'history', 'technical', 'provenance', 'other']],
                'provenance' => ['type' => 'object'],
            ], ['stable_key', 'text'], true),
            self::tool('nhk.source.ingest', 'Create a governed Knowledge source with a durable locator and metadata.', [
                'stable_key' => ['type' => 'string', 'minLength' => 1, 'pattern' => '^[a-z0-9][a-z0-9._:-]{0,190}$'],
                'title' => ['type' => 'string', 'minLength' => 1],
                'source_type' => ['type' => 'string', 'enum' => ['publication', 'website', 'archive', 'catalog', 'interview', 'other']],
                'locator' => ['type' => 'string'],
                'visibility' => ['type' => 'string', 'enum' => ['PUBLIC', 'PRIVATE', 'HIDDEN']],
                'metadata' => ['type' => 'object'],
            ], ['stable_key', 'title'], true),
            self::tool('nhk.evidence.ingest', 'Create governed evidence linking an existing claim to an existing source.', [
                'claim_id' => self::uuidField(),
                'source_id' => self::uuidField(),
                'excerpt' => ['type' => 'string', 'minLength' => 1],
                'relation' => ['type' => 'string', 'enum' => ['supports', 'contradicts', 'qualifies']],
                'locator' => ['type' => 'string'],
                'visibility' => ['type' => 'string', 'enum' => ['PUBLIC', 'PRIVATE', 'HIDDEN']],
                'metadata' => ['type' => 'object'],
            ], ['claim_id', 'source_id', 'excerpt'], true),
            self::tool('nhk.public-url.audit', 'Audit all canonical public URL owners, or one exact owner_id, and return deterministic KEEP, ALLOCATE, CHANGE or BLOCKED decisions without writing data.', ['owner_id' => self::uuidField()], []),
            self::tool('nhk.public-url.reproject', 'Apply the pre-public canonical URL reprojection for exactly one owner_id only after a clean scoped audit, explicit confirmation and idempotency binding, then run canonical read-back.', ['owner_id' => self::uuidField(), 'idempotency_key' => ['type' => 'string', 'minLength' => 1], 'pre_public_confirmed' => ['type' => 'boolean']], ['owner_id', 'idempotency_key', 'pre_public_confirmed'], true),
            self::tool('nhk.proposal.create', 'Create a governed semantic proposal.', [
                'operation' => ['type' => 'string', 'enum' => self::governedOperations()],
                'entity_type' => ['type' => 'string'],
                'subject_id' => ['type' => 'string'],
                'payload' => ['type' => 'object'],
                'expected_revision' => ['type' => 'integer', 'minimum' => 1],
                'target_uuid' => self::uuidField(true),
                'dependency_ids' => ['type' => 'array', 'items' => self::uuidField()],
                'content_fingerprint' => ['type' => 'string'],
                'dependency_fingerprint' => ['type' => 'string'],
                'idempotency_key' => ['type' => 'string'],
            ], ['operation', 'payload'], true),
            self::tool('nhk.proposal.submit', 'Submit a governed proposal for review.', ['id' => self::uuidField()], ['id'], true),
            self::tool('nhk.proposal.review', 'Read a governed proposal and its approval binding fingerprints.', ['id' => self::uuidField()], ['id']),
            self::tool('nhk.proposal.discover', 'Read exact governed proposal discovery fields by one bounded selector.', [
                'proposal_id' => self::uuidField(true),
                'capture_id' => self::uuidField(true),
                'entity_type' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                'entity_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
            ], []),
            self::tool('nhk.proposal.approve', 'Approve a governed proposal with binding fingerprints.', ['id' => self::uuidField(), 'content_fingerprint' => ['type' => 'string'], 'dependency_fingerprint' => ['type' => 'string']], ['id', 'content_fingerprint', 'dependency_fingerprint'], true),
            self::tool('nhk.proposal.reject', 'Reject a governed proposal.', ['id' => self::uuidField()], ['id'], true),
            self::tool('nhk.proposal.eligibility', 'Check whether a proposal is eligible for controlled apply.', ['id' => self::uuidField()], ['id']),
            self::tool('nhk.proposal.apply', 'Apply an eligible proposal through the Governance boundary.', ['id' => self::uuidField()], ['id'], true),
        ];
    }

    public static function isGoverned(string $tool): bool
    {
        foreach (self::tools() as $definition) if ($definition['name'] === $tool) return $definition['governed'];
        return false;
    }

    public static function hasExecutableDispatchHandler(string $tool): bool
    {
        return self::has($tool) && McpDispatchRegistry::hasHandler($tool);
    }

    /** @return list<string> */
    public static function executableToolNames(): array
    {
        return McpDispatchRegistry::toolNames();
    }

    public static function has(string $tool): bool
    {
        foreach (self::tools() as $definition) if ($definition['name'] === $tool) return true;
        return false;
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_column(self::tools(), 'name');
    }

    public static function schemaHash(string $toolName): string
    {
        foreach (self::tools() as $tool) if (($tool['name'] ?? '') === $toolName) return hash('sha256', self::canonicalJson((array) ($tool['inputSchema'] ?? [])));
        return '';
    }

    /** @return array<string,string> */
    public static function schemaHashes(): array
    {
        $hashes = [];
        foreach (self::names() as $name) $hashes[$name] = self::schemaHash($name);
        return $hashes;
    }

    private static function tool(string $name, string $description, array $properties, array $required, bool $governed = false, array $connectorMeta = []): array
    {
        $surface = SingleEntryPointPolicy::surface($name);
        if ($surface === 'canonical') {
            $description = '[CANONICAL ENTRY POINT] ' . $description;
        } elseif ($surface === 'governed_publication_continuation') {
            $description = '[GOVERNED PUBLICATION CONTINUATION] Existing Capture-owned Article only. ' . $description;
        } elseif ($surface === 'internal_admin_only') {
            $description = '[INTERNAL/ADMIN ONLY] New submissions must use nhk.capture.ingest. ' . $description;
        } elseif ($surface === 'deprecated') {
            $description = '[DEPRECATED COMPATIBILITY ALIAS] Use nhk.documentation.*. ' . $description;
        }
        $schema = isset($properties['__schema']) && is_array($properties['__schema'])
            ? $properties['__schema']
            : ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false];
        if (isset($properties['__schema'])) $schema['required'] = $required;
        $definition = [
            'name' => $name,
            'description' => $description,
            'inputSchema' => $schema,
            'kind' => $governed ? 'mutation' : 'read',
            'governed' => $governed,
            'surface' => $surface,
            'dispatch' => McpDispatchRegistry::handlerKey($name),
        ];
        if ($connectorMeta !== []) $definition['connectorMeta'] = $connectorMeta;
        return $definition;
    }

    private static function canonicalJson(mixed $value): string
    {
        if (is_array($value)) {
            if (array_is_list($value)) return '[' . implode(',', array_map([self::class, 'canonicalJson'], $value)) . ']';
            ksort($value);
            $pairs = [];
            foreach ($value as $key => $item) $pairs[] = json_encode((string) $key, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ':' . self::canonicalJson($item);
            return '{' . implode(',', $pairs) . '}';
        }
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: 'null';
    }

    /** @return array{type:string|list<string>,format:string,pattern:string} */
    private static function uuidField(bool $nullable = false): array
    {
        return ['type' => $nullable ? ['string', 'null'] : 'string', 'format' => 'uuid', 'pattern' => '^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[1-8][0-9A-Fa-f]{3}-[89ABab][0-9A-Fa-f]{3}-[0-9A-Fa-f]{12}$'];
    }

    /** @return array{type:string,properties:array<string,array>,required:list<string>,additionalProperties:bool} */
    private static function endpointReferenceField(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'type' => ['type' => 'string', 'minLength' => 1],
                'id' => self::uuidField(),
            ],
            'required' => ['type', 'id'],
            'additionalProperties' => false,
        ];
    }

    private static function mediaAssetField(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'kind' => ['type' => 'string', 'enum' => ['original', 'derivative']],
                'storage_key' => ['type' => 'string', 'minLength' => 1],
                'original_filename' => ['type' => 'string'],
                'checksum' => ['type' => 'string', 'pattern' => '^[0-9A-Fa-f]{64}$'],
                'mime_type' => ['type' => 'string', 'minLength' => 1],
                'byte_size' => ['type' => 'integer', 'minimum' => 0],
                'width' => ['type' => 'integer', 'minimum' => 1],
                'height' => ['type' => 'integer', 'minimum' => 1],
                'visibility' => ['type' => 'string', 'enum' => ['PUBLIC', 'PRIVATE', 'HIDDEN']],
                'metadata' => ['type' => 'object'],
                'wordpress_attachment_id' => ['type' => 'integer', 'minimum' => 1],
            ],
            'required' => ['kind', 'storage_key', 'checksum', 'mime_type', 'byte_size'],
            'additionalProperties' => false,
        ];
    }

    private static function mediaUsageField(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'endpoint_type' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,63}$'],
                'endpoint_key' => ['type' => 'string', 'minLength' => 1],
                'role' => ['type' => 'string', 'enum' => ['featured_primary', 'inline_primary', 'inline_supporting', 'featured', 'inline', 'gallery', 'thumbnail', 'source', 'representative', 'evidence', 'technical_detail']],
                'sort_order' => ['type' => 'integer', 'minimum' => 0],
            ],
            'required' => ['endpoint_type', 'endpoint_key', 'role'],
            'additionalProperties' => false,
        ];
    }

    private static function mediaBindingField(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                'media_ref' => ['type' => 'object', 'properties' => ['item_index' => ['type' => 'integer', 'minimum' => 0], 'media_id' => self::uuidField()], 'additionalProperties' => false],
                'target' => ['type' => 'object', 'properties' => ['type' => ['type' => 'string', 'minLength' => 1], 'id' => self::uuidField(), 'stable_key' => ['type' => 'string']], 'required' => ['type'], 'additionalProperties' => false],
                'role' => ['type' => 'string', 'enum' => ['representative']],
                'selection_source' => ['type' => 'string', 'enum' => ['USER_EXPLICIT', 'SYSTEM_AUTO']],
                'selection_policy' => ['type' => 'string', 'enum' => ['PINNED', 'AUTO']],
                'seo' => ['type' => 'object', 'properties' => ['alt_text' => ['type' => 'string', 'maxLength' => 1000], 'caption' => ['type' => 'string', 'maxLength' => 2000], 'title' => ['type' => 'string', 'maxLength' => 255]], 'additionalProperties' => false],
            ],
            'required' => ['media_ref', 'target'],
            'additionalProperties' => false,
        ];
    }

    /** @return array<string,mixed> */
    private static function relationshipListFiltersField(): array
    {
        return ['oneOf' => [
            ['type' => 'object', 'properties' => ['relationship_kind' => ['const' => 'graph'], 'state' => ['type' => 'string'], 'predicate' => ['type' => 'string'], 'source_type' => ['type' => 'string'], 'source_id' => ['type' => 'string'], 'target_type' => ['type' => 'string'], 'target_id' => ['type' => 'string']], 'additionalProperties' => false],
            ['type' => 'object', 'properties' => ['relationship_kind' => ['const' => 'media_usage'], 'endpoint_type' => ['type' => 'string'], 'endpoint_key' => ['type' => 'string'], 'role' => ['type' => 'string']], 'required' => ['relationship_kind'], 'additionalProperties' => false],
            ['type' => 'object', 'properties' => ['relationship_kind' => ['const' => 'evidence'], 'claim_uuid' => self::uuidField(true), 'source_uuid' => self::uuidField(true)], 'required' => ['relationship_kind'], 'additionalProperties' => false],
        ]];
    }

    /** @return list<array<string,mixed>> */
    private static function relationshipGetVariants(): array
    {
        return [
            ['type' => 'object', 'properties' => ['id' => self::uuidField(), 'relationship_kind' => ['const' => 'graph'], 'context' => ['type' => 'object']], 'required' => ['id'], 'additionalProperties' => false],
            ['type' => 'object', 'properties' => ['id' => self::uuidField(), 'relationship_kind' => ['const' => 'media_usage'], 'context' => ['type' => 'object']], 'required' => ['id', 'relationship_kind'], 'additionalProperties' => false],
            ['type' => 'object', 'properties' => ['id' => self::uuidField(), 'relationship_kind' => ['const' => 'evidence'], 'context' => ['type' => 'object']], 'required' => ['id', 'relationship_kind'], 'additionalProperties' => false],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function relationshipPreviewVariants(): array
    {
        return self::relationshipOperationVariants(false);
    }

    /** @return array<string,array<string,mixed>> */
    private static function relationshipOperationProperties(): array
    {
        $properties = [
            // Keep a discriminator-safe fallback projection for connectors
            // that inspect only `properties`; the executable oneOf below is
            // still authoritative for the full branch contract.
            'operation' => ['type' => 'string', 'enum' => ['ADD', 'REPLACE', 'REMOVE', 'REACTIVATE', 'REPRESENTATIVE_BIND', 'CREATE', 'UPDATE', 'RETIRE']],
            'relationship_kind' => ['type' => 'string', 'enum' => ['graph', 'media_usage', 'evidence']],
            'provenance' => ['oneOf' => [['type' => 'string'], ['type' => 'object']]],
        ];
        foreach (self::relationshipOperationVariants(true) as $variant) {
            foreach ((array) ($variant['properties'] ?? []) as $key => $schema) {
                if (in_array($key, ['operation', 'relationship_kind', 'provenance'], true)) continue;
                $properties[$key] ??= $schema;
            }
        }
        return $properties;
    }

    /** @return list<array<string,mixed>> */
    private static function relationshipOperationVariants(bool $capture): array
    {
        $graph = [
            'type' => 'object', 'properties' => [
                'operation' => ['type' => 'string', 'enum' => ['ADD', 'REPLACE', 'REMOVE', 'REACTIVATE']],
                'relationship_kind' => ['const' => 'graph'], 'source' => self::endpointReferenceField(), 'predicate' => ['type' => 'string', 'minLength' => 1], 'target' => self::endpointReferenceField(),
                'current_relation_id' => self::uuidField(true), 'expected_edge_revision' => ['type' => 'integer', 'minimum' => 1], 'expected_revision' => ['type' => 'integer', 'minimum' => 1],
                'scope_code' => ['type' => 'string', 'minLength' => 1], 'provenance' => ['type' => 'string'], 'evidence_refs' => ['type' => 'array', 'items' => ['type' => 'object']], 'reason' => ['type' => 'string'], 'preview_fingerprint' => ['type' => 'string'], 'registry_hash' => ['type' => 'string'], 'dependency_revisions' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer', 'minimum' => 1]],
            ], 'required' => ['operation', 'source', 'predicate', 'target'], 'additionalProperties' => false,
        ];
        $media = [
            'type' => 'object', 'properties' => [
                'operation' => ['type' => 'string', 'enum' => ['ADD', 'REPLACE', 'REMOVE', 'REPRESENTATIVE_BIND']], 'relationship_kind' => ['const' => 'media_usage'],
                'media' => self::endpointReferenceField(), 'target' => self::endpointReferenceField(), 'role' => ['type' => 'string', 'minLength' => 1], 'placement_key' => ['type' => 'string', 'minLength' => 1],
                'usage_id' => self::uuidField(true), 'expected_usage_revision' => ['type' => 'integer', 'minimum' => 1], 'expected_revision' => ['type' => 'integer', 'minimum' => 1], 'provenance' => ['type' => 'object'], 'reason' => ['type' => 'string'],
            ], 'required' => ['operation', 'relationship_kind', 'media', 'target'], 'additionalProperties' => false,
        ];
        $evidence = [
            'type' => 'object', 'properties' => [
                'operation' => ['type' => 'string', 'enum' => ['CREATE', 'UPDATE', 'RETIRE', 'REACTIVATE']], 'relationship_kind' => ['const' => 'evidence'],
                'evidence_uuid' => self::uuidField(true), 'expected_evidence_revision' => ['type' => 'integer', 'minimum' => 1], 'expected_revision' => ['type' => 'integer', 'minimum' => 1],
                'claim_uuid' => self::uuidField(), 'claim_revision' => ['type' => 'integer', 'minimum' => 1], 'source_uuid' => self::uuidField(), 'source_revision' => ['type' => 'integer', 'minimum' => 1],
                'relation' => ['type' => 'string', 'enum' => ['supports', 'contradicts', 'qualifies']], 'excerpt' => ['type' => 'string'], 'locator' => ['type' => 'string'], 'payload' => ['type' => 'object'], 'metadata' => ['type' => 'object'], 'reason' => ['type' => 'string'],
            ], 'required' => ['operation', 'relationship_kind', 'claim_uuid', 'claim_revision', 'source_uuid', 'source_revision'], 'additionalProperties' => false,
        ];
        return [$graph, $media, $evidence];
    }

    /** @return array<string,array<string,mixed>> */
    private static function articleProperties(bool $includeIdempotency): array
    {
        $properties = [
            'operation_id' => self::uuidField(true),
            'intent' => ['type' => 'string', 'enum' => ['reconcile', 'create', 'update']],
            'target_wp_post' => [
                'type' => 'object',
                'properties' => [
                    'endpoint_type' => ['type' => 'string', 'enum' => ['wp_post']],
                    'endpoint_key' => ['type' => 'string', 'pattern' => '^[1-9][0-9]*:[1-9][0-9]*$'],
                ],
                'required' => ['endpoint_type', 'endpoint_key'],
                'additionalProperties' => false,
            ],
            'expected_editorial_state' => [
                'type' => 'object',
                'properties' => ['state_token' => ['type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$']],
                'required' => ['state_token'],
                'additionalProperties' => false,
            ],
            'semantic_bundle' => [
                'type' => 'object',
                'properties' => ['commands' => ['type' => 'array', 'items' => self::articleCommandField()]],
                'required' => ['commands'],
                'additionalProperties' => false,
            ],
            'media_context' => [
                'type' => 'object',
                'properties' => [
                    'subject' => ['type' => 'string'],
                    'preferred_view' => ['type' => 'string'],
                    'keyword_groups' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'planned_title' => ['type' => 'string'],
                    'planned_filename_stem' => ['type' => 'string'],
                    'planned_alt_intent' => ['type' => 'string'],
                    'preferred_aspect' => ['type' => 'string'],
                    'minimum_width' => ['type' => 'integer', 'minimum' => 1],
                    'minimum_height' => ['type' => 'integer', 'minimum' => 1],
                    'focal_point_expected' => ['type' => 'boolean'],
                ],
                'additionalProperties' => false,
            ],
            'article_media' => [
                'type' => 'object',
                'properties' => [
                    'selected' => ['type' => 'object'],
                    'supporting_media_ids' => ['type' => 'array', 'items' => self::uuidField()],
                ],
                'additionalProperties' => false,
            ],
            'editorial_update' => [
                'type' => 'object',
                'properties' => [
                    'fields' => ['type' => 'object', 'description' => 'Partial native editorial delta; omitted title/body/excerpt/slug are preserved.'],
                ],
                'required' => ['fields'],
                'additionalProperties' => false,
            ],
        ];
        $properties['research_topic'] = ['type' => 'string', 'minLength' => 1, 'maxLength' => 500];
        $properties['research_subject'] = ['type' => 'object'];
        if ($includeIdempotency) $properties['idempotency_key'] = ['type' => 'string', 'minLength' => 1, 'maxLength' => 191];
        return $properties;
    }

    /** @return array<string,mixed> */
    private static function articleCommandField(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'slot' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                'operation' => ['type' => 'string', 'enum' => self::governedOperations()],
                'entity_type' => ['type' => 'string', 'minLength' => 1],
                'subject_id' => ['type' => 'string', 'minLength' => 1],
                'target_uuid' => self::uuidField(true),
                'expected_revision' => ['type' => 'integer', 'minimum' => 1],
                'payload' => ['type' => 'object'],
                'dependency_slots' => ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1]],
            ],
            'required' => ['slot', 'operation', 'entity_type', 'subject_id', 'expected_revision', 'payload'],
            'additionalProperties' => false,
        ];
    }

    /** @return list<string> */
    public static function governedOperations(): array
    {
        return ['create', 'ingest', 'score_admit', 'relation_create', 'rekey', 'merge', 'rename', 'update', 'source_refresh', 'retire', 'reactivate', 'collector_facet_update', 'relation_retire', 'relation_reactivate', 'subject_bind'];
    }
}
