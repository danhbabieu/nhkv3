<?php
declare(strict_types=1);

namespace NHK\Core\Application\Mcp;

use NHK\Core\Application\Graph\RelationshipOwnerContract;
use NHK\Core\Shared\Encoding\Utf8String;

final class McpAbilityRegistration
{
    private const CATEGORY = 'nhk-v3-content-operations';
    public const MCP_APP_DIAGNOSTICS_ABILITY = 'nhk-v3/mcp-app-diagnostics';

    /** @var list<string> */
    private const EASY_MCP_OPERATOR_ALLOWED_TOOL_PATTERNS = [
        'wp_ability_core_*',
        'wp_ability_nhk_v3_*',
        'wp_get_*',
        'wp_list_*',
        'wp_search_*',
        'wp_count_*',
    ];

    /** @var list<string> Explicit internal/admin lifecycle opt-ins only. */
    private const EASY_MCP_EXPLICIT_INTERNAL_ABILITIES = [
        // Narrow, capability-gated continuation for an existing Capture-owned
        // draft; this is not a generic WordPress writer.
        'nhk-v3/article-draft-create',
        'nhk-v3/article-draft-update',
        'nhk-v3/article-trash',
        'nhk-v3/article-restore',
        'nhk-v3/article-publish-approve',
        'nhk-v3/article-publish',
        'nhk-v3/public-url-reproject',
        'nhk-v3/video-frontend-reconcile',
        'nhk-v3/media-widget-upload',
        'nhk-v3/media-update',
        'nhk-v3/media-bind',
        'nhk-v3/media-usage',
        'nhk-v3/proposal-submit',
        'nhk-v3/proposal-approve',
        'nhk-v3/proposal-apply',
        'nhk-v3/capture-recover',
        'nhk-v3/capture-supplemental-plan',
        'nhk-v3/capture-supplemental-approve',
        'nhk-v3/capture-supplemental-apply',
        'nhk-v3/capture-supplemental-read',
        // These direct semantic boundaries are explicit admin continuations,
        // not normal new-submission entry points. They remain opt-in and
        // capability-gated; marking them discoverable lets an authorized
        // Easy MCP connection call the governed continuation handler.
        'nhk-v3/article-ingest',
        'nhk-v3/source-ingest',
        'nhk-v3/evidence-ingest',
        'nhk-v3/proposal-create',
        'nhk-v3/dictionary-concept-create',
        'nhk-v3/dictionary-entry-create-with-sense',
        'nhk-v3/dictionary-entry-update',
        'nhk-v3/dictionary-entry-lifecycle',
        'nhk-v3/dictionary-entry-form-add',
        'nhk-v3/dictionary-entry-sense-add',
        'nhk-v3/dictionary-enrichment-apply',
        'nhk-v3/dictionary-concept-update',
        'nhk-v3/dictionary-concept-lifecycle',
        'nhk-v3/dictionary-label-save',
        'nhk-v3/dictionary-candidate-review',
        'nhk-v3/dictionary-relation-handoff',
        'nhk-v3/dictionary-materialization-apply',
        'nhk-v3/dictionary-semantic-relation-apply',
        'nhk-v3/dictionary-lexical-relation-apply',
        self::MCP_APP_DIAGNOSTICS_ABILITY,
    ];

    /** @var list<string> Explicit internal/admin read-only connector opt-ins. */
    private const EASY_MCP_EXPLICIT_INTERNAL_READ_ONLY_ABILITIES = [
        'nhk-v3/knowledge-quality-audit',
        'nhk-v3/article-media-legacy-audit',
        'nhk-v3/article-media-legacy-repair-plan',
        'nhk-v3/article-media-subject-reconciliation-audit',
        'nhk-v3/article-media-subject-reconciliation-plan',
        'nhk-v3/dictionary-seed-audit',
        'nhk-v3/dictionary-duplicate-audit',
        'nhk-v3/dictionary-enrichment-audit',
        'nhk-v3/dictionary-enrichment-plan',
    ];

    public static function bootstrapRegistry(): void
    {
        if (function_exists('wp_get_abilities')) {
            wp_get_abilities();
        }
    }

    /** @return list<string> */
    public static function operatorEnabledAbilityAllowlist(): array
    {
        $allowlist = [];
        foreach (McpToolCatalog::tools() as $tool) {
            $toolName = (string) ($tool['name'] ?? '');
            $abilityName = self::abilityNameForTool($toolName);
            if ($abilityName === null || SingleEntryPointPolicy::isInternalOnly($toolName)) continue;
            $allowlist[] = $abilityName;
        }

        return array_values(array_unique($allowlist));
    }

    /** @return list<string> */
    public static function explicitInternalAdminAbilityAllowlist(): array
    {
        $base = array_values(array_diff(self::EASY_MCP_EXPLICIT_INTERNAL_ABILITIES, [self::MCP_APP_DIAGNOSTICS_ABILITY]));
        return array_values(array_unique(array_merge($base, self::EASY_MCP_EXPLICIT_INTERNAL_READ_ONLY_ABILITIES, [self::MCP_APP_DIAGNOSTICS_ABILITY])));
    }

    /** @return list<string> */
    public static function explicitInternalAdminReadOnlyAbilityAllowlist(): array
    {
        return self::EASY_MCP_EXPLICIT_INTERNAL_READ_ONLY_ABILITIES;
    }

    /** @return list<string> */
    public static function publicationContinuationAbilityNames(): array
    {
        return array_values(array_filter(array_map(
            static fn (string $tool): ?string => self::abilityNameForTool($tool),
            ['nhk.article.draft.update', 'nhk.article.publish.review'],
        )));
    }

    public static function connectorToolNameForAbility(string $abilityName): string
    {
        return 'wp_ability_' . strtolower((string) preg_replace('/[^a-z0-9]+/', '_', $abilityName));
    }

    public static function abilityNameForConnectorTool(string $connectorTool): ?string
    {
        foreach (self::abilityNames() as $abilityName) {
            if (self::connectorToolNameForAbility($abilityName) === $connectorTool) return $abilityName;
        }
        return null;
    }

    public static function toolNameForConnectorTool(string $connectorTool): ?string
    {
        $abilityName = self::abilityNameForConnectorTool($connectorTool);
        return $abilityName === null ? null : self::toolNameForAbility($abilityName);
    }

    public static function toolNameForAbility(string $abilityName): ?string
    {
        foreach ([self::readToolMap(), self::CAPABILITY_GATED_READ_TOOL_MAP, self::GOVERNED_TOOL_MAP] as $map) {
            foreach ($map as $toolName => $mappedAbility) {
                if ($mappedAbility === $abilityName) return $toolName;
            }
        }
        return null;
    }

