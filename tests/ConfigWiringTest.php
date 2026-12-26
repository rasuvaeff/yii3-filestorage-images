<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Tests;

use Psr\Clock\ClockInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\SimpleCache\CacheInterface;
use Rasuvaeff\Yii3Filestorage\Policy\DeliveryPolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Repository\MaintenanceRepositoryInterface;
use Rasuvaeff\Yii3Filestorage\Repository\RepositoryInterface;
use Rasuvaeff\Yii3Filestorage\StorageInterface;
use Rasuvaeff\Yii3Filestorage\Store\DerivativeResolverInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Rasuvaeff\Yii3Filestorage\Url\ProxyUrlGeneratorInterface;
use Rasuvaeff\Yii3FilestorageImages\Command\WarmCommand;
use Rasuvaeff\Yii3FilestorageImages\Derivatives;
use Rasuvaeff\Yii3FilestorageImages\PresetRegistry;
use Rasuvaeff\Yii3FilestorageImages\Processing\CompositeImageProcessor;
use Rasuvaeff\Yii3FilestorageImages\Processing\ImageProcessorInterface;
use Rasuvaeff\Yii3FilestorageImages\Svg\EnshrinedSvgSanitizer;
use Rasuvaeff\Yii3FilestorageImages\Svg\SvgSanitizerInterface;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\DerivativeAwareMemoryStore;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\Fixtures;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\MemoryMaintenanceRepository;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\PredictableMutexFactory;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\SignedProxyUrlGenerator;
use ReflectionProperty;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Core\Exception\SkipTest;
use Testo\Data\DataProvider;
use Testo\Test;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;
use Yiisoft\Mutex\MutexFactoryInterface;
use Yiisoft\Test\Support\Clock\StaticClock;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

/**
 * `config/di.php` is covered by neither cs, nor psalm, nor the unit suite — it
 * is not in `src`. Without this test a mistake there surfaces at deploy time,
 * so it is exercised through a real container rather than by reading the array.
 *
 * @internal
 */
#[Test]
#[CoversNothing]
final class ConfigWiringTest
{
    public function everyServiceThisPackageOwnsResolves(): void
    {
        $container = $this->container();

        Assert::instanceOf($container->get(PresetRegistry::class), PresetRegistry::class);
        Assert::instanceOf($container->get(ImageProcessorInterface::class), CompositeImageProcessor::class);
        Assert::instanceOf($container->get(SvgSanitizerInterface::class), EnshrinedSvgSanitizer::class);
        Assert::instanceOf($container->get(Derivatives::class), Derivatives::class);
        Assert::instanceOf($container->get(WarmCommand::class), WarmCommand::class);
        // The core contract resolves to the facade — that alias is what lets
        // `-web`'s download action pick the resolver up without either
        // package depending on the other.
        $resolver = $container->get(DerivativeResolverInterface::class);
        Assert::instanceOf($resolver, Derivatives::class);
        Assert::instanceOf($resolver, DerivativeResolverInterface::class);
    }

    /**
     * The factory's optional parameter is not decorative: with
     * `ProxyUrlGeneratorInterface` bound — what installing
     * `yii3-filestorage-web` does — the facade must receive it, and without
     * it the parameter falls back to null rather than failing to resolve.
     */
    public function theProxyGeneratorFlowsInWhenBound(): void
    {
        $definitions = $this->definitions();
        $definitions += $this->serviceDoubles();
        $definitions[ProxyUrlGeneratorInterface::class] = static fn(): ProxyUrlGeneratorInterface
            => new SignedProxyUrlGenerator();

        $withProxy = new Container(ContainerConfig::create()->withDefinitions($definitions));
        $proxy = new ReflectionProperty(Derivatives::class, 'proxyUrls');
        Assert::instanceOf($proxy->getValue($withProxy->get(Derivatives::class)), SignedProxyUrlGenerator::class);

        $withoutProxy = new Container(ContainerConfig::create()->withDefinitions($this->definitions() + $this->serviceDoubles()));
        Assert::null($proxy->getValue($withoutProxy->get(Derivatives::class)));
    }

