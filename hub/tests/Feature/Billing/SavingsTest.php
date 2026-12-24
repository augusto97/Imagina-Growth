<?php

use App\Domain\Billing\Consumption\Savings\SavingGroups;
use App\Domain\Billing\Consumption\Savings\SavingRates;
use App\Domain\Billing\Consumption\Savings\SavingsReport;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use App\Domain\Segments\Definition\DefinitionValidator;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * «Cómo pagar menos» en Consumo (0.94.0, modulos.md M21, docs/diseno/reglas-y-ritmo.md §7): qué pasó, cuánto se ahorraría al mes y un botón que
 * lo hace. Ninguna cifra promete de más: la tarifa que menos ahorra, lo que de verdad cobró Meta y ningún mensaje en dos consejos.
 */

uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    $this->ws->forceFill(['currency' => 'COP'])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00:00', 'America/Bogota'));
    DB::table('fx_rates')->insert(['date' => '2026-09-01', 'base' => 'USD', 'quote' => 'COP', 'rate' => 4000, 'source' => 'open.er-api.com', 'fetched_at' => now()]);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->wa = ($this->in)(fn () => tap(ChannelAccount::query()->where('channel', 'whatsapp')->firstOrFail())->update(['identity' => '+573001112233']));
    $this->url = "/api/w/{$this->ws->publicId()}/consumption/savings";
    $this->tips = function (?object $user = null): array {
        SavingsReport::forget($this->ws);

        return collect($this->actingAs($user ?? $this->owner)->getJson($this->url)->assertOk()->json('tips'))->keyBy('key')->all();
    };
});

/** Personas de un país. @return list<string> */
function savingsPeople(object $test, int $n, array $attrs = []): array
{
    return ($test->in)(fn () => array_map(fn (): string => Contact::query()->create($attrs + ['workspace_id' => $test->ws->id, 'first_name' => 'Persona', 'country' => 'CO'])->id, range(1, $n)));
}

/** Un mensaje que le llegó a esa persona y Meta cobró. */
function savingsSent(object $test, string $contact, array $attrs = []): string
{
    $at = $attrs['created_at'] ?? now()->subDays(5);
    DB::table('messages')->insert(array_replace(['id' => $id = strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'contact_id' => $contact, 'channel_account_id' => $test->wa->id,
        'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'direction' => 'out', 'kind' => 'marketing', 'source_type' => 'campaign', 'campaign_id' => null, 'status' => 'delivered', 'sent_at' => $at,
        'delivered_at' => $at, 'cost_estimated' => 0.0125, 'cost_currency' => 'USD', 'created_at' => $at, 'updated_at' => $at], $attrs));

    return $id;
}

/** Lo que escribió la persona por ese número. */
function savingsWrote(object $test, string $contact, mixed $at, ?string $account = null): void
{
    savingsSent($test, $contact, ['direction' => 'in', 'channel_account_id' => $account ?? $test->wa->id, 'conversation_id' => strtoupper((string) Str::ulid()), 'source_type' => 'inbox', 'kind' => 'service',
        'status' => 'read', 'cost_estimated' => null, 'created_at' => $at]);
}

