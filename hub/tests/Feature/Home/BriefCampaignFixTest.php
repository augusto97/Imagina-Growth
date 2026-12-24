<?php

declare(strict_types=1);

use App\Domain\Campaigns\Actions\CreateCalendarCampaign;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Home\Models\HomeBriefFix;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Notices\Models\Notice;
use App\Domain\Segments\Models\Segment;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Campaigns\CampaignFixtures;
use Tests\Feature\Home\Support\BriefFixtures;

uses(CampaignFixtures::class, BriefFixtures::class);

/*
 * La campaña lista para aprobar de «Para hoy» (0.89.0, docs/diseno/se-mantiene-solo.md §2.4): la hoja dice a cuántas personas les llega de
 * verdad, cómo lo verán, cuánto cuesta y cuándo sale; nada sale sin «Aprobar» y tocar dos veces no lo hace dos veces.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:02', 'America/Bogota'));
    $this->campaignWorkspace();
    $this->ws->forceFill(['vertical' => 'store'])->save();
    $this->ai = FakeAiGateway::install();
    $this->ai->enabled = false;
});

/** La recomendación de los clientes valiosos, con sus dos grupos. */
function fixWinback($t, array $atRisk, array $cantLose = []): Insight
{
    return $t->inWs(function () use ($t, $atRisk, $cantLose) {
        foreach (['rfm_at_risk' => $atRisk, 'rfm_cant_lose' => $cantLose] as $key => $contacts) {
            $segment = Segment::query()->firstOrNew(['workspace_id' => $t->ws->id, 'system_key' => $key]);
            $segment->fill(['workspace_id' => $t->ws->id, 'system_key' => $key, 'name' => $key, 'kind' => Segment::KIND_STATIC, 'is_system' => true, 'member_count' => count($contacts)])->save();
            fixJoin($t, $segment, $contacts);
        }
        $count = count($atRisk) + count($cantLose);

        return Insight::query()->create(['workspace_id' => $t->ws->id, 'detector_key' => 'valuable_at_risk', 'severity' => 'opportunity', 'title' => 'Clientes valiosos sin comprar', 'status' => 'new', 'fingerprint' => Str::random(20),
            'facts' => ['customers' => $count, 'cant_lose' => count($cantLose), 'at_risk' => count($atRisk), 'historical_revenue' => 8_400_000, 'magnitude' => $count], 'estimated_impact_ws' => 1_200_000,
            'recommended_action' => ['kind' => 'create_campaign', 'label' => 'Crea una campaña para recuperarlos', 'payload' => ['system_key' => 'rfm_at_risk', 'name' => 'Recuperación de clientes en riesgo']]]);
    });
}

function fixJoin($t, Segment $segment, array $contacts): void
{
    foreach ($contacts as $c) {
        DB::table('segment_memberships')->insert(['segment_id' => $segment->id, 'contact_id' => $c->id, 'workspace_id' => $t->ws->id, 'entered_at' => now()]);
    }
}

function fixPost($t, string $key, string $what, array $body = [], ?User $as = null): TestResponse
{
    return $t->actingAs($as ?? $t->owner)->postJson("/api/w/{$t->ws->publicId()}/home/brief/{$key}/{$what}", $body);
}

/** @return array<string, array<string, mixed>> las cifras de la hoja por su nombre */
function fixFigures(array $sheet): array
{
    return collect($sheet['figures'])->keyBy('key')->all();
}

/** Sin correo: solo el WhatsApp oficial. */
function fixOnlyWhatsapp($t): ChannelAccount
{
    $t->inWs(fn () => ChannelAccount::query()->where('channel', 'email')->delete());

    return fixWhatsapp($t);
}

/** El número oficial con su conexión con Meta completa. */
function fixWhatsapp($t): ChannelAccount
{
    return $t->inWs(function () {
        $account = ChannelAccount::query()->where('channel', 'whatsapp')->sole();
        $account->forceFill(['config' => ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'token-de-prueba'], 'external_id' => '1111'])->save();

        return $account;
    });
}

/** La plantilla de recuperar clientes, con ese estado en Meta. */
function fixWaTemplate($t, ChannelAccount $account, string $status, string $key = 'wa_winback'): Template
{
    return $t->inWs(function () use ($t, $account, $status, $key) {
        $wa = WaTemplate::query()->create(['workspace_id' => $t->ws->id, 'channel_account_id' => $account->id, 'name' => 'igr_winback', 'language' => 'es', 'category' => 'MARKETING',
            'status' => $status, 'meta_template_id' => '77', 'components' => [['type' => 'BODY', 'text' => 'Hola {{1}}, de {{2}}.']]]);
        $template = TemplateLibrary::install($t->ws, $key, copy: true);
        $template->forceFill(['wa_template_id' => $wa->id])->save();

        return $template;
    });
}

