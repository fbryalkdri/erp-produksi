<?php

namespace App\Http\Controllers;

use App\Domain\Erp\Audit;
use App\Domain\Erp\Documents;
use App\Domain\Erp\OdooExport;
use App\Domain\Erp\OdooHistory;
use App\Domain\Erp\OdooManualImports;
use App\Domain\Erp\OdooWorkbook;
use App\Domain\Erp\ProductCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

class OdooUploadController extends Controller
{
    /** How many old purchase orders the last import added to Biaya Operasional. */
    private int $legacyPurchases = 0;

    private int $legacyBills = 0;

    public function previewWorkbook(Request $request, OdooWorkbook $workbook): RedirectResponse
    {
        Gate::authorize('odoo.upload');
        Gate::authorize('finance.view_cost');
        $request->validate(['workbook' => ['required', 'file', 'extensions:xlsx', 'max:20480']]);
        $file = $request->file('workbook');
        $preview = $workbook->inspect($file->getRealPath());
        if ($preview['errors'] !== []) {
            throw ValidationException::withMessages(['workbook' => implode(' ', array_slice($preview['errors'], 0, 8))]);
        }
        $previous = $request->session()->get('odoo_workbook_preview');
        if ($previous && isset($previous['path'])) {
            Storage::disk('local')->delete($previous['path']);
        }
        $path = $file->storeAs('odoo-preview', Str::random(40).'.xlsx', 'local');
        $request->session()->put('odoo_workbook_preview', [
            'path' => $path, 'checksum' => hash_file('sha256', $file->getRealPath()),
            'actor' => $request->user()->id, 'created' => now()->timestamp,
        ]);

        return redirect()->route('odoo-import.workbook.preview');
    }

    public function showWorkbookPreview(Request $request, OdooWorkbook $workbook): View|RedirectResponse
    {
        Gate::authorize('odoo.upload');
        Gate::authorize('finance.view_cost');
        $path = $this->previewPath($request);
        if ($path === null) {
            return redirect()->route('odoo-import.index')->withErrors(['workbook' => 'Pratinjau sudah kedaluwarsa. Unggah ulang workbook.']);
        }

        return view('erp.odoo-workbook-preview', ['preview' => $workbook->inspect($path)]);
    }

    public function confirmWorkbook(Request $request, OdooWorkbook $workbook): RedirectResponse
    {
        Gate::authorize('odoo.upload');
        Gate::authorize('finance.view_cost');
        $request->validate(['reviewed' => ['accepted']]);
        $path = $this->previewPath($request);
        if ($path === null) {
            throw ValidationException::withMessages(['workbook' => 'Pratinjau sudah kedaluwarsa. Unggah ulang workbook.']);
        }
        if (! Schema::hasColumn('odoo_history_records', 'vendor_id')) {
            throw ValidationException::withMessages(['workbook' => 'Migrasi database vendor_id belum dijalankan.']);
        }
        try {
            $result = $workbook->publish($path, $request->user()->id);
        } catch (RuntimeException $error) {
            throw ValidationException::withMessages(['workbook' => $error->getMessage()]);
        }
        Storage::disk('local')->delete($request->session()->get('odoo_workbook_preview.path'));
        $request->session()->forget('odoo_workbook_preview');
        $this->synchronizeCatalog($request->user()->id);

        return redirect()->route('odoo-import.index')->with('status',
            'Workbook '.count($result['counts']).' sheet diimpor; '.$result['new'].' catatan baru, '.$result['updated'].' diperbarui. Tagihan historis menunggu rekonsiliasi bank.');
    }

    private function previewPath(Request $request): ?string
    {
        $preview = $request->session()->get('odoo_workbook_preview');
        if (! is_array($preview) || ($preview['actor'] ?? null) !== $request->user()->id
            || now()->timestamp - ($preview['created'] ?? 0) > 3600
            || ! preg_match('~^odoo-preview/[A-Za-z0-9]+\.xlsx$~D', $preview['path'] ?? '')) {
            return null;
        }
        $path = Storage::disk('local')->path($preview['path']);

        return is_file($path) && hash_file('sha256', $path) === ($preview['checksum'] ?? null) ? $path : null;
    }

