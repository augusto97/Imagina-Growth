<?php

use App\Domain\Bookings\Http\Public\BookingLinkController;
use App\Domain\Bookings\Http\Public\BookingManageController;
use App\Domain\Bookings\Http\Public\BookingPageController;
use App\Domain\Bookings\Http\Public\PackagePageController;
use Illuminate\Support\Facades\Route;

/*
 * Página pública de reservas (M18, api-connector.md §8.3). Sin sesión ni CSRF:
 * la clave es la pública del sitio (pk_…) o el ID público del espacio de trabajo
 * (ws_…); la gestión de una cita la protege su token de 40 caracteres. Límites
 * por IP (con hash) en el controlador. Van bajo /p/ porque la SPA atiende el
 * resto de rutas (routes/web.php). La vuelta de Google Calendar (`p/_google/calendar/callback`) va en
 * routes/web.php: necesita la sesión para amarrar el `state` a la persona (0.42.0).
 */

Route::get('p/{publicKey}/reservar', [BookingPageController::class, 'index']);
Route::get('p/{publicKey}/reservar/i/{name}', [BookingPageController::class, 'image'])->where('name', '(logo|cover)-[a-z0-9]{24}\.(jpg|png)');
// El enlace personal (0.79.0): antes que los servicios (`BookingService::RESERVED_SLUGS`).
Route::get('p/{publicKey}/reservar/mi-enlace', [BookingLinkController::class, 'ask']);
Route::post('p/{publicKey}/reservar/mi-enlace', [BookingLinkController::class, 'send']);
Route::get('p/{publicKey}/reservar/mi/{token}', [BookingPageController::class, 'mine']);
Route::get('p/{publicKey}/reservar/mi/{token}/{slug}', [BookingPageController::class, 'mineShow'])->where('slug', '[a-z0-9-]{1,80}');
Route::post('p/{publicKey}/reservar/mi/{token}/{slug}', [BookingPageController::class, 'mineStore'])->where('slug', '[a-z0-9-]{1,80}');
// Comprar un paquete (0.83.0) y la página de esa compra. Va dentro de `cita/` y de `reservar/mi/`, que Caddy no escribe en sus registros.
Route::get('p/{publicKey}/reservar/mi/{token}/paquete/{package}', [PackagePageController::class, 'mine'])->where('package', 'pkg_[0-9A-Za-z]{26}');
Route::post('p/{publicKey}/reservar/mi/{token}/paquete/{package}', [PackagePageController::class, 'mineStore'])->where('package', 'pkg_[0-9A-Za-z]{26}');
Route::get('p/{publicKey}/reservar/paquete/{package}', [PackagePageController::class, 'show'])->where('package', 'pkg_[0-9A-Za-z]{26}');
Route::post('p/{publicKey}/reservar/paquete/{package}', [PackagePageController::class, 'store'])->where('package', 'pkg_[0-9A-Za-z]{26}');
Route::get('p/{publicKey}/cita/paquete/{purchase}', [PackagePageController::class, 'purchase'])->where('purchase', '[0-9A-Za-z]{1,100}');
Route::get('p/{publicKey}/cita/paquete/{purchase}/estado', [PackagePageController::class, 'status'])->where('purchase', '[0-9A-Za-z]{1,100}');
Route::get('p/{publicKey}/reservar/{slug}', [BookingPageController::class, 'show'])->where('slug', '[a-z0-9-]{1,80}');
Route::post('p/{publicKey}/reservar/{slug}', [BookingPageController::class, 'store'])->where('slug', '[a-z0-9-]{1,80}');
Route::get('p/{publicKey}/cita/{token}', [BookingManageController::class, 'manage']);
Route::get('p/{publicKey}/cita/{token}/calendario.ics', [BookingManageController::class, 'ics']);
Route::post('p/{publicKey}/cita/{token}/saldo', [BookingManageController::class, 'payBalance']);
Route::post('p/{publicKey}/cita/{token}/{action}', [BookingManageController::class, 'act'])->whereIn('action', ['confirmar', 'reprogramar', 'cancelar']);
