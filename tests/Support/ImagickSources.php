<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Tests\Support;

/**
 * Sources with something in them: a gradient down the image and four
 * off-centre blocks across it, so a frame that was trimmed, squashed, turned
 * or mirrored differs from the right one in its pixels and not only in its
 * size. Deterministic — no random patterns.
 *
 * @internal
 */
final class ImagickSources
{
    public static function jpeg(int $width, int $height, ?int $exifOrientation = null): string
    {
        $image = self::picture($width, $height);
        $image->setImageFormat('JPEG');
        $image->setImageCompressionQuality(92);
        $blob = $image->getImageBlob();

        return $exifOrientation === null ? $blob : self::withExifOrientation($blob, $exifOrientation);
    }

    /** Truecolor with a half-transparent band — an alpha channel that matters. */
    public static function pngWithAlpha(int $width, int $height): string
    {
        $image = self::picture($width, $height);
        $image->setImageAlphaChannel(\Imagick::ALPHACHANNEL_SET);

        $draw = new \ImagickDraw();
        $draw->setFillColor(new \ImagickPixel('rgba(255,255,255,0.5)'));
        $draw->rectangle(0, intdiv($height, 3), $width - 1, intdiv($height, 2));
        $image->drawImage($draw);
        $image->setImageFormat('PNG32');

        return $image->getImageBlob();
    }

    /** Eight colours and a colour table: ImageMagick reads it with an index channel. */
    public static function palettePng(int $width, int $height): string
    {
        $image = self::picture($width, $height);
        $image->quantizeImage(8, \Imagick::COLORSPACE_SRGB, 0, false, false);
        $image->setImageFormat('PNG8');

        return $image->getImageBlob();
    }

    /**
     * An animation on a logical screen. Each frame is `[width, height, left,
     * top]`; the first is the one a rendition is made from.
     *
     * @param list<array{int, int, int, int}> $frames
     */
    public static function gif(int $screenWidth, int $screenHeight, array $frames): string
    {
        $animation = new \Imagick();
        foreach ($frames as [$width, $height, $left, $top]) {
            $frame = self::picture($width, $height);
            $frame->setImageFormat('GIF');
            $frame->setImagePage($screenWidth, $screenHeight, $left, $top);
            $animation->addImage($frame);
        }
        $animation->setFormat('GIF');

        return $animation->getImagesBlob();
    }

    /**
     * A minimal big-endian EXIF APP1 segment carrying only Orientation,
     * spliced in right after the SOI marker.
     */
    public static function withExifOrientation(string $jpeg, int $orientation): string
    {
        $entry = pack('n', 0x0112) . pack('n', 3) . pack('N', 1) . pack('n', $orientation) . "\x00\x00";
        $ifd = pack('n', 1) . $entry . pack('N', 0);
        $payload = "Exif\x00\x00" . "MM\x00\x2A" . pack('N', 8) . $ifd;

        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', \strlen($payload) + 2) . $payload . substr($jpeg, 2);
    }

    private static function picture(int $width, int $height): \Imagick
    {
        $image = new \Imagick();
        $image->newPseudoImage($width, $height, 'gradient:#102030-#f0e0d0');

        $draw = new \ImagickDraw();
        foreach ([
            ['rgb(255,0,0)', 0.05, 0.10, 0.30, 0.35],
            ['rgb(0,0,255)', 0.55, 0.05, 0.95, 0.25],
            ['rgb(0,128,0)', 0.10, 0.60, 0.40, 0.95],
            ['rgb(255,255,0)', 0.70, 0.55, 0.90, 0.80],
        ] as [$colour, $left, $top, $right, $bottom]) {
            $draw->setFillColor(new \ImagickPixel($colour));
            $draw->rectangle(
                (int) ($left * $width),
                (int) ($top * $height),
                max((int) ($left * $width), (int) ($right * $width) - 1),
                max((int) ($top * $height), (int) ($bottom * $height) - 1),
            );
        }
        $image->drawImage($draw);

        return $image;
    }
}
