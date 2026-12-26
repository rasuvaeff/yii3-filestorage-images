<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Tests\Processing;

use Nyholm\Psr7\Factory\Psr17Factory;
use Rasuvaeff\Yii3FilestorageImages\Exception\ProcessingFailedException;
use Rasuvaeff\Yii3FilestorageImages\Exception\UnsupportedSourceException;
use Rasuvaeff\Yii3FilestorageImages\Fit;
use Rasuvaeff\Yii3FilestorageImages\Format;
use Rasuvaeff\Yii3FilestorageImages\Preset;
use Rasuvaeff\Yii3FilestorageImages\Processing\GdImageProcessor;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\Png;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

/**
 * Every test bails out when ext-gd is absent (the composer:2 image ships
 * without it); CI installs the extension and runs them all.
 */
#[Test]
#[Covers(GdImageProcessor::class)]
final class GdImageProcessorTest
{
    public function refusesEverythingWithoutTheExtensionEverSayingSo(): void
    {
        if (\extension_loaded('gd')) {
            Assert::true((new GdImageProcessor(new Psr17Factory()))->supports('image/png', new Preset(name: 'thumb', format: Format::Png, width: 10)));

            return;
        }

        Assert::false((new GdImageProcessor(new Psr17Factory()))->supports('image/png', new Preset(name: 'thumb', format: Format::Png, width: 10)));
    }

    /**
     * `supports()` is asked about the whole preset, and answers for its fit
     * as well as its format: both fits the package has are implemented here.
     */
    public function bothFitsAreSupported(): void
    {
        $this->requireExtension();

        $processor = new GdImageProcessor(new Psr17Factory());

        Assert::true($processor->supports('image/png', new Preset(name: 'box', format: Format::Png, width: 10, height: 10)));
        Assert::true($processor->supports('image/png', new Preset(
            name: 'box',
            format: Format::Png,
            width: 10,
            height: 10,
            fit: Fit::Cover,
        )));
    }

    public function refusesMediaTypesOutsideTheRasterMap(): void
    {
        $this->requireExtension();

        $processor = new GdImageProcessor(new Psr17Factory());

        Assert::false($processor->supports('image/svg+xml', new Preset(name: 'thumb', format: Format::Png, width: 10)));
        Assert::false($processor->supports('application/pdf', new Preset(name: 'thumb', format: Format::Png, width: 10)));
        // An unmapped source is not "unknown", it is refused — even when the
        // output format is fine.
        Assert::false($processor->supports('image/x-ms-bmp', new Preset(name: 'thumb', format: Format::Png, width: 10)));
    }

    #[DataProvider('outputFormatProvider')]
    public function encodesIntoEverySupportedOutputFormat(Format $format): void
    {
        $this->requireExtension();
        if ((\imagetypes() & $this->formatBit($format)) !== $this->formatBit($format)) {
            throw new SkipTest('this gd build cannot encode ' . $format->mediaType());
        }

        $processed = (new GdImageProcessor(new Psr17Factory()))->process(
            $this->pngSource(width: 40, height: 20),
            'image/png',
            new Preset(name: 'out', format: $format, width: 20),
        );

        $info = getimagesizefromstring((string) $processed->stream);
        Assert::same($info['mime'], $format->mediaType());
        Assert::same([$info[0], $info[1]], [20, 10]);
    }

    public static function outputFormatProvider(): iterable
    {
        yield 'jpeg' => [Format::Jpeg];
        yield 'png' => [Format::Png];
        yield 'webp' => [Format::Webp];
        yield 'gif' => [Format::Gif];
        yield 'avif' => [Format::Avif];
    }

    /**
     * The encoded stream is rewound: reading from the current position — not
     * the PSR-7 __toString() that rewinds on its own — yields the image.
     */
    public function theEncodedStreamIsRewound(): void
    {
        $this->requireExtension();

        $processed = (new GdImageProcessor(new Psr17Factory()))->process(
            $this->pngSource(width: 40, height: 20),
            'image/png',
            new Preset(name: 'out', format: Format::Png, width: 20),
        );

        Assert::true(str_starts_with($processed->stream->getContents(), "\x89PNG"));
    }

