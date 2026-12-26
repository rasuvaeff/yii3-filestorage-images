<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Tests\Processing;

use Nyholm\Psr7\Factory\Psr17Factory;
use Rasuvaeff\Yii3FilestorageImages\Exception\UnsupportedSourceException;
use Rasuvaeff\Yii3FilestorageImages\Fit;
use Rasuvaeff\Yii3FilestorageImages\Format;
use Rasuvaeff\Yii3FilestorageImages\Preset;
use Rasuvaeff\Yii3FilestorageImages\Processing\ImagickImageProcessor;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\CroppingReference;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\ImagickLimits;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\ImagickSources;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\Pixels;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * A crop whose window is the whole frame only copies the frame — and that
 * copy was the peak: 641 MB after reading a 39.7 MP PNG, 1246 MB while
 * "cropping" it to itself. It is skipped. These tests hold the two halves of
 * that: the rendition is, pixel for pixel, what the pipeline that always
 * cropped produces ({@see CroppingReference}); and the second copy is gone
 * exactly where the crop was a no-op, and nowhere else.
 */
#[Test]
#[Covers(ImagickImageProcessor::class)]
final class FullFrameCropTest
{
    /** EXIF orientations 2 to 8: every one the processor turns or mirrors. */
    private const array ORIENTATIONS = [2, 3, 4, 5, 6, 7, 8];

    /**
     * Sources whose crop window is the whole frame: `contain` always, and
     * `cover` when the box has the frame's own proportions.
     *
     * @return iterable<string, array{\Closure(): string, non-empty-string, Preset}>
     */
    public static function wholeFrameProvider(): iterable
    {
        $jpeg = static fn(): string => ImagickSources::jpeg(300, 200);
        $alpha = static fn(): string => ImagickSources::pngWithAlpha(300, 200);
        $palette = static fn(): string => ImagickSources::palettePng(300, 200);

        yield 'a JPEG, contained by width' => [$jpeg, 'image/jpeg', self::preset(Format::Png, width: 120)];
        yield 'a JPEG, contained by height' => [$jpeg, 'image/jpeg', self::preset(Format::Png, height: 50)];
        yield 'a JPEG, covering a box of its own proportions' => [
            $jpeg,
            'image/jpeg',
            self::preset(Format::Png, width: 150, height: 100, fit: Fit::Cover),
        ];
        yield 'a JPEG re-encoded as JPEG' => [$jpeg, 'image/jpeg', self::preset(Format::Jpeg, width: 120)];
        yield 'a JPEG no larger than its box' => [$jpeg, 'image/jpeg', self::preset(Format::Png, width: 800)];
        yield 'a JPEG enlarged' => [$jpeg, 'image/jpeg', self::preset(Format::Png, width: 450, upscale: true)];
        yield 'a PNG with alpha' => [$alpha, 'image/png', self::preset(Format::Png, width: 120)];
        yield 'a PNG with alpha, covering its own proportions' => [
            $alpha,
            'image/png',
            self::preset(Format::Png, width: 150, height: 100, fit: Fit::Cover),
        ];
        yield 'a PNG with alpha flattened into a JPEG' => [$alpha, 'image/png', self::preset(Format::Jpeg, width: 120)];
        yield 'a palette PNG' => [$palette, 'image/png', self::preset(Format::Png, width: 120)];
        yield 'a palette PNG encoded as GIF' => [$palette, 'image/png', self::preset(Format::Gif, width: 120)];

        foreach (self::ORIENTATIONS as $orientation) {
            yield "a JPEG with EXIF orientation {$orientation}" => [
                static fn(): string => ImagickSources::jpeg(300, 200, $orientation),
                'image/jpeg',
                self::preset(Format::Png, width: 90),
            ];
        }
        // Orientation 6 turns 300x200 into 200x300: the box follows what the
        // viewer sees, not what the file stores.
        yield 'a turned JPEG, covering the proportions it has once upright' => [
            static fn(): string => ImagickSources::jpeg(300, 200, 6),
            'image/jpeg',
            self::preset(Format::Png, width: 100, height: 150, fit: Fit::Cover),
        ];
    }

