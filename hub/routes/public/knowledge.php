<?php

use App\Domain\Knowledge\Http\Public\SharedFileController;
use Illuminate\Support\Facades\Route;

/*
 * Archivos que manda el agente (0.87.0, M11): el enlace para un canal que no recibe archivos (`SendableFiles::link`). Lo protege
 * la firma; no vence, pero solo abre mientras el archivo siga marcado en la biblioteca.
 */
Route::get('m/archivo/{source}/{name}', SharedFileController::class)
    ->where(['source' => 'kns_[0-9A-Z]{26}', 'name' => '[A-Za-z0-9-]{1,60}\.[a-z0-9]{2,4}'])
    ->middleware(['signed', 'throttle:120,1'])
    ->name('knowledge.file.public');
