<?php if ($canReadPrimer): ?>
    <li <?= $this->app->checkMenuSelection('PreviewController', 'show', 'Primer') ?>>
        <?= $this->url->icon('file-text-o', t('Agent context'), 'PreviewController', 'show', [
            'plugin' => 'Primer', 'task_id' => $task['id'],
        ]) ?>
    </li>
<?php endif ?>

<?php if ($canAuditPrimer): ?>
    <li <?= $this->app->checkMenuSelection('DeliveryController', 'task', 'Primer') ?>>
        <?= $this->url->icon('history', t('What agents saw'), 'DeliveryController', 'task', [
            'plugin' => 'Primer', 'task_id' => $task['id'],
        ]) ?>
    </li>
<?php endif ?>
