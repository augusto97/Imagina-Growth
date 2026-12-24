<?php

use App\Domain\Home\Support\NightShift;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Intelligence\Ai\Agent\Support\PromptBuilder;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Onsite\Support\PublicWidgetConfig;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * Un solo horario por día con «cerrado en festivos» (0.34.0, revisión de módulos A11, modulos.md M01): lo guarda Tu
 * negocio y lo leen el agente con IA (fuera de horario y en sus instrucciones), la bienvenida y la ausencia de la
 * bandeja, «Mientras dormías» del Inicio y el botón de WhatsApp. El horario de antes (una franja para todos los días)
 * se sigue leyendo y la migración lo convierte sin perder nada. Todas las fechas son fijas (Bogotá).
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
    $this->url = "/api/w/{$this->ws->publicId()}";
    // Lunes a jueves de 8:00 a 18:00, viernes hasta las 17:00, sábado de 9:00 a 13:00 y domingo cerrado.
    $this->week = ['mon' => '08:00-18:00', 'tue' => '08:00-18:00', 'wed' => '08:00-18:00', 'thu' => '08:00-18:00', 'fri' => '08:00-17:00',
        'sat' => '09:00-13:00', 'sun' => null, 'closed_holidays' => true];
});

/** Guarda el horario sin pasar por la API. */
function bhSave(Workspace $ws, ?array $hours): Workspace
{
    $ws->forceFill(['settings' => array_replace((array) $ws->fresh()?->settings, ['business_hours' => $hours])])->save();

    return $ws->fresh() ?? $ws;
}

function bhAt(string $local): CarbonImmutable
{
    return CarbonImmutable::parse($local, 'America/Bogota');
}

it('lee el horario de antes como un horario por día y descarta las franjas que no sirven', function () {
    expect(BusinessHours::normalize(['days' => [1, 2, 3, 4, 5, 6], 'start' => '09:30', 'end' => '19:00']))->toBe([
        'mon' => '09:30-19:00', 'tue' => '09:30-19:00', 'wed' => '09:30-19:00', 'thu' => '09:30-19:00', 'fri' => '09:30-19:00', 'sat' => '09:30-19:00', 'sun' => null,
        'closed_holidays' => true,
    ])
        ->and(BusinessHours::normalize(['mon' => '18:00-08:00', 'tue' => 'todo el día', 'wed' => ['open' => true, 'start' => '07:00', 'end' => '12:00'],
            'thu' => ['open' => false, 'start' => '07:00', 'end' => '12:00'], 'closed_holidays' => false]))
        ->toMatchArray(['mon' => null, 'tue' => null, 'wed' => '07:00-12:00', 'thu' => null, 'fri' => null, 'closed_holidays' => false])
        ->and(BusinessHours::isLegacy(['days' => [1], 'start' => '08:00', 'end' => '18:00']))->toBeTrue()
        ->and(BusinessHours::isLegacy($this->week))->toBeFalse()
        ->and(BusinessHours::openDays($this->week))->toBe([1, 2, 3, 4, 5, 6])
        ->and(BusinessHours::span($this->week))->toBe(['start' => '08:00', 'end' => '18:00']);
});

it('lo dice en palabras, agrupando los días seguidos con la misma franja', function () {
    expect(BusinessHours::describe($this->week))
        ->toBe('Lunes a jueves de 8:00 a 18:00; viernes de 8:00 a 17:00; sábado de 9:00 a 13:00; domingo cerrado. Los festivos, cerrado.')
        ->and(BusinessHours::describe(BusinessHours::DEFAULT))->toBe('Lunes a viernes de 8:00 a 18:00; sábado y domingo cerrado. Los festivos, cerrado.')
        ->and(BusinessHours::describe(['closed_holidays' => false] + $this->week))->toEndWith('Los festivos se atiende en el horario normal.');
});

it('abre y cierra por día y cierra en los festivos solo si el negocio lo dice', function () {
    $ws = bhSave($this->ws, $this->week);
    $hours = BusinessHours::of($ws);

    // Sábado 21 de noviembre de 2026: abre de 9:00 a 13:00.
    expect(BusinessHours::isOpen($ws, $hours, bhAt('2026-11-21 11:00')))->toBeTrue()
        ->and(BusinessHours::isOpen($ws, $hours, bhAt('2026-11-21 13:30')))->toBeFalse()
        // Viernes: cierra a las 17:00. Domingo: cerrado.
        ->and(BusinessHours::isOpen($ws, $hours, bhAt('2026-11-20 17:30')))->toBeFalse()
        ->and(BusinessHours::isOpen($ws, $hours, bhAt('2026-11-22 10:00')))->toBeFalse()
        // Martes 8 de diciembre de 2026 (Inmaculada Concepción, festivo en Colombia): cerrado.
        ->and(BusinessHours::isOpen($ws, $hours, bhAt('2026-12-08 10:00')))->toBeFalse();

    $ws = bhSave($ws, ['closed_holidays' => false] + $this->week);
    expect(BusinessHours::isOpen($ws, BusinessHours::of($ws), bhAt('2026-12-08 10:00')))->toBeTrue()
        ->and(BusinessHours::nextOpening($ws, BusinessHours::of($ws), bhAt('2026-11-20 17:30'))?->format('Y-m-d H:i'))->toBe('2026-11-21 09:00');
});

