<?php

use Kanboard\Plugin\Primer\Api\PrimerProcedure;
use KanboardTests\units\Base;

class McpContractTest extends Base
{
    public function testManifestMatchesPrimerProcedures(): void
    {
        $path = __DIR__.'/../docs/mcp-tools.json';
        $this->assertFileExists($path);
        $manifest = json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
        $metadata = json_decode(file_get_contents(__DIR__.'/../plugin.json'), false, 512, JSON_THROW_ON_ERROR);

        $this->assertIsObject($manifest);
        $this->assertSame('Primer', $manifest->plugin);
        $this->assertSame($metadata->version, $manifest->version);

        $expectedActions = [
            'context_read' => [
                'get' => ['contextGet', [-32001, -32602]],
                'doc' => ['contextDocGet', []],
                'list' => ['contextDocList', []],
                'export' => ['contextExport', []],
                'deliveries' => ['contextDeliveries', [-32602]],
            ],
            'context_write' => [
                'note_append' => ['contextNoteAppend', [-32002, -32003, -32602]],
            ],
        ];

        $this->assertIsArray($manifest->tools);
        $this->assertSameListItems(array_keys($expectedActions), array_column($manifest->tools, 'name'));

        $procedure = new ReflectionClass(PrimerProcedure::class);
        $mappedMethods = [];
        foreach ($manifest->tools as $tool) {
            $this->assertIsObject($tool);
            $this->assertIsString($tool->description);
            $this->assertNotSame('', trim($tool->description));
            $this->assertIsObject($tool->annotations);
            if ($tool->name === 'context_read') {
                $this->assertSame(true, $tool->annotations->readOnlyHint ?? null);
            } else {
                $this->assertFalse(property_exists($tool->annotations, 'readOnlyHint'));
            }

            $actions = $expectedActions[$tool->name];
            $this->assertIsArray($tool->actions);
            $this->assertSameListItems(array_keys($actions), array_column($tool->actions, 'name'));
            foreach ($tool->actions as $action) {
                $this->assertIsObject($action);
                [$method, $errors] = $actions[$action->name];
                $this->assertSame($method, $action->procedure);
                $this->assertSame($errors, $action->errors);
                $this->assertSame([], array_diff($action->errors, array_map('intval', array_keys(get_object_vars($manifest->errors)))), $action->name.' names an undeclared error');
                $this->assertParametersMatch($procedure->getMethod($method), $action->params);
                if ($action->name === 'deliveries') {
                    $this->assertSame(['project_id'], $action->params->required);
                    $this->assertSameListItems(
                        ['task_id', 'user_id', 'since', 'until', 'limit', 'offset'],
                        $action->params->optional
                    );
                }
                $mappedMethods[] = $method;
            }
        }

        $publicMethods = [];
        foreach ($procedure->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (!$method->isConstructor()) {
                $publicMethods[] = $method->getName();
            }
        }
        $this->assertSameListItems($publicMethods, $mappedMethods);
        $this->assertErrorMap($manifest->errors);
    }

    private function assertParametersMatch(ReflectionMethod $method, mixed $params): void
    {
        $this->assertIsObject($params);
        $required = [];
        $optional = [];
        foreach ($method->getParameters() as $parameter) {
            if ($parameter->isDefaultValueAvailable()) {
                $optional[] = $parameter->getName();
            } else {
                $required[] = $parameter->getName();
            }
        }

        $this->assertSameListItems($required, $params->required, $method->getName().' required params');
        $this->assertSameListItems($optional, $params->optional, $method->getName().' optional params');
    }

    private function assertErrorMap(mixed $errors): void
    {
        $expected = [
            -32001 => ['context_overflow', ['budget', 'usable', 'needed', 'docs']],
            -32002 => ['revision_conflict', ['doc_id', 'current_revision']],
            -32003 => ['secret_detected', ['patterns']],
            // McpServer refuses a manifest whose actions name an error the map does not declare.
            -32602 => ['invalid_params', []],
        ];

        $this->assertIsObject($errors);
        $this->assertSameListItems(array_keys($expected), array_keys(get_object_vars($errors)));
        foreach ($expected as $code => [$message, $data]) {
            $this->assertIsObject($errors->{$code});
            $this->assertSame($message, $errors->{$code}->message);
            $this->assertSameListItems($data, $errors->{$code}->data);
        }
    }

    private function assertSameListItems(array $expected, mixed $actual, string $message = ''): void
    {
        $this->assertIsArray($actual, $message);
        sort($expected, SORT_STRING);
        sort($actual, SORT_STRING);
        $this->assertSame($expected, $actual, $message);
    }
}
