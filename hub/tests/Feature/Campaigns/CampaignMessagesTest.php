<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Campaigns\CampaignFixtures;

/*
 * El mensaje de cada campaña es suyo (0.62.0, modulos.md M08 y M10): se empieza en blanco, de una plantilla o de un
 * diseño de la galería; nunca llena Plantillas; «Guardar como plantilla» hace la copia reutilizable.
 */

uses(CampaignFixtures::class);

beforeEach(function () {
    $this->campaignWorkspace();
    $this->tpl = "/api/w/{$this->ws->publicId()}/templates";
});

function newCampaign($test, string $channel = 'email', string $name = 'Black Friday VIP'): string
{
    return $test->actingAs($test->owner)->postJson($test->api(), ['name' => $name, 'channel' => $channel])->assertCreated()->json('id');
}

function startMessage($test, string $campaign, array $body): array
{
    return $test->actingAs($test->owner)->postJson($test->api("/$campaign/message"), $body + ['variant' => 'A'])->assertCreated()->json();
}

it('en blanco: el mensaje es de la campaña y no sale en Plantillas ni en el asistente', function () {
    $id = newCampaign($this);
    $res = startMessage($this, $id, ['from' => 'blank']);

    expect($res['message'])->toMatchArray(['channel' => 'email', 'name' => 'Black Friday VIP', 'campaign_id' => $id, 'library_key' => null, 'status' => 'draft'])
        ->and($res['campaign']['template_id'])->toBe($res['message']['id'])
        ->and($res['campaign']['messages'])->toHaveCount(1)
        ->and($res['campaign']['messages'][0])->toMatchArray(['variant' => 'A', 'id' => $res['message']['id'], 'owned' => true, 'name' => 'Black Friday VIP', 'channel' => 'email']);
    expect($this->actingAs($this->owner)->getJson($this->tpl)->json('data'))->toBe([])
        ->and($this->actingAs($this->owner)->getJson($this->api('/options'))->json('templates'))->toBe([])
        ->and(DB::table('audit_logs')->where('action', 'campaign.message_started')->exists())->toBeTrue();

    // Se edita como cualquier plantilla, pero no se archiva por su lado: se va con la campaña.
    $this->actingAs($this->owner)->patchJson("{$this->tpl}/{$res['message']['id']}", ['subject' => 'Solo hoy'])->assertOk();
    $this->actingAs($this->owner)->deleteJson("{$this->tpl}/{$res['message']['id']}")->assertUnprocessable()->assertJsonValidationErrors('template');

    // Un WhatsApp en blanco nace con el pie de la baja.
    $wa = startMessage($this, newCampaign($this, 'whatsapp', 'Regreso'), ['from' => 'blank']);
    expect($wa['message']['wa_compose']['footer'])->toBe('Responde BAJA si no quieres recibir más mensajes.')->and($wa['message']['category'])->toBe('marketing');
});

it('de una plantilla: copia propia; editarla no cambia la de Plantillas y reemplazarla borra la anterior', function () {
    $id = newCampaign($this);
    $source = $this->template('email', 'Boletín de marzo');
    DB::table('templates')->where('id', substr($source, 4))->update(['subject' => 'Lo nuevo', 'body_html' => '<p>Hola</p>']);
    $first = startMessage($this, $id, ['from' => 'template', 'template_id' => $source]);

    expect($first['message']['id'])->not->toBe($source)
        ->and($first['message'])->toMatchArray(['subject' => 'Lo nuevo', 'body_html' => '<p>Hola</p>', 'name' => 'Black Friday VIP', 'status' => 'draft']);
    $this->actingAs($this->owner)->patchJson("{$this->tpl}/{$first['message']['id']}", ['subject' => 'Cambiado'])->assertOk();
    expect(DB::table('templates')->where('id', substr($source, 4))->value('subject'))->toBe('Lo nuevo');

    // Otro diseño para la misma versión: el mensaje anterior se borra; la plantilla de Plantillas queda.
    $second = startMessage($this, $id, ['from' => 'design', 'key' => 'gal_promotion']);
    expect($second['message'])->toMatchArray(['library_key' => null, 'campaign_id' => $id, 'name' => 'Black Friday VIP'])
        ->and($second['message']['subject'])->not->toBe('')
        ->and(DB::table('templates')->where('id', substr($first['message']['id'], 4))->exists())->toBeFalse()
        ->and(DB::table('templates')->where('id', substr($source, 4))->exists())->toBeTrue();
    // La plantilla de Plantillas sigue en la lista; el mensaje no.
    expect(collect($this->actingAs($this->owner)->getJson($this->tpl)->json('data'))->pluck('id')->all())->toBe([$source]);
});

