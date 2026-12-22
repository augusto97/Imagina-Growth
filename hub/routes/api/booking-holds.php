<?php

use App\Domain\Bookings\Http\BookingHoldController;
use Illuminate\Support\Facades\Route;

/*
 * Las horas apartadas y las devoluciones (0.79.0, modulos.md M18). Dentro de /api/w/{workspace} (routes/api.php). Ninguna pide
 * el módulo del plan: lo pagado se atiende aunque el plan haya cambiado.
 */

Route::post('bookings/holds/{hold}/resend', [BookingHoldController::class, 'resend'])->middleware('throttle:20,1');
Route::post('bookings/holds/{hold}/release', [BookingHoldController::class, 'release']);
Route::post('bookings/holds/{hold}/place', [BookingHoldController::class, 'place']);
Route::post('bookings/holds/{hold}/refunded', [BookingHoldController::class, 'refundedHold']);
Route::post('bookings/appointments/{appointment}/refunded', [BookingHoldController::class, 'refundedAppointment']);
