<?php

use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Messaging\Email\Reception\Reception;
use App\Domain\Platform\Legal\Models\PlatformDeletionRequest;
use App\Domain\Platform\Legal\Support\LegalPages;
use App\Domain\Platform\Legal\Support\MetaSignedRequest;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Connections\Support\ConnectionFixtures;

/*
 * Páginas legales de la plataforma (0.42.0, docs/guias-conexiones.md §5): la política de privacidad, los términos y la
 * página de borrado con la marca, y la devolución de llamada de borrado de Meta (`signed_request` firmado con el secreto
 * de la app), que desconecta y borra las conexiones hechas con esa cuenta de Facebook en todos los espacios de trabajo.
 */

uses(ConnectionFixtures::class);

beforeEach(function () {
    $this->setUpConnections();
    config([
        'igr.legal.company_name' => 'Imagina La Web S.A.S.',
        'igr.legal.contact_email' => 'privacidad@imagina.test',
        'igr.legal.address' => 'Cra 23 #65-10, Manizales',
        'igr.legal.country' => 'CO',
        'igr.legal.effective_date' => '2027-01-15',
    ]);
    Http::preventStrayRequests();
});

/** Una conexión de Meta hecha con la cuenta de Facebook `$fbUser` en el espacio de trabajo dado. */
function legalMetaConnection($ws, string $fbUser, string $provider = 'meta'): OAuthConnection
{
    return app(CurrentWorkspace::class)->run($ws, fn () => OAuthConnection::query()->create([
        'workspace_id' => $ws->id, 'provider' => $provider, 'subject' => '', 'status' => 'active', 'external_id' => $fbUser,
        'account_name' => 'Ana Gómez', 'credentials' => ['access_token' => 'EAA-token-de-ana'], 'scopes' => ['ads_management'],
        'assets' => ['ad_accounts' => [['id' => 'act_1']]], 'expires_at' => now()->addDays(50),
    ]));
}

it('publica la política de privacidad con la empresa, la ley del país y el uso limitado de los datos de Google', function () {
    $html = $this->get('/legal/privacidad')->assertOk()->assertHeader('content-type', 'text/html; charset=UTF-8')->getContent();

    expect($html)->toContain('Imagina La Web S.A.S.', 'privacidad@imagina.test', 'Cra 23 #65-10, Manizales', 'Ley 1581',
        'Superintendencia de Industria y Comercio', 'api-services-user-data-policy', 'Uso Limitado', 'Anthropic', '15 de enero de 2027')
        ->and($html)->toContain('href="https://growth.test/legal/terminos"', 'href="https://growth.test/legal/borrado-de-datos"')
        // Cada servicio de Google que se usa, con para qué (0.90.0): Google lo compara con los permisos que pide la app.
        ->toContain('Google Sheets (las hojas que creas o eliges aquí, y ninguna otra)', 'llenar las hojas de Google que elijas');
});

