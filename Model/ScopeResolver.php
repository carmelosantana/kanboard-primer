<?php

namespace Kanboard\Plugin\Primer\Model;

use Kanboard\Core\Base;
use PDO;

class ScopeResolver extends Base
{
    private const LAYER_ORDER = ['global' => 0, 'project' => 1, 'swimlane' => 2, 'task' => 3];

    /**
     * Returns ordered docs and notes as {doc, revision, layer} entries.
     * Replaced entries contain the suppressed doc with its revision and layer,
     * and the replacing doc's metadata under "by".
     */
    public function resolve(array $scope, int $asOf): array
    {
        $result = ['docs' => [], 'notes' => [], 'replaced' => []];
        $task = [];
        if (isset($scope['task_id'])) {
            $task = $this->taskFinderModel->getById($scope['task_id']);
            if (empty($task)) {
                return $result;
            }
            $scope = $task;
        }

        $targets = [
            'global' => [null],
            'project' => [(string) $scope['project_id']],
        ];
        if (isset($scope['swimlane_id'])) {
            $targets['swimlane'] = [(string) $scope['swimlane_id']];
        }
        if ($task !== []) {
            $targets += [
                'task' => [(string) $task['id']],
                'column' => [(string) $task['column_id']],
                'category' => [(string) $task['category_id']],
                'tag' => array_column($this->taskTagModel->getTagsByTask($task['id']), 'name'),
            ];
        }

        $statement = $this->db->getConnection()->prepare('SELECT * FROM primer_docs
            WHERE is_removed = 0 AND (project_id IS NULL OR project_id = ?)');
        $statement->execute([$scope['project_id']]);

        $docs = $this->primerDocModel;
        $attachments = new AttachmentModel($this->container);
        $entries = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $doc) {
            if (!$docs->isValidAt($doc, $asOf)) {
                continue;
            }

            $layer = $this->mostSpecificLayer($attachments->liveAt((int) $doc['id'], $asOf), $targets);
            if ($layer === null) {
                continue;
            }

            $revision = $docs->revisionAt((int) $doc['id'], $asOf);
            if ($revision !== null) {
                $entries[$doc['id']] = ['doc' => $doc, 'revision' => $revision, 'layer' => $layer];
            }
        }

        uasort($entries, static fn (array $a, array $b): int =>
            (self::LAYER_ORDER[$a['layer']] <=> self::LAYER_ORDER[$b['layer']])
            ?: ((int) $a['doc']['position'] <=> (int) $b['doc']['position'])
            ?: strcmp($a['doc']['title'], $b['doc']['title'])
            ?: ((int) $a['doc']['id'] <=> (int) $b['doc']['id'])
        );

        $replacedBy = [];
        foreach ($entries as $entry) {
            $doc = $entry['doc'];
            if ($doc['kind'] === 'curated' && $doc['replaces_id'] !== null) {
                $replacedBy[$doc['replaces_id']] = $doc;
            }
        }

        foreach ($entries as $id => $entry) {
            if ($entry['doc']['kind'] === 'notes') {
                $result['notes'][] = $entry;
            } elseif (isset($replacedBy[$id])) {
                $result['replaced'][] = [
                    'doc' => $entry['doc'] + ['revision' => $entry['revision'], 'layer' => $entry['layer']],
                    'by' => $replacedBy[$id],
                ];
            } else {
                $result['docs'][] = $entry;
            }
        }

        return $result;
    }

    private function mostSpecificLayer(array $attachments, array $targets): ?string
    {
        $mostSpecific = null;
        foreach ($attachments as $attachment) {
            $type = $attachment['scope_type'];
            if (!in_array($attachment['scope_id'], $targets[$type] ?? [], true)) {
                continue;
            }

            $layer = match ($type) {
                'global', 'project', 'swimlane' => $type,
                default => 'task',
            };
            if ($mostSpecific === null || self::LAYER_ORDER[$layer] > self::LAYER_ORDER[$mostSpecific]) {
                $mostSpecific = $layer;
            }
        }

        return $mostSpecific;
    }
}
