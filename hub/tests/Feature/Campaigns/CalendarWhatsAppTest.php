<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Intelligence\Insights\InsightEngine;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * El WhatsApp propio de cada fecha comercial grande en el calendario (0.85.0, M22): en qué va cada uno, prepararlo (una persona lo pide y
 * va a revisión de Meta una sola vez) y la única regla del canal: la campaña lo usa cuando está aprobado; antes, la plantilla de siempre.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-02 09:00:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Café La Montaña');
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'vertical' => 'store'])->save();
    config(['igr-messaging.meta.graph_url' => 'https://graph.test']);
    $this->meta = ['status' => 'PENDING', 'fails' => false];
    $sent = 0;
    Http::fake(['graph.test/*' => function (HttpRequest $r) use (&$sent) {
        if ($r->method() !== 'POST' || ! str_contains($r->url(), '/message_templates')) {
            return Http::response(['data' => []]);
        }

        return $this->meta['fails']
            ? Http::response(['error' => ['message' => 'Invalid parameter', 'error_user_msg' => 'Ya tienes demasiadas plantillas.', 'code' => 80008]], 400)
            : Http::response(['id' => (string) (9000 + ++$sent), 'status' => $this->meta['status'], 'category' => 'MARKETING']);
    }]);
});

function dateNumber($test, string $provider = 'meta_cloud', array $config = [], bool $default = true): ChannelAccount
{
    $config += $provider === 'meta_cloud' ? ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'token-de-prueba'] : [];

    return app(CurrentWorkspace::class)->run($test->ws, fn () => ChannelAccount::query()->create([
        'workspace_id' => $test->ws->id, 'channel' => $provider === 'smtp' ? 'email' : 'whatsapp', 'provider' => $provider, 'display_name' => 'Cuenta '.$provider,
        'status' => 'active', 'is_default' => $default, 'external_id' => (string) random_int(1000, 999999), 'config' => $config,
    ]));
}

/** La fila de esa fecha como la ve el calendario. */
function dateRow($test, string $key, int $days = 365): array
{
    $rows = $test->actingAs($test->owner)->getJson("/api/w/{$test->ws->publicId()}/calendar?days={$days}")->assertOk()->json('data');

    return (array) collect($rows)->firstWhere('key', $key);
}

function prepareDate($test, string $key)
{
    return $test->actingAs($test->owner)->postJson("/api/w/{$test->ws->publicId()}/calendar/{$key}/whatsapp");
}

function dateCampaign($test, string $key)
{
    return $test->actingAs($test->owner)->postJson("/api/w/{$test->ws->publicId()}/calendar/{$key}/campaign");
}

/** La instala y la deja en Meta con ese estado. */
function dateTemplate($test, ChannelAccount $account, string $key, string $status, ?string $reason = null): Template
{
    return app(CurrentWorkspace::class)->run($test->ws, function () use ($test, $account, $key, $status, $reason) {
        $wa = WaTemplate::query()->create(['workspace_id' => $test->ws->id, 'channel_account_id' => $account->id, 'name' => 'igr_'.substr($key, 3).'_'.random_int(1, 99999), 'language' => 'es',
            'category' => 'MARKETING', 'status' => $status, 'rejected_reason' => $reason, 'meta_template_id' => (string) random_int(1, 99999), 'components' => [['type' => 'BODY', 'text' => 'Hola {{1}}, de {{2}}.']]]);
        $template = TemplateLibrary::install($test->ws, $key, copy: true);
        $template->forceFill(['wa_template_id' => $wa->id])->save();

        return $template;
    });
}

function metaSubmissions(): int
{
    return Http::recorded(fn (HttpRequest $r) => $r->method() === 'POST' && str_contains($r->url(), '/message_templates'))->count();
}

