<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Mcp\McpAbilityRegistration;
use PHPUnit\Framework\TestCase;

final class McpPlanReapprovalConnectorTest extends TestCase
{
    public function test_reapproval_packet_is_returned_as_structured_connector_result(): void
    {
        $packet = [
            'capture_id' => 'capture-test',
            'plan_fingerprint' => str_repeat('a', 64),
            'candidate_ids' => ['candidate-a'],
            'candidates' => [['candidate_id' => 'candidate-a', 'action' => 'CREATE']],
            'dependencies' => [],
            'blockers' => [],
        ];

        self::assertSame(
            ['status' => 'REAPPROVAL_REQUIRED', 'reapproval' => $packet],
            McpAbilityRegistration::preservePlanReapproval([
                'code' => 'PLAN_REAPPROVAL_REQUIRED',
                'reapproval' => $packet,
            ]),
        );
    }

    public function test_malformed_reapproval_packet_is_not_promoted_to_success(): void
    {
        self::assertNull(McpAbilityRegistration::preservePlanReapproval([
            'code' => 'PLAN_REAPPROVAL_REQUIRED',
            'reapproval' => ['capture_id' => 'capture-test'],
        ]));
    }
}
