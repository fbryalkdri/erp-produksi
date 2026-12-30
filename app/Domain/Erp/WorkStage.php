<?php

namespace App\Domain\Erp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The two-tap stage of one work order ("Dikerjakan", "Selesai"). A tapped stage belongs to that work order only and
 * can be undone by tapping it again; without a tap the stage follows the production status. The order follows its work
 * orders: it is in delivery once every work order is delivered, and in production once any of them is being worked on.
 */
class WorkStage
{
    public const STAGES = ['produksi' => 'Dikerjakan', 'pengantaran' => 'Selesai'];

    private const RANKS = ['dibuat' => 1, 'produksi' => 2, 'pengantaran' => 3, 'selesai' => 4];

    public function __construct(private Documents $documents, private Audit $audit) {}

    public static function supported(): bool
    {
        static $supported = null;

        return $supported ??= Schema::hasColumn('work_orders', 'stage');
    }

    /** Stage of a work order: dibuat, produksi or pengantaran. */
    public static function of(object $work): string
    {
        return match ($work->stage ?? null) {
            'pengantaran' => 'pengantaran',
            'produksi' => 'produksi',
            'antrean' => 'dibuat',
            default => in_array($work->status ?? null, ['in_progress', 'qc', 'ready'], true) ? 'produksi' : 'dibuat',
        };
    }

    /** Status shown on the work order's badge: a tapped stage wins over the production status. */
    public static function status(object $work): string
    {
        if (($work->status ?? null) === 'cancelled') {
            return 'cancelled';
        }

        return match ($work->stage ?? null) {
            'pengantaran' => 'diantar',
            'produksi' => in_array($work->status, ['qc', 'ready'], true) ? $work->status : 'in_progress',
            'antrean' => 'queued',
            default => $work->status,
        };
    }

    /** Tap a step: a step already reached is undone, otherwise the work order moves to it. */
    public function toggle(int $workId, string $step, int $actor): string
    {
        abort_unless(array_key_exists($step, self::STAGES), 422);

        return DB::transaction(function () use ($workId, $step, $actor): string {
            $work = $this->documents->lock('work_orders', $workId);
            abort_if($work->status === 'cancelled', 409, 'Work order yang dibatalkan tidak punya tahap.');
            abort_if(DB::table('sales_order_items as item')->join('sales_orders as orders', 'orders.id', '=', 'item.sales_order_id')
                ->where('item.id', $work->sales_order_item_id)->value('orders.status') === 'cancelled', 409, 'Order ini sudah ditolak, jadi tidak perlu dikerjakan.');
            $current = self::of($work);
            $reached = self::RANKS[$current] >= self::RANKS[$step];
            $next = match (true) {
                $step === 'produksi' && $reached => 'antrean',
                $step === 'pengantaran' && $reached => 'produksi',
                default => $step,
            };
            DB::table('work_orders')->where('id', $workId)->update(['stage' => $next, 'updated_at' => now()]);
            $this->audit->record($actor, 'work.stage', 'work_orders', $workId, ['stage' => $current], ['stage' => self::of((object) ['stage' => $next, 'status' => $work->status])]);
            $orderId = (int) DB::table('sales_order_items')->where('id', $work->sales_order_item_id)->value('sales_order_id');
            $this->syncOrder($orderId, $actor);

            return $next;
        }, 5);
    }

    /** Move the order to the stage its work orders have reached together; documents further along still win. */
    public function syncOrder(int $orderId, int $actor): void
    {
        $order = $this->documents->lock('sales_orders', $orderId);
        if ($order->status === 'cancelled' || ! Documents::supportsOrderFlags()) {
            return;
        }
        $stages = DB::table('work_orders as work')->join('sales_order_items as item', 'item.id', '=', 'work.sales_order_item_id')
            ->where('item.sales_order_id', $orderId)->where('work.status', '!=', 'cancelled')->get(['work.stage', 'work.status'])
            ->map(fn (object $work): string => self::of($work));
        $wanted = match (true) {
            $stages->isEmpty() => null,
            $stages->every(fn (string $stage): bool => $stage === 'pengantaran') => 'pengantaran',
            $stages->contains(fn (string $stage): bool => $stage !== 'dibuat') => 'produksi',
            default => 'dibuat',
        };
        if ($wanted === null) {
            return;
        }
        $summary = Sales::addOrderSummary(DB::table('sales_orders as document')->where('document.id', $orderId))->first();
        $manual = self::RANKS[$wanted] > self::RANKS[$summary->system_stage] ? $wanted : null;
        if ($manual === $order->manual_stage) {
            return;
        }
        $this->documents->update('sales_orders', $orderId, ['manual_stage' => $manual, 'version' => $order->version + 1]);
        $this->audit->record($actor, 'order.stage', 'sales_orders', $orderId, ['stage' => $summary->stage], ['stage' => $manual ?? $summary->system_stage]);
    }
}
