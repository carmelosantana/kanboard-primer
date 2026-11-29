<?php $params = ['plugin' => 'Primer']; ?>
<?php if (isset($showPrimerSettingsLink)): ?>
    <?php if ($showPrimerSettingsLink): ?>
        <li <?= $this->app->checkMenuSelection('AdminController', 'index', 'Primer') ?>>
            <?= $this->url->link(t('Primer'), 'AdminController', 'index', $params) ?>
        </li>
    <?php endif ?>
    <?php return ?>
<?php endif ?>

<?php if (isset($editor)): ?>
    <?php
    // The project editor owns the shared fields and JS. Point its form and links at the global routes.
    $projectParams = $params + ['project_id' => 0];
    $docParams = $editor['docId'] === null ? [] : ['doc_id' => $editor['docId']];
    $action = $docParams === [] ? 'create' : 'edit';
    $routes = [
        'action' => [$action, $action, $docParams === [] ? $projectParams : $params + $docParams, $params + $docParams],
        'data-preview-url' => ['preview', 'preview', $params, $params],
        'data-titles-url' => ['titles', 'titles', $projectParams, $params],
        'href' => ['index', 'index', $projectParams, $params],
    ];
    $urls = [];
    foreach ($routes as $attribute => [$projectAction, $adminAction, $from, $to]) {
        $urls[$attribute.'="'.$this->url->href('ContextController', $projectAction, $from).'"'] =
            $attribute.'="'.$this->url->href('AdminController', $adminAction, $to).'"';
    }
    echo strtr($this->render('Primer:context/edit', $editor + ['project' => ['id' => 0]]), $urls);
    ?>
    <?php return ?>
<?php endif ?>

<div class="page-header">
    <h2><?= t('Primer') ?></h2>
</div>
<?php if ($error !== ''): ?>
    <div class="alert alert-error" data-slot="callout" data-tone="error" role="alert"><?= $this->text->e($error) ?></div>
<?php endif ?>
<form method="post" action="<?= $this->url->href('AdminController', 'index', $params) ?>">
    <?= $this->form->csrf() ?>
    <?= $this->form->label(t('Default token budget'), 'primer_default_budget') ?>
    <input type="number" id="form-primer_default_budget" name="primer_default_budget" value="<?= (int) $budget ?>"
           min="1000" max="<?= (int) $maxBudget ?>" step="1" required>
    <?= $this->form->label(t('Delivery log retention (days)'), 'primer_delivery_retention_days') ?>
    <input type="number" id="form-primer_delivery_retention_days" name="primer_delivery_retention_days" value="<?= (int) $retention ?>"
           min="0" step="1" aria-describedby="primer-delivery-retention-help" required>
    <p id="primer-delivery-retention-help"><?= t('0 keeps deliveries forever.') ?></p>
    <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
</form>

<div class="page-header">
    <h3><?= t('Global docs') ?></h3>
</div>
<?php if ($warnings !== []): ?>
    <div class="alert alert-warning" data-slot="callout" data-tone="warning" role="status">
        <?= $this->text->e(t('This doc contains possible secrets (%s). Consider using a Vault reference.', implode(', ', $warnings))) ?>
    </div>
<?php endif ?>
<div data-slot="toolbar">
    <?= $this->url->button('plus', t('New doc'), 'AdminController', 'create', $params) ?>
</div>
<?php if ($docs === []): ?>
    <p><?= t('No global docs.') ?></p>
<?php else: ?>
    <div class="table-list">
        <table>
            <thead>
                <tr>
                    <th scope="col"><?= t('Title') ?></th>
                    <th scope="col"><?= t('Tier') ?></th>
                    <th scope="col"><?= t('Revision') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($docs as $doc): ?>
                    <tr>
                        <td><?= $this->url->link($this->text->e($doc['title']), 'AdminController', 'edit', $params + ['doc_id' => $doc['id']]) ?></td>
                        <td><?= $this->text->e($doc['tier']) ?></td>
                        <td>r<?= (int) $doc['revision'] ?></td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    </div>
<?php endif ?>
