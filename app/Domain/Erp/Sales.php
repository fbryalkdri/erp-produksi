<?php

namespace App\Domain\Erp;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

class Sales
{
    private const ORDER_OPERATIONAL_FIELDS = ['address', 'pic_id', 'requested_on', 'target_on', 'notes', 'urgent'];

    /** Days after the first shipment before an unpaid order is overdue. */
    public const PAYMENT_TERM_DAYS = 7;

    /** @var array<string, string> */
    public const ORDER_STAGES = ['dibuat' => 'Order dibuat', 'produksi' => 'Diproduksi', 'pengantaran' => 'Pengantaran', 'selesai' => 'Selesai'];

    /** @var array<string, string> */
    public const BILLING_STATUSES = ['belum_invoice' => 'Belum ada invoice', 'invoice_draft' => 'Invoice draft', 'sudah_invoice' => 'Sudah ada invoice'];

    /** @var array<string, string> */
    public const PAYMENT_STATUSES = ['belum_bayar' => 'Belum dibayar', 'bayar_sebagian' => 'Dibayar sebagian', 'lunas' => 'Lunas'];

    public function __construct(private Documents $documents, private Audit $audit, private Stock $stock, private OdooFulfillment $legacy) {}

    public function create(string $type, array $data, int $actor): int
    {
        return DB::transaction(function () use ($type, $data, $actor): int {
            return $this->createDocument($type, $data, $this->linesWithLids($data['items']), $actor);
        }, 5);
    }

    private function createDocument(string $type, array $data, array $lines, int $actor): int
    {
        $isQuote = $type === 'quotations';
        $table = $isQuote ? 'quotation_items' : 'sales_order_items';
        $foreignKey = $isQuote ? 'quotation_id' : 'sales_order_id';
        $dateKey = $isQuote ? 'issue_date' : 'order_date';
        $fields = $isQuote
            ? ['lead_id', 'customer_id', 'revises_id', 'valid_until', 'terms', 'notes']
            : ['quotation_id', 'customer_id', 'pic_id', 'requested_on', 'target_on', 'address', 'terms', 'notes', ...self::flagFields(), ...self::offerFields()];
        if (! $isQuote) {
            $customer = $this->documents->lock('customers', $data['customer_id']);
            abort_unless($customer->active, 409, 'Customer nonaktif.');
            $data['address'] = $data['address'] ?? $customer->address;
            if (blank($data['address'])) {
                throw ValidationException::withMessages(['address' => 'Isi alamat pengiriman pada order atau master customer.']);
            }
            $data['pic_id'] ??= $actor;
            if (Documents::supportsOffers()) {
                $data['valid_until'] ??= CarbonImmutable::parse($data['order_date'])->addDays(Documents::OFFER_DAYS)->toDateString();
            }
        }

        $id = $this->documents->create($type, Arr::only($data, $fields) + [
            $dateKey => $data[$dateKey],
            'number' => $data['number'] ?? ($isQuote ? $this->documents->number('QT', $data[$dateKey]) : $this->documents->serial('S', 5)),
            'actor_id' => $actor,
            'status' => 'draft',
            'version' => $data['version'] ?? 1,
            'total' => array_sum(array_column($lines, 'total')),
        ]);
        DB::table($table)->insert(array_map(fn (array $line): array => [$foreignKey => $id] + $line, $lines));
        $this->audit->record($actor, 'create', $type, $id, after: ['total' => array_sum(array_column($lines, 'total'))]);

        return $id;
    }

    public function customerFromLead(int $leadId, int $actor, bool $forOffer = false): int
    {
        return DB::transaction(function () use ($leadId, $actor, $forOffer): int {
            return $this->resolveCustomer($this->documents->lock('leads', $leadId), $actor, ! $forOffer);
        }, 5);
    }

    /**
     * The customer a prospect becomes. Converting needs a won prospect, unless an offer is being made to it.
     */
    private function resolveCustomer(stdClass $lead, int $actor, bool $requireWon = true): int
    {
        if ($lead->customer_id) {
            return $lead->customer_id;
        }

        abort_if($requireWon && $lead->status !== 'won', 409, 'Prospek harus berstatus Deal sebelum dikonversi.');
        DB::table('document_sequences')->insertOrIgnore(['scope' => 'customer-identity', 'value' => 0]);
        DB::table('document_sequences')->where('scope', 'customer-identity')->increment('value');

        $matches = collect();
        if ($lead->email || $lead->phone) {
            $matches = DB::table('customers')->where(function ($query) use ($lead): void {
                if ($lead->email) {
                    $query->orWhere('email', $lead->email);
                }
                if ($lead->phone) {
                    $query->orWhere('phone', $lead->phone);
                }
            })->limit(2)->pluck('id');
        }
        abort_if($matches->count() > 1, 409, 'Kontak cocok dengan beberapa customer.');
        $id = $matches->first() ?? $this->documents->create('customers', [
            'name' => $lead->name, 'contact' => $lead->contact, 'email' => $lead->email, 'phone' => $lead->phone,
        ]);
        $this->documents->update('leads', $lead->id, ['customer_id' => $id]);
        $this->audit->record($actor, 'lead.convert', 'leads', $lead->id, after: ['customer_id' => $id]);

        return $id;
    }

    public function changeQuote(int $id, string $action, ?string $evidence, int $actor): void
    {
        DB::transaction(function () use ($id, $action, $evidence, $actor): void {
            $quote = $this->documents->lock('quotations', $id);
            [$previous, $next] = match ($action) {
                'send' => ['draft', 'sent'],
                'accept' => ['sent', 'accepted'],
                'reject' => ['sent', 'rejected'],
            };
            if ($quote->status === $next) {
                return;
            }
            abort_unless($quote->status === $previous, 409, 'Status penawaran tidak mendukung aksi ini.');
            abort_if($action !== 'reject' && $quote->valid_until < Documents::today(), 409, 'Masa berlaku penawaran sudah lewat.');

            $fields = ['status' => $next];
            if ($action === 'accept') {
                $fields += ['acceptance' => $evidence, 'accepted_at' => now()];
            }
            $this->documents->update('quotations', $id, $fields);
            $this->audit->record($actor, 'quotation.'.$action, 'quotations', $id, ['status' => $previous], ['status' => $next]);
        }, 5);
    }