it('valida el origen, la versión y que la campaña se pueda editar', function () {
    $id = newCampaign($this);
    $this->actingAs($this->owner)->postJson($this->api("/$id/message"), ['variant' => 'A', 'from' => 'template', 'template_id' => $this->template('whatsapp')])->assertUnprocessable()->assertJsonValidationErrors('template_id');
    $this->actingAs($this->owner)->postJson($this->api("/$id/message"), ['variant' => 'A', 'from' => 'design', 'key' => 'wa_gal_promotion'])->assertUnprocessable()->assertJsonValidationErrors('key');
    $this->actingAs($this->owner)->postJson($this->api("/$id/message"), ['variant' => 'A', 'from' => 'design', 'key' => 'no_existe'])->assertUnprocessable()->assertJsonValidationErrors('key');
    $this->actingAs($this->owner)->postJson($this->api("/$id/message"), ['variant' => 'A', 'from' => 'otro'])->assertUnprocessable()->assertJsonValidationErrors('from');
    // B antes de que A tenga mensaje, o C saltándose B: no.
    $this->actingAs($this->owner)->postJson($this->api("/$id/message"), ['variant' => 'B', 'from' => 'blank'])->assertUnprocessable()->assertJsonValidationErrors('variant');
    startMessage($this, $id, ['from' => 'blank']);
    $this->actingAs($this->owner)->postJson($this->api("/$id/message"), ['variant' => 'C', 'from' => 'blank'])->assertUnprocessable()->assertJsonValidationErrors('variant');

    // El mensaje de otra campaña no se puede usar ni copiar.
    $other = newCampaign($this, 'email', 'Otra');
    $foreign = startMessage($this, $other, ['from' => 'blank'])['message']['id'];
    $this->actingAs($this->owner)->postJson($this->api("/$id/message"), ['variant' => 'A', 'from' => 'template', 'template_id' => $foreign])->assertUnprocessable()->assertJsonValidationErrors('template_id');
    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['template_id' => $foreign])->assertUnprocessable()->assertJsonValidationErrors('template_id');

    // Ya empezó: no se toca.
    DB::table('campaigns')->where('id', $this->inWs(fn () => Campaign::findByPublicId($id))->id)->update(['status' => Campaign::SENDING, 'started_at' => now()]);
    $this->actingAs($this->owner)->postJson($this->api("/$id/message"), ['variant' => 'A', 'from' => 'blank'])->assertUnprocessable()->assertJsonValidationErrors('status');

    // Quien solo ve no crea mensajes.
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->postJson($this->api("/$other/message"), ['variant' => 'A', 'from' => 'blank'])->assertForbidden();
});

