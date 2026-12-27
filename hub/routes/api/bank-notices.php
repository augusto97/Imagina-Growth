<?php

use App\Domain\BankNotices\Http\BankNoticesController;
use Illuminate\Support\Facades\Route;

/*
 * Cobros → «Avisos del banco» (0.96.0, docs/diseno/correo-que-entra.md §5). Dentro de /api/w/{workspace} (routes/api.php).
 */

Route::get('bank-notices', [BankNoticesController::class, 'index']);
Route::delete('bank-notices/senders/{sender}', [BankNoticesController::class, 'remove'])->where('sender', 'bns_[0-9A-Z]{26}');

Route::prefix('bank-notices/payments/{payment}')->where(['payment' => 'bpa_[0-9A-Z]{26}'])->group(function (): void {
    Route::get('words', [BankNoticesController::class, 'words']);
    Route::post('check', [BankNoticesController::class, 'check'])->middleware('throttle:120,1');
    Route::post('teach', [BankNoticesController::class, 'teach'])->middleware('throttle:30,1');
    Route::post('ignore', [BankNoticesController::class, 'ignore'])->middleware('throttle:30,1');
    Route::delete('/', [BankNoticesController::class, 'forget']);
});
