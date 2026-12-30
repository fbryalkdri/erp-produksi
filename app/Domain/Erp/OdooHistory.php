<?php

namespace App\Domain\Erp;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class OdooHistory
{
    public function __construct(private Audit $audit, private Documents $documents) {}

    /**
     * Publish staged rows. Rows identical to what is stored are skipped, and rows the ERP already
     * owns (corrected by hand, activated as opening stock, or moved into an order) keep the ERP version.
     *
     * @param  array<int, bool>  $dateSystems  Map of batch IDs to Excel's 1904-date flag.
     * @return array{rows: int, changed: int, new: int, updated: int, same: int, kept: int, customers: int, vendors: int, unassigned: int}
     */
    public function publish(array $dateSystems): array
    {
        ksort($dateSystems);

        return DB::transaction(function () use ($dateSystems): array {
            DB::table('document_sequences')->insertOrIgnore(['scope' => 'odoo_history', 'value' => 0]);
            DB::table('document_sequences')->where('scope', 'odoo_history')->lockForUpdate()->first();

            $counts = ['rows' => 0, 'changed' => 0, 'new' => 0, 'updated' => 0, 'same' => 0, 'kept' => 0, 'customers' => 0, 'vendors' => 0, 'unassigned' => 0];
            $protected = $this->protectedRecords();
            $customerLinks = DB::table('odoo_customer_links')->pluck('customer_id', 'name_hash')->all();
            $customerNames = [];
            foreach (DB::table('customers')->select('id', 'name')->lazyById() as $customer) {
                $customerNames[$this->nameKey($customer->name)][] = $customer->id;
            }

            foreach ($dateSystems as $batchId => $use1904) {
                $batch = DB::table('import_batches')->where('id', $batchId)->where('source', 'odoo')->lockForUpdate()->first();
                if (! $batch) {
                    throw new RuntimeException('Batch impor tidak ditemukan.');
                }
                $batchChanges = 0;
                foreach (DB::table('import_rows')->where('import_batch_id', $batchId)->lazyById() as $row) {
                    $counts['rows']++;
                    $key = ['dataset' => $batch->dataset, 'source_key_hash' => $row->source_key_hash];
                    $existing = DB::table('odoo_history_records')->where($key)->first(['id', 'import_row_id', 'sales_order_id', 'customer_id', 'vendor_id', 'source_status']);
                    if ($existing !== null && $existing->import_row_id >= $row->id
                        && ($batch->dataset !== 'vendor.contacts' || $existing->vendor_id !== null)) {
                        continue;
                    }

                    try {
                        $fields = $this->decode($row->encrypted_payload);
                        $data = $this->map($batch->dataset, $fields, $use1904);
                    } catch (RuntimeException $error) {
                        throw new RuntimeException("{$batch->dataset}, baris {$row->row_number}: ".$error->getMessage(), previous: $error);
                    }

                    if ($existing !== null) {
                        $stored = DB::table('import_rows')->where('id', $existing->import_row_id)->value('encrypted_payload');
                        if ($stored !== null && $this->decode($stored) === $fields
                            && ($batch->dataset !== 'vendor.contacts' || $existing->vendor_id !== null)) {
                            $counts['same']++;

                            continue;
                        }
                        if ($batch->dataset === 'product.product' && isset($protected[$existing->id]) && $stored !== null) {
                            // Stock already in use stays as it is, but a newer price or name from the sheet still counts.
                            $kept = $this->decode($stored);
                            $merged = array_replace($kept, array_intersect_key($fields, array_flip(ProductCatalog::SHEET_COLUMNS)));
                            if ($merged !== $kept) {
                                DB::table('import_rows')->where('id', $existing->import_row_id)->update([
                                    'encrypted_payload' => Crypt::encryptString(json_encode($merged, JSON_THROW_ON_ERROR)),
                                ]);
                                $counts['updated']++;
                                $batchChanges++;
                            } else {
                                $counts['kept']++;
                            }

                            continue;
                        }
                        if ($existing->sales_order_id !== null || isset($protected[$existing->id])) {
                            $counts['kept']++;

                            continue;
                        }
                    }

                    if ($batch->dataset === 'sale.order') {
                        $hash = $this->nameKey($data['name']);
                        if (! array_key_exists($hash, $customerLinks)) {
                            $local = $customerNames[$hash] ?? [];
                            if ($local === []) {
                                $local[] = DB::table('customers')->insertGetId(['name' => $data['name'], 'created_at' => now(), 'updated_at' => now()]);
                                $customerNames[$hash] = $local;
                                $counts['customers']++;
                            }

                            $customerLinks[$hash] = count($local) === 1 ? $local[0] : null;
                            if ($customerLinks[$hash] !== null) {
                                DB::table('odoo_customer_links')->insert(['name_hash' => $hash, 'customer_id' => $customerLinks[$hash]]);
                            }
                        }
                        $data['customer_id'] = $customerLinks[$hash];
                    }
                    if ($batch->dataset === 'vendor.contacts') {
                        try {
                            $vendor = $this->publishVendor($fields, $data['name'], $existing?->vendor_id, $existing?->source_status, $existing?->id);
                        } catch (RuntimeException $error) {
                            throw new RuntimeException("{$batch->dataset}, baris {$row->row_number}: ".$error->getMessage(), previous: $error);
                        }
                        if ($vendor === null) {
                            $counts['kept']++;

                            continue;
                        }
                        $data['vendor_id'] = $vendor['id'];
                        $data['source_status'] = $vendor['source_status'];
                        $counts['vendors'] += (int) $vendor['created'];
                    }
                    if ($batch->dataset === 'contact.contacts') {
                        if ($data['source_status'] === 'belum_ada_transaksi') {
                            $counts['unassigned'] += (int) ($existing === null);
                        } else {
                            try {
                                $customer = $this->publishCustomer($fields, $data['name'], $existing?->customer_id, $existing?->source_status, $existing?->id);
                            } catch (RuntimeException $error) {
                                throw new RuntimeException("{$batch->dataset}, baris {$row->row_number}: ".$error->getMessage(), previous: $error);
                            }
                            if ($customer === null) {
                                $counts['kept']++;

                                continue;
                            }
                            $data['customer_id'] = $customer['id'];
                            $data['source_status'] = $customer['source_status'];
                            $counts['customers'] += (int) $customer['created'];
                            $hash = $this->nameKey($data['name']);
                            if (! in_array($customer['id'], $customerNames[$hash] ?? [], true)) {
                                $customerNames[$hash][] = $customer['id'];
                            }
                        }
                    }

                    DB::table('odoo_history_records')->updateOrInsert($key, $data + ['import_row_id' => $row->id]);
                    $counts[$existing === null ? 'new' : 'updated']++;
                    $batchChanges++;
                }

                if ($batch->status !== 'published' || $batchChanges > 0) {
                    DB::table('import_batches')->where('id', $batchId)->update(['status' => 'published', 'updated_at' => now()]);
                    $this->audit->record(null, 'import.published', 'import_batches', $batchId, after: ['dataset' => $batch->dataset, 'history_rows' => $batchChanges]);
                }
                $counts['changed'] += $batchChanges;
            }

            $this->completeProductsInTransaction();

            return $counts;
        }, 5);
    }

