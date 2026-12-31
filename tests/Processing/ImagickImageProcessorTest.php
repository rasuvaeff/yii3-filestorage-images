<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Tests\Processing;

use Nyholm\Psr7\Factory\Psr17Factory;
use Rasuvaeff\Yii3FilestorageImages\Exception\ProcessingFailedException;
use Rasuvaeff\Yii3FilestorageImages\Exception\UnsupportedSourceException;
use Rasuvaeff\Yii3FilestorageImages\Fit;
use Rasuvaeff\Yii3FilestorageImages\Format;
use Rasuvaeff\Yii3FilestorageImages\Preset;
use Rasuvaeff\Yii3FilestorageImages\Processing\ImagickImageProcessor;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\ImagickLimits;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\ImagickPolicy;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\ImagickSources;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\Pixels;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\Png;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\Webp;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

/**
 * Every test bails out when ext-imagick is absent; CI installs the extension
 * and runs them all.
 */
#[Test]
#[Covers(ImagickImageProcessor::class)]
final class ImagickImageProcessorTest
{
    public function refusesEverythingWithoutTheExtension(): void
    {
        if (\extension_loaded('imagick')) {
            Assert::true((new ImagickImageProcessor(new Psr17Factory()))->supports('image/png', new Preset(name: 'thumb', format: Format::Png, width: 10)));

            return;
        }

        Assert::false((new ImagickImageProcessor(new Psr17Factory()))->supports('image/png', new Preset(name: 'thumb', format: Format::Png, width: 10)));
    }

    /**
     * `supports()` is asked about the whole preset, and answers for its fit
     * as well as its format: both fits the package has are implemented here.
     */
    public function bothFitsAreSupported(): void
    {
        $this->requireExtension();

        $processor = new ImagickImageProcessor(new Psr17Factory());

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

        $processor = new ImagickImageProcessor(new Psr17Factory());

        Assert::false($processor->supports('image/svg+xml', new Preset(name: 'thumb', format: Format::Png, width: 10)));
        Assert::false($processor->supports('application/pdf', new Preset(name: 'thumb', format: Format::Png, width: 10)));
        Assert::false($processor->supports('image/x-ms-bmp', new Preset(name: 'thumb', format: Format::Png, width: 10)));
    }

    /**
     * An animated source yields a still rendition of its first frame — one
     * image in the output, and the geometry of frame one (20×10), not of the
     * larger second frame (30×15).
     */
    public function anAnimatedSourceYieldsASingleFirstFrameStill(): void
    {
        $this->requireExtension();

        $frames = new \Imagick();
        $frames->newImage(20, 10, new \ImagickPixel('red'), 'GIF');
        $frames->newImage(30, 15, new \ImagickPixel('blue'), 'GIF');

        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            (new Psr17Factory())->createStream($frames->getImageBlob()),
            'image/gif',
            new Preset(name: 'still', format: Format::Png, width: 10),
        );

        $out = new \Imagick();
        $out->readImageBlob((string) $processed->stream);

