<?php
$navigationOnly = $navigationOnly ?? false;
if ($navigationOnly && !$canAudit) {
    return;
}
$params = ['plugin' => 'Primer', 'project_id' => $project['id']];
$contextHref = $this->url->href('ContextController', 'index', $params);
$projectHref = $this->url->href('DeliveryController', 'project', $params);
?>
<?php if (!$navigationOnly): ?>
    <div class="page-header">
        <h2><?= t('Deliveries') ?></h2>
    </div>
<?php endif ?>
<nav aria-label="<?= $this->text->e(t('Context')) ?>">
    <ul class="views">
        <li<?= $navigationOnly ? ' class="active"' : '' ?>>
            <a href="<?= $contextHref ?>"<?= $navigationOnly ? ' aria-current="page"' : '' ?>><?= t('Context') ?></a>
        </li>
        <li<?= $navigationOnly ? '' : ' class="active"' ?>>
            <a href="<?= $projectHref ?>"<?= $navigationOnly ? '' : ' aria-current="page"' ?>><?= t('Deliveries') ?></a>
        </li>
    </ul>
</nav>
<?php if ($navigationOnly) { return; } ?>

<?php
// GET forms replace the action's query string, including route parameters when clean URLs are disabled.
parse_str(parse_url($this->url->to('DeliveryController', 'project', $params), PHP_URL_QUERY) ?? '', $routeQuery);
$withQuery = static fn (string $href, array $query): string => $query === []
    ? $href : $href.(str_contains($href, '?') ? '&amp;' : '?').http_build_query($query, '', '&amp;');
$exportHref = $withQuery($this->url->href('DeliveryController', 'export', $params), $filters);
?>
<form method="get" action="<?= $projectHref ?>" class="kbx-toolbar" data-slot="toolbar">
    <?php foreach (array_keys($routeQuery) as $name): ?>
        <?= $this->form->hidden($name, $routeQuery) ?>
    <?php endforeach ?>
    <?= $this->form->label(t('User'), 'user_id') ?>
    <?= $this->form->select('user_id', [0 => t('All users')] + $users, $filters) ?>
    <?= $this->form->label(t('Task'), 'task_id') ?>
    <?= $this->form->select('task_id', [0 => t('All tasks')] + $tasks, $filters) ?>
    <button type="submit" class="btn"><?= t('Filter') ?></button>
    <a class="btn" href="<?= $exportHref ?>"><?= t('Download JSONL') ?></a>
</form>

<?= $this->render('Primer:delivery/_rows', ['deliveries' => $deliveries]) ?>

<?php if ($page > 1 || $page < $lastPage): ?>
    <nav class="kbx-toolbar" data-slot="toolbar" aria-label="<?= $this->text->e(t('Delivery pages')) ?>">
        <?php if ($page > 1): ?>
            <a class="btn" href="<?= $withQuery($projectHref, $filters + ['page' => min($page - 1, $lastPage)]) ?>"><?= t('Previous page') ?></a>
        <?php endif ?>
        <?php if ($page < $lastPage): ?>
            <a class="btn" href="<?= $withQuery($projectHref, $filters + ['page' => $page + 1]) ?>"><?= t('Next page') ?></a>
        <?php endif ?>
    </nav>
<?php endif ?>
