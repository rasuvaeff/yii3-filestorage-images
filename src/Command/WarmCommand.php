<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Command;

use DateInterval;
use Override;
use Rasuvaeff\Yii3Filestorage\Exception\FilestorageException;
use Rasuvaeff\Yii3Filestorage\Repository\MaintenanceRepositoryInterface;
use Rasuvaeff\Yii3FilestorageImages\Derivatives;
use Rasuvaeff\Yii3FilestorageImages\Exception\UnknownPresetException;
use Rasuvaeff\Yii3FilestorageImages\Exception\UnsupportedSourceException;
use Rasuvaeff\Yii3FilestorageImages\LockTimeout;
use Rasuvaeff\Yii3FilestorageImages\PresetRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Pre-generates derivatives so the first visitor does not pay for them.
 *
 * Eager generation is opt-in and goes through {@see Derivatives::ensure()} —
 * the exact locked path lazy generation uses. There is deliberately no second
 * implementation to warm with: a preset that warms differently from how it
 * serves would be two presets pretending to be one.
 *
 * Additive and idempotent — existing renditions are skipped, so there is no
 * `--force` and no dry-run: a second run over the same range does nothing.
 * Resumable via `--after`, like every long command in the family, and with
 * the family's command contract: `--limit` is a positive whole number (zero
 * and anything else are refused, not clamped), and `--format=json` prints one
 * object with `ok`, `errors`, `nextCursor` and `log` beside the counts.
 *
 * @api
 */
#[AsCommand(name: 'filestorage:warm', description: 'Pre-generate derivative presets for stored files')]
final class WarmCommand extends Command
{
    private const int PAGE = 500;

    private const string JSON = 'json';

    private readonly DateInterval $lockTimeout;

    /**
     * @param DateInterval|null $lockTimeout How long to wait for a rendition
     *        another process is generating — longer than a request waits.
     *        Null is one minute. Whole seconds, not negative, no months or
     *        years: the mutex cannot wait anything else.
     *
     * @throws \InvalidArgumentException When `$lockTimeout` is not such a span.
     */
    public function __construct(
        private readonly Derivatives $derivatives,
        private readonly PresetRegistry $presets,
        private readonly MaintenanceRepositoryInterface $repository,
        ?DateInterval $lockTimeout = null,
    ) {
        $this->lockTimeout = $lockTimeout ?? new DateInterval('PT1M');
        LockTimeout::seconds($this->lockTimeout, 'warmLockTimeout');

        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this
            ->addOption(
                'preset',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Preset to generate (repeatable); defaults to every configured preset',
            )
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Resume after this file id')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Stop after this many files', '1000')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: text (default) or json', 'text');
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Before anything else, in either format: a mistyped number must not
        // become a run of some other length.
        $limit = $this->limit($input);

        $json = ($input->getOptions()['format'] ?? null) === self::JSON;
        $recorded = new RecordedOutput($output->getFormatter());
        $io = new SymfonyStyle($input, $json ? $recorded : $output);

        $counts = ['files' => 0, 'generated' => 0, 'existing' => 0, 'skipped' => 0, 'failed' => 0];

        try {
            $presetNames = $this->presetNames($input);
        } catch (UnknownPresetException $exception) {
            $io->error($exception->getMessage());
            $this->report($json, $output, $recorded, [$exception->getMessage()], $counts, null);

            return Command::FAILURE;
        }
        if ($presetNames === []) {
            $io->warning('No presets are configured — nothing to warm.');
            $this->report($json, $output, $recorded, [], $counts, null);

            return Command::SUCCESS;
        }

        $after = $this->stringOption($input, name: 'after');
        $last = null;

        try {
            while ($counts['files'] < $limit) {
                $page = iterator_to_array(
                    $this->repository->files($after, max(1, min(self::PAGE, $limit - $counts['files']))),
                    preserve_keys: false,
                );
                if ($page === []) {
                    break;
                }

                foreach ($page as $file) {
                    $counts['files']++;
                    $after = $file->id;

                    foreach ($presetNames as $presetName) {
                        try {
                            $this->derivatives->ensure($file, $presetName, $this->lockTimeout)
                                ? $counts['generated']++
                                : $counts['existing']++;
                        } catch (UnsupportedSourceException) {
                            // Not an image, or not one this installation
                            // processes. Expected in any mixed bucket — a skip,
                            // not a failure.
                            $counts['skipped']++;
                        } catch (FilestorageException|\Exception $exception) {
                            // Anything short of an engine error is one
                            // rendition's failure: a layout's InvalidArgument-
                            // Exception, a mutex driver's RuntimeException.
                            $counts['failed']++;
                            $io->text(sprintf(
                                '  failed: %s %s: %s',
                                $file->id,
                                $presetName,
                                $exception->getMessage(),
                            ));
                        }
                    }

                    // Only now: a run that dies between this file's presets
                    // must resume *at* it, not after it (review 1.0 pass 2,
                    // N16).
                    $last = $file->id;
                }
            }
        } catch (\Throwable $fatal) {
            // The run dies with what killed it — but not silently in JSON
            // mode: the object still goes out, with the reason and the place
            // to resume from.
            $this->lastId($io, $last);
            $this->report($json, $output, $recorded, [$fatal::class . ': ' . $fatal->getMessage()], $counts, $last);

            throw $fatal;
        }