it('nombra al proveedor de los servidores de la configuración, dice dónde están y cuándo se actualizó la política', function () {
    $html = $this->get('/legal/privacidad')->assertOk()->getContent();

    expect($html)->toContain(
        'netcup: los servidores y las copias de seguridad (Alemania).',
        'Amazon Web Services: el envío de correos (Amazon SES).',
        'Cloudflare: la seguridad y la entrega del panel.',
        'Nuestros servidores y las copias de seguridad están en la Unión Europea (Alemania).',
        'Algunos de nuestros proveedores están en los Estados Unidos',
        'Vigente desde el 15 de enero de 2027.',
        'Última actualización: 24 de diciembre de 2026.',
    )->and(LegalPages::hosting())->toBe(['provider' => 'netcup', 'country' => 'Alemania', 'where' => 'la Unión Europea (Alemania)']);
    foreach (['/legal/privacidad', '/legal/terminos', '/legal/borrado-de-datos'] as $page) {
        expect($this->get($page)->assertOk()->getContent())->not->toContain('Hetzner');
    }

    // Migrar de proveedor es cambiar un solo valor (config/igr.php, el .env o Plataforma → Ajustes → Páginas legales).
    config(['igr.legal.hosting_provider' => 'OVHcloud', 'igr.legal.hosting_country' => 'Canadá']);
    expect($this->get('/legal/privacidad')->assertOk()->getContent())
        ->toContain('OVHcloud: los servidores y las copias de seguridad (Canadá).', 'Nuestros servidores y las copias de seguridad están en Canadá.')
        ->not->toContain('netcup')
        ->not->toContain('Unión Europea (');

    config(['igr.legal.hosting_country' => 'República  Checa']);
    expect(LegalPages::hosting()['where'])->toBe('la Unión Europea (República  Checa)');

    // La guía de la política de los negocios recibe el mismo proveedor en el espacio de trabajo de /api/me.
    expect($this->actingAs($this->owner->fresh())->getJson('/api/me')->assertOk()->json('workspaces.0.hosting'))
        ->toBe(['provider' => 'OVHcloud', 'country' => 'República  Checa', 'where' => 'la Unión Europea (República  Checa)']);
});

it('cambia la ley, los plazos y la autoridad según el país de la empresa', function () {
    config(['igr.legal.country' => 'MX']);
    expect($this->get('/legal/privacidad')->assertOk()->getContent())->toContain('ARCO')->not->toContain('Ley 1581');

    config(['igr.legal.country' => 'VE']);
    expect($this->get('/legal/privacidad')->assertOk()->getContent())->toContain('habeas data');
});

it('publica los términos y la página de borrado de datos', function () {
    expect($this->get('/legal/terminos')->assertOk()->getContent())->toContain('Imagina La Web S.A.S.', 'Colombia', 'privacidad@imagina.test');

    expect($this->get('/legal/borrado-de-datos')->assertOk()->getContent())
        ->toContain('Integraciones comerciales', 'mailto:privacidad@imagina.test', 'Código de confirmación');
});

it('cuando la plataforma recibe los correos de los negocios, la política dice qué llega, por dónde pasa y cuánto se guarda (0.96.0)', function () {
    $policy = fn (): string => $this->get('/legal/privacidad')->assertOk()->getContent();
    // Todavía no recibe: ni se menciona.
    config(['igr-messaging.inbound_mail.domain' => 'entra.growth.test', 'igr-messaging.inbound_mail.ready_for' => null]);
    expect($policy())->not->toContain('nos reenvía')->toContain('Amazon Web Services: el envío de correos (Amazon SES).');

    config(['igr-messaging.inbound_mail.ready_for' => Reception::mark()]);
    expect($policy())->toContain('Si un negocio nos reenvía su correo', 'No entramos a su buzón', 'Los correos que nos reenvía un negocio y no abren una conversación',
        '30 días', 'Amazon Web Services: el envío de correos y la recepción de los que nos reenvían los negocios (Amazon SES).');

    // Con otro servicio, Amazon no los recibe: no se dice.
    config(['igr-messaging.inbound_mail.via' => 'door']);
    config(['igr-messaging.inbound_mail.ready_for' => Reception::mark()]);
    expect($policy())->toContain('Si un negocio nos reenvía su correo', 'Amazon Web Services: el envío de correos (Amazon SES).');
});

it('sin correo de contacto las páginas siguen publicadas y la sección dice que falta', function () {
    config(['igr.legal.contact_email' => null, 'igr-plans.invoices.platform_email' => null, 'mail.from.address' => 'hola@example.com']);

    expect(LegalPages::ready())->toBeFalse()->and(LegalPages::contactEmail())->toBeNull();
    $this->get('/legal/privacidad')->assertOk();
    $this->get('/legal/borrado-de-datos')->assertOk()->assertDontSee('mailto:', false);

    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $legal = collect($this->actingAs($admin)->getJson('/api/platform/settings')->assertOk()->json('sections'))->firstWhere('key', 'legal');
    expect($legal['info'])->toMatchArray(['configured' => false, 'email' => null]);
});