it('suma minutos de horario abierto: lo que falta sigue corriendo cuando vuelve a abrir (0.87.0)', function () {
    $later = fn (string $from, int $minutes, ?array $hours = null) => BusinessHours::openMinutesLater($this->ws, $hours ?? $this->week, bhAt($from), $minutes)->format('Y-m-d H:i');
    // Lunes 7 de diciembre de 2026, abierto: corre de una vez.
    expect($later('2026-12-07 10:00', 15))->toBe('2026-12-07 10:15')
        // El 8 es festivo (y el negocio cierra): lo que faltaba al cerrar el lunes sigue el miércoles.
        ->and($later('2026-12-07 17:50', 15))->toBe('2026-12-09 08:05')
        // Cerrado: empieza a contar cuando abre.
        ->and($later('2026-12-09 21:30', 15))->toBe('2026-12-10 08:15')
        ->and($later('2026-12-12 13:00', 30))->toBe('2026-12-14 08:30')
        // Justo al cierre todavía cuenta como ese día.
        ->and($later('2026-12-09 17:45', 15))->toBe('2026-12-09 18:00')
        // Un plazo más largo que lo que abre un día pasa por varios.
        ->and($later('2026-12-11 16:00', 300))->toBe('2026-12-12 13:00')
        ->and($later('2026-12-11 16:00', 360))->toBe('2026-12-14 09:00')
        // Todo el día: el minuto que no existe entre un día y el otro no cuenta.
        ->and($later('2026-12-10 23:50', 30, array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], '00:00-23:59') + ['closed_holidays' => false]))->toBe('2026-12-11 00:21');
    // Sin horario guardado, o sin ningún día de atención, corre siempre.
    expect(BusinessHours::openMinutesLater($this->ws, null, bhAt('2026-12-13 22:00'), 15)->format('Y-m-d H:i'))->toBe('2026-12-13 22:15')
        ->and($later('2026-12-13 22:00', 15, array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], null)))->toBe('2026-12-13 22:15');
});

it('dice con qué inicio ya se cumplieron esos minutos: lo contrario de sumarlos (0.93.0)', function () {
    $earlier = fn (string $at, int $minutes, ?array $hours = null) => BusinessHours::openMinutesEarlier($this->ws, $hours ?? $this->week, bhAt($at), $minutes)->format('Y-m-d H:i');
    expect($earlier('2026-12-07 10:15', 15))->toBe('2026-12-07 10:00')
        // Recién abierto el miércoles (el martes 8 es festivo): faltan diez de los quince minutos y son del lunes.
        ->and($earlier('2026-12-09 08:05', 15))->toBe('2026-12-07 17:50')
        // Cerrado: cuenta hasta la hora en que cerró.
        ->and($earlier('2026-12-09 21:30', 15))->toBe('2026-12-09 17:45')
        ->and($earlier('2026-12-13 12:00', 30))->toBe('2026-12-12 12:30')
        // Justo los minutos que lleva abierto: desde que abrió.
        ->and($earlier('2026-12-10 08:15', 15))->toBe('2026-12-10 08:00')
        ->and(BusinessHours::openMinutesEarlier($this->ws, null, bhAt('2026-12-13 22:15'), 15)->format('Y-m-d H:i'))->toBe('2026-12-13 22:00')
        ->and($earlier('2026-12-13 22:15', 15, array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], null)))->toBe('2026-12-13 22:00');
    // Un negocio que solo abre los sábados: las dos horas de hoy y las cuatro del sábado pasado; con una más, del anterior.
    expect($earlier('2026-12-19 11:00', 360, ['sat' => '09:00-13:00', 'closed_holidays' => false]))->toBe('2026-12-12 09:00')
        ->and($earlier('2026-12-19 11:00', 420, ['sat' => '09:00-13:00', 'closed_holidays' => false]))->toBe('2026-12-05 12:00');

    // Las dos se corresponden siempre: con ese inicio ya venció y un segundo después todavía no.
    $wrong = [];
    foreach ([5, 15, 30, 240, 300, 600, 1500, 3000] as $minutes) {
        for ($at = bhAt('2026-12-04 00:07'); $at->lessThan(bhAt('2026-12-22 00:00')); $at = $at->addMinutes(173)) {
            $start = BusinessHours::openMinutesEarlier($this->ws, $this->week, $at, $minutes);
            if (BusinessHours::openMinutesLater($this->ws, $this->week, $start, $minutes)->greaterThan($at)
                || BusinessHours::openMinutesLater($this->ws, $this->week, $start->addSecond(), $minutes)->lessThanOrEqualTo($at)) {
                $wrong[] = $at->format('Y-m-d H:i').' '.$minutes.' → '.$start->format('Y-m-d H:i:s');
            }
        }
    }
    expect($wrong)->toBe([]);
});

