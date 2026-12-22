<?php

use App\Domain\Loyalty\Http\InStorePurchaseController;
use App\Domain\Loyalty\Http\LoyaltyController;
use Illuminate\Support\Facades\Route;

/*
 * Fidelización (modulos.md M13). Dentro de /api/w/{workspace} (routes/api.php).
 */

Route::get('loyalty', [LoyaltyController::class, 'show']);
Route::put('loyalty/program', [LoyaltyController::class, 'saveProgram']);
Route::put('loyalty/tiers', [LoyaltyController::class, 'saveTiers']);
Route::post('loyalty/tiers/free-shipping', [LoyaltyController::class, 'resolveFreeShipping']);
Route::put('loyalty/storefront', [LoyaltyController::class, 'saveStorefront']);
Route::post('loyalty/rewards', [LoyaltyController::class, 'storeReward']);
Route::patch('loyalty/rewards/{reward}', [LoyaltyController::class, 'updateReward']);
Route::delete('loyalty/rewards/{reward}', [LoyaltyController::class, 'archiveReward']);
Route::get('loyalty/stats', [LoyaltyController::class, 'stats']);
Route::get('loyalty/members', [LoyaltyController::class, 'members']);
Route::get('loyalty/contacts/{contact}', [LoyaltyController::class, 'contact']);
Route::post('loyalty/contacts/{contact}/adjust', [LoyaltyController::class, 'adjust']);

// Compras en el local (0.56.0): se suman desde el panel del chat y un administrador las anula desde el libro del contacto.
Route::post('inbox/conversations/{conversation}/in-store-purchases', [InStorePurchaseController::class, 'store'])
    ->where('conversation', 'cnv_[0-9A-Z]{26}')->middleware('throttle:30,1');
Route::post('loyalty/contacts/{contact}/in-store-purchases/{entry}/void', [InStorePurchaseController::class, 'void'])
    ->where('entry', 'lg_[0-9A-Z]{26}')->middleware('throttle:30,1');
