<?php if ($canReadPrimer): ?>
    <li <?= $this->app->checkMenuSelection('PreviewController', 'show', 'Primer') ?>>
        <?= $this->url->icon('file-text-o', t('Agent context'), 'PreviewController', 'show', [
            'plugin' => 'Primer', 'task_id' => $task['id'],
        ]) ?>
    </li>
<?php endif ?>
