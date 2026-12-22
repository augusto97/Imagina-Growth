<?php

use App\Domain\Agency\Portable\PortableGraph;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Graph\GraphValidator;
use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpRoute;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Segments\OneByOne\OneByOneReach;
use App\Domain\Services\Leads\Assistant\LeadReach;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * 0.77.0 (modulos.md M09): con varios números de WhatsApp, el paso de una automatización puede decir desde cuál sale. Los
 * demás que mandan plantillas (seguimiento, «Escribirles uno por uno», leads y la bandeja) nunca usan una de otra cuenta.
 */

uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota')); // jueves
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    [$this->main, $this->second] = ($this->in)(function () {
        $main = ChannelAccount::query()->where('channel', 'whatsapp')->firstOrFail();
        $main->update(['display_name' => 'Ventas', 'external_id' => '1111', 'config' => ['waba_id' => 'waba-1', 'access_token' => 'EAAB-uno']]);
        $second = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Soporte', 'status' => 'active',
            'quality_rating' => 'GREEN', 'is_default' => false, 'external_id' => '3333', 'config' => ['waba_id' => 'waba-2', 'access_token' => 'EAAB-dos']]);

        return [$main, $second];
    });
});

/** Deja la plantilla de esa clave aprobada en ese número; devuelve su ID público. */
function keyOnNumber(object $test, string $key, ChannelAccount $account): string
{
    $find = fn () => DB::table('templates')->where('workspace_id', $test->ws->id)->where('library_key', $key)->where('channel', 'whatsapp')->first();
    if ($find() === null) {
        DB::table('templates')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'name' => $key, 'category' => 'marketing', 'library_key' => $key,
            'status' => 'ready', 'wa_template_id' => $test->approvedWaTemplate($key), 'created_at' => now(), 'updated_at' => now()]);
    }
    $row = $find();
    DB::table('templates')->where('id', $row->id)->update(['variables' => json_encode(['body' => ['1' => '{{ contacto.nombre }}']])]); // sin ella no se publica (0.78.0)
    DB::table('wa_templates')->where('id', $row->wa_template_id)->update(['channel_account_id' => $account->id, 'components' => json_encode([['type' => 'BODY', 'text' => 'Hola {{1}}']])]);

    return 'tpl_'.$row->id;
}

/** Un chat de WhatsApp de esa persona con las 24 horas ya cerradas. */
function closedChat(object $test, ChannelAccount $account): Conversation
{
    return ($test->in)(fn () => Conversation::query()->create(['workspace_id' => $test->ws->id, 'channel_account_id' => $account->id, 'contact_id' => $test->contact->id, 'status' => 'open',
        'last_inbound_at' => now()->subDays(3), 'last_message_at' => now()->subDays(3), 'window_expires_at' => now()->subDays(2)]));
}

/** @return array<string, list<string>> */
function stepIssues(object $test, array $config): array
{
    return ($test->in)(fn () => app(GraphValidator::class)->validate(Graph::fromArray(['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w1', 'type' => 'send_whatsapp', 'config' => $config + ['kind' => 'marketing']]],
        'edges' => [['from' => 'trigger', 'to' => 'w1']]]), $test->ws->id));
}

it('el constructor ofrece los números y exige que la plantilla esté aprobada en el elegido', function () {
    $tpl = keyOnNumber($this, 'wa_second_purchase', $this->main);
    $numbers = $this->actingAs($this->owner)->getJson($this->api('/options'))->assertOk()->json('whatsapp_numbers');
    expect(array_column($numbers, 'id'))->toBe([$this->main->publicId(), $this->second->publicId()]);

    // Sin elegir (las automatizaciones de siempre) y con el número donde está aprobada: sin problemas.
    expect(stepIssues($this, ['template_id' => $tpl]))->not->toHaveKey('w1')
        ->and(stepIssues($this, ['template_id' => $tpl, 'channel_account_id' => $this->main->publicId()]))->not->toHaveKey('w1');
    expect(stepIssues($this, ['template_id' => $tpl, 'channel_account_id' => $this->second->publicId()])['w1'][0] ?? '')->toContain('aprobada en «Ventas», no en «Soporte»');
    expect(stepIssues($this, ['template_id' => $tpl, 'channel_account_id' => 'cha_'.strtoupper((string) Str::ulid())])['w1'][0] ?? '')->toContain('ya no está conectado');

    // En qué va en cada número, para el panel del paso.
    $states = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/templates/{$tpl}/whatsapp/numbers")->assertOk()->json('data');
    expect(array_column($states, 'status', 'name'))->toBe(['Ventas' => 'APPROVED', 'Soporte' => null]);
    // El número de otro negocio no se ve ni sirve.
    $other = $this->workspaceFor($this->userWith2fa());
    $this->getJson("/api/w/{$other->publicId()}/templates/{$tpl}/whatsapp/numbers")->assertNotFound();
});

