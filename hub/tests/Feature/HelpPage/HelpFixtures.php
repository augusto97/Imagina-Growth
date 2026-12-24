<?php

use App\Domain\HelpPage\Support\HelpSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Queue;

/*
 * Ayudas de las pruebas de la página de ayuda (0.91.0). Todas llevan el prefijo `hlp`. El negocio es una tienda de velas de Colombia con cuatro
 * preguntas, un texto y la ficha.
 */

/** Deja `$test->ws`, `$test->owner`, `$test->api` (la del panel) y `$test->page` (la pública). */
function hlpSetup($test, string $name = 'Velas del Sur'): void
{
    Queue::fake(); // leer la biblioteca no es lo de aquí
    $test->owner = $test->userWith2fa();
    $test->ws = $test->workspaceFor($test->owner, $name);
    $test->api = "/api/w/{$test->ws->publicId()}/agent/help-page";
    $test->page = "/p/{$test->ws->publicId()}/ayuda";
    $test->actingAs($test->owner);
}

function hlpIn($test, Closure $do): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $do);
}

/** Algo de la biblioteca, ya leído por el agente. */
function hlpSource($test, array $attributes): KnowledgeSource
{
    return hlpIn($test, function () use ($test, $attributes): KnowledgeSource {
        $source = (new KnowledgeSource)->forceFill($attributes + ['workspace_id' => $test->ws->id, 'status' => 'ready']);
        $source->save();

        return $source->refresh();
    });
}

/** Una pregunta de la biblioteca. Con `$more`, otras columnas. */
function hlpFaq($test, string $question, string $answer, array $more = []): KnowledgeSource
{
    return hlpSource($test, $more + ['kind' => 'faq', 'title' => mb_substr($question, 0, 200), 'question' => $question, 'body' => $answer]);
}

function hlpText($test, string $title, string $body, array $more = []): KnowledgeSource
{
    return hlpSource($test, $more + ['kind' => 'text', 'title' => $title, 'body' => $body]);
}

/** La ficha publicada del agente. */
function hlpProfile($test, array $parts): AgentSettings
{
    return hlpIn($test, function () use ($test, $parts): AgentSettings {
        $settings = AgentSettings::query()->firstOrNew(['workspace_id' => $test->ws->id]);
        $settings->fill(['default_mode' => 'off', 'profile' => array_replace((array) $settings->profile, $parts)])->save();

        return $settings;
    });
}

/** Lo de siempre: tres que se pueden mostrar y dos que parecen internas. */
function hlpKnowledge($test): object
{
    return (object) [
        'size' => hlpFaq($test, '¿Puedo cambiar la talla?', 'Sí, tienes **30 días**. Trae la prenda sin usar.'),
        'ship' => hlpFaq($test, '¿Hacen envíos a todo el país?', "Sí. Llegan en 2 a 5 días hábiles.\n\n| Ciudad | Días |\n|---|---|\n| Medellín | 2 |\n| Pasto | 5 |"),
        'care' => hlpText($test, 'Cómo cuidar tu vela', "Corta la mecha.\n\nNo la dejes cerca de una cortina."),
        'cost' => hlpFaq($test, '¿Hasta cuánto puedo bajar?', 'A nosotros nos cuesta 8.500, así que puedes bajarle hasta el 10 %.'),
        'team' => hlpFaq($test, '¿Quién atiende los reclamos?', 'Escríbele a carolina.perez@gmail.com'),
    ];
}

/** Deja la página prendida, con esos ajustes. */
function hlpOn($test, array $settings = []): void
{
    HelpSettings::save($test->ws, ['on' => true] + $settings);
}

/** Muestra estas respuestas después de leer lo que traen, como en el panel. */
function hlpShow($test, KnowledgeSource|string ...$items): void
{
    $ids = array_map(fn ($item): string => is_string($item) ? $item : $item->publicId(), $items);
    $found = collect($test->getJson("{$test->api}/items")->assertOk()->json('items'))->keyBy('id');
    $test->putJson("{$test->api}/items", ['items' => array_map(fn (string $id): array => ['id' => $id, 'show' => true, 'reviewed' => array_column($found[$id]['findings'], 'mark')], $ids)])->assertOk()->assertJsonPath('pending', []);
}

/** Como una persona cualquiera, sin sesión, con un navegador de verdad. */
function hlpVisit($test, string $path = '', array $headers = [])
{
    app('auth')->forgetGuards();

    return $test->withHeaders($headers + ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130 Mobile Safari/537.36'])->get($test->page.$path);
}