it('el mensaje se cambia mientras la campaña no haya empezado a salir, y si ya estaba aprobada vuelve a borrador', function () {
    $id = newCampaign($this);
    $message = startMessage($this, $id, ['from' => 'blank'])['message']['id'];
    $edit = fn (string $subject) => $this->actingAs($this->owner)->patchJson("{$this->tpl}/$message", ['subject' => $subject]);
    $set = fn (array $values) => DB::table('campaigns')->where('id', substr($id, 4))->update($values);
    $campaign = fn (string $column) => DB::table('campaigns')->where('id', substr($id, 4))->value($column);
    $reviewed = ['compliance_check' => json_encode(['will_send' => 10]), 'cost_estimate' => json_encode(['total' => 1])];

    // En borrador se guarda, y la revisión que se había hecho con el texto anterior ya no vale.
    $set($reviewed);
    $edit('Solo hoy')->assertOk();
    expect($campaign('compliance_check'))->toBeNull()->and($campaign('cost_estimate'))->toBeNull();

    // Aprobada y sin empezar: guardar lo mismo no la toca; cambiar el texto la devuelve a borrador, como cambiar la campaña.
    $set(['status' => Campaign::SCHEDULED, ...$reviewed]);
    $edit('Solo hoy')->assertOk();
    expect($campaign('status'))->toBe(Campaign::SCHEDULED)->and($campaign('compliance_check'))->not->toBeNull();
    foreach ([Campaign::SCHEDULED, Campaign::PREPARING, Campaign::AWAITING_META] as $status) {
        $set(['status' => $status]);
        $edit("Con la campaña en $status")->assertOk();
        expect($campaign('status'))->toBe(Campaign::DRAFT);
    }

    // Ya salió para alguien (enviando, en pausa a mitad de camino o terminada): el resto recibiría otro mensaje.
    foreach ([Campaign::SENDING, Campaign::PAUSED, Campaign::SENT, Campaign::CANCELLED] as $status) {
        $set(['status' => $status, 'started_at' => now()]);
        expect($edit('Tarde')->assertUnprocessable()->json('errors.template.0'))->toBe('La campaña ya empezó a enviarse: su mensaje no se puede cambiar. Para usar otro texto, duplícala.');
    }
    $set(['status' => Campaign::CANCELLED, 'started_at' => null]);
    expect($edit('Tarde')->assertUnprocessable()->json('errors.template.0'))->toBe('La campaña está en pausa o cancelada: su mensaje no se puede cambiar. Para usar otro texto, duplícala.')
        ->and(DB::table('templates')->where('id', substr($message, 4))->value('subject'))->toBe('Con la campaña en awaiting_meta');
});

it('prueba A/B: la versión B nace como copia de A, y quitarla borra su mensaje', function () {
    $id = newCampaign($this);
    $a = startMessage($this, $id, ['from' => 'design', 'key' => 'gal_promotion'])['message'];
    $b = startMessage($this, $id, ['variant' => 'B', 'from' => 'template', 'template_id' => $a['id']]);

    expect($b['campaign']['is_ab'])->toBeTrue()
        ->and($b['campaign']['variants'])->toBe([['key' => 'A', 'template_id' => $a['id'], 'weight' => 1], ['key' => 'B', 'template_id' => $b['message']['id'], 'weight' => 1]])
        ->and($b['message']['name'])->toBe('Black Friday VIP · B')
        ->and($b['message']['subject'])->toBe($a['subject']);

    // Cambiar el nombre de la campaña cambia el de sus mensajes.
    $renamed = $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['name' => 'Cyber Lunes'])->assertOk();
    expect(collect($renamed->json('messages'))->pluck('name')->all())->toBe(['Cyber Lunes', 'Cyber Lunes · B']);

    // Sin la B: vuelve a una sola versión y el mensaje de B se borra.
    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['variants' => [['key' => 'A', 'template_id' => $a['id']]]])->assertOk()
        ->assertJsonPath('is_ab', false)->assertJsonPath('template_id', $a['id']);
    expect(DB::table('templates')->where('id', substr($b['message']['id'], 4))->exists())->toBeFalse()
        ->and(DB::table('templates')->where('id', substr($a['id'], 4))->exists())->toBeTrue();

    // Quitar la A y dejar la B: la que queda sola se llama como la campaña. Cada mensaje dice si muestra el cupón.
    $c = startMessage($this, $id, ['variant' => 'B', 'from' => 'blank'])['message'];
    $this->actingAs($this->owner)->patchJson("{$this->tpl}/{$c['id']}", ['subject' => 'Tu código {{ cupon.codigo }}'])->assertOk();
    $both = $this->actingAs($this->owner)->getJson($this->api("/$id"))->json('messages');
    expect(collect($both)->pluck('shows_coupon', 'variant')->all())->toBe(['A' => false, 'B' => true]);
    $left = $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['variants' => [['key' => 'B', 'template_id' => $c['id']]], 'ab_config' => null])->assertOk();
    expect($left->json('template_id'))->toBe($c['id'])
        ->and($left->json('messages.0'))->toMatchArray(['variant' => 'A', 'id' => $c['id'], 'name' => 'Cyber Lunes', 'shows_coupon' => true])
        ->and(DB::table('templates')->where('id', substr($a['id'], 4))->exists())->toBeFalse();
});

