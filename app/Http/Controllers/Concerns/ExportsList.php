<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Erp\Audit;
use App\Domain\Erp\Spreadsheet;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * "Unduh Excel" on a list page: the same rows the page shows, with its filters, every page at once.
 */
trait ExportsList
{
    protected function wantsExport(Request $request): bool
    {
        return $request->query('format') === 'xlsx';
    }

    /**
     * @param  list<string>  $headers  Columns ending in "(Rp)" are written as numbers.
     * @param  iterable<array<int, mixed>>  $rows
     */
    protected function exportList(Request $request, string $name, array $headers, iterable $rows): BinaryFileResponse
    {
        app(Audit::class)->record($request->user()->id, 'list.export', $name, after: array_filter($request->except('format')));

        return response()->download(app(Spreadsheet::class)->report($headers, $rows), $name.'-'.now('Asia/Pontianak')->format('Y-m-d').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    protected function exportDate(?string $value): ?string
    {
        return $value ? CarbonImmutable::parse($value)->format('d/m/Y') : null;
    }
}