    /**
     * Keep the five exposure layers separately observable. The canonical
     * catalog is the dispatch owner; Ability mapping is the Easy MCP owner.
     *
     * @return array<string,array<string,bool|string>>
     */
    public static function exposureContract(): array
    {
        $contract = [];
        foreach (McpToolCatalog::tools() as $tool) {
            $toolName = (string) $tool['name'];
            $ability = self::abilityNameForTool($toolName);
            if ($ability === null) continue;
            $exposed = !SingleEntryPointPolicy::isInternalOnly($toolName)
                || SingleEntryPointPolicy::isPublicationContinuation($toolName)
                || self::isEasyMcpArticleLifecycleTool($toolName)
                || self::isEasyMcpExplicitInternalTool($toolName);
            $contract[$toolName] = [
                'ability' => $ability,
                'connector_tool' => self::connectorToolNameForAbility($ability),
                'runtime_registered' => $ability !== null,
                'easy_mcp_descriptor_exposed' => $exposed,
                'tools_list_exposed' => McpToolCatalog::has($toolName),
                'connector_discoverable' => $exposed,
                'callable_dispatched' => McpToolCatalog::hasExecutableDispatchHandler($toolName),
            ];
        }
        return $contract;
    }

    /** @return array<string,array<string,bool|string>> */
    public static function callableParity(): array
    {
        return self::exposureContract();
    }

    /** @param mixed $enabled @return list<string> */
    public static function ensureEasyMcpEnabledAbilities(mixed $enabled): array
    {
        $enabled = is_array($enabled) ? $enabled : [];
        $registered = array_fill_keys(self::abilityNames(), true);
        $preserved = [];
        foreach ($enabled as $ability) {
            if (!is_string($ability) || trim($ability) === '') continue;
            $ability = self::abilityNameForConnectorTool($ability) ?? $ability;
            // Easy MCP stores native Ability IDs today, while older connector
            // builds may post their wp_ability_* projection. Normalize the
            // latter, retain every registered NHK Ability explicitly selected
            // by an administrator, and discard unknown NHK IDs only.
            if (str_starts_with($ability, 'nhk-v3/') && !isset($registered[$ability])) continue;
            $preserved[] = $ability;
        }
        $explicitInternal = array_values(array_intersect(
            self::explicitInternalAdminAbilityAllowlist(),
            $preserved,
        ));
        $boundedContinuation = self::publicationContinuationAbilityNames();

        return array_values(array_unique(array_merge($preserved, self::operatorEnabledAbilityAllowlist(), $boundedContinuation, self::articleLifecycleAbilityAllowlist(), $explicitInternal, [self::MCP_APP_DIAGNOSTICS_ABILITY])));
    }

    public static function reconcileEasyMcpEnabledAbilities(): void
    {
        if (!function_exists('get_option') || !function_exists('update_option')) return;
        $current = get_option('easy_mcp_ai_enabled_abilities', []);
        $current = is_array($current) ? array_values($current) : [];
        $desired = self::ensureEasyMcpEnabledAbilities($current);
        if ($current !== $desired) update_option('easy_mcp_ai_enabled_abilities', $desired, false);
    }

    /** @return list<string> */
    public static function canonicalEasyMcpAllowedToolPatterns(): array
    {
        return self::EASY_MCP_OPERATOR_ALLOWED_TOOL_PATTERNS;
    }

    /** @param mixed $patterns @return list<string> */
    public static function ensureEasyMcpAllowedToolPatterns(mixed $patterns): array
    {
        return self::canonicalEasyMcpAllowedToolPatterns();
    }

    public static function reconcileEasyMcpAllowedToolPatterns(): void
    {
        if (!function_exists('get_option') || !function_exists('update_option')) return;
        $current = get_option('easy_mcp_ai_allowed_tool_patterns', []);
        $current = is_array($current) ? array_values($current) : [];
        $desired = self::ensureEasyMcpAllowedToolPatterns($current);
        if ($current !== $desired) update_option('easy_mcp_ai_allowed_tool_patterns', $desired, false);
    }

    /**
     * Inspect the real Easy MCP bridge without changing its registry.
     *
     * This is intentionally a diagnostic boundary, not a second tool
     * registration path. It makes a bridge-side omission observable while
     * keeping the ability and the custom MCP transport as the owners.
     *
     * @return list<array<string,string>>
     */
    public static function easyMcpExportDiagnostics(): array
    {
        if (!class_exists('Easy_MCP_AI\\Tools\\Tool_Registry') || !class_exists('Easy_MCP_AI\\Tools\\Dynamic_Tool_Registrar')) {
            return [];
        }

        $diagnostics = [];
        $enabled = function_exists('get_option') ? (array) get_option('easy_mcp_ai_enabled_abilities', []) : [];
        $definitions = [];

        try {
            $registry = new \Easy_MCP_AI\Tools\Tool_Registry();
            (new \Easy_MCP_AI\Tools\Dynamic_Tool_Registrar())->register_to($registry);
            $definitions = array_column($registry->get_all_definitions(), null, 'name');
        } catch (\Throwable $error) {
            $diagnostics[] = [
                'ability_id' => 'nhk-v3/*',
                'skip_reason' => 'MCP_SERIALIZER_EXCEPTION',
                'schema_validation_reason' => 'UNAVAILABLE_AFTER_SERIALIZER_EXCEPTION',
                'serializer_exception_class' => get_class($error),
                'serializer_exception_message' => self::diagnosticMessage($error->getMessage()),
            ];
            return $diagnostics;
        }

        foreach (self::abilityNames() as $abilityName) {
            $ability = function_exists('wp_get_ability') ? wp_get_ability($abilityName) : null;
            if ($ability === null) {
                $diagnostics[] = self::diagnostic($abilityName, 'ABILITY_NOT_REGISTERED', 'ABILITY_SCHEMA_UNAVAILABLE');
                continue;
            }
            if (!in_array($abilityName, $enabled, true)) {
                $diagnostics[] = self::diagnostic($abilityName, 'ABILITY_NOT_ENABLED', self::schemaValidationReason($ability));
                continue;
            }

            $toolName = self::connectorToolNameForAbility($abilityName);
            if (!isset($definitions[$toolName])) {
                $diagnostics[] = self::diagnostic($abilityName, 'MCP_TOOL_NOT_REGISTERED', self::schemaValidationReason($ability));
            }
        }

        return $diagnostics;
    }

    public static function logEasyMcpExportDiagnostics(): void
    {
        foreach (self::easyMcpExportDiagnostics() as $diagnostic) {
            if (function_exists('error_log')) {
                error_log('NHK V3 Easy MCP ability export diagnostic: ' . wp_json_encode($diagnostic)); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- intentional bridge diagnostic without payloads
            }
        }
    }

