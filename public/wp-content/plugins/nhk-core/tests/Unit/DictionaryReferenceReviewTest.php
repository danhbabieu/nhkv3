<?php
declare(strict_types=1);

namespace NHK\Tests\Unit;

use NHK\Core\Application\Dictionary\DictionaryReferenceReview;
use PHPUnit\Framework\TestCase;

final class DictionaryReferenceReviewTest extends TestCase
{
    public function test_review_keeps_source_scope_and_language_and_never_promotes_a_match(): void
    {
        $english = $this->row('Rod assembly', 'EN-gb');
        $german = $this->row('Tonstabgruppe', 'de-CH');
        $review = new DictionaryReferenceReview();
        $lookup = static fn (string $text, array $context): array => ['status' => 'RESOLVED', 'locale' => $context['lexical_locale']];
        $packet = $review->reviewGetty(['results' => ['bindings' => [$english, $german, $english]]], '2026-12', '2026-12-07T01:00:00Z', $lookup);
        $item = $packet['items'][0];
        self::assertTrue($packet['read_only']);
        self::assertSame(DictionaryReferenceReview::LICENSE, $packet['license_url']);
        self::assertSame(['de-CH', 'en-GB'], array_column($item['forms'], 'locale'));
        self::assertSame(['http://vocab.getty.edu/aat/399999998'], $item['broader']);
        self::assertSame('REVIEW_REQUIRED', $item['review_status']);
        self::assertSame($item['source_fingerprint'], $review->reviewGetty(
            ['results' => ['bindings' => [$german, $english]]], '2026-12', '2026-12-07T02:00:00Z', $lookup,
        )['items'][0]['source_fingerprint']);
    }

    public function test_review_rejects_unscoped_or_unlicensed_scheme_before_looking_up(): void
    {
        $row = $this->row('Unsupported source', 'en');
        $row['concept']['value'] = 'https://example.org/concept/300';
        $this->expectExceptionMessage('DICTIONARY_REFERENCE_ROW_INVALID');
        (new DictionaryReferenceReview())->reviewGetty(
            ['results' => ['bindings' => [$row]]], 'release', '2026-12-07T01:00:00Z',
            static fn () => throw new \LogicException('Lookup should not be called'),
        );
    }

    private function row(string $text, string $locale): array
    {
        return [
            'concept' => ['type' => 'uri', 'value' => 'http://vocab.getty.edu/aat/399999999'],
            'scope' => ['type' => 'uri', 'value' => 'http://vocab.getty.edu/aat/399999997'],
            'broader' => ['type' => 'uri', 'value' => 'http://vocab.getty.edu/aat/399999998'],
            'label' => ['type' => 'literal', 'value' => $text, 'xml:lang' => $locale],
        ];
    }
}
