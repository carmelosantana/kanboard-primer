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
                $this->logger->warning('Primer: skipped provider listener ('.gettype($descriptors).')');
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
        if (!str_contains($body, '![[')) {
            return $body;
        }

        // Fences take precedence over inline spans. The closing run can be longer than the opener.
        $fencePattern = <<<'REGEX'
        #(*ANYCRLF)(*BSR_ANYCRLF)
        ^[ ]{0,3}(?<fence>(?<mark>[`~])\k<mark>{2,}+)
        (?:(?<=`)[^`\r\n]*|(?<=~)[^\r\n]*)(?:\R|\z)
        (?s:.*?)(?:^[ ]{0,3}\k<fence>\k<mark>*[ \t]*(?=\R|\z)|\z)
        #mx
        REGEX;
        if (preg_match_all($fencePattern, $body, $matches, PREG_OFFSET_CAPTURE) === false) {
            return $body;
        }

        $expanded = '';
        $offset = 0;
        foreach ($matches[0] as [$fence, $start]) {
            $expanded .= $this->expandProseEmbeds(substr($body, $offset, $start - $offset)).$fence;
            $offset = $start + strlen($fence);
        }

        return $expanded.$this->expandProseEmbeds(substr($body, $offset));
    }

    private function expandProseEmbeds(string $body): string
    {
        // Inline spans close on an equal-length backtick run within the paragraph.
        $pattern = <<<'REGEX'
        #(*BSR_ANYCRLF)
          \\[\\`] (*SKIP)(*F)
        | (?<ticks>`++) (?:[^`\r\n]++|(?!\R[ \t]*\R)\R|(?!\k<ticks>(?!`))`++)*+
          \k<ticks>(?!`) (*SKIP)(*F)
        | `++ (*SKIP)(*F)
        | !\[\[(?<type>[a-z][a-z0-9_-]*):(?<id>[0-9]+)@(?<version>[0-9]+)\]\]
        #x
        REGEX;

        return preg_replace_callback($pattern, function (array $match): string {
            ['type' => $type, 'id' => $rawId, 'version' => $rawVersion] = $match;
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
        }, $body) ?? $body;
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
