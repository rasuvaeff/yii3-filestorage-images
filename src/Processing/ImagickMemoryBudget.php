<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Processing;

use Imagick;
use ImagickException;
use Rasuvaeff\Yii3FilestorageImages\Exception\UnsupportedSourceException;

/**
 * Caps the pixel memory ImageMagick may take while one source is processed.
 *
 * The pixel guard counts pixels; what a worker runs out of is bytes, and
 * ImageMagick keeps them outside PHP's `memory_limit`: a Q16-HDRI build holds
 * 12 to 20 bytes per pixel and whatever copies the frame — a rotation, a crop
 * to a smaller window, a late alpha channel — holds two copies at once. A
 * 449-byte PDF whose page fits the default 40 MP cap takes 1.1 GB and gets a
 * 1 GB worker killed (review 1.0, observation B1).
 *
 * ImageMagick's memory limit alone does not refuse anything: past it the pixel
 * cache moves to a file on disk (measured on 7.1.2: the same peak, as page
 * cache, plus 600 MB written to the temporary directory). So the budget is two
 * limits held for the whole pipeline: `memory` lowered to the budget, and
 * `disk` lowered to zero when nothing bounds it — a source over the budget is
 * then refused before its pixels are allocated. A disk limit the installation
 * set itself (`policy.xml`) is a bound somebody chose, and stays: there the
 * cache spills up to it, as it did before.
 *
 * Both limits are process-wide state, like the ones the read narrows: only
 * ever lowered, put back by {@see leave()}, and not touched under a threaded
 * (ZTS) runtime, where every thread shares them.
 *
 * @internal
 */
final readonly class ImagickMemoryBudget
{
    /**
     * ImageMagick's `CacheError`: "cache resources exhausted".
     */
    private const int CACHE_ERROR = 445;

    /**
     * @param array<int, int> $previous Limit type => the value to put back.
     */
    private function __construct(
        private int $bytes,
        private array $previous,
    ) {}

    /**
     * @param int<0, max> $bytes Zero means no budget: ImageMagick's own limits decide.
     */
    public static function enter(int $bytes): self
    {
        if ($bytes === 0 || (bool) \constant('PHP_ZTS')) {
            return new self($bytes, []);
        }

        $previous = [];

        $memory = Imagick::getResourceLimit(Imagick::RESOURCETYPE_MEMORY);
        if ($bytes < $memory) {
            $previous[Imagick::RESOURCETYPE_MEMORY] = self::unlimited($memory) ? \PHP_INT_MAX : (int) $memory;
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_MEMORY, $bytes);
        }

        if (self::unlimited(Imagick::getResourceLimit(Imagick::RESOURCETYPE_DISK))) {
            $previous[Imagick::RESOURCETYPE_DISK] = \PHP_INT_MAX;
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_DISK, 0);
        }

        return new self($bytes, $previous);
    }

    public function leave(): void
    {
        foreach ($this->previous as $type => $limit) {
            Imagick::setResourceLimit($type, $limit);
        }
    }

    /**
     * ImageMagick reports "unlimited" as a float past PHP_INT_MAX, and takes
     * PHP_INT_MAX for it.
     */
    private static function unlimited(float|int $limit): bool
    {
        return $limit >= (float) \PHP_INT_MAX;
    }

    /**
     * The verdict when ImageMagick refused a pixel cache under this budget:
     * a source over a guard, like one over the pixel cap — remembered by the
     * failure cache and a skip for `filestorage:warm`. Null when the budget
     * lowered nothing or the error is another one. ImageMagick 6 reports a
     * cache refused while *reading* without a code; that one stays the
     * transient failure it has always been.
     */
    public function refusal(ImagickException $exception): ?UnsupportedSourceException
    {
        if ($this->previous === [] || $exception->getCode() !== self::CACHE_ERROR) {
            return null;
        }

        return new UnsupportedSourceException(
            "Source needs more ImageMagick pixel memory than the {$this->bytes}-byte budget: {$exception->getMessage()}",
            previous: $exception,
        );
    }
}