/** Una automatización encendida con un paso de WhatsApp de promoción cuya plantilla cabe en el chat. */
function savingsFlow(object $test, string $name = 'Segunda compra', array $config = [], bool $fits = true): Flow
{
    $template = DB::table('templates')->where('workspace_id', $test->ws->id)->where('library_key', $fits ? 'wa_second_purchase' : 'wa_vip_welcome')->first();
    DB::table('wa_templates')->where('id', $template->wa_template_id)->update(['channel_account_id' => $test->wa->id, 'components' => json_encode([['type' => 'BODY', 'text' => 'Hola, ¿te ayudamos con algo?'],
        ...($fits ? [] : [['type' => 'BUTTONS', 'buttons' => [['type' => 'PHONE_NUMBER', 'text' => 'Llamar', 'phone_number' => '+573001112233']]]])])]);

    return ($test->in)(function () use ($name, $config, $template) {
        $flow = app(SaveFlow::class)->handle(null, ['name' => $name, 'trigger' => ['type' => 'event', 'event' => 'order.paid'], 'reentry_policy' => ['mode' => 'always'],
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w1', 'type' => 'send_whatsapp', 'config' => ['template_id' => 'tpl_'.$template->id, 'kind' => 'marketing'] + $config]],
                'edges' => [['from' => 'trigger', 'to' => 'w1']]]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow->refresh();
    });
}

/** Lo que mandó el paso `w1` de esa automatización. */
function savingsStep(object $test, Flow $flow, string $contact, array $attrs = []): string
{
    return savingsSent($test, $contact, $attrs + ['source_type' => 'flow', 'flow_id' => $flow->id, 'idempotency_key' => 'run:'.Str::ulid().':w1:1']);
}

/** Un chat con esos mensajes: quién (`in`, `ai` o el ID de la persona), a los cuántos segundos y qué. */
function savingsChat(object $test, string $contact, array $lines, mixed $at = null, float $cost = 0.0085): void
{
    ($test->in)(function () use ($test, $contact, $lines, $at, $cost): void {
        $at = CarbonImmutable::parse($at ?? now()->subDays(3));
        $chat = Conversation::query()->firstOrCreate(['workspace_id' => $test->ws->id, 'channel_account_id' => $test->wa->id, 'contact_id' => $contact], ['status' => 'open']);
        foreach ($lines as [$who, $seconds, $payload]) {
            $when = $at->addSeconds($seconds);
            $message = new Message;
            $message->forceFill(['id' => strtoupper((string) Str::ulid($when)), 'workspace_id' => $test->ws->id, 'contact_id' => $contact, 'channel_account_id' => $test->wa->id, 'conversation_id' => $chat->id, 'channel' => 'whatsapp',
                'provider' => 'meta_cloud', 'direction' => $who === 'in' ? 'in' : 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'delivered', 'sent_at' => $when, 'delivered_at' => $when,
                'cost_estimated' => $who === 'in' ? null : $cost, 'cost_currency' => 'USD', 'payload' => is_array($payload) ? $payload : ['text' => $payload], 'created_at' => $when, 'updated_at' => $when])->save();
            if ($who !== 'in') {
                ConversationEvent::record($test->ws->id, $chat->id, 'message', $who, ['message' => $message->publicId(), 'type' => 'text']);
            }
        }
    });
}

it('sin mensajes, sin número oficial o con poca plata no hay nada que decir', function () {
    expect(($this->tips)())->toBe([]);

    // Poca plata: 26 promociones en el mes a quien nunca lee cuestan menos de un dólar.
    $people = savingsPeople($this, 13);
    foreach ($people as $contact) {
        foreach ([2, 9, 40] as $days) {
            savingsSent($this, $contact, ['created_at' => now()->subDays($days), 'campaign_id' => (string) Str::ulid()]);
        }
    }
    expect(($this->tips)())->toBe([]);

    // Las mismas en Venezuela sí pesan. Y por un número que no es el oficial, Meta no cobra.
    DB::table('contacts')->whereIn('id', $people)->update(['country' => 'VE']);
    DB::table('messages')->update(['cost_estimated' => 0.074]);
    expect(array_keys(($this->tips)()))->toBe(['never_read']);
    $this->wa->forceFill(['provider' => 'imagina_whats'])->save();
    expect(($this->tips)())->toBe([]);
});

it('con el chat abierto: cuenta lo que salió como plantilla a quien había escrito por ese número en las 24 horas anteriores', function () {
    $flow = savingsFlow($this);
    $sent = now()->subDays(6);
    $people = savingsPeople($this, 124);
    foreach (array_slice($people, 0, 120) as $contact) {
        savingsWrote($this, $contact, $sent->copy()->subHours(14));
        savingsStep($this, $flow, $contact, ['created_at' => $sent]);
    }
    $no = ['escribió hace más de un día' => fn (string $c) => savingsWrote($this, $c, $sent->copy()->subHours(30)), 'escribió después' => fn (string $c) => savingsWrote($this, $c, $sent->copy()->addMinutes(5)),
        'escribió por otro número' => fn (string $c) => savingsWrote($this, $c, $sent->copy()->subHours(2), (string) Str::ulid()), 'al filo de las 24 horas' => fn (string $c) => savingsWrote($this, $c, $sent->copy()->subMinutes(1437))];
    foreach (array_values($no) as $i => $wrote) {
        $wrote($people[120 + $i]);
        savingsStep($this, $flow, $people[120 + $i], ['created_at' => $sent]);
    }
    // Un aviso cuesta lo mismo de las dos formas, lo que ya salió por el chat no se cuenta y lo que no llegó no se cobró.
    savingsStep($this, $flow, $people[0], ['created_at' => $sent, 'kind' => 'utility', 'cost_estimated' => 0.0008]);
    savingsStep($this, $flow, $people[1], ['created_at' => $sent, 'as_chat' => 1, 'cost_estimated' => 0.0008]);
    savingsStep($this, $flow, $people[2], ['created_at' => $sent, 'status' => 'failed', 'delivered_at' => null]);

    $tip = ($this->tips)()['open_chat'];
    expect($tip['messages'])->toBe(120)
        ->and($tip['cost'])->toEqual(['usd' => 1.5, 'local' => 6000])
        // 120 × (0,0125 − 0,0020): desde el 1 de enero un mensaje del chat cuesta más, así que se ahorra menos que hoy.
        ->and($tip['saving'])->toEqual(['usd' => 1.2, 'local' => 5000])
        ->and($tip['rates'])->toEqual([['country' => 'CO', 'messages' => 120, 'from' => 0.0125, 'to' => 0.002, 'since' => '2027-01-01']])
        ->and($tip['flows'])->toBe([['id' => $flow->publicId(), 'name' => 'Segunda compra', 'messages' => 120, 'draft' => false]]);
});

it('con el chat abierto: solo de los pasos apagados cuya plantilla cabe, con la tarifa del país de cada persona', function () {
    $sent = now()->subDays(2);
    $flows = [savingsFlow($this, 'No cabe', fits: false), savingsFlow($this, 'Ya lo tiene', ['chat_when_open' => true]), savingsFlow($this, 'En pausa')];
    ($this->in)(fn () => $flows[2]->forceFill(['status' => Flow::PAUSED])->save());
    $mx = savingsPeople($this, 40, ['country' => 'MX']);
    $send = function (Flow $flow, string $contact, float $cost) use ($sent): void {
        savingsWrote($this, $contact, $sent->copy()->subHours(13));
        savingsStep($this, $flow, $contact, ['created_at' => $sent, 'cost_estimated' => $cost]);
    };
    foreach ($flows as $flow) {
        foreach ($mx as $contact) {
            $send($flow, $contact, 0.0397);
        }
    }
    expect(($this->tips)())->toBe([]);

    $flow = savingsFlow($this, 'Bienvenida');
    foreach ($mx as $contact) {
        $send($flow, $contact, 0.0397);
    }
    foreach (savingsPeople($this, 10, ['country' => null]) as $contact) {
        $send($flow, $contact, 0.0125); // sin país, el del negocio
    }
    $tip = ($this->tips)()['open_chat'];
    expect(collect($tip['rates'])->pluck('messages', 'country')->all())->toBe(['MX' => 40, 'CO' => 10])
        ->and($tip['rates'][0])->toEqual(['country' => 'MX', 'messages' => 40, 'from' => 0.0397, 'to' => 0.0085, 'since' => null])
        ->and($tip['saving']['usd'])->toEqual(1.3); // 40 × 0,0312 + 10 × 0,0105 = 1,353
});

it('el botón prende la opción y publica; lo que tiene cambios sin publicar no se toca', function () {
    [$one, $draft] = [savingsFlow($this, 'Uno'), savingsFlow($this, 'Con borrador')];
    $sent = now()->subDays(2);
    foreach (savingsPeople($this, 30, ['country' => 'VE']) as $contact) {
        savingsWrote($this, $contact, $sent->copy()->subHours(13));
        savingsStep($this, $one, $contact, ['created_at' => $sent, 'cost_estimated' => 0.074]);
        savingsStep($this, $draft, $contact, ['created_at' => $sent, 'cost_estimated' => 0.074]);
    }
    ($this->in)(fn () => app(SaveFlow::class)->saveDraft($draft, $draft->currentVersion()->graph));
    $ids = [$one->publicId(), $draft->publicId()];
    expect(collect(($this->tips)()['open_chat']['flows'])->pluck('draft', 'name')->all())->toEqual(['Uno' => false, 'Con borrador' => true]);

    // Quien solo mira no lo prende.
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Viewer))->postJson("{$this->url}/open_chat", ['flows' => $ids])->assertForbidden();
    $done = $this->actingAs($this->addMember($this->ws, WorkspaceRole::Marketing))->postJson("{$this->url}/open_chat", ['flows' => $ids])->assertOk()->json();
    expect($done['changed'])->toBe([['id' => $one->publicId(), 'name' => 'Uno']])
        ->and($done['skipped'][0]['name'])->toBe('Con borrador')->and($done['skipped'][0]['reason'])->toContain('sin publicar');
    ($this->in)(function () use ($one, $draft): void {
        expect($one->refresh()->currentVersion()->parsed()->node('w1')['config']['chat_when_open'])->toBeTrue()->and($one->draftVersion())->toBeNull()
            ->and($draft->refresh()->currentVersion()->parsed()->node('w1')['config'])->not->toHaveKey('chat_when_open');
    });
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'flow.open_chat_on')->pluck('subject_id')->all())->toBe([$one->id]);
    // Ya no lo propone para la que lo tiene, sin esperar a que se venza la caché.
    expect(collect($this->actingAs($this->owner)->getJson($this->url)->json('tips'))->firstWhere('key', 'open_chat')['flows'])->toHaveCount(1);
});

