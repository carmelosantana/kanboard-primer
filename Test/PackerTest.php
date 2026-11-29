<?php

use Kanboard\Plugin\Primer\Model\ContextOverflow;
use Kanboard\Plugin\Primer\Model\Tokens;
use KanboardTests\units\Base;

require_once __DIR__.'/PrimerHarness.php';

class PackerTest extends Base
{
    use PrimerHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPrimer();
    }

    public function testEstimatesBytesAndReservesTwentyPercent(): void
    {
        $this->assertSame(0, Tokens::estimate(''));
        $this->assertSame(2, Tokens::estimate('abcd'));
        $this->assertSame(2, Tokens::estimate('éé'));
        $this->assertSame(8, Tokens::usable(11));
    }

    public function testFormatsTheIndexAndKeepsAlwaysBodiesInResolverOrder(): void
    {
        $firstBody = "  Suite rules\r\n\r\n![[artifact:12@3]]\n ";
        $secondBody = "Use [[Zulu]].\n";
        $note = $this->entry(3, 'Notes — bot (task 42)', 'optional', 'task', '', 3, 'notes');
        $note['revision']['entry_count'] = 2;
        $retired = $this->entry(4, 'Retired', 'always', 'project', 'Retired body');
        $result = $this->pack([
            'docs' => [
                $this->entry(1, 'Zulu', 'always', 'project', $firstBody),
                $this->entry(2, 'Alpha', 'always', 'project', $secondBody),
            ],
            'notes' => [$note],
            'replaced' => [
                ['doc' => $retired['doc'] + ['revision' => $retired['revision'], 'layer' => 'project'],
                 'by' => ['id' => 2, 'title' => 'Alpha']],
            ],
        ]);

        $expected = "# Context\n\n## Index\n".
            "- [Zulu](primer:doc/1@2) — Summary · always · project\n".
            "- [Alpha](primer:doc/2@2) — Summary · always · project\n".
            "- [Notes — bot](primer:doc/3@3) — 2 entries · optional · task\n".
            "- [Retired](primer:doc/4@2) — Summary · always · project · replaced by Alpha\n\n".
            "## Zulu (doc 1 r2 · project)\n\n  Suite rules\r\n\r\n[artifact 12 v3](primer:embed/artifact/12@3)\n ".
            "\n\n## Alpha (doc 2 r2 · project)\n\n".$secondBody;
        $this->assertSame([
            'markdown' => $expected,
            'tokens_estimate' => (int) ceil(strlen($expected) / 3),
            'budget' => 8000,
            'docs' => [
                $this->summary(1, 'Zulu', 'always', 'project', true),
                $this->summary(2, 'Alpha', 'always', 'project', true),
                $this->summary(3, 'Notes — bot', 'optional', 'task', false, 3, 'notes'),
                $this->summary(4, 'Retired', 'always', 'project', false, kind: 'replaced'),
            ],
        ], $result);
    }

    public function testDocEntriesCarryKind(): void
    {
        $doc = $this->entry(1, 'Guide', 'always', 'project', 'Guide body');
        $note = $this->entry(2, 'Notes', 'optional', 'task', '', kind: 'notes');
        $note['revision']['entry_count'] = 1;
        $retired = $this->entry(3, 'Retired', 'always', 'project', 'Retired body');
        $this->container['hook']->on('primer:providers', fn (): array => [
            $this->provider('live', static fn (): string => 'Live body'),
        ]);

        $result = $this->pack([
            'docs' => [$doc],
            'notes' => [$note],
            'replaced' => [[
                'doc' => $retired['doc'] + ['revision' => $retired['revision'], 'layer' => $retired['layer']],
                'by' => $doc['doc'],
            ]],
        ]);

        $this->assertSame([1, 2, 3, 'live'], array_column($result['docs'], 'id'));
        $this->assertSame(['doc', 'notes', 'replaced', 'provider'], array_column($result['docs'], 'kind'));
    }

    public function testIncludedProviderCarriesSectionHash(): void
    {
        $this->container['hook']->on('primer:providers', fn (): array => [
            $this->provider('live', static fn (): string => 'See ![[artifact:12@3]].'),
            // This section fits initially but is dropped to make room for the failure diagnostic.
            $this->provider('dropped', static fn (array $scope, int $budget): string => str_repeat('x', $budget * 3)),
            $this->provider('failed', static fn (): string => throw new LogicException(), 'optional'),
        ]);

        $result = $this->pack(['docs' => [$this->entry(1, 'Guide', 'always', 'project', 'Guide body')]], 200);

        $section = "\n\n## live (provider live · project)\n\nSee [artifact 12 v3](primer:embed/artifact/12@3).";
        $this->assertStringEndsWith($section, $result['markdown']);
        [$doc, $live, $dropped, $failed] = $result['docs'];
        $this->assertTrue($live['included']);
        $this->assertFalse($dropped['included']);
        $this->assertFalse($failed['included']);
        foreach ([$doc, $dropped, $failed] as $entry) {
            $this->assertArrayNotHasKey('section_hash', $entry);
        }
        $this->assertArrayHasKey('section_hash', $live);
        $this->assertSame(hash('sha256', $section), $live['section_hash']);
    }

    public function testExactUsableBoundaryAndOverflowBelowIt(): void
    {
        $index = "# Context\n\n## Index\n- [Required](primer:doc/1@2) — Summary · always · task";
        $section = "\n\n## Required (doc 1 r2 · task)\n\n";
        $body = str_repeat('r', 240 - strlen($index.$section));
        $resolved = ['docs' => [$this->entry(1, 'Required', 'always', 'task', $body)]];

        $result = $this->pack($resolved, 100);
        $this->assertSame($index.$section.$body, $result['markdown']);
        $this->assertSame(80, $result['tokens_estimate']);

        try {
            $this->pack($resolved, 99);
            $this->fail('Expected context_overflow for the required section.');
        } catch (ContextOverflow $error) {
            $this->assertSame('context_overflow', $error->getMessage());
            $this->assertSame([
                'budget' => 99, 'usable' => 79, 'needed' => 80,
                'docs' => [[
                    'id' => 1, 'title' => 'Required', 'layer' => 'task',
                    'tokens' => (int) ceil(strlen($section.$body) / 3),
                ]],
            ], $error->data);
        }
    }

    public function testOverflowCountsOptionalOmissionMarksButListsOnlyAlwaysDocs(): void
    {
        $index = "# Context\n\n## Index\n".
            "- [Required](primer:doc/1@2) — Summary · always · task\n".
            "- [Extra](primer:doc/2@2) — Summary · optional · task\n".
            "- [More](primer:doc/3@2) — Summary · optional · task";
        $section = "\n\n## Required (doc 1 r2 · task)\n\n";
        $body = str_repeat('r', 240 - strlen($index.$section));
        $resolved = ['docs' => [
            $this->entry(1, 'Required', 'always', 'task', $body),
            $this->entry(2, 'Extra', 'optional', 'task', 'Extra body'),
            $this->entry(3, 'More', 'optional', 'task', 'More body'),
        ]];

        try {
            $this->pack($resolved, 100);
            $this->fail('Expected context_overflow when the omission marks exceed the usable budget.');
        } catch (ContextOverflow $error) {
            $this->assertSame([
                'budget' => 100, 'usable' => 80,
                'needed' => (int) ceil((240 + 2 * strlen(' · not included')) / 3),
                'docs' => [[
                    'id' => 1, 'title' => 'Required', 'layer' => 'task',
                    'tokens' => (int) ceil(strlen($section.$body) / 3),
                ]],
            ], $error->data);
        }
    }

    public function testIndexEscapesBracketsAndFlattensMultilineMetadata(): void
    {
        $title = "Rules]\r\n[Ops";
        $retired = $this->entry(1, $title, 'always', 'project', 'Retired body');
        $retired['doc']['description'] = "Use [Ops]\nfor handoffs";
        $result = $this->pack([
            'replaced' => [[
                'doc' => $retired['doc'] + ['revision' => $retired['revision'], 'layer' => 'project'],
                'by' => ['id' => 2, 'title' => "New\r[rules]"],
            ]],
        ]);

        $this->assertSame(
            "# Context\n\n## Index\n".
            '- [Rules\] \[Ops](primer:doc/1@2) — Use \[Ops\] for handoffs · always · project · replaced by New \[rules\]',
            $result['markdown']
        );
        $this->assertSame($title, $result['docs'][0]['title']);
    }

    public function testDocHeadingFlattensLineBreaksAndPreservesBrackets(): void
    {
        $title = "Rules\r\n[Ops]";
        $result = $this->pack(['docs' => [$this->entry(1, $title, 'always', 'project', 'Guide body')]]);

        $this->assertStringContainsString('- [Rules \[Ops\]](primer:doc/1@2)', $result['markdown']);
        $this->assertStringEndsWith("## Rules [Ops] (doc 1 r2 · project)\n\nGuide body", $result['markdown']);
        $this->assertSame($title, $result['docs'][0]['title']);
    }

    public function testGlobalOptionalCannotSpendTheProjectShare(): void
    {
        // Either section fits the total remainder alone, but the global section exceeds its 15% share.
        $project = str_repeat('p', 150);
        $result = $this->pack(['docs' => [
            $this->entry(1, 'Global', 'optional', 'global', str_repeat('g', 350)),
            $this->entry(2, 'Project', 'optional', 'project', $project),
        ]], 250);

        $this->assertSame([false, true], array_column($result['docs'], 'included'));
        $this->assertStringContainsString(
            '- [Global](primer:doc/1@2) — Summary · optional · global · not included', $result['markdown']
        );
        $this->assertStringNotContainsString(str_repeat('g', 10), $result['markdown']);
        $this->assertStringEndsWith("## Project (doc 2 r2 · project)\n\n".$project, $result['markdown']);
    }

    public function testOptionalSharesCarryForwardAndSkipWholeBodies(): void
    {
        $global = str_repeat('g', 900).'END-GLOBAL';
        $project = "  ".str_repeat('p', 345)."END-PROJECT\r\n ";
        $swimlane = str_repeat('s', 120).'END-SWIMLANE';
        $task = str_repeat('t', 220).'END-TASK';
        $result = $this->pack(['docs' => [
            $this->entry(1, 'Global', 'optional', 'global', $global),
            $this->entry(2, 'Project', 'optional', 'project', $project),
            $this->entry(3, 'Swimlane', 'optional', 'swimlane', $swimlane),
            $this->entry(4, 'Task', 'optional', 'task', $task),
        ]], 480);

        $this->assertSame([false, true, true, true], array_column($result['docs'], 'included'));
        $this->assertStringContainsString(
            '- [Global](primer:doc/1@2) — Summary · optional · global · not included', $result['markdown']
        );
        $this->assertSame(1, substr_count($result['markdown'], ' · not included'));
        $this->assertStringNotContainsString(str_repeat('g', 10), $result['markdown']);
        $this->assertStringEndsWith(
            "## Project (doc 2 r2 · project)\n\n".$project.
            "\n\n## Swimlane (doc 3 r2 · swimlane)\n\n".$swimlane.
            "\n\n## Task (doc 4 r2 · task)\n\n".$task,
            $result['markdown']
        );
        $this->assertLessThanOrEqual(384, $result['tokens_estimate']);
    }

    private function pack(array $resolved, int $budget = 8000): array
    {
        return $this->container['primerPacker']->pack($resolved, $budget);
    }

    private function entry(
        int $id,
        string $title,
        string $tier,
        string $layer,
        string $body,
        int $revision = 2,
        string $kind = 'curated'
    ): array {
        return [
            'doc' => ['id' => (string) $id, 'title' => $title, 'description' => 'Summary', 'tier' => $tier, 'kind' => $kind],
            'revision' => ['number' => (string) $revision, 'body' => $body],
            'layer' => $layer,
        ];
    }

    private function summary(
        int|string $id,
        string $title,
        string $tier,
        string $layer,
        bool $included,
        ?int $revision = 2,
        string $kind = 'doc'
    ): array {
        return compact('id', 'revision', 'title', 'tier', 'layer', 'included', 'kind');
    }

    private function provider(string $id, callable $render, string $tier = 'always'): array
    {
        return [
            'id' => $id, 'title' => $id, 'description' => 'Live status', 'tier' => $tier, 'layer' => 'project',
            'applies' => static fn (): bool => true, 'render' => $render,
        ];
    }
}
