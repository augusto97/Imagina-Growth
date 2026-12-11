<?php

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * C11 (docs/revision-modulos-2026-12.md): el perfil de WhatsApp Business (foto, frase, descripción, dirección, correo,
 * web y categoría) y hasta 4 preguntas sugeridas del número oficial, leídos y guardados en Meta desde la plataforma.
 * El token va en el encabezado, nunca en la URL.
 */

beforeEach(function () {
    $this->setUpMessaging();
    config(['igr-messaging.meta.app_id' => '999000', 'igr-connections.meta.app_id' => '999000']);
    $this->api = "/api/w/{$this->ws->publicId()}/channels/{$this->wa->publicId()}/whatsapp-profile";
    $this->graph = 'graph.test/'.config('igr-messaging.meta.graph_version');
    $this->form = fn (array $over = []) => $over + [
        'about' => 'Pinturas para tu casa', 'address' => 'Cra. 23 #45-10, Manizales', 'description' => 'Vinilos y esmaltes.',
        'email' => 'ventas@pinturas.test', 'websites' => ['https://pinturas.test'], 'vertical' => 'RETAIL',
        'prompts' => ['¿Tienen domicilio?', '  ¿Cuánto cuesta el galón?  ', '¿tienen domicilio?', ''],
    ];
});

/** @return list<Request> */
function profileRequests(string $needle, ?string $method = null): array
{
    return array_values(array_map(fn (array $pair) => $pair[0], array_filter(Http::recorded()->all(), fn (array $pair) => str_contains($pair[0]->url(), $needle) && ($method === null || $pair[0]->method() === $method))));
}

it('lee el perfil y las preguntas de Meta con el token en el encabezado', function () {
    Http::fake([
        "{$this->graph}/1111/whatsapp_business_profile*" => Http::response(['data' => [[
            'about' => 'Hola', 'address' => 'Calle 1', 'description' => 'Tienda', 'email' => 'a@b.test',
            'websites' => ['https://a.test'], 'vertical' => 'RETAIL', 'profile_picture_url' => 'https://pps.whatsapp.net/foto.jpg', 'messaging_product' => 'whatsapp',
        ]]]),
        "{$this->graph}/1111?*" => Http::response(['conversational_automation' => ['enable_welcome_message' => true, 'prompts' => ['¿Precio?', ''], 'id' => '1111']]),
    ]);
    app(CurrentWorkspace::class)->run($this->ws, fn () => $this->ws->forceFill(['settings' => array_merge((array) $this->ws->settings, ['business_hours' => ['days' => [1, 2, 3, 4, 5, 6], 'start' => '08:00', 'end' => '18:00']])])->save());

    $res = $this->actingAs($this->owner)->getJson($this->api)->assertOk();

    expect($res->json('data.profile'))->toBe([
        'about' => 'Hola', 'address' => 'Calle 1', 'description' => 'Tienda', 'email' => 'a@b.test',
        'websites' => ['https://a.test'], 'vertical' => 'RETAIL', 'photo_url' => 'https://pps.whatsapp.net/foto.jpg',
    ])->and($res->json('data.prompts'))->toBe(['¿Precio?'])
        ->and($res->json('data.hours'))->toBe(['mon' => '08:00-18:00', 'tue' => '08:00-18:00', 'wed' => '08:00-18:00', 'thu' => '08:00-18:00', 'fri' => '08:00-18:00', 'sat' => '08:00-18:00', 'sun' => null, 'closed_holidays' => true])
        ->and($res->json('data.limits.prompts'))->toBe(4)
        ->and($res->json('data.verticals'))->toContain('RETAIL');
    foreach (Http::recorded() as [$request]) {
        expect($request->header('Authorization'))->toBe(['Bearer EAAB-token-de-prueba'])
            ->and($request->url())->not->toContain('EAAB-token-de-prueba')->not->toContain('access_token');
    }
});

it('guarda el perfil y las preguntas sin borrar el saludo ni los comandos del número', function () {
    Http::fake([
        "{$this->graph}/1111/whatsapp_business_profile" => Http::response(['success' => true]),
        "{$this->graph}/1111?*" => Http::response(['conversational_automation' => [
            'enable_welcome_message' => true, 'prompts' => ['Vieja'], 'commands' => [['command_name' => 'pedido', 'command_description' => 'Estado de tu pedido']],
        ]]),
        "{$this->graph}/1111/conversational_automation" => Http::response(['success' => true]),
    ]);

    $res = $this->actingAs($this->owner)->putJson($this->api, ($this->form)())->assertOk();

    $profile = profileRequests('/1111/whatsapp_business_profile', 'POST')[0];
    expect($profile->data())->toBe([
        'messaging_product' => 'whatsapp', 'about' => 'Pinturas para tu casa', 'address' => 'Cra. 23 #45-10, Manizales',
        'description' => 'Vinilos y esmaltes.', 'email' => 'ventas@pinturas.test', 'websites' => ['https://pinturas.test'], 'vertical' => 'RETAIL',
    ])->and($profile->header('Authorization'))->toBe(['Bearer EAAB-token-de-prueba']);

    // Sin vacías ni repetidas; el saludo y los comandos van tal como estaban.
    $auto = profileRequests('/conversational_automation', 'POST')[0];
    expect($auto->data())->toBe([
        'enable_welcome_message' => true, 'prompts' => ['¿Tienen domicilio?', '¿Cuánto cuesta el galón?'],
        'commands' => [['command_name' => 'pedido', 'command_description' => 'Estado de tu pedido']],
    ])->and($res->json('data.prompts'))->toBe(['¿Tienen domicilio?', '¿Cuánto cuesta el galón?']);

    // La auditoría guarda qué campos, nunca los valores.
    $log = DB::table('audit_logs')->where('action', 'channel.whatsapp_profile_saved')->first();
    expect($log)->not->toBeNull()->and((string) $log->changes)->not->toContain('ventas@pinturas.test')->toContain('about');
});

