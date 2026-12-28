# AGENTS.md — yii3-filestorage-images

Guidance for AI agents working on this package. Read before changing code.

## What this is

Named-preset image derivatives (thumbnails, previews, posters) for
`rasuvaeff/yii3-filestorage`. Public API: the `Derivatives` facade
(`ensure` / `stream` / `urlFor` / `exists` / `descriptor`), `Preset` +
`PresetRegistry` + `Format` + `Fit`, `ImageProcessorInterface` with GD /
Imagick / composite implementations, `SvgSanitizerInterface` with
`EnshrinedSvgSanitizer`, and the `filestorage:warm` console command.
Namespace `Rasuvaeff\Yii3FilestorageImages`.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **Derivatives are named, versioned presets — never free-form dimensions or
   caller-supplied paths.** A preset name reaches the filesystem only through
   the core `DerivativeDescriptor`, the preset `version` is part of the
   physical name (changing options without bumping `version` serves stale
   objects), and every decode is preceded by the byte + header-pixel guards.
   A rendition must stay a pure function of original bytes + preset version:
   under dedup it lives beside the shared stored object. Never build a
   derivative path here: the store's layout (`layout()->derivativePath()`)
   names it, and the generation lock is keyed by that path.
4. **Preserve the public contract.** Update README + tests with any API change.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make build
make cs-fix
make psalm
make test
make test-images
make test-coverage
make mutation
make release-check
```

`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver;
both additionally compile **gd + imagick** (like `make test-images`),
because the processor tests throw `SkipTest` without them — a coverage
or mutation run that skips them measures a different package than CI
does. Run `make test-images` whenever a processor changes.

Under `composer mutation` (it sets `MUTATION_RUN=1`) three tests with broken
PDFs are skipped: ghostscript writes to the STDERR it inherits, and Infection
aborts its initial run on any STDERR output. A new test that makes ghostscript
fail needs the same guard; one that renders a valid page does not. Infection
sets its own `INFECTION` variable for mutant processes only, not for that run.

## Invariants & gotchas

- The composer:2 image ships neither gd nor imagick. `psalm.xml` therefore
  loads `stubs/gd.phpstub` and `stubs/imagick.phpstub`; if you call a new
  Imagick method, add it to the stub. Never reference `IMG_*` constants in a
  class-constant initializer — they exist only when ext-gd is loaded, and the
  class would fatal on `supports()` (that is why `GdImageProcessor::typeBit()`
  is a method).
- `Imagick::autoOrientImage()` does not exist in every imagick build —
  orientation is applied manually via `getImageOrientation()` +
  `flopImage()`/`rotateImage()`. Do not "simplify" it back.
- The generation lock name is `filestorage-images:` + sha256 of the store name
  + the rendition path from
  `layout()->derivativePath(new StoredObjectId($file->relativePath), $descriptor)`.
  Keyed by the *physical* rendition on purpose: deduplicated logical rows, and
  flat-layout rows whose originals differ only in extension, write one object
  and must share one lock. Never key it by `BlobId` + descriptor filename.
- **Imagick reads one frame, by filename selector.** `setFilename('<CODER>:source[0]')`
  before `pingImageBlob()`/`readImageBlob()`; the blob API's second argument
  ignores `[0]` (measured: 30 frames decoded). Reset the filename right after
  the read — the coder prefix otherwise wins over `setImageFormat()` and every
  rendition comes out in the source's format. The ping checks frame *and*
  canvas (review 1.0 A4: GIF 1x1 screen over a 4000x4000 frame). In front of
  it `SourceGuard::dimensions()` walks GIF blocks (core pass 2 N1): a frame
  outside the logical screen is refused for both processors, unknown bytes are
  skipped as IM/libgd skip them; the ping's frame branch is now unreachable for
  GIF (kept as defence in depth). GD sizes from `imagesx()/imagesy()`. Resource
  limits are process-wide: only lowered, only around the read, restored in
  `finally`; AREA is not used, and MEMORY alone refuses nothing — past it
  IM spills to disk (see the memory budget below). LISTLENGTH must be 2, not 1
  (IM refuses a list reaching it).
  The narrowing is skipped under ZTS (`PHP_ZTS`): the limits are shared by
  every thread (review 1.0 pass 2, N9).