it('el agente, la ausencia de la bandeja y «Mientras dormías» usan el mismo horario', function () {
    $ws = bhSave($this->ws, $this->week);
    app(CurrentWorkspace::class)->run($ws, function () use ($ws) {
        $settings = AgentSettings::current($ws->id);

        // Sábado a las 11:00 atiende el equipo; a las 14:00 ya no.
        expect(AgentAttention::outOfHours($ws, $settings, bhAt('2026-11-21 11:00')))->toBeFalse()
            ->and(AgentAttention::outOfHours($ws, $settings, bhAt('2026-11-21 14:00')))->toBeTrue()
            // Viernes después de las 17:00, la ausencia dice que vuelven el sábado a las 9:00.
            ->and(AutoReply::backWords($ws, $settings, bhAt('2026-11-20 17:30')))->toBe('mañana a las 9:00 a. m.')
            // El lunes 7 de diciembre por la tarde, el martes 8 es festivo: vuelven el miércoles.
            ->and(AutoReply::nextOpening($ws, $settings, bhAt('2026-12-07 19:00'))?->format('Y-m-d H:i'))->toBe('2026-12-09 08:00');

        // Lunes 23 a las 9:00: lo de «mientras dormías» va desde el cierre del sábado (13:00) hasta la apertura del lunes.
        $window = NightShift::window($ws, bhAt('2026-11-23 09:00'));
        expect($window['from']->format('Y-m-d H:i'))->toBe('2026-11-21 13:00')
            ->and($window['to']->format('Y-m-d H:i'))->toBe('2026-11-23 08:00');
    });
});

it('sin horario guardado usa el de antes del agente o el de fábrica', function () {
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $settings = AgentSettings::current($this->ws->id);
        expect(AgentAttention::teamHours($this->ws, $settings))->toBe(BusinessHours::DEFAULT);

        $settings->forceFill(['handoff_rules' => array_replace((array) $settings->handoff_rules, ['hours' => ['days' => [6, 7], 'start' => '10:00', 'end' => '14:00']])])->save();
        expect(AgentAttention::teamHours($this->ws, $settings->fresh()))->toMatchArray(['mon' => null, 'sat' => '10:00-14:00', 'sun' => '10:00-14:00', 'closed_holidays' => true]);
    });
});

it('el agente lee el horario con las aclaraciones del negocio, y solo si el negocio lo guardó', function () {
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $settings = AgentSettings::current($this->ws->id);
        $settings->forceFill(['profile' => ['what' => 'Pinturas y vinilos', 'hours' => 'El 24 de diciembre cerramos a mediodía.']])->save();
        $settings = $settings->fresh();

        // Sin horario guardado: no inventa uno; solo queda lo que escribió el negocio.
        $before = app(PromptBuilder::class)->system($this->ws, $settings, Channel::WhatsApp, []);
        expect(PromptBuilder::schedule($this->ws))->toBeNull()
            ->and($before)->toContain('El 24 de diciembre cerramos a mediodía.')->not->toContain('Lunes a viernes de 8:00');

        $ws = bhSave($this->ws, $this->week);
        $system = app(PromptBuilder::class)->system($ws, $settings, Channel::WhatsApp, []);
        expect($system)->toContain("## Horarios de atención\nLunes a jueves de 8:00 a 18:00; viernes de 8:00 a 17:00; sábado de 9:00 a 13:00; domingo cerrado. Los festivos, cerrado.\nAclaraciones del negocio: El 24 de diciembre cerramos a mediodía.")
            ->and(substr_count($system, '## Horarios de atención'))->toBe(1);
    });
});