    /**
     * Review of the memory work, the cheap half. With the crop left out of
     * the pipeline the rendition must be the one the cropping pipeline made:
     * the same size, the same page, the same pixels.
     *
     * @param \Closure(): string $source
     * @param non-empty-string $mediaType
     */
    #[DataProvider('wholeFrameProvider')]
    public function aWholeFrameRenditionIsWhatTheCroppingPipelineMade(
        \Closure $source,
        string $mediaType,
        Preset $preset,
    ): void {
        $this->requireExtension();

        $this->assertSameAsTheCroppingPipeline($source(), $mediaType, $preset);
    }

    /**
     * Sources whose crop window is smaller than the frame — a crop left out
     * here would squash the whole frame into the box.
     *
     * @return iterable<string, array{\Closure(): string, non-empty-string, Preset}>
     */
    public static function realCropProvider(): iterable
    {
        $jpeg = static fn(): string => ImagickSources::jpeg(300, 200);

        yield 'a JPEG trimmed at the sides' => [
            $jpeg,
            'image/jpeg',
            self::preset(Format::Png, width: 100, height: 100, fit: Fit::Cover),
        ];
        yield 'a JPEG trimmed at top and bottom' => [
            $jpeg,
            'image/jpeg',
            self::preset(Format::Png, width: 150, height: 50, fit: Fit::Cover),
        ];
        yield 'a JPEG trimmed by one pixel column' => [
            static fn(): string => ImagickSources::jpeg(301, 200),
            'image/jpeg',
            self::preset(Format::Png, width: 150, height: 100, fit: Fit::Cover),
        ];
        yield 'a JPEG trimmed by one pixel row' => [
            static fn(): string => ImagickSources::jpeg(300, 201),
            'image/jpeg',
            self::preset(Format::Png, width: 150, height: 100, fit: Fit::Cover),
        ];
        yield 'a PNG with alpha trimmed at the sides' => [
            static fn(): string => ImagickSources::pngWithAlpha(300, 200),
            'image/png',
            self::preset(Format::Png, width: 100, height: 100, fit: Fit::Cover),
        ];
        yield 'a palette PNG trimmed at the sides' => [
            static fn(): string => ImagickSources::palettePng(300, 200),
            'image/png',
            self::preset(Format::Gif, width: 100, height: 100, fit: Fit::Cover),
        ];
        yield 'a turned JPEG trimmed after it is upright' => [
            static fn(): string => ImagickSources::jpeg(300, 200, 6),
            'image/jpeg',
            self::preset(Format::Png, width: 100, height: 100, fit: Fit::Cover),
        ];
    }

    /**
     * @param \Closure(): string $source
     * @param non-empty-string $mediaType
     */
    #[DataProvider('realCropProvider')]
    public function aRealCropIsStillMade(\Closure $source, string $mediaType, Preset $preset): void
    {
        $this->requireExtension();

        $this->assertSameAsTheCroppingPipeline($source(), $mediaType, $preset);
    }

    /**
     * An animation's frames on a 120x80 screen: one that fills it, one at its
     * origin but smaller, and three placed off the origin. Each takes its
     * turn as the first frame — the one a rendition is made from.
     *
     * @return iterable<string, array{list<array{int, int, int, int}>, Preset}>
     */
    public static function gifFrameProvider(): iterable
    {
        $frames = [
            'a frame filling the screen' => [120, 80, 0, 0],
            'a smaller frame at the origin' => [60, 40, 0, 0],
            'a frame moved right' => [60, 40, 10, 0],
            'a frame moved down' => [60, 40, 0, 20],
            'a frame moved right and down' => [60, 40, 30, 25],
        ];
        $presets = [
            'contained' => self::preset(Format::Png, width: 30),
            'contained, as GIF' => self::preset(Format::Gif, width: 30),
            'covering its own proportions' => self::preset(Format::Png, width: 30, height: 20, fit: Fit::Cover),
            'covering a square' => self::preset(Format::Png, width: 20, height: 20, fit: Fit::Cover),
        ];

        foreach ($frames as $which => $first) {
            $animation = [$first, ...array_values(array_filter(
                $frames,
                static fn(array $frame): bool => $frame !== $first,
            ))];
            foreach ($presets as $how => $preset) {
                yield "{$which}, {$how}" => [$animation, $preset];
            }
        }
    }

