<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Tests\Support;

use Rasuvaeff\Yii3FilestorageImages\Preset;
use Rasuvaeff\Yii3FilestorageImages\Processing\TargetSize;

/**
 * The Imagick pipeline as it was while it cropped every frame, whole or not —
 * the specification a skipped crop is checked against. Deliberately a copy,
 * not a call into `src`: it has to keep cropping when the processors stop.
 *
 * @internal
 */
final class CroppingReference
{
    private const array CODERS = [
        'image/jpeg' => 'JPEG',
        'image/png' => 'PNG',
        'image/webp' => 'WEBP',
        'image/gif' => 'GIF',
        'image/avif' => 'AVIF',
    ];

    /**
     * @return string The encoded rendition of the source's first frame.
     */
    public static function raster(string $bytes, string $mediaType, Preset $preset): string
    {
        $image = new \Imagick();
        $image->setFilename(self::CODERS[$mediaType] . ':source[0]');
        $image->readImageBlob($bytes);
        $image->setFilename('');
        // A GIF frame goes onto its logical screen, and whatever page is left
        // is dropped — as in `src`: the reference differs from it in the crop
        // alone.
        $page = $image->getImagePage();
        if ($mediaType === 'image/gif'
            && $page['width'] > 0
            && $page['height'] > 0
            && [$image->getImageWidth(), $image->getImageHeight()] !== [$page['width'], $page['height']]
        ) {
            $image->setImageBackgroundColor('transparent');
            $image->extentImage($page['width'], $page['height'], -$page['x'], -$page['y']);
        }
        $image->setImagePage(0, 0, 0, 0);
        self::orient($image);

        return self::finish($image, $preset);
    }

    /**
     * @param string $fitPage The page geometry in points, `<width>x<height>`.
     *
     * @return string The encoded rendition of the document's first page.
     */
    public static function pdf(string $bytes, Preset $preset, float $dpi, string $fitPage): string
    {
        $spool = (string) tempnam(sys_get_temp_dir(), 'reference-pdf');
        file_put_contents($spool, $bytes);

        try {
            $image = new \Imagick();
            $image->setResolution($dpi, $dpi);
            $image->setOption('pdf:fit-page', $fitPage);
            $image->readImage($spool . '[0]');

            return self::finish($image, $preset);
        } finally {
            @unlink($spool);
        }
    }

    private static function finish(\Imagick $image, Preset $preset): string
    {
        $target = TargetSize::calculate(
            max(1, $image->getImageWidth()),
            max(1, $image->getImageHeight()),
            $preset,
        );

        // The step under test: always made, whatever the window.
        $image->cropImage($target->sourceWidth, $target->sourceHeight, $target->sourceX, $target->sourceY);
        $image->setImagePage(0, 0, 0, 0);
        $image->resizeImage($target->width, $target->height, \Imagick::FILTER_LANCZOS, 1.0);

        if (!$preset->format->supportsAlpha()) {
            $image->setImageBackgroundColor('white');
            $image->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
        }

        $image->stripImage();
        $image->setImageFormat(self::CODERS[$preset->format->mediaType()]);
        $image->setImageCompressionQuality($preset->quality);

        $blob = $image->getImageBlob();
        $image->clear();

        return $blob;
    }

    private static function orient(\Imagick $image): void
    {
        $orientation = $image->getImageOrientation();

        match ($orientation) {
            \Imagick::ORIENTATION_TOPRIGHT => $image->flopImage(),
            \Imagick::ORIENTATION_BOTTOMRIGHT => $image->rotateImage('#000', 180.0),
            \Imagick::ORIENTATION_BOTTOMLEFT => [$image->flopImage(), $image->rotateImage('#000', 180.0)],
            \Imagick::ORIENTATION_LEFTTOP => [$image->flopImage(), $image->rotateImage('#000', -90.0)],
            \Imagick::ORIENTATION_RIGHTTOP => $image->rotateImage('#000', 90.0),
            \Imagick::ORIENTATION_RIGHTBOTTOM => [$image->flopImage(), $image->rotateImage('#000', 90.0)],
            \Imagick::ORIENTATION_LEFTBOTTOM => $image->rotateImage('#000', -90.0),
            default => null,
        };

        if ($orientation !== \Imagick::ORIENTATION_UNDEFINED) {
            $image->setImageOrientation(\Imagick::ORIENTATION_TOPLEFT);
        }
    }
}