it('Tu negocio guarda un horario por día y explica lo que no se puede guardar', function () {
    $this->actingAs($this->owner)->patchJson($this->url, ['business_hours' => $this->week])->assertOk();
    expect($this->ws->fresh()->settings['business_hours'])->toBe($this->week);

    $this->actingAs($this->owner)->patchJson($this->url, ['business_hours' => ['sat' => '14:00-13:00'] + $this->week])
        ->assertUnprocessable()->assertJsonValidationErrors(['business_hours.sat' => 'La hora de cierre debe ser después de la de apertura.']);
    $closed = array_fill_keys(array_values(BusinessHours::DAYS), null) + ['closed_holidays' => true];
    $this->actingAs($this->owner)->patchJson($this->url, ['business_hours' => $closed])
        ->assertUnprocessable()->assertJsonValidationErrors(['business_hours' => 'Elige al menos un día de atención.']);
    $this->actingAs($this->owner)->patchJson($this->url, ['business_hours' => ['mon' => '8 a 6'] + $this->week])
        ->assertUnprocessable()->assertJsonValidationErrors(['business_hours.mon']);
    expect($this->ws->fresh()->settings['business_hours'])->toBe($this->week);

    // La forma de antes se sigue aceptando y queda como un horario por día.
    $this->actingAs($this->owner)->patchJson($this->url, ['business_hours' => ['days' => [1, 2, 3], 'start' => '10:00', 'end' => '16:00']])->assertOk();
    expect($this->ws->fresh()->settings['business_hours'])->toMatchArray(['mon' => '10:00-16:00', 'wed' => '10:00-16:00', 'thu' => null, 'closed_holidays' => true]);
});

it('solo quien administra el negocio cambia el horario', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->patchJson($this->url, ['business_hours' => $this->week])->assertForbidden();
    expect($this->ws->fresh()->settings['business_hours'] ?? null)->toBeNull();
});

it('el botón de WhatsApp recibe la franja de la semana, cada día y los festivos solo si cierra', function () {
    $ws = bhSave($this->ws, $this->week);
    $this->travelTo(bhAt('2026-11-18 10:00'));
    $hours = PublicWidgetConfig::waContext($ws, ['greeting' => true])['hours'];

    expect($hours)->toMatchArray(['tz' => 'America/Bogota', 'days' => [1, 2, 3, 4, 5, 6], 'start' => 480, 'end' => 1080])
        ->and($hours['week'])->toBe([[480, 1080], [480, 1080], [480, 1080], [480, 1080], [480, 1020], [540, 780], null])
        ->and($hours['off'])->toContain('2026-12-08');

    $ws = bhSave($ws, ['closed_holidays' => false] + $this->week);
    expect(PublicWidgetConfig::waContext($ws, ['greeting' => true])['hours']['off'])->toBe([]);
});

it('la migración convierte el horario de antes y copia el del agente sin borrar nada', function () {
    $legacy = bhSave($this->ws, ['days' => [1, 2, 3, 4, 5, 6], 'start' => '09:00', 'end' => '19:00']);
    $other = $this->workspaceFor($this->owner, 'Ferretería Norte');
    app(CurrentWorkspace::class)->run($other, function () use ($other) {
        $settings = AgentSettings::current($other->id);
        $settings->forceFill(['handoff_rules' => ['hours' => ['days' => [1, 2, 3, 4, 5], 'start' => '07:00', 'end' => '16:00', 'mode' => 'always']],
            'profile' => ['hours' => 'Atendemos también por citas.']])->save();
    });
    $none = $this->workspaceFor($this->owner, 'Sin horario');

    $migration = require database_path('migrations/2027_01_04_340301_business_hours_per_day.php');
    $migration->up();

    expect($legacy->fresh()->settings['business_hours'])->toBe(['mon' => '09:00-19:00', 'tue' => '09:00-19:00', 'wed' => '09:00-19:00', 'thu' => '09:00-19:00',
        'fri' => '09:00-19:00', 'sat' => '09:00-19:00', 'sun' => null, 'closed_holidays' => true])
        ->and($other->fresh()->settings['business_hours'])->toMatchArray(['mon' => '07:00-16:00', 'fri' => '07:00-16:00', 'sat' => null])
        ->and($none->fresh()->settings['business_hours'] ?? null)->toBeNull();
    // Lo del agente se queda donde estaba.
    $agent = DB::table('ai_agent_settings')->where('workspace_id', $other->id)->first();
    expect(json_decode((string) $agent->handoff_rules, true)['hours']['days'])->toBe([1, 2, 3, 4, 5])
        ->and(json_decode((string) $agent->profile, true)['hours'])->toBe('Atendemos también por citas.');

    // Correrla otra vez no cambia nada; y de vuelta, una franja con los días que abre.
    $migration->up();
    expect($legacy->fresh()->settings['business_hours']['mon'])->toBe('09:00-19:00');
    $migration->down();
    expect($legacy->fresh()->settings['business_hours'])->toBe(['days' => [1, 2, 3, 4, 5, 6], 'start' => '09:00', 'end' => '19:00']);
});