    /** @return array<string,string> */
    private static function diagnostic(string $abilityName, string $skipReason, string $schemaReason): array
    {
        return [
            'ability_id' => $abilityName,
            'skip_reason' => $skipReason,
            'schema_validation_reason' => $schemaReason,
            'serializer_exception_class' => '',
            'serializer_exception_message' => '',
        ];
    }

    private static function schemaValidationReason(object $ability): string
    {
        $schema = method_exists($ability, 'get_input_schema') ? $ability->get_input_schema() : null;
        if (!is_array($schema) || (($schema['type'] ?? null) !== 'object' && !in_array('object', (array) ($schema['type'] ?? []), true))) {
            return 'INPUT_SCHEMA_NOT_OBJECT';
        }
        return 'NOT_SCHEMA_VALIDATION_FAILURE';
    }

    private static function diagnosticMessage(string $message): string
    {
        $message = preg_replace('/\s+/', ' ', trim($message)) ?? '';
        return Utf8String::truncate($message, 240, 'mcp.ability.diagnostics', 'message');
    }

    /** @var array<string,string> */
    private const READ_TOOL_MAP = [
        'nhk.documentation.bootstrap' => 'nhk-v3/documentation-bootstrap',
        'nhk.documentation.get' => 'nhk-v3/documentation-get',
        'nhk.documentation.list' => 'nhk-v3/documentation-list',
        'nhk.docs.bootstrap' => 'nhk-v3/docs-bootstrap',
        'nhk.docs.get' => 'nhk-v3/docs-get',
        'nhk.search' => 'nhk-v3/search',
        'nhk.canonical.inventory' => 'nhk-v3/canonical-inventory',
        'nhk.graph.inventory' => 'nhk-v3/graph-inventory',
        'nhk.relationship.registry' => 'nhk-v3/relationship-registry',
        'nhk.relationship.list' => 'nhk-v3/relationship-list',
        'nhk.relationship.get' => 'nhk-v3/relationship-get',
        'nhk.relationship.preview' => 'nhk-v3/relationship-preview',
        'nhk.relation.backfill.dry_run' => 'nhk-v3/relation-backfill-dry-run',
        'nhk.semantic.resolve' => 'nhk-v3/semantic-resolve',
        'nhk.entity.neighborhood' => 'nhk-v3/entity-neighborhood',
        'nhk.article.preflight' => 'nhk-v3/article-preflight',
        'nhk.capture.get' => 'nhk-v3/capture-get',
        'nhk.category.resolve' => 'nhk-v3/category-resolve',
        'nhk.entity.get' => 'nhk-v3/entity-get',
        'nhk.media.get' => 'nhk-v3/media-get',
        'nhk.media.binding.get' => 'nhk-v3/media-binding-get',
        'nhk.media.attachment.get' => 'nhk-v3/media-attachment-get',
        'nhk.media.upload-widget.open' => 'nhk-v3/media-upload-widget-open',
        'nhk.video.get' => 'nhk-v3/video-get',
        'nhk.knowledge.get' => 'nhk-v3/knowledge-get',
        'nhk.source.get' => 'nhk-v3/source-get',
        'nhk.evidence.get' => 'nhk-v3/evidence-get',
        'nhk.dictionary.search' => 'nhk-v3/dictionary-search',
        'nhk.dictionary.resolve' => 'nhk-v3/dictionary-resolve',
        'nhk.dictionary.concept.get' => 'nhk-v3/dictionary-concept-get',
        'nhk.dictionary.candidate.list' => 'nhk-v3/dictionary-candidate-list',
        'nhk.dictionary.candidate.get' => 'nhk-v3/dictionary-candidate-get',
        'nhk.dictionary.mentions.list' => 'nhk-v3/dictionary-mentions-list',
        'nhk.dictionary.backfill.dry_run' => 'nhk-v3/dictionary-backfill-dry-run',
        'nhk.dictionary.profile' => 'nhk-v3/dictionary-profile',
    ];

    /** @var array<string,string> */
    private const CAPABILITY_GATED_READ_TOOL_MAP = [
        'nhk.capture.supplemental.read' => 'nhk-v3/capture-supplemental-read',
        'nhk.proposal.eligibility' => 'nhk-v3/proposal-eligibility',
        'nhk.proposal.review' => 'nhk-v3/proposal-review',
        'nhk.proposal.discover' => 'nhk-v3/proposal-discover',
        'nhk.public-url.audit' => 'nhk-v3/public-url-audit',
        'nhk.knowledge.quality-audit' => 'nhk-v3/knowledge-quality-audit',
        'nhk.article.media-legacy-audit' => 'nhk-v3/article-media-legacy-audit',
        'nhk.article.media-legacy-repair-plan' => 'nhk-v3/article-media-legacy-repair-plan',
        'nhk.article.media-subject-reconciliation-audit' => 'nhk-v3/article-media-subject-reconciliation-audit',
        'nhk.article.media-subject-reconciliation-plan' => 'nhk-v3/article-media-subject-reconciliation-plan',
        'nhk.dictionary.seed-audit' => 'nhk-v3/dictionary-seed-audit',
        'nhk.dictionary.enrichment.audit' => 'nhk-v3/dictionary-enrichment-audit',
        'nhk.dictionary.duplicate-audit' => 'nhk-v3/dictionary-duplicate-audit',
        'nhk.system-wide.duplicate-audit' => 'nhk-v3/system-wide-duplicate-audit',
        'nhk.dictionary.enrichment.plan' => 'nhk-v3/dictionary-enrichment-plan',
        'nhk.dictionary.semantic-relation.read' => 'nhk-v3/dictionary-semantic-relation-read',
        'nhk.dictionary.semantic-relation.preview' => 'nhk-v3/dictionary-semantic-relation-preview',
        'nhk.dictionary.lexical-relation.read' => 'nhk-v3/dictionary-lexical-relation-read',
        'nhk.dictionary.lexical-relation.preview' => 'nhk-v3/dictionary-lexical-relation-preview',
        'nhk.dictionary.relation.handoff' => 'nhk-v3/dictionary-relation-handoff',
    ];

