<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Processing;

use Psr\Http\Message\StreamInterface;
use Rasuvaeff\Yii3FilestorageImages\Exception\ProcessingFailedException;
use Rasuvaeff\Yii3FilestorageImages\Exception\UnsupportedSourceException;
use Rasuvaeff\Yii3FilestorageImages\Preset;

/**
 * Decodes a source image and encodes one preset's rendition of it.
 *
 * Transformation genuinely needs the whole image decoded, so implementations
 * buffer — the streaming guarantee the storage family makes is about storing
 * and serving, never about transforming. What bounds a transform instead is
 * the pair of guards every implementation enforces before decoding: a byte cap
 * on the source and a pixel cap read from the image header, because a 200-byte
 * PNG is allowed to claim to be 100000×100000 and the allocation happens at
 * decode time, not at read time.
 *
 * @api
 */
interface ImageProcessorInterface
{
    /**
     * Whether this processor can decode the source type and render *this
     * preset* from it *right now* — availability is a property of the runtime
     * (which extensions are loaded, what they were compiled with), so the
     * answer is asked, never assumed.
     *
     * The whole preset is asked about, not only its format: a processor
     * answers false for a fit, a format or any other option it does not
     * implement. There is no fallback to the nearest thing it can do — a
     * `cover` preset rendered as `contain` is a different image under the
     * right name, stored and served from then on. False lets a composite hand
     * the source to another processor, and with none left the facade refuses
     * it as an unsupported source. An implementation that predates a new
     * {@see \Rasuvaeff\Yii3FilestorageImages\Fit} case, or a new preset
     * option, therefore has to list what it implements rather than exclude
     * what it does not.
     *
     * @param non-empty-string $sourceMediaType Authoritative detected type,
     *        never the client hint.
     */
    public function supports(string $sourceMediaType, Preset $preset): bool;

    /**
     * @param non-empty-string $sourceMediaType
     *
     * @throws UnsupportedSourceException When {@see supports()} is false or a
     *         source guard rejects the input.
     * @throws ProcessingFailedException When the bytes do not decode or the
     *         encoder fails.
     */
    public function process(StreamInterface $source, string $sourceMediaType, Preset $preset): ProcessedImage;
}
