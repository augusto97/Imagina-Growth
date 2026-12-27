<?php

use App\Domain\Workspaces\Support\AuditActions;
use App\Domain\Workspaces\Support\AuditEntryPresenter;
use Tests\Support\AuditActionScanner;

/*
 * Registro de actividad legible (0.31.0, A8): toda acción que el código registra con `RecordAuditLog` tiene su texto en
 * `lang/es/audit.php` y su tipo para el filtro. Las acciones escritas tal cual las encuentra `AuditActionScanner`; las
 * que se arman (una variable, una concatenación) se declaran aquí, por archivo. Una llamada nueva que arma la acción
 * sin declararla, o una acción sin texto, hace fallar la prueba.
 */

/** Los sitios donde la acción se arma, con todas las que pueden salir (ruta relativa a app/). */
const AGN_DYNAMIC_AUDIT_ACTIONS = [
    'Domain/Agency/Rollout/RolloutWorker.php' => ['agency.rollout_applied', 'agency.rollout_published', 'agency.rollout_undone'],
    'Domain/Backups/Http/BackupController.php' => ['platform.backups_test_requested', 'platform.backups_run_requested'],
    'Domain/Billing/Http/PlatformInvoicesController.php' => ['platform.invoice_send', 'platform.invoice_paid', 'platform.invoice_void', 'platform.invoice_undo'],
    'Domain/Billing/Http/PlatformPlansController.php' => ['platform.plan_archived', 'platform.plan_restored'],
    'Domain/Bookings/Http/BookingController.php' => ['appointment.confirm', 'appointment.complete', 'appointment.no-show', 'appointment.cancel', 'appointment.reschedule'],
    'Domain/Bookings/Http/PackagePurchaseController.php' => ['package.adjusted', 'package.expiry', 'package.returned'],
    'Domain/Campaigns/Actions/PrepareCampaignGroups.php' => ['campaign.group_missing', 'campaign.not_prepared'],
    'Domain/Campaigns/Http/CampaignController.php' => ['campaign.paused', 'campaign.resumed', 'campaign.cancelled'],
    'Domain/Contacts/Http/ProfileController.php' => ['consent.granted_by_admin', 'consent.revoked_by_admin'],
    'Domain/Flows/Suggestions/DecideSuggestion.php' => ['flow.suggestion_applied', 'flow.suggestion_waiting', 'flow.suggestion_drafted', 'flow.suggestion_dismissed', 'flow.suggestion_reverted', 'flow.suggestion_kept'],
    'Domain/Intelligence/Http/InsightController.php' => ['insight.dismissed', 'insight.actioned', 'insight.seen', 'insight.snoozed'],
    'Domain/Onsite/Actions/ChangeWidgetStatus.php' => ['onsite_widget.activated', 'onsite_widget.paused', 'onsite_widget.archived', 'onsite_widget.updated'],
    'Domain/Platform/Http/PlatformHolidaysController.php' => ['platform.holiday_set', 'platform.holiday_removed'],
    'Domain/Platform/Http/PlatformSettingsController.php' => ['platform.settings_updated', 'platform.settings_generated'],
    'Domain/Platform/Support/Impersonations.php' => ['support.impersonation_started', 'support.impersonation_ended'],
    'Domain/Sites/Addresses/DecideSiteAddress.php' => ['site.address_copy', 'site.address_moved', 'site.address_both'],
    'Domain/Sites/Web/ConnectWeb.php' => ['site.web_added', 'site.web_restored', 'site.web_switched'],
    'Domain/Sites/Web/WebAddresses.php' => ['site.web_address_added', 'site.web_address_refused', 'site.web_address_main', 'site.web_address_removed'],
    'Domain/Surveys/Http/NpsController.php' => ['surveys.nps_updated', 'surveys.csat_updated'],
];

/** Las acciones que registra el hub fuera de `app/Domain` y `app/Http` también cuentan: se escanea todo `app/`. */
function agnAuditScan(): AuditActionScanner
{
    static $scan = null;

    return $scan ??= AuditActionScanner::scan(base_path('app'));
}

/** @return list<string> */
function agnRecordedActions(): array
{
    $actions = array_keys(agnAuditScan()->actions);
    foreach (AGN_DYNAMIC_AUDIT_ACTIONS as $list) {
        array_push($actions, ...$list);
    }

    return array_values(array_unique($actions));
}

it('encuentra las acciones del código (el escáner no está vacío)', function () {
    $scan = agnAuditScan();
    expect(count($scan->actions))->toBeGreaterThan(200)
        ->and($scan->actions)->toHaveKeys(['member.invited', 'workspace.updated', 'support.entered', 'audit.exported']);
});

it('cada sitio que arma la acción está declarado con las acciones que puede registrar', function () {
    $found = array_keys(agnAuditScan()->dynamic);
    sort($found);
    $declared = array_keys(AGN_DYNAMIC_AUDIT_ACTIONS);
    sort($declared);

    expect($found)->toBe($declared, 'Una llamada a RecordAuditLog arma la acción: agrégala a AGN_DYNAMIC_AUDIT_ACTIONS con todas las que puede registrar y dales texto en lang/es/audit.php.');
});

it('toda acción registrada tiene su texto en palabras', function () {
    $missing = array_values(array_filter(agnRecordedActions(), fn (string $a) => ! AuditActions::has($a)));

    expect($missing)->toBe([], 'Faltan textos en lang/es/audit.php → actions: '.implode(', ', $missing));
});

it('toda acción registrada tiene un tipo para el filtro', function () {
    $other = array_values(array_filter(agnRecordedActions(), fn (string $a) => ! in_array(AuditActions::groupOf($a), AuditActions::GROUPS, true)));

    expect($other)->toBe([], 'Sin tipo (AuditActions::PREFIXES u OVERRIDES): '.implode(', ', $other));
});

it('los textos son frases y no repiten la clave técnica', function () {
    foreach (AuditActions::all() as $action) {
        $label = AuditActions::label($action);
        expect($label)->toBe(AuditActions::entry('actions', $action))
            ->and($label)->not->toStartWith('Otro cambio')
            ->and($label)->not->toContain($action)
            ->and(mb_substr($label, 0, 1))->toBe(mb_strtoupper(mb_substr($label, 0, 1)), "«{$label}» ({$action}) empieza en minúscula");
    }
    foreach (AuditActions::GROUPS as $group) {
        expect(AuditActions::groupLabel($group))->not->toBe(__('Otros'));
    }
});

it('una acción desconocida se dice sin la clave técnica', function () {
    expect(AuditActions::label('nuevo.algo_raro'))->toBe('Otro cambio (algo raro)')
        ->and(AuditActions::groupOf('nuevo.algo_raro'))->toBe('other');
});

it('no muestra «Valor: — → —» cuando el antes y el después están vacíos y dice el paso en palabras (0.61.0)', function () {
    $out = AuditEntryPresenter::describe('onboarding.updated', ['before' => [], 'business_type' => 'store', 'action' => 'complete']);

    expect($out['changes'])->toBe([])
        ->and($out['details'])->toContain(['label' => 'Paso', 'value' => 'Terminó la configuración inicial'])
        ->and($out['details'])->toContain(['label' => 'Tipo de negocio', 'value' => 'Tienda online']);
});
