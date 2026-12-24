<?php

/**
 * Collects a bounded, sanitized diagnostics snapshot for the edit route and offline CLI.
 */
declare(strict_types=1);

namespace Chim\Lib;

final class ServerLogExport
{
    /** Read the journal once, then route each accepted event to its named file. */
    public static function collect(string $id = '', ?string $journalDirectory = null, ?string $runtimeDirectory = null): array
    {
        $journal = ServerLogReader::parseQuery(['source' => 'server', 'id' => $id]);
        $files = [];
        $sources = [];
        $from = null;
        $to = null;
        $journalPage = self::read($journal, $journalDirectory);
        $partition = [];
        foreach ($journalPage['items'] as $row) {
            $event = $row['event'];
            if (!isset(DiagnosticEvents::MESSAGES[$event])) {
                continue;
            }
            [$row['component'], $row['reason']] = explode('.', $event, 2);
            $row['message'] = DiagnosticEvents::MESSAGES[$event];
            $partition[ServerLogReader::journalView($row)][] = $row;
        }

        foreach (ServerLogReader::discover() as $source) {
            ['id' => $view, 'filename' => $filename] = $source;
            if ($view === 'application' || $view === 'server') {
                continue;
            }
            if (isset(RuntimeLogRecord::FILES[$view])) {
                if ($id !== '') {
                    $sources[$filename] = ['count' => 0, 'unavailable' => 'not_applicable', 'truncated' => false];
                    continue;
                }
                $page = self::read(ServerLogReader::parseQuery(['source' => $view]), $runtimeDirectory);
                // The support export stays summary-only: runtime message bodies are shown on the page, not shared.
                foreach ($page['items'] as &$runtimeRow) {
                    $runtimeRow['message'] = 'Runtime entry; the message is omitted from the support export.';
                    unset($runtimeRow['detail']);
                }
                unset($runtimeRow);
            } else {
                $page = $journalPage;
                $page['items'] = $partition[$view] ?? [];
            }
            $lines = [];
            foreach (array_reverse($page['items']) as $row) {
                $timestamp = $row['timestamp'];
                $from = $from === null || $timestamp < $from ? $timestamp : $from;
                $to = $to === null || $timestamp > $to ? $timestamp : $to;
                $lines[] = json_encode($row, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            }
            $sources[$filename] = [
                'count' => count($lines),
                'unavailable' => $page['unavailable'],
                'truncated' => $page['next_cursor'] !== null,
            ];
            if ($page['unavailable'] === null) {
                $files[$filename] = $lines === [] ? '' : implode("\n", $lines) . "\n";
            }
        }

        return ['manifest' => [
            'schema_version' => 1,
            'build' => ServerBuild::version(),
            'from_utc' => $from,
            'to_utc' => $to,
            'sources' => $sources,
        ], 'files' => (object) $files];
    }

    /** A failed source does not prevent the other fixed sources from being collected. */
    private static function read(array $filters, ?string $directory): array
    {
        try {
            $page = ServerLogReader::page($directory ?? ServerLogReader::defaultDirectory($filters['source']), $filters);
            return $page + ['unavailable' => null];
        } catch (ServerLogFailure $failure) {
            return ['items' => [], 'next_cursor' => null, 'unavailable' => $failure->reason()];
        }
    }
}
