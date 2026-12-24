<?php

use App\Domain\Billing\Http\RequirePlanModule;
use App\Domain\SalesQuotes\Http\Panel\QuoteController;
use App\Domain\SalesQuotes\Http\Panel\QuoteItemController;
use App\Domain\SalesQuotes\Http\Panel\QuoteListController;
use App\Domain\SalesQuotes\Http\Panel\QuoteMoneyController;
use App\Domain\SalesQuotes\Http\Panel\QuotePaperController;
use App\Domain\SalesQuotes\Http\Panel\QuoteSendController;
use App\Domain\SalesQuotes\Http\Panel\QuoteSettingsController;
use Illuminate\Support\Facades\Route;

/*
 * Las cotizaciones en el panel (0.92.0, docs/diseno/venta-en-el-chat.md §2). Dentro de /api/w/{workspace} (routes/api.php). La página del
 * cliente está en routes/public/sales-quotes.php.
 */
Route::get('contacts/{contact}/sales-quotes', [QuoteListController::class, 'ofContact'])->where('contact', 'ct_[0-9A-Z]{26}');

Route::prefix('sales-quotes')->group(function (): void {
    Route::get('', [QuoteListController::class, 'index']);
    Route::controller(QuoteSettingsController::class)->prefix('settings')->group(function (): void {
        Route::get('', 'show');
        Route::put('', 'update')->middleware('throttle:30,1');
        Route::post('template', 'template')->middleware('throttle:10,1');
    });
    Route::controller(QuoteController::class)->group(function (): void {
        Route::get('start', 'start');
        Route::get('templates', 'templates');
        Route::post('', 'store')->middleware([RequirePlanModule::class.':services,sales_quotes', 'throttle:60,1']);
    });
    Route::controller(QuoteItemController::class)->group(function (): void {
        Route::get('items', 'index')->middleware('throttle:240,1');
        Route::get('items/{product}/options', 'options')->where('product', 'prd_[0-9A-Z]{26}');
        Route::post('propose', 'propose')->middleware('throttle:30,1');
    });

    Route::prefix('{quote}')->where(['quote' => 'sqt_[0-9A-Z]{26}'])->group(function (): void {
        Route::controller(QuoteController::class)->group(function (): void {
            Route::get('', 'show');
            Route::put('', 'update')->middleware('throttle:120,1');
            Route::delete('', 'destroy');
            Route::post('compare', 'compare')->middleware('throttle:120,1');
            Route::post('renew', 'renew')->middleware('throttle:60,1');
            Route::post('accept', 'accept')->middleware('throttle:60,1');
            Route::post('decline', 'decline')->middleware('throttle:60,1');
            Route::post('cancel', 'cancel')->middleware('throttle:60,1');
        });
        Route::controller(QuoteSendController::class)->group(function (): void {
            Route::get('route', 'route');
            Route::post('send', 'send')->middleware('throttle:60,1');
            Route::post('remind', 'remind')->middleware('throttle:60,1');
            Route::post('link', 'link')->middleware('throttle:60,1');
        });
        Route::controller(QuoteMoneyController::class)->group(function (): void {
            Route::post('charge', 'charge')->middleware('throttle:30,1');
            Route::post('payments', 'record')->middleware('throttle:30,1');
        });
        Route::controller(QuotePaperController::class)->group(function (): void {
            Route::post('preview', 'preview')->middleware('throttle:120,1');
            Route::get('pdf', 'pdf')->middleware('throttle:30,1');
        });
    });
});