    public function convertQuote(int $id, ?string $address, int $actor): int
    {
        return DB::transaction(function () use ($id, $address, $actor): int {
            $quote = $this->documents->lock('quotations', $id);
            $existing = DB::table('sales_orders')->where('quotation_id', $id)->value('id');
            if ($existing) {
                return $existing;
            }
            abort_unless($quote->status === 'accepted', 409, 'Penawaran harus diterima sebelum dikonversi.');
            $customerId = $quote->customer_id;
            if (! $customerId) {
                $customerId = $this->resolveCustomer($this->documents->lock('leads', $quote->lead_id), $actor);
            }
            $fields = [
                'quotation_id' => $id, 'customer_id' => $customerId, 'order_date' => Documents::today(),
                'terms' => $quote->terms, 'notes' => $quote->notes, 'address' => $address,
            ];

            return $this->createDocument('sales_orders', $fields, $this->snapshotLines('quotation_items', 'quotation_id', $id), $actor);
        }, 5);
    }

    public function duplicateOrder(int $id, int $actor): int
    {
        return DB::transaction(function () use ($id, $actor): int {
            $order = $this->documents->lock('sales_orders', $id);
            $lines = $this->snapshotLines('sales_order_items', 'sales_order_id', $id);
            $input = array_map(fn (array $line): array => Arr::only($line, ['product_id', 'description', 'units', 'unit']),
                array_filter($lines, fn (array $line): bool => ! ($line['included_lid'] ?? false)));

            return $this->createDocument('sales_orders', [
                'customer_id' => $order->customer_id, 'address' => $order->address,
                'terms' => $order->terms, 'notes' => $order->notes, 'order_date' => Documents::today(),
            ], $this->linesWithLids($input), $actor);
        }, 5);
    }

    public function reviseQuote(int $id, string $validUntil, int $actor): int
    {
        return DB::transaction(function () use ($id, $validUntil, $actor): int {
            $quote = $this->documents->lock('quotations', $id);
            $revision = $this->createDocument('quotations', [
                'revises_id' => $id, 'version' => $quote->version + 1, 'customer_id' => $quote->customer_id, 'lead_id' => $quote->lead_id,
                'issue_date' => Documents::today(), 'valid_until' => $validUntil,
                'terms' => $quote->terms, 'notes' => $quote->notes,
            ], $this->snapshotLines('quotation_items', 'quotation_id', $id), $actor);

            return $revision;
        }, 5);
    }

    private function snapshotLines(string $table, string $key, int $id): array
    {
        $items = DB::table($table)->where($key, $id)->orderBy('id')->get();
        $exclude = ['id', $key];
        if ($items->isNotEmpty() && property_exists($items->first(), 'included_lid') && ! Documents::supportsLidPackages()) {
            if ($items->contains(fn ($line): bool => ($line->lid_product_id ?? null) !== null || ($line->included_lid ?? false))) {
                throw ValidationException::withMessages(['items' => 'Selesaikan migrasi paket CUP dan LID untuk memproses dokumen ini.']);
            }
            $exclude = [...$exclude, 'included_lid', 'lid_product_id'];
        }

        return $items->map(fn (stdClass $line): array => Arr::except((array) $line, $exclude))->all();
    }

    /** Confirm a draft order; a new order also opens its work orders so production sees it right away. */
    public function confirmOrder(int $id, int $actor, bool $openProduction = true): void
    {
        DB::transaction(function () use ($id, $actor, $openProduction): void {
            $order = $this->documents->lock('sales_orders', $id);
            if ($order->status === 'confirmed') {
                return;
            }
            abort_unless($order->status === 'draft', 409, 'Hanya draft order yang dapat dikonfirmasi.');
            abort_if(($order->offer_status ?? null) === 'rejected', 409, 'Penawaran ditolak customer. Buka lagi penawarannya sebelum dikonfirmasi.');
            $this->stock->reserveOrder($id);
            $this->documents->update('sales_orders', $id, ['status' => 'confirmed', 'confirmed_at' => now()]
                + (Documents::supportsOffers() ? ['offer_status' => 'accepted'] : []));
            $this->audit->record($actor, 'order.confirm', 'sales_orders', $id, ['status' => 'draft'], ['status' => 'confirmed']);
            Crm::orderConfirmed($id);
            if ($openProduction && app(Production::class)->openForOrder($id, $actor) > 0) {
                DB::afterCommit(fn () => app(PushNotifications::class)->orderReady($id, $actor));
            }
        }, 5);
    }

    public static function canReviseStatus(string $type, string $status, bool $canRevise): bool
    {
        return $status === 'draft' || ($type === 'sales_orders' && $canRevise
            && in_array($status, ['confirmed', 'pengerjaan', 'siap_kirim', 'pengantaran', 'selesai'], true));
    }

    public function canReviseOrderItems(stdClass $order): bool
    {
        $items = DB::table('sales_order_items')->where('sales_order_id', $order->id)->select('id');

        return $order->status === 'draft' || ($order->status === 'confirmed'
            && ! DB::table('invoices')->where('sales_order_id', $order->id)->exists()
            && (! DB::table('work_orders')->whereIn('sales_order_item_id', $items)->exists() || app(Production::class)->untouchedForOrder($order->id))
            && ! DB::table('deliveries')->where('sales_order_id', $order->id)->exists());
    }

    public static function canAddOrderItems(string $status): bool
    {
        return self::canReviseStatus('sales_orders', $status, true) && $status !== 'selesai';
    }

