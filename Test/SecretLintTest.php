<?php

use Kanboard\Plugin\Primer\Model\SecretLint;
use KanboardTests\units\Base;

class SecretLintTest extends Base
{
    /** @dataProvider secretFixtures */
    public function testScanReturnsPatternNames(string $text, array $expected): void
    {
        $this->assertSame($expected, SecretLint::scan($text));
    }

    public static function secretFixtures(): array
    {
        // All credential-shaped strings are synthetic.
        return [
            'OpenAI key' => ['sk-'.str_repeat('a', 20), ['openai_key']],
            'short OpenAI key' => ['sk-short', []],
            'GitHub token' => ['ghp_'.str_repeat('b', 30), ['github_token']],
            'short GitHub token' => ['ghp_'.str_repeat('b', 29), []],
            'Slack token' => ['xoxb-'.str_repeat('c', 10), ['slack_token']],
            'short Slack token' => ['xoxb-'.str_repeat('c', 9), []],
            'AWS key' => ['AKIA'.str_repeat('0', 16), ['aws_key']],
            'short AWS key' => ['AKIA'.str_repeat('0', 15), []],
            'PEM private key' => ['-----BEGIN RSA PRIVATE KEY-----', ['pem_block']],
            'PEM public key' => ['-----BEGIN RSA PUBLIC KEY-----', []],
            'mixed-case assignment' => ['PaSsWoRd = example1', ['assignment']],
            'short assignment' => ['password = x', []],
            'high entropy at minimum length' => ['ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmn', ['high_entropy']],
            'entropy at threshold' => [str_repeat('ABCDEFGHIJKLMNOP', 3), ['high_entropy']],
            'short high-entropy run' => ['ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklm', []],
            'low-entropy Git SHA' => ['da39a3ee5e6b4b0d3255bfef95601890afd80709', []],
            'multiple matches with a repeated pattern' => [
                "PaSsWoRd = example1\n-----BEGIN PRIVATE KEY-----\nTOKEN: example2",
                ['pem_block', 'assignment'],
            ],
        ];
    }
}
