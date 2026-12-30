<?php

return [
    /** The page for importing data from the previous system; closed after migration. */
    'legacy_import' => (bool) env('ERP_LEGACY_IMPORT', false),
    'repeat_days' => collect(explode(',', (string) env('ERP_REPEAT_DAYS', '30,60,90')))
        ->map(fn (string $interval): int => (int) $interval)->filter(fn (int $interval): bool => $interval > 0 && $interval <= 365)->unique()->values()->all(),
    'backup' => [
        'path' => env('ERP_BACKUP_PATH'),
        'key' => env('ERP_BACKUP_KEY'),
    ],
    'company' => [
        'name' => env('ERP_COMPANY_NAME', 'CONTOH PRODUKSI'),
        'address' => env('ERP_COMPANY_ADDRESS'),
        'contact' => env('ERP_COMPANY_CONTACT'),
        'logo' => env('ERP_COMPANY_LOGO_JPEG'),
        'payment_instructions' => env('ERP_PAYMENT_INSTRUCTIONS'),
    ],
    /** Printed documents (faktur, penawaran, surat jalan) follow the official invoice blueprint. */
    'documents' => [
        'brand_name' => env('ERP_DOCUMENT_BRAND_NAME', 'Contoh Produksi'),
        'brand_location' => env('ERP_DOCUMENT_BRAND_LOCATION', 'Indonesia'),
        'tagline' => env('ERP_DOCUMENT_TAGLINE', '#ContohUntukmu'),
        'email' => env('ERP_DOCUMENT_EMAIL', 'halo@example.com'),
        'payment_account' => env('ERP_PAYMENT_ACCOUNT', 'Bank Contoh 000-000-0000 a.n. Rekening Demo'),
        'terms' => array_values(array_filter(array_map('trim', explode('|', (string) env('ERP_DOCUMENT_TERMS',
            'Pesanan yang sudah masuk tahap produksi tidak dapat dibatalkan.|'
            .'Pembayaran melalui rekening resmi yang tertera pada faktur.|'
            .'Pihak Contoh Produksi berhak menggunakan hasil produksi sebagai portofolio promosi kecuali ada permintaan khusus dari pelanggan|'
            .'Perbedaan warna cetak 10-20% dari desain digital merupakan hal wajar dalam proses produksi.|'
            .'Kerusakan akibat ekspedisi di luar tanggung jawab pihak produksi.'))))),
    ],
];