    /**
     * The failure cache is optional the same way: the application's PSR-16
     * cache flows in when bound, with the shipped TTL; nothing otherwise. And
     * `warm` gets its own, longer lock wait.
     */
    public function theFailureCacheFlowsInWhenBoundAndWarmWaitsLonger(): void
    {
        $cache = new MemorySimpleCache();
        $definitions = $this->definitions() + $this->serviceDoubles();
        $definitions[CacheInterface::class] = static fn(): CacheInterface => $cache;
        $with = new Container(ContainerConfig::create()->withDefinitions($definitions));

        $failures = new ReflectionProperty(Derivatives::class, 'failures');
        $ttl = new ReflectionProperty(Derivatives::class, 'failureTtl');
        $lock = new ReflectionProperty(Derivatives::class, 'lockSeconds');
        $derivatives = $with->get(Derivatives::class);
        Assert::same($failures->getValue($derivatives), $cache);
        Assert::same($ttl->getValue($derivatives)->i, 5);
        Assert::same($lock->getValue($derivatives), 10);
        // The shipped durations: PT10S for a request, PT1M for warm.
        $warm = (new ReflectionProperty(WarmCommand::class, 'lockTimeout'))->getValue($with->get(WarmCommand::class));
        Assert::instanceOf($warm, \DateInterval::class);
        Assert::same([$warm->i, $warm->s], [1, 0]);

        $without = new Container(ContainerConfig::create()->withDefinitions($this->definitions() + $this->serviceDoubles()));
        Assert::null($failures->getValue($without->get(Derivatives::class)));
    }

    /**
     * The shipped ImageMagick memory budget — 768 MiB — reaches the Imagick
     * processors the composite builds, and an application's own value
     * replaces it.
     */
    public function theImagickMemoryBudgetFlowsFromParams(): void
    {
        if (!\extension_loaded('imagick')) {
            throw new SkipTest('ext-imagick is not loaded');
        }

        $budgets = static function (ImageProcessorInterface $composite): array {
            $processors = (new ReflectionProperty(CompositeImageProcessor::class, 'processors'))->getValue($composite);
            $budgets = [];
            foreach (\is_array($processors) ? $processors : [] as $processor) {
                if (\is_object($processor) && property_exists($processor, 'maxMemoryBytes')) {
                    $budgets[] = (new ReflectionProperty($processor, 'maxMemoryBytes'))->getValue($processor);
                }
            }

            return $budgets;
        };

        Assert::same($budgets($this->container()->get(ImageProcessorInterface::class)), [805_306_368, 805_306_368]);

        $params = $this->params();
        $params['rasuvaeff/yii3-filestorage-images']['maxImagickMemoryBytes'] = 0;
        $definitions = (static fn(array $params): array => require __DIR__ . '/../config/di.php')($params);
        $own = new Container(ContainerConfig::create()->withDefinitions($definitions + $this->serviceDoubles()));

        Assert::same($budgets($own->get(ImageProcessorInterface::class)), [0, 0]);
    }

    /**
     * @return iterable<string, array{non-empty-string, mixed, string}>
     */
    public static function staleLockTimeoutProvider(): iterable
    {
        yield 'the request wait as seconds' => [
            'lockTimeout',
            10,
            'rasuvaeff/yii3-filestorage-images: "lockTimeout" is an ISO 8601 duration since 0.11, not a number of'
            . ' seconds: write "PT10S" instead of 10',
        ];
        yield 'the warm wait as seconds' => [
            'warmLockTimeout',
            60,
            'rasuvaeff/yii3-filestorage-images: "warmLockTimeout" is an ISO 8601 duration since 0.11, not a number'
            . ' of seconds: write "PT60S" instead of 60',
        ];
        yield 'a wait the lock cannot wait' => [
            'lockTimeout',
            'P1M',
            'rasuvaeff/yii3-filestorage-images: "lockTimeout" must be a whole number of seconds, minutes, hours or'
            . ' days, and not negative — the generation lock waits in whole seconds, and a month or a year has no'
            . ' fixed length',
        ];
    }

    /**
     * The two waits became ISO 8601 durations in 0.11. An application that
     * still overrides one with seconds is stopped when its configuration is
     * built — by the file itself, before any service is asked for — and told
     * the key and the form to write.
     *
     * @param non-empty-string $key
     */
    #[DataProvider('staleLockTimeoutProvider')]
    public function aLockTimeoutTheLockCannotUseStopsTheBoot(string $key, mixed $value, string $message): void
    {
        $params = $this->params();
        $params['rasuvaeff/yii3-filestorage-images'][$key] = $value;

        try {
            (static fn(array $params): array => require __DIR__ . '/../config/di.php')($params);
            Assert::fail('the configuration must not build');
        } catch (\InvalidArgumentException $e) {
            Assert::same($e->getMessage(), $message);
        }
    }

