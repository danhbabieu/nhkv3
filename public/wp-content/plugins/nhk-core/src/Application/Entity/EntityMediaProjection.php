<?php
declare(strict_types=1);

namespace NHK\Core\Application\Entity;

use NHK\Core\Application\Media\{PublicMediaAssetUrlResolver, SemanticSuitabilityPolicy};
use NHK\Core\Application\Media\PublicMediaAssetSelector;
use NHK\Core\Contracts\Media\{ArticleMediaBlueprintRepository, MediaAssetRepository, MediaRepository, MediaUsageRepository};
use NHK\Core\Domain\Media\{Media, MediaAsset, MediaUsage, MediaUsageRoleRegistry};

/** Read-only endpoint image projection; it never promotes usage into semantic truth. */
final class EntityMediaProjection
{
    public function __construct(private MediaRepository $media, private MediaAssetRepository $assets, private MediaUsageRepository $usages, private ?SemanticSuitabilityPolicy $suitabilityPolicy = null, private ?ArticleMediaBlueprintRepository $blueprints = null) {}

    /** @return array{representative:?array<string,mixed>,evidence:list<array<string,mixed>>,gallery:list<array<string,mixed>>} */
    public function forEntity(string $endpointType, string $endpointKey): array
    {
        $representative = [];
        $evidence = [];
        $gallery = [];
        foreach ($this->usages->listByEndpoint($endpointType, $endpointKey) as $usage) {
            if ($usage->activeSlot === 'retired') continue;
            $item = $this->item($usage);
            if ($item === null) continue;
            $gallery[] = $item;
            if (($usage->role === MediaUsageRoleRegistry::REPRESENTATIVE && ($usage->activeSlot === null || $usage->activeSlot === 'representative')) || ($endpointType === 'wp_post' && in_array($usage->role, [MediaUsageRoleRegistry::FEATURED_PRIMARY, 'featured'], true))) $representative[] = $item;
            if (in_array($usage->role, [MediaUsageRoleRegistry::EVIDENCE, MediaUsageRoleRegistry::TECHNICAL_DETAIL], true)) $evidence[] = $item;
        }
        $sort = static fn(array $left, array $right): int => [$left['sort_order'], $left['stable_key']] <=> [$right['sort_order'], $right['stable_key']];
        usort($representative, $sort); usort($evidence, $sort); usort($gallery, $sort);
        return ['representative' => $representative[0] ?? null, 'evidence' => $evidence, 'gallery' => $gallery];
    }

    /** @return array<string,mixed>|null */
    public function representativeForEntity(string $endpointType, string $endpointKey): ?array
    {
        $candidate = null;
        foreach ($this->usages->listByEndpoint($endpointType, $endpointKey) as $usage) {
            if ($usage->activeSlot === 'retired') continue;
            if (!(($usage->role === MediaUsageRoleRegistry::REPRESENTATIVE && ($usage->activeSlot === null || $usage->activeSlot === 'representative')) || ($endpointType === 'wp_post' && in_array($usage->role, [MediaUsageRoleRegistry::FEATURED_PRIMARY, 'featured'], true)))) continue;
            $item = $this->item($usage);
            if ($item === null) continue;
            if ($candidate === null || [$item['sort_order'], $item['stable_key']] < [$candidate['sort_order'], $candidate['stable_key']]) $candidate = $item;
        }
        return $candidate;
    }

    /** @return array<string,array{representative:?array}> */
    public function representativesForSpecimens(array $ids): array
    {
        if (!is_callable([$this->usages, 'listRepresentativesByEndpointKeys'])
            || !is_callable([$this->media, 'findManyByCanonicalId'])
            || !is_callable([$this->assets, 'listByMediaIds'])) {
            $result = [];
            foreach ($ids as $id) $result[$id] = ['representative' => $this->representativeForEntity('specimen', $id)];
            return $result;
        }
        $usages = array_filter(
            $this->usages->listRepresentativesByEndpointKeys('specimen', $ids),
            static fn (MediaUsage $usage): bool => $usage->activeSlot === null || $usage->activeSlot === 'representative',
        );
        $mediaIds = array_map(static fn (MediaUsage $usage): string => $usage->mediaId, $usages);
        $media = $this->media->findManyByCanonicalId($mediaIds);
        $assets = $this->assets->listByMediaIds(array_keys($media));
        $attachments = [];
        foreach ($assets as $ownerAssets) foreach ($ownerAssets as $asset) {
            $attachment = (int) ($asset->metadata['wordpress_attachment_id'] ?? 0);
            if ($attachment > 0) $attachments[] = $attachment;
        }
        if ($attachments !== [] && function_exists('_prime_post_caches')) _prime_post_caches(array_unique($attachments), false, true);

        $result = [];
        foreach ($usages as $usage) {
            if (!isset($media[$usage->mediaId])) continue;
            $item = $this->item($usage, $media[$usage->mediaId], $assets[$usage->mediaId] ?? []);
            $previous = $result[$usage->endpointKey]['representative'] ?? null;
            if ($item !== null && ($previous === null || [$item['sort_order'], $item['stable_key']] < [$previous['sort_order'], $previous['stable_key']])) {
                $result[$usage->endpointKey] = ['representative' => $item];
            }
        }
        return $result;
    }

