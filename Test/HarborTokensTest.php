<?php

use PHPUnit\Framework\TestCase;

final class HarborTokensTest extends TestCase
{
    private const KIT_TOKENS = ['--border', '--color-medium', '--input-border-color', '--muted-foreground', '--radius-md'];

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $harborTokens = PLUGINS_DIR.'/Harbor/Assets/css/tokens.css';
        if (is_readable($harborTokens)) {
            $tokens = self::stripComments(file_get_contents($harborTokens));
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('~'.preg_quote($token, '~').'\s*:~', $tokens);
            }
        }

        $css = self::stripComments(file_get_contents(__DIR__.'/../Assets/css/primer.css'));
        // Match each whole var() so a nested Harbor token cannot hide a non-Harbor first property.
        $outsideTokenFallbacks = preg_replace_callback(
            '~\bvar\(\s*(--[\w-]+)\s*,(?<fallback>(?:[^()]|\((?&fallback)\))*)\)~',
            static fn (array $match): string => in_array($match[1], self::KIT_TOKENS, true) ? 'var()' : $match[0],
            $css
        );
        $this->assertDoesNotMatchRegularExpression(
            '~#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(~i',
            $outsideTokenFallbacks
        );
    }

    public function testTemplatesHaveNoStaticStyle(): void
    {
        $templates = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../Template'));
        foreach ($templates as $template) {
            if ($template->getExtension() !== 'php') {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression(
                '~\sstyle\s*=\s*(["\x27])(?!\s*--[\w-]+:\s*<\?=)~i',
                file_get_contents($template->getPathname()),
                $template->getPathname()
            );
        }
    }

    private static function stripComments(string $css): string
    {
        return preg_replace('~/\*.*?\*/~s', '', $css);
    }
}
