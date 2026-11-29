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

<?php
$budgetError = $fieldErrors['primer_default_budget'] ?? '';
$retentionError = $fieldErrors['primer_delivery_retention_days'] ?? '';
$errorCount = count($fieldErrors);
$saveState = match ($errorCount) {
    0 => $error === '' ? t('All changes saved') : '',
    1 => t('1 field needs fixing'),
    default => t('%d fields need fixing', $errorCount),
};
?>
<div class="page-header">
    <h2><?= t('Primer') ?></h2>
</div>
<div data-slot="settings-page" data-layout="split">
    <?php if ($error !== ''): ?>
        <div class="alert alert-error" data-slot="callout" data-tone="error" role="alert"><?= $this->text->e($error) ?></div>
    <?php endif ?>

    <form method="post" action="<?= $this->url->href('AdminController', 'index', $params) ?>" data-settings-form>
        <?= $this->form->csrf() ?>

        <section data-slot="settings-section">
            <header><h3><?= t('Defaults') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-width="sm">
                    <?= $this->form->label(t('Default token budget'), 'primer_default_budget') ?>
                    <p class="form-help" data-part="desc" id="primer-default-budget-help"><?= t('Enter a value from 1000 to %d.', $maxBudget) ?></p>
                    <div data-part="control">
                        <span data-part="with-unit">
                            <input type="number" id="form-primer_default_budget" name="primer_default_budget" value="<?= (int) $budget ?>"
                                   min="1000" max="<?= (int) $maxBudget ?>" step="1" required
                                   aria-describedby="primer-default-budget-help primer-default-budget-error"<?= $budgetError !== '' ? ' aria-invalid="true"' : '' ?>>
                            <?= t('tokens') ?>
                        </span>
                        <p data-part="error" id="primer-default-budget-error"<?= $budgetError === '' ? ' hidden' : ' role="alert"' ?>><?= $this->text->e($budgetError) ?></p>
                    </div>
                </div>
                <div data-slot="setting" data-width="xs">
                    <?= $this->form->label(t('Delivery log retention'), 'primer_delivery_retention_days') ?>
                    <p class="form-help" data-part="desc" id="primer-delivery-retention-help"><?= t('0 keeps deliveries forever.') ?></p>
                    <div data-part="control">
                        <span data-part="with-unit">
                            <input type="number" id="form-primer_delivery_retention_days" name="primer_delivery_retention_days" value="<?= (int) $retention ?>"
                                   min="0" step="1" required
                                   aria-describedby="primer-delivery-retention-help primer-delivery-retention-error"<?= $retentionError !== '' ? ' aria-invalid="true"' : '' ?>>
                            <?= t('days') ?>
                        </span>
                        <p data-part="error" id="primer-delivery-retention-error"<?= $retentionError === '' ? ' hidden' : ' role="alert"' ?>><?= $this->text->e($retentionError) ?></p>
                    </div>
                </div>
            </div>
        </section>

        <div class="form-actions" data-slot="save-bar">
            <span data-part="state" role="status"><?= $this->text->e($saveState) ?></span>
            <button type="reset" class="btn" data-action="discard"><?= t('Discard') ?></button>
            <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
        </div>
    </form>

    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Global docs') ?></h3></header>
        <div data-part="body">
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
        </div>
    </section>
</div>