it('el paso manda el número elegido; sin elección, el despachador decide', function (bool $chosen) {
    $fake = FakeMessageDispatcher::install();
    $tpl = keyOnNumber($this, 'wa_second_purchase', $this->second);
    $flow = ($this->in)(function () use ($tpl, $chosen) {
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Gracias', 'trigger' => ['type' => 'event', 'event' => 'order.paid'], 'reentry_policy' => ['mode' => 'always'],
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w1', 'type' => 'send_whatsapp', 'config' => ['template_id' => $tpl, 'kind' => 'marketing'] + ($chosen ? ['channel_account_id' => $this->second->publicId()] : [])]],
                'edges' => [['from' => 'trigger', 'to' => 'w1']]]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow->refresh();
    });
    $this->flowEvent('order.paid', ['order_id' => '1', 'total' => '100000.00', 'currency' => 'COP']);

    expect($flow->status)->toBe('active')->and($fake->dispatched)->toHaveCount(1)
        ->and($fake->dispatched[0]->channelAccountId)->toBe($chosen ? $this->second->id : null);
})->with(['elegido' => true, 'automático' => false]);

it('el número elegido no viaja a otro negocio', function () {
    $warnings = [];
    $clean = PortableGraph::clean(['nodes' => [['id' => 'w1', 'type' => 'send_whatsapp', 'config' => ['template_key' => 'wa_x', 'channel_account_id' => 'cha_1']]], 'edges' => []], $warnings);
    expect($clean['nodes'][0]['config'])->toBe(['template_key' => 'wa_x']);
});

it('«Escribirles uno por uno», los leads y el seguimiento no usan una plantilla de otra cuenta', function () {
    keyOnNumber($this, 'wa_reactivation', $this->main);
    $chat = closedChat($this, $this->second);
    $rules = ['paid_templates' => true, 'other_channels' => false];

    // El chat es por «Soporte», donde no está aprobada: uno por uno sale por «Ventas» (en un chat de ese número).
    $route = ($this->in)(fn () => OneByOneReach::route($this->ws->id, $this->contact));
    expect($route['mode'])->toBe('template')->and($route['account']->id)->toBe($this->main->id)->and($route['conversation'])->toBeNull();
    $follow = ($this->in)(fn () => FollowUpRoute::pick($this->ws, $chat, $this->contact, $rules, CarbonImmutable::now()));
    expect($follow->via)->toBeNull()->and($follow->reason)->toBe('no_template');

    // Aprobada en «Soporte»: por su chat, como siempre.
    keyOnNumber($this, 'wa_reactivation', $this->second);
    $route = ($this->in)(fn () => OneByOneReach::route($this->ws->id, $this->contact));
    expect($route['account']->id)->toBe($this->second->id)->and($route['conversation']?->id)->toBe($chat->id);
    $follow = ($this->in)(fn () => FollowUpRoute::pick($this->ws, $chat, $this->contact, $rules, CarbonImmutable::now()));
    expect($follow->via)->toBe(FollowUpRoute::TEMPLATE)->and($follow->account?->id)->toBe($this->second->id);
});

it('la respuesta a un lead fuera de las 24 horas no se queda pegada al chat de un número sin la plantilla', function () {
    keyOnNumber($this, 'wa_lead_followup', $this->main);
    closedChat($this, $this->second);
    $reach = ($this->in)(fn () => LeadReach::for($this->ws->id, $this->contact));
    expect($reach['mode'])->toBe('template')->and($reach['conversation'])->toBeNull();

    keyOnNumber($this, 'wa_lead_followup', $this->second);
    expect(($this->in)(fn () => LeadReach::for($this->ws->id, $this->contact))['conversation']?->channel_account_id)->toBe($this->second->id);
});

it('la bandeja ofrece en cada chat solo las plantillas que se pueden enviar por su número', function () {
    DB::table('templates')->where('workspace_id', $this->ws->id)->update(['status' => 'archived']);
    foreach (['ventas' => $this->main, 'soporte' => $this->second] as $name => $account) {
        $wa = $this->approvedWaTemplate($name);
        DB::table('wa_templates')->where('id', $wa)->update(['channel_account_id' => $account->id]);
        DB::table('templates')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'name' => $name, 'category' => 'utility', 'status' => 'ready',
            'wa_template_id' => $wa, 'created_at' => now(), 'updated_at' => now()]);
    }
    $chat = closedChat($this, $this->second);
    $url = "/api/w/{$this->ws->publicId()}/inbox/templates";
    expect($this->actingAs($this->owner)->getJson($url)->assertOk()->json('data.*.name'))->toEqualCanonicalizing(['ventas', 'soporte'])
        ->and($this->getJson($url.'?conversation='.$chat->publicId())->assertOk()->json('data.*.name'))->toBe(['soporte']);
});
