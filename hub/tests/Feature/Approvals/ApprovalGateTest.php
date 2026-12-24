<?php

use App\Domain\Approvals\Actions\AnswerApproval;
use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Approvals\ApprovalFixtures;

/*
 * Aprobar es aprobar eso (0.94.0, docs/diseno/para-la-agencia.md §3): lo que se aprobó sale igual, y si cambia algo de lo que se vio, la
 * aprobación deja de valer y no sale por ninguna puerta.
 */

uses(ApprovalFixtures::class);

beforeEach(function () {
    $this->approvalWorld();
});

/** Laura aprueba todo lo de su enlace. */
function apqApprove(object $test, $request): array
{
    return $test->inWs(fn () => app(AnswerApproval::class)->approve($test->ws, $request->load('items.campaign'), $request->items->mapWithKeys(fn (ApprovalItem $i) => [$i->id => $i->fingerprint])->all(), 'Laura Gómez', null, 'Celular'));
}

it('mientras espera no se programa, y al aprobarla queda programada sola en su fecha', function () {
    $campaign = $this->apqCampaign();
    $request = $this->apqAsk([$campaign]);

    $refused = $this->actingAs($this->owner)->postJson($this->api('/'.$campaign->publicId().'/schedule'))->assertUnprocessable();
    expect($refused->json('errors.approval.0'))->toBe('Falta que Laura la apruebe. Si ya no hace falta, anula el pedido.')
        ->and($campaign->refresh()->status)->toBe(Campaign::DRAFT);

    expect(array_values(apqApprove($this, $request)))->toBe([AnswerApproval::DONE])
        ->and($campaign->refresh()->status)->toBe(Campaign::SCHEDULED);
    $item = $this->apqState($campaign);
    expect($item->status)->toBe(ApprovalItem::APPROVED)
        ->and($item->outcome)->toBe(ApprovalItem::SCHEDULED)
        ->and($item->answered_name)->toBe('Laura Gómez')
        ->and($item->seen['people'])->toBe(2)
        ->and($item->seen['title'])->toBe('Oferta');
    // Aprobar dos veces da lo mismo.
    expect(array_values(apqApprove($this, $request->refresh())))->toBe([AnswerApproval::ALREADY]);
});

it('con «Que me avise» la aprobada no se programa sola, y quien la pidió ya puede programarla', function () {
    $campaign = $this->apqCampaign();
    apqApprove($this, $this->apqAsk([$campaign], onApprove: 'notify'));

    expect($campaign->refresh()->status)->toBe(Campaign::DRAFT)
        ->and($this->apqState($campaign)->outcome)->toBe(ApprovalItem::NOTIFIED);
    $this->actingAs($this->owner)->postJson($this->api('/'.$campaign->publicId().'/schedule'))->assertOk()->assertJsonPath('status', Campaign::SCHEDULED);
});

it('cambiar el texto después de aprobada la devuelve a borrador; el nombre interno no la tumba', function () {
    $campaign = $this->apqCampaign();
    apqApprove($this, $this->apqAsk([$campaign]));
    $template = 'tpl_'.DB::table('templates')->where('campaign_id', $campaign->id)->value('id');

    $this->actingAs($this->owner)->patchJson($this->apqApi('templates/'.$template), ['body_html' => '<p>Otra cosa, {{ contacto.nombre }}</p>'])->assertOk();
    $item = $this->apqState($campaign->refresh());
    expect($campaign->status)->toBe(Campaign::DRAFT)
        ->and($item->status)->toBe(ApprovalItem::OUTDATED)
        ->and($item->changed)->toBe(['parts' => ['message']]);
    $refused = $this->actingAs($this->owner)->postJson($this->api('/'.$campaign->publicId().'/schedule'))->assertUnprocessable();
    expect($refused->json('errors.approval.0'))->toBe('Después de que Laura la aprobó cambió el mensaje. Pídela otra vez.');

    // Se pide otra vez con el texto nuevo, se aprueba y sale.
    $again = $this->apqAsk([$campaign]);
    expect($again->items[0]->previous_id)->toBe($item->id);
    apqApprove($this, $again);
    expect($campaign->refresh()->status)->toBe(Campaign::SCHEDULED);

    // Cambiarle el nombre interno a un grupo o a la campaña no cambia lo que recibe la gente.
    $this->inWs(fn () => Segment::query()->first()->forceFill(['name' => 'Otro nombre'])->save());
    $this->actingAs($this->owner)->patchJson($this->api('/'.$campaign->publicId()), ['name' => 'Rebajas (corregida)'])->assertOk();
    expect($this->apqState($campaign)->status)->toBe(ApprovalItem::APPROVED);
});

