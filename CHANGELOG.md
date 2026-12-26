# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.0.0 — 2026-12-27

No API change since 0.11.0: this release starts the SemVer promise.

- **Changed:** requires `rasuvaeff/yii3-filestorage` `^1.0`.

## 0.11.0 — 2026-12-26

The last release with breaking changes before 1.0; it moves with core 0.11 and the rest of the family. What to do by hand is in [UPGRADE.md](UPGRADE.md).

- **Changed (BC break, pre-1.0): core ^0.11.** `Derivatives::descriptor()` takes the file first — `descriptor(File $file, string $presetName)`, as core's `DerivativeResolverInterface` now does; every preset names its own format, so the answer is still the same for every file. The rendition path is asked of the layout by the object (`derivativePath(StoredObjectId, …)`), and a store's expiring URL for a rendition is handed the rendition's delivery options — `Derivatives::urlFor()` passes `DeliveryPolicyRegistry::optionsForVariant()` to `temporaryDerivativeUrl()`, so a presigned rendition carries its own media type and the disposition the group's delivery policy sets. A store that implements `DerivativeUrlProviderInterface`, a layout or a `MaintenanceRepositoryInterface` of your own follows core's new signatures.
- **Changed (BC break, pre-1.0):** `ImageProcessorInterface::supports(string $sourceMediaType, Preset $preset)` — the whole preset instead of `Format $output`. A processor answers false for a fit, a format or any other option it does not implement; there is no fallback to the nearest thing it can do. The built-in processors answer by the new `TargetSize::handles(Fit)` and by what the extension encodes, and `TargetSize::calculate()` no longer treats every fit that is not `cover` as `contain`: it has no default branch. The refusal names the preset: `No available processor turns "image/png" into preset "square" (webp, cover)`.
- **Added:** `ImageMetadataStorage` implements core's `ProxyUrlAwareStorageInterface`: `withProxyUrls()` hands the call to the wrapped facade and returns the decorator over the result, so a link pinned to a tenant survives the decorator. Over a facade that cannot change its generator it is an `InvalidConfigException` naming that facade.
- **Changed (BC break, pre-1.0):** the two lock waits are durations. In `params`, `lockTimeout` and `warmLockTimeout` are ISO 8601 strings — defaults `PT10S` and `PT1M`, the same waits as before. An integer of seconds left in an application's params stops it when the configuration is built: `rasuvaeff/yii3-filestorage-images: "lockTimeout" is an ISO 8601 duration since 0.11, not a number of seconds: write "PT10S" instead of 10`. In code: `new Derivatives(…, lockTimeout: ?DateInterval)` instead of `lockTimeoutSeconds: int`, `ensure($file, $preset, ?DateInterval $lockTimeout)`, `new WarmCommand(…, lockTimeout: ?DateInterval)`. The mutex waits whole seconds, so a duration with months, years or a fraction of a second, or a negative one, is an `InvalidArgumentException` where it is configured.
- **Changed (BC break, pre-1.0):** `filestorage:warm --limit` is a positive whole number, the family's rule. `0` and anything that is not one end the command with Symfony's `InvalidOptionException` — `--limit must be a positive whole number, got "0"` — before a rendition is touched; a value below one used to be clamped to one file, and so was a typo.
- **Added:** `filestorage:warm --format=json` prints one object and nothing else, with every key present whatever happened: `ok`, `errors`, `files`, `generated`, `existing`, `skipped`, `failed`, `nextCursor`, `log`. `nextCursor` is `{"store": null, "after": "<file id>"}` — the options that resume the run — and null once the last row was seen, also when the limit was exactly the rows there were. `errors` says why the command refused or could not finish; a rendition that failed is counted in `failed` and named in `log`. A run that dies still prints the object first, with what killed it and the last file whose presets were all attempted. Text mode adds `Stopped at --limit. Resume with --after=<id>` when rows are left.
- **Renditions (correctness fix; new renditions of existing preset versions change, stored ones are not touched):** under Imagick a GIF's first frame is placed on its logical screen, transparent around it — the still a viewer sees, as an animated WebP already was. The crop is made in page coordinates, so a frame placed off the screen's origin used to be trimmed by its offset and the rest stretched to the size of the whole frame (60×40 at +10+20 was rendered from 50×20), and a smaller frame at the origin was rendered alone. A frame that fills its screen — nearly every GIF — renders as before. GD is unchanged: libgd decodes the frame alone.
- **Renditions (correctness fix, the same terms):** page geometry left on a source is dropped before the crop. ImageMagick writes its virtual canvas into a PNG it cropped and reads it back as a page offset no viewer shows; such a PNG was trimmed by that offset and stretched like the GIF frame. It now renders as its pixels.
- **Added (contract):** what a preset version promises about pixels, in the README, the `Preset` docblock and AGENTS.md. Within a major version a release changes the pixels an existing preset version renders only for a security or correctness fix, and the changelog says so (the two entries above); no release regenerates stored renditions; bump the preset `version` to have everything rendered by the current code. It covers decoded pixels and this package's code, not encoded bytes and not what ImageMagick, libgd or their codecs change across their own upgrades.
- **Changed:** `composer.json` — the `dev-master` alias is `0.11.x-dev` (it was still `0.9.x-dev`), and the `suggest` text for `-web` no longer names versions.

