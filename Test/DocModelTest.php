<?php

use Kanboard\Plugin\Primer\Model\DocModel;
use Kanboard\Plugin\Primer\Model\RevisionConflict;
use KanboardTests\units\Base;

require_once __DIR__.'/PrimerHarness.php';

class DocModelTest extends Base
{
    use PrimerHarness;

    private DocModel $docs;
    private int $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPrimer();
        $this->now = self::NOW;
        $this->container['primerClock'] = $this->container->protect(fn (): int => $this->now);
        $this->docs = $this->container['primerDocModel'];
    }

    public function testCreateStoresCuratedDocAndFirstRevision(): void
    {
        $docId = $this->createDoc($this->project, 'Handbook', ['body' => 'First draft', 'tier' => 'always']);
        $doc = $this->docs->get($docId);

        $this->assertSame($docId, (int) $doc['id']);
        $this->assertSame($this->project, (int) $doc['project_id']);
        $this->assertSame('Handbook', $doc['title']);
        $this->assertSame('curated', $doc['kind']);
        $this->assertNull($doc['owner_id']);
        $this->assertSame('always', $doc['tier']);
        $this->assertSame(self::NOW, (int) $doc['valid_from']);
        $this->assertNull($doc['valid_until']);
        $this->assertSame(1, (int) $doc['current_revision']);
        $this->assertSame(1, (int) $doc['revision']['number']);
        $this->assertSame($this->users['member'], (int) $doc['revision']['creator_id']);
        $this->assertSame(self::NOW, (int) $doc['revision']['created_at']);
        $this->assertSame('First draft', $doc['revision']['body']);
        $this->assertSame(hash('sha256', 'First draft'), $doc['revision']['hash']);
    }

    public function testSaveAddsImmutableRevisionsEvenWhenTheBodyIsIdentical(): void
    {
        $docId = $this->createDoc($this->project, 'Handbook', ['body' => 'First draft']);
        $original = $this->docs->get($docId)['revision'];
        $this->now++;
        $this->docs->save($docId, 'Second draft', ['title' => 'HANDBOOK'], $this->users['manager'], 1);
        $this->docs->save($docId, 'Second draft', ['description' => 'Use this'], $this->users['member'], 2);
        $current = $this->docs->get($docId);
        $second = $this->docs->get($docId, 2)['revision'];

        $this->assertSame($original, $this->docs->get($docId, 1)['revision']);
        $this->assertSame('HANDBOOK', $current['title']);
        $this->assertSame('Use this', $current['description']);
        $this->assertSame(3, (int) $current['current_revision']);
        $this->assertSame(3, (int) $current['revision']['number']);
        $this->assertSame($this->users['manager'], (int) $second['creator_id']);
        $this->assertSame($this->now, (int) $second['created_at']);
        $this->assertSame('Second draft', $second['body']);
        $this->assertSame(hash('sha256', 'Second draft'), $second['hash']);
        $this->assertSame($second['hash'], $current['revision']['hash']);
        $this->assertNull($this->docs->get($docId, 4));
        $this->assertNull($this->docs->get(-1));
        $this->assertNull($this->docs->revisionAt($docId, self::NOW - 1));
        $this->assertSame($original, $this->docs->revisionAt($docId, self::NOW));
        $this->assertSame($current['revision'], $this->docs->revisionAt($docId, $this->now));
    }

    public function testStaleSaveReportsCurrentRevisionAndLeavesDocAlone(): void
    {
        $docId = $this->createDoc($this->project, 'Handbook');
        $this->docs->save($docId, 'Second draft', [], $this->users['member'], 1);
        $before = $this->docs->get($docId);

        try {
            $this->docs->save($docId, 'Stale draft', ['title' => 'Renamed'], $this->users['member'], 1);
            $this->fail('Expected a revision conflict');
        } catch (RevisionConflict $conflict) {
            $this->assertSame(2, $conflict->currentRevision);
        }

        $this->assertSame($before, $this->docs->get($docId));
        $this->assertNull($this->docs->get($docId, 3));
    }

    public function testTitlesHaveIndependentProjectAndGlobalNamespaces(): void
    {
        $this->createDoc(null, 'Handbook');
        $this->createDoc($this->project, 'Handbook');
        $id = $this->createDoc($this->otherProject, 'Handbook');
        $this->assertSame($this->otherProject, (int) $this->docs->get($id)['project_id']);
    }

    public static function titleNamespaces(): array
    {
        return ['project' => [false], 'global' => [true]];
    }

    /** @dataProvider titleNamespaces */
    public function testTitlesAreCaseInsensitiveWithinTheirNamespace(bool $global): void
    {
        $project = $global ? null : $this->project;
        $this->createDoc($project, 'Équipe');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A doc with this title already exists.');
        $this->createDoc($project, 'éQUIPE');
    }

    public function testSaveRejectsRenamingToAnExistingTitle(): void
    {
        $this->createDoc($this->project, 'Handbook');
        $docId = $this->createDoc($this->project, 'Guide');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A doc with this title already exists.');
        $this->docs->save($docId, 'Draft', ['title' => 'handbook'], $this->users['member'], 1);
    }

    public function testAcceptsTitleAndDescriptionAtCharacterLimits(): void
    {
        $title = str_repeat('é', 255);
        $description = str_repeat('é', 200);
        $id = $this->createDoc($this->project, $title, ['description' => $description]);
        $this->assertSame($title, $this->docs->get($id)['title']);
        $this->assertSame($description, $this->docs->get($id)['description']);
    }

    public static function invalidFields(): array
    {
        return [
            'empty title' => [['title' => '']],
            'blank title' => [['title' => '  ']],
            'long title' => [['title' => str_repeat('é', 256)]],
            'long description' => [['description' => str_repeat('é', 201)]],
            'unknown tier' => [['tier' => 'sometimes']],
            'unknown replacement' => [['replaces_id' => -1]],
        ];
    }

    /** @dataProvider invalidFields */
    public function testCreateRejectsInvalidFields(array $fields): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->docs->create($this->project, $fields + ['title' => 'Handbook'], $this->users['member']);
    }

    public function testReplacementCanPointToGlobalOrSameProjectDoc(): void
    {
        $global = $this->createDoc(null, 'Global guide');
        $local = $this->createDoc($this->project, 'Local guide', ['replaces_id' => $global]);
        $this->assertSame($global, (int) $this->docs->get($local)['replaces_id']);

        $id = $this->createDoc($this->project, 'Task guide', ['replaces_id' => $local]);
        $this->assertSame($local, (int) $this->docs->get($id)['replaces_id']);
        $this->docs->save($id, 'Revised guide', ['replaces_id' => null], $this->users['member'], 1);
        $this->assertNull($this->docs->get($id)['replaces_id']);
    }

    public function testSaveRejectsReplacementInAnUnrelatedProject(): void
    {
        $local = $this->createDoc($this->project, 'Local guide');
        $other = $this->createDoc($this->otherProject, 'Other guide');
        $this->expectException(InvalidArgumentException::class);
        $this->docs->save($local, 'Draft', ['replaces_id' => $other], $this->users['member'], 1);
    }

    public function testInvalidationEndsValidityAtTheClockTime(): void
    {
        $docId = $this->createDoc($this->project, 'Handbook');
        $before = $this->docs->get($docId);
        $this->assertFalse($this->docs->isValidAt($before, self::NOW - 1));
        $this->assertTrue($this->docs->isValidAt($before, self::NOW));
        $this->assertTrue($this->docs->isValidAt($before, self::NOW + 20));

        $this->now += 10;
        $this->docs->invalidate($docId, $this->users['manager'], 'Superseded');
        $doc = $this->docs->get($docId);
        $this->assertSame($this->now, (int) $doc['valid_until']);
        $this->assertSame($this->users['manager'], (int) $doc['invalidated_by']);
        $this->assertSame('Superseded', $doc['invalidated_reason']);
        $this->assertSame($before['revision'], $doc['revision']);
        $this->assertTrue($this->docs->isValidAt($doc, $this->now - 1));
        $this->assertFalse($this->docs->isValidAt($doc, $this->now));
        $this->assertFalse($this->docs->isValidAt($doc, $this->now + 1));
    }

    public function testInvalidateRequiresAReason(): void
    {
        $docId = $this->createDoc($this->project, 'Handbook');
        $this->expectException(InvalidArgumentException::class);
        $this->docs->invalidate($docId, $this->users['member'], '  ');
    }

    public function testInvalidationPreservesEarlierExpiryAndFirstReason(): void
    {
        $docId = $this->createDoc($this->project, 'Handbook');
        $this->docs->saveCurated($this->project, $docId, ['title' => 'Handbook', 'body' => 'Draft'],
            $this->users['member'], 1, null, self::NOW, self::NOW + 10);
        $this->now += 20;
        $this->docs->invalidate($docId, $this->users['manager'], 'Superseded');
        $first = $this->docs->get($docId);
        $this->assertSame(self::NOW + 10, (int) $first['valid_until']);

        $this->now += 20;
        $this->docs->invalidate($docId, $this->users['member'], 'Repeated');
        $this->assertSame($first, $this->docs->get($docId));
    }

    public function testRemovalKeepsRevisionsAndTheFirstRemovalTimestamp(): void
    {
        $id = $this->createDoc($this->project, 'Handbook', ['body' => 'First draft']);
        $first = $this->docs->get($id)['revision'];
        $this->docs->save($id, 'Second draft', [], $this->users['member'], 1);
        $this->now += 100;

        $this->assertTrue($this->docs->remove($id));
        $this->now++;
        $this->assertFalse($this->docs->remove($id));
        $this->assertFalse($this->docs->remove(-1));
        $removed = $this->docs->get($id);
        $this->assertSame(1, (int) $removed['is_removed']);
        $this->assertSame(self::NOW + 100, (int) $removed['removed_at']);
        $this->assertSame('Second draft', $removed['revision']['body']);
        $this->assertSame($first, $this->docs->get($id, 1)['revision']);
    }

    public function testSearchMatchesOnlyCurrentRevisionBodiesInTheRequestedNamespace(): void
    {
        $global = $this->createDoc(null, 'Global guide', ['body' => 'Zirconium procedures']);
        $local = $this->createDoc($this->project, 'Local guide', ['body' => 'Zirconium project handbook']);
        $other = $this->createDoc($this->otherProject, 'Other guide', ['body' => 'Zirconium procedures']);
        $this->assertSearchIds($this->project, 'zirconium', [$local]);
        $this->assertSearchIds(null, 'zirconium', [$global]);
        $this->assertSearchIds($this->otherProject, 'zirconium', [$other]);

        $this->docs->save($local, 'Tungsten project handbook', [], $this->users['member'], 1);
        $this->assertSearchIds($this->project, 'zirconium', []);
        $this->assertSearchIds($this->project, 'tungsten', [$local]);
        $this->assertSearchIds($this->project, 'tungs', []);
    }

    private function assertSearchIds(?int $project, string $query, array $ids): void
    {
        $this->assertSame($ids, array_map('intval', array_column($this->docs->search($project, $query), 'id')));
    }

    private function createDoc(?int $project, string $title, array $fields = []): int
    {
        return $this->docs->create($project, $fields + ['title' => $title], $this->users['member']);
    }
}
