<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Messaging\Models\ChannelAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Campaigns\CampaignFixtures;

uses(CampaignFixtures::class);

/*
 * La lista de campañas no se vuelve lenta con el tiempo (0.84.0, modulos.md M10): viene por páginas, filtra y busca en el
 * servidor, solo calcula lo que se ve y lo de una campaña cerrada (ya pasó la ventana de respuestas) no se repite en cada
 * visita. Con 30 campañas de 10.000 personas tardaba 20 segundos.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    $this->campaignWorkspace();
    $this->wa = $this->inWs(fn () => ChannelAccount::query()->where('channel', 'whatsapp')->firstOrFail());
    // Una campaña que salió hace `$days` días (o en el estado que se diga).
    $this->make = fn (string $name, array $cols = [], int $days = 0) => $this->inWs(function () use ($name, $cols, $days) {
        $at = now()->subDays($days);
        $campaign = Campaign::query()->create($cols + ['workspace_id' => $this->ws->id, 'name' => $name, 'channel' => 'whatsapp', 'status' => 'sent',
            'audience' => ['segments_include' => []], 'started_at' => ($cols['status'] ?? 'sent') === 'sent' ? $at : null,
            'finished_at' => ($cols['status'] ?? 'sent') === 'sent' ? $at : null]);
        DB::table('campaigns')->where('id', $campaign->id)->update(['updated_at' => $at]);

        return $campaign->refresh();
    });
    $this->message = function (Campaign $campaign, $contact, string $direction, mixed $at): void {
        $out = $direction === 'out';
        $id = strtoupper((string) Str::ulid());
        DB::table('messages')->insert(['id' => $id, 'workspace_id' => $this->ws->id, 'contact_id' => $contact->id,
            'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'direction' => $direction,
            'kind' => $out ? 'marketing' : 'service', 'source_type' => $out ? 'campaign' : 'inbox', 'status' => $out ? 'delivered' : 'received',
            'campaign_id' => $out ? $campaign->id : null, 'sent_at' => $out ? $at : null, 'delivered_at' => $out ? $at : null, 'created_at' => $at, 'updated_at' => $at]);
        if ($out) {
            DB::table('campaign_recipients')->insert(['workspace_id' => $this->ws->id, 'campaign_id' => $campaign->id, 'contact_id' => $contact->id,
                'status' => 'sent', 'message_id' => $id, 'created_at' => $at, 'updated_at' => $at]);
        }
    };
    $this->get = fn (string $query = '') => $this->actingAs($this->owner)->getJson($this->api($query))->assertOk();
    // Las consultas que hace una visita a la lista: `[sql, valores]`.
    $this->queries = function (string $query = ''): array {
        $seen = [];
        DB::listen(function ($e) use (&$seen) {
            $seen[] = [$e->sql, array_map(strval(...), array_filter($e->bindings, is_scalar(...)))];
        });
        ($this->get)($query);

        return $seen;
    };
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('viene por páginas, con cuántas hay en cada grupo', function () {
    for ($i = 1; $i <= 21; $i++) {
        ($this->make)("Enviada $i", [], $i + 20);
    }
    ($this->make)('Saliendo', ['status' => 'sending', 'started_at' => now()]);
    ($this->make)('Para enero', ['status' => 'scheduled', 'send_at' => now()->addDays(20)]);
    ($this->make)('Por correo', ['status' => 'draft', 'channel' => 'email']);
    ($this->make)('Ya no', ['status' => 'cancelled']);

    $first = ($this->get)();
    expect($first->json('data'))->toHaveCount(20)
        ->and($first->json('data.0.name'))->toBe('Saliendo')
        ->and($first->json('meta.total'))->toBe(25)
        ->and($first->json('meta.page'))->toBe(1)
        ->and($first->json('meta.per_page'))->toBe(20)
        ->and($first->json('meta.counts'))->toBe(['all' => 25, 'active' => 2, 'draft' => 1, 'sent' => 21, 'cancelled' => 1, 'archived' => 0])
        ->and($first->json('meta.channels'))->toBe(['whatsapp', 'email']);

    $second = ($this->get)('?page=2');
    expect($second->json('data'))->toHaveCount(5)
        ->and(collect($first->json('data'))->pluck('id')->intersect(collect($second->json('data'))->pluck('id')))->toBeEmpty();

    $sent = ($this->get)('?group=sent&page=2');
    expect($sent->json('meta.total'))->toBe(21)->and($sent->json('data.*.name'))->toBe(['Enviada 21']);
    // El canal cambia los conteos (como el filtro de la pantalla).
    $email = ($this->get)('?channel=email');
    expect($email->json('data.*.name'))->toBe(['Por correo'])->and($email->json('meta.counts.all'))->toBe(1)
        ->and($email->json('meta.channels'))->toBe(['whatsapp', 'email']);
});

it('busca en el servidor por nombre, mensaje o grupo, sin tildes', function () {
    $vip = $this->segmentOf('Compraron cerámica', []);
    $other = $this->segmentOf('Suscritos', []);
    $tpl = $this->template('whatsapp', 'Aviso de reposición');
    $b = $this->template('whatsapp', 'Versión corta');
    ($this->make)('Navidad en la tienda', ['audience' => ['segments_include' => [$vip->publicId()], 'segments_exclude' => [$other->publicId()]]]);
    ($this->make)('Lo de siempre', ['template_id' => substr($tpl, 4)]);
    ($this->make)('Prueba de dos', ['variants' => [['key' => 'A', 'template_id' => $tpl, 'weight' => 50], ['key' => 'B', 'template_id' => $b, 'weight' => 50]]]);
    ($this->make)('100 % algodón');

    $names = fn (string $q) => collect(($this->get)('?q='.urlencode($q))->json('data'))->pluck('name')->sort()->values()->all();
    expect($names('navidad'))->toBe(['Navidad en la tienda'])
        ->and($names('CERAMICA'))->toBe(['Navidad en la tienda'])
        // A quien se deja por fuera no es a quién va.
        ->and($names('suscritos'))->toBe([])
        ->and($names('reposicion'))->toBe(['Lo de siempre', 'Prueba de dos'])
        ->and($names('version corta'))->toBe(['Prueba de dos'])
        ->and($names('100 %'))->toBe(['100 % algodón'])
        ->and($names('nada de esto'))->toBe([]);
});

it('solo calcula las campañas de la página y las del mes', function () {
    $old = ($this->make)('Muy vieja', [], 200);
    for ($i = 1; $i <= 20; $i++) {
        ($this->make)("Reciente $i", [], $i + 40);
    }

    $mentions = collect(($this->queries)())->filter(fn (array $q) => preg_match('/`?(messages|campaign_recipients|orders)`?/', $q[0]) === 1 && in_array($old->id, $q[1], true));
    expect($mentions->all())->toBe([]);

    // En su página sí.
    expect(collect(($this->queries)('?page=2'))->contains(fn (array $q) => str_contains($q[0], 'campaign_recipients') && in_array($old->id, $q[1], true)))->toBeTrue();
});

it('lo de una campaña cerrada no se vuelve a calcular en cada visita; lo de una reciente, sí a los pocos minutos', function () {
    $closed = ($this->make)('Cerrada', [], 40);
    $fresh = ($this->make)('De ayer', [], 1);
    $ana = $this->contact('Ana');
    $beto = $this->contact('Beto');
    foreach ([$closed, $fresh] as $c) {
        ($this->message)($c, $ana, 'out', $c->started_at);
        ($this->message)($c, $beto, 'out', $c->started_at);
        ($this->message)($c, $ana, 'in', $c->started_at->copy()->addHour());
    }
    $replied = fn () => collect(($this->get)()->json('data'))->mapWithKeys(fn (array $r) => [$r['name'] => [$r['money']['replied'], $r['delivery']['sent']]])->all();

    expect($replied())->toEqual(['Cerrada' => [1, 2], 'De ayer' => [1, 2]]);
    $again = collect(($this->queries)());
    expect($again->filter(fn (array $q) => str_contains($q[0], 'messages') && in_array($closed->id, $q[1], true))->all())->toBe([])
        ->and($again->filter(fn (array $q) => str_contains($q[0], 'campaign_recipients') && in_array($closed->id, $q[1], true))->all())->toBe([]);

    // Beto respondió a la de ayer: a los pocos minutos se ve.
    ($this->message)($fresh, $beto, 'in', now()->subMinute());
    CarbonImmutable::setTestNow(now()->addMinutes(6));
    expect($replied())->toEqual(['Cerrada' => [1, 2], 'De ayer' => [2, 2]]);
});

it('lo que se está enviando se cuenta al momento', function () {
    $live = ($this->make)('Saliendo', ['status' => 'sending', 'started_at' => now()->subHour()]);
    ($this->message)($live, $this->contact('Ana'), 'out', now()->subMinutes(30));
    expect(($this->get)()->json('data.0.delivery.sent'))->toBe(1);
    ($this->message)($live, $this->contact('Beto'), 'out', now()->subMinutes(20));
    expect(($this->get)()->json('data.0.delivery.sent'))->toBe(2);
});

it('sin cifras trae hasta 500 y no toca los mensajes (el calendario y «Repetir una campaña»)', function () {
    for ($i = 1; $i <= 25; $i++) {
        ($this->make)("Enviada $i", [], $i);
    }
    $seen = ($this->queries)('?basic=1&per_page=500');
    expect(collect($seen)->filter(fn (array $q) => preg_match('/from `(messages|campaign_recipients|orders)`/', $q[0]) === 1)->all())->toBe([]);

    $res = ($this->get)('?basic=1&per_page=500');
    expect($res->json('data'))->toHaveCount(25)->and($res->json('meta'))->toBe(['total' => 25, 'page' => 1, 'per_page' => 500])
        ->and($res->json('data.0'))->not->toHaveKeys(['money', 'delivery']);
    expect(($this->get)('?basic=1&group=sent&per_page=3')->json('data.*.name'))->toBe(['Enviada 1', 'Enviada 2', 'Enviada 3']);
    // Con cifras, a lo más 50 por página.
    $this->actingAs($this->owner)->getJson($this->api('?per_page=500'))->assertUnprocessable();
});
