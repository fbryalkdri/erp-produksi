<?php

namespace App\Http\Controllers;

use App\Domain\Erp\Audit;
use App\Domain\Erp\PrintDocument;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DocumentDownloadController extends Controller
{
    public function __construct(private PrintDocument $pdf, private Audit $audit) {}

    public function quote(Request $request, int $id): Response
    {
        Gate::authorize('sales.manage');
        $quote = DB::table('quotations')->find($id);
        abort_unless($quote, 404);
        $name = $quote->customer_id
            ? DB::table('customers')->where('id', $quote->customer_id)->value('name')
            : DB::table('leads')->where('id', $quote->lead_id)->value('name');
        $items = DB::table('quotation_items')->where('quotation_id', $id)->orderBy('id')->get();
        $withDiscount = $items->contains(fn ($item): bool => $item->discount > 0);
        $contents = $this->pdf->render([
            'title' => 'Penawaran', 'number' => $quote->number, 'recipient' => (string) $name,
            'facts' => array_filter([
                'Tanggal Penawaran' => $this->date($quote->issue_date), 'Berlaku Sampai' => $this->date($quote->valid_until),
                'Termin' => $quote->terms ?: null,
            ], fn ($value): bool => $value !== null),
            'columns' => $this->lineColumns($withDiscount),
            'rows' => $items->map(fn ($item): array => [
                $item->name.($item->description ? ' - '.$item->description : ''),
                $this->quantity($item->units).($item->unit ? ' '.$item->unit : ''),
                $this->decimal($item->unit_price),
                ...($withDiscount ? [$this->money($item->discount)] : []),
                $this->money($item->total),
            ])->all(),
            'totals' => [['Total', $this->money($quote->total)]],
            'notes' => [$quote->notes],
            'terms' => config('erp.documents.terms', []),
        ]);

        return $this->download($request, 'quotations', $id, $quote->number, $contents);
    }

    /**
     * The quotation for a draft order (and the same sheet as an order confirmation once confirmed).
     */
    public function order(Request $request, int $id): Response
    {
        Gate::authorize('sales.manage');
        $order = DB::table('sales_orders as document')->join('customers as customer', 'customer.id', '=', 'document.customer_id')
            ->where('document.id', $id)->first(['document.*', 'customer.name as customer']);
        abort_unless($order, 404);
        $offer = $order->status === 'draft';
        $items = DB::table('sales_order_items')->where('sales_order_id', $id)->orderBy('id')->get();
        $withDiscount = $items->contains(fn ($item): bool => $item->discount > 0);
        $contents = $this->pdf->render([
            'title' => $offer ? 'Penawaran' : 'Konfirmasi Pesanan', 'number' => $order->number,
            'recipient' => $order->customer, 'address' => $this->address($order->address),
            'facts' => array_filter([
                ($offer ? 'Tanggal Penawaran' : 'Tanggal Order') => $this->date($order->order_date),
                'Berlaku Sampai' => $offer ? $this->date($order->valid_until ?? null) : null,
                'Termin' => $order->terms ?: null,
            ], fn ($value): bool => $value !== null),
            'columns' => $this->lineColumns($withDiscount),
            'rows' => $items->map(fn ($item): array => [
                $item->name.($item->description ? ' - '.$item->description : ''),
                $this->quantity($item->units).($item->unit ? ' '.$item->unit : ''),
                $this->decimal($item->unit_price),
                ...($withDiscount ? [$this->money($item->discount)] : []),
                $this->money($item->total),
            ])->all(),
            'totals' => [['Total', $this->money($order->total)]],
            'notes' => [$order->notes],
            'terms' => config('erp.documents.terms', []),
        ]);

        return $this->download($request, 'sales_orders', $id, $order->number, $contents);
    }

    public function invoice(Request $request, int $id): Response
    {
        Gate::authorize('invoice.draft');
        $invoice = DB::table('invoices as invoice')->join('customers as customer', 'customer.id', '=', 'invoice.customer_id')
            ->leftJoin('sales_orders as source_order', 'source_order.id', '=', 'invoice.sales_order_id')
            ->where('invoice.id', $id)->select('invoice.*', 'customer.name as customer', 'source_order.number as order_number')
            ->selectRaw('COALESCE(source_order.address, customer.address) as address')->first();
        abort_unless($invoice, 404);
        $items = DB::table('invoice_items')->where('invoice_id', $id)->orderBy('id')->get();
        $withDiscount = $items->contains(fn ($item): bool => $item->discount > 0);
        $reference = $invoice->sales_order_id ? DB::table('odoo_history_records')->where('sales_order_id', $invoice->sales_order_id)->value('reference') : null;
        $outstanding = $invoice->total - $invoice->paid_amount - $invoice->credited_amount;

        $contents = $this->pdf->render([
            'title' => match ($invoice->status) {
                'draft' => 'Draft Faktur',
                'cancelled' => 'Faktur Ditolak',
                default => 'Faktur',
            },
            'number' => $invoice->number, 'recipient' => $invoice->customer, 'address' => $this->address($invoice->address),
            'facts' => array_filter([
                'Tanggal Faktur' => $this->date($invoice->issue_date), 'Tanggal Jatuh Tempo' => $this->date($invoice->due_date),
                'Sumber' => $invoice->order_number ?? 'Sistem lama', 'Referensi' => $reference ?: ($invoice->order_number ?? $invoice->number),
                'Termin' => $invoice->terms ?: null,
            ], fn ($value): bool => $value !== null),
            'columns' => $this->lineColumns($withDiscount),
            'rows' => $items->map(fn ($item): array => [
                $this->lineDescription($item->description), $this->quantity($item->quantity), $this->decimal($item->unit_price),
                ...($withDiscount ? [$this->money($item->discount)] : []),
                $this->money($item->total),
            ])->all(),
            'totals' => [
                ['Total', $this->money($invoice->total)],
                ...($invoice->status === 'posted' && $outstanding !== (int) $invoice->total ? [['Sisa tagihan', $this->money($outstanding)]] : []),
            ],
            'payment' => $invoice->status === 'cancelled' ? null
                : ['reference' => $invoice->number, 'account' => (string) config('erp.documents.payment_account')],
            'terms' => config('erp.documents.terms', []),
        ]);

        return $this->download($request, 'invoices', $id, $invoice->number, $contents);
    }

    public function delivery(Request $request, int $id): Response
    {
        Gate::authorize('delivery.manage');
        $delivery = DB::table('deliveries as delivery')->join('customers as customer', 'customer.id', '=', 'delivery.customer_id')
            ->where('delivery.id', $id)->first(['delivery.*', 'customer.name as customer']);
        abort_unless($delivery, 404);
        $items = DB::table('delivery_items as line')->join('sales_order_items as item', 'item.id', '=', 'line.sales_order_item_id')
            ->where('line.delivery_id', $id)->orderBy('line.id')->get(['item.sku', 'item.name', 'item.description', 'line.quantity']);
        $contents = $this->pdf->render([
            'title' => 'Surat Jalan', 'number' => $delivery->number, 'recipient' => $delivery->customer, 'address' => $this->address($delivery->address),
            'facts' => array_filter([
                'Tanggal Berangkat' => $this->date($delivery->dispatch_on), 'Kurir' => $delivery->courier ?: '-',
                'Penerima' => $delivery->receiver ?: null,
            ], fn ($value): bool => $value !== null),
            'columns' => [['label' => 'Produk'], ['label' => 'SKU'], ['label' => 'Jumlah (pcs)', 'align' => 'right', 'shade' => true], ['label' => 'Keterangan']],
            'rows' => $items->map(fn ($item): array => [$item->name, $item->sku, $this->quantity($item->quantity, 0), (string) $item->description])->all(),
            'signatures' => ['Pengirim', 'Penerima'],
        ]);

        return $this->download($request, 'deliveries', $id, $delivery->number, $contents);
    }

    /**
     * @return list<array{label: string, align?: string, shade?: bool}>
     */
    private function lineColumns(bool $withDiscount): array
    {
        return [
            ['label' => 'Deskripsi'], ['label' => 'Jumlah', 'align' => 'right'], ['label' => 'Harga Satuan', 'align' => 'right'],
            ...($withDiscount ? [['label' => 'Diskon', 'align' => 'right']] : []),
            ['label' => 'Nominal', 'align' => 'right', 'shade' => true],
        ];
    }

    /** Prints only the product wording: drops a leading SKU code and the legacy "Total order S…" suffix. */
    private function lineDescription(string $description): string
    {
        $description = (string) preg_replace('/\s*[·-]\s*Total order \S+$/u', '', trim($description));
        $words = explode(' ', $description, 2);
        if (count($words) === 2 && str_contains($words[0], '-') && preg_match('/^[A-Z0-9][A-Z0-9.\-]+$/', $words[0])) {
            return $words[1];
        }

        return $description;
    }

    private function date(?string $value): ?string
    {
        return $value ? CarbonImmutable::parse($value)->format('d/m/Y') : null;
    }

    private function address(?string $address): ?string
    {
        $address = trim((string) $address);

        return $address === '' || str_starts_with($address, 'Alamat belum diisi') ? null : $address;
    }

    private function quantity(int|float|string|null $value, int $decimals = 2): string
    {
        return number_format((float) $value, $decimals, ',', '.');
    }

    private function decimal(int|float|string|null $value): string
    {
        return number_format((float) $value, 2, ',', '.');
    }

    private function money(int|float|string|null $value): string
    {
        return 'Rp '.number_format((float) $value, 2, ',', '.');
    }

    private function download(Request $request, string $type, int $id, string $number, string $pdf): Response
    {
        $this->audit->record($request->user()->id, 'document.export_pdf', $type, $id);
        $name = str_replace('/', '-', $number).'.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
