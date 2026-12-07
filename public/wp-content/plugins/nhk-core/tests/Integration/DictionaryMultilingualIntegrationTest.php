<?php
declare(strict_types=1);

namespace NHK\Tests\Integration;

use NHK\Core\Application\Dictionary\DictionaryRuntime;
use NHK\Core\Shared\Uuid\UuidCodec;
use NHK\Tests\Support\TestDatabaseGuard;
use PHPUnit\Framework\TestCase;

final class DictionaryMultilingualIntegrationTest extends TestCase
{
    public function test_multilingual_forms_read_back_and_resolve_to_one_published_sense(): void
    {
        $path = getenv('NHK_WP_TEST_PATH');
        if ($path === false) self::markTestSkipped('Set NHK_WP_TEST_PATH=public for WordPress integration tests.');
        $sentinel = static fn (): bool => false;
        set_exception_handler($sentinel);
        try {
            require_once rtrim($path, '/') . '/wp-load.php';
        } finally {
            $current = get_exception_handler();
            while ($current !== null && $current !== $sentinel) {
                restore_exception_handler();
                $current = get_exception_handler();
            }
            if ($current === $sentinel) restore_exception_handler();
        }
        TestDatabaseGuard::requireTestDatabase();
        global $wpdb;

        $runtime = new DictionaryRuntime($wpdb);
        $editorial = $runtime->naturalCaptureService();
        $source = UuidCodec::newV7();
        $suffix = substr($source, -8);
        $headword = 'Đòn truyền lực ' . $suffix;
        $context = ['domain' => 'horology', 'locale' => 'vi-VN'];
        $text = 'Tài liệu thử nghiệm ghi nhận ' . $headword . '.';
        $create = $editorial->plan($text, $source, $context, [
            'operation' => 'CREATE', 'term' => $headword,
            'definition' => 'Đòn truyền chuyển động từ bộ phận này đến bộ phận khác.',
        ]);
        $created = $editorial->apply($create, $source . ':create');
        self::assertSame('APPLIED', $created['status']);
        $entry = $created['canonical_readback']['entry'];
        $sense = $created['canonical_readback']['sense'];
        self::assertSame('DRAFT', $entry['status']);

        $forms = ['en-GB' => 'Transfer lever', 'fr' => 'Levier de transmission', 'de-CH' => 'Übertragungshebel'];
        foreach ($forms as $locale => $phrase) {
            $form = $phrase . ' ' . $suffix;
            $plan = $editorial->plan($headword . ' — ' . $form, $source, $context + [
                'lexical_locale' => strtolower($locale),
            ], ['operation' => 'ADD_FORM', 'term' => $headword, 'form' => $form]);
            self::assertSame('READY', $plan['status'], json_encode($plan, JSON_THROW_ON_ERROR));
            $receipt = $editorial->apply($plan, $source . ':form:' . $locale);
            self::assertSame('APPLIED', $receipt['status']);
            self::assertSame($entry['entry_id'], $receipt['canonical_readback']['entry']['entry_id']);
            self::assertSame($locale, $receipt['canonical_readback']['form']['locale']);
            self::assertSame($form, $receipt['canonical_readback']['form']['form']);
            $replay = $editorial->apply($plan, $source . ':form:' . $locale)['canonical_readback'];
            self::assertSame($receipt['canonical_readback']['entry'], $replay['entry']);
            self::assertSame($receipt['canonical_readback']['form'], $replay['form']);
            self::assertSame('UNKNOWN', $runtime->resolveEntrySense($form, ['lexical_locale' => $locale])['status']);
        }

        $slug = $entry['context']['public_slug'];
        $runtime->approveCuratedSense($sense['sense_id'], $sense['revision'], null, null, null, $slug);
        foreach ($forms as $locale => $phrase) {
            $form = $phrase . ' ' . $suffix;
            $resolution = $runtime->resolveEntrySense($form, ['lexical_locale' => $locale]);
            self::assertSame('RESOLVED', $resolution['status']);
            self::assertSame($sense['sense_id'], $resolution['sense_id']);
            self::assertSame('/tu-dien/' . $slug . '/', $resolution['destination_url']);
            self::assertSame('UNKNOWN', $runtime->resolveEntrySense($form, ['lexical_locale' => 'es'])['status']);
            $archive = $runtime->publicQuery()->archive(['query' => $form]);
            self::assertSame($entry['entry_id'], $archive['items'][0]['entry_id'] ?? null);
        }
        self::assertSame('RESOLVED', $runtime->resolveEntrySense('Transfer lever ' . $suffix, ['lexical_locale' => 'en'])['status']);
        self::assertSame('UNKNOWN', $runtime->resolveEntrySense('Transfer lever ' . $suffix, ['lexical_locale' => 'en-US'])['status']);
    }
}
