<?php if ($canReadContext): ?>
<li <?= $this->app->checkMenuSelection('ContextController', '', 'Primer') ?>>
    <?php $params = ['plugin' => 'Primer', 'project_id' => $project['id']] ?>
    <?= $showIcon
        ? $this->url->icon('file-text-o', t('Context'), 'ContextController', 'index', $params)
        : $this->url->link(t('Context'), 'ContextController', 'index', $params) ?>
</li>
<?php endif ?>