it('la hoja dice a cuántas les llega de verdad, cómo lo verán, cuánto cuesta y cuándo sale; abrirla no crea nada', function () {
    fixWhatsapp($this);
    $insight = fixWinback($this, [$this->contact('Ana'), $this->contact('Luis'), $this->contact('Marta', ['whatsapp'])], [$this->contact('Pablo'), $this->contact('Sara', [])]);
    $today = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/home")->assertOk()->json('today');
    $point = collect([...$today['points'], ...$today['more']])->firstWhere('key', 'insight:'.$insight->publicId());
    expect($point)->toMatchArray(['title' => '5 clientes valiosos llevan más de lo normal sin comprar', 'action' => 'Dejar lista la campaña',
        'fix' => ['kind' => 'campaign', 'to' => 'hallazgos/'.$insight->publicId()]]);

    $sheet = fixPost($this, $point['key'], 'prepare')->assertOk()->assertJsonPath('point.title', $point['title'])->json('sheet');
    $figures = fixFigures($sheet);
    expect($sheet['title'])->toBe('Un correo para quienes dejaron de comprar')
        ->and($figures['people']['value'])->toBe('3 personas')->and($figures['people']['hint'])->toBe('De 5 del grupo, 2 no aceptaron recibir promociones por correo.')
        ->and($figures['cost']['value'])->toBe('Menos de US$0,01')->and($figures['cost']['hint'])->toContain('Amazon SES')
        ->and($figures['when']['value'])->toBe('Unos minutos después de aprobarla')->and($figures['when']['hint'])->toBeNull()
        ->and($sheet['preview']['kind'])->toBe('email')->and($sheet['preview']['subject'])->toContain('te extrañamos')->and($sheet['preview']['html'])->toContain('<html')
        ->and($sheet['blocked'])->toBeNull()->and($sheet['approve'])->toBe(['label' => 'Aprobar'])->and($sheet['edit'])->toBe(['label' => 'Cambiar'])->and($sheet['request'])->toBeNull()
        // Con los dos canales se puede cambiar; el WhatsApp todavía no se le ha enviado a Meta.
        ->and($sheet['choices'][0])->toMatchArray(['name' => 'channel', 'value' => 'email'])->and($sheet['writing'])->toBeFalse();
    expect(json_encode($sheet))->not->toContain($this->ws->id);

    $this->inWs(fn () => expect([Campaign::query()->count(), Template::query()->count(), HomeBriefFix::query()->count()])->toBe([0, 0, 0]));
});

it('«Aprobar» la deja programada para la próxima hora permitida, cierra la recomendación y tocarlo dos veces no crea dos', function () {
    $insight = fixWinback($this, [$this->contact('Ana'), $this->contact('Luis')]);
    $key = 'insight:'.$insight->publicId();
    $seen = fixPost($this, $key, 'prepare')->json('sheet.seen');

    $result = fixPost($this, $key, 'apply', ['mode' => 'approve', 'seen' => $seen])->assertOk()->json('result');
    expect($result)->toMatchArray(['status' => 'done', 'message' => "Lista: sale hoy a las 10:15\u{00A0}a.\u{00A0}m. para 2 personas.", 'undo' => true, 'go' => false]);
    $campaign = $this->inWs(fn () => Campaign::query()->sole());
    expect($campaign->status)->toBe(Campaign::SCHEDULED)->and($result['to'])->toBe('campanas/'.$campaign->publicId())
        ->and($campaign->send_at->setTimezone('America/Bogota')->format('Y-m-d H:i'))->toBe('2026-11-20 10:15')->and($campaign->name)->toBe('Recuperación de clientes en riesgo')
        ->and($campaign->created_by)->toBe($this->owner->id)->and($campaign->compliance_check['will_receive'])->toBe(2)
        // Los dos grupos que suma la cifra.
        ->and($campaign->audience['segments_include'])->toHaveCount(2);

    $insight->refresh();
    expect($insight->status)->toBe('actioned')->and($insight->recommended_action['done'])->toMatchArray(['result' => 'campaign_created', 'refs' => ['campaigns' => [$campaign->id]]]);
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->whereIn('action', ['campaign.created', 'campaign.approved', 'insight.actioned'])->count())->toBe(3);

    // Otra vez el mismo botón (dos toques, dos pestañas): la misma respuesta y una sola campaña.
    fixPost($this, $key, 'apply', ['mode' => 'approve', 'seen' => $seen])->assertOk()->assertJsonPath('result.to', $result['to'])->assertJsonPath('result.undo', true);
    expect($this->inWs(fn () => Campaign::query()->count()))->toBe(1);
    // Y quien abre el aviso más tarde ve cómo quedó, sin poder repetirlo.
    fixPost($this, $key, 'prepare')->assertOk()->assertJson(['gone' => true, 'done' => ['message' => $result['message'], 'undo' => false]]);
    expect($this->keys($this->brief($this->ws, $this->owner)->all()))->not->toContain($key);
});

