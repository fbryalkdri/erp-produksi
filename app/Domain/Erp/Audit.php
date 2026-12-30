<?php

namespace App\Domain\Erp;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

class Audit
{
    /** Filter groups on the audit page: label and the document types in each. Anything else is "Pengguna & sistem". */
    public const CATEGORIES = [
        'order' => ['Order & prospek', ['sales_orders', 'quotations', 'leads', 'customers', 'imported_records']],
        'stok' => ['Stok & produksi', ['products', 'stock_counts', 'work_orders', 'deliveries']],
        'pembayaran' => ['Pembayaran', ['payments', 'bank_statement_lines', 'bank_matches', 'bank_payment_matches', 'cash_transfers', 'supplier_credit_allocations', 'customer_refunds']],
        'invoice' => ['Invoice', ['invoices', 'credit_notes']],
        'biaya' => ['Biaya & tagihan', ['purchase_orders', 'goods_receipts', 'supplier_bills', 'expenses', 'vendors']],
        'sistem' => ['Pengguna & sistem', []],
    ];

    /** Tables with a document number, and the page that opens one. */
    private const DOCUMENTS = [
        'sales_orders' => 'sales-orders.show', 'quotations' => 'quotations.show', 'invoices' => 'invoices.show', 'payments' => 'payments.show',
        'purchase_orders' => 'purchase-orders.show', 'supplier_bills' => 'general-bills.show', 'deliveries' => 'deliveries.show', 'work_orders' => 'work-orders.show',
        'goods_receipts' => null, 'journal_entries' => null, 'expenses' => null,
    ];

    private const LABELS = [
        'number' => 'Nomor', 'status' => 'Status', 'stage' => 'Tahap', 'total' => 'Total', 'amount' => 'Jumlah', 'quantity' => 'Jumlah', 'units' => 'Jumlah',
        'unit_price' => 'Harga', 'price' => 'Harga', 'sale_price' => 'Harga jual', 'name' => 'Nama', 'customer_id' => 'Customer', 'vendor_id' => 'Vendor',
        'product_id' => 'Produk', 'account_id' => 'Akun', 'pic_id' => 'PIC', 'buyer_id' => 'Pembeli', 'assigned_to' => 'Dikerjakan oleh', 'notes' => 'Catatan',
        'note' => 'Catatan', 'address' => 'Alamat', 'phone' => 'Telepon', 'email' => 'Email', 'contact' => 'Kontak', 'reason' => 'Alasan',
        'description' => 'Keterangan', 'issue_date' => 'Tanggal', 'order_date' => 'Tanggal order', 'document_date' => 'Tanggal', 'requested_on' => 'Jadwal kirim',
        'expected_on' => 'Perkiraan datang', 'due_date' => 'Jatuh tempo', 'valid_until' => 'Berlaku sampai', 'terms' => 'Termin', 'method' => 'Cara bayar',
        'reserved' => 'Stok dipesan', 'on_hand' => 'Stok', 'available' => 'Stok bisa dipakai', 'minimum_stock' => 'Stok minimum', 'sku' => 'SKU',
        'urgent' => 'Urgent', 'offer_status' => 'Status penawaran', 'active' => 'Aktif', 'role' => 'Peran', 'paid_amount' => 'Sudah dibayar',
        'credited_amount' => 'Nota kredit', 'actual_paid_on' => 'Tanggal bayar', 'paid_on' => 'Tanggal bayar', 'received_on' => 'Tanggal diterima',
        'shipped_on' => 'Tanggal kirim', 'expense_on' => 'Tanggal', 'lost_reason' => 'Alasan gagal', 'lost_category' => 'Kategori gagal', 'source' => 'Sumber',
        'items' => 'Item', 'actual' => 'Hasil hitung', 'type' => 'Jenis', 'category' => 'Kategori', 'reference' => 'Referensi', 'format' => 'Format',
        'report' => 'Laporan', 'from' => 'Dari', 'to' => 'Sampai', 'q' => 'Pencarian', 'attachments' => 'Lampiran', 'size' => 'Ukuran', 'unit' => 'Satuan',
        'warehouse_id' => 'Gudang', 'subtotal' => 'Subtotal', 'discount' => 'Diskon', 'shipping' => 'Ongkir', 'account' => 'Akun Google', 'ip' => 'IP', 'lines' => 'Baris rincian',
    ];

