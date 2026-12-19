<?php

namespace Kanboard\Plugin\Primer\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use RuntimeException;

final class Porter extends Base
{
    public function export(int $projectId): array
    {
        return ['files' => $this->page($projectId)['files']];
    }

    /** One page of the export. File names are unique across the whole project, so they do not depend on the page. */
    public function page(int $projectId, ?int $limit = null, int $offset = 0, int $maxBytes = PHP_INT_MAX): array
    {
        $now = ($this->primerClock)();
        $attachments = new AttachmentModel($this->container);
        $docs = $this->curatedDocs($projectId)->findAll();
        usort($docs, static fn (array $a, array $b): int => strcmp($a['title'], $b['title']) ?: $a['id'] <=> $b['id']);
        $files = [];
        $paths = [];
        foreach ($docs as $index => $row) {
            $title = mb_strtolower($row['title'], 'UTF-8');
            $slug = trim(preg_replace('/[^\p{L}\p{N}]+/u', '-', $title), '-');
            $slug = $slug === '' ? 'doc' : $slug;
            $path = $slug.'.md';
            for ($suffix = 2; isset($paths[$path]); $suffix++) {
                $path = $slug.'-'.$suffix.'.md';
            }
            $paths[$path] = $index;
        }
        $bytes = 0;
        foreach (array_slice($paths, $offset, $limit) as $path => $index) {
            $id = (int) $docs[$index]['id'];
            $doc = $this->primerDocModel->get($id);
            if ($doc === null || (int) $doc['is_removed'] !== 0) {
                continue;
            }
            $metadata = $this->frontmatter($doc, $attachments->liveAt($id, $now));
            $content = Frontmatter::write($metadata, $doc['revision']['body']);
            $bytes += strlen($content);
            if ($files !== [] && $bytes > $maxBytes) {
                return ['files' => $files, 'next_offset' => $index];
            }
            $files[] = ['path' => $path, 'content' => $content];
        }
        $end = $limit === null ? count($docs) : $offset + $limit;

        return ['files' => $files, 'next_offset' => $end < count($docs) ? $end : null];
    }

    public static function concatenate(array $files): string
    {
        return implode("\n\n", array_map(static fn (array $file): string =>
            '<!-- file: '.$file['path']." -->\n".$file['content'], $files));
    }

    public function import(int $projectId, array $files, int $userId): array
    {
        $result = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => [], 'warnings' => []];
        $pending = [];
        foreach ($files as $index => $file) {
            try {
                if (isset($file['error'])) {
                    throw new InvalidArgumentException($file['error']);
                }
                $entry = $this->prepareImport($projectId, Frontmatter::parse($file['content']));
                foreach ($entry['unknownAttachments'] as $item) {
                    $result['warnings'][] = ['path' => $file['path'], 'reason' => 'unknown attach item: '.$item];
                }
                if ($entry['attachments'] === []) {
                    throw new InvalidArgumentException('No attachment could be resolved.');
                }
                $pending[$index] = $entry;
            } catch (InvalidArgumentException $error) {
                $result['errors'][$index] = ['path' => $file['path'], 'reason' => $error->getMessage()];
            }
        }

        // A file may refer to a replacement target later in the upload.
        do {
            $before = count($pending);
            foreach ($pending as $index => $entry) {
                $path = $files[$index]['path'];
                try {
                    $previousRevision = $this->saveImport($projectId, $entry, $userId);
                    if ($previousRevision === null) {
                        continue;
                    }
                    $result[$previousRevision === 0 ? 'created' : 'updated']++;
                    $fileRevision = $entry['revision'];
                    if ($previousRevision > 0 && $fileRevision !== null && $fileRevision < $previousRevision) {
                        $result['warnings'][] = [
                            'path' => $path,
                            'reason' => "file is from revision $fileRevision; current is $previousRevision",
                        ];
                    }
                    $patterns = SecretLint::scan($entry['fields']['body']);
                    if ($patterns !== []) {
                        $result['warnings'][] = ['path' => $path, 'patterns' => $patterns];
                    }
                } catch (InvalidArgumentException $error) {
                    $result['errors'][$index] = ['path' => $path, 'reason' => $error->getMessage()];
                } catch (RuntimeException $error) {
                    $result['errors'][$index] = ['path' => $path, 'reason' => get_class($error)];
                }
                unset($pending[$index]);
            }
        } while ($pending !== [] && count($pending) < $before);

        foreach ($pending as $index => $entry) {
            $result['errors'][$index] = [
                'path' => $files[$index]['path'],
                'reason' => 'Replacement target could not be resolved: '.$entry['replacement'],
            ];
        }
        ksort($result['errors']);
        $result['errors'] = array_values($result['errors']);
        $result['skipped'] = count($result['errors']);