    public function addOrderItems(int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $actor): void {
            $order = $this->documents->lock('sales_orders', $id);
            abort_unless(self::canAddOrderItems($order->status), 409, 'Penambahan item tersedia untuk order yang masih terbuka.');
            abort_unless($order->version === (int) $data['version'], 409, 'Dokumen telah diubah. Muat ulang sebelum menambah item.');
            $data['reason'] = filled($data['reason'] ?? null) ? $data['reason'] : 'Item ditambah dari halaman order';

            $previous = DB::table('sales_order_items')->where('sales_order_id', $id)->orderBy('id')->get()
                ->map(fn ($line): array => (array) $line)->all();
            if (in_array(OdooOrders::PLACEHOLDER_SKU, array_column($previous, 'sku'), true)) {
                throw ValidationException::withMessages(['items' => 'Lengkapi rincian order impor yang masih memakai baris total sementara sebelum menambah item.']);
            }
            $savedPairs = array_filter(array_column($previous, 'lid_product_id', 'product_id'));
            $lines = $this->linesWithLids($data['items'], $savedPairs, previousLines: $previous);
            if (in_array(OdooOrders::PLACEHOLDER_SKU, array_column($lines, 'sku'), true)) {
                throw ValidationException::withMessages(['items' => 'Pilih produk dari katalog. Baris total order impor hanya digunakan saat migrasi.']);
            }
            $addedTotal = array_sum(array_column($lines, 'total'));
            $total = $order->total + $addedTotal;
            if ($total > Documents::MAX_DOCUMENT_VALUE) {
                throw ValidationException::withMessages(['items' => 'Total melebihi batas nominal dokumen.']);
            }

            $added = [];
            $pending = [];
            foreach ($lines as $line) {
                $item = DB::table('sales_order_items')->insertGetId(['sales_order_id' => $id] + $line);
                $added[] = $item;
                $pending[] = ['sales_order_item_id' => $item, 'quantity' => $line['quantity']];
            }
            $affected = array_flip(array_column($lines, 'product_id'));
            foreach ($previous as $line) {
                if (isset($affected[$line['product_id']])) {
                    $pending[] = ['sales_order_item_id' => $line['id'], 'quantity' => max(0, $line['quantity'] - $line['net_delivered'] - $line['in_transit'])];
                }
            }
            $this->legacy->ensureCanShip($id, $pending);

            $changes = ['total' => $total, 'version' => $order->version + 1];
            if ($addedTotal > 0) {
                $changes += ['credit_approved_by' => null, 'credit_reason' => null];
            }
            $this->documents->update('sales_orders', $id, $changes);
            if ($order->status !== 'draft') {
                $this->stock->reserveOrder($id, $added);
            }
            $this->audit->record($actor, 'order.items_added', 'sales_orders', $id,
                before: ['number' => $order->number, 'total' => $order->total],
                after: ['total' => $total, 'item_ids' => $added, 'items' => $lines], reason: $data['reason'] ?? null);
            if ($order->status !== 'draft') {
                app(Production::class)->openForOrder($id, $actor);
            }
        }, 5);
    }

    public function revise(string $type, int $id, array $data, bool $confirmedAllowed, int $actor): void
    {
        DB::transaction(function () use ($type, $id, $data, $confirmedAllowed, $actor): void {
            $document = $this->documents->lock($type, $id);
            $quote = $type === 'quotations';
            abort_unless($document->version === (int) $data['version'], 409, 'Dokumen telah diubah. Muat ulang sebelum menyimpan.');
            abort_unless(self::canReviseStatus($type, $document->status, true), 409, 'Status dokumen tidak mendukung revisi.');
            abort_unless(self::canReviseStatus($type, $document->status, $confirmedAllowed), 403);
            if (! $quote && ($data['edit_scope'] ?? null) === 'operational') {
                $this->reviseOrderOperations($document, $data, $actor);

                return;
            }
            if (! $quote && ! $this->canReviseOrderItems($document)) {
                throw ValidationException::withMessages(['items' => 'Order sudah memiliki aktivitas atau dokumen terkait. Buka ulang form untuk mengubah data operasional.']);
            }
            $confirmed = ! $quote && $document->status === 'confirmed';
            $table = $quote ? 'quotation_items' : 'sales_order_items';
            $key = $quote ? 'quotation_id' : 'sales_order_id';
            $original = $this->snapshotLines($table, $key, $id);
            if ($confirmed) {
                if (blank($data['reason'] ?? null)) {
                    throw ValidationException::withMessages(['reason' => 'Isi alasan revisi order terkonfirmasi.']);
                }
                $items = DB::table('sales_order_items')->where('sales_order_id', $id)->select('id');
                $this->stock->releaseOrder($id);
                DB::table('stock_reservations')->whereIn('sales_order_item_id', $items)->delete();
                app(Production::class)->clearUntouched($id, $actor);
            }
            $fields = $quote
                ? ['customer_id', 'lead_id', 'issue_date', 'valid_until', 'terms', 'notes']
                : ['customer_id', 'pic_id', 'order_date', 'requested_on', 'target_on', 'address', 'terms', 'notes', ...self::flagFields()];
            $values = array_replace(array_fill_keys($fields, null), Arr::only($data, $fields));
            if (! $quote) {
                $customer = $this->documents->lock('customers', $values['customer_id']);
                abort_unless($customer->active || $customer->id === $document->customer_id, 409, 'Customer nonaktif.');
                $values['address'] ??= $customer->address;
                $values['pic_id'] ??= $document->pic_id;
                if (array_key_exists('urgent', $values)) {
                    $values['urgent'] = (int) ($values['urgent'] ?? $document->urgent);
                }
                if (blank($values['address'])) {
                    throw ValidationException::withMessages(['address' => 'Isi alamat pengiriman.']);
                }
                if ($confirmed) {
                    $values['credit_approved_by'] = null;
                    $values['credit_reason'] = null;
                }
            }

            $originalPairs = array_column($original, 'lid_product_id', 'product_id');
            $lines = $this->linesWithLids($data['items'], array_filter($originalPairs), array_column($original, 'product_id'));
            $values += ['version' => $document->version + 1, 'total' => array_sum(array_column($lines, 'total'))];
            DB::table($table)->where($key, $id)->delete();
            DB::table($table)->insert(array_map(fn (array $line): array => [$key => $id] + $line, $lines));
            $this->documents->update($type, $id, $values);
            if ($confirmed) {
                $this->stock->reserveOrder($id);
                app(Production::class)->openForOrder($id, $actor);
            }
            $this->audit->record($actor, 'document.revise', $type, $id,
                array_intersect_key((array) $document, $values) + ['items' => $original],
                $values + ['items' => $lines],
                $data['reason'] ?? null);
        }, 5);
    }

    private function reviseOrderOperations(stdClass $order, array $data, int $actor): void
    {
        if (blank($data['reason'] ?? null)) {
            throw ValidationException::withMessages(['reason' => 'Isi alasan perubahan data order.']);
        }
        $changes = Arr::only($data, array_diff(self::ORDER_OPERATIONAL_FIELDS, Documents::supportsOrderFlags() ? [] : ['urgent']));
        if (array_key_exists('urgent', $changes)) {
            $changes['urgent'] = (int) $changes['urgent'];
        }
        if (array_key_exists('pic_id', $changes)) {
            $changes['pic_id'] = $changes['pic_id'] === null ? $order->pic_id : (int) $changes['pic_id'];
        }
        $changes = array_filter($changes, fn ($value, string $field): bool => $value !== $order->{$field}, ARRAY_FILTER_USE_BOTH);
        if ($changes === []) {
            return;
        }

        $changes['version'] = $order->version + 1;
        $this->documents->update('sales_orders', $order->id, $changes);
        if (array_key_exists('address', $changes)) {
            DB::table('deliveries')->where(['sales_order_id' => $order->id, 'status' => 'draft'])
                ->update(['address' => $changes['address'], 'updated_at' => now()]);
        }
        $this->audit->record($actor, 'document.revise', 'sales_orders', $order->id,
            array_intersect_key((array) $order, $changes) + ['number' => $order->number], $changes, $data['reason']);
    }

    /** @param array<int, int> $savedPairs */
    private function linesWithLids(array $input, array $savedPairs = [], array $existingProductIds = [], array $previousLines = []): array
    {
        $lines = $this->documents->lines($input, $existingProductIds);
        if (! Documents::supportsLidPackages()) {
            return $lines;
        }

        $pairs = $savedPairs + DB::table('products')->whereIn('id', array_column($lines, 'product_id'))
            ->whereNotNull('lid_product_id')->pluck('lid_product_id', 'id')->all();
        $needed = [];
        $ordered = [];

        foreach ($lines as &$line) {
            $product = $line['product_id'];
            $lid = $pairs[$product] ?? null;
            $line += ['lid_product_id' => $lid, 'included_lid' => false];
            $ordered[$product] = ($ordered[$product] ?? 0) + $line['quantity'];
            if ($lid !== null) {
                $needed[$lid] = ($needed[$lid] ?? 0) + $line['quantity'];
            }
        }
        unset($line);

        if ($needed === []) {
            return $lines;
        }

        $spare = [];
        foreach ($previousLines as $previous) {
            $remaining = max(0, $previous['quantity'] - $previous['net_delivered'] - $previous['in_transit']);
            $product = $previous['product_id'];
            $spare[$product] = ($spare[$product] ?? 0) + $remaining;
            if (($lid = $previous['lid_product_id'] ?? null) !== null) {
                $spare[$lid] = ($spare[$lid] ?? 0) - $remaining;
            }
        }

        $lids = DB::table('products')->whereIn('id', array_keys($needed))
            ->where(fn ($query) => $query->where('active', true)->orWhereIn('id', $existingProductIds))
            ->whereIn('type', ['raw', 'consumable'])->get(['id', 'sku', 'name'])->keyBy('id');
        foreach ($needed as $lidId => $quantity) {
            $lid = $lids->get($lidId);
            if (! $lid) {
                throw ValidationException::withMessages(['items' => 'Pasangan LID pada produk CUP sudah tidak aktif atau tidak dikelola sebagai stok bahan. Periksa pasangan tutup di Produk.']);
            }
            for ($remaining = $quantity - ($ordered[$lidId] ?? 0) - max(0, $spare[$lidId] ?? 0); $remaining > 0; $remaining -= $pcs) {
                $pcs = min($remaining, 1_000_000_000);
                $lines[] = [
                    'product_id' => $lid->id, 'sku' => $lid->sku, 'name' => $lid->name,
                    'description' => 'Tutup termasuk dalam paket CUP', 'unit' => 'pcs',
                    'units' => $pcs, 'pcs_per_unit' => 1, 'quantity' => $pcs,
                    'unit_price' => 0, 'discount' => 0, 'total' => 0,
                    'lid_product_id' => null, 'included_lid' => true,
                ];
            }
        }

        return $lines;
    }

    public function approveCredit(int $id, string $reason, int $actor): void
    {
        DB::transaction(function () use ($id, $reason, $actor): void {
            $order = $this->documents->lock('sales_orders', $id);
            abort_if(in_array($order->status, ['draft', 'cancelled', 'selesai'], true), 409, 'Order tidak menerima otorisasi kredit.');
            $this->documents->update('sales_orders', $id, ['credit_approved_by' => $actor, 'credit_reason' => $reason]);
            $this->audit->record($actor, 'order.credit_approved', 'sales_orders', $id, reason: $reason);
        }, 5);
    }

    /**
     * Add the stage, invoice, and payment summary of each order to a query over `sales_orders as {alias}`.
     *
     * The system stage follows the documents: dibuat (draft/confirmed), produksi (work started or goods ready),
     * pengantaran (shipped, including delivered but unpaid), selesai (fully delivered and paid). A stage chosen
     * by hand only moves the order forward; documents that are further along always win.
     */
    public static function addOrderSummary(Builder $query, string $alias = 'document'): Builder
    {
        $paid = "(SELECT COALESCE(SUM(paid.paid_amount), 0) FROM invoices as paid WHERE paid.sales_order_id = {$alias}.id AND paid.status = 'posted')";
        $posted = "EXISTS (SELECT 1 FROM invoices as billed WHERE billed.sales_order_id = {$alias}.id AND billed.status = 'posted')";
        $drafted = "EXISTS (SELECT 1 FROM invoices as drafted WHERE drafted.sales_order_id = {$alias}.id AND drafted.status = 'draft')";
        $fullyPaid = "({$alias}.total > 0 AND {$paid} >= {$alias}.total)";
        $system = "CASE WHEN {$alias}.status = 'selesai' AND ({$fullyPaid} OR {$alias}.total = 0) THEN 'selesai'"
            ." WHEN {$alias}.status IN ('pengantaran', 'selesai') THEN 'pengantaran'"
            ." WHEN {$alias}.status IN ('pengerjaan', 'siap_kirim') THEN 'produksi'"
            ." ELSE 'dibuat' END";
        $rank = fn (string $stage): string => "CASE {$stage} WHEN 'selesai' THEN 4 WHEN 'pengantaran' THEN 3 WHEN 'produksi' THEN 2 ELSE 1 END";
        $stage = Documents::supportsOrderFlags()
            ? "CASE WHEN {$alias}.manual_stage IS NOT NULL AND {$rank("{$alias}.manual_stage")} > {$rank("({$system})")} THEN {$alias}.manual_stage ELSE {$system} END"
            : $system;

        return $query
            ->selectRaw("CASE WHEN {$alias}.status = 'cancelled' THEN 'cancelled' ELSE {$stage} END as stage")
            ->selectRaw("{$system} as system_stage")
            ->selectRaw("CASE WHEN {$posted} THEN 'sudah_invoice' WHEN {$drafted} THEN 'invoice_draft' ELSE 'belum_invoice' END as billing_status")
            ->selectRaw("CASE WHEN {$fullyPaid} THEN 'lunas' WHEN {$paid} > 0 THEN 'bayar_sebagian' ELSE 'belum_bayar' END as payment_status")
            ->selectRaw("(SELECT MIN(COALESCE(shipped.delivered_on, shipped.dispatch_on)) FROM deliveries as shipped WHERE shipped.sales_order_id = {$alias}.id AND shipped.status IN ('dispatched', 'delivered')) as shipped_on");
    }

    /**
     * Set the order stage by hand. A draft order is confirmed first when it moves past "Order dibuat".
     */
    public function changeStage(int $id, string $stage, int $actor): void
    {
        abort_unless(Documents::supportsOrderFlags(), 409, 'Ubah tahap belum aktif. Jalankan migrasi database terlebih dahulu.');
        abort_unless(array_key_exists($stage, self::ORDER_STAGES), 422);
        DB::transaction(function () use ($id, $stage, $actor): void {
            $order = $this->documents->lock('sales_orders', $id);
            abort_if($order->status === 'cancelled', 409, 'Order yang dibatalkan tidak memiliki tahap.');
            $summary = self::addOrderSummary(DB::table('sales_orders as document')->where('document.id', $id))->first();
            $ranks = array_flip(array_keys(self::ORDER_STAGES));
            if ($ranks[$stage] < $ranks[$summary->system_stage]) {
                throw ValidationException::withMessages(['stage' => 'Tahap tidak bisa mundur ke '.self::ORDER_STAGES[$stage].' karena dokumen order sudah di tahap '.self::ORDER_STAGES[$summary->system_stage].'.']);
            }
            if ($order->status === 'draft' && $stage !== 'dibuat') {
                $this->confirmOrder($id, $actor);
                $order = $this->documents->lock('sales_orders', $id);
            }
            $manual = $stage === $summary->system_stage ? null : $stage;
            if ($manual === $order->manual_stage) {
                return;
            }
            $this->documents->update('sales_orders', $id, ['manual_stage' => $manual, 'version' => $order->version + 1]);
            $this->audit->record($actor, 'order.stage', 'sales_orders', $id, ['stage' => $summary->stage], ['stage' => $stage]);
        }, 5);
    }

    /**
     * Why an order cannot be deleted, or null when it can. Orders with production, delivery, invoice,
     * or imported history keep their trail and must be cancelled instead.
     */
    /**
     * Why an order cannot be deleted, or null when it can. Like Odoo, a salesperson only deletes orders
     * that are still draft or already cancelled: a confirmed order is cancelled first.
     */
    public static function deleteBlocker(int $id): ?string
    {
        $items = DB::table('sales_order_items')->where('sales_order_id', $id)->select('id');

        return match (true) {
            // Confirmed orders are records: they are cancelled, never removed. Only drafts can be deleted.
            ($status = DB::table('sales_orders')->where('id', $id)->value('status')) === 'cancelled' => 'sudah dibatalkan dan disimpan sebagai riwayat',
            $status !== 'draft' => 'sudah dikonfirmasi',
            DB::table('invoices')->where('sales_order_id', $id)->exists() => 'sudah punya invoice',
            DB::table('deliveries')->where('sales_order_id', $id)->exists() => 'sudah punya surat jalan',
            DB::table('work_orders')->whereIn('sales_order_item_id', $items)->exists() => 'sudah punya work order',
            DB::table('odoo_history_records')->where('sales_order_id', $id)->exists() => 'terhubung dengan riwayat order lama',
            default => null,
        };
    }

    /**
     * Permanently delete a draft order, releasing its stock reservations. Confirmed orders can only be cancelled.
     *
     * @return string The deleted order number.
     */
    public function deleteOrder(int $id, int $actor): string
    {
        return DB::transaction(function () use ($id, $actor): string {
            $order = $this->documents->lock('sales_orders', $id);
            if ($blocker = self::deleteBlocker($id)) {
                throw ValidationException::withMessages(['order' => "Order {$order->number} {$blocker}, jadi tidak bisa dihapus.".($order->status === 'cancelled' ? '' : ' Batalkan order sebagai gantinya.')]);
            }
            $this->stock->releaseOrder($id);
            $items = DB::table('sales_order_items')->where('sales_order_id', $id)->select('id');
            DB::table('stock_reservations')->whereIn('sales_order_item_id', $items)->delete();
            DB::table('repeat_reminders')->where('sales_order_id', $id)->delete();
            DB::table('sales_order_items')->where('sales_order_id', $id)->delete();
            DB::table('sales_orders')->where('id', $id)->delete();
            $this->audit->record($actor, 'order.delete', 'sales_orders', $id, ['number' => $order->number, 'status' => $order->status, 'total' => $order->total]);

            return $order->number;
        }, 5);
    }

    /**
     * Change or remove one order line from the order page. Orders without production, delivery, or invoice
     * documents go through a full revision so package LIDs and reservations are rebuilt. Running orders change the
     * single line: a line already produced or shipped keeps its product and cannot drop below what has left the
     * warehouse, and it cannot be removed.
     *
     * @param  array{product_id?: int|string, unit?: string, units?: int|string, unit_price?: int|string}|null  $input  null removes the line.
     */
    public function changeOrderLine(int $id, int $lineId, int $version, ?array $input, bool $canRevise, int $actor): void
    {
        $order = DB::table('sales_orders')->find($id);
        abort_unless($order, 404);
        abort_unless(self::canReviseStatus('sales_orders', $order->status, $canRevise), 403);
        abort_if($order->status === 'cancelled', 409, 'Order yang dibatalkan tidak bisa diubah.');
        $line = DB::table('sales_order_items')->where(['id' => $lineId, 'sales_order_id' => $id])->first();
        abort_unless($line, 404);
        if ($line->included_lid ?? false) {
            throw ValidationException::withMessages(['items' => 'Tutup paket CUP mengikuti jumlah CUP. Ubah baris CUP-nya.']);
        }

        if ($this->canReviseOrderItems($order)) {
            $lines = DB::table('sales_order_items')->where('sales_order_id', $id)->where(fn ($query) => Documents::supportsLidPackages()
                ? $query->where('included_lid', false) : $query)->orderBy('id')->get()
                ->reject(fn ($saved): bool => $input === null && $saved->id === $lineId)
                ->map(fn ($saved): array => $saved->id === $lineId ? [
                    'product_id' => (int) $input['product_id'], 'unit' => $input['unit'] ?? 'pcs', 'units' => (int) $input['units'],
                    'unit_price' => (int) $input['unit_price'], 'discount' => (int) $input['product_id'] === $saved->product_id ? (int) $saved->discount : 0,
                    'description' => (int) $input['product_id'] === $saved->product_id ? $saved->description : null,
                ] : [
                    'product_id' => $saved->product_id, 'unit' => $saved->unit, 'units' => $saved->units,
                    'unit_price' => $saved->unit_price, 'discount' => $saved->discount, 'description' => $saved->description,
                ])->values()->all();
            if ($lines === []) {
                throw ValidationException::withMessages(['items' => 'Order harus memiliki minimal satu item. Hapus order bila tidak jadi dipesan.']);
            }
            $this->revise('sales_orders', $id, Arr::only((array) $order, ['customer_id', 'pic_id', 'order_date', 'requested_on', 'target_on', 'address', 'terms', 'notes', ...self::flagFields()]) + [
                'version' => $version, 'items' => $lines, 'reason' => $input === null ? 'Item dihapus dari halaman order' : 'Item diubah dari halaman order',
            ], true, $actor);

            return;
        }

        DB::transaction(function () use ($id, $lineId, $input, $version, $actor): void {
            $order = $this->documents->lock('sales_orders', $id);
            abort_unless($order->version === $version, 409, 'Dokumen telah diubah. Muat ulang sebelum menyimpan.');
            $line = $this->documents->lock('sales_order_items', $lineId);
            $reservation = DB::table('stock_reservations')->where('sales_order_item_id', $lineId)->first();
            // Untouched work orders of this line are made again for the new quantity below.
            $reopen = DB::table('work_orders')->where('sales_order_item_id', $lineId)->exists()
                && app(Production::class)->dropUntouchedForItem($lineId, $actor);
            $linked = DB::table('work_orders')->where('sales_order_item_id', $lineId)->exists()
                || DB::table('delivery_items')->where('sales_order_item_id', $lineId)->exists()
                || ($reservation->issued ?? 0) > 0;
            $shipped = $line->net_delivered + $line->in_transit;
            $lid = Documents::supportsLidPackages() && $line->lid_product_id !== null
                ? DB::table('sales_order_items')->where(['sales_order_id' => $id, 'product_id' => $line->lid_product_id, 'included_lid' => true])->first() : null;

            if ($input === null) {
                if ($linked) {
                    throw ValidationException::withMessages(['items' => "{$line->name} sudah diproduksi atau dikirim, jadi tidak bisa dihapus. Kurangi jumlahnya saja."]);
                }
                if (DB::table('sales_order_items')->where('sales_order_id', $id)->where('id', '!=', $lineId)->where(fn ($query) => Documents::supportsLidPackages()
                    ? $query->where('included_lid', false) : $query)->doesntExist()) {
                    throw ValidationException::withMessages(['items' => 'Order harus memiliki minimal satu item.']);
                }
                $this->releaseLine($lineId, true);
                DB::table('sales_order_items')->where('id', $lineId)->delete();
                $this->resizeIncludedLid($lid, -$line->quantity);
                $after = null;
            } else {
                $productId = (int) $input['product_id'];
                if ($linked && $productId !== $line->product_id) {
                    throw ValidationException::withMessages(['items' => "{$line->name} sudah diproduksi atau dikirim, jadi produknya tidak bisa diganti. Tambahkan item baru untuk produk lain."]);
                }
                [$snapshot] = $this->documents->lines([[
                    'product_id' => $productId, 'unit' => $input['unit'] ?? 'pcs', 'units' => (int) $input['units'],
                    'unit_price' => (int) $input['unit_price'], 'discount' => $productId === $line->product_id ? (int) $line->discount : 0,
                    'description' => $productId === $line->product_id ? $line->description : null,
                ]], [$line->product_id]);
                if ($snapshot['quantity'] < $shipped) {
                    throw ValidationException::withMessages(['items' => "Jumlah {$line->name} tidak bisa kurang dari ".number_format($shipped, 0, ',', '.').' pcs yang sudah dikirim.']);
                }
                $this->releaseLine($lineId, $productId !== $line->product_id);
                if ($productId === $line->product_id) {
                    DB::table('stock_reservations')->where('sales_order_item_id', $lineId)->update(['needed' => $snapshot['quantity']]);
                }
                DB::table('sales_order_items')->where('id', $lineId)->update($snapshot);
                $this->resizeIncludedLid($lid, $productId === $line->product_id ? $snapshot['quantity'] - $line->quantity : -$line->quantity);
                if ($order->status !== 'draft') {
                    $this->stock->reserveOrder($id, [$lineId]);
                }
                $after = $snapshot;
            }

            $total = (int) DB::table('sales_order_items')->where('sales_order_id', $id)->sum('total');
            if ($total > Documents::MAX_DOCUMENT_VALUE) {
                throw ValidationException::withMessages(['items' => 'Total melebihi batas nominal dokumen.']);
            }
            $this->documents->update('sales_orders', $id, ['total' => $total, 'version' => $order->version + 1]);
            if (in_array($order->status, ['pengerjaan', 'siap_kirim', 'pengantaran', 'selesai'], true)) {
                $this->refreshFulfillment($id);
            }
            if ($reopen) {
                app(Production::class)->openForOrder($id, $actor);
            }
            $this->audit->record($actor, $after === null ? 'order.item_deleted' : 'order.items_updated', 'sales_orders', $id,
                ['number' => $order->number, 'total' => $order->total, 'item' => (array) $line], ['total' => $total, 'item' => $after], 'Diubah dari halaman order');
        }, 5);
    }

    /** Free the stock held for one order line; drop the reservation row when the line goes away or changes product. */
    private function releaseLine(int $lineId, bool $drop): void
    {
        $reservation = DB::table('stock_reservations')->where('sales_order_item_id', $lineId)->first();
        if (! $reservation) {
            return;
        }
        DB::table('stock_balances')->where('id', $reservation->stock_balance_id)->decrement('reserved', $reservation->held);
        $drop
            ? DB::table('stock_reservations')->where('id', $reservation->id)->delete()
            : DB::table('stock_reservations')->where('id', $reservation->id)->update(['held' => 0]);
    }

    /** Keep the free LID line of a CUP package in step with the CUP quantity. */
    private function resizeIncludedLid(?object $lid, int $change): void
    {
        if (! $lid || $change === 0) {
            return;
        }
        $quantity = max($lid->net_delivered + $lid->in_transit, $lid->quantity + $change);
        $linked = DB::table('delivery_items')->where('sales_order_item_id', $lid->id)->exists();
        $this->releaseLine($lid->id, $quantity === 0 && ! $linked);
        if ($quantity === 0 && ! $linked) {
            DB::table('sales_order_items')->where('id', $lid->id)->delete();

            return;
        }
        DB::table('stock_reservations')->where('sales_order_item_id', $lid->id)->update(['needed' => $quantity]);
        DB::table('sales_order_items')->where('id', $lid->id)->update(['units' => $quantity, 'quantity' => $quantity]);
        if (DB::table('sales_orders')->where('id', $lid->sales_order_id)->value('status') !== 'draft') {
            $this->stock->reserveOrder($lid->sales_order_id, [$lid->id]);
        }
    }

    /**
     * Save the order header edited on the order page. Customer and order date change only while the order
     * has no production, delivery, or invoice documents.
     */
    public function updateOrderDetails(int $id, array $data, bool $canRevise, int $actor): void
    {
        DB::transaction(function () use ($id, $data, $canRevise, $actor): void {
            $order = $this->documents->lock('sales_orders', $id);
            abort_unless(self::canReviseStatus('sales_orders', $order->status, $canRevise), 403);
            abort_unless($order->version === (int) $data['version'], 409, 'Dokumen telah diubah. Muat ulang sebelum menyimpan.');
            $fields = ['requested_on', 'address', 'notes', ...self::flagFields()];
            if ($order->status === 'draft' && Documents::supportsOffers()) {
                $fields[] = 'valid_until';
            }
            if ($this->canReviseOrderItems($order)) {
                $fields = [...$fields, 'customer_id', 'order_date'];
            }
            $changes = Arr::only($data, $fields);
            if (isset($changes['customer_id'])) {
                $changes['customer_id'] = (int) $changes['customer_id'];
                $customer = $this->documents->lock('customers', $changes['customer_id']);
                abort_unless($customer->active || $customer->id === $order->customer_id, 409, 'Pelanggan nonaktif.');
                if (blank($changes['address'] ?? null) && $customer->id !== $order->customer_id) {
                    $changes['address'] = $customer->address;
                }
            }
            if (array_key_exists('address', $changes) && blank($changes['address'])) {
                throw ValidationException::withMessages(['address' => 'Isi alamat pengiriman.']);
            }
            if (array_key_exists('urgent', $changes)) {
                $changes['urgent'] = (int) $changes['urgent'];
            }
            $changes = array_filter($changes, fn ($value, string $field): bool => $value != $order->{$field}, ARRAY_FILTER_USE_BOTH);
            if ($changes === []) {
                return;
            }
            $this->documents->update('sales_orders', $id, $changes + ['version' => $order->version + 1]);
            if (array_key_exists('address', $changes)) {
                DB::table('deliveries')->where(['sales_order_id' => $id, 'status' => 'draft'])->update(['address' => $changes['address'], 'updated_at' => now()]);
            }
            $this->audit->record($actor, 'document.revise', 'sales_orders', $id,
                array_intersect_key((array) $order, $changes) + ['number' => $order->number], $changes, 'Diubah dari halaman order');
        }, 5);
    }

    /**
     * Payment due date: the payment term counted from the first shipment, or null before shipping.
     */
    public static function paymentDueOn(?string $shippedOn): ?string
    {
        return $shippedOn === null ? null : CarbonImmutable::parse($shippedOn)->addDays(self::PAYMENT_TERM_DAYS)->toDateString();
    }

    /** @return list<string> */
    private static function offerFields(): array
    {
        return Documents::supportsOffers() ? ['valid_until'] : [];
    }

    /**
     * Where a draft order stands as a quotation: draft, sent, rejected or expired; accepted once confirmed.
     */
    public static function offerStatus(stdClass $order): ?string
    {
        if (! property_exists($order, 'offer_status') || $order->status === 'cancelled') {
            return null;
        }
        if ($order->status !== 'draft') {
            return $order->offer_status === 'accepted' ? 'accepted' : null;
        }
        if ($order->offer_status === 'rejected') {
            return 'rejected';
        }
        if ($order->valid_until && $order->valid_until < Documents::today()) {
            return 'expired';
        }

        return $order->offer_status === 'sent' ? 'sent' : 'draft';
    }

    /**
     * Marks a draft order's offer as sent to the customer, rejected by them, or open again.
     */
    public function offerAction(int $id, string $action, int $actor): void
    {
        DB::transaction(function () use ($id, $action, $actor): void {
            $order = $this->documents->lock('sales_orders', $id);
            abort_unless($order->status === 'draft', 409, 'Penawaran hanya bisa diubah selama order masih draft.');
            $next = match ($action) {
                'sent' => 'sent',
                'rejected' => 'rejected',
                'reopen' => $order->offer_sent_at ? 'sent' : null,
            };
            abort_if($action === 'reopen' && $order->offer_status !== 'rejected', 409, 'Penawaran tidak sedang ditolak.');
            $changes = ['offer_status' => $next];
            if ($action === 'sent') {
                $changes['offer_sent_at'] = now();
            }
            if ($action === 'reopen' && $order->valid_until && $order->valid_until < Documents::today()) {
                $changes['valid_until'] = CarbonImmutable::parse(Documents::today())->addDays(Documents::OFFER_DAYS)->toDateString();
            }
            $this->documents->update('sales_orders', $id, $changes + ['version' => $order->version + 1]);
            $this->audit->record($actor, 'offer.'.$action, 'sales_orders', $id, ['offer_status' => $order->offer_status], ['offer_status' => $next]);
        }, 5);
    }

    private static function flagFields(): array
    {
        return Documents::supportsOrderFlags() ? ['urgent'] : [];
    }

    public function refreshFulfillment(int $id): void
    {
        $items = DB::table('sales_order_items')->where('sales_order_id', $id);
        $complete = ! (clone $items)->whereColumn('net_delivered', '<', 'quantity')->exists();
        $progress = (clone $items)->where(fn ($query) => $query->where('net_delivered', '>', 0)->orWhere('in_transit', '>', 0))->exists();
        $hasFinished = DB::table('stock_balances as balance')->join('locations as location', 'location.id', '=', 'balance.location_id')
            ->where('location.code', 'finished')->where('balance.on_hand', '>', 0)
            ->whereIn('balance.lot_key', (clone $items)->select('id'))->exists();
        $status = $complete ? 'selesai' : ($progress ? 'pengantaran' : ($hasFinished ? 'siap_kirim' : 'pengerjaan'));
        $saved = DB::table('sales_orders')->where('id', $id)->first(['completed_at']);
        $this->documents->update('sales_orders', $id, [
            'status' => $status, 'completed_at' => $complete ? ($saved->completed_at ?? now()) : null,
        ]);
        if ($complete) {
            $this->stock->releaseOrder($id);
        }
    }

    public function deleteDraftQuote(int $id, int $actor): string
    {
        return DB::transaction(function () use ($id, $actor): string {
            $quote = $this->documents->lock('quotations', $id);
            abort_unless($quote->status === 'draft', 409, 'Hanya draft penawaran yang bisa dihapus.');
            abort_if(DB::table('sales_orders')->where('quotation_id', $id)->exists()
                || DB::table('quotations')->where('revises_id', $id)->exists(), 409, 'Penawaran sudah memiliki dokumen terkait.');
            DB::table('quotation_items')->where('quotation_id', $id)->delete();
            DB::table('quotations')->where('id', $id)->delete();
            $this->audit->record($actor, 'quotation.delete', 'quotations', $id, before: ['number' => $quote->number, 'status' => $quote->status, 'total' => $quote->total]);

            return $quote->number;
        }, 5);
    }

    /** Whether rejecting this order also touches production, deliveries or posted invoices (owner/admin only). */
    public static function rejectNeedsControl(int $id): bool
    {
        return DB::table('invoices')->where('sales_order_id', $id)->where('status', 'posted')->exists()
            || DB::table('deliveries')->where('sales_order_id', $id)->where('status', '!=', 'draft')->exists()
            || DB::table('work_orders')->join('sales_order_items as item', 'item.id', '=', 'work_orders.sales_order_item_id')
                ->where('item.sales_order_id', $id)->whereNotIn('work_orders.status', ['waiting_design', 'queued', 'cancelled'])->exists();
    }

    /**
     * Reject ("Ditolak") an order in one step. It stays in the order list as history. Draft delivery notes are removed,
     * unfinished work orders stop, unpaid invoices are rejected too, held stock is freed, and finished goods made for the
     * order go to the warehouse stock ($finishedGoods = 'stock') or are written off as reject ('reject').
     * Goods on the road, goods the customer kept, and money already paid must be dealt with first.
     */
    public function cancelOrder(int $id, string $reason, int $actor, string $finishedGoods = 'stock'): void
    {
        DB::transaction(function () use ($id, $reason, $actor, $finishedGoods): void {
            $order = $this->documents->lock('sales_orders', $id);
            if ($order->status === 'cancelled') {
                return;
            }
            $stop = fn (string $message) => throw ValidationException::withMessages(['reject' => $message]);
            $deliveries = DB::table('deliveries')->where('sales_order_id', $id)->get();
            if ($on = $deliveries->firstWhere('status', 'dispatched')) {
                $stop('Surat jalan '.$on->number.' masih dalam pengantaran. Buka surat jalannya, tekan "Barang kembali dari transit", lalu tolak order.');
            }
            foreach ($deliveries->where('status', 'delivered') as $done) {
                if (DB::table('delivery_items')->where('delivery_id', $done->id)->whereColumn('returned', '<', 'quantity')->exists()) {
                    $stop('Barang di surat jalan '.$done->number.' sudah diterima customer. Catat dulu "Retur customer" untuk semua barangnya, lalu tolak order.');
                }
            }
            $invoices = DB::table('invoices')->where('sales_order_id', $id)->whereIn('status', ['draft', 'posted'])->orderBy('id')->get();
            foreach ($invoices as $invoice) {
                if ($invoice->status === 'posted' && ($blocked = Billing::rejectBlocker($invoice))) {
                    $stop($blocked);
                }
            }
            $works = DB::table('work_orders as work')->join('sales_order_items as item', 'item.id', '=', 'work.sales_order_item_id')
                ->where('item.sales_order_id', $id)->orderBy('work.id')->get(['work.*']);
            foreach ($works as $work) {
                if ($work->status === 'in_progress' && ($work->issued > 0
                    || DB::table('work_materials')->where('work_order_id', $work->id)->where('issued', '>', 0)->exists()
                    || DB::table('production_cost_entries')->where('work_order_id', $work->id)->exists())) {
                    $stop('Work order '.$work->number.' sudah mengambil bahan. Isi "Selesaikan produksi" di work order itu dulu, lalu tolak order.');
                }
            }

            $date = Documents::today();
            foreach ($deliveries->where('status', 'draft') as $draft) {
                app(Delivery::class)->deleteDraft($draft->id, $actor);
            }
            foreach ($works->whereIn('status', ['waiting_design', 'queued', 'in_progress']) as $work) {
                $this->documents->update('work_orders', $work->id, ['status' => 'cancelled']);
                $this->audit->record($actor, 'production.cancel', 'work_orders', $work->id, ['status' => $work->status], ['status' => 'cancelled'], $reason);
            }
            foreach ($invoices as $invoice) {
                app(Billing::class)->rejectInvoice($invoice->id, $reason, $actor);
            }
            $this->stock->releaseOrder($id);
            $this->moveFinishedGoods($id, $finishedGoods === 'reject', $date, $actor);
            $this->documents->update('sales_orders', $id, ['status' => 'cancelled']);
            $this->audit->record($actor, 'order.cancel', 'sales_orders', $id, ['status' => $order->status], ['status' => 'cancelled'], $reason);
        }, 5);
    }

    /** Finished goods made for a rejected order: into the warehouse stock, or written off as reject. */
    private function moveFinishedGoods(int $orderId, bool $writeOff, string $date, int $actor): void
    {
        $ledger = app(Ledger::class);
        $balances = DB::table('stock_balances as balance')->join('sales_order_items as item', 'item.id', '=', 'balance.lot_key')
            ->where('balance.location_id', $this->stock->location('finished'))->where('item.sales_order_id', $orderId)
            ->where('balance.on_hand', '>', 0)->orderBy('balance.id')->get(['balance.*', 'item.product_id as item_product']);
        $total = 0;
        foreach ($balances as $balance) {
            $source = ['source_type' => 'sales_orders', 'source_id' => $orderId, 'source_line_id' => $balance->lot_key, 'effective_on' => $date, 'actor_id' => $actor];
            $value = $this->stock->movement($balance->id, -(int) $balance->on_hand, null, (int) $balance->reserved, $source + ['event' => 'rejected_order_out']);
            $target = $writeOff ? $this->stock->balance($balance->product_id, $this->stock->location('quarantine'), $balance->lot_key)
                : $this->stock->balance($balance->product_id, $this->stock->location('raw'));
            $this->stock->movement($target->id, (int) $balance->on_hand, $writeOff ? 0 : $value, 0, $source + ['event' => $writeOff ? 'rejected_order_reject' : 'rejected_order_stock']);
            $total += $value;
        }
        if ($total > 0) {
            $ledger->post('sales_orders', $orderId, 'reject_goods', $date, $actor, [
                [$ledger->account($writeOff ? 'reject' : 'inventory'), $total], [$ledger->account('finished'), -$total],
            ]);
        }
    }
}
