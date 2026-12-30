<?php

namespace App\Domain\Erp;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use stdClass;

/**
 * Moves imported Odoo sales orders into native, confirmed sales orders.
 *
 * Odoo's sale.order export carries only document totals, so each moved order gets one
 * service line holding the Odoo total until the detailed lines are available.
 */
class OdooOrders
{
    public const PLACEHOLDER_SKU = 'SO-TOTAL';

    public function __construct(private OdooHistory $imports, private Sales $sales, private Documents $documents, private Audit $audit) {}

    /**
     * @return Collection<int, array{reference: string, customer: string, order_date: string, total: int}>
     */
    public function pending(string $from): Collection
    {
        return $this->candidates($from)->get()->map(fn (stdClass $record): array => [
            'reference' => $record->reference,
            'customer' => $record->name,
            'order_date' => substr($record->recorded_at, 0, 10),
            'total' => $this->total($record),
        ]);
    }

    /**
     * @return array<string, string> Odoo reference mapped to the new sales order number.
     */
    public function move(string $from, int $actor): array
    {
        return $this->activate($this->candidates($from)->pluck('imported.id')->all(), $actor);
    }

    /**
     * Turn the chosen old orders into confirmed orders in one go, each with one line holding the old total, so they can
     * be invoiced and paid at once. Orders already active are skipped; an order whose customer is not linked yet gets the
     * customer with that name (made when missing).
     *
     * @param  array<int, int>  $recordIds
     * @return array<string, string> Old reference mapped to the new order number.
     */
    public function activate(array $recordIds, int $actor): array
    {
        return DB::transaction(function () use ($recordIds, $actor): array {
            $product = $this->placeholderProduct($actor);
            $moved = [];
            $records = $this->imports->salesRecords(false)->join('import_rows as source', 'source.id', '=', 'imported.import_row_id')
                ->whereIn('imported.id', $recordIds)->whereNull('imported.sales_order_id')
                ->orderBy('imported.recorded_at')->orderBy('imported.id')->lockForUpdate()
                ->get(['imported.id', 'imported.reference', 'imported.name', 'imported.customer_id', 'imported.recorded_at', 'source.encrypted_payload']);
            foreach ($records as $record) {
                if ($record->customer_id === null || ! DB::table('customers')->where('id', $record->customer_id)->exists()) {
                    $record->customer_id = $this->imports->customerForName($record->name);
                    DB::table('odoo_history_records')->where('id', $record->id)->update(['customer_id' => $record->customer_id]);
                }
                $total = $this->total($record);
                $customerAddress = DB::table('customers')->where('id', $record->customer_id)->value('address');
                $id = $this->sales->create('sales_orders', [
                    'customer_id' => $record->customer_id,
                    'pic_id' => $actor,
                    'order_date' => substr($record->recorded_at, 0, 10),
                    'address' => filled($customerAddress) ? $customerAddress : 'Alamat belum diisi (order lama '.$record->reference.')',
                    'notes' => 'Order lama '.$record->reference.'. Rincian item belum tersedia.',
                    'items' => [[
                        'product_id' => $product, 'unit' => 'pcs', 'units' => 1, 'unit_price' => $total,
                        'description' => 'Total order '.$record->reference,
                    ]],
                ], $actor);
                $this->sales->confirmOrder($id, $actor, openProduction: false);
                DB::table('odoo_history_records')->where('id', $record->id)->update(['sales_order_id' => $id]);
                $number = DB::table('sales_orders')->where('id', $id)->value('number');
                $this->audit->record($actor, 'import.order_moved', 'sales_orders', $id, after: ['reference' => $record->reference, 'total' => $total]);
                $moved[$record->reference] = $number;
            }

            return $moved;
        }, 5);
    }

