<?php

use Kanboard\Plugin\Primer\Api\PrimerProcedure;
use Kanboard\Plugin\Primer\Model\PrimerApiModel;
use Kanboard\Plugin\Primer\Plugin;
use KanboardTests\units\Base;

// mcp-tools.json against the plugin and the suite's description rules.
class McpContractTest extends Base
{
    // Kills: a forgotten version bump, a second manifest, a tool naming a handler or procedure that is gone, a lost dependency.
    public function testManifestMatchesThePlugin(): void
    {
        $manifest = $this->manifest();
        $metadata = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['Primer', $metadata['version']], [$manifest['plugin'], $manifest['version']]);
        $this->assertSame('0.7.0', array_column($metadata['recommends'], 'min_version', 'plugin')['McpServer']);
        $this->assertFileDoesNotExist(__DIR__.'/../docs/mcp-tools.json');
        $handlers = (new Plugin($this->container))->getMcpHandlers();
        $this->assertContainsOnlyInstancesOf(Closure::class, $handlers);
        $this->assertSame(array_keys($handlers), array_column($manifest['tools'][0]['actions'], 'handler'));
    }

    // Kills: a 1.2 action renamed, removed, or given other required arguments; only history, paging and body_offset are new.
    public function testTheEarlierActionsKeepTheirArguments(): void
    {
        $procedure = new ReflectionClass(PrimerProcedure::class);
        [$read, $write] = $this->manifest()['tools'];
        $this->assertSame(['context_read', 'context_write'], [$read['name'], $write['name']]);
        $actions = array_column([...$read['actions'], ...$write['actions']], 'params', 'name');
        $this->assertSame(['get', 'doc', 'list', 'history', 'export', 'deliveries', 'note_append'], array_keys($actions));
        foreach (['get' => ['contextGet', []], 'doc' => ['contextDocGet', ['body_offset']], 'list' => ['contextDocList', ['limit', 'offset']],
            'export' => ['contextExport', ['limit', 'offset']], 'deliveries' => ['contextDeliveries', []], 'note_append' => ['contextNoteAppend', []],
        ] as $action => [$method, $added]) {
            $expected = ['required' => [], 'optional' => $added];
            foreach ($procedure->getMethod($method)->getParameters() as $parameter) {
                $expected[$parameter->isDefaultValueAvailable() ? 'optional' : 'required'][] = $parameter->getName();
            }
            $this->assertEqualsCanonicalizing($expected['required'], $actions[$action]['required'], $action);
            $this->assertEqualsCanonicalizing($expected['optional'], $actions[$action]['optional'], $action);
        }
    }

    // Kills: the structured errors of note_append dropped, which agents use to retry.
    public function testNoteAppendKeepsItsProcedureAndErrors(): void
    {
        $manifest = $this->manifest();
        $action = $manifest['tools'][1]['actions'][0];
        $this->assertSame(['contextNoteAppend', [-32002, -32003, -32602]], [$action['procedure'], $action['errors']]);
        $this->assertSame([
            -32002 => ['message' => 'revision_conflict', 'data' => ['doc_id', 'current_revision']],
            -32003 => ['message' => 'secret_detected', 'data' => ['patterns']],
            -32602 => ['message' => 'invalid_params', 'data' => []],
        ], $manifest['errors']);
    }

    // Kills: a write open to read-only tokens, an argument without a type, and limits that differ from the model's.
    public function testToolsDeclareTheirArgumentsAndEffects(): void
    {
        [$read, $write] = $this->manifest()['tools'];
        $this->assertSame([['readOnlyHint' => true], true], [$read['annotations'], $read['readTokens']]);
        $this->assertSame(['readOnlyHint' => false], $write['annotations']);
        $this->assertArrayNotHasKey('readTokens', $write);
        foreach ([$read, $write] as $tool) {
            $used = array_unique(array_merge(...array_map(static fn (array $action): array => array_merge(...array_values($action['params'])), $tool['actions'])));
            $this->assertEqualsCanonicalizing(array_keys($tool['argumentSchemas']), $used);
        }
        $this->assertSame(PrimerApiModel::MAX_BUDGET, $read['argumentSchemas']['budget']['maximum']);
        foreach ($read['argumentSchemas'] as $argument => $schema) {
            $this->assertSame($schema['type'] === 'integer' ? 0 : null, $schema['minimum'] ?? null, "$argument keeps 0 for unset");
        }
        $this->assertSame(['project', 'swimlane', 'task'], $write['argumentSchemas']['scope_type']['enum']);
    }

    // Kills: text over the suite's budget, which some clients cut or drop, and an action no description names.
    public function testTheDescriptionsFitTheBudget(): void
    {
        foreach ($this->manifest()['tools'] as $tool) {
            $name = $tool['name'];
            $this->assertLessThanOrEqual(64, strlen($tool['title']));
            $this->assertStringNotContainsString('_', $tool['title']);
            $text = $tool['description'];
            $this->assertGreaterThanOrEqual(200, strlen($text), $name);
            $this->assertLessThanOrEqual(600, strlen($text), $name);
            $sentences = preg_split('/\.\s+/', $text);
            $this->assertGreaterThanOrEqual(2, count($sentences), $name);
            $this->assertLessThanOrEqual(5, count($sentences), $name);
            $this->assertLessThan(250, strlen($sentences[0]), $name);
            $this->assertStringContainsString('Primer', $sentences[0]);
            $this->assertLessThanOrEqual(8, count($tool['actions']));
            foreach ($tool['actions'] as $action) {
                foreach (explode('_', $action['name']) as $word) {
                    $this->assertMatchesRegularExpression('/\b'.$word.'\b/i', $text, $name.' says '.$action['name']);
                }
            }
            foreach ($tool['argumentSchemas'] as $argument => $schema) {
                $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''), "$name.$argument");
            }
            $this->assertLessThan(5000, strlen(json_encode(self::published($tool), JSON_THROW_ON_ERROR)), $name);
        }
    }

    private function manifest(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../mcp-tools.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** The input schema as McpServer publishes it. */
    private static function published(array $tool): array
    {
        $properties = ['action' => ['type' => 'string', 'enum' => array_column($tool['actions'], 'name'), 'description' => 'Action to run']];
        $usage = [];
        foreach ($tool['actions'] as $action) {
            foreach ($action['params'] as $kind => $arguments) {
                foreach ($arguments as $argument) {
                    $usage[$argument][] = "{$action['name']} ($kind)";
                }
            }
        }
        foreach ($usage as $argument => $actions) {
            $schema = $tool['argumentSchemas'][$argument];
            $properties[$argument] = ['description' => trim(($schema['description'] ?? '').' Used by '.implode(', ', $actions).'.')] + $schema;
        }
        return ['type' => 'object', 'properties' => $properties, 'required' => ['action']];
    }
}
