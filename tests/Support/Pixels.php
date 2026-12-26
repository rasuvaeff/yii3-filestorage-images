<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Tests\Support;

/**
 * What an image *is* once decoded — its size, its page geometry, how many
 * frames it has and every pixel at 16 bits a channel — so two renditions are
 * compared by what a viewer gets, not by how an encoder happened to pack it.
 *
 * @internal
 */
final class Pixels
{
    /**
     * @return array{frames: int, width: int, height: int, page: array{width: int, height: int, x: int, y: int}, pixels: string}
     */
    public static function of(string $blob): array
    {
        $image = new \Imagick();
        $image->readImageBlob($blob);

        try {
            return ['frames' => $image->getNumberImages()] + self::ofImage($image);
        } finally {
            $image->clear();
        }
    }

    /**
     * @return array{width: int, height: int, page: array{width: int, height: int, x: int, y: int}, pixels: string}
     */
    public static function ofImage(\Imagick $image): array
    {
        $width = $image->getImageWidth();
        $height = $image->getImageHeight();

        return [
            'width' => $width,
            'height' => $height,
            'page' => $image->getImagePage(),
            'pixels' => hash(
                'sha256',
                pack('S*', ...$image->exportImagePixels(0, 0, $width, $height, 'RGBA', \Imagick::PIXEL_SHORT)),
            ),
        ];
    }
}
