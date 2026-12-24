<?php

use App\Domain\Agency\Portable\PortableExporter;
use App\Domain\Agency\Portable\PortableImporter;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Html\EmailHtmlSanitizer;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/*
 * El editor de correo (0.67.0, seguridad E1): lo que se guarda, se importa de un paquete de la agencia o se muestra de
 * una plantilla vieja va limpio (sin `script`, `iframe srcdoc`, `on*` ni enlaces `javascript:`), y el proyecto del
 * editor (`editor_state`) solo queda si no trae nada que corra en el lienzo. Lo legítimo (MJML, Liquid, los
 * condicionales de Outlook, la biblioteca) sale idéntico.
 * Prefijo de las ayudas: «ieh».
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->url = "/api/w/{$this->ws->publicId()}/templates";
    $this->marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
});

const IEH_EVIL_MJML = '<mjml><mj-body><mj-section><mj-column>'
    .'<mj-raw><iframe srcdoc="<script>parent.fetch(\'/api\')</script>"></iframe></mj-raw>'
    .'<mj-text><img src=x onerror="alert(1)"><a href=" JavaScript:alert(1)">Ver</a><a href="&#106avascript:alert(2)">Otro</a></mj-text>'
    .'<mj-button href="java&#x09;script:alert(3)" background-color="#4F46E5">Comprar</mj-button>'
    .'<mj-image src="https://tienda.co/foto.jpg" href="{{ producto.url }}" />'
    .'</mj-column></mj-section></mj-body></mjml>';

const IEH_EVIL_STATE = '{"pages":[{"frames":[{"component":{"type":"wrapper","components":[{"tagName":"iframe","attributes":{"srcdoc":"<script>alert(1)</script>"}},{"type":"default","content":"<img src=x onerror=alert(1)>"}]}}]}]}';

function iehAssertClean(?string $html, string $image = 'https://tienda.co/foto.jpg'): void
{
    expect($html)->not->toBeNull()
        ->not->toContain('<iframe')->not->toContain('srcdoc')->not->toContain('onerror')->not->toContain('<script')
        ->not->toContain('JavaScript:')->not->toContain('&#106avascript')->not->toContain('java&#x09;script')
        ->toContain('<mj-button background-color="#4F46E5">Comprar</mj-button>')
        ->toContain('<mj-image src="'.$image.'" href="{{ producto.url }}" />');
}

it('guarda el correo limpio y descarta el proyecto del editor que trae código', function () {
    $id = $this->actingAs($this->marketing)->postJson($this->url, [
        'channel' => 'email', 'name' => 'Promo', 'category' => 'marketing', 'subject' => 'Hola',
        'body_mjml' => IEH_EVIL_MJML, 'body_html' => '<html><body>'.IEH_EVIL_MJML.'<object data="x"></object></body></html>', 'editor_state' => IEH_EVIL_STATE,
    ])->assertCreated()->json('id');

    $stored = app(CurrentWorkspace::class)->run($this->ws, fn () => Template::query()->sole());
    iehAssertClean($stored->body_mjml);
    expect($stored->body_html)->not->toContain('<object')->not->toContain('onerror')
        ->and($stored->editor_state)->toBeNull();

    // Un proyecto limpio sí se guarda; uno que no es JSON, no.
    $this->actingAs($this->marketing)->patchJson("{$this->url}/{$id}", ['editor_state' => '{"pages":[{"frames":[]}]}'])->assertOk();
    expect(app(CurrentWorkspace::class)->run($this->ws, fn () => Template::query()->sole()->editor_state))->toBe('{"pages":[{"frames":[]}]}');
    $this->actingAs($this->marketing)->patchJson("{$this->url}/{$id}", ['editor_state' => '<img onerror=alert(1)>'])->assertOk();
    expect(app(CurrentWorkspace::class)->run($this->ws, fn () => Template::query()->sole()->editor_state))->toBeNull();
});

it('una plantilla guardada antes con código se muestra limpia al abrirla', function () {
    $id = $this->actingAs($this->owner)->postJson($this->url, ['channel' => 'email', 'name' => 'Vieja', 'category' => 'marketing', 'subject' => 'Hola',
        'body_mjml' => '<mjml><mj-body></mj-body></mjml>'])->assertCreated()->json('id');
    DB::table('templates')->where('workspace_id', $this->ws->id)->update(['body_mjml' => IEH_EVIL_MJML, 'body_html' => '<p onclick="x">Hola</p>', 'editor_state' => IEH_EVIL_STATE]);

    $show = $this->actingAs($this->owner)->getJson("{$this->url}/{$id}")->assertOk();
    iehAssertClean($show->json('body_mjml'));
    expect($show->json('body_html'))->toBe('<p>Hola</p>')->and($show->json('editor_state'))->toBeNull();
});

it('un paquete de la agencia entra limpio al negocio del cliente', function () {
    $result = app(PortableImporter::class)->import($this->ws, ['format' => PortableExporter::FORMAT, 'kind' => 'template', 'item' => [
        'channel' => 'email', 'name' => 'De la agencia', 'category' => 'marketing', 'subject' => 'Hola',
        'body_mjml' => IEH_EVIL_MJML, 'body_html' => '<a href="vbscript:x" onmouseover="y">Hola</a>', 'editor_state' => IEH_EVIL_STATE,
    ]], $this->owner);

    $template = app(CurrentWorkspace::class)->run($this->ws, fn () => Template::query()->findOrFail(substr($result['id'], strlen(Template::ID_PREFIX) + 1)));
    iehAssertClean($template->body_mjml, '[imagen]'); // la foto es de otro negocio: no viaja (0.94.0)
    expect($template->body_html)->toBe('<a>Hola</a>')->and($template->editor_state)->toBeNull();
});

it('lo legítimo sale idéntico: la biblioteca, el Liquid, los condicionales de Outlook y las fuentes', function () {
    foreach ([...glob(app_path('Domain/Templates/Library/email/*.mjml')) ?: [], ...glob(app_path('Domain/Templates/Library/email/*.html')) ?: []] as $file) {
        expect(EmailHtmlSanitizer::isClean((string) file_get_contents($file)))->toBeTrue(basename($file));
    }
    foreach ([
        '<p>3 < 5 y {% if a<b %}hola{% endif %} {{ contacto.nombre | default: "amigo" }}</p>',
        '<!--[if mso]><v:roundrect href="https://t.co" arcsize="10%"><w:anchorlock/></v:roundrect><![endif]--><!--[if !mso]><!--><a href="https://t.co">Ir</a><!--<![endif]-->',
        '<link href="https://fonts.googleapis.com/css?family=Inter" rel="stylesheet" type="text/css"><style>@media (max-width:480px){.x{width:100%!important}}</style>',
        '<a href="mailto:ventas@tienda.co">Correo</a> <a href="tel:+573001234567">Llamar</a> <a href="#arriba">Arriba</a> <img src="cid:logo"> <img src="data:image/png;base64,iVBORw0=">',
    ] as $html) {
        expect(EmailHtmlSanitizer::clean($html))->toBe($html);
    }
});

it('quita lo que corre aunque venga escondido', function (string $html, string $expected) {
    expect(EmailHtmlSanitizer::clean($html))->toBe($expected);
})->with([
    ['<svg><style><img src=x onerror=alert(1)></style></svg>fin', 'fin'],
    ['<!-- a --!><img src=x onerror=alert(1)>', '<!-- a --><img src=x>'],
    ['<a href="https://ok.co"onclick="x"b="1">x</a>', '<a href="https://ok.co" b="1">x</a>'],
    ['<div style="background:url(javascript:alert(1))">x</div>', '<div>x</div>'],
    ['<meta http-equiv="refresh" content="0;url=https://evil.co">', '<meta content="0;url=https://evil.co">'],
    ['<base href="https://evil.co/"><form action="https://evil.co"><input name="clave"><button>Ir</button></form>', 'Ir'],
    ['<style>a{width:expression(alert(1))}</style><p>t</p>', '<style></style><p>t</p>'],
    ['<img src="data:text/html,<script>alert(1)</script>">', '<img>'],
    ['<embed src="x">fin<noscript><img src=x onerror=1></noscript>', 'fin'],
    ['<IMG SRC=x OnError=alert(1)>', '<IMG SRC=x>'],
]);