    private const VALUES = [
        'draft' => 'Draft', 'confirmed' => 'Dikonfirmasi', 'cancelled' => 'Batal', 'posted' => 'Diposting', 'verified' => 'Diverifikasi', 'sent' => 'Terkirim',
        'ordered' => 'Dipesan', 'received' => 'Diterima', 'partial_received' => 'Diterima sebagian', 'shipped' => 'Dikirim', 'completed' => 'Selesai',
        'done' => 'Selesai', 'in_progress' => 'Dikerjakan', 'lost' => 'Gagal', 'won' => 'Deal', 'reversed' => 'Dibalik', 'paid' => 'Lunas',
        'rejected' => 'Ditolak', 'expired' => 'Kedaluwarsa', 'accepted' => 'Diterima', 'delivered' => 'Terkirim', 'failed' => 'Gagal',
        'dibuat' => 'Order dibuat', 'produksi' => 'Diproduksi', 'pengantaran' => 'Pengantaran', 'selesai' => 'Selesai', 'transfer' => 'Transfer', 'cash' => 'Tunai',
        'owner' => 'Owner', 'admin' => 'Admin', 'sales' => 'Sales', 'production' => 'Produksi',
    ];

    private const MONEY = ['total', 'amount', 'unit_price', 'price', 'sale_price', 'paid_amount', 'credited_amount', 'subtotal', 'discount', 'shipping', 'cost'];

    private const HIDDEN = ['id', 'request_key', 'correlation_id', 'encrypted_payload', 'snapshot', 'password', 'token', 'checksum', 'history', 'created_at',
        'updated_at', 'actor_id', 'source_type', 'source_id', 'import_row_id', 'odoo_import_row_id', 'user_agent', 'session_version', 'cost_id'];

    private const NAMES = ['customer_id' => 'customers', 'vendor_id' => 'vendors', 'product_id' => 'products', 'account_id' => 'accounts',
        'pic_id' => 'users', 'buyer_id' => 'users', 'assigned_to' => 'users', 'warehouse_id' => 'warehouses'];

    /** @var array<string, ?string> */
    private array $names = [];

    /**
     * Audit entries about the given documents, newest first, each with a readable activity and its changes.
     *
     * @param  array<string, iterable<int>>  $documents  Table name => ids.
     */
    public function history(array $documents, int $limit = 100): Collection
    {
        $documents = array_filter(array_map(fn (iterable $ids): array => collect($ids)->filter()->unique()->values()->all(), $documents));
        if ($documents === []) {
            return collect();
        }
        $records = DB::table('audit_logs')->leftJoin('users', 'users.id', '=', 'audit_logs.actor_id')
            ->where(function ($query) use ($documents): void {
                foreach ($documents as $table => $ids) {
                    $query->orWhere(fn ($match) => $match->where('audit_logs.entity_type', $table)->whereIn('audit_logs.entity_id', $ids));
                }
            })
            ->whereNotIn('audit_logs.action', ['document.export_pdf'])
            ->latest('audit_logs.id')->limit($limit)->get(['audit_logs.*', 'users.name as actor']);

        return $this->describe($records);
    }

    /** Add the readable activity, the document link, and the changes to each audit entry. */
    public function describe(Collection $records): Collection
    {
        $references = [];
        foreach (array_keys(self::DOCUMENTS) as $table) {
            $ids = $records->where('entity_type', $table)->pluck('entity_id')->filter()->unique();
            if ($ids->isNotEmpty()) {
                $references[$table] = DB::table($table)->whereIn('id', $ids)->pluck('number', 'id');
            }
        }

        return $records->map(function (stdClass $record) use ($references): stdClass {
            $reference = $references[$record->entity_type][$record->entity_id] ?? null;
            $record->activity = $this->activity($record, $reference);
            $route = self::DOCUMENTS[$record->entity_type] ?? null;
            $record->url = $route && $reference !== null ? route($route, $record->entity_id) : null;
            $record->changes = $this->changes($record);
            $record->at = CarbonImmutable::parse($record->created_at, 'UTC')->setTimezone('Asia/Pontianak');

            return $record;
        });
    }