    /**
     * Imported records the ERP already owns: corrected by hand or activated as opening stock.
     * A newer export must not overwrite them.
     *
     * @return array<int, int>
     */
    private function protectedRecords(): array
    {
        $corrected = DB::table('audit_logs')->where('entity_type', 'imported_records')
            ->whereIn('action', ['import.product_stock_updated', 'import.sale_updated', 'import.journal_entry_updated'])
            ->distinct()->pluck('entity_id');
        $activated = DB::table('stock_movements')->where(['source_type' => 'odoo_history_records', 'event' => 'opening_import'])
            ->distinct()->pluck('source_id');
        $manual = DB::table('audit_logs')->where('entity_type', 'imported_records')
            ->whereIn('action', ['import.purchase_activated', 'import.bill_activated', 'import.opening_activated', 'import.contact_classified'])
            ->distinct()->pluck('entity_id');

        return $corrected->merge($activated)->merge($manual)->filter()->flip()->all();
    }

    public function completeProducts(): int
    {
        return DB::transaction(fn (): int => $this->completeProductsInTransaction(), 5);
    }

    private function completeProductsInTransaction(): int
    {
        DB::table('document_sequences')->insertOrIgnore(['scope' => 'odoo_product_catalog', 'value' => 0]);
        DB::table('document_sequences')->where('scope', 'odoo_product_catalog')->lockForUpdate()->first();
        $created = 0;
        $ids = $this->records('product.product')->whereNull('imported.product_id')
            ->whereNull('imported.archived_at')->orderBy('imported.id')->pluck('imported.id');
        foreach ($ids as $id) {
            $variant = DB::table('odoo_history_records')->where('id', $id)->lockForUpdate()->first();
            if ($variant->product_id !== null || $variant->archived_at !== null) {
                continue;
            }
            $suggestion = $this->productSuggestion($variant->reference);
            $product = $this->documents->create('products', [
                'name' => $variant->reference, 'sku' => $suggestion['sku'], 'type' => 'raw',
                'cup_type' => $suggestion['cup_type'], 'size' => $suggestion['size'],
                'sale_price' => 0, 'minimum_stock' => 0, 'active' => true,
            ]);
            DB::table('odoo_history_records')->where('id', $id)->update(['product_id' => $product]);
            $this->audit->record(null, 'import.product_auto_completed', 'products', $product,
                after: ['variant_id' => $id, 'sku' => $suggestion['sku'], 'type' => 'raw', 'sale_price' => 0]);
            $created++;
        }

        return $created;
    }

