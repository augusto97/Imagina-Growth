<?php

use App\Domain\Billing\Http\RequirePlanModule;
use App\Domain\Bookings\Http\BookingAccessLinkController;
use App\Domain\Bookings\Http\BookingServiceController;
use Illuminate\Support\Facades\Route;

/*
 * Los servicios de la agenda (modulos.md M18), lo que puede agendar cada persona y sus enlaces personales (0.79.0). Dentro de
 * /api/w/{workspace} (routes/api.php). Separado de routes/api/bookings.php en la 0.79.0.
 */

Route::post('bookings/services', [BookingServiceController::class, 'saveService'])->middleware(RequirePlanModule::class.':bookings');
Route::get('bookings/services/for/{contact}', [BookingServiceController::class, 'forContact']);
Route::patch('bookings/services/{service}', [BookingServiceController::class, 'saveService']);
Route::delete('bookings/services/{service}', [BookingServiceController::class, 'deleteService']);
Route::post('bookings/access-links', [BookingAccessLinkController::class, 'store'])->middleware([RequirePlanModule::class.':bookings', 'throttle:30,1']);
Route::delete('bookings/access-links/{link}', [BookingAccessLinkController::class, 'destroy']);
