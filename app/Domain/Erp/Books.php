<?php

namespace App\Domain\Erp;

use Illuminate\Support\Facades\Gate;

/**
 * The Pembukuan section: the accounting books gathered under one menu, one tab per book, each shown only to
 * people allowed to read it.
 */
class Books
{
    /** Reports from the Laporan page that belong to the books instead. */
    public const REPORTS = ['ledger', 'balance', 'trial', 'cash', 'ap'];

    /** Permissions needed to read the full books (buku besar, neraca). */
    private const FULL_BOOKS = ['finance.view_ledger', 'finance.view_cost', 'finance.view_margin', 'finance.view_profit'];

    /**
     * The tabs the current user may open, in menu order.
     *
     * @return array<string, array{label: string, url: string, note: string}>
     */
    public static function tabs(): array
    {
        $tabs = [
            'jurnal' => ['Jurnal', fn (): string => route('accounting.journals'), Gate::any(['finance.view_ledger', 'finance.manage_accounts', 'import.manage']),
                'Semua pencatatan transaksi, terbaru di atas.'],
            'ledger' => ['Buku besar', fn (): string => route('reports.show', 'ledger'), Gate::check(self::FULL_BOOKS),
                'Setiap baris debit dan kredit per akun pada bulan yang dipilih.'],
            'balance' => ['Neraca', fn (): string => route('reports.show', 'balance'), Gate::check(self::FULL_BOOKS),
                'Posisi harta, utang, dan modal pada akhir bulan.'],
            'cash' => ['Arus kas', fn (): string => route('reports.show', 'cash'), Gate::allows('finance.view_ledger'),
                'Uang masuk dan keluar dari rekening kas dan bank menurut jurnal.'],
            'ap' => ['Utang vendor', fn (): string => route('reports.show', 'ap'), Gate::allows('finance.view_ledger'),
                'Tagihan vendor yang belum dibayar, menurut jatuh tempo.'],
            'bank' => ['Kas & bank', fn (): string => route('accounting.operations'), Gate::allows('finance.post'),
                'Pindah dana, catat biaya lain, dan cocokkan mutasi bank.'],
            'akun' => ['Akun', fn (): string => route('accounting.settings'), Gate::allows('finance.manage_accounts'),
                'Daftar akun, rekening kas dan bank, serta periode pembukuan.'],
        ];
        $allowed = [];
        foreach ($tabs as $key => [$label, $url, $can, $note]) {
            if ($can) {
                $allowed[$key] = ['label' => $label, 'url' => $url(), 'note' => $note];
            }
        }

        return $allowed;
    }

    /** Where the Pembukuan menu item leads: the first book the user may read, or null when none. */
    public static function home(): ?string
    {
        return array_values(self::tabs())[0]['url'] ?? null;
    }

    /** Whether the current request shows one of the books. */
    public static function isOpen(): bool
    {
        return request()->routeIs('accounting.journals*', 'accounting.operations', 'accounting.settings')
            || (request()->routeIs('reports.show') && in_array(request()->route('report'), self::REPORTS, true));
    }
}