it('lo que Meta no cobró no se promete', function (array $costs, string $month, ?int $pct, float $saving) {
    $people = savingsPeople($this, 20, ['country' => 'VE']);
    foreach ($people as $contact) {
        foreach ([3, 40, 45] as $days) { // 40 y 45 días atrás es noviembre
            savingsSent($this, $contact, ['created_at' => now()->subDays($days), 'campaign_id' => (string) Str::ulid(), 'cost_estimated' => 0.074]);
        }
    }
    foreach ($costs as $of => $cost) {
        DB::table('wa_meta_costs')->insert(['workspace_id' => $this->ws->id, 'phone' => '573001112233', 'month' => $of, 'messages' => 40, 'cost' => $cost, 'currency' => 'USD', 'synced_at' => now()]);
    }
    $data = tap($this->actingAs($this->owner)->getJson($this->url)->assertOk())->json();
    expect($data['meta_check'])->toBe($pct === null ? null : ['month' => $month, 'pct' => $pct])
        ->and($data['tips'][0]['saving']['usd'])->toEqual($saving); // 20 × 0,074 = 1,48 al mes
})->with([
    'Meta todavía no lo ha dicho' => [[], '', null, 1.4],
    'cobró lo mismo' => [['2026-11' => 2.96], '', null, 1.4],
    'cobró más' => [['2026-11' => 3.5], '', null, 1.4],
    'cobró el 80 % en el mes que cerró' => [['2026-11' => 2.368, '2026-12' => 0.1], '2026-11', 80, 1.1],
    'un número nuevo: el mes que va' => [['2026-12' => 1.332], '2026-12', 90, 1.3],
    'no muestra el costo' => [['2026-11' => null], '', null, 1.4],
]);

