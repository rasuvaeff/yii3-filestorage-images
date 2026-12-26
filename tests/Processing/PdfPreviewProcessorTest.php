<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Tests\Processing;

use Nyholm\Psr7\Factory\Psr17Factory;
use Rasuvaeff\Yii3FilestorageImages\Exception\ProcessingFailedException;
use Rasuvaeff\Yii3FilestorageImages\Exception\UnsupportedSourceException;
use Rasuvaeff\Yii3FilestorageImages\Fit;
use Rasuvaeff\Yii3FilestorageImages\Format;
use Rasuvaeff\Yii3FilestorageImages\Preset;
use Rasuvaeff\Yii3FilestorageImages\Processing\PdfPreviewProcessor;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\CroppingReference;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\ImagickLimits;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\ImagickPolicy;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\Pdf;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\Pixels;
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

    /**
     * `supports()` is asked about the whole preset, and answers for its fit
     * as well as its format: both fits the package has are implemented here.
     */
    public function bothFitsAreSupported(): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }

        $processor = $this->processor();

        Assert::true($processor->supports('application/pdf', new Preset(name: 'box', format: Format::Png, width: 10, height: 10)));
        Assert::true($processor->supports('application/pdf', new Preset(
            name: 'box',
            format: Format::Png,
            width: 10,
            height: 10,
            fit: Fit::Cover,
        )));
    }

    public function refusesOtherSources(): void
    {
        $processor = $this->processor();

        Assert::false($processor->supports('image/png', new Preset(name: 'thumb', format: Format::Webp, width: 10)));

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

    /**
     * @return iterable<string, array{Preset}>
     */
    public static function croppingPipelineProvider(): iterable
    {
        yield 'contained: the crop window is the whole page' => [
            new Preset(name: 'pdf', format: Format::Png, width: 100),
        ];
        // The page renders 416x207: a box of exactly that is the whole page…
        yield 'covering a box of the page\'s own size: still the whole page' => [
            new Preset(name: 'pdf', format: Format::Png, width: 416, height: 207, fit: Fit::Cover),
        ];
        // …and 2:1 is not: two pixel columns are trimmed.
        yield 'covering a box a hair narrower: a crop of two columns' => [
            new Preset(name: 'pdf', format: Format::Png, width: 100, height: 50, fit: Fit::Cover),
        ];
        yield 'covering a square: a real crop' => [
            new Preset(name: 'pdf', format: Format::Png, width: 50, height: 50, fit: Fit::Cover),
        ];
        yield 'flattened into a JPEG' => [
            new Preset(name: 'pdf', format: Format::Jpeg, width: 100),
        ];
    }

    /**
     * A crop whose window is the whole page only copied the page and is left
     * out. The preview is still, pixel for pixel, what the pipeline that
     * always cropped produces — and a crop to a smaller window is still made.
     */
    #[DataProvider('croppingPipelineProvider')]
    public function thePreviewIsWhatTheCroppingPipelineMade(Preset $preset): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }

        if (getenv('SKIP_PDF_RENDERS')) {
            throw new SkipTest('PDF renders under Infection are the local gate\'s job');
        }

        // A 200x100-point page under the default pixel cap renders at the
        // full 150 DPI onto a fixed media of its pinged size. Painted, not
        // blank: a blank page looks the same trimmed or squashed.
        $pdf = Pdf::painted(200, 100);
        $processed = $this->processor()->process($this->stream($pdf), 'application/pdf', $preset);
        $preview = Pixels::of((string) $processed->stream);

        Assert::same($preview, Pixels::of(CroppingReference::pdf($pdf, $preset, 150.0, '200x100')));
        Assert::same([$processed->width, $processed->height], [$preview['width'], $preview['height']]);
    }

    /**
     * The trimmed page, seen without the reference. Covering a square keeps
     * the middle half of a 2:1 page: of the red band (the left 30 %) only a
     * sliver at the left edge is left, and the blue block sits right of the
     * middle. The whole page squashed into the square would show red a third
     * of the way across and the blue block left of where it is.
     */
    public function coveringASquareKeepsTheMiddleOfThePage(): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }

        if (getenv('SKIP_PDF_RENDERS')) {
            throw new SkipTest('PDF renders under Infection are the local gate\'s job');
        }

        $trimmed = $this->render(
            Pdf::painted(200, 100),
            new Preset(name: 'pdf', format: Format::Png, width: 60, height: 60, fit: Fit::Cover),
        );
        $contained = $this->render(
            Pdf::painted(200, 100),
            new Preset(name: 'pdf', format: Format::Png, width: 120, height: 60),
        );

        Assert::same($this->rgb($trimmed, 2, 30), [255, 0, 0]);
        Assert::same($this->rgb($trimmed, 48, 45), [0, 0, 255]);
        // Column for column the square is the contained page from its 30th
        // column on — also where both are blank.
        foreach ([[2, 30], [15, 30], [48, 45], [48, 10], [38, 45]] as [$x, $y]) {
            Assert::same(
                $trimmed->getImagePixelColor($x, $y)->getColor(),
                $contained->getImagePixelColor($x + 30, $y)->getColor(),
                "column {$x}, row {$y}",
            );
        }
        // Blank where a squashed page would be red, and where it would be blue.
        Assert::false($this->rgb($trimmed, 15, 30) === [255, 0, 0]);
        Assert::false($this->rgb($trimmed, 38, 45) === [0, 0, 255]);
    }

    /**
     * @return array{int, int, int}
     */
    private function rgb(\Imagick $image, int $x, int $y): array
    {
        $colour = $image->getImagePixelColor($x, $y)->getColor();

        return [$colour['r'], $colour['g'], $colour['b']];
    }

    private function render(string $pdf, Preset $preset): \Imagick
    {
        $image = new \Imagick();
        $image->readImageBlob((string) $this->processor()->process($this->stream($pdf), 'application/pdf', $preset)->stream);

        return $image;
    }

    /**
     * Cropping the rendered page to itself held two copies of it. Without
     * that crop a budget of 1.9 pages is enough: the read alone needs up to
     * 1.75 (ImageMagick 7 re-allocates the page when ghostscript's raster
     * turns out to carry alpha), the crop needed 2.
     */
    public function aWholePagePreviewKeepsNoSecondCopy(): void
    {
        if (!$this->available()) {
            throw new SkipTest('the imagick PDF delegate is not available');
        }

        if (getenv('SKIP_PDF_RENDERS')) {
            throw new SkipTest('PDF renders under Infection are the local gate\'s job');
        }

        $pdf = Pdf::page(200, 100);
        $page = $this->pageMemory($pdf, 150.0, '200x100');
        // The budget is ImageMagick's total for the process: what an earlier
        // test still holds is added, so only this page is measured.
        $budget = \Imagick::getResource(\Imagick::RESOURCETYPE_MEMORY) + intdiv($page * 19, 10);

        $outcome = ImagickLimits::with(
            [\Imagick::RESOURCETYPE_DISK => 0],
            function () use ($pdf, $budget): string {
                try {
                    (new PdfPreviewProcessor(new Psr17Factory(), maxMemoryBytes: max(0, $budget)))->process(
                        $this->stream($pdf),
                        'application/pdf',
                        new Preset(name: 'pdf-thumb', format: Format::Webp, width: 100),
                    );
                } catch (UnsupportedSourceException $e) {
                    return $e->getMessage();
                }

                return 'processed';
            },
        );

        Assert::true($page > 0);
        Assert::same($outcome, 'processed');
    }

    /**
     * The pixel memory ImageMagick holds for the rendered first page, by its
     * own accounting.
     */
    private function pageMemory(string $pdf, float $dpi, string $fitPage): int
    {
        $spool = (string) tempnam(sys_get_temp_dir(), 'page-memory');
        file_put_contents($spool, $pdf);

        try {
            $held = \Imagick::getResource(\Imagick::RESOURCETYPE_MEMORY);
            $image = new \Imagick();
            $image->setResolution($dpi, $dpi);
            $image->setOption('pdf:fit-page', $fitPage);
            $image->readImage($spool . '[0]');
            $page = \Imagick::getResource(\Imagick::RESOURCETYPE_MEMORY) - $held;
            $image->clear();

            return $page;
        } finally {
            @unlink($spool);
        }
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
