<?php

use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Exception\ResponseException;
use JsonRPC\Server;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Primer\Model\NoteModel;
use Kanboard\Plugin\Primer\Model\Porter;
use Kanboard\Plugin\Primer\Plugin;
use KanboardTests\units\Base;

require_once __DIR__.'/PrimerHarness.php';

// The MCP handlers. ProcedureTest covers the JSON-RPC procedures, whose results stay as they were.
class McpContextTest extends Base
{
    use PrimerHarness;

    private const TABLES = ['primer_docs', 'primer_revisions', 'primer_attachments', 'primer_deliveries', 'primer_delivery_items', 'settings'];
    private int $now = self::NOW;
    private array $handlers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['api'] = new Server();
        $this->setUpPrimer();
        $this->container['primerClock'] = $this->container->protect(fn (): int => $this->now);
        $this->handlers = (new Plugin($this->container))->getMcpHandlers();
        $this->loginAs('member');
    }

    // Kills: a handler without a user check, or export and deliveries opened to viewers.
    public function testEachActionChecksItsRoleOnEveryCall(): void
    {
        $doc = $this->doc('Runbook');
        $project = ['project_id' => $this->project];
        $calls = [
            'contextGet' => $project, 'contextDoc' => ['doc_id' => $doc], 'contextList' => $project,
            'contextHistory' => ['doc_id' => $doc], 'contextExport' => $project, 'contextDeliveries' => $project,
        ];
        $this->assertSame(array_keys($calls), array_keys($this->handlers));
        $this->users['disabled'] = (int) $this->container['userModel']->create(['username' => 'disabled']);
        $this->container['projectUserRoleModel']->addUser($this->project, $this->users['disabled'], Role::PROJECT_MANAGER);
        $this->container['userModel']->disable($this->users['disabled']);
        $this->users['admin'] = (int) $this->container['userModel']->create(['username' => 'boss', 'role' => Role::APP_ADMIN]);
        foreach (['manager' => 6, 'member' => 6, 'admin' => 6, 'viewer' => 4, 'outsider' => 0, 'disabled' => 0, '' => 0] as $user => $count) {
            $user === '' ? $_SESSION = [] : $this->loginAs($user);
            foreach (array_keys($calls) as $index => $handler) {
                $this->assertSame($index < $count, $this->allowed($handler, $calls[$handler]), "$user $handler");
            }
        }
    }

    // Kills: an id trusted without its project, and a refusal that tells an existing id from a missing one.
    public function testForeignAndMissingIdsAreRefusedAlike(): void
    {
        $foreign = $this->doc('Other brief', $this->otherProject);
        $task = $this->task($this->otherProject);
        foreach ([$foreign, 99999] as $id) {
            $this->assertFalse($this->allowed('contextDoc', ['doc_id' => $id]));
            $this->assertFalse($this->allowed('contextHistory', ['doc_id' => $id]));
        }
        foreach ([$task, 99999] as $id) {
            $this->assertFalse($this->allowed('contextGet', ['task_id' => $id]));
        }
        $lane = (int) $this->container['swimlaneModel']->getFirstActiveSwimlaneId($this->otherProject);
        $this->assertRefused('swimlane_id must belong', 'contextGet', ['project_id' => $this->project, 'swimlane_id' => $lane]);
        $this->assertRefused('task_id must belong', 'contextDeliveries', ['project_id' => $this->project, 'task_id' => $task]);
        $this->assertSame([], $this->handlers['contextList'](['project_id' => $this->project]));
    }

    // Kills: a history wider than the web page, which shows live curated project docs only.
    public function testHistoryIsForTheDocsThePageShows(): void
    {
        $doc = $this->doc('Runbook', body: 'One');
        $this->now++;
        $this->container['primerDocModel']->save($doc, 'Two', $this->fields('Runbook'), $this->users['manager'], 1);
        $this->loginAs('viewer');
        $this->assertSame([
            'revisions' => [
                ['revision' => 2, 'author' => 'manager', 'created_at' => self::NOW + 1, 'hash' => hash('sha256', 'Two')],
                ['revision' => 1, 'author' => 'member', 'created_at' => self::NOW, 'hash' => hash('sha256', 'One')],
            ],
            'next_offset' => null,
        ], $this->handlers['contextHistory'](['doc_id' => $doc]));
        $page = $this->handlers['contextHistory'](['doc_id' => $doc, 'limit' => 1]);
        $this->assertSame([[2], 1], [array_column($page['revisions'], 'revision'), $page['next_offset']]);
        $page = $this->handlers['contextHistory'](['doc_id' => $doc, 'limit' => 1, 'offset' => 1]);
        $this->assertSame([[1], null], [array_column($page['revisions'], 'revision'), $page['next_offset']]);

        $note = (new NoteModel($this->container))->append('project', $this->project, 'Entry', 0, $this->users['viewer'])['doc_id'];
        $global = $this->doc('House rules', 0);
        $this->container['primerDocModel']->remove($doc);
        foreach ([$note, $global, $doc] as $id) {
            $this->assertFalse($this->allowed('contextHistory', ['doc_id' => $id]));
        }
    }

    // Kills: any write behind a read-only token: a delivery row, a prune or its marker.
    public function testAReadOnlyTokenWritesNothing(): void
    {
        $doc = $this->doc('Runbook', body: 'Restart.', tier: 'always');
        $project = ['project_id' => $this->project];
        $this->handlers['contextGet']($project);
        $this->now += 400 * 86400;
        $written = $this->handlers['contextGet']($project);
        $this->container['mcpServerTokenScope'] = 'read';
        $this->now += 400 * 86400;
        $before = $this->snapshot();
        $read = $this->handlers['contextGet']($project);
        $this->assertFalse($read['logged']);
        $this->assertSame($written['markdown'], $read['markdown']);
        $this->assertRefused('context_overflow', 'contextGet', $project + ['budget' => 10]);
        foreach (['contextDoc' => ['doc_id' => $doc], 'contextList' => $project, 'contextHistory' => ['doc_id' => $doc],
            'contextExport' => $project, 'contextDeliveries' => $project] as $handler => $args) {
            $this->handlers[$handler]($args);
        }
        $this->assertSame($before, $this->snapshot());
    }

    // Kills: a write token's get that stops logging, and a changed bundle.
    public function testAWriteTokenIsLoggedAsBefore(): void
    {
        $this->doc('Runbook', body: str_repeat('body ', 100), tier: 'always');
        $args = ['task_id' => $this->task($this->project)];
        $direct = $this->container['api']->getProcedureHandler()->executeProcedure('contextGet', $args);
        $this->assertSame(1, $this->container['db']->table('primer_deliveries')->count());
        $this->container['mcpServerTokenScope'] = 'write';
        $this->assertSame($direct + ['logged' => true], $this->handlers['contextGet']($args));
        $this->assertRefused('context_overflow', 'contextGet', $args + ['budget' => 10]);
        $log = $this->handlers['contextDeliveries'](['project_id' => $this->project]);
        $this->assertEqualsCanonicalizing([['ok', 2], ['overflow', 1]], array_map(static fn (array $row): array => [$row['outcome'], $row['count']], $log['deliveries']));
    }

    // Kills: an overflow message without the numbers, or one that lists every doc.
    public function testTheOverflowMessageSaysWhatToDo(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $ids[$i] = $this->doc('Rules '.$i, body: str_repeat('x', 300 * $i), tier: 'always');
        }
        try {
            $this->container['api']->getProcedureHandler()->executeProcedure('contextGet', ['project_id' => $this->project, 'budget' => 1000]);
            $this->fail('No overflow');
        } catch (ResponseException $error) {
            $this->assertSame(-32001, $error->getCode());
            $needed = $error->getData()['needed'];
        }
        try {
            $this->handlers['contextGet'](['project_id' => $this->project, 'budget' => 1000]);
            $this->fail('No overflow');
        } catch (InvalidArgumentException $error) {
            $message = $error->getMessage();
        }
        $this->assertStringStartsWith("context_overflow: the required context needs $needed tokens, and a budget of 1000 leaves 800. Raise budget. Largest required docs: #{$ids[12]} Rules 12, #{$ids[11]} Rules 11,", $message);
        $this->assertStringEndsWith("#{$ids[3]} Rules 3.", $message);
    }

    // Kills: a changed row, a missing default or ceiling, and a page that skips or repeats a doc.
    public function testListKeepsItsRowsAndIsPaged(): void
    {
        for ($i = 1; $i <= 101; $i++) {
            $ids[] = $this->doc(sprintf('Doc %03d', $i), $i % 2 ? $this->project : 0, 'shared word');
        }
        $project = ['project_id' => $this->project];
        $all = $this->container['api']->getProcedureHandler()->executeProcedure('contextDocList', $project);
        $this->assertSame($ids, array_column($all, 'id'));
        $this->assertSame(array_slice($all, 0, 50), $this->handlers['contextList']($project));
        $this->assertSame(array_slice($all, 0, 1), $this->handlers['contextList']($project + ['limit' => 1]));
        $this->assertSame(array_slice($all, 1), $this->handlers['contextList']($project + ['limit' => 100, 'offset' => 1]));
        $this->assertSame([], $this->handlers['contextList']($project + ['offset' => 101]));
        $found = $this->handlers['contextList']($project + ['query' => 'shared', 'limit' => 2, 'offset' => 100]);
        $this->assertSame([$ids[100]], array_column($found, 'id'));
        foreach (['contextList' => $project, 'contextExport' => $project, 'contextHistory' => ['doc_id' => $ids[0]]] as $handler => $args) {
            $this->assertRefused('limit must be at most 100', $handler, $args + ['limit' => 101]);
        }
    }

    // Kills: a body cut inside a character, and parts that do not join to the original.
    public function testALongBodyIsReadInParts(): void
    {
        $body = 'x'.str_repeat('é😀', 60000);
        $doc = $this->doc('Long', body: $body);
        $first = $this->handlers['contextDoc'](['doc_id' => $doc]);
        $this->assertSame(strlen($body), $first['body_bytes']);
        $this->assertLessThanOrEqual(65536, strlen($first['body']));
        $this->assertSame(hash('sha256', $body), $first['hash']);
        $read = $first['body'];
        for ($part = $first, $calls = 1; $part['next_body_offset'] !== null; $calls++) {
            $this->assertSame(strlen($read), $part['next_body_offset']);
            $part = $this->handlers['contextDoc'](['doc_id' => $doc, 'body_offset' => $part['next_body_offset']]);
            $this->assertTrue(mb_check_encoding($part['body'], 'UTF-8'));
            $read .= $part['body'];
        }
        $this->assertSame([$body, 6], [$read, $calls]);
        $inside = $this->handlers['contextDoc'](['doc_id' => $doc, 'body_offset' => 2]);
        $this->assertStringStartsWith('é😀', $inside['body']);
        $this->assertSame(1 + strlen($inside['body']), $inside['next_body_offset']);
        $this->assertRefused('past the end', 'contextDoc', ['doc_id' => $doc, 'body_offset' => strlen($body) + 1]);
    }

    // Kills: a short doc or a missing one that no longer answers as before.
    public function testAShortDocKeepsItsShape(): void
    {
        $doc = $this->doc('Runbook', body: 'Restart.');
        $direct = $this->container['api']->getProcedureHandler()->executeProcedure('contextDocGet', ['doc_id' => $doc]);
        $this->assertSame($direct + ['body_bytes' => 8, 'next_body_offset' => null], $this->handlers['contextDoc'](['doc_id' => $doc]));
        $this->assertSame($doc, $this->handlers['contextDoc'](['project_id' => $this->project, 'title' => 'runbook', 'revision' => 0])['id']);
        $this->assertNull($this->handlers['contextDoc'](['project_id' => $this->project, 'title' => 'Nothing']));
        $this->assertNull($this->handlers['contextDoc'](['doc_id' => $doc, 'revision' => 9]));
    }

    // Kills: file names that depend on the page, a byte cap that returns nothing, and a lost or repeated file.
    public function testExportPagesJoinToTheFullExport(): void
    {
        $this->doc('House rules', body: 'One');
        $this->doc('House  rules', body: str_repeat('a', 200000));
        $this->doc('House: rules', body: str_repeat('b', 300000));
        $this->doc('Zebra', body: 'Two');
        $full = (new Porter($this->container))->export($this->project);
        $this->assertSame(['files'], array_keys($full));
        $paths = array_column($full['files'], 'path');
        $this->assertEqualsCanonicalizing(['house-rules.md', 'house-rules-2.md', 'house-rules-3.md', 'zebra.md'], $paths);
        foreach ([['limit' => 1], [], ['limit' => 100]] as $args) {
            $files = [];
            $offset = 0;
            for ($pages = 0; $offset !== null; $pages++) {
                $page = $this->handlers['contextExport'](['project_id' => $this->project, 'offset' => $offset] + $args);
                $this->assertNotSame([], $page['files']);
                $files = [...$files, ...$page['files']];
                $offset = $page['next_offset'];
            }
            $this->assertSame($full['files'], $files);
            $this->assertSame($args === ['limit' => 1] ? 4 : 3, $pages);
        }
        $this->assertSame(['files' => [], 'next_offset' => null], $this->handlers['contextExport'](['project_id' => $this->project, 'offset' => 4]));
    }

    // Kills: a changed default or ceiling of the delivery log, and a wrong next_offset.
    public function testDeliveriesKeepTheirShapeAndSayWhereToContinue(): void
    {
        $project = ['project_id' => $this->project];
        foreach ([100, 200, 300] as $budget) {
            $this->handlers['contextGet']($project + ['budget' => $budget]);
        }
        $direct = $this->container['api']->getProcedureHandler()->executeProcedure('contextDeliveries', $project);
        $this->assertSame($direct + ['next_offset' => null], $this->handlers['contextDeliveries']($project));
        $this->assertSame(2, $this->handlers['contextDeliveries']($project + ['limit' => 2])['next_offset']);
        $this->assertNull($this->handlers['contextDeliveries']($project + ['limit' => 2, 'offset' => 2])['next_offset']);
        $this->assertNull($this->handlers['contextDeliveries']($project + ['limit' => 500, 'offset' => 7])['next_offset']);
        $this->assertRefused('at most 500', 'contextDeliveries', $project + ['limit' => 501]);
    }

    // Kills: a review link to another scope, or a relative one.
    public function testNoteAppendSaysWhereAPersonReviewsTheNote(): void
    {
        $task = $this->task($this->project);
        $result = $this->container['api']->getProcedureHandler()->executeProcedure('contextNoteAppend', ['scope_type' => 'task', 'scope_id' => $task, 'body' => 'Entry']);
        $this->assertSame(['doc_id', 'revision', 'review_url'], array_keys($result));
        $expected = $this->container['helper']->url->to('NoteController', 'panel', ['plugin' => 'Primer', 'project_id' => $this->project, 'scope_type' => 'task', 'scope_id' => $task], '', true);
        $this->assertSame($expected, $result['review_url']);
        $this->assertStringStartsWith('http', $result['review_url']);
    }

    private function allowed(string $handler, array $args): bool
    {
        try {
            $this->handlers[$handler]($args);
            return true;
        } catch (AccessDeniedException) {
            return false;
        }
    }

    private function assertRefused(string $message, string $handler, array $args): void
    {
        try {
            $this->handlers[$handler]($args);
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString($message, $error->getMessage());
            return;
        }
        $this->fail("$handler accepted ".json_encode($args));
    }

    private function loginAs(string $user): void
    {
        $_SESSION['user'] = $this->container['userModel']->getById($this->users[$user]);
    }

    private function task(int $projectId): int
    {
        return (int) $this->container['taskCreationModel']->create(['title' => 'Work item', 'project_id' => $projectId]);
    }

    private function fields(string $title): array
    {
        return ['title' => $title, 'description' => '', 'tier' => 'optional', 'replaces_id' => null];
    }

    private function doc(string $title, ?int $projectId = null, string $body = '', string $tier = 'optional'): int
    {
        return $this->container['primerDocModel']->create(($projectId ?? $this->project) ?: null, compact('title', 'body', 'tier'), $this->users['member']);
    }

    private function snapshot(): array
    {
        return array_map(fn (string $table): array => $this->container['db']->table($table)->findAll(), self::TABLES);
    }
}