it('«Deshacer» la quita mientras no haya salido, y la recomendación vuelve', function () {
    $insight = fixWinback($this, [$this->contact('Ana')]);
    $key = 'insight:'.$insight->publicId();
    $seen = fixPost($this, $key, 'prepare')->json('sheet.seen');
    fixPost($this, $key, 'apply', ['mode' => 'approve', 'seen' => $seen])->assertOk();

    fixPost($this, $key, 'undo')->assertOk()->assertJson(['message' => 'Listo: no se le envía a nadie.']);
    fixPost($this, $key, 'undo')->assertOk()->assertJson(['message' => 'Listo: no se le envía a nadie.']);
    expect($this->inWs(fn () => Campaign::query()->count()))->toBe(0)->and($insight->refresh()->status)->toBe('seen')->and($insight->recommended_action)->not->toHaveKey('done')
        ->and($this->keys($this->brief($this->ws, $this->owner)->all()))->toContain($key);

    // Se aprueba otra vez y empieza a salir: ya no se puede deshacer desde aquí, y se dice dónde.
    $seen = fixPost($this, $key, 'prepare')->assertOk()->json('sheet.seen');
    fixPost($this, $key, 'apply', ['mode' => 'approve', 'seen' => $seen])->assertOk()->assertJsonPath('result.status', 'done');
    $this->inWs(fn () => Campaign::query()->sole()->forceFill(['status' => Campaign::SENDING])->save());
    fixPost($this, $key, 'undo')->assertUnprocessable()->assertJsonValidationErrors(['key' => 'Ábrela en Campañas']);
    expect($this->inWs(fn () => Campaign::query()->count()))->toBe(1);
});

it('«Cambiar» abre el editor con todo puesto y no queda programada', function () {
    $insight = fixWinback($this, [$this->contact('Ana')]);
    $key = 'insight:'.$insight->publicId();
    $seen = fixPost($this, $key, 'prepare')->json('sheet.seen');

    $result = fixPost($this, $key, 'apply', ['mode' => 'edit', 'seen' => $seen])->assertOk()->json('result');
    $campaign = $this->inWs(fn () => Campaign::query()->sole());
    expect($result)->toMatchArray(['status' => 'done', 'go' => true, 'undo' => false, 'to' => 'campanas/'.$campaign->publicId().'/editar?paso=message'])
        ->and([$campaign->status, $campaign->send_mode, $campaign->send_at])->toBe([Campaign::DRAFT, 'now', null])->and($campaign->template_id)->not->toBeNull();
});

it('fuera del horario legal sale a la próxima hora permitida, y lo dice', function () {
    $insight = fixWinback($this, [$this->contact('Ana')]);
    // Sábado por la noche en Colombia: el domingo no se envía.
    $this->travelTo(CarbonImmutable::parse('2026-11-21 20:00', 'America/Bogota'));
    $sheet = fixPost($this, 'insight:'.$insight->publicId(), 'prepare')->json('sheet');
    expect(fixFigures($sheet)['when'])->toMatchArray(['value' => "El lunes 23 de noviembre a las 7:00\u{00A0}a.\u{00A0}m.", 'hint' => 'A esta hora no se pueden enviar promociones.']);
    fixPost($this, 'insight:'.$insight->publicId(), 'apply', ['mode' => 'approve', 'seen' => $sheet['seen']])->assertOk()
        ->assertJsonPath('result.message', "Lista: sale el lunes 23 de noviembre a las 7:00\u{00A0}a.\u{00A0}m. para 1 persona.");
    expect($this->inWs(fn () => Campaign::query()->sole()->send_at->setTimezone('America/Bogota')->format('Y-m-d H:i')))->toBe('2026-11-23 07:00');
});