    /**
     * What an entry changed, as readable rows. A row has a value before, after, or both.
     *
     * @return list<array{label: string, before: ?string, after: ?string}>
     */
    public function changes(stdClass $record): array
    {
        $before = json_decode($record->before ?? 'null', true);
        $after = json_decode($record->after ?? 'null', true);
        $before = is_array($before) ? $before : [];
        $after = is_array($after) ? $after : [];
        $rows = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            if (! is_string($key) || in_array($key, self::HIDDEN, true) || str_ends_with($key, '_path') || str_ends_with($key, '_key')) {
                continue;
            }
            $hasBefore = array_key_exists($key, $before);
            $hasAfter = array_key_exists($key, $after);
            if ($key === 'items') {
                $old = $hasBefore && is_array($before[$key]) ? $this->items($before[$key]) : null;
                $new = $hasAfter && is_array($after[$key]) ? $this->items($after[$key]) : null;
            } elseif (is_array($before[$key] ?? null) || is_array($after[$key] ?? null) || (! isset(self::LABELS[$key]) && str_ends_with($key, '_id'))) {
                continue;
            } else {
                $old = $hasBefore ? $this->value($key, $before[$key]) : null;
                $new = $hasAfter ? $this->value($key, $after[$key]) : null;
            }
            if ($hasBefore && $hasAfter && $old === $new) {
                continue;
            }
            $rows[] = ['label' => self::LABELS[$key] ?? Str::ucfirst(str_replace('_', ' ', $key)), 'before' => $hasBefore ? $old : null, 'after' => $hasAfter ? $new : null];
        }

