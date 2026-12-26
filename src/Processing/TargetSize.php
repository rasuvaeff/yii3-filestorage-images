<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Processing;

use Rasuvaeff\Yii3FilestorageImages\Fit;
use Rasuvaeff\Yii3FilestorageImages\Preset;

/**
 * The resize geometry, computed once and shared by every processor.
 *
 * GD and Imagick disagree about almost everything except arithmetic, so the
 * arithmetic lives here: the same preset applied to the same source dimensions
 * produces the same output dimensions and the same crop window whichever
 * extension happens to be loaded. This is also the one piece of the pipeline
 * that is a pure function, which is where the property tests go.
 *
 * @api
 */
final readonly class TargetSize
{
    /**
     * The fits this geometry computes. A list of what is implemented, so a
     * case added to {@see Fit} later is not one of them until it is written.
     */
    private const array FITS = [Fit::Contain, Fit::Cover];

    /**
     * @param int<1, max> $width Output canvas width.
     * @param int<1, max> $height Output canvas height.
     * @param int<0, max> $sourceX Crop window origin in source pixels.
     * @param int<0, max> $sourceY
     * @param int<1, max> $sourceWidth Crop window size in source pixels.
     * @param int<1, max> $sourceHeight
     */
    private function __construct(
        public int $width,
        public int $height,
        public int $sourceX,
        public int $sourceY,
        public int $sourceWidth,
        public int $sourceHeight,
    ) {}

    /**
     * Whether {@see calculate()} implements the fit — what the built-in
     * processors answer `supports()` by.
     */
    public static function handles(Fit $fit): bool
    {
        return \in_array($fit, self::FITS, strict: true);
    }

    /**
     * No fallback: a fit this does not implement is an error, never the
     * geometry of another one (it used to be `contain` for anything that was
     * not `cover`).
     *
     * @param int<1, max> $sourceWidth
     * @param int<1, max> $sourceHeight
     */
    public static function calculate(int $sourceWidth, int $sourceHeight, Preset $preset): self
    {
        return match ($preset->fit) {
            Fit::Cover => self::cover($sourceWidth, $sourceHeight, $preset),
            Fit::Contain => self::contain($sourceWidth, $sourceHeight, $preset),
        };
    }

    /**
     * @param int<1, max> $sourceWidth
     * @param int<1, max> $sourceHeight
     */
    private static function contain(int $sourceWidth, int $sourceHeight, Preset $preset): self
    {
        // A missing side means "unconstrained", which for a minimum is the
        // same as "never the limiting factor".
        $scale = min(
            $preset->width === null ? INF : (float) $preset->width / (float) $sourceWidth,
            $preset->height === null ? INF : (float) $preset->height / (float) $sourceHeight,
        );
        if (!$preset->upscale) {
            $scale = min($scale, 1.0);
        }

        // MAX_DIMENSION is a memory grant, and the preset's own sides
        // already respect it — but contain can compute the *other* side
        // above it (a one-sided upscale preset, or a source wider than the
        // cap passing through at scale 1). No canvas the processors are
        // handed may exceed the grant, so the whole box shrinks to fit.
        $width = (float) $sourceWidth * $scale;
        $height = (float) $sourceHeight * $scale;
        $largest = max($width, $height);
        if ($largest > Preset::MAX_DIMENSION) {
            $shrink = (float) Preset::MAX_DIMENSION / $largest;
            $width *= $shrink;
            $height *= $shrink;
        }

        return new self(
            width: self::dimension($width),
            height: self::dimension($height),
            sourceX: 0,
            sourceY: 0,
            sourceWidth: $sourceWidth,
            sourceHeight: $sourceHeight,
        );
    }

    /**
     * @param int<1, max> $sourceWidth
     * @param int<1, max> $sourceHeight
     */
    private static function cover(int $sourceWidth, int $sourceHeight, Preset $preset): self
    {
        // Preset validation guarantees both sides for Fit::Cover.
        \assert($preset->width !== null && $preset->height !== null);

        // The crop window is the largest box-proportioned rectangle the
        // source has, centered — whichever source side is relatively longer
        // than the box gets trimmed.
        $cropWidth = min(
            $sourceWidth,
            self::dimension((float) $sourceHeight * (float) $preset->width / (float) $preset->height),
        );
        $cropHeight = min(
            $sourceHeight,
            self::dimension((float) $sourceWidth * (float) $preset->height / (float) $preset->width),
        );

        // Filling the box means enlarging whenever the window is smaller than
        // the box. Refusing to enlarge means the output *is* the window: a
        // box-proportioned image at the source's own scale. Blowing pixels up
        // to keep a promise about canvas size would be the worse lie.
        $mayFill = $preset->upscale || ($cropWidth >= $preset->width && $cropHeight >= $preset->height);

        return new self(
            width: $mayFill ? $preset->width : min($preset->width, $cropWidth),
            height: $mayFill ? $preset->height : min($preset->height, $cropHeight),
            sourceX: max(0, intdiv($sourceWidth - $cropWidth, 2)),
            sourceY: max(0, intdiv($sourceHeight - $cropHeight, 2)),
            sourceWidth: $cropWidth,
            sourceHeight: $cropHeight,
        );
    }

    /**
     * @return int<1, max> Rounded, and never rounded down to nothing: a
     *         1×10000 source scaled into a small box still has to be an image.
     */
    private static function dimension(float $value): int
    {
        return max(1, (int) round($value));
    }
}