it('si las cifras cambiaron desde que la abrió, lo muestra antes de aprobar', function () {
    $insight = fixWinback($this, [$this->contact('Ana'), $this->contact('Luis')]);
    $key = 'insight:'.$insight->publicId();
    $seen = fixPost($this, $key, 'prepare')->json('sheet.seen');
    fixJoin($this, $this->inWs(fn () => Segment::query()->where('system_key', 'rfm_at_risk')->sole()), [$this->contact('Nuevo')]);

    $again = fixPost($this, $key, 'apply', ['mode' => 'approve', 'seen' => $seen])->assertOk()->assertJson(['changed' => true])->json();
    expect(fixFigures($again['sheet'])['people']['value'])->toBe('3 personas')->and($again['sheet']['notes'])->toContain('Cuando lo vimos eran 2 personas; hoy el grupo tiene 3.')
        ->and($this->inWs(fn () => Campaign::query()->count()))->toBe(0);
    // Con lo que acaba de ver, sí.
    fixPost($this, $key, 'apply', ['mode' => 'approve', 'seen' => $again['sheet']['seen']])->assertOk()->assertJsonPath('result.status', 'done');
    // Lo que mande el navegador no cambia a quién le llega ni salta la revisión.
    expect($this->inWs(fn () => Campaign::query()->sole()->compliance_check['will_receive']))->toBe(3);
});

it('quien no puede enviar campañas se la deja a quien administra', function () {
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $insight = fixWinback($this, [$this->contact('Ana')]);
    $key = 'insight:'.$insight->publicId();
    $sheet = fixPost($this, $key, 'prepare', as: $viewer)->assertOk()->json('sheet');
    expect($sheet['approve'])->toBeNull()->and($sheet['edit'])->toBeNull()->and($sheet['request'])->toBe(['label' => 'Dejársela a quien administra']);
    fixPost($this, $key, 'apply', ['mode' => 'approve', 'seen' => $sheet['seen']], $viewer)->assertForbidden();
    fixPost($this, $key, 'apply', ['mode' => 'edit', 'seen' => $sheet['seen']], $viewer)->assertForbidden();
    expect($this->inWs(fn () => Campaign::query()->count()))->toBe(0);

    fixPost($this, $key, 'apply', ['mode' => 'request', 'seen' => $sheet['seen']], $viewer)->assertOk()
        ->assertJsonPath('result.message', 'Listo: le avisamos a quien administra el negocio para que lo revise.')->assertJsonPath('result.undo', false);
    $notice = $this->inWs(fn () => Notice::query()->where('user_id', $this->owner->id)->sole());
    expect($notice->kind)->toBe('brief.requested')->and($notice->title)->toBe($viewer->name.' te dejó algo para revisar: Un correo para quienes dejaron de comprar')
        ->and($notice->url)->toBe('/w/'.$this->ws->publicId().'/?punto='.rawurlencode($key))
        ->and(DB::table('notices')->where('user_id', $viewer->id)->count())->toBe(0)
        ->and($this->keys($this->brief($this->ws, $viewer, WorkspaceRole::Viewer)->all()))->not->toContain($key);

    // Quien aprueba ve quién se la dejó y aprueba la misma.
    $list = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/home/brief")->assertOk()->json('points');
    expect(collect($list)->firstWhere('key', $key)['requested_by'])->toBe($viewer->name);
    $open = fixPost($this, $key, 'prepare')->assertOk()->json();
    expect($open['requested'])->toMatchArray(['by' => $viewer->name, 'mine' => false]);
    fixPost($this, $key, 'apply', ['mode' => 'approve', 'seen' => $open['sheet']['seen']])->assertOk()->assertJsonPath('result.status', 'done');
    $this->inWs(fn () => expect(HomeBriefFix::query()->sole())->status->toBe(HomeBriefFix::DONE)->prepared_by->toBe($viewer->id)->applied_by->toBe($this->owner->id));
});

