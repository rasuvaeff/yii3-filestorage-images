<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Tests\Processing;

use Rasuvaeff\Yii3FilestorageImages\Fit;
use Rasuvaeff\Yii3FilestorageImages\Format;
use Rasuvaeff\Yii3FilestorageImages\Preset;
use Rasuvaeff\Yii3FilestorageImages\Processing\ImagickCrop;
use Rasuvaeff\Yii3FilestorageImages\Processing\TargetSize;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\ImagickLimits;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\ImagickSources;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\Pixels;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * The step itself, on a decoded frame: what it leaves alone, what it still
 * crops, and that what it does is in both cases what `cropImage()` did.
 */
#[Test]
#[Covers(ImagickCrop::class)]
final class ImagickCropTest
{
    /**
     * A window that is the whole frame leaves the frame as it is — and takes
     * no memory: under a limit that holds one and a half frames
     * `cropImage()` to the same geometry is refused, this is not.
     */
    public function aWindowThatIsTheWholeFrameIsLeftAlone(): void
    {
        $this->requireExtension();

        $held = \Imagick::getResource(\Imagick::RESOURCETYPE_MEMORY);
        $image = $this->read(ImagickSources::jpeg(400, 300));
        $frame = \Imagick::getResource(\Imagick::RESOURCETYPE_MEMORY) - $held;
        $before = Pixels::ofImage($image);
        $target = TargetSize::calculate(400, 300, new Preset(name: 'thumb', format: Format::Png, width: 40));

        $copied = ImagickLimits::with(
            [
                \Imagick::RESOURCETYPE_MEMORY => $held + intdiv($frame * 3, 2),
                \Imagick::RESOURCETYPE_DISK => 0,
            ],
            static function () use ($image, $target): bool {
                ImagickCrop::toWindow($image, $target);

                try {
                    (clone $image)->cropImage(400, 300, 0, 0);
                } catch (\ImagickException) {
                    return true;
                }

                return false;
            },
        );

        Assert::true($frame > 0);
        Assert::true($copied, 'the limit must be one a copy of the frame does not fit');
        Assert::same(Pixels::ofImage($image), $before);
    }

    /**
     * @return iterable<string, array{Preset, array{int, int}}>
     */
    public static function smallerWindowProvider(): iterable
    {
        yield 'narrower than the frame' => [
            new Preset(name: 'sq', format: Format::Png, width: 30, height: 30, fit: Fit::Cover),
            [300, 300],
        ];
        yield 'shorter than the frame' => [
            new Preset(name: 'band', format: Format::Png, width: 40, height: 10, fit: Fit::Cover),
            [400, 100],
        ];
    }

    /**
     * A window smaller than the frame — on either side — is cropped, to
     * exactly what `cropImage()` cuts out.
     *
     * @param array{int, int} $window
     */
    #[DataProvider('smallerWindowProvider')]
    public function aSmallerWindowIsCropped(Preset $preset, array $window): void
    {
        $this->requireExtension();

        $image = $this->read(ImagickSources::jpeg(400, 300));
        $target = TargetSize::calculate(400, 300, $preset);
        $expected = clone $image;
        $expected->cropImage($target->sourceWidth, $target->sourceHeight, $target->sourceX, $target->sourceY);

        ImagickCrop::toWindow($image, $target);

        Assert::same([$image->getImageWidth(), $image->getImageHeight()], $window);
        Assert::same(Pixels::ofImage($image), Pixels::ofImage($expected));
    }

    /**
     * @return iterable<string, array{int, int, array{int, int}}>
     */
    public static function pageOffsetProvider(): iterable
    {
        yield 'moved right' => [10, 0, [50, 40]];
        yield 'moved down' => [0, 20, [60, 20]];
        yield 'moved right and down' => [10, 20, [50, 20]];
    }

    /**
     * ImageMagick crops in page coordinates: for a frame placed off its
     * page's origin "the whole frame" trims the frame by its offset. That is
     * what the pipeline has always rendered from such a GIF, so the crop is
     * still made — on either axis.
     *
     * @param array{int, int} $trimmed
     */
    #[DataProvider('pageOffsetProvider')]
    public function aFrameOffItsPagesOriginIsStillCropped(int $left, int $top, array $trimmed): void
    {
        $this->requireExtension();

        $image = $this->read(ImagickSources::gif(100, 80, [[60, 40, $left, $top]]));
        $target = TargetSize::calculate(60, 40, new Preset(name: 'thumb', format: Format::Png, width: 30));
        $expected = clone $image;
        $expected->cropImage(60, 40, 0, 0);

        ImagickCrop::toWindow($image, $target);

        Assert::same([$image->getImageWidth(), $image->getImageHeight()], $trimmed);
        Assert::same(Pixels::ofImage($image), Pixels::ofImage($expected));
    }

    /**
     * A frame at the origin of a page larger than itself is a frame at the
     * origin: the page's size plays no part.
     */
    public function aFrameAtTheOriginOfALargerPageIsLeftAlone(): void
    {
        $this->requireExtension();

        $image = $this->read(ImagickSources::gif(100, 80, [[60, 40, 0, 0]]));
        $before = Pixels::ofImage($image);
        $cropped = clone $image;
        $cropped->cropImage(60, 40, 0, 0);

        ImagickCrop::toWindow(
            $image,
            TargetSize::calculate(60, 40, new Preset(name: 'thumb', format: Format::Png, width: 30)),
        );

        Assert::same($before['page'], ['width' => 100, 'height' => 80, 'x' => 0, 'y' => 0]);
        Assert::same(Pixels::ofImage($image), $before);
        // And leaving it alone is what cropping it would have given.
        Assert::same(Pixels::ofImage($cropped), $before);
    }

    private function read(string $bytes): \Imagick
    {
        $image = new \Imagick();
        $image->readImageBlob($bytes);

        return $image;
    }

    private function requireExtension(): void
    {
        if (!\extension_loaded('imagick')) {
            throw new SkipTest('ext-imagick is not loaded');
        }
    }
}
