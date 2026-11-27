<?php

namespace Kanboard\Plugin\Primer\Model;

final class SecretLint
{
    private const PATTERNS = [
        'openai_key' => '~sk-[A-Za-z0-9_-]{20,}~',
        'github_token' => '~gh[pousr]_[A-Za-z0-9]{30,}~',
        'slack_token' => '~xox[abprs]-[A-Za-z0-9-]{10,}~',
        'aws_key' => '~AKIA[0-9A-Z]{16}~',
        'pem_block' => '~-----BEGIN [A-Z ]*PRIVATE KEY-----~',
        'assignment' => '~(?i)\b(password|passwd|secret|token|api_key)\s*[:=]\s*\S{8,}~',
    ];

    public static function scan(string $text): array
    {
        $found = [];
        foreach (self::PATTERNS as $name => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $found[] = $name;
            }
        }

        preg_match_all('~[A-Za-z0-9+/=_-]{40,}~', $text, $runs);
        foreach ($runs[0] as $run) {
            if (self::entropy($run) >= 4.0) {
                $found[] = 'high_entropy';
                break;
            }
        }

        return $found;
    }

    private static function entropy(string $run): float
    {
        $length = strlen($run);
        $entropy = 0.0;
        foreach (count_chars($run, 1) as $count) {
            $probability = $count / $length;
            $entropy -= $probability * log($probability, 2);
        }
        return $entropy;
    }
}
