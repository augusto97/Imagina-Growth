<?php

use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\WidgetHours;
use App\Domain\Onsite\Support\WidgetSchema;
use App\Domain\Onsite\Support\WidgetValidator;
use App\Domain\Sites\Support\PluginRelease;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// 0.59.0 (modulos.md M12): los ajustes finos del diseño (`design.look`) y los días y horas en que se muestra un widget
// (`targeting.hours`).
beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->key = $this->site->public_key;
    $this->base = "/api/w/{$this->ws->publicId()}/onsite";
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
});

function lookWidget($test, string $kind): array
{
    return $test->actingAs($test->owner)->postJson("{$test->base}/widgets", ['name' => "Widget {$kind}", 'kind' => $kind])->assertCreated()->json();
}

function publishedWidgets($test): Collection
{
    Cache::flush();

    return collect($test->getJson("/p/{$test->key}/widgets.json?page_type=home&path=/")->assertOk()->json('widgets'))->keyBy('id');
}

it('guarda solo los ajustes finos válidos y que se cambiaron', function () {
    expect(WidgetValidator::look([]))->toBeNull()
        ->and(WidgetValidator::look(['corners' => 99, 'button' => 'pill', 'shadow' => 'neon', 'stripe' => true, 'caps' => 'sí', 'width' => 'wide', 'backdrop' => 'dark', 'font' => 'comic', 'align' => 'center']))
        ->toBe(['corners' => 32, 'button' => 'pill', 'width' => 'wide', 'backdrop' => 'dark', 'align' => 'center', 'stripe' => true]);

    $w = lookWidget($this, 'popup');
    $variants = $w['variants'];
    $variants[0]['design']['look'] = ['corners' => '20', 'button' => 'square', 'shadow' => 'none', 'font' => 'serif'];
    $saved = $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$w['id']}", ['variants' => $variants])->assertOk();
    expect($saved->json('variants.0.design.look'))->toBe(['corners' => 20, 'button' => 'square', 'shadow' => 'none', 'font' => 'serif']);

    // Una barra no lleva estilo ni ajustes finos.
    $bar = lookWidget($this, 'bar');
    $barVariants = $bar['variants'];
    $barVariants[0]['design']['look'] = ['corners' => 4];
    expect($this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$bar['id']}", ['variants' => $barVariants])->assertOk()->json('variants.0.design'))->not->toHaveKey('look');
});

it('publica los ajustes finos como variables encima del estilo, y nada en el clásico sin ajustes', function () {
    expect(WidgetSchema::lookVars([]))->toBe([])
        ->and(WidgetSchema::lookVars(['style' => 'bold']))->toBe(WidgetSchema::styleVars('bold'))
        ->and(WidgetSchema::lookVars(['style' => 'bold', 'look' => ['stripe' => false, 'caps' => false]]))->not->toHaveKey('--bt')
        ->and(WidgetSchema::lookVars(['style' => 'bold', 'look' => ['caps' => false]])['--tt'])->toBe('none')
        ->and(WidgetSchema::lookVars(['look' => ['corners' => 0, 'button' => 'match']]))->toMatchArray(['--r' => '0', '--ir' => '0', '--br' => '0'])
        ->and(WidgetSchema::lookVars(['look' => ['corners' => 20]]))->toMatchArray(['--r' => '20px', '--ir' => '12px'])
        ->and(WidgetSchema::lookVars(['style' => 'rounded', 'look' => ['corners' => 10]])['--ir'])->toBe('999px')
        ->and(WidgetSchema::lookVars(['look' => ['width' => 'narrow', 'backdrop' => 'none', 'font' => 'system', 'align' => 'center']]))
        ->toMatchArray(['--w' => '380px', '--wi' => '640px', '--ov' => 'transparent', '--ta' => 'center'])
        ->and(WidgetSchema::lookVars(['look' => ['font' => 'site', 'backdrop' => 'normal', 'width' => 'normal', 'align' => 'start']]))->toBe([]);

    $w = lookWidget($this, 'popup');
    $variants = $w['variants'];
    $variants[0]['design']['style'] = 'rounded';
    $variants[0]['design']['look'] = ['shadow' => 'strong', 'width' => 'wide'];
    $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$w['id']}", ['variants' => $variants])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$w['id']}/activate")->assertOk();
    $vars = publishedWidgets($this)[$w['id']]['design']['vars'];
    expect($vars)->toMatchArray(['--r' => '24px', '--br' => '999px', '--w' => '520px', '--wi' => '820px'])
        ->and($vars['--sh'])->toContain('rgba');
    // Cada valor sale de la tabla del hub: nada del cliente llega al CSS.
    foreach ($vars as $k => $v) {
        expect($k)->toStartWith('--')->and($v)->not->toContain(';')->not->toContain('}');
    }
});

it('las opciones dicen qué ajustes necesitan el plugin 0.1.21 y qué sitios lo tienen anterior', function () {
    DB::table('sites')->where('id', $this->site->id)->update(['plugin_version' => '0.1.20']);
    $opts = $this->actingAs($this->owner)->getJson("{$this->base}/options")->assertOk();
    expect($opts->json('design_styles.look_new'))->toBe(WidgetSchema::LOOK_NEW)
        ->and($opts->json('design_styles.look_plugin'))->toBe(PluginRelease::WIDGET_LOOK)
        ->and($opts->json('design_styles.look_old_sites'))->toHaveCount(1)
        ->and($opts->json('business_hours'))->toBeString()->not->toBe('');
});

