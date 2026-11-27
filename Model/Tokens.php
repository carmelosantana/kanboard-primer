<?php

namespace Kanboard\Plugin\Primer\Model;

final class Tokens
{
    public static function estimate(string $text): int
    {
        return self::estimateBytes(strlen($text));
    }

    public static function estimateBytes(int $bytes): int
    {
        return intdiv($bytes + 2, 3);
    }

    public static function usable(int $budget): int
    {
        return intdiv($budget, 5) * 4 + intdiv(($budget % 5) * 4, 5);
    }
}
