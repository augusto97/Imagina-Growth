<?php

use App\Domain\Campaigns\Http\CampaignController;
use App\Domain\Campaigns\Http\CampaignCouponNeedController;
use App\Domain\Campaigns\Http\CampaignPaceController;
use Illuminate\Support\Facades\Route;

/*
 * Campañas (modulos.md M10). Dentro de /api/w/{workspace} (routes/api.php).
 */

Route::get('campaigns', [CampaignController::class, 'index']);
Route::post('campaigns', [CampaignController::class, 'store']);
Route::get('campaigns/options', [CampaignController::class, 'options']);
Route::get('campaigns/calendar', [CampaignController::class, 'calendar']);
Route::get('campaigns/send-window', [CampaignController::class, 'sendWindow']);
Route::get('campaigns/{campaign}', [CampaignController::class, 'show']);
Route::patch('campaigns/{campaign}', [CampaignController::class, 'update']);
Route::delete('campaigns/{campaign}', [CampaignController::class, 'destroy']);
Route::post('campaigns/{campaign}/duplicate', [CampaignController::class, 'duplicate']);
Route::post('campaigns/{campaign}/archive', [CampaignController::class, 'archive']);
Route::post('campaigns/{campaign}/restore', [CampaignController::class, 'restore']);
// «¿Con qué empiezas?»: el mensaje propio de una variante, en blanco, de una plantilla o de un diseño (0.62.0).
Route::post('campaigns/{campaign}/message', [CampaignController::class, 'startMessage']);
Route::post('campaigns/{campaign}/audience-count', [CampaignController::class, 'audienceCount']);
Route::post('campaigns/{campaign}/review', [CampaignController::class, 'review']);
Route::post('campaigns/{campaign}/schedule', [CampaignController::class, 'schedule']);
Route::post('campaigns/{campaign}/wait-for-meta', [CampaignController::class, 'waitForMeta']);
Route::post('campaigns/{campaign}/pause', [CampaignController::class, 'pause']);
Route::post('campaigns/{campaign}/resume', [CampaignController::class, 'resume']);
Route::post('campaigns/{campaign}/cancel', [CampaignController::class, 'cancel']);
Route::get('campaigns/{campaign}/report', [CampaignController::class, 'report']);
// Al ritmo del equipo (0.93.0): el que se propone, cuándo terminaría con otro, cambiar el de una que ya sale y «Seguir ya».
Route::get('campaigns/{campaign}/pace', [CampaignPaceController::class, 'show']);
Route::patch('campaigns/{campaign}/pace', [CampaignPaceController::class, 'update']);
Route::post('campaigns/{campaign}/pace/preview', [CampaignPaceController::class, 'preview']);
Route::post('campaigns/{campaign}/pace/chats', [CampaignPaceController::class, 'chats']);
// El cupón solo para quien lo necesita (0.94.0): prenderlo con su regla, ver otra, apagarlo y decidir qué reciben los que esperan a Meta.
Route::put('campaigns/{campaign}/coupon-need', [CampaignCouponNeedController::class, 'update']);
Route::delete('campaigns/{campaign}/coupon-need', [CampaignCouponNeedController::class, 'destroy']);
Route::post('campaigns/{campaign}/coupon-need/preview', [CampaignCouponNeedController::class, 'preview']);
Route::post('campaigns/{campaign}/coupon-need/waiting', [CampaignCouponNeedController::class, 'waiting']);