        Assert::same($out->getNumberImages(), 1);
        Assert::same([$processed->width, $processed->height], [10, 5]);
    }

    #[DataProvider('orientationSwapsDimensionsProvider')]
    public function exifOrientationIsAppliedBeforeTheGeometry(int $orientation): void
    {
        $this->requireExtension();

        // 40×20 upright becomes 20×40 once the rotation is applied; contain
        // by width then produces a portrait output.
        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            $this->orientedJpegSource(width: 40, height: 20, orientation: $orientation),
            'image/jpeg',
            new Preset(name: 'oriented', format: Format::Png, width: 20),
        );

        Assert::same([$processed->width, $processed->height], [20, 40]);
    }

    public static function orientationSwapsDimensionsProvider(): iterable
    {
        // EXIF orientation tags as literal ints: the provider must not touch
        // \Imagick constants, which only exist with the extension loaded.
        yield 'left-top (transpose)' => [5];
        yield 'right-top (rotate 90)' => [6];
        yield 'right-bottom (flop + rotate 90)' => [7];
        yield 'left-bottom (rotate -90)' => [8];
    }

    /**
     * The three orientations that keep the dimensions are distinguished by
     * pixels: the top-left quadrant colour after each transform is unique,
     * so a dropped or swapped arm cannot pass as another one.
     */
    #[DataProvider('orientationQuadrantProvider')]
    public function mirroringOrientationsMoveTheTopLeftQuadrant(int $orientation, string $topLeft): void
    {
        $this->requireExtension();

        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            $this->quadrantJpegSource(width: 40, height: 20, orientation: $orientation),
            'image/jpeg',
            new Preset(name: 'oriented', format: Format::Png, width: 40),
        );

        $out = new \Imagick();
        $out->readImageBlob((string) $processed->stream);
        $pixel = $out->getImagePixelColor(5, 2)->getColor();

        // JPEG never comes back bit-exact even at quality 100 — one unit of
        // chroma drift is fine. A dropped or swapped orientation arm puts a
        // different quadrant on this corner, which is hundreds of units away.
        $actual = [$pixel['r'], $pixel['g'], $pixel['b']];
        $expected = $this->rgb($topLeft);
        foreach ($actual as $index => $channel) {
            Assert::true(\abs($channel - $expected[$index]) <= 2);
        }
    }

    public static function orientationQuadrantProvider(): iterable
    {
        yield 'top-right flops' => [2, 'blue'];
        yield 'bottom-right rotates 180' => [3, 'yellow'];
        yield 'bottom-left flops and rotates' => [4, 'green'];
    }

    /**
     * The two orientations that mirror *and* turn the image: the top-left
     * quadrant of the portrait output tells the transpose (red stays put)
     * and the transverse (yellow comes up) from the plain rotations a
     * dropped mirror would leave (blue, green).
     */
    #[DataProvider('transposingOrientationProvider')]
    public function transposingOrientationsMirrorBeforeTheyTurn(int $orientation, string $topLeft): void
    {
        $this->requireExtension();

        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            $this->quadrantJpegSource(width: 40, height: 20, orientation: $orientation),
            'image/jpeg',
            new Preset(name: 'oriented', format: Format::Png, width: 20),
        );

        $out = new \Imagick();
        $out->readImageBlob((string) $processed->stream);
        $pixel = $out->getImagePixelColor(5, 2)->getColor();

        Assert::same([$processed->width, $processed->height], [20, 40]);
        $actual = [$pixel['r'], $pixel['g'], $pixel['b']];
        $expected = $this->rgb($topLeft);
        foreach ($actual as $index => $channel) {
            Assert::true(\abs($channel - $expected[$index]) <= 2);
        }
    }

    public static function transposingOrientationProvider(): iterable
    {
        yield 'left-top transposes' => [5, 'red'];
        yield 'right-bottom transverses' => [7, 'yellow'];
    }

    /**
     * JPEG has no alpha channel: a transparent source composites onto white,
     * not onto black and not onto whatever the encoder defaults to.
     */
    public function transparentSourcesFlattenOntoExactWhiteForJpeg(): void
    {
        $this->requireExtension();

        $source = new \Imagick();
        $source->newImage(16, 16, new \ImagickPixel('transparent'), 'PNG');

        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            (new Psr17Factory())->createStream($source->getImageBlob()),
            'image/png',
            new Preset(name: 'flat', format: Format::Jpeg, width: 16, quality: 100),
        );

        $out = new \Imagick();
        $out->readImageBlob((string) $processed->stream);
        $pixel = $out->getImagePixelColor(0, 0)->getColor();

        Assert::same([$pixel['r'], $pixel['g'], $pixel['b']], [255, 255, 255]);
    }

    /**
     * Cover crops the widest colour band away: with four vertical bands the
     * 1:1 window keeps the middle two, so the output's tenth pixel is blue —
     * a processor that resizes without cropping would show red there.
     */
    public function coverCropsBeforeItResizes(): void
    {
        $this->requireExtension();

        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            $this->bandPngSource(width: 400, height: 200),
            'image/png',
            new Preset(name: 'sq', format: Format::Png, width: 100, height: 100, fit: Fit::Cover),
        );

        $out = new \Imagick();
        $out->readImageBlob((string) $processed->stream);
        $pixel = $out->getImagePixelColor(10, 50)->getColor();

        Assert::same([$pixel['r'], $pixel['g'], $pixel['b']], $this->rgb('blue'));
    }

    /**
     * The crop's canvas geometry is forgotten before the resize — a GIF that
     * still carries the pre-crop page offsets replays them on every player.
     */
    public function aCroppedGifCarriesNoStalePageGeometry(): void
    {
        $this->requireExtension();

        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            $this->bandPngSource(width: 400, height: 200),
            'image/png',
            new Preset(name: 'sq', format: Format::Gif, width: 100, height: 100, fit: Fit::Cover),
        );

        $out = new \Imagick();
        $out->readImageBlob((string) $processed->stream);

        Assert::same($out->getImagePage(), ['width' => 100, 'height' => 100, 'x' => 0, 'y' => 0]);
    }

    public function resizesContainAndReencodes(): void
    {
        $this->requireExtension();

        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            $this->pngSource(width: 400, height: 200),
            'image/png',
            new Preset(name: 'thumb', format: Format::Jpeg, width: 100, height: 100),
        );

        Assert::same([$processed->width, $processed->height], [100, 50]);

        $info = getimagesizefromstring((string) $processed->stream);
        Assert::same([$info[0], $info[1]], [100, 50]);
        Assert::same($info['mime'], 'image/jpeg');
    }

    public function coverProducesTheExactBox(): void
    {
        $this->requireExtension();

        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            $this->pngSource(width: 400, height: 200),
            'image/png',
            new Preset(name: 'sq', format: Format::Png, width: 100, height: 100, fit: Fit::Cover),
        );

        $info = getimagesizefromstring((string) $processed->stream);
        Assert::same([$info[0], $info[1]], [100, 100]);
    }

    public function rejectsADecompressionBombHeaderBeforeDecoding(): void
    {
        $this->requireExtension();

        Expect::exception(UnsupportedSourceException::class)->withMessageContaining('pixel processing cap');

        (new ImagickImageProcessor(new Psr17Factory()))->process(
            (new Psr17Factory())->createStream(Png::header(width: 100_000, height: 100_000)),
            'image/png',
            new Preset(name: 'thumb', format: Format::Png, width: 100),
        );
    }

    /**
     * Review 1.0 A4, probe `gif.php` case 2. `getimagesize()` reads a GIF's
     * logical screen; ImageMagick decodes each frame at its own descriptor
     * size. Screen patched to 1x1, frame 1500x1500: the header guard saw one
     * pixel, the decoder allocated 2.25 MP past a 1 MP cap. GD refuses such a
     * file; Imagick decoded it. The shared header guard now walks the GIF
     * blocks and refuses the frame first (core review pass 2, N1); the
     * frame ping stays behind it.
     */
    public function aFrameLargerThanItsLogicalScreenIsRefusedBeforeDecoding(): void
    {
        $this->requireExtension();

        $frame = new \Imagick();
        $frame->newImage(1500, 1500, new \ImagickPixel('green'), 'GIF');
        $bytes = $frame->getImageBlob();
        // Logical screen width/height, little-endian, right after "GIF89a".
        $bytes = substr_replace($bytes, "\x01\x00\x01\x00", 6, 4);
        Assert::same(\array_slice((array) getimagesizefromstring($bytes), 0, 2), [1, 1]);

        Expect::exception(UnsupportedSourceException::class)
            ->withMessageContaining('GIF frame 1500x1500 at (0,0) does not fit its 1x1 logical screen');

        (new ImagickImageProcessor(new Psr17Factory(), maxSourcePixels: 1_000_000))->process(
            (new Psr17Factory())->createStream($bytes),
            'image/gif',
            new Preset(name: 'thumb', format: Format::Png, width: 64),
        );
    }

    /**
     * Review 1.0 A4, probe `gif.php` case 1: every frame was decoded before
     * the first was kept, so 30 frames of 1 MP cost 30 MP under a 2 MP cap.
     * Only frame 0 is read now. Observable through ImageMagick's own
     * list-length limit — the one a hardened `policy.xml` sets: a decoder
     * allowed a single image still processes the animation, which a full
     * decode cannot.
     */
    public function anAnimatedGifDecodesOnlyItsFirstFrame(): void
    {
        $this->requireExtension();

        $animation = new \Imagick();
        for ($i = 0; $i < 30; $i++) {
            $animation->newImage(100, 100, new \ImagickPixel($i % 2 === 0 ? 'red' : 'blue'), 'GIF');
        }
        $bytes = $animation->getImagesBlob();

        if (!\defined('Imagick::RESOURCETYPE_LISTLENGTH')) {
            throw new SkipTest('this imagick build has no list-length resource limit');
        }

        $previous = \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_LISTLENGTH);
        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_LISTLENGTH, 2);

        try {
            $processed = (new ImagickImageProcessor(new Psr17Factory(), maxSourcePixels: 2_000_000))->process(
                (new Psr17Factory())->createStream($bytes),
                'image/gif',
                new Preset(name: 'thumb', format: Format::Png, width: 50),
            );
        } finally {
            \Imagick::setResourceLimit(
                \Imagick::RESOURCETYPE_LISTLENGTH,
                $previous >= (float) \PHP_INT_MAX ? \PHP_INT_MAX : (int) $previous,
            );
        }

        Assert::same([$processed->width, $processed->height], [50, 50]);
    }

    /**
     * Review 1.0 pass 2, N2: ImageMagick's WebP coder ignores the `[0]` scene
     * selector and decodes every frame before keeping one, so the list-length
     * limit of 2 refused every animated WebP. A legitimate animation is a
     * still of its first frame again.
     */
    public function anAnimatedWebpYieldsItsFirstFrame(): void
    {
        $this->requireExtension();
        $this->requireWebp();

        $processed = (new ImagickImageProcessor(new Psr17Factory(), maxSourcePixels: 2_000_000))->process(
            (new Psr17Factory())->createStream($this->animatedWebp(3, 300, 300)),
            'image/webp',
            new Preset(name: 'still', format: Format::Png, width: 30),
        );

        $out = new \Imagick();
        $out->readImageBlob((string) $processed->stream);

        Assert::same($out->getNumberImages(), 1);
        Assert::same([$processed->width, $processed->height], [30, 30]);
        // Lossy WebP: red within a few levels, not exactly.
        $pixel = $out->getImagePixelColor(15, 15)->getColor();
        Assert::true($pixel['r'] > 240 && $pixel['g'] < 16 && $pixel['b'] < 16, 'not the red first frame: ' . json_encode($pixel));
    }

    /**
     * The other half of N2: the WebP coder decoded every frame however the
     * list-length limit stood, and builds without that limit decoded them
     * all (forty 400x400 frames are 6.4 MP under a 2 MP cap). Only the first
     * frame is decoded now: the run succeeds under an ImageMagick list-length
     * limit of 2 set by the application.
     */
    public function aLongWebpAnimationDecodesOnlyItsFirstFrame(): void
    {
        $this->requireExtension();
        $this->requireWebp();
        if (!\defined('Imagick::RESOURCETYPE_LISTLENGTH')) {
            throw new SkipTest('this imagick build has no list-length resource limit');
        }

        $bytes = $this->animatedWebp(40, 400, 400);
        $previous = \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_LISTLENGTH);
        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_LISTLENGTH, 2);

        try {
            $processed = (new ImagickImageProcessor(new Psr17Factory(), maxSourcePixels: 2_000_000))->process(
                (new Psr17Factory())->createStream($bytes),
                'image/webp',
                new Preset(name: 'still', format: Format::Png, width: 30),
            );
        } finally {
            \Imagick::setResourceLimit(
                \Imagick::RESOURCETYPE_LISTLENGTH,
                $previous >= (float) \PHP_INT_MAX ? \PHP_INT_MAX : (int) $previous,
            );
        }

        Assert::same([$processed->width, $processed->height], [30, 30]);
    }

    /**
     * A first frame smaller than the canvas sits where the animation shows
     * it: a 100x100 red frame at (100, 100) on a 300x300 canvas comes out
     * red in the middle and transparent in the corner.
     */
    public function aWebpFirstFrameIsPlacedOnItsCanvas(): void
    {
        $this->requireExtension();
        $this->requireWebp();

        $still = new \Imagick();
        $still->newImage(100, 100, new \ImagickPixel('red'), 'WEBP');
        $still->setOption('webp:lossless', 'true');
        $frame = Webp::frameData($still->getImageBlob());

        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            (new Psr17Factory())->createStream(Webp::animation(300, 300, [[$frame, 100, 100, 100, 100]])),
            'image/webp',
            new Preset(name: 'still', format: Format::Png, width: 300),
        );

        $out = new \Imagick();
        $out->readImageBlob((string) $processed->stream);

        Assert::same([$processed->width, $processed->height], [300, 300]);
        $centre = $out->getImagePixelColor(150, 150)->getColor();
        Assert::same([$centre['r'], $centre['g'], $centre['b']], $this->rgb('red'));
        Assert::same($out->getImagePixelColor(10, 10)->getColor(1)['a'], 0.0);
    }

    /**
     * The coder is the detected media type's, never ImageMagick's own guess
     * from the bytes: a file whose bytes say PNG under a GIF row is refused
     * rather than handed to whichever coder its magic number selects — the
     * route by which MVG, MSL and friends reach a decoder.
     */
    public function bytesOfAnotherFormatThanTheMediaTypeAreRefused(): void
    {
        $this->requireExtension();

        Expect::exception(ProcessingFailedException::class);

        (new ImagickImageProcessor(new Psr17Factory()))->process(
            $this->pngSource(8, 8),
            'image/gif',
            new Preset(name: 'thumb', format: Format::Png, width: 4),
        );
    }

    /**
     * The decoder limits are process-wide ImageMagick state. They are
     * narrowed for the read and put back, so neither the application's own
     * Imagick use nor the next request inherits this file's frame size.
     */
    public function theProcessWideDecoderLimitsArePutBack(): void
    {
        $this->requireExtension();

        $limits = [\Imagick::RESOURCETYPE_WIDTH, \Imagick::RESOURCETYPE_HEIGHT];
        if (\defined('Imagick::RESOURCETYPE_LISTLENGTH')) {
            $limits[] = \Imagick::RESOURCETYPE_LISTLENGTH;
        }
        $before = array_map(\Imagick::getResourceLimit(...), $limits);

        (new ImagickImageProcessor(new Psr17Factory()))->process(
            $this->pngSource(40, 20),
            'image/png',
            new Preset(name: 'thumb', format: Format::Png, width: 10),
        );

        Assert::same(array_map(\Imagick::getResourceLimit(...), $limits), $before);
    }

    /**
     * A failed read puts them back too.
     */
    public function theDecoderLimitsArePutBackAfterAFailedRead(): void
    {
        $this->requireExtension();

        $before = \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_WIDTH);

        try {
            (new ImagickImageProcessor(new Psr17Factory()))->process(
                (new Psr17Factory())->createStream(Png::header(width: 4, height: 4) . 'garbage'),
                'image/png',
                new Preset(name: 'thumb', format: Format::Png, width: 2),
            );
        } catch (ProcessingFailedException) {
        }

        Assert::same(\Imagick::getResourceLimit(\Imagick::RESOURCETYPE_WIDTH), $before);
    }

    /**
     * A `policy.xml` that forbids the source's coder is a verdict about the
     * installation, not about the file: an unsupported source (a skip for
     * `filestorage:warm`), not a processing failure.
     */
    public function aPolicyThatForbidsTheCoderIsAnUnsupportedSource(): void
    {
        $this->requireExtension();

        $image = new \Imagick();
        $image->newImage(8, 8, 'orange', 'GIF');

        Assert::same(
            ImagickPolicy::run(
                'GIF',
                'new ' . ImagickImageProcessor::class . '(new ' . Psr17Factory::class . '())',
                'image/gif',
                $image->getImageBlob(),
            ),
            UnsupportedSourceException::class,
        );
    }

    public function failsOnBytesThatDoNotDecode(): void
    {
        $this->requireExtension();

        Expect::exception(ProcessingFailedException::class)->withMessageContaining('Imagick could not process');

        (new ImagickImageProcessor(new Psr17Factory()))->process(
            (new Psr17Factory())->createStream(Png::header(width: 4, height: 4) . 'garbage'),
            'image/png',
            new Preset(name: 'thumb', format: Format::Png, width: 2),
        );
    }


    /**
     * A side of one pixel is a dimension: the ping and the read both accept
     * it, and contain keeps it.
     *
     * @return iterable<string, array{int, int}>
     */
    public static function singlePixelSideProvider(): iterable
    {
        yield 'one pixel wide' => [1, 5];
        yield 'one pixel tall' => [5, 1];
    }

    #[DataProvider('singlePixelSideProvider')]
    public function aSinglePixelSideIsProcessed(int $width, int $height): void
    {
        $this->requireExtension();

        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            $this->pngSource($width, $height),
            'image/png',
            new Preset(name: 'thumb', format: Format::Png, width: 100, height: 100),
        );

        Assert::same([$processed->width, $processed->height], [$width, $height]);
    }

    /**
     * The cap is inclusive at the ping as at the header guard, and zero
     * means no cap at all.
     *
     * @return iterable<string, array{int<0, max>}>
     */
    public static function pixelCapProvider(): iterable
    {
        yield 'exactly at the cap' => [800];
        yield 'no cap' => [0];
    }

    /**
     * @param int<0, max> $cap
     */
    #[DataProvider('pixelCapProvider')]
    public function aSourceWithinThePixelCapIsProcessed(int $cap): void
    {
        $this->requireExtension();

        $processed = (new ImagickImageProcessor(new Psr17Factory(), maxSourcePixels: $cap))->process(
            $this->pngSource(40, 20),
            'image/png',
            new Preset(name: 'thumb', format: Format::Png, width: 10),
        );

        Assert::same([$processed->width, $processed->height], [10, 5]);
    }

    /**
     * Cropped at full scale — the resize changes nothing, so nothing of the
     * crop's offset or the original canvas can be scaled away: the output's
     * page is exactly its own image.
     */
    public function anUnscaledCropCarriesNoPageGeometry(): void
    {
        $this->requireExtension();

        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            $this->bandPngSource(width: 400, height: 200),
            'image/png',
            new Preset(name: 'sq', format: Format::Gif, width: 200, height: 200, fit: Fit::Cover),
        );

        $out = new \Imagick();
        $out->readImageBlob((string) $processed->stream);

        Assert::same($out->getImagePage(), ['width' => 200, 'height' => 200, 'x' => 0, 'y' => 0]);
    }

    /**
     * ImageMagick keeps profiles across a re-encode: the EXIF block of the
     * original — where a phone keeps its GPS position — has to be dropped.
     */
    public function theRenditionCarriesNoMetadataProfile(): void
    {
        $this->requireExtension();

        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            $this->orientedJpegSource(width: 40, height: 20, orientation: 1),
            'image/jpeg',
            new Preset(name: 'thumb', format: Format::Jpeg, width: 20),
        );

        $out = new \Imagick();
        $out->readImageBlob((string) $processed->stream);

        Assert::same($out->getImageProfiles('*', include_values: false), []);
    }

    /**
     * The orientation is applied to the pixels, and the rendition says so:
     * a tag still claiming "rotate 90" would make a viewer turn the upright
     * output a second time.
     */
    public function anAppliedOrientationIsNotDeclaredAgain(): void
    {
        $this->requireExtension();

        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            $this->orientedJpegSource(width: 40, height: 20, orientation: 6),
            'image/jpeg',
            new Preset(name: 'oriented', format: Format::Png, width: 20),
        );

        $out = new \Imagick();
        $out->readImageBlob((string) $processed->stream);
        $orientation = $out->getImageOrientation();

        Assert::true($orientation === 0 || $orientation === 1, "declared orientation {$orientation}");
    }

    /**
     * The preset's quality reaches the encoder: a JPEG rendition is written
     * with it (ImageMagick reads it back from the quantisation tables).
     */
    public function theJpegIsEncodedAtThePresetQuality(): void
    {
        $this->requireExtension();

        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            $this->pngSource(40, 20),
            'image/png',
            new Preset(name: 'thumb', format: Format::Jpeg, width: 20, quality: 37),
        );

        $out = new \Imagick();
        $out->readImageBlob((string) $processed->stream);

        Assert::same($out->getImageCompressionQuality(), 37);
    }

    /**
     * @return iterable<string, array{int, int, int, int}>
     */
    public static function frameSharingOneCanvasSideProvider(): iterable
    {
        yield 'full width, lower half' => [300, 150, 0, 150];
        yield 'full height, right half' => [150, 300, 150, 0];
    }

    /**
     * A first frame as wide (or as tall) as the canvas, but not both, is
     * still smaller than the canvas and is placed on it.
     */
    #[DataProvider('frameSharingOneCanvasSideProvider')]
    public function aWebpFrameSharingOneCanvasSideIsPlacedOnIt(int $width, int $height, int $x, int $y): void
    {
        $this->requireExtension();
        $this->requireWebp();

        $still = new \Imagick();
        $still->newImage($width, $height, new \ImagickPixel('red'), 'WEBP');
        $still->setOption('webp:lossless', 'true');
        $frame = Webp::frameData($still->getImageBlob());

        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            (new Psr17Factory())->createStream(Webp::animation(300, 300, [[$frame, $x, $y, $width, $height]])),
            'image/webp',
            new Preset(name: 'still', format: Format::Png, width: 300),
        );

        $out = new \Imagick();
        $out->readImageBlob((string) $processed->stream);

        Assert::same([$processed->width, $processed->height], [300, 300]);
        Assert::same($out->getImagePixelColor(10, 10)->getColor(1)['a'], 0.0);
        $inside = $out->getImagePixelColor(290, 290)->getColor();
        Assert::same([$inside['r'], $inside['g'], $inside['b']], $this->rgb('red'));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function applicationLimitProvider(): iterable
    {
        yield 'a finite limit' => [1_000_000];
        yield 'the largest limit' => [\PHP_INT_MAX];
    }

    /**
     * Put back means the application's own value, whatever it is — not
     * "unlimited", and not an overflowed cast of the largest one.
     */
    #[DataProvider('applicationLimitProvider')]
    public function theApplicationsOwnDecoderLimitIsPutBack(int $limit): void
    {
        $this->requireExtension();

        $previous = \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_WIDTH);
        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_WIDTH, $limit);
        $before = \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_WIDTH);

        try {
            (new ImagickImageProcessor(new Psr17Factory()))->process(
                $this->pngSource(40, 20),
                'image/png',
                new Preset(name: 'thumb', format: Format::Png, width: 10),
            );
            $after = \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_WIDTH);
        } finally {
            \Imagick::setResourceLimit(
                \Imagick::RESOURCETYPE_WIDTH,
                $previous >= (float) \PHP_INT_MAX ? \PHP_INT_MAX : (int) $previous,
            );
        }

        Assert::same($after, $before);
    }

    /**
     * Review 1.0, observation B1. ImageMagick keeps its pixels outside PHP's
     * `memory_limit`; a few kilobytes of PNG inside the pixel cap took 1.2 GB
     * and got the worker killed. A source that needs more than the budget is
     * refused — as a source over a guard, before its pixels are allocated —
     * and nothing spills to disk.
     */
    public function aSourceOverTheMemoryBudgetIsRefusedNotSpilled(): void
    {
        $this->requireExtension();
        if (!ImagickLimits::diskIsUnbounded()) {
            throw new SkipTest('this ImageMagick bounds its disk cache itself (policy.xml)');
        }

        Expect::exception(UnsupportedSourceException::class)->withMessageContaining('than the 4096-byte budget');

        (new ImagickImageProcessor(new Psr17Factory(), maxMemoryBytes: 4096))->process(
            $this->truecolorPngSource(40, 20),
            'image/png',
            new Preset(name: 'thumb', format: Format::Png, width: 10),
        );
    }

    /**
     * The same verdict where the installation bounds the disk itself and the
     * cache does not fit there either.
     */
    public function aSourceOverTheBudgetAndTheInstallationsDiskLimitIsRefused(): void
    {
        $this->requireExtension();

        $thrown = ImagickLimits::with(
            [\Imagick::RESOURCETYPE_DISK => 0],
            function (): ?\Throwable {
                try {
                    (new ImagickImageProcessor(new Psr17Factory(), maxMemoryBytes: 4096))->process(
                        $this->truecolorPngSource(40, 20),
                        'image/png',
                        new Preset(name: 'thumb', format: Format::Png, width: 10),
                    );
                } catch (\Throwable $e) {
                    return $e;
                }

                return null;
            },
        );

        Assert::instanceOf($thrown, UnsupportedSourceException::class);
        Assert::string($thrown->getMessage())->contains('than the 4096-byte budget');
    }

    /**
     * A disk limit the installation set stays: past the budget the cache
     * spills there, as it did before the budget existed (Debian and Ubuntu
     * ship `policy.xml` with 256 MiB of memory and 1 GiB of disk).
     */
    public function aSourceOverTheBudgetSpillsToADiskTheInstallationBounds(): void
    {
        $this->requireExtension();

        $processed = ImagickLimits::with(
            [\Imagick::RESOURCETYPE_DISK => 67_108_864],
            fn() => (new ImagickImageProcessor(new Psr17Factory(), maxMemoryBytes: 4096))->process(
                $this->truecolorPngSource(40, 20),
                'image/png',
                new Preset(name: 'thumb', format: Format::Png, width: 10),
            ),
        );

        Assert::same([$processed->width, $processed->height], [10, 5]);
    }

    /** Zero is no budget: the source ImageMagick's own limits allow is processed. */
    public function aZeroMemoryBudgetRefusesNothing(): void
    {
        $this->requireExtension();

        $processed = (new ImagickImageProcessor(new Psr17Factory(), maxMemoryBytes: 0))->process(
            $this->truecolorPngSource(40, 20),
            'image/png',
            new Preset(name: 'thumb', format: Format::Png, width: 10),
        );

        Assert::same([$processed->width, $processed->height], [10, 5]);
    }

    /**
     * The budget is process-wide ImageMagick state like the decoder limits:
     * held from the read to the encode and put back — after a rendition and
     * after a refusal.
     */
    #[DataProvider('memoryBudgetProvider')]
    public function theMemoryBudgetIsPutBack(int $budget): void
    {
        $this->requireExtension();

        $types = [\Imagick::RESOURCETYPE_MEMORY, \Imagick::RESOURCETYPE_DISK];
        $before = array_map(\Imagick::getResourceLimit(...), $types);

        try {
            (new ImagickImageProcessor(new Psr17Factory(), maxMemoryBytes: $budget))->process(
                $this->truecolorPngSource(40, 20),
                'image/png',
                new Preset(name: 'thumb', format: Format::Png, width: 10),
            );
        } catch (UnsupportedSourceException) {
        }

        Assert::same(array_map(\Imagick::getResourceLimit(...), $types), $before);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function memoryBudgetProvider(): iterable
    {
        yield 'a budget the source fits' => [67_108_864];
        yield 'a budget the source is over' => [4096];
    }

    /**
     * The peak is not the read: a crop keeps its window beside the frame
     * while it copies it — here 300x300 of 400x300, three quarters of a frame
     * more. A budget the decoded frame fits one and a half times is therefore
     * still refused — the limit is held to the encode, not put back after the
     * read like the decoder limits — and one that holds three frames passes.
     * (A crop whose window is the whole frame is not made at all:
     * `FullFrameCropTest`.)
     */
    public function theBudgetCoversTheCropsSecondCopy(): void
    {
        $this->requireExtension();

        $png = (string) $this->truecolorPngSource(400, 300);
        $frame = $this->frameMemory($png);
        // The budget is ImageMagick's total for the process: what an earlier
        // test still holds is added, so only this source is measured.
        $held = \Imagick::getResource(\Imagick::RESOURCETYPE_MEMORY);

        $outcome = fn(int $budget): string => ImagickLimits::with(
            [\Imagick::RESOURCETYPE_DISK => 0],
            static function () use ($png, $budget, $held): string {
                try {
                    (new ImagickImageProcessor(new Psr17Factory(), maxMemoryBytes: $held + $budget))->process(
                        (new Psr17Factory())->createStream($png),
                        'image/png',
                        new Preset(name: 'thumb', format: Format::Png, width: 40, height: 40, fit: Fit::Cover),
                    );
                } catch (UnsupportedSourceException $e) {
                    return $e->getMessage();
                }

                return 'processed';
            },
        );

        Assert::true($frame > 0);
        Assert::string($outcome(intdiv($frame * 3, 2)))->contains('pixel memory');
        Assert::same($outcome($frame * 3), 'processed');
    }

    /**
     * The pixel memory ImageMagick holds for the decoded frame, by its own
     * accounting — 8 bytes a pixel on a Q16 build, 12 to 20 on Q16-HDRI.
     */
    private function frameMemory(string $png): int
    {
        $held = \Imagick::getResource(\Imagick::RESOURCETYPE_MEMORY);
        $image = new \Imagick();
        $image->readImageBlob($png);
        $frame = \Imagick::getResource(\Imagick::RESOURCETYPE_MEMORY) - $held;
        $image->clear();

        return $frame;
    }

    /**
     * @return iterable<string, array{array{int, int, int, int}}>
     */
    public static function gifFrameOnScreenProvider(): iterable
    {
        yield 'moved right and down' => [[60, 40, 10, 20]];
        yield 'moved right' => [[60, 40, 30, 0]];
        yield 'moved down' => [[60, 40, 0, 35]];
        yield 'at the origin, smaller than the screen' => [[60, 40, 0, 0]];
        yield 'in the far corner' => [[60, 40, 40, 40]];
    }

    /**
     * A GIF's first frame need not fill the logical screen, and need not
     * start at its corner. The crop is made in page coordinates, so such a
     * frame used to be trimmed by its offset and the remainder stretched to
     * the size of the whole frame (60x40 at +10+20 rendered from 50x20); a
     * smaller frame at the origin came out as the frame alone. The frame is
     * placed on its screen, transparent around it — the still a viewer sees
     * before the second frame, as for an animated WebP.
     *
     * @param array{int, int, int, int} $frame
     */
    #[DataProvider('gifFrameOnScreenProvider')]
    public function aGifFrameIsRenderedOnItsLogicalScreen(array $frame): void
    {
        $this->requireExtension();

        [$width, $height, $left, $top] = $frame;
        $gif = ImagickSources::gif(100, 80, [$frame, [100, 80, 0, 0]]);

        // Rendered at the screen's own size, so every pixel can be compared.
        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            (new Psr17Factory())->createStream($gif),
            'image/gif',
            new Preset(name: 'still', format: Format::Png, width: 100),
        );

        $rendition = new \Imagick();
        $rendition->readImageBlob((string) $processed->stream);
        Assert::same([$processed->width, $processed->height], [100, 80]);
        Assert::same([$rendition->getImageWidth(), $rendition->getImageHeight()], [100, 80]);

        // The frame as the file holds it, read on its own.
        $source = new \Imagick();
        $source->setFilename('GIF:source[0]');
        $source->readImageBlob($gif);
        Assert::same([$source->getImageWidth(), $source->getImageHeight()], [$width, $height]);

        $differences = [];
        foreach ([[0, 0], [99, 0], [0, 79], [99, 79], [50, 40], [$left, $top], [$left + $width - 1, $top + $height - 1], [$left + 7, $top + 5]] as [$x, $y]) {
            $inside = $x >= $left && $x < $left + $width && $y >= $top && $y < $top + $height;
            $actual = $rendition->getImagePixelColor($x, $y)->getColor();
            if ($inside) {
                // Opaque, and the frame's own pixel.
                $expected = $source->getImagePixelColor($x - $left, $y - $top)->getColor();
                $same = [$actual['r'], $actual['g'], $actual['b'], $actual['a']]
                    === [$expected['r'], $expected['g'], $expected['b'], 1];
            } else {
                // Transparent: what colour is not seen does not matter.
                $expected = ['a' => 0];
                $same = $actual['a'] === 0;
            }
            if (!$same) {
                $differences[] = "({$x}, {$y}): " . json_encode($actual) . ' is not ' . json_encode($expected);
            }
        }

        Assert::same($differences, []);
    }

    /**
     * A frame that fills its screen is rendered as it always was — nothing
     * is placed, and nothing around it is made transparent.
     */
    public function aGifFrameThatFillsItsScreenIsLeftAsItIs(): void
    {
        $this->requireExtension();

        $gif = ImagickSources::gif(100, 80, [[100, 80, 0, 0], [60, 40, 10, 20]]);
        $processed = (new ImagickImageProcessor(new Psr17Factory()))->process(
            (new Psr17Factory())->createStream($gif),
            'image/gif',
            new Preset(name: 'still', format: Format::Png, width: 100),
        );

        $rendition = new \Imagick();
        $rendition->readImageBlob((string) $processed->stream);
        $source = new \Imagick();
        $source->setFilename('GIF:source[0]');
        $source->readImageBlob($gif);

        Assert::same(
            $rendition->exportImagePixels(0, 0, 100, 80, 'RGB', \Imagick::PIXEL_CHAR),
            $source->exportImagePixels(0, 0, 100, 80, 'RGB', \Imagick::PIXEL_CHAR),
        );
    }

    /**
     * ImageMagick writes its virtual canvas into a PNG it cropped, and reads
     * it back as page geometry. No viewer shows it: the image is its pixels.
     * The crop used to be shifted by that offset as well; the page is dropped
     * and the rendition is the one of the same PNG without it.
     */
    public function aPngsVirtualCanvasIsNotPartOfTheImage(): void
    {
        $this->requireExtension();

        $plain = new \Imagick();
        $plain->newPseudoImage(60, 40, 'gradient:red-blue');
        $plain->setImageFormat('PNG');
        $shifted = clone $plain;
        $shifted->setImagePage(100, 80, 10, 20);

        $read = new \Imagick();
        $read->readImageBlob($shifted->getImageBlob());
        Assert::same($read->getImagePage(), ['width' => 100, 'height' => 80, 'x' => 10, 'y' => 20]);

        $render = static fn(string $png): array => Pixels::of((string) (new ImagickImageProcessor(new Psr17Factory()))->process(
            (new Psr17Factory())->createStream($png),
            'image/png',
            new Preset(name: 'thumb', format: Format::Png, width: 30),
        )->stream);

        $rendition = $render($shifted->getImageBlob());
        Assert::same([$rendition['width'], $rendition['height']], [30, 20]);
        Assert::same($rendition, $render($plain->getImageBlob()));
    }

    private function requireWebp(): void
    {
        if (\Imagick::queryFormats('WEBP') === []) {
            throw new SkipTest('this ImageMagick has no WebP coder');
        }
    }

    /**
     * An animated WebP whose first frame is red and the others blue.
     */
    private function animatedWebp(int $frames, int $width, int $height): string
    {
        $animation = new \Imagick();
        for ($i = 0; $i < $frames; $i++) {
            $animation->newImage($width, $height, new \ImagickPixel($i === 0 ? 'red' : 'blue'), 'WEBP');
        }
        $animation->setFormat('WEBP');

        return $animation->getImagesBlob();
    }

    private function requireExtension(): void
    {
        if (!\extension_loaded('imagick')) {
            throw new SkipTest('ext-imagick is not loaded');
        }
    }

    /**
     * @return array{int, int, int}
     */
    private function rgb(string $name): array
    {
        return match ($name) {
            'red' => [255, 0, 0],
            'green' => [0, 128, 0],
            'blue' => [0, 0, 255],
            'yellow' => [255, 255, 0],
        };
    }

    /**
     * A JPEG carrying an EXIF orientation tag, quality 100 so flat areas
     * survive the round-trip exactly. The tag is injected as a hand-built
     * APP1 segment: this imagick build writes no EXIF profile of its own,
     * and the fixture must not depend on how the extension was compiled.
     */
    private function orientedJpegSource(int $width, int $height, int $orientation): \Psr\Http\Message\StreamInterface
    {
        $image = new \Imagick();
        $image->newImage($width, $height, new \ImagickPixel('orange'), 'JPEG');
        $image->setImageCompressionQuality(100);

        return (new Psr17Factory())->createStream(
            $this->withExifOrientation($image->getImageBlob(), $orientation),
        );
    }

    /**
     * Top-left red, top-right blue, bottom-left green, bottom-right yellow —
     * every orientation maps a distinct quadrant onto the top-left corner.
     */
    private function quadrantJpegSource(int $width, int $height, int $orientation): \Psr\Http\Message\StreamInterface
    {
        $image = new \Imagick();
        $image->newImage($width, $height, new \ImagickPixel('red'), 'JPEG');

        $draw = new \ImagickDraw();
        $draw->setFillColor(new \ImagickPixel('rgb(0,0,255)'));
        $draw->rectangle((int) ($width / 2), 0, $width - 1, (int) ($height / 2) - 1);
        $draw->setFillColor(new \ImagickPixel('rgb(0,128,0)'));
        $draw->rectangle(0, (int) ($height / 2), (int) ($width / 2) - 1, $height - 1);
        $draw->setFillColor(new \ImagickPixel('rgb(255,255,0)'));
        $draw->rectangle((int) ($width / 2), (int) ($height / 2), $width - 1, $height - 1);
        $image->drawImage($draw);

        $image->setImageCompressionQuality(100);

        return (new Psr17Factory())->createStream(
            $this->withExifOrientation($image->getImageBlob(), $orientation),
        );
    }

    /**
     * A minimal big-endian EXIF APP1 segment carrying only Orientation,
     * spliced in right after the SOI marker.
     *
     * @param non-empty-string $blob
     *
     * @return non-empty-string
     */
    private function withExifOrientation(string $blob, int $orientation): string
    {
        $entry = \pack('n', 0x0112) . \pack('n', 3) . \pack('N', 1) . \pack('n', $orientation) . "\x00\x00";
        $ifd = \pack('n', 1) . $entry . \pack('N', 0);
        $payload = "Exif\x00\x00" . "MM\x00\x2A" . \pack('N', 8) . $ifd;
        $app1 = "\xFF\xE1" . \pack('n', \strlen($payload) + 2) . $payload;

        return substr($blob, 0, 2) . $app1 . substr($blob, 2);
    }

    /**
     * Four equal vertical bands: red | blue | green | yellow.
     */
    private function bandPngSource(int $width, int $height): \Psr\Http\Message\StreamInterface
    {
        $image = new \Imagick();
        $image->newImage($width, $height, new \ImagickPixel('red'), 'PNG');

        $draw = new \ImagickDraw();
        $band = (int) ($width / 4);
        $draw->setFillColor(new \ImagickPixel('rgb(0,0,255)'));
        $draw->rectangle($band, 0, 2 * $band - 1, $height - 1);
        $draw->setFillColor(new \ImagickPixel('rgb(0,128,0)'));
        $draw->rectangle(2 * $band, 0, 3 * $band - 1, $height - 1);
        $draw->setFillColor(new \ImagickPixel('rgb(255,255,0)'));
        $draw->rectangle(3 * $band, 0, $width - 1, $height - 1);
        $image->drawImage($draw);

        return (new Psr17Factory())->createStream($image->getImageBlob());
    }

    /**
     * A gradient, so the PNG is truecolor: ImageMagick 6 reports a pixel
     * cache refused while reading a *palette* image without the cache error
     * code, and the budget tests would then depend on the ImageMagick major.
     */
    private function truecolorPngSource(int $width, int $height): \Psr\Http\Message\StreamInterface
    {
        $image = new \Imagick();
        $image->newPseudoImage($width, $height, 'gradient:red-blue');
        $image->setImageFormat('PNG');

        return (new Psr17Factory())->createStream($image->getImageBlob());
    }

    private function pngSource(int $width, int $height): \Psr\Http\Message\StreamInterface
    {
        $image = new \Imagick();
        $image->newImage($width, $height, 'orange');
        $image->setImageFormat('PNG');

        return (new Psr17Factory())->createStream($image->getImageBlob());
    }
}
