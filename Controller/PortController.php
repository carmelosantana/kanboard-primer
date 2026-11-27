<?php

namespace Kanboard\Plugin\Primer\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Primer\Model\Access;
use Kanboard\Plugin\Primer\Model\Porter;
use RuntimeException;
use ZipArchive;

final class PortController extends BaseController
{
    private const MAX_BYTES = 32 * 1024 * 1024;
    private const MAX_FILES = 1000;

    public function export(): void
    {
        $projectId = $this->requireAccess('export');
        $files = (new Porter($this->container))->export($projectId)['files'];
        $zip = class_exists(ZipArchive::class);
        $extension = $zip ? 'zip' : 'md';
        $content = $zip ? $this->zip($files) : Porter::concatenate($files);

        $this->response->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Disposition', 'attachment; filename="primer-'.$projectId.'.'.$extension.'"')
            ->withContentType($zip ? 'application/zip' : 'text/markdown; charset=utf-8')
            ->withBody($content)
            ->send();
    }

    public function import(): void
    {
        $projectId = $this->requireAccess('import');
        $zip = class_exists(ZipArchive::class);
        $result = null;
        $error = '';
        if ($this->request->isPost()) {
            $this->checkCSRFForm();
            $files = $this->uploadedFiles($this->request->getFileInfo('files'), $zip);
            if ($files === []) {
                $error = t('Select Markdown files or a supported ZIP archive containing Markdown files.');
            } else {
                $result = (new Porter($this->container))->import($projectId, $files, (int) $this->userSession->getId());
            }
        }

        $this->response->withHeader('Cache-Control', 'no-store')->html(
            $this->helper->layout->project('Primer:context/import', [
                'project' => $this->projectModel->getById($projectId),
                'title' => t('Import context docs'),
                'zip' => $zip,
                'result' => $result,
                'error' => $error,
                'maxFiles' => self::MAX_FILES,
                'maxMiB' => intdiv(self::MAX_BYTES, 1024 * 1024),
            ]),
            $error === '' ? 200 : 400
        );
    }

    private function requireAccess(string $action): int
    {
        $projectId = $this->request->getIntegerParam('project_id');
        if ($projectId <= 0 || !(new Access($this->container))->can((int) $this->userSession->getId(), $projectId, $action)) {
            throw new AccessForbiddenException();
        }

        return $projectId;
    }

    private function zip(array $files): string
    {
        if ($files === []) {
            // libzip removes empty archives on close. An empty ZIP contains only the end-of-central-directory record.
            return "PK\x05\x06".str_repeat("\0", 18);
        }

        $path = tempnam(sys_get_temp_dir(), 'primer-');
        if ($path === false) {
            throw new RuntimeException('Could not create the export archive.');
        }
        try {
            $archive = new ZipArchive();
            if ($archive->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not open the export archive.');
            }
            foreach ($files as $file) {
                if (!$archive->addFromString($file['path'], $file['content'])) {
                    $archive->close();
                    throw new RuntimeException('Could not add a file to the export archive.');
                }
            }
            if (!$archive->close() || ($content = file_get_contents($path)) === false) {
                throw new RuntimeException('Could not finish the export archive.');
            }

            return $content;
        } finally {
            unlink($path);
        }
    }

    private function uploadedFiles(array $uploads, bool $zip): array
    {
        $files = [];
        $remaining = self::MAX_BYTES;
        foreach ($uploads['name'] ?? [] as $index => $name) {
            $status = $uploads['error'][$index] ?? UPLOAD_ERR_NO_FILE;
            if ($status === UPLOAD_ERR_NO_FILE) {
                continue;
            }

            $path = basename($name);
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $temp = $uploads['tmp_name'][$index] ?? '';
            if ($status !== UPLOAD_ERR_OK) {
                $files[] = $this->fileError($path, t('The upload failed.'));
            } elseif ($extension === 'md') {
                $files[] = $this->readMarkdown($path, fn (int $limit) => file_get_contents($temp, length: $limit), $remaining);
            } elseif ($extension === 'zip' && $zip && count($uploads['name']) === 1) {
                $this->readZip($path, $temp, $files, $remaining);
            } else {
                $files[] = $this->fileError($path, t('Upload Markdown files or one supported ZIP archive.'));
            }
        }

        return $files;
    }

    private function readZip(string $path, string $temp, array &$files, int &$remaining): void
    {
        $archive = new ZipArchive();
        if ($archive->open($temp, ZipArchive::RDONLY) !== true) {
            $files[] = $this->fileError($path, t('Could not open the ZIP archive.'));
            return;
        }

        try {
            if ($archive->numFiles > self::MAX_FILES) {
                $files[] = $this->fileError($path, t('The ZIP archive has too many entries.'));
                return;
            }
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $entry = $archive->getNameIndex($index);
                if ($entry === false || str_ends_with($entry, '/') || strtolower(pathinfo($entry, PATHINFO_EXTENSION)) !== 'md') {
                    continue;
                }
                $size = $archive->statIndex($index)['size'] ?? null;
                if ($size === null || $size > $remaining) {
                    $files[] = $this->fileError($entry, t('The upload exceeds the total Markdown size limit.'));
                    continue;
                }
                // Read by index without extracting archive paths. Bound the actual bytes read.
                $files[] = $this->readMarkdown($entry, fn (int $limit) => $archive->getFromIndex($index, min($size + 1, $limit)), $remaining);
            }
        } finally {
            $archive->close();
        }
    }

    private function readMarkdown(string $path, callable $read, int &$remaining): array
    {
        $content = $read($remaining + 1);
        if ($content === false) {
            return $this->fileError($path, t('Could not read the Markdown file.'));
        }
        if (strlen($content) > $remaining) {
            return $this->fileError($path, t('The upload exceeds the total Markdown size limit.'));
        }

        $remaining -= strlen($content);

        return ['path' => $path, 'content' => $content];
    }

    private function fileError(string $path, string $error): array
    {
        return ['path' => $path, 'error' => $error];
    }
}