    /** @return array<string,mixed>|null */
    private function item(MediaUsage $usage, ?Media $media = null, ?array $assets = null): ?array
    {
        $media ??= $this->media->findByCanonicalId($usage->mediaId);
        if (!$media instanceof Media || !$media->active || $media->readiness !== 'ready' || $media->isSystemPlaceholder()) return null;
        if ($usage->endpointType === 'wp_post' && in_array($usage->role, [MediaUsageRoleRegistry::FEATURED_PRIMARY, MediaUsageRoleRegistry::INLINE_PRIMARY, MediaUsageRoleRegistry::INLINE_SUPPORTING], true) && strtoupper(trim($usage->selectionSource)) === 'SYSTEM_AUTO') {
            $postId = (int) preg_replace('/^.*:/', '', $usage->endpointKey);
            $blueprint = $postId > 0 ? $this->blueprints?->findByPostAndSlot($postId, in_array($usage->role, [MediaUsageRoleRegistry::FEATURED_PRIMARY, MediaUsageRoleRegistry::INLINE_PRIMARY], true) ? $usage->role : MediaUsageRoleRegistry::INLINE_PRIMARY) : null;
            $subjectContext = $blueprint?->subjectContext ?? [];
            $subjectIds = [];
            foreach (['subject_ids', 'canonical_subject_ids'] as $key) foreach ((array) ($subjectContext[$key] ?? []) as $subjectId) if (trim((string) $subjectId) !== '') $subjectIds[] = trim((string) $subjectId);
            if ($subjectIds === []) return null;
            $assessment = ($this->suitabilityPolicy ??= new SemanticSuitabilityPolicy())->evaluateMedia($media, $this->assets->listByMediaId($media->canonicalId), ['subject_ids' => array_values(array_unique($subjectIds)), 'subject_revision' => (string) ($subjectContext['subject_revision'] ?? $subjectContext['canonical_subject_revision'] ?? '')], 'SYSTEM_AUTO', $usage->role);
            if (($assessment['valid_for_completeness'] ?? false) !== true) return null;
        }
        // MediaUsage is the canonical, governed consumer binding. Projection
        // must not re-run SYSTEM_AUTO suitability and silently hide an
        // explicit USER_EXPLICIT/PINNED binding from public read models.
        $asset = (new PublicMediaAssetSelector())->canonical($assets ?? $this->assets->listByMediaId($media->canonicalId));
        if (!$asset instanceof MediaAsset) return null;
        $filename = is_string($asset->metadata['canonical_filename'] ?? null) && trim((string) $asset->metadata['canonical_filename']) !== '' ? (string) $asset->metadata['canonical_filename'] : basename(str_replace('\\', '/', $asset->storageKey));
        if ($filename === '') return null;
        $path = (new PublicMediaAssetUrlResolver())->path($filename);
        $attachmentId = (int) ($asset->metadata['wordpress_attachment_id'] ?? 0);
        return ['media_id' => $media->canonicalId, 'asset_id' => $asset->assetId, 'stable_key' => $media->stableKey, 'attachment_id' => $attachmentId ?: null, 'url' => function_exists('home_url') ? (string) home_url($path) : $path, 'thumbnail_url' => $attachmentId > 0 && function_exists('wp_get_attachment_image_url') ? (string) (wp_get_attachment_image_url($attachmentId, 'medium') ?: (function_exists('home_url') ? home_url($path) : $path)) : (function_exists('home_url') ? (string) home_url($path) : $path), 'srcset' => $attachmentId > 0 && function_exists('wp_get_attachment_image_srcset') ? (string) wp_get_attachment_image_srcset($attachmentId, 'large') : null, 'sizes' => $attachmentId > 0 && function_exists('wp_get_attachment_image_sizes') ? (string) wp_get_attachment_image_sizes($attachmentId, 'large') : null, 'title' => $usage->title, 'alt' => $usage->altText, 'caption' => $usage->caption, 'width' => $asset->width, 'height' => $asset->height, 'role' => $usage->role, 'sort_order' => $usage->sortOrder];
    }
}
