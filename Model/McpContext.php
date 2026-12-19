<?php

namespace Kanboard\Plugin\Primer\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;

/** The context_read handlers. McpServer has already signed the caller in; PrimerApiModel checks every call. */
final class McpContext extends Base
{
    private const LIMIT = 50;
    private const MAX_LIMIT = 100;
    private const BODY_BYTES = 65536;
    private const EXPORT_BYTES = 262144;
    private const OVERFLOW_DOCS = 10;

    /** A read-only token may not cause a write, so its deliveries are not logged and the answer says so. */
    public function get(array $args): array
    {
        $record = ($this->container['mcpServerTokenScope'] ?? 'write') === 'write';
        try {
            return $this->context()->bundle(
                $args['project_id'] ?? null,
                $args['swimlane_id'] ?? null,
                $args['task_id'] ?? null,
                $args['budget'] ?? null,
                $args['as_of'] ?? null,
                $record
            ) + ['logged' => $record];
        } catch (ContextOverflow $error) {
            throw new InvalidArgumentException(self::overflow($error->data));
        }
    }

    public function doc(array $args): ?array
    {
        $doc = $this->context()->doc($args['doc_id'] ?? null, $args['project_id'] ?? null, $args['title'] ?? null, $args['revision'] ?? null);
        if ($doc === null) {
            return null;
        }
        $body = $doc['body'];
        $bytes = strlen($body);
        $offset = $args['body_offset'] ?? 0;
        if ($offset > $bytes) {
            throw new InvalidArgumentException("body_offset is past the end of the doc, which has $bytes bytes.");
        }
        // Step back to the start of a character, as mb_strcut does.
        while ($offset > 0 && $offset < $bytes && (ord($body[$offset]) & 0xC0) === 0x80) {
            $offset--;
        }
        $doc['body'] = mb_strcut($body, $offset, self::BODY_BYTES, 'UTF-8');
        $next = $offset + strlen($doc['body']);

        return $doc + ['body_bytes' => $bytes, 'next_body_offset' => $next < $bytes ? $next : null];
    }

    public function list(array $args): array
    {
        return $this->context()->listDocs($args['project_id'], $args['query'] ?? null, ...self::page($args));
    }

    public function history(array $args): array
    {
        [$limit, $offset] = self::page($args);
        $rows = $this->context()->history($args['doc_id'], $limit + 1, $offset);

        return [
            'revisions' => array_map(static fn (array $row): array => [
                'revision' => (int) $row['number'],
                'author' => $row['username'],
                'created_at' => (int) $row['created_at'],
                'hash' => $row['hash'],
            ], array_slice($rows, 0, $limit)),
            'next_offset' => count($rows) > $limit ? $offset + $limit : null,
        ];
    }

    public function export(array $args): array
    {
        return $this->context()->exportPage($args['project_id'], ...[...self::page($args), self::EXPORT_BYTES]);
    }

    public function deliveries(array $args): array
    {
        $page = $this->context()->deliveries(
            $args['project_id'],
            $args['task_id'] ?? null,
            $args['user_id'] ?? null,
            $args['since'] ?? null,
            $args['until'] ?? null,
            $args['limit'] ?? null,
            $args['offset'] ?? null
        );
        $next = ($args['offset'] ?? 0) + count($page['deliveries']);

        return $page + ['next_offset' => $page['deliveries'] !== [] && $next < $page['total'] ? $next : null];
    }

    private function context(): PrimerApiModel
    {
        return new PrimerApiModel($this->container);
    }

    /** @return array{int, int} limit and offset */
    private static function page(array $args): array
    {
        $limit = ($args['limit'] ?? 0) ?: self::LIMIT;
        if ($limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('limit must be at most '.self::MAX_LIMIT.' for this action.');
        }

        return [max(1, $limit), max(0, $args['offset'] ?? 0)];
    }

    /** McpServer passes a handler's message on, but not the structured data that JSON-RPC callers get. */
    private static function overflow(array $data): string
    {
        $docs = $data['docs'];
        usort($docs, static fn (array $a, array $b): int => $b['tokens'] <=> $a['tokens']);
        $largest = array_map(static fn (array $doc): string => (is_int($doc['id']) ? '#' : '').$doc['id'].' '.$doc['title'],
            array_slice($docs, 0, self::OVERFLOW_DOCS));

        return "context_overflow: the required context needs {$data['needed']} tokens, and a budget of {$data['budget']} leaves {$data['usable']}. Raise budget."
            .($largest === [] ? '' : ' Largest required docs: '.implode(', ', $largest).'.');
    }
}