it('quien nunca lee: el consejo, el costo y el grupo son las mismas personas', function () {
    $people = savingsPeople($this, 26, ['country' => 'VE']);
    foreach ($people as $contact) {
        foreach ([4, 11, 60] as $days) {
            savingsSent($this, $contact, ['created_at' => now()->subDays($days), 'campaign_id' => (string) Str::ulid(), 'cost_estimated' => 0.074]);
        }
    }
    // Los que sí: uno leyó, otro tocó, otro respondió, otro escribió, otro compró y a otro solo le han llegado dos.
    [$read, $clicked, $replied, $wrote, $bought, $two] = array_slice($people, 20);
    foreach (['read_at' => $read, 'clicked_at' => $clicked, 'replied_at' => $replied] as $column => $contact) {
        DB::table('messages')->where('contact_id', $contact)->limit(1)->update([$column => now()->subDays(50)]);
    }
    savingsWrote($this, $wrote, now()->subDays(20));
    DB::table('contacts')->where('id', $bought)->update(['last_order_at' => now()->subDays(10), 'orders_count' => 1]);
    DB::table('orders')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'contact_id' => $bought, 'external_id' => '1', 'number' => '1', 'status' => 'completed', 'is_paid' => true,
        'currency' => 'COP', 'total' => 1000, 'created_at' => now()->subDays(10), 'updated_at' => now()]);
    DB::table('messages')->where('contact_id', $two)->orderBy('created_at')->limit(1)->delete();

    $tip = ($this->tips)()['never_read'];
    expect($tip['people'])->toBe(20)->and($tip['messages'])->toBe(40)->and($tip['cost'])->toEqual(['usd' => 2.96, 'local' => 11840])
        ->and($tip['saving'])->toEqual(['usd' => 2.9, 'local' => 11000])->and($tip['group'])->toBeNull();

    $consents = DB::table('contact_consents')->get()->toJson();
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Agent))->postJson("{$this->url}/never_read")->assertForbidden();
    $group = $this->actingAs($this->owner)->postJson("{$this->url}/never_read")->assertOk()->json('group');
    $segment = ($this->in)(fn () => Segment::query()->where('is_system', false)->sole());
    expect($group)->toBe(['id' => $segment->publicId(), 'name' => 'No leen tus WhatsApp'])
        ->and(DB::table('segment_memberships')->where('segment_id', $segment->id)->orderBy('contact_id')->pluck('contact_id')->all())->toBe(collect($people)->take(20)->sort()->values()->all());
    // No borra a nadie ni le cambia el permiso, y otra vez es el mismo grupo aunque le hayan cambiado el nombre.
    expect(DB::table('contact_consents')->get()->toJson())->toBe($consents)->and(DB::table('contacts')->whereIn('id', $people)->whereNull('deleted_at')->count())->toBe(26);
    ($this->in)(fn () => $segment->update(['name' => 'Los que no leen']));
    expect($this->postJson("{$this->url}/never_read")->assertOk()->json('group'))->toBe(['id' => $segment->publicId(), 'name' => 'Los que no leen'])
        ->and(($this->tips)()['never_read']['group'])->toBe(['id' => $segment->publicId(), 'name' => 'Los que no leen']);
});

