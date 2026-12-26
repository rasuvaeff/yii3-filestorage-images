<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Tests\Processing;

use Nyholm\Psr7\Factory\Psr17Factory;
use Rasuvaeff\Yii3FilestorageImages\Exception\ProcessingFailedException;
use Rasuvaeff\Yii3FilestorageImages\Exception\UnsupportedSourceException;
use Rasuvaeff\Yii3FilestorageImages\Format;
use Rasuvaeff\Yii3FilestorageImages\Preset;
use Rasuvaeff\Yii3FilestorageImages\Processing\PdfPreviewProcessor;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\ImagickLimits;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\ImagickPolicy;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\Pdf;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(PdfPreviewProcessor::class)]
final class PdfPreviewProcessorTest
{
    public function rendersTheFirstPageIntoThePresetBox(): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }

        if (getenv('SKIP_PDF_RENDERS')) {
            // CI's mutation job (Ubuntu ImageMagick6) loses the whole Testo
            // suite to a SIGTERM the first time a ghostscript render runs
            // under Infection; Alpine/ImageMagick7 — the local `make
            // mutation` gate — runs the full suite with renders. The direct
            // coverage step on CI executes every render test on every push.
            throw new SkipTest('PDF renders under Infection are the local gate\'s job');
        }

        $processed = $this->processor()->process(
            $this->stream(Pdf::page(200, 100)),
            'application/pdf',
            new Preset(name: 'pdf-thumb', format: Format::Webp, width: 100),
        );

        // Contain fit of a 200x100 page into a 100-wide box: 100x50.
        Assert::same([$processed->width, $processed->height], [100, 50]);
        // The ENCODED blob carries the same geometry — a resize the in-memory
        // report does not know about is a lie the decoder would expose.
        $bytes = (string) $processed->stream;
        $encoded = \getimagesizefromstring($bytes);
        Assert::same([$encoded[0] ?? null, $encoded[1] ?? null], [100, 50]);
        Assert::same($encoded['mime'] ?? null, 'image/webp');
    }

    public function refusesOtherSources(): void
    {
        $processor = $this->processor();

        Assert::false($processor->supports('image/png', Format::Webp));

        Expect::exception(UnsupportedSourceException::class)->withMessageContaining('cannot process');

        $processor->process($this->stream('not a pdf at all'), 'image/png', new Preset(
            name: 'x',
            format: Format::Webp,
            width: 100,
        ));
    }

    /**
     * A page whose 72-DPI geometry is already over the pixel cap is refused
     * before a single render pixel is allocated.
     */
    public function anOversizedPageIsRefusedBeforeRendering(): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }

        if (getenv('SKIP_PDF_RENDERS')) {
            // CI's mutation job (Ubuntu ImageMagick6) loses the whole Testo
            // suite to a SIGTERM the first time a ghostscript render runs
            // under Infection; Alpine/ImageMagick7 — the local `make
            // mutation` gate — runs the full suite with renders. The direct
            // coverage step on CI executes every render test on every push.
            throw new SkipTest('PDF renders under Infection are the local gate\'s job');
        }

        $processor = new PdfPreviewProcessor(new Psr17Factory(), maxSourceBytes: 1_048_576, maxSourcePixels: 100_000);

        // Unsupported — the same verdict the raster guards give, so warm
        // counts it a skip rather than a broken rendition.
        Expect::exception(UnsupportedSourceException::class)->withMessageContaining('pixel cap');

        $processor->process($this->stream(Pdf::page(1000, 2000)), 'application/pdf', new Preset(
            name: 'x',
            format: Format::Webp,
            width: 100,
        ));
    }

    /** Only the first page matters — a smaller second page must not leak in. */
    public function aTwoPageDocumentUsesTheFirstPage(): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }

        if (getenv('SKIP_PDF_RENDERS')) {
            // CI's mutation job (Ubuntu ImageMagick6) loses the whole Testo
            // suite to a SIGTERM the first time a ghostscript render runs
            // under Infection; Alpine/ImageMagick7 — the local `make
            // mutation` gate — runs the full suite with renders. The direct
            // coverage step on CI executes every render test on every push.
            throw new SkipTest('PDF renders under Infection are the local gate\'s job');
        }

        $processed = $this->processor()->process(
            $this->stream(Pdf::twoPages(200, 100)),
            'application/pdf',
            new Preset(name: 'x', format: Format::Png, width: 1000, upscale: false),
        );

        // 200x100 points at the default 150 DPI is ~416x208, upscaled to
        // nothing: the raster is the output.
        Assert::true($processed->width > 400 && $processed->width < 430, "first page not used alone: {$processed->width}");
        Assert::true($processed->height > 200 && $processed->height < 215, "first page not used alone: {$processed->height}");
    }

    /**
     * Review 1.0 #13 asked whether the DPI comes from the last page instead
     * of the rendered one. Measured: ImageMagick's PDF coder takes the page
     * box from a scan of the whole file before ghostscript runs, so even a
     * ping of `[0]` reports the largest direct box — 2000x2000 here, for a
     * 200x100 first page. Pinned so the conservative reading is a decision,
     * not an accident: one oversized page refuses the document's preview.
     * (Boxes the scan cannot see at all are pass 2 N1, bounded by
     * `pdf:fit-page` — see `aPageThePingMisreadsStillRendersUnderTheCap`.)
     */
    public function theRenderGeometryIsTheLargestPageBoxInTheDocument(): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }
        if (getenv('SKIP_PDF_RENDERS')) {
            throw new SkipTest('PDF renders under Infection are the local gate\'s job');
        }
        if (getenv('INFECTION')) {
            throw new SkipTest('a crashing gs aborts the Infection process group');
        }

        Expect::exception(UnsupportedSourceException::class)->withMessageContaining('2000x2000 points');

        (new PdfPreviewProcessor(new Psr17Factory(), maxSourcePixels: 1_000_000))->process(
            $this->stream(Pdf::twoPages(200, 100, secondWidth: 2000, secondHeight: 2000)),
            'application/pdf',
            new Preset(name: 'x', format: Format::Png, width: 1000, upscale: false),
        );
    }

    /**
     * Review 1.0 #13: an ImageMagick `policy.xml` that forbids the PDF coder
     * (Debian's default) is invisible to `supports()`. The refusal is a
     * verdict about this installation, not about the file, so it surfaces as
     * `UnsupportedSourceException` — `filestorage:warm` counts a skip, not a
     * broken rendition. Run in a child process: the policy is read once, at
     * ImageMagick's start-up.
     */
    public function aPolicyThatForbidsPdfIsAnUnsupportedSource(): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }
        if (getenv('SKIP_PDF_RENDERS')) {
            throw new SkipTest('PDF renders under Infection are the local gate\'s job');
        }
        if (getenv('INFECTION')) {
            throw new SkipTest('a crashing gs aborts the Infection process group');
        }

        Assert::same(
            ImagickPolicy::run(
                'PDF',
                'new ' . PdfPreviewProcessor::class . '(new ' . Psr17Factory::class . '())',
                'application/pdf',
                Pdf::page(),
            ),
            UnsupportedSourceException::class,
        );
    }

    /** One zero side is as empty as two — the message names the page, not the crash. */
    public function aPageWithOneZeroSideIsRefusedAsEmpty(): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }

        if (getenv('SKIP_PDF_RENDERS')) {
            // CI's mutation job (Ubuntu ImageMagick6) loses the whole Testo
            // suite to a SIGTERM the first time a ghostscript render runs
            // under Infection; Alpine/ImageMagick7 — the local `make
            // mutation` gate — runs the full suite with renders. The direct
            // coverage step on CI executes every render test on every push.
            throw new SkipTest('PDF renders under Infection are the local gate\'s job');
        }
        if (getenv('INFECTION')) {
            // A ghostscript fatal abort sends SIGTERM to its process group,
            // which under Infection's initial run takes the whole Testo
            // suite down with exit 143. The guard these tests prove runs in
            // every other context; Infection's initial pass skips the crash.
            throw new SkipTest('a crashing gs aborts the Infection process group');
        }


        // Ghostscript refuses a zero MediaBox side itself (as a geometry
        // error); whatever of the two fires, it is a processing error.
        Expect::exception(ProcessingFailedException::class);

        $this->processor()->process(
            $this->stream(Pdf::page(0, 100)),
            'application/pdf',
            new Preset(name: 'x', format: Format::Webp, width: 100),
        );
    }

    /** The cap boundary is inclusive: a page exactly at it renders. */
    public function aPageExactlyAtTheCapRenders(): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }

        if (getenv('SKIP_PDF_RENDERS')) {
            // CI's mutation job (Ubuntu ImageMagick6) loses the whole Testo
            // suite to a SIGTERM the first time a ghostscript render runs
            // under Infection; Alpine/ImageMagick7 — the local `make
            // mutation` gate — runs the full suite with renders. The direct
            // coverage step on CI executes every render test on every push.
            throw new SkipTest('PDF renders under Infection are the local gate\'s job');
        }

        // Baseline 200x100 = 20,000 px; the cap exactly that holds the render
        // to the 72-DPI baseline (sqrt(1) = 1).
        $processor = new PdfPreviewProcessor(new Psr17Factory(), maxSourceBytes: 1_048_576, maxSourcePixels: 20_000);

        $processed = $processor->process(
            $this->stream(Pdf::page(200, 100)),
            'application/pdf',
            new Preset(name: 'x', format: Format::Png, width: 1000, upscale: false),
        );

        Assert::true($processed->width > 190 && $processed->width < 215, "cap boundary did not render: {$processed->width}");
    }

    /** A zero cap means no cap — the full 150 DPI, not a refusal. */
    public function aZeroPixelCapRendersAtTheFullDpi(): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }

        if (getenv('SKIP_PDF_RENDERS')) {
            // CI's mutation job (Ubuntu ImageMagick6) loses the whole Testo
            // suite to a SIGTERM the first time a ghostscript render runs
            // under Infection; Alpine/ImageMagick7 — the local `make
            // mutation` gate — runs the full suite with renders. The direct
            // coverage step on CI executes every render test on every push.
            throw new SkipTest('PDF renders under Infection are the local gate\'s job');
        }

        $processor = new PdfPreviewProcessor(new Psr17Factory(), maxSourceBytes: 1_048_576, maxSourcePixels: 0);

        $processed = $processor->process(
            $this->stream(Pdf::page(200, 100)),
            'application/pdf',
            new Preset(name: 'x', format: Format::Png, width: 1000, upscale: false),
        );

        Assert::true($processed->width > 400, "zero cap did not render at the full DPI: {$processed->width}");
    }

    /** A page of zero points is not a renderable page. */
    public function anEmptyPageIsRefused(): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }

        if (getenv('SKIP_PDF_RENDERS')) {
            // CI's mutation job (Ubuntu ImageMagick6) loses the whole Testo
            // suite to a SIGTERM the first time a ghostscript render runs
            // under Infection; Alpine/ImageMagick7 — the local `make
            // mutation` gate — runs the full suite with renders. The direct
            // coverage step on CI executes every render test on every push.
            throw new SkipTest('PDF renders under Infection are the local gate\'s job');
        }

        Expect::exception(ProcessingFailedException::class);

        $this->processor()->process(
            $this->stream(Pdf::page(0, 0)),
            'application/pdf',
            new Preset(name: 'x', format: Format::Webp, width: 100),
        );
    }

    /**
     * The render DPI is chosen from the page geometry and the pixel cap: a
     * tight cap renders a small page at ~72 DPI (not the 150 default), which
     * an upscale-refusing preset exposes as the output's own size.
     */
    public function theRenderDpiFollowsThePixelCap(): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }

        if (getenv('SKIP_PDF_RENDERS')) {
            // CI's mutation job (Ubuntu ImageMagick6) loses the whole Testo
            // suite to a SIGTERM the first time a ghostscript render runs
            // under Infection; Alpine/ImageMagick7 — the local `make
            // mutation` gate — runs the full suite with renders. The direct
            // coverage step on CI executes every render test on every push.
            throw new SkipTest('PDF renders under Infection are the local gate\'s job');
        }

        // Page 200x100 pt = 20,000 px at the 72-DPI baseline; the cap just
        // above it holds the render to ~72-90 DPI, so the raster is roughly
        // the page's own point size.
        $processor = new PdfPreviewProcessor(new Psr17Factory(), maxSourceBytes: 1_048_576, maxSourcePixels: 25_000);

        $processed = $processor->process(
            $this->stream(Pdf::page(200, 100)),
            'application/pdf',
            new Preset(name: 'dpi', format: Format::Png, width: 1000, upscale: false),
        );

        // 72 * sqrt(25000/20000) = 80 DPI -> raster ~222x111; contain into a
        // 1000-wide box refuses to upscale, so the raster IS the output.
        Assert::true($processed->width > 210 && $processed->width < 240, "render DPI did not follow the cap: {$processed->width}");
        Assert::true($processed->height > 105 && $processed->height < 120, "render DPI did not follow the cap: {$processed->height}");
    }

    /**
     * Review 1.0 pass 2, N1: the pinged geometry is not the page ghostscript
     * renders. An indirect `/MediaBox` pings as letter size (611x791) while
     * the referenced box is 2000x2000 points; the render must still stay
     * under the pixel cap. The preset refuses to upscale, so the output is
     * the raster itself.
     */
    #[DataProvider('pagesThePingMisreads')]
    public function aPageThePingMisreadsStillRendersUnderTheCap(string $pdf): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }
        if (getenv('SKIP_PDF_RENDERS')) {
            throw new SkipTest('PDF renders under Infection are the local gate\'s job');
        }

        $processed = (new PdfPreviewProcessor(new Psr17Factory(), maxSourcePixels: 1_000_000))->process(
            $this->stream($pdf),
            'application/pdf',
            new Preset(name: 'x', format: Format::Png, width: 10_000, upscale: false),
        );

        Assert::true(
            $processed->width * $processed->height <= 1_000_000,
            "the render escaped the pixel cap: {$processed->width}x{$processed->height}",
        );
    }

    public static function pagesThePingMisreads(): iterable
    {
        yield 'indirect MediaBox' => [Pdf::indirectMediaBox(2000, 2000)];
        yield 'UserUnit' => [Pdf::userUnit(300, 300, 4)];
    }

    /** Garbage that carries the PDF media type fails as a processing error, not a crash. */
    public function garbageFailsAsAProcessingError(): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }

        if (getenv('SKIP_PDF_RENDERS')) {
            // CI's mutation job (Ubuntu ImageMagick6) loses the whole Testo
            // suite to a SIGTERM the first time a ghostscript render runs
            // under Infection; Alpine/ImageMagick7 — the local `make
            // mutation` gate — runs the full suite with renders. The direct
            // coverage step on CI executes every render test on every push.
            throw new SkipTest('PDF renders under Infection are the local gate\'s job');
        }
        if (getenv('INFECTION')) {
            // A ghostscript fatal abort sends SIGTERM to its process group,
            // which under Infection's initial run takes the whole Testo
            // suite down with exit 143. The guard these tests prove runs in
            // every other context; Infection's initial pass skips the crash.
            throw new SkipTest('a crashing gs aborts the Infection process group');
        }


        Expect::exception(ProcessingFailedException::class);

        $this->processor()->process(
            $this->stream('%PDF-1.4 and then nothing parseable'),
            'application/pdf',
            new Preset(name: 'x', format: Format::Webp, width: 100),
        );
    }

    /**
     * Review 1.0, observation B1: a 449-byte PDF with a 6000-point page,
     * inside the pixel cap, took 1.2 GB of ImageMagick's own memory. The
     * rendered page is under the same budget as a raster source: over it, it
     * is refused as a source over a guard.
     */
    public function aPageOverTheMemoryBudgetIsRefused(): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }

        if (getenv('SKIP_PDF_RENDERS')) {
            throw new SkipTest('PDF renders under Infection are the local gate\'s job');
        }

        $thrown = ImagickLimits::with(
            [\Imagick::RESOURCETYPE_DISK => 0],
            function (): ?\Throwable {
                try {
                    (new PdfPreviewProcessor(new Psr17Factory(), maxMemoryBytes: 4096))->process(
                        $this->stream(Pdf::page(200, 100)),
                        'application/pdf',
                        new Preset(name: 'pdf-thumb', format: Format::Webp, width: 100),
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
     * The budget is process-wide ImageMagick state: put back after a render
     * and after a refusal.
     */
    #[DataProvider('memoryBudgetProvider')]
    public function theMemoryBudgetIsPutBack(int $budget): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }

        if (getenv('SKIP_PDF_RENDERS')) {
            throw new SkipTest('PDF renders under Infection are the local gate\'s job');
        }

        $types = [\Imagick::RESOURCETYPE_MEMORY, \Imagick::RESOURCETYPE_DISK];
        $before = array_map(\Imagick::getResourceLimit(...), $types);

        try {
            (new PdfPreviewProcessor(new Psr17Factory(), maxMemoryBytes: $budget))->process(
                $this->stream(Pdf::page(200, 100)),
                'application/pdf',
                new Preset(name: 'pdf-thumb', format: Format::Webp, width: 100),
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
        yield 'a budget the page fits' => [67_108_864];
        yield 'a budget the page is over' => [4096];
    }

    private function processor(): PdfPreviewProcessor
    {
        return new PdfPreviewProcessor(new Psr17Factory());
    }

    private static ?bool $available = null;

    /**
     * A functional probe, not a registry check: a runner can carry imagick
     * with the PDF delegate listed while the ghostscript binary itself is
     * absent — `queryFormats('PDF')` is true there and every render dies on
     * `gs: not found`. Ping a real one-page PDF once and let the delegate
     * prove itself.
     */
    private function available(): bool
    {
        if (self::$available !== null) {
            return self::$available;
        }

        if (!\extension_loaded('imagick') || \Imagick::queryFormats('PDF') === []) {
            return self::$available = false;
        }

        try {
            $ping = new \Imagick();
            $ping->pingImageBlob(Pdf::page());
            $ping->clear();

            return self::$available = true;
        } catch (\Throwable) {
            return self::$available = false;
        }
    }

    private function stream(string $bytes): \Psr\Http\Message\StreamInterface
    {
        return (new Psr17Factory())->createStream($bytes);
    }
}
