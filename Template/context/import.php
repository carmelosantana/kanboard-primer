<?php $params = ['plugin' => 'Primer', 'project_id' => $project['id']]; ?>
<?php if (!empty($showPortLinks)): ?>
    <?php if ($canImport): ?>
        <li><?= $this->url->icon('upload', t('Import context docs'), 'PortController', 'import', $params) ?></li>
    <?php endif ?>
    <?php if ($canExport): ?>
        <li><?= $this->url->icon('download', t('Export context docs'), 'PortController', 'export', $params) ?></li>
    <?php endif ?>
    <?php return; ?>
<?php endif ?>

<div class="page-header">
    <h2><?= t('Import context docs') ?></h2>
</div>
<?php if ($error !== ''): ?>
    <div class="alert alert-error" data-slot="callout" role="alert"><?= $this->text->e($error) ?></div>
<?php endif ?>
<?php if ($result !== null): ?>
    <section aria-label="<?= t('Import results') ?>">
        <p role="status"><?= t('%d created, %d updated, %d skipped', $result['created'], $result['updated'], $result['skipped']) ?></p>
        <?php if ($result['errors'] !== [] || $result['warnings'] !== []): ?>
            <ul>
                <?php foreach ($result['errors'] as $file): ?>
                    <li><?= $this->text->e($file['path'].' — '.$file['reason']) ?></li>
                <?php endforeach ?>
                <?php foreach ($result['warnings'] as $file): ?>
                    <li><?= $this->text->e(isset($file['patterns'])
                        ? t('%s may contain secrets (%s).', $file['path'], implode(', ', $file['patterns']))
                        : $file['path'].' — '.$file['reason']) ?></li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </section>
<?php endif ?>
<form method="post" enctype="multipart/form-data" action="<?= $this->url->href('PortController', 'import', $params) ?>">
    <?= $this->form->csrf() ?>
    <label for="primer-import-files"><?= $zip ? t('Markdown files or one ZIP archive') : t('Markdown files') ?></label>
    <input id="primer-import-files" name="files[]" type="file" accept="<?= $zip ? '.md,.zip' : '.md' ?>" multiple required aria-describedby="primer-import-limits">
    <p id="primer-import-limits" class="primer-hint"><?= t('Markdown size limit: %d MiB.', $maxMiB) ?>
        <?= $zip ? t('ZIP entry limit: %d.', $maxFiles) : '' ?></p>
    <div data-slot="toolbar" class="primer-toolbar">
        <button type="submit" class="btn btn-blue"><?= t('Import') ?></button>
        <?= $this->url->link(t('Back to Context'), 'ContextController', 'index', $params) ?>
    </div>
</form>
