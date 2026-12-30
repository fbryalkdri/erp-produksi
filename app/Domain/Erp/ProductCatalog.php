<?php

namespace App\Domain\Erp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Product naming and the automatic clean-up of the product catalog.
 *
 * A product's name is always "{nama} {jenis cup} {ukuran}", e.g. "Cup Inject Datar Frosted 12 oz",
 * and every product keeps its stock in the same list, so nobody has to confirm products one by one.
 */
class ProductCatalog
{
    /** Words written in capitals when a name is tidied. */
    private const ABBREVIATIONS = ['PP', 'PET', 'PS', 'PLA', 'PE', 'HD', 'LD', 'HDPE', 'LDPE', 'OPP', 'BOPP', 'UV', 'DW', 'SW', 'PLP', 'STD'];

    /** Product names made of two words, so "PAPER CUP 8 OZ HITAM" keeps "Paper Cup" as its name. */
    private const TWO_WORD_NAMES = ['PAPER CUP', 'PAPER BOWL', 'PAPER BELT', 'LUNCH BOX', 'SIPPY LID', 'KANTONG PLASTIK', 'CUP SEALER'];

    /** Columns of the product sheet that, when filled, decide the name instead of reading it from "Nama Tampilan". */
    public const SHEET_COLUMNS = ['name' => 'Nama Produk', 'cup_type' => 'Jenis Cup', 'size' => 'Ukuran', 'price' => 'Harga Jual'];

    public function __construct(
        private OdooHistory $imports,
        private OdooStockOpening $opening,
        private Documents $documents,
        private Audit $audit,
    ) {}

