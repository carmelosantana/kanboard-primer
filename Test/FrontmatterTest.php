<?php

use Kanboard\Plugin\Primer\Model\Frontmatter;
use PHPUnit\Framework\TestCase;

final class FrontmatterTest extends TestCase
{
    public function testReadsPlainQuotedAndListValuesWithoutChangingTheBody(): void
    {
        $text = "---\r\ntitle: A guide\r\ndescription: \"A: \\\"quote\\\"\"\r\nattach:\r\n  - project\r\n  - \"swimlane:Design\"\r\nrevision: 2\r\n---\r\n\r\n# Body\r\n---";
        $this->assertSame([
            'frontmatter' => [
                'title' => 'A guide', 'description' => 'A: "quote"',
                'attach' => ['project', 'swimlane:Design'], 'revision' => 2,
            ],
            'body' => "\r\n# Body\r\n---",
        ], Frontmatter::parse($text));
    }

    public static function invalidLines(): array
    {
        return [
            ['title: &anchor Hello', 2], ['title: *alias', 2], ['title: !tag Hello', 2],
            ['title: {a: b}', 2], ['title: [a, b]', 2], ['title: |', 2], ['title: >', 2],
            ['unknown: Hello', 2], ["attach:\n  - !project", 3],
            ["title: first\ntitle: second", 3], ["title: first\n  continued", 3],
        ];
    }

    /** @dataProvider invalidLines */
    public function testRejectsUnsupportedSyntaxWithTheLineNumber(string $lines, int $line): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('line '.$line);
        Frontmatter::parse("---\n".$lines."\n---\n");
    }

    public function testWriterUsesFrozenOrderAndPreservesScalarsExactly(): void
    {
        $metadata = [
            'valid_until' => null, 'valid_from' => 1764000000, 'replaces' => '[[Old guide]]',
            'attach' => ['project', 'tag:ui'], 'tier' => 'always',
            'description' => "One\nline with ! and &", 'title' => '"Café" [guide]',
            'revision' => 3, 'primer_id' => 27,
        ];
        $body = "\n---\nA Markdown body with no final newline";
        $result = Frontmatter::parse(Frontmatter::write($metadata, $body));
        $this->assertSame(array_reverse($metadata, true), $result['frontmatter']);
        $this->assertSame($body, $result['body']);
        $this->assertSame(['attach' => []], Frontmatter::parse(Frontmatter::write(['attach' => []], ''))['frontmatter']);
    }
}
