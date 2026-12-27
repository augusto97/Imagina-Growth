<?php

use App\Domain\BankNotices\Http\BankNoticesController;
use App\Domain\BankNotices\Http\BankPaymentsController;
use Illuminate\Support\Facades\Route;

/*
 * Cobros → «Avisos del banco» (0.96.0, docs/diseno/correo-que-entra.md §5). Dentro de /api/w/{workspace} (routes/api.php).
 */

Route::get('bank-notices', [BankNoticesController::class, 'index']);
Route::patch('bank-notices/senders/{sender}', [BankNoticesController::class, 'update'])->where('sender', 'bns_[0-9A-Z]{26}');
Route::delete('bank-notices/senders/{sender}', [BankNoticesController::class, 'remove'])->where('sender', 'bns_[0-9A-Z]{26}');

Route::prefix('bank-notices/payments/{payment}')->where(['payment' => 'bpa_[0-9A-Z]{26}'])->group(function (): void {
    Route::get('words', [BankNoticesController::class, 'words']);
    Route::post('check', [BankNoticesController::class, 'check'])->middleware('throttle:120,1');
    Route::post('teach', [BankNoticesController::class, 'teach'])->middleware('throttle:30,1');
    Route::post('ignore', [BankNoticesController::class, 'ignore'])->middleware('throttle:30,1');
    Route::delete('/', [BankNoticesController::class, 'forget']);
});

// Los pagos que avisó: confirmarlos, soltarlos o decir que no son de una venta.
Route::get('bank-payments', [BankPaymentsController::class, 'index']);
Route::prefix('bank-payments/{payment}')->where(['payment' => 'bpa_[0-9A-Z]{26}'])->group(function (): void {
    Route::get('/', [BankPaymentsController::class, 'show']);
    Route::get('search', [BankPaymentsController::class, 'search'])->middleware('throttle:120,1');
    Route::post('confirm', [BankPaymentsController::class, 'confirm'])->middleware('throttle:60,1');
    Route::post('undo', [BankPaymentsController::class, 'undo'])->middleware('throttle:30,1');
    Route::post('dismiss', [BankPaymentsController::class, 'dismiss'])->middleware('throttle:60,1');
    Route::post('reopen', [BankPaymentsController::class, 'reopen'])->middleware('throttle:60,1');
});
Route::get('inbox/conversations/{conversation}/bank-payments', [BankPaymentsController::class, 'ofChat'])->where('conversation', 'cnv_[0-9A-Z]{26}');
