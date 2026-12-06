<?php
declare(strict_types=1);

namespace NHK\Core\Application\Video;

use NHK\Core\Application\Compliance\PublicClaimCopyPolicy;
use NHK\Core\Application\Compliance\PublicEditorialCopyGuard;
use NHK\Core\Application\Seo\PublicSeoProjection;

final class VideoSeoProjection
{
    /** Build public SEO from stored copy while excluding internal workflow text. */
    public function projectStoredCopy(array $package, string|array $watchUrl): array
    {
        $guard = new PublicEditorialCopyGuard();
        foreach (['editorial', 'seo'] as $section) {
            if (!is_array($package[$section] ?? null)) continue;
            foreach (['title', 'summary', 'description'] as $field) {
                $copy = $package[$section][$field] ?? null;
                if (!is_string($copy)) continue;
                if ($guard->findings(['title' => $copy]) !== []) {
                    $package[$section][$field] = $field === 'title' ? 'Video tham chiếu NHK' : 'Video tham chiếu từ nguồn bên ngoài.';
                }
            }
        }
        $subject = $package['subject_resolution_packet']['name'] ?? null;
        if (is_string($subject) && $guard->findings(['title' => $subject]) !== []) {
            unset($package['subject_resolution_packet']);
        }
        return $this->project($package, $watchUrl);
    }

    /** @param array<string,mixed> $package @return array<string,mixed> */
    public function project(array $package, string|array $watchUrl): array
    {
        $urlResult = is_array($watchUrl) ? $watchUrl : (new PublicSeoProjection())->eligibleUrl($watchUrl);
        $watchPath = is_array($urlResult['path'] ?? null) ? '' : (string) ($urlResult['path'] ?? '');
        $source = is_array($package['source'] ?? null) ? $package['source'] : [];
        $editorial = is_array($package['editorial'] ?? null) ? $package['editorial'] : [];
        $seo = is_array($package['seo'] ?? null) ? $package['seo'] : [];
        $subject = is_array($package['subject_resolution_packet'] ?? null) ? trim((string) ($package['subject_resolution_packet']['name'] ?? '')) : '';
        $safeTitle = $subject !== '' ? $subject . ' — Video tham chiếu NHK' : 'Video tham chiếu NHK';
        $copyPolicy = new PublicClaimCopyPolicy();
        $publicGuard = new PublicEditorialCopyGuard();
        $editorialTitle = $copyPolicy->safe((string) ($editorial['title'] ?? ''), $safeTitle);
        $editorialSummary = $copyPolicy->safe((string) ($editorial['summary'] ?? ''), 'Video tham chiếu được NHK chuẩn hóa từ nguồn bên ngoài.');
        $seoTitle = $copyPolicy->safe((string) ($seo['title'] ?? ''), $editorialTitle);
        $seoDescription = $copyPolicy->safe((string) ($seo['description'] ?? ''), $editorialSummary);
        $publicGuard->assertSafe($editorialTitle);
        $publicGuard->assertSafe($editorialSummary);
        $publicGuard->assertSafe($seoTitle);
        $publicGuard->assertSafe($seoDescription);
        $seoProjection = (new PublicSeoProjection())->project($urlResult, ['title' => $seoTitle, 'description' => $seoDescription, 'type' => 'VideoObject']);
        $id = (string) ($source['external_video_id'] ?? '');
        $object = [
            '@context' => 'https://schema.org', '@type' => 'VideoObject',
            'name' => $editorialTitle,
            'description' => $editorialSummary,
            'url' => (string) ($seoProjection['canonical_url'] ?? $watchPath),
            'embedUrl' => preg_match('/^[A-Za-z0-9_-]{11}$/', $id) === 1 ? \NHK\Core\Domain\Video\YouTubeVideoIdentity::privacyEmbedUrl($id) : null,
        ];
        if (!$seoProjection['indexable']) return [
            'title' => $seoTitle,
            'description' => $seoDescription,
            'canonical' => null,
            'canonical_url' => null,
            'indexable' => false,
            'open_graph' => [],
            'json_ld' => [],
            'video_object' => [],
        ];
        if (($source['published_at'] ?? null) !== null && (string) $source['published_at'] !== '') $object['uploadDate'] = (string) $source['published_at'];
        if (isset($source['duration_seconds']) && (int) $source['duration_seconds'] > 0) $object['duration'] = $this->duration((int) $source['duration_seconds']);
        $thumbnail = is_array($package['thumbnail'] ?? null) && trim((string) ($package['thumbnail']['url'] ?? '')) !== ''
            ? $package['thumbnail']
            : (new VideoThumbnailSelector())->fromSource($source);
        if (($thumbnail['url'] ?? '') !== '') {
            $object['thumbnailUrl'] = [(string) $thumbnail['url']];
            if ((int) ($thumbnail['width'] ?? 0) > 0 && (int) ($thumbnail['height'] ?? 0) > 0) {
                $object['thumbnailWidth'] = (int) $thumbnail['width'];
                $object['thumbnailHeight'] = (int) $thumbnail['height'];
            }
        }
        $chapters = is_array($package['chapters'] ?? null) ? $package['chapters'] : [];
        if ($chapters !== []) {
            $parts = [];
            foreach ($chapters as $index => $chapter) {
                if (!is_array($chapter) || trim((string) ($chapter['label'] ?? '')) === '' || !isset($chapter['start_seconds'])) continue;
                $end = isset($chapters[$index + 1]['start_seconds']) ? (int) $chapters[$index + 1]['start_seconds'] : (isset($source['duration_seconds']) ? (int) $source['duration_seconds'] : 0);
                $start = (int) $chapter['start_seconds'];
                if ($end <= $start) continue;
                $parts[] = ['@type' => 'Clip', 'name' => (string) $chapter['label'], 'startOffset' => $start, 'endOffset' => $end, 'url' => rtrim((string) ($seoProjection['canonical_url'] ?? $watchPath), '#') . '#t=' . $start];
            }
            if ($parts !== []) $object['hasPart'] = $parts;
        }
        return [
            'title' => $seoTitle,
            'description' => $seoDescription,
            'canonical' => $seoProjection['canonical'],
            'canonical_url' => $seoProjection['canonical_url'],
            'indexable' => $seoProjection['indexable'],
            'open_graph' => [...$seoProjection['open_graph'], 'type' => 'video.other'] + (($thumbnail['url'] ?? '') !== '' ? ['image' => (string) $thumbnail['url']] : []),
            'json_ld' => $object,
            'video_object' => $object,
        ];
    }

    private function duration(int $seconds): string
    {
        $hours = intdiv($seconds, 3600); $minutes = intdiv($seconds % 3600, 60); $remaining = $seconds % 60;
        return 'PT' . ($hours > 0 ? $hours . 'H' : '') . ($minutes > 0 ? $minutes . 'M' : '') . ($remaining > 0 || ($hours === 0 && $minutes === 0) ? $remaining . 'S' : '');
    }
}