it('cada cosa que se vio cuenta: fecha, asunto, grupo, cupón y número', function (array $patch, array $parts) {
    $campaign = $this->apqCampaign();
    apqApprove($this, $this->apqAsk([$campaign], onApprove: 'notify'));
    if (isset($patch['subject'])) {
        $template = 'tpl_'.DB::table('templates')->where('campaign_id', $campaign->id)->value('id');
        $this->actingAs($this->owner)->patchJson($this->apqApi('templates/'.$template), $patch)->assertOk();
    } elseif (isset($patch['segment'])) {
        $this->inWs(fn () => Segment::query()->where('name', 'Clientes de Rebajas')->first()->forceFill(['kind' => 'dynamic', 'definition' => ['match' => 'all', 'rules' => []]])->save());
    } else {
        $this->actingAs($this->owner)->patchJson($this->api('/'.$campaign->publicId()), $patch)->assertOk();
    }

    expect($this->apqState($campaign)->status)->toBe(ApprovalItem::OUTDATED)
        ->and($this->apqState($campaign)->changed['parts'])->toBe($parts);
})->with([
    'la fecha' => [['send_at' => '2026-11-27T15:00:00Z'], ['when']],
    'el asunto' => [['subject' => 'Otro asunto'], ['subject']],
    'el grupo de control' => [['holdout_pct' => 10], ['audience']],
    'las condiciones del grupo' => [['segment' => true], ['audience']],
    'el cupón' => [['coupon' => ['kind' => 'percent', 'amount' => 15]], ['coupon']],
]);

it('cambiar el ritmo de una aprobada que todavía no sale pide otra aprobación; con cuántos chats se detiene, o si ya va saliendo, no', function () {
    $pace = ['size' => 50, 'every' => 10, 'hours' => 'legal', 'pause_at' => 30, 'resume_at' => 20];
    $campaign = $this->apqCampaign(patch: ['pace' => $pace]);
    $url = $this->api('/'.$campaign->publicId().'/pace');
    apqApprove($this, $this->apqAsk([$campaign]));

    $this->actingAs($this->owner)->patchJson($url, ['pace' => ['pause_at' => 45, 'resume_at' => 30] + $pace])->assertOk()
        ->assertJsonPath('campaign.status', Campaign::SCHEDULED)->assertJsonPath('campaign.approval.status', ApprovalItem::APPROVED);
    $this->patchJson($url, ['pace' => ['size' => 20] + $pace])->assertOk()
        ->assertJsonPath('campaign.status', Campaign::DRAFT)->assertJsonPath('campaign.approval.status', ApprovalItem::OUTDATED)
        ->assertJsonPath('campaign.approval.message', 'Después de que Laura la aprobó cambió cuándo sale. Pídela otra vez.');

    // Se la pide otra vez y, cuando ya va saliendo, el ritmo lo lleva el equipo.
    apqApprove($this, $this->apqAsk([$campaign->refresh()]));
    DB::table('campaigns')->where('id', $campaign->id)->update(['status' => Campaign::SENDING, 'started_at' => now()]);
    $this->patchJson($url, ['pace' => $pace])->assertOk()->assertJsonPath('campaign.status', Campaign::SENDING);
    expect($this->apqState($campaign)->status)->toBe(ApprovalItem::APPROVED);
});