        // It is what `--after` resumes from — the last file whose presets
        // were all attempted.
        $this->lastId($io, $last);

        // Asked of the repository, not inferred from the count: exactly
        // --limit rows may have been the last ones, and the cursor is null
        // once nothing is left behind it.
        $next = $last !== null
            && iterator_to_array($this->repository->files($last, 1), preserve_keys: false) !== []
                ? $last
                : null;
        if ($next !== null) {
            $io->text(sprintf('Stopped at --limit. Resume with --after=%s', $next));
        }

        $io->{$counts['failed'] === 0 ? 'success' : 'warning'}(sprintf(
            'Files: %d. Renditions: %d generated, %d already present, %d skipped, %d failed.',
            $counts['files'],
            $counts['generated'],
            $counts['existing'],
            $counts['skipped'],
            $counts['failed'],
        ));

        // A preset above version 1 has older physical objects behind it by
        // construction. Nothing collects them while the file lives: gc goes by
        // the file's row, and a rendition of any version belongs to its file.
        // They go with the file; warming deliberately does not delete them.
        $versioned = [];
        foreach ($presetNames as $presetName) {
            $preset = $this->presets->get($presetName);
            if ($preset->version > 1) {
                $versioned[] = $preset->name . ' (v' . $preset->version . ')';
            }
        }

        if ($versioned !== []) {
            $io->text(sprintf(
                'Presets above version 1: %s. Renditions of the older versions stay in the store until their file '
                . 'is removed: they belong to a live file, so filestorage:gc --orphans does not collect them.',
                implode(', ', $versioned),
            ));
        }

        $this->report($json, $output, $recorded, [], $counts, $next);

        return $counts['failed'] === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    private function lastId(SymfonyStyle $io, ?string $last): void
    {
        if ($last !== null) {
            $io->text(sprintf('Last id: %s', $last));
        }
    }

    /**
     * The one object of `--format=json`: the same keys whatever happened.
     * `errors` says why the command refused or could not finish; a rendition
     * that failed is a count in `failed` and a line in `log`.
     *
     * @param list<string> $errors
     * @param array{files: int, generated: int, existing: int, skipped: int, failed: int} $counts
     * @param string|null $next The file id the next run starts after; null when this one reached the end.
     */
    private function report(
        bool $json,
        OutputInterface $output,
        RecordedOutput $recorded,
        array $errors,
        array $counts,
        ?string $next,
    ): void {
        if (!$json) {
            return;
        }

        // RAW: the console would otherwise read a `<...>` sequence in a
        // value as one of its own tags and rewrite the object.
        $output->writeln(
            json_encode([
                'ok' => $errors === [] && $counts['failed'] === 0,
                'errors' => $errors,
                ...$counts,
                // The family's cursor shape: the options that resume the run.
                // A walk over file rows has no store to name.
                'nextCursor' => $next === null ? null : ['store' => null, 'after' => $next],
                'log' => $recorded->lines(),
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            OutputInterface::OUTPUT_RAW,
        );
    }

    /**
     * A positive whole number. Zero and anything else are refused rather than
     * clamped: `--limit=0` used to become one file, and so did a typo.
     *
     * @return int<1, max>
     *
     * @throws InvalidOptionException
     */
    private function limit(InputInterface $input): int
    {
        $value = $input->getOptions()['limit'] ?? null;
        $number = (\is_string($value) || \is_int($value)) && preg_match('/^[0-9]{1,18}\z/', (string) $value) === 1
            ? (int) $value
            : 0;
        if ($number < 1) {
            throw new InvalidOptionException(sprintf(
                '--limit must be a positive whole number, got "%s"',
                \is_scalar($value) ? (string) $value : get_debug_type($value),
            ));
        }

        return $number;
    }

    /**
     * @return list<non-empty-string>
     *
     * @throws UnknownPresetException
     */
    private function presetNames(InputInterface $input): array
    {
        // Through getOptions() rather than getOption(): an array offset is
        // something psalm narrows across accesses, where a method call's
        // `mixed` needs a `@var` tag that rector removes as redundant.
        $options = $input->getOptions();
        $requested = isset($options['preset']) && \is_array($options['preset']) ? $options['preset'] : [];
        if ($requested === []) {
            return $this->presets->names();
        }

        $names = [];
        foreach ($requested as $name) {
            if (!\is_string($name) || $name === '') {
                throw new UnknownPresetException('Preset name must not be empty');
            }
            // get() validates against the whitelist and names the configured
            // presets in its message — the operator sees their options.
            $names[] = $this->presets->get($name)->name;
        }

        return $names;
    }

    /**
     * @return non-empty-string|null
     */
    private function stringOption(InputInterface $input, string $name): ?string
    {
        $options = $input->getOptions();

        return isset($options[$name]) && \is_string($options[$name]) && $options[$name] !== ''
            ? $options[$name]
            : null;
    }
}
