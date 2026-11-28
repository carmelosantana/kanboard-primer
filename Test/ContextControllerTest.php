<?php

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\Loader;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Primer\Controller\ContextController;
use Kanboard\Plugin\Primer\Model\AttachmentModel;
use Kanboard\Plugin\Primer\Model\RevisionConflict;
use KanboardTests\units\Base;

require_once __DIR__.'/PrimerHarness.php';

final class ContextControllerTest extends Base
{
    use PrimerHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['route']->enable();
        $this->setUpPrimer();
    }

    public function testIndexGroupsCuratedDocsAndMarksExpiredRows(): void
    {
        $this->doc('Suite Guide', null);
        $id = $this->doc('Design Guide', $this->project);
        $this->attachments()->attach($id, 'swimlane', $this->swimlanes['Design'], $this->users['manager']);
        $this->container['primerDocModel']->invalidate($id, $this->users['member'], 'Superseded');
        $expired = $this->doc('Expired Guide', $this->project);
        $this->container['db']->table('primer_docs')->eq('id', $expired)->update(['valid_until' => self::NOW - 1]);
        $this->doc('Other Guide', $this->otherProject);

        [$status, $html] = $this->visit('viewer', 'primer/project/'.$this->project);
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('~<h3>Global</h3>.*Suite Guide~s', $html);
        $this->assertMatchesRegularExpression('~<h3>Swimlane</h3>.*primer-doc--expired.*Design Guide~s', $html);
        $this->assertMatchesRegularExpression('~primer-doc--expired[^>]*>\s*<td>\s*Expired Guide~', $html);
        $this->assertStringContainsString('always', $html);
        $this->assertStringContainsString('swimlane:'.$this->swimlanes['Design'], $html);
        $this->assertStringContainsString(gmdate('Y-m-d', self::NOW), $html);
        $this->assertStringNotContainsString('Other Guide', $html);
        $this->assertStringNotContainsString('New doc', $html);
        $this->assertStringContainsString('Assets/css/primer.css', $html);
    }

    public function testFormsExposeFrontmatterAndEditorAssets(): void
    {
        $id = $this->doc('Edit me', $this->project);
        foreach (['primer/project/'.$this->project.'/new', "primer/doc/$id/edit"] as $path) {
            [$status, $html] = $this->visit('manager', $path);
            $this->assertSame(200, $status);
            foreach (['title', 'description', 'tier', 'body', 'expected_revision', 'replaces_id', 'valid_from', 'valid_until',
                'attachments[0][scope_type]', 'attachments[0][scope_id]', 'csrf_token'] as $field) {
                $this->assertStringContainsString('name="'.$field.'"', $html);
            }
            $this->assertStringContainsString('Assets/js/editor.js', $html);
            $this->assertStringContainsString('data-preview-url="/primer/preview"', $html);
            $this->assertStringContainsString('data-project-id="'.$this->project.'"', $html);
        }
    }

    public function testIndexEscapesEditableTitles(): void
    {
        $this->doc('Guide <draft>', $this->project);
        [, $html] = $this->visit('member', 'primer/project/'.$this->project);
        $this->assertStringContainsString('Guide &lt;draft&gt;</a>', $html);
        $this->assertStringNotContainsString('Guide <draft>', $html);
    }

    public function testHistoryListsRevisionsAndLoadsTheRequestedComparison(): void
    {
        $id = $this->doc('Handbook', $this->project);
        $model = $this->container['primerDocModel'];
        $this->container['primerClock'] = $this->container->protect(static fn (): int => self::NOW + 60);
        $model->save($id, 'Middle draft', [], $this->users['member'], 1);
        $body = '</textarea><b>Final draft</b>';
        $model->save($id, $body, [], $this->users['manager'], 2);
        $path = "primer/doc/$id/history";

        [$status, $html] = $this->visit('viewer', $path.'?from=1&to=3');
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('~<td>r2</td>\s*<td>member</td>\s*<td>'
            .preg_quote(gmdate('Y-m-d H:i:s', self::NOW + 60).' UTC', '~').'</td>\s*<td><code>'
            .substr(hash('sha256', 'Middle draft'), 0, 8).'</code></td>~', $html);
        $this->assertStringContainsString('<td>r1</td>', $html);
        $this->assertStringContainsString('<td>r3</td>', $html);
        $this->assertStringContainsString('Assets/js/diff.js', $html);
        $this->assertStringContainsString('These revisions are too large to compare here.', $html);
        $this->assertMatchesRegularExpression('~<pre[^>]*data-primer-raw-from[^>]*></pre>~', $html);
        $this->assertMatchesRegularExpression('~<pre[^>]*data-primer-raw-to[^>]*></pre>~', $html);
        $this->assertStringContainsString(htmlspecialchars($body), $html);
        $this->assertStringNotContainsString($body, $html);
        $this->assertStringNotContainsString('Middle draft', $html);
        $this->assertStringNotContainsString('name="reason"', $html);
        $this->assertForbidden('outsider', $path.'?project_id='.$this->otherProject);
    }

    public function testInvalidationRequiresPostCurateCsrfAndReason(): void
    {
        $id = $this->doc('Handbook', $this->project);
        $path = "primer/doc/$id/invalidate";
        $post = ['reason' => 'Superseded by <Guide>'] + $this->form();
        $this->assertForbidden('member', $path);
        $this->assertForbidden('member', $path, ['reason' => 'Superseded']);
        $this->assertForbidden('viewer', $path, $post);
        $this->assertForbidden('outsider', $path.'?project_id='.$this->otherProject, $post);
        $before = $this->container['primerDocModel']->get($id);

        foreach ([[], ['reason' => '  '], ['reason' => ['invalid']]] as $fields) {
            [$status, $html] = $this->visit('member', $path, $fields + $this->form());
            $this->assertSame(400, $status);
            $this->assertStringContainsString('An invalidation reason is required.', $html);
            $this->assertSame($before, $this->container['primerDocModel']->get($id));
        }

        [, $editor] = $this->visit('member', "primer/doc/$id/edit");
        $this->assertStringContainsString("/primer/doc/$id/history", $editor);
        $this->assertStringContainsString('action="/'.$path.'"', $editor);
        $this->assertStringContainsString('name="reason"', $editor);
        [$status] = $this->visit('member', $path, $post);
        $this->assertSame(302, $status);
        $after = $this->container['primerDocModel']->get($id);
        $this->assertSame(self::NOW, (int) $after['valid_until']);
        $this->assertSame($this->users['member'], (int) $after['invalidated_by']);
        $this->assertSame($post['reason'], $after['invalidated_reason']);
        $this->assertSame($before['revision'], $after['revision']);

        foreach (['member' => "primer/doc/$id/edit", 'viewer' => "primer/doc/$id/history"] as $user => $page) {
            [, $html] = $this->visit($user, $page);
            $this->assertStringContainsString('Superseded by &lt;Guide&gt;', $html);
            $this->assertStringNotContainsString($post['reason'], $html);
        }
    }

    public function testMemberCreatesAndEditsWithoutChangingAttachments(): void
    {
        $global = $this->doc('Suite Guide', null);
        [$status] = $this->visit('member', 'primer/project/'.$this->project.'/new', [
            'expected_revision' => '0',
            'replaces_id' => (string) $global,
            'valid_from' => gmdate('Y-m-d\TH:i:s', self::NOW - 60),
            'valid_until' => gmdate('Y-m-d\TH:i:s', self::NOW + 60),
        ] + $this->form());
        $this->assertSame(302, $status);
        $id = (int) $this->container['db']->table('primer_docs')->desc('id')->findOneColumn('id');
        $doc = $this->container['primerDocModel']->get($id);
        $this->assertSame('Updated', $doc['title']);
        $this->assertSame($global, (int) $doc['replaces_id']);
        $this->assertSame(self::NOW - 60, (int) $doc['valid_from']);
        $this->assertSame(self::NOW + 60, (int) $doc['valid_until']);
        $this->assertArrayHasKey('success', session_get('flash'));

        [$status] = $this->visit('member', "primer/doc/$id/edit", ['body' => 'New body'] + $this->form());
        $this->assertSame(302, $status);
        $doc = $this->container['primerDocModel']->get($id);
        $this->assertSame('New body', $doc['revision']['body']);
        $this->assertSame(2, (int) $doc['current_revision']);
    }

    public function testMissingCsrfAndMemberAttachmentChangesAreForbidden(): void
    {
        $id = $this->doc('Original', $this->project);
        $changed = ['attachments' => [['scope_type' => 'swimlane', 'scope_id' => (string) $this->swimlanes['Design']]]];
        $this->assertForbidden('manager', "primer/doc/$id/edit", array_diff_key($this->form(), ['csrf_token' => true]));
        $this->assertForbidden('member', "primer/doc/$id/edit", $changed + $this->form());
        $this->assertForbidden('member', 'primer/project/'.$this->project.'/new', $changed + ['expected_revision' => '0'] + $this->form());
        $this->assertSame(1, (int) $this->container['primerDocModel']->get($id)['current_revision']);
        $this->assertSame(['project'], array_column($this->attachments()->liveAt($id, self::NOW), 'scope_type'));
    }

    public function testManagerReplacesAttachmentsAndInvalidScopeKeepsRevision(): void
    {
        $id = $this->doc('Original', $this->project);
        [$status] = $this->visit('manager', "primer/doc/$id/edit", [
            'attachments' => [['scope_type' => 'project', 'scope_id' => (string) $this->otherProject]],
        ] + $this->form());
        $this->assertSame(400, $status);
        $this->assertSame(1, (int) $this->container['primerDocModel']->get($id)['current_revision']);

        [$status] = $this->visit('manager', "primer/doc/$id/edit", [
            'attachments' => [['scope_type' => 'swimlane', 'scope_id' => (string) $this->swimlanes['Design']]],
        ] + $this->form());
        $this->assertSame(302, $status);
        $this->assertSame(['swimlane'], array_column($this->attachments()->liveAt($id, self::NOW), 'scope_type'));
    }

    public function testConflictRetainsSubmittedBodyAndRefreshesRevision(): void
    {
        $id = $this->doc('Original', $this->project);
        $this->container['primerDocModel']->save($id, 'Other edit', [], $this->users['member'], 1);
        [$status, $html] = $this->visit('member', "primer/doc/$id/edit", ['body' => 'My <draft>'] + $this->form());
        $this->assertSame(409, $status);
        $this->assertStringContainsString('This doc changed since you opened it (now r2). Your text is kept below.', $html);
        $this->assertStringContainsString('My &lt;draft&gt;', $html);
        $this->assertMatchesRegularExpression('/name="expected_revision"[^>]*value="2"/', $html);
        $this->assertSame('Other edit', $this->container['primerDocModel']->get($id)['revision']['body']);
    }

    public function testManagerCannotSaveWithoutAttachments(): void
    {
        $id = $this->doc('Original', $this->project);
        $db = $this->container['db'];
        $model = $this->container['primerDocModel'];
        $original = $model->get($id);
        $attachments = $this->attachments()->liveAt($id, self::NOW);
        $submitted = ['attachments' => [['scope_type' => '', 'scope_id' => '']], 'body' => 'Retained draft'];

        foreach (["primer/doc/$id/edit" => '1', 'primer/project/'.$this->project.'/new' => '0'] as $path => $revision) {
            [$status, $html] = $this->visit('manager', $path, $submitted + ['expected_revision' => $revision] + $this->form());
            $this->assertSame(400, $status);
            $this->assertStringContainsString('Retained draft', $html);
            $this->assertStringContainsString('Check the title, description, replacement, validity and attachment scopes', $html);
            $this->assertSame(1, $db->table('primer_docs')->count());
            $this->assertSame(1, $db->table('primer_revisions')->count());
            $this->assertSame($original, $model->get($id));
            $this->assertSame($attachments, $this->attachments()->liveAt($id, self::NOW));
        }
    }

    public function testAttachmentConflictRollsBackEditAndCreate(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('Uses a SQLite function to inject a revision conflict during attachment insertion.');
        }

        $id = $this->doc('Original', $this->project);
        $db = $this->container['db'];
        $model = $this->container['primerDocModel'];
        $original = $model->get($id);
        $attachments = $this->attachments()->liveAt($id, self::NOW);
        $pdo = $db->getConnection();
        $pdo->sqliteCreateFunction('primer_test_conflict', static fn () => throw new RevisionConflict(1), 0);
        $pdo->exec("CREATE TEMP TRIGGER primer_test_attachment_conflict BEFORE INSERT ON primer_attachments
            WHEN NEW.scope_type = 'swimlane' BEGIN SELECT primer_test_conflict(); END");
        $submitted = [
            'attachments' => [['scope_type' => 'swimlane', 'scope_id' => (string) $this->swimlanes['Design']]],
            'valid_until' => gmdate('Y-m-d\TH:i:s', self::NOW + 60),
        ];

        foreach (["primer/doc/$id/edit" => '1', 'primer/project/'.$this->project.'/new' => '0'] as $path => $revision) {
            [$status, $html] = $this->visit('manager', $path, $submitted + ['expected_revision' => $revision] + $this->form());
            $this->assertSame(409, $status);
            $this->assertStringContainsString('Your text is kept below.', $html);
            $this->assertSame(1, $db->table('primer_docs')->count());
            $this->assertSame(1, $db->table('primer_revisions')->count());
            $this->assertSame(1, $db->table('primer_attachments')->count());
            $this->assertSame($original, $model->get($id));
            $this->assertSame($attachments, $this->attachments()->liveAt($id, self::NOW));
        }
    }

    public function testSaveCuratedRollsBackOnAttachmentFailureOnEveryEngine(): void
    {
        $id = $this->doc('Original', $this->project);
        $db = $this->container['db'];
        $model = $this->container['primerDocModel'];
        $original = $model->get($id);
        $attachments = $this->attachments()->liveAt($id, self::NOW);
        $pdo = $db->getConnection();
        $drop = match (DB_DRIVER) {
            'mysql' => ["CREATE TRIGGER primer_test_fail BEFORE INSERT ON primer_attachments FOR EACH ROW
                BEGIN IF NEW.scope_type = 'swimlane' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'primer test failure'; END IF; END",
                'DROP TRIGGER IF EXISTS primer_test_fail'],
            'postgres' => ["CREATE OR REPLACE FUNCTION primer_test_fail() RETURNS trigger AS \$\$
                BEGIN IF NEW.scope_type = 'swimlane' THEN RAISE EXCEPTION 'primer test failure'; END IF; RETURN NEW; END \$\$ LANGUAGE plpgsql;
                CREATE TRIGGER primer_test_fail BEFORE INSERT ON primer_attachments FOR EACH ROW EXECUTE FUNCTION primer_test_fail()",
                'DROP TRIGGER IF EXISTS primer_test_fail ON primer_attachments; DROP FUNCTION IF EXISTS primer_test_fail()'],
            default => ["CREATE TEMP TRIGGER primer_test_fail BEFORE INSERT ON primer_attachments
                WHEN NEW.scope_type = 'swimlane' BEGIN SELECT RAISE(ABORT, 'primer test failure'); END",
                'DROP TRIGGER IF EXISTS primer_test_fail'],
        };
        $pdo->exec($drop[0]);
        $desired = [
            ['scope_type' => 'project', 'scope_id' => $this->project],
            ['scope_type' => 'swimlane', 'scope_id' => $this->swimlanes['Design']],
        ];

        try {
            foreach ([[$id, 1], [null, 0]] as [$docId, $revision]) {
                try {
                    $model->saveCurated($this->project, $docId, ['title' => 'Changed', 'body' => 'Changed body'],
                        $this->users['manager'], $revision, $desired, self::NOW, self::NOW + 60);
                    $this->fail('The attachment failure should abort the save.');
                } catch (\PDOException) {
                }
                $this->assertSame(1, $db->table('primer_docs')->count());
                $this->assertSame(1, $db->table('primer_revisions')->count());
                $this->assertSame(1, $db->table('primer_attachments')->count());
                $this->assertSame($original, $model->get($id));
                $this->assertSame($attachments, $this->attachments()->liveAt($id, self::NOW));
            }
        } finally {
            $pdo->exec($drop[1]);
        }
    }

    public function testValidityEditUpdatesTimestampAndPreservesInvalidation(): void
    {
        $id = $this->doc('Original', $this->project);
        $model = $this->container['primerDocModel'];
        $now = self::NOW + 60;
        $this->container['primerClock'] = $this->container->protect(static fn (): int => $now);
        $path = "primer/doc/$id/edit";
        [$status] = $this->visit('manager', $path, ['valid_until' => gmdate('Y-m-d\TH:i:s', $now + 60)] + $this->form());
        $this->assertSame(302, $status);
        $doc = $model->get($id);
        $this->assertSame($now, (int) $doc['updated_at']);
        $this->assertSame($now + 60, (int) $doc['valid_until']);

        $model->invalidate($id, $this->users['manager'], 'Superseded');
        $invalidated = $model->get($id);
        foreach (['', gmdate('Y-m-d\TH:i:s', $now + 60)] as $end) {
            [$status, $html] = $this->visit('manager', $path, [
                'valid_until' => $end,
                'expected_revision' => '2',
            ] + $this->form());
            $this->assertSame(400, $status);
            $this->assertStringContainsString('Invalidated docs keep their end date', $html);
            $this->assertSame($invalidated, $model->get($id));
        }

        [$status] = $this->visit('manager', $path, ['expected_revision' => '2'] + $this->form());
        $this->assertSame(302, $status);
        $this->assertSame($now, (int) $model->get($id)['valid_until']);
    }

    public function testSecretWarningIsDisplayedAfterSuccessfulSave(): void
    {
        $id = $this->doc('Original', $this->project);
        $body = 'token=sample1234';
        [$status] = $this->visit('member', "primer/doc/$id/edit", ['body' => $body] + $this->form());
        $this->assertSame(302, $status);
        $this->assertSame($body, $this->container['primerDocModel']->get($id)['revision']['body']);

        [, $html] = $this->visit('member', 'primer/project/'.$this->project);
        $this->assertStringContainsString('data-slot="callout"', $html);
        $this->assertStringContainsString('assignment', $html);
        $this->assertStringContainsString('Vault', $html);
        $this->assertStringNotContainsString($body, $html);
    }

    public function testPreviewUsesThemedCoreMarkdownWithoutBroadsideServiceAndRequiresPost(): void
    {
        $loader = $this->createMock(Loader::class);
        $loader->method('getPlugins')->willReturn(['Broadside' => new stdClass()]);
        $this->container['pluginLoader'] = $loader;

        $path = 'primer/preview';
        $this->assertForbidden('member', $path);
        $draft = ['body' => '**Preview**', 'project_id' => (string) $this->project];
        $this->assertForbidden('member', $path, $draft);
        $post = $draft + ['csrf_token' => $this->container['token']->getReusableCSRFToken()];
        [$status, $html] = $this->visit('member', $path, $post, 'dark');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('<strong>Preview</strong>', $html);
        $this->assertStringContainsString('<html class="theme-dark">', $html);
        $this->assertStringContainsString('<meta name="color-scheme" content="dark">', $html);
        $this->assertStringContainsString('font-family: system-ui', $html);
    }

    public function testSystemThemeFallbackSupportsLightAndDark(): void
    {
        [$status, $html] = $this->visit('member', 'primer/preview', [
            'body' => '**Preview**',
            'project_id' => (string) $this->project,
            'csrf_token' => $this->container['token']->getReusableCSRFToken(),
            'system_theme' => 'dark',
        ], 'system');

        $this->assertSame(200, $status);
        $this->assertStringContainsString('<html class="theme-auto">', $html);
        $this->assertStringContainsString('<meta name="color-scheme" content="light dark">', $html);
    }

    public function testPreviewFallsBackAndLogsOnlyTheBroadsideErrorClass(): void
    {
        $this->container['broadsideRenderer'] = new class {
            public function render(): string
            {
                throw new Error('Private renderer details');
            }
        };
        $logger = $this->getMockBuilder(Psr\Log\AbstractLogger::class)
            ->addMethods(['getLevel'])->onlyMethods(['log'])->getMock();
        $logger->method('getLevel')->willReturn(Psr\Log\LogLevel::WARNING);
        $logger->expects($this->once())->method('log')->with(
            Psr\Log\LogLevel::WARNING,
            'Primer: Broadside preview failed (Error)',
            []
        );
        $this->container['logger']->setLogger($logger);

        [$status, $html] = $this->visit('member', 'primer/preview', [
            'body' => '**Preview**',
            'project_id' => (string) $this->project,
            'csrf_token' => $this->container['token']->getReusableCSRFToken(),
        ], 'dark');

        $this->assertSame(200, $status);
        $this->assertStringContainsString('<strong>Preview</strong>', $html);
        $this->assertStringContainsString('<meta name="color-scheme" content="dark">', $html);
        $this->assertStringNotContainsString('Private renderer details', $html);
    }

    public function testBroadsidePreviewPreservesTheStyledDocumentAndUsesTheViewerTheme(): void
    {
        $this->container['broadsideRenderer'] = new class {
            public function render(string $body, string $type, string $theme, string $preset, bool $readOnly): string
            {
                return '<!doctype html><html class="theme-'.$theme.'"><head data-theme="'.$preset.'">'
                    .'<style id="broadside-base">body { font-family: system-ui }</style></head>'
                    .'<body><p>'.htmlspecialchars($type.' via Broadside '.$body).'</p></body></html>';
            }
        };
        [, $html] = $this->visit('member', 'primer/preview', [
            'body' => '**Preview**',
            'project_id' => (string) $this->project,
            'csrf_token' => $this->container['token']->getReusableCSRFToken(),
        ], 'light');
        $this->assertMatchesRegularExpression('~^<!doctype html><html class="theme-light"><head data-theme="newburgh">~i', $html);
        $this->assertStringContainsString('<style id="broadside-base">body { font-family: system-ui }</style></head>', $html);
        $this->assertStringContainsString('<p>markdown via Broadside **Preview**</p>', $html);
        $this->assertStringContainsString('Content-Security-Policy', $html);
        $this->assertLessThan(strpos($html, '<style'), strpos($html, 'Content-Security-Policy'));
    }

    public function testPreviewResolvesWikilinksWithinTheProjectAndGlobalLayers(): void
    {
        $projectDoc = $this->doc('Ops Guide', $this->project);
        $this->doc('Ops Guide', null);
        $globalDoc = $this->doc('Suite & Guide', null);
        $this->doc('Other Guide', $this->otherProject);
        $body = 'See [[Ops Guide]], [[Suite & Guide]], [[Other Guide]] and [[Missing]]. Code: `[[Ops Guide]]`.';
        $post = [
            'body' => $body,
            'project_id' => (string) $this->project,
            'csrf_token' => $this->container['token']->getReusableCSRFToken(),
        ];
        [, $html] = $this->visit('member', 'primer/preview', $post);

        $this->assertMatchesRegularExpression('~<a [^>]*href="/primer/doc/'.$projectDoc.'/edit"[^>]*>Ops Guide</a>~', $html);
        $this->assertStringContainsString('<span class="primer-wikilink primer-wikilink--global">Suite &amp; Guide</span>', $html);
        $this->assertStringNotContainsString('/primer/admin/doc/'.$globalDoc.'/edit', $html);
        $this->assertStringContainsString('<span class="primer-wikilink--missing">[[Other Guide]]</span>', $html);
        $this->assertStringContainsString('<span class="primer-wikilink--missing">[[Missing]]</span>', $html);
        $this->assertStringContainsString('<code>[[Ops Guide]]</code>', $html);

        $this->users['admin'] = (int) $this->container['userModel']->create(['username' => 'site-admin', 'role' => Role::APP_ADMIN]);
        [$status, $html] = $this->visit('admin', 'primer/preview', $post);
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('~<a [^>]*href="/primer/admin/doc/'.$globalDoc.'/edit"[^>]*>Suite &amp; Guide</a>~', $html);
    }

    public function testTitlesUseReadableProjectAndGlobalDocuments(): void
    {
        $this->doc('Project Guide', $this->project);
        $this->doc('Suite Guide', null);
        $this->doc('Other Guide', $this->otherProject);
        [$status, $json] = $this->visit('viewer', 'primer/project/'.$this->project.'/titles');
        $this->assertSame(200, $status);
        $this->assertSame(['Project Guide', 'Suite Guide'], json_decode($json, true, flags: JSON_THROW_ON_ERROR));
    }

    public function testViewerCannotEditAndOutsiderCannotUseProjectRoutes(): void
    {
        $id = $this->doc('Original', $this->project);
        $edit = "primer/doc/$id/edit";
        $new = 'primer/project/'.$this->project.'/new';
        foreach ([$edit, $new] as $path) {
            $this->assertForbidden('viewer', $path);
            $this->assertForbidden('viewer', $path, $this->form());
        }

        foreach ([$edit, $new, 'primer/project/'.$this->project, 'primer/project/'.$this->project.'/titles'] as $path) {
            $this->assertForbidden('outsider', $path);
        }
        $this->assertForbidden('outsider', 'primer/preview', [
            'body' => 'Preview', 'project_id' => (string) $this->project,
            'csrf_token' => $this->container['token']->getReusableCSRFToken(),
        ]);
        $this->assertForbidden('member', 'primer/doc/'.$this->doc('Global', null).'/edit');
    }

    private function doc(string $title, ?int $project): int
    {
        return $this->container['primerDocModel']->create($project, ['title' => $title, 'tier' => 'always'], $this->users['manager']);
    }

    private function attachments(): AttachmentModel
    {
        return new AttachmentModel($this->container);
    }

    private function form(): array
    {
        return [
            'csrf_token' => $this->container['token']->getCSRFToken(),
            'title' => 'Updated',
            'description' => 'Summary',
            'tier' => 'optional',
            'body' => 'Draft',
            'expected_revision' => '1',
        ];
    }

    private function assertForbidden(string $user, string $path, ?array $post = null): void
    {
        try {
            $this->visit($user, $path, $post);
            $this->fail("$user reached $path");
        } catch (AccessForbiddenException) {
            $this->addToAssertionCount(1);
        }
    }

    private function visit(string $user, string $path, ?array $post = null, string $theme = 'auto'): array
    {
        $_SESSION['user'] = $this->container['userModel']->getById($this->users[$user]);
        $_SESSION['user']['theme'] = $theme;
        parse_str(parse_url($path, PHP_URL_QUERY) ?? '', $query);
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => $post === null ? 'GET' : 'POST',
            'PHP_SELF' => '/index.php',
            'REQUEST_URI' => '/'.$path,
            'QUERY_STRING' => parse_url($path, PHP_URL_QUERY) ?? '',
        ], $query, $post ?? []);
        $response = $this->getMockBuilder(Response::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['send'])->getMock();
        $this->container['response'] = $response;
        $router = $this->container['router'];
        $router->dispatch();
        $this->assertSame('Primer', $router->getPlugin());
        $this->assertSame('ContextController', $router->getController());
        (new ContextController($this->container))->{$router->getAction()}();

        return array_map(static fn (string $key) => (new ReflectionProperty(Response::class, $key))->getValue($response),
            ['httpStatusCode', 'httpBody']);
    }
}
