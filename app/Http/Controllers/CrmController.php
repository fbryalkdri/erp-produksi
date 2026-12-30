<?php

namespace App\Http\Controllers;

use App\Domain\Erp\Audit;
use App\Domain\Erp\Crm;
use App\Domain\Erp\Documents;
use App\Domain\Erp\Sales;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The prospect pipeline: who to call today, prospects by stage, and moving them along.
 */
class CrmController extends Controller
{
    public function __construct(private Crm $crm) {}

    public function pipeline(Request $request): View
    {
        Gate::authorize('crm.manage');
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'], 'pic' => ['nullable', 'integer'], 'gagal' => ['nullable', 'boolean'],
        ]);
        $supported = Crm::supported();
        $nextFollowUp = DB::table('lead_activities')->whereNull('done_at')->whereNotNull('follow_up_on')
            ->groupBy('lead_id')->selectRaw('lead_id, MIN(follow_up_on) as next_on');
        $leads = DB::table('leads as lead')->leftJoinSub($nextFollowUp, 'follow', 'follow.lead_id', '=', 'lead.id')
            ->leftJoin('users as pic', 'pic.id', '=', $supported ? DB::raw('COALESCE(lead.pic_id, lead.owner_id)') : 'lead.owner_id')
            ->when(filled($filters['q'] ?? null), fn ($query) => $query->where(fn ($match) => $match
                ->whereLike('lead.name', '%'.$filters['q'].'%')->orWhereLike('lead.contact', '%'.$filters['q'].'%')->orWhereLike('lead.phone', '%'.$filters['q'].'%')))
            ->when(filled($filters['pic'] ?? null), fn ($query) => $query->where('pic.id', $filters['pic']))
            ->when(! ($filters['gagal'] ?? false), fn ($query) => $query->where('lead.status', '!=', Crm::LOST), fn ($query) => $query->where('lead.status', Crm::LOST))
            ->when(! ($filters['gagal'] ?? false), fn ($query) => $query->where(fn ($recent) => $recent->where('lead.status', '!=', 'won')
                // Deals stay on the board for 30 days, then leave it.
                ->orWhere('lead.updated_at', '>=', now()->subDays(30))))
            ->orderByRaw('follow.next_on IS NULL')->orderBy('follow.next_on')->orderByDesc('lead.updated_at')
            ->limit(400)
            ->get(['lead.id', 'lead.name', 'lead.contact', 'lead.phone', 'lead.source', 'lead.status', 'lead.estimated_value', 'lead.lost_reason',
                'pic.name as pic_name', 'follow.next_on', ...($supported ? ['lead.lost_category', 'lead.sales_order_id'] : [])]);

        return view('erp.crm-pipeline', [
            'filters' => $filters, 'lostView' => (bool) ($filters['gagal'] ?? false),
            'columns' => $leads->groupBy('status'), 'leads' => $leads,
            'followUps' => $this->crm->dueFollowUps(), 'reminders' => $this->crm->dueReminders(20),
            'picOptions' => DB::table('users')->whereIn('role', ['owner', 'admin', 'sales'])->where('active', true)->orderBy('name')->pluck('name', 'id'),
            'today' => Documents::today(), 'supported' => $supported,
        ]);
    }

    public function move(Request $request, int $id, string $status): RedirectResponse
    {
        Gate::authorize('crm.manage');
        $this->crm->move($id, $status, $request->user()->id);

        return back()->with('status', 'Prospek dipindah ke '.Crm::stageLabel($status).'.');
    }

    public function lose(Request $request, int $id): RedirectResponse
    {
        Gate::authorize('crm.manage');
        $data = $request->validate([
            'lost_category' => ['required', Rule::in(array_keys(Crm::LOST_REASONS))], 'lost_note' => ['nullable', 'string', 'max:2000'],
        ]);
        $this->crm->lose($id, $data['lost_category'], $data['lost_note'] ?? null, $request->user()->id);

        return back()->with('status', 'Prospek ditandai gagal.');
    }

    /**
     * Make an offer to a prospect: it becomes a customer and a new draft order opens for it. A prospect already
     * offered something goes to that order instead.
     */
    public function offer(Request $request, int $id, Sales $sales): RedirectResponse
    {
        Gate::authorize('crm.manage');
        Gate::authorize('sales.manage');
        $lead = DB::table('leads')->find($id);
        abort_unless($lead, 404);
        $offered = Crm::supported() && $lead->sales_order_id ? DB::table('sales_orders')->where('id', $lead->sales_order_id)->where('status', '!=', 'cancelled')->value('id') : null;
        if ($offered) {
            return redirect()->route('sales-orders.show', $offered);
        }
        abort_if($lead->status === Crm::LOST, 409, 'Prospek ini sudah gagal. Pindahkan dulu ke tahap lain.');
        $customer = $sales->customerFromLead($id, $request->user()->id, forOffer: true);

        return redirect()->route('sales-orders.create', ['customer_id' => $customer, 'prospek' => $id])
            ->with('status', 'Isi barang yang ditawarkan lalu simpan sebagai draft. Draft order ini adalah penawarannya.');
    }

    /**
     * Finish a follow-up and, if given, plan the next one in the same step.
     */
    public function followUpDone(Request $request, int $id, int $activity, Documents $documents, Audit $audit): RedirectResponse
    {
        Gate::authorize('crm.manage');
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:2000'], 'next_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.Documents::today()],
        ]);
        DB::transaction(function () use ($id, $activity, $data, $request, $documents, $audit): void {
            $row = $documents->lock('lead_activities', $activity);
            abort_unless($row->lead_id === $id, 404);
            $documents->update('lead_activities', $activity, ['done_at' => now()]
                + (filled($data['note'] ?? null) ? ['description' => $row->description.' — '.$data['note']] : []));
            if (filled($data['next_on'] ?? null)) {
                $documents->create('lead_activities', ['lead_id' => $id, 'actor_id' => $request->user()->id,
                    'description' => 'Follow-up lanjutan', 'follow_up_on' => $data['next_on']]);
            }
            $audit->record($request->user()->id, 'lead.follow_up_done', 'leads', $id);
        }, 5);

        return back()->with('status', filled($data['next_on'] ?? null) ? 'Follow-up selesai. Berikutnya dijadwalkan.' : 'Follow-up selesai.');
    }

    public function contacted(Request $request, int $reminder): RedirectResponse
    {
        Gate::authorize('crm.manage');
        $this->crm->markContacted($reminder, $request->user()->id);

        return back()->with('status', 'Customer ditandai sudah dihubungi.');
    }
}
