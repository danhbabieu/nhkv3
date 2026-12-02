<?php
declare(strict_types=1);

namespace NHK\Tests\Integration;

use NHK\Core\Infrastructure\Mcp\EasyMcpNativeFileCompatibilityAdapter;
use NHK\Core\Application\Mcp\{McpAbilityRegistration, McpAppDiagnostics};
use NHK\Tests\Support\TestDatabaseGuard;
use PHPUnit\Framework\TestCase;

final class EasyMcpNativeFileCompatibilityIntegrationTest extends TestCase
{
    private ?\Closure $exceptionHandlerSentinel = null;
    private mixed $originalExceptionHandler = null;

    protected function setUp(): void
    {
        $this->exceptionHandlerSentinel = static function (\Throwable $error): void {};
        $this->originalExceptionHandler = set_exception_handler($this->exceptionHandlerSentinel);
        if (getenv('NHK_WP_TEST_PATH') === false) self::markTestSkipped('Set NHK_WP_TEST_PATH=public for WordPress integration tests.');
        require_once rtrim((string) getenv('NHK_WP_TEST_PATH'), '/') . '/wp-load.php';
        TestDatabaseGuard::selectTestDatabase();
        TestDatabaseGuard::requireTestDatabase();
        $migrationStatus = new \NHK\Core\Shared\Migration\MigrationStatus();
        if (!$migrationStatus->runtimeSchemaReady()) \NHK\Core\Plugin::runPendingMigrations();
        self::assertTrue($migrationStatus->runtimeSchemaReady(), 'Easy MCP integration requires the complete TEST schema.');
        require_once dirname(__DIR__, 2) . '/nhk-core.php';
        do_action('rest_api_init');
        if (!class_exists('Easy_MCP_AI\\MCP\\Transport')) self::markTestSkipped('Easy MCP AI is required for the native-file compatibility integration assertion.');
    }

    protected function tearDown(): void
    {
        if ($this->exceptionHandlerSentinel === null) return;
        $current = get_exception_handler();
        while ($current !== $this->exceptionHandlerSentinel && $current !== null) {
            restore_exception_handler();
            $current = get_exception_handler();
        }
        if ($current === $this->exceptionHandlerSentinel) restore_exception_handler();
        $this->exceptionHandlerSentinel = null;
        $this->originalExceptionHandler = null;
    }

