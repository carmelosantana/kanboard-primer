<?php
$labels = ['global' => t('Global'), 'project' => t('Project'), 'swimlane' => t('Swimlane'), 'task' => t('Task')];
$formatDate = static fn (int $date): string => gmdate('Y-m-d H:i:s', $date).' UTC';
?>
<div class="page-header">
    <h2><?= t('Context') ?></h2>
</div>
<?php if (!empty($warnings)): ?>
    <div class="alert alert-warning" data-slot="callout" data-tone="warning" role="status">
        <?= $this->text->e(t('This doc contains possible secrets (%s). Consider using a Vault reference.', implode(', ', $warnings))) ?>
    </div>
<?php endif ?>
<?php if ($canCurate): ?>
    <div data-slot="toolbar">
        <?= $this->url->link(t('New doc'), 'ContextController', 'create', ['plugin' => 'Primer', 'project_id' => $project['id']], false, 'btn btn-blue') ?>
    </div>
<?php endif ?>
<?php if (array_filter($groups) === []): ?>
    <p><?= t('No context docs yet.') ?></p>
<?php endif ?>
<?php foreach (array_filter($groups) as $layer => $docs): ?>
    <section class="primer-doc-group">
        <h2><?= $labels[$layer] ?></h2>
        <div class="table-list">
            <table>
                <thead>
                    <tr>
                        <th scope="col"><?= t('Title') ?></th>
                        <th scope="col"><?= t('Tier') ?></th>
                        <th scope="col"><?= t('Attachments') ?></th>
                        <th scope="col"><?= t('Validity') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($docs as $doc): ?>
                        <tr<?= $doc['expired'] ? ' class="primer-doc--expired"' : '' ?>>
                            <td>
                                <?php if ($canCurate && $doc['editable']): ?>
                                    <?= $this->url->link($this->text->e($doc['title']), 'ContextController', 'edit', ['plugin' => 'Primer', 'doc_id' => $doc['id']]) ?>
                                <?php else: ?>
                                    <?= $this->text->e($doc['title']) ?>
                                <?php endif ?>
                                <?php if ($doc['description'] !== ''): ?>
                                    <div><?= $this->text->e($doc['description']) ?></div>
                                <?php endif ?>
                            </td>
                            <td><?= $this->text->e($doc['tier']) ?></td>
                            <td>
                                <?php foreach ($doc['attachments'] as $attachment): ?>
                                    <div><?= $this->text->e($attachment['scope_type'].($attachment['scope_id'] === null ? '' : ':'.$attachment['scope_id'])) ?></div>
                                <?php endforeach ?>
                                <?php if ($doc['attachments'] === []): ?>
                                    <?= t('Unattached') ?>
                                <?php endif ?>
                            </td>
                            <td>
                                <div><?= t('From %s', $formatDate($doc['valid_from'])) ?></div>
                                <?php if ($doc['valid_until'] !== null): ?>
                                    <div><?= t('Until %s', $formatDate($doc['valid_until'])) ?></div>
                                <?php endif ?>
                                <?php if ($doc['expired'] || $doc['scheduled']): ?>
                                    <span data-slot="pill"><?= $doc['expired'] ? t('Expired') : t('Scheduled') ?></span>
                                <?php endif ?>
                            </td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endforeach ?>
