<?php

declare(strict_types=1);

use App\Domain\Platform\Branding\AppIcons;
use App\Domain\Platform\Branding\BrandAssets;
use App\Domain\Platform\Http\BrandAssetController;
use App\Domain\Workspaces\Http\BrandKitController;
use App\Domain\Workspaces\Support\BrandLogo;
use Illuminate\Support\Facades\Route;

/*
 * Plataforma → Marca: las imágenes de la marca, el favicon y los manifiestos de la app instalada, sin sesión. Los
 * manifiestos y /favicon.ico ya no son archivos de public/ (FrankenPHP serviría el archivo antes que la ruta).
 */
Route::get('marca/auto.svg', [BrandAssetController::class, 'auto'])->middleware('throttle:240,1');
// El QR de «App en el celular» (0.85.0): abre `/celular` en este mismo dominio.
Route::get('marca/app-qr.svg', [BrandAssetController::class, 'appQr'])->middleware('throttle:60,1');
// Los PNG de la app instalada (AppIcons, 0.36.2): con uno «maskable», Android no le pone fondo blanco al ícono.
Route::get('marca/auto.png', [BrandAssetController::class, 'autoPng'])->middleware('throttle:240,1');
Route::get('marca/adaptable/{file}', [BrandAssetController::class, 'maskable'])->where('file', AppIcons::MASKABLE_FILE_PATTERN)->middleware('throttle:240,1');
Route::get('marca/{file}', [BrandAssetController::class, 'asset'])->where('file', BrandAssets::FILE_PATTERN)->middleware('throttle:240,1');
// El logo del negocio (kit de marca, 0.30.0): lo piden los correos, el chat de la web y las páginas públicas.
Route::get('marca/negocio/{file}', [BrandKitController::class, 'logo'])->where('file', BrandLogo::FILE_PATTERN)->middleware('throttle:240,1');
Route::get('favicon.ico', [BrandAssetController::class, 'favicon'])->middleware('throttle:240,1');
Route::get('inbox.webmanifest', [BrandAssetController::class, 'manifest'])->defaults('variant', 'system')->middleware('throttle:120,1');
Route::get('inbox-light.webmanifest', [BrandAssetController::class, 'manifest'])->defaults('variant', 'light')->middleware('throttle:120,1');
Route::get('inbox-dark.webmanifest', [BrandAssetController::class, 'manifest'])->defaults('variant', 'dark')->middleware('throttle:120,1');