it('la devolución de llamada de Meta borra las conexiones de esa cuenta de Facebook en todos los espacios de trabajo', function () {
    $other = $this->userWith2fa(['email' => 'otro@ferreteria.co']);
    $wsB = $this->workspaceFor($other, 'Ferretería B');
    $ads = legalMetaConnection($this->ws, '10203040');
    $wa = legalMetaConnection($wsB, '10203040', 'meta_whatsapp');
    $someoneElse = legalMetaConnection($wsB, '99999999');

    $res = $this->post('/legal/meta/borrado', ['signed_request' => MetaSignedRequest::make('10203040', 'meta-secret')])->assertOk();

    $code = $res->json('confirmation_code');
    expect($code)->toMatch('/^[2-9A-HJ-NP-Z]{4}-[2-9A-HJ-NP-Z]{4}-[2-9A-HJ-NP-Z]{4}$/')
        ->and($res->json('url'))->toBe('https://growth.test/legal/borrado-de-datos?codigo='.$code);

    foreach ([$ads, $wa] as $connection) {
        $fresh = OAuthConnection::withoutWorkspaceScope()->find($connection->id);
        expect($fresh->status)->toBe(OAuthConnection::REVOKED)
            ->and($fresh->external_id)->toBeNull()
            ->and($fresh->account_name)->toBeNull()
            ->and($fresh->scopes)->toBeNull()
            ->and($fresh->assets)->toBeNull()
            ->and($fresh->secret('access_token'))->toBeNull()
            ->and($fresh->revoked_at)->not->toBeNull();
    }
    $untouched = OAuthConnection::withoutWorkspaceScope()->find($someoneElse->id);
    expect($untouched->status)->toBe('active')->and($untouched->external_id)->toBe('99999999');

    $request = PlatformDeletionRequest::query()->where('confirmation_code', $code)->sole();
    expect($request->status)->toBe(PlatformDeletionRequest::COMPLETED)
        ->and($request->connections)->toBe(2)
        ->and($request->subject_hash)->not->toContain('10203040')
        ->and(DB::table('platform_deletion_requests')->where('subject_hash', 'like', '%10203040%')->exists())->toBeFalse()
        ->and(DB::table('audit_logs')->where('action', 'connection.meta_data_deleted')->pluck('workspace_id')->sort()->values()->all())
        ->toBe(collect([$this->ws->id, $wsB->id])->sort()->values()->all());

    // La página dice que ya se cumplió.
    $this->get('/legal/borrado-de-datos?codigo='.strtolower($code))->assertOk()->assertSee('Listo: borramos tus datos.');
});

it('un pedido repetido en el mismo día devuelve el mismo código sin crear otro', function () {
    $signed = MetaSignedRequest::make('555', 'meta-secret');
    $first = $this->post('/legal/meta/borrado', ['signed_request' => $signed])->assertOk()->json('confirmation_code');
    $again = $this->post('/legal/meta/borrado', ['signed_request' => $signed])->assertOk()->json('confirmation_code');

    expect($again)->toBe($first)->and(PlatformDeletionRequest::query()->count())->toBe(1);

    // Otro día, un pedido nuevo de Meta crea otro código; el de ayer, repetido, ya venció (0.67.0, auditoría C13).
    $this->travel(25)->hours();
    $this->post('/legal/meta/borrado', ['signed_request' => $signed])->assertStatus(400);
    expect($this->post('/legal/meta/borrado', ['signed_request' => MetaSignedRequest::make('555', 'meta-secret')])->assertOk()->json('confirmation_code'))->not->toBe($first);
});

