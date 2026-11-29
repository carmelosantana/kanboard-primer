<?php

namespace Kanboard\Plugin\Primer\Model;

use Throwable;
use TypeError;

final class Packer
{
    private const INDEX_HEADER = "# Context\n\n## Index";
    private const OMITTED = ' · not included';
    private const LAYER_SHARES = ['global' => 15, 'project' => 40, 'swimlane' => 15, 'task' => 30];

    public function __construct(private readonly ?Providers $providers = null)
    {
    }

    public function pack(array $resolved, int $budget, array $scope = [], bool $replay = false): array
    {
        $rows = $this->rows($resolved, $scope, $replay);
        $usable = Tokens::usable($budget);
        $maxBytes = $usable > intdiv(PHP_INT_MAX, 3) ? PHP_INT_MAX : $usable * 3;
        $requiredBytes = strlen(self::INDEX_HEADER);
        $requiredDocs = [];
        $always = [];
        $optional = [];
        foreach ($rows as $key => &$row) {
            $requiredBytes += 1 + strlen($row['line']);
            if (!isset($row['section']) && !isset($row['render'])) {
                continue;
            }
            $doc = $row['doc'];
            if ($doc['tier'] === 'always') {
                $always[$doc['layer']][] = $key;
                if (isset($row['section'])) {
                    $requiredBytes += strlen($row['section']);
                    $requiredDocs[] = [
                        'id' => $doc['id'],
                        'title' => $doc['title'],
                        'layer' => $doc['layer'],
                        'tokens' => Tokens::estimate($row['section']),
                    ];
                    $row['doc']['included'] = true;
                    continue;
                }
            } else {
                $optional[$doc['layer']][] = $key;
            }

            // Start with the omission mark and replace it when a section fits or a provider fails.
            $row['suffix'] = self::OMITTED;
            $requiredBytes += strlen(self::OMITTED);
        }
        unset($row);
        $this->checkBudget($requiredBytes, $budget, $usable, $requiredDocs);

        $sections = [];
        $selected = [];
        $remainingBytes = $maxBytes - $requiredBytes;
        foreach (self::LAYER_SHARES as $layer => $percent) {
            foreach ($always[$layer] ?? [] as $key) {
                if (!isset($rows[$key]['render'])) {
                    $sections[$key] = $rows[$key]['section'];
                    continue;
                }
                $remainingBytes -= $this->fit($rows[$key], $scope, $remainingBytes);
                if ($rows[$key]['doc']['included']) {
                    $sections[$key] = $rows[$key]['section'];
                    $selected[] = $key;
                }
            }
        }

        $usedBytes = 0;
        $cumulativeShare = 0;
        foreach (self::LAYER_SHARES as $layer => $percent) {
            $cumulativeShare += $percent;
            foreach ($optional[$layer] ?? [] as $key) {
                $available = intdiv($remainingBytes, 100) * $cumulativeShare
                    + intdiv(($remainingBytes % 100) * $cumulativeShare, 100);
                $cost = $this->fit($rows[$key], $scope, $available - $usedBytes);
                if ($rows[$key]['doc']['included']) {
                    $usedBytes += $cost;
                    $sections[$key] = $rows[$key]['section'];
                    $selected[] = $key;
                } else {
                    $remainingBytes -= $cost;
                }
            }
        }

        // A late diagnostic can be longer than the omission mark reserved for it.
        // Recover the space by dropping whole sections in reverse packing order.
        $freeBytes = $remainingBytes - $usedBytes;
        while ($freeBytes < 0 && $selected !== []) {
            $key = array_pop($selected);
            $freeBytes += strlen($sections[$key]) - strlen(self::OMITTED);
            unset($sections[$key]);
            $rows[$key]['doc']['included'] = false;
            $rows[$key]['suffix'] = self::OMITTED;
        }
        if ($freeBytes < 0) {
            $this->checkBudget($maxBytes - $freeBytes, $budget, $usable, $requiredDocs);
        }
        foreach ($sections as $key => $section) {
            if (isset($rows[$key]['render'])) {
                $rows[$key]['doc']['section_hash'] = hash('sha256', $section);
            }
        }

        $markdown = self::INDEX_HEADER;
        foreach ($rows as $row) {
            $markdown .= "\n".$row['line'].($row['suffix'] ?? '');
        }
        $markdown .= implode('', $sections);

        return [
            'markdown' => $markdown,
            'tokens_estimate' => Tokens::estimate($markdown),
            'budget' => $budget,
            'docs' => array_column($rows, 'doc'),
        ];
    }

