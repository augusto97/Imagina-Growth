<?php

use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\LauncherStyle;
use App\Domain\Onsite\Support\PublicWidgetConfig;
use App\Domain\Onsite\Support\ReadableColor;
use App\Domain\Onsite\Support\WidgetSchema;
use App\Domain\Workspaces\Support\BrandKit;
use Illuminate\Support\Facades\Cache;

/*
 * El chat de la web y el botón de WhatsApp a la medida (0.59.0, docs/diseno/chat-web.md §8, plugin 0.1.21): lo que se
 * guarda (`WidgetValidator` con `LauncherStyle::clean`), lo que publica `widgets.json` (solo lo que cambia) y que un
 * widget de antes se siga viendo igual.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
    [$this->site] = $this->connectedSite($this->ws);
    $this->site->forceFill(['plugin_version' => '0.1.21'])->save();
    $this->key = $this->site->public_key;
    $this->base = "/api/w/{$this->ws->publicId()}/onsite";
    $this->travelTo(new DateTimeImmutable('2026-12-10 15:00:00', new DateTimeZone('UTC')));
});

/** Crea el widget, le guarda el diseño y el contenido (sobre los de fábrica) y lo activa; devuelve la respuesta del PATCH. */
function styledWidget($test, string $kind, array $design = [], array $content = [], int $status = 200): array
{
    $created = $test->actingAs($test->owner)->postJson("{$test->base}/widgets", ['name' => 'Chat', 'kind' => $kind])->assertCreated();
    $defaults = WidgetSchema::defaults($kind);
    $content = array_replace_recursive($defaults['content'], $kind === 'wa_widget' ? ['wa' => ['number' => '573001234567']] : [], $content);
    $res = $test->actingAs($test->owner)->patchJson("{$test->base}/widgets/{$created->json('id')}", ['variants' => [['design' => $design + $defaults['design'], 'content' => $content]]]);
    $res->assertStatus($status);
    if ($status === 200) {
        $test->actingAs($test->owner)->postJson("{$test->base}/widgets/{$created->json('id')}/activate")->assertOk();
    }

    return ['id' => $created->json('id'), 'json' => $res->json()];
}

function publishedWidget($test, string $kind): array
{
    $widgets = $test->getJson("/p/{$test->key}/widgets.json?page_type=home&path=/")->assertOk()->json('widgets');

    return collect($widgets)->firstWhere('kind', $kind);
}

it('un chat guardado antes de la 0.59.0, o uno nuevo sin cambios, publica el mismo diseño de siempre', function () {
    $before = ['position' => 'left', 'color' => '#0D9488', 'mode' => 'dark', 'launcher' => 'label', 'avatar_url' => null, 'offset_bottom' => 24, 'offset_side' => 16];
    $published = PublicWidgetConfig::design(new OnsiteWidget(['kind' => 'web_chat']), $before);

    expect($published)->toBe([
        'layout' => null, 'position' => 'left', 'display' => null, 'bg' => '#FFFFFF', 'text' => '#111827', 'accent' => '#0D9488', 'accent_text' => '#FFFFFF',
        'image' => null, 'image_layout' => 'text_only', 'color' => '#0D9488', 'mode' => 'dark', 'launcher' => 'label', 'avatar' => null,
        'offset_bottom' => 24, 'offset_side' => 16,
    ])
        // Uno nuevo guarda los valores de fábrica de todo, y aun así no publica nada nuevo.
        ->and(PublicWidgetConfig::design(new OnsiteWidget(['kind' => 'web_chat']), WidgetSchema::defaults('web_chat')['design']))->not->toHaveKeys(['vars', 'icon', 'animation', 'appear', 'auto_open', 'badge']);

    styledWidget($this, 'web_chat');
    $chat = publishedWidget($this, 'web_chat');
    expect($chat['design'])->not->toHaveKeys(['vars', 'icon', 'launcher_image', 'animation', 'appear', 'auto_open', 'mobile_position', 'badge', 'header_always'])
        ->and($chat['content'])->not->toHaveKeys(['agent_name', 'whatsapp_title', 'rating_title'])
        ->and($chat['chat'])->not->toHaveKey('hours');
});

it('un botón de WhatsApp de antes publica lo mismo', function () {
    $before = ['position' => 'right', 'theme' => ['background' => '#25D366', 'text' => '#FFFFFF', 'accent' => '#25D366', 'accent_text' => '#FFFFFF']];
    $widget = new OnsiteWidget(['kind' => 'wa_widget']);

    expect(PublicWidgetConfig::design($widget, $before))->toBe(PublicWidgetConfig::design($widget, $before + LauncherStyle::defaults('wa_widget')))
        ->and(PublicWidgetConfig::design($widget, $before))->not->toHaveKeys(['vars', 'launcher', 'animation', 'appear']);
});