    /**
     * A frame that does not fill its logical screen is placed on it before
     * anything else (`aGifFrameIsRenderedOnItsLogicalScreen`), so by the time
     * the crop is reached the frame is the screen and sits at its origin.
     * Whatever the frame's geometry was, the rendition is the one the
     * cropping pipeline made, and it carries no page geometry of its own.
     *
     * @param list<array{int, int, int, int}> $frames
     */
    #[DataProvider('gifFrameProvider')]
    public function everyGifFrameGeometryRendersAsTheCroppingPipelineDid(array $frames, Preset $preset): void
    {
        $this->requireExtension();

        $rendition = $this->assertSameAsTheCroppingPipeline(
            ImagickSources::gif(120, 80, $frames),
            'image/gif',
            $preset,
        );

        Assert::same($rendition['frames'], 1);
        Assert::same(
            $rendition['page'],
            ['width' => $rendition['width'], 'height' => $rendition['height'], 'x' => 0, 'y' => 0],
        );
    }

    /**
     * @return iterable<string, array{\Closure(): string, non-empty-string, Preset}>
     */
    public static function noSecondCopyProvider(): iterable
    {
        yield 'a JPEG, contained' => [
            static fn(): string => ImagickSources::jpeg(400, 300),
            'image/jpeg',
            self::preset(Format::Png, width: 40),
        ];
        yield 'a JPEG, covering its own proportions' => [
            static fn(): string => ImagickSources::jpeg(400, 300),
            'image/jpeg',
            self::preset(Format::Png, width: 40, height: 30, fit: Fit::Cover),
        ];
        yield 'a palette PNG, contained' => [
            static fn(): string => ImagickSources::palettePng(400, 300),
            'image/png',
            self::preset(Format::Png, width: 40),
        ];
        yield 'a GIF frame that fills its screen' => [
            static fn(): string => ImagickSources::gif(400, 300, [[400, 300, 0, 0], [200, 100, 50, 50]]),
            'image/gif',
            self::preset(Format::Png, width: 40),
        ];
    }

    /**
     * The point of leaving the crop out. Cropping a frame to itself held two
     * copies of it; without the crop a budget of one and a half frames is
     * enough for the whole pipeline.
     *
     * @param \Closure(): string $source
     * @param non-empty-string $mediaType
     */
    #[DataProvider('noSecondCopyProvider')]
    public function aWholeFrameRenditionKeepsNoSecondCopy(\Closure $source, string $mediaType, Preset $preset): void
    {
        $this->requireExtension();

        $bytes = $source();

        Assert::same(
            $this->outcome($bytes, $mediaType, $preset, intdiv($this->frameMemory($bytes) * 3, 2)),
            'processed',
        );
    }

    /**
     * @return iterable<string, array{\Closure(): string, non-empty-string, Preset}>
     */
    public static function secondCopyProvider(): iterable
    {
        // The window is 300x300 of 400x300: three quarters of a frame beside
        // the frame itself.
        yield 'a real crop' => [
            static fn(): string => ImagickSources::jpeg(400, 300),
            'image/jpeg',
            self::preset(Format::Png, width: 40, height: 40, fit: Fit::Cover),
        ];
        yield 'a turn by EXIF orientation' => [
            static fn(): string => ImagickSources::jpeg(400, 300, 6),
            'image/jpeg',
            self::preset(Format::Png, width: 40),
        ];
        yield 'a mirror by EXIF orientation' => [
            static fn(): string => ImagickSources::jpeg(400, 300, 2),
            'image/jpeg',
            self::preset(Format::Png, width: 40),
        ];
        // The frame goes onto its 420x310 screen: the screen beside the frame.
        yield 'a GIF frame placed off its screen\'s origin' => [
            static fn(): string => ImagickSources::gif(420, 310, [[400, 300, 10, 10]]),
            'image/gif',
            self::preset(Format::Png, width: 40),
        ];
        yield 'a GIF frame smaller than its screen' => [
            static fn(): string => ImagickSources::gif(420, 310, [[400, 300, 0, 0]]),
            'image/gif',
            self::preset(Format::Png, width: 40),
        ];
    }

