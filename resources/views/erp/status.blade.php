@php
    $labels = [
        'draft' => 'Draft', 'sent' => 'Terkirim', 'accepted' => 'Diterima', 'rejected' => 'Ditolak',
        'expired' => 'Kedaluwarsa', 'confirmed' => 'Dikonfirmasi', 'pengerjaan' => 'Pengerjaan',
        'siap_kirim' => 'Siap kirim', 'pengantaran' => 'Pengantaran', 'selesai' => 'Selesai', 'cancelled' => 'Batal', 'ditolak' => 'Ditolak',
        'contact' => 'Kontak', 'interested' => 'Tertarik', 'quotation' => 'Penawaran', 'negotiation' => 'Negosiasi',
        'product_incomplete' => 'Perlu dilengkapi', 'archived' => 'Diarsipkan', 'won' => 'Menang', 'lost' => 'Gagal', 'active' => 'Aktif', 'inactive' => 'Nonaktif',
        'ordered' => 'Dipesan', 'partial_received' => 'Diterima sebagian', 'received' => 'Diterima',
        'payable' => 'Terutang', 'posted' => 'Diposting', 'verified' => 'Diverifikasi', 'reversed' => 'Dibalik',
        'settled' => 'Saldo ditutup kredit', 'voided_by_reversal' => 'Dibatalkan dengan credit note',
        'unpaid' => 'Belum lunas', 'partial' => 'Dibayar sebagian', 'in_payment' => 'Menunggu bank', 'paid' => 'Lunas',
        'dispatched' => 'Dalam perjalanan', 'delivered' => 'Diterima', 'returned' => 'Diretur',
        'waiting_design' => 'Menunggu desain', 'waiting_material' => 'Menunggu bahan',
        'pending' => 'Menunggu persetujuan', 'approved' => 'Disetujui', 'revision' => 'Perlu revisi', 'failed' => 'Gagal',
        'queued' => 'Antrean', 'diantar' => 'Selesai', 'in_progress' => 'Dikerjakan', 'ready' => 'Lulus QC', 'qc' => 'Menunggu QC',
        'dibuat' => 'Order dibuat', 'produksi' => 'Diproduksi',
        'belum_invoice' => 'Belum ada invoice', 'invoice_draft' => 'Invoice draft', 'sudah_invoice' => 'Sudah ada invoice',
        'dipesan' => 'Dipesan', 'dikirim' => 'Dikirim', 'shipped' => 'Dikirim', 'baru' => 'Baru', 'lama' => 'Data lama', 'dibayar' => 'Dibayar',
        'belum_bayar' => 'Belum dibayar', 'bayar_sebagian' => 'Dibayar sebagian', 'lunas' => 'Lunas', 'urgent' => 'Urgent', 'terlambat' => 'Terlambat',
    ];
@endphp
@php
    $tone = match (true) {
        in_array($status, ['cancelled', 'ditolak', 'rejected', 'lost', 'failed', 'returned', 'urgent', 'terlambat'], true) => 'bad',
        in_array($status, ['baru', 'belum_bayar', 'bayar_sebagian', 'expired', 'pending', 'product_incomplete', 'revision', 'unpaid', 'partial', 'partial_received', 'payable', 'waiting_design', 'waiting_material', 'qc'], true) => 'warn',
        in_array($status, ['draft', 'lama', 'dibuat', 'belum_invoice', 'inactive', 'archived', 'queued', 'contact', 'reversed', 'voided_by_reversal', 'settled'], true) => 'neutral',
        in_array($status, ['dipesan', 'dikirim', 'shipped', 'sent', 'invoice_draft', 'produksi', 'confirmed', 'pengerjaan', 'siap_kirim', 'pengantaran', 'dispatched', 'in_progress', 'ordered', 'verified', 'in_payment'], true) => 'info',
        default => '',
    };
@endphp
<span class="status {{ $tone }}">{{ $labels[$status] ?? $status }}</span>