    /** @var array<string,string> */
    private const GOVERNED_TOOL_MAP = [
        'nhk.public-url.reproject' => 'nhk-v3/public-url-reproject',
        'nhk.article.ingest' => 'nhk-v3/article-ingest',
        'nhk.capture.ingest' => 'nhk-v3/capture-ingest',
        'nhk.capture.recover' => 'nhk-v3/capture-recover',
        'nhk.capture.supplemental.plan' => 'nhk-v3/capture-supplemental-plan',
        'nhk.capture.supplemental.approve' => 'nhk-v3/capture-supplemental-approve',
        'nhk.capture.supplemental.apply' => 'nhk-v3/capture-supplemental-apply',
        'nhk.category.create' => 'nhk-v3/category-create',
        'nhk.category.update' => 'nhk-v3/category-update',
        'nhk.category.assign' => 'nhk-v3/category-assign',
        'nhk.category.unassign' => 'nhk-v3/category-unassign',
        'nhk.category.delete' => 'nhk-v3/category-delete',
        'nhk.article.draft.create' => 'nhk-v3/article-draft-create',
        'nhk.article.draft.update' => 'nhk-v3/article-draft-update',
        'nhk.article.publish' => 'nhk-v3/article-publish',
        'nhk.article.publish.review' => 'nhk-v3/article-publish-review',
        'nhk.article.publish.approve' => 'nhk-v3/article-publish-approve',
        'nhk.article.trash' => 'nhk-v3/article-trash',
        'nhk.article.restore' => 'nhk-v3/article-restore',
        'nhk.video.ingest' => 'nhk-v3/video-ingest',
        'nhk.video.source.refresh' => 'nhk-v3/video-source-refresh',
        'nhk.video.frontend.reconcile' => 'nhk-v3/video-frontend-reconcile',
        'nhk.media.ingest' => 'nhk-v3/media-ingest',
        'nhk.media.update' => 'nhk-v3/media-update',
        'nhk.media.bind' => 'nhk-v3/media-bind',
        'nhk.media.usage' => 'nhk-v3/media-usage',
        'nhk.media.upload-batch' => 'nhk-v3/media-upload-batch',
        'nhk.media.widget-upload' => 'nhk-v3/media-widget-upload',
        'nhk.knowledge.ingest' => 'nhk-v3/knowledge-ingest',
        'nhk.source.ingest' => 'nhk-v3/source-ingest',
        'nhk.evidence.ingest' => 'nhk-v3/evidence-ingest',
        'nhk.proposal.create' => 'nhk-v3/proposal-create',
        'nhk.proposal.submit' => 'nhk-v3/proposal-submit',
        'nhk.proposal.approve' => 'nhk-v3/proposal-approve',
        'nhk.proposal.reject' => 'nhk-v3/proposal-reject',
        'nhk.proposal.apply' => 'nhk-v3/proposal-apply',
        'nhk.relation.backfill.apply' => 'nhk-v3/relation-backfill-apply',
        'nhk.dictionary.concept.create' => 'nhk-v3/dictionary-concept-create',
        'nhk.dictionary.entry.create-with-sense' => 'nhk-v3/dictionary-entry-create-with-sense',
        'nhk.dictionary.entry.update' => 'nhk-v3/dictionary-entry-update',
        'nhk.dictionary.entry.lifecycle' => 'nhk-v3/dictionary-entry-lifecycle',
        'nhk.dictionary.entry.form.add' => 'nhk-v3/dictionary-entry-form-add',
        'nhk.dictionary.entry.sense.add' => 'nhk-v3/dictionary-entry-sense-add',
        'nhk.dictionary.concept.update' => 'nhk-v3/dictionary-concept-update',
        'nhk.dictionary.concept.lifecycle' => 'nhk-v3/dictionary-concept-lifecycle',
        'nhk.dictionary.label.save' => 'nhk-v3/dictionary-label-save',
        'nhk.dictionary.candidate.review' => 'nhk-v3/dictionary-candidate-review',
        'nhk.dictionary.materialization.apply' => 'nhk-v3/dictionary-materialization-apply',
        'nhk.dictionary.enrichment.apply' => 'nhk-v3/dictionary-enrichment-apply',
        'nhk.dictionary.semantic-relation.apply' => 'nhk-v3/dictionary-semantic-relation-apply',
        'nhk.dictionary.lexical-relation.apply' => 'nhk-v3/dictionary-lexical-relation-apply',
    ];

    /**
     * Every public read-only catalog entry gets an Ability projection unless
     * an explicit compatibility mapping already defines its stable ID. This
     * keeps the catalog and external discovery surfaces from drifting apart
     * when a read capability is added with a transport-owned handler.
     *
     * @return array<string,string>
     */
    private static function readToolMap(): array
    {
        $map = self::READ_TOOL_MAP;
        foreach (McpToolCatalog::tools() as $tool) {
            $toolName = (string) ($tool['name'] ?? '');
            if ($toolName === '' || ($tool['kind'] ?? null) !== 'read' || ($tool['governed'] ?? true) !== false) continue;
            if (isset($map[$toolName]) || isset(self::CAPABILITY_GATED_READ_TOOL_MAP[$toolName]) || SingleEntryPointPolicy::isInternalOnly($toolName)) continue;
            $slug = preg_replace('/^nhk\./', '', $toolName) ?? $toolName;
            $map[$toolName] = 'nhk-v3/' . trim((string) preg_replace('/[^a-z0-9]+/i', '-', $slug), '-');
        }
        return $map;
    }

    /** @return list<string> */
    public static function readAbilityNames(): array
    {
        return array_values(self::readToolMap());
    }

    /** @return list<string> */
    public static function capabilityGatedReadAbilityNames(): array
    {
        return array_values(self::CAPABILITY_GATED_READ_TOOL_MAP);
    }

    public static function abilityNameForTool(string $tool): ?string
    {
        return self::readToolMap()[$tool] ?? self::CAPABILITY_GATED_READ_TOOL_MAP[$tool] ?? self::GOVERNED_TOOL_MAP[$tool] ?? null;
    }

    /** @return list<string> */
    public static function governedAbilityNames(): array
    {
        return array_values(self::GOVERNED_TOOL_MAP);
    }

    /** @return list<string> */
    public static function abilityNames(): array
    {
        return array_values(array_unique(array_merge([self::MCP_APP_DIAGNOSTICS_ABILITY], self::readToolMap(), self::CAPABILITY_GATED_READ_TOOL_MAP, self::GOVERNED_TOOL_MAP)));
    }

    /** @return array<string,string> */
    public static function explicitExclusionReasons(): array
    {
        return [];
    }

    public static function registerCategory(): void
    {
        if (!function_exists('wp_register_ability_category')) return;
        wp_register_ability_category(self::CATEGORY, [
            'label' => 'NHK V3 Content Operations',
            'description' => 'NHK V3 Article, media, video, category and governed content operations.',
        ]);
    }

