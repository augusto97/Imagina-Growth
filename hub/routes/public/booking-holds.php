<?php

use App\Domain\Bookings\Http\Public\BookingManageController;
use Illuminate\Support\Facades\Route;

/*
 * La hora apartada (0.79.0, M18) en la misma dirección que tendrá su cita: `/p/{clave}/cita/{token}` (routes/public/bookings.php).
 * Sin sesión ni CSRF: la protege su token de 40 caracteres y el límite por IP del controlador.
 */

Route::get('p/{publicKey}/cita/{token}/estado', [BookingManageController::class, 'status']);
Route::post('p/{publicKey}/cita/{token}/soltar', [BookingManageController::class, 'release']);
Route::post('p/{publicKey}/cita/{token}/hora', [BookingManageController::class, 'place']);
