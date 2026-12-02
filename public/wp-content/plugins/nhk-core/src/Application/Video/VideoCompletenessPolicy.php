<?php
declare(strict_types=1);

namespace NHK\Core\Application\Video;

use NHK\Core\Domain\Video\{VideoCompletenessResult, VideoSourceRights, YouTubeVideoIdentity};

final class VideoCompletenessPolicy
{
    /**
     * Return only blockers that make the canonical owner unsafe to persist.
     * Editorial, relation/enrichment and publication readiness are evaluated
     * independently after the owner write and read-back.
     *
     * @return list<string>
     */
    public function ownerBlockers(array $package): array
    {
        $blockers = [];
        $source = is_array($package['source'] ?? null) ? $package['source'] : [];
        if (($source['identity_valid'] ?? true) !== true) $blockers[] = 'INVALID_SOURCE_IDENTITY';
        if (($source['availability'] ?? 'unknown') !== 'available') $blockers[] = 'SOURCE_UNAVAILABLE';
        if (($source['embeddable'] ?? true) === false) $blockers[] = 'SOURCE_NOT_EMBEDDABLE';
        if (!VideoSourceRights::isValid((string) ($package['source_rights'] ?? ''))) $blockers[] = 'SOURCE_RIGHTS_UNRESOLVED';
        $editorial = is_array($package['editorial'] ?? null) ? $package['editorial'] : [];
        $requiredEditorial = in_array(strtolower(trim((string) ($package['content_purpose'] ?? $editorial['content_purpose'] ?? ''))), ['audio_experience', 'movement_demo'], true)
            ? ['title', 'summary'] : ['title', 'summary', 'body'];
        foreach ($requiredEditorial as $field) if (trim((string) ($editorial[$field] ?? '')) === '') $blockers[] = 'EDITORIAL_INCOMPLETE';
        if (!$this->isValidEmbedUrl($package)) $blockers[] = 'INVALID_EMBED_URL';
        return array_values(array_unique($blockers));
    }

    /**
     * Re-evaluate the current projection from attachment state that has
     * already passed canonical Graph/Evidence read-back.
     *
     * Intake completeness is a preview. Its blockers must not be carried
     * forward when the governed apply has proved the current attachment.
     *
     * @param array<string,mixed> $package
     * @param list<array<string,mixed>> $canonicalAttachments
     */
    public function evaluateAfterCanonicalReadBack(array $package, array $canonicalAttachments): VideoCompletenessResult
    {
        $package['semantic_attachments'] = array_values($canonicalAttachments);
        return $this->evaluate($package);
    }

    /** @param array<string,mixed> $package */
    public function evaluate(array $package): VideoCompletenessResult
    {
        $blockers = [];
        $warnings = [];
        $source = is_array($package['source'] ?? null) ? $package['source'] : [];
        if (($source['identity_valid'] ?? true) !== true) $blockers[] = 'INVALID_SOURCE_IDENTITY';
        if (($source['availability'] ?? 'unknown') !== 'available') $blockers[] = 'SOURCE_UNAVAILABLE';
        if (($source['embeddable'] ?? true) === false) $blockers[] = 'SOURCE_NOT_EMBEDDABLE';
        if (!VideoSourceRights::isValid((string) ($package['source_rights'] ?? ''))) $blockers[] = 'SOURCE_RIGHTS_UNRESOLVED';
        $editorial = is_array($package['editorial'] ?? null) ? $package['editorial'] : [];
        $requiredEditorial = in_array(strtolower(trim((string) ($package['content_purpose'] ?? $editorial['content_purpose'] ?? ''))), ['audio_experience', 'movement_demo'], true)
            ? ['title', 'summary'] : ['title', 'summary', 'body'];
        foreach ($requiredEditorial as $field) if (trim((string) ($editorial[$field] ?? '')) === '') $blockers[] = 'EDITORIAL_INCOMPLETE';
        if (array_key_exists('content_quality', $package)) {
            $quality = is_array($package['content_quality']) ? (string) ($package['content_quality']['status'] ?? '') : (string) $package['content_quality'];
            if ($quality !== 'CONTENT_COMPLETE') $blockers[] = 'CONTENT_NEEDS_REVIEW';
        }
        $category = is_array($package['category'] ?? null) ? $package['category'] : [];
        if (!is_array($category['primary'] ?? null) || trim((string) ($category['primary']['key'] ?? '')) === '') $blockers[] = 'CATEGORY_UNRESOLVED';
        if (!is_array($package['semantic_attachments'] ?? null) || $package['semantic_attachments'] === []) $blockers[] = 'NO_SEMANTIC_ATTACHMENT';
        if (!$this->isValidEmbedUrl($package)) $blockers[] = 'INVALID_EMBED_URL';
        $seo = is_array($package['seo'] ?? null) ? $package['seo'] : [];
        if (trim((string) ($seo['title'] ?? '')) === '' || trim((string) ($seo['description'] ?? '')) === '') $blockers[] = 'SEO_INCOMPLETE';
        if (($package['transcript_policy'] ?? 'NO_TRANSCRIPT') === 'NO_TRANSCRIPT') $warnings[] = 'TRANSCRIPT_UNAVAILABLE';
        if (!is_array($package['provenance'] ?? null) || $package['provenance'] === []) $warnings[] = 'PROVENANCE_INCOMPLETE';
        return new VideoCompletenessResult($blockers === [], array_values(array_unique($blockers)), array_values(array_unique($warnings)));
    }

    /** @param array<string,mixed> $package */
    private function isValidEmbedUrl(array $package): bool
    {
        $source = is_array($package['source'] ?? null) ? $package['source'] : [];
        return strtolower((string) ($source['platform'] ?? 'youtube')) === 'youtube'
            && YouTubeVideoIdentity::isValidPrivacyEmbedUrl(
                (string) ($package['embed_url'] ?? ''),
                trim((string) ($source['external_video_id'] ?? '')),
            );
    }
}