it('sin preparar: la fecha lo dice con el texto que se enviaría, y la campaña sale con la plantilla de siempre', function () {
    dateNumber($this);
    $row = dateRow($this, 'navidad');
    expect($row['whatsapp'])->toMatchArray(['status' => 'missing', 'template_key' => 'wa_date_navidad', 'template_id' => null, 'name' => 'Navidad', 'mention_of' => 'de Navidad', 'reason' => null])
        ->and($row['whatsapp']['message']['text'])->toContain('Si todavía te faltan regalos')
        ->and($row['whatsapp']['message'])->toMatchArray(['footer' => 'Responde BAJA si no quieres recibir más mensajes.', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Quiero saber más']]])
        ->and($row['campaign'])->toMatchArray(['channel' => 'whatsapp', 'template_key' => 'wa_gal_promotion', 'template_name' => 'Promoción']);
    // Como se dice en español: «el WhatsApp del Día de la Madre», «el de la prima», «el de Halloween».
    expect(dateRow($this, 'dia_madre')['whatsapp']['mention_of'])->toBe('del Día de la Madre')
        ->and(dateRow($this, 'prima_junio')['whatsapp'])->toMatchArray(['name' => 'Prima', 'mention_of' => 'de la prima'])
        ->and(dateRow($this, 'halloween')['whatsapp']['mention_of'])->toBe('de Halloween');

    // Un negocio de servicios ve su texto, y una fecha sin plantilla propia no ofrece nada.
    $this->ws->forceFill(['vertical' => 'health'])->save();
    expect(dateRow($this, 'navidad')['whatsapp']['message']['text'])->toContain('gracias por confiar en nosotros')
        ->and(dateRow($this, 'vacaciones_fin_ano'))->toHaveKey('whatsapp', null);
    // Ver el calendario no manda nada a Meta ni instala nada.
    expect(metaSubmissions())->toBe(0)->and(DB::table('templates')->where('workspace_id', $this->ws->id)->count())->toBe(0);
});

it('prepararlo lo manda a revisión de Meta una sola vez, y repetir no duplica', function () {
    dateNumber($this);
    $first = prepareDate($this, 'navidad')->assertOk();
    expect($first->json())->toMatchArray(['key' => 'navidad', 'sent' => true])
        ->and($first->json('whatsapp'))->toMatchArray(['status' => 'review', 'template_key' => 'wa_date_navidad', 'message' => null])
        ->and($first->json('whatsapp.template_id'))->toStartWith('tpl_');
    expect(prepareDate($this, 'navidad')->assertOk()->json())->toMatchArray(['sent' => false, 'whatsapp' => $first->json('whatsapp')]);
    expect(metaSubmissions())->toBe(1)
        ->and(DB::table('templates')->where('workspace_id', $this->ws->id)->count())->toBe(1)
        ->and(DB::table('wa_templates')->where('workspace_id', $this->ws->id)->pluck('name')->all())->toBe(['igr_date_navidad'])
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'wa_template.submitted')->count())->toBe(1);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/message_templates') && $r['name'] === 'igr_date_navidad' && $r['category'] === 'MARKETING'
        && str_contains((string) json_encode($r['components'], JSON_UNESCAPED_UNICODE), 'ya se siente la Navidad'));
});

it('la campaña usa el de la fecha cuando Meta lo aprueba; mientras tanto, el de siempre', function () {
    dateNumber($this);
    prepareDate($this, 'black_friday')->assertOk();
    prepareDate($this, 'navidad')->assertOk();
    // En revisión: la campaña de Navidad se crea igual, con la genérica.
    expect(dateRow($this, 'navidad')['campaign']['template_key'])->toBe('wa_gal_promotion');
    dateCampaign($this, 'navidad')->assertCreated();
    $message = fn (string $name) => app(CurrentWorkspace::class)->run($this->ws, fn () => WaTemplate::query()->findOrFail(
        Template::query()->findOrFail(Campaign::query()->where('name', $name)->sole()->template_id)->wa_template_id));
    expect($message('Navidad 2026')->name)->toBe('igr_gal_promotion');

    // Aprobada: el calendario lo dice y la campaña de Black Friday nombra la fecha, sin mandar nada más a Meta.
    DB::table('wa_templates')->where('name', 'igr_date_black_friday')->update(['status' => 'APPROVED']);
    $before = metaSubmissions();
    $row = dateRow($this, 'black_friday');
    expect($row['whatsapp']['status'])->toBe('approved')->and($row['campaign'])->toMatchArray(['template_key' => 'wa_date_black_friday', 'template_name' => 'Black Friday']);
    dateCampaign($this, 'black_friday')->assertCreated();
    expect($message('Black Friday 2026'))->name->toBe('igr_date_black_friday')->status->toBe('APPROVED')->and(metaSubmissions())->toBe($before);
});

