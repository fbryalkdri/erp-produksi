<?php

use App\Domain\Erp\OdooHistory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('accounts')->insertOrIgnore([
            'code' => 'opening_balance', 'name' => 'Saldo awal persediaan', 'type' => 'equity',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        app(OdooHistory::class)->completeProducts();
    }

    public function down(): void
    {
        DB::table('accounts')->where('code', 'opening_balance')
            ->whereNotIn('id', DB::table('journal_lines')->select('account_id'))->delete();
    }
};
