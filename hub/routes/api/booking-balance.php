<?php

use App\Domain\Bookings\Http\BookingBalanceController;
use Illuminate\Support\Facades\Route;

/*
 * Lo que falta de una cita que se reservó con un anticipo (0.82.0, docs/diseno/anticipos-citas.md §7). Dentro de /api/w/{workspace}
 * (routes/api.php). Lo que paga el cliente desde su cita va en routes/public.
 */

Route::where(['appointment' => 'ap_[0-9A-Z]{26}', 'link' => 'pyl_[0-9A-Z]{26}'])->group(function () {
    Route::post('bookings/appointments/{appointment}/balance-link', [BookingBalanceController::class, 'link'])->middleware('throttle:30,1');
    Route::post('bookings/appointments/{appointment}/balance-paid', [BookingBalanceController::class, 'paid'])->middleware('throttle:30,1');
    Route::delete('bookings/appointments/{appointment}/balance-paid/{link}', [BookingBalanceController::class, 'undo'])->middleware('throttle:30,1');
    Route::post('bookings/appointments/{appointment}/waive-balance', [BookingBalanceController::class, 'waive'])->middleware('throttle:30,1');
});
