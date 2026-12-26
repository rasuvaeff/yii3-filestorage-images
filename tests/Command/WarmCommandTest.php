<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Tests\Command;

use DateInterval;
use Nyholm\Psr7\Factory\Psr17Factory;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3Filestorage\Command\GcCommand;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Policy\DeliveryPolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Store\FileSystem\FileSystemStore;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Rasuvaeff\Yii3Filestorage\Test\MemoryRepository;
use Rasuvaeff\Yii3FilestorageImages\Command\WarmCommand;
use Rasuvaeff\Yii3FilestorageImages\Derivatives;
use Rasuvaeff\Yii3FilestorageImages\Format;
use Rasuvaeff\Yii3FilestorageImages\Preset;
use Rasuvaeff\Yii3FilestorageImages\PresetRegistry;
use Rasuvaeff\Yii3FilestorageImages\Processing\ImageProcessorInterface;
use Rasuvaeff\Yii3FilestorageImages\Processing\ProcessedImage;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\DerivativeAwareMemoryStore;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\Doubles;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\Fixtures;
use Rasuvaeff\Yii3FilestorageImages\Tests\Support\MemoryMaintenanceRepository;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Tester\CommandTester;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;
use Yiisoft\Files\FileHelper;
use Yiisoft\Test\Support\Clock\StaticClock;

use function Rasuvaeff\Understudy\verify;
use function Rasuvaeff\Understudy\when;

#[Test]
#[Covers(WarmCommand::class)]
final class WarmCommandTest
{
    public function warmsEveryConfiguredPresetForEveryFile(): void
    {
        $store = $this->storeWith('file-1', 'file-2');
        $tester = $this->tester($store, files: [
            Fixtures::file(id: 'file-1'),
            Fixtures::file(id: 'file-2'),
        ]);

        Assert::same($tester->execute([]), 0);
        Assert::string($this->display($tester))->contains(
            '[OK] Files: 2. Renditions: 4 generated, 0 already present, 0 skipped, 0 failed.',
        );
        Assert::same(\count($store->derivativeWrites), 4);
    }

    /**
     * A preset above version 1 has older physical objects behind it: the run
     * says so, because nothing collects them while the file lives — warming
     * deliberately does not delete anything.
     */
    public function aVersionedPresetIsFlaggedWithItsVersion(): void
    {
        $store = $this->storeWith('file-1');
        $tester = $this->tester($store, files: [Fixtures::file(id: 'file-1')], presets: new PresetRegistry([
            new Preset(name: 'thumb', format: Format::Webp, width: 100, version: 2),
        ]));

        Assert::same($tester->execute([]), 0);
        $display = $this->display($tester);
        Assert::string($display)->contains('thumb (v2)');
        Assert::string($display)->contains('stay in the store until their file is removed');
        Assert::string($display)->contains('filestorage:gc --orphans does not collect them');

        // Version 1 — the only one — is not flagged: there is nothing older.
        $fresh = $this->tester($this->storeWith('file-1'), files: [Fixtures::file(id: 'file-1')]);
        $fresh->execute([]);
        Assert::false(str_contains($this->display($fresh), 'Presets above version 1'));
    }

    /**
     * The claim itself, against core's `gc`: the README used to send the
     * operator to `gc --orphans` for superseded renditions. A rendition of any
     * version belongs to the file it lies beside — it goes with the file.
     */
    public function gcKeepsASupersededRenditionWhileItsFileLives(): void
    {
        $base = sys_get_temp_dir() . '/superseded-' . bin2hex(random_bytes(6));
        $factory = new Psr17Factory();
        $store = new FileSystemStore('memory', $base . '/root', $factory, quarantinePath: $base . '/quarantine');
        $repository = new MemoryRepository();
        $file = Fixtures::file(id: 'file-1');
        $directory = $base . '/root/' . $file->directory();

        try {
            $repository->save($file);
            FileHelper::ensureDirectory($directory);
            foreach ([basename($file->relativePath), 'thumb-v1.webp', 'thumb-v2.webp'] as $name) {
                file_put_contents($directory . '/' . $name, 'bytes');
                touch($directory . '/' . $name, Fixtures::now()->getTimestamp() - 86_400);
            }
            $gc = new CommandTester(new GcCommand(new StoreRegistry([$store]), $repository, new StaticClock(Fixtures::now())));

            Assert::same($gc->execute(['--orphans' => true, '--apply' => true]), 0);
            Assert::true(is_file($directory . '/thumb-v1.webp'), 'the superseded rendition belongs to a live file');

            $repository->delete($file->id);

            Assert::same($gc->execute(['--orphans' => true, '--apply' => true]), 0);
            Assert::false(is_file($directory . '/thumb-v1.webp'), 'and goes with it');
            Assert::false(is_file($directory . '/thumb-v2.webp'));
        } finally {
            FileHelper::removeDirectory($base);
        }
    }