it('dice en palabras en qué va con cada estado de Meta, y solo la aprobada reemplaza a la de siempre', function (string $meta, ?string $code, string $status, ?string $reason) {
    $number = dateNumber($this);
    $template = dateTemplate($this, $number, 'wa_date_navidad', $meta, $code);
    $row = dateRow($this, 'navidad');
    expect($row['whatsapp'])->toMatchArray(['status' => $status, 'reason' => $reason, 'template_id' => $template->publicId(), 'message' => null])
        ->and($row['campaign']['template_key'])->toBe($status === 'approved' ? 'wa_date_navidad' : 'wa_gal_promotion');
    // Con respuesta de Meta no se manda otra: se corrige en la plantilla.
    expect(prepareDate($this, 'navidad')->assertOk()->json('sent'))->toBeFalse()->and(metaSubmissions())->toBe(0);
})->with([
    'aprobada' => ['APPROVED', null, 'approved', null],
    'en revisión' => ['PENDING', null, 'review', null],
    'en apelación' => ['IN_APPEAL', null, 'review', null],
    'rechazada' => ['REJECTED', 'ABUSIVE_CONTENT', 'rejected', 'el contenido no cumple las políticas'],
    'rechazada sin motivo' => ['REJECTED', 'NONE', 'rejected', null],
    'pausada' => ['PAUSED', null, 'paused', null],
    'desactivada' => ['DISABLED', null, 'paused', null],
    'archivada por no usarse' => ['ARCHIVED', null, 'paused', null],
]);

it('con un cambio en revisión la campaña no se queda esperando: sale con la de siempre', function () {
    $number = dateNumber($this);
    $template = dateTemplate($this, $number, 'wa_date_navidad', 'APPROVED');
    $change = dateTemplate($this, $number, 'wa_date_halloween', 'PENDING');
    app(CurrentWorkspace::class)->run($this->ws, fn () => $template->forceFill(['wa_next_template_id' => $change->wa_template_id])->save());
    $row = dateRow($this, 'navidad');
    expect($row['whatsapp']['status'])->toBe('review')->and($row['campaign']['template_key'])->toBe('wa_gal_promotion');
});

it('con varias copias de la misma cuenta la mejor, y la campaña lleva esa', function () {
    $number = dateNumber($this);
    dateTemplate($this, $number, 'wa_date_navidad', 'REJECTED', 'INVALID_FORMAT');
    $this->travel(1)->hours();
    $good = dateTemplate($this, $number, 'wa_date_navidad', 'APPROVED');
    expect(dateRow($this, 'navidad')['whatsapp'])->toMatchArray(['status' => 'approved', 'template_id' => $good->publicId()]);
    dateCampaign($this, 'navidad')->assertCreated();
    $linked = app(CurrentWorkspace::class)->run($this->ws, fn () => Template::query()->findOrFail(Campaign::query()->sole()->template_id)->wa_template_id);
    expect($linked)->toBe($good->wa_template_id)->and(metaSubmissions())->toBe(0);
});

it('la demostración no pasa por Meta: la campaña ya nombra la fecha y no hay nada que preparar', function () {
    dateNumber($this, 'demo');
    $row = dateRow($this, 'navidad');
    expect($row['whatsapp'])->toBeNull()->and($row['campaign'])->toMatchArray(['channel' => 'whatsapp', 'template_key' => 'wa_date_navidad', 'template_name' => 'Navidad']);
    dateCampaign($this, 'navidad')->assertCreated();
    $wa = app(CurrentWorkspace::class)->run($this->ws, fn () => WaTemplate::query()->sole());
    expect($wa->name)->toBe('igr_date_navidad')->and($wa->status)->toBe('APPROVED');
    prepareDate($this, 'navidad')->assertUnprocessable();
    Http::assertNothingSent();
});

