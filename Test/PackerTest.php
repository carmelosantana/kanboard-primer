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
        $retired = $this->entry(4, 'Retired', 'always', 'project', 'Retired body');
        $result = $this->pack([
            'docs' => [
                $this->entry(1, 'Zulu', 'always', 'project', $firstBody),
                $this->entry(2, 'Alpha', 'always', 'project', $secondBody),
            ],
            'notes' => [
                $this->entry(3, 'Notes — bot (task 42)', 'optional', 'task',
                    "### 2025-11-24T16:00:00+00:00 — bot\n\nPrivate first body\n\n".
                    "### 2025-11-24T17:00:00+00:00 — bot\n\nPrivate second body", 3, 'notes'),
            ],
            'replaced' => [
                ['doc' => $retired['doc'] + ['revision' => $retired['revision'], 'layer' => 'project'],
                 'by' => ['id' => 2, 'title' => 'Alpha']],
            ],
            'providers' => [[
                'id' => 'suite:live', 'title' => 'Live', 'description' => 'Status',
                'tier' => 'optional', 'layer' => 'project',
                'render' => static fn () => throw new LogicException('Provider rendering belongs to Task 11'),
            ]],
        ]);

        $expected = "# Context\n\n## Index\n".
            "- [Zulu](primer:doc/1@2) — Summary · always · project\n".
            "- [Alpha](primer:doc/2@2) — Summary · always · project\n".
            "- [Notes — bot](primer:doc/3@3) — 2 entries · optional · task\n".
            "- [Retired](primer:doc/4@2) — Summary · always · project · replaced by Alpha\n".
            "- [Live](primer:provider/suite:live) — Status · optional · project\n\n".
            "## Zulu (doc 1 r2 · project)\n\n".$firstBody.
            "\n\n## Alpha (doc 2 r2 · project)\n\n".$secondBody;
        $this->assertSame([
            'markdown' => $expected,
            'tokens_estimate' => (int) ceil(strlen($expected) / 3),
            'budget' => 8000,
            'docs' => [
                $this->summary(1, 'Zulu', 'always', 'project', true),
                $this->summary(2, 'Alpha', 'always', 'project', true),
                $this->summary(3, 'Notes — bot', 'optional', 'task', false, 3),
                $this->summary(4, 'Retired', 'always', 'project', false),
                $this->summary('suite:live', 'Live', 'optional', 'project', false, null),
            ],
        ], $result);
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
        ?int $revision = 2
    ): array {
        return compact('id', 'revision', 'title', 'tier', 'layer', 'included');
    }
}