it('un signed_request de Meta vence: sin hora, del futuro o de hace más de un día no sirve (C13)', function () {
    legalMetaConnection($this->ws, '10203040');
    expect(MetaSignedRequest::userId(MetaSignedRequest::make('10203040', 'meta-secret', now()->subDays(2)->timestamp), 'meta-secret'))->toBeNull()
        ->and(MetaSignedRequest::userId(MetaSignedRequest::make('10203040', 'meta-secret', now()->addHour()->timestamp), 'meta-secret'))->toBeNull()
        ->and(MetaSignedRequest::userId(MetaSignedRequest::make('10203040', 'meta-secret', now()->subHours(23)->timestamp), 'meta-secret'))->toBe('10203040');

    $payload = rtrim(strtr(base64_encode((string) json_encode(['algorithm' => 'HMAC-SHA256', 'user_id' => '10203040'])), '+/', '-_'), '=');
    $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, 'meta-secret', true)), '+/', '-_'), '=');
    $this->post('/legal/meta/borrado', ['signed_request' => "{$sig}.{$payload}"])->assertStatus(400);
    $this->post('/legal/meta/borrado', ['signed_request' => MetaSignedRequest::make('10203040', 'meta-secret', now()->subMonths(3)->timestamp)])->assertStatus(400);

    expect(PlatformDeletionRequest::query()->count())->toBe(0)
        ->and(OAuthConnection::withoutWorkspaceScope()->where('status', 'active')->count())->toBe(1);
});

it('rechaza una solicitud sin firma, con otra firma, con otro algoritmo o sin el secreto de la app', function () {
    legalMetaConnection($this->ws, '10203040');

    $this->post('/legal/meta/borrado', [])->assertStatus(400);
    $this->post('/legal/meta/borrado', ['signed_request' => MetaSignedRequest::make('10203040', 'otro-secreto')])->assertStatus(400);
    $this->post('/legal/meta/borrado', ['signed_request' => 'basura.sin-firma'])->assertStatus(400);

    $payload = rtrim(strtr(base64_encode((string) json_encode(['algorithm' => 'HMAC-SHA1', 'user_id' => '10203040'])), '+/', '-_'), '=');
    $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, 'meta-secret', true)), '+/', '-_'), '=');
    $this->post('/legal/meta/borrado', ['signed_request' => "{$sig}.{$payload}"])->assertStatus(400);

    config(['igr-connections.meta.app_secret' => null]);
    $this->post('/legal/meta/borrado', ['signed_request' => MetaSignedRequest::make('10203040', 'meta-secret')])->assertStatus(400);

    expect(PlatformDeletionRequest::query()->count())->toBe(0)
        ->and(OAuthConnection::withoutWorkspaceScope()->where('status', 'active')->count())->toBe(1);
});

it('la página de borrado dice cuándo un código no existe o todavía está en curso', function () {
    $this->get('/legal/borrado-de-datos?codigo=AAAA-BBBB-CCCC')->assertOk()->assertSee('No encontramos un pedido con el código AAAA-BBBB-CCCC.');
    // Un código con caracteres que no son del formato no se busca y se muestra escapado.
    $this->get('/legal/borrado-de-datos?codigo=%3Cscript%3E')->assertOk()->assertDontSee('<SCRIPT>', false)->assertSee('&lt;SCRIPT&gt;', false);

    PlatformDeletionRequest::query()->create([
        'provider' => 'meta', 'subject_hash' => str_repeat('a', 64), 'confirmation_code' => 'WXYZ-2345-6789', 'status' => PlatformDeletionRequest::RECEIVED,
    ]);
    $this->get('/legal/borrado-de-datos?codigo=wxyz-2345-6789')->assertOk()->assertSee('Recibimos tu pedido y lo estamos cumpliendo.')->assertSee('30 días');
});