it('quien ya leyó el correo: solo si lo leyó antes y en los tres días anteriores, y sin contar a quien ya está en el otro consejo', function () {
    $sent = now()->subDays(6);
    $email = fn (string $contact, array $attrs) => savingsSent($this, $contact, $attrs + ['channel' => 'email', 'channel_account_id' => null, 'cost_estimated' => 0.0001, 'campaign_id' => (string) Str::ulid(), 'created_at' => $sent->copy()->subDays(6)]);
    $whatsapp = fn (string $contact, array $attrs = []) => savingsSent($this, $contact, $attrs + ['campaign_id' => (string) Str::ulid(), 'cost_estimated' => 0.074, 'created_at' => $sent, 'read_at' => $sent]);
    $people = savingsPeople($this, 16, ['country' => 'VE']);
    foreach ($people as $contact) {
        $email($contact, ['opened_at' => $sent->copy()->subDay()]);
        $whatsapp($contact);
    }
    [$early, $after, $clicks, $auto, $never] = savingsPeople($this, 5, ['country' => 'VE']);
    $email($early, ['opened_at' => $sent->copy()->subDays(4)]);
    $email($after, ['opened_at' => $sent->copy()->addHour()]);
    $email($clicks, ['clicked_at' => $sent->copy()->subHours(2)]);
    $whatsapp($clicks, ['created_at' => now()->subDays(70), 'clicked_at' => now()->subDays(70)]);
    $email($auto, ['opened_at' => $sent->copy()->subDay(), 'campaign_id' => null, 'source_type' => 'flow']); // el de una automatización dice otra cosa
    foreach ([$early, $after, $clicks, $auto] as $contact) {
        $whatsapp($contact);
    }
    $email($never, ['opened_at' => $sent->copy()->subDay()]);
    foreach ([6, 12, 18] as $days) {
        $whatsapp($never, ['created_at' => now()->subDays($days), 'read_at' => null]);
    }
    $tips = ($this->tips)();
    expect($tips['email_readers']['people'])->toBe(16)->and($tips['email_readers']['messages'])->toBe(16)->and($tips['email_readers']['saving']['usd'])->toEqual(1.1)
        ->and($tips)->not->toHaveKey('never_read'); // una sola persona es poca plata, y no se suma a este

    $group = $this->actingAs($this->owner)->postJson("{$this->url}/email_readers")->assertOk()->json('group');
    expect($group['name'])->toBe('Ya leyeron tu correo y no responden por WhatsApp');
});

