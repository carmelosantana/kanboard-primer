<?php

use Kanboard\Plugin\Primer\Model\AttachmentModel;
use Kanboard\Plugin\Primer\Model\DocModel;
use Kanboard\Plugin\Primer\Model\ScopeResolver;
use KanboardTests\units\Base;

require_once __DIR__.'/PrimerHarness.php';

class ScopeResolverTest extends Base
{
    use PrimerHarness;

    private int $now;
    private DocModel $docs;
    private AttachmentModel $attachments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPrimer();
        $this->now = self::NOW;
        $this->container['primerClock'] = $this->container->protect(fn (): int => $this->now);
        $this->docs = $this->container['primerDocModel'];
        $this->attachments = new AttachmentModel($this->container);
    }

    public function testTaskSuppliesScopeAndMatchesAllFourLayersInOrder(): void
    {
        $column = (int) $this->container['columnModel']->getFirstColumnId($this->project);
        $category = (int) $this->container['categoryModel']->create(['project_id' => $this->project, 'name' => 'Review']);
        $task = $this->createTask(['column_id' => $column, 'category_id' => $category]);
        $this->assertTrue($this->container['taskTagModel']->save($this->project, $task, ['ui', 'urgent']));

        $direct = $this->scopedDoc('Direct', 'task', $task);
        $categoryRule = $this->scopedDoc('Category rule', 'category', $category);
        $columnRule = $this->scopedDoc('Column rule', 'column', $column);
        $tagRule = $this->scopedDoc('Tag rule', 'tag', 'urgent');
        $swimlane = $this->scopedDoc('Design', 'swimlane', $this->swimlanes['Design']);
        $project = $this->createDoc('Ops', $this->project);
        $global = $this->createDoc('Suite', null);

        $this->scopedDoc('Wrong swimlane', 'swimlane', $this->swimlanes['Default']);
        $this->scopedDoc('Wrong task', 'task', $this->createTask());
        $this->scopedDoc('Wrong tag', 'tag', 'backend');
        $otherColumn = (int) $this->container['columnModel']->create($this->project, 'Review column');
        $otherCategory = (int) $this->container['categoryModel']->create(['project_id' => $this->project, 'name' => 'Other category']);
        $this->scopedDoc('Wrong column', 'column', $otherColumn);
        $this->scopedDoc('Wrong category', 'category', $otherCategory);
        $outsider = $this->createDoc('Other project', $this->otherProject);
        $this->attachments->attach($outsider, 'tag', 'urgent', $this->users['outsider']);

        $this->assertSame([
            [$global, 'global'], [$project, 'project'], [$swimlane, 'swimlane'],
            [$categoryRule, 'task'], [$columnRule, 'task'], [$direct, 'task'], [$tagRule, 'task'],
        ], $this->placements($this->resolve([
            'task_id' => $task, 'project_id' => $this->otherProject, 'swimlane_id' => $this->swimlanes['Default'],
        ])));

        $this->assertSame([[$global, 'global'], [$project, 'project'], [$swimlane, 'swimlane']],
            $this->placements($this->resolve(['project_id' => $this->project, 'swimlane_id' => $this->swimlanes['Design']])));
        $this->assertSame([[$global, 'global'], [$project, 'project']], $this->placements($this->resolve()));
    }

    public function testMostSpecificAttachmentWinsAndPositionSortsBeforeTitle(): void
    {
        $task = $this->createTask();
        $alpha = $this->createDoc('Alpha', $this->project);
        $zulu = $this->createDoc('Zulu', $this->project);
        $bravo = $this->createDoc('Bravo', $this->project);
        $this->updateDoc($zulu, 'position', -1);

        $multi = $this->createDoc('Multiple layers', $this->project);
        $this->attachments->attach($multi, 'task', $task, $this->users['manager']);
        $this->attachments->attach($multi, 'swimlane', $this->swimlanes['Design'], $this->users['manager']);
        $this->container['taskTagModel']->save($this->project, $task, ['ui']);
        $this->attachments->attach($multi, 'tag', 'ui', $this->users['manager']);

        $this->assertSame([[$zulu, 'project'], [$alpha, 'project'], [$bravo, 'project'], [$multi, 'task']],
            $this->placements($this->resolve(['task_id' => $task])));
    }

    public function testReplayUsesLiveAttachmentsAndTheLatestAvailableRevision(): void
    {
        $docId = $this->createDoc('Guide', $this->project, ['body' => 'Original']);
        $default = $this->attachments->liveAt($docId, $this->now)[0];
        $this->attachments->detach((int) $default['id']);
        $this->now++;
        $this->attachments->attach($docId, 'project', $this->project, $this->users['manager']);
        $this->now++;
        $this->docs->save($docId, 'Updated', [], $this->users['member'], 1);
        $this->now++;
        $latest = $this->attachments->liveAt($docId, $this->now)[0];
        $this->attachments->detach((int) $latest['id']);

        $this->assertSame([], $this->resolve(asOf: self::NOW)['docs']);
        $this->assertSame('Original', $this->resolve(asOf: self::NOW + 1)['docs'][0]['revision']['body']);
        $this->assertSame('Updated', $this->resolve(asOf: self::NOW + 2)['docs'][0]['revision']['body']);
        $this->assertSame([], $this->resolve()['docs']);
    }

    public function testResolutionFiltersRemovedInvalidAndUnrevisedDocsAndSeparatesNotes(): void
    {
        $invalidated = $this->createDoc('Invalidated', $this->project);
        $removed = $this->createDoc('Removed', $this->project);
        $future = $this->createDoc('Future validity', $this->project);
        $unrevised = $this->createDoc('Future revision', $this->project);
        $note = $this->createDoc('Agent notes', $this->project);
        $this->docs->remove($removed);
        $this->updateDoc($future, 'valid_from', self::NOW + 10);
        $this->updateDoc($note, 'kind', 'notes');
        $statement = $this->container['db']->getConnection()
            ->prepare('UPDATE primer_revisions SET created_at = ? WHERE doc_id = ?');
        $statement->execute([self::NOW + 10, $unrevised]);

        $this->now++;
        $this->docs->invalidate($invalidated, $this->users['manager'], 'Obsolete');
        $this->assertSame([[$invalidated, 'project']], $this->placements($this->resolve(asOf: self::NOW)));
        $current = $this->resolve();
        $this->assertSame([], $current['docs']);
        $this->assertSame([[$note, 'project']], $this->placements(['docs' => $current['notes']]));
    }

    public function testRemovalIsReplayedForCuratedDocsAndNotes(): void
    {
        $this->now = 100;
        $doc = $this->createDoc('Handbook', $this->project);
        $note = $this->createDoc('Agent notes', $this->project);
        $this->updateDoc($note, 'kind', 'notes');
        $this->now = 200;
        $this->docs->remove($doc);
        $this->docs->remove($note);
        $this->now = 250;

        $past = $this->resolve(asOf: 150);
        $this->assertSame([[$doc, 'project']], $this->placements($past));
        $this->assertSame([[$note, 'project']], $this->placements(['docs' => $past['notes']]));
        foreach ([200, 250, null] as $asOf) {
            $resolved = $this->resolve(asOf: $asOf);
            $this->assertSame([], $resolved['docs']);
            $this->assertSame([], $resolved['notes']);
        }
    }

    public function testCurrentRemovalUsesFlagWhileReplayUsesTimestamp(): void
    {
        $doc = $this->createDoc('Removed without a timestamp', $this->project);
        $this->updateDoc($doc, 'is_removed', 1);

        $this->assertSame([], $this->resolve()['docs']);
        $this->assertSame([[$doc, 'project']], $this->placements($this->resolve(asOf: $this->now)));
    }

    public function testScopeNeedsTaskOrProject(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('scope needs task_id or project_id');
        $this->resolve(['swimlane_id' => $this->swimlanes['Design']]);
    }

    public function testOnlyInScopeReplacementSuppressesItsTarget(): void
    {
        $target = $this->createDoc('Suite guide', null);
        $override = $this->createDoc('Design guide', $this->project, ['replaces_id' => $target]);
        $default = $this->attachments->liveAt($override, $this->now)[0];
        $this->attachments->detach((int) $default['id']);
        $this->attachments->attach($override, 'swimlane', $this->swimlanes['Design'], $this->users['manager']);

        $project = $this->resolve();
        $this->assertSame([[$target, 'global']], $this->placements($project));
        $this->assertSame([], $project['replaced']);

        $design = $this->resolve(['project_id' => $this->project, 'swimlane_id' => $this->swimlanes['Design']]);
        $this->assertSame([[$override, 'swimlane']], $this->placements($design));
        $this->assertCount(1, $design['replaced']);
        $this->assertSame($target, (int) $design['replaced'][0]['doc']['id']);
        $this->assertSame($override, (int) $design['replaced'][0]['by']['id']);
        $this->assertSame('global', $design['replaced'][0]['doc']['layer']);
        $this->assertSame(1, (int) $design['replaced'][0]['doc']['revision']['number']);
    }

    private function createDoc(string $title, ?int $projectId, array $fields = []): int
    {
        return $this->docs->create($projectId, ['title' => $title] + $fields, $this->users['member']);
    }

    private function scopedDoc(string $title, string $type, int|string $scopeId): int
    {
        $doc = $this->createDoc($title, $this->project);
        $default = $this->attachments->liveAt($doc, $this->now)[0];
        $this->attachments->detach((int) $default['id']);
        $this->attachments->attach($doc, $type, $scopeId, $this->users['manager']);

        return $doc;
    }

    private function createTask(array $fields = []): int
    {
        return (int) $this->container['taskCreationModel']->create($fields + [
            'project_id' => $this->project, 'title' => 'Review', 'swimlane_id' => $this->swimlanes['Design'],
        ]);
    }

    private function updateDoc(int $doc, string $column, int|string $value): void
    {
        $this->container['db']->getConnection()->prepare("UPDATE primer_docs SET $column = ? WHERE id = ?")
            ->execute([$value, $doc]);
    }

    private function resolve(?array $scope = null, ?int $asOf = null): array
    {
        return (new ScopeResolver($this->container))->resolve(
            $scope ?? ['project_id' => $this->project], $asOf
        );
    }

    private function placements(array $result): array
    {
        return array_map(static fn (array $entry): array => [(int) $entry['doc']['id'], $entry['layer']], $result['docs']);
    }
}