    /** An application's own durations reach both services. */
    public function theLockTimeoutsFlowFromParams(): void
    {
        $params = $this->params();
        $params['rasuvaeff/yii3-filestorage-images']['lockTimeout'] = 'PT3S';
        $params['rasuvaeff/yii3-filestorage-images']['warmLockTimeout'] = 'PT5M';
        $definitions = (static fn(array $params): array => require __DIR__ . '/../config/di.php')($params);
        $own = new Container(ContainerConfig::create()->withDefinitions($definitions + $this->serviceDoubles()));

        Assert::same(
            (new ReflectionProperty(Derivatives::class, 'lockSeconds'))->getValue($own->get(Derivatives::class)),
            3,
        );
        $warm = (new ReflectionProperty(WarmCommand::class, 'lockTimeout'))->getValue($own->get(WarmCommand::class));
        Assert::instanceOf($warm, \DateInterval::class);
        Assert::same($warm->i, 5);
    }

    public function shippedPresetParamsBuildTheDocumentedShape(): void
    {
        $params = $this->params();
        $registry = PresetRegistry::fromArray([
            'thumb' => [
                'version' => 1,
                'width' => 200,
                'height' => 200,
                'fit' => 'cover',
                'format' => 'webp',
                'quality' => 82,
                'upscale' => false,
                'maxBytes' => 0,
            ],
        ]);

        // The commented example in params.php is the documented contract; if
        // Preset stops accepting it, the shipped documentation is wrong.
        Assert::same($registry->get('thumb')->descriptor()->fileName(), 'thumb-v1.webp');
        Assert::same($params['rasuvaeff/yii3-filestorage-images']['presets'], []);
    }

    /**
     * The one-source rule: this package binds only its own services. The
     * mutex driver, the stores, the clock and the repository belong to the
     * application or other family packages.
     */
    public function thisPackageBindsOnlyItsOwnServices(): void
    {
        $definitions = $this->definitions();

        foreach ([
            MutexFactoryInterface::class,
            StorageInterface::class,
            RepositoryInterface::class,
            StoreInterface::class,
            StoreRegistry::class,
            DeliveryPolicyRegistry::class,
            ClockInterface::class,
        ] as $foreign) {
            Assert::false(\array_key_exists($foreign, $definitions), "must not bind {$foreign}");
        }
    }

    public function everyParameterTheWiringReadsIsShipped(): void
    {
        $own = $this->params()['rasuvaeff/yii3-filestorage-images'];

        foreach ([
            'presets', 'defaultUrlTtl', 'lockTimeout', 'warmLockTimeout', 'failureTtl', 'maxSourceBytes', 'maxSourcePixels',
            'maxImagickMemoryBytes', 'svg',
        ] as $key) {
            Assert::true(\array_key_exists($key, $own), "params is missing \"{$key}\"");
        }
        Assert::true(\array_key_exists('maxBytes', $own['svg']));
        Assert::true(\array_key_exists('maxElements', $own['svg']));
    }

    public function theWarmCommandIsRegisteredUnderItsName(): void
    {
        Assert::same(
            $this->params()['yiisoft/yii-console']['commands']['filestorage:warm'],
            WarmCommand::class,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function definitions(): array
    {
        $params = $this->params();

        return require __DIR__ . '/../config/di.php';
    }

    private function container(): Container
    {
        return new Container(ContainerConfig::create()->withDefinitions($this->definitions() + $this->serviceDoubles()));
    }

    /**
     * The pieces this package expects the application (or its sibling
     * packages) to provide: a clock, stream factories, a mutex driver, the
     * stores, the delivery policies and the maintenance repository.
     *
     * @return array<class-string, callable>
     */
    private function serviceDoubles(): array
    {
        return [
            ClockInterface::class => static fn(): ClockInterface => new StaticClock(Fixtures::now()),
            StreamFactoryInterface::class => Fixtures::factory(...),
            MutexFactoryInterface::class => static fn(): MutexFactoryInterface
                => new PredictableMutexFactory(),
            StoreRegistry::class => static fn(): StoreRegistry
                => new StoreRegistry([new DerivativeAwareMemoryStore()]),
            DeliveryPolicyRegistry::class => static fn(): DeliveryPolicyRegistry
                => new DeliveryPolicyRegistry(),
            MaintenanceRepositoryInterface::class => static fn(): MaintenanceRepositoryInterface
                => new MemoryMaintenanceRepository(),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function params(): array
    {
        return require __DIR__ . '/../config/params.php';
    }
}