    public function records(string $dataset): Builder
    {
        return DB::table('odoo_history_records as imported')->where('imported.dataset', $dataset);
    }

    public function salesRecords(bool $quote): Builder
    {
        return $this->records('sale.order')->where('imported.source_status', $quote ? 'Penawaran' : 'Order Penjualan');
    }

    /** @return array<string, string|null> */
    public function decode(string $payload): array
    {
        return json_decode(Crypt::decryptString($payload), true, flags: JSON_THROW_ON_ERROR);
    }

    public function stockSnapshot(string $payload, bool $canReadCost): array
    {
        $fields = $this->decode($payload);
        $labels = ['Kuantitas Di Tangan' => 'Stok fisik', 'Free To Use Quantity' => 'Tersedia', 'Barang Masuk' => 'Barang masuk', 'Keluar' => 'Barang keluar'];
        if ($canReadCost) {
            $labels += ['Rata-Rata Ongkos' => 'Rata-rata ongkos', 'Nilai Total' => 'Nilai stok'];
        }
        $snapshot = [];
        foreach ($labels as $field => $label) {
            $snapshot[$label] = $this->displayNumber($fields[$field] ?? null);
        }

        return $snapshot;
    }

    /**
     * Odoo product.product columns that can be corrected from the product form.
     *
     * @var array<string, array{0: string, 1: string, 2: bool}> form key => [Odoo column, label, is a cost figure]
     */
    public const STOCK_FIELDS = [
        'on_hand' => ['Kuantitas Di Tangan', 'Stok fisik (Kuantitas di tangan)', false],
        'free' => ['Free To Use Quantity', 'Tersedia (Free to use)', false],
        'incoming' => ['Barang Masuk', 'Barang masuk', false],
        'outgoing' => ['Keluar', 'Barang keluar', false],
        'average_cost' => ['Rata-Rata Ongkos', 'Rata-rata ongkos / pcs (Rp)', true],
        'total_value' => ['Nilai Total', 'Nilai stok (Rp)', true],
    ];

    /**
     * @return array<string, string|null> form key => raw Odoo value
     */
    public function stockValues(string $payload, bool $canReadCost): array
    {
        $fields = $this->decode($payload);
        $values = [];
        foreach (self::STOCK_FIELDS as $key => [$column, , $isCost]) {
            if ($canReadCost || ! $isCost) {
                $values[$key] = $fields[$column] ?? null;
            }
        }

        return $values;
    }

    /**
     * Correct the stored Odoo figures of one product variant and audit the change.
     *
     * @param  array<string, string|null>  $values  form key => new raw value
     */
    public function updateStock(int $recordId, array $values, bool $canEditCost, int $actor): void
    {
        $record = DB::table('odoo_history_records')->where(['id' => $recordId, 'dataset' => 'product.product'])->lockForUpdate()->first();
        abort_unless($record, 404);
        $row = DB::table('import_rows')->where('id', $record->import_row_id)->lockForUpdate()->first();
        abort_unless($row, 404);
        $fields = $this->decode($row->encrypted_payload);
        $before = [];
        $after = [];
        foreach (self::STOCK_FIELDS as $key => [$column, , $isCost]) {
            if (! array_key_exists($key, $values) || ($isCost && ! $canEditCost)) {
                continue;
            }
            $value = $values[$key] === null || $values[$key] === '' ? null : (string) $this->number((string) $values[$key])->strippedOfTrailingZeros();
            $current = $fields[$column] ?? null;
            $same = $value === null || $current === null || $current === ''
                ? $value === ($current === '' ? null : $current)
                : $this->number($current)->isEqualTo($value);
            if (! $same) {
                $before[$column] = $current;
                $after[$column] = $value;
                $fields[$column] = $value;
            }
        }
        if ($after === []) {
            return;
        }
        abort_if(DB::table('stock_movements')->where([
            'source_type' => 'odoo_history_records', 'source_id' => $recordId, 'event' => 'opening_import',
        ])->exists(), 409, 'Snapshot stok impor sudah menjadi saldo awal ERP dan tidak dapat diubah.');
        DB::table('import_rows')->where('id', $row->id)->update([
            'encrypted_payload' => Crypt::encryptString(json_encode($fields, JSON_THROW_ON_ERROR)),
        ]);
        $this->audit->record($actor, 'import.product_stock_updated', 'imported_records', $recordId, $before, $after);
    }

