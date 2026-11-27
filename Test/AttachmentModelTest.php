<?php

use Kanboard\Plugin\Primer\Model\AttachmentModel;
use KanboardTests\units\Base;

require_once __DIR__.'/PrimerHarness.php';

class AttachmentModelTest extends Base
{
    use PrimerHarness;

    private int $now;
    private int $docId;
    private int $globalDocId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPrimer();
        $this->now = self::NOW;
        $this->container['primerClock'] = $this->container->protect(fn (): int => $this->now);
        $docs = $this->container['primerDocModel'];
        $this->docId = $docs->create($this->project, ['title' => 'Handbook'], $this->users['member']);
        $this->globalDocId = $docs->create(null, ['title' => 'Suite handbook'], $this->users['member']);
    }

    public function testCreateStoresDefaultAttachmentsForProjectAndGlobalDocs(): void
    {
        $rows = $this->container['db']->getConnection()
            ->query('SELECT * FROM primer_attachments ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);

        $this->assertCount(2, $rows);
        $this->assertSame($this->docId, (int) $rows[0]['doc_id']);
        $this->assertSame('project', $rows[0]['scope_type']);
        $this->assertSame((string) $this->project, $rows[0]['scope_id']);
        $this->assertSame($this->globalDocId, (int) $rows[1]['doc_id']);
        $this->assertSame('global', $rows[1]['scope_type']);
        $this->assertNull($rows[1]['scope_id']);
        foreach ($rows as $row) {
            $this->assertSame(self::NOW, (int) $row['created_at']);
            $this->assertSame($this->users['member'], (int) $row['created_by']);
            $this->assertNull($row['removed_at']);
        }
    }

    public function testAttachesProjectScopesAndAnUncreatedTag(): void
    {
        $attachments = new AttachmentModel($this->container);
        $targets = [
            'swimlane' => $this->swimlanes['Design'],
            'column' => $this->targetId('column', $this->project),
            'category' => $this->targetId('category', $this->project),
            'task' => $this->targetId('task', $this->project),
            'tag' => 'Future tag',
        ];
        foreach ($targets as $type => $scopeId) {
            $attachments->attach($this->docId, $type, $scopeId, $this->users['manager']);
        }

        $this->assertSame(
            ['project' => (string) $this->project] + array_map('strval', $targets),
            array_column($attachments->liveAt($this->docId, self::NOW), 'scope_id', 'scope_type')
        );
    }

    public static function rejectedScopes(): array
    {
        return [
            'global on project doc' => ['global'],
            'project on global doc' => ['project', true],
            'other project' => ['project'],
            'other swimlane' => ['swimlane'],
            'other column' => ['column'],
            'other category' => ['category'],
            'other task' => ['task'],
            'unknown scope' => ['unknown'],
        ];
    }

    /** @dataProvider rejectedScopes */
    public function testRejectsInvalidScopes(string $type, bool $globalDoc = false): void
    {
        $scopeId = match ($type) {
            'global' => null,
            'project' => $globalDoc ? $this->project : $this->otherProject,
            'unknown' => 1,
            default => $this->targetId($type, $this->otherProject),
        };

        $attachments = new AttachmentModel($this->container);
        $this->expectException(InvalidArgumentException::class);
        $attachments->attach($globalDoc ? $this->globalDocId : $this->docId, $type, $scopeId, $this->users['manager']);
    }

    public function testDuplicateLiveAttachmentsKeepOriginalRows(): void
    {
        $attachments = new AttachmentModel($this->container);
        $attachments->attach($this->docId, 'tag', 'Future tag', $this->users['manager']);
        $original = $attachments->liveAt($this->docId, self::NOW);
        $global = $attachments->liveAt($this->globalDocId, self::NOW);
        $this->assertCount(2, $original);
        $this->assertCount(1, $global);

        $this->now++;
        $attachments->attach($this->docId, 'project', (string) $this->project, $this->users['manager']);
        $attachments->attach($this->docId, 'tag', 'Future tag', $this->users['manager']);
        $attachments->attach($this->globalDocId, 'global', null, $this->users['manager']);

        $this->assertSame($original, $attachments->liveAt($this->docId, $this->now));
        $this->assertSame($global, $attachments->liveAt($this->globalDocId, $this->now));
    }

    public function testDetachPreservesHistoryAcrossRemovalAndReattachment(): void
    {
        $attachments = new AttachmentModel($this->container);
        $created = ++$this->now;
        $attachments->attach($this->docId, 'tag', 'Future tag', $this->users['manager']);
        $original = $attachments->liveAt($this->docId, $created);
        $this->assertSame(['project'], array_column($attachments->liveAt($this->docId, $created - 1), 'scope_type'));
        $this->assertSame(['project', 'tag'], array_column($original, 'scope_type'));

        $removed = ++$this->now;
        $id = (int) $original[1]['id'];
        $attachments->detach($id);
        $this->now++;
        $attachments->detach($id);
        $attachments->attach($this->docId, 'tag', 'Future tag', $this->users['manager']);

        $historical = $attachments->liveAt($this->docId, $created);
        $this->assertSame($id, (int) $historical[1]['id']);
        $this->assertSame($removed, (int) $historical[1]['removed_at']);
        $this->assertSame(['project'], array_column($attachments->liveAt($this->docId, $removed), 'scope_type'));
        $current = $attachments->liveAt($this->docId, $this->now);
        $this->assertSame(['project', 'tag'], array_column($current, 'scope_type'));
        $this->assertNotSame($id, (int) $current[1]['id']);
        $this->assertNull($current[1]['removed_at']);
    }

    private function targetId(string $type, int $projectId): int
    {
        return (int) match ($type) {
            'swimlane' => $this->container['swimlaneModel']->getFirstActiveSwimlaneId($projectId),
            'column' => $this->container['columnModel']->getFirstColumnId($projectId),
            'category' => $this->container['categoryModel']->create(['project_id' => $projectId, 'name' => 'Review']),
            'task' => $this->container['taskCreationModel']->create(['project_id' => $projectId, 'title' => 'Review']),
        };
    }
}