## 0.10.2 — 2026-12-26

- **Fixed (docs and the note `filestorage:warm` prints):** both said that renditions of an older preset version become orphans for `filestorage:gc --orphans` to collect. They do not: a rendition of any version belongs to the live file it lies beside and goes with it, so a version bump leaves one object per file. The behaviour is unchanged and now has a test against core's `gc`. `Preset`'s docblock says which URLs keep serving the old rendition (direct and presigned ones) and which serve the new one (signed proxy URLs).

## 0.10.1 — 2026-12-26

- **Changed (memory):** the Imagick processors no longer crop a frame to itself. ImageMagick's crop always copies, also when the window is the whole frame — `contain`, and `cover` into a box of the frame's own proportions — and that copy was the pipeline's peak. It is left out (`Processing\ImagickCrop`, `@internal`); the rendition is pixel for pixel what it was (pinned against a copy of the cropping pipeline for JPEG, PNG with alpha, palette PNG, GIF frames, EXIF orientations 2–8 and PDF previews). Measured on ImageMagick 7.1 Q16-HDRI at 39.7 MP: JPEG 941 → 502 MB, palette PNG and GIF 1239 → 647 MB, PNG with alpha 1240 → 1088 MB, PDF page 1219 → 1071 MB; a 24 MP JPEG 581 → 315 MB. Under the default 768 MiB budget the largest source that passes is now 65 MP for a JPEG or a PNG without alpha (was 33), 48 MP for a palette PNG or GIF (25), 28 MP for a PNG with alpha or a PDF page (25), 22 MP for a palette PNG with transparency (20). Unchanged, because the frame really is copied there: a JPEG turned or mirrored by its EXIF orientation (33 MP), a `cover` that trims, and a GIF frame placed off its logical screen's origin, which ImageMagick trims by its offset and which is therefore still cropped as before. `maxSourcePixels` and `maxImagickMemoryBytes` keep their defaults.

## 0.10.0 — 2026-12-26

