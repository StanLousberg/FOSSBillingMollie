<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments\Support;

/** Native DATETIME storage in UTC keeps elapsed provider deadlines unambiguous across DST. */
final class Timestamps
{
    public static function now(int $offset = 0): string
    {
        return (new \DateTimeImmutable('@' . (time() + $offset)))
            ->format('Y-m-d H:i:s');
    }

    public static function expired(string $createdAt, int $seconds): bool
    {
        return (new \DateTimeImmutable($createdAt, new \DateTimeZone('UTC')))->getTimestamp() + $seconds <= time();
    }

    /** Latest host wall-clock value reached by this UTC instant, including a repeated DST hour. */
    public static function hostCutoff(string $utc): string
    {
        $instant = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
        $zone = new \DateTimeZone(date_default_timezone_get());
        $cutoff = $instant->setTimezone($zone)->format('Y-m-d H:i:s');
        $transitions = $zone->getTransitions($instant->getTimestamp() - 86400, $instant->getTimestamp() + 1) ?: [];
        foreach (array_slice($transitions, 1) as $transition) {
            $cutoff = max($cutoff, $instant->setTimestamp($transition['ts'] - 1)->setTimezone($zone)->format('Y-m-d H:i:s'));
        }

        return $cutoff;
    }

    public static function present(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->format('Y-m-d H:i:s');
    }
}
