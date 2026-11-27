<div class="page-header">
    <h2><?= t('Agent context') ?></h2>
</div>

<form method="get" action="<?= $this->text->e($this->url->dir()) ?>">
    <input type="hidden" name="controller" value="PreviewController">
    <input type="hidden" name="action" value="show">
    <input type="hidden" name="plugin" value="Primer">
    <input type="hidden" name="task_id" value="<?= (int) $task['id'] ?>">
    <?= $this->form->label(t('Token budget'), 'budget') ?>
    <?= $this->form->select('budget', [0 => t('Default (%d)', $defaultBudget)] + array_combine($budgetOptions, $budgetOptions), ['budget' => $budget]) ?>
    <?= $this->form->label(t('Replay date (UTC)'), 'as_of') ?>
    <input type="date" id="form-as_of" name="as_of" value="<?= $this->text->e($asOf) ?>">
    <button type="submit" class="btn"><?= t('Preview') ?></button>
</form>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" data-slot="callout" data-tone="error" role="alert"><?= $this->text->e($error) ?></div>
<?php elseif ($overflow !== null): ?>
    <div class="alert alert-error" data-slot="callout" data-tone="error" role="alert">
        <?= $this->text->e(t('Context needs %d tokens. The usable budget is %d of %d tokens.', $overflow['needed'], $overflow['usable'], $overflow['budget'])) ?>
    </div>
    <ul>
        <?php foreach ($overflow['docs'] as $doc): ?>
            <li><?= $this->text->e(t('%s (%s, %d tokens)', $doc['title'], $doc['layer'], $doc['tokens'])) ?></li>
        <?php endforeach ?>
    </ul>
<?php else: ?>
    <p><?= $this->text->e(t('Estimated tokens: %d', $bundle['tokens_estimate'])) ?></p>
    <?php if ($bundle['docs'] !== []): ?>
        <ul>
            <?php foreach ($bundle['docs'] as $doc): ?>
                <li><?= $this->text->e($doc['title']) ?> · <?= $doc['included'] ? t('Included') : t('Not included') ?></li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>
    <h3><?= t('Rendered view') ?></h3>
    <?php
    $document = '<!doctype html><meta charset="utf-8">'
        .'<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src data:">'
        .$rendered;
    ?>
    <iframe sandbox title="<?= $this->text->e(t('Rendered context')) ?>" width="100%" height="480"
            srcdoc="<?= htmlspecialchars($document, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"></iframe>
    <h3><?= t('Markdown') ?></h3>
    <pre data-primer-markdown><?= str_replace("\r", '&#13;', htmlspecialchars($bundle['markdown'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></pre>
<?php endif ?>
