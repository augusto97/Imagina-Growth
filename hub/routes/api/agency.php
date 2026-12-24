<?php

declare(strict_types=1);

use App\Domain\Agency\Http\AgencyBrandingController;
use App\Domain\Agency\Http\AgencyController;
use App\Domain\Agency\Http\AgencyEarningsController;
use App\Domain\Agency\Http\AgencyRolloutController;
use App\Domain\Agency\Http\AgencyStrategyController;
use App\Domain\Agency\Http\AgencyTeamController;
use App\Domain\Agency\Http\AgencyTemplateController;
use App\Domain\Agency\Http\MonthlyReportController;
use App\Domain\Reports\Http\ReportEmailController;
use App\Providers\SecurityAuthServiceProvider;
use Illuminate\Support\Facades\Route;

/*
 * M22 Capa de agencia. `agency/*` cruza espacios de trabajo, pero solo los de
 * las cuentas de agencia de la persona (account_user); `reports*` es la vista
 * del cliente de sus propios reportes mensuales.
 */
Route::get('agency/overview', [AgencyController::class, 'overview']);
Route::post('agency/clients', [AgencyController::class, 'createClient'])->middleware('throttle:30,1');
Route::post('agency/clients/{client}/enter', [AgencyController::class, 'enter']);
Route::get('agency/clients/{client}/items', [AgencyController::class, 'items']);

// Agencia → Equipo (0.87.0): quién entra a los negocios de todos los clientes. Los topes de las invitaciones, los mismos de «Equipo».
Route::get('agency/team', [AgencyTeamController::class, 'index']);
Route::post('agency/team', [AgencyTeamController::class, 'store'])->middleware('throttle:'.SecurityAuthServiceProvider::INVITATIONS);
Route::post('agency/team/invitations/{invitation}/resend', [AgencyTeamController::class, 'resend'])->middleware(['throttle:30,1', 'throttle:'.SecurityAuthServiceProvider::INVITATIONS]);
Route::delete('agency/team/invitations/{invitation}', [AgencyTeamController::class, 'revoke'])->middleware('throttle:'.SecurityAuthServiceProvider::INVITATIONS);
Route::patch('agency/team/{member}', [AgencyTeamController::class, 'update'])->middleware('throttle:60,1');
Route::post('agency/team/{member}/keep', [AgencyTeamController::class, 'keep'])->middleware('throttle:60,1');
Route::delete('agency/team/{member}', [AgencyTeamController::class, 'destroy'])->middleware('throttle:60,1');

Route::get('agency/templates', [AgencyTemplateController::class, 'index']);
Route::post('agency/templates', [AgencyTemplateController::class, 'store']);
Route::get('agency/templates/{template}', [AgencyTemplateController::class, 'show']);
Route::patch('agency/templates/{template}', [AgencyTemplateController::class, 'update']);
Route::delete('agency/templates/{template}', [AgencyTemplateController::class, 'destroy']);
Route::post('agency/templates/{template}/apply', [AgencyTemplateController::class, 'apply']);
Route::post('agency/copy', [AgencyTemplateController::class, 'copy']);

// «Copiar esta estrategia a…» y los kits (0.31.0, A3).
Route::get('agency/clients/{client}/strategies', [AgencyStrategyController::class, 'strategies']);
Route::post('agency/strategies/copy', [AgencyStrategyController::class, 'copy'])->middleware('throttle:30,1');
Route::get('agency/kits', [AgencyStrategyController::class, 'kits']);
Route::post('agency/kits', [AgencyStrategyController::class, 'storeKit'])->middleware('throttle:30,1');
Route::delete('agency/kits/{kit}', [AgencyStrategyController::class, 'destroyKit']);

// Cuánto gana la agencia (0.94.0): solo quien es su dueño (`EarningsDoor`).
Route::get('agency/earnings', [AgencyEarningsController::class, 'index']);
Route::post('agency/earnings/charged', [AgencyEarningsController::class, 'charged'])->middleware('throttle:60,1');
Route::put('agency/clients/{client}/price', [AgencyEarningsController::class, 'price'])->middleware('throttle:60,1');
Route::delete('agency/clients/{client}/price', [AgencyEarningsController::class, 'pause'])->middleware('throttle:60,1');