it('sin un WhatsApp oficial completo no se ofrece y pedirlo dice qué falta, sin instalar nada', function (string $provider, array $config, string $says) {
    dateNumber($this, 'smtp');
    if ($provider !== '') {
        dateNumber($this, $provider, $config);
    }
    $row = dateRow($this, 'navidad');
    expect($row['whatsapp'])->toBeNull()->and($row['campaign']['template_key'])->toBe('gal_promotion');
    prepareDate($this, 'navidad')->assertUnprocessable()->assertJsonPath('errors.whatsapp.0', fn (string $m) => str_contains($m, $says));
    expect(DB::table('templates')->where('workspace_id', $this->ws->id)->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'sin WhatsApp' => ['', [], 'número oficial de WhatsApp'],
    'no oficial' => ['imagina_whats', ['api_key' => 'clave'], 'número oficial de WhatsApp'],
    'oficial a medias' => ['meta_cloud', ['waba_id' => '', 'access_token' => ''], 'vuelve a conectarlo'],
]);

it('si Meta no la acepta dice el motivo que Meta escribió para la persona, y al reintentar manda la misma', function () {
    dateNumber($this);
    $this->meta['fails'] = true;
    prepareDate($this, 'navidad')->assertUnprocessable()->assertJsonPath('errors.whatsapp.0', 'Meta no aceptó la plantilla: Ya tienes demasiadas plantillas.');
    $row = dateRow($this, 'navidad');
    expect($row['whatsapp']['status'])->toBe('missing')->and($row['whatsapp']['template_id'])->toStartWith('tpl_');
    $this->meta['fails'] = false;
    expect(prepareDate($this, 'navidad')->assertOk()->json('whatsapp'))->toMatchArray(['status' => 'review', 'template_id' => $row['whatsapp']['template_id']]);
    expect(DB::table('templates')->where('workspace_id', $this->ws->id)->count())->toBe(1);
});

it('si el negocio cambió el texto antes de enviarlo, manda el suyo', function () {
    dateNumber($this);
    app(CurrentWorkspace::class)->run($this->ws, fn () => TemplateLibrary::install($this->ws, 'wa_date_navidad')->forceFill([
        'body_text' => "Hola {{ contacto.nombre | default: 'hola' }}, llegó la Navidad a la montaña. Escríbenos y armamos tu ancheta.",
        'wa_compose' => ['footer' => 'Responde BAJA para no recibir más.', 'buttons' => []],
    ])->save());
    $row = dateRow($this, 'navidad');
    expect($row['whatsapp']['status'])->toBe('missing')->and($row['whatsapp']['message']['text'])->toContain('armamos tu ancheta')
        ->and($row['whatsapp']['message'])->toMatchArray(['footer' => 'Responde BAJA para no recibir más.', 'buttons' => []]);
    expect(prepareDate($this, 'navidad')->assertOk()->json('whatsapp.status'))->toBe('review');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/message_templates') && str_contains($json = (string) json_encode($r['components'], JSON_UNESCAPED_UNICODE), 'armamos tu ancheta')
        && str_contains($json, 'Responde BAJA para no recibir más.') && ! str_contains($json, 'Quiero saber más'));
    expect(DB::table('templates')->where('workspace_id', $this->ws->id)->count())->toBe(1);
});

it('dos fechas con la misma plantilla se preparan juntas', function () {
    dateNumber($this);
    prepareDate($this, 'prima_diciembre')->assertOk();
    expect(dateRow($this, 'prima_junio')['whatsapp']['status'])->toBe('review')
        ->and(prepareDate($this, 'prima_junio')->assertOk()->json('sent'))->toBeFalse()->and(metaSubmissions())->toBe(1);
});

