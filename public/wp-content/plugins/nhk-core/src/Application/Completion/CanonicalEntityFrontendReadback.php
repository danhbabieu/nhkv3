<?php
declare(strict_types=1);

namespace NHK\Core\Application\Completion;

use NHK\Core\Domain\Authority\AuthorityEntity;

/** Verifies the canonical frontend document without accepting caller receipts. */
final class CanonicalEntityFrontendReadback
{
    public function verify(AuthorityEntity $owner, string $path, ?string $representative): ?array
    {
        if (!class_exists(\DOMDocument::class) || !str_starts_with($path, '/') || str_starts_with($path, '//')) return null;
        $url = home_url($path);
        $response = wp_safe_remote_get($url, ['timeout' => 3, 'redirection' => 0, 'limit_response_size' => 1048576]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) return null;
        $body = wp_remote_retrieve_body($response);
        if ($body === '') return null;
        $document = new \DOMDocument();
        if (!$document->loadHTML($body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return null;
        $xpath = new \DOMXPath($document);
        $canonical = $xpath->query('/html/head/link[@rel="canonical"]');
        $heading = $xpath->query('//main//h1');
        if ($canonical === false || $canonical->length !== 1 || $canonical->item(0)->getAttribute('href') !== $url
            || $heading === false || $heading->length !== 1 || trim($heading->item(0)->textContent) !== $owner->canonicalName) return null;
        if ($representative !== null) {
            $imageFound = false;
            foreach ($xpath->query('//main//img[@src]') ?: [] as $image) {
                if ($image->getAttribute('src') === $representative) { $imageFound = true; break; }
            }
            if (!$imageFound) return null;
        }
        return ['status' => 'verified', 'owner_id' => $owner->canonicalId, 'canonical_url' => $url,
            'representative_url' => $representative, 'http_status' => 200];
    }
}
