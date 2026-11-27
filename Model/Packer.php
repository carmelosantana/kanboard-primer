<?php

namespace Kanboard\Plugin\Primer\Model;

final class Packer
{
    private const INDEX_HEADER = "# Context\n\n## Index";
    private const OMITTED = ' · not included';
    private const LAYER_SHARES = ['global' => 15, 'project' => 40, 'swimlane' => 15, 'task' => 30];

    public function pack(array $resolved, int $budget): array
    {
        $rows = $this->rows($resolved);

        $always = [];
        $optional = [];
        $requiredBytes = strlen(self::INDEX_HEADER);
        $sections = [];
        foreach ($rows as $key => $row) {
            $requiredBytes += 1 + strlen($row['line']);
            if (!isset($row['section'])) {
                continue;
            }
            $doc = $row['doc'];
            if ($doc['tier'] === 'always') {
                $section = $row['section'];
                $sections[] = $section;
                $requiredBytes += strlen($section);
                $always[] = [
                    'id' => $doc['id'],
                    'title' => $doc['title'],
                    'layer' => $doc['layer'],
                    'tokens' => Tokens::estimate($section),
                ];
                $rows[$key]['doc']['included'] = true;
            } else {
                $optional[$doc['layer']][] = $key;
                // Count omission marks up front so even the all-omitted bundle stays within the usable budget.
                $requiredBytes += strlen(self::OMITTED);
            }
        }

        $usable = Tokens::usable($budget);
        $needed = Tokens::estimateBytes($requiredBytes);
        if ($needed > $usable) {
            throw new ContextOverflow(['budget' => $budget, 'usable' => $usable, 'needed' => $needed, 'docs' => $always]);
        }

        // Measure the complete Markdown in bytes to avoid rounding each section up separately.
        $remainingBytes = min(PHP_INT_MAX, $usable * 3) - $requiredBytes;
        $usedBytes = 0;
        $cumulativeShare = 0;
        foreach (self::LAYER_SHARES as $layer => $percent) {
            $cumulativeShare += $percent;
            $available = intdiv($remainingBytes, 100) * $cumulativeShare
                + intdiv(($remainingBytes % 100) * $cumulativeShare, 100);
            foreach ($optional[$layer] ?? [] as $key) {
                $section = $rows[$key]['section'];
                $cost = strlen($section) - strlen(self::OMITTED);
                if ($usedBytes + $cost > $available) {
                    $rows[$key]['line'] .= self::OMITTED;
                    continue;
                }
                $usedBytes += $cost;
                $sections[] = $section;
                $rows[$key]['doc']['included'] = true;
            }
        }

        $markdown = self::INDEX_HEADER;
        foreach ($rows as $row) {
            $markdown .= "\n".$row['line'];
        }
        $markdown .= implode('', $sections);

        return [
            'markdown' => $markdown,
            'tokens_estimate' => Tokens::estimate($markdown),
            'budget' => $budget,
            'docs' => array_column($rows, 'doc'),
        ];
    }

    private function rows(array $resolved): array
    {
        $rows = [];
        foreach ($resolved['docs'] ?? [] as $entry) {
            $row = $this->docRow($entry['doc'], $entry['revision'], $entry['layer']);
            ['id' => $id, 'title' => $title, 'revision' => $revision, 'layer' => $layer] = $row['doc'];
            $row['section'] = "\n\n## $title (doc $id r$revision · $layer)\n\n".$entry['revision']['body'];
            $rows[] = $row;
        }
        foreach ($resolved['notes'] ?? [] as $entry) {
            $doc = $entry['doc'];
            $doc['title'] = preg_replace('/ \((?:global|project|swimlane|task|tag|column|category) [^\r\n]*\)$/D', '', $doc['title']);
            $count = preg_match_all('/^### \d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|\+00:00) — /m', $entry['revision']['body']);
            $doc['description'] = "$count entries";
            $doc['tier'] = 'optional';
            $rows[] = $this->docRow($doc, $entry['revision'], $entry['layer']);
        }
        foreach ($resolved['replaced'] ?? [] as $entry) {
            $doc = $entry['doc'];
            $row = $this->docRow($doc, $doc['revision'], $doc['layer']);
            $row['line'] .= ' · replaced by '.$this->indexText($entry['by']['title']);
            $rows[] = $row;
        }
        foreach ($resolved['providers'] ?? [] as $provider) {
            $rows[] = $this->indexRow($provider, null, $provider['layer'], 'primer:provider/'.$provider['id']);
        }

        return $rows;
    }

    private function docRow(array $doc, array $revision, string $layer): array
    {
        $doc['id'] = (int) $doc['id'];
        $number = (int) $revision['number'];

        return $this->indexRow($doc, $number, $layer, "primer:doc/{$doc['id']}@$number");
    }

    private function indexRow(array $source, ?int $revision, string $layer, string $link): array
    {
        ['id' => $id, 'title' => $title, 'tier' => $tier, 'description' => $description] = $source;
        $included = false;

        return [
            'line' => '- ['.$this->indexText($title)."]($link) — ".$this->indexText($description)." · $tier · $layer",
            'doc' => compact('id', 'revision', 'title', 'tier', 'layer', 'included'),
        ];
    }

    private function indexText(string $text): string
    {
        return strtr(preg_replace('/[\r\n]+/', ' ', $text), ['\\' => '\\\\', '[' => '\[', ']' => '\]']);
    }
}
