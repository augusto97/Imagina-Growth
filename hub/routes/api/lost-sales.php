<?php

use App\Domain\Inbox\Http\LostSalesController;
use Illuminate\Support\Facades\Route;

/*
 * Ventas que se quedaron en los chats (0.50.0, modulos.md M11): el informe. La lista y el mensaje para recuperar cada
 * venta van por «Escribirles uno por uno» (routes/api/segments.php, `source=lost_sales:{días}[:{causa}]`).
 */

Route::get('inbox/lost-sales', [LostSalesController::class, 'show']);