it('valida con los topes de Meta antes de llamar', function () {
    Http::fake();
    $this->actingAs($this->owner)->putJson($this->api, ($this->form)([
        'about' => str_repeat('a', 140), 'email' => 'no-es-correo', 'websites' => ['pinturas.test', 'https://b.test', 'https://c.test'],
        'prompts' => ['1', '2', '3', '4', '5'], 'vertical' => 'ONLINE_GAMBLING',
    ]))->assertUnprocessable()->assertJsonValidationErrors(['about', 'email', 'websites', 'prompts', 'vertical']);
    $this->actingAs($this->owner)->putJson($this->api, ($this->form)(['prompts' => [str_repeat('p', 81)]]))->assertUnprocessable()->assertJsonValidationErrors(['prompts.0']);
    $this->actingAs($this->owner)->putJson($this->api, ($this->form)(['websites' => ['ftp://pinturas.test']]))->assertUnprocessable()->assertJsonValidationErrors(['websites.0']);
    Http::assertNothingSent();
});

it('dice en palabras lo que Meta respondió y, si solo fallan las preguntas, que el perfil sí quedó', function () {
    Http::fake([
        "{$this->graph}/1111/whatsapp_business_profile" => Http::sequence()
            ->push(['error' => ['message' => 'Param about is invalid', 'error_user_msg' => 'La frase no es válida']], 400)
            ->push(['success' => true]),
        "{$this->graph}/1111?*" => Http::response(['conversational_automation' => []]),
        "{$this->graph}/1111/conversational_automation" => Http::response(['error' => ['message' => 'Prompts are not available for this number']], 400),
    ]);

    $this->actingAs($this->owner)->putJson($this->api, ($this->form)())->assertUnprocessable()
        ->assertJsonValidationErrors(['profile' => 'La frase no es válida']);
    $this->actingAs($this->owner)->putJson($this->api, ($this->form)())->assertUnprocessable()
        ->assertJsonValidationErrors(['prompts' => 'El perfil se guardó, pero las preguntas no.']);
    // Sin saludo ni comandos, solo las preguntas.
    expect(profileRequests('/conversational_automation', 'POST')[0]->data())->toBe(['enable_welcome_message' => false, 'prompts' => ['¿Tienen domicilio?', '¿Cuánto cuesta el galón?']]);
});

it('sube la foto con la carga reanudable y la pone en el perfil', function () {
    Http::fake([
        "{$this->graph}/999000/uploads*" => Http::response(['id' => 'upload:Zm90bw==?sig=1']),
        "{$this->graph}/upload:*" => Http::response(['h' => '4::Zm90bw==']),
        "{$this->graph}/1111/whatsapp_business_profile" => Http::response(['success' => true]),
    ]);
    $file = UploadedFile::fake()->image('logo.png', 640, 640);

    $this->actingAs($this->owner)->post("{$this->api}/photo", ['photo' => $file], ['Accept' => 'application/json'])->assertOk();

    $session = profileRequests('/999000/uploads')[0];
    parse_str((string) parse_url($session->url(), PHP_URL_QUERY), $query);
    expect($query['file_type'])->toBe('image/png')->and($query['file_name'])->toBe('perfil.png')
        ->and($session->header('Authorization'))->toBe(['OAuth EAAB-token-de-prueba']);
    expect(profileRequests('/1111/whatsapp_business_profile', 'POST')[0]->data())->toBe(['messaging_product' => 'whatsapp', 'profile_picture_handle' => '4::Zm90bw==']);
    expect(DB::table('audit_logs')->where('action', 'channel.whatsapp_photo_saved')->exists())->toBeTrue();
});

it('no sube una foto que no es JPG ni PNG o es muy pequeña', function () {
    Http::fake();
    $this->actingAs($this->owner)->post("{$this->api}/photo", ['photo' => UploadedFile::fake()->createWithContent('logo.gif', 'GIF89a'.str_repeat('x', 64))], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors(['photo' => 'JPG o PNG']);
    $this->actingAs($this->owner)->post("{$this->api}/photo", ['photo' => UploadedFile::fake()->image('mini.jpg', 100, 100)], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors(['photo']);
    Http::assertNothingSent();
});

it('solo para un WhatsApp oficial conectado y para quien administra el negocio', function () {
    Http::fake();
    $zender = app(CurrentWorkspace::class)->run($this->ws, fn () => ChannelAccount::query()->create([
        'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'zender', 'display_name' => 'Zender', 'status' => 'active',
        'config' => ['api_key' => 'k'],
    ]));
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/channels/{$zender->publicId()}/whatsapp-profile")
        ->assertUnprocessable()->assertJsonValidationErrors(['account']);

    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->getJson($this->api)->assertForbidden();
    $this->actingAs($agent)->putJson($this->api, ($this->form)())->assertForbidden();
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing, true);
    $this->actingAs($marketing)->putJson($this->api, ($this->form)())->assertForbidden();
    Http::assertNothingSent();
});