    /** Odoo sale.order statuses that decide whether a row is listed as a quotation or an order. */
    public const SALE_STATUSES = ['Order Penjualan', 'Penawaran'];

    /**
     * Correct the stored Odoo fields of one sale.order row that has not been moved into a native order.
     *
     * @param  array{reference: string, recorded_at: string, customer_id: int, seller: ?string, activity: ?string, total: string, status: string}  $values
     */
    public function updateSale(int $recordId, array $values, int $actor): void
    {
        $record = DB::table('odoo_history_records')->where(['id' => $recordId, 'dataset' => 'sale.order'])->lockForUpdate()->first();
        abort_unless($record, 404);
        abort_if($record->sales_order_id !== null, 409, 'Dokumen ini sudah dipindahkan menjadi sales order aktif.');
        $customer = DB::table('customers')->where('id', $values['customer_id'])->first(['id', 'name']);
        abort_unless($customer, 422);
        $row = DB::table('import_rows')->where('id', $record->import_row_id)->lockForUpdate()->first();
        abort_unless($row, 404);
        $fields = $this->decode($row->encrypted_payload);
        $recordedAt = CarbonImmutable::parse($values['recorded_at'])->format('Y-m-d H:i:s');
        $total = (string) $this->number($values['total'])->strippedOfTrailingZeros();

        $next = [
            'Referensi Order' => $values['reference'], 'Tanggal Pembuatan' => $recordedAt, 'Pelanggan' => $customer->name,
            'Penjual' => $values['seller'], 'Aktivitas' => $values['activity'], 'Total' => $total, 'Status' => $values['status'],
        ];
        $current = [
            'Referensi Order' => $record->reference, 'Tanggal Pembuatan' => $record->recorded_at, 'Pelanggan' => $record->name,
            'Penjual' => $fields['Penjual'] ?? null, 'Aktivitas' => $fields['Aktivitas'] ?? null, 'Total' => $fields['Total'] ?? null, 'Status' => $record->source_status,
        ];
        $before = [];
        $after = [];
        foreach ($next as $column => $value) {
            $same = $column === 'Total' && filled($current[$column])
                ? $this->number((string) $current[$column])->isEqualTo($value)
                : (string) $current[$column] === (string) $value;
            if (! $same) {
                $before[$column] = $current[$column];
                $after[$column] = $value;
            }
        }
        if ($after === [] && (int) $record->customer_id === (int) $customer->id) {
            return;
        }

        DB::table('import_rows')->where('id', $row->id)->update([
            'encrypted_payload' => Crypt::encryptString(json_encode(array_merge($fields, $next), JSON_THROW_ON_ERROR)),
        ]);
        DB::table('odoo_history_records')->where('id', $recordId)->update([
            'reference' => $values['reference'], 'name' => $customer->name, 'customer_id' => $customer->id,
            'source_status' => $values['status'], 'recorded_at' => $recordedAt,
        ]);
        $this->audit->record($actor, 'import.sale_updated', 'imported_records', $recordId, $before, $after + ['customer_id' => $customer->id]);
    }

    /** @var array<string, string> Odoo payment states of account.move with their labels. */
    public const MOVE_STATUSES = [
        'In Payment' => 'Dalam pembayaran', 'Paid' => 'Lunas', 'Not Paid' => 'Belum dibayar',
        'Partial' => 'Dibayar sebagian', 'Reversed' => 'Dibalik',
    ];

    /** @var array<string, string> Odoo account.move amount columns keyed by form field. */
    public const MOVE_AMOUNTS = [
        'untaxed' => 'Untaxed Amount Signed Currency',
        'total' => 'Total dalam Mata Uang yang Ditanda-Tangani',
        'outstanding' => 'Jumlah Belum Bayar Ditandatangani',
    ];