it('aprobada en un número que ya no está: sirve si el nuevo es de la misma cuenta de WhatsApp y, si no, se prepara otra vez', function () {
    $old = dateNumber($this);
    $template = dateTemplate($this, $old, 'wa_date_navidad', 'APPROVED');
    app(CurrentWorkspace::class)->run($this->ws, fn () => $old->forceFill(['status' => 'disconnected', 'is_default' => false])->save());
    $new = dateNumber($this, 'meta_cloud', ['waba_id' => '2222', 'phone_number_id' => '3333', 'access_token' => 'otro-token']);
    expect(dateRow($this, 'navidad')['whatsapp']['status'])->toBe('approved');

    app(CurrentWorkspace::class)->run($this->ws, fn () => $new->forceFill(['config' => ['waba_id' => '7777', 'phone_number_id' => '3333', 'access_token' => 'otro-token']])->save());
    $row = dateRow($this, 'navidad');
    expect($row['whatsapp'])->toMatchArray(['status' => 'missing', 'template_id' => $template->publicId()])->and($row['campaign']['template_key'])->toBe('wa_gal_promotion');
    expect(prepareDate($this, 'navidad')->assertOk()->json())->toMatchArray(['sent' => true])->and(dateRow($this, 'navidad')['whatsapp']['status'])->toBe('review');
    DB::table('wa_templates')->where('channel_account_id', $new->id)->update(['status' => 'APPROVED']);
    expect(dateRow($this, 'navidad'))->campaign->template_key->toBe('wa_date_navidad')->whatsapp->status->toBe('approved');
});

it('una fecha que no es del negocio, sin plantilla propia o que no existe no se prepara; un lector no puede', function () {
    dateNumber($this);
    prepareDate($this, 'hot_sale')->assertUnprocessable()->assertJsonValidationErrors('moment');
    prepareDate($this, 'no_existe')->assertNotFound();
    $this->ws->forceFill(['vertical' => 'health'])->save();
    prepareDate($this, 'vacaciones_fin_ano')->assertUnprocessable()->assertJsonValidationErrors('moment');
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->postJson("/api/w/{$this->ws->publicId()}/calendar/navidad/whatsapp")->assertForbidden();
    expect(metaSubmissions())->toBe(0)->and(DB::table('templates')->where('workspace_id', $this->ws->id)->count())->toBe(0);
});

it('el calendario lee en qué va cada fecha con las mismas consultas, tenga una o todas preparadas', function () {
    $number = dateNumber($this);
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        dateRow($this, 'navidad');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    dateTemplate($this, $number, 'wa_date_navidad', 'APPROVED');
    $count(); // la primera petición calienta la sesión
    $one = $count();
    foreach (['ano_nuevo', 'san_valentin', 'dia_madre', 'dia_padre', 'amor_amistad', 'halloween', 'black_friday', 'cyberlunes', 'prima'] as $date) {
        dateTemplate($this, $number, 'wa_date_'.$date, 'PENDING');
    }
    expect($count())->toBe($one);
});

it('la recomendación de la fecha sugiere preparar su WhatsApp con tiempo solo si falta', function () {
    $number = dateNumber($this);
    $this->travelTo($now = CarbonImmutable::parse('2026-11-05 03:00:00', 'America/Bogota'));
    $notes = function (string $moment) use ($now): array {
        app(InsightEngine::class)->run($this->ws, $now, only: ['commercial_moment']);

        return app(CurrentWorkspace::class)->run($this->ws, fn () => Insight::query()->where('fingerprint', "commercial_moment:{$moment}:2026")->sole())->impact_assumptions['notes'];
    };
    $ready = 'Sugerimos enviarla el 17 de noviembre. La campaña queda en borrador: revísala, ajusta el texto y apruébala.';
    expect($notes('black_friday'))->toBe([$ready, 'Prepara antes su WhatsApp en el calendario para que nombre el Black Friday: Meta lo revisa una sola vez y te sirve todos los años.']);
    dateTemplate($this, $number, 'wa_date_black_friday', 'PENDING');
    expect($notes('black_friday'))->toBe([$ready]);
});
