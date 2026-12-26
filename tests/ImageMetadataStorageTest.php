<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Tests;

use DateInterval;
use DateTimeImmutable;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3Filestorage\Exception\InvalidConfigException;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Id\Uuid7IdGenerator;
use Rasuvaeff\Yii3Filestorage\Mime\FinfoMimeTypeDetector;
use Rasuvaeff\Yii3Filestorage\Path\RandomPathGenerator;
use Rasuvaeff\Yii3Filestorage\Policy\DeliveryPolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Policy\PolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Storage;
use Rasuvaeff\Yii3Filestorage\StorageInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Rasuvaeff\Yii3Filestorage\Test\InMemoryStore;
use Rasuvaeff\Yii3Filestorage\Test\MemoryRepository;
use Rasuvaeff\Yii3Filestorage\Upload;
use Rasuvaeff\Yii3Filestorage\Url\ProxyUrlAwareStorageInterface;
use Rasuvaeff\Yii3Filestorage\Url\ProxyUrlGeneratorInterface;
use Rasuvaeff\Yii3FilestorageImages\ImageMetadataStorage;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\Fixtures;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\Png;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\SignedProxyUrlGenerator;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\TrickleStream;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;
use Yiisoft\Test\Support\Clock\StaticClock;

use function Rasuvaeff\Understudy\when;

#[Test]
#[Covers(ImageMetadataStorage::class)]
final class ImageMetadataStorageTest
{
    public function recordsTheDimensionsOfAnImage(): void
    {
        $storage = $this->inner();

        $file = $this->decorated($storage)->add($this->upload(Png::header(320, 200) . 'rest of the file'));

        Assert::same($file->metadata['width'] ?? null, 320);
        Assert::same($file->metadata['height'] ?? null, 200);
        Assert::same($this->capturedMetadata($storage), ['width' => 320, 'height' => 200]);
    }

    /** The detected dimensions are facts and win over caller-supplied guesses. */
    public function detectedDimensionsOverrideCallerMetadata(): void
    {
        $storage = $this->inner();

        $this->decorated($storage)->add(
            $this->upload(Png::header(4, 4)),
            metadata: ['width' => 9999, 'source' => 'avatar-form'],
        );

        $captured = $this->capturedMetadata($storage);
        Assert::same($captured['source'] ?? null, 'avatar-form');
        Assert::same($captured['width'] ?? null, 4);
        Assert::same($captured['height'] ?? null, 4);
    }

    /** A decorator must not make uploads fail that the policy accepted. */
    public function anythingItCannotParsePassesThroughUnchanged(): void
    {
        $storage = $this->inner();

        $this->decorated($storage)->add($this->upload('just some text, no image header'), metadata: ['k' => 'v']);

        Assert::same($this->capturedMetadata($storage), ['k' => 'v']);
    }

    /** The prefix read rewinds — the storage behind must see the same bytes. */
    /**
     * PSR-7 permits short reads — a stream handing out one byte at a time must
     * still yield a complete header, so the dimensions are recorded anyway.
     */
    public function shortReadsStillYieldTheHeader(): void
    {
        $storage = $this->inner();

        $body = Png::header(640, 480) . 'body';
        $upload = Upload::fromStream(new TrickleStream($body), 'a.png', Fixtures::factory());
        $this->decorated($storage)->add($upload);

        Assert::same($this->capturedMetadata($storage), ['width' => 640, 'height' => 480]);
    }

    public function theInnerStorageSeesTheWholeUpload(): void
    {
        $storage = $this->inner();
        $body = Png::header(2, 3) . 'body-bytes';

        $this->decorated($storage)->add($this->upload($body));

        $call = Understudy::lastCall(static fn(): File => $storage->add(Arg::any(), Arg::any()));
        $upload = $call?->args[0];

        Assert::instanceOf($upload, Upload::class);
        // No rewind here: the decorator must leave the stream where it found
        // it, or the storage behind reads from wherever the prefix read
        // stopped. getContents() reads from the current position.
        Assert::same($upload->stream()->getContents(), $body);
    }

    public function everythingElseDelegates(): void
    {
        $inner = $this->inner();
        when(static fn(): string => $inner->urlFor(Arg::any(), Arg::any()))->answers(
            static fn(): string => 'https://example.test/f',
        );
        when(static fn(): string => $inner->temporaryUrl(Arg::any(), Arg::any()))->answers(
            static fn(): string => 'https://example.test/t',
        );
        when(static fn(): string => $inner->url(Arg::any()))->answers(
            static fn(): string => 'https://example.test/u',
        );
        when(static fn(): bool => $inner->exists(Arg::any()))->answers(static fn(): bool => true);
        when(static fn(): bool => $inner->remove(Arg::any()))->answers(static fn(): bool => true);
        when(static fn(): string => $inner->content(Arg::any()))->answers(static fn(): string => 'x');
        $decorated = $this->decorated($inner);

        Assert::null($decorated->find('file-1'));
        Assert::same($decorated->urlFor(Fixtures::file()), 'https://example.test/f');
        Assert::null($decorated->stream(Fixtures::file()));
        Assert::same($decorated->temporaryUrl(Fixtures::file(), new DateTimeImmutable()), 'https://example.test/t');
        Assert::same($decorated->url(Fixtures::file()), 'https://example.test/u');
        Assert::true($decorated->exists(Fixtures::file()));
        Assert::true($decorated->remove('file-1'));
        Assert::same($decorated->content(Fixtures::file()), 'x');
    }

