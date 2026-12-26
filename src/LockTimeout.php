<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageImages;

use DateInterval;
use InvalidArgumentException;

/**
 * How long a caller waits for another one's generation of a rendition, as the
 * mutex takes it: `MutexInterface::acquire()` waits whole seconds.
 *
 * The wait is configured as a duration like every other time span in the
 * family (`params`: an ISO 8601 string) and turned into seconds here — which
 * only works for a duration that *is* a number of seconds. A month or a year
 * has no fixed length, a fraction of a second cannot be waited, and a negative
 * span is not a wait; each is refused where it is configured instead of being
 * rounded into something else.
 *
 * @internal
 */
final readonly class LockTimeout
{
    private const int SECONDS_PER_MINUTE = 60;
    private const int SECONDS_PER_HOUR = 3600;
    private const int SECONDS_PER_DAY = 86_400;

    /**
     * @param non-empty-string $name What is being configured, for the message.
     *
     * @return int<0, max> Zero does not wait at all.
     *
     * @throws InvalidArgumentException
     */
    public static function seconds(DateInterval $timeout, string $name): int
    {
        if ($timeout->y !== 0 || $timeout->m !== 0 || $timeout->invert !== 0 || $timeout->f !== 0.0) {
            throw new InvalidArgumentException(
                "{$name} must be a whole number of seconds, minutes, hours or days, and not negative — the"
                . ' generation lock waits in whole seconds, and a month or a year has no fixed length',
            );
        }

        return max(
            0,
            $timeout->d * self::SECONDS_PER_DAY
                + $timeout->h * self::SECONDS_PER_HOUR
                + $timeout->i * self::SECONDS_PER_MINUTE
                + $timeout->s,
        );
    }

    /**
     * Reads one of the two waits from `params`: an ISO 8601 duration.
     *
     * Until 0.11 they were integers of seconds; an integer left in the
     * application's params is refused by name with the form to write instead
     * — read as a duration string it would be malformed, and guessed at it
     * would be a wait nobody chose.
     *
     * @param non-empty-string $key The `params` key, for the message.
     *
     * @throws InvalidArgumentException
     */
    public static function fromParam(mixed $value, string $key): DateInterval
    {
        $where = "rasuvaeff/yii3-filestorage-images: \"{$key}\"";

        if (\is_int($value)) {
            throw new InvalidArgumentException(
                "{$where} is an ISO 8601 duration since 0.11, not a number of seconds: write \"PT{$value}S\""
                . " instead of {$value}",
            );
        }
        if (!\is_string($value) || $value === '') {
            throw new InvalidArgumentException(
                "{$where} must be an ISO 8601 duration such as \"PT10S\", got " . get_debug_type($value),
            );
        }

        try {
            $timeout = new DateInterval($value);
        } catch (\Exception $exception) {
            throw new InvalidArgumentException(
                "{$where} must be an ISO 8601 duration such as \"PT10S\", got \"{$value}\"",
                previous: $exception,
            );
        }

        self::seconds($timeout, $where);

        return $timeout;
    }
}