it('valida los colores, la imagen https y ajusta los números a su rango', function () {
    $bad = styledWidget($this, 'web_chat', ['launcher_bg' => 'rojo', 'visitor_bubble' => '#12', 'launcher_image_url' => 'http://tienda.co/boton.png'], [], 422);
    expect(array_keys($bad['json']['errors']))->toContain('design.launcher_bg', 'design.visitor_bubble', 'design.launcher_image_url');

    $ok = styledWidget($this, 'web_chat', [
        'launcher' => 'rounded', 'launcher_size' => 200, 'panel_width' => 100, 'panel_height' => 9000, 'panel_radius' => -4, 'font' => 'comic',
        'launcher_icon' => 'nada', 'launcher_shadow' => 'enorme', 'launcher_animation' => 'girar', 'appear' => 'scroll', 'appear_after' => 400,
        'auto_open' => 'time', 'auto_open_after' => 9999, 'mobile_position' => 'arriba', 'mobile_offset_bottom' => 3, 'launcher_bg' => '#ff5500',
    ]);
    expect($ok['json']['variants'][0]['design'])->toMatchArray([
        'launcher' => 'rounded', 'launcher_size' => 76, 'panel_width' => 320, 'panel_height' => 760, 'panel_radius' => 0, 'font' => 'site',
        'launcher_icon' => 'chat', 'launcher_shadow' => 'medium', 'launcher_animation' => 'none', 'appear' => 'scroll', 'appear_after' => 100,
        'auto_open' => 'time', 'auto_open_after' => 600, 'mobile_position' => null, 'mobile_offset_bottom' => 8, 'launcher_bg' => '#FF5500',
    ]);
    // Sin el número, «abrir solo» toma los segundos de fábrica del chat (10), no los del botón.
    $clean = LauncherStyle::clean('web_chat', ['auto_open' => 'time', 'appear' => 'time'], fn () => null);
    expect($clean['auto_open_after'])->toBe(10)->and($clean['appear_after'])->toBe(LauncherStyle::AFTER_SECONDS['default']);
});

it('publica solo lo que cambia: variables, ícono, imagen, animación, cuándo aparece y se abre', function () {
    styledWidget($this, 'web_chat', [
        'color' => '#4F46E5', 'launcher' => 'rounded', 'launcher_icon' => 'dots', 'launcher_image_url' => 'https://tienda.co/a.png', 'launcher_size' => 64,
        'launcher_bg' => '#FACC15', 'launcher_shadow' => 'strong', 'launcher_animation' => 'pulse', 'launcher_animation_delay' => 8, 'launcher_badge' => false,
        'panel_width' => 420, 'panel_height' => 600, 'panel_radius' => 12, 'font' => 'serif', 'header' => 'solid', 'header_color' => '#0F172A',
        'header_always' => true, 'visitor_bubble' => '#0EA5E9', 'agent_bubble' => '#F1F5F9', 'mobile_position' => 'left', 'mobile_offset_bottom' => 90,
        'appear' => 'time', 'appear_after' => 3, 'auto_open' => 'scroll', 'auto_open_after' => 40,
    ]);
    $design = publishedWidget($this, 'web_chat')['design'];

    expect($design['vars'])->toBe([
        '--bs' => '64px', '--br' => '19px', '--lb' => '#FACC15', '--lf' => ReadableColor::on('#FACC15', '#FFFFFF'), '--sh' => LauncherStyle::SHADOWS['strong'],
        '--obm' => '90px', '--pw' => '420px', '--ph' => '600px', '--pr' => '12px', '--ff' => LauncherStyle::FONTS['serif'],
        '--hb' => '#0F172A', '--hf' => '#FFFFFF', '--vb' => '#0EA5E9', '--vf' => ReadableColor::on('#0EA5E9', '#FFFFFF'), '--ab' => '#F1F5F9', '--af' => '#111827',
    ])
        ->and($design)->toMatchArray([
            'launcher' => 'rounded', 'icon' => LauncherStyle::ICONS['dots'], 'launcher_image' => 'https://tienda.co/a.png',
            'animation' => ['kind' => 'pulse', 'delay' => 8], 'appear' => ['mode' => 'time', 'value' => 3], 'auto_open' => ['mode' => 'scroll', 'value' => 40],
            'mobile_position' => 'left', 'badge' => false, 'header_always' => true,
        ]);
});

