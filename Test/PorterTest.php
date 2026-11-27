<?php

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\Primer\Controller\PortController;
use Kanboard\Plugin\Primer\Model\AttachmentModel;
use Kanboard\Plugin\Primer\Model\DocModel;
use Kanboard\Plugin\Primer\Model\Frontmatter;
use Kanboard\Plugin\Primer\Model\Porter;
use KanboardTests\units\Base;

require_once __DIR__.'/PrimerHarness.php';

final class PorterTest extends Base
{
    use PrimerHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['route']->enable();
        $this->setUpPrimer();
    }

    public function testRoundTripKeepsExpiredReplacementAndAvailableAttachmentsInFreshProject(): void
    {
        $model = $this->container['primerDocModel'];
        $manager = $this->users['manager'];
        $old = $model->saveCurated($this->project, null, ['title' => 'Z old', 'body' => 'Keep me'],
            $manager, 0, null, self::NOW - 120, self::NOW - 60);
        $attachments = new AttachmentModel($this->container);
        $fields = [
            'title' => 'A new', 'tier' => 'always', 'description' => 'Current',
            'replaces_id' => $old, 'body' => "\nNew body\r\n",
        ];
        $tasks = $this->container['taskCreationModel'];
        $sourceTask = (int) $tasks->create(['project_id' => $this->project, 'title' => 'Work item']);
        $destTask = (int) $tasks->create(['project_id' => $this->otherProject, 'title' => 'Work item']);
        $this->assertGreaterThan(0, $sourceTask);
        $this->assertGreaterThan(0, $destTask);
        $this->assertNotSame($sourceTask, $destTask);
        $sourceColumn = $this->container['columnModel']->getAll($this->project)[0];
        $destColumn = $this->container['columnModel']->getAll($this->otherProject)[0];
        $this->container['tagModel']->create($this->project, 'ui');
        $this->container['categoryModel']->create(['project_id' => $this->project, 'name' => 'Support']);
        $sourceCategory = $this->container['categoryModel']->getAll($this->project)[0]['id'];
        $from = self::NOW - 60;
        $until = self::NOW + 60;
        $id = $model->saveCurated($this->project, null, $fields, $manager, 0, [
            ['scope_type' => 'project', 'scope_id' => $this->project],
            ['scope_type' => 'swimlane', 'scope_id' => $this->swimlanes['Design']],
            ['scope_type' => 'column', 'scope_id' => $sourceColumn['id']],
            ['scope_type' => 'category', 'scope_id' => $sourceCategory],
            ['scope_type' => 'tag', 'scope_id' => 'ui'],
            ['scope_type' => 'task', 'scope_id' => $sourceTask],
        ], $from, $until);
        $model->saveCurated($this->project, null, ['title' => 'Design only', 'body' => 'Details'],
            $manager, 0, [['scope_type' => 'swimlane', 'scope_id' => $this->swimlanes['Design']]], $from, null);
        $porter = new Porter($this->container);
        $export = $porter->export($this->project);
        $this->assertSame(['a-new.md', 'design-only.md', 'z-old.md'], array_column($export['files'], 'path'));
        $this->assertSame([
            'project', 'swimlane:Design', 'column:'.$sourceColumn['title'], 'category:Support', 'tag:ui', 'task:'.$sourceTask,
        ], Frontmatter::parse($export['files'][0]['content'])['frontmatter']['attach']);

        $result = $porter->import($this->otherProject, $export['files'], $this->users['outsider']);
        $this->assertSame(2, $result['created']);
        $this->assertSame(0, $result['updated']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame([['path' => 'design-only.md', 'reason' => 'No attachment could be resolved.']], $result['errors']);
        $this->assertSame([
            ['path' => 'a-new.md', 'reason' => 'unknown attach item: swimlane:Design'],
            ['path' => 'a-new.md', 'reason' => 'unknown attach item: category:Support'],
            ['path' => 'a-new.md', 'reason' => 'unknown attach item: tag:ui'],
            ['path' => 'a-new.md', 'reason' => 'unknown attach item: task:'.$sourceTask],
            ['path' => 'design-only.md', 'reason' => 'unknown attach item: swimlane:Design'],
        ], $result['warnings']);
        $this->assertEmpty($this->container['swimlaneModel']->getByName($this->otherProject, 'Design'));
        $this->assertEmpty($this->container['categoryModel']->getAll($this->otherProject));
        $this->assertNotContains('ui', $this->container['tagModel']->getAssignableList($this->otherProject));

        $rows = $this->container['db']->table('primer_docs')->eq('project_id', $this->otherProject)->findAll();
        $this->assertCount(2, $rows);
        $ids = array_column($rows, 'id', 'title');
        $doc = $model->get((int) $ids['A new']);
        $this->assertNotSame($id, (int) $doc['id']);
        $this->assertSame((int) $ids['Z old'], (int) $doc['replaces_id']);
        $this->assertSame([$from, $until], [(int) $doc['valid_from'], (int) $doc['valid_until']]);
        $this->assertSame('always', $doc['tier']);
        $this->assertSame('Current', $doc['description']);
        $this->assertSame($fields['body'], $doc['revision']['body']);
        $expired = $model->get((int) $ids['Z old']);
        $this->assertNotSame($old, (int) $expired['id']);
        $this->assertSame('Keep me', $expired['revision']['body']);
        $this->assertSame([self::NOW - 120, self::NOW - 60], [(int) $expired['valid_from'], (int) $expired['valid_until']]);
        $this->assertEquals([
            'project' => $this->otherProject, 'column' => $destColumn['id'],
        ], array_column($attachments->liveAt((int) $doc['id'], self::NOW), 'scope_id', 'scope_type'));
    }

    public function testImportMatchesByLocalIdThenByTitleAndReportsFileErrorsAndLint(): void
    {
        $model = $this->container['primerDocModel'];
        $manager = $this->users['manager'];
        $existing = $model->create($this->project, ['title' => 'Rename me'], $manager);
        $model->save($existing, 'Recent edit', [], $manager, 1);
        $byTitle = $model->create($this->project, ['title' => 'By title'], $manager);
        $foreign = $model->create($this->otherProject, ['title' => 'Foreign'], $manager);
        $files = [
            $this->file('renamed', ['primer_id' => $existing, 'revision' => 1, 'title' => 'Renamed', 'attach' => ['project']], 'password=example123'),
            $this->file('by-title', ['primer_id' => $foreign, 'revision' => 1, 'title' => 'BY TITLE', 'attach' => ['swimlane:Design']]),
            $this->file('unknown', ['title' => 'Unknown', 'attach' => ['project', 'swimlane:Uncreated']]),
            $this->file('empty', ['title' => 'Empty', 'attach' => []], 'password=example123'),
            $this->file('missing', ['title' => 'Missing']),
            $this->file('global', ['title' => 'Global', 'attach' => ['global']]),
        ];
        $result = (new Porter($this->container))->import($this->project, $files, $manager);
        $this->assertSame(1, $result['created']);
        $this->assertSame(2, $result['updated']);
        $this->assertSame(3, $result['skipped']);
        $this->assertSame(['empty.md', 'missing.md', 'global.md'], array_column($result['errors'], 'path'));
        $this->assertSame([
            ['path' => 'unknown.md', 'reason' => 'unknown attach item: swimlane:Uncreated'],
            ['path' => 'global.md', 'reason' => 'unknown attach item: global'],
            ['path' => 'renamed.md', 'reason' => 'file is from revision 1; current is 2'],
            ['path' => 'renamed.md', 'patterns' => ['assignment']],
        ], $result['warnings']);
        $this->assertSame('Renamed', $model->get($existing)['title']);
        $this->assertSame('Recent edit', $model->get($existing, 2)['revision']['body']);
        $this->assertSame('password=example123', $model->get($existing, 3)['revision']['body']);
        $this->assertSame('BY TITLE', $model->get($byTitle, 2)['title']);
        $this->assertSame('Foreign', $model->get($foreign)['title']);
        $this->assertSame(3, $this->container['db']->table('primer_docs')->eq('project_id', $this->project)->count());
        $this->assertEmpty($this->container['swimlaneModel']->getByName($this->project, 'Uncreated'));
        $this->assertSame(['swimlane'], array_column((new AttachmentModel($this->container))->liveAt($byTitle, self::NOW), 'scope_type'));
    }

    public function testImportReportsLockFailureAndContinuesWithoutLintingSkippedFile(): void
    {
        $model = new class($this->container) extends DocModel {
            private bool $failNextWrite = true;

            public function transaction(callable $operation): mixed
            {
                if ($this->failNextWrite) {
                    $this->failNextWrite = false;
                    throw new RuntimeException('Unable to acquire the Primer doc write lock.');
                }

                return parent::transaction($operation);
            }
        };
        $this->container['primerDocModel'] = $model;
        $files = [
            $this->file('lock', ['title' => 'Lock failure', 'attach' => ['project']], 'password=example123'),
            $this->file('next', ['title' => 'Next', 'attach' => ['project']]),
        ];

        $result = (new Porter($this->container))->import($this->project, $files, $this->users['manager']);
        $this->assertSame([
            'created' => 1, 'updated' => 0, 'skipped' => 1,
            'errors' => [['path' => 'lock.md', 'reason' => RuntimeException::class]], 'warnings' => [],
        ], $result);
        $docs = $this->container['db']->table('primer_docs')->eq('project_id', $this->project)->findAll();
        $this->assertSame(['Next'], array_column($docs, 'title'));
    }

    public function testProjectDownloadAndUploadRoutes(): void
    {
        $this->container['primerDocModel']->create($this->project, ['title' => 'Guide', 'body' => 'Exported'], $this->users['manager']);
        $files = (new Porter($this->container))->export($this->project)['files'];
        $this->assertSame("<!-- file: guide.md -->\n".$files[0]['content'], Porter::concatenate($files));

        $download = $this->visit('member', 'export');
        $upload = tempnam(sys_get_temp_dir(), 'primer-test-');
        $second = tempnam(sys_get_temp_dir(), 'primer-test-');
        try {
            $format = class_exists(ZipArchive::class) ? 'zip' : 'md';
            file_put_contents($upload, $format === 'zip' ? $download : $files[0]['content']);
            if ($format === 'zip') {
                $archive = new ZipArchive();
                $this->assertTrue($archive->open($upload));
                $this->assertSame($files[0]['content'], $archive->getFromName('guide.md'));
                $archive->close();
            } else {
                $this->assertSame(Porter::concatenate($files), $download);
            }
            $html = $this->visit('manager', 'import');
            $this->assertStringContainsString('enctype="multipart/form-data"', $html);
            $this->assertStringContainsString('name="files[]"', $html);
            $this->assertStringContainsString('name="csrf_token"', $html);
            $html = $this->visit('outsider', 'import', ['csrf_token' => $this->container['token']->getCSRFToken()], [
                'name' => ['primer.'.$format], 'tmp_name' => [$upload], 'error' => [UPLOAD_ERR_OK],
            ], $this->otherProject);
            $this->assertStringContainsString('1 created, 0 updated, 0 skipped', $html);
            file_put_contents($upload, $files[0]['content']);
            file_put_contents($second, $this->file('second', [
                'title' => 'Second', 'attach' => ['project', 'swimlane:<Unknown>'],
            ], 'password=example123')['content']);
            $html = $this->visit('outsider', 'import', ['csrf_token' => $this->container['token']->getCSRFToken()], [
                'name' => ['guide.md', 'second.md'], 'tmp_name' => [$upload, $second], 'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_OK],
            ], $this->otherProject);
            $this->assertStringContainsString('1 created, 1 updated, 0 skipped', $html);
            $this->assertStringContainsString('second.md — unknown attach item: swimlane:&lt;Unknown&gt;', $html);
            $this->assertStringContainsString('second.md may contain secrets (assignment).', $html);
        } finally {
            unlink($upload);
            unlink($second);
        }
    }

    public static function forbiddenRequests(): array
    {
        return [['member', 'import', null], ['outsider', 'import', []], ['manager', 'import', []], ['viewer', 'export', null]];
    }

    /** @dataProvider forbiddenRequests */
    public function testRoutesEnforceProjectAccessAndImportCsrf(string $user, string $action, ?array $post): void
    {
        $this->expectException(AccessForbiddenException::class);
        $this->visit($user, $action, $post);
    }

    private function file(string $name, array $metadata, string $body = ''): array
    {
        return ['path' => $name.'.md', 'content' => Frontmatter::write($metadata, $body)];
    }

    private function visit(string $user, string $action, ?array $post = null, array $files = [], ?int $project = null): string
    {
        $this->container['memoryCache']->flush();
        $_SESSION['user'] = $this->container['userModel']->getById($this->users[$user]) + ['theme' => 'auto'];
        $path = '/primer/project/'.($project ?? $this->project).'/'.$action;
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => $post === null ? 'GET' : 'POST',
            'PHP_SELF' => '/index.php', 'REQUEST_URI' => $path,
        ], [], $post ?? [], ['files' => $files]);
        $response = $this->getMockBuilder(Response::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['send'])->getMock();
        $this->container['response'] = $response;
        $router = $this->container['router'];
        $router->dispatch();
        $this->assertSame('Primer', $router->getPlugin());
        $this->assertSame('PortController', $router->getController());
        $this->assertSame($action, $router->getAction());
        (new PortController($this->container))->{$router->getAction()}();

        return (new ReflectionProperty(Response::class, 'httpBody'))->getValue($response);
    }
}