it('una plantilla de Plantillas enviada por PATCH se copia sola, y cambiar de canal quita los mensajes', function () {
    $id = newCampaign($this, 'whatsapp');
    $library = $this->template('whatsapp', 'Promo aprobada');
    $res = $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['template_id' => $library])->assertOk();
    $own = $res->json('template_id');
    $row = DB::table('templates')->where('id', substr($own, 4))->first();
    // La copia comparte la aprobada de Meta: no pide otra aprobación.
    expect($own)->not->toBe($library)->and($row->campaign_id)->not->toBeNull()
        ->and($row->wa_template_id)->toBe(DB::table('templates')->where('id', substr($library, 4))->value('wa_template_id'))
        ->and($res->json('messages.0.owned'))->toBeTrue();
    // Mandar el mismo mensaje propio no hace otra copia.
    expect($this->actingAs($this->owner)->patchJson($this->api("/$id"), ['template_id' => $own])->assertOk()->json('template_id'))->toBe($own);

    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['channel' => 'email'])->assertOk()
        ->assertJsonPath('template_id', null)->assertJsonPath('messages', []);
    expect(DB::table('templates')->where('id', substr($own, 4))->exists())->toBeFalse()
        ->and(DB::table('templates')->where('id', substr($library, 4))->exists())->toBeTrue();
});

it('una campaña de antes que usa una plantilla de Plantillas la muestra como no propia', function () {
    $id = newCampaign($this);
    $library = $this->template('email', 'Boletín');
    $model = $this->inWs(fn () => Campaign::findByPublicId($id));
    DB::table('campaigns')->where('id', $model->id)->update(['template_id' => substr($library, 4)]);
    $show = $this->actingAs($this->owner)->getJson($this->api("/$id"))->assertOk();
    expect($show->json('messages.0'))->toMatchArray(['variant' => 'A', 'id' => $library, 'owned' => false, 'name' => 'Boletín']);

    // «Editar una copia para esta campaña».
    $copy = startMessage($this, $id, ['from' => 'template', 'template_id' => $library]);
    expect($copy['campaign']['messages'][0]['owned'])->toBeTrue()->and(DB::table('templates')->where('id', substr($library, 4))->exists())->toBeTrue();
});

it('un diseño de WhatsApp usa la aprobada que ya tiene el negocio o deja el texto para enviarlo a Meta', function () {
    $id = newCampaign($this, 'whatsapp');
    $fresh = startMessage($this, $id, ['from' => 'design', 'key' => 'wa_gal_promotion'])['message'];
    expect($fresh)->toMatchArray(['status' => 'draft', 'wa_template_id' => null, 'library_key' => null])
        ->and($fresh['body_text'])->not->toBe('')
        ->and($fresh['wa_compose']['footer'])->toBe('Responde BAJA si no quieres recibir más mensajes.')
        ->and($fresh['wa_compose']['buttons'][0])->toMatchArray(['type' => 'QUICK_REPLY', 'text' => 'Quiero saber más']);

    // Con la de la galería ya instalada y aprobada, la copia queda enlazada a esa aprobación.
    $installed = $this->template('whatsapp', 'Promoción');
    DB::table('templates')->where('id', substr($installed, 4))->update(['library_key' => 'wa_gal_promotion']);
    $linked = startMessage($this, $id, ['from' => 'design', 'key' => 'wa_gal_promotion'])['message'];
    expect($linked['wa_template_id'])->toBe(DB::table('templates')->where('id', substr($installed, 4))->value('wa_template_id'))
        ->and($linked['wa_status'])->toBe('APPROVED')->and($linked['library_key'])->toBeNull()
        ->and($linked['wa_compose']['footer'])->toBe('Responde BAJA si no quieres recibir más mensajes.');
});

it('duplicar la campaña copia sus mensajes y borrarla se los lleva', function () {
    $id = newCampaign($this);
    $a = startMessage($this, $id, ['from' => 'blank'])['message']['id'];
    $b = startMessage($this, $id, ['variant' => 'B', 'from' => 'template', 'template_id' => $a])['message']['id'];
    $library = $this->template('email', 'Boletín');

    $copy = $this->actingAs($this->owner)->postJson($this->api("/$id/duplicate"))->assertCreated();
    $copied = collect($copy->json('messages'));
    expect($copied->pluck('variant')->all())->toBe(['A', 'B'])
        ->and($copied->pluck('owned')->all())->toBe([true, true])
        ->and($copied->pluck('id')->intersect([$a, $b])->all())->toBe([])
        ->and($copied->pluck('name')->all())->toBe(['Copia de Black Friday VIP', 'Copia de Black Friday VIP · B'])
        ->and($copy->json('template_id'))->toBe($copied[0]['id']);

    $this->actingAs($this->owner)->deleteJson($this->api('/'.$copy->json('id')))->assertOk();
    expect(DB::table('templates')->whereIn('id', $copied->pluck('id')->map(fn ($x) => substr($x, 4))->all())->count())->toBe(0)
        ->and(DB::table('templates')->whereIn('id', [substr($a, 4), substr($b, 4), substr($library, 4)])->count())->toBe(3);
});

