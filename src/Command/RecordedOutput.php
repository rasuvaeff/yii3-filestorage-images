<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Command;

use Override;
use Symfony\Component\Console\Formatter\OutputFormatterInterface;
use Symfony\Component\Console\Output\Output;

/**
 * Where a command's human output goes in `--format=json` mode: kept, line by
 * line, for the report's `log` key instead of being written — so stdout
 * carries exactly one JSON object and nothing the operator would have seen in
 * text mode is dropped.
 *
 * @internal
 */
final class RecordedOutput extends Output
{
    /** @var list<string> */
    private array $lines = [];

    public function __construct(OutputFormatterInterface $formatter)
    {
        parent::__construct(self::VERBOSITY_NORMAL, $formatter->isDecorated(), $formatter);
    }

    /**
     * @return list<string> What text mode would have shown, as it was written.
     */
    public function lines(): array
    {
        return $this->lines;
    }

    #[Override]
    protected function doWrite(string $message, bool $newline): void
    {
        $this->lines[] = $message;
    }
}
