<?php

use App\Domain\Erp\Crm;
use App\Http\Controllers\AccountingController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\CrmController;
use App\Http\Controllers\DocumentDownloadController;
use App\Http\Controllers\FulfillmentController;
use App\Http\Controllers\GeneralBillController;
use App\Http\Controllers\OdooUploadController;
use App\Http\Controllers\PurchasingController;
use App\Http\Controllers\PushController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\SalesController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StockCountController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Middleware\LogRequests;
use Illuminate\Support\Facades\Route;

// Setiap kunjungan halaman dan aksi dicatat ke log harian (storage/logs/laravel-YYYY-MM-DD.log).
Route::middleware(LogRequests::class)->group(function (): void {
    Route::middleware('guest')->group(function (): void {
        Route::get('/login', [SessionController::class, 'show'])->name('login');
        Route::post('/login', [SessionController::class, 'login'])->middleware('throttle:login')->name('session.store');
        Route::get('/login/autentikator', [SessionController::class, 'totp'])->name('login.totp');
        Route::post('/login/autentikator', [SessionController::class, 'verifyTotp'])->middleware('throttle:login-totp')->name('login.totp.verify');
    });

    Route::middleware(['auth', SessionController::class])->group(function (): void {
        Route::get('/', [WorkspaceController::class, 'dashboard'])->name('dashboard');
        Route::get('/keuangan', [ReportsController::class, 'dashboard'])->name('finance.dashboard');
        Route::redirect('/dashboard/keuangan', '/keuangan');
        Route::post('/logout', [SessionController::class, 'logout'])->name('logout');
        Route::post('/session/activity', fn () => response()->noContent())->name('session.activity');

        Route::get('/imports/data', [OdooUploadController::class, 'index'])->name('odoo-import.index');
        Route::post('/imports/data', [OdooUploadController::class, 'store'])->name('odoo-import.store');
        Route::post('/imports/data/workbook/preview', [OdooUploadController::class, 'previewWorkbook'])->name('odoo-import.workbook.upload');
        Route::get('/imports/data/workbook/preview', [OdooUploadController::class, 'showWorkbookPreview'])->name('odoo-import.workbook.preview');
        Route::post('/imports/data/workbook/confirm', [OdooUploadController::class, 'confirmWorkbook'])->name('odoo-import.workbook.confirm');
        Route::get('/imports/data/purchase/{id}', [PurchasingController::class, 'createFromImport'])->whereNumber('id')->name('odoo-import.purchase.create');
        Route::post('/imports/data/purchase/{id}', [PurchasingController::class, 'storeFromImport'])->whereNumber('id')->name('odoo-import.purchase.store');
        Route::post('/imports/data/opening/{id}', [OdooUploadController::class, 'activateOpening'])->whereNumber('id')->name('odoo-import.opening.activate');
        Route::post('/imports/data/contact/{id}/classify', [OdooUploadController::class, 'classifyContact'])->whereNumber('id')->name('odoo-import.contact.classify');

        Route::get('/master/products/varian/{id}', [WorkspaceController::class, 'importedProduct'])->whereNumber('id')->name('products.variant');
        Route::patch('/master/products/varian/{id}/archive', [WorkspaceController::class, 'archiveVariant'])->whereNumber('id')->name('products.variant.archive');

        Route::get('/master/{module}', [WorkspaceController::class, 'index'])->whereIn('module', ['customers', 'vendors', 'products', 'leads'])->name('master.index');
        Route::get('/master/{module}/new', [WorkspaceController::class, 'form'])->whereIn('module', ['customers', 'vendors', 'products', 'leads'])->name('master.create');
        Route::post('/master/{module}', [WorkspaceController::class, 'save'])->whereIn('module', ['customers', 'vendors', 'products', 'leads'])->name('master.store');
        Route::get('/master/{module}/{id}', [WorkspaceController::class, 'form'])->whereIn('module', ['customers', 'vendors', 'products', 'leads'])->whereNumber('id')->name('master.edit');
        Route::put('/master/{module}/{id}', [WorkspaceController::class, 'save'])->whereIn('module', ['customers', 'vendors', 'products', 'leads'])->whereNumber('id')->name('master.update');
        Route::delete('/master/{module}/{id}', [WorkspaceController::class, 'destroy'])->whereIn('module', ['customers', 'vendors', 'products', 'leads'])->whereNumber('id')->name('master.destroy');
        Route::post('/products/{id}/stock', [WorkspaceController::class, 'setStock'])->whereNumber('id')->name('products.stock');
        Route::post('/stok/penerimaan/{receipt}/konfirmasi', [WorkspaceController::class, 'confirmReceipt'])->whereNumber('receipt')->name('stock.receipt.confirm');
        Route::patch('/products/{id}/status', [WorkspaceController::class, 'setStatus'])->whereNumber('id')->name('products.status');
        Route::post('/products/{id}/conversions', [WorkspaceController::class, 'conversion'])->whereNumber('id')->name('products.conversion');
        Route::delete('/products/{id}/conversions/{unit}', [WorkspaceController::class, 'deleteConversion'])->whereNumber('id')->name('products.conversion.destroy');
        Route::get('/prospek', [CrmController::class, 'pipeline'])->name('crm.pipeline');
        Route::post('/prospek/{id}/tahap/{status}', [CrmController::class, 'move'])->whereNumber('id')->whereIn('status', array_keys(Crm::STAGES))->name('crm.move');
        Route::post('/prospek/{id}/gagal', [CrmController::class, 'lose'])->whereNumber('id')->name('crm.lose');
        Route::post('/prospek/{id}/penawaran', [CrmController::class, 'offer'])->whereNumber('id')->name('crm.offer');
        Route::post('/prospek/{id}/follow-up/{activity}/selesai', [CrmController::class, 'followUpDone'])->whereNumber(['id', 'activity'])->name('crm.follow-up.done');
        Route::post('/repeat-order/{reminder}/dihubungi', [CrmController::class, 'contacted'])->whereNumber('reminder')->name('crm.reminder.contacted');
        Route::post('/leads/{id}/convert', [WorkspaceController::class, 'convertLead'])->whereNumber('id')->name('leads.convert');
        Route::post('/leads/{id}/activities', [WorkspaceController::class, 'followUp'])->whereNumber('id')->name('leads.follow-up');
        Route::put('/leads/{id}/activities/{activity}', [WorkspaceController::class, 'updateActivity'])->whereNumber(['id', 'activity'])->name('leads.follow-up.update');
        Route::post('/leads/{id}/activities/{activity}/complete', [WorkspaceController::class, 'closeFollowUp'])->whereNumber(['id', 'activity'])->name('leads.follow-up.complete');
        Route::delete('/leads/{id}/activities/{activity}', [WorkspaceController::class, 'destroyActivity'])->whereNumber(['id', 'activity'])->name('leads.follow-up.destroy');

        foreach (['quotations' => 'quotations', 'sales-orders' => 'sales_orders'] as $route => $table) {
            Route::get('/'.$route, [SalesController::class, 'index'])->defaults('type', $table)->name($route.'.index');
            Route::get('/'.$route.'/new', [SalesController::class, 'create'])->defaults('type', $table)->name($route.'.create');
            Route::post('/'.$route, [SalesController::class, 'store'])->defaults('type', $table)->name($route.'.store');
            Route::get('/'.$route.'/{id}', [SalesController::class, 'show'])->whereNumber('id')->defaults('type', $table)->name($route.'.show');
            Route::get('/'.$route.'/dokumen/{id}', [SalesController::class, 'showImported'])->whereNumber('id')->defaults('type', $table)->name($route.'.document');
            Route::put('/'.$route.'/dokumen/{id}', [SalesController::class, 'updateImported'])->whereNumber('id')->defaults('type', $table)->name($route.'.document.update');
            Route::get('/'.$route.'/{id}/edit', [SalesController::class, 'edit'])->whereNumber('id')->defaults('type', $table)->name($route.'.edit');
            Route::put('/'.$route.'/{id}', [SalesController::class, 'update'])->whereNumber('id')->defaults('type', $table)->name($route.'.update');
        }
        Route::post('/quotations/{id}/convert', [SalesController::class, 'convert'])->whereNumber('id')->name('quotations.convert');
        Route::post('/quotations/{id}/revise', [SalesController::class, 'revise'])->whereNumber('id')->name('quotations.revise');
        Route::delete('/quotations/{id}', [SalesController::class, 'destroyQuote'])->whereNumber('id')->name('quotations.destroy');
        Route::post('/quotations/{id}/{action}', [SalesController::class, 'quoteAction'])->whereNumber('id')->whereIn('action', ['send', 'accept', 'reject'])->name('quotations.action');
        Route::post('/sales-orders/{id}/confirm', [SalesController::class, 'confirm'])->whereNumber('id')->name('sales-orders.confirm');
        Route::post('/sales-orders/{id}/duplicate', [SalesController::class, 'duplicate'])->whereNumber('id')->name('sales-orders.duplicate');
        Route::post('/sales-orders/bulk', [SalesController::class, 'bulk'])->name('sales-orders.bulk');
        Route::post('/sales-orders/{id}/biaya-langsung', [SalesController::class, 'addCost'])->whereNumber('id')->name('sales-orders.costs.store');
        Route::delete('/sales-orders/{id}/biaya-langsung/{cost}', [SalesController::class, 'removeCost'])->whereNumber(['id', 'cost'])->name('sales-orders.costs.destroy');
        Route::post('/sales-orders/{id}/penawaran/{action}', [SalesController::class, 'offer'])->whereNumber('id')->whereIn('action', ['sent', 'rejected', 'reopen'])->name('sales-orders.offer');
        Route::post('/sales-orders/{id}/stage', [SalesController::class, 'changeStage'])->whereNumber('id')->name('sales-orders.stage');
        Route::put('/sales-orders/{id}/details', [SalesController::class, 'updateDetails'])->whereNumber('id')->name('sales-orders.details.update');
        Route::get('/sales-orders/{order}/{type}/{id}', [SalesController::class, 'showDocument'])->whereNumber(['order', 'id'])
            ->whereIn('type', ['work-order', 'invoice', 'payment'])->name('sales-orders.linked');
        Route::put('/sales-orders/{id}/items/{line}', [SalesController::class, 'updateLine'])->whereNumber(['id', 'line'])->name('sales-orders.items.update');
        Route::delete('/sales-orders/{id}/items/{line}', [SalesController::class, 'destroyLine'])->whereNumber(['id', 'line'])->name('sales-orders.items.destroy');
        Route::post('/sales-orders/{id}/items', [SalesController::class, 'addOrderItems'])->whereNumber('id')->name('sales-orders.items.store');
        Route::post('/sales-orders/dokumen/{id}/items', [SalesController::class, 'saveImportedItems'])->whereNumber('id')->name('sales-orders.document.items.store');
        Route::delete('/sales-orders/{id}', [SalesController::class, 'destroy'])->whereNumber('id')->name('sales-orders.destroy');

        Route::post('/notifikasi/perangkat', [PushController::class, 'subscribe'])->name('push.subscribe');
        Route::delete('/notifikasi/perangkat', [PushController::class, 'unsubscribe'])->name('push.unsubscribe');
        Route::get('/notifikasi/terbaru', [PushController::class, 'latest'])->name('push.latest');
        Route::post('/notifikasi/tes', [PushController::class, 'test'])->middleware('throttle:5,1')->name('push.test');
        Route::get('/settings/profile', [SettingsController::class, 'profile'])->name('settings.profile');
        Route::put('/settings/profile/password', [SettingsController::class, 'updatePassword'])->name('settings.password');
        Route::get('/settings/users', [SettingsController::class, 'users'])->name('settings.users');
        Route::post('/settings/users', [SettingsController::class, 'store'])->name('settings.users.store');
        Route::put('/settings/users/{user}', [SettingsController::class, 'update'])->name('settings.users.update');
        Route::delete('/settings/users/{user}', [SettingsController::class, 'destroy'])->name('settings.users.destroy');
        Route::get('/settings/audit', [SettingsController::class, 'audit'])->name('settings.audit');
        Route::controller(BackupController::class)->group(function (): void {
            Route::get('/settings/backup', 'show')->name('settings.backup');
            Route::post('/settings/backup', 'run')->name('settings.backup.run');
            Route::post('/settings/backup/unduh', 'download')->name('settings.backup.download');
            Route::post('/settings/backup/kunci', 'key')->name('settings.backup.key');
            Route::post('/settings/backup/google', 'connect')->name('settings.backup.google');
            Route::get('/settings/backup/google/callback', 'callback')->name('settings.backup.google.callback');
            Route::delete('/settings/backup/google', 'disconnect')->name('settings.backup.google.disconnect');
        });
    });

    Route::middleware(['auth', SessionController::class])->group(function (): void {
        Route::get('/tagihan', [GeneralBillController::class, 'index'])->name('general-bills.index');
        Route::post('/tagihan/bulk', [GeneralBillController::class, 'bulk'])->name('general-bills.bulk');
        Route::post('/tagihan/{id}/pay', [GeneralBillController::class, 'pay'])->whereNumber('id')->name('general-bills.pay');
        Route::post('/tagihan/{id}/repeat', [GeneralBillController::class, 'repeat'])->whereNumber('id')->name('general-bills.repeat');
        Route::get('/supplier-bills/new', [GeneralBillController::class, 'create'])->name('general-bills.create');
        Route::post('/supplier-bills/general', [GeneralBillController::class, 'store'])->name('general-bills.store');
        Route::get('/supplier-bills/general/{id}', [GeneralBillController::class, 'show'])->whereNumber('id')->name('general-bills.show');
        Route::get('/supplier-bills/general/{id}/edit', [GeneralBillController::class, 'edit'])->whereNumber('id')->name('general-bills.edit');
        Route::put('/supplier-bills/general/{id}', [GeneralBillController::class, 'update'])->whereNumber('id')->name('general-bills.update');
        Route::post('/supplier-bills/general/{id}/batal', [GeneralBillController::class, 'cancel'])->whereNumber('id')->name('general-bills.cancel');
        Route::delete('/supplier-bills/general/{id}', [GeneralBillController::class, 'destroy'])->whereNumber('id')->name('general-bills.destroy');
        Route::post('/supplier-bills/general/{id}/post', [GeneralBillController::class, 'post'])->whereNumber('id')->name('general-bills.post');
        Route::get('/purchase-orders', [PurchasingController::class, 'index'])->name('purchase-orders.index');
        Route::get('/purchase-orders/new', [PurchasingController::class, 'create'])->name('purchase-orders.create');
        Route::post('/purchase-orders', [PurchasingController::class, 'store'])->name('purchase-orders.store');
        Route::get('/purchase-orders/{id}', [PurchasingController::class, 'show'])->whereNumber('id')->name('purchase-orders.show');
        Route::get('/purchase-orders/{id}/edit', [PurchasingController::class, 'edit'])->whereNumber('id')->name('purchase-orders.edit');
        Route::put('/purchase-orders/{id}', [PurchasingController::class, 'update'])->whereNumber('id')->name('purchase-orders.update');
        Route::delete('/purchase-orders/{id}', [PurchasingController::class, 'destroy'])->whereNumber('id')->name('purchase-orders.destroy');
        Route::post('/purchase-orders/{id}/cancel', [PurchasingController::class, 'cancel'])->whereNumber('id')->name('purchase-orders.cancel');
        Route::post('/purchase-orders/{id}/order', [PurchasingController::class, 'order'])->whereNumber('id')->name('purchase-orders.order');
        Route::post('/purchase-orders/bulk', [PurchasingController::class, 'bulk'])->name('purchase-orders.bulk');
        Route::post('/purchase-orders/{id}/ship', [PurchasingController::class, 'ship'])->whereNumber('id')->name('purchase-orders.ship');
        Route::post('/purchase-orders/{id}/complete', [PurchasingController::class, 'complete'])->whereNumber('id')->name('purchase-orders.complete');
        Route::post('/purchase-orders/{id}/repeat', [PurchasingController::class, 'repeat'])->whereNumber('id')->name('purchase-orders.repeat');
        Route::post('/purchase-orders/{id}/receipts', [PurchasingController::class, 'receive'])->whereNumber('id')->name('purchase-orders.receipt');
        Route::put('/goods-receipts/{id}', [PurchasingController::class, 'updateReceipt'])->whereNumber('id')->name('goods-receipts.update');
        Route::delete('/goods-receipts/{id}', [PurchasingController::class, 'destroyReceipt'])->whereNumber('id')->name('goods-receipts.destroy');
        Route::post('/purchase-orders/{id}/bills', [PurchasingController::class, 'bill'])->whereNumber('id')->name('purchase-orders.bill');
        Route::put('/supplier-bills/{id}', [PurchasingController::class, 'updateBill'])->whereNumber('id')->name('supplier-bills.update');
        Route::delete('/supplier-bills/{id}', [PurchasingController::class, 'destroyBill'])->whereNumber('id')->name('supplier-bills.destroy');
        Route::post('/goods-receipts/{id}/return', [PurchasingController::class, 'returnReceipt'])->whereNumber('id')->name('goods-receipts.return');
        Route::post('/goods-receipts/{id}/post', [PurchasingController::class, 'postReceipt'])->whereNumber('id')->name('goods-receipts.post');
        Route::post('/purchase-returns/{id}/allocate-credit', [PurchasingController::class, 'applyVendorCredit'])->whereNumber('id')->name('purchase-returns.credit');
        Route::post('/supplier-bills/{id}/post', [PurchasingController::class, 'postBill'])->whereNumber('id')->name('supplier-bills.post');
        Route::get('/inventory/movements', [PurchasingController::class, 'movements'])->name('inventory.movements');
        Route::get('/inventory', [PurchasingController::class, 'inventory'])->name('inventory.index');
        Route::post('/inventory/opening-import', [PurchasingController::class, 'activateOpening'])->name('inventory.opening-import');

        Route::get('/invoices', [BillingController::class, 'invoices'])->name('invoices.index');
        Route::get('/invoices/{id}', [BillingController::class, 'invoice'])->whereNumber('id')->name('invoices.show');
        Route::put('/invoices/{id}', [BillingController::class, 'updateInvoice'])->whereNumber('id')->name('invoices.update');
        Route::post('/invoices/{id}/attachment', [BillingController::class, 'uploadInvoiceAttachment'])->whereNumber('id')->name('invoices.attachment.store');
        Route::get('/invoices/{id}/attachment', [BillingController::class, 'invoiceAttachment'])->whereNumber('id')->name('invoices.attachment.show');
        Route::post('/sales-orders/{id}/invoices', [BillingController::class, 'createInvoice'])->whereNumber('id')->name('invoices.store');
        Route::post('/invoices/{id}/post', [BillingController::class, 'postInvoice'])->whereNumber('id')->name('invoices.post');
        Route::post('/invoices/{id}/credit-notes', [BillingController::class, 'credit'])->whereNumber('id')->name('invoices.credit');
        Route::post('/invoices/{id}/cancel', [BillingController::class, 'cancelInvoice'])->whereNumber('id')->name('invoices.cancel');
        Route::post('/invoices/{id}/tolak', [BillingController::class, 'rejectInvoice'])->whereNumber('id')->name('invoices.reject');
        Route::delete('/invoices/{id}', [BillingController::class, 'destroyInvoice'])->whereNumber('id')->name('invoices.destroy');
        Route::get('/payments', [BillingController::class, 'payments'])->name('payments.index');
        Route::post('/payments', [BillingController::class, 'createPayment'])->name('payments.store');
        Route::post('/sales-orders/{id}/payments', [BillingController::class, 'receiveOrderPayment'])->whereNumber('id')->name('sales-orders.payments.store');
        Route::get('/payments/{id}', [BillingController::class, 'payment'])->whereNumber('id')->name('payments.show');
        Route::put('/payments/{id}', [BillingController::class, 'updatePayment'])->whereNumber('id')->name('payments.update');
        Route::get('/payments/{id}/proof', [BillingController::class, 'proof'])->whereNumber('id')->name('payments.proof');
        Route::post('/payments/{id}/proof', [BillingController::class, 'uploadPaymentProof'])->whereNumber('id')->name('payments.proof.store');
        Route::delete('/payments/{id}', [BillingController::class, 'deletePayment'])->whereNumber('id')->name('payments.destroy');
        Route::post('/payments/{id}/refunds', [BillingController::class, 'refund'])->whereNumber('id')->name('payments.refund');
        Route::post('/payments/{id}/allocate', [BillingController::class, 'allocate'])->whereNumber('id')->name('payments.allocate');
        Route::post('/payments/{id}/{action}', [BillingController::class, 'paymentAction'])->whereNumber('id')->whereIn('action', ['verify', 'post', 'reverse'])->name('payments.action');
        Route::get('/accounting/settings', [BillingController::class, 'accounting'])->name('accounting.settings');
        Route::put('/accounting/payment-mode', [BillingController::class, 'updatePaymentMode'])->name('accounting.payment-mode');
        Route::post('/accounting/accounts', [BillingController::class, 'cashAccount'])->name('accounting.accounts');
        Route::put('/accounting/accounts/{id}', [BillingController::class, 'updateCashAccount'])->whereNumber('id')->name('accounting.accounts.update');
        Route::delete('/accounting/accounts/{id}', [BillingController::class, 'destroyCashAccount'])->whereNumber('id')->name('accounting.accounts.destroy');
        Route::post('/accounting/periods', [BillingController::class, 'fiscalPeriod'])->name('accounting.periods');
        Route::post('/accounting/periods/{id}/lock', [BillingController::class, 'lockPeriod'])->whereNumber('id')->name('accounting.periods.lock');
    });

    Route::middleware(['auth', SessionController::class])->controller(FulfillmentController::class)->group(function (): void {
        Route::get('/work-orders', 'production')->name('work-orders.index');
        Route::get('/work-orders/{id}', 'work')->whereNumber('id')->name('work-orders.show');
        Route::post('/sales-orders/{id}/work-orders', 'createWork')->whereNumber('id')->name('work-orders.store');
        Route::put('/work-orders/{id}', 'updateWork')->whereNumber('id')->name('work-orders.update');
        Route::delete('/work-orders/{id}', 'destroyWork')->whereNumber('id')->name('work-orders.destroy');
        Route::post('/work-orders/{id}/designs', 'uploadDesign')->whereNumber('id')->name('work-orders.designs.store');
        Route::get('/work-orders/{id}/designs/{design}', 'design')->whereNumber(['id', 'design'])->name('work-orders.designs.show');
        Route::post('/work-orders/{id}/designs/{design}/review', 'review')->whereNumber(['id', 'design'])->name('work-orders.designs.review');
        Route::post('/work-orders/{id}/start', 'start')->whereNumber('id')->name('work-orders.start');
        Route::post('/work-orders/{id}/tahap', 'workStage')->whereNumber('id')->name('work-orders.stage');
        Route::post('/work-orders/{id}/issue-material', 'issue')->whereNumber('id')->name('work-orders.issue');
        Route::post('/work-orders/{id}/materials', 'planMaterial')->whereNumber('id')->name('work-orders.materials');
        Route::post('/work-orders/{id}/return-material', 'returnMaterial')->whereNumber('id')->name('work-orders.return-material');
        Route::post('/work-orders/{id}/allocate-expense', 'allocateExpense')->whereNumber('id')->name('work-orders.allocate-expense');
        Route::post('/work-orders/{id}/complete', 'complete')->whereNumber('id')->name('work-orders.complete');
        Route::post('/work-orders/{id}/selesai', 'finishWork')->whereNumber('id')->name('work-orders.finish');

        Route::get('/deliveries', 'deliveries')->name('deliveries.index');
        Route::get('/sales-orders/{order}/surat-jalan/{id}', 'showOrderDelivery')->whereNumber(['order', 'id'])->name('sales-orders.delivery');
        Route::get('/deliveries/{id}', 'showDelivery')->whereNumber('id')->name('deliveries.show');
        Route::get('/deliveries/{id}/proof', 'deliveryProof')->whereNumber('id')->name('deliveries.proof');
        Route::post('/sales-orders/{id}/deliveries', 'createDelivery')->whereNumber('id')->name('deliveries.store');
        Route::put('/deliveries/{id}', 'updateDelivery')->whereNumber('id')->name('deliveries.update');
        Route::delete('/deliveries/{id}', 'destroyDelivery')->whereNumber('id')->name('deliveries.destroy');
        Route::post('/deliveries/{id}/dispatch', 'dispatch')->whereNumber('id')->name('deliveries.dispatch');
        Route::post('/deliveries/{id}/confirm-receipt', 'receive')->whereNumber('id')->name('deliveries.receive');
        Route::post('/deliveries/{id}/fail', 'failDelivery')->whereNumber('id')->name('deliveries.fail');
        Route::post('/deliveries/{id}/return', 'returnDelivery')->whereNumber('id')->name('deliveries.return');
        Route::post('/sales-orders/{id}/approve-credit', 'approveCredit')->whereNumber('id')->name('sales-orders.credit');
        Route::post('/sales-orders/{id}/cancel', 'cancelOrder')->whereNumber('id')->name('sales-orders.cancel');
    });

    Route::middleware(['auth', SessionController::class])->group(function (): void {
        Route::controller(AccountingController::class)->group(function (): void {
            Route::get('/accounting/operations', 'index')->name('accounting.operations');
            Route::get('/accounting/journals', 'journals')->name('accounting.journals');
            Route::get('/accounting/journals/entri/{id}', 'importedEntry')->whereNumber('id')->name('accounting.journals.entry');
            Route::put('/accounting/journals/entri/{id}', 'updateImportedEntry')->whereNumber('id')->name('accounting.journals.entry.update');
            Route::get('/expenses/new', 'createExpense')->name('expenses.create');
            Route::post('/expenses/record', 'recordExpense')->name('expenses.record');
            Route::post('/expenses', 'expense')->name('expenses.store');
            Route::put('/expenses/{id}', 'updateExpense')->whereNumber('id')->name('expenses.update');
            Route::delete('/expenses/{id}', 'destroyExpense')->whereNumber('id')->name('expenses.destroy');
            Route::post('/expenses/{id}/approve', 'approveExpense')->whereNumber('id')->name('expenses.approve');
            Route::post('/expenses/{id}/pay', 'payExpense')->whereNumber('id')->name('expenses.pay');
            Route::get('/expenses/{id}/proof', 'proof')->whereNumber('id')->name('expenses.proof');
            Route::post('/expenses/{id}/proof', 'uploadProof')->whereNumber('id')->name('expenses.proof.store');
            Route::post('/accounting/transfers', 'transfer')->name('accounting.transfer');
            Route::post('/journal-entries/{id}/reverse', 'reverse')->whereNumber('id')->name('journal-entries.reverse');
            Route::post('/bank-statements/import', 'importStatement')->name('bank-statements.import');
            Route::post('/bank-statements', 'statement')->name('bank-statements.store');
            Route::put('/bank-statements/{id}', 'updateStatement')->whereNumber('id')->name('bank-statements.update');
            Route::post('/bank-statements/{id}/match', 'matchLine')->whereNumber('id')->name('bank-statements.match');
            Route::post('/bank-statements/{id}/match-payment', 'matchPayment')->whereNumber('id')->name('bank-statements.match-payment');
            Route::post('/bank-payment-matches/{id}/reverse', 'reversePaymentMatch')->whereNumber('id')->name('bank-payment-matches.reverse');
            Route::delete('/bank-statements/{id}', 'destroyStatement')->whereNumber('id')->name('bank-statements.destroy');
        });
        Route::get('/reports/{report?}', [ReportsController::class, 'show'])->name('reports.show');
        Route::post('/reports/{report}/export', [ReportsController::class, 'export'])->name('reports.export');
    });

    Route::middleware(['auth', SessionController::class])->controller(StockCountController::class)->group(function (): void {
        Route::get('/stock-counts', 'index')->name('stock-counts.index');
        Route::post('/stock-counts', 'create')->name('stock-counts.store');
        Route::delete('/stock-counts/{id}', 'destroy')->whereNumber('id')->name('stock-counts.destroy');
        Route::post('/stock-counts/{id}/submit', 'submit')->whereNumber('id')->name('stock-counts.submit');
        Route::post('/stock-counts/{id}/post', 'post')->whereNumber('id')->name('stock-counts.post');
    });

    Route::middleware(['auth', SessionController::class])->controller(DocumentDownloadController::class)->group(function (): void {
        Route::post('/quotations/{id}/pdf', 'quote')->whereNumber('id')->name('quotations.pdf');
        Route::post('/sales-orders/{id}/pdf', 'order')->whereNumber('id')->name('sales-orders.pdf');
        Route::post('/invoices/{id}/pdf', 'invoice')->whereNumber('id')->name('invoices.pdf');
        Route::post('/deliveries/{id}/pdf', 'delivery')->whereNumber('id')->name('deliveries.pdf');
    });
});