it('«Guardar como plantilla» copia el mensaje a Plantillas, lista para reutilizar', function () {
    $id = newCampaign($this);
    $message = startMessage($this, $id, ['from' => 'design', 'key' => 'gal_promotion'])['message'];
    // Mientras tenga el texto de ejemplo del diseño se guarda, pero en borrador (0.84.0).
    $this->actingAs($this->owner)->postJson("{$this->tpl}/{$message['id']}/save-as-template", ['name' => 'Sin escribir'])->assertCreated()->assertJsonPath('status', 'draft');
    DB::table('templates')->where('name', 'Sin escribir')->delete();
    $guide = 'Escribe aquí la promoción: qué incluye, hasta cuándo va y cómo se aprovecha.';
    $this->actingAs($this->owner)->patchJson("{$this->tpl}/{$message['id']}", ['body_html' => str_replace($guide, 'Hasta el viernes, el segundo va por la mitad.', $message['body_html'])])->assertOk();

    $saved = $this->actingAs($this->owner)->postJson("{$this->tpl}/{$message['id']}/save-as-template", ['name' => 'Promo con foto'])->assertCreated();
    expect($saved->json())->toMatchArray(['name' => 'Promo con foto', 'campaign_id' => null, 'library_key' => null, 'status' => 'ready', 'subject' => $message['subject']])
        ->and($saved->json('id'))->not->toBe($message['id'])
        ->and(collect($this->actingAs($this->owner)->getJson($this->tpl)->json('data'))->pluck('name')->all())->toBe(['Promo con foto'])
        ->and(collect($this->actingAs($this->owner)->getJson($this->api('/options'))->json('templates'))->pluck('name')->all())->toBe(['Promo con foto'])
        ->and(DB::table('audit_logs')->where('action', 'template.saved_from_campaign')->exists())->toBeTrue();
    // El mensaje sigue en su campaña.
    expect($this->actingAs($this->owner)->getJson($this->api("/$id"))->json('messages.0.id'))->toBe($message['id']);

    // Una plantilla de Plantillas no se «guarda como plantilla»; el nombre es obligatorio.
    $this->actingAs($this->owner)->postJson("{$this->tpl}/{$saved->json('id')}/save-as-template", ['name' => 'Otra'])->assertUnprocessable()->assertJsonValidationErrors('template');
    $this->actingAs($this->owner)->postJson("{$this->tpl}/{$message['id']}/save-as-template", ['name' => ''])->assertUnprocessable()->assertJsonValidationErrors('name');

    // Duplicar un mensaje de campaña (desde su editor) también va a Plantillas.
    $dup = $this->actingAs($this->owner)->postJson("{$this->tpl}/{$message['id']}/duplicate")->assertCreated();
    expect($dup->json('campaign_id'))->toBeNull();
});