    public function test_final_descriptor_projection_runs_at_wordpress_json_boundary_without_adding_tools(): void
    {
        if (!defined('EASY_MCP_AI_VERSION')) self::markTestSkipped('Easy MCP AI version constant is unavailable.');

        $request = new \WP_REST_Request('POST', '/easy-mcp-ai/v1/mcp');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body((string) wp_json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']));
        $data = ['result' => ['tools' => [[
            'name' => 'wp_ability_nhk_v3_capture_ingest',
            'inputSchema' => ['type' => 'object', 'properties' => []],
        ], [
            'name' => 'wp_ability_nhk_v3_media_ingest',
            'inputSchema' => ['type' => 'object'],
        ]]]];

        $projected = EasyMcpNativeFileCompatibilityAdapter::projectFinalToolsListDescriptor($data, rest_get_server(), $request);
        $tools = array_column($projected['result']['tools'], null, 'name');

        self::assertArrayHasKey('capture_id', $tools['wp_ability_nhk_v3_capture_ingest']['inputSchema']['properties']);
        self::assertSame([
            'type' => 'array',
            'minItems' => 1,
            'maxItems' => 1,
            'items' => ['type' => 'string', 'enum' => ['video']],
        ], $tools['wp_ability_nhk_v3_capture_ingest']['inputSchema']['properties']['resume_children']);
        self::assertSame(['files'], $tools['wp_ability_nhk_v3_capture_ingest']['_meta']['openai/fileParams']);
        self::assertArrayNotHasKey('openai/fileParams', $tools['wp_ability_nhk_v3_media_ingest']['_meta'] ?? []);
    }

    public function test_real_easy_mcp_boundary_records_tools_call_without_storing_body(): void
    {
        if (!defined('EASY_MCP_AI_VERSION')) self::markTestSkipped('Easy MCP AI version constant is unavailable.');

        McpAppDiagnostics::reset();
        $request = new \WP_REST_Request('POST', '/easy-mcp-ai/v1/mcp');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body((string) wp_json_encode([
            'jsonrpc' => '2.0',
            'id' => 77,
            'method' => 'tools/call',
            'params' => ['name' => 'wp_ability_nhk_v3_mcp_app_diagnostics', 'arguments' => []],
        ]));
        $response = new \WP_REST_Response([
            'jsonrpc' => '2.0',
            'id' => 77,
            'result' => ['contents' => [['uri' => 'ui://diagnostic', 'mimeType' => 'text/plain', 'text' => 'private body']]],
        ], 200);

        EasyMcpNativeFileCompatibilityAdapter::projectToolsListDescriptor($response, rest_get_server(), $request);
        $event = McpAppDiagnostics::latest()[0];

        self::assertSame('tools/call', $event['protocol_method']);
        self::assertSame(77, $event['request_id']);
        self::assertSame(1, $event['contents_count']);
        self::assertSame(strlen('private body'), $event['contents_0_text_byte_length']);
        self::assertArrayNotHasKey('text', $event);
    }

    public function test_authenticated_tools_list_descriptor_drives_knowledge_writer_tools_call(): void
    {
        if (!defined('EASY_MCP_AI_VERSION') || !class_exists('Easy_MCP_AI\\Auth\\Token_Manager')) {
            self::markTestSkipped('Authenticated Easy MCP runtime is required for the production tools/list/tools/call assertion.');
        }

        $users = get_users(['role' => 'administrator', 'number' => 1]);
        self::assertNotEmpty($users);
        $tokenManager = new \Easy_MCP_AI\Auth\Token_Manager();
        $token = $tokenManager->create_token('nhk-knowledge-writer-wire-regression', (int) $users[0]->ID, ['*']);
        self::assertIsArray($token);
        $rawToken = (string) ($token['raw_token'] ?? '');
        self::assertNotSame('', $rawToken);

        try {
            $brandId = $this->governedKnowledgeWriterBrand($rawToken);
            $list = $this->wireBody($this->dispatchAuthenticatedWire($rawToken, 'tools/list', 601, null));
            $descriptors = array_values(array_filter(
                (array) ($list['result']['tools'] ?? []),
                static fn (mixed $tool): bool => is_array($tool)
                    && McpAbilityRegistration::toolNameForConnectorTool((string) ($tool['name'] ?? '')) === 'nhk.knowledge.writer.preview',
            ));
            self::assertCount(1, $descriptors, (string) wp_json_encode($list));
            $descriptor = $descriptors[0];
            $connectorName = (string) $descriptor['name'];
            self::assertSame('wp_ability_nhk_v3_knowledge_writer_preview', $connectorName);
            self::assertArrayHasKey('inputSchema', $descriptor);

            $call = $this->wireBody($this->dispatchAuthenticatedWire(
                $rawToken,
                'tools/call',
                602,
                null,
                '2026-07-28',
                $connectorName,
                [
                    'subject' => ['type' => 'brand', 'canonical_uuid' => $brandId],
                    'instruction' => 'Summarize only supported information in Vietnamese.',
                    'purpose' => 'concise_answer',
                ],
            ));
            self::assertArrayNotHasKey('error', $call, (string) wp_json_encode($call));
            self::assertNotSame(true, $call['result']['isError'] ?? false, (string) wp_json_encode($call));
            self::assertTrue($call['result']['structuredContent']['read_only'] ?? false, (string) wp_json_encode($call));
        } finally {
            $tokenManager->delete_token((int) ($token['id'] ?? 0));
        }
    }

    private function governedKnowledgeWriterBrand(string $rawToken): string
    {
        $documentation = new \NHK\Core\Application\Mcp\McpDocumentationRegistry();
        $checkpoint = $documentation->bootstrap();
        $idempotencyKey = 'nhk-test-knowledge-writer-brand:' . substr((string) $checkpoint['manifest_hash'], 0, 16);
        $planned = $this->easyToolCall($rawToken, 'wp_ability_nhk_v3_capture_ingest', [
            'idempotency_key' => $idempotencyKey,
            'purpose' => 'AUTHORITY',
            'text' => 'Create a TEST-only canonical subject for the Knowledge Writer integration acceptance.',
            'authority_intent' => ['mode' => 'PLAN', 'requests' => [[
                'entity_type' => 'brand',
                'name' => 'NHK TEST Knowledge Writer Fixture Brand',
                'allow_create' => true,
            ]]],
            'documentation_checkpoint' => [
                'documentation_version' => $checkpoint['documentation_version'],
                'manifest_hash' => $checkpoint['manifest_hash'],
            ],
        ], 590);
        self::assertNotSame(true, $planned['result']['isError'] ?? false, (string) wp_json_encode([
            'error' => $planned['result']['structuredContent']['error'] ?? null,
            'content' => $planned['result']['content'][0]['text'] ?? null,
            'keys' => array_keys($planned['result'] ?? []),
        ]));
        $plan = (array) ($planned['result']['structuredContent'] ?? []);
        $captureId = (string) ($plan['capture_id'] ?? '');
        $context = is_array($plan['context'] ?? null) ? $plan['context'] : [];
        $authorityPlan = is_array($context['authority_plan'] ?? null) ? $context['authority_plan'] : [];
        $candidates = [];
        foreach (['reuse', 'create_candidates', 'update_candidates', 'relation_candidates', 'relation_reuse'] as $bucket) {
            foreach ((array) ($authorityPlan[$bucket] ?? []) as $candidate) if (is_array($candidate)) $candidates[] = $candidate;
        }
        self::assertNotSame('', $captureId, (string) wp_json_encode($planned));
        self::assertCount(1, $candidates, (string) wp_json_encode($authorityPlan));
        $candidateId = (string) ($candidates[0]['candidate_id'] ?? '');
        $planFingerprint = (string) ($context['plan_fingerprint'] ?? '');
        self::assertNotSame('', $candidateId);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $planFingerprint);

        $approvalArguments = [
            'idempotency_key' => $idempotencyKey . ':owner-confirmation',
            'capture_id' => $captureId,
            'purpose' => 'AUTHORITY',
            'authority_intent' => [
                'mode' => 'APPLY_APPROVED_PLAN',
                'approved_plan_fingerprint' => $planFingerprint,
                'approved_candidate_ids' => [$candidateId],
            ],
            'documentation_checkpoint' => [
                'documentation_version' => $checkpoint['documentation_version'],
                'manifest_hash' => $checkpoint['manifest_hash'],
            ],
        ];
        $approved = $this->easyToolCall($rawToken, 'wp_ability_nhk_v3_capture_ingest', $approvalArguments, 591);
        for ($reapprovalAttempt = 0; $reapprovalAttempt < 3 && (
            ($approved['result']['structuredContent']['status'] ?? '') === 'REAPPROVAL_REQUIRED'
            || ($approved['result']['structuredContent']['error']['code'] ?? '') === 'PLAN_REAPPROVAL_REQUIRED'
        ); $reapprovalAttempt++) {
            $packet = $approved['result']['structuredContent']['reapproval']
                ?? $approved['result']['structuredContent']['error']['reapproval']
                ?? null;
            self::assertIsArray($packet, (string) wp_json_encode($approved));
            self::assertSame($captureId, $packet['capture_id'] ?? null);
            foreach ((array) ($packet['candidates'] ?? []) as $candidate) {
                if (!is_array($candidate) || ($candidate['entity_type'] ?? '') !== 'brand' || strtoupper((string) ($candidate['action'] ?? '')) !== 'REUSE') continue;
                $canonicalId = (string) ($candidate['canonical_uuid'] ?? '');
                self::assertNotSame('', $canonicalId);
                $ownerReadback = $this->easyToolCall($rawToken, 'wp_ability_nhk_v3_entity_get', ['type' => 'brand', 'id' => $canonicalId], 602);
                self::assertSame($canonicalId, $ownerReadback['result']['structuredContent']['id'] ?? null, (string) wp_json_encode($ownerReadback));
                return $canonicalId;
            }
            $newCandidateIds = array_values(array_map('strval', (array) ($packet['candidate_ids'] ?? [])));
            sort($newCandidateIds, SORT_STRING);
            self::assertNotEmpty($newCandidateIds);
            $approvalArguments['idempotency_key'] = $idempotencyKey . ':owner-confirmation:reapproval:' . $reapprovalAttempt;
            $approvalArguments['authority_intent']['approved_plan_fingerprint'] = (string) ($packet['plan_fingerprint'] ?? '');
            $approvalArguments['authority_intent']['approved_candidate_ids'] = $newCandidateIds;
            $approved = $this->easyToolCall($rawToken, 'wp_ability_nhk_v3_capture_ingest', $approvalArguments, 601);
            $candidateId = $newCandidateIds[0];
        }
        self::assertNotSame(true, $approved['result']['isError'] ?? false, (string) wp_json_encode($approved));
        $applied = (array) ($approved['result']['structuredContent'] ?? []);
        $ownerResult = is_array($applied['context']['authority_apply'] ?? null)
            ? $applied['context']['authority_apply'] : [];
        if ($ownerResult === [] && is_array($applied['context']['authority_result']['result'] ?? null)) {
            $ownerResult = $applied['context']['authority_result']['result'];
        }

        $governedCanonicalId = '';
        foreach ((array) ($ownerResult['proposal_ids'] ?? []) as $ordinal => $proposalId) {
            $review = $this->easyToolCall($rawToken, 'wp_ability_nhk_v3_proposal_review', ['id' => (string) $proposalId], 592 + ($ordinal * 4));
            $proposal = (array) ($review['result']['structuredContent'] ?? []);
            self::assertNotEmpty($proposal['content_fingerprint'] ?? '');
            self::assertNotEmpty($proposal['dependency_fingerprint'] ?? '');
            $approval = $this->easyToolCall($rawToken, 'wp_ability_nhk_v3_proposal_approve', [
                'id' => (string) $proposalId,
                'content_fingerprint' => (string) $proposal['content_fingerprint'],
                'dependency_fingerprint' => (string) $proposal['dependency_fingerprint'],
            ], 593 + ($ordinal * 4));
            self::assertNotSame(true, $approval['result']['isError'] ?? false, (string) wp_json_encode($approval));
            $eligibility = $this->easyToolCall($rawToken, 'wp_ability_nhk_v3_proposal_eligibility', ['id' => (string) $proposalId], 594 + ($ordinal * 4));
            self::assertTrue($eligibility['result']['structuredContent']['ready'] ?? false, (string) wp_json_encode($eligibility));
            $controlledApply = $this->easyToolCall($rawToken, 'wp_ability_nhk_v3_proposal_apply', ['id' => (string) $proposalId], 595 + ($ordinal * 4));
            self::assertNotSame(true, $controlledApply['result']['isError'] ?? false, (string) wp_json_encode($controlledApply));
            $governedCanonicalId = (string) ($controlledApply['result']['structuredContent']['result_entity_uuid'] ?? $governedCanonicalId);
        }

        $canonicalId = $governedCanonicalId;
        foreach ((array) ($ownerResult['reused_candidates'] ?? []) as $receipt) {
            if (($receipt['candidate_id'] ?? '') === $candidateId) $canonicalId = (string) ($receipt['canonical_id'] ?? '');
        }
        foreach ((array) ($ownerResult['apply_results'] ?? []) as $receipt) {
            if (($receipt['status'] ?? '') === 'applied') $canonicalId = (string) ($receipt['result_entity_uuid'] ?? $canonicalId);
        }
        if ($canonicalId === '') {
            $captureRead = $this->easyToolCall($rawToken, 'wp_ability_nhk_v3_capture_get', ['id' => $captureId], 599);
            foreach ((array) ($captureRead['result']['structuredContent']['owners'] ?? []) as $owner) {
                if (($owner['owner_type'] ?? '') === 'brand') $canonicalId = (string) ($owner['owner_id'] ?? '');
            }
        }
        self::assertNotSame('', $canonicalId, (string) wp_json_encode($applied));
        $ownerReadback = $this->easyToolCall($rawToken, 'wp_ability_nhk_v3_entity_get', ['type' => 'brand', 'id' => $canonicalId], 600);
        self::assertSame($canonicalId, $ownerReadback['result']['structuredContent']['id'] ?? null, (string) wp_json_encode($ownerReadback));
        return $canonicalId;
    }