    /**
     * A 1:1 copy (source 4×4 into a width-4 contain) must read from the
     * source origin: the leftmost column and the top row are painted a
     * different colour so a one-pixel shift shows at [0,0].
     */
    public function oneToOneCopyReadsFromTheSourceOrigin(): void
    {
        $this->requireExtension();

        $source = imagecreatetruecolor(4, 4);
        imagefill($source, 0, 0, (int) imagecolorallocate($source, 255, 0, 0));
        imagefilledrectangle($source, 1, 0, 3, 3, (int) imagecolorallocate($source, 0, 0, 255));

        ob_start();
        imagepng($source);

        $processed = (new GdImageProcessor(new Psr17Factory()))->process(
            (new Psr17Factory())->createStream((string) ob_get_clean()),
            'image/png',
            new Preset(name: 'copy', format: Format::Png, width: 4, height: 4),
        );

        $out = imagecreatefromstring((string) $processed->stream);
        $corner = imagecolorsforindex($out, imagecolorat($out, 0, 0));
        $inside = imagecolorsforindex($out, imagecolorat($out, 3, 3));

        Assert::same([$corner['red'], $corner['green'], $corner['blue']], [255, 0, 0]);
        Assert::same([$inside['red'], $inside['green'], $inside['blue']], [0, 0, 255]);
    }

    public function transparentSourcesKeepTheirAlphaInAlphaFormats(): void
    {
        $this->requireExtension();

        $processed = (new GdImageProcessor(new Psr17Factory()))->process(
            $this->transparentPngSource(width: 16, height: 16),
            'image/png',
            new Preset(name: 'alpha', format: Format::Png, width: 8),
        );

        $out = imagecreatefromstring((string) $processed->stream);
        $corner = imagecolorsforindex($out, imagecolorat($out, 0, 0));

        Assert::same($corner['alpha'], 127);
    }

    /**
     * JPEG has no alpha: a transparent source composites onto white — not
     * onto black, and not onto a near-white off-by-one.
     */
    public function transparentSourcesFlattenOntoExactWhiteForJpeg(): void
    {
        $this->requireExtension();

        $processed = (new GdImageProcessor(new Psr17Factory()))->process(
            $this->transparentPngSource(width: 16, height: 16),
            'image/png',
            new Preset(name: 'flat', format: Format::Jpeg, width: 16, quality: 100),
        );

        $out = imagecreatefromstring((string) $processed->stream);
        $corner = imagecolorsforindex($out, imagecolorat($out, 0, 0));

        Assert::same([$corner['red'], $corner['green'], $corner['blue']], [255, 255, 255]);
    }

    public function resizesContainAndReencodes(): void
    {
        $this->requireExtension();

        $processed = (new GdImageProcessor(new Psr17Factory()))->process(
            $this->pngSource(width: 400, height: 200),
            'image/png',
            new Preset(name: 'thumb', format: Format::Jpeg, width: 100, height: 100),
        );

        Assert::same([$processed->width, $processed->height], [100, 50]);

        // The output really is what the preset promised — decode it back.
        $info = getimagesizefromstring((string) $processed->stream);
        Assert::same([$info[0], $info[1]], [100, 50]);
        Assert::same($info['mime'], 'image/jpeg');
    }

    public function coverProducesTheExactBox(): void
    {
        $this->requireExtension();

        $processed = (new GdImageProcessor(new Psr17Factory()))->process(
            $this->pngSource(width: 400, height: 200),
            'image/png',
            new Preset(name: 'sq', format: Format::Png, width: 100, height: 100, fit: Fit::Cover),
        );

        $info = getimagesizefromstring((string) $processed->stream);
        Assert::same([$info[0], $info[1]], [100, 100]);
        Assert::same($info['mime'], 'image/png');
    }