it('si toda campaña necesita aprobación, quien no aprueba la deja lista y la pide; quien aprueba la aprueba ahí mismo (0.94.0)', function () {
    $this->ws->forceFill(['settings' => ['campaign_approval' => ['required' => true]] + (array) $this->ws->settings])->save();
    $marta = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $insight = fixWinback($this, [$this->contact('Ana')]);
    $key = 'insight:'.$insight->publicId();
    $sheet = fixPost($this, $key, 'prepare', as: $marta)->assertOk()->json('sheet');
    expect($sheet['approve'])->toBeNull()->and($sheet['request'])->toBeNull()->and($sheet['edit'])->toBe(['label' => 'Prepararla y pedir la aprobación']);
    // Aunque el navegador insista, no sale sin quien la aprueba.
    fixPost($this, $key, 'apply', ['mode' => 'approve', 'seen' => $sheet['seen']], $marta)->assertForbidden();
    expect($this->inWs(fn () => Campaign::query()->count()))->toBe(0);
    $result = fixPost($this, $key, 'apply', ['mode' => 'edit', 'seen' => $sheet['seen']], $marta)->assertOk()->json('result');
    expect($result['to'])->toEndWith('/editar?paso=review&pedir=1')->and($this->inWs(fn () => Campaign::query()->sole()->status))->toBe(Campaign::DRAFT);

    $other = fixWinback($this, [$this->contact('Luis')]);
    $sheet = fixPost($this, 'insight:'.$other->publicId(), 'prepare')->assertOk()->json('sheet');
    expect($sheet['approve'])->toBe(['label' => 'Aprobar'])->and($sheet['edit'])->toBe(['label' => 'Cambiar']);
    fixPost($this, 'insight:'.$other->publicId(), 'apply', ['mode' => 'approve', 'seen' => $sheet['seen']])->assertOk()->assertJsonPath('result.status', 'done');
    expect(DB::table('approval_items')->where('workspace_id', $this->ws->id)->pluck('status', 'answered_by')->all())->toBe([$this->owner->id => 'approved']);
});

it('la IA escribe el correo una sola vez, para todo el equipo, y sale tal como se vio', function () {
    $this->ai->enabled = true;
    $insight = fixWinback($this, [$this->contact('Ana')]);
    $key = 'insight:'.$insight->publicId();
    // Primero la hoja con el texto de la galería, al instante; el texto llega después.
    $sheet = fixPost($this, $key, 'prepare')->json('sheet');
    expect($sheet['writing'])->toBeTrue()->and($this->ai->requests)->toBe([]);

    $this->ai->replyJson(['subject' => '{{ contacto.nombre }}, ¿volvemos a vernos?', 'preheader' => 'Pasa cuando quieras.', 'headline' => 'Nos alegra saber de ti', 'intro' => 'Mira lo que más están eligiendo ahora y escríbenos si quieres ayuda.']);
    $written = fixPost($this, $key, 'prepare', ['input' => ['write' => true]])->assertOk()->json('sheet');
    expect($written['writing'])->toBeFalse()->and($written['preview']['subject'])->toContain('¿volvemos a vernos?')->and($written['preview']['html'])->toContain('Nos alegra saber de ti')
        ->and($written['notes'][0])->toContain('lo escribió la IA')->and($this->ai->requests)->toHaveCount(1);
    // Con lo que va a la IA no viaja ningún cliente ni montos.
    $prompt = json_encode($this->ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE);
    expect($prompt)->not->toContain('Ana')->not->toContain('8.400.000')->toContain($this->ws->name);

    // Otra persona ve el mismo texto y no se vuelve a pedir; la hoja de antes, con otro texto, se muestra de nuevo.
    $other = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $same = fixPost($this, $key, 'prepare', ['input' => ['write' => true]], $other)->json('sheet');
    expect($same['preview']['subject'])->toBe($written['preview']['subject'])->and($this->ai->requests)->toHaveCount(1);
    fixPost($this, $key, 'apply', ['mode' => 'approve', 'seen' => $sheet['seen']])->assertOk()->assertJson(['changed' => true]);
    fixPost($this, $key, 'apply', ['mode' => 'approve', 'seen' => $written['seen']])->assertOk()->assertJsonPath('result.status', 'done');
    $message = $this->inWs(fn () => Template::query()->find(Campaign::query()->sole()->template_id));
    expect($message->subject)->toBe("{{ contacto.nombre | default: 'Hola' }}, ¿volvemos a vernos?")->and($message->body_html ?? json_encode($message->toArray()))->toContain('Nos alegra saber de ti')
        ->and($this->ai->requests)->toHaveCount(1);
});

