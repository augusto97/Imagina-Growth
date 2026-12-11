<?php

use App\Domain\Workspaces\Http\BrandKitController;
use Illuminate\Support\Facades\Route;

/*
 * Kit de marca del negocio (modulos.md M01, 0.30.0): el color y el logo que usan por defecto el chat de la web, los
 * widgets nuevos y los correos. Dentro de /api/w/{workspace} (routes/api.php). El logo público va en
 * routes/public/brand.php.
 */

Route::get('brand-kit', [BrandKitController::class, 'show']);
Route::put('brand-kit', [BrandKitController::class, 'update']);
Route::post('brand-kit/logo', [BrandKitController::class, 'uploadLogo'])->middleware('throttle:20,1');
Route::delete('brand-kit/logo', [BrandKitController::class, 'deleteLogo']);
Route::post('brand-kit/confirm', [BrandKitController::class, 'confirm']);
Route::post('brand-kit/detect', [BrandKitController::class, 'detect'])->middleware('throttle:10,1');