it('las guías de Meta y Google traen las direcciones de las páginas legales y respetan las propias', function () {
    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $sections = collect($this->actingAs($admin)->getJson('/api/platform/settings')->assertOk()->json('sections'));

    expect($sections->firstWhere('key', 'meta')['info']['guide'])->toMatchArray([
        'privacy_url' => 'https://growth.test/legal/privacidad',
        'terms_url' => 'https://growth.test/legal/terminos',
        'deletion_url' => 'https://growth.test/legal/borrado-de-datos',
        'deletion_callback_url' => 'https://growth.test/legal/meta/borrado',
    ])
        ->and($sections->firstWhere('key', 'google')['info']['guide'])->toMatchArray([
            'privacy_url' => 'https://growth.test/legal/privacidad',
            'terms_url' => 'https://growth.test/legal/terminos',
        ])
        ->and($sections->firstWhere('key', 'legal')['info'])->toMatchArray([
            'configured' => true, 'email' => 'privacidad@imagina.test', 'deletion_callback_url' => 'https://growth.test/legal/meta/borrado',
        ]);

    config(['igr.legal.privacy_url' => 'https://imagina.test/privacidad', 'igr.legal.terms_url' => 'http://inseguro.test/terminos']);
    expect(LegalPages::urls())->toMatchArray([
        'privacy_url' => 'https://imagina.test/privacidad',
        'terms_url' => 'https://growth.test/legal/terminos',
    ]);
});

it('la sección «Páginas legales» guarda los datos de la empresa y valida la fecha y las direcciones', function () {
    $admin = $this->userWith2fa(['is_platform_admin' => true]);

    $this->actingAs($admin)->putJson('/api/platform/settings/legal', ['values' => ['effective_date' => '15/01/2027']])
        ->assertUnprocessable();
    $this->actingAs($admin)->putJson('/api/platform/settings/legal', ['values' => ['privacy_url' => 'http://inseguro.test/p']])
        ->assertUnprocessable();
    $this->actingAs($admin)->putJson('/api/platform/settings/legal', ['values' => ['country' => 'AR']])->assertUnprocessable();

    $this->actingAs($admin)->putJson('/api/platform/settings/legal', ['values' => ['hosting_provider' => str_repeat('a', 81)]])
        ->assertUnprocessable();

    $this->actingAs($admin)->putJson('/api/platform/settings/legal', ['values' => [
        'company_name' => 'Growth Labs S.A.S.', 'contact_email' => 'datos@growthlabs.test', 'country' => 'MX', 'effective_date' => '2027-02-01',
        'hosting_provider' => 'OVHcloud', 'hosting_country' => 'Francia',
    ]])->assertOk();

    expect(config('igr.legal.company_name'))->toBe('Growth Labs S.A.S.')
        ->and(LegalPages::contactEmail())->toBe('datos@growthlabs.test');
    expect($this->get('/legal/privacidad')->assertOk()->getContent())->toContain('Growth Labs S.A.S.', 'datos@growthlabs.test', 'ARCO',
        'OVHcloud: los servidores y las copias de seguridad (Francia).', 'están en la Unión Europea (Francia).');
});

it('dice qué recibe Claude o ChatGPT cuando una persona lo conecta con su negocio', function () {
    // Los directorios de los dos rechazan un conector cuyos datos no estén en la política (0.90.0, docs/guia-directorios.md).
    expect($this->get('/legal/privacidad')->assertOk()->getContent())
        ->toContain('Si conectas Claude, ChatGPT u otro asistente con tu negocio', 'tus leads con sus notas y sus tareas', 'Los correos y los teléfonos van tapados');
});

it('el texto con el que OpenAI comprueba el dominio se pega en Ajustes, sin tocar el servidor', function () {
    $this->get('/.well-known/openai-apps-challenge')->assertNotFound();
    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $this->actingAs($admin)->putJson('/api/platform/settings/legal', ['values' => ['openai_challenge' => 'openai-verif-123']])->assertOk();
    expect($this->get('/.well-known/openai-apps-challenge')->assertOk()->getContent())->toBe('openai-verif-123');

    $this->actingAs($admin)->putJson('/api/platform/settings/legal', ['values' => ['openai_challenge' => str_repeat('a', 501)]])->assertUnprocessable();
});

it('nadie más que un administrador de la plataforma cambia la sección legal', function () {
    $this->actingAs($this->owner)->putJson('/api/platform/settings/legal', ['values' => ['company_name' => 'Otra']])->assertForbidden();
});
