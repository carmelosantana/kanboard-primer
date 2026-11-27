<?php

namespace Kanboard\Plugin\Primer\Model;

use Kanboard\Core\Base;
use Throwable;

final class Providers extends Base
{
    public function collect(): array
    {
        $providers = [];
        foreach ($this->hook->getListeners('primer:providers') as $listener) {
            try {
                $descriptors = $listener();
            } catch (Throwable $error) {
                $this->logger->warning('Primer: provider listener failed ('.get_class($error).')');
                continue;
            }
            if (!is_array($descriptors)) {
                continue;
            }

            foreach ($descriptors as $descriptor) {
                $descriptor = is_array($descriptor) ? $descriptor : [];
                $id = $descriptor['id'] ?? null;
                $reason = $this->invalidReason($descriptor, $providers);
                if ($reason !== null) {
                    $label = is_string($id) ? addcslashes($id, "\r\n\0\"\\") : '';
                    $this->logger->warning('Primer: skipped provider "'.$label.'" ('.$reason.')');
                    continue;
                }
                $providers[$id] = $descriptor;
            }
        }

        return array_values($providers);
    }

    public function expandEmbeds(string $body): string
    {
        return preg_replace_callback('/!\[\[([a-z][a-z0-9_-]*):([0-9]+)@([0-9]+)\]\]/', function (array $match): string {
            [, $type, $rawId, $rawVersion] = $match;
            $id = filter_var(ltrim($rawId, '0') ?: '0', FILTER_VALIDATE_INT);
            $version = filter_var(ltrim($rawVersion, '0') ?: '0', FILTER_VALIDATE_INT);
            if ($id === false || $version === false) {
                return $match[0];
            }

            foreach ($this->hook->getListeners('primer:embed') as $listener) {
                try {
                    $answer = $listener($type, $id, $version);
                    if (is_string($answer) && $answer !== '') {
                        return $answer;
                    }
                } catch (Throwable $error) {
                    $this->logger->warning('Primer: embed listener failed ('.get_class($error).')');
                }
            }

            return "[$type $id v$version](primer:embed/$type/$id@$version)";
        }, $body);
    }

    private function invalidReason(array $descriptor, array $providers): ?string
    {
        $id = $descriptor['id'] ?? null;

        return match (true) {
            !is_string($id) || !preg_match('/^[a-z0-9][a-z0-9:_-]{0,63}$/D', $id) => 'invalid id',
            isset($providers[$id]) => 'duplicate id',
            !in_array($descriptor['tier'] ?? null, ['always', 'optional'], true) => 'invalid tier',
            !in_array($descriptor['layer'] ?? null, ['project', 'swimlane', 'task'], true) => 'invalid layer',
            !is_string($descriptor['title'] ?? null) => 'invalid title',
            !is_string($descriptor['description'] ?? null) => 'invalid description',
            !is_callable($descriptor['applies'] ?? null) => 'applies not callable',
            !is_callable($descriptor['render'] ?? null) => 'render not callable',
            default => null,
        };
    }
}