    /**
     * Correct the stored Odoo fields of one account.move row and audit the change.
     *
     * @param  array{number: string, partner: string, document_date: string, due_on: ?string, reminder_on: ?string, reference: ?string, untaxed: ?string, total: string, outstanding: ?string, status: ?string}  $values
     */
    public function updateMove(int $recordId, array $values, int $actor): void
    {
        $record = DB::table('odoo_history_records')->where(['id' => $recordId, 'dataset' => 'account.move'])->lockForUpdate()->first();
        abort_unless($record, 404);
        $row = DB::table('import_rows')->where('id', $record->import_row_id)->lockForUpdate()->first();
        abort_unless($row, 404);
        $fields = $this->decode($row->encrypted_payload);
        $amount = fn (?string $raw): ?string => blank($raw) ? null : (string) $this->number($raw)->strippedOfTrailingZeros();
        $next = [
            'Nomor' => $values['number'], 'Rekanan' => $values['partner'], 'Tanggal Faktur/Tagihan' => $values['document_date'],
            'Batas Waktu' => $values['due_on'] ?: null, 'Pengingat Terakhir' => $values['reminder_on'] ?: null, 'Referensi' => $values['reference'] ?: null,
            self::MOVE_AMOUNTS['untaxed'] => $amount($values['untaxed']), self::MOVE_AMOUNTS['total'] => $amount($values['total']),
            self::MOVE_AMOUNTS['outstanding'] => $amount($values['outstanding']), 'Status In Payment' => $values['status'] ?: null,
        ];
        $current = [
            'Nomor' => $record->reference, 'Rekanan' => $record->name, 'Tanggal Faktur/Tagihan' => substr((string) $record->recorded_at, 0, 10),
            'Batas Waktu' => $record->due_on, 'Pengingat Terakhir' => $this->storedDate($fields['Pengingat Terakhir'] ?? null),
            'Referensi' => $fields['Referensi'] ?? null, 'Status In Payment' => $record->source_status,
        ];
        foreach (self::MOVE_AMOUNTS as $column) {
            $current[$column] = $fields[$column] ?? null;
        }
        $before = [];
        $after = [];
        foreach ($next as $column => $value) {
            $old = blank($current[$column]) ? null : (string) $current[$column];
            $same = in_array($column, self::MOVE_AMOUNTS, true) && $old !== null && $value !== null
                ? $this->number($old)->isEqualTo($value)
                : $old === $value;
            if (! $same) {
                $before[$column] = $old;
                $after[$column] = $value;
            }
        }
        if ($after === []) {
            return;
        }

        DB::table('import_rows')->where('id', $row->id)->update([
            'encrypted_payload' => Crypt::encryptString(json_encode(array_merge($fields, $next), JSON_THROW_ON_ERROR)),
        ]);
        DB::table('odoo_history_records')->where('id', $recordId)->update([
            'reference' => $values['number'], 'name' => $values['partner'], 'source_status' => $next['Status In Payment'],
            'recorded_at' => $values['document_date'].' 00:00:00', 'due_on' => $next['Batas Waktu'],
        ]);
        $this->audit->record($actor, 'import.journal_entry_updated', 'imported_records', $recordId, $before, $after);
    }

    /** Read an Odoo date cell that may be an Excel serial (1900 system) or an ISO date. */
    public function storedDate(?string $raw): ?string
    {
        return blank($raw) ? null : $this->date((string) $raw, false, false);
    }

    /**
     * Suggest catalog fields from an Odoo variant name, since the export carries no SKU, cup type or size.
     *
     * @return array{sku: string, cup_type: string|null, size: string|null}
     */
    public function productSuggestion(string $name): array
    {
        $name = mb_strtoupper(trim($name));
        $base = substr(trim((string) preg_replace('/[^A-Z0-9]+/', '-', $name), '-'), 0, 56) ?: 'PRODUK';
        $sku = $base;
        for ($suffix = 2; $sku === OdooOrders::PLACEHOLDER_SKU || DB::table('products')->where('sku', $sku)->exists(); $suffix++) {
            $sku = $base.'-'.$suffix;
        }
        preg_match('/\b(\d+(?:[.,\/]\d+)?)\s*(OZ|ML)\b/', $name, $size);
        preg_match('/^(?:CUP\s+(INJECT PP|PET|PP)|(PAPER CUP))\b/', $name, $cup);

        return [
            'sku' => $sku,
            'cup_type' => ($cup[1] ?? '') !== '' ? $cup[1] : (($cup[2] ?? '') !== '' ? $cup[2] : null),
            'size' => $size ? $size[1].' '.$size[2] : null,
        ];
    }

    public function displayNumber(?string $raw): string
    {
        if ($raw === null || $raw === '') {
            return '—';
        }

        $decimal = $this->number($raw)->strippedOfTrailingZeros();
        [$integer, $fraction] = array_pad(explode('.', (string) $decimal, 2), 2, '');
        $integer = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $integer);

