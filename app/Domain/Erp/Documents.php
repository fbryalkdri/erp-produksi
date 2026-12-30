<?php

namespace App\Domain\Erp;

use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use stdClass;

class Documents
{
    public const MAX_DOCUMENT_VALUE = 1_000_000_000_000_000;

    public static function supportsLidPackages(): bool
    {
        return Schema::hasColumn('products', 'lid_product_id')
            && Schema::hasColumns('quotation_items', ['lid_product_id', 'included_lid'])
            && Schema::hasColumns('sales_order_items', ['lid_product_id', 'included_lid']);
    }

    /**
     * Whether the urgent flag and manual stage of sales orders are migrated.
     */
    public static function supportsOrderFlags(): bool
    {
        return Schema::hasColumns('sales_orders', ['urgent', 'manual_stage']);
    }

    /**
     * Whether draft orders carry the quotation fields (valid until, sent / accepted / rejected).
     */
    public static function supportsOffers(): bool
    {
        static $supported = null;

        return $supported ??= Schema::hasColumns('sales_orders', ['valid_until', 'offer_status', 'offer_sent_at']);
    }

    /** Days a new offer stays valid. */
    public const OFFER_DAYS = 14;

    /** Last order (S00123) and invoice (INV/2026/00130) number of the old system; new documents continue from here. */
    public const LAST_LEGACY_NUMBERS = ['S' => 123, 'INV' => 130];

    public static function today(): string
    {
        return now('Asia/Pontianak')->toDateString();
    }

    public function number(string $prefix, string $date): string
    {
        $period = CarbonImmutable::parse($date)->format('Y/m');
        $scope = $prefix.'/'.$period;

        DB::table('document_sequences')->insertOrIgnore(['scope' => $scope, 'value' => 0]);
        DB::table('document_sequences')->where('scope', $scope)->increment('value');

        return $scope.'/'.str_pad((string) DB::table('document_sequences')->where('scope', $scope)->value('value'), 5, '0', STR_PAD_LEFT);
    }

    /**
     * A running number that never resets, such as P0001 for operational spending or S00124 for sales orders.
     */
    public function serial(string $prefix, int $width = 4): string
    {
        return $prefix.$this->running($prefix, $width);
    }

    /**
     * An invoice number whose year follows the invoice date while the running part never resets, such as INV/2026/00131.
     * Pass the current number when only the date changes, so the invoice keeps its running part.
     */
    public function invoiceNumber(string $date, ?string $current = null): string
    {
        $running = preg_match('~^INV/\d{4}/(\d+)$~', (string) $current, $match) ? $match[1] : $this->running('INV', 5);

        return 'INV/'.CarbonImmutable::parse($date)->format('Y').'/'.$running;
    }

    private function running(string $scope, int $width): string
    {
        DB::table('document_sequences')->insertOrIgnore(['scope' => $scope, 'value' => self::LAST_LEGACY_NUMBERS[$scope] ?? 0]);
        DB::table('document_sequences')->where('scope', $scope)->increment('value');

        return str_pad((string) DB::table('document_sequences')->where('scope', $scope)->value('value'), $width, '0', STR_PAD_LEFT);
    }

    /**
     * A bill number that restarts every month, such as BILL/26-12-01.
     */
    public function billNumber(string $date): string
    {
        $scope = 'BILL/'.CarbonImmutable::parse($date)->format('y-m');

        DB::table('document_sequences')->insertOrIgnore(['scope' => $scope, 'value' => 0]);
        DB::table('document_sequences')->where('scope', $scope)->increment('value');

        return $scope.'-'.str_pad((string) DB::table('document_sequences')->where('scope', $scope)->value('value'), 2, '0', STR_PAD_LEFT);
    }

    public function lock(string $table, int $id): stdClass
    {
        $row = DB::table($table)->where('id', $id)->lockForUpdate()->first();
        abort_unless($row, 404);

        return $row;
    }

    public function create(string $table, array $values): int
    {
        return DB::table($table)->insertGetId($values + ['created_at' => now(), 'updated_at' => now()]);
    }

    public function update(string $table, int $id, array $values): void
    {
        DB::table($table)->where('id', $id)->update($values + ['updated_at' => now()]);
    }

    public function lines(array $lines, array $allowedInactiveProductIds = []): array
    {
        $products = DB::table('products')->whereIn('id', array_column($lines, 'product_id'))
            ->where(fn ($query) => $query->where('active', true)->orWhereIn('id', $allowedInactiveProductIds))
            ->get()->keyBy('id');
        $conversions = DB::table('product_unit_conversions')->whereIn('product_id', $products->keys())->get()->groupBy('product_id');

        $snapshots = array_map(function (array $line) use ($products, $conversions): array {
            $product = $products->get($line['product_id']);
            $unit = $line['unit'] ?? 'pcs';
            $factor = $unit === 'pcs' ? 1 : $conversions->get($line['product_id'])?->firstWhere('unit', $unit)?->pcs_per_unit;

            if (! $product || ! $factor) {
                throw ValidationException::withMessages(['items' => 'Produk aktif atau konversi satuan tidak ditemukan.']);
            }

            $price = (int) ($line['unit_price'] ?? $product->sale_price * $factor);
            $discount = (int) ($line['discount'] ?? 0);
            $net = BigInteger::of($price)->multipliedBy($line['units'])->minus($discount);
            if ($net->isNegative()) {
                throw ValidationException::withMessages(['items' => 'Diskon item melebihi subtotal.']);
            }
            if ($net->isGreaterThan(self::MAX_DOCUMENT_VALUE)) {
                throw ValidationException::withMessages(['items' => 'Nilai item melebihi batas nominal dokumen.']);
            }

            return [
                'product_id' => $product->id, 'sku' => $product->sku, 'name' => $product->name,
                'description' => $line['description'] ?? null, 'unit' => $unit,
                'units' => $line['units'], 'pcs_per_unit' => $factor, 'quantity' => $line['units'] * $factor,
                'unit_price' => $price, 'discount' => $discount, 'total' => $net->toInt(),
            ];
        }, $lines);
        if (array_sum(array_column($snapshots, 'total')) > self::MAX_DOCUMENT_VALUE) {
            throw ValidationException::withMessages(['items' => 'Total melebihi batas nominal dokumen.']);
        }

        return $snapshots;
    }
}
