<?php
declare(strict_types=1);

namespace NHK\Core\Domain\Governance;

final class CommandCanonicalizer
{
    /**
     * Canonical form used when replaying a governed command.
     *
     * Staging acceptance is a signed, expiring execution envelope. It is
     * intentionally regenerated when a Capture resumes, so it must not make
     * an otherwise identical domain command look different. The command
     * payload, endpoint bindings and revision guards remain part of the
     * replay identity.
     */
    public static function canonicalizeForReplay(array $command): string
    {
        $strip = static function (mixed $value) use (&$strip): mixed {
            if (!is_array($value)) return $value;
            if (array_is_list($value)) return array_map($strip, $value);
            $normalized = [];
            foreach ($value as $key => $item) {
                // Capture revision is an execution CAS binding carried by the
                // freshly issued scope. A resumed Capture may advance its
                // own revision while replaying the same domain operation;
                // the signed scope verifier still checks the current revision
                // before apply, so excluding it here does not weaken
                // authorization or stale-scope rejection.
                if (in_array((string) $key, ['staging_acceptance', 'capture_revision'], true)) continue;
                $normalized[$key] = $strip($item);
            }
            return $normalized;
        };
        return self::canonicalize($strip($command));
    }

    public static function canonicalize(array $command): string
    {
        $normalize = static function (mixed $value) use (&$normalize): mixed {
            if (is_float($value)) {
                if (!is_finite($value)) throw new \JsonException('Non-finite numeric values are not canonicalizable.');
                if (floor($value) === $value && $value >= PHP_INT_MIN && $value <= PHP_INT_MAX) return (int) $value;
                return $value;
            }
            if (!is_array($value)) return $value;
            if (array_is_list($value)) return array_map($normalize, $value);
            ksort($value, SORT_STRING);
            foreach ($value as $key => $item) $value[$key] = $normalize($item);
            return $value;
        };
        return json_encode($normalize($command), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    public static function fingerprint(string $operation, string $entityType, ?string $targetUuid, ?int $expectedRevision, array $command, array $dependencyUuids): string
    {
        $dependencies = array_values(array_unique($dependencyUuids));
        sort($dependencies, SORT_STRING);
        return hash('sha256', json_encode([$operation, $entityType, $targetUuid, $expectedRevision, self::canonicalize($command), $dependencies], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), true);
    }
}