    /**
     * Where the frame really is copied — a crop to a smaller window, a turn,
     * a mirror, a GIF frame placed on its screen — the copy still counts
     * against the memory budget: the same one and a half frames are refused,
     * and three frames are enough.
     *
     * @param \Closure(): string $source
     * @param non-empty-string $mediaType
     */
    #[DataProvider('secondCopyProvider')]
    public function aStepThatCopiesTheFrameStillCountsAgainstTheBudget(
        \Closure $source,
        string $mediaType,
        Preset $preset,
    ): void {
        $this->requireExtension();

        $bytes = $source();
        $frame = $this->frameMemory($bytes);

        Assert::string($this->outcome($bytes, $mediaType, $preset, intdiv($frame * 3, 2)))->contains('pixel memory');
        Assert::same($this->outcome($bytes, $mediaType, $preset, $frame * 3), 'processed');
    }

    /**
     * @param non-empty-string $mediaType
     *
     * @return array{frames: int, width: int, height: int, page: array{width: int, height: int, x: int, y: int}, pixels: string}
     */
    private function assertSameAsTheCroppingPipeline(string $bytes, string $mediaType, Preset $preset): array
    {
        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            (new Psr17Factory())->createStream($bytes),
            $mediaType,
            $preset,
        );
        $rendition = Pixels::of((string) $processed->stream);

        Assert::same($rendition, Pixels::of(CroppingReference::raster($bytes, $mediaType, $preset)));
        Assert::same([$processed->width, $processed->height], [$rendition['width'], $rendition['height']]);

        return $rendition;
    }

    /**
     * @param non-empty-string $mediaType
     *
     * @return string `processed`, or the refusal's message.
     */
    private function outcome(string $bytes, string $mediaType, Preset $preset, int $budget): string
    {
        // The budget is ImageMagick's total for the process: whatever an
        // earlier test still holds is added, so only this source is measured.
        $budget += \Imagick::getResource(\Imagick::RESOURCETYPE_MEMORY);

        // The installation's own disk limit would take the spill: closed, so
        // the budget alone decides (a policy value can only be lowered).
        return ImagickLimits::with(
            [\Imagick::RESOURCETYPE_DISK => 0],
            static function () use ($bytes, $mediaType, $preset, $budget): string {
                try {
                    (new ImagickImageProcessor(new Psr17Factory(), maxMemoryBytes: max(0, $budget)))->process(
                        (new Psr17Factory())->createStream($bytes),
                        $mediaType,
                        $preset,
                    );
                } catch (UnsupportedSourceException $e) {
                    return $e->getMessage();
                }

                return 'processed';
            },
        );
    }

    /**
     * The pixel memory ImageMagick holds for the decoded first frame, by its
     * own accounting.
     */
    private function frameMemory(string $bytes): int
    {
        $held = \Imagick::getResource(\Imagick::RESOURCETYPE_MEMORY);
        $image = new \Imagick();
        $image->readImageBlob($bytes);
        $image->setIteratorIndex(0);
        $frame = $image->getImageWidth() * $image->getImageHeight();
        $all = 0;
        foreach ($image as $each) {
            $all += $each->getImageWidth() * $each->getImageHeight();
        }
        $memory = \Imagick::getResource(\Imagick::RESOURCETYPE_MEMORY) - $held;
        $image->clear();

        // Every frame of an animation was read here; the share of the first.
        return intdiv($memory * $frame, max(1, $all));
    }

    private static function preset(
        Format $format,
        ?int $width = null,
        ?int $height = null,
        Fit $fit = Fit::Contain,
        bool $upscale = false,
    ): Preset {
        return new Preset(name: 'rendition', format: $format, width: $width, height: $height, fit: $fit, upscale: $upscale);
    }

    private function requireExtension(): void
    {
        if (!\extension_loaded('imagick')) {
            throw new SkipTest('ext-imagick is not loaded');
        }
    }
}