it('una aprobada que está en pausa sin haber salido vuelve a borrador apenas le cambian el ritmo, no a la hora de salir', function () {
    $pace = ['size' => 50, 'every' => 10, 'hours' => 'legal'];
    $campaign = $this->apqCampaign(patch: ['pace' => $pace]);
    apqApprove($this, $this->apqAsk([$campaign]));
    $this->actingAs($this->owner)->postJson($this->api('/'.$campaign->publicId().'/pause'))->assertOk()->assertJsonPath('status', Campaign::PAUSED);
    $this->patchJson($this->api('/'.$campaign->publicId().'/pace'), ['pace' => ['size' => 20] + $pace])->assertOk()
        ->assertJsonPath('campaign.status', Campaign::DRAFT)->assertJsonPath('campaign.approval.status', ApprovalItem::OUTDATED);
});

it('si al salir son muchas más personas de las que aprobó, no sale y se pregunta; si son unas pocas más, o menos, sale', function (int $more, bool $leaves) {
    $first = array_map(fn (int $i) => $this->contact('Persona '.$i), range(1, 60));
    $campaign = $this->apqCampaign(contacts: $first);
    apqApprove($this, $this->apqAsk([$campaign]));
    $segment = $this->inWs(fn () => Segment::query()->where('name', 'Clientes de Rebajas')->value('id'));
    if ($more > 0) {
        foreach (range(1, $more) as $i) {
            DB::table('segment_memberships')->insert(['segment_id' => $segment, 'contact_id' => $this->contact('Nueva '.$i)->id, 'workspace_id' => $this->ws->id, 'entered_at' => now()]);
        }
    } else {
        DB::table('segment_memberships')->where('segment_id', $segment)->limit(-$more)->delete();
    }

    $this->travelTo('2026-11-26 15:00:30');
    $this->artisan('igr:campaigns:tick')->assertSuccessful();
    $campaign->refresh();
    if ($leaves) {
        expect($campaign->status)->toBeIn([Campaign::SENDING, Campaign::SENT]);

        return;
    }
    $item = $this->apqState($campaign);
    expect($campaign->status)->toBe(Campaign::DRAFT)
        ->and($campaign->started_at)->toBeNull()
        ->and(DB::table('campaign_recipients')->where('campaign_id', $campaign->id)->count())->toBe(0)
        ->and($item->status)->toBe(ApprovalItem::OUTDATED)
        ->and($item->changed['grew']['people'])->toBe([60, 60 + $more]);
})->with(['el doble' => [60, false], 'unas pocas más' => [40, true], 'menos' => [-30, true]]);

it('si cambian el mensaje por fuera y nadie se da cuenta, la puerta lo ve antes de que salga', function () {
    $campaign = $this->apqCampaign();
    apqApprove($this, $this->apqAsk([$campaign]));
    // Un cambio que no pasa por los modelos.
    DB::table('templates')->where('campaign_id', $campaign->id)->update(['body_html' => '<p>Otro mensaje {{ contacto.nombre }}</p>']);

    $this->travelTo('2026-11-26 15:00:30');
    $this->artisan('igr:campaigns:tick')->assertSuccessful();
    expect($campaign->refresh()->status)->toBe(Campaign::DRAFT)
        ->and($this->apqState($campaign)->status)->toBe(ApprovalItem::OUTDATED);
});

it('con la regla prendida ninguna campaña se programa sin aprobación, y quien aprueba la aprueba al programarla', function () {
    $marketing = $this->apqMember('Marta Vélez', WorkspaceRole::Marketing);
    $campaign = $this->apqCampaign();
    $this->apqRule();
    $this->actingAs($this->owner)->postJson($this->api('/'.$campaign->publicId().'/review'))->assertOk();

    $refused = $this->actingAs($marketing)->postJson($this->api('/'.$campaign->publicId().'/schedule'))->assertUnprocessable();
    expect($refused->json('errors.approval.0'))->toBe('En este negocio toda campaña necesita aprobación antes de salir. Pídesela a Camila Rojas.');

    $this->actingAs($this->owner)->postJson($this->api('/'.$campaign->publicId().'/schedule'))->assertOk()->assertJsonPath('status', Campaign::SCHEDULED)
        ->assertJsonPath('approval.status', 'approved')->assertJsonPath('approval.who', 'Camila')->assertJsonPath('approval.channel', 'panel');
    $item = $this->apqState($campaign);
    expect($item->answered_by)->toBe($this->owner->id)->and($item->seen['people'])->toBe(2);
});