// «Llevar a mis clientes» (0.94.0): una mejora de una plantilla en varios clientes, y cómo va.
Route::get('agency/pieces', [AgencyRolloutController::class, 'piece']);
Route::get('agency/clients/{client}/pieces', [AgencyRolloutController::class, 'pieces']);
Route::get('agency/templates/{template}/clients', [AgencyRolloutController::class, 'table'])->middleware('throttle:120,1');
Route::get('agency/templates/{template}/clients/{client}', [AgencyRolloutController::class, 'client'])->middleware('throttle:120,1');
Route::post('agency/templates/{template}/clients/{client}/detach', [AgencyRolloutController::class, 'detach'])->middleware('throttle:120,1');
Route::post('agency/templates/{template}/clients/{client}/attach', [AgencyRolloutController::class, 'attach'])->middleware('throttle:120,1');
Route::get('agency/templates/{template}/improvement', [AgencyRolloutController::class, 'improvement']);
Route::post('agency/templates/{template}/versions', [AgencyRolloutController::class, 'improve'])->middleware('throttle:30,1');
Route::post('agency/templates/{template}/join', [AgencyRolloutController::class, 'join'])->middleware('throttle:120,1');
Route::post('agency/templates/{template}/rollouts', [AgencyRolloutController::class, 'store'])->middleware('throttle:30,1');
Route::get('agency/rollouts/outdated', [AgencyRolloutController::class, 'outdated']);
Route::get('agency/rollouts/{rollout}', [AgencyRolloutController::class, 'show']);
Route::post('agency/rollouts/{rollout}/publish', [AgencyRolloutController::class, 'publish'])->middleware('throttle:120,1');
Route::post('agency/rollouts/{rollout}/retry', [AgencyRolloutController::class, 'retry'])->middleware('throttle:120,1');
Route::post('agency/rollouts/{rollout}/undo', [AgencyRolloutController::class, 'undo'])->middleware('throttle:120,1');

Route::get('agency/reports', [MonthlyReportController::class, 'agencyIndex']);
Route::post('agency/reports/send-all', [MonthlyReportController::class, 'agencySendAll'])->middleware('throttle:6,1');
Route::get('agency/reports/{client}/preview', [MonthlyReportController::class, 'agencyPreview'])->middleware('throttle:30,1');
Route::put('agency/reports/{client}/note', [MonthlyReportController::class, 'agencyNote'])->middleware('throttle:60,1');
Route::post('agency/reports/{client}/generate', [MonthlyReportController::class, 'agencyGenerate'])->middleware('throttle:30,1');
Route::post('agency/reports/{client}/{report}/send', [MonthlyReportController::class, 'agencySend'])->middleware('throttle:30,1');
Route::get('agency/reports/{client}/{report}/pdf', [MonthlyReportController::class, 'agencyPdf']);

Route::get('agency/branding', [AgencyBrandingController::class, 'index']);
Route::put('agency/branding/{account}', [AgencyBrandingController::class, 'update']);
Route::post('agency/branding/{account}/logo', [AgencyBrandingController::class, 'logo']);
Route::delete('agency/branding/{account}/logo', [AgencyBrandingController::class, 'deleteLogo']);
Route::post('agency/domains', [AgencyBrandingController::class, 'addDomain']);
Route::post('agency/domains/{domain}/verify', [AgencyBrandingController::class, 'verifyDomain'])->middleware('throttle:20,1');
Route::delete('agency/domains/{domain}', [AgencyBrandingController::class, 'deleteDomain']);

Route::get('reports', [MonthlyReportController::class, 'index']);
Route::post('reports/generate', [MonthlyReportController::class, 'generate'])->middleware('throttle:20,1');
Route::put('reports/email', ReportEmailController::class)->middleware('throttle:60,1');
Route::get('reports/preview', [MonthlyReportController::class, 'preview'])->middleware('throttle:30,1');
Route::get('reports/{report}', [MonthlyReportController::class, 'show']);
Route::get('reports/{report}/pdf', [MonthlyReportController::class, 'pdf']);
Route::post('reports/{report}/send', [MonthlyReportController::class, 'send'])->middleware('throttle:20,1');