    public function saveItems(int $recordId, array $data, int $actor): int
    {
        return DB::transaction(function () use ($recordId, $data, $actor): int {
            $record = $this->imports->salesRecords(false)->where('imported.id', $recordId)->lockForUpdate()->first();
            abort_unless($record, 404);
            if ($record->sales_order_id !== null) {
                return $record->sales_order_id;
            }
            $payload = DB::table('import_rows')->where('id', $record->import_row_id)->value('encrypted_payload');
            abort_unless(hash_equals(hash('sha256', $payload), $data['snapshot']), 409, 'Data impor berubah. Muat ulang halaman sebelum menyimpan rincian.');

            if (mb_strlen($record->reference) > 40) {
                throw ValidationException::withMessages(['items' => 'Referensi order aktif maksimal 40 karakter. Koreksi referensi di bagian Data order.']);
            }
            if (DB::table('sales_orders')->where('number', $record->reference)->exists()) {
                throw ValidationException::withMessages(['items' => 'Referensi order sudah digunakan. Periksa order yang sudah ada sebelum menyimpan rincian.']);
            }
            if (DB::table('products')->where('sku', self::PLACEHOLDER_SKU)->whereIn('id', array_column($data['items'], 'product_id'))->exists()) {
                throw ValidationException::withMessages(['items' => 'Pilih produk dari katalog untuk setiap baris item.']);
            }

            $customer = DB::table('customers')->find($record->customer_id);
            if (! $customer?->active) {
                throw ValidationException::withMessages(['items' => 'Simpan pelanggan aktif lewat bagian Data order sebelum menyimpan item.']);
            }
            $id = $this->sales->create('sales_orders', [
                'number' => $record->reference,
                'customer_id' => $customer->id,
                'order_date' => substr($record->recorded_at, 0, 10),
                'address' => filled($customer->address) ? $customer->address : 'Alamat belum diisi (order lama '.$record->reference.')',
                'notes' => $this->imports->decode($payload)['Aktivitas'] ?? null,
                'items' => $data['items'],
            ], $actor);
            $total = DB::table('sales_orders')->where('id', $id)->value('total');
            if ($total !== (int) $data['expected_total']) {
                throw ValidationException::withMessages(['expected_total' => 'Jumlah dari rincian item adalah Rp'.number_format($total, 0, ',', '.').'. Koreksi baris item atau isi total yang sesuai.']);
            }

            DB::table('odoo_history_records')->where('id', $recordId)->update(['sales_order_id' => $id]);
            $this->sales->confirmOrder($id, $actor, openProduction: false);
            $this->audit->record($actor, 'import.order_moved', 'sales_orders', $id,
                after: ['reference' => $record->reference, 'total' => $total, 'imported_record_id' => $recordId], reason: $data['reason']);

            return $id;
        }, 5);
    }

    private function candidates(string $from): Builder
    {
        return $this->imports->salesRecords(false)->join('import_rows as source', 'source.id', '=', 'imported.import_row_id')
            ->whereNull('imported.sales_order_id')->where('imported.recorded_at', '>=', $from.' 00:00:00')
            ->orderBy('imported.recorded_at')->orderBy('imported.id')
            ->select('imported.id', 'imported.reference', 'imported.name', 'imported.customer_id', 'imported.recorded_at', 'source.encrypted_payload');
    }

    private function total(stdClass $record): int
    {
        $raw = (string) ($this->imports->decode($record->encrypted_payload)['Total'] ?? '');
        try {
            $total = BigDecimal::of($raw)->toScale(0)->toInt();
        } catch (MathException) {
            throw new RuntimeException($record->reference.': total order harus berupa rupiah bulat.');
        }
        if ($total <= 0) {
            throw new RuntimeException($record->reference.': total order harus lebih dari nol.');
        }

        return $total;
    }

    private function placeholderProduct(int $actor): int
    {
        $existing = DB::table('products')->where('sku', self::PLACEHOLDER_SKU)->first();
        if ($existing) {
            if (! $existing->active) {
                throw new RuntimeException('Produk '.self::PLACEHOLDER_SKU.' nonaktif.');
            }

            return $existing->id;
        }
        $id = $this->documents->create('products', [
            'sku' => self::PLACEHOLDER_SKU, 'name' => 'Total order (rincian item belum tersedia)', 'type' => 'service', 'sale_price' => 0, 'active' => true,
        ]);
        $this->audit->record($actor, 'create', 'products', $id, after: ['sku' => self::PLACEHOLDER_SKU]);

        return $id;
    }
}
