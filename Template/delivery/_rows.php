<?php if ($deliveries === []): ?>
    <p><?= t('No deliveries recorded yet.') ?></p>
<?php else: ?>
    <?php
    // Pass route parameters alone to preserve Kanboard's clean paths.
    $deliveryHref = function (string $controller, string $action, array $params, array $query): string {
        $href = $this->url->href($controller, $action, ['plugin' => 'Primer'] + $params);

        return $href.(str_contains($href, '?') ? '&amp;' : '?').http_build_query($query, '', '&amp;');
    };
    ?>
    <div class="table-list primer-deliveries">
        <table>
            <thead>
                <tr>
                    <th scope="col"><?= t('User') ?></th>
                    <th scope="col"><?= t('First seen') ?></th>
                    <th scope="col"><?= t('Last seen') ?></th>
                    <th scope="col"><?= t('Count') ?></th>
                    <th scope="col"><?= t('Budget') ?></th>
                    <th scope="col"><?= t('Estimated tokens') ?></th>
                    <th scope="col"><?= t('Duration') ?></th>
                    <th scope="col"><?= t('Items') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($deliveries as $delivery): ?>
                    <tr data-primer-delivery>
                        <th scope="row">
                            <?= $this->text->e($delivery['username'] ?? t('user %d', $delivery['user_id'])) ?>
                            <?php if ($delivery['as_of'] !== null): ?>
                                <span class="kbx-badge kbx-badge--neutral" data-slot="badge"><?= t('replay') ?></span>
                            <?php endif ?>
                            <?php if ($delivery['outcome'] === 'overflow'): ?>
                                <span class="kbx-badge kbx-badge--warning" data-slot="badge"><?= t('overflow') ?></span>
                            <?php endif ?>
                        </th>
                        <td>
                            <?php if ($delivery['task_id'] !== null): ?>
                                <a href="<?= $deliveryHref('PreviewController', 'show', ['task_id' => $delivery['task_id']], [
                                    'as_of' => $delivery['as_of'] ?? $delivery['first_seen'],
                                ]) ?>" title="<?= $this->text->e(t('Open the context as of the %s',
                                    $delivery['as_of'] === null ? t('delivery time') : t('snapshot time'))) ?>">
                                    <time datetime="<?= gmdate('c', $delivery['first_seen']) ?>"><?= gmdate('Y-m-d H:i:s', $delivery['first_seen']) ?> UTC</time>
                                </a>
                            <?php else: ?>
                                <time datetime="<?= gmdate('c', $delivery['first_seen']) ?>"><?= gmdate('Y-m-d H:i:s', $delivery['first_seen']) ?> UTC</time>
                            <?php endif ?>
                            <?php if ($delivery['as_of'] !== null): ?>
                                <small class="primer-delivery-snapshot"><?= t('Snapshot') ?> <time datetime="<?= gmdate('c', $delivery['as_of']) ?>"><?= gmdate('Y-m-d H:i:s', $delivery['as_of']) ?> UTC</time></small>
                            <?php endif ?>
                        </td>
                        <td><time datetime="<?= gmdate('c', $delivery['last_seen']) ?>"><?= gmdate('Y-m-d H:i:s', $delivery['last_seen']) ?> UTC</time></td>
                        <td><?= (int) $delivery['count'] ?></td>
                        <td><?= (int) $delivery['budget'] ?></td>
                        <td><?= (int) $delivery['tokens_estimate'] ?></td>
                        <td><?= t('%d ms', $delivery['duration_ms']) ?></td>
                        <td>
                            <?php if ($delivery['items'] !== []): ?>
                                <ul class="primer-delivery-items">
                                    <?php foreach ($delivery['items'] as $item): ?>
                                        <li>
                                            <?php if ($item['kind'] === 'provider'): ?>
                                                <?= $this->text->e($item['provider_id']) ?>
                                                <?php if ($item['section_hash'] !== null): ?>
                                                    <code><?= $this->text->e(substr($item['section_hash'], 0, 12)) ?></code>
                                                <?php endif ?>
                                            <?php elseif ($item['kind'] === 'doc'): ?>
                                                <?php $docLabel = t('Doc #%d r%d', $item['doc_id'], $item['revision']); ?>
                                                <?php if ($item['layer'] === 'global'): ?>
                                                    <?= $docLabel ?>
                                                <?php else: ?>
                                                    <a href="<?= $deliveryHref('ContextController', 'history', ['doc_id' => $item['doc_id']], [
                                                        'revision' => $item['revision'], 'to' => $item['revision'],
                                                    ]) ?>"><?= $docLabel ?></a>
                                                <?php endif ?>
                                            <?php else: ?>
                                                <?= $this->text->e(t('%s #%d r%d', $item['kind'], $item['doc_id'], $item['revision'])) ?>
                                            <?php endif ?>
                                            <span class="primer-delivery-item-status">
                                                <?= $item['included'] ? t('Included') : t('Dropped') ?>
                                            </span>
                                        </li>
                                    <?php endforeach ?>
                                </ul>
                            <?php endif ?>
                        </td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    </div>
<?php endif ?>
