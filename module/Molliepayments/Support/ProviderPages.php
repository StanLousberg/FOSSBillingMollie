<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments\Support;

use Mollie\Api\Resources\CursorCollection;

final class ProviderPages
{
    public static function items(callable $fetch, string $path, string $idPrefix): \Generator
    {
        $from = null;
        $seen = [];
        for ($page = 0; $page < 20; ++$page) {
            $collection = $fetch($from);
            if (!$collection instanceof CursorCollection) {
                throw new \UnexpectedValueException();
            }
            yield from $collection;
            if (!$collection->hasNext()) {
                return;
            }
            // Rebuild an SDK request to the original resource using only its cursor.
            $parts = parse_url($collection->_links->next->href);
            parse_str($parts['query'] ?? '', $query);
            $from = $query['from'] ?? null;
            if (($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== 'api.mollie.com'
                || ($parts['path'] ?? '') !== $path || !is_string($from)
                || !preg_match('/^' . $idPrefix . '[A-Za-z0-9]{1,120}$/D', $from) || isset($seen[$from])) {
                throw new \UnexpectedValueException();
            }
            $seen[$from] = true;
        }
        throw new \UnexpectedValueException();
    }
}