it('si la IA promete algo que nadie ofreció se le pide corregir, y si insiste queda el texto de la galería', function () {
    $this->ai->enabled = true;
    $insight = fixWinback($this, [$this->contact('Ana')]);
    $key = 'insight:'.$insight->publicId();
    $bad = ['subject' => 'Te damos un 20 % de descuento', 'preheader' => 'Solo por hoy', 'headline' => 'Un regalo para ti', 'intro' => 'Vuelve y recibe envío gratis.'];
    // La guarda de cifras lo pide otra vez; con el texto ya sin la cifra, la regla de promesas también.
    foreach (range(1, 6) as $_) {
        $this->ai->replyJson($bad);
    }
    $sheet = fixPost($this, $key, 'prepare', ['input' => ['write' => true]])->assertOk()->json('sheet');
    expect($sheet['preview']['subject'])->toContain('te extrañamos')->and(json_encode($sheet, JSON_UNESCAPED_UNICODE))->not->toContain('20 %')->not->toContain('regalo')
        ->and($sheet['writing'])->toBeFalse()->and($sheet['approve'])->not->toBeNull();
    // No se intenta cada vez que alguien la abre.
    $asked = count($this->ai->requests);
    $this->travel(20)->minutes();
    expect(fixPost($this, $key, 'prepare', ['input' => ['write' => true]])->json('sheet.writing'))->toBeFalse()->and($this->ai->requests)->toHaveCount($asked);
});

it('sin una promesa nueva la segunda versión sirve: la IA corrige lo que se le pide', function () {
    $this->ai->enabled = true;
    $insight = fixWinback($this, [$this->contact('Ana')]);
    $good = ['subject' => 'Hace rato no sabemos de ti', 'preheader' => 'Aquí seguimos.', 'headline' => 'Vuelve cuando quieras', 'intro' => 'Esto es lo que más están comprando ahora.'];
    $this->ai->replyJson(['headline' => 'Un regalo para ti'] + $good)->replyJson($good);
    $sheet = fixPost($this, 'insight:'.$insight->publicId(), 'prepare', ['input' => ['write' => true]])->json('sheet');
    expect($sheet['preview']['subject'])->toBe('Hace rato no sabemos de ti')->and($this->ai->requests)->toHaveCount(2);
});

it('sin IA, sin saldo o si falla, sale el texto de la galería y se intenta otra vez al rato', function () {
    $this->ai->enabled = true;
    $insight = fixWinback($this, [$this->contact('Ana')]);
    $key = 'insight:'.$insight->publicId();
    $this->ai->failWith('provider');
    $sheet = fixPost($this, $key, 'prepare', ['input' => ['write' => true]])->assertOk()->json('sheet');
    expect($sheet['preview']['subject'])->toContain('te extrañamos')->and($sheet['writing'])->toBeFalse()->and($sheet['approve'])->not->toBeNull();
    // Enseguida no se insiste; más tarde, sí.
    expect(fixPost($this, $key, 'prepare')->json('sheet.writing'))->toBeFalse();
    $this->travel(11)->minutes();
    expect(fixPost($this, $key, 'prepare')->json('sheet.writing'))->toBeTrue();
    // Con la IA apagada ni se ofrece.
    $this->ai->enabled = false;
    expect(app(AiAvailability::class)->blocked($this->ws->id))->toBeTrue()->and(fixPost($this, $key, 'prepare')->json('sheet.writing'))->toBeFalse();
});

it('quien no puede usar la IA no la gasta', function () {
    $this->ai->enabled = true;
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $insight = fixWinback($this, [$this->contact('Ana')]);
    $sheet = fixPost($this, 'insight:'.$insight->publicId(), 'prepare', ['input' => ['write' => true]], $viewer)->assertOk()->json('sheet');
    expect($sheet['writing'])->toBeFalse()->and($this->ai->requests)->toBe([])->and($sheet['preview']['subject'])->toContain('te extrañamos');
});