    public function warmingTwiceGeneratesNothingNew(): void
    {
        $store = $this->storeWith('file-1');
        $files = [Fixtures::file(id: 'file-1')];

        $this->tester($store, files: $files)->execute([]);
        $tester = $this->tester($store, files: $files);

        Assert::same($tester->execute([]), 0);
        Assert::string($this->display($tester))->contains('0 generated, 2 already present');
    }

    public function presetOptionNarrowsTheWork(): void
    {
        $store = $this->storeWith('file-1');
        $tester = $this->tester($store, files: [Fixtures::file(id: 'file-1')]);

        Assert::same($tester->execute(['--preset' => ['thumb']]), 0);
        Assert::string($this->display($tester))->contains('1 generated');
        Assert::same(\count($store->derivativeWrites), 1);
    }

    public function unknownPresetOptionFailsBeforeTouchingAnything(): void
    {
        $store = $this->storeWith('file-1');
        $tester = $this->tester($store, files: [Fixtures::file(id: 'file-1')]);

        Assert::same($tester->execute(['--preset' => ['nope']]), 1);
        Assert::string($this->display($tester))->contains('Unknown preset "nope"');
        Assert::same($store->derivativeWrites, []);
    }

    public function unsupportedFilesAreSkipsNotFailures(): void
    {
        $store = $this->storeWith('file-1');
        $tester = $this->tester($store, files: [
            Fixtures::file(id: 'file-1'),
            Fixtures::file(id: 'file-2', mimeType: 'application/pdf'),
        ], processor: Doubles::processor(supports: false));

        // Nothing is supported, so everything is a skip — and skips exit 0.
        Assert::same($tester->execute([]), 0);
        Assert::string($this->display($tester))->contains('0 generated, 0 already present, 4 skipped, 0 failed');
    }

    public function missingBytesAreFailuresAndFailTheRun(): void
    {
        // file-2's row exists but its object does not.
        $store = $this->storeWith('file-1');
        $tester = $this->tester($store, files: [
            Fixtures::file(id: 'file-1'),
            Fixtures::file(id: 'file-2'),
        ]);

        Assert::same($tester->execute([]), 1);
        Assert::string($this->display($tester))->contains(
            '[WARNING] Files: 2. Renditions: 2 generated, 0 already present, 0 skipped, 2 failed.',
        );
        Assert::string($this->display($tester))->contains('failed: file-2');
    }

    public function repeatingThePresetOptionAsksForEveryNamedPreset(): void
    {
        $store = $this->storeWith('file-1');
        $tester = $this->tester($store, files: [Fixtures::file(id: 'file-1')]);

        Assert::same($tester->execute(['--preset' => ['thumb', 'poster']]), 0);
        Assert::string($this->display($tester))->contains('2 generated');
        Assert::same(\count($store->derivativeWrites), 2);
    }

    public function limitAndAfterPageThroughTheRepository(): void
    {
        $store = $this->storeWith('file-1', 'file-2', 'file-3');
        $files = [
            Fixtures::file(id: 'file-1'),
            Fixtures::file(id: 'file-2'),
            Fixtures::file(id: 'file-3'),
        ];

        $first = $this->tester($store, files: $files);
        Assert::same($first->execute(['--limit' => '2', '--preset' => ['thumb']]), 0);
        Assert::string($this->display($first))->contains('Files: 2.');
        Assert::string($this->display($first))->contains('Last id: file-2');

        $second = $this->tester($store, files: $files);
        Assert::same($second->execute(['--after' => 'file-2', '--preset' => ['thumb']]), 0);
        Assert::string($this->display($second))->contains('Files: 1.');
        Assert::string($this->display($second))->contains('Last id: file-3');
    }

