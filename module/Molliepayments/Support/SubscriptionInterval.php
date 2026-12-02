<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments\Support;

final class SubscriptionInterval
{
    /** Convert a native billing period without changing its calendar cadence. */
    public static function fromPeriod(string $period): ?string
    {
        if (!preg_match('/\A([1-9][0-9]*)([DWMY])\z/', $period, $matches)) {
            return null;
        }

        $count = (int) $matches[1];
        [$unit, $limit] = match ($matches[2]) {
            'D' => ['day', 365],
            'W' => ['week', 52],
            'M' => ['month', 12],
            'Y' => ['month', 1],
        };
        if ($count > $limit) {
            return null;
        }
        if ($matches[2] === 'Y') {
            $count = 12;
        }

        return $count . ' ' . $unit . ($count === 1 ? '' : 's');
    }
}
