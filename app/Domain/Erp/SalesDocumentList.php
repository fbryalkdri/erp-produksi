<?php

namespace App\Domain\Erp;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

class SalesDocumentList
{
    public function __construct(private OdooHistory $imports) {}

    public function query(bool $quote, array $filters, ?int $assignedTo = null): Builder
    {
        $table = $quote ? 'quotations' : 'sales_orders';
        $date = $quote ? 'issue_date' : 'order_date';
        $native = DB::table($table.' as document')->leftJoin('customers', 'customers.id', '=', 'document.customer_id')
            ->select('document.id', 'document.number', 'document.customer_id', 'document.'.$date.' as document_date')
            ->selectRaw('NULL as encrypted_payload, 0 as imported');
        if ($assignedTo === null) {
            $native->addSelect('document.total');
        } else {
            $native->selectRaw('NULL as total')->whereIn('document.id', $this->assignedOrders($assignedTo));
        }

        if ($quote) {
            $native->leftJoin('leads', 'leads.id', '=', 'document.lead_id')
                ->selectRaw('COALESCE(customers.name, leads.name) as customer, NULL as pic_id')
                ->selectRaw("CASE WHEN document.status IN ('draft', 'sent') AND document.valid_until < ? THEN 'expired' ELSE document.status END as status", [Documents::today()]);
        } else {
            $native->addSelect('customers.name as customer', 'document.pic_id', 'document.status');
            Sales::addOrderSummary($native);
            if (Documents::supportsOrderFlags()) {
                $native->addSelect('document.urgent');
            } else {
                $native->selectRaw('0 as urgent');
            }
            if (Documents::supportsOffers()) {
                $native->selectRaw("CASE WHEN document.status <> 'draft' THEN NULL WHEN document.offer_status = 'rejected' THEN 'rejected'
                    WHEN document.valid_until < ? THEN 'expired' WHEN document.offer_status = 'sent' THEN 'sent' ELSE NULL END as offer", [Documents::today()]);
            } else {
                $native->selectRaw('NULL as offer');
            }
        }

        if (filled($filters['sku'] ?? null)) {
            $itemTable = $quote ? 'quotation_items' : 'sales_order_items';
            $foreignKey = $quote ? 'quotation_id' : 'sales_order_id';
            $native->whereExists(fn (Builder $items) => $items->from($itemTable.' as item')->selectRaw('1')
                ->whereColumn('item.'.$foreignKey, 'document.id')->whereLike('item.sku', '%'.$filters['sku'].'%'));
        } elseif ($assignedTo === null) {
            $imported = $this->imports->salesRecords($quote)->join('import_rows as source', 'source.id', '=', 'imported.import_row_id')
                ->whereNull('imported.sales_order_id')->select('imported.id', 'imported.reference as number', 'imported.customer_id')->selectRaw('DATE(imported.recorded_at) as document_date')
                ->addSelect('source.encrypted_payload')->selectRaw('1 as imported, NULL as total')
                ->addSelect('imported.name as customer')->selectRaw('NULL as pic_id, ? as status', [$quote ? 'quotation' : 'confirmed']);
            if (! $quote) {
                $imported->selectRaw('NULL as stage, NULL as system_stage, NULL as billing_status, NULL as payment_status, NULL as shipped_on, 0 as urgent, NULL as offer');
            }
            $native->unionAll($imported);
        }
        $query = DB::query()->fromSub($native, 'documents');

        if (filled($filters['q'] ?? null)) {
            $term = '%'.$filters['q'].'%';
            $query->where(fn (Builder $search) => $search->whereLike('number', $term)->orWhereLike('customer', $term));
        }
        foreach (['status' => 'status', 'stage' => 'stage', 'billing' => 'billing_status', 'payment' => 'payment_status', 'customer' => 'customer_id', 'pic' => 'pic_id'] as $filter => $column) {
            if (filled($filters[$filter] ?? null)) {
                $query->where($column, $filters[$filter]);
            }
        }
        if (filled($filters['from'] ?? null)) {
            $query->where('document_date', '>=', $filters['from']);
        }
        if (filled($filters['to'] ?? null)) {
            $query->where('document_date', '<=', $filters['to']);
        }

        if (! $quote) {
            $query->orderByRaw("CASE WHEN urgent = 1 AND stage IN ('dibuat', 'produksi', 'pengantaran') THEN 0 ELSE 1 END");
        }

        return $query->orderByDesc('document_date')->orderBy('imported')->orderByDesc('id');
    }

    /** Orders production can open: every running order that has a work order. Production accounts share one queue. */
    public function assignedOrders(int $userId): Builder
    {
        return DB::table('work_orders as work')->join('sales_order_items as item', 'item.id', '=', 'work.sales_order_item_id')
            ->join('sales_orders as running', 'running.id', '=', 'item.sales_order_id')
            ->where('work.status', '!=', 'cancelled')->where('running.status', '!=', 'cancelled')
            ->select('item.sales_order_id');
    }

    public function display(stdClass $row): stdClass
    {
        $row->total = $row->imported ? ($this->imports->decode($row->encrypted_payload)['Total'] ?? null) : $row->total;
        $row->display_total = $row->total === null ? '—' : 'Rp'.$this->imports->displayNumber((string) $row->total);
        unset($row->encrypted_payload);

        return $row;
    }
}
