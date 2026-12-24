<?php

use App\Domain\SalesQuotes\Http\Public\QuotePdfController;
use App\Domain\SalesQuotes\Support\QuoteLink;
use Illuminate\Support\Facades\Route;

/*
 * La cotización en PDF, desde la página del cliente (0.92.0, docs/diseno/venta-en-el-chat.md §2.3). Va con el mismo enlace firmado de la página
 * (routes/public/sales-quotes.php), que no se escribe en los registros del servidor.
 */
Route::get('p/{publicKey}/cotizacion/{token}/pdf', QuotePdfController::class)->where(['token' => QuoteLink::PATTERN])->name('sales-quote.pdf');