it('WhatsApp: cambiar el texto de una copia que comparte la aprobada crea otra en Meta y no edita la compartida', function () {
    config(['igr-messaging.meta.graph_url' => 'https://graph.test']);
    $account = $this->inWs(function () {
        $wa = ChannelAccount::query()->where('channel', 'whatsapp')->firstOrFail();
        $wa->update(['external_id' => '1111', 'config' => ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'EAAB-token-de-prueba']]);

        return $wa->id;
    });
    $library = $this->template('whatsapp', 'Promo aprobada');
    $sharedWa = DB::table('templates')->where('id', substr($library, 4))->value('wa_template_id');
    DB::table('wa_templates')->where('id', $sharedWa)->update(['channel_account_id' => $account]);

    $id = newCampaign($this, 'whatsapp');
    $own = startMessage($this, $id, ['from' => 'template', 'template_id' => $library])['message'];
    expect($own['wa_template_id'])->toBe($sharedWa);

    Http::fake(['graph.test/*' => Http::response(['id' => '7777', 'status' => 'PENDING', 'category' => 'MARKETING'])]);
    $this->actingAs($this->owner)->patchJson("{$this->tpl}/{$own['id']}", ['body_text' => 'Hola {{ contacto.nombre }}, esta semana tenemos algo especial para ti.'])->assertOk();
    $res = $this->actingAs($this->owner)->postJson("{$this->tpl}/{$own['id']}/whatsapp/submit")->assertOk();

    expect($res->json('whatsapp_submission.status'))->toBe('submitted')
        ->and($res->json('wa_template_id'))->not->toBe($sharedWa)
        ->and(DB::table('wa_templates')->where('id', $sharedWa)->value('status'))->toBe('APPROVED')
        ->and(DB::table('templates')->where('id', substr($library, 4))->value('wa_template_id'))->toBe($sharedWa);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/'.$sharedWa));
});

it('la migración pasa a cada campaña los mensajes que el hub creó solo para ella, nunca los hechos a mano ni los que usa otro módulo', function () {
    $ws = $this->ws->id;
    $tpl = function (string $name, ?string $key = null) use ($ws): string {
        $id = strtoupper((string) Str::ulid());
        DB::table('templates')->insert(['id' => $id, 'workspace_id' => $ws, 'channel' => 'email', 'name' => $name, 'library_key' => $key, 'category' => 'marketing', 'status' => 'ready', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    };
    $campaign = function (?string $template, ?array $variants = null) use ($ws): string {
        $id = strtoupper((string) Str::ulid());
        DB::table('campaigns')->insert(['id' => $id, 'workspace_id' => $ws, 'name' => 'C', 'channel' => 'email', 'status' => 'draft', 'audience' => '{}', 'template_id' => $template,
            'variants' => $variants !== null ? json_encode($variants) : null, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    };
    $wizard = $tpl('WhatsApp · Promo');
    $ai = $tpl('Promo · IA');
    $calendar = $tpl('Día de la Madre 2026 · correo', 'gal_promotion');
    $variantB = $tpl('Otra · IA');
    $manual = $tpl('Boletín de marzo');
    $shared = $tpl('Compartida · IA');
    $inFlow = $tpl('En un flujo · IA');
    $c1 = $campaign($wizard);
    $c2 = $campaign($ai, [['key' => 'A', 'template_id' => $ai, 'weight' => 1], ['key' => 'B', 'template_id' => $variantB, 'weight' => 1]]);
    $c3 = $campaign($calendar);
    $campaign($manual);
    $campaign($shared);
    $campaign($shared);
    $campaign($inFlow);
    DB::table('flow_versions')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws, 'flow_id' => strtoupper((string) Str::ulid()), 'version' => 1,
        'graph' => json_encode(['nodes' => [['id' => 'a', 'type' => 'send_email', 'config' => ['template_id' => 'tpl_'.$inFlow]]], 'edges' => []]), 'created_at' => now(), 'updated_at' => now()]);
    // Elegida en los ajustes de las reseñas: también se queda en Plantillas.
    $inReviews = $tpl('Pide tu reseña · IA');
    $campaign($inReviews);
    $settings = json_decode((string) DB::table('workspaces')->where('id', $ws)->value('settings'), true) ?: [];
    DB::table('workspaces')->where('id', $ws)->update(['settings' => json_encode($settings + ['reviews' => ['email_template_id' => 'tpl_'.$inReviews]])]);

    $migration = require database_path('migrations/2027_07_01_620100_add_campaign_id_to_templates.php');
    (fn () => $this->adoptCampaignMessages())->call($migration);

    $owner = fn (string $id) => DB::table('templates')->where('id', $id)->value('campaign_id');
    expect($owner($wizard))->toBe($c1)->and($owner($ai))->toBe($c2)->and($owner($variantB))->toBe($c2)->and($owner($calendar))->toBe($c3)
        ->and(DB::table('templates')->where('id', $calendar)->value('library_key'))->toBeNull()
        ->and($owner($manual))->toBeNull()->and($owner($shared))->toBeNull()->and($owner($inFlow))->toBeNull()->and($owner($inReviews))->toBeNull();
});
