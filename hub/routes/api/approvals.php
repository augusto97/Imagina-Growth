<?php

use App\Domain\Approvals\Http\ApprovalController;
use App\Domain\Approvals\Http\ApprovalRuleController;
use Illuminate\Support\Facades\Route;

/*
 * Que el cliente apruebe una campaña con un enlace (0.94.0, docs/diseno/para-la-agencia.md §3). Dentro de /api/w/{workspace}. La página del
 * enlace está en routes/public/approvals.php.
 */

Route::get('approvals/options', [ApprovalController::class, 'options']);
Route::get('approvals/rule', [ApprovalRuleController::class, 'show']);
Route::put('approvals/rule', [ApprovalRuleController::class, 'update']);
Route::get('approvals/copies/{item}', [ApprovalController::class, 'copy']);
Route::post('approvals', [ApprovalController::class, 'store']);
Route::get('approvals/{approval}', [ApprovalController::class, 'show']);
Route::post('approvals/{approval}/answer', [ApprovalController::class, 'answer']);
Route::post('approvals/{approval}/resend', [ApprovalController::class, 'resend']);
Route::post('approvals/{approval}/cancel', [ApprovalController::class, 'cancel']);
Route::get('campaigns/{campaign}/approvals', [ApprovalController::class, 'history']);
