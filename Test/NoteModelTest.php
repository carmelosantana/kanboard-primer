<?php

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Plugin\Primer\Model\AttachmentModel;
use Kanboard\Plugin\Primer\Model\DocModel;
use Kanboard\Plugin\Primer\Model\NoteModel;
use Kanboard\Plugin\Primer\Model\ScopeResolver;
use KanboardTests\units\Base;

require_once __DIR__.'/PrimerHarness.php';

class NoteModelTest extends Base
{
    use PrimerHarness;

    private int $now = self::NOW;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPrimer();
        $this->container['primerClock'] = $this->container->protect(fn (): int => $this->now);
    }

    public function testFirstAppendCreatesAnOptionalDocAttachedOnlyToItsScope(): void
    {
        $notes = new NoteModel($this->container);
        $task = (int) $this->container['taskCreationModel']->create(['title' => 'Work item', 'project_id' => $this->project]);
        foreach (['project' => $this->project, 'swimlane' => $this->swimlanes['Design'], 'task' => $task] as $type => $id) {
            $result = $notes->append($type, $id, 'First entry', 0, $this->users['bot']);
            $doc = $this->container['primerDocModel']->get($result['doc_id']);
            $this->assertSame(1, $result['revision']);
            $this->assertSame('notes', $doc['kind']);
            $this->assertSame('optional', $doc['tier']);
            $this->assertSame($this->users['bot'], (int) $doc['owner_id']);
            $this->assertSame($this->project, (int) $doc['project_id']);
            $this->assertSame("Notes — bot ($type $id)", $doc['title']);
            $this->assertSame('### '.gmdate('c', self::NOW)." — bot\n\nFirst entry", $doc['revision']['body']);
            $attachments = (new AttachmentModel($this->container))->liveAt($result['doc_id'], $this->now);
            $this->assertSame([$type], array_column($attachments, 'scope_type'));
            $this->assertSame([(string) $id], array_column($attachments, 'scope_id'));
        }
    }

    public function testLaterAppendsKeepOldRevisionsAndResolveOnlyNotesInScopeAtTheRequestedTime(): void
    {
        $notes = new NoteModel($this->container);
        $lane = $this->swimlanes['Design'];
        $bot = $notes->append('swimlane', $lane, 'First entry', 0, $this->users['bot']);
        $viewer = $notes->append('swimlane', $lane, 'A separate note', 0, $this->users['viewer']);
        $this->assertNotSame($bot['doc_id'], $viewer['doc_id']);
        $this->now++;
        $this->assertSame(['doc_id' => $bot['doc_id'], 'revision' => 2],
            $notes->append('swimlane', $lane, 'Second entry', 1, $this->users['bot']));

        $resolver = new ScopeResolver($this->container);
        $scope = ['project_id' => $this->project, 'swimlane_id' => $lane];
        $current = $resolver->resolve($scope, $this->now);
        $past = $resolver->resolve($scope, self::NOW);
        $this->assertSame([], $current['docs']);
        $this->assertSame(['swimlane', 'swimlane'], array_column($current['notes'], 'layer'));
        $this->assertSame([$bot['doc_id'], $viewer['doc_id']], array_map('intval', array_column(array_column($current['notes'], 'doc'), 'id')));
        $firstEntry = '### '.gmdate('c', self::NOW)." — bot\n\nFirst entry";
        $this->assertSame($firstEntry, $past['notes'][0]['revision']['body']);
        $this->assertSame($firstEntry."\n\n### ".gmdate('c', $this->now)." — bot\n\nSecond entry",
            $current['notes'][0]['revision']['body']);
        $this->assertSame([], $resolver->resolve(['project_id' => $this->project], $this->now)['notes']);
        $this->assertSame([], $resolver->resolve($scope, self::NOW - 1)['notes']);
    }

    public function testAccessIsCheckedAgainstTheScopesProject(): void
    {
        $this->expectException(AccessDeniedException::class);
        (new NoteModel($this->container))->append('swimlane', $this->swimlanes['Design'], 'Denied', 0, $this->users['outsider']);
    }

    public function testCumulativeLimitCountsHeadersAndSeparatorsAndLeavesRevisionUnchanged(): void
    {
        $notes = new NoteModel($this->container);
        $docs = $this->container['primerDocModel'];
        $body = str_repeat('a', 65536);
        for ($revision = 0; $revision < 15; $revision++) {
            $result = $notes->append('project', $this->project, $body, $revision, $this->users['bot']);
        }
        $id = $result['doc_id'];
        $current = $docs->get($id);
        $overhead = strlen("\n\n### ".gmdate('c', self::NOW)." — bot\n\n");
        $room = 1048576 - strlen($current['revision']['body']) - $overhead;
        $result = $notes->append('project', $this->project, substr($body, 0, $room), 15, $this->users['bot']);
        $this->assertSame(16, $result['revision']);
        $full = $docs->get($id);
        $this->assertSame(1048576, strlen($full['revision']['body']));
        $this->now++;

        try {
            $notes->append('project', $this->project, 'One more entry', 16, $this->users['bot']);
            $this->fail('An append exceeded the notes size limit.');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('notes are full; ask a member to promote or remove them', $error->getMessage());
        }

        $this->assertSame($full, $docs->get($id));
        $this->assertCount(16, $docs->history($id));
        $this->assertSame(1, $this->container['db']->table('primer_attachments')->count());
    }

    public function testRevisionLimitLeavesTheFullDocAndItsHistoryUnchanged(): void
    {
        $notes = new NoteModel($this->container);
        $docs = $this->container['primerDocModel'];
        for ($revision = 0; $revision < 200; $revision++) {
            $result = $notes->append('project', $this->project, 'Entry', $revision, $this->users['bot']);
        }
        $id = $result['doc_id'];
        $this->assertSame(200, $result['revision']);
        $full = $docs->get($id);
        $this->now++;

        try {
            $notes->append('project', $this->project, 'One more entry', 200, $this->users['bot']);
            $this->fail('An append exceeded the notes revision limit.');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('notes are full; ask a member to promote or remove them', $error->getMessage());
        }

        $this->assertSame($full, $docs->get($id));
        $this->assertCount(200, $docs->history($id));
        $this->assertSame(1, $this->container['db']->table('primer_attachments')->count());
    }

    public function testProjectQuotaCountsAllStoredRevisionBytesAndIsIsolatedPerUser(): void
    {
        $this->container['primerUserNotesBytes'] = 1024;
        $notes = new NoteModel($this->container);
        $docs = $this->container['primerDocModel'];
        $bot = $this->users['bot'];
        $body = str_repeat('é', 64);
        $id = $notes->append('project', $this->project, $body, 0, $bot)['doc_id'];
        $notes->append('project', $this->project, $body, 1, $bot);
        $current = $docs->get($id);
        $storedBytes = strlen($docs->get($id, 1)['revision']['body']) + strlen($current['revision']['body']);
        $headingBytes = strlen('### '.gmdate('c', self::NOW)." — bot\n\n");
        $remaining = 1024 - $storedBytes - $headingBytes;
        $lane = $this->swimlanes['Design'];

        try {
            $notes->append('swimlane', $lane, str_repeat('x', $remaining + 1), 0, $bot);
            $this->fail('An append exceeded the project notes quota.');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('notes are full; ask a member to promote or remove them', $error->getMessage());
        }

        $this->assertSame($current, $docs->get($id));
        $this->assertSame(1, $this->container['db']->table('primer_docs')->count());
        $this->assertSame(2, $this->container['db']->table('primer_revisions')->count());
        $this->assertSame(1, $this->container['db']->table('primer_attachments')->count());

        $this->assertSame(1, $notes->append('swimlane', $lane, str_repeat('x', $remaining), 0, $bot)['revision']);
        $this->assertSame(1, $notes->append('swimlane', $lane, 'Viewer entry', 0, $this->users['viewer'])['revision']);
    }

    public function testNoteAppendAndCuratedSaveUseTheSameDocTransaction(): void
    {
        $docs = new class ($this->container) extends DocModel {
            public int $transactions = 0;

            public function transaction(callable $operation): mixed
            {
                $this->transactions++;
                return parent::transaction($operation);
            }
        };
        $this->container['primerDocModel'] = $docs;

        (new NoteModel($this->container))->append('project', $this->project, 'First entry', 0, $this->users['bot']);
        $this->assertSame(1, $docs->transactions);

        $docs->saveCurated($this->project, null, ['title' => 'Runbook'], $this->users['member'], 0, null, self::NOW, null);
        $this->assertSame(2, $docs->transactions);
    }

    public function testAnExistingCuratedTitleDoesNotPreventAnAppendOrGetOverwritten(): void
    {
        $docs = $this->container['primerDocModel'];
        $curated = $docs->create($this->project, ['title' => "Notes — bot (project $this->project)"], $this->users['member']);
        $result = (new NoteModel($this->container))->append('project', $this->project, 'First entry', 0, $this->users['bot']);
        $this->assertNotSame($curated, $result['doc_id']);
        $this->assertNotSame($docs->get($curated)['title'], $docs->get($result['doc_id'])['title']);
        $this->assertSame('curated', $docs->get($curated)['kind']);
        $this->assertSame(1, (int) $docs->get($curated)['current_revision']);
    }
}
