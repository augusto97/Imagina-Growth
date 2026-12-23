<?php

use App\Domain\Billing\Http\RequirePlanModule;
use App\Domain\Bookings\Http\BookingPackageController;
use App\Domain\Bookings\Http\PackagePurchaseController;
use App\Domain\Bookings\Http\PackagePurchaseExportController;
use Illuminate\Support\Facades\Route;

/*
 * Paquetes de sesiones (0.83.0, docs/diseno/paquetes-sesiones.md): lo que se vende y lo ya vendido. Dentro de /api/w/{workspace}
 * (routes/api.php). Crear y vender piden el módulo del plan; lo ya vendido se ve y se arregla siempre.
 */

Route::where(['package' => 'pkg_[0-9A-Z]{26}', 'purchase' => 'pku_[0-9A-Z]{26}', 'appointment' => 'ap_[0-9A-Z]{26}'])->group(function () {
    Route::get('bookings/packages', [BookingPackageController::class, 'index']);
    Route::post('bookings/packages', [BookingPackageController::class, 'save'])->middleware(RequirePlanModule::class.':bookings');
    Route::post('bookings/packages/preview', [BookingPackageController::class, 'preview'])->middleware('throttle:120,1');
    Route::get('bookings/packages/for/{contact}', [PackagePurchaseController::class, 'forContact']);
    Route::patch('bookings/packages/{package}', [BookingPackageController::class, 'save']);
    Route::delete('bookings/packages/{package}', [BookingPackageController::class, 'destroy']);
    Route::post('bookings/packages/{package}/state', [BookingPackageController::class, 'state']);
    Route::post('bookings/packages/{package}/sell', [PackagePurchaseController::class, 'sell'])->middleware([RequirePlanModule::class.':bookings', 'throttle:30,1']);
    Route::post('bookings/packages/{package}/register', [PackagePurchaseController::class, 'register'])->middleware([RequirePlanModule::class.':bookings', 'throttle:60,1']);

    Route::get('bookings/package-purchases', [PackagePurchaseController::class, 'index']);
    Route::get('bookings/package-purchases/export', PackagePurchaseExportController::class)->middleware('throttle:20,1');
    Route::get('bookings/package-purchases/{purchase}', [PackagePurchaseController::class, 'show']);
    Route::post('bookings/package-purchases/{purchase}/adjust', [PackagePurchaseController::class, 'adjust'])->middleware('throttle:30,1');
    Route::post('bookings/package-purchases/{purchase}/expiry', [PackagePurchaseController::class, 'expiry'])->middleware('throttle:30,1');
    Route::post('bookings/package-purchases/{purchase}/refund', [PackagePurchaseController::class, 'refund'])->middleware('throttle:30,1');
    Route::post('bookings/appointments/{appointment}/package-return', [PackagePurchaseController::class, 'giveBack'])->middleware('throttle:30,1');
});