    public function rejectsADecompressionBombHeaderBeforeDecoding(): void
    {
        $this->requireExtension();

        $processor = new GdImageProcessor(new Psr17Factory(), maxSourcePixels: 40_000_000);

        Expect::exception(UnsupportedSourceException::class)->withMessageContaining('pixel processing cap');

        $processor->process(
            (new Psr17Factory())->createStream(Png::header(width: 100_000, height: 100_000)),
            'image/png',
            new Preset(name: 'thumb', format: Format::Png, width: 100),
        );
    }

    public function rejectsASourceOverTheByteCap(): void
    {
        $this->requireExtension();

        $processor = new GdImageProcessor(new Psr17Factory(), maxSourceBytes: 16);

        Expect::exception(UnsupportedSourceException::class)->withMessageContaining('byte processing cap');

        $processor->process(
            $this->pngSource(width: 4, height: 4),
            'image/png',
            new Preset(name: 'thumb', format: Format::Png, width: 2),
        );
    }

    public function failsOnBytesThatDoNotDecode(): void
    {
        $this->requireExtension();

        // A truthful header on a body that is not a PNG: past the guard,
        // dead at the decoder.
        Expect::exception(ProcessingFailedException::class)->withMessageContaining('could not decode');

        (new GdImageProcessor(new Psr17Factory()))->process(
            (new Psr17Factory())->createStream(Png::header(width: 4, height: 4) . 'garbage'),
            'image/png',
            new Preset(name: 'thumb', format: Format::Png, width: 2),
        );
    }

    public function throwsInsteadOfGuessingOnAnUnsupportedPair(): void
    {
        $this->requireExtension();

        Expect::exception(UnsupportedSourceException::class)->withMessageContaining('GD cannot process');

        (new GdImageProcessor(new Psr17Factory()))->process(
            $this->pngSource(width: 4, height: 4),
            'image/svg+xml',
            new Preset(name: 'thumb', format: Format::Png, width: 2),
        );
    }


    /**
     * PNG `quality` maps onto zlib effort in the same direction as the
     * lossy formats: a higher quality is a smaller file, never a larger
     * one. A stored level-0 PNG of noise is nearly raw bytes; level 8 is
     * visibly smaller.
     */
    public function pngQualityMapsOntoCompressionEffort(): void
    {
        $this->requireExtension();

        $noise = imagecreatetruecolor(64, 64);
        \mt_srand(1);
        for ($y = 0; $y < 64; $y++) {
            for ($x = 0; $x < 64; $x++) {
                imagesetpixel(
                    $noise,
                    $x,
                    $y,
                    (int) imagecolorallocate($noise, \mt_rand(0, 255), \mt_rand(0, 255), \mt_rand(0, 255)),
                );
            }
        }

        ob_start();
        imagepng($noise);
        $bytes = (string) ob_get_clean();

        $processor = new GdImageProcessor(new Psr17Factory());
        $sparse = $processor->process(
            (new Psr17Factory())->createStream($bytes),
            'image/png',
            new Preset(name: 'sparse', format: Format::Png, width: 64, quality: 10),
        );
        $thorough = $processor->process(
            (new Psr17Factory())->createStream($bytes),
            'image/png',
            new Preset(name: 'thorough', format: Format::Png, width: 64, quality: 90),
        );

        Assert::true(\strlen((string) $thorough->stream) < \strlen((string) $sparse->stream));
    }