it('la cabecera: el degradado con otro color, sin color o la de siempre', function () {
    $publish = fn (array $d) => LauncherStyle::publish('web_chat', $d + LauncherStyle::defaults('web_chat'), '#4F46E5')['vars'] ?? [];

    expect($publish([]))->toBe([])
        ->and($publish(['header' => 'gradient', 'header_color' => '#0F766E', 'header_color2' => '#134E4A']))->toBe(['--hb' => 'linear-gradient(150deg,#0F766E,#134E4A)', '--hf' => '#FFFFFF'])
        ->and($publish(['header' => 'gradient', 'header_color' => '#0F766E']))->toBe(['--hb' => 'linear-gradient(150deg,#0F766E,'.LauncherStyle::shade('#0F766E', -0.25).')', '--hf' => '#FFFFFF'])
        ->and($publish(['header' => 'plain']))->toBe(['--hb' => 'var(--bg)', '--hf' => 'var(--tx)'])
        ->and($publish(['header' => 'solid']))->toBe(['--hb' => '#4F46E5', '--hf' => '#FFFFFF']);
});

it('el nombre del agente, los textos escritos y el estado según el horario del negocio', function () {
    styledWidget($this, 'web_chat', [], ['agent_name' => 'Luna', 'whatsapp_title' => '¿Mejor por WhatsApp?', 'rating_body' => '', 'status_hours' => true, 'offline_text' => 'Volvemos {cuando}']);
    $chat = publishedWidget($this, 'web_chat');

    expect($chat['chat']['agent_name'])->toBe('Luna')
        ->and($chat['content'])->toMatchArray(['agent_name' => 'Luna', 'whatsapp_title' => '¿Mejor por WhatsApp?', 'status_hours' => true])
        ->and($chat['content'])->not->toHaveKey('rating_body')
        ->and($chat['chat']['hours'])->toMatchArray(['tz' => 'America/Bogota', 'open' => 'Respondemos al instante'])
        ->and($chat['chat']['hours']['closed'])->toBe(['Volvemos hoy a las 8:00', 'Volvemos mañana a las 8:00', 'Volvemos el {d} a las 8:00']);
});

it('el botón de WhatsApp: solo el ícono, tamaño, sombra, separación y «Otro color»', function () {
    styledWidget($this, 'wa_widget', ['launcher' => 'icon', 'launcher_size' => 60, 'launcher_shadow' => 'none', 'offset_bottom' => 32, 'launcher_bg' => '#1D4ED8',
        'appear' => 'time', 'appear_after' => 5, 'launcher_animation' => 'shake'], ['wa' => ['color' => 'custom']]);
    $wa = publishedWidget($this, 'wa_widget');

    expect($wa['design']['vars'])->toBe(['--bs' => '60px', '--sh' => 'none', '--ob' => '32px'])
        ->and($wa['design'])->toMatchArray(['launcher' => 'icon', 'appear' => ['mode' => 'time', 'value' => 5], 'animation' => ['kind' => 'shake', 'delay' => 5]])
        ->and($wa['wa'])->toMatchArray(['bg' => '#1D4ED8', 'fg' => '#FFFFFF']);

    // «Otro color» sin color guardado sigue el verde de WhatsApp.
    expect(PublicWidgetConfig::waContext($this->ws, ['color' => 'custom'], [])['bg'])->toBe(BrandKit::WHATSAPP_GREEN);
});

it('onsite/options avisa los sitios que todavía no aplican el diseño a la medida', function () {
    $this->site->forceFill(['plugin_version' => '0.1.20'])->save();
    $options = $this->actingAs($this->owner)->getJson("{$this->base}/options")->assertOk()->json();

    expect($options['web_chat']['style_plugin'])->toBe('0.1.21')
        ->and($options['web_chat']['old_style_sites'])->toHaveCount(1)
        ->and($options['web_chat']['icons'])->toContain('chat', 'bubble', 'dots', 'headset')
        ->and($options['web_chat']['fonts'])->toHaveKeys(['site', 'system', 'rounded', 'geometric', 'serif'])
        ->and($options['wa_button']['style_plugin'])->toBe('0.1.21')
        ->and($options['wa_button']['old_style_sites'])->toHaveCount(1);

    $this->site->forceFill(['plugin_version' => '0.1.21'])->save();
    expect($this->actingAs($this->owner)->getJson("{$this->base}/options")->json('web_chat.old_style_sites'))->toBe([]);
});

it('widgets.json servido desde la caché trae los mismos objetos (la «utm» vacía no se rompe en Redis)', function () {
    // Como Redis: guarda serializado y no devuelve clases de PHP (`cache.serializable_classes` = false).
    config(['cache.stores.serial' => ['driver' => 'array', 'serialize' => true]]);
    Cache::setDefaultDriver('serial');
    styledWidget($this, 'web_chat');
    styledWidget($this, 'wa_widget');

    $url = "/p/{$this->key}/widgets.json?page_type=home&path=/";
    $first = $this->getJson($url)->assertOk()->getContent();
    $cached = $this->getJson($url)->assertOk()->getContent();

    expect($cached)->toBe($first)->toContain('"utm":{}')->not->toContain('__PHP_Incomplete_Class');
});