it('valida los días y horas y no los manda al navegador', function () {
    $w = lookWidget($this, 'popup');
    $targeting = $w['targeting'];
    $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$w['id']}", ['targeting' => $targeting + ['hours' => ['mode' => 'custom', 'days' => [], 'from' => '9:00', 'to' => '18:00']]])
        ->assertStatus(422)->assertJsonValidationErrors(['targeting.hours.days', 'targeting.hours.from']);

    $saved = $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$w['id']}", ['targeting' => $targeting + ['hours' => ['mode' => 'custom', 'days' => [5, 1, 1, 9], 'from' => '08:00', 'to' => '18:00']]])->assertOk();
    expect($saved->json('targeting.hours'))->toBe(['mode' => 'custom', 'days' => [1, 5], 'from' => '08:00', 'to' => '18:00']);
    // Sin regla no se guarda la llave (el contrato de siempre).
    $plain = $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$w['id']}", ['targeting' => $targeting + ['hours' => ['mode' => 'always']]])->assertOk();
    expect($plain->json('targeting'))->not->toHaveKey('hours');
});

it('solo publica el widget dentro de sus días y horas, en la zona del negocio', function () {
    $this->ws->forceFill(['timezone' => 'America/Bogota'])->save();
    $w = lookWidget($this, 'popup');
    $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$w['id']}", ['targeting' => $w['targeting'] + ['hours' => ['mode' => 'custom', 'days' => [1, 2, 3, 4, 5], 'from' => '08:00', 'to' => '18:00']]])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$w['id']}/activate")->assertOk();

    // Lunes 15 de marzo de 2027, 10:00 en Bogotá (15:00 UTC): se muestra.
    $this->travelTo(CarbonImmutable::parse('2027-03-15 15:00:00', 'UTC'));
    expect(publishedWidgets($this))->toHaveKey($w['id'])
        ->and(publishedWidgets($this)[$w['id']]['targeting'])->not->toHaveKey('hours');
    // El mismo lunes a las 19:00 en Bogotá (00:00 UTC del martes): ya no.
    $this->travelTo(CarbonImmutable::parse('2027-03-16 00:00:00', 'UTC'));
    expect(publishedWidgets($this))->not->toHaveKey($w['id']);
    // Sábado a las 10:00: no.
    $this->travelTo(CarbonImmutable::parse('2027-03-20 15:00:00', 'UTC'));
    expect(publishedWidgets($this))->not->toHaveKey($w['id']);
});

it('una franja que pasa la medianoche cuenta para el día en que empieza', function () {
    $this->ws->forceFill(['timezone' => 'America/Bogota'])->save();
    $widget = new OnsiteWidget(['kind' => 'popup']);
    $widget->targeting = ['hours' => ['mode' => 'custom', 'days' => [5], 'from' => '22:00', 'to' => '02:00']];
    $at = fn (string $local) => CarbonImmutable::parse($local, 'America/Bogota');
    expect(WidgetHours::allows($widget, $this->ws, $at('2027-03-19 23:00')))->toBeTrue() // viernes 23:00
        ->and(WidgetHours::allows($widget, $this->ws, $at('2027-03-20 01:30')))->toBeTrue() // sábado 01:30
        ->and(WidgetHours::allows($widget, $this->ws, $at('2027-03-20 03:00')))->toBeFalse()
        ->and(WidgetHours::allows($widget, $this->ws, $at('2027-03-19 21:00')))->toBeFalse();
    $widget->targeting = [];
    expect(WidgetHours::allows($widget, $this->ws, $at('2027-03-19 21:00')))->toBeTrue();
});

it('«En tu horario de atención» usa el horario del negocio', function () {
    $this->ws->forceFill(['timezone' => 'America/Bogota'])->save();
    $widget = new OnsiteWidget(['kind' => 'popup']);
    $widget->targeting = ['hours' => ['mode' => 'business']];
    $at = fn (string $local) => CarbonImmutable::parse($local, 'America/Bogota');
    // El horario de fábrica abre entre semana de día y cierra de madrugada.
    expect(WidgetHours::allows($widget, $this->ws, $at('2027-03-17 10:00')))->toBeTrue()
        ->and(WidgetHours::allows($widget, $this->ws, $at('2027-03-17 03:00')))->toBeFalse();
});

it('la lista trae las reglas de cada widget para decir cuándo se muestra', function () {
    $w = lookWidget($this, 'popup');
    $targeting = $w['targeting'];
    $targeting['hours'] = ['mode' => 'business'];
    $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$w['id']}", ['targeting' => $targeting])->assertOk();

    $row = collect($this->actingAs($this->owner)->getJson("{$this->base}/widgets")->assertOk()->json('data'))->firstWhere('id', $w['id']);
    expect($row['targeting']['trigger'])->toBe($targeting['trigger'])
        ->and($row['targeting']['hours'])->toBe(['mode' => 'business'])
        ->and($row)->not->toHaveKey('variants');
});