    public function index(OdooHistory $history): View
    {
        Gate::authorize('odoo.upload');

        $purchases = $history->records('purchase.legacy')->join('import_rows as source', 'source.id', '=', 'imported.import_row_id')
            ->orderByDesc('imported.recorded_at')->get(['imported.id', 'imported.reference', 'imported.name', 'imported.recorded_at', 'source.encrypted_payload'])
            ->map(function ($record) use ($history): object {
                $fields = $history->decode($record->encrypted_payload);
                $record->total = (int) ($fields['Total'] ?? 0);
                $record->activated = DB::table('audit_logs')->where(['action' => 'import.purchase_activated',
                    'entity_type' => 'imported_records', 'entity_id' => $record->id])->exists();

                return $record;
            });
        $unassigned = Schema::hasColumn('odoo_history_records', 'vendor_id')
            ? $history->records('contact.contacts')->where('imported.source_status', 'belum_ada_transaksi')
                ->whereNull('imported.customer_id')->whereNull('imported.vendor_id')
                ->orderBy('imported.name')->get(['imported.id', 'imported.reference', 'imported.name'])
            : collect();
        $financeAccess = Gate::check(['finance.view_ledger', 'finance.view_cost']);
        $excluded = $financeAccess ? $history->records('invoice.excluded')->join('import_rows as source', 'source.id', '=', 'imported.import_row_id')
            ->orderBy('imported.reference')->get(['imported.reference', 'imported.name', 'imported.source_status', 'source.encrypted_payload'])
            ->map(function ($record) use ($history): object {
                $fields = $history->decode($record->encrypted_payload);
                $record->total = (int) ($fields['Total'] ?? 0);
                $record->reason = $fields['Alasan'] ?? null;

                return $record;
            }) : collect();
        $opening = $financeAccess ? $history->records('opening.proposal')->join('import_rows as source', 'source.id', '=', 'imported.import_row_id')
            ->latest('imported.id')->first(['imported.id', 'imported.reference', 'source.encrypted_payload'])
            : null;
        if ($opening !== null) {
            $opening->values = $history->decode($opening->encrypted_payload);
            $opening->activated = DB::table('journal_entries')->where(['source_type' => 'odoo_history_records',
                'source_id' => $opening->id, 'event' => 'opening_proposal'])->exists();
        }

        return view('erp.odoo-upload', [
            'batches' => DB::table('import_batches')->where('source', 'odoo')->latest('id')->limit(20)
                ->get(['id', 'dataset', 'row_count', 'status', 'created_at']),
            'legacyPurchases' => $purchases,
            'hasPurchaseDetails' => DB::table('import_batches')->where('dataset', 'migration.purchase_order_detail')->where('status', 'published')->exists(),
            'unassignedContacts' => $unassigned,
            'excludedInvoices' => $excluded, 'openingProposal' => $opening,
        ]);
    }

