<?php

declare(strict_types=1);

namespace Ehf\Api\Infrastructure\Time;

/**
 * Today's calendar date in the UK (Europe/London), used for date rules such as "not in the
 * future" and "overdue" (W2-9, W2-11), so that dates do not change at 00:00 UTC in summer time.
 */
final class UkDate
{
    private function __construct() {}

    public static function today(Clock $clock): string
    {
        return $clock->now()->setTimezone(new \DateTimeZone('Europe/London'))->format('Y-m-d');
    }
}
