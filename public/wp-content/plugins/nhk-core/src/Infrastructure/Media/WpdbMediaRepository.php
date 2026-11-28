<?php
declare(strict_types=1);

namespace NHK\Core\Infrastructure\Media;

use NHK\Core\Contracts\Media\MediaRepository;
use NHK\Core\Contracts\Home\BoundedLatestFeedReader;
use NHK\Core\Domain\Media\{Media, MediaException};
use NHK\Core\Shared\Uuid\UuidCodec;

final class WpdbMediaRepository implements MediaRepository, BoundedLatestFeedReader
{
    private string $table;

    public function __construct(private object $database)
    {
        $this->table = $database->prefix . 'nhk_media';
    }

    public function findByCanonicalId(string $id): ?Media
    {
        return $this->hydrate($this->database->get_row($this->database->prepare("SELECT * FROM {$this->table} WHERE canonical_uuid=%s LIMIT 1", UuidCodec::toBinary($id)), ARRAY_A));
    }

    /** @return array<string,Media> */
    public function findManyByCanonicalId(array $ids): array
    {
        $items = [];
        foreach (array_chunk(array_values(array_unique($ids)), 100) as $batch) {
            $slots = implode(',', array_fill(0, count($batch), '%s'));
            $rows = $this->database->get_results($this->database->prepare(
                "SELECT * FROM {$this->table} WHERE canonical_uuid IN ($slots)", ...array_map(UuidCodec::toBinary(...), $batch)
            ), ARRAY_A);
            if (!is_array($rows) || !empty($this->database->last_error)) throw new \RuntimeException('MEDIA_OWNER_BATCH_UNAVAILABLE');
            foreach ($rows as $row) {
                $media = $this->hydrate($row);
                if ($media !== null) $items[$media->canonicalId] = $media;
            }
        }
        return $items;
    }

    public function findByStableKey(string $stableKey): ?Media
    {
        return $this->hydrate($this->database->get_row($this->database->prepare("SELECT * FROM {$this->table} WHERE stable_key=%s LIMIT 1", $stableKey), ARRAY_A));
    }

    public function create(Media $media): Media
    {
        $existingById = $this->findByCanonicalId($media->canonicalId);
        if ($existingById !== null) {
            if ($this->sameMedia($existingById, $media)) return $existingById;
            throw new MediaException('Media stable key or identity already exists.');
        }
        $existingByKey = $this->findByStableKey($media->stableKey);
        if ($existingByKey !== null) {
            if ($this->sameMedia($existingByKey, $media)) return $existingByKey;
            throw new MediaException('Media stable key or identity already exists.');
        }
        $now = gmdate('Y-m-d H:i:s.u');
        $ok = $this->database->query($this->database->prepare("INSERT INTO {$this->table} (canonical_uuid,stable_key,canonical_name,readiness,provenance_json,state,revision,created_at,updated_at) VALUES (%s,%s,%s,%s,%s,%d,%d,%s,%s)", UuidCodec::toBinary($media->canonicalId), $media->stableKey, $media->canonicalName, $media->readiness, wp_json_encode($media->provenance, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $media->active ? 1 : 0, $media->revision, $now, $now));
        if ($ok === false) {
            $existing = $this->findByStableKey($media->stableKey);
            if ($existing && $this->sameMedia($existing, $media)) return $existing;
            throw new MediaException('Media stable key or identity already exists.');
        }
        return $this->findByCanonicalId($media->canonicalId) ?? $media;
    }

    public function update(Media $media, int $expectedRevision): Media
    {
        $now = gmdate('Y-m-d H:i:s.u');
        $ok = $this->database->query($this->database->prepare("UPDATE {$this->table} SET canonical_name=%s,readiness=%s,provenance_json=%s,state=%d,revision=revision+1,updated_at=%s WHERE canonical_uuid=%s AND revision=%d", $media->canonicalName, $media->readiness, wp_json_encode($media->provenance, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $media->active ? 1 : 0, $now, UuidCodec::toBinary($media->canonicalId), $expectedRevision));
        if ($ok !== 1) throw new MediaException('Media revision conflict.');
        return $this->findByCanonicalId($media->canonicalId) ?? $media;
    }

    public function list(bool $includeRetired = false): array
    {
        $state = $includeRetired ? '' : ' WHERE state=1';
        $rows = $this->database->get_results("SELECT * FROM {$this->table}{$state} ORDER BY id", ARRAY_A);
        return array_values(array_filter(array_map(fn (array $row): ?Media => $this->hydrate($row), $rows ?: []), static fn (?Media $media): bool => $media !== null));
    }

    public function latestFeedCandidates(int $limit): array
    {
        $limit = max(1, min(100, $limit));
        $rows = $this->database->get_results($this->database->prepare("SELECT * FROM {$this->table} WHERE state=1 ORDER BY created_at DESC, id DESC LIMIT %d", $limit), ARRAY_A);
        return array_values(array_filter(array_map(fn (array $row): ?Media => $this->hydrate($row), $rows ?: []), static fn (?Media $media): bool => $media !== null));
    }

    private function hydrate(?array $row): ?Media
    {
        if (!$row) return null;
        try {
            $provenance = json_decode((string) ($row['provenance_json'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($provenance) || preg_match('/^[01]$/', (string) ($row['state'] ?? '')) !== 1) return null;
        try {
            return new Media(UuidCodec::fromBinary($row['canonical_uuid']), (string) $row['stable_key'], (string) $row['canonical_name'], (string) $row['readiness'], $provenance, (int) $row['state'] === 1, (int) $row['revision'], $row['created_at'] ?? null, $row['updated_at'] ?? null);
        } catch (\Throwable) {
            return null;
        }
    }

    private function sameMedia(Media $left, Media $right): bool
    {
        return $left->stableKey === $right->stableKey
            && $left->canonicalName === $right->canonicalName
            && $left->readiness === $right->readiness
            && $left->provenance === $right->provenance
            && $left->active === $right->active
            && $left->revision === $right->revision;
    }
}
