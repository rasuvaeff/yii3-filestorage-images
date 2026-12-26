<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Tests\Command;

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
use Symfony\Component\Console\Tester\CommandTester;
use Testo\Assert;
use Testo\Codecov\Covers;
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
     * A limit below one clamps to one file, and a page is never asked for
     * zero or two files when the limit says one.
     */
    public function aLimitBelowOneClampsToOneFile(): void
    {
        $store = $this->storeWith('file-1', 'file-2');

        $zero = $this->tester($store, files: [Fixtures::file(id: 'file-1'), Fixtures::file(id: 'file-2')]);
        Assert::same($zero->execute(['--limit' => '0', '--preset' => ['thumb']]), 0);
        Assert::string($this->display($zero))->contains('Files: 1.');
        Assert::string($this->display($zero))->contains('Last id: file-1');

        $one = $this->tester($store, files: [Fixtures::file(id: 'file-1'), Fixtures::file(id: 'file-2')]);
        Assert::same($one->execute(['--limit' => '1', '--preset' => ['thumb']]), 0);
        Assert::string($this->display($one))->contains('Files: 1.');
        Assert::string($this->display($one))->contains('Last id: file-1');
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
            lockTimeoutSeconds: 90,
        ));

        $tester->execute([]);

        $waits = Arg::captor();
        verify(fn() => $mutex->acquire($waits->capture()), times: 1);
        Assert::same($waits->last(), 90);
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
