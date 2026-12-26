<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\SimpleCache\CacheInterface;
use Rasuvaeff\Yii3Filestorage\Policy\DeliveryPolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Repository\MaintenanceRepositoryInterface;
use Rasuvaeff\Yii3Filestorage\Store\DerivativeResolverInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Rasuvaeff\Yii3Filestorage\Url\ProxyUrlGeneratorInterface;
use Rasuvaeff\Yii3FilestorageImages\Command\WarmCommand;
use Rasuvaeff\Yii3FilestorageImages\Derivatives;
use Rasuvaeff\Yii3FilestorageImages\LockTimeout;
use Rasuvaeff\Yii3FilestorageImages\PresetRegistry;
use Rasuvaeff\Yii3FilestorageImages\Processing\CompositeImageProcessor;
use Rasuvaeff\Yii3FilestorageImages\Processing\ImageProcessorInterface;
use Rasuvaeff\Yii3FilestorageImages\Svg\EnshrinedSvgSanitizer;
use Rasuvaeff\Yii3FilestorageImages\Svg\SvgSanitizerInterface;
use Yiisoft\Mutex\MutexFactoryInterface;

/** @var array $params */

// Read here, not inside the factories: an integer of seconds left over from
// before 0.11 has to stop the application when its configuration is built,
// not the first request that needs a thumbnail.
$lockTimeout = LockTimeout::fromParam($params['rasuvaeff/yii3-filestorage-images']['lockTimeout'], 'lockTimeout');
$warmLockTimeout = LockTimeout::fromParam(
    $params['rasuvaeff/yii3-filestorage-images']['warmLockTimeout'],
    'warmLockTimeout',
);

// This package binds only its own services. It deliberately does NOT bind
// MutexFactoryInterface: the generation lock needs a driver that matches the
// deployment (yiisoft/mutex-file on one host, -db or -redis across a fleet),
// and that choice belongs to the application — exactly like StoreInterface
// belongs to a storage backend.
return [
    PresetRegistry::class => static fn (): PresetRegistry => PresetRegistry::fromArray(
        $params['rasuvaeff/yii3-filestorage-images']['presets'],
    ),

    ImageProcessorInterface::class => static fn (
        StreamFactoryInterface $streams,
    ): ImageProcessorInterface => CompositeImageProcessor::fromAvailable(
        streams: $streams,
        maxSourceBytes: $params['rasuvaeff/yii3-filestorage-images']['maxSourceBytes'],
        maxSourcePixels: $params['rasuvaeff/yii3-filestorage-images']['maxSourcePixels'],
        maxImagickMemoryBytes: $params['rasuvaeff/yii3-filestorage-images']['maxImagickMemoryBytes'],
    ),

    SvgSanitizerInterface::class => static fn (): SvgSanitizerInterface => new EnshrinedSvgSanitizer(
        maxBytes: $params['rasuvaeff/yii3-filestorage-images']['svg']['maxBytes'],
        maxElements: $params['rasuvaeff/yii3-filestorage-images']['svg']['maxElements'],
    ),

    Derivatives::class => static fn (
        StoreRegistry $stores,
        PresetRegistry $presets,
        ImageProcessorInterface $processor,
        MutexFactoryInterface $mutexes,
        DeliveryPolicyRegistry $deliveryPolicies,
        ClockInterface $clock,
        ?ProxyUrlGeneratorInterface $proxyUrls = null,
        // Optional like the proxy: the application's PSR-16 cache, if it
        // binds one, remembers failed generations. Never bound here.
        ?CacheInterface $failures = null,
    ): Derivatives => new Derivatives(
        stores: $stores,
        presets: $presets,
        processor: $processor,
        mutexes: $mutexes,
        deliveryPolicies: $deliveryPolicies,
        clock: $clock,
        defaultUrlTtl: new DateInterval($params['rasuvaeff/yii3-filestorage-images']['defaultUrlTtl']),
        lockTimeout: $lockTimeout,
        maxSourceBytes: $params['rasuvaeff/yii3-filestorage-images']['maxSourceBytes'],
        // Null without yii3-filestorage-web, the signed proxy route when it
        // is installed and binds the generator — the container resolves the
        // nullable either way.
        proxyUrls: $proxyUrls,
        failures: $failures,
        failureTtl: new DateInterval($params['rasuvaeff/yii3-filestorage-images']['failureTtl']),
    ),

    // The reference implementation of the core contract. `-web`'s download
    // action takes it as a nullable dependency; an application wanting its
    // own resolver overrides this binding in its own layer.
    DerivativeResolverInterface::class => static fn (Derivatives $derivatives): DerivativeResolverInterface => $derivatives,

    WarmCommand::class => static fn (
        Derivatives $derivatives,
        PresetRegistry $presets,
        MaintenanceRepositoryInterface $repository,
    ): WarmCommand => new WarmCommand(
        derivatives: $derivatives,
        presets: $presets,
        repository: $repository,
        lockTimeout: $warmLockTimeout,
    ),
];