    public static function compose(string $name, ?string $cupType, ?string $size): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', trim($name).' '.trim((string) $cupType).' '.trim((string) $size)));
    }

    /** "12oz", "12 OZ" and "12" all become "12 oz"; ml, mm and cm keep their unit; "10 x 40" or "L" stay as typed. */
    public static function normalizeSize(string $size): string
    {
        $size = trim((string) preg_replace('/\s+/u', ' ', $size));
        if (preg_match('/^(\d+(?:[.,\/]\d+)?)\s*(oz|ml|mm|cm)?$/i', $size, $match)) {
            return $match[1].' '.strtolower(($match[2] ?? '') !== '' ? $match[2] : 'oz');
        }

        return $size;
    }

    /**
     * Split a full product name into its name, cup type and size.
     *
     * @return array{name: string, cup_type: ?string, size: string}|null null when the name carries no size
     */
    public static function parse(string $fullName): ?array
    {
        $text = trim((string) preg_replace(['/^\s*\[[^\]]*\]\s*/u', '/\s+/u'], ['', ' '], $fullName));
        if (! preg_match('/(?<![\w.,\/])(\d+(?:[.,\/]\d+)?)\s*(oz|ml)\b/iu', $text, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $size = $match[1][0].' '.strtolower($match[2][0]);
        $rest = trim(substr($text, 0, $match[0][1]).' '.substr($text, $match[0][1] + strlen($match[0][0])), " \t-_/");
        $words = array_values(array_filter(explode(' ', (string) preg_replace('/\s+/u', ' ', $rest)), fn (string $word): bool => $word !== ''));
        if ($words === []) {
            return null;
        }
        $nameWords = in_array(mb_strtoupper($words[0].' '.($words[1] ?? '')), self::TWO_WORD_NAMES, true) ? 2 : 1;
        $tidy = fn (array $part): string => implode(' ', array_map(self::tidyWord(...), $part));
        $cupType = $tidy(array_slice($words, $nameWords));

        return ['name' => $tidy(array_slice($words, 0, $nameWords)), 'cup_type' => $cupType !== '' ? $cupType : null, 'size' => $size];
    }

    /** The "nama" part of a stored product, i.e. its name without the cup type and size. */
    public static function baseName(object $product): string
    {
        $name = trim((string) $product->name);
        $suffix = trim(trim((string) ($product->cup_type ?? '')).' '.trim((string) ($product->size ?? '')));
        if ($suffix !== '' && mb_strlen($name) > mb_strlen($suffix)
            && mb_strtolower(mb_substr($name, -mb_strlen($suffix) - 1)) === ' '.mb_strtolower($suffix)) {
            return trim(mb_substr($name, 0, mb_strlen($name) - mb_strlen($suffix) - 1));
        }

        return $name;
    }

    public function skuFor(string $name): string
    {
        return $this->imports->productSuggestion($name)['sku'];
    }

    /**
     * Bring every product in line without anyone confirming products one by one:
     * imported products become catalog products, names follow "nama jenis ukuran",
     * a missing selling price is taken from the latest order, and imported stock becomes usable stock.
     *
     * @return array{created: int, renamed: int, priced: int, activated: int, skipped: array<int, string>}
     */
    public function synchronize(string $date, int $actor): array
    {
        $result = ['created' => $this->imports->completeProducts(), 'renamed' => 0, 'priced' => 0, 'activated' => 0, 'skipped' => []];

        DB::transaction(function () use (&$result, $actor): void {
            $products = DB::table('products')->where('sku', '!=', OdooOrders::PLACEHOLDER_SKU)->orderBy('id')->lockForUpdate()->get();
            $sheets = $this->imports->records('product.product')->join('import_rows as source', 'source.id', '=', 'imported.import_row_id')
                ->whereNotNull('imported.product_id')->pluck('source.encrypted_payload', 'imported.product_id');
            foreach ($products as $product) {
                $changes = [];
                $sheet = $this->sheetValues($sheets->get($product->id));
                $edited = $this->editedByHand($product->id);
                $parsed = $sheet['name'] !== null ? $sheet : self::parse($product->name);
                if (in_array('name', $edited, true)) {
                    // A name typed on the product page is final: neither the sheet nor the tidy-up changes it.
                } elseif ($sheet['name'] !== null) {
                    $tidy = ['name' => self::compose($sheet['name'], $sheet['cup_type'], $sheet['size']),
                        'cup_type' => $sheet['cup_type'], 'size' => $sheet['size']];
                    $changes += array_filter($tidy, fn ($value, $key): bool => $value !== $product->{$key}, ARRAY_FILTER_USE_BOTH);
                } elseif ($parsed !== null && $parsed['cup_type'] !== null) {
                    $tidy = ['name' => self::compose($parsed['name'], $parsed['cup_type'], $parsed['size']),
                        'cup_type' => $parsed['cup_type'], 'size' => $parsed['size']];
                    $current = self::compose(self::baseName($product), $product->cup_type, $product->size);
                    $alreadyTidy = filled($product->cup_type) && filled($product->size) && $current === $product->name
                        && self::normalizeSize((string) $product->size) === $product->size;
                    if (! $alreadyTidy) {
                        $changes += array_filter($tidy, fn ($value, $key): bool => $value !== $product->{$key}, ARRAY_FILTER_USE_BOTH);
                    }
                }
                if ($sheet['price'] !== null && $sheet['price'] !== (int) $product->sale_price && ! in_array('sale_price', $edited, true)) {
                    $changes['sale_price'] = $sheet['price'];
                } elseif ($sheet['price'] === null && (int) $product->sale_price === 0 && ($price = $this->lastOrderPrice($product->id)) > 0) {
                    $changes['sale_price'] = $price;
                }
                if ($changes === []) {
                    continue;
                }
                $this->documents->update('products', $product->id, $changes);
                $this->audit->record($actor, 'product.corrected', 'products', $product->id,
                    array_intersect_key((array) $product, $changes), $changes, 'Koreksi otomatis katalog produk');
                $result['renamed'] += (int) isset($changes['name']);
                $result['priced'] += (int) isset($changes['sale_price']);
            }
        }, 5);

        foreach ($this->opening->candidates()->whereIn('status', ['ready', 'reserved']) as $candidate) {
            try {
                $result['activated'] += $this->opening->activateAutomatically($candidate['product_id'], $date, $actor);
            } catch (Throwable $error) {
                $result['skipped'][$candidate['product_id']] = $candidate['name'].': '.$error->getMessage();
            }
        }
        foreach ($this->opening->candidates()->where('status', 'blocked') as $candidate) {
            $result['skipped'][$candidate['product_id']] ??= $candidate['name'].': '.($candidate['reason'] ?? 'Data stok impor tidak dapat dipakai.');
        }
        Log::info('katalog produk disinkronkan', ['dibuat' => $result['created'], 'dirapikan' => $result['renamed'],
            'harga' => $result['priced'], 'stok_aktif' => $result['activated'], 'dilewati' => count($result['skipped'])]);

        return $result;
    }

    /**
     * Naming and price columns of the imported product sheet. The name only counts when nama, jenis and ukuran are all filled.
     *
     * @return array{name: ?string, cup_type: ?string, size: ?string, price: ?int}
     */
    private function sheetValues(?string $payload): array
    {
        $values = ['name' => null, 'cup_type' => null, 'size' => null, 'price' => null];
        if ($payload === null) {
            return $values;
        }
        try {
            $fields = $this->imports->decode($payload);
        } catch (Throwable) {
            return $values;
        }
        $text = fn (string $column): string => trim((string) preg_replace('/\s+/u', ' ', (string) ($fields[$column] ?? '')));
        if ($text(self::SHEET_COLUMNS['name']) !== '' && $text(self::SHEET_COLUMNS['cup_type']) !== '' && $text(self::SHEET_COLUMNS['size']) !== '') {
            $values['name'] = mb_substr($text(self::SHEET_COLUMNS['name']), 0, 120);
            $values['cup_type'] = mb_substr($text(self::SHEET_COLUMNS['cup_type']), 0, 120);
            $values['size'] = mb_substr(self::normalizeSize($text(self::SHEET_COLUMNS['size'])), 0, 40);
        }
        $price = str_replace([' ', 'Rp', 'rp'], '', $text(self::SHEET_COLUMNS['price']));
        if (preg_match('/^\d+(\.\d+)?$/', $price) && (float) $price <= 1_000_000_000) {
            $values['price'] = (int) round((float) $price);
        }

        return $values;
    }

    /**
     * Which of name and selling price someone changed on the product page: the import never overrides those again.
     *
     * @return list<string>
     */
    private function editedByHand(int $productId): array
    {
        $edited = [];
        foreach (DB::table('audit_logs')->where(['entity_type' => 'products', 'entity_id' => $productId])
            ->whereIn('action', ['master.update', 'master.create'])->get(['action', 'before', 'after']) as $log) {
            $before = json_decode((string) $log->before, true) ?: [];
            $after = json_decode((string) $log->after, true) ?: [];
            if (array_key_exists('sale_price', $after) && (int) $after['sale_price'] !== (int) ($before['sale_price'] ?? 0)) {
                $edited[] = 'sale_price';
            }
            if ($log->action === 'master.update' && array_key_exists('name', $after) && $after['name'] !== ($before['name'] ?? null)) {
                $edited[] = 'name';
            }
        }

        return array_values(array_unique($edited));
    }

    /** Per-pcs price of the product on its most recent order line, 0 when it was never ordered. */
    private function lastOrderPrice(int $productId): int
    {
        $line = DB::table('sales_order_items')->where('product_id', $productId)->where('unit_price', '>', 0)
            ->when(Documents::supportsLidPackages(), fn ($query) => $query->where('included_lid', false))
            ->latest('id')->first(['unit_price', 'pcs_per_unit']);

        return $line ? intdiv((int) $line->unit_price, max(1, (int) $line->pcs_per_unit)) : 0;
    }

    private static function tidyWord(string $word): string
    {
        $upper = mb_strtoupper($word);

        return in_array($upper, self::ABBREVIATIONS, true) || preg_match('/\d/', $word) ? $upper : mb_convert_case(mb_strtolower($word), MB_CASE_TITLE);
    }
}