    public static function registerReadAbilities(McpReadHandler $read): void
    {
        if (!function_exists('wp_register_ability')) return;
        $tools = array_column(McpToolCatalog::tools(), null, 'name');
        foreach (self::readToolMap() as $toolName => $abilityName) {
            $tool = $tools[$toolName] ?? null;
            if (!is_array($tool) || ($tool['kind'] ?? null) !== 'read' || ($tool['governed'] ?? true) !== false) continue;
            wp_register_ability($abilityName, [
                'label' => self::label($toolName),
                'description' => (string) $tool['description'],
                'category' => self::CATEGORY,
                'input_schema' => (array) $tool['inputSchema'],
                'output_schema' => ['type' => ['object', 'null']],
                'execute_callback' => static fn (mixed $input = null): mixed => self::execute($toolName, $read, $input),
                'permission_callback' => static fn (): bool => self::canRead($toolName),
                'meta' => [
                    'schema_hash' => McpToolCatalog::schemaHash($toolName),
                    'public' => true,
                    'show_in_rest' => true,
                    'surface' => 'read_only',
                    'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
                ],
            ]);
        }
    }

    public static function registerCapabilityGatedReadAbilities(): void
    {
        if (!function_exists('wp_register_ability') || !function_exists('rest_do_request')) return;
        $tools = array_column(McpToolCatalog::tools(), null, 'name');
        foreach (self::CAPABILITY_GATED_READ_TOOL_MAP as $toolName => $abilityName) {
            $tool = $tools[$toolName] ?? null;
            if (!is_array($tool) || ($tool['kind'] ?? null) !== 'read' || ($tool['governed'] ?? true) !== false) continue;
            wp_register_ability($abilityName, [
                'label' => self::label($toolName),
                'description' => (string) $tool['description'],
                'category' => self::CATEGORY,
                'input_schema' => (array) $tool['inputSchema'],
                'output_schema' => ['type' => ['object', 'null']],
                'execute_callback' => static fn (mixed $input = null): mixed => self::executeMcp($toolName, $input),
                'permission_callback' => static fn (): bool => self::canGoverned($toolName),
                'meta' => [
                    'schema_hash' => McpToolCatalog::schemaHash($toolName),
                    'public' => true,
                    'show_in_rest' => true,
                    'surface' => 'read_only',
                    'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
                ],
            ]);
        }
    }

    public static function registerDiagnosticsAbility(): void
    {
        if (!function_exists('wp_register_ability')) return;
        wp_register_ability(self::MCP_APP_DIAGNOSTICS_ABILITY, [
            'label' => 'NHK MCP App Diagnostics',
            'description' => 'Read the latest sanitized Easy MCP App wire-event metadata. Administrator-only and read-only; response bodies and credentials are never returned.',
            'category' => self::CATEGORY,
            'input_schema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false],
            'output_schema' => ['type' => 'object', 'properties' => ['events' => ['type' => 'array']], 'required' => ['events'], 'additionalProperties' => false],
            'execute_callback' => static fn (mixed $input = null): array => ['events' => McpAppDiagnostics::latest()],
            'permission_callback' => static fn (): bool => !function_exists('current_user_can') || current_user_can('manage_options'),
            'meta' => [
                'public' => true,
                'show_in_rest' => true,
                'surface' => 'internal_admin_only',
                'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
            ],
        ]);
    }

    /**
     * Register the small governed bridge consumed by WordPress/Easy MCP.
     *
     * The callback delegates to the already-registered NHK MCP endpoint. This
     * keeps validation, capability checks, Governance lifecycle and audit on
     * the one custom MCP transport; an Ability is discoverability only.
     */
    public static function registerGovernedAbilities(): void
    {
        if (!function_exists('wp_register_ability')) return;
        $tools = array_column(McpToolCatalog::tools(), null, 'name');
        foreach (self::GOVERNED_TOOL_MAP as $toolName => $abilityName) {
            $tool = $tools[$toolName] ?? null;
            if (!is_array($tool) || ($tool['kind'] ?? null) !== 'mutation' || ($tool['governed'] ?? false) !== true) continue;
            wp_register_ability($abilityName, [
                'label' => self::label($toolName),
                'description' => (string) $tool['description'],
                'category' => self::CATEGORY,
                'input_schema' => self::abilityInputSchema($toolName, (array) $tool['inputSchema']),
                'output_schema' => ['type' => ['object', 'null']],
                'execute_callback' => static fn (mixed $input = null): mixed => self::executeMcp($toolName, $input),
                'permission_callback' => static fn (): bool => self::canGoverned($toolName),
                'meta' => [
                    'schema_hash' => McpToolCatalog::schemaHash($toolName),
                    // The widget upload remains capability-gated and
                    // internal-only, but must be discoverable by the Easy MCP
                    // admin surface so an administrator can explicitly enable
                    // it. Existing internal writers retain their hidden REST
                    // metadata.
                    'public' => $toolName === 'nhk.media.widget-upload' || self::isEasyMcpArticleLifecycleTool($toolName) || self::isEasyMcpExplicitInternalTool($toolName) || !SingleEntryPointPolicy::isInternalOnly($toolName) || SingleEntryPointPolicy::isPublicationContinuation($toolName),
                    'show_in_rest' => $toolName === 'nhk.media.widget-upload' || self::isEasyMcpArticleLifecycleTool($toolName) || self::isEasyMcpExplicitInternalTool($toolName) || !SingleEntryPointPolicy::isInternalOnly($toolName) || SingleEntryPointPolicy::isPublicationContinuation($toolName),
                    'surface' => SingleEntryPointPolicy::surface($toolName),
                    'annotations' => [
                        'readonly' => false,
                        'destructive' => in_array($toolName, ['nhk.category.delete', 'nhk.article.publish', 'nhk.article.trash', 'nhk.proposal.reject', 'nhk.proposal.apply'], true),
                        'idempotent' => true,
                    ],
                ] + (is_array($tool['connectorMeta'] ?? null) && $tool['connectorMeta'] !== [] ? ['_meta' => $tool['connectorMeta']] : []),
            ]);
        }
    }