it('las condiciones de los grupos se guardan tal cual: así se reconoce el que ya existe', function (string $key) {
    $definition = SavingGroups::definition($key);
    expect(($this->in)(fn () => app(DefinitionValidator::class)->validate($definition)))->toEqual($definition);
})->with([SavingGroups::NEVER_READ, SavingGroups::EMAIL_READERS]);

it('respuestas en varios mensajes: solo las seguidas del mismo autor, de texto y que caben en una', function () {
    [$ana, $luis] = [$this->addMember($this->ws, WorkspaceRole::Agent), $this->addMember($this->ws, WorkspaceRole::Agent)];
    [$contact] = savingsPeople($this, 1, ['country' => 'MX']);
    $day = now()->subDays(4)->startOfDay();
    for ($i = 0; $i < 70; $i++) { // 70 veces, tres mensajes seguidos: sobran 140
        savingsChat($this, $contact, [['in', 0, 'Hola'], [$ana->id, 20, 'Hola, buenos días'], [$ana->id, 30, 'Sí lo tenemos'], [$ana->id, 45, '¿A qué ciudad va?']], $day->copy()->addMinutes($i * 15));
    }
    $n = 0;
    foreach ([
        'la persona escribió en medio' => [[$ana->id, 0, 'Sí'], ['in', 5, '¿Cuánto vale?'], [$ana->id, 10, '$50.000']],
        'otra persona del equipo' => [[$ana->id, 0, 'Ya te ayudan'], [$luis->id, 10, 'Hola, soy Luis']],
        'mucho después' => [[$ana->id, 0, 'Listo'], [$ana->id, 200, 'Se me olvidaba: llega mañana']],
        'una foto' => [[$ana->id, 0, 'Este es'], [$ana->id, 10, ['text' => 'Azul', 'media' => ['type' => 'image', 'url' => 'https://x.test/a.jpg']]]],
        'no cabe en uno' => [[$ana->id, 0, str_repeat('a', 4000)], [$ana->id, 10, str_repeat('b', 200)]],
        'un mensaje automático' => [['system', 0, 'Te respondemos en un momento'], ['system', 5, 'Nuestro horario es de 8 a 6']],
    ] as $lines) {
        savingsChat($this, $contact, $lines, now()->subDays(8)->addHours($n++));
    }
    $tip = ($this->tips)()['split_replies'];
    expect($tip['messages'])->toBe(140)->and($tip['people'])->toBe(1)->and($tip['agent'])->toBe(0)
        ->and($tip['saving']['usd'])->toEqual(1.1)->and($tip['told_at'])->toBeNull() // 140 × 0,0085 = 1,19
        ->and($tip['rates'])->toEqual([['country' => 'MX', 'messages' => 140, 'from' => 0.0085, 'to' => 0, 'since' => null]]);

    // Se le cuenta a quien lo hace, una vez.
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Marketing))->postJson("{$this->url}/split_replies")->assertForbidden();
    expect($this->actingAs($this->owner)->postJson("{$this->url}/split_replies")->assertOk()->json('told'))->toBe(1);
    $notice = Notice::withoutWorkspaceScope()->where('user_id', $ana->id)->sole();
    expect($notice->title)->toBe('Si cabe en un mensaje, mándalo en uno')->and($notice->body)->toContain('salieron 140 de más')
        ->and(Notice::withoutWorkspaceScope()->where('user_id', $luis->id)->exists())->toBeFalse();
    expect($this->postJson("{$this->url}/split_replies")->json('told'))->toBe(0)->and(($this->tips)()['split_replies']['told_at'])->not->toBeNull();
});