    public function store(Request $request, OdooExport $export, OdooHistory $history, Audit $audit): RedirectResponse
    {
        Gate::authorize('odoo.upload');
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:10'],
            'files.*' => ['required', 'file', 'extensions:xlsx', 'max:20480'],
        ]);

        $uploads = $request->file('files');
        $inspections = [];
        $hasVendorFile = false;
        $hasPurchaseFile = false;
        $hasBillFile = false;
        $hasOpeningFile = false;
        $hasExcludedFile = false;
        foreach ($uploads as $index => $file) {
            try {
                $inspection = $export->inspect($file->getRealPath(), false);
                if ($inspection['errors'] !== [] || $inspection['rows'] === 0) {
                    throw new RuntimeException($inspection['errors'] === [] ? 'Tidak ada baris data.' : implode(' ', $inspection['errors']));
                }
                if (in_array($inspection['dataset'], ['account.move', 'account.journal', 'invoice.excluded', 'opening.proposal'], true)
                    && ! Gate::check(['finance.view_ledger', 'finance.view_cost'])) {
                    throw new RuntimeException('Impor data keuangan memerlukan akses jurnal dan harga modal.');
                }
                $hasVendorFile = $hasVendorFile || $inspection['dataset'] === 'vendor.contacts';
                $hasPurchaseFile = $hasPurchaseFile || $inspection['dataset'] === 'purchase.legacy';
                $hasBillFile = $hasBillFile || $inspection['dataset'] === 'account.move';
                $hasOpeningFile = $hasOpeningFile || $inspection['dataset'] === 'opening.proposal';
                $hasExcludedFile = $hasExcludedFile || $inspection['dataset'] === 'invoice.excluded';
                $inspections[] = $file;
            } catch (RuntimeException $error) {
                throw ValidationException::withMessages(['files.'.$index => $file->getClientOriginalName().': '.$error->getMessage()]);
            }
        }
        if (! Schema::hasColumn('odoo_history_records', 'vendor_id')) {
            throw ValidationException::withMessages([
                'files' => 'Impor data memerlukan pembaruan database. Jalankan migrasi 2026_12_14_082952_add_vendor_to_odoo_history_records.php lewat Cron Jobs sebelum mengunggah lagi.',
            ]);
        }

        try {
            $result = DB::transaction(function () use ($inspections, $export, $history, $audit, $request): array {
                $batches = [];
                foreach ($inspections as $file) {
                    $staged = $export->inspect($file->getRealPath(), true);
                    $batches[$staged['batch']] = $staged['date1904'];
                }
                $result = $history->publish($batches);
                $audit->record($request->user()->id, 'import.uploaded', 'import_batches', null,
                    after: ['files' => count($inspections), 'rows' => $result['rows'], 'new' => $result['new'],
                        'updated' => $result['updated'], 'same' => $result['same'], 'kept' => $result['kept']]);

                return $result;
            }, 5);
        } catch (RuntimeException $error) {
            throw ValidationException::withMessages(['files' => $error->getMessage()]);
        }
        $this->synchronizeCatalog($request->user()->id);

        $summary = [$result['new'].' baris baru', $result['updated'].' diperbarui'];
        if ($result['same'] > 0) {
            $summary[] = $result['same'].' sama dengan data tersimpan';
        }
        if ($result['kept'] > 0) {
            $summary[] = $result['kept'].' tidak ditimpa karena sudah dikoreksi atau dipakai di ERP';
        }
        $summary[] = $result['customers'].' customer baru';
        if ($hasVendorFile) {
            $summary[] = $result['vendors'].' vendor baru';
        }
        if ($result['unassigned'] > 0) {
            $summary[] = $result['unassigned'].' kontak menunggu klasifikasi';
        }
        if ($hasPurchaseFile) {
            $summary[] = $this->legacyPurchases.' PO lama masuk ke Biaya Operasional dengan tahap Selesai';
        }
        if ($hasBillFile && $this->legacyBills > 0) {
            $summary[] = $this->legacyBills.' tagihan lama masuk ke halaman Tagihan';
        }
        if ($hasExcludedFile) {
            $summary[] = 'faktur batal/nol tercatat sebagai pengecualian';
        }
        if ($hasOpeningFile) {
            $summary[] = 'saldo awal menunggu validasi stok dan jurnal';
        }

        return redirect()->route('odoo-import.index')->with('status',
            count($inspections).' file diproses: '.implode(', ', $summary).'.');
    }

    public function activateOpening(Request $request, int $id, OdooManualImports $manual): RedirectResponse
    {
        Gate::authorize('finance.post');
        Gate::authorize('odoo.upload');
        Gate::authorize('finance.view_ledger');
        Gate::authorize('finance.view_cost');
        $activated = $manual->activateOpening($id, $request->user()->id);

        return redirect()->route('odoo-import.index')->with('status',
            $activated ? 'Saldo awal diposting setelah nilai persediaan dan jurnal cocok.' : 'Saldo awal sudah pernah diposting.');
    }

    public function classifyContact(Request $request, int $id, OdooManualImports $manual): RedirectResponse
    {
        Gate::authorize('odoo.upload');
        $role = $request->validate(['role' => ['required', Rule::in(['customer', 'vendor'])]])['role'];
        $manual->classifyContact($id, $role, $request->user()->id);

        return redirect()->route('odoo-import.index')->with('status', 'Kontak dimasukkan ke data master setelah klasifikasi.');
    }

    /**
     * New imported products land in the catalog with usable stock right away, and old purchase orders appear on the
     * Biaya Operasional page as finished history; a failure never blocks the import itself.
     */
    private function synchronizeCatalog(int $actor): void
    {
        try {
            app(ProductCatalog::class)->synchronize(Documents::today(), $actor);
        } catch (Throwable $error) {
            Log::warning('sinkron katalog produk setelah impor gagal', ['pesan' => $error->getMessage()]);
        }
        try {
            $this->legacyPurchases = app(OdooManualImports::class)->recordLegacyPurchases($actor);
        } catch (Throwable $error) {
            Log::warning('mencatat PO lama ke biaya operasional gagal', ['pesan' => $error->getMessage()]);
        }
        try {
            $this->legacyBills = app(OdooManualImports::class)->recordLegacyBills($actor);
        } catch (Throwable $error) {
            Log::warning('mencatat tagihan lama ke halaman tagihan gagal', ['pesan' => $error->getMessage()]);
        }
        try {
            app(OdooManualImports::class)->recordLegacyInvoices($actor);
        } catch (Throwable $error) {
            Log::warning('mencatat invoice lama ke halaman invoice gagal', ['pesan' => $error->getMessage()]);
        }
    }
}
