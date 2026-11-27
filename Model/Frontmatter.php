<?php

namespace Kanboard\Plugin\Primer\Model;

use InvalidArgumentException;

final class Frontmatter
{
    private const KEYS = [
        'primer_id', 'revision', 'title', 'description', 'tier', 'attach', 'replaces', 'valid_from', 'valid_until',
    ];

    /** Reads the supported frontmatter subset and returns the untouched Markdown body. */
    public static function parse(string $text): array
    {
        if (!preg_match('/\A(?:\xEF\xBB\xBF)?---\r?\n/', $text, $opening)) {
            throw self::error(1, 'expected opening delimiter');
        }
        $start = strlen($opening[0]);
        if (!preg_match('/^---(?:\r?\n|\z)/m', $text, $closing, PREG_OFFSET_CAPTURE, $start)) {
            throw self::error(substr_count($text, "\n") + 1, 'expected closing delimiter');
        }
        [$delimiter, $end] = $closing[0];
        $metadata = [];
        $listKey = null;
        $listIndent = null;

        for ($offset = $start, $number = 2; $offset < $end; $number++) {
            $newline = strpos($text, "\n", $offset);
            $line = rtrim(substr($text, $offset, $newline - $offset), "\r");
            $offset = $newline + 1;
            if (trim($line, ' ') === '') {
                continue;
            }
            if ($listKey !== null && preg_match('/^( *)- +(.+)$/D', $line, $item)) {
                $listIndent ??= $item[1];
                if ($listIndent !== $item[1]) {
                    throw self::error($number, 'inconsistent list indentation');
                }
                $metadata[$listKey][] = self::scalar($item[2], $number);
                continue;
            }
            if (!preg_match('/^([a-z_]+):(?: +(.*))?$/D', $line, $pair) || !in_array($pair[1], self::KEYS, true)) {
                throw self::error($number, 'expected a known key or list item');
            }
            $key = $pair[1];
            if (array_key_exists($key, $metadata)) {
                throw self::error($number, 'duplicate key');
            }
            $value = $pair[2] ?? '';
            $listKey = $value === '' ? $key : null;
            $listIndent = null;
            $metadata[$key] = $listKey === null ? self::scalar($value, $number) : [];
        }

        return ['frontmatter' => $metadata, 'body' => substr($text, $end + strlen($delimiter))];
    }

    public static function write(array $metadata, string $body): string
    {
        $header = "---\n";
        foreach (self::KEYS as $key) {
            if (!array_key_exists($key, $metadata)) {
                continue;
            }
            $value = $metadata[$key];
            if (is_array($value)) {
                $header .= $key.":\n";
                foreach ($value as $item) {
                    $header .= '  - '.self::encode($item)."\n";
                }
            } else {
                $header .= $key.': '.self::encode($value)."\n";
            }
        }

        return $header."---\n".$body;
    }

    private static function scalar(string $value, int $line): string|int|bool|null
    {
        $value = trim($value, ' ');
        if (str_starts_with($value, '"')) {
            $decoded = json_decode($value, true);
            if (is_string($decoded)) {
                return $decoded;
            }
            throw self::error($line, 'invalid quoted string');
        }
        if ($value === '' || !preg_match('/\A[^\x00-\x1F\x7F]+\z/u', $value)
            || preg_match('/^(?:[&*!{}\[\]|>\x27#%@\x60,]|[-?:](?: |$))|:(?: |$)| #/', $value)) {
            throw self::error($line, 'unsupported scalar syntax');
        }

        return match ($value) {
            'null', '~' => null,
            'true' => true,
            'false' => false,
            default => filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) ?? $value,
        };
    }

    private static function encode(mixed $value): string
    {
        if (!is_string($value) && !is_int($value) && !is_bool($value) && $value !== null) {
            throw new InvalidArgumentException('Expected a frontmatter scalar.');
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function error(int $line, string $reason): InvalidArgumentException
    {
        return new InvalidArgumentException("Invalid frontmatter on line $line ($reason).");
    }
}