it('por WhatsApp solo sale con un mensaje que Meta aprobó: si falta, se ofrece enviárselo y nada sale', function () {
    config(['igr-messaging.meta.graph_url' => 'https://graph.test']);
    $status = 'PENDING';
    Http::fake(['graph.test/*/message_templates*' => function () use (&$status) {
        return Http::response(['id' => '999', 'status' => $status, 'category' => 'MARKETING']);
    }, 'graph.test/*' => Http::response(['data' => []])]);
    fixOnlyWhatsapp($this);
    $insight = fixWinback($this, [$this->contact('Ana'), $this->contact('Luis', ['email'])]);
    $key = 'insight:'.$insight->publicId();

    $sheet = fixPost($this, $key, 'prepare')->assertOk()->json('sheet');
    expect($sheet['title'])->toBe('Un WhatsApp para quienes dejaron de comprar')->and($sheet['preview'])->toMatchArray(['kind' => 'whatsapp'])->and($sheet['preview']['text'])->toContain($this->ws->name)
        ->and(fixFigures($sheet)['people']['hint'])->toBe('De 2 del grupo, 1 no aceptó recibir promociones por WhatsApp.')
        ->and($sheet['blocked']['text'])->toContain('Meta tiene que aprobar')->and($sheet['blocked']['action'])->toBe(['label' => 'Enviárselo a Meta', 'mode' => 'submit_template'])
        ->and($sheet['choices'])->toBe([]);
    Http::assertNothingSent();
    fixPost($this, $key, 'apply', ['mode' => 'approve', 'seen' => $sheet['seen']])->assertUnprocessable()->assertJsonValidationErrors('mode');

    // Lo pide la persona: va a revisión y el punto sigue.
    fixPost($this, $key, 'apply', ['mode' => 'submit_template', 'seen' => $sheet['seen']])->assertOk()->assertJsonPath('result.status', 'pending')->assertJsonPath('result.message', 'Se lo enviamos a Meta. Cuando lo apruebe, vuelve aquí y aprueba la campaña.');
    $sheet = fixPost($this, $key, 'prepare')->json('sheet');
    expect($sheet['blocked'])->toMatchArray(['text' => 'Meta está revisando este mensaje. Suele tardar de unos minutos a un día; cuando lo apruebe, puedes enviarlo desde aquí.'])
        ->and($this->keys($this->brief($this->ws, $this->owner)->all()))->toContain($key);

    // Meta lo aprueba: la misma hoja ya se puede aprobar, con esa plantilla.
    $this->inWs(fn () => WaTemplate::query()->update(['status' => 'APPROVED']));
    $sheet = fixPost($this, $key, 'prepare')->json('sheet');
    expect($sheet['blocked'])->toBeNull()->and(fixFigures($sheet)['cost']['value'])->toMatch('/^(US)?\$/');
    fixPost($this, $key, 'apply', ['mode' => 'approve', 'seen' => $sheet['seen']])->assertOk()->assertJsonPath('result.status', 'done');
    $campaign = $this->inWs(fn () => Campaign::query()->sole());
    expect($campaign->channel)->toBe('whatsapp')->and($this->inWs(fn () => Template::query()->find($campaign->template_id)->wa_template_id))->not->toBeNull();
});

it('un mensaje que Meta rechazó lo dice y lleva a corregirlo', function () {
    $template = fixWaTemplate($this, fixOnlyWhatsapp($this), 'REJECTED');
    $insight = fixWinback($this, [$this->contact('Ana')]);
    $blocked = fixPost($this, 'insight:'.$insight->publicId(), 'prepare')->json('sheet.blocked');
    expect($blocked['text'])->not->toBe('')->and($blocked['action']['to'])->toBe('plantillas/'.$template->publicId());
});

it('con los dos canales se elige por dónde, y cada uno con sus personas y su costo', function () {
    fixWaTemplate($this, fixWhatsapp($this), 'APPROVED');
    $insight = fixWinback($this, [$this->contact('Ana'), $this->contact('Luis', ['whatsapp']), $this->contact('Marta', ['whatsapp'])]);
    $key = 'insight:'.$insight->publicId();
    $mail = fixPost($this, $key, 'prepare')->json('sheet');
    expect($mail['choices'][0]['value'])->toBe('email')->and(fixFigures($mail)['people']['value'])->toBe('1 persona');

    $wa = fixPost($this, $key, 'prepare', ['input' => ['channel' => 'whatsapp']])->json('sheet');
    expect($wa['choices'][0]['value'])->toBe('whatsapp')->and(fixFigures($wa)['people']['value'])->toBe('3 personas')->and($wa['blocked'])->toBeNull();
    fixPost($this, $key, 'apply', ['mode' => 'approve', 'input' => ['channel' => 'whatsapp'], 'seen' => $wa['seen']])->assertOk()->assertJsonPath('result.status', 'done');
    expect($this->inWs(fn () => Campaign::query()->sole()->channel))->toBe('whatsapp');
});

it('si por el primer canal no le llega a nadie, propone el otro', function () {
    fixWaTemplate($this, fixWhatsapp($this), 'APPROVED');
    $insight = fixWinback($this, [$this->contact('Luis', ['whatsapp'])]);
    expect(fixPost($this, 'insight:'.$insight->publicId(), 'prepare')->json('sheet.choices.0.value'))->toBe('whatsapp');
});

