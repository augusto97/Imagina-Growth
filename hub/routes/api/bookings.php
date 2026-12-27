<?php

use App\Domain\Billing\Http\RequirePlanModule;
use App\Domain\Bookings\Http\BookingController;
use App\Domain\Bookings\Http\CalendarChangeController;
use App\Domain\Bookings\Http\UnmarkedVisitsController;
use Illuminate\Support\Facades\Route;

/*
 * Agenda de citas (modulos.md M18). Dentro de /api/w/{workspace} (routes/api.php). Los servicios van en
 * routes/api/booking-services.php (0.79.0).
 */

Route::get('bookings', [BookingController::class, 'overview']);
Route::put('bookings/settings', [BookingController::class, 'settings']);
// Vista previa en vivo de la página de reservas y su logo y portada (0.59.0).
Route::post('bookings/page-preview', [BookingController::class, 'pagePreview'])->middleware('throttle:120,1');
Route::post('bookings/page/images', [BookingController::class, 'uploadImage'])->middleware('throttle:20,1');
Route::delete('bookings/page/images/{kind}', [BookingController::class, 'deleteImage'])->whereIn('kind', ['logo', 'cover']);
Route::put('bookings/availability', [BookingController::class, 'availability']);
// Si las citas usan otro horario que el de Tu negocio (0.84.0).
Route::get('bookings/hours', [BookingController::class, 'hours']);
Route::post('bookings/staff', [BookingController::class, 'saveStaff']);
Route::patch('bookings/staff/{staff}', [BookingController::class, 'saveStaff']);
Route::delete('bookings/staff/{staff}', [BookingController::class, 'deleteStaff']);
Route::match(['post', 'delete'], 'bookings/staff/{staff}/google', [BookingController::class, 'google']);
Route::post('bookings/staff/{staff}/calendar/{provider}', [BookingController::class, 'calendar'])->whereIn('provider', ['google', 'microsoft']);
Route::delete('bookings/staff/{staff}/calendar', [BookingController::class, 'calendar']);
Route::get('bookings/slots', [BookingController::class, 'slots']);
Route::get('bookings/metrics', [BookingController::class, 'metrics']);
Route::get('bookings/appointments', [BookingController::class, 'appointments']);
// Cuántas hay cada día (0.84.0): el mes y los puntos del calendario chico.
Route::get('bookings/appointment-days', [BookingController::class, 'days']);
Route::get('bookings/appointments/{appointment}', [BookingController::class, 'showAppointment'])->where('appointment', 'ap_[0-9A-Z]{26}');
// Las que ya pasaron y nadie dijo si la persona llegó (0.94.0): se marcan varias a la vez y se puede deshacer.
Route::get('bookings/unmarked', [UnmarkedVisitsController::class, 'index']);
Route::post('bookings/unmarked', [UnmarkedVisitsController::class, 'mark'])->middleware('throttle:60,1');
Route::post('bookings/unmarked/undo', [UnmarkedVisitsController::class, 'undo'])->middleware('throttle:60,1');
// Las que alguien movió o borró en su Google Calendar u Outlook (0.80.0).
Route::get('bookings/calendar-changes', [CalendarChangeController::class, 'index']);
Route::post('bookings/appointments/{appointment}/calendar-keep', [CalendarChangeController::class, 'keep'])->where('appointment', 'ap_[0-9A-Z]{26}');
Route::post('bookings/appointments', [BookingController::class, 'book'])->middleware(RequirePlanModule::class.':bookings');
Route::post('bookings/appointments/{appointment}/{action}', [BookingController::class, 'change'])
    ->whereIn('action', ['confirm', 'complete', 'no-show', 'cancel', 'reschedule', 'staff']);
