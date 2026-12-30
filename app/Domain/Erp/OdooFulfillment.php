<?php

namespace App\Domain\Erp;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OdooFulfillment
{
    private const DATASET = 'migration.sales_order_detail';

    private array $archives = [];

    private ?array $baseline = null;

    public function __construct(private OdooHistory $history) {}

    public function details(string $reference): array
    {
        return $this->source($reference)[2];
    }

    /** @param array<array{sales_order_item_id: int, quantity: int}> $requested */
    public function report(int $orderId, array $requested = []): ?array
    {
        $reference = DB::table('odoo_history_records')->where(['dataset' => 'sale.order', 'sales_order_id' => $orderId])->value('reference');
        if ($reference === null) {
            return null;
        }

        [$historical, $source] = $this->source($reference);
        $items = DB::table('sales_order_items as item')
            ->join('products as product', 'product.id', '=', 'item.product_id')
            ->leftJoin('odoo_history_records as imported', fn ($join) => $join->on('imported.product_id', '=', 'product.id')->where('imported.dataset', 'product.product'))
            ->where('item.sales_order_id', $orderId)->orderBy('item.id')
            ->get(['item.id', 'item.sku', 'item.name', 'item.net_delivered', 'item.in_transit', 'product.name as catalog_name', 'imported.reference']);
        $requested = array_column($requested, 'quantity', 'sales_order_item_id');
        $keys = [];
        $inErp = [];
        $toSend = [];
        foreach ($items as $item) {
            foreach ([$item->reference, $item->name, $item->catalog_name] as $name) {
                $key = $this->productKey((string) $name);
                if (isset($historical[$key])) {
                    $keys[$item->id] = $key;
                    $inErp[$key] = ($inErp[$key] ?? 0) + $item->net_delivered + $item->in_transit;
                    $toSend[$key] = ($toSend[$key] ?? 0) + ($requested[$item->id] ?? 0);

                    break;
                }
            }
        }

        $limits = [];
        $errors = [];
        foreach ($items as $item) {
            $key = $keys[$item->id] ?? null;
            $line = $key === null ? null : $historical[$key];
            $remaining = $line === null ? null : max(0, $line['ordered'] - $line['shipped'] - $inErp[$key]);
            $limits[$item->id] = ['sku' => $item->sku, 'ordered' => $line['ordered'] ?? null, 'shipped' => $line['shipped'] ?? null, 'remaining' => $remaining,
                'product_key' => $key, 'erp_sent' => $inErp[$key] ?? 0];
            if (($requested[$item->id] ?? 0) <= 0) {
                continue;
            }
            if ($remaining === null) {
                $errors[] = $reference.' · '.$item->sku.': riwayat jumlah terkirim belum dapat dicocokkan dengan XLSX.';
            } elseif ($toSend[$key] > $remaining) {
                $errors[] = $reference.' · '.$item->sku.': riwayat order lama mencatat '.number_format($line['shipped'], 0, ',', '.')
                    .' pcs terkirim. Sisa yang dapat dikirim '.number_format($remaining, 0, ',', '.').' pcs.';
            }
        }

        return ['reference' => $reference, 'source' => $source, 'items' => $limits, 'errors' => array_values(array_unique($errors))];
    }

    /**
     * Whether every order item no longer needs production or delivery, counting quantities
     * already shipped in the legacy system. An item whose legacy history cannot be matched keeps the step open.
     *
     * @param  iterable<object{id: int, quantity: int, net_delivered: int, in_transit: int}>  $items
     * @param  array{items: array<int, array{remaining: ?int}>}|null  $legacyFulfillment
     * @return array{produced: bool, delivered: bool}
     */
    public static function orderProgress(iterable $items, ?array $legacyFulfillment): array
    {
        $produced = true;
        $delivered = true;
        $counted = 0;
        foreach ($items as $item) {
            $counted++;
            $open = $legacyFulfillment !== null
                ? ($legacyFulfillment['items'][$item->id]['remaining'] ?? null)
                : $item->quantity - $item->net_delivered - $item->in_transit;
            if ($open === null || $open > 0) {
                $produced = false;
            }
            if ($open !== 0 || $item->in_transit > 0) {
                $delivered = false;
            }
        }

        return ['produced' => $counted > 0 && $produced, 'delivered' => $counted > 0 && $delivered];
    }

    public function ensureCanShip(int $orderId, array $items): void
    {
        $errors = $this->report($orderId, $items)['errors'] ?? [];
        if ($errors !== []) {
            throw ValidationException::withMessages(['legacy_stock' => $errors]);
        }
    }

    private function source(string $reference): array
    {
        $batches = DB::table('import_batches')->where(['dataset' => self::DATASET, 'status' => 'published'])->latest('id')->pluck('id');
        foreach ($batches as $batch) {
            $this->archives[$batch] ??= $this->archive($batch);
            [$orders, $details] = $this->archives[$batch];
            if (isset($orders[$reference])) {
                return [$orders[$reference], 'Rincian dari workbook order lama', $details[$reference] ?? []];
            }
        }

        if ($this->baseline === null) {
            $path = database_path('odoo-fulfillment-2026-12-14.json');
            $this->baseline = is_file($path) ? json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR) : [];
        }

        $orders = $this->baseline['orders'] ?? [];

        return [$orders[$reference] ?? [], isset($orders[$reference]) ? 'Workbook order lama 14 Desember 2026' : null,
            $this->baseline['details'][$reference] ?? []];
    }

    private function archive(int $batch): array
    {
        $orders = [];
        $details = [];
        foreach (DB::table('import_rows')->where('import_batch_id', $batch)->cursor() as $row) {
            $data = $this->history->decode($row->encrypted_payload);
            $reference = trim((string) ($data['no_order'] ?? ''));
            $product = $this->productKey((string) ($data['produk'] ?? ''));
            if ($reference !== '' && (($data['jenis'] ?? 'produk') === 'produk' || filled($data['subtotal'] ?? null))) {
                $details[$reference][] = array_intersect_key($data, array_flip(['produk', 'deskripsi', 'qty', 'harga_satuan', 'subtotal', 'qty_terkirim']));
            }
            if ($reference === '' || $product === '' || ($data['jenis'] ?? 'produk') !== 'produk') {
                continue;
            }
            $orders[$reference] ??= [];
            $ordered = $this->quantity($data['qty'] ?? null);
            $shipped = $this->quantity($data['qty_terkirim'] ?? null);
            if ($ordered === null || $shipped === null || $shipped > $ordered) {
                $orders[$reference][$product] = null;

                continue;
            }
            if (! array_key_exists($product, $orders[$reference]) || $orders[$reference][$product] !== null) {
                $line = $orders[$reference][$product] ?? ['ordered' => 0, 'shipped' => 0];
                $orders[$reference][$product] = ['ordered' => $line['ordered'] + $ordered, 'shipped' => $line['shipped'] + $shipped];
            }
        }

        return [$orders, $details];
    }

    private function productKey(string $name): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', ' ', trim($name)) ?? '');
    }

    private function quantity(?string $value): ?int
    {
        try {
            $quantity = BigDecimal::of(trim((string) $value))->toInt();

            return $quantity >= 0 && $quantity <= 10_000_000_000 ? $quantity : null;
        } catch (MathException) {
            return null;
        }
    }
}