        return $result;
    }

    private function prepareImport(int $projectId, array $document): array
    {
        $metadata = $document['frontmatter'] + [
            'primer_id' => null, 'revision' => null, 'title' => '', 'description' => '', 'tier' => 'optional',
            'attach' => [], 'replaces' => null, 'valid_from' => null, 'valid_until' => null,
        ];
        foreach (['title', 'description', 'tier'] as $key) {
            if (!is_string($metadata[$key])) {
                throw new InvalidArgumentException($key.' must be a string.');
            }
        }
        foreach (['primer_id', 'revision', 'valid_from', 'valid_until'] as $key) {
            if ($metadata[$key] !== null && !is_int($metadata[$key])) {
                throw new InvalidArgumentException($key.' must be an integer.');
            }
        }

        $replacement = null;
        if ($metadata['replaces'] !== null) {
            if (!is_string($metadata['replaces']) || !preg_match('/\A\[\[(.+)\]\]\z/s', $metadata['replaces'], $matches)) {
                throw new InvalidArgumentException('replaces must be a quoted [[Title]].');
            }
            $replacement = $matches[1];
        }

        if (!is_array($metadata['attach']) || $metadata['attach'] === []) {
            throw new InvalidArgumentException('A doc must have at least one attachment.');
        }

        [$attachments, $unknownAttachments] = $this->resolveAttachments($projectId, $metadata['attach']);

        return [
            'id' => $metadata['primer_id'],
            'revision' => $metadata['revision'],
            'fields' => array_intersect_key($metadata, array_flip(['title', 'description', 'tier'])) + ['body' => $document['body']],
            'attachments' => $attachments,
            'unknownAttachments' => $unknownAttachments,
            'replacement' => $replacement,
            'from' => $metadata['valid_from'],
            'until' => $metadata['valid_until'],
        ];
    }

    private function resolveAttachments(int $projectId, array $items): array
    {
        $byName = [];
        $desired = [];
        $unknown = [];
        $model = new AttachmentModel($this->container);
        foreach ($items as $item) {
            if (!is_string($item)) {
                throw new InvalidArgumentException('Attachment items must be strings.');
            }
            [$type, $name] = array_pad(explode(':', $item, 2), 2, null);
            $id = match ($type) {
                'project' => $name === null ? $projectId : null,
                'task' => $name,
                'swimlane', 'column', 'category', 'tag' => $name === null ? null :
                    ($byName[$type] ??= $this->attachmentIdsByName($projectId, $type))[$name] ?? null,
                default => null,
            };
            try {
                $scope = $model->validateScope($projectId, $type, $id);
            } catch (InvalidArgumentException) {
                $unknown[] = $item;
                continue;
            }
            $desired[$type.':'.$scope] = ['scope_type' => $type, 'scope_id' => $scope];
        }

        return [$desired, $unknown];
    }

    private function attachmentIdsByName(int $projectId, string $type): array
    {
        return match ($type) {
            'swimlane' => array_column($this->swimlaneModel->getAll($projectId), 'id', 'name'),
            'column' => array_column($this->columnModel->getAll($projectId), 'id', 'title'),
            'category' => array_column($this->categoryModel->getAll($projectId), 'id', 'name'),
            'tag' => array_combine($names = array_values($this->tagModel->getAssignableList($projectId)), $names),
        };
    }

    /** Returns the previous revision, 0 for a new doc, or null to retry an unresolved replacement. */
    private function saveImport(int $projectId, array $entry, int $userId): ?int
    {
        $model = $this->primerDocModel;

        return $model->transaction(function () use ($model, $projectId, $entry, $userId): ?int {
            $local = $this->curatedDocs($projectId)->findAll();
            $byId = array_column($local, null, 'id');
            $byTitle = [];
            foreach ($local as $doc) {
                $byTitle[$this->foldTitle($doc['title'])] = $doc;
            }
            $current = $byId[$entry['id']] ?? $byTitle[$this->foldTitle($entry['fields']['title'])] ?? null;

            $replaces = null;
            if ($entry['replacement'] !== null) {
                $title = $this->foldTitle($entry['replacement']);
                $replaces = $byTitle[$title]['id'] ?? null;
                if ($replaces === null) {
                    foreach ($this->curatedDocs(null)->findAll() as $global) {
                        if ($this->foldTitle($global['title']) === $title) {
                            $replaces = $global['id'];
                            break;
                        }
                    }
                }
                if ($replaces === null) {
                    return null;
                }
            }
            $previousRevision = (int) ($current['current_revision'] ?? 0);
            $model->saveCurated(
                $projectId,
                $current === null ? null : (int) $current['id'],
                $entry['fields'] + ['replaces_id' => $replaces],
                $userId,
                $previousRevision,
                $entry['attachments'],
                (int) ($entry['from'] ?? $current['valid_from'] ?? ($this->primerClock)()),
                $entry['until']
            );

            return $previousRevision;
        });
    }

    private function foldTitle(string $title): string
    {
        return mb_convert_case(trim($title), MB_CASE_FOLD, 'UTF-8');
    }

    private function curatedDocs(?int $projectId): \PicoDb\Table
    {
        $table = $this->db->table('primer_docs')->eq('is_removed', 0)->eq('kind', 'curated');

        return $projectId === null ? $table->isNull('project_id') : $table->eq('project_id', $projectId);
    }

    public function frontmatter(array $doc, array $attachments): array
    {
        $attach = [];
        foreach ($attachments as $attachment) {
            $type = $attachment['scope_type'];
            $id = $attachment['scope_id'];
            if ($type === 'global' || $type === 'project') {
                $attach[] = $type;
                continue;
            }
            $item = match ($type) {
                'swimlane' => $this->swimlaneModel->getById($id)['name'] ?? null,
                'column' => $this->columnModel->getById($id)['title'] ?? null,
                'category' => $this->categoryModel->getById($id)['name'] ?? null,
                'task', 'tag' => $id,
            };
            if ($item !== null) {
                $attach[] = $type.':'.$item;
            }
        }

        $replacement = isset($doc['replaces_id'])
            ? $this->db->table('primer_docs')->eq('id', $doc['replaces_id'])->findOneColumn('title')
            : null;

        return [
            'primer_id' => (int) $doc['id'],
            'revision' => (int) $doc['revision']['number'],
            'title' => $doc['title'],
            'description' => $doc['description'],
            'tier' => $doc['tier'],
            'attach' => $attach,
            'replaces' => is_string($replacement) ? '[['.$replacement.']]' : null,
            'valid_from' => (int) $doc['valid_from'],
            'valid_until' => isset($doc['valid_until']) ? (int) $doc['valid_until'] : null,
        ];
    }
}
