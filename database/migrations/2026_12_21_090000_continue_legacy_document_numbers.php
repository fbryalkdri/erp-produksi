<?php

use App\Domain\Erp\Documents;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Orders and invoices continue the old system's numbers (S00123 and INV/2026/00130) instead of restarting at 00001.
 * Documents already made with the monthly numbers (SO/2026/12/00001, INV/2026/12/00001) are renumbered in the order
 * they were made; the audit log keeps each old number. Running it again changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $order = $this->startAfter('S', 'sales_orders', '~^S(\d{5,})$~');
            foreach (DB::table('sales_orders')->where('number', 'like', 'SO/%')->orderBy('id')->get(['id', 'number']) as $row) {
                if (! preg_match('~^SO/\d{4}/\d{2}/\d{5,}$~', $row->number)) {
                    continue;
                }
                $number = 'S'.str_pad((string) ++$order, 5, '0', STR_PAD_LEFT);
                $this->renumber('sales_orders', $row, $number);
                $this->replaceIn('invoices', 'description', $row->number, $number);
                $this->replaceIn('invoice_items', 'description', $row->number, $number);
                if (Schema::hasTable('user_notifications')) {
                    $this->replaceIn('user_notifications', 'body', $row->number, $number);
                }
            }
            DB::table('document_sequences')->where('scope', 'S')->update(['value' => $order]);

            $invoice = $this->startAfter('INV', 'invoices', '~^INV/\d{4}/(\d{5,})$~');
            $rows = DB::table('invoices')->whereNotNull('sales_order_id')->where('number', 'like', 'INV/%')->orderBy('id')->get(['id', 'number', 'issue_date']);
            foreach ($rows as $row) {
                if (preg_match('~^INV/\d{4}/\d{2}/\d{5,}$~', $row->number)) {
                    $this->renumber('invoices', $row, 'INV/'.substr($row->issue_date, 0, 4).'/'.str_pad((string) ++$invoice, 5, '0', STR_PAD_LEFT));
                }
            }
            DB::table('document_sequences')->where('scope', 'INV')->update(['value' => $invoice]);
        });
    }

    /** The old numbers stay in the audit log; going back would reuse numbers customers may already have received. */
    public function down(): void {}

    /** The highest running number in use, never below the last one of the old system. */
    private function startAfter(string $scope, string $table, string $pattern): int
    {
        DB::table('document_sequences')->insertOrIgnore(['scope' => $scope, 'value' => Documents::LAST_LEGACY_NUMBERS[$scope]]);
        $used = DB::table($table)->pluck('number')->map(fn (string $number): int => preg_match($pattern, $number, $match) ? (int) $match[1] : 0)->max();

        return max(Documents::LAST_LEGACY_NUMBERS[$scope], (int) $used, (int) DB::table('document_sequences')->where('scope', $scope)->value('value'));
    }

    private function renumber(string $table, object $row, string $number): void
    {
        DB::table($table)->where('id', $row->id)->update(['number' => $number]);
        DB::table('audit_logs')->insert([
            'action' => 'number.continue', 'entity_type' => $table, 'entity_id' => $row->id,
            'before' => json_encode(['number' => $row->number]), 'after' => json_encode(['number' => $number]),
            'reason' => 'Nomor melanjutkan urutan sistem lama', 'correlation_id' => (string) Str::uuid(), 'created_at' => now(),
        ]);
    }

    private function replaceIn(string $table, string $column, string $old, string $new): void
    {
        foreach (DB::table($table)->where($column, 'like', '%'.$old.'%')->get(['id', $column]) as $row) {
            DB::table($table)->where('id', $row->id)->update([$column => str_replace($old, $new, $row->{$column})]);
        }
    }
};
