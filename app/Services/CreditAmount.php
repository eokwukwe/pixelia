<?php

namespace App\Services;

use InvalidArgumentException;

final class CreditAmount
{
    private const SCALE = 10;

    public function toSubunits(string $amount): int
    {
        if (! preg_match('/^(0|[1-9]\d{0,7})(?:\.(\d{1,10}))?$/D', $amount, $matches)) {
            throw new InvalidArgumentException('Credit amounts must be non-negative decimal strings with up to ten places.');
        }

        $whole = (int) $matches[1];
        $fraction = str_pad($matches[2] ?? '', self::SCALE, '0');

        return ($whole * 10_000_000_000) + (int) $fraction;
    }

    public function fromSubunits(int $subunits): string
    {
        $negative = $subunits < 0;
        $absolute = abs($subunits);
        $whole = intdiv($absolute, 10_000_000_000);
        $fraction = $absolute % 10_000_000_000;

        return ($negative ? '-' : '').$whole.'.'.str_pad((string) $fraction, self::SCALE, '0', STR_PAD_LEFT);
    }
}
