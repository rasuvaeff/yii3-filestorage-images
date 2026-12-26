<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Tests\Processing;

use Rasuvaeff\Yii3FilestorageImages\Exception\UnsupportedSourceException;
use Rasuvaeff\Yii3FilestorageImages\Processing\ImagickMemoryBudget;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\ImagickLimits;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * Review 1.0, observation B1: ImageMagick's pixel memory is outside PHP's
 * `memory_limit`, and its own memory limit only moves the cache to disk. The
 * budget is the memory limit lowered and an unbounded disk closed, for the
 * duration of one source.
 */
#[Test]
#[Covers(ImagickMemoryBudget::class)]
final class ImagickMemoryBudgetTest
{
    private const int MEBIBYTE = 1_048_576;

    public function theMemoryLimitIsLoweredToTheBudgetAndPutBack(): void
    {
        $this->requireExtension();

        $before = \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_MEMORY);
        $budget = ImagickMemoryBudget::enter(self::MEBIBYTE);

        try {
            $during = \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_MEMORY);
        } finally {
            $budget->leave();
        }

        Assert::same((int) $during, self::MEBIBYTE);
        Assert::same(\Imagick::getResourceLimit(\Imagick::RESOURCETYPE_MEMORY), $before);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function stricterLimitProvider(): iterable
    {
        yield 'below the budget' => [self::MEBIBYTE - 1];
        yield 'exactly the budget' => [self::MEBIBYTE];
    }

    /**
     * Only ever lowered: an installation that allows ImageMagick less than
     * the budget keeps its own limit, during and after.
     */
    #[DataProvider('stricterLimitProvider')]
    public function aLimitAtOrBelowTheBudgetIsKept(int $own): void
    {
        $this->requireExtension();

        [$during, $after] = ImagickLimits::with(
            [\Imagick::RESOURCETYPE_MEMORY => $own],
            static function (): array {
                $budget = ImagickMemoryBudget::enter(self::MEBIBYTE);
                $during = \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_MEMORY);
                $budget->leave();

                return [$during, \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_MEMORY)];
            },
        );

        Assert::same([(int) $during, (int) $after], [$own, $own]);
    }

    /**
     * Past its memory limit ImageMagick moves the pixel cache to a file. With
     * nothing bounding the disk that is the same peak, as page cache, plus
     * the writes — so an unbounded disk is closed while the budget is held.
     */
    public function anUnboundedDiskIsClosedAndPutBack(): void
    {
        $this->requireExtension();
        if (!ImagickLimits::diskIsUnbounded()) {
            throw new SkipTest('this ImageMagick bounds its disk cache itself (policy.xml)');
        }

        $before = \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_DISK);
        $budget = ImagickMemoryBudget::enter(self::MEBIBYTE);

        try {
            $during = \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_DISK);
        } finally {
            $budget->leave();
        }

        // Compared as a float: "unlimited" is past PHP_INT_MAX, and a cast to
        // int would wrap it to zero.
        Assert::same((float) $during, 0.0);
        Assert::same(\Imagick::getResourceLimit(\Imagick::RESOURCETYPE_DISK), $before);
    }

    /**
     * A disk limit the installation set (`policy.xml`: Debian and Ubuntu ship
     * 1 GiB) is a bound somebody chose: the cache may spill up to it, as it
     * did before the budget existed.
     */
    public function aDiskLimitTheInstallationSetIsKept(): void
    {
        $this->requireExtension();

        [$during, $after] = ImagickLimits::with(
            [\Imagick::RESOURCETYPE_DISK => 64 * self::MEBIBYTE],
            static function (): array {
                $budget = ImagickMemoryBudget::enter(self::MEBIBYTE);
                $during = \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_DISK);
                $budget->leave();

                return [$during, \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_DISK)];
            },
        );

        Assert::same([(int) $during, (int) $after], [64 * self::MEBIBYTE, 64 * self::MEBIBYTE]);
    }

    /** Zero is no budget: ImageMagick's own limits decide, untouched. */
    public function aZeroBudgetChangesNothing(): void
    {
        $this->requireExtension();

        $types = [\Imagick::RESOURCETYPE_MEMORY, \Imagick::RESOURCETYPE_DISK];
        $before = array_map(\Imagick::getResourceLimit(...), $types);
        $budget = ImagickMemoryBudget::enter(0);

        try {
            $during = array_map(\Imagick::getResourceLimit(...), $types);
        } finally {
            $budget->leave();
        }

        Assert::same($during, $before);
        Assert::same(array_map(\Imagick::getResourceLimit(...), $types), $before);
        Assert::null($budget->refusal(new \ImagickException('cache resources exhausted', 445)));
    }

    /**
     * ImageMagick's `CacheError` under a held budget is the budget's verdict:
     * a source over a guard — remembered by the failure cache, a skip for
     * `filestorage:warm` — not the transient failure a cache error is
     * otherwise.
     */
    public function aRefusedPixelCacheUnderTheBudgetIsAnUnsupportedSource(): void
    {
        $this->requireExtension();

        $budget = ImagickMemoryBudget::enter(self::MEBIBYTE);
        $budget->leave();
        $refused = new \ImagickException('cache resources exhausted `source\'', 445);

        $verdict = $budget->refusal($refused);

        Assert::instanceOf($verdict, UnsupportedSourceException::class);
        Assert::same($verdict->getPrevious(), $refused);
        Assert::same(
            $verdict->getMessage(),
            'Source needs more ImageMagick pixel memory than the 1048576-byte budget:'
                . ' cache resources exhausted `source\'',
        );
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function otherErrorProvider(): iterable
    {
        yield 'a corrupt image' => [425];
        yield 'a resource limit' => [400];
        yield 'the code below' => [444];
        yield 'the code above' => [446];
    }

    /** Any other error is not the budget's to explain. */
    #[DataProvider('otherErrorProvider')]
    public function anotherErrorUnderTheBudgetIsNotARefusal(int $code): void
    {
        $this->requireExtension();

        $budget = ImagickMemoryBudget::enter(self::MEBIBYTE);
        $budget->leave();

        Assert::null($budget->refusal(new \ImagickException('x', $code)));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function budgetThatLowersNothingProvider(): iterable
    {
        yield 'above the installation\'s limit' => [2 * self::MEBIBYTE];
        yield 'exactly the installation\'s limit' => [self::MEBIBYTE];
    }

    /**
     * A budget that lowered nothing explains nothing: the cache error came
     * from limits the installation set, and stays the transient failure it
     * was.
     */
    #[DataProvider('budgetThatLowersNothingProvider')]
    public function aBudgetThatLoweredNothingRefusesNothing(int $bytes): void
    {
        $this->requireExtension();

        $verdict = ImagickLimits::with(
            [
                \Imagick::RESOURCETYPE_MEMORY => self::MEBIBYTE,
                \Imagick::RESOURCETYPE_DISK => 64 * self::MEBIBYTE,
            ],
            static function () use ($bytes): ?UnsupportedSourceException {
                $budget = ImagickMemoryBudget::enter($bytes);
                $budget->leave();

                return $budget->refusal(new \ImagickException('cache resources exhausted', 445));
            },
        );

        Assert::null($verdict);
    }

    private function requireExtension(): void
    {
        if (!\extension_loaded('imagick')) {
            throw new SkipTest('ext-imagick is not loaded');
        }
    }
}
