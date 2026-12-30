<?php

namespace App\Domain\Erp;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prospects moving through the sales pipeline, their follow-ups, and repeat-order reminders for past customers.
 */
class Crm
{
    /** @var array<string, string> Pipeline columns, in order. */
    public const STAGES = ['contact' => 'Kontak', 'interested' => 'Tertarik', 'quotation' => 'Penawaran', 'negotiation' => 'Negosiasi', 'won' => 'Deal'];

    public const LOST = 'lost';

    /** @var list<string> */
    public const SOURCES = ['WhatsApp', 'Instagram', 'Marketplace', 'Website', 'Referensi', 'Datang langsung', 'Lainnya'];

    /** @var array<string, string> */
    public const LOST_REASONS = ['price' => 'Harga', 'lead_time' => 'Waktu pengerjaan', 'competitor' => 'Pilih vendor lain', 'no_response' => 'Tidak ada respon', 'other' => 'Lainnya'];

    public function __construct(private Documents $documents, private Audit $audit) {}

    public static function supported(): bool
    {
        static $supported = null;

        return $supported ??= Schema::hasColumns('leads', ['pic_id', 'lost_category', 'sales_order_id', 'won_at'])
            && Schema::hasColumn('repeat_reminders', 'contacted_at');
    }

    public static function stageLabel(string $status): string
    {
        return self::STAGES[$status] ?? ($status === self::LOST ? 'Gagal' : $status);
    }

    public function move(int $leadId, string $status, int $actor): void
    {
        abort_unless(array_key_exists($status, self::STAGES), 422);
        DB::transaction(function () use ($leadId, $status, $actor): void {
            $lead = $this->documents->lock('leads', $leadId);
            if ($lead->status === $status) {
                return;
            }
            $this->documents->update('leads', $leadId, ['status' => $status, 'lost_category' => null, 'lost_reason' => null]
                + (self::supported() ? ['won_at' => $status === 'won' ? now() : null] : []));
            $this->audit->record($actor, 'lead.stage', 'leads', $leadId, before: ['status' => $lead->status], after: ['status' => $status]);
        }, 5);
    }

    public function lose(int $leadId, string $category, ?string $note, int $actor): void
    {
        abort_unless(array_key_exists($category, self::LOST_REASONS), 422);
        DB::transaction(function () use ($leadId, $category, $note, $actor): void {
            $lead = $this->documents->lock('leads', $leadId);
            $reason = self::supported() ? $note : self::LOST_REASONS[$category].($note ? ': '.$note : '');
            $this->documents->update('leads', $leadId, ['status' => self::LOST, 'lost_reason' => $reason] + (self::supported() ? ['lost_category' => $category, 'won_at' => null] : []));
            DB::table('lead_activities')->where('lead_id', $leadId)->whereNull('done_at')->update(['done_at' => now()]);
            $this->audit->record($actor, 'lead.lost', 'leads', $leadId, before: ['status' => $lead->status], after: ['status' => self::LOST, 'reason' => self::LOST_REASONS[$category], 'note' => $note]);
        }, 5);
    }

    /**
     * Link the draft order offered to a prospect; the prospect moves to "Penawaran" unless it is further along.
     */
    public function linkOffer(int $leadId, int $orderId, int $actor): void
    {
        if (! self::supported()) {
            return;
        }
        $lead = DB::table('leads')->find($leadId);
        if (! $lead || $lead->status === self::LOST) {
            return;
        }
        $order = array_flip(array_keys(self::STAGES));
        $status = ($order[$lead->status] ?? 0) < $order['quotation'] ? 'quotation' : $lead->status;
        DB::table('leads')->where('id', $leadId)->update(['sales_order_id' => $orderId, 'status' => $status, 'updated_at' => now()]);
        $this->audit->record($actor, 'lead.offer', 'leads', $leadId, after: ['sales_order_id' => $orderId]);
    }