    /**
     * libgd decodes a GIF's first frame at the frame's own size, not the
     * logical screen's. Sizing the output from the screen (what the header
     * guard reports) cropped a 10x10 frame as if it were 100x100 and
     * stretched it into a 50x50 thumbnail of mostly nothing; ImageMagick
     * already measures the decoded frame.
     */
    public function aGifFrameSmallerThanItsScreenIsSizedByTheFrame(): void
    {
        $this->requireExtension();
        $frame = imagecreatetruecolor(10, 10);
        imagefill($frame, 0, 0, (int) imagecolorallocate($frame, 200, 100, 50));
        ob_start();
        imagegif($frame);
        $gif = (string) ob_get_clean();
        $gif = substr_replace($gif, pack('vv', 100, 100), 6, 4);
        $descriptor = strpos($gif, ',', 13);
        Assert::true($descriptor !== false);
        $gif = substr_replace($gif, pack('vv', 5, 5), $descriptor + 1, 4);

        $processed = (new GdImageProcessor(new Psr17Factory()))->process(
            (new Psr17Factory())->createStream($gif),
            'image/gif',
            new Preset(name: 'out', format: Format::Png, width: 50, height: 50),
        );

        Assert::same([$processed->width, $processed->height], [10, 10]);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function singlePixelSideProvider(): iterable
    {
        yield 'one pixel wide' => [1, 5];
        yield 'one pixel tall' => [5, 1];
    }

    /**
     * A decoded side of one pixel is the source's size, not rounded up to
     * anything: contain without upscale keeps it.
     */
    #[DataProvider('singlePixelSideProvider')]
    public function aSinglePixelSideIsTheSourceSize(int $width, int $height): void
    {
        $this->requireExtension();

        $processed = (new GdImageProcessor(new Psr17Factory()))->process(
            $this->pngSource($width, $height),
            'image/png',
            new Preset(name: 'thumb', format: Format::Png, width: 100, height: 100),
        );

        Assert::same([$processed->width, $processed->height], [$width, $height]);
    }

    /**
     * @return iterable<string, array{int<0, 100>, int}>
     */
    public static function pngEffortProvider(): iterable
    {
        // quality * 9 / 100, rounded down, is the zlib level; the stream
        // header's FLEVEL names its band: 2 for level 6, 3 for 7 and up,
        // 1 for 2..5. The qualities sit at the band edges.
        yield 'quality 66 is level 5' => [66, 1];
        yield 'quality 67 is level 6' => [67, 2];
        yield 'quality 70 is level 6' => [70, 2];
        yield 'quality 77 is level 6' => [77, 2];
        yield 'quality 78 is level 7' => [78, 3];
    }

    /**
     * The quality-to-level mapping, read back from the zlib header of the
     * first IDAT chunk — the encoder records the effort band it was asked
     * for.
     *
     * @param int<0, 100> $quality
     */
    #[DataProvider('pngEffortProvider')]
    public function pngQualityPicksTheZlibLevel(int $quality, int $band): void
    {
        $this->requireExtension();

        $processed = (new GdImageProcessor(new Psr17Factory()))->process(
            $this->pngSource(16, 16),
            'image/png',
            new Preset(name: 'png', format: Format::Png, width: 16, quality: $quality),
        );

        $png = (string) $processed->stream;
        $idat = strpos($png, 'IDAT');
        Assert::true($idat !== false);

        Assert::same(\ord($png[$idat + 5]) >> 6, $band);
    }

    private function requireExtension(): void
    {
        if (!\extension_loaded('gd')) {
            throw new SkipTest('ext-gd is not loaded');
        }
    }

    /**
     * The IMG_* bit for an output format, guarded by the caller's
     * requireExtension() — the constants only exist with ext-gd loaded.
     */
    private function formatBit(Format $format): int
    {
        return match ($format->mediaType()) {
            'image/jpeg' => \IMG_JPG,
            'image/png' => \IMG_PNG,
            'image/webp' => \IMG_WEBP,
            'image/gif' => \IMG_GIF,
            'image/avif' => \IMG_AVIF,
        };
    }

    private function pngSource(int $width, int $height): \Psr\Http\Message\StreamInterface
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 100, 50));

        ob_start();
        imagepng($image);

        return (new Psr17Factory())->createStream((string) ob_get_clean());
    }

    private function transparentPngSource(int $width, int $height): \Psr\Http\Message\StreamInterface
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, enable: false);
        imagesavealpha($image, enable: true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));

        ob_start();
        imagepng($image);

        return (new Psr17Factory())->createStream((string) ob_get_clean());
    }
}
