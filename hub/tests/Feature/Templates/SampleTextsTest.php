<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\SampleTexts;
use App\Domain\Templates\Support\TemplateChecks;
use App\Support\Html\EmailHtmlSanitizer;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/*
 * Un texto de ejemplo («Escribe aquí tu mensaje…») es para quien escribe el correo: no sale a los clientes (0.84.0). Nueve correos de
 * las automatizaciones lo traían y salía tal cual a los clientes de quien las prendía con un clic.
 */
beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['settings' => ['business_profile' => ['name' => 'Mi Negocio', 'address' => 'Calle 23 # 21-40', 'contact' => 'hola@negocio.test']] + ($this->ws->settings ?? [])])->save();
    $this->email = function (string $text, string $subject = 'Novedades de la semana'): Template {
        $html = '<!doctype html><html><head><title>Correo</title><style>.x{color:#111}</style></head><body><p>'.$text.'</p><a href="{{ enlaces.baja }}">Darme de baja</a></body></html>';

        return new Template(['workspace_id' => $this->ws->id, 'channel' => 'email', 'name' => 'Prueba', 'subject' => $subject, 'preheader' => '', 'body_html' => $html, 'body_mjml' => '<mjml></mjml>']);
    };
    $this->checks = fn (Template $template): array => array_values(array_filter(TemplateChecks::run($template, $this->ws), fn (array $c): bool => str_starts_with($c['code'], 'sample_t') || str_starts_with($c['code'], 'sample_f')));
});

it('los textos de ejemplo del editor son los mismos en el servidor y en la pantalla', function () {
    $copy = json_decode((string) file_get_contents(resource_path('js/locales/es-CO/templates.json')), true)['templates']['blockCopy'];
    foreach ([...SampleTexts::EDITOR, ...SampleTexts::EDITOR_FIGURES] as $key => $text) {
        expect($copy[$key] ?? null)->toBe($text, $key);
    }
    // Un bloque nuevo que diga qué escribir también tiene que estar en la lista.
    foreach ($copy as $key => $text) {
        if (is_string($text) && preg_match('/^(Escribe|Describe|Explica|Cuenta|Cuéntalo)\b|\btu cliente\b/iu', $text) === 1) {
            expect(array_key_exists($key, SampleTexts::EDITOR))->toBeTrue($key.': '.$text);
        }
    }
    expect((string) file_get_contents(resource_path('js/features/templates/content.ts')))->toContain(SampleTexts::BLANK);
});

it('ningún texto que mande una automatización de la biblioteca es una guía de qué escribir', function () {
    $used = [];
    foreach ([...FlowLibrary::all(), ...FlowLibrary::extras()] as $flow) {
        foreach ((array) ($flow['graph']['nodes'] ?? []) as $node) {
            if (is_string($node['config']['template_key'] ?? null)) {
                $used[$node['config']['template_key']] = $flow['key'];
            }
        }
    }
    expect(count($used))->toBeGreaterThan(60);
    foreach ($used as $key => $flow) {
        $entry = TemplateLibrary::entry($key);
        foreach ((array) ($entry['copy'] ?? []) as $industry => $copy) {
            foreach ((array) $copy as $part => $text) {
                $label = "{$flow} · {$key} · {$industry} · {$part}";
                expect(SampleTexts::isGuide((string) $text))->toBeFalse($label);
                expect(SampleTexts::in((string) $text))->toBeNull($label);
            }
        }
    }
    // Las de la galería sí dicen qué escribir, y se guardan en borrador hasta que alguien lo escriba.
    foreach (['gal_welcome', 'gal_promotion', 'gal_news', 'gal_event_invite', 'gal_seasonal'] as $key) {
        expect($used)->not->toHaveKey($key)->and(TemplateLibrary::attributes($key)['status'])->toBe('draft', $key)
            ->and(TemplateLibrary::attributes($key, null, ['body' => 'Esta semana todo el catálogo tiene envío gratis.'])['status'])->toBe('ready', $key);
    }
    expect(TemplateLibrary::attributes('welcome_2')['status'])->toBe('ready');
});