    /** @param array<string,mixed> $arguments @return array<string,mixed> */
    private function easyToolCall(string $rawToken, string $toolName, array $arguments, int $requestId): array
    {
        return $this->wireBody($this->dispatchAuthenticatedWire($rawToken, 'tools/call', $requestId, null, '2026-07-28', $toolName, $arguments));
    }

    public function test_unauthenticated_multipart_capture_is_denied_before_nhk_dispatch(): void
    {
        if (!defined('EASY_MCP_AI_VERSION')) self::markTestSkipped('Easy MCP AI version constant is unavailable.');

        $request = new \WP_REST_Request('POST', '/easy-mcp-ai/v1/mcp');
        $request->set_param('request', (string) wp_json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'wp_ability_nhk_v3_capture_ingest', 'arguments' => ['text' => 'probe']],
        ]));
        $request->set_file_params(['files' => [
            'name' => ['probe.jpg'],
            'type' => ['image/jpeg'],
            'tmp_name' => ['/tmp/nhk-native-file-probe.jpg'],
            'error' => [0],
            'size' => [1],
        ]]);

        $previousFiles = $_FILES ?? [];
        $_FILES = $request->get_file_params();
        try {
            $response = EasyMcpNativeFileCompatibilityAdapter::interceptMultipartCapture(null, [], $request);
            if (!EasyMcpNativeFileCompatibilityAdapter::isLegacyNativeMultipartCompatibleVersion(EASY_MCP_AI_VERSION)) {
                self::assertNull($response);
                self::assertSame(415, rest_do_request($request)->get_status());

                $upstream = new \WP_REST_Request('POST', '/easy-mcp-ai/v1/mcp');
                $upstream->set_header('Content-Type', 'application/json');
                $upstream->set_header('Accept', 'application/json');
                $upstream->set_header('MCP-Protocol-Version', '2026-07-28');
                $upstream->set_header('Mcp-Method', 'tools/call');
                $upstream->set_header('Mcp-Name', 'wp_ability_nhk_v3_capture_ingest');
                $upstream->set_body($request->get_param('request'));
                $response = rest_do_request($upstream);
            }
            self::assertInstanceOf(\WP_REST_Response::class, $response);
            self::assertSame(401, $response->get_status());
        } finally {
            $_FILES = $previousFiles;
        }
    }

    public function test_wordpress_bootstrap_and_mcp_registration_emit_no_php_warnings_or_notices(): void
    {
        $errors = [];
        set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$errors): bool {
            if ($severity === E_WARNING || $severity === E_NOTICE || $severity === E_USER_WARNING || $severity === E_USER_NOTICE) {
                $errors[] = [$message, $file, $line];
                return true;
            }
            return false;
        });

        try {
            do_action('wp_abilities_api_init');
            do_action('rest_api_init');
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $errors, (string) wp_json_encode($errors));
    }

    public function test_wordpress_rest_index_returns_json_after_plugin_bootstrap(): void
    {
        $errors = [];
        set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$errors): bool {
            if ($severity === E_WARNING || $severity === E_NOTICE || $severity === E_USER_WARNING || $severity === E_USER_NOTICE) {
                $errors[] = [$message, $file, $line];
                return true;
            }
            return false;
        });

        try {
            $response = rest_do_request(new \WP_REST_Request('GET', '/'));
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $errors, (string) wp_json_encode($errors));
        self::assertSame(200, $response->get_status(), (string) wp_json_encode($response->get_data()));
        self::assertIsArray($response->get_data());
        $contentType = (string) ($response->get_headers()['Content-Type'] ?? $response->get_headers()['content-type'] ?? '');
        if ($contentType !== '') self::assertStringStartsWith('application/json', $contentType);
    }

    public function test_easy_mcp_1718_authenticated_rest_wire_uses_native_resource_registry_before_nhk_filter(): void
    {
        if (!defined('EASY_MCP_AI_VERSION') || EASY_MCP_AI_VERSION !== '1.7.18') {
            self::markTestSkipped('Easy MCP AI 1.7.18 is required for the authenticated wire regression.');
        }

        $users = get_users(['role' => 'administrator', 'number' => 1]);
        self::assertNotEmpty($users);
        $tokenManager = new \Easy_MCP_AI\Auth\Token_Manager();
        $token = $tokenManager->create_token('nhk-resource-wire-regression', (int) $users[0]->ID, ['*']);
        self::assertIsArray($token);
        $rawToken = (string) ($token['raw_token'] ?? '');
        self::assertNotSame('', $rawToken);

        $plugin = \Easy_MCP_AI\Plugin::instance();
        $registryProperty = new \ReflectionProperty(\Easy_MCP_AI\Plugin::class, 'resource_registry');
        $registryProperty->setAccessible(true);
        $registry = $registryProperty->getValue($plugin);
        self::assertInstanceOf(\Easy_MCP_AI\Resources\Resource_Registry::class, $registry);
        self::assertNotNull($registry->get_resource('ui://nhk/image-upload/v4.html'));
        $serverProperty = new \ReflectionProperty(\Easy_MCP_AI\Plugin::class, 'server');
        $serverProperty->setAccessible(true);
        $server = $serverProperty->getValue($plugin);
        $serverRegistryProperty = new \ReflectionProperty(\Easy_MCP_AI\MCP\Server::class, 'resource_registry');
        $serverRegistryProperty->setAccessible(true);
        self::assertSame($registry, $serverRegistryProperty->getValue($server));

        $preProjection = [];
        $captureNative = static function (mixed $response, mixed $server, mixed $request) use (&$preProjection): mixed {
            if (is_object($request) && method_exists($request, 'get_json_params') && ($request->get_json_params()['method'] ?? null) === 'resources/read' && is_object($response) && method_exists($response, 'get_data')) {
                $preProjection = $response->get_data();
            }
            return $response;
        };
        add_filter('rest_post_dispatch', $captureNative, 9, 3);

        try {
            $discoverResponse = $this->dispatchAuthenticatedWire($rawToken, 'server/discover', 400, null);
            $discoverWire = $this->wireBody($discoverResponse);
            self::assertSame('2.0', $discoverWire['jsonrpc']);
            self::assertSame(['mimeTypes' => ['text/html;profile=mcp-app']], $discoverWire['result']['capabilities']['extensions']['io.modelcontextprotocol/ui'] ?? null);
            self::assertArrayHasKey('tools', $discoverWire['result']['capabilities']);
            self::assertArrayHasKey('resources', $discoverWire['result']['capabilities']);
            self::assertSame(['name' => 'easy-mcp-ai', 'version' => '1.7.18'], $discoverWire['result']['_meta']['io.modelcontextprotocol/serverInfo'] ?? null);

            $initializeResponse = $this->dispatchAuthenticatedWire($rawToken, 'initialize', 401, null, '2025-11-25');
            $initializeWire = $this->wireBody($initializeResponse);
            self::assertSame('2025-11-25', $initializeWire['result']['protocolVersion'] ?? null, (string) wp_json_encode($initializeWire));
            self::assertSame(['mimeTypes' => ['text/html;profile=mcp-app']], $initializeWire['result']['capabilities']['extensions']['io.modelcontextprotocol/ui'] ?? null);

            $toolsWire = $this->wireBody($this->dispatchAuthenticatedWire($rawToken, 'tools/list', 400, null));
            $tools = array_column($toolsWire['result']['tools'] ?? [], null, 'name');
            self::assertSame('ui://nhk/image-upload/v4.html', $tools['wp_ability_nhk_v3_media_upload_widget_open']['_meta']['ui']['resourceUri'] ?? null);

            $listResponse = $this->dispatchAuthenticatedWire($rawToken, 'resources/list', 401, null);
            $listWire = $this->wireBody($listResponse);
            self::assertSame('2.0', $listWire['jsonrpc']);
            self::assertSame(401, $listWire['id']);
            $resources = array_column($listWire['result']['resources'] ?? [], null, 'uri');
            self::assertSame('text/html;profile=mcp-app', $resources['ui://nhk/image-upload/v4.html']['mimeType'] ?? null);

            $readResponse = $this->dispatchAuthenticatedWire($rawToken, 'resources/read', 402, 'ui://nhk/image-upload/v4.html');
            $readWire = $this->wireBody($readResponse);
            self::assertSame('2.0', $readWire['jsonrpc']);
            self::assertSame(402, $readWire['id']);
            self::assertArrayNotHasKey('error', $readWire);
            self::assertSame('ui://nhk/image-upload/v4.html', $readWire['result']['contents'][0]['uri']);
            self::assertSame('text/html;profile=mcp-app', $readWire['result']['contents'][0]['mimeType']);
            self::assertNotSame('', trim((string) ($readWire['result']['contents'][0]['text'] ?? '')));
            self::assertSame('complete', $preProjection['result']['resultType'] ?? null, 'The priority-9 boundary must already contain Easy MCP native resource content.');
            self::assertSame(0, $preProjection['result']['ttlMs'] ?? null);
            self::assertSame('private', $preProjection['result']['cacheScope'] ?? null);
            self::assertSame('ui://nhk/image-upload/v4.html', $preProjection['result']['contents'][0]['uri'] ?? null);

            $unknownResponse = $this->dispatchAuthenticatedWire($rawToken, 'resources/read', 403, 'ui://nhk/image-upload/unknown.html');
            $unknownWire = $this->wireBody($unknownResponse);
            self::assertArrayHasKey('error', $unknownWire);
            self::assertArrayNotHasKey('result', $unknownWire);
        } finally {
            remove_filter('rest_post_dispatch', $captureNative, 9);
            $tokenManager->delete_token((int) ($token['id'] ?? 0));
        }
    }

    public function test_easy_mcp_1718_legacy_protocol_keeps_native_resource_shape(): void
    {
        if (!defined('EASY_MCP_AI_VERSION') || EASY_MCP_AI_VERSION !== '1.7.18') {
            self::markTestSkipped('Easy MCP AI 1.7.18 is required for the native-file compatibility integration assertion.');
        }

        $users = get_users(['role' => 'administrator', 'number' => 1]);
        self::assertNotEmpty($users);
        $tokenManager = new \Easy_MCP_AI\Auth\Token_Manager();
        $token = $tokenManager->create_token('nhk-resource-legacy-regression', (int) $users[0]->ID, ['*']);
        self::assertIsArray($token);
        $rawToken = (string) ($token['raw_token'] ?? '');
        self::assertNotSame('', $rawToken);

        try {
            $listWire = $this->wireBody($this->dispatchAuthenticatedWire($rawToken, 'resources/list', 501, null, '2025-11-25'));
            $resources = array_column($listWire['result']['resources'] ?? [], null, 'uri');
            self::assertSame('NHK image uploader', $resources['ui://nhk/image-upload/v4.html']['name'] ?? null);
            self::assertSame('text/html;profile=mcp-app', $resources['ui://nhk/image-upload/v4.html']['mimeType'] ?? null);

            $readWire = $this->wireBody($this->dispatchAuthenticatedWire($rawToken, 'resources/read', 502, 'ui://nhk/image-upload/v4.html', '2025-11-25'));
            self::assertArrayNotHasKey('error', $readWire);
            self::assertArrayNotHasKey('resultType', $readWire['result']);
            self::assertSame('ui://nhk/image-upload/v4.html', $readWire['result']['contents'][0]['uri']);
            self::assertNotSame('', trim((string) ($readWire['result']['contents'][0]['text'] ?? '')));
        } finally {
            $tokenManager->delete_token((int) ($token['id'] ?? 0));
        }
    }

    private function dispatchAuthenticatedWire(string $rawToken, string $method, int $id, ?string $uri, string $protocolVersion = '2026-07-28', ?string $toolName = null, array $arguments = []): mixed
    {
        $request = new \WP_REST_Request('POST', '/easy-mcp-ai/v1/mcp');
        $params = [
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => $protocolVersion,
                'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
            ],
        ];
        if ($method === 'initialize') $params['protocolVersion'] = $protocolVersion;
        if ($uri !== null) $params['uri'] = $uri;
        if ($toolName !== null) {
            $params['name'] = $toolName;
            $params['arguments'] = $arguments;
        }
        $request->set_header('Authorization', 'Bearer ' . $rawToken);
        $request->set_header('Content-Type', 'application/json');
        $request->set_header('Accept', 'application/json');
        $request->set_header('MCP-Protocol-Version', $protocolVersion);
        $request->set_header('Mcp-Method', $method);
        if (($name = $uri ?? $toolName) !== null) $request->set_header('Mcp-Name', $name);
        $request->set_body((string) wp_json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]));
        $server = rest_get_server();
        $response = apply_filters('rest_post_dispatch', $server->dispatch($request), $server, $request);
        self::assertInstanceOf(\WP_REST_Response::class, $response);
        return $response;
    }

    /** @return array<string,mixed> */
    private function wireBody(mixed $response): array
    {
        $json = wp_json_encode($response->get_data());
        self::assertIsString($json);
        self::assertStringNotContainsString('Warning:', $json);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }
}
