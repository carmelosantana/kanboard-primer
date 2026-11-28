<?php if (isset($menuScope)): ?>
    <?php if ($menuScope !== []): ?>
        <li <?= $this->app->checkMenuSelection('NoteController', '', 'Primer') ?>>
            <?= $menuScope['scope_type'] === 'task'
                ? $this->url->icon('sticky-note-o', t('Notes'), 'NoteController', 'panel', $menuScope + ['plugin' => 'Primer'])
                : $this->url->link(t('Notes'), 'NoteController', 'panel', $menuScope + ['plugin' => 'Primer']) ?>
        </li>
    <?php endif ?>
    <?php return ?>
<?php endif ?>

<?php $panelUrl = $this->url->href('NoteController', 'panel', $scope) ?>
<?php if (isset($removeId)): ?>
    <div class="page-header">
        <h2><?= $this->text->e($removeLabel) ?></h2>
    </div>
    <div class="confirm">
        <p><?= t('Remove every entry in this notes doc?') ?></p>
        <form method="post" action="<?= $this->url->href('NoteController', 'remove', $scope) ?>">
            <?= $this->form->csrf() ?>
            <input type="hidden" name="doc_id" value="<?= $removeId ?>">
            <div class="form-actions">
                <button type="submit" class="btn btn-red"><?= $this->text->e($removeLabel) ?></button>
                <a href="<?= $panelUrl ?>"><?= t('Cancel') ?></a>
            </div>
        </form>
    </div>
    <?php return ?>
<?php endif ?>

<?php $promoteUrl = $this->url->href('NoteController', 'promote', $scope) ?>
<div class="page-header">
    <h2><?= isset($draft)
        ? $this->text->e(t('Promote to %s', $targetTitle))
        : $this->text->e(t('Notes for %s', $scopeName)) ?></h2>
</div>

<?php if (isset($draft)): ?>
    <form method="post" action="<?= $promoteUrl ?>">
        <?= $this->form->csrf() ?>
        <?php foreach (['doc_id', 'entry', 'note_revision', 'target_id', 'target_revision'] as $field): ?>
            <input type="hidden" name="<?= $field ?>" value="<?= $draft[$field] ?>">
        <?php endforeach ?>
        <label for="form-body"><?= t('Curated doc body') ?></label>
        <?= $this->form->textarea('body', $draft, [], ['rows="16"']) ?>
        <div class="form-actions">
            <button type="submit" class="btn btn-blue"><?= t('Save promotion') ?></button>
            <a href="<?= $panelUrl ?>"><?= t('Cancel') ?></a>
        </div>
    </form>
    <?php return ?>
<?php endif ?>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" data-slot="callout" role="alert"><?= $this->text->e($error) ?></div>
<?php endif ?>
<nav data-slot="toolbar" aria-label="<?= t('Notes scope') ?>">
    <ul>
        <?php $links = [[t('Project notes'), 'project', $scope['project_id']]] ?>
        <?php foreach ($swimlanes as $lane): ?>
            <?php $links[] = [$lane['name'], 'swimlane', (int) $lane['id']] ?>
        <?php endforeach ?>
        <?php if ($scope['scope_type'] === 'task'): ?>
            <?php $links[] = [$scopeName, 'task', $scope['scope_id']] ?>
        <?php endif ?>
        <?php foreach ($links as [$label, $type, $id]): ?>
            <?php $url = $this->url->href('NoteController', 'panel', ['scope_type' => $type, 'scope_id' => $id] + $scope) ?>
            <li>
                <a href="<?= $url ?>"<?= $type === $scope['scope_type'] && $id === $scope['scope_id'] ? ' aria-current="page"' : '' ?>>
                    <?= $this->text->e($label) ?>
                </a>
            </li>
        <?php endforeach ?>
    </ul>
</nav>

<?php if ($entries === []): ?>
    <p><?= t('No notes in this scope.') ?></p>
<?php else: ?>
    <div class="alert alert-warning" data-slot="callout" data-tone="warning"><?= $this->text->e(t($unverified)) ?></div>
<?php endif ?>

<?php $shown = [] ?>
<?php foreach ($entries as $entry): ?>
    <?php $note = $entry['note'] ?>
    <article>
        <header>
            <h3><?= $this->text->e($note['title']) ?> · <time datetime="<?= gmdate('c', $entry['created_at']) ?>">
                <?= gmdate('Y-m-d H:i:s', $entry['created_at']) ?> UTC</time></h3>
            <?php if (isset($removalLabels[$note['id']]) && !isset($shown[$note['id']])): ?>
                <?= $this->url->link($this->text->e($removalLabels[$note['id']]), 'NoteController', 'confirmRemove',
                    ['doc_id' => (int) $note['id']] + $scope, false, 'btn') ?>
                <?php $shown[$note['id']] = true ?>
            <?php endif ?>
        </header>
        <div class="markdown" role="group" aria-label="<?= $this->text->e(t('Agent-written text')) ?>"><?= $entry['html'] ?></div>
        <?php foreach ($entry['promotions'] as $promotion): ?>
            <p data-slot="badge" class="primer-promotion">
                <?= t('Promoted to %s (revision %d)', $promotion['title'], $promotion['revision']) ?>
            </p>
        <?php endforeach ?>
        <?php if ($targets !== []): ?>
            <form method="post" action="<?= $promoteUrl ?>">
                <?= $this->form->csrf() ?>
                <input type="hidden" name="doc_id" value="<?= (int) $note['id'] ?>">
                <input type="hidden" name="note_revision" value="<?= (int) $note['current_revision'] ?>">
                <input type="hidden" name="entry" value="<?= $entry['number'] ?>">
                <label for="target-<?= $entry['id'] ?>"><?= t('Curated doc') ?></label>
                <select name="target_id" id="target-<?= $entry['id'] ?>">
                    <?php foreach ($targets as $target): ?>
                        <option value="<?= (int) $target['id'] ?>"><?= $this->text->e($target['title']) ?></option>
                    <?php endforeach ?>
                </select>
                <button type="submit" class="btn"><?= t('Review promotion') ?></button>
            </form>
        <?php endif ?>
    </article>
<?php endforeach ?>