it('respuestas en varios mensajes: las que entran en los gratis del mes no suman, y las del agente se dicen aparte', function () {
    [$contact] = savingsPeople($this, 1, ['country' => 'AR']);
    $day = now()->subDays(4)->startOfDay();
    for ($i = 0; $i < 100; $i++) {
        savingsChat($this, $contact, [['in', 0, 'Hola'], ['ai', 5, 'Hola'], ['ai', 9, 'Te comunico con una persona']], $day->copy()->addMinutes($i * 10), $i < 75 ? 0.0 : 0.026);
    }
    // Sobraban 100 y Meta solo cobró 50: el ahorro es de 50.
    $tip = ($this->tips)()['split_replies'];
    expect($tip['messages'])->toBe(50)->and($tip['cost']['usd'])->toEqual(1.3)->and($tip['agent'])->toBe(50)->and($tip['people'])->toBe(0);
    expect($this->actingAs($this->owner)->postJson("{$this->url}/split_replies")->json('told'))->toBe(0);
});

it('una tarifa nueva cuenta desde que falta un mes, y se toma la que menos ahorra', function () {
    expect((new SavingRates(CarbonImmutable::parse('2026-11-20')))->change('CO', 'marketing', 'service'))->toEqual(['from' => 0.0125, 'to' => 0.0008, 'since' => null])
        ->and((new SavingRates(CarbonImmutable::parse('2026-12-05')))->change('CO', 'marketing', 'service'))->toEqual(['from' => 0.0125, 'to' => 0.002, 'since' => '2027-01-01'])
        ->and((new SavingRates(CarbonImmutable::parse('2027-01-02')))->change('CO', 'marketing', 'service'))->toEqual(['from' => 0.0125, 'to' => 0.002, 'since' => null])
        // Al revés: lo que sobra va a costar más, y se cuenta con lo de hoy.
        ->and((new SavingRates(CarbonImmutable::parse('2026-12-05')))->change('CO', 'service', null))->toEqual(['from' => 0.0008, 'to' => 0.0, 'since' => null]);
});

it('la campaña nueva puede nacer con un grupo por fuera', function () {
    $group = $this->actingAs($this->owner)->postJson("{$this->url}/never_read")->assertOk()->json('group.id');
    $campaign = $this->postJson("/api/w/{$this->ws->publicId()}/campaigns", ['name' => 'Enero', 'channel' => 'whatsapp', 'segments_exclude' => [$group]])->assertCreated()->json();
    expect($campaign['audience']['segments_exclude'])->toBe([$group])->and($campaign['audience']['all_contacts'])->toBeFalse();
    $this->postJson("/api/w/{$this->ws->publicId()}/campaigns", ['name' => 'Enero', 'channel' => 'whatsapp', 'segments_exclude' => ['sg_01ARZ3NDEKTSV4RRFFQ69G5FAV']])->assertStatus(422);
});
