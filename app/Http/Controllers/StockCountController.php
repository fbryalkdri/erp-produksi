<?php

namespace App\Http\Controllers;

use App\Domain\Erp\Audit;
use App\Domain\Erp\Documents;
use App\Domain\Erp\Ledger;
use App\Domain\Erp\Stock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class StockCountController extends Controller
{
    public function __construct(private Documents $documents, private Stock $stock, private Ledger $ledger, private Audit $audit) {}

    public function index(): View
    {
        Gate::authorize('inventory.manage');

        return view('erp.stock-counts', [
            'products' => DB::table('products')->where('active', true)->whereIn('type', ['raw', 'consumable'])->orderBy('sku')->get(['id', 'sku', 'name']),
            'counts' => DB::table('stock_counts as count')->join('stock_balances as stock', 'stock.id', '=', 'count.stock_balance_id')
                ->join('products as product', 'product.id', '=', 'stock.product_id')->latest('count.id')->paginate(25, ['count.*', 'product.sku', 'product.name']),
        ]);
    }

    public function create(Request $request): RedirectResponse
    {
        Gate::authorize('inventory.manage');
        $data = $request->validate(['product_id' => ['required', 'exists:products,id']]);
        DB::transaction(function () use ($data, $request): void {
            $product = $this->documents->lock('products', $data['product_id']);
            abort_unless($product->active && in_array($product->type, ['raw', 'consumable'], true), 409, 'Produk bukan bahan aktif.');
            $stock = $this->stock->balance($product->id, $this->stock->location('raw'));
            $id = $this->documents->create('stock_counts', [
                'stock_balance_id' => $stock->id, 'actor_id' => $request->user()->id, 'status' => 'draft',
                'snapshot_on_hand' => $stock->on_hand, 'snapshot_movement_id' => $this->latestMovement($stock->id),
            ]);
            $this->audit->record($request->user()->id, 'stock_count.snapshot', 'stock_counts', $id);
        }, 5);

        return back()->with('status', 'Snapshot stok dicatat.');
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('inventory.manage');
        DB::transaction(function () use ($id, $request): void {
            $count = $this->documents->lock('stock_counts', $id);
            abort_unless($count->status === 'draft', 409, 'Hanya snapshot draft yang bisa dihapus.');
            DB::table('stock_counts')->where('id', $id)->delete();
            $this->audit->record($request->user()->id, 'stock_count.delete', 'stock_counts', $id,
                before: ['snapshot_on_hand' => $count->snapshot_on_hand]);
        }, 5);

        return back()->with('status', 'Snapshot draft dihapus.');
    }

    public function submit(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('inventory.manage');
        $data = $request->validate(['actual' => ['required', 'integer', 'between:0,10000000000'], 'reason' => ['required', 'string', 'max:2000']]);
        DB::transaction(function () use ($id, $data, $request): void {
            $count = $this->documents->lock('stock_counts', $id);
            if ($count->status === 'submitted' && $count->actual === (int) $data['actual'] && $count->reason === $data['reason']) {
                return;
            }
            abort_unless($count->status === 'draft', 409, 'Snapshot sudah diajukan.');
            $this->documents->update('stock_counts', $id, $data + ['status' => 'submitted']);
            $this->audit->record($request->user()->id, 'stock_count.submit', 'stock_counts', $id, after: ['actual' => $data['actual']], reason: $data['reason']);
        }, 5);

        return back()->with('status', 'Hasil opname diajukan.');
    }

    public function post(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('inventory.approve_count');
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Documents::today()]]);
        DB::transaction(function () use ($id, $data, $request): void {
            $count = $this->documents->lock('stock_counts', $id);
            if ($count->status === 'posted') {
                return;
            }
            abort_unless($count->status === 'submitted', 409, 'Ajukan hasil opname sebelum posting.');
            $stock = $this->documents->lock('stock_balances', $count->stock_balance_id);
            abort_if($stock->on_hand !== $count->snapshot_on_hand || $this->latestMovement($stock->id) !== $count->snapshot_movement_id,
                409, 'Ada mutasi setelah snapshot. Rekonsiliasi fisik dan ambil snapshot baru.');
            $delta = $count->actual - $stock->on_hand;
            $date = $data['date'];
            $actor = $request->user()->id;
            if ($delta !== 0) {
                abort_if($delta > 0 && $stock->on_hand === 0, 409, 'Koreksi stok kosong memerlukan valuasi awal yang sudah disetujui.');
                $amount = $delta > 0 ? Ledger::portion($stock->value, $delta, $stock->on_hand) : null;
                $value = $this->stock->movement($stock->id, $delta, $amount, 0, [
                    'source_type' => 'stock_counts', 'source_id' => $id, 'source_line_id' => $id, 'event' => 'adjust',
                    'effective_on' => $date, 'actor_id' => $actor,
                ]);
                if ($value > 0) {
                    $signed = $delta > 0 ? $value : -$value;
                    $this->ledger->post('stock_counts', $id, 'adjust', $date, $actor, [
                        [$this->ledger->account('inventory'), $signed], [$this->ledger->account('inventory_adjustment'), -$signed],
                    ], reason: $count->reason);
                }
            }
            $this->documents->update('stock_counts', $id, ['status' => 'posted', 'approved_by' => $actor, 'posted_on' => $date]);
            $this->audit->record($actor, 'stock_count.adjustment', 'stock_counts', $id, ['on_hand' => $stock->on_hand], ['on_hand' => $count->actual], $count->reason);
        }, 5);

        return back()->with('status', 'Opname diposting.');
    }

    private function latestMovement(int $stockId): ?int
    {
        return DB::table('stock_movements')->where('stock_balance_id', $stockId)->max('id');
    }
}
