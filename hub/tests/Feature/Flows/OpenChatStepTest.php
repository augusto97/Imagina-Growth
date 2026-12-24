<?php

use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * «Con el chat abierto, como mensaje del chat» en el paso de WhatsApp de una automatización (0.94.0, docs/diseno/reglas-y-ritmo.md §7).
 * Cuándo y cómo sale se prueba en tests/Feature/Messaging/OpenChatMessageTest.php.
 */

uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota')); // jueves
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->wa = ($this->in)(function () {
        $wa = ChannelAccount::query()->where('channel', 'whatsapp')->firstOrFail();
        $wa->update(['external_id' => '1111', 'config' => ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'EAAB-de-prueba']]);

        return $wa->refresh();
    });
    $template = DB::table('templates')->where('workspace_id', $this->ws->id)->where('library_key', 'wa_second_purchase')->first();
    DB::table('templates')->where('id', $template->id)->update(['variables' => json_encode(['body' => ['1' => '{{ contacto.nombre }}']])]);
    DB::table('wa_templates')->where('id', $template->wa_template_id)->update(['channel_account_id' => $this->wa->id, 'components' => json_encode([['type' => 'BODY', 'text' => 'Hola {{1}}, ¿te ayudamos con algo?']])]);
    $this->tpl = 'tpl_'.$template->id;
});

function stepFlow(object $test, array $config): Flow
{
    return ($test->in)(function () use ($test, $config) {
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Segunda compra', 'trigger' => ['type' => 'event', 'event' => 'order.paid'], 'reentry_policy' => ['mode' => 'always'],
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w1', 'type' => 'send_whatsapp', 'config' => ['template_id' => $test->tpl, 'kind' => 'marketing'] + $config]],
                'edges' => [['from' => 'trigger', 'to' => 'w1']]]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow->refresh();
    });
}

it('viene apagado: solo el paso que lo tiene prendido lo pide', function (array $config, bool $asks) {
    $fake = FakeMessageDispatcher::install();
    stepFlow($this, $config);
    $this->flowEvent('order.paid', ['order_id' => '1', 'total' => '100000.00', 'currency' => 'COP']);
    expect($fake->dispatched)->toHaveCount(1)->and($fake->dispatched[0]->chatWhenOpen)->toBe($asks);
})->with(['sin decidir' => [[], false], 'apagado' => [['chat_when_open' => false], false], 'prendido' => [['chat_when_open' => true], true]]);

it('de punta a punta: con el chat abierto sale el texto en el chat y la automatización lo cuenta como enviado', function () {
    config(['igr-messaging.meta.graph_url' => 'https://graph.test', 'igr-messaging.links_url' => 'https://go.test']);
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.X']]])]);
    ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'contact_id' => $this->contact->id, 'status' => 'open',
        'last_inbound_at' => now()->subHours(14), 'last_message_at' => now()->subHours(14), 'window_expires_at' => now()->addHours(10)]));
    $flow = stepFlow($this, ['chat_when_open' => true]);
    $this->flowEvent('order.paid', ['order_id' => '1', 'total' => '100000.00', 'currency' => 'COP']);

    $sent = Http::recorded(fn ($r) => str_contains($r->url(), 'graph.test'))->map(fn (array $p): array => $p[0]->data())->values()->all();
    expect($sent)->toHaveCount(1)->and($sent[0]['type'])->toBe('text')->and($sent[0]['text']['body'])->toBe('Hola Ana, ¿te ayudamos con algo?');
    $message = ($this->in)(fn () => Message::query()->where('flow_id', $flow->id)->sole());
    expect($message->as_chat)->toBeTrue()->and($message->kind->value)->toBe('marketing')->and('tpl_'.$message->template_id)->toBe($this->tpl);
    expect(DB::table('flow_run_steps')->where('workspace_id', $this->ws->id)->where('node_id', 'w1')->pluck('outcome')->all())->toBe(['sent']);
});

it('el constructor sabe qué plantillas pueden salir como mensaje del chat', function () {
    $other = DB::table('templates')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->where('library_key', '!=', 'wa_second_purchase')->first();
    DB::table('wa_templates')->where('id', $other->wa_template_id)->update(['components' => json_encode([['type' => 'BODY', 'text' => 'Hola'], ['type' => 'BUTTONS', 'buttons' => [['type' => 'COPY_CODE', 'example' => 'X']]]])]);
    $templates = collect($this->actingAs($this->owner)->getJson($this->api('/options'))->assertOk()->json('templates'))->keyBy('library_key');
    expect($templates['wa_second_purchase']['chat_fits'])->toBeTrue()
        ->and($templates[$other->library_key]['chat_fits'])->toBeFalse()
        ->and($templates->firstWhere('channel', 'email')['chat_fits'])->toBeNull();
});