    private function checkBudget(int $bytes, int $budget, int $usable, array $always): void
    {
        $needed = Tokens::estimateBytes($bytes);
        if ($needed > $usable) {
            throw new ContextOverflow(['budget' => $budget, 'usable' => $usable, 'needed' => $needed, 'docs' => $always]);
        }
    }

    private function fit(array &$row, array $scope, int $available): int
    {
        $omissionBytes = strlen(self::OMITTED);
        if (isset($row['render'])) {
            $heading = $row['heading'];
            $bodyBudget = intdiv(max(0, $available - strlen($heading) + $omissionBytes), 3);
            try {
                $body = $row['render']($scope, $bodyBudget);
                if (!is_string($body)) {
                    throw new TypeError();
                }
            } catch (Throwable $error) {
                $row['suffix'] = ' · unavailable ('.$this->exceptionClass($error).')';

                return strlen($row['suffix']) - $omissionBytes;
            }
            if (Tokens::estimate($body) > $bodyBudget) {
                return 0;
            }
            $row['section'] = $heading.$this->providers->expandEmbeds($body);
        }

        $cost = strlen($row['section']) - $omissionBytes;
        if ($cost > $available) {
            return 0;
        }
        $row['doc']['included'] = true;
        unset($row['suffix']);

        return $cost;
    }

    private function rows(array $resolved, array $scope, bool $replay): array
    {
        $rows = [];
        foreach ($resolved['docs'] ?? [] as $entry) {
            $row = $this->docRow($entry['doc'], $entry['revision'], $entry['layer'], 'doc');
            ['id' => $id, 'title' => $title, 'revision' => $revision, 'layer' => $layer] = $row['doc'];
            $title = $this->singleLine($title);
            $body = $entry['revision']['body'];
            $row['section'] = "\n\n## $title (doc $id r$revision · $layer)\n\n".($this->providers?->expandEmbeds($body) ?? $body);
            $rows[] = $row;
        }
        foreach ($resolved['notes'] ?? [] as $entry) {
            $doc = $entry['doc'];
            $doc['title'] = preg_replace('/ \((?:global|project|swimlane|task|tag|column|category) [^\r\n]*\)$/D', '', $doc['title']);
            $count = $entry['revision']['entry_count'];
            $doc['description'] = "$count entries";
            $doc['tier'] = 'optional';
            $rows[] = $this->docRow($doc, $entry['revision'], $entry['layer'], 'notes');
        }
        foreach ($resolved['replaced'] ?? [] as $entry) {
            $doc = $entry['doc'];
            $row = $this->docRow($doc, $doc['revision'], $doc['layer'], 'replaced');
            $row['line'] .= ' · replaced by '.$this->indexText($entry['by']['title']);
            $rows[] = $row;
        }
        foreach ($this->providers?->collect() ?? [] as $provider) {
            ['id' => $id, 'title' => $title, 'layer' => $layer] = $provider;
            $row = $this->indexRow($provider, null, $layer, 'primer:provider/'.$id, 'provider');
            try {
                $applies = $provider['applies']($scope);
                if (!is_bool($applies)) {
                    throw new TypeError();
                }
                if (!$applies) {
                    continue;
                }
                if (!$replay) {
                    $row['render'] = $provider['render'];
                    $row['heading'] = "\n\n## $title (provider $id · $layer)\n\n";
                }
            } catch (Throwable $error) {
                $row['line'] .= ' · unavailable ('.$this->exceptionClass($error).')';
            }
            if ($replay) {
                $row['line'] .= ' · live, not replayable';
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private function docRow(array $doc, array $revision, string $layer, string $kind): array
    {
        $doc['id'] = (int) $doc['id'];
        $number = (int) $revision['number'];

        return $this->indexRow($doc, $number, $layer, "primer:doc/{$doc['id']}@$number", $kind);
    }

    private function indexRow(array $source, ?int $revision, string $layer, string $link, string $kind): array
    {
        ['id' => $id, 'title' => $title, 'tier' => $tier, 'description' => $description] = $source;
        $included = false;

        return [
            'line' => '- ['.$this->indexText($title)."]($link) — ".$this->indexText($description)." · $tier · $layer",
            'doc' => compact('id', 'revision', 'title', 'tier', 'layer', 'included', 'kind'),
        ];
    }

    private function exceptionClass(Throwable $error): string
    {
        // PHP appends source locations to anonymous class names.
        return explode("\0", get_class($error), 2)[0];
    }

    private function indexText(string $text): string
    {
        return strtr($this->singleLine($text), ['\\' => '\\\\', '[' => '\[', ']' => '\]']);
    }

    private function singleLine(string $text): string
    {
        return preg_replace('/[\r\n]+/', ' ', $text);
    }
}