- **The memory budget is two limits, held to the encode.**
  `Processing\ImagickMemoryBudget` (`maxMemoryBytes` on both Imagick
  processors, params `maxImagickMemoryBytes`, default 768 MiB) lowers MEMORY
  to the budget and DISK to 0 *when DISK is unbounded*; a finite DISK
  (`policy.xml` on Debian/Ubuntu) is kept, so those installations spill as
  before. Never narrow it to the read: a crop to a smaller window, a turn or
  a mirror keeps a second copy of the frame
  (`theBudgetCoversTheCropsSecondCopy`,
  `aStepThatCopiesTheFrameStillCountsAgainstTheBudget`). Measured on
  IM 7.1.2 Q16-HDRI: 12–20 bytes per pixel per copy; a 449-byte PDF takes
  1.07 GB and exit 137 in a 1 GiB container, with the budget — a refusal
  at 474 MB. The verdict is `CacheError` (445) while the budget lowered
  something → `UnsupportedSourceException` (remembered). IM 6 reports a
  read-time refusal of a palette image or a GIF as code 1 / 400: that stays a
  transient failure — so the budget tests use a truecolor source. Skipped
  under ZTS like the read narrowing. Do not lower the default
  `maxSourcePixels` to "match" the budget without the owner's decision.
- **A crop to the whole frame is not made** (`Processing\ImagickCrop`, both
  Imagick processors). `cropImage()` always copies, also when the window is
  everything, and that copy was the peak: 39.7 MP palette PNG 1239 → 647 MB,
  JPEG 941 → 502 MB. Skipped only when the window has the frame's size **and**
  the frame sits at its page's origin: ImageMagick crops in page coordinates,
  so for a frame placed off its page's origin the same geometry *trims* the
  frame by the offset (60x40 at +10+20 → 50x20). Since 0.11 the processors do
  not bring such a frame to the crop (next item); the check stays in the
  helper.
  `FullFrameCropTest` compares every case, decoded pixel for pixel, with
  `tests/Support/CroppingReference` — a frozen copy of the pipeline that
  always crops; keep it a copy, never a call into `src`. Not skippable, each
  measured: the turn/mirror by EXIF orientation (two copies, 24 MB per MP),
  a crop to a smaller window, and IM 7's re-allocation of the frame when a
  PNG's alpha channel turns up during the read (RGBA PNG and ghostscript's
  page: 12 + 16 bytes per pixel). Turning after the resize would save the
  copy but is not bit-identical — it needs a preset version decision. The
  budget tests add `Imagick::getResource(MEMORY)` to the budget: the limit is
  the process total, and a failed test elsewhere may still hold pixels.
- **A frame is the image before anything is cropped.** Right after the read
  `ImagickImageProcessor` places a GIF frame on its logical screen
  (`placeOnCanvas()`, transparent around it — what a browser shows; IM's
  `coalesceImages()` would fill it with the background colour) and then drops
  every page geometry with `setImagePage(0, 0, 0, 0)`. Two reasons, both
  measured: `extentImage()` leaves a made-up page (100x80 came back as
  167x160+17+33), and ImageMagick writes its virtual canvas into a PNG it
  cropped (`caNv` chunk) and reads it back as a page no viewer shows. Until
  0.11 either reached the crop and the frame was trimmed by the offset, then
  stretched. GD renders a GIF frame alone, at the frame's size — libgd does
  not expose the offset; keep the README row saying so.
- **`supports()` takes the preset and has no fallback.** The built-in
  processors answer by `TargetSize::handles($preset->fit)` — a *list* of the
  fits implemented — plus the format the extension encodes;
  `TargetSize::calculate()` is a `match` without a default. Adding a `Fit`
  case fails `everyFitTheEnumHasIsImplemented` and psalm before it can render
  as `contain`. Never add a `default`.
- **Pixel stability is a promise** (README "What a preset version promises",
  `Preset` docblock). Within a major version, do not change the pixels an
  existing preset version renders unless it is a security or correctness fix;
  such a change gets its own CHANGELOG bullet starting **Renditions:**; never
  add code that regenerates or deletes stored renditions. Anything else that
  moves pixels (filter, encoder options, operation order — see the
  turn-after-resize note above) waits for a major. `FullFrameCropTest` and
  `CroppingReference` are how "no pixel moved" is proved; a deliberate change
  updates the reference in the same commit and says why.
- **Lock waits are durations.** `lockTimeout` / `warmLockTimeout` are ISO 8601
  strings in params and `?DateInterval` in the constructors (null = PT10S /
  PT1M; never `new DateInterval()` as a promoted default — roave reports it
  SKIPPED). `LockTimeout::seconds()` turns them into the whole seconds
  `MutexInterface::acquire()` takes and refuses months, years, fractions and
  inverted spans; `LockTimeout::fromParam()` is called at the top of
  `config/di.php` so an integer left from before 0.11 stops the boot, by key.