    /** A confirmed order closes the prospect it was offered to as a deal. */
    public static function orderConfirmed(int $orderId): void
    {
        if (self::supported()) {
            DB::table('leads')->where('sales_order_id', $orderId)->whereNotIn('status', ['won', self::LOST])
                ->update(['status' => 'won', 'won_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * Open follow-ups due today or earlier, oldest first.
     *
     * @return Collection<int, object>
     */
    public function dueFollowUps(?int $picId = null, int $limit = 20): Collection
    {
        return DB::table('lead_activities as activity')->join('leads as lead', 'lead.id', '=', 'activity.lead_id')
            ->whereNull('activity.done_at')->whereNotNull('activity.follow_up_on')->where('activity.follow_up_on', '<=', Documents::today())
            ->whereNotIn('lead.status', ['won', self::LOST])
            ->when($picId && self::supported(), fn ($query) => $query->where(fn ($mine) => $mine->where('lead.pic_id', $picId)->orWhere(fn ($unset) => $unset->whereNull('lead.pic_id')->where('lead.owner_id', $picId))))
            ->orderBy('activity.follow_up_on')->orderBy('activity.id')->limit($limit)
            ->get(['activity.id', 'activity.lead_id', 'activity.description', 'activity.follow_up_on', 'lead.name', 'lead.phone', 'lead.status']);
    }

    /**
     * Customers due a repeat-order call: their last finished order passed 30/60/90 days and nobody marked them contacted.
     *
     * @return Collection<int, object>
     */
    public function dueReminders(int $limit = 10): Collection
    {
        $this->refreshRemindersDaily();

        return DB::table('repeat_reminders as reminder')->join('customers as customer', 'customer.id', '=', 'reminder.customer_id')
            ->join('sales_orders as orders', 'orders.id', '=', 'reminder.sales_order_id')
            ->whereIn('reminder.interval_days', config('erp.repeat_days'))
            ->where(['customer.active' => true, 'customer.reminder_opt_out' => false, 'orders.status' => 'selesai'])
            ->when(self::supported(), fn ($query) => $query->whereNull('reminder.contacted_at')
                // One open reminder per customer: the latest interval reached.
                ->whereNotExists(fn ($later) => $later->from('repeat_reminders as later')->selectRaw('1')
                    ->whereColumn('later.sales_order_id', 'reminder.sales_order_id')->whereColumn('later.interval_days', '>', 'reminder.interval_days')
                    ->whereIn('later.interval_days', config('erp.repeat_days'))))
            ->whereNotExists(function ($query): void {
                $query->from('sales_orders as newer')->selectRaw('1')->whereColumn('newer.customer_id', 'customer.id')
                    ->whereNotIn('newer.status', ['cancelled'])->whereColumn('newer.id', '>', 'orders.id');
            })->latest('reminder.due_on')->limit($limit)
            ->get(['reminder.id', 'customer.name', 'customer.id as customer_id', 'customer.phone', 'reminder.interval_days', 'reminder.due_on', 'orders.id as order_id', 'orders.number']);
    }

    public function markContacted(int $reminderId, int $actor): void
    {
        abort_unless(self::supported(), 409, 'Fitur ini aktif setelah pembaruan database dijalankan.');
        $reminder = DB::table('repeat_reminders')->find($reminderId);
        abort_unless($reminder, 404);
        // Contacting a customer settles every reminder raised for that order so far.
        DB::table('repeat_reminders')->where('sales_order_id', $reminder->sales_order_id)->whereNull('contacted_at')
            ->update(['contacted_at' => now(), 'contacted_by' => $actor, 'updated_at' => now()]);
        $this->audit->record($actor, 'repeat.contacted', 'customers', $reminder->customer_id, after: ['interval_days' => $reminder->interval_days]);
    }

    /** Raise the reminders reached today. Safe to run any number of times. */
    public function refreshReminders(): void
    {
        $today = Documents::today();
        $intervals = config('erp.repeat_days');
        $latest = DB::table('sales_orders as orders')->where('orders.status', 'selesai')->whereNotNull('orders.completed_at')
            ->whereNotExists(function ($query): void {
                $query->from('sales_orders as newer')->selectRaw('1')->whereColumn('newer.customer_id', 'orders.customer_id')
                    ->where('newer.status', 'selesai')->where(fn ($query) => $query
                    ->whereColumn('newer.completed_at', '>', 'orders.completed_at')
                    ->orWhere(fn ($query) => $query->whereColumn('newer.completed_at', '=', 'orders.completed_at')->whereColumn('newer.id', '>', 'orders.id')));
            });

        DB::table('customers')->where(['active' => true, 'reminder_opt_out' => false])
            ->joinSub($latest, 'orders', 'orders.customer_id', '=', 'customers.id')
            ->select('customers.id as customer_id', 'orders.id as order_id', 'orders.completed_at')->orderBy('customers.id')
            ->chunk(200, function ($customers) use ($intervals, $today): void {
                $data = [];
                foreach ($customers as $customer) {
                    foreach ($intervals as $days) {
                        $date = CarbonImmutable::parse($customer->completed_at, 'UTC')->setTimezone('Asia/Pontianak')->addDays($days)->toDateString();
                        if ($date <= $today) {
                            $data[] = [
                                'customer_id' => $customer->customer_id, 'sales_order_id' => $customer->order_id, 'interval_days' => $days,
                                'due_on' => $date, 'created_at' => now(), 'updated_at' => now(),
                            ];
                        }
                    }
                }
                if ($data !== []) {
                    DB::table('repeat_reminders')->insertOrIgnore($data);
                }
            });
    }

    /** Reminders appear even where no daily scheduler runs: the first page view of the day raises them. */
    private function refreshRemindersDaily(): void
    {
        if (Cache::add('erp:repeat-reminders:'.Documents::today(), true, now()->addDay())) {
            $this->refreshReminders();
        }
    }
}
