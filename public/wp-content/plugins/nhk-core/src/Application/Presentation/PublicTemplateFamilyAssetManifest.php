<?php
declare(strict_types=1);

namespace NHK\Core\Application\Presentation;

/** Deterministic family asset contract shared by the theme and tests. */
final class PublicTemplateFamilyAssetManifest
{
    /** @param array<string,mixed> $context @return array{styles:list<string>,scripts:list<string>} */
    public static function forContext(array $context): array
    {
        $family = strtolower(trim((string) ($context['family'] ?? 'base')));
        $mode = strtolower(trim((string) ($context['mode'] ?? '')));
        $styles = match ($family) {
            'entity' => ['nhk-v3-style', 'nhk-v3-presentation', 'nhk-v3-entity'],
            'dictionary' => ['nhk-v3-style', 'nhk-v3-presentation', 'nhk-v3-dictionary'],
            'video' => ['nhk-v3-style', 'nhk-v3-presentation', 'nhk-v3-media-video'],
            'media' => ['nhk-v3-style', 'nhk-v3-presentation', 'nhk-v3-media-video'],
            'knowledge' => ['nhk-v3-style', 'nhk-v3-presentation', 'nhk-v3-knowledge'],
            'article' => ['nhk-v3-style', 'nhk-v3-presentation', 'nhk-v3-entity', 'nhk-v3-media-video'],
            'comparison' => ['nhk-v3-style', 'nhk-v3-presentation', 'nhk-v3-comparison'],
            'homepage' => ['nhk-v3-style', 'nhk-v3-presentation', 'nhk-v3-entity', 'nhk-v3-media-video', 'nhk-v3-knowledge'],
            'search' => ['nhk-v3-style', 'nhk-v3-presentation', 'nhk-v3-entity', 'nhk-v3-media-video'],
            default => ['nhk-v3-style'],
        };
        $scripts = ['nhk-v3-navigation'];
        if ($family === 'entity' && strtolower(trim((string) ($context['entity_type'] ?? ''))) === 'music') $scripts[] = 'nhk-v3-music-dossier';
        if (($context['album'] ?? false) === true && in_array($family, ['article', 'entity'], true)) {
            $scripts[] = 'nhk-v3-album';
            $styles[] = 'nhk-v3-album-style';
        }
        $catalogueDetail = $family === 'entity' && $mode === 'detail'
            && in_array($context['entity_type'] ?? '', ['specimen', 'product'], true);
        if ($catalogueDetail) $styles[] = 'nhk-v3-media-video';
        if (($family === 'video' && $mode === 'detail') || $catalogueDetail) $scripts[] = 'nhk-v3-video-player';
        return ['styles' => array_values(array_unique($styles)), 'scripts' => array_values(array_unique($scripts))];
    }

    /** @return array<string,list<string>> */
    public static function dependencies(): array
    {
        return [
            'nhk-v3-style' => [],
            'nhk-v3-presentation' => ['nhk-v3-style'],
            'nhk-v3-entity' => ['nhk-v3-style', 'nhk-v3-presentation'],
            'nhk-v3-media-video' => ['nhk-v3-style', 'nhk-v3-presentation'],
            'nhk-v3-knowledge' => ['nhk-v3-style', 'nhk-v3-presentation'],
            'nhk-v3-dictionary' => ['nhk-v3-style', 'nhk-v3-presentation'],
            'nhk-v3-comparison' => ['nhk-v3-style', 'nhk-v3-presentation'],
            'nhk-v3-album-style' => ['nhk-v3-style', 'nhk-v3-presentation'],
        ];
    }
}
