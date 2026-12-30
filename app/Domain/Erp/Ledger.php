<?php

namespace App\Domain\Erp;

use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

class Ledger
{
    public function __construct(private Documents $documents, private Audit $audit) {}

    public static function portion(int $total, int $quantity, int $basis): int
    {
        return BigInteger::of($total)->multipliedBy($quantity)->quotient($basis)->toInt();
    }

    public function account(string $code): int
    {
        $id = DB::table('accounts')->where('code', $code)->where('active', true)->value('id');
        abort_unless($id, 409, 'Akun jurnal belum dikonfigurasi.');

        return $id;
    }

    /**
     * The fiscal period holding a date. Periods open by themselves: a date with none gets its calendar month (trimmed to
     * neighbouring periods), so posting never waits for someone to open one. Only a locked period stops posting.
     */
    public static function period(string $date): object
    {
        $period = DB::table('fiscal_periods')->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->first();
        if ($period) {
            return $period;
        }
        $day = CarbonImmutable::parse($date);
        $start = $day->startOfMonth()->toDateString();
        $end = $day->endOfMonth()->toDateString();
        $before = DB::table('fiscal_periods')->where('ends_on', '<', $date)->where('ends_on', '>=', $start)->max('ends_on');
        $after = DB::table('fiscal_periods')->where('starts_on', '>', $date)->where('starts_on', '<=', $end)->min('starts_on');
        $start = $before ? CarbonImmutable::parse($before)->addDay()->toDateString() : $start;
        $end = $after ? CarbonImmutable::parse($after)->subDay()->toDateString() : $end;
        $id = DB::table('fiscal_periods')->insertGetId(['starts_on' => $start, 'ends_on' => $end, 'locked' => false, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('fiscal_periods')->find($id);
    }

    public function post(string $source, int $id, string $event, string $date, int $actor, array $lines, ?int $reverses = null, ?string $reason = null): int
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Journal posting requires a transaction.');
        }
        $existing = DB::table('journal_entries')->where(['source_type' => $source, 'source_id' => $id, 'event' => $event])->value('id');
        if ($existing) {
            return $existing;
        }

        $period = self::period($date);
        abort_if($period->locked, 409, 'Tanggal '.CarbonImmutable::parse($date)->format('d/m/Y').' ada di periode yang sudah dikunci.');
        $lines = array_filter($lines, fn (array $line): bool => $line[1] !== 0);
        if (count($lines) < 2 || array_sum(array_column($lines, 1)) !== 0) {
            throw new LogicException('Journal entries must contain balanced debit and credit lines.');
        }

        $entry = DB::table('journal_entries')->insertGetId([
            'number' => $this->documents->number('JV', $date), 'source_type' => $source, 'source_id' => $id,
            'event' => $event, 'entry_date' => $date, 'actor_id' => $actor, 'created_at' => now(),
            'reverses_id' => $reverses, 'reason' => $reason,
        ]);
        DB::table('journal_lines')->insert(array_map(fn (array $line): array => [
            'journal_entry_id' => $entry, 'account_id' => $line[0], 'debit' => max($line[1], 0),
            'credit' => max(-$line[1], 0), 'customer_id' => $line[2] ?? null, 'vendor_id' => $line[3] ?? null,
        ], $lines));
        $this->audit->record($actor, 'journal.'.$event, 'journal_entries', $entry, after: ['source_type' => $source, 'source_id' => $id], reason: $reason);

        return $entry;
    }

    public function reverse(string $source, int $id, string $event, string $originalEvent, string $date, int $actor, string $reason): int
    {
        $entry = DB::table('journal_entries')->where(['source_type' => $source, 'source_id' => $id, 'event' => $originalEvent])->lockForUpdate()->first();
        abort_unless($entry, 409, 'Jurnal sumber tidak ditemukan.');
        $lines = DB::table('journal_lines')->where('journal_entry_id', $entry->id)->orderBy('id')->get()
            ->map(fn ($line): array => [$line->account_id, $line->credit - $line->debit, $line->customer_id, $line->vendor_id])->all();

        return $this->post($source, $id, $event, $date, $actor, $lines, $entry->id, $reason);
    }
}
