<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Infrastructure\Admin\SpecimenAdminPage;
use NHK\Core\Shared\Uuid\UuidCodec;
use PHPUnit\Framework\TestCase;

final class SpecimenAdminPageTest extends TestCase
{
    public function test_only_verified_capture_media_can_be_planned_for_the_resolved_specimen(): void
    {
        $specimen = UuidCodec::newV7();
        $verified = UuidCodec::newV7();
        $unverified = UuidCodec::newV7();
        $outside = UuidCodec::newV7();
        $capture = [
            'subject_resolution_packet' => ['entity_type' => 'specimen', 'canonical_subject_id' => $specimen],
            'media' => [
                ['media_id' => $verified, 'status' => 'verified'],
                ['media_id' => $unverified, 'status' => 'failed'],
            ],
        ];
        $roles = [$verified => 'technical_detail', $unverified => 'gallery', $outside => 'gallery'];
        $operations = SpecimenAdminPage::mediaOperations($capture, $roles);
        self::assertCount(1, $operations);
        self::assertSame(['type' => 'specimen', 'id' => $specimen], $operations[0]['input']['target']);
        self::assertSame(['id' => $verified], $operations[0]['input']['media']);
        self::assertSame('technical_detail', $operations[0]['input']['role']);
        self::assertSame($operations, SpecimenAdminPage::mediaOperations($capture, $roles));
    }
}
