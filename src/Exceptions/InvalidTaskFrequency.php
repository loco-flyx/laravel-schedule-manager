<?php

namespace Studio\Totem\Exceptions;

use InvalidArgumentException;
use Throwable;

/**
 * A task frequency that cannot be turned into a cron expression: an interval that is not one of
 * config('totem.frequencies'), or one whose stored parameters do not fit it.
 */
class InvalidTaskFrequency extends InvalidArgumentException
{
    public static function unknownInterval(int|string|null $taskId, string $interval): self
    {
        return new self(sprintf('Task #%s has an unknown frequency interval "%s".', $taskId, $interval));
    }

    public static function badParameters(int|string|null $taskId, string $interval, Throwable $previous): self
    {
        return new self(
            sprintf('Task #%s frequency "%s" has missing or invalid parameters: %s', $taskId, $interval, $previous->getMessage()),
            0,
            $previous
        );
    }
}
