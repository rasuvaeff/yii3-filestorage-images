<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages\Tests;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use Rasuvaeff\Yii3FilestorageImages\LockTimeout;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * The generation lock waits whole seconds (`MutexInterface::acquire(int)`),
 * while the wait is configured as an ISO 8601 duration like every other span
 * in the family. Only a duration that *is* a number of seconds can be waited.
 */
#[Test]
#[Covers(LockTimeout::class)]
final class LockTimeoutTest
{
    /**
     * @return iterable<string, array{string, int}>
     */
    public static function wholeSecondsProvider(): iterable
    {
        yield 'no wait at all' => ['PT0S', 0];
        yield 'the request default' => ['PT10S', 10];
        yield 'the warm default' => ['PT1M', 60];
        yield 'an hour' => ['PT1H', 3600];
        yield 'a day' => ['P1D', 86_400];
        yield 'a week is seven days' => ['P1W', 604_800];
        yield 'every unit together' => ['P1DT1H1M1S', 90_061];
        yield 'more than a minute of seconds' => ['PT90S', 90];
    }

    #[DataProvider('wholeSecondsProvider')]
    public function aDurationOfFixedLengthIsItsSeconds(string $duration, int $seconds): void
    {
        Assert::same(LockTimeout::seconds(new DateInterval($duration), 'lockTimeout'), $seconds);
    }

    /**
     * @return iterable<string, array{DateInterval}>
     */
    public static function unwaitableProvider(): iterable
    {
        yield 'a month has no fixed length' => [new DateInterval('P1M')];
        yield 'a year has no fixed length' => [new DateInterval('P1Y')];

        $negative = new DateInterval('PT10S');
        $negative->invert = 1;
        yield 'a negative span is not a wait' => [$negative];

        $fraction = new DateInterval('PT1S');
        $fraction->f = 0.5;
        yield 'a fraction of a second cannot be waited' => [$fraction];

        // What subtracting two dates gives: months and a sign of its own.
        yield 'a difference of dates across months' => [
            (new DateTimeImmutable('2026-01-15'))->diff(new DateTimeImmutable('2026-03-20')),
        ];
    }

    /**
     * Refused where it is configured, by the name it was configured under —
     * never rounded into a wait nobody chose.
     */
    #[DataProvider('unwaitableProvider')]
    public function aSpanTheMutexCannotWaitIsRefused(DateInterval $timeout): void
    {
        try {
            LockTimeout::seconds($timeout, 'warmLockTimeout');
            Assert::fail('must be refused');
        } catch (InvalidArgumentException $e) {
            Assert::same(
                $e->getMessage(),
                'warmLockTimeout must be a whole number of seconds, minutes, hours or days, and not negative — the'
                . ' generation lock waits in whole seconds, and a month or a year has no fixed length',
            );
        }
    }

    public function aParamIsReadAsAnIso8601Duration(): void
    {
        $timeout = LockTimeout::fromParam('PT45S', 'lockTimeout');

        Assert::same($timeout->s, 45);
        Assert::same(LockTimeout::seconds($timeout, 'lockTimeout'), 45);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function integerProvider(): iterable
    {
        yield 'the old request default' => [10, 'PT10S'];
        yield 'the old warm default' => [60, 'PT60S'];
        yield 'zero' => [0, 'PT0S'];
    }

    /**
     * Until 0.11 the two waits were integers of seconds. One left in the
     * application's params is refused by key, with what to write instead.
     */
    #[DataProvider('integerProvider')]
    public function anIntegerOfSecondsIsRefusedWithTheFormToWrite(int $seconds, string $form): void
    {
        try {
            LockTimeout::fromParam($seconds, 'warmLockTimeout');
            Assert::fail('must be refused');
        } catch (InvalidArgumentException $e) {
            Assert::same(
                $e->getMessage(),
                'rasuvaeff/yii3-filestorage-images: "warmLockTimeout" is an ISO 8601 duration since 0.11, not a'
                . " number of seconds: write \"{$form}\" instead of {$seconds}",
            );
        }
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function notADurationProvider(): iterable
    {
        yield 'null' => [null, 'got null'];
        yield 'a float' => [1.5, 'got float'];
        yield 'a boolean' => [true, 'got bool'];
        yield 'an empty string' => ['', 'got string'];
        yield 'an interval object' => [new DateInterval('PT1S'), 'got DateInterval'];
        yield 'a number in a string' => ['10', 'got "10"'];
        yield 'words' => ['ten seconds', 'got "ten seconds"'];
    }

    #[DataProvider('notADurationProvider')]
    public function anythingElseThatIsNoDurationIsRefusedByKey(mixed $value, string $got): void
    {
        try {
            LockTimeout::fromParam($value, 'lockTimeout');
            Assert::fail('must be refused');
        } catch (InvalidArgumentException $e) {
            Assert::same(
                $e->getMessage(),
                'rasuvaeff/yii3-filestorage-images: "lockTimeout" must be an ISO 8601 duration such as "PT10S", '
                . $got,
            );
        }
    }

    /** A malformed string keeps what PHP said about it. */
    public function aMalformedDurationKeepsItsCause(): void
    {
        try {
            LockTimeout::fromParam('ten seconds', 'lockTimeout');
            Assert::fail('must be refused');
        } catch (InvalidArgumentException $e) {
            Assert::instanceOf($e->getPrevious(), \Exception::class);
        }
    }

    /** A well-formed duration the lock cannot wait is refused under its key too. */
    public function aDurationWithMonthsIsRefusedByKey(): void
    {
        try {
            LockTimeout::fromParam('P1M', 'lockTimeout');
            Assert::fail('must be refused');
        } catch (InvalidArgumentException $e) {
            Assert::string($e->getMessage())->contains(
                'rasuvaeff/yii3-filestorage-images: "lockTimeout" must be a whole number of seconds',
            );
        }
    }
}
