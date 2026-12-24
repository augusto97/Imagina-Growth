<?php

use App\Domain\Sheets\Http\SheetExportsController;
use App\Domain\Sheets\Http\SheetPickerController;
use App\Domain\Sheets\Http\SheetsConnectionController;
use App\Domain\Sheets\Http\SheetsController;
use Illuminate\Support\Facades\Route;

/*
 * Google Sheets (0.90.0, docs/diseno/conexiones-abiertas.md §2): la cuenta de Google, y elegir la hoja y la pestaña.
 */

$file = '[A-Za-z0-9_-]{8,128}';
$link = 'shl_[0-9A-Z]{26}';

Route::get('sheets', [SheetsController::class, 'index']);
Route::post('sheets/connect', [SheetsConnectionController::class, 'store'])->middleware('throttle:20,1');
Route::delete('sheets/connection', [SheetsConnectionController::class, 'destroy']);
Route::post('sheets/files', [SheetsController::class, 'store'])->middleware('throttle:20,1');
Route::get('sheets/files/{file}', [SheetsController::class, 'show'])->where('file', $file)->middleware('throttle:60,1');
Route::get('sheets/files/{file}/tabs/{tab}', [SheetsController::class, 'tab'])->where(['file' => $file, 'tab' => '[0-9]{1,12}'])->middleware('throttle:60,1');
// La ficha para abrir la ventana «Elegir una de tu Google»: dura lo que dure la ventana y no se guarda.
Route::post('sheets/picker', [SheetPickerController::class, 'store'])->middleware('throttle:20,1');

// «Guardar en una hoja» (§2.2).
Route::get('sheets/exports', [SheetExportsController::class, 'index']);
Route::get('sheets/exports/choices', [SheetExportsController::class, 'choices']);
Route::get('sheets/exports/preview', [SheetExportsController::class, 'preview'])->middleware('throttle:120,1');
Route::post('sheets/exports', [SheetExportsController::class, 'store'])->middleware('throttle:20,1');
Route::patch('sheets/exports/{link}', [SheetExportsController::class, 'update'])->where('link', $link)->middleware('throttle:60,1');
Route::post('sheets/exports/{link}/fix', [SheetExportsController::class, 'fix'])->where('link', $link)->middleware('throttle:30,1');
Route::delete('sheets/exports/{link}', [SheetExportsController::class, 'destroy'])->where('link', $link);
