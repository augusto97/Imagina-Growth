<?php

use App\Domain\Sheets\Http\SheetsConnectionController;
use App\Domain\Sheets\Http\SheetsController;
use Illuminate\Support\Facades\Route;

/*
 * Google Sheets (0.90.0, docs/diseno/conexiones-abiertas.md §2): la cuenta de Google, y elegir la hoja y la pestaña.
 */

$file = '[A-Za-z0-9_-]{8,128}';

Route::get('sheets', [SheetsController::class, 'index']);
Route::post('sheets/connect', [SheetsConnectionController::class, 'store'])->middleware('throttle:20,1');
Route::delete('sheets/connection', [SheetsConnectionController::class, 'destroy']);
Route::post('sheets/files', [SheetsController::class, 'store'])->middleware('throttle:20,1');
Route::get('sheets/files/{file}', [SheetsController::class, 'show'])->where('file', $file)->middleware('throttle:60,1');
Route::get('sheets/files/{file}/tabs/{tab}', [SheetsController::class, 'tab'])->where(['file' => $file, 'tab' => '[0-9]{1,12}'])->middleware('throttle:60,1');
