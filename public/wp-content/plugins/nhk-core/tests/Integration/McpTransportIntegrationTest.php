<?php
declare(strict_types=1);

namespace NHK\Tests\Integration;

use NHK\Core\Application\Governance\GovernanceCapabilities;
use NHK\Core\Application\Mcp\{McpAbilityRegistration, McpDocumentationRegistry, McpToolCatalog};
use NHK\Core\Infrastructure\Knowledge\{WpdbEvidenceRepository, WpdbKnowledgeRepository, WpdbSourceRepository};
use NHK\Core\Infrastructure\Media\{WpdbMediaAssetRepository, WpdbMediaRepository};
use NHK\Core\Domain\Media\Media;
use NHK\Core\Infrastructure\Governance\WpdbProposalRepository;
use NHK\Tests\Support\TestDatabaseGuard;
use PHPUnit\Framework\TestCase;

final class McpTransportIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('NHK_WP_TEST_PATH') === false) self::markTestSkipped('Set NHK_WP_TEST_PATH=public for WordPress integration tests.');
        require_once rtrim((string) getenv('NHK_WP_TEST_PATH'), '/') . '/wp-load.php';
        TestDatabaseGuard::selectTestDatabase();
        TestDatabaseGuard::requireTestDatabase();
        wp_set_current_user(0);
        require_once dirname(__DIR__, 2) . '/nhk-core.php';
        $migration = new \NHK\Core\Shared\Migration\MigrationStatus();
        if (!$migration->runtimeSchemaReady()) \NHK\Core\Plugin::runPendingMigrations();
        self::assertTrue($migration->runtimeSchemaReady(), 'MCP integration requires the complete canonical schema.');
        self::assertTrue(\NHK\Core\Infrastructure\Migration\DictionaryMigration015::schemaReady($GLOBALS['wpdb']), 'MCP integration requires the complete Dictionary schema.');
        do_action('rest_api_init');
    }

    public function test_modern_streamable_http_tools_list_uses_json_rpc_and_catalog_schema(): void
    {
        $response = $this->request('tools/list', ['id' => 1]);
        self::assertSame(200, $response->get_status());
        $data = $response->get_data();
        self::assertSame('2.0', $data['jsonrpc']);
        self::assertCount(count(\NHK\Core\Application\Mcp\McpToolCatalog::tools()), $data['result']['tools']);
        $tools = array_column($data['result']['tools'], null, 'name');
        self::assertSame(['type' => 'object', 'properties' => ['q' => ['type' => 'string'], 'page' => ['type' => 'integer', 'minimum' => 1], 'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50]], 'required' => ['q'], 'additionalProperties' => false], $tools['nhk.search']['inputSchema']);
        $names = array_column($data['result']['tools'], 'name');
        self::assertContains('nhk.docs.bootstrap', $names);
        self::assertContains('nhk.docs.get', $names);
    }

    public function test_mcp_registration_initializes_semantic_context_resolver_and_serves_read_tool(): void
    {
        $response = $this->request('tools/call', [
            'id' => 101,
            'params' => [
                'name' => 'nhk.semantic.resolve',
                'arguments' => ['context' => []],
            ],
        ], ['Mcp-Name' => 'nhk.semantic.resolve']);

        self::assertSame(200, $response->get_status(), (string) wp_json_encode($response->get_data()));
        self::assertFalse($response->get_data()['result']['isError'] ?? true, (string) wp_json_encode($response->get_data()));
        self::assertSame(['resolved' => [], 'candidates' => [], 'ambiguities' => [], 'missing' => [], 'conflicts' => [], 'relations' => []], $response->get_data()['result']['structuredContent']);
    }

    public function test_production_plugin_composition_dispatches_knowledge_writer_preview(): void
    {
        $users = get_users(['role' => 'administrator', 'number' => 1]);
        self::assertNotEmpty($users, 'The read-only MCP integration requires an administrator account.');
        wp_set_current_user((int) $users[0]->ID);

        $response = $this->request('tools/call', [
            'id' => 102,
            'params' => [
                'name' => 'nhk.knowledge.writer.preview',
                'arguments' => [
                    'subject' => ['type' => 'brand', 'name' => 'Integration preview subject'],
                    'instruction' => 'Summarize only supported information in Vietnamese.',
                    'purpose' => 'concise_answer',
                ],
            ],
        ], ['Mcp-Name' => 'nhk.knowledge.writer.preview']);

        self::assertSame(200, $response->get_status(), (string) wp_json_encode($response->get_data()));
        $result = $response->get_data()['result'];
        self::assertFalse($result['isError'] ?? true, (string) wp_json_encode($result));
        self::assertTrue($result['structuredContent']['read_only'] ?? false, (string) wp_json_encode($result));
        self::assertArrayNotHasKey('error', $result['structuredContent'] ?? []);
    }

    public function test_wordpress_abilities_register_public_media_ingest_and_export_its_contract(): void
    {
        $abilities = wp_get_abilities(['namespace' => 'nhk-v3']);
        self::assertSame(McpAbilityRegistration::abilityNames(), array_values(array_map(static fn (\WP_Ability $ability): string => $ability->get_name(), $abilities)));
        $read = wp_get_ability('nhk-v3/semantic-resolve');
        self::assertNotNull($read);
        self::assertSame('nhk-v3-content-operations', $read->get_category());
        self::assertTrue($read->get_meta_item('public'));
        self::assertTrue($read->get_meta_item('show_in_rest'));
        self::assertSame(['readonly' => true, 'destructive' => false, 'idempotent' => true], $read->get_meta_item('annotations'));
        $media = wp_get_ability('nhk-v3/media-ingest');
        self::assertNotNull($media);
        self::assertSame('NHK Image Intake / Upload Normalization', $media->get_label());
        self::assertFalse($media->get_meta_item('public'));
        self::assertFalse($media->get_meta_item('show_in_rest'));
        $mediaSchema = $media->get_input_schema();
        self::assertArrayHasKey('assets', $mediaSchema['properties']);
        self::assertArrayHasKey('wordpress_attachment_id', $mediaSchema['properties']['assets']['items']['properties']);
        $widgetUpload = wp_get_ability('nhk-v3/media-widget-upload');
        self::assertNotNull($widgetUpload);
        self::assertTrue($widgetUpload->get_meta_item('public'));
        self::assertTrue($widgetUpload->get_meta_item('show_in_rest'));
        self::assertSame('internal_admin_only', $widgetUpload->get_meta_item('surface'));
        $widgetOpen = wp_get_ability('nhk-v3/media-upload-widget-open');
        self::assertNotNull($widgetOpen);
        self::assertTrue($widgetOpen->get_meta_item('public'));
        self::assertTrue($widgetOpen->get_meta_item('show_in_rest'));
        self::assertSame(['readonly' => true, 'destructive' => false, 'idempotent' => true], $widgetOpen->get_meta_item('annotations'));
        $tools = array_column(McpToolCatalog::tools(), null, 'name');
        self::assertArrayHasKey('attachment_id', $tools['nhk.media.attachment.get']['inputSchema']['properties']);

        $export = rest_do_request(new \WP_REST_Request('GET', '/wp-abilities/v1/abilities/nhk-v3/media-ingest'));
        self::assertSame(401, $export->get_status());
        $previousUser = get_current_user_id();
        $users = get_users(['role' => 'administrator', 'number' => 1]);
        self::assertNotEmpty($users);
        $administrator = get_role('administrator');
        self::assertNotNull($administrator);
        $administrator->add_cap('read');
        $administrator->add_cap('upload_files');
        wp_set_current_user((int) $users[0]->ID);
        $batch = wp_get_ability('nhk-v3/media-upload-batch');
        self::assertNotNull($batch);
        self::assertTrue($batch->check_permissions());
        $batchSchema = $batch->get_input_schema();
        self::assertSame('array', $batchSchema['properties']['files']['type']);
        self::assertSame('binary', $batchSchema['properties']['files']['items']['format']);
        $batchExport = rest_do_request(new \WP_REST_Request('GET', '/wp-abilities/v1/abilities/nhk-v3/media-upload-batch'));
        self::assertSame(404, $batchExport->get_status(), (string) wp_json_encode($batchExport->get_data()));
        try {
            $export = rest_do_request(new \WP_REST_Request('GET', '/wp-abilities/v1/abilities/nhk-v3/media-ingest'));
            self::assertSame(404, $export->get_status(), (string) wp_json_encode($export->get_data()));
        } finally {
            wp_set_current_user($previousUser);
        }
        foreach (McpAbilityRegistration::governedAbilityNames() as $abilityName) {
            $ability = wp_get_ability($abilityName);
            self::assertNotNull($ability, $abilityName);
            if ($abilityName === 'nhk-v3/capture-ingest') {
                self::assertTrue($ability->get_meta_item('public'));
                self::assertTrue($ability->get_meta_item('show_in_rest'));
                self::assertSame(['files'], $ability->get_meta_item('_meta')['openai/fileParams']);
                $captureSchema = $ability->get_input_schema();
                self::assertSame([
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 1,
                    'items' => ['type' => 'string', 'enum' => ['video']],
                ], $captureSchema['properties']['resume_children']);
                self::assertSame(['EDITORIAL', 'AUTHORITY', 'MIXED'], $captureSchema['properties']['purpose']['enum']);
                self::assertSame(['PLAN', 'APPLY_APPROVED_PLAN'], $captureSchema['properties']['authority_intent']['properties']['mode']['enum']);
                $relation = $captureSchema['properties']['authority_intent']['properties']['relation_intents'];
                self::assertSame(['source_type', 'source_uuid', 'predicate', 'target_type', 'target_uuid', 'provenance', 'reason'], array_keys($relation['items']['properties']));
                self::assertSame(['source_type', 'source_uuid', 'predicate', 'target_type', 'target_uuid'], $relation['items']['required']);
                self::assertFalse($relation['items']['additionalProperties']);
                self::assertArrayHasKey('approved_plan_fingerprint', $captureSchema['properties']['authority_intent']['properties']);
                self::assertArrayHasKey('approved_candidate_ids', $captureSchema['properties']['authority_intent']['properties']);
                self::assertArrayHasKey('title', $captureSchema['properties']);
                self::assertArrayHasKey('excerpt', $captureSchema['properties']);
            } elseif ($abilityName === 'nhk-v3/media-widget-upload') {
                self::assertTrue($ability->get_meta_item('public'));
                self::assertTrue($ability->get_meta_item('show_in_rest'));
                self::assertSame('internal_admin_only', $ability->get_meta_item('surface'));
            } elseif (in_array($abilityName, [
                'nhk-v3/article-draft-update',
                'nhk-v3/article-publish-review',
                'nhk-v3/article-publish-approve',
                'nhk-v3/article-publish',
            ], true)) {
                self::assertTrue($ability->get_meta_item('public'));
                self::assertTrue($ability->get_meta_item('show_in_rest'));
                if ($abilityName === 'nhk-v3/article-draft-update') {
                    self::assertSame('internal_admin_only', $ability->get_meta_item('surface'));
                    self::assertSame(['post_id', 'fields', 'expected_state_token'], $ability->get_input_schema()['required']);
                }
            } else {
                $explicitInternal = in_array($abilityName, McpAbilityRegistration::explicitInternalAdminAbilityAllowlist(), true);
                self::assertSame($explicitInternal, $ability->get_meta_item('public'), $abilityName);
                self::assertSame($explicitInternal, $ability->get_meta_item('show_in_rest'), $abilityName);
                if ($explicitInternal) self::assertSame('internal_admin_only', $ability->get_meta_item('surface'), $abilityName);
            }
            self::assertFalse($ability->get_meta_item('annotations')['readonly']);
        }
        self::assertNotNull(wp_get_ability('nhk-v3/article-preflight'));
        self::assertNotNull(wp_get_ability('nhk-v3/article-ingest'));
        $docsBootstrap = wp_get_ability('nhk-v3/docs-bootstrap');
        $docsGet = wp_get_ability('nhk-v3/docs-get');
        $canonicalDocsBootstrap = wp_get_ability('nhk-v3/documentation-bootstrap');
        $canonicalDocsGet = wp_get_ability('nhk-v3/documentation-get');
        $canonicalDocsList = wp_get_ability('nhk-v3/documentation-list');
        self::assertNotNull($docsBootstrap);
        self::assertNotNull($docsGet);
        self::assertNotNull($canonicalDocsBootstrap);
        self::assertNotNull($canonicalDocsGet);
        self::assertNotNull($canonicalDocsList);
        self::assertSame(['readonly' => true, 'destructive' => false, 'idempotent' => true], $docsBootstrap->get_meta_item('annotations'));
        self::assertSame(['readonly' => true, 'destructive' => false, 'idempotent' => true], $docsGet->get_meta_item('annotations'));
        self::assertSame('object', $docsBootstrap->get_input_schema()['type']);
        self::assertSame(McpDocumentationRegistry::documentKeys(), $docsGet->get_input_schema()['properties']['document_key']['enum']);
        self::assertSame(['path'], $canonicalDocsGet->get_input_schema()['required']);
        self::assertArrayHasKey('path_prefix', $canonicalDocsList->get_input_schema()['properties']);
        $administrator = get_role('administrator');
        self::assertNotNull($administrator);
        $administrator->add_cap('read');
        $users = get_users(['role' => 'administrator', 'number' => 1]);
        self::assertNotEmpty($users);
        $previousUser = get_current_user_id();
        wp_set_current_user((int) $users[0]->ID);
        try {
            self::assertSame(['resolved' => [], 'candidates' => [], 'ambiguities' => [], 'missing' => [], 'conflicts' => [], 'relations' => []], $read->execute(['context' => []]));
            $bootstrap = $docsBootstrap->execute([]);
            self::assertIsArray($bootstrap);
            self::assertSame('constitution', $bootstrap['constitution']['document_key']);
            $document = $docsGet->execute(['document_key' => 'read-first']);
            self::assertIsArray($document);
            self::assertStringContainsString('Mandatory Read-First Router', $document['content']);
            $unknown = $docsGet->execute(['document_key' => '../wp-config.php']);
            self::assertInstanceOf(\WP_Error::class, $unknown);
        } finally {
            wp_set_current_user($previousUser);
        }
    }

    public function test_easy_mcp_tools_list_serializes_media_ingest_ability(): void
    {
        if (!class_exists('Easy_MCP_AI\\Tools\\Tool_Registry') || !class_exists('Easy_MCP_AI\\Tools\\Dynamic_Tool_Registrar')) {
            self::markTestSkipped('Easy MCP AI is required for the bridge serialization assertion.');
        }

        $registry = new \Easy_MCP_AI\Tools\Tool_Registry();
        (new \Easy_MCP_AI\Tools\Dynamic_Tool_Registrar())->register_to($registry);
        $tools = $registry->get_all_definitions();
        $byName = array_column($tools, null, 'name');

        self::assertArrayHasKey('wp_ability_nhk_v3_video_ingest', $byName);
        self::assertArrayHasKey('wp_ability_nhk_v3_media_ingest', $byName);
        self::assertSame('object', $byName['wp_ability_nhk_v3_media_ingest']['inputSchema']['type']);
        self::assertArrayHasKey('assets', $byName['wp_ability_nhk_v3_media_ingest']['inputSchema']['properties']);
        self::assertArrayHasKey(
            'wordpress_attachment_id',
            $byName['wp_ability_nhk_v3_media_ingest']['inputSchema']['properties']['assets']['items']['properties']
        );
    }

    public function test_easy_mcp_tools_list_serializes_existing_capture_continuation_schema(): void
    {
        if (!class_exists('Easy_MCP_AI\\Tools\\Tool_Registry') || !class_exists('Easy_MCP_AI\\Tools\\Dynamic_Tool_Registrar')) {
            self::markTestSkipped('Easy MCP AI is required for the Capture continuation bridge assertion.');
        }

        $registry = new \Easy_MCP_AI\Tools\Tool_Registry();
        (new \Easy_MCP_AI\Tools\Dynamic_Tool_Registrar())->register_to($registry);
        $tools = array_column($registry->get_all_definitions(), null, 'name');
        $capture = $tools['wp_ability_nhk_v3_capture_ingest'] ?? null;

        self::assertIsArray($capture);
        self::assertSame('object', $capture['inputSchema']['type']);
        self::assertArrayHasKey('capture_id', $capture['inputSchema']['properties']);
        self::assertSame('string', $capture['inputSchema']['properties']['capture_id']['type']);
        self::assertSame('uuid', $capture['inputSchema']['properties']['capture_id']['format']);
        self::assertSame([
            'type' => 'array',
            'minItems' => 1,
            'maxItems' => 1,
            'items' => ['type' => 'string', 'enum' => ['video']],
        ], $capture['inputSchema']['properties']['resume_children']);
        self::assertNotContains('capture_id', $capture['inputSchema']['required']);
        $request = new \WP_REST_Request('POST', '/easy-mcp-ai/v1/mcp');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body((string) wp_json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']));
        $wire = \NHK\Core\Infrastructure\Mcp\EasyMcpNativeFileCompatibilityAdapter::projectFinalToolsListDescriptor(
            ['result' => ['tools' => [$capture]]], rest_get_server(), $request,
        );
        self::assertSame(['files'], $wire['result']['tools'][0]['_meta']['openai/fileParams']);
        $batch = $wire['result']['tools'][0]['inputSchema']['properties']['dictionary_items'] ?? null;
        self::assertIsArray($batch);
        self::assertSame(1, $batch['minItems']);
        self::assertSame(100, $batch['maxItems']);
        self::assertSame(['item_key', 'text', 'dictionary_owner_plan'], $batch['items']['required']);
    }

    public function test_easy_mcp_tools_list_serializes_explicit_proposal_lifecycle_abilities(): void
    {
        if (!class_exists('Easy_MCP_AI\\Tools\\Tool_Registry') || !class_exists('Easy_MCP_AI\\Tools\\Dynamic_Tool_Registrar')) {
            self::markTestSkipped('Easy MCP AI is required for the Proposal lifecycle bridge assertion.');
        }

        $previous = get_option('easy_mcp_ai_enabled_abilities', []);
        $explicit = [
            'nhk-v3/proposal-submit',
            'nhk-v3/proposal-approve',
            'nhk-v3/proposal-apply',
        ];
        update_option('easy_mcp_ai_enabled_abilities', array_values(array_unique(array_merge((array) $previous, $explicit))), false);

        try {
            $registry = new \Easy_MCP_AI\Tools\Tool_Registry();
            (new \Easy_MCP_AI\Tools\Dynamic_Tool_Registrar())->register_to($registry);
            $tools = array_column($registry->get_all_definitions(), null, 'name');

            self::assertSame(['id'], $tools['wp_ability_nhk_v3_proposal_submit']['inputSchema']['required']);
            self::assertSame(['id', 'content_fingerprint', 'dependency_fingerprint'], $tools['wp_ability_nhk_v3_proposal_approve']['inputSchema']['required']);
            self::assertSame(['id'], $tools['wp_ability_nhk_v3_proposal_apply']['inputSchema']['required']);
            foreach (['submit', 'approve', 'apply'] as $action) {
                self::assertSame('object', $tools['wp_ability_nhk_v3_proposal_' . $action]['inputSchema']['type'], $action);
            }
        } finally {
            update_option('easy_mcp_ai_enabled_abilities', $previous, false);
        }
    }

    public function test_easy_mcp_export_diagnostic_is_clean_for_media_and_video(): void
    {
        if (!class_exists('Easy_MCP_AI\\Tools\\Tool_Registry') || !class_exists('Easy_MCP_AI\\Tools\\Dynamic_Tool_Registrar')) {
            self::markTestSkipped('Easy MCP AI is required for the bridge diagnostic assertion.');
        }

        $diagnostics = McpAbilityRegistration::easyMcpExportDiagnostics();
        $diagnosticIds = array_column($diagnostics, 'ability_id');

        self::assertNotContains('nhk-v3/media-ingest', $diagnosticIds, (string) wp_json_encode($diagnostics));
        self::assertNotContains('nhk-v3/video-ingest', $diagnosticIds, (string) wp_json_encode($diagnostics));
        self::assertNotContains('nhk-v3/*', $diagnosticIds, (string) wp_json_encode($diagnostics));

        $media = wp_get_ability('nhk-v3/media-ingest');
        self::assertNotNull($media);
        self::assertTrue(method_exists($media, 'execute'));
        self::assertTrue(method_exists($media, 'check_permissions'));
    }

    public function test_article_preflight_research_for_existing_post_reads_media_usage_inventory(): void
    {
        $postId = wp_insert_post([
            'post_title' => 'NHK Article preflight integration fixture',
            'post_content' => 'Disposable integration fixture.',
            'post_status' => 'draft',
            'post_type' => 'post',
        ], true);
        self::assertIsInt($postId);
        self::assertGreaterThan(0, $postId);
        $users = get_users(['role' => 'administrator', 'number' => 1]);
        self::assertNotEmpty($users);
        $administrator = get_role('administrator');
        self::assertNotNull($administrator);
        $administrator->add_cap('read');
        $previousUser = get_current_user_id();
        wp_set_current_user((int) $users[0]->ID);
        try {
            $post = get_post($postId);
            self::assertNotNull($post);

            $response = $this->request('tools/call', [
                'id' => $postId,
                'params' => [
                    'name' => 'nhk.article.preflight',
                    'arguments' => [
                        'intent' => 'reconcile',
                        'research_topic' => (string) $post->post_title,
                        'target_wp_post' => [
                            'endpoint_type' => 'wp_post',
                            'endpoint_key' => '1:' . $postId,
                        ],
                        'research_subject' => [
                            'subjects' => [
                                ['type' => 'variant', 'id' => '95873bfe-d978-4eda-a5a2-ce9ba79625df'],
                                ['type' => 'music', 'id' => '4b01eb30-2b44-4c9c-a000-781bb8cb9206'],
                                ['type' => 'music', 'id' => '1ffade21-4cb8-44b5-ac1f-16de4ee533f6'],
                            ],
                        ],
                    ],
                ],
            ], ['Mcp-Name' => 'nhk.article.preflight']);

            self::assertSame(200, $response->get_status(), (string) wp_json_encode($response->get_data()));
            $result = $response->get_data()['result'];
            self::assertFalse($result['isError'] ?? true, (string) wp_json_encode($result));
            $packet = $result['structuredContent'];
            self::assertNotSame('unavailable', $packet['inventory']['status'] ?? null, (string) wp_json_encode($packet));
            self::assertNotContains('RUNTIME_UNAVAILABLE', $packet['blockers'] ?? [], (string) wp_json_encode($packet));
            self::assertStringNotContainsString('Call to a member function listByEndpoint() on null', (string) ($packet['inventory']['reason'] ?? ''), (string) wp_json_encode($packet));
        } finally {
            wp_set_current_user($previousUser);
            wp_delete_post($postId, true);
        }
    }

    public function test_tools_call_enforces_required_and_uuid_schema_arguments(): void
    {
        $missing = $this->request('tools/call', ['id' => 22, 'params' => ['name' => 'nhk.entity.get', 'arguments' => ['type' => 'brand']]], ['Mcp-Name' => 'nhk.entity.get']);
        self::assertSame(400, $missing->get_status());
        self::assertSame(-32602, $missing->get_data()['error']['code']);
        $invalid = $this->request('tools/call', ['id' => 23, 'params' => ['name' => 'nhk.entity.get', 'arguments' => ['type' => 'brand', 'id' => '00000000-0000-0000-0000-000000000000']]], ['Mcp-Name' => 'nhk.entity.get']);
        self::assertSame(400, $invalid->get_status());
        self::assertSame(-32602, $invalid->get_data()['error']['code']);
        $empty = $this->request('tools/call', ['id' => 25, 'params' => ['name' => 'nhk.entity.get', 'arguments' => ['type' => '', 'id' => '550E8400-E29B-41D4-A716-446655440000']]], ['Mcp-Name' => 'nhk.entity.get']);
        self::assertSame(400, $empty->get_status());
        self::assertSame(-32602, $empty->get_data()['error']['code']);
        $uppercase = $this->request('tools/call', ['id' => 24, 'params' => ['name' => 'nhk.entity.get', 'arguments' => ['type' => 'brand', 'id' => '550E8400-E29B-41D4-A716-446655440000']]], ['Mcp-Name' => 'nhk.entity.get']);
        self::assertSame(200, $uppercase->get_status());
        self::assertFalse($uppercase->get_data()['result']['isError']);
        $readBack = $uppercase->get_data()['result']['structuredContent'];
        self::assertSame('NOT_FOUND', $readBack['status']);
        self::assertSame('CANONICAL_RECORD_NOT_FOUND', $readBack['reason']);
        self::assertFalse($readBack['found']);
        self::assertFalse($readBack['mutated']);
    }

    public function test_standard_modern_initialize_accepts_protocol_version_in_params_without_custom_headers(): void
    {
        $request = new \WP_REST_Request('POST', '/nhk/v1/mcp');
        $request->set_header('MCP-Protocol-Version', '2026-07-28');
        $request->set_header('Content-Type', 'application/json');
        $request->set_header('Accept', 'application/json, text/event-stream');
        $request->set_body(wp_json_encode(['jsonrpc' => '2.0', 'id' => 19, 'method' => 'initialize', 'params' => ['protocolVersion' => '2026-07-28', 'capabilities' => [], 'clientInfo' => ['name' => 'standard-client', 'version' => '1.0']]]));
        $response = rest_do_request($request);
        self::assertSame(200, $response->get_status());
        self::assertSame('2026-07-28', $response->get_data()['result']['protocolVersion']);
    }

    public function test_standard_modern_tools_list_accepts_header_only_after_initialize(): void
    {
        $request = new \WP_REST_Request('POST', '/nhk/v1/mcp');
        $request->set_header('MCP-Protocol-Version', '2026-07-28');
        $request->set_header('Content-Type', 'application/json');
        $request->set_header('Accept', 'application/json, text/event-stream');
        $request->set_body(wp_json_encode(['jsonrpc' => '2.0', 'id' => 20, 'method' => 'tools/list', 'params' => []]));
        $response = rest_do_request($request);
        self::assertSame(200, $response->get_status());
        self::assertCount(count(\NHK\Core\Application\Mcp\McpToolCatalog::tools()), $response->get_data()['result']['tools']);
    }

    public function test_standard_modern_tools_call_accepts_header_only_without_custom_method_headers(): void
    {
        $request = new \WP_REST_Request('POST', '/nhk/v1/mcp');
        $request->set_header('MCP-Protocol-Version', '2026-07-28');
        $request->set_header('Content-Type', 'application/json');
        $request->set_header('Accept', 'application/json, text/event-stream');
        $request->set_body(wp_json_encode(['jsonrpc' => '2.0', 'id' => 21, 'method' => 'tools/call', 'params' => ['name' => 'nhk.search', 'arguments' => ['q' => 'odo', 'page' => 1, 'per_page' => 1]]]));
        $response = rest_do_request($request);
        self::assertSame(200, $response->get_status());
        self::assertFalse($response->get_data()['result']['isError']);
    }

    public function test_standard_initialized_notification_returns_202_without_a_response_body(): void
    {
        $request = new \WP_REST_Request('POST', '/nhk/v1/mcp');
        $request->set_header('MCP-Protocol-Version', '2026-07-28');
        $request->set_header('Content-Type', 'application/json');
        $request->set_header('Accept', 'application/json, text/event-stream');
        $request->set_body(wp_json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized', 'params' => []]));
        $response = rest_do_request($request);
        self::assertSame(202, $response->get_status());
        self::assertNull($response->get_data());
    }

    public function test_mcp_protocol_headers_are_allowed_by_wordpress_cors_filter(): void
    {
        $headers = apply_filters('rest_allowed_cors_headers', ['Authorization', 'Content-Type']);
        self::assertContains('MCP-Protocol-Version', $headers);
        self::assertContains('Mcp-Method', $headers);
        self::assertContains('Mcp-Name', $headers);
    }

    public function test_modern_header_body_mismatch_is_rejected(): void
    {
        $response = $this->request('tools/list', ['id' => 2], ['Mcp-Method' => 'tools/call']);
        self::assertSame(400, $response->get_status());
        self::assertSame(-32020, $response->get_data()['error']['code']);
    }

    public function test_modern_streamable_http_requires_both_response_media_types(): void
    {
        $response = $this->request('tools/list', ['id' => 21], ['Accept' => 'application/json']);
        self::assertSame(400, $response->get_status());
        self::assertSame(-32020, $response->get_data()['error']['code']);
    }

    public function test_unauthenticated_governed_tool_call_is_rejected(): void
    {
        $response = $this->request('tools/call', ['id' => 3, 'params' => ['name' => 'nhk.proposal.create', 'arguments' => ['operation' => 'create', 'payload' => ['name' => 'blocked']]]], ['Mcp-Name' => 'nhk.proposal.create']);
        self::assertSame(200, $response->get_status());
        self::assertTrue($response->get_data()['result']['isError']);
        self::assertSame('DIRECT_WRITE_BLOCKED', $response->get_data()['result']['structuredContent']['error']['code']);
    }

    public function test_unauthenticated_direct_writer_is_blocked_before_schema_or_mutation(): void
    {
        $response = $this->request('tools/call', ['id' => 26, 'params' => ['name' => 'nhk.proposal.create', 'arguments' => ['operation' => 'create', 'payload' => [], 'target_uuid' => null]]], ['Mcp-Name' => 'nhk.proposal.create']);
        self::assertSame(200, $response->get_status());
        self::assertTrue($response->get_data()['result']['isError']);
        self::assertSame('DIRECT_WRITE_BLOCKED', $response->get_data()['result']['structuredContent']['error']['code']);
    }

    public function test_rest_proposal_create_normalizes_empty_optional_target_uuid(): void
    {
        $users = get_users(['role' => 'administrator', 'number' => 1]);
        self::assertNotEmpty($users);
        GovernanceCapabilities::register();
        $previousUser = get_current_user_id();
        wp_set_current_user((int) $users[0]->ID);
        global $wpdb;
        $idempotencyKey = 'rest-empty-target-' . bin2hex(random_bytes(4));
        try {
            $request = new \WP_REST_Request('POST', '/nhk/v1/governance/proposals');
            $request->set_header('Content-Type', 'application/json');
            $request->set_body(wp_json_encode(['operation' => 'create', 'entity_type' => 'brand', 'target_uuid' => '', 'idempotency_key' => $idempotencyKey, 'payload' => ['stable_key' => $idempotencyKey, 'name' => 'REST empty target']]));
            $response = rest_do_request($request);
            self::assertSame(200, $response->get_status(), (string) wp_json_encode($response->get_data()));
            self::assertNull($response->get_data()['target_uuid']);
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}nhk_proposals WHERE idempotency_key=%s", $idempotencyKey));
        } finally {
            wp_set_current_user($previousUser);
        }
    }

    public function test_unauthenticated_media_ingest_is_rejected_before_proposal_creation(): void
    {
        $response = $this->request('tools/call', ['id' => 4, 'params' => ['name' => 'nhk.media.ingest', 'arguments' => ['stable_key' => 'blocked-media', 'name' => 'Blocked Media']]], ['Mcp-Name' => 'nhk.media.ingest']);
        self::assertSame(200, $response->get_status());
        self::assertTrue($response->get_data()['result']['isError']);
        self::assertSame('DIRECT_WRITE_BLOCKED', $response->get_data()['result']['structuredContent']['error']['code']);
    }

    public function test_legacy_media_apply_fails_closed_and_signed_capture_binds_canonical_media(): void
    {
        $users = get_users(['role' => 'administrator', 'number' => 1]);
        if ($users === []) {
            $createdUser = wp_insert_user(['user_login' => 'nhk-mcp-' . bin2hex(random_bytes(4)), 'user_pass' => wp_generate_password(32, true, true), 'user_email' => 'nhk-mcp-' . bin2hex(random_bytes(4)) . '@example.test', 'role' => 'administrator']);
            if (is_wp_error($createdUser)) self::fail($createdUser->get_error_message());
            $users = [get_user_by('id', (int) $createdUser)];
        }
        self::assertNotNull($users[0]);
        GovernanceCapabilities::register();
        $previousUser = get_current_user_id();
        wp_set_current_user((int) $users[0]->ID);
        global $wpdb;
        $stableKey = 'mcp-media-' . bin2hex(random_bytes(4));
        $assetChecksum = hash('sha256', $stableKey);
        try {
            $invalid = $this->request('tools/call', ['id' => 50, 'params' => ['name' => 'nhk.media.ingest', 'arguments' => [
                'stable_key' => $stableKey . '-invalid',
                'name' => 'Invalid MCP media',
                'assets' => [['storage_key' => 'uploads/mcp/missing-kind.jpg']],
            ]]], ['Mcp-Name' => 'nhk.media.ingest']);
            self::assertSame(400, $invalid->get_status());
            self::assertSame(-32602, $invalid->get_data()['error']['code']);

            $invalidStableKey = $this->request('tools/call', ['id' => 51, 'params' => ['name' => 'nhk.media.ingest', 'arguments' => [
                'stable_key' => 'Invalid Stable Key',
                'name' => 'Invalid stable key media',
            ]]], ['Mcp-Name' => 'nhk.media.ingest']);
            self::assertSame(400, $invalidStableKey->get_status());
            self::assertSame(-32602, $invalidStableKey->get_data()['error']['code']);

            $create = $this->request('tools/call', ['id' => 5, 'params' => ['name' => 'nhk.media.ingest', 'arguments' => [
                'stable_key' => $stableKey,
                'name' => 'MCP ' . $stableKey,
                'readiness' => 'draft',
                'provenance' => ['source' => 'mcp-integration-test'],
                'assets' => [['kind' => 'original', 'storage_key' => 'uploads/mcp/' . $stableKey . '.jpg', 'checksum' => $assetChecksum, 'mime_type' => 'image/jpeg', 'byte_size' => 12, 'width' => 1200, 'height' => 800]],
                'usages' => [['endpoint_type' => 'wp_post', 'endpoint_key' => '1:42', 'role' => 'gallery']],
            ]]], ['Mcp-Name' => 'nhk.media.ingest']);
            self::assertSame(200, $create->get_status(), (string) wp_json_encode($create->get_data()));
            $created = $create->get_data()['result']['structuredContent'];
            self::assertFalse($create->get_data()['result']['isError']);
            self::assertSame('awaiting_review', $created['status']);
            self::assertSame('REVIEW_REQUIRED', $created['mode']);
            self::assertSame('review', $created['gate_reached']);
            $proposalId = (string) $created['proposal_id'];
            $proposal = (new WpdbProposalRepository($wpdb))->find($proposalId);
            self::assertNotNull($proposal, (string) wp_json_encode($created));

            $submit = $this->request('tools/call', ['id' => 6, 'params' => ['name' => 'nhk.proposal.submit', 'arguments' => ['id' => $proposalId]]], ['Mcp-Name' => 'nhk.proposal.submit']);
            self::assertSame(200, $submit->get_status());
            $approve = $this->request('tools/call', ['id' => 7, 'params' => ['name' => 'nhk.proposal.approve', 'arguments' => ['id' => $proposalId, 'content_fingerprint' => $proposal->contentFingerprint, 'dependency_fingerprint' => $proposal->dependencyFingerprint]]], ['Mcp-Name' => 'nhk.proposal.approve']);
            self::assertSame(200, $approve->get_status());
            $apply = $this->request('tools/call', ['id' => 8, 'params' => ['name' => 'nhk.proposal.apply', 'arguments' => ['id' => $proposalId]]], ['Mcp-Name' => 'nhk.proposal.apply']);
            self::assertSame(200, $apply->get_status());
            $applied = $apply->get_data()['result']['structuredContent'];
            self::assertTrue($apply->get_data()['result']['isError']);
            self::assertSame('STAGING_OPERATION_UNREGISTERED', $applied['error']['code'] ?? null);
            $media = new WpdbMediaRepository($wpdb);
            self::assertNull($media->findByStableKey($stableKey));

            $assets = new WpdbMediaAssetRepository($wpdb);
            $usage = new \NHK\Core\Infrastructure\Media\WpdbMediaUsageRepository($wpdb);
            $service = new \NHK\Core\Application\Media\MediaService($media, $assets, $usage);
            $bridge = new \NHK\Core\Infrastructure\Media\WordPressMediaAttachmentBridge($wpdb, $service, $media, $assets);
            $sourceFile = tempnam(sys_get_temp_dir(), 'nhk-media-test-');
            self::assertIsString($sourceFile);
            try {
                self::assertTrue(copy(ABSPATH . 'wp-admin/images/post-formats-vs.png', $sourceFile));
                $attachment = (new \NHK\Core\Infrastructure\Media\WordPressMediaAttachmentIngestor($bridge))->ingest(
                    ['error' => UPLOAD_ERR_OK, 'tmp_name' => $sourceFile], $stableKey . '.png', 'Ảnh kiểm thử MCP', 1200, 1200, 82,
                );
            } finally {
                if (is_file($sourceFile)) unlink($sourceFile);
            }
            $mediaId = $attachment['media_id'];
            self::assertSame('ready', $media->findByCanonicalId($mediaId)?->readiness);
            $ownerAssets = $assets->listByMediaId($mediaId);
            self::assertCount(2, $ownerAssets);
            self::assertSame(['derivative' => 'PUBLIC', 'original' => 'PRIVATE'], array_replace(
                ['derivative' => null, 'original' => null], array_column($ownerAssets, 'visibility', 'kind'),
            ));

            $authority = new \NHK\Core\Infrastructure\Authority\WpdbAuthorityRepository($wpdb);
            $types = new \NHK\Core\Domain\Authority\EntityTypeRegistry();
            \NHK\Core\Domain\Authority\CanonicalEntityTypeCatalog::registerInto($types);
            $service = new \NHK\Core\Application\Authority\AuthorityService($authority, $types);
            $target = $service->create('specimen', $stableKey . '-fixture', 'Hiện vật kiểm thử gắn ảnh ' . $stableKey);
            try {
                $checkpoint = (new McpDocumentationRegistry())->bootstrap();
                $bound = $this->request('tools/call', ['id' => 53, 'params' => ['name' => 'nhk.capture.ingest', 'arguments' => [
                    'intent' => 'MEDIA_ENRICHMENT',
                    'idempotency_key' => $stableKey . '-capture',
                    'documentation_checkpoint' => array_intersect_key($checkpoint, array_flip(['manifest_hash', 'documentation_version'])),
                    'media_bindings' => [[
                        'media_ref' => ['media_id' => $mediaId],
                        'target' => ['type' => 'specimen', 'id' => $target->canonicalId],
                        'role' => 'representative',
                        'selection_source' => 'USER_EXPLICIT',
                        'selection_policy' => 'PINNED',
                        'seo' => ['alt_text' => 'Ảnh đại diện của hiện vật kiểm thử'],
                    ]],
                ]]], ['Mcp-Name' => 'nhk.capture.ingest']);
                $body = $bound->get_data()['result'];
                self::assertFalse($body['isError'], (string) wp_json_encode($body));
                self::assertSame('COMPLETE', $body['structuredContent']['status'] ?? null, (string) wp_json_encode($body['structuredContent']['diagnostics']['failure'] ?? []));
                self::assertSame([$mediaId], array_column($usage->listByEndpoint('specimen', $target->canonicalId), 'mediaId'));
            } finally {
                $service->retire($target->canonicalId, $target->revision);
            }
        } finally {
            wp_set_current_user($previousUser);
        }
    }

    public function test_public_media_read_exposes_reader_safe_asset_url(): void
    {
        global $wpdb;
        $media = (new WpdbMediaRepository($wpdb))->create(new Media(\NHK\Core\Shared\Uuid\UuidCodec::newV7(), 'mcp-public-media-' . bin2hex(random_bytes(4)), 'Public Media', 'ready'));
        $upload = wp_upload_dir();
        $mediaRoot = is_array($upload) ? (string) ($upload['basedir'] ?? '') : '';
        $assetDirectory = $mediaRoot . '/public';
        wp_mkdir_p($assetDirectory);
        file_put_contents($assetDirectory . '/asset.jpg', 'public-asset');
        $asset = (new WpdbMediaAssetRepository($wpdb))->create(new \NHK\Core\Domain\Media\MediaAsset(\NHK\Core\Shared\Uuid\UuidCodec::newV7(), $media->canonicalId, 'original', 'public/asset.jpg', hash('sha256', 'public-asset'), 'image/jpeg', 12, 20, 10, 'PUBLIC'));
        try {
            $read = $this->request('tools/call', ['id' => 52, 'params' => ['name' => 'nhk.media.get', 'arguments' => ['id' => $media->canonicalId]]], ['Mcp-Name' => 'nhk.media.get']);
            self::assertSame(200, $read->get_status());
            self::assertFalse($read->get_data()['result']['isError']);
            self::assertSame('/media/asset/' . $asset->assetId . '/', $read->get_data()['result']['structuredContent']['assets'][0]['public_url']);
            self::assertArrayNotHasKey('storage_key', $read->get_data()['result']['structuredContent']['assets'][0]);
        } finally {
            unlink($assetDirectory . '/asset.jpg');
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}nhk_media_assets WHERE asset_uuid=%s", \NHK\Core\Shared\Uuid\UuidCodec::toBinary($asset->assetId)));
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}nhk_media WHERE canonical_uuid=%s", \NHK\Core\Shared\Uuid\UuidCodec::toBinary($media->canonicalId)));
        }
    }

    public function test_capture_media_usage_operation_preserves_scope_capture_revision(): void
    {
        $users = get_users(['role' => 'administrator', 'number' => 1]);
        self::assertNotEmpty($users);
        $previousUser = get_current_user_id();
        wp_set_current_user((int) $users[0]->ID);
        global $wpdb;
        $suffix = bin2hex(random_bytes(4));
        $media = null;
        $target = null;
        try {
            $mediaRepo = new WpdbMediaRepository($wpdb);
            $assetRepo = new WpdbMediaAssetRepository($wpdb);
            $usageRepo = new \NHK\Core\Infrastructure\Media\WpdbMediaUsageRepository($wpdb);
            $media = $mediaRepo->create(new Media(\NHK\Core\Shared\Uuid\UuidCodec::newV7(), 'capture-media-' . $suffix, 'Capture media ' . $suffix, 'ready'));
            $authority = new \NHK\Core\Infrastructure\Authority\WpdbAuthorityRepository($wpdb);
            $types = new \NHK\Core\Domain\Authority\EntityTypeRegistry();
            \NHK\Core\Domain\Authority\CanonicalEntityTypeCatalog::registerInto($types);
            $authorityService = new \NHK\Core\Application\Authority\AuthorityService($authority, $types);
            $target = $authorityService->create('specimen', 'capture-media-target-' . $suffix, 'Capture media target ' . $suffix);
            $checkpoint = (new McpDocumentationRegistry())->bootstrap();
            $response = $this->request('tools/call', ['id' => 901, 'params' => ['name' => 'nhk.capture.ingest', 'arguments' => [
                'intent' => 'MEDIA_ENRICHMENT',
                'idempotency_key' => 'capture-media-operation-' . $suffix,
                'documentation_checkpoint' => array_intersect_key($checkpoint, array_flip(['manifest_hash', 'documentation_version'])),
                'media_operations' => [[
                    'operation' => 'add',
                    'idempotency_key' => 'capture-media-operation-' . $suffix . ':usage',
                    'media' => ['id' => $media->canonicalId],
                    'target' => ['type' => 'specimen', 'id' => $target->canonicalId],
                    'usage_id' => \NHK\Core\Shared\Uuid\UuidCodec::newV7(),
                    'role' => 'gallery',
                    'placement_key' => 'gallery:0',
                ]],
            ]]], ['Mcp-Name' => 'nhk.capture.ingest']);
            $body = $response->get_data()['result'] ?? [];
            self::assertFalse($body['isError'] ?? true, (string) wp_json_encode($response->get_data()));
            self::assertSame('FAILED_RETRYABLE', $body['structuredContent']['status'] ?? null, (string) wp_json_encode($response->get_data()));
            $operation = $body['structuredContent']['diagnostics']['media_enrichment']['governed_media_operations'][0] ?? [];
            $proposalId = (string) ($operation['proposal_id'] ?? '');
            self::assertNotSame('', $proposalId);
            $proposal = (new WpdbProposalRepository($wpdb))->find($proposalId);
            self::assertNotNull($proposal);
            self::assertSame(
                (int) ($proposal->payload['staging_acceptance']['capture_revision'] ?? 0),
                (int) ($proposal->payload['capture_revision'] ?? 0),
            );
        } finally {
            if ($target !== null) {
                try { $authorityService->retire($target->canonicalId, $target->revision); } catch (\Throwable) {}
            }
            if ($media !== null) {
                $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}nhk_media_usages WHERE media_id=(SELECT id FROM {$wpdb->prefix}nhk_media WHERE canonical_uuid=%s)", \NHK\Core\Shared\Uuid\UuidCodec::toBinary($media->canonicalId)));
                $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}nhk_media_assets WHERE media_id=(SELECT id FROM {$wpdb->prefix}nhk_media WHERE canonical_uuid=%s)", \NHK\Core\Shared\Uuid\UuidCodec::toBinary($media->canonicalId)));
                $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}nhk_media WHERE canonical_uuid=%s", \NHK\Core\Shared\Uuid\UuidCodec::toBinary($media->canonicalId)));
            }
            wp_set_current_user($previousUser);
        }
    }

    public function test_authenticated_video_ingest_runs_through_governed_lifecycle(): void
    {
        $users = get_users(['role' => 'administrator', 'number' => 1]);
        self::assertNotEmpty($users);
        GovernanceCapabilities::register();
        $previousUser = get_current_user_id();
        wp_set_current_user((int) $users[0]->ID);
        global $wpdb;
        $videoId = substr(bin2hex(random_bytes(8)), 0, 11);
        try {
            $invalidUrl = $this->request('tools/call', ['id' => 8, 'params' => ['name' => 'nhk.video.ingest', 'arguments' => [
                'url' => 'not-a-uri',
            ]]], ['Mcp-Name' => 'nhk.video.ingest']);
            self::assertSame(400, $invalidUrl->get_status());
            self::assertSame(-32602, $invalidUrl->get_data()['error']['code']);

            $create = $this->request('tools/call', ['id' => 9, 'params' => ['name' => 'nhk.video.ingest', 'arguments' => [
                'url' => 'https://youtu.be/' . $videoId,
                'title' => 'MCP video ' . $videoId,
                'metadata' => ['source' => 'mcp-integration-test', 'visibility' => 'PUBLIC',
                    'outcome_obligations' => ['obligations' => ['relations' => ['class' => 'REQUIRED']]],
                ],
            ]]], ['Mcp-Name' => 'nhk.video.ingest']);
            self::assertSame(200, $create->get_status(), (string) wp_json_encode($create->get_data()));
            $created = $create->get_data()['result']['structuredContent'];
            self::assertFalse($create->get_data()['result']['isError']);
            self::assertSame('awaiting_review', $created['status']);
            self::assertSame('REVIEW_REQUIRED', $created['mode']);
            self::assertSame('review', $created['gate_reached']);
            $proposalId = (string) $created['proposal_id'];
            $proposal = (new WpdbProposalRepository($wpdb))->find($proposalId);
            self::assertNotNull($proposal);

            $submit = $this->request('tools/call', ['id' => 10, 'params' => ['name' => 'nhk.proposal.submit', 'arguments' => ['id' => $proposalId]]], ['Mcp-Name' => 'nhk.proposal.submit']);
            self::assertSame(200, $submit->get_status());
            $approve = $this->request('tools/call', ['id' => 11, 'params' => ['name' => 'nhk.proposal.approve', 'arguments' => ['id' => $proposalId, 'content_fingerprint' => $proposal->contentFingerprint, 'dependency_fingerprint' => $proposal->dependencyFingerprint]]], ['Mcp-Name' => 'nhk.proposal.approve']);
            self::assertSame(200, $approve->get_status());
            $eligibility = $this->request('tools/call', ['id' => 12, 'params' => ['name' => 'nhk.proposal.eligibility', 'arguments' => ['id' => $proposalId]]], ['Mcp-Name' => 'nhk.proposal.eligibility']);
            self::assertSame(200, $eligibility->get_status());
            self::assertFalse($eligibility->get_data()['result']['structuredContent']['ready']);
            self::assertContains('NO_SEMANTIC_ATTACHMENT', $eligibility->get_data()['result']['structuredContent']['reasons']);
            self::assertContains('SOURCE_UNAVAILABLE', $eligibility->get_data()['result']['structuredContent']['reasons']);
            $apply = $this->request('tools/call', ['id' => 13, 'params' => ['name' => 'nhk.proposal.apply', 'arguments' => ['id' => $proposalId]]], ['Mcp-Name' => 'nhk.proposal.apply']);
            self::assertSame(200, $apply->get_status());
            $applied = $apply->get_data()['result']['structuredContent'];
            self::assertTrue($apply->get_data()['result']['isError'], (string) wp_json_encode($apply->get_data()));
            self::assertSame('STAGING_SCOPE_REQUIRED', $applied['error']['code'] ?? null);
        } finally {
            wp_set_current_user($previousUser);
        }
    }

    public function test_authenticated_knowledge_source_and_evidence_ingest_run_through_governed_lifecycle(): void
    {
        $users = get_users(['role' => 'administrator', 'number' => 1]);
        self::assertNotEmpty($users);
        GovernanceCapabilities::register();
        $previousUser = get_current_user_id();
        wp_set_current_user((int) $users[0]->ID);
        global $wpdb;
        $suffix = bin2hex(random_bytes(4));
        try {
            $sourceKey = 'mcp-source-' . $suffix;
            $locator = 'https://example.test/mcp/' . $suffix;
            $sourceInput = ['stable_key' => $sourceKey, 'title' => 'MCP source ' . $suffix,
                'source_type' => 'catalog', 'locator' => $locator, 'visibility' => 'PUBLIC'];
            $this->assertDirectIngestBlocked('nhk.source.ingest', $sourceInput, 30);
            $sources = new WpdbSourceRepository($wpdb);
            self::assertNull($sources->findByStableKey($sourceKey));

            $types = new \NHK\Core\Domain\Authority\EntityTypeRegistry();
            \NHK\Core\Domain\Authority\CanonicalEntityTypeCatalog::registerInto($types);
            $authority = new \NHK\Core\Application\Authority\AuthorityService(new \NHK\Core\Infrastructure\Authority\WpdbAuthorityRepository($wpdb), $types);
            $subject = $authority->create('specimen', 'mcp-knowledge-subject-' . $suffix, 'Hiện vật kiểm thử tri thức ' . $suffix);
            $checkpoint = (new McpDocumentationRegistry())->bootstrap();
            $input = [
                'intent' => 'KNOWLEDGE_DELTA',
                'text' => 'Đây là phiếu kiểm tra nguồn gốc dành riêng cho hiện vật kiểm thử ' . $suffix . '.',
                'subject_hints' => [$subject->canonicalId],
                'documentation_checkpoint' => array_intersect_key($checkpoint, array_flip(['manifest_hash', 'documentation_version'])),
            ];
            try {
                $first = $this->applyCaptureDependencies($input + [
                    'idempotency_key' => 'mcp-source-claim-capture-' . $suffix,
                    'metadata' => ['provenance_packets' => ['sources' => [[
                        'stable_key' => $sourceKey, 'title' => $sourceInput['title'], 'source_type' => 'catalog',
                        'locator' => $locator, 'metadata' => ['visibility' => 'PUBLIC'],
                    ]]]],
                ]);
                $source = $first['source'];
                $claim = $first['knowledge'];
                $second = $this->applyCaptureDependencies($input + [
                    'idempotency_key' => 'mcp-evidence-capture-' . $suffix,
                    'metadata' => ['provenance_packets' => ['evidence' => [[
                        'claim_id' => (string) $claim['result_entity_uuid'],
                        'source_id' => (string) $source['result_entity_uuid'],
                        'excerpt' => 'Phiếu ghi nhận nguồn gốc dành riêng cho hiện vật kiểm thử.',
                        'relation' => 'supports', 'locator' => $locator . '#origin',
                        'metadata' => ['visibility' => 'PUBLIC', 'subject_id' => $subject->canonicalId],
                    ]]]],
                ]);
                $evidence = $second['evidence'];
            } finally {
                $authority->retire($subject->canonicalId, $subject->revision);
            }

            self::assertNotEmpty($evidence['result_entity_uuid']);
            $claimRecord = (new WpdbKnowledgeRepository($wpdb))->findByCanonicalId((string) $claim['result_entity_uuid']);
            $sourceRecord = (new WpdbSourceRepository($wpdb))->findByCanonicalId((string) $source['result_entity_uuid']);
            $evidenceRecord = (new WpdbEvidenceRepository($wpdb))->findByCanonicalId((string) $evidence['result_entity_uuid']);
            self::assertNotNull($claimRecord);
            self::assertNotNull($sourceRecord);
            self::assertNotNull($evidenceRecord);
            self::assertSame($subject->canonicalId, $claimRecord->provenance['metadata']['subject_id'] ?? null);
            self::assertSame('catalog', $sourceRecord->sourceType);
            self::assertTrue($sourceRecord->isPublic());
            self::assertSame($claimRecord->canonicalId, $evidenceRecord->claimId);
            self::assertSame($sourceRecord->canonicalId, $evidenceRecord->sourceId);
            self::assertTrue($evidenceRecord->isPublic());

            $claimRead = rest_do_request(new \WP_REST_Request('GET', '/nhk/v1/knowledge/claim/' . $claimRecord->stableKey));
            $sourceRead = rest_do_request(new \WP_REST_Request('GET', '/nhk/v1/knowledge/source/' . $sourceRecord->stableKey));
            $evidenceRead = rest_do_request(new \WP_REST_Request('GET', '/nhk/v1/knowledge/evidence/' . $evidenceRecord->canonicalId));
            self::assertSame(200, $claimRead->get_status());
            self::assertSame(200, $sourceRead->get_status());
            self::assertSame(404, $evidenceRead->get_status());
            self::assertCount(1, $claimRead->get_data()['evidence']);
            self::assertCount(1, $sourceRead->get_data()['evidence']);
            self::assertArrayNotHasKey('metadata', $sourceRead->get_data());
            self::assertArrayNotHasKey('metadata', $claimRead->get_data()['evidence'][0]);
            self::assertArrayNotHasKey('provenance', $claimRead->get_data());
            $sourceMcp = $this->request('tools/call', ['id' => 60, 'params' => ['name' => 'nhk.source.get', 'arguments' => ['id' => $sourceRecord->canonicalId]]], ['Mcp-Name' => 'nhk.source.get']);
            $evidenceMcp = $this->request('tools/call', ['id' => 61, 'params' => ['name' => 'nhk.evidence.get', 'arguments' => ['id' => $evidenceRecord->canonicalId]]], ['Mcp-Name' => 'nhk.evidence.get']);
            self::assertSame(200, $sourceMcp->get_status());
            self::assertSame(200, $evidenceMcp->get_status());
            self::assertSame($sourceRecord->canonicalId, $sourceMcp->get_data()['result']['structuredContent']['id']);
            self::assertSame($evidenceRecord->canonicalId, $evidenceMcp->get_data()['result']['structuredContent']['id']);
            self::assertArrayNotHasKey('metadata', $evidenceMcp->get_data()['result']['structuredContent']);

            $conflict = $this->request('tools/call', ['id' => 62, 'params' => ['name' => 'nhk.source.ingest', 'arguments' => [
                'stable_key' => 'mcp-source-conflict-' . $suffix,
                'title' => 'Conflicting visibility',
                'visibility' => 'PUBLIC',
                'metadata' => ['visibility' => 'PRIVATE'],
            ]]], ['Mcp-Name' => 'nhk.source.ingest']);
            self::assertSame(400, $conflict->get_status());
            self::assertSame(-32602, $conflict->get_data()['error']['code']);
        } finally {
            wp_set_current_user($previousUser);
        }
    }

    private function assertDirectIngestBlocked(string $tool, array $arguments, int $id): void
    {
        global $wpdb;
        $create = $this->request('tools/call', ['id' => $id, 'params' => ['name' => $tool, 'arguments' => $arguments]], ['Mcp-Name' => $tool]);
        self::assertSame(200, $create->get_status(), (string) wp_json_encode($create->get_data()));
        $created = $create->get_data()['result']['structuredContent'];
        self::assertFalse($create->get_data()['result']['isError'], (string) wp_json_encode($create->get_data()));
        $proposalId = (string) $created['proposal_id'];
        $proposal = (new WpdbProposalRepository($wpdb))->find($proposalId);
        self::assertNotNull($proposal);

        $submit = $this->request('tools/call', ['id' => $id + 1, 'params' => ['name' => 'nhk.proposal.submit', 'arguments' => ['id' => $proposalId]]], ['Mcp-Name' => 'nhk.proposal.submit']);
        self::assertSame(200, $submit->get_status(), (string) wp_json_encode($submit->get_data()));
        $approve = $this->request('tools/call', ['id' => $id + 2, 'params' => ['name' => 'nhk.proposal.approve', 'arguments' => ['id' => $proposalId, 'content_fingerprint' => $proposal->contentFingerprint, 'dependency_fingerprint' => $proposal->dependencyFingerprint]]], ['Mcp-Name' => 'nhk.proposal.approve']);
        self::assertSame(200, $approve->get_status(), (string) wp_json_encode($approve->get_data()));
        $apply = $this->request('tools/call', ['id' => $id + 3, 'params' => ['name' => 'nhk.proposal.apply', 'arguments' => ['id' => $proposalId]]], ['Mcp-Name' => 'nhk.proposal.apply']);
        self::assertSame(200, $apply->get_status(), (string) wp_json_encode($apply->get_data()));
        self::assertTrue($apply->get_data()['result']['isError']);
        self::assertSame('STAGING_CAPTURE_REQUIRED', $apply->get_data()['result']['structuredContent']['error']['code'] ?? null);
    }

    private function applyCaptureDependencies(array $input): array
    {
        $capture = $this->callCaptureTool('nhk.capture.ingest', $input);
        self::assertSame('REVIEW_REQUIRED', $capture['status'] ?? null, (string) wp_json_encode($capture['diagnostics']['failure'] ?? []));
        $result = [];
        foreach ($capture['diagnostics']['semantic_write_back']['writes'] ?? [] as $write) {
            if (!isset($write['proposal_id'])) continue;
            $id = $write['proposal_id'];
            $review = $this->callCaptureTool('nhk.proposal.review', ['id' => $id]);
            if ($review['state'] === 'submitted') {
                $this->callCaptureTool('nhk.proposal.approve', ['id' => $id, 'content_fingerprint' => $review['content_fingerprint'], 'dependency_fingerprint' => $review['dependency_fingerprint']]);
            }
            $eligibility = $this->callCaptureTool('nhk.proposal.eligibility', ['id' => $id]);
            self::assertTrue($eligibility['ready'], (string) wp_json_encode($eligibility['reasons']));
            $applied = $this->callCaptureTool('nhk.proposal.apply', ['id' => $id]);
            self::assertNotEmpty($applied['result_entity_uuid']);
            $result[$write['entity_type']] = $applied;
        }
        return $result;
    }

    private function callCaptureTool(string $tool, array $arguments): array
    {
        $response = $this->request('tools/call', ['id' => 73, 'params' => ['name' => $tool, 'arguments' => $arguments]], ['Mcp-Name' => $tool]);
        $data = $response->get_data();
        self::assertSame(200, $response->get_status(), (string) wp_json_encode($data));
        self::assertFalse($data['result']['isError'], (string) wp_json_encode($data));
        return $data['result']['structuredContent'];
    }

    private function request(string $method, array $body, array $extraHeaders = []): \WP_REST_Response
    {
        $body = array_merge(['jsonrpc' => '2.0', 'method' => $method], $body);
        $request = new \WP_REST_Request('POST', '/nhk/v1/mcp');
        $request->set_header('MCP-Protocol-Version', '2026-07-28');
        $request->set_header('Mcp-Method', $method);
        $request->set_header('Content-Type', 'application/json');
        $request->set_header('Accept', 'application/json, text/event-stream');
        foreach ($extraHeaders as $name => $value) $request->set_header($name, $value);
        $params = is_array($body['params'] ?? null) ? $body['params'] : [];
        $params['_meta']['io.modelcontextprotocol/protocolVersion'] = '2026-07-28';
        $body['params'] = $params;
        $request->set_body(wp_json_encode($body));
        $response = rest_do_request($request);
        self::assertInstanceOf(\WP_REST_Response::class, $response);
        return $response;
    }
}
