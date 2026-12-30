<?php

namespace App\Domain\Erp;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OdooManualImports
{
    public function __construct(
        private OdooHistory $history,
        private Documents $documents,
        private Purchasing $purchasing,
        private Ledger $ledger,
        private Audit $audit,
    ) {}

    public function classifyContact(int $recordId, string $role, int $actor): int
    {
        return DB::transaction(function () use ($recordId, $role, $actor): int {
            $record = DB::table('odoo_history_records')->where(['id' => $recordId, 'dataset' => 'contact.contacts',
                'source_status' => 'belum_ada_transaksi'])->lockForUpdate()->first();
            abort_unless($record, 404);
            abort_if($record->customer_id !== null || $record->vendor_id !== null, 409, 'Kontak ini sudah diklasifikasi.');
            $table = $role === 'customer' ? 'customers' : 'vendors';
            $ids = DB::table($table)->where('name', $record->name)->pluck('id');
            if ($ids->count() > 1) {
                throw ValidationException::withMessages(['role' => 'Ada beberapa '.($role === 'customer' ? 'pelanggan' : 'vendor')
                    .' dengan nama ini. Cocokkan data ganda terlebih dahulu.']);
            }
            $fields = $this->history->decode(DB::table('import_rows')->where('id', $record->import_row_id)->value('encrypted_payload'));
            $email = trim($fields['Email'] ?? '');
            $phone = trim($fields['Telepon'] ?? '');
            if ($email !== '' && (mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
                throw ValidationException::withMessages(['role' => 'Email kontak tidak valid.']);
            }
            if (mb_strlen($phone) > 40) {
                throw ValidationException::withMessages(['role' => 'Telepon kontak terlalu panjang.']);
            }
            $id = $ids->count() === 1 ? (int) $ids->first() : $this->documents->create($table, [
                'name' => $record->name, 'email' => $email !== '' ? mb_strtolower($email) : null,
                'phone' => preg_replace('/[^0-9+]/', '', $phone) ?: null,
            ]);
            DB::table('odoo_history_records')->where('id', $recordId)->update([
                $role === 'customer' ? 'customer_id' : 'vendor_id' => $id,
                'source_status' => $role === 'customer' ? 'pelanggan' : 'pemasok',
            ]);
            $this->audit->record($actor, 'import.contact_classified', 'imported_records', $recordId,
                after: ['role' => $role, 'target_id' => $id]);

            return $id;
        }, 5);
    }

    /**
     * Put every imported old purchase order on the Biaya Operasional page as finished history: same number, date, vendor,
     * buyer and total, without item lines. It never moves stock or books journals, because the imported stock and opening
     * balance already include these purchases. Returns how many were added.
     */
    public function recordLegacyPurchases(int $actor): int
    {
        $added = 0;
        foreach ($this->history->records('purchase.legacy')->orderBy('imported.recorded_at')->orderBy('imported.id')->pluck('imported.id') as $recordId) {
            $added += DB::transaction(function () use ($recordId, $actor): int {
                $record = DB::table('odoo_history_records')->where('id', $recordId)->lockForUpdate()->first();
                $fields = $this->history->decode(DB::table('import_rows')->where('id', $record->import_row_id)->value('encrypted_payload'));
                [$buyer, $buyerName] = $this->legacyBuyer(trim($fields['Pembeli'] ?? ''));
                $existing = DB::table('purchase_orders')->where('number', $record->reference)->first();
                if ($existing || DB::table('audit_logs')->where(['action' => 'import.purchase_activated', 'entity_type' => 'imported_records', 'entity_id' => $recordId])->exists()) {
                    return 0;
                }
                $vendor = $this->legacyVendor(trim($fields['Kode Pemasok'] ?? ''), trim($fields['Pemasok'] ?? $record->name));
                $total = BigDecimal::of($fields['Total'])->toInt();
                $orderId = $this->documents->create('purchase_orders', [
                    'number' => $record->reference, 'vendor_id' => $vendor, 'warehouse_id' => DB::table('warehouses')->orderBy('id')->value('id'),
                    'actor_id' => $actor, 'buyer_id' => $buyer, 'buyer_name' => $buyerName, 'order_date' => substr($record->recorded_at, 0, 10),
                    'notes' => null, 'status' => 'received', 'total' => $total, 'is_history' => true,
                ]);
                if (preg_match('/^P(\d+)$/', $record->reference, $match) === 1) {
                    DB::table('document_sequences')->insertOrIgnore(['scope' => 'P', 'value' => 0]);
                    DB::table('document_sequences')->where('scope', 'P')->where('value', '<', (int) $match[1])->update(['value' => (int) $match[1]]);
                }
                $this->audit->record($actor, 'import.purchase_activated', 'imported_records', $recordId,
                    after: ['purchase_order_id' => $orderId, 'reference' => $record->reference, 'total' => $total, 'history_only' => true]);

                return 1;
            }, 5);
        }

        $this->fillLegacyBuyers();

        return $added;
    }

    /**
     * Whether some old vendor bills from the imported file are not on the Tagihan page yet.
     */
    public function hasPendingLegacyBills(): bool
    {
        return $this->history->records('account.move')->where('imported.reference', 'like', 'BILL/%')->count()
            > DB::table('audit_logs')->where(['action' => 'import.bill_activated', 'entity_type' => 'imported_records'])->count();
    }

    /**
     * Put the old system's vendor bills (file 4_tagihan-pembelian) on the Tagihan page as ordinary bills with their own
     * number, vendor, dates, and total. The paid part is taken from the file. They add no journal entry, because the opening
     * balance already holds them. A bill deleted afterwards stays deleted on a later import.
     */
    public function recordLegacyBills(int $actor): int
    {
        $added = 0;
        $records = $this->history->records('account.move')->where('imported.reference', 'like', 'BILL/%')
            ->orderBy('imported.recorded_at')->orderBy('imported.id')->pluck('imported.id');
        foreach ($records as $recordId) {
            $added += DB::transaction(function () use ($recordId, $actor): int {
                $record = DB::table('odoo_history_records')->where('id', $recordId)->lockForUpdate()->first();
                if (DB::table('audit_logs')->where(['action' => 'import.bill_activated', 'entity_type' => 'imported_records', 'entity_id' => $recordId])->exists()) {
                    return 0;
                }
                $existing = DB::table('supplier_bills')->where('number', $record->reference)->value('id');
                if ($existing === null) {
                    $fields = $this->history->decode(DB::table('import_rows')->where('id', $record->import_row_id)->value('encrypted_payload'));
                    $rupiah = fn (?string $value): int => filled($value)
                        ? BigDecimal::of($value)->abs()->toScale(0, RoundingMode::HalfUp)->toInt() : 0;
                    $total = $rupiah($fields['Total dalam Mata Uang yang Ditanda-Tangani'] ?? null);
                    $unpaid = min($total, $rupiah($fields['Jumlah Belum Bayar Ditandatangani'] ?? null));
                    $issued = substr((string) $record->recorded_at, 0, 10);
                    $vendor = $this->legacyVendor('', trim($record->name));
                    $existing = $this->documents->create('supplier_bills', [
                        'number' => $record->reference, 'vendor_reference' => $record->reference, 'purchase_order_id' => null,
                        'vendor_id' => $vendor, 'actor_id' => $actor, 'issue_date' => $issued,
                        'due_date' => $record->due_on && $record->due_on >= $issued ? $record->due_on : $issued,
                        'status' => 'posted', 'total' => $total, 'paid_amount' => $total - $unpaid, 'credited_amount' => 0,
                        'paid_on' => $unpaid === 0 ? $issued : null,
                        'odoo_import_row_id' => $record->import_row_id,
                    ]);
                }
                $this->audit->record($actor, 'import.bill_activated', 'imported_records', $recordId,
                    after: ['supplier_bill_id' => $existing, 'reference' => $record->reference, 'history_only' => true]);

                return 1;
            }, 5);
        }

        return $added;
    }

    /**
     * Whether some unpaid customer invoices from the previous system are not on the Invoice page yet.
     */
    public function hasPendingLegacyInvoices(): bool
    {
        return $this->legacyInvoiceRecords()->whereNotExists(fn ($query) => $query->from('audit_logs')
            ->where(['audit_logs.action' => 'import.invoice_activated', 'audit_logs.entity_type' => 'imported_records'])
            ->whereColumn('audit_logs.entity_id', 'imported.id'))->exists();
    }

    /**
     * Put the previous system's customer invoices that still had money owed (file 3_faktur-penjualan) on the Invoice
     * page as ordinary posted invoices with their own number, customer, dates, and total; the part already paid there
     * is kept as paid. They add no journal entry and need no order, because the opening balance already holds the
     * receivable. Payments are then recorded on them as on any invoice. Runs once per old invoice.
     */
    public function recordLegacyInvoices(int $actor): int
    {
        $added = 0;
        foreach ($this->legacyInvoiceRecords()->orderBy('imported.recorded_at')->orderBy('imported.id')->pluck('imported.id') as $recordId) {
            $added += DB::transaction(function () use ($recordId, $actor): int {
                $record = DB::table('odoo_history_records')->where('id', $recordId)->lockForUpdate()->first();
                if (DB::table('audit_logs')->where(['action' => 'import.invoice_activated', 'entity_type' => 'imported_records', 'entity_id' => $recordId])->exists()) {
                    return 0;
                }
                $fields = $this->history->decode(DB::table('import_rows')->where('id', $record->import_row_id)->value('encrypted_payload'));
                $rupiah = fn (?string $value): int => filled($value) ? BigDecimal::of($value)->abs()->toScale(0, RoundingMode::HalfUp)->toInt() : 0;
                $total = $rupiah($fields[OdooHistory::MOVE_AMOUNTS['total']] ?? null);
                $unpaid = min($total, $rupiah($fields[OdooHistory::MOVE_AMOUNTS['outstanding']] ?? null));
                $existing = DB::table('invoices')->where('number', $record->reference)->value('id');
                if ($existing === null && $unpaid > 0) {
                    $issued = substr((string) $record->recorded_at, 0, 10);
                    $paid = $total - $unpaid;
                    $existing = $this->documents->create('invoices', [
                        'number' => $record->reference, 'sales_order_id' => null, 'customer_id' => $this->history->customerForName($record->name),
                        'actor_id' => $actor, 'issue_date' => $issued,
                        'due_date' => $record->due_on && $record->due_on >= $issued ? $record->due_on : $issued,
                        'description' => 'Invoice dari sistem lama', 'status' => 'posted', 'total' => $total,
                        'paid_amount' => $paid, 'opening_paid' => $paid, 'credited_amount' => 0, 'posted_at' => now(),
                        'odoo_import_row_id' => $record->import_row_id,
                    ]);
                    DB::table('invoice_items')->insert(['invoice_id' => $existing, 'description' => 'Tagihan '.$record->reference.' dari sistem lama',
                        'quantity' => 1, 'unit_price' => $total, 'discount' => 0, 'total' => $total]);
                }
                $this->audit->record($actor, 'import.invoice_activated', 'imported_records', $recordId,
                    after: ['invoice_id' => $existing, 'reference' => $record->reference, 'total' => $total, 'unpaid' => $unpaid]);

                return $existing !== null && $unpaid > 0 ? 1 : 0;
            }, 5);
        }

        return $added;
    }

    /** Old customer invoices (INV/...) in the imported file that were not reversed. */
    private function legacyInvoiceRecords(): Builder
    {
        return $this->history->records('account.move')->where('imported.reference', 'like', 'INV/%')
            ->where(fn ($query) => $query->whereNull('imported.source_status')->orWhereNotIn('imported.source_status', ['Reversed', 'Dibalik', 'Batal', 'Cancelled']));
    }

    /**
     * Give old purchase orders that still lack a buyer the buyer named in the imported file, so the list and the detail
     * page agree with the file. Returns how many were filled.
     */
    public function fillLegacyBuyers(): int
    {
        $filled = 0;
        $missing = DB::table('purchase_orders')->where('is_history', true)->whereNull('buyer_id')->whereNull('buyer_name')->pluck('id', 'number');
        if ($missing->isEmpty()) {
            return 0;
        }
        foreach (DB::table('odoo_history_records')->where('dataset', 'purchase.legacy')->whereIn('reference', $missing->keys())
            ->orderByDesc('id')->get(['reference', 'import_row_id'])->unique('reference') as $record) {
            $payload = DB::table('import_rows')->where('id', $record->import_row_id)->value('encrypted_payload');
            if ($payload === null) {
                continue;
            }
            [$buyer, $buyerName] = $this->legacyBuyer(trim($this->history->decode($payload)['Pembeli'] ?? ''));
            if ($buyer !== null || $buyerName !== null) {
                $filled += DB::table('purchase_orders')->where('id', $missing[$record->reference])->whereNull('buyer_id')->whereNull('buyer_name')
                    ->update(['buyer_id' => $buyer, 'buyer_name' => $buyerName, 'updated_at' => now()]);
            }
        }

        return $filled;
    }

    /**
     * Match the buyer to a system user by full name, or by first name when exactly one user has it; otherwise keep the name.
     *
     * @return array{0: ?int, 1: ?string}
     */
    private function legacyBuyer(string $name): array
    {
        if ($name === '') {
            return [null, null];
        }
        $users = DB::table('users')->get(['id', 'name']);
        $exact = $users->first(fn (object $user): bool => mb_strtolower(trim($user->name)) === mb_strtolower($name));
        if ($exact) {
            return [(int) $exact->id, null];
        }
        $first = fn (string $value): string => mb_strtolower(strtok(trim($value), ' ') ?: '');
        $byFirstName = $users->filter(fn (object $user): bool => $first($user->name) === $first($name));

        return $byFirstName->count() === 1 ? [(int) $byFirstName->first()->id, null] : [null, mb_substr($name, 0, 120)];
    }

    private function legacyVendor(string $code, string $name): int
    {
        $linked = $code === '' ? null : DB::table('odoo_history_records')->where(['dataset' => 'vendor.contacts', 'reference' => $code])->value('vendor_id');
        if ($linked !== null) {
            return (int) $linked;
        }
        $existing = DB::table('vendors')->whereRaw('lower(name) = ?', [mb_strtolower($name)])->orderBy('id')->value('id');

        return $existing !== null ? (int) $existing : $this->documents->create('vendors', ['name' => $name]);
    }

    public function activatePurchase(int $recordId, array $data, int $actor): int
    {
        return DB::transaction(function () use ($recordId, $data, $actor): int {
            $record = DB::table('odoo_history_records')->where(['id' => $recordId, 'dataset' => 'purchase.legacy'])
                ->lockForUpdate()->first();
            abort_unless($record, 404);
            if (DB::table('audit_logs')->where(['action' => 'import.purchase_activated',
                'entity_type' => 'imported_records', 'entity_id' => $recordId])->exists()) {
                throw ValidationException::withMessages(['items' => 'PO lama ini sudah diaktifkan.']);
            }
            $payload = DB::table('import_rows')->where('id', $record->import_row_id)->value('encrypted_payload');
            $fields = $this->history->decode($payload);
            $expected = BigDecimal::of($fields['Total'])->toInt();
            $total = array_sum(array_column($this->documents->lines($data['items']), 'total'));
            if ($total !== $expected) {
                throw ValidationException::withMessages(['items' => 'Total item Rp'.number_format($total, 0, ',', '.')
                    .' harus sama dengan total PO lama Rp'.number_format($expected, 0, ',', '.').'.']);
            }
            if ($data['order_date'] !== substr($record->recorded_at, 0, 10)) {
                throw ValidationException::withMessages(['order_date' => 'Tanggal PO harus sama dengan tanggal PO lama.']);
            }
            $linkedVendor = DB::table('odoo_history_records')->where(['dataset' => 'vendor.contacts',
                'reference' => $fields['Kode Pemasok']])->value('vendor_id');
            if ($linkedVendor !== null && (int) $data['vendor_id'] !== (int) $linkedVendor) {
                throw ValidationException::withMessages(['vendor_id' => 'Vendor harus sesuai dengan Kode Pemasok pada file sumber.']);
            }
            $data['notes'] = trim(($data['notes'] ?? '')."\nAsal PO lama: {$record->reference}");
            if (mb_strlen($data['notes']) > 4000) {
                throw ValidationException::withMessages(['notes' => 'Catatan PO terlalu panjang.']);
            }
            $orderId = $this->purchasing->createOrder($data, $actor);
            $this->purchasing->order($orderId, $actor);
            $this->audit->record($actor, 'import.purchase_activated', 'imported_records', $recordId,
                after: ['purchase_order_id' => $orderId, 'reference' => $record->reference, 'total' => $total]);

            return $orderId;
        }, 5);
    }

    public function activateOpening(int $recordId, int $actor): bool
    {
        return DB::transaction(function () use ($recordId, $actor): bool {
            $record = DB::table('odoo_history_records')->where(['id' => $recordId, 'dataset' => 'opening.proposal'])
                ->lockForUpdate()->first();
            abort_unless($record, 404);
            if (DB::table('journal_entries')->where(['source_type' => 'odoo_history_records',
                'source_id' => $recordId, 'event' => 'opening_proposal'])->exists()) {
                return false;
            }
            $date = $record->reference;
            $fields = $this->history->decode(DB::table('import_rows')->where('id', $record->import_row_id)->value('encrypted_payload'));
            if (Ledger::period($date)->locked) {
                throw ValidationException::withMessages(['opening' => 'Periode tanggal saldo awal sudah dikunci.']);
            }
            if (DB::table('journal_entries')->where('entry_date', '<=', $date)
                ->where(fn ($query) => $query->where('source_type', '!=', 'odoo_history_records')
                    ->orWhere('event', '!=', 'opening_import'))->exists()) {
                throw ValidationException::withMessages(['opening' => 'Sudah ada jurnal selain saldo awal stok pada atau sebelum tanggal ini. Rekonsiliasi jurnal sebelum memposting saldo awal.']);
            }
            $inventory = $this->balance('inventory', $date);
            $expectedInventory = (int) $fields['Persediaan'];
            if ($inventory !== $expectedInventory) {
                throw ValidationException::withMessages(['opening' => 'Nilai persediaan aktif Rp'.number_format($inventory, 0, ',', '.')
                    .' belum sama dengan usulan Rp'.number_format($expectedInventory, 0, ',', '.')
                    .'. Validasi dan aktifkan seluruh stok produk terlebih dahulu.']);
            }
            if ((int) $fields['Kas & Bank'] !== 0) {
                throw ValidationException::withMessages(['opening' => 'Saldo Kas & Bank belum dipisahkan per rekening. Isi rekening kas/bank sebelum memposting.']);
            }
            foreach (['ar', 'ap', 'fixed_assets', 'other_liabilities'] as $code) {
                if ($this->balance($code, $date) !== 0) {
                    throw ValidationException::withMessages(['opening' => 'Akun '.$code.' sudah memiliki saldo. Rekonsiliasi sebelum memposting usulan saldo awal.']);
                }
            }
            foreach ([['fixed_assets', 'Aset tetap', 'asset'], ['other_liabilities', 'Pasiva lain-lain', 'liability']] as [$code, $name, $type]) {
                DB::table('accounts')->insertOrIgnore(['code' => $code, 'name' => $name, 'type' => $type,
                    'created_at' => now(), 'updated_at' => now()]);
            }
            $lines = [
                [$this->ledger->account('ar'), (int) $fields['Piutang usaha']],
                [$this->ledger->account('fixed_assets'), (int) $fields['Aset tetap']],
                [$this->ledger->account('ap'), -(int) $fields['Utang usaha']],
                [$this->ledger->account('other_liabilities'), -(int) $fields['Pasiva lain-lain']],
            ];
            $offset = -array_sum(array_column($lines, 1));
            $lines[] = [$this->ledger->account('opening_balance'), $offset];
            $this->ledger->post('odoo_history_records', $recordId, 'opening_proposal', $date, $actor, $lines);
            $this->audit->record($actor, 'import.opening_activated', 'imported_records', $recordId,
                after: ['inventory' => $inventory, 'equity_adjustment' => $offset]);

            return true;
        }, 5);
    }

    private function balance(string $code, string $date): int
    {
        return (int) DB::table('journal_lines as line')->join('journal_entries as entry', 'entry.id', '=', 'line.journal_entry_id')
            ->join('accounts as account', 'account.id', '=', 'line.account_id')
            ->where('account.code', $code)->where('entry.entry_date', '<=', $date)
            ->selectRaw('COALESCE(SUM(line.debit - line.credit), 0) as balance')->value('balance');
    }
}
