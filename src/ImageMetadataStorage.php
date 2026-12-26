<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages;

use DateTimeImmutable;
use Override;
use Psr\Http\Message\StreamInterface;
use Rasuvaeff\Yii3Filestorage\Exception\InvalidConfigException;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Policy\UploadPolicy;
use Rasuvaeff\Yii3Filestorage\StorageInterface;
use Rasuvaeff\Yii3Filestorage\Upload;
use Rasuvaeff\Yii3Filestorage\Url\ProxyUrlAwareStorageInterface;
use Rasuvaeff\Yii3Filestorage\Url\ProxyUrlGeneratorInterface;

/**
 * Records image dimensions into the file's metadata at upload time.
 *
 * `File::$metadata` reserved room for exactly this (plan NG1), and the upload
 * policy already parses the image header to enforce pixel caps — then throws
 * the numbers away. This decorator keeps them: an image consumer learns
 * `width`/`height` from the row instead of decoding the object.
 *
 * Detection is the policy's own recipe: a bounded header-prefix read
 * (never a decode — `getimagesizefromstring()` ships with ext-standard and
 * parses headers only), and anything it cannot establish is simply not
 * recorded — a decorator must not make uploads fail that the policy accepted.
 *
 * It keeps the wrapped facade's proxy URL capability
 * ({@see ProxyUrlAwareStorageInterface}): {@see withProxyUrls()} hands the
 * call on, so a stack of decorators can still be pinned to a tenant.
 *
 * @api
 */
final readonly class ImageMetadataStorage implements ProxyUrlAwareStorageInterface
{
    public function __construct(
        private StorageInterface $storage,
    ) {}

    /**
     * This decorator over the wrapped facade with another proxy URL
     * generator; this instance is unchanged.
     *
     * @throws InvalidConfigException When the wrapped facade is not a
     *         {@see ProxyUrlAwareStorageInterface}: it cannot change its
     *         generator, and answering with the unpinned one would mint links
     *         for the wrong tenant — so it is refused by name instead.
     */
    #[Override]
    public function withProxyUrls(?ProxyUrlGeneratorInterface $proxyUrls): self
    {
        if (!$this->storage instanceof ProxyUrlAwareStorageInterface) {
            throw new InvalidConfigException(
                'withProxyUrls() needs the wrapped facade to implement ' . ProxyUrlAwareStorageInterface::class
                . '; ' . $this->storage::class . ' cannot change its proxy URL generator',
            );
        }

        return new self($this->storage->withProxyUrls($proxyUrls));
    }

    /**
     * @param non-empty-string|null $groupName
     * @param non-empty-string|null $storeName
     * @param array<array-key, mixed> $metadata
     */
    #[Override]
    public function add(
        Upload $upload,
        ?string $groupName = null,
        ?string $storeName = null,
        ?string $description = null,
        array $metadata = [],
    ): File {
        return $this->storage->add(
            upload: $upload,
            groupName: $groupName,
            storeName: $storeName,
            description: $description,
            metadata: [...$metadata, ...$this->dimensions($upload)],
        );
    }

    #[Override]
    public function find(string $id): ?File
    {
        return $this->storage->find($id);
    }

    #[Override]
    public function remove(string $id): bool
    {
        return $this->storage->remove($id);
    }

    #[Override]
    public function exists(File $file): bool
    {
        return $this->storage->exists($file);
    }

    #[Override]
    public function url(File $file): ?string
    {
        return $this->storage->url($file);
    }

    #[Override]
    public function temporaryUrl(File $file, DateTimeImmutable $expiresAt): ?string
    {
        return $this->storage->temporaryUrl($file, $expiresAt);
    }

    #[Override]
    public function urlFor(File $file, ?DateTimeImmutable $expiresAt = null): ?string
    {
        return $this->storage->urlFor($file, $expiresAt);
    }

    #[Override]
    public function stream(File $file): ?StreamInterface
    {
        return $this->storage->stream($file);
    }

    #[Override]
    public function content(File $file): ?string
    {
        return $this->storage->content($file);
    }

    /**
     * The header-only dimensions, or nothing. The prefix is read to the limit
     * or EOF (PSR-7 permits short reads — a single `read()` may return less
     * than asked, so the reader loops); `Upload::stream()` itself is always
     * rewound, so the storage behind reads the same bytes.
     *
     * @return array{width: int, height: int}|array<never, never>
     */
    private function dimensions(Upload $upload): array
    {
        $stream = $upload->stream();
        $header = '';
        while (strlen($header) < UploadPolicy::MAX_IMAGE_HEADER_BYTES) {
            $chunk = $stream->read(UploadPolicy::MAX_IMAGE_HEADER_BYTES - strlen($header));
            if ($chunk === '') {
                break;
            }

            $header .= $chunk;
        }

        $size = @getimagesizefromstring($header);
        // PHP documents zero width/height for formats whose size it cannot
        // determine — indeterminate is not a dimension, so it is not recorded.
        if ($size === false || $size[0] === 0 || $size[1] === 0) {
            return [];
        }

        return ['width' => $size[0], 'height' => $size[1]];
    }
}
