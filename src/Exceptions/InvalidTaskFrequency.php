<?php

namespace Studio\Totem\Exceptions;

use InvalidArgumentException;
use Throwable;

/**
 * A task frequency that cannot be turned into a cron expression: an interval that is not one of
 * config('totem.frequencies'), stored parameters that do not fit it, or a result the cron parser rejects.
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

    public static function invalidExpression(int|string|null $taskId, string $expression): self
    {
        return new self(sprintf('Task #%s has an invalid cron expression "%s".', $taskId, $expression));
    }
}
