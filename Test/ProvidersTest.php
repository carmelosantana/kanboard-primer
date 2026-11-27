<?php

use Kanboard\Plugin\Primer\Model\Packer;
use Kanboard\Plugin\Primer\Model\Providers;
use KanboardTests\units\Base;

require_once __DIR__.'/PrimerHarness.php';

class ProvidersTest extends Base
{
    use PrimerHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPrimer();
    }

    public function testCollectsDescriptorsAndLogsEachRejection(): void
    {
        $messages = [];
        $this->container['logger']->setLogger(new class($messages) extends Psr\Log\AbstractLogger {
            public function __construct(private array &$messages)
            {
            }

            public function getLevel(): string
            {
                return Psr\Log\LogLevel::WARNING;
            }

            public function log($level, $message, array $context = []): void
            {
                $this->messages[] = $message;
            }
        });
        $hook = $this->container['hook'];
        $first = $this->descriptor('suite:first');
        $second = $this->descriptor('suite:second');
        $hook->on('primer:providers', static fn () => [$first]);
        $hook->on('primer:providers', static fn () => 'Private malformed response');
        $hook->on('primer:providers', static fn () => throw new LogicException('Private listener details'));
        $hook->on('primer:providers', fn () => [
            new stdClass(),
            $this->descriptor('Bad ID'),
            $first,
            $this->descriptor('suite:tier', ['tier' => 'sometimes']),
            $this->descriptor('suite:layer', ['layer' => 'global']),
            $this->descriptor('suite:applies', ['applies' => []]),
            $this->descriptor('suite:render', ['render' => []]),
            $second,
        ]);

        $this->assertSame([$first, $second], (new Providers($this->container))->collect());
        foreach ([
            'Primer: skipped provider listener (string)',
            'Primer: skipped provider "" (invalid id)',
            'Primer: skipped provider "Bad ID" (invalid id)',
            'Primer: skipped provider "suite:first" (duplicate id)',
            'Primer: skipped provider "suite:tier" (invalid tier)',
            'Primer: skipped provider "suite:layer" (invalid layer)',
            'Primer: skipped provider "suite:applies" (applies not callable)',
            'Primer: skipped provider "suite:render" (render not callable)',
        ] as $message) {
            $this->assertContains($message, $messages);
        }
        $this->assertStringNotContainsString('Private', implode("\n", $messages));
    }

    public function testPacksApplicableProvidersWithTheRemainingLayerShare(): void
    {
        $scope = ['project_id' => $this->project, 'task_id' => 42];
        $budgets = [];
        $providers = [
            $this->descriptor('required', [
                'tier' => 'always',
                'render' => static fn () => 'Required live text',
            ]),
            $this->descriptor('fits', [
                'applies' => static fn (array $candidate): bool => $candidate === $scope,
                'render' => static function (array $candidate, int $budget) use (&$budgets, $scope): string {
                    $budgets[] = [$candidate, $budget];

                    return str_repeat('p', $budget * 3);
                },
            ]),
            $this->descriptor('large', [
                'render' => static function (array $candidate, int $budget) use (&$budgets): string {
                    $budgets[] = [$candidate, $budget];

                    return str_repeat('x', $budget * 3 + 1);
                },
            ]),
            $this->descriptor('hidden', ['applies' => static fn (): bool => false]),
        ];
        $this->container['hook']->on('primer:providers', static fn () => $providers);

        $result = $this->pack([], 500, $scope);

        $this->assertSame(['required', 'fits', 'large'], array_column($result['docs'], 'id'));
        $this->assertSame([true, true, false], array_column($result['docs'], 'included'));
        $this->assertCount(2, $budgets);
        $this->assertSame($scope, $budgets[0][0]);
        $this->assertGreaterThan(0, $budgets[0][1]);
        $this->assertLessThan(200, $budgets[0][1]);
        $this->assertSame([$scope, 0], $budgets[1]);
        $this->assertStringContainsString("## required (provider required · project)\n\nRequired live text", $result['markdown']);
        $this->assertStringContainsString('- [large](primer:provider/large) — Live status · optional · project · not included', $result['markdown']);
        $this->assertLessThanOrEqual(400, $result['tokens_estimate']);
    }

    public function testProviderErrorsAreIsolatedAndOnlyExceptionClassesAreShown(): void
    {
        $this->container['hook']->on('primer:providers', fn () => [
            $this->descriptor('broken', ['render' => static fn () => throw new LogicException('Private render details')]),
            $this->descriptor('wrong-type', ['tier' => 'always', 'render' => static fn () => []]),
            $this->descriptor('broken-filter', ['applies' => static fn () => throw new RuntimeException('Private filter details')]),
            $this->descriptor('works'),
        ]);

        $result = $this->pack([]);

        $this->assertStringContainsString('- [broken](primer:provider/broken) — Live status · optional · project · unavailable (LogicException)', $result['markdown']);
        $this->assertStringContainsString('- [wrong-type](primer:provider/wrong-type) — Live status · always · project · unavailable (TypeError)', $result['markdown']);
        $this->assertStringContainsString('- [broken-filter](primer:provider/broken-filter) — Live status · optional · project · unavailable (RuntimeException)', $result['markdown']);
        $this->assertStringNotContainsString('Private', $result['markdown']);
        $this->assertStringContainsString("## works (provider works · project)\n\nLive body", $result['markdown']);
    }

    public function testReplayListsApplicableProvidersWithoutCallingRender(): void
    {
        $calls = 0;
        $this->container['hook']->on('primer:providers', fn () => [
            $this->descriptor('live', [
                'tier' => 'always',
                'render' => static function () use (&$calls): string {
                    $calls++;

                    return 'Live body';
                },
            ]),
        ]);

        $result = $this->pack([], replay: true);

        $this->assertStringEndsWith('- [live](primer:provider/live) — Live status · always · project · live, not replayable', $result['markdown']);
        $this->assertFalse($result['docs'][0]['included']);
        $this->assertSame(0, $calls);
    }

    public function testEmbedsUseTheFirstNonemptyStringAndOtherwiseFallBackToLinks(): void
    {
        $calls = [];
        $hook = $this->container['hook'];
        $hook->on('primer:embed', static fn () => throw new LogicException('Private embed details'));
        $hook->on('primer:embed', static fn () => '');
        $hook->on('primer:embed', static function (...$args) use (&$calls): ?string {
            $calls[] = $args;

            return $args[1] === 12 ? 'Rendered artifact' : null;
        });
        $hook->on('primer:embed', static fn (string $type, int $id): string => $id === 12 ? 'Later answer' : '');

        $result = $this->pack(['docs' => [
            $this->doc('![[artifact:12@3]] / ![[artifact:13@4]] / [[Read next]]'),
        ]]);

        $this->assertSame([['artifact', 12, 3], ['artifact', 13, 4]], $calls);
        $this->assertStringEndsWith('Rendered artifact / [artifact 13 v4](primer:embed/artifact/13@4) / [[Read next]]', $result['markdown']);
    }

    public function testExpandedEmbedSizeDeterminesInclusion(): void
    {
        $this->container['hook']->on('primer:embed', static fn (): string => str_repeat('embedded ', 100));
        $resolved = ['docs' => [$this->doc('![[artifact:12@3]]')]];

        $small = $this->pack($resolved, 150);
        $this->assertFalse($small['docs'][0]['included']);
        $this->assertStringEndsWith(' · not included', $small['markdown']);
        $this->assertStringNotContainsString('embedded', $small['markdown']);

        $large = $this->pack($resolved, 1000);
        $this->assertTrue($large['docs'][0]['included']);
        $this->assertStringEndsWith(str_repeat('embedded ', 100), $large['markdown']);
    }

    public function testExpandsEmbedsOnlyOutsideFencesAndInlineCode(): void
    {
        $calls = [];
        $this->container['hook']->on('primer:embed', static function (...$args) use (&$calls): string {
            $calls[] = $args;

            return 'Rendered artifact';
        });
        $examples = <<<'MARKDOWN'
        ````md
        ![[artifact:1@3]]
        ```
        ![[artifact:2@3]]
        ````

        ~~~
        ![[artifact:3@3]]
        ~~~~

        `![[artifact:4@3]]` and `` `![[artifact:5@3]]` ``
        MARKDOWN;
        $unclosed = "~~~\n![[artifact:6@3]]";

        $result = $this->pack(['docs' => [
            $this->doc($examples."\n\n![[artifact:12@3]]\n\n".$unclosed),
        ]]);

        $this->assertSame([['artifact', 12, 3]], $calls);
        $this->assertStringEndsWith($examples."\n\nRendered artifact\n\n".$unclosed, $result['markdown']);
    }

    public function testReplayOnlyUsesProvidersRegisteredWithTheHook(): void
    {
        $result = $this->pack(['providers' => [$this->descriptor('legacy')]], replay: true);

        $this->assertSame([], $result['docs']);
        $this->assertSame("# Context\n\n## Index", $result['markdown']);
    }

    private function descriptor(string $id, array $overrides = []): array
    {
        return $overrides + [
            'id' => $id, 'title' => $id, 'description' => 'Live status',
            'tier' => 'optional', 'layer' => 'project',
            'applies' => static fn (): bool => true,
            'render' => static fn (): string => 'Live body',
        ];
    }

    private function doc(string $body): array
    {
        return [
            'doc' => ['id' => 1, 'title' => 'Guide', 'description' => 'Summary', 'tier' => 'optional'],
            'revision' => ['number' => 1, 'body' => $body],
            'layer' => 'task',
        ];
    }

    private function pack(array $resolved, int $budget = 8000, array $scope = [], bool $replay = false): array
    {
        return (new Packer(new Providers($this->container)))->pack($resolved, $budget, $scope, $replay);
    }
}