        return $rows;
    }

    private function value(string $key, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        if (is_bool($value)) {
            return $value ? 'Ya' : 'Tidak';
        }
        if (isset(self::NAMES[$key]) && is_numeric($value)) {
            $cache = self::NAMES[$key].':'.$value;

            return $this->names[$cache] ??= (string) (DB::table(self::NAMES[$key])->where('id', $value)->value('name') ?? '#'.$value);
        }
        if (in_array($key, self::MONEY, true) || str_ends_with($key, '_amount') || str_ends_with($key, '_price')) {
            return is_numeric($value) ? ($value < 0 ? '−' : '').'Rp'.number_format(abs((float) $value), 0, ',', '.') : (string) $value;
        }
        if (in_array($key, ['urgent', 'active'], true) && in_array($value, [0, 1, '0', '1'], true)) {
            return $value ? 'Ya' : 'Tidak';
        }
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return CarbonImmutable::parse($value)->format('d/m/Y');
        }
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $value)) {
            return CarbonImmutable::parse($value, 'UTC')->setTimezone('Asia/Pontianak')->format('d/m/Y H:i');
        }
        if (is_float($value) || (is_numeric($value) && ! is_string($value))) {
            return number_format((float) $value, floor((float) $value) == $value ? 0 : 2, ',', '.');
        }

        return self::VALUES[$value] ?? Str::limit((string) $value, 120);
    }

    /** A list of order lines as "Produk × jumlah", shortened. */
    private function items(array $items): string
    {
        $lines = collect($items)->filter(fn ($item): bool => is_array($item))->map(function (array $item): string {
            $name = $item['name'] ?? (isset($item['product_id']) ? $this->value('product_id', $item['product_id']) : 'Item');
            $quantity = $item['quantity'] ?? $item['units'] ?? null;

            return $quantity === null ? (string) $name : $name.' × '.number_format((float) $quantity, 0, ',', '.');
        });

        return $lines->isEmpty() ? '—' : Str::limit($lines->implode(', '), 200);
    }

    public function activity(stdClass $record, ?string $reference): string
    {
        $before = json_decode($record->before ?? 'null', true);
        $reference ??= $before['number'] ?? null;
        $master = match ($record->entity_type) {
            'customers' => 'customer',
            'vendors' => 'vendor',
            'products' => 'produk',
            'leads' => 'prospek',
            default => 'data master',
        };
        $label = match ($record->action) {
            'create' => $record->entity_type === 'quotations' ? 'Membuat penawaran' : 'Membuat order penjualan',
            'document.revise' => $this->revision($record, $before['items'] ?? []),
            'document.export_pdf' => 'Mengunduh PDF',
            'quotation.send' => 'Mengirim penawaran',
            'offer.sent' => 'Menandai penawaran terkirim',
            'order.cost_add' => 'Mencatat biaya langsung order',
            'order.cost_remove' => 'Menghapus biaya langsung order',
            'offer.rejected' => 'Mencatat penawaran ditolak',
            'offer.reopen' => 'Membuka lagi penawaran',
            'quotation.accept' => 'Mencatat penerimaan penawaran',
            'quotation.reject' => 'Mencatat penolakan penawaran',
            'quotation.delete' => 'Menghapus draft penawaran',
            'order.confirm' => 'Mengonfirmasi order',
            'order.items_added' => 'Menambahkan item order',
            'order.items_updated' => 'Mengubah item order',
            'order.stage' => 'Mengubah tahap order',
            'work.stage' => 'Mengubah tahap work order',
            'order.credit_approved' => 'Menyetujui kredit order',
            'order.delete' => 'Menghapus draft order',
            'order.cancel' => 'Membatalkan order',
            'number.continue' => 'Melanjutkan nomor dokumen sistem lama',
            'invoice.create' => 'Membuat invoice',
            'invoice.update' => 'Memperbarui draft invoice',
            'invoice.post' => 'Memposting invoice',
            'invoice.cancel' => 'Membatalkan invoice',
            'invoice.delete' => 'Menghapus draft invoice',
            'invoice.credit_note' => 'Membuat nota kredit invoice',
            'payment.create' => 'Mencatat pembayaran',
            'payment.update' => 'Memperbarui draft pembayaran',
            'payment.delete' => 'Menghapus pembayaran belum diposting',
            'payment.verify' => 'Memverifikasi pembayaran',
            'payment.post' => 'Memposting pembayaran',
            'payment.allocate' => 'Mengalokasikan pembayaran',
            'payment.reverse' => 'Membalik pembayaran',
            'payment.refund' => 'Mencatat pengembalian pembayaran',
            'production.create' => 'Membuat work order',
            'production.update' => 'Memperbarui work order belum dimulai',
            'production.delete' => 'Menghapus work order belum dimulai',
            'production.start' => 'Memulai pengerjaan',
            'production.issue' => 'Mencatat pemakaian bahan',
            'production.plan_material' => 'Merencanakan bahan produksi',
            'production.return_material' => 'Mengembalikan bahan produksi',
            'production.allocate_cost' => 'Mengalokasikan biaya produksi',
            'production.complete' => 'Menyelesaikan pengerjaan',
            'design.upload' => 'Mengunggah desain',
            'design.approved' => 'Menyetujui desain',
            'design.revision' => 'Meminta revisi desain',
            'design.rejected' => 'Menolak desain',
            'delivery.create' => 'Membuat surat jalan',
            'delivery.update' => 'Memperbarui draft surat jalan',
            'delivery.delete' => 'Menghapus draft surat jalan',
            'delivery.dispatch' => 'Memberangkatkan pengiriman',
            'delivery.confirm_receipt' => 'Mengonfirmasi penerimaan barang',
            'delivery.failed' => 'Mencatat pengiriman gagal',
            'delivery.return' => 'Mencatat retur customer',
            'purchase.create' => 'Membuat pesanan pembelian',
            'purchase.update' => 'Memperbarui draft pesanan pembelian',
            'purchase.delete' => 'Menghapus draft pesanan pembelian',
            'purchase.order' => 'Memesan barang ke vendor',
            'purchase.cancel' => 'Membatalkan pesanan pembelian',
            'product.conversion_deleted' => 'Menghapus konversi satuan produk',
            'purchase.return' => 'Mencatat retur ke vendor',
            'receipt.create' => 'Membuat penerimaan barang',
            'receipt.update' => 'Memperbarui draft penerimaan barang',
            'receipt.delete' => 'Menghapus draft penerimaan barang',
            'receipt.post' => 'Memposting penerimaan barang',
            'bill.create' => 'Mencatat tagihan vendor',
            'bill.update' => 'Memperbarui draft tagihan vendor',
            'bill.delete' => 'Menghapus draft tagihan vendor',
            'bill.post' => 'Memposting tagihan vendor',
            'master.create' => 'Menambah '.$master,
            'master.update' => 'Memperbarui '.$master,
            'master.delete' => 'Menghapus '.$master,
            'product.conversion' => 'Memperbarui satuan produk',
            'stock_count.snapshot' => 'Memulai opname',
            'stock_count.delete' => 'Menghapus snapshot opname draft',
            'stock_count.submit' => 'Mencatat hasil opname',
            'stock_count.adjustment' => 'Menyesuaikan stok hasil opname',
            'expense.create' => 'Mencatat biaya',
            'expense.update' => 'Memperbarui draft biaya',
            'expense.delete' => 'Menghapus draft biaya',
            'expense.approve' => 'Menyetujui biaya',
            'expense.pay' => 'Membayar biaya',
            'cash_transfer.post' => 'Memindahkan saldo kas',
            'cash_transfer.reverse' => 'Membalik pemindahan saldo kas',
            'supplier_credit.allocate' => 'Mengalokasikan kredit vendor',
            'account.create' => 'Membuat akun akuntansi',
            'account.update' => 'Memperbarui rekening kas atau bank',
            'account.delete' => 'Menghapus rekening kas atau bank',
            'period.open' => 'Membuka periode akuntansi',
            'period.lock' => 'Mengunci periode akuntansi',
            'bank_statement.record' => 'Mencatat mutasi bank',
            'bank_statement.update' => 'Memperbarui mutasi bank belum dicocokkan',
            'bank_statement.delete' => 'Menghapus mutasi bank belum dicocokkan',
            'bank_match.create' => 'Mencocokkan mutasi bank',
            'user.bootstrap' => 'Membuat akun Owner',
            'user.create' => 'Menambah pengguna',
            'user.delete' => 'Menghapus pengguna',
            'user.update_and_revoke_sessions' => 'Memperbarui akun dan mencabut sesi',
            'user.password_changed' => 'Mengubah kata sandi',
            'permission.grant' => 'Memberi izin pengguna',
            'permission.revoke' => 'Mencabut izin pengguna',
            'login' => 'Masuk ke sistem',
            'login.failed' => 'Gagal masuk ke sistem',
            'login.totp_failed' => 'Kode Google Authenticator salah',
            'authenticator.provision' => 'Mengaktifkan Google Authenticator',
            'authenticator.reset' => 'Mereset Google Authenticator',
            'logout' => 'Keluar dari sistem',
            'lead.convert' => 'Mengubah prospek menjadi customer',
            'lead.stage' => 'Memindah tahap prospek',
            'lead.lost' => 'Menandai prospek gagal',
            'lead.offer' => 'Membuat penawaran untuk prospek',
            'repeat.contacted' => 'Menandai customer repeat order sudah dihubungi',
            'lead.activity' => 'Mencatat aktivitas prospek',
            'lead.activity_updated' => 'Memperbarui aktivitas prospek',
            'lead.activity_deleted' => 'Menghapus aktivitas prospek',
            'lead.follow_up_done' => 'Menyelesaikan tindak lanjut prospek',
            'report.export' => 'Mengekspor laporan',
            'backup.complete' => 'Membuat backup',
            'backup.verify' => 'Memverifikasi backup',
            'backup.download' => 'Mengunduh backup',
            'list.export' => 'Mengunduh daftar ke Excel',
            'general_bill.cancel' => 'Membatalkan tagihan',
            'general_bill.create' => 'Mencatat tagihan',
            'general_bill.update' => 'Mengubah tagihan',
            'general_bill.post' => 'Menerbitkan tagihan',
            'general_bill.delete' => 'Menghapus tagihan',
            'accounting.payment_mode' => 'Mengubah cara pencatatan pembayaran',
            'bank_payment_match.create' => 'Mencocokkan mutasi bank dengan pembayaran',
            'bank_payment_match.reverse' => 'Membatalkan pencocokan mutasi bank',
            'expense.proof' => 'Mengunggah bukti biaya',
            'payment.proof' => 'Mengunggah bukti pembayaran',
            'invoice.attachment' => 'Mengunggah arsip invoice',
            'import.bill_activated' => 'Mengaktifkan tagihan dari data lama',
            'import.invoice_activated' => 'Mengaktifkan invoice dari data lama',
            'import.contact_classified' => 'Mengelompokkan kontak dari data lama',
            'import.opening_activated' => 'Mengaktifkan saldo awal dari data lama',
            'import.purchase_activated' => 'Mengaktifkan pembelian dari data lama',
            'import.workbook_published' => 'Menerbitkan impor data',
            'product.corrected' => 'Mengoreksi produk',
            'product.status' => 'Mengubah status produk',
            'purchase.complete' => 'Menandai biaya operasional selesai (barang diterima)',
            'purchase.ship' => 'Menandai barang dikirim vendor',
            'stock.reserved_set' => 'Mengubah stok dipesan',
            'backup.key_download' => 'Mengunduh kunci backup',
            'backup.drive_connect' => 'Menyambungkan Google Drive untuk backup',
            'backup.drive_disconnect' => 'Memutus Google Drive dari backup',
            'import.staged' => 'Menyiapkan impor data',
            'import.published' => 'Menerbitkan data impor',
            'import.uploaded' => 'Mengunggah file impor data',
            'import.product_completed' => 'Melengkapi data produk',
            'import.product_auto_completed' => 'Membuat produk dari data impor',
            'import.product_archived' => 'Mengarsipkan varian produk',
            'import.product_restored' => 'Mengaktifkan kembali varian produk',
            'import.product_stock_updated' => 'Memperbarui data persediaan produk',
            'import.product_stock_activated' => 'Mengaktifkan stok awal dari data impor',
            'import.sale_updated' => 'Memperbarui data order',
            'import.journal_entry_updated' => 'Memperbarui entri jurnal',
            'import.order_moved' => 'Mengaktifkan order lama',
            default => str_starts_with($record->action, 'journal.') ? 'Mencatat entri jurnal' : 'Memperbarui data',
        };

        return $reference === null ? $label : $label.' '.$reference;
    }

    public function record(?int $actor, string $action, string $entity, ?int $id = null, ?array $before = null, ?array $after = null, ?string $reason = null): void
    {
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

        if ($request && ! $request->attributes->has('erp_correlation_id')) {
            $request->attributes->set('erp_correlation_id', (string) Str::uuid());
        }

        DB::table('audit_logs')->insert([
            'actor_id' => $actor,
            'action' => $action,
            'entity_type' => $entity,
            'entity_id' => $id,
            'before' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
            'reason' => $reason,
            'correlation_id' => $request?->attributes->get('erp_correlation_id') ?? (string) Str::uuid(),
            'created_at' => now(),
        ]);
    }

    private function revision(stdClass $record, array $beforeItems): string
    {
        if ($record->entity_type === 'quotations') {
            return 'Merevisi penawaran';
        }
        $after = json_decode($record->after ?? 'null', true);
        $quantities = fn (array $items) => collect($items)->groupBy('product_id')
            ->map(fn ($lines): int => $lines->sum('quantity'))->sortKeys()->all();

        return $quantities($beforeItems) !== $quantities($after['items'] ?? []) ? 'Mengubah jumlah order' : 'Merevisi order';
    }
}
