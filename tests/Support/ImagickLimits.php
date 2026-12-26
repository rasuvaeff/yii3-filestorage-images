<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Tests\Support;

/**
 * ImageMagick's resource limits are process-wide: a test that sets one puts
 * it back, whatever its body does.
 *
 * @internal
 */
final class ImagickLimits
{
    /**
     * Runs `$body` with the given limits in effect and restores the previous
     * ones afterwards.
     *
     * @template T
     *
     * @param array<int, int> $limits `Imagick::RESOURCETYPE_*` => value.
     * @param \Closure(): T $body
     *
     * @return T
     */
    public static function with(array $limits, \Closure $body): mixed
    {
        $previous = [];
        foreach ($limits as $type => $limit) {
            $previous[$type] = \Imagick::getResourceLimit($type);
            \Imagick::setResourceLimit($type, $limit);
        }

        try {
            return $body();
        } finally {
            foreach ($previous as $type => $limit) {
                \Imagick::setResourceLimit($type, self::unlimited($limit) ? \PHP_INT_MAX : (int) $limit);
            }
        }
    }

    /**
     * ImageMagick reports "unlimited" as a float past PHP_INT_MAX.
     */
    public static function unlimited(float|int $limit): bool
    {
        return $limit >= (float) \PHP_INT_MAX;
    }

    /**
     * Whether nothing bounds ImageMagick's disk cache here. A distribution's
     * `policy.xml` (Debian, Ubuntu) usually does, and a policy value cannot be
     * raised from PHP.
     */
    public static function diskIsUnbounded(): bool
    {
        return self::unlimited(\Imagick::getResourceLimit(\Imagick::RESOURCETYPE_DISK));
    }
}
