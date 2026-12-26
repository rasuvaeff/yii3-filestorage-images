<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Processing;

use Imagick;
use ImagickException;

/**
 * Crops a frame to the window the geometry chose — unless the window is the
 * whole frame.
 *
 * ImageMagick's crop always allocates a new image and copies the window into
 * it, also when the window is everything: `contain`, and `cover` into a box
 * of the frame's own proportions, "cropped" the frame to itself and held two
 * copies of it meanwhile. That copy was the pipeline's peak (measured: 641 MB
 * after reading a 39.7 MP PNG, 1246 MB during the crop) and changed nothing —
 * the same size, the same pixels.
 *
 * It is a copy only for a frame at the origin of its page. ImageMagick crops
 * in page coordinates, so for a frame placed off the origin the same geometry
 * trims the frame by its offset (60x40 at +10+20 comes out 50x20) — there the
 * crop is not a no-op and is made. The processors no longer bring such a
 * frame here: a GIF frame is placed on its logical screen and any other page
 * geometry is dropped before the crop. The check stays for a caller that has
 * not done so.
 *
 * @internal
 */
final readonly class ImagickCrop
{
    /**
     * @throws ImagickException
     */
    public static function toWindow(Imagick $image, TargetSize $target): void
    {
        // The window lies inside the frame, so one of the frame's own size
        // starts at its corner: the two sizes say it all.
        if ($target->sourceWidth === $image->getImageWidth()
            && $target->sourceHeight === $image->getImageHeight()
            && self::isAtPageOrigin($image)
        ) {
            return;
        }

        $image->cropImage($target->sourceWidth, $target->sourceHeight, $target->sourceX, $target->sourceY);
    }

    /**
     * @throws ImagickException
     */
    private static function isAtPageOrigin(Imagick $image): bool
    {
        $page = $image->getImagePage();

        return $page['x'] === 0 && $page['y'] === 0;
    }
}
