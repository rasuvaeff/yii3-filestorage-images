# Upgrading

## 0.11 → 1.0

Nothing to change; preset versions stay. Requires `rasuvaeff/yii3-filestorage` `^1.0`; raise the family together.

## 0.10 → 0.11

The last release with breaking changes before 1.0. It requires
`rasuvaeff/yii3-filestorage` ^0.11 and moves together with core and the other
`rasuvaeff/yii3-filestorage-*` packages; core's own steps are in its
`UPGRADE.md`.

### Configuration

1. **`lockTimeout` and `warmLockTimeout` are ISO 8601 durations.** If your
   `params` override either, rewrite the value; the defaults are the waits
   they were.

   | Was | Is |
   |---|---|
   | `'lockTimeout' => 10` | `'lockTimeout' => 'PT10S'` |
   | `'warmLockTimeout' => 60` | `'warmLockTimeout' => 'PT1M'` (or `'PT60S'`) |

   An integer left behind stops the application when its configuration is
   built, naming the key and the form to write. The lock waits whole seconds:
   a duration with months, years or a fraction of a second is refused too.

### Operators

2. **`filestorage:warm --limit` takes a positive whole number.** `--limit=0`
   used to warm one file; it now ends the command with
   `--limit must be a positive whole number, got "0"`. So does anything that
   is not a number. The default is still 1000; there is no "no limit" — page
   with `--after`.
3. **Scripts can read `filestorage:warm --format=json`.** One object with
   `ok`, `errors`, `files`, `generated`, `existing`, `skipped`, `failed`,
   `nextCursor` and `log`; pass `nextCursor.after` as `--after` to resume,
   and stop when `nextCursor` is null. Text output is unchanged apart from a
   `Stopped at --limit. Resume with --after=<id>` line when rows are left.
4. **Some renditions come out differently.** Under Imagick, a GIF whose first
   frame does not fill its logical screen is now rendered as the whole
   screen with the frame in its place (it was trimmed and stretched, or
   rendered as the frame alone), and a PNG that carries ImageMagick's virtual
   canvas is rendered as its pixels. Nothing stored is regenerated: to
   re-render the renditions you already have, bump the preset's `version`.

### Application code

| Was | Is |
|---|---|
| `$derivatives->descriptor('thumb')` | `$derivatives->descriptor($file, 'thumb')` — core's `DerivativeResolverInterface` takes the file |
| `$derivatives->ensure($file, 'thumb', lockTimeoutSeconds: 120)` | `ensure($file, 'thumb', lockTimeout: new DateInterval('PT2M'))` |
| `new Derivatives(…, lockTimeoutSeconds: 10)` | `new Derivatives(…, lockTimeout: new DateInterval('PT10S'))`; leave it out for ten seconds |
| `new WarmCommand(…, lockTimeoutSeconds: 60)` | `new WarmCommand(…, lockTimeout: new DateInterval('PT1M'))`; leave it out for a minute |
| `$processor->supports($mediaType, $preset->format)` | `$processor->supports($mediaType, $preset)` |
| `new ImageMetadataStorage($storage)` where the code then needs the concrete `Storage` for `withProxyUrls()` | call `withProxyUrls()` on the decorator: it implements core's `ProxyUrlAwareStorageInterface` |

### A processor of your own

`ImageProcessorInterface::supports()` takes the preset:

```php
// was
public function supports(string $sourceMediaType, Format $output): bool
{
    return $sourceMediaType === 'image/heic' && $output === Format::Jpeg;
}

// is
public function supports(string $sourceMediaType, Preset $preset): bool
{
    return $sourceMediaType === 'image/heic'
        && $preset->format === Format::Jpeg
        && \in_array($preset->fit, [Fit::Contain, Fit::Cover], true);
}
```

Answer false for a fit, a format or any other option the processor does not
implement. List what it implements rather than excluding what it does not: a
`Fit` case added later is then refused, not rendered as another fit. If the
processor computes its geometry with `TargetSize::calculate()`,
`TargetSize::handles($preset->fit)` is that list.

### A store, layout or repository of your own

These are core's interfaces; the signatures this package now calls are:

| Interface | Method |
|---|---|
| `DerivativeUrlProviderInterface` | `temporaryDerivativeUrl(File $file, DerivativeDescriptor $derivative, DateTimeImmutable $expiresAt, DeliveryOptions $options): ?string` — answer null when the URL cannot carry the options |
| `ObjectLayoutInterface` | `derivativePath(StoredObjectId $object, DerivativeDescriptor $derivative): string` |
| `MaintenanceRepositoryInterface` | `files(?string $afterId = null, int $limit = 1000, ?array $groupNames = null): iterable` |