    /** @return array<string,mixed> */
    private static function abilityInputSchema(string $tool, array $schema): array
    {
        if ($tool === 'nhk.capture.ingest') {
            $schema = self::abilityCaptureSchema($schema);
        }
        if ($tool === 'nhk.capture.ingest' && isset($schema['properties']['files'])) {
            // Ability validation sees the native descriptors produced by the
            // connector boundary. The canonical MCP catalog remains the
            // official ChatGPT fileParams schema and is projected at tools/list.
            $schema['properties']['files'] = [
                'type' => 'array',
                'maxItems' => 20,
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'type' => ['type' => 'string'],
                        'tmp_name' => ['type' => 'string', 'minLength' => 1],
                        'error' => ['type' => 'integer', 'minimum' => 0],
                        'size' => ['type' => 'integer', 'minimum' => 0],
                    ],
                    'required' => ['tmp_name'],
                    'additionalProperties' => false,
                ],
            ];
        }
        if ($tool !== 'nhk.media.ingest') return $schema;

        foreach (['file', 'filename', 'max_width', 'max_height', 'quality'] as $property) {
            unset($schema['properties'][$property]);
        }

        return $schema;
    }

    /**
     * WordPress Ability/Easy MCP validates Ability input independently from
     * the canonical MCP transport. Its validator reports the nested oneOf
     * diagnostics from every relationship owner branch and, in the live
     * bridge, can select the Evidence branch for a valid Graph operation.
     * Keep the Ability boundary structurally lossless but discriminator-safe;
     * McpTransport remains the authoritative strict owner validator after the
     * callback re-enters /nhk/v1/mcp.
     *
     * @param array<string,mixed> $schema
     * @return array<string,mixed>
     */
    private static function abilityCaptureSchema(array $schema): array
    {
        $operations = $schema['properties']['relationship_operations'] ?? null;
        if (!is_array($operations) || !is_array($operations['items'] ?? null)) return $schema;

        $items = $operations['items'];
        $variants = is_array($items['oneOf'] ?? null) ? $items['oneOf'] : [];
        if ($variants === []) return $schema;

        $properties = is_array($items['properties'] ?? null) ? $items['properties'] : [];
        foreach ($variants as $variant) {
            if (!is_array($variant)) continue;
            foreach ((array) ($variant['properties'] ?? []) as $key => $property) {
                if (!array_key_exists($key, $properties)) $properties[$key] = $property;
            }
        }

        // The application boundary applies the actual owner-specific required
        // fields and operation matrix. The Ability schema only needs to admit
        // the complete lossless packet without evaluating mutually exclusive
        // owner branches itself.
        $items['properties'] = $properties;
        unset($items['oneOf']);
        $items['required'] = ['operation'];
        $items['additionalProperties'] = false;
        $operations['items'] = $items;
        $schema['properties']['relationship_operations'] = $operations;
        return $schema;
    }

    /** Public read-only projection used by parity diagnostics/tests. */
    public static function inputSchemaForTool(string $toolName): array
    {
        foreach (McpToolCatalog::tools() as $tool) if (($tool['name'] ?? '') === $toolName) return self::abilityInputSchema($toolName, (array) ($tool['inputSchema'] ?? []));
        return [];
    }

    /** @return list<string> */
    private static function articleLifecycleAbilityAllowlist(): array
    {
        return array_values(array_filter(array_map(
            static fn (string $tool): ?string => self::abilityNameForTool($tool),
            [
                'nhk.article.draft.create',
                'nhk.article.draft.update',
                'nhk.article.publish.review',
                'nhk.article.publish.approve',
                'nhk.article.publish',
                'nhk.article.trash',
                'nhk.article.restore',
            ],
        )));
    }

    private static function isEasyMcpArticleLifecycleTool(string $tool): bool
    {
        return in_array($tool, [
            'nhk.article.draft.create',
            'nhk.article.draft.update',
            'nhk.article.publish.review',
            'nhk.article.publish.approve',
            'nhk.article.publish',
            'nhk.article.trash',
            'nhk.article.restore',
        ], true);
    }

    private static function isEasyMcpExplicitInternalTool(string $tool): bool
    {
        $ability = self::abilityNameForTool($tool);
        return $ability !== null && in_array($ability, self::explicitInternalAdminAbilityAllowlist(), true);
    }

    private static function executeMcp(string $tool, mixed $input): mixed
    {
        $request = new \WP_REST_Request('POST', '/nhk/v1/mcp');
        $request->set_header('Content-Type', 'application/json');
        $files = isset($_FILES) && is_array($_FILES) ? $_FILES : [];
        if (self::requiresNativeTransportFiles($tool, $input, $files)) {
            return new \WP_Error('nhk_native_multipart_required', 'Native multipart file parts are required when files are supplied; opaque IDs, filesystem paths, base64 and bare descriptors are not accepted.', ['status' => 422, 'reason_code' => 'NATIVE_MULTIPART_FILES_REQUIRED', 'field' => 'files']);
        }
        if (in_array($tool, ['nhk.media.upload-batch', 'nhk.capture.ingest'], true) && $files !== []) {
            // Preserve connector multipart parts while delegating to the
            // canonical custom transport; bytes never enter Ability JSON.
            $request->set_file_params($files);
        }
        $arguments = self::canonicalTransportArguments($tool, $input);
        $request->set_body((string) wp_json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ]));
        $response = rest_do_request($request);
        if (is_wp_error($response)) return $response;
        $data = $response->get_data();
        if (!is_array($data)) return new \WP_Error('nhk_mcp_invalid_response', 'NHK V3 MCP returned an invalid response.', ['status' => 502]);
        if (isset($data['error'])) return new \WP_Error('nhk_mcp_' . (string) ($data['error']['code'] ?? 'error'), (string) ($data['error']['message'] ?? 'NHK V3 MCP call failed.'), ['status' => $response->get_status()]);
        $result = $data['result'] ?? null;
        if (!is_array($result)) return new \WP_Error('nhk_mcp_invalid_response', 'NHK V3 MCP returned no result.', ['status' => 502]);
        if (($result['isError'] ?? false) === true) {
            $diagnostic = is_array($result['structuredContent']['error'] ?? null) ? $result['structuredContent']['error'] : [];
            $reapproval = self::preservePlanReapproval($diagnostic);
            if ($reapproval !== null) return $reapproval;
            $code = (string) ($diagnostic['code'] ?? 'operation_error');
            return new \WP_Error('nhk_mcp_' . strtolower($code), (string) (($result['content'][0]['text'] ?? 'NHK V3 MCP call failed.')), ['status' => 422, 'reason_code' => $code, 'diagnostic' => $diagnostic]);
        }
        return $result['structuredContent'] ?? null;
    }

    /** Preserve a server-issued revised plan so connectors can obtain fresh owner confirmation. */
    public static function preservePlanReapproval(array $diagnostic): ?array
    {
        if (($diagnostic['code'] ?? '') !== 'PLAN_REAPPROVAL_REQUIRED') return null;
        $packet = $diagnostic['reapproval'] ?? null;
        if (!is_array($packet)
            || trim((string) ($packet['capture_id'] ?? '')) === ''
            || !preg_match('/^[a-f0-9]{64}$/i', (string) ($packet['plan_fingerprint'] ?? ''))
            || !is_array($packet['candidate_ids'] ?? null)
            || !is_array($packet['candidates'] ?? null)
            || !is_array($packet['dependencies'] ?? null)
            || !is_array($packet['blockers'] ?? null)) return null;
        return ['status' => 'REAPPROVAL_REQUIRED', 'reapproval' => $packet];
    }

    /** @return array<string,mixed> */
    public static function canonicalTransportArguments(string $tool, mixed $input): array
    {
        $arguments = is_array($input) ? $input : [];
        if (in_array($tool, ['nhk.media.upload-batch', 'nhk.capture.ingest'], true)) unset($arguments['files']);
        return $arguments;
    }

    /** @param array<string,mixed> $files */
    public static function requiresNativeTransportFiles(string $tool, mixed $input, array $files): bool
    {
        if (!in_array($tool, ['nhk.media.upload-batch', 'nhk.capture.ingest'], true) || !is_array($input) || !array_key_exists('files', $input)) return false;
        if (!is_array($input['files']) || $input['files'] === []) return false;

        return !self::containsNativeUploadedFile($files['files'] ?? null);
    }

    private static function containsNativeUploadedFile(mixed $value): bool
    {
        if (!is_array($value)) return false;
        if (array_key_exists('tmp_name', $value)) {
            $temporaryNames = $value['tmp_name'];
            $errors = $value['error'] ?? null;
            if (is_string($temporaryNames)) return $temporaryNames !== '' && ($errors === null || $errors === UPLOAD_ERR_OK);
            if (!is_array($temporaryNames)) return false;
            foreach ($temporaryNames as $index => $temporaryName) {
                $error = is_array($errors) ? ($errors[$index] ?? null) : $errors;
                if (is_string($temporaryName) && $temporaryName !== '' && ($error === null || $error === UPLOAD_ERR_OK)) return true;
            }
            return false;
        }
        foreach ($value as $nested) if (self::containsNativeUploadedFile($nested)) return true;
        return false;
    }

    private static function executeGoverned(string $tool, mixed $input): mixed
    {
        return self::executeMcp($tool, $input);
    }

    private static function canGoverned(string $tool): bool
    {
        // Mutation and documentation are the same MCP connection contract:
        // an actor who can mutate must also be able to bootstrap the rules.
        if (function_exists('current_user_can') && !current_user_can('read')) return false;
        if (SingleEntryPointPolicy::isInternalOnly($tool) && (!function_exists('current_user_can') || !current_user_can(SingleEntryPointPolicy::INTERNAL_CAPABILITY))) return false;
        // Capture inspects the exact packet later; the Ability layer has no
        // arguments and must admit either editor role to that inspection.
        if ($tool === 'nhk.capture.ingest') return !function_exists('current_user_can') || current_user_can('nhk_ingest_articles') || current_user_can('nhk_curate_dictionary');
        $capability = match ($tool) {
            'nhk.article.ingest', 'nhk.capture.ingest', 'nhk.capture.recover', 'nhk.capture.supplemental.plan', 'nhk.capture.supplemental.approve', 'nhk.capture.supplemental.apply', 'nhk.category.create', 'nhk.category.update', 'nhk.category.assign', 'nhk.category.unassign', 'nhk.category.delete', 'nhk.article.draft.create', 'nhk.article.draft.update', 'nhk.article.publish', 'nhk.article.publish.review', 'nhk.article.publish.approve', 'nhk.article.trash', 'nhk.article.restore' => 'nhk_ingest_articles',
            'nhk.proposal.submit' => 'nhk_submit_proposals',
            'nhk.proposal.approve', 'nhk.proposal.reject' => 'nhk_approve_proposals',
            'nhk.proposal.eligibility', 'nhk.capture.supplemental.read' => 'nhk_view_governance',
            'nhk.knowledge.quality-audit' => 'nhk_view_governance',
            'nhk.article.media-legacy-audit', 'nhk.article.media-legacy-repair-plan', 'nhk.article.media-subject-reconciliation-audit', 'nhk.article.media-subject-reconciliation-plan' => 'nhk_view_governance',
            'nhk.dictionary.seed-audit' => 'nhk_view_governance',
            'nhk.proposal.apply' => 'nhk_apply_proposals',
            'nhk.relation.backfill.apply' => 'nhk_apply_proposals',
            'nhk.public-url.audit', 'nhk.public-url.reproject' => 'nhk_manage_public_urls',
            'nhk.video.frontend.reconcile' => 'nhk_manage_public_urls',
            'nhk.media.upload-batch' => 'upload_files',
            default => 'nhk_create_proposals',
        };
        return !function_exists('current_user_can') || current_user_can($capability);
    }

    private static function execute(string $tool, McpReadHandler $read, mixed $input): mixed
    {
        $input = is_array($input) ? $input : [];
        if ($tool === 'nhk.relationship.preview') $input = RelationshipOwnerContract::normalize($input);
        if ($tool === 'nhk.capture.ingest') {
            $input = RelationshipOwnerContract::normalizeCapture($input);
            RelationshipOwnerContract::assertCaptureOperations($input);
            if (($input['dry_run'] ?? false) !== true) $input = RelationshipOwnerContract::routeMediaCompatibility($input);
        }
        try {
            return match ($tool) {
                'nhk.search' => $read->search((string) ($input['q'] ?? ''), (int) ($input['page'] ?? 1), (int) ($input['per_page'] ?? 20)),
                'nhk.canonical.inventory' => $read->canonicalInventory((array) ($input['filters'] ?? []), (int) ($input['limit'] ?? 50), isset($input['after']) ? (string) $input['after'] : null),
                'nhk.graph.inventory' => $read->graphInventory((array) ($input['filters'] ?? []), (int) ($input['limit'] ?? 50), isset($input['after']) ? (string) $input['after'] : null),
                'nhk.relationship.registry' => $read->relationshipRegistry(),
                'nhk.relationship.list' => $read->relationshipList((array) ($input['filters'] ?? []), (int) ($input['limit'] ?? 50), isset($input['after']) ? (string) $input['after'] : null),
                'nhk.relationship.get' => $read->relationshipGet((string) ($input['id'] ?? ''), isset($input['relationship_kind']) ? (string) $input['relationship_kind'] : null, (array) ($input['context'] ?? [])),
                'nhk.relationship.preview' => $read->relationshipPreview($input),
                'nhk.relation.backfill.dry_run' => $read->relationBackfillDryRun((array) ($input['records'] ?? [])),
                'nhk.semantic.resolve' => $read->semanticResolve((array) ($input['context'] ?? [])),
                'nhk.capture.get' => $read->captureGet((string) ($input['id'] ?? '')),
                'nhk.capture.recover' => self::executeMcp('nhk.capture.recover', $input),
                'nhk.documentation.bootstrap', 'nhk.documentation.get', 'nhk.documentation.list', 'nhk.docs.bootstrap', 'nhk.docs.get' => self::executeMcp($tool, $input),
                'nhk.entity.neighborhood' => $read->entityNeighborhood((string) ($input['type'] ?? ''), (string) ($input['id'] ?? ''), (string) ($input['profile'] ?? ''), (int) ($input['max_hops'] ?? 2), (int) ($input['limit'] ?? 50)),
                'nhk.article.preflight' => self::executeMcp($tool, $input),
                'nhk.category.resolve' => self::executeMcp($tool, $input),
                'nhk.media.upload-widget.open' => self::executeMcp($tool, $input),
                'nhk.entity.get' => $read->entityGet((string) ($input['type'] ?? ''), (string) ($input['id'] ?? '')),
                'nhk.media.get' => $read->mediaGet((string) ($input['id'] ?? '')),
                'nhk.media.binding.get' => $read->mediaBindingGet((string) ($input['operation_id'] ?? ''), (string) ($input['idempotency_key'] ?? '')),
                'nhk.video.get' => $read->videoGet((string) ($input['id'] ?? '')),
                'nhk.knowledge.get' => $read->knowledgeGet((string) ($input['id'] ?? '')),
                'nhk.source.get' => $read->sourceGet((string) ($input['id'] ?? '')),
            'nhk.evidence.get' => $read->evidenceGet((string) ($input['id'] ?? '')),
                'nhk.media.attachment.get' => $read->mediaAttachmentGet((int) ($input['attachment_id'] ?? 0)),
                // Transport-owned read capabilities do not need a second
                // Ability handler. Their descriptor and execution both
                // re-enter the canonical MCP transport.
                default => self::executeMcp($tool, $input),
            };
        } catch (\InvalidArgumentException $error) {
            return new \WP_Error('nhk_mcp_invalid_input', $error->getMessage(), ['status' => 400]);
        } catch (\Throwable) {
            return new \WP_Error('nhk_mcp_read_unavailable', 'NHK V3 read ability is unavailable.', ['status' => 503]);
        }
    }

    private static function canRead(string $tool): bool
    {
        $capability = in_array($tool, ['nhk.proposal.eligibility', 'nhk.proposal.review', 'nhk.proposal.discover'], true) ? 'nhk_view_governance' : 'read';
        return !function_exists('current_user_can') || current_user_can($capability);
    }

    private static function label(string $tool): string
    {
        return [
            'nhk.docs.bootstrap' => 'NHK Documentation Bootstrap',
            'nhk.docs.get' => 'NHK Documentation Get',
            'nhk.documentation.bootstrap' => 'NHK Canonical Documentation Bootstrap',
            'nhk.documentation.get' => 'NHK Canonical Documentation Get',
            'nhk.documentation.list' => 'NHK Canonical Documentation List',
            'nhk.public-url.audit' => 'NHK Public URL Audit',
            'nhk.public-url.reproject' => 'NHK Public URL Reproject',
            'nhk.search' => 'NHK Search',
            'nhk.canonical.inventory' => 'NHK Canonical Inventory',
            'nhk.graph.inventory' => 'NHK Graph Inventory',
            'nhk.relationship.registry' => 'NHK Relationship Registry',
            'nhk.relationship.list' => 'NHK Relationship List',
            'nhk.relationship.get' => 'NHK Relationship Get',
            'nhk.relationship.preview' => 'NHK Relationship Preview',
            'nhk.relation.backfill.dry_run' => 'NHK Relation Backfill Dry-Run',
            'nhk.semantic.resolve' => 'NHK Semantic Resolve',
            'nhk.capture.get' => 'NHK Capture Read-back',
            'nhk.entity.get' => 'NHK Entity Get',
            'nhk.media.get' => 'NHK Media Get',
            'nhk.video.get' => 'NHK Video Get',
            'nhk.knowledge.get' => 'NHK Knowledge Get',
            'nhk.source.get' => 'NHK Source Get',
            'nhk.evidence.get' => 'NHK Evidence Get',
            'nhk.article.preflight' => 'NHK Article Research / Preflight',
            'nhk.article.media-legacy-audit' => 'NHK Article Media Legacy Audit',
            'nhk.article.media-legacy-repair-plan' => 'NHK Article Media Legacy Repair Preview',
            'nhk.article.media-subject-reconciliation-audit' => 'NHK Article Media Subject Reverse Audit',
            'nhk.article.media-subject-reconciliation-plan' => 'NHK Article Media Subject Reverse Plan',
            'nhk.category.resolve' => 'NHK Category Search / Get',
            'nhk.media.attachment.get' => 'NHK Media Read-back',
            'nhk.article.ingest' => 'NHK Article Ingest / Create Draft',
            'nhk.capture.ingest' => 'NHK Editorial Capture / Semantic Enrichment',
            'nhk.capture.recover' => 'NHK Capture Governed Recovery',
            'nhk.category.create' => 'NHK Category Create',
            'nhk.category.update' => 'NHK Category Update',
            'nhk.category.assign' => 'NHK Category Assign',
            'nhk.category.unassign' => 'NHK Category Unassign',
            'nhk.category.delete' => 'NHK Category Guarded Delete',
            'nhk.article.draft.create' => 'NHK Article Create Draft',
            'nhk.article.draft.update' => 'NHK Article Update',
            'nhk.article.publish' => 'NHK Article Publish',
            'nhk.article.publish.review' => 'NHK Article Publication Review',
            'nhk.article.publish.approve' => 'NHK Article Publication Approval',
            'nhk.article.trash' => 'NHK Article Trash',
            'nhk.article.restore' => 'NHK Article Restore',
            'nhk.media.ingest' => 'NHK Image Intake / Upload Normalization',
            'nhk.media.update' => 'NHK Governed Media Metadata Repair',
            'nhk.media.widget-upload' => 'NHK Widget Image Upload',
            'nhk.media.upload-widget.open' => 'NHK Image Upload Widget',
            'nhk.knowledge.ingest' => 'NHK Knowledge Ingest',
            'nhk.source.ingest' => 'NHK Source Ingest',
            'nhk.evidence.ingest' => 'NHK Evidence Ingest',
            'nhk.video.ingest' => 'NHK Video Ingest',
            'nhk.video.source.refresh' => 'NHK Video Source Refresh',
            'nhk.video.frontend.reconcile' => 'NHK Video Frontend Reconciliation',
            'nhk.proposal.create' => 'NHK Proposal Create',
            'nhk.proposal.submit' => 'NHK Proposal Submit',
            'nhk.proposal.approve' => 'NHK Proposal Approve',
            'nhk.proposal.reject' => 'NHK Proposal Reject',
            'nhk.proposal.eligibility' => 'NHK Proposal Eligibility',
            'nhk.proposal.apply' => 'NHK Proposal Apply',
            'nhk.proposal.review' => 'NHK Proposal Review',
            'nhk.proposal.discover' => 'NHK Proposal Discovery',
        ][$tool] ?? 'NHK V3 Read';
    }
}
