<?php

use App\Domain\Boards\Http\BoardController;
use App\Domain\Boards\Http\ChatBoardController;
use Illuminate\Support\Facades\Route;

/*
 * Tableros con columnas propias (0.43.0, modulos.md M11): los tableros, sus personas y el desplegable del chat. Dentro de
 * /api/w/{workspace} (routes/api.php).
 */

$brd = 'brd_[0-9A-Z]{26}';
$bcd = 'bcd_[0-9A-Z]{26}';
$cnv = 'cnv_[0-9A-Z]{26}';

Route::get('boards', [BoardController::class, 'index']);
Route::post('boards', [BoardController::class, 'store'])->middleware('throttle:30,1');
Route::get('boards/{board}', [BoardController::class, 'show'])->where('board', $brd);
Route::put('boards/{board}', [BoardController::class, 'update'])->where('board', $brd)->middleware('throttle:60,1');
Route::delete('boards/{board}', [BoardController::class, 'destroy'])->where('board', $brd)->middleware('throttle:30,1');
Route::post('boards/{board}/cards', [BoardController::class, 'place'])->where('board', $brd)->middleware('throttle:120,1');
Route::put('boards/{board}/cards/{card}', [BoardController::class, 'move'])->where(['board' => $brd, 'card' => $bcd])->middleware('throttle:120,1');
Route::delete('boards/{board}/cards/{card}', [BoardController::class, 'remove'])->where(['board' => $brd, 'card' => $bcd])->middleware('throttle:120,1');

Route::get('inbox/conversations/{conversation}/boards', [ChatBoardController::class, 'index'])->where('conversation', $cnv);
Route::post('inbox/conversations/{conversation}/boards/{board}', [ChatBoardController::class, 'set'])->where(['conversation' => $cnv, 'board' => $brd])->middleware('throttle:120,1');