- **Fixed (review 1.0 #12, the remainder):** a rendition over its preset's `maxBytes` left `ensure()` — and with it `stream()`, `urlFor()` on a store with URLs and `Srcset::for()` — as the store's `SizeLimitExceededException`, a class none of their `@throws` named and `Srcset::for()` did not catch: the page rendering the image got the exception, on every render when no PSR-16 cache is bound. It is now a `DerivativeGenerationException` with the store's exception as `getPrevious()` — the class a remembered one already replayed as — so `Srcset::for()` leaves that preset out. Code that caught `SizeLimitExceededException` from these methods must catch `DerivativeGenerationException`.
- **Security (review 1.0, observation B1):** an ImageMagick memory budget. ImageMagick keeps its pixels outside PHP's `memory_limit` — 12 to 20 bytes each on a Q16-HDRI build, two copies during the crop — so a 5 KB PNG of 6300×6300, inside the default 40 MP cap, took 1.24 GB and got a 1 GiB worker killed (exit 137; a killed worker remembers no failure); a 449-byte PDF did the same. New optional `maxMemoryBytes` on `ImagickImageProcessor` and `PdfPreviewProcessor`, `maxImagickMemoryBytes` on `CompositeImageProcessor::fromAvailable()` and in params, default **768 MiB**: while a source is processed ImageMagick's `memory` limit is lowered to it and an unbounded `disk` limit to zero (past the memory limit alone ImageMagick spills the pixel cache to disk), both restored afterwards. A source over the budget is an `UnsupportedSourceException` before its pixels are allocated; the same files are now refused at a 645 MB / 475 MB peak. **Behaviour change:** where ImageMagick's own memory limit is above 768 MiB and its disk unbounded (Alpine, upstream builds), sources that need more — on Q16-HDRI a JPEG over ~33 MP, a PNG with alpha or a palette over ~25 MP — are refused where they were processed; raise the budget, or set `0` for the previous behaviour. A `disk` limit set by `policy.xml` (Debian, Ubuntu) is kept, so those installations spill as before. Not applied under ZTS. The measured cost per megapixel of both drivers is in the README (`Memory`).

## 0.9.0 — 2026-11-28

Pre-1.0 review fixes (#23).

- **Changed (BC break, pre-1.0):** requires `rasuvaeff/yii3-filestorage` `^0.10`; serving variant tokens takes `rasuvaeff/yii3-filestorage-web` 0.7+. This release no longer installs with core 0.9; stay on 0.8.0 for it. New runtime dependency `psr/simple-cache` (interface only).
- **Security (review 1.0 A4):** `ImagickImageProcessor` no longer decodes every frame of an animation before keeping the first, and no longer trusts the header size of a GIF whose logical screen is smaller than its frame. The first frame is pinged with the coder of the detected media type (never ImageMagick's own sniffing) and both the frame and its canvas are checked against `maxSourcePixels`; only frame `[0]` is read, with ImageMagick's width/height/list-length limits narrowed to the pinged frame for the read and restored after it. A GIF with a 1×1 screen over a 4000×4000 frame, and a 30-frame 1 MP animation under a 2 MP cap, are now refused / decoded as one frame. A source whose bytes are another format than its media type is a `ProcessingFailedException`.
- **Fixed (docs, review 1.0 A6):** `FlysystemStore` does **not** implement `DerivativeAwareStoreInterface`; README EN/RU and llms.txt said it did. On such a store every rendition is a `DerivativeGenerationException` (404 in `-web`).
- **Added (review 1.0 #10):** failed generations are remembered when a PSR-16 `CacheInterface` is bound (optional `Derivatives` parameter `failures`, `failureTtl` default `PT5M`, params `failureTtl`). Only verdicts about the bytes are remembered (guard refusal, decode failure, output over the preset's cap), keyed by the rendition path and the original's `updatedAt`/content hash; a request that waited for the lock sees the winner's failure instead of decoding again. A remembered "output over `maxBytes`" replays as `DerivativeGenerationException`.
- **Changed:** `lockTimeout` default 30 → **10** s (a request holds a worker while it waits); `ensure()` takes `?int $lockTimeoutSeconds`; `filestorage:warm` waits `warmLockTimeout` (new param, default 60 s; `WarmCommand(lockTimeoutSeconds:)`).
- **Changed (review 1.0 #12):** `urlFor()` mints the signed proxy URL without generating (the proxy generates on its first request); it still generates before returning a store URL, and still throws for an unsupported source, a source over the byte cap or a remembered failure. With neither a store URL nor a proxy it returns null without generating.
- **Fixed (review 1.0 #12):** `Srcset::for()` uses the rendition's real width when the row carries `width`/`height` metadata (a `contain` preset without upscale on a smaller source), keeps one candidate per width, leaves out a preset that cannot be produced instead of failing the whole attribute, and its docblock matches the code (null, not an empty string; the example passes `$presets`).
- **Fixed (review 1.0 #13):** `PdfPreviewProcessor` no longer uses `assert()` for the temporary file (a `ProcessingFailedException` now), spools before measuring and pings page `[0]`; the measured geometry is documented as the largest page box in the document (ImageMagick scans the whole file). An ImageMagick `policy.xml` refusal (`PolicyError`) is an `UnsupportedSourceException` in both Imagick processors — `warm` counts a skip. Ghostscript hardening is named under Security.
- **Fixed (review 1.0 #17):** `filestorage:warm` counts any `Exception` of one rendition (a layout's `InvalidArgumentException`, a mutex driver's `RuntimeException`) as one failure and goes on, and prints `Last id:` even when the run dies. `suggest` text for `-web` updated. Added `.github/CODEOWNERS`.
- **Security (review 1.0 pass 2, N1):** `PdfPreviewProcessor` bounds the render itself. ImageMagick's ping reads the page box from the file's raw text and misses an indirect `/MediaBox`, a box in a compressed object stream and `/UserUnit` — a 6000-point page pinged as letter size, was rendered at 150 DPI and killed the worker. Ghostscript now renders onto a fixed media of the pinged size (`pdf:fit-page`; the page is scaled to fit and letterboxed when its real box differs, e.g. in mixed-size documents), and a raster larger than the pinged geometry at the chosen DPI is an `UnsupportedSourceException`.
- **Fixed (review 1.0 pass 2, N2):** animated WebP works again under Imagick. ImageMagick's WebP coder ignores the `[0]` selector, so the list-length limit refused every animated WebP (a regression of A4), and builds without that limit decoded every frame. The first frame is now cut out of the RIFF container as a still (`Processing\WebpFirstFrame`, `@internal`), decoded alone and placed on its canvas; a malformed animated container is a `ProcessingFailedException`.
- **Added (review 1.0 pass 2, N8):** `ProcessingFailedException::transient()` / `isTransient()`. A stalled source stream, a failed PDF spool, GD allocation/encode failures and every ImageMagick error other than CorruptImage/Coder/Delegate (resource limits, cache, file-open) are transient and never remembered by the failure cache — a load spike no longer turns into five minutes of 404 per thumbnail.
- **Fixed (review 1.0 pass 2, N7):** a failure cache that throws (Redis down) is a miss on read and a no-op on write; it no longer turns every `ensure()`/`urlFor()`/`Srcset` into an exception (a 500 in `-web`), and no longer replaces the generation's own failure.
- **Fixed (review 1.0 pass 2, N15):** the failure-cache key is 61 characters of `[a-z0-9.]` (`fsimg.failed.` + 192 bits of sha256), inside what PSR-16 guarantees; it was 90. Entries remembered under the old key are simply not found.
- **Changed (review 1.0 pass 2, N9):** under a threaded (ZTS) runtime `ImagickImageProcessor` no longer narrows ImageMagick's process-wide width/height/list-length limits around a read — one thread's narrowing refused another thread's legitimate read.
- **Added (review 1.0 pass 2, N10):** `Derivatives::withProxyUrls()` — the same facade minting proxy URLs through another generator, e.g. `-web`'s `HmacProxyUrlGenerator::forScope($tenantId)` for URLs minted in a job or a mail; `Srcset::for()` over it does the same.
- **Fixed (review 1.0 pass 2, N16):** `filestorage:warm` prints as `Last id:` the last file whose presets were all attempted; a run that died between one file's presets named that file, and `--after` skipped its remaining presets.
- **Security (core review 1.0 pass 2, N1, here):** `SourceGuard::dimensions()` — the header guard both processors run — walks a GIF's blocks. `getimagesizefromstring()` reports the logical screen while a decoder allocates each frame at its own size; a 1×1 screen over an 8000×8000 frame passed any `maxSourcePixels`. A frame that does not fit inside its screen is now an `UnsupportedSourceException` (remembered like any guard refusal), so the screen bounds every frame the cap is checked against; a GIF without a readable frame, or with a zero-sized one, is a `ProcessingFailedException`. A byte that starts no block is skipped as ImageMagick and libgd skip it, so a frame behind it is still checked; a file cut short after a frame is measured by what was read. End to end the review's probe was already stopped (libgd refuses such a frame; Imagick's frame ping saw it since A4) — the guard itself is now true and no longer depends on the decoder's version. The Imagick ping stays as defence in depth.
- **Fixed:** `GdImageProcessor` sizes the output from the decoded image (`imagesx()`/`imagesy()`), not the header: libgd decodes a GIF's first frame at the frame's size, so a frame smaller than its logical screen was cropped as if it were the screen and stretched into a thumbnail of mostly nothing. Imagick already measured the decoded frame.
- **Docs:** under tenancy `filestorage:warm` needs `-db`'s `globalMaintenanceAccess` param (otherwise `MissingScopeException` at resolution), and with it walks **every tenant's** files — set it in the console config only. Core 0.10's `Storage::withProxyUrls()` replaces "core has no hook" for originals minted outside a request.

## 0.8.0 — 2026-11-27

- **Changed:** requires `rasuvaeff/yii3-filestorage` `^0.9` (store layouts, two-phase `gc`). This release no longer installs with core 0.8; stay on 0.7.1 for it.
- Enh #21: renditions follow the store's object layout. Stores already place them through `StoreInterface::layout()`; the generation lock is now keyed by the store name plus the path `ObjectLayoutInterface::derivativePath()` names, instead of the original's path plus the descriptor filename, so under core's `FlatSiblingLayout` (`<sha>.jpg` → `<sha>-thumb-v1.webp`) two rows naming one rendition share one lock. During a rolling deploy old and new processes use different lock names for the same rendition; the worst case is one duplicate generation, since derivative writes are atomic.
- Docs: README, llms.txt and the agent skill describe the flat-layout naming; the `suggest` entry for `rasuvaeff/yii3-filestorage-web` says what it is — variant tokens are served there (0.5.2+) through `DerivativeResolverInterface`.

## 0.7.1 — 2026-11-27

- Docs: the agent skill no longer says `FlysystemStore` supports derivatives, and documents the signed proxy URL step of `urlFor()` and the `-web` variant delivery that are already wired.

## 0.7.0 — 2026-11-27

- **Changed:** requires `rasuvaeff/yii3-filestorage` `^0.8.2`, so the whole family installs on one line of the core. This release no longer installs with core 0.3, 0.8.0 or 0.8.1; stay on 0.6.0 for those.

## 0.6.0 — 2026-11-24

- Enh #15: Add PHP 8.6 support. The constraint is now `8.3 - 8.6`, and
  `rasuvaeff/yii3-filestorage` is accepted on the `^0.8` line (released with
  `8.3 - 8.6`). Dev-only: `vimeo/psalm` `^6.16` -> `^7.0`.

## 0.5.0 — 2026-10-29

- `PdfPreviewProcessor`: the first page of a PDF as the preset's image —
  non-image previews per the processing contract's "keyed by source MIME"
  shape. Imagick + the ghostscript delegate; render DPI computed from the
  pinged page geometry and the pixel cap. Mutation gate recalibrated 85 -> 83
  (the encode-path equivalence class; see infection.json5).

## 0.4.1 — 2026-10-29

- `examples/watermark-decorator.php`: the "pre-process at upload" watermark
  recipe — the mark belongs to the original, not to a preset. #8
  (Merged after the 0.4.0 tag was pushed.)

## 0.4.0 — 2026-10-29

- `Srcset::for()`: the preset whitelist as an `srcset` attribute value. #8
- `filestorage:warm` notes presets above version 1 — older renditions stay
  valid and become orphans; `gc --orphans` is the cleaner. #8

## 0.3.0 — 2026-10-28

- `ImageMetadataStorage`: optional upload-time decorator recording
  `width`/`height` into `File::$metadata` from the bounded image header — the
  NG1 room, finally written to. #5
- Requires `rasuvaeff/yii3-filestorage: ^0.3`.

## 0.2.0 — 2026-10-28

- `Derivatives` implements core's `Store\DerivativeResolverInterface` —
  the contract `-web` consumes to serve variant tokens. #2
- `urlFor()` falls back to the signed proxy route: direct public →
  store-native temporary → `ProxyUrlGeneratorInterface::variantUrl()` (bound
  by installing `rasuvaeff/yii3-filestorage-web`) → null. A private
  filesystem store now gets URLs instead of "write your own controller". #2
- `UnknownPresetException` extends core's `UnresolvableVariantException`. #2
- Requires `rasuvaeff/yii3-filestorage: ^0.2`.

## 0.1.0 — 2026-10-28

First release. Tracks `rasuvaeff/yii3-filestorage` `0.x`: the API settles
together with core's while the family is built out.

- Initial release: named, versioned derivative presets (`Preset`,
  `PresetRegistry`, `Format`, `Fit`) over the core derivative-object
  capability.
- `Derivatives` facade: lazy generation under a blob-scoped stampede lock
  (`ensure`), `stream`, policy-gated `urlFor`, `exists`, `descriptor`.
- `GdImageProcessor` and `ImagickImageProcessor` behind
  `ImageProcessorInterface`, with shared pure geometry (`TargetSize`) and
  byte/pixel decompression-bomb guards before every decode;
  `CompositeImageProcessor::fromAvailable()` picks by loaded extensions.
- `EnshrinedSvgSanitizer`: enshrined/svg-sanitize (`^1.1.1` — `<=0.22.0`
  carries unpatched DTD-entity XSS and `<use>` nesting-DoS CVEs) plus byte
  cap, element-count cap and a post-pass removing
  `foreignObject`/`animate*`/`set`/`mpath`.
- Contained output never exceeds `Preset::MAX_DIMENSION` on a computed
  side: a one-sided upscale preset or a source wider than the cap shrinks
  the whole box proportionally instead of handing the processors a canvas
  outside the memory grant.
- PNG `quality` maps onto zlib effort in the same direction as the lossy
  formats: a higher quality is a smaller file, matching Imagick's
  compression-quality semantics for one preset across processors.
- `filestorage:warm` console command: resumable eager generation through the
  same locked path as lazy.
- Re-encode-on-upload privacy decorator shipped as an executable example.
