<?php

declare(strict_types=1);

use Rasuvaeff\Yii3FilestorageImages\Command\WarmCommand;

return [
    'rasuvaeff/yii3-filestorage-images' => [
        // Preset name => options. The whitelist of every derivative this
        // installation can produce — a name not in here is a 404, never a
        // processor invocation.
        //
        // 'thumb' => [
        //     'version' => 1,          // bump when changing any option below
        //     'width' => 200,          // at least one of width/height
        //     'height' => 200,
        //     'fit' => 'cover',        // 'contain' (default) or 'cover'
        //     'format' => 'webp',      // jpeg | png | webp | gif | avif
        //     'quality' => 82,         // 1-100
        //     'upscale' => false,      // enlarge sources smaller than the box
        //     'maxBytes' => 0,         // cap on the encoded output; 0 = none
        // ],
        'presets' => [],
        'defaultUrlTtl' => 'PT1H',
        // How long a request waits for another one's generation of the same
        // rendition — it holds a worker meanwhile, so keep it short. An
        // ISO 8601 duration like the other spans here; the lock waits whole
        // seconds, so no months, years or fractions. (An integer of seconds,
        // the form before 0.11, is refused at boot.)
        'lockTimeout' => 'PT10S',
        // The same wait for filestorage:warm, which can afford it.
        'warmLockTimeout' => 'PT1M',
        // How long a failed generation is remembered (needs a bound
        // Psr\SimpleCache\CacheInterface; without one nothing is remembered).
        'failureTtl' => 'PT5M',
        'maxSourceBytes' => 67_108_864,
        'maxSourcePixels' => 40_000_000,
        // The pixel memory ImageMagick may take for one source — outside
        // PHP's memory_limit, so the worker needs it on top. A source over it
        // is refused instead of getting the worker killed; 0 leaves it to
        // ImageMagick's own limits. GD allocates inside memory_limit.
        'maxImagickMemoryBytes' => 805_306_368,
        'svg' => [
            'maxBytes' => 2_097_152,
            'maxElements' => 10_000,
        ],
    ],
    'yiisoft/yii-console' => [
        'commands' => [
            'filestorage:warm' => WarmCommand::class,
        ],
    ],
];