    /**
     * Core 0.11: `ProxyUrlAwareStorageInterface`. A link minted outside the
     * tenant's request needs the generator pinned to the file's tenant, and a
     * decorator in front of the facade must not be where that capability
     * ends. Over core's `Storage` — which has it — the decorator hands the
     * call on: the returned facade is this decorator again, mints through the
     * pinned generator, and still records dimensions; the original one is
     * unchanged.
     */
    public function theProxyGeneratorIsPinnedThroughTheDecorator(): void
    {
        $shared = new SignedProxyUrlGenerator();
        $pinned = new SignedProxyUrlGenerator();
        $decorated = new ImageMetadataStorage($this->coreStorage($shared));

        $forTenant = $decorated->withProxyUrls($pinned);
        $file = $forTenant->add($this->upload(Png::header(320, 200) . 'rest of the file'));

        Assert::instanceOf($forTenant, ImageMetadataStorage::class);
        Assert::false($forTenant === $decorated);
        Assert::same([$file->metadata['width'] ?? null, $file->metadata['height'] ?? null], [320, 200]);

        Assert::notNull($forTenant->urlFor($file));
        Assert::notNull($pinned->lastExpiresAt);
        Assert::null($shared->lastExpiresAt);

        // The decorator it was made from still mints through the shared one.
        Assert::notNull($decorated->urlFor($file));
        Assert::notNull($shared->lastExpiresAt);
    }

    /** Two decorators deep, the capability still reaches the facade. */
    public function theCapabilitySurvivesAStackOfDecorators(): void
    {
        $shared = new SignedProxyUrlGenerator();
        $pinned = new SignedProxyUrlGenerator();
        $stack = new ImageMetadataStorage(new ImageMetadataStorage($this->coreStorage($shared)));

        $forTenant = $stack->withProxyUrls($pinned);
        $file = $forTenant->add($this->upload(Png::header(8, 4)));

        Assert::notNull($forTenant->urlFor($file));
        Assert::notNull($pinned->lastExpiresAt);
        Assert::null($shared->lastExpiresAt);
    }

    /** Null leaves the facade behind with no proxy route at all. */
    public function aNullGeneratorLeavesNoProxyRoute(): void
    {
        $decorated = new ImageMetadataStorage($this->coreStorage(new SignedProxyUrlGenerator()));
        $file = $decorated->add($this->upload(Png::header(8, 4)));

        Assert::null($decorated->withProxyUrls(null)->urlFor($file));
    }

    /**
     * A wrapped facade that cannot change its generator is named — answering
     * with the unpinned one would mint a link for the wrong tenant.
     */
    public function aFacadeThatCannotBePinnedIsRefusedByName(): void
    {
        $inner = $this->inner();

        try {
            $this->decorated($inner)->withProxyUrls(new SignedProxyUrlGenerator());
            Assert::fail('a facade without the capability must be refused');
        } catch (InvalidConfigException $e) {
            Assert::same(
                $e->getMessage(),
                'withProxyUrls() needs the wrapped facade to implement ' . ProxyUrlAwareStorageInterface::class
                . '; ' . $inner::class . ' cannot change its proxy URL generator',
            );
        }
    }

    public function itIsAProxyUrlAwareFacade(): void
    {
        Assert::instanceOf($this->decorated($this->inner()), ProxyUrlAwareStorageInterface::class);
    }

    /**
     * Core's own facade over an in-memory store with no URLs of its own, so
     * `urlFor()` can only answer through the proxy generator.
     */
    private function coreStorage(ProxyUrlGeneratorInterface $proxyUrls): Storage
    {
        return new Storage(
            stores: new StoreRegistry([new InMemoryStore('memory', Fixtures::factory())]),
            repository: new MemoryRepository(),
            pathGenerator: new RandomPathGenerator(),
            mimeTypeDetector: new FinfoMimeTypeDetector(),
            idGenerator: new Uuid7IdGenerator(new StaticClock(Fixtures::now())),
            policies: new PolicyRegistry(),
            deliveryPolicies: new DeliveryPolicyRegistry(),
            clock: new StaticClock(Fixtures::now()),
            defaultUrlTtl: new DateInterval('PT1H'),
            proxyUrls: $proxyUrls,
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function indeterminateSizeProvider(): iterable
    {
        yield 'zero width' => [Png::header(0, 200)];
        yield 'zero height' => [Png::header(320, 0)];
    }

    /**
     * A side PHP reports as zero is indeterminate, not a dimension: nothing
     * is recorded, and the caller's metadata passes through as it was.
     */
    #[DataProvider('indeterminateSizeProvider')]
    public function anIndeterminateSideRecordsNoDimensions(string $header): void
    {
        $storage = $this->inner();

        $this->decorated($storage)->add($this->upload($header), metadata: ['k' => 'v']);

        Assert::same($this->capturedMetadata($storage), ['k' => 'v']);
    }

    private function decorated(StorageInterface $inner): ImageMetadataStorage
    {
        return new ImageMetadataStorage($inner);
    }

    /**
     * @return array<string, mixed>
     */
    private function capturedMetadata(StorageInterface $inner): array
    {
        return Understudy::lastCall(static fn(): File => $inner->add(Arg::any(), Arg::any()))?->args[4] ?? [];
    }

    private function inner(): StorageInterface
    {
        $inner = Understudy::for(StorageInterface::class);
        when(static fn(): File => $inner->add(Arg::any(), Arg::any()))->answers(
            static fn($call): File => File::create(
                id: 'file-1',
                storeName: 'memory',
                groupName: 'common',
                relativePath: 'common/ab/cd/key/original.bin',
                originalName: 'a.png',
                size: 1,
                createdAt: Fixtures::now(),
                metadata: $call->args[4],
                updatedAt: Fixtures::now(),
            ),
        );

        return $inner;
    }

    private function upload(string $body): Upload
    {
        return Upload::fromStream(Fixtures::factory()->createStream($body), 'a.png', Fixtures::factory());
    }
}
