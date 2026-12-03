<?php

namespace App\Reports;

use App\Models\User;

/**
 * A report as an Excel file: the export and the scheduled push write the same file.
 */
final class Excel
{
    /**
     * Write the report, as the user sees it, to the path. Returns the file name to offer.
     */
    public static function write(Report $report, User $user, ReportFilters $f, string $path): string
    {
        $columns = $report->columns($user);
        $result = $report->run($user, $f);
        $cell = fn (mixed $v, string $type) => $v === null ? null : match ($type) {
            'money', 'number', 'percent' => is_numeric($v) ? (float) $v : (string) $v,
            default => (string) $v,
        };
        $line = fn (array $row) => array_map(fn ($c) => $cell($row[$c['key']] ?? null, $c['type'] ?? 'text'), $columns);

        XlsxWriter::write($path, $report->code(), array_column($columns, 'label'), [
            ...array_map($line, $result['rows']),
            ...(isset($result['totals']) ? [$line($result['totals'])] : []),
            // notes (for example SAP could not be read) travel with the file
            ...array_map(fn ($n) => [$n], $result['notes'] ?? []),
        ]);

        return "{$report->code()} {$report->title()} {$f->period}.xlsx";
    }
}
