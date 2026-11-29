<div class="page-header">
    <h2><?= t('What agents saw') ?></h2>
</div>

<?= $this->render('Primer:delivery/_rows', ['deliveries' => $deliveries]) ?>

<?php if ($page > 1 || $page < $lastPage): ?>
    <?php
    $pageUrl = $this->url->href('DeliveryController', 'task', ['plugin' => 'Primer', 'task_id' => $task['id']]);
    $pageUrl .= (str_contains($pageUrl, '?') ? '&amp;' : '?').'page=';
    ?>
    <nav class="kbx-toolbar" data-slot="toolbar" aria-label="<?= $this->text->e(t('Delivery pages')) ?>">
        <?php if ($page > 1): ?>
            <a class="btn" href="<?= $pageUrl.min($page - 1, $lastPage) ?>"><?= t('Previous page') ?></a>
        <?php endif ?>
        <?php if ($page < $lastPage): ?>
            <a class="btn" href="<?= $pageUrl.($page + 1) ?>"><?= t('Next page') ?></a>
        <?php endif ?>
    </nav>
<?php endif ?>
