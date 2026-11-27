<?php
$params = ['plugin' => 'Primer', 'project_id' => $project['id']];
$action = $docId === null
    ? $this->url->href('ContextController', 'create', $params)
    : $this->url->href('ContextController', 'edit', ['plugin' => 'Primer', 'doc_id' => $docId]);
$escape = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$scopeTypes = [
    '' => t('None'),
    'project' => t('Project'),
    'swimlane' => t('Swimlane'),
    'task' => t('Task'),
    'tag' => t('Tag'),
    'column' => t('Column'),
    'category' => t('Category'),
];
$attachmentRow = static function (array $attachment, int|string $index) use ($scopeTypes, $escape): void {
    ?>
    <div class="primer-attachment-row">
        <select name="attachments[<?= $index ?>][scope_type]" aria-label="<?= $escape(t('Scope type')) ?>">
            <?php foreach ($scopeTypes as $type => $label): ?>
                <option value="<?= $escape($type) ?>"<?= $type === $attachment['scope_type'] ? ' selected' : '' ?>><?= $escape($label) ?></option>
            <?php endforeach ?>
        </select>
        <input type="text" name="attachments[<?= $index ?>][scope_id]" value="<?= $escape($attachment['scope_id'] ?? '') ?>"
               aria-label="<?= $escape(t('Scope ID or tag name')) ?>">
    </div>
    <?php
};
?>
<div class="page-header">
    <h2><?= $docId === null ? t('New doc') : t('Edit doc') ?></h2>
</div>
<?php if ($error !== ''): ?>
    <div class="alert alert-error" data-slot="callout" data-tone="error" role="alert"><?= $escape($error) ?></div>
<?php endif ?>
<?php if ($warnings !== []): ?>
    <div class="alert alert-warning" data-slot="callout" data-tone="warning" role="status">
        <?= $escape(t('This doc contains possible secrets (%s). Consider using a Vault reference.', implode(', ', $warnings))) ?>
    </div>
<?php endif ?>
<form method="post" action="<?= $action ?>" data-primer-editor
      data-preview-url="<?= $this->url->href('ContextController', 'preview', ['plugin' => 'Primer']) ?>"
      data-project-id="<?= $escape($project['id']) ?>"
      data-preview-token="<?= $escape($previewToken) ?>"
      data-titles-url="<?= $this->url->href('ContextController', 'titles', $params) ?>"
      data-preview-error="<?= $escape(t('Preview unavailable.')) ?>">
    <?= $this->form->csrf() ?>
    <?= $this->form->hidden('expected_revision', $values) ?>

    <?= $this->form->label(t('Title'), 'title') ?>
    <input id="form-title" name="title" type="text" value="<?= $escape($values['title']) ?>" maxlength="255" required>
    <?= $this->form->label(t('Description'), 'description') ?>
    <input id="form-description" name="description" type="text" value="<?= $escape($values['description']) ?>" maxlength="200">
    <?= $this->form->label(t('Tier'), 'tier') ?>
    <?= $this->form->select('tier', ['always' => t('Always'), 'optional' => t('Optional')], $values) ?>
    <?= $this->form->label(t('Replaces doc ID'), 'replaces_id') ?>
    <?= $this->form->number('replaces_id', $values, [], ['min' => 1]) ?>

    <div class="primer-field-row">
        <div>
            <?= $this->form->label(t('Valid from (UTC)'), 'valid_from') ?>
            <input id="form-valid_from" name="valid_from" type="datetime-local" step="1" value="<?= $escape($values['valid_from']) ?>">
        </div>
        <div>
            <?= $this->form->label(t('Valid until (UTC)'), 'valid_until') ?>
            <input id="form-valid_until" name="valid_until" type="datetime-local" step="1" value="<?= $escape($values['valid_until']) ?>">
        </div>
    </div>

    <fieldset>
        <legend><?= t('Attachments') ?></legend>
        <?php if ($canAttach): ?>
            <p class="form-help"><?= t('Use a scope ID or a tag name. Select None to remove an attachment.') ?></p>
            <div data-primer-attachment-rows>
                <?php foreach ([...$attachments, ['scope_type' => '']] as $index => $attachment): ?>
                    <?php $attachmentRow($attachment, $index) ?>
                <?php endforeach ?>
            </div>
            <template data-primer-attachment-template>
                <?php $attachmentRow(['scope_type' => ''], 'INDEX') ?>
            </template>
            <button type="button" class="btn" data-primer-add-attachment hidden><?= t('Add attachment') ?></button>
        <?php else: ?>
            <?php foreach ($attachments as $attachment): ?>
                <div><?= $escape($attachment['scope_type'].':'.$attachment['scope_id']) ?></div>
            <?php endforeach ?>
            <?php if ($attachments === []): ?>
                <p><?= t('Unattached') ?></p>
            <?php endif ?>
        <?php endif ?>
    </fieldset>

    <div class="primer-editor-columns">
        <div>
            <?= $this->form->label(t('Markdown'), 'body') ?>
            <textarea id="form-body" name="body" rows="16" aria-describedby="primer-title-help"><?=
                "\n".$escape($values['body'])
            ?></textarea>
            <p class="form-help" id="primer-title-help"><?= t('Type [[ to look up doc titles.') ?></p>
            <div data-primer-suggestions hidden role="group" aria-label="<?= $escape(t('Doc title suggestions')) ?>"></div>
        </div>
        <div>
            <h3><?= t('Preview') ?></h3>
            <iframe data-primer-preview sandbox title="<?= $escape(t('Markdown preview')) ?>"></iframe>
            <p data-primer-preview-status role="status"></p>
        </div>
    </div>

    <div class="form-actions">
        <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
        <?= $this->url->link(t('Cancel'), 'ContextController', 'index', $params) ?>
    </div>
</form>
<script type="module" src="<?= $escape($this->url->dir()) ?>plugins/Primer/Assets/js/editor.js"></script>