it('un correo con un texto de ejemplo no queda listo, y dice cuál es', function () {
    $sample = ($this->checks)(($this->email)('Escribe aquí tu mensaje. Una idea por <strong>párrafo</strong> se lee mejor<br> en el celular.'));
    expect($sample)->toHaveCount(1)->and($sample[0]['level'])->toBe('error')->and($sample[0]['message'])->toContain('«Escribe aquí tu mensaje. Una idea por párrafo se lee mejor en el celu…»');
    foreach (['«Me atendieron r&aacute;pido y qued&eacute; feliz con el resultado. Lo recomiendo.»', 'Un título corto y claro', 'Escribe aquí la promoción: qué incluye, hasta cuándo va y cómo se aprovecha.'] as $text) {
        expect(array_column(($this->checks)(($this->email)($text)), 'code'))->toBe(['sample_text'], $text);
    }
    // También en el asunto.
    expect(array_column(($this->checks)(($this->email)('Todo listo.', 'Un título corto y claro')), 'code'))->toBe(['sample_text']);

    // Lo que escribió la persona no se toca, aunque empiece parecido.
    foreach (['Escribe aquí: <a href="https://wa.me/573001112233">WhatsApp</a>', 'Escribe aquí tu opinión y te respondemos hoy.', 'Somos más de 2.000 clientes felices.'] as $text) {
        expect(($this->checks)(($this->email)($text)))->toBe([], $text);
    }
    // Una cifra de ejemplo puede ser cierta: solo se avisa.
    $figure = ($this->checks)(($this->email)('</p><table><tr><td><p>+2.000</p></td></tr><tr><td><p>clientes felices</p></td></tr></table><p>'));
    expect($figure)->toHaveCount(1)->and($figure[0]['level'])->toBe('warning')->and($figure[0]['message'])->toContain('«+2.000 clientes felices»');
});

it('no se puede marcar como lista una plantilla con un texto de ejemplo', function () {
    $api = "/api/w/{$this->ws->publicId()}/templates";
    $id = $this->actingAs($this->owner)->postJson("{$api}/library/gal_promotion")->assertCreated()->assertJsonPath('status', 'draft')->json('id');
    $this->actingAs($this->owner)->patchJson("{$api}/{$id}", ['status' => 'ready'])->assertUnprocessable()->assertJsonValidationErrors('status')
        ->assertJsonFragment(['message' => 'Corrige los errores antes de marcarla como lista: Todavía tiene un texto de ejemplo: «Escribe aquí la promoción: qué incluye, hasta cuándo va y cómo se apr…». Cámbialo por el tuyo o quita ese bloque.']);
    $body = (string) DB::table('templates')->where('id', substr($id, 4))->value('body_html');
    $this->actingAs($this->owner)->patchJson("{$api}/{$id}", ['status' => 'ready', 'body_html' => str_replace('Escribe aquí la promoción: qué incluye, hasta cuándo va y cómo se aprovecha.', 'Hasta el viernes, el segundo servicio va por la mitad.', $body)])
        ->assertOk()->assertJsonPath('status', 'ready');
});

/** Un correo de la biblioteca de la 0.83.0, tal como quedó instalado en un negocio. */
function oldLibraryEmail(string $key, array $old): array
{
    $fill = function (string $source) use ($old): string {
        $filled = (string) preg_replace_callback('/\[\[([a-z_]+)\]\]/', fn (array $m) => htmlspecialchars($old['copy'][$m[1]] ?? '', ENT_NOQUOTES, 'UTF-8', false), $source);

        return EmailHtmlSanitizer::clean(str_ireplace(['#111828', '#fffffe'], ['#111827', '#ffffff'], $filled));
    };

    return ['channel' => 'email', 'name' => $old['name'], 'category' => TemplateLibrary::entry($key)['category'], 'library_key' => $key, 'status' => 'ready', 'subject' => $old['copy']['subject'], 'preheader' => $old['copy']['preheader'],
        'body_mjml' => $fill((string) file_get_contents(app_path("Domain/Templates/Library/email/{$key}.mjml"))), 'body_html' => $fill((string) file_get_contents(app_path("Domain/Templates/Library/email/{$key}.html")))];
}