        return $fraction === '' ? $integer : $integer.','.$fraction;
    }

    /**
     * The customer an old document names: the one already linked to that name, else the only customer with that exact
     * name, else a new customer, linked so the next document with this name finds it.
     */
    public function customerForName(string $name): int
    {
        $name = trim($name);
        $hash = $this->nameKey($name);
        $linked = DB::table('odoo_customer_links')->where('name_hash', $hash)->value('customer_id');
        if ($linked !== null && DB::table('customers')->where('id', $linked)->exists()) {
            return (int) $linked;
        }
        $matches = DB::table('customers')->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])->pluck('id');
        $customer = $matches->count() >= 1 ? (int) $matches->sort()->first()
            : DB::table('customers')->insertGetId(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('odoo_customer_links')->updateOrInsert(['name_hash' => $hash], ['customer_id' => $customer]);

        return $customer;
    }

    private function nameKey(string $name): string
    {
        return hash_hmac('sha256', 'odoo-customer|'.mb_strtolower(trim($name)), config('app.key'));
    }

    /** @param array<string, string|null> $fields
     * @return array{id: int, source_status: string, created: bool}|null
     */
    private function publishVendor(array $fields, string $name, ?int $linkedId, ?string $sourceStatus, ?int $recordId): ?array
    {
        $email = trim($fields['Email'] ?? '');
        $phone = trim($fields['Telepon'] ?? '');
        $contact = trim($fields['Kontak'] ?? '');
        $address = trim($fields['Alamat'] ?? '');
        $active = trim($fields['Aktif'] ?? 'Ya');
        if ($email !== '' && (mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            throw new RuntimeException('Email vendor tidak valid.');
        }
        if (mb_strlen($phone) > 40 || mb_strlen($contact) > 255 || mb_strlen($address) > 2000) {
            throw new RuntimeException('Kontak vendor terlalu panjang.');
        }
        if (! in_array($active, ['Ya', 'Tidak'], true)) {
            throw new RuntimeException('Kolom Aktif vendor harus Ya atau Tidak.');
        }
        $values = [
            'name' => $name, 'email' => $email !== '' ? mb_strtolower($email) : null,
            'phone' => preg_replace('/[^0-9+]/', '', $phone) ?: null,
            'contact' => $contact !== '' ? $contact : null,
            'address' => $address !== '' ? $address : null, 'active' => $active === 'Ya',
        ];
        $updateValues = ['name' => $name];
        foreach (['Email' => 'email', 'Telepon' => 'phone', 'Kontak' => 'contact', 'Alamat' => 'address', 'Aktif' => 'active'] as $column => $attribute) {
            if (array_key_exists($column, $fields)) {
                $updateValues[$attribute] = $values[$attribute];
            }
        }

        if ($linkedId !== null) {
            if ($sourceStatus === 'existing' || DB::table('audit_logs')->where([
                'action' => 'master.update', 'entity_type' => 'vendors', 'entity_id' => $linkedId,
            ])->exists()) {
                return null;
            }
            DB::table('vendors')->where('id', $linkedId)->update($updateValues + ['updated_at' => now()]);

            return ['id' => $linkedId, 'source_status' => 'imported', 'created' => false];
        }

        $candidates = DB::table('vendors')->where('name', $name)->pluck('id')
            ->reject(fn (int $id): bool => DB::table('odoo_history_records')->where('dataset', 'vendor.contacts')
                ->where('vendor_id', $id)->when($recordId !== null, fn (Builder $query): Builder => $query->where('id', '!=', $recordId))->exists());
        if ($candidates->count() > 1) {
            throw new RuntimeException('Beberapa vendor bernama '.$name.' sudah ada. Cocokkan duplikat itu sebelum mengimpor.');
        }
        if ($candidates->count() === 1) {
            return ['id' => (int) $candidates->first(), 'source_status' => 'existing', 'created' => false];
        }
        $id = DB::table('vendors')->insertGetId($values + ['created_at' => now(), 'updated_at' => now()]);

        return ['id' => $id, 'source_status' => 'imported', 'created' => true];
    }

    /** @param array<string, string|null> $fields
     * @return array{id: int, source_status: string, created: bool}|null
     */
    private function publishCustomer(array $fields, string $name, ?int $linkedId, ?string $sourceStatus, ?int $recordId): ?array
    {
        $email = trim($fields['Email'] ?? '');
        $phone = trim($fields['Telepon'] ?? '');
        if ($email !== '' && (mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            throw new RuntimeException('Email pelanggan tidak valid.');
        }
        if (mb_strlen($phone) > 40) {
            throw new RuntimeException('Telepon pelanggan terlalu panjang.');
        }
        $values = [
            'name' => $name, 'email' => $email !== '' ? mb_strtolower($email) : null,
            'phone' => preg_replace('/[^0-9+]/', '', $phone) ?: null,
        ];
        if ($linkedId !== null) {
            if ($sourceStatus === 'existing' || DB::table('audit_logs')->where([
                'action' => 'master.update', 'entity_type' => 'customers', 'entity_id' => $linkedId,
            ])->exists()) {
                return null;
            }
            DB::table('customers')->where('id', $linkedId)->update($values + ['updated_at' => now()]);

            return ['id' => $linkedId, 'source_status' => 'imported', 'created' => false];
        }
        $candidates = DB::table('customers')->where('name', $name)->pluck('id')
            ->reject(fn (int $id): bool => DB::table('odoo_history_records')->where('dataset', 'contact.contacts')
                ->where('customer_id', $id)->when($recordId !== null, fn (Builder $query): Builder => $query->where('id', '!=', $recordId))->exists());
        if ($candidates->count() > 1) {
            throw new RuntimeException('Beberapa pelanggan bernama '.$name.' sudah ada. Cocokkan duplikat itu sebelum mengimpor.');
        }
        if ($candidates->count() === 1) {
            return ['id' => (int) $candidates->first(), 'source_status' => 'existing', 'created' => false];
        }
        $id = DB::table('customers')->insertGetId($values + ['created_at' => now(), 'updated_at' => now()]);

        return ['id' => $id, 'source_status' => 'imported', 'created' => true];
    }

    /** @param array<string, string|null> $fields */
    private function map(string $dataset, array $fields, bool $use1904): array
    {
        $amounts = match ($dataset) {
            'sale.order' => ['Total'],
            'product.product' => ['Kuantitas Di Tangan', 'Free To Use Quantity', 'Rata-Rata Ongkos', 'Nilai Total', 'Barang Masuk', 'Keluar'],
            'account.move' => ['Untaxed Amount Signed Currency', 'Total dalam Mata Uang yang Ditanda-Tangani', 'Jumlah Belum Bayar Ditandatangani'],
            'purchase.legacy', 'invoice.excluded' => ['Total'],
            'opening.proposal' => ['Kas & Bank', 'Piutang usaha', 'Persediaan', 'Aset tetap', 'Utang usaha', 'Pasiva lain-lain'],
            default => [],
        };
        foreach ($amounts as $field) {
            if (filled($fields[$field] ?? null)) {
                $this->number($fields[$field]);
            }
        }

        return match ($dataset) {
            'sale.order' => [
                'reference' => $this->required($fields, 'Referensi Order'),
                'name' => $this->required($fields, 'Pelanggan'),
                'source_status' => $this->required($fields, 'Status'),
                'recorded_at' => $this->date($this->required($fields, 'Tanggal Pembuatan'), $use1904, true),
            ],
            'product.product' => ['reference' => $this->required($fields, 'Nama Tampilan')],
            'account.journal' => [
                'reference' => $this->required($fields, 'ID'),
                'name' => $this->required($fields, 'Nama Jurnal'),
                'source_status' => $this->required($fields, 'Jenis'),
            ],
            'account.move' => [
                'reference' => $this->required($fields, 'Nomor'),
                'name' => $this->required($fields, 'Rekanan'),
                'source_status' => $fields['Status In Payment'] ?? null,
                'recorded_at' => $this->date($this->required($fields, 'Tanggal Faktur/Tagihan'), $use1904, false).' 00:00:00',
                'due_on' => filled($fields['Batas Waktu'] ?? null) ? $this->date($fields['Batas Waktu'], $use1904, false) : null,
            ],
            'vendor.contacts' => [
                'reference' => $this->required($fields, 'Kode Lama'),
                'name' => $this->required($fields, 'Nama'),
            ],
            'contact.contacts' => $this->mapContact($fields),
            'purchase.legacy' => $this->mapPurchase($fields, $use1904),
            'invoice.excluded' => $this->mapExcludedInvoice($fields, $use1904),
            'opening.proposal' => $this->mapOpening($fields),
            default => throw new RuntimeException('Jenis data impor tidak didukung.'),
        };
    }

    private function mapContact(array $fields): array
    {
        $role = $this->required($fields, 'Peran');
        if (! in_array($role, ['pelanggan', 'pelanggan,pemasok', 'belum_ada_transaksi'], true)) {
            throw new RuntimeException('Peran kontak tidak dikenal.');
        }

        return ['reference' => $this->required($fields, 'Kode Lama'), 'name' => $this->required($fields, 'Nama'),
            'source_status' => $role];
    }

    private function mapPurchase(array $fields, bool $use1904): array
    {
        $status = $this->required($fields, 'Status');
        $total = $this->number($this->required($fields, 'Total'));
        if ($status !== 'Order' || $total->isLessThanOrEqualTo(0)
            || $total->strippedOfTrailingZeros()->getScale() > 0 || $total->isGreaterThan(1_000_000_000_000_000)) {
            throw new RuntimeException('PO lama harus berstatus Order dengan total rupiah bulat positif.');
        }

        return ['reference' => $this->required($fields, 'No Order'), 'name' => $this->required($fields, 'Pemasok'),
            'source_status' => $status,
            'recorded_at' => $this->date($this->required($fields, 'Tanggal'), $use1904, true)];
    }

    private function mapExcludedInvoice(array $fields, bool $use1904): array
    {
        $status = $this->required($fields, 'Status');
        $total = $this->number($this->required($fields, 'Total'));
        if (! in_array($status, ['batal', 'lunas'], true) || $total->isNegative()
            || $total->strippedOfTrailingZeros()->getScale() > 0 || ($status === 'lunas' && ! $total->isZero())) {
            throw new RuntimeException('Hanya faktur batal atau faktur lunas bernilai nol yang boleh dicatat sebagai pengecualian.');
        }

        return ['reference' => $this->required($fields, 'No Faktur'), 'name' => $this->required($fields, 'Pelanggan'),
            'source_status' => $status,
            'recorded_at' => filled($fields['Tanggal'] ?? null) ? $this->date($fields['Tanggal'], $use1904, false).' 00:00:00' : null,
            'due_on' => filled($fields['Jatuh Tempo'] ?? null) ? $this->date($fields['Jatuh Tempo'], $use1904, false) : null];
    }

    private function mapOpening(array $fields): array
    {
        $date = $this->date($this->required($fields, 'Tanggal'), false, false);
        foreach (['Kas & Bank', 'Piutang usaha', 'Persediaan', 'Aset tetap', 'Utang usaha', 'Pasiva lain-lain'] as $account) {
            $value = $this->number($this->required($fields, $account));
            if ($value->isNegative() || $value->strippedOfTrailingZeros()->getScale() > 0 || $value->isGreaterThan(1_000_000_000_000_000)) {
                throw new RuntimeException('Nilai saldo awal '.$account.' harus rupiah bulat nonnegatif.');
            }
        }

        return ['reference' => $date, 'name' => 'Saldo awal', 'source_status' => 'Menunggu validasi',
            'recorded_at' => $date.' 00:00:00'];
    }

    private function number(string $raw): BigDecimal
    {
        if (strlen($raw) > 64 || preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d{1,2})?$/D', $raw) !== 1) {
            throw new RuntimeException('Nilai numerik ekspor tidak valid.');
        }

        return BigDecimal::of($raw);
    }

    private function required(array $fields, string $field): string
    {
        $value = trim($fields[$field] ?? '');
        if ($value === '' || mb_strlen($value) > 255) {
            throw new RuntimeException("Kolom {$field} kosong atau terlalu panjang.");
        }

        return $value;
    }

    private function date(string $raw, bool $use1904, bool $withTime): string
    {
        if (preg_match('/^\d{1,7}(?:\.\d+)?$/D', $raw) !== 1) {
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T]([01]\d|2[0-3]):([0-5]\d):([0-5]\d))?$/D', $raw, $parts) !== 1
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw new RuntimeException('Tanggal ekspor tidak valid.');
            }

            return $withTime ? substr($raw, 0, 10).' '.($parts[4] ?? '00').':'.($parts[5] ?? '00').':'.($parts[6] ?? '00') : substr($raw, 0, 10);
        }

        $serial = BigDecimal::of($raw);
        $days = $serial->toScale(0, RoundingMode::Down)->toInt();
        if ((! $use1904 && $days === 60) || $days > ($use1904 ? 2957003 : 2958465)) {
            throw new RuntimeException('Tanggal serial Excel tidak valid.');
        }

        $base = $use1904 ? '1904-01-01' : ($days < 60 ? '1899-12-31' : '1899-12-30');
        $date = CarbonImmutable::parse($base, 'UTC')->addDays($days);
        if (! $withTime) {
            return $date->toDateString();
        }

        $seconds = $serial->minus($days)->multipliedBy(86400)->toScale(0, RoundingMode::HalfUp)->toInt();

        return $date->addSeconds($seconds)->toDateTimeString();
    }
}