it('sin canal, sin nadie a quien escribirle o con el grupo vacío, dice qué falta y dónde se arregla', function () {
    $nobody = fixWinback($this, [$this->contact('Sara', [])]);
    $sheet = fixPost($this, 'insight:'.$nobody->publicId(), 'prepare')->json('sheet');
    expect($sheet['blocked']['text'])->toBe('Hoy no se le puede escribir a nadie de este grupo: 1 no aceptó recibir promociones por correo.')->and($sheet['blocked']['action']['to'])->toStartWith('segmentos/sg_');

    $this->inWs(fn () => DB::table('segment_memberships')->where('workspace_id', $this->ws->id)->delete());
    expect(fixPost($this, 'insight:'.$nobody->publicId(), 'prepare')->json('sheet.blocked.text'))->toBe('El grupo quedó vacío: ya no hay a quién escribirle.');

    $this->inWs(fn () => ChannelAccount::query()->delete());
    $blocked = fixPost($this, 'insight:'.$nobody->publicId(), 'prepare')->json('sheet.blocked');
    expect($blocked)->toMatchArray(['text' => 'Falta por dónde enviarla: conecta WhatsApp o un correo.', 'action' => ['label' => 'Conectar WhatsApp o un correo', 'to' => 'conexiones?tarjeta=whatsapp']]);
});

it('la campaña de una fecha se aprueba una sola vez, también si alguien la crea desde el calendario', function () {
    $this->contact('Ana');
    $insight = $this->inWs(fn () => Insight::query()->create(['workspace_id' => $this->ws->id, 'detector_key' => 'commercial_moment', 'severity' => 'opportunity', 'title' => 'Se acerca Navidad', 'status' => 'new', 'fingerprint' => Str::random(20),
        'facts' => ['moment_name' => 'Navidad', 'date' => '2026-12-24'], 'recommended_action' => ['kind' => 'calendar_campaign', 'label' => 'Preparar la campaña', 'payload' => ['moment' => 'navidad', 'year' => 2026]]]));
    $key = 'insight:'.$insight->publicId();
    $sheet = fixPost($this, $key, 'prepare', ['input' => ['channel' => 'email']])->assertOk()->json('sheet');
    expect($sheet['title'])->toContain('Navidad')->and($sheet['blocked'])->toBeNull();
    $result = fixPost($this, $key, 'apply', ['mode' => 'approve', 'input' => ['channel' => 'email'], 'seen' => $sheet['seen']])->assertOk()->json('result');
    expect($result['status'])->toBe('done');
    $campaign = $this->inWs(fn () => Campaign::query()->sole());
    // El calendario sabe que ya está.
    $again = $this->inWs(fn () => app(CreateCalendarCampaign::class)->handle($this->ws->refresh(), 'navidad', 2026, $this->owner->id));
    expect($again['created'])->toBeFalse()->and($again['campaign']->id)->toBe($campaign->id);

    fixPost($this, $key, 'undo')->assertOk();
    expect($this->ws->refresh()->setting('calendar_campaigns'))->not->toHaveKey('navidad:2026')->and($this->inWs(fn () => Campaign::query()->count()))->toBe(0);
});

it('sirve para la campaña que arme otra fuente, y no la vuelve a mostrar aunque esa fuente no se entere', function () {
    $segment = $this->segmentOf('Interesados en pisos', [$this->contact('Ana'), $this->contact('Luis')]);
    $this->onlyPoints([$this->point('mi_fuente:pisos', 'insights', kind: 'campaign', payload: ['segments' => [$segment->publicId()], 'name' => 'Pisos', 'about' => 'quienes preguntaron por pisos', 'email' => 'winback_1', 'people' => 2])]);
    $sheet = fixPost($this, 'mi_fuente:pisos', 'prepare')->assertOk()->json('sheet');
    expect($sheet['title'])->toBe('Un correo para quienes preguntaron por pisos')->and(fixFigures($sheet)['people']['value'])->toBe('2 personas');
    fixPost($this, 'mi_fuente:pisos', 'apply', ['mode' => 'approve', 'seen' => $sheet['seen']])->assertOk()->assertJsonPath('result.status', 'done');

    expect($this->keys($this->brief($this->ws, $this->owner)->all()))->toBe([])->and($this->inWs(fn () => Campaign::query()->count()))->toBe(1);
    fixPost($this, 'mi_fuente:pisos', 'undo')->assertOk();
    expect($this->keys($this->brief($this->ws, $this->owner)->all()))->toBe(['mi_fuente:pisos']);
});