it('al actualizar, los nueve correos ya instalados quedan con el texto listo, sin tocar lo que alguien escribió', function () {
    $olds = json_decode((string) file_get_contents(base_path('tests/fixtures/templates/library-emails-0.83.0.json')), true);
    expect($olds)->toHaveCount(9);
    $create = fn (array $attributes): Template => app(CurrentWorkspace::class)->run($this->ws, fn () => Template::query()->create(['workspace_id' => $this->ws->id] + $attributes));
    $installed = [];
    foreach ($olds as $key => $old) {
        $installed[$key] = $create(oldLibraryEmail($key, $old));
        expect(TemplateChecks::hasErrors(TemplateChecks::run($installed[$key], $this->ws)))->toBeTrue($key);
    }
    // Alguien le cambió el asunto y el nombre, pero no el cuerpo.
    $renamed = $create(['name' => 'Mi bienvenida', 'subject' => 'Hola desde la tienda'] + oldLibraryEmail('welcome_2', $olds['welcome_2']));
    // Una copia hecha con «Duplicar», con el proyecto del editor.
    $editor = json_encode(['pages' => [['component' => '<mj-text>'.$olds['welcome_2']['copy']['body'].'</mj-text>']]]);
    $copy = $create(['library_key' => null, 'name' => 'Bienvenida · nuestra historia (copia)', 'editor_state' => $editor] + oldLibraryEmail('welcome_2', $olds['welcome_2']));
    // Alguien escribió su historia, con el asunto de siempre.
    $own = oldLibraryEmail('welcome_2', ['name' => $olds['welcome_2']['name'], 'copy' => ['body' => 'Empezamos en 1998 en un garaje.'] + $olds['welcome_2']['copy']]);
    $written = $create($own);
    // El mensaje de una campaña no se cambia: lo está escribiendo una persona.
    $campaign = app(CurrentWorkspace::class)->run($this->ws, fn () => Campaign::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Campaña', 'channel' => 'email', 'status' => 'draft', 'audience' => []]));
    $message = $create(['campaign_id' => $campaign->id] + oldLibraryEmail('welcome_2', $olds['welcome_2']));
    $before = $message->only(['name', 'subject', 'preheader', 'body_html', 'body_mjml']);

    $this->travel(5)->minutes();
    $migration = require database_path('migrations/2027_11_09_840801_write_sample_texts_in_library_emails.php');
    $migration->up();

    foreach ($installed as $key => $template) {
        $template->refresh();
        $now = TemplateLibrary::attributes($key);
        foreach (['name', 'subject', 'preheader', 'body_mjml', 'body_html'] as $column) {
            expect($template->{$column})->toBe($now[$column], "{$key} · {$column}");
        }
        expect(TemplateChecks::hasErrors(TemplateChecks::run($template, $this->ws)))->toBeFalse($key)->and($template->updated_at->gt($template->created_at))->toBeTrue($key);
    }
    $now = TemplateLibrary::attributes('welcome_2');
    expect($renamed->refresh()->only(['name', 'subject', 'preheader', 'body_html']))->toBe(['name' => 'Mi bienvenida', 'subject' => 'Hola desde la tienda', 'preheader' => $now['preheader'], 'body_html' => $now['body_html']]);
    expect($copy->refresh()->name)->toBe('Bienvenida · nuestra historia (copia)')->and($copy->body_html)->toBe($now['body_html'])
        ->and(json_decode((string) $copy->editor_state, true)['pages'][0]['component'])->toStartWith('<mj-text>Elegimos con cuidado lo que vendemos');
    expect($written->refresh()->only(['name', 'subject', 'preheader', 'body_html', 'body_mjml']))->toEqualCanonicalizing(collect($own)->only(['name', 'subject', 'preheader', 'body_html', 'body_mjml'])->all())
        ->and($message->refresh()->only(array_keys($before)))->toBe($before);

    // Otra vez no cambia nada más.
    $stamp = $installed['welcome_2']->updated_at->toIso8601String();
    $this->travel(5)->minutes();
    $migration->up();
    expect($installed['welcome_2']->refresh()->updated_at->toIso8601String())->toBe($stamp);
});