- **`filestorage:warm` follows the family's command contract** without using
  core's `Command\Json` / `Command\Numbers` (core-internal): `--limit` is a
  positive whole number (`InvalidOptionException`, exact message pinned);
  `--format=json` prints one object with `ok`, `errors`, `files`,
  `generated`, `existing`, `skipped`, `failed`, `nextCursor`, `log` — every
  key, every time, including on a refusal and when the run dies (then the
  object goes out before the rethrow). `errors` is for refusals and what
  killed the run; a failed rendition is `failed` + a `log` line.
- **ImageMagick's WebP coder ignores `[0]`** and decodes every frame
  (measured, pass 2 N2). An animated WebP is cut down to its first `ANMF`
  frame by `Processing\WebpFirstFrame` (container walk, no decoding) and
  decoded as a still, then placed on its canvas. Never "fix" it by raising
  LISTLENGTH: that decodes the whole animation under a cap that measures one
  frame.
- **ImageMagick `PolicyError` (code 499) is `UnsupportedSourceException`**
  (`Processing\ImagickFailure`), tested in a child process with
  `MAGICK_CONFIGURE_PATH` (`tests/Support/ImagickPolicy.php`): the policy is
  read once at start-up.
- **The PDF ping is not a bound.** ImageMagick reads the page box from the
  file's raw text: the largest direct MediaBox (pinned by
  `theRenderGeometryIsTheLargestPageBoxInTheDocument`), blind to an indirect
  `/MediaBox`, compressed object streams and `/UserUnit` (pass 2 N1: a 6000 pt
  page pinged as letter, OOM-killed a 1 GB worker). The bound is
  `setOption('pdf:fit-page', '<ping w>x<ping h>')` (geometry in points; works
  on IM 6.9 and 7) plus `assertWithin()` after the read. Never drop either.
- **Failure cache.** Only `UnsupportedSourceException`, a non-transient
  `ProcessingFailedException` and core's `SizeLimitExceededException` from
  `process()`/`writeDerivative()` are remembered — the last one wrapped into
  `DerivativeGenerationException` (core's as `previous`) before it leaves
  `ensure()`, so a fresh and a replayed one are the same class and
  `Srcset::for()` skips the preset — never a missing original, a
  `StoreException` or `ProcessingFailedException::transient()` (stalled
  stream, spool, GD allocation/encode, ImageMagick codes other than
  CorruptImage/Coder/Delegate 325/350/415/425/450 — `ImagickFailure`; 415 is
  gs refusing a broken PDF, remembered so gs is not re-run per request). Checked before the
  lock, after losing it, and under it. Every cache call is wrapped: a throwing
  cache is a miss / no-op (pass 2 N7). Key: `fsimg.failed.` + 48 hex of sha256
  of store, rendition path, `updatedAt`, content hash — 61 chars, PSR-16
  portable (≤ 64, no `:`, no `-`).
- `filestorage:warm` sets `Last id` — and `nextCursor.after` — only after all
  presets of a file were attempted (pass 2 N16).
- `ImageMetadataStorage` implements core's `ProxyUrlAwareStorageInterface` by
  handing `withProxyUrls()` on; a new decorator of the facade must do the
  same, or the tenant-pinned link ends at it.
- `FlysystemStore` does not implement `DerivativeAwareStoreInterface` — keep
  every doc saying so (README EN/RU, llms.txt, SKILL.md; review 1.0 A6).
- `ThrowWithPreviousExceptionRector` is skipped in `rector.php`: it adds
  `code: $e->getCode()` (an int|string psalm rejects and a behaviour change).
  Same skip as the `*-db` packages.
- ext-gd / ext-imagick are `suggest`, not `require`; the symbols they provide
  are whitelisted in `composer-require-checker.json`.
- `config/di.php` deliberately does not bind `MutexFactoryInterface` — the
  application picks the mutex driver, like it picks the store backend.
  `ConfigWiringTest` guards the "binds only its own services" rule.
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types.
- `examples/` is part of the public contract: keep scripts runnable and update
  `examples/README.md` when example usage changes.
- **CI workflows are SHA-pinned.** Every `uses:` in `.github/workflows/*.yml`
  references a 40-char commit SHA with a `# vN` trailing comment
  (e.g. `actions/checkout@<sha> # v4`). Never revert to floating `@vN` tags.
  Updates go through Dependabot, which bumps the SHA and preserves the comment.
  Workflows also carry `permissions: { contents: read }` at workflow level and
  `persist-credentials: false` on every `actions/checkout` step. Verify with
  `zizmor --persona=auditor .github/` — must report no `unpinned-uses`,
  `excessive-permissions`, or `artipacked` findings.

## When you finish

- Update `README.md` **and `README.ru.md`** (both languages, same commit;
  and `examples/` if usage changed); update `CHANGELOG.md` when releasing.
- Re-run `composer build` and `make test-images`; if the change affects public
  API or release safety, also run `make release-check`. Paste the output.