it('quien aprueba en la app aprueba lo que acaba de revisar: si alguien la cambió después, primero la vuelve a ver', function () {
    $campaign = $this->apqCampaign();
    $this->apqRule();
    $this->actingAs($this->owner)->postJson($this->api('/'.$campaign->publicId().'/review'))->assertOk();
    $marta = $this->apqMember('Marta Vélez', WorkspaceRole::Marketing);
    $this->actingAs($marta)->patchJson($this->api('/'.$campaign->publicId()), ['send_at' => '2026-11-27T15:00:00Z'])->assertOk();

    $refused = $this->actingAs($this->owner)->postJson($this->api('/'.$campaign->publicId().'/schedule'))->assertUnprocessable();
    expect($refused->json('errors.approval.0'))->toBe('Alguien cambió esta campaña mientras la aprobabas. Ábrela otra vez y revísala.')
        ->and($this->apqState($campaign))->toBeNull();
    $this->actingAs($this->owner)->postJson($this->api('/'.$campaign->publicId().'/review'))->assertOk();
    $this->actingAs($this->owner)->postJson($this->api('/'.$campaign->publicId().'/schedule'))->assertOk();
    expect($this->apqState($campaign)->seen['when']['at'])->toBe('2026-11-27T15:00:00Z');
});

it('al cambiar las condiciones de un grupo, las cifras de la revisión se vuelven a calcular antes de pedirla otra vez', function () {
    $campaign = $this->apqCampaign();
    apqApprove($this, $this->apqAsk([$campaign]));
    $this->contact('Una más');
    $this->inWs(fn () => Segment::query()->where('name', 'Clientes de Rebajas')->first()->forceFill(['kind' => 'dynamic', 'definition' => ['match' => 'all', 'rules' => []]])->save());

    expect($campaign->refresh()->status)->toBe(Campaign::DRAFT)->and($campaign->compliance_check)->toBeNull()->and($campaign->cost_estimate)->toBeNull();
});

it('la revisión sabe qué le toca a cada quien: pedirla, aprobarla al programarla o nada', function () {
    $marta = $this->apqMember('Marta Vélez', WorkspaceRole::Marketing);
    $campaign = $this->apqCampaign();
    $need = fn ($user, $of = null): ?string => $this->actingAs($user)->getJson($this->api('/'.($of ?? $campaign)->publicId()))->assertOk()->json('approval_need');
    expect($need($marta))->toBeNull()->and($need($this->owner))->toBeNull();

    // Se la pidió a Laura: a los dos les falta, hasta que responda.
    $request = $this->apqAsk([$campaign]);
    expect($need($this->owner))->toBe('ask');
    apqApprove($this, $request);
    expect($need($marta))->toBeNull();

    // Con la regla, quien aprueba la programa y queda aprobada; quien no, la pide.
    $other = $this->apqCampaign('Otra');
    $this->apqRule();
    expect($need($marta, $other))->toBe('ask')
        ->and($need($this->owner, $other))->toBe('sign');

    // A quien le toca pedirla le dice por qué y a quién; a quien la aprueba no le hace falta.
    $why = fn ($user): ?string => $this->actingAs($user)->getJson($this->api('/'.$other->publicId()))->assertOk()->json('approval_why');
    expect($why($marta))->toBe('En este negocio toda campaña necesita aprobación antes de salir. Pídesela a Camila Rojas.')
        ->and($why($this->owner))->toBeNull();
});

it('la lista que usa el calendario también dice cómo va cada aprobación', function () {
    $campaign = $this->apqCampaign();
    $this->apqAsk([$campaign]);
    $this->apqCampaign('Sin pedir');

    $rows = collect($this->actingAs($this->owner)->getJson($this->api('?basic=1&per_page=500'))->assertOk()->json('data'))->keyBy('name');
    expect($rows['Rebajas']['approval']['status'])->toBe('waiting')
        ->and($rows['Rebajas']['approval']['who'])->toBe('Laura')
        ->and($rows['Sin pedir']['approval'])->toBeNull();
});