    /**
     * A page is never asked for zero or two files when the limit says one.
     */
    public function aLimitOfOneWarmsOneFile(): void
    {
        $store = $this->storeWith('file-1', 'file-2');

        $one = $this->tester($store, files: [Fixtures::file(id: 'file-1'), Fixtures::file(id: 'file-2')]);
        Assert::same($one->execute(['--limit' => '1', '--preset' => ['thumb']]), 0);
        Assert::string($this->display($one))->contains('Files: 1.');
        Assert::string($this->display($one))->contains('Last id: file-1');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedLimitProvider(): iterable
    {
        yield 'zero' => ['0'];
        yield 'zeros' => ['00'];
        yield 'a negative number' => ['-1'];
        yield 'a word' => ['all'];
        yield 'a fraction' => ['1.5'];
        yield 'an exponent' => ['1e3'];
        yield 'a sign' => ['+5'];
        yield 'a space before the number' => [' 5'];
        yield 'a line break after the number' => ["5\n"];
        yield 'nothing' => [''];
        yield 'more digits than an integer holds' => ['9999999999999999999'];
    }

    /**
     * The family's command contract (core 0.11): `--limit` is a positive
     * whole number. Zero and anything else are refused rather than clamped —
     * `--limit=0` used to warm one file, and so did a typo — before a single
     * rendition is touched, in either output format.
     */
    #[DataProvider('refusedLimitProvider')]
    public function aLimitThatIsNotAPositiveWholeNumberIsRefused(string $limit): void
    {
        $store = $this->storeWith('file-1', 'file-2');

        foreach ([[], ['--format' => 'json']] as $format) {
            $tester = $this->tester($store, files: [Fixtures::file(id: 'file-1'), Fixtures::file(id: 'file-2')]);

            try {
                $tester->execute(['--limit' => $limit] + $format);
                Assert::fail('the limit must be refused');
            } catch (InvalidOptionException $e) {
                Assert::same($e->getMessage(), "--limit must be a positive whole number, got \"{$limit}\"");
            }
            Assert::same($tester->getDisplay(), '');
        }

        Assert::same($store->derivativeWrites, []);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function refusedLimitTypeProvider(): iterable
    {
        yield 'true' => [true, '1'];
        yield 'a float that is a whole number' => [2.0, '2'];
        yield 'a list' => [['5'], 'array'];
    }

    /**
     * A caller that builds the input in code can hand over anything. Only a
     * string or an integer is read as a number: `true` is not one file.
     */
    #[DataProvider('refusedLimitTypeProvider')]
    public function aLimitThatIsNotANumberAtAllIsRefused(mixed $limit, string $shown): void
    {
        $store = $this->storeWith('file-1', 'file-2');
        $tester = $this->tester($store, files: [Fixtures::file(id: 'file-1'), Fixtures::file(id: 'file-2')]);

        try {
            $tester->execute(['--limit' => $limit]);
            Assert::fail('the limit must be refused');
        } catch (InvalidOptionException $e) {
            Assert::same($e->getMessage(), "--limit must be a positive whole number, got \"{$shown}\"");
        }
        Assert::same($store->derivativeWrites, []);
    }

    /** An integer from a caller in code is the number it is. */
    public function anIntegerLimitIsItsNumber(): void
    {
        $store = $this->storeWith('file-1', 'file-2');
        $tester = $this->tester($store, files: [Fixtures::file(id: 'file-1'), Fixtures::file(id: 'file-2')]);

        Assert::same($tester->execute(['--limit' => 1, '--preset' => ['thumb']]), 0);
        Assert::string($this->display($tester))->contains('Files: 1.');
    }

    /** Leading zeros are digits: `007` is seven. */
    public function aLimitWithLeadingZerosIsItsNumber(): void
    {
        $store = $this->storeWith('file-1', 'file-2');
        $tester = $this->tester($store, files: [Fixtures::file(id: 'file-1'), Fixtures::file(id: 'file-2')]);

        Assert::same($tester->execute(['--limit' => '007', '--preset' => ['thumb']]), 0);
        Assert::string($this->display($tester))->contains('Files: 2.');
    }

    /**
     * `--format=json`: one object on stdout and nothing else, with the same
     * keys whatever happened — the family's `ok`, `errors`, `nextCursor` and
     * `log` beside this command's counts. What text mode would have printed
     * is in `log`.
     */
    public function theJsonReportCarriesEveryKey(): void
    {
        $store = $this->storeWith('file-1', 'file-2');
        $tester = $this->tester($store, files: [Fixtures::file(id: 'file-1'), Fixtures::file(id: 'file-2')]);

        Assert::same($tester->execute(['--format' => 'json']), 0);

        $report = $this->report($tester);
        Assert::same(
            array_keys($report),
            ['ok', 'errors', 'files', 'generated', 'existing', 'skipped', 'failed', 'nextCursor', 'log'],
        );
        Assert::same(
            array_diff_key($report, ['log' => true]),
            [
                'ok' => true,
                'errors' => [],
                'files' => 2,
                'generated' => 4,
                'existing' => 0,
                'skipped' => 0,
                'failed' => 0,
                'nextCursor' => null,
            ],
        );
        $log = implode(' ', array_map(strval(...), \is_array($report['log']) ? $report['log'] : []));
        Assert::string($log)->contains('Last id: file-2');
        Assert::string($log)->contains('Renditions: 4 generated');
        // One line: the object, and nothing before or after it.
        Assert::same(substr_count(trim($tester->getDisplay()), "\n"), 0);
    }

    /**
     * @return iterable<string, array{string, array{store: null, after: string}|null, int}>
     */
    public static function cursorProvider(): iterable
    {
        yield 'rows are left behind the limit' => ['1', ['store' => null, 'after' => 'file-1'], 1];
        yield 'the limit was exactly the rows there are' => ['3', null, 3];
        yield 'the rows ran out before the limit' => ['10', null, 3];
        yield 'one row is left' => ['2', ['store' => null, 'after' => 'file-2'], 2];
    }

    /**
     * `nextCursor` is the options that resume the run — `{store, after}`, the
     * shape every command of the family uses; a walk over file rows has no
     * store to name — and null once the last row was seen, also when the
     * limit was exactly the number of rows.
     *
     * @param array{store: null, after: string}|null $cursor
     */
    #[DataProvider('cursorProvider')]
    public function theCursorNamesWhereTheNextRunStarts(string $limit, ?array $cursor, int $files): void
    {
        $ids = ['file-1', 'file-2', 'file-3'];
        $rows = array_map(static fn(string $id): File => Fixtures::file(id: $id), $ids);

        $json = $this->tester($this->storeWith(...$ids), files: $rows);
        Assert::same($json->execute(['--format' => 'json', '--limit' => $limit, '--preset' => ['thumb']]), 0);
        $report = $this->report($json);
        Assert::same([$report['nextCursor'], $report['files']], [$cursor, $files]);

        // Text mode says the same in words — or says nothing.
        $text = $this->tester($this->storeWith(...$ids), files: $rows);
        $text->execute(['--limit' => $limit, '--preset' => ['thumb']]);
        Assert::same(
            str_contains($this->display($text), 'Stopped at --limit. Resume with --after=' . ($cursor['after'] ?? '')),
            $cursor !== null,
        );
        Assert::same(str_contains($this->display($text), 'Stopped at --limit'), $cursor !== null);
    }

    /** The cursor is what `--after` takes: the next run starts behind it. */
    public function theCursorResumesTheRun(): void
    {
        $ids = ['file-1', 'file-2', 'file-3'];
        $rows = array_map(static fn(string $id): File => Fixtures::file(id: $id), $ids);
        $store = $this->storeWith(...$ids);

        $first = $this->tester($store, files: $rows);
        $first->execute(['--format' => 'json', '--limit' => '2', '--preset' => ['thumb']]);
        $cursor = $this->report($first);
        Assert::true(\is_array($cursor['nextCursor']));

        $second = $this->tester($store, files: $rows);
        $second->execute(['--format' => 'json', '--after' => $cursor['nextCursor']['after'], '--preset' => ['thumb']]);
        $report = $this->report($second);

        Assert::same([$report['files'], $report['generated'], $report['nextCursor']], [1, 1, null]);
        Assert::same(\count($store->derivativeWrites), 3);
    }

    /**
     * A refusal has the same keys: `ok` false, the reason in `errors`, the
     * counts at zero.
     */
    public function anUnknownPresetIsARefusalInTheJsonReport(): void
    {
        $store = $this->storeWith('file-1');
        $tester = $this->tester($store, files: [Fixtures::file(id: 'file-1')]);

        Assert::same($tester->execute(['--format' => 'json', '--preset' => ['nope']]), 1);

        $report = $this->report($tester);
        Assert::true(\is_array($report['errors']));
        Assert::same(
            array_keys($report),
            ['ok', 'errors', 'files', 'generated', 'existing', 'skipped', 'failed', 'nextCursor', 'log'],
        );
        Assert::same(\count($report['errors']), 1);
        Assert::string((string) $report['errors'][0])->contains('Unknown preset "nope"');
        Assert::same(
            array_diff_key($report, ['log' => true, 'errors' => true]),
            ['ok' => false, 'files' => 0, 'generated' => 0, 'existing' => 0, 'skipped' => 0, 'failed' => 0, 'nextCursor' => null],
        );
        Assert::same($store->derivativeWrites, []);
    }

    /**
     * A rendition that failed is a count and a line of the log, not an
     * entry of `errors` — those say why the command could not run — and it
     * makes the run not `ok`. A skip does not.
     */
    public function failedRenditionsMakeTheRunNotOk(): void
    {
        // file-2's row exists but its object does not.
        $failing = $this->tester($this->storeWith('file-1'), files: [
            Fixtures::file(id: 'file-1'),
            Fixtures::file(id: 'file-2'),
        ]);
        Assert::same($failing->execute(['--format' => 'json', '--preset' => ['thumb']]), 1);
        $report = $this->report($failing);
        Assert::true(\is_array($report['log']));
        Assert::same(
            array_diff_key($report, ['log' => true]),
            [
                'ok' => false,
                'errors' => [],
                'files' => 2,
                'generated' => 1,
                'existing' => 0,
                'skipped' => 0,
                'failed' => 1,
                'nextCursor' => null,
            ],
        );
        Assert::string(implode(' ', array_map(strval(...), $report['log'])))->contains('failed: file-2 thumb');

        $skipping = $this->tester(
            $this->storeWith('file-1'),
            files: [Fixtures::file(id: 'file-1')],
            processor: Doubles::processor(supports: false),
        );
        Assert::same($skipping->execute(['--format' => 'json', '--preset' => ['thumb']]), 0);
        $report = $this->report($skipping);
        Assert::same([$report['ok'], $report['skipped'], $report['failed']], [true, 1, 0]);
    }

    /** Nothing to warm is not a failure, in JSON either. */
    public function noConfiguredPresetsIsAnOkJsonReport(): void
    {
        $tester = $this->tester(
            $this->storeWith('file-1'),
            files: [Fixtures::file(id: 'file-1')],
            presets: new PresetRegistry(),
        );

        Assert::same($tester->execute(['--format' => 'json']), 0);
        $report = $this->report($tester);
        Assert::true(\is_array($report['log']));
        Assert::same(
            array_diff_key($report, ['log' => true]),
            [
                'ok' => true,
                'errors' => [],
                'files' => 0,
                'generated' => 0,
                'existing' => 0,
                'skipped' => 0,
                'failed' => 0,
                'nextCursor' => null,
            ],
        );
        Assert::string(implode(' ', array_map(strval(...), $report['log'])))->contains('No presets are configured');
    }

    /**
     * A run that dies still dies — but in JSON mode not silently: the object
     * goes out first, with what killed it in `errors` and, as `nextCursor`,
     * the last file whose presets were all attempted (N16).
     */
    public function aRunThatDiesStillReportsWhereToResume(): void
    {
        $calls = 0;
        $processor = Understudy::for(ImageProcessorInterface::class);
        when(fn() => $processor->supports(Arg::any(), Arg::any()))->returns(true);
        when(fn() => $processor->process(Arg::any(), Arg::any(), Arg::any()))
            ->answers(static function () use (&$calls): ProcessedImage {
                if (++$calls === 4) {
                    throw new \Error('engine bug');
                }

                return new ProcessedImage(stream: (new Psr17Factory())->createStream('x'), width: 1, height: 1);
            });
        $tester = $this->tester(
            $this->storeWith('file-1', 'file-2'),
            files: [Fixtures::file(id: 'file-1'), Fixtures::file(id: 'file-2')],
            processor: $processor,
        );

        try {
            $tester->execute(['--format' => 'json']);
            Assert::fail('the error must propagate');
        } catch (\Error $e) {
            Assert::same($e->getMessage(), 'engine bug');
        }

        $report = $this->report($tester);
        Assert::same(
            array_diff_key($report, ['log' => true]),
            [
                'ok' => false,
                'errors' => ['Error: engine bug'],
                'files' => 2,
                'generated' => 3,
                'existing' => 0,
                'skipped' => 0,
                'failed' => 0,
                'nextCursor' => ['store' => null, 'after' => 'file-1'],
            ],
        );
    }

    /** Dying before the first file is finished leaves no cursor: start over. */
    public function aRunThatDiesOnItsFirstFileReportsNoCursor(): void
    {
        $tester = $this->tester(
            $this->storeWith('file-1'),
            files: [Fixtures::file(id: 'file-1')],
            processor: Doubles::failingProcessor(new \Error('engine bug')),
            presets: new PresetRegistry([new Preset(name: 'thumb', format: Format::Webp, width: 100)]),
        );

        try {
            $tester->execute(['--format' => 'json']);
            Assert::fail('the error must propagate');
        } catch (\Error) {
        }

        $report = $this->report($tester);
        Assert::same([$report['ok'], $report['nextCursor']], [false, null]);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function textFormatProvider(): iterable
    {
        yield 'no format' => [[]];
        yield 'text' => [['--format' => 'text']];
        yield 'a format this command does not have' => [['--format' => 'xml']];
    }

    /**
     * Text is what is printed unless JSON was asked for by name.
     *
     * @param array<string, string> $format
     */
    #[DataProvider('textFormatProvider')]
    public function anythingButJsonPrintsText(array $format): void
    {
        $tester = $this->tester($this->storeWith('file-1'), files: [Fixtures::file(id: 'file-1')]);

        Assert::same($tester->execute($format), 0);
        Assert::string($this->display($tester))->contains('[OK] Files: 1.');
        // No object anywhere in it — not in front, and not after the text.
        Assert::false(str_contains($tester->getDisplay(), '"nextCursor"'));
        Assert::false(str_contains($tester->getDisplay(), '{'));
    }

    /**
     * The object is written as it is: a slash in a value stays a slash (no
     * `\/`), and a `<tag>` in one is not read as console markup and taken
     * out of the JSON.
     */
    public function theJsonReportIsWrittenRaw(): void
    {
        $tester = $this->tester($this->storeWith('file-1'), files: [Fixtures::file(id: 'file-1')]);

        Assert::same($tester->execute(['--format' => 'json', '--preset' => ['<info>a/b</info>']]), 1);

        Assert::string($tester->getDisplay())->contains('<info>a/b</info>');
        $report = $this->report($tester);
        Assert::true(\is_array($report['errors']));
        Assert::string((string) ($report['errors'][0] ?? ''))->contains('"<info>a/b</info>"');
    }

    /**
     * When the repository runs out before the limit does, the empty page is
     * what stops the walk — not the file counter.
     */
    public function anExhaustedRepositoryEndsTheWalk(): void
    {
        $store = $this->storeWith('file-1');
        $tester = $this->tester($store, files: [Fixtures::file(id: 'file-1')]);

        Assert::same($tester->execute(['--limit' => '10', '--preset' => ['thumb']]), 0);
        Assert::string($this->display($tester))->contains('Files: 1.');
        Assert::string($this->display($tester))->contains('Last id: file-1');
    }

    public function noConfiguredPresetsIsAWarningNotAnError(): void
    {
        $store = $this->storeWith('file-1');
        $tester = $this->tester(
            $store,
            files: [Fixtures::file(id: 'file-1')],
            presets: new PresetRegistry(),
        );

        Assert::same($tester->execute([]), 0);
        Assert::string($this->display($tester))->contains('No presets are configured');
    }

    /**
     * SymfonyStyle wraps its success/warning blocks at the terminal width, so
     * the summary sentence may arrive with line breaks inside it.
     */
    /**
     * Review 1.0 #17. Only `FilestorageException` was caught: a layout's
     * `InvalidArgumentException`, a mutex driver's `RuntimeException` or a
     * stream error ended the whole run, without the "Last id" line `--after`
     * resumes from. One rendition's failure is now one failure.
     */
    public function aForeignExceptionIsOneFailureNotTheEndOfTheRun(): void
    {
        $store = $this->storeWith('file-1', 'file-2');
        $tester = $this->tester(
            $store,
            files: [Fixtures::file(id: 'file-1'), Fixtures::file(id: 'file-2')],
            processor: Doubles::failingProcessor(new \RuntimeException('mutex backend went away')),
            presets: new PresetRegistry([new Preset(name: 'thumb', format: Format::Webp, width: 100)]),
        );

        Assert::same($tester->execute([]), 1);
        $display = $this->display($tester);
        Assert::string($display)->contains('failed: file-1 thumb: mutex backend went away');
        Assert::string($display)->contains('failed: file-2 thumb');
        Assert::string($display)->contains('Last id: file-2');
        Assert::string($display)->contains('2 failed');
    }

    /**
     * An error nothing should catch still ends the run; with no file
     * finished there is no id to resume after.
     */
    public function aFatalErrorOnTheFirstFileLeavesNoLastId(): void
    {
        $tester = $this->tester(
            $this->storeWith('file-1'),
            files: [Fixtures::file(id: 'file-1')],
            processor: Doubles::failingProcessor(new \Error('engine bug')),
            presets: new PresetRegistry([new Preset(name: 'thumb', format: Format::Webp, width: 100)]),
        );

        try {
            $tester->execute([]);
            Assert::fail('the error must propagate');
        } catch (\Error $e) {
            Assert::same($e->getMessage(), 'engine bug');
        }

        // Nothing finished: a resume starts from the beginning, file-1 included.
        Assert::string($this->display($tester))->notContains('Last id');
    }

    /**
     * Review 1.0 pass 2, N16: `Last id` is the last file whose presets were
     * all attempted. A run that dies on file-2's second preset must not name
     * file-2 — `--after file-2` would skip that preset for good.
     */
    public function aFatalErrorMidFileLeavesThePreviousFilesId(): void
    {
        $calls = 0;
        $processor = Understudy::for(ImageProcessorInterface::class);
        when(fn() => $processor->supports(Arg::any(), Arg::any()))->returns(true);
        when(fn() => $processor->process(Arg::any(), Arg::any(), Arg::any()))
            ->answers(static function () use (&$calls): ProcessedImage {
                if (++$calls === 4) {
                    throw new \Error('engine bug');
                }

                return new ProcessedImage(stream: (new Psr17Factory())->createStream('x'), width: 1, height: 1);
            });
        $tester = $this->tester(
            $this->storeWith('file-1', 'file-2'),
            files: [Fixtures::file(id: 'file-1'), Fixtures::file(id: 'file-2')],
            processor: $processor,
        );

        try {
            $tester->execute([]);
            Assert::fail('the error must propagate');
        } catch (\Error $e) {
            Assert::same($e->getMessage(), 'engine bug');
        }

        Assert::string($this->display($tester))->contains('Last id: file-1');
        Assert::string($this->display($tester))->notContains('Last id: file-2');
    }

    /**
     * Batch work waits for another generator longer than a request does.
     */
    public function warmWaitsForTheLockWithItsOwnPatience(): void
    {
        [$mutexes, $mutex] = Doubles::mutexes();
        $presets = new PresetRegistry([new Preset(name: 'thumb', format: Format::Webp, width: 100)]);
        $tester = new CommandTester(new WarmCommand(
            derivatives: new Derivatives(
                stores: new StoreRegistry([$this->storeWith('file-1')]),
                presets: $presets,
                processor: Doubles::processor(),
                mutexes: $mutexes,
                deliveryPolicies: new DeliveryPolicyRegistry(),
                clock: new StaticClock(Fixtures::now()),
            ),
            presets: $presets,
            repository: new MemoryMaintenanceRepository([Fixtures::file(id: 'file-1')]),
            lockTimeout: new DateInterval('PT90S'),
        ));

        $tester->execute([]);

        $waits = Arg::captor();
        verify(fn() => $mutex->acquire($waits->capture()), times: 1);
        Assert::same($waits->last(), 90);
    }

    /** Left to itself, warm waits a minute — six times a request's wait. */
    public function warmWaitsAMinuteByDefault(): void
    {
        [$mutexes, $mutex] = Doubles::mutexes();
        $presets = new PresetRegistry([new Preset(name: 'thumb', format: Format::Webp, width: 100)]);
        $tester = new CommandTester(new WarmCommand(
            derivatives: new Derivatives(
                stores: new StoreRegistry([$this->storeWith('file-1')]),
                presets: $presets,
                processor: Doubles::processor(),
                mutexes: $mutexes,
                deliveryPolicies: new DeliveryPolicyRegistry(),
                clock: new StaticClock(Fixtures::now()),
            ),
            presets: $presets,
            repository: new MemoryMaintenanceRepository([Fixtures::file(id: 'file-1')]),
        ));

        $tester->execute([]);

        $waits = Arg::captor();
        verify(fn() => $mutex->acquire($waits->capture()), times: 1);
        Assert::same($waits->last(), 60);
    }

    /**
     * A wait the mutex cannot express is refused when the command is built,
     * not at the first rendition of a long run.
     */
    public function aLockTimeoutTheMutexCannotWaitIsRefused(): void
    {
        $presets = new PresetRegistry();

        try {
            new WarmCommand(
                derivatives: new Derivatives(
                    stores: new StoreRegistry([$this->storeWith('file-1')]),
                    presets: $presets,
                    processor: Doubles::processor(),
                    mutexes: Doubles::mutexes()[0],
                    deliveryPolicies: new DeliveryPolicyRegistry(),
                    clock: new StaticClock(Fixtures::now()),
                ),
                presets: $presets,
                repository: new MemoryMaintenanceRepository(),
                lockTimeout: new DateInterval('P1M'),
            );
            Assert::fail('a month is not a wait');
        } catch (\InvalidArgumentException $e) {
            Assert::string($e->getMessage())->contains('warmLockTimeout must be a whole number of seconds');
        }
    }

    /**
     * The one object `--format=json` prints: valid JSON, an object, with the
     * keys every command of the family reports — decoded.
     *
     * @return array<string, mixed>
     */
    private function report(CommandTester $tester): array
    {
        $display = $tester->getDisplay();
        Assert::json($display)->isObject()->hasKeys(['ok', 'errors', 'nextCursor', 'log']);

        $report = json_decode($display, associative: true, flags: JSON_THROW_ON_ERROR);

        return \is_array($report) ? $report : [];
    }

    private function display(CommandTester $tester): string
    {
        return (string) preg_replace(pattern: '/\\s+/', replacement: ' ', subject: $tester->getDisplay());
    }

    private function storeWith(string ...$ids): DerivativeAwareMemoryStore
    {
        $store = new DerivativeAwareMemoryStore();
        foreach ($ids as $id) {
            $store->setObject(Fixtures::file(id: $id)->relativePath, 'original bytes');
        }

        return $store;
    }

    /**
     * @param list<File> $files
     */
    private function tester(
        DerivativeAwareMemoryStore $store,
        array $files,
        ?ImageProcessorInterface $processor = null,
        ?PresetRegistry $presets = null,
    ): CommandTester {
        $presets ??= new PresetRegistry([
            new Preset(name: 'thumb', format: Format::Webp, width: 100),
            new Preset(name: 'poster', format: Format::Jpeg, width: 1280),
        ]);

        return new CommandTester(new WarmCommand(
            derivatives: new Derivatives(
                stores: new StoreRegistry([$store]),
                presets: $presets,
                processor: $processor ?? Doubles::processor(),
                mutexes: Doubles::mutexes()[0],
                deliveryPolicies: new DeliveryPolicyRegistry(),
                clock: new StaticClock(Fixtures::now()),
            ),
            presets: $presets,
            repository: new MemoryMaintenanceRepository($files),
        ));
    }
}
