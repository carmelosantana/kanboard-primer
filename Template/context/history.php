<?php
$docParams = ['plugin' => 'Primer', 'doc_id' => $doc['id']];
?>
<?php if (isset($editor)): ?>
    <?= $this->render('Primer:context/edit', $editor + ['project' => $project]) ?>
<?php else: ?>
    <div class="page-header">
        <h2><?= $this->text->e(t('Revision history for %s', $doc['title'])) ?></h2>
    </div>
<?php endif ?>
<div data-slot="toolbar">
    <?php if (isset($editor)): ?>
        <?= $this->url->link(t('Revision history'), 'ContextController', 'history', $docParams) ?>
    <?php else: ?>
        <?= $this->url->link(t('Context'), 'ContextController', 'index', ['plugin' => 'Primer', 'project_id' => $project['id']]) ?>
        <?php if ($canCurate): ?>
            <?= $this->url->link(t('Edit doc'), 'ContextController', 'edit', $docParams) ?>
        <?php endif ?>
    <?php endif ?>
</div>
<?php if (!empty($invalidationError)): ?>
    <div class="alert alert-error" data-slot="callout" data-tone="error" role="alert"><?= $this->text->e($invalidationError) ?></div>
<?php endif ?>
<?php if ($doc['invalidated_reason'] !== null): ?>
    <div class="alert alert-warning" data-slot="callout" data-tone="warning">
        <?= $this->text->e(t('Invalidated: %s', $doc['invalidated_reason'])) ?>
    </div>
<?php elseif ($canCurate): ?>
    <form method="post" action="<?= $this->url->href('ContextController', 'invalidate', $docParams) ?>">
        <?= $this->form->csrf() ?>
        <?= $this->form->label(t('Reason for invalidation'), 'reason') ?>
        <input id="form-reason" name="reason" type="text" required>
        <button type="submit" class="btn"><?= t('Invalidate') ?></button>
    </form>
<?php endif ?>
<?php if (!isset($editor)): ?>
    <div class="table-list">
        <table>
            <thead>
                <tr>
                    <th scope="col"><?= t('Revision') ?></th>
                    <th scope="col"><?= t('Author') ?></th>
                    <th scope="col"><?= t('Created') ?></th>
                    <th scope="col"><?= t('Hash') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($revisions as $revision): ?>
                    <tr>
                        <td>r<?= (int) $revision['number'] ?></td>
                        <td><?= $this->text->e($revision['username'] ?? '#'.$revision['creator_id']) ?></td>
                        <td><?= gmdate('Y-m-d H:i:s', $revision['created_at']) ?> UTC</td>
                        <td><code><?= $this->text->e(substr($revision['hash'], 0, 8)) ?></code></td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    </div>
    <form method="get" action="<?= $this->url->dir() ?>">
        <input type="hidden" name="controller" value="ContextController">
        <input type="hidden" name="action" value="history">
        <input type="hidden" name="plugin" value="Primer">
        <input type="hidden" name="doc_id" value="<?= (int) $doc['id'] ?>">
        <?php foreach (['from' => t('From revision'), 'to' => t('To revision')] as $field => $label): ?>
            <?= $this->form->label($label, $field) ?>
            <select name="<?= $field ?>" id="form-<?= $field ?>">
                <?php foreach ($revisions as $revision): ?>
                    <?php $number = (int) $revision['number']; ?>
                    <option value="<?= $number ?>"<?= $number === (int) $comparison[$field]['number'] ? ' selected' : '' ?>>r<?= $number ?></option>
                <?php endforeach ?>
            </select>
        <?php endforeach ?>
        <button type="submit" class="btn"><?= t('Compare') ?></button>
    </form>
    <div data-primer-diff class="table-list">
        <textarea hidden data-primer-before><?= "\n".$this->text->e($comparison['from']['body']) ?></textarea>
        <textarea hidden data-primer-after><?= "\n".$this->text->e($comparison['to']['body']) ?></textarea>
        <table>
            <thead>
                <tr>
                    <th scope="col">r<?= (int) $comparison['from']['number'] ?></th>
                    <th scope="col">r<?= (int) $comparison['to']['number'] ?></th>
                </tr>
            </thead>
            <tbody></tbody>
        </table>
        <div hidden data-primer-diff-fallback>
            <p><?= t('These revisions are too large to compare here.') ?></p>
            <?php foreach (['from', 'to'] as $field): ?>
                <h3 id="primer-raw-<?= $field ?>">r<?= (int) $comparison[$field]['number'] ?></h3>
                <pre data-primer-raw-<?= $field ?> tabindex="0" aria-labelledby="primer-raw-<?= $field ?>" style="max-height: 20rem; overflow: auto"></pre>
            <?php endforeach ?>
        </div>
    </div>
    <script type="module" src="<?= $this->text->e($this->url->dir()) ?>plugins/Primer/Assets/js/diff.js"></script>
<?php endif ?>
