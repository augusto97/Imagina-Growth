<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Webhooks\Models\WebhookDelivery;
use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Domain\Webhooks\Support\SubscriptionIndex;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/../Cases/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * Los avisos de los casos a otro sistema (0.94.0, docs/api-publica.md §9): salen con lo que el cliente también ve cambiar (su número, de qué es, en qué
 * va y sus fechas), nunca con lo que alguien escribió. Lo que el equipo hace para sí no avisa.
 */

beforeEach(function () {
    casSetup($this);
    $this->got = [];
    Http::fake(function (HttpRequest $r) {
        if (str_starts_with($r->url(), 'https://hooks.')) {
            $this->got[parse_url($r->url(), PHP_URL_HOST)][] = $r->body();

            return Http::response('ok');
        }

        return null; // ClickHouse, de verdad
    });
    foreach (['hooks.simple.test' => false, 'hooks.completo.test' => true] as $host => $pii) {
        casIn($this, fn () => WebhookSubscription::query()->create(['workspace_id' => $this->ws->id, 'name' => $host, 'url' => 'https://'.$host.'/x', 'events' => ['case.*'], 'include_pii' => $pii,
            'secret' => 'whsec_prueba', 'status' => 'active', 'consecutive_failures' => 0]));
    }
    SubscriptionIndex::forget($this->ws->id);
    /** @return list<array{0: string, 1: array<string, mixed>}> lo que llegó desde la última vez, y lo olvida */
    $this->news = function (string $host = 'hooks.simple.test'): array {
        $news = array_map(fn (string $body): array => (array) json_decode($body, true), $this->got[$host] ?? []);
        $this->got = [];

        return array_map(fn (array $n): array => [$n['event'], array_diff_key($n['data'], ['case_id' => 1, 'number' => 1, 'kind' => 1])], $news);
    };
});

it('al abrirlo dice cuál es, de qué, por dónde llegó y para cuándo', function () {
    $case = casOpen($this, ['via' => 'agent', 'by' => null, 'reference' => 'FAC-77']);
    $body = json_decode($this->got['hooks.simple.test'][0], true);

    expect($body)->toMatchArray(['event' => 'case.opened', 'contact_id' => $this->contact->publicId(), 'data' => ['case_id' => $case->publicId(), 'number' => 1001, 'kind' => 'claim', 'via' => 'agent', 'order_id' => null,
        'appointment_id' => null, 'due_at' => '2027-01-27T04:59:59Z']])->and($body)->not->toHaveKey('contact')
        ->and(json_decode($this->got['hooks.completo.test'][0], true)['contact']['phone'])->toBe('+573001234567');
});

it('una nota, un responsable o lo que se le escribe no avisa; lo que cambia para el cliente, sí', function () {
    $case = casOpen($this);
    casDo($this, fn (CaseDesk $d) => $d->review($case, $this->owner->id));
    ($this->news)();
    casDo($this, fn (CaseDesk $d) => $d->note($case, 'Ojo, ya reclamó tres veces.', userId: $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->assign($case, $this->owner->id, userId: $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->tell($case, 'Mañana lo recogemos.', userId: $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->edit($case, ['subject' => 'Llegó roto'], $this->owner->id));
    expect(($this->news)())->toBe([]);

    casDo($this, fn (CaseDesk $d) => $d->wait($case, 'other', userId: $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->add($case, 'customer', 'Les dejo la factura.'));
    casDo($this, fn (CaseDesk $d) => $d->extend($case, '2027-02-03', 'Falta que llegue la pieza.', $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Te mandamos otro.', userId: $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->rate($case, 5));
    expect(($this->news)())->toBe([
        ['case.updated', ['change' => 'waiting', 'status' => 'waiting', 'due_at' => '2027-01-27T04:59:59Z', 'rating' => null]],
        ['case.updated', ['change' => 'added', 'status' => 'waiting', 'due_at' => '2027-01-27T04:59:59Z', 'rating' => null]],
        ['case.updated', ['change' => 'extended', 'status' => 'waiting', 'due_at' => '2027-02-04T04:59:59Z', 'rating' => null]],
        ['case.resolved', ['on_time' => true, 'business_days' => 0, 'reopened' => 0]],
        ['case.updated', ['change' => 'rated', 'status' => 'resolved', 'due_at' => '2027-02-04T04:59:59Z', 'rating' => 5]],
    ]);
});

it('nunca lleva lo que alguien escribió, ni con datos personales ni en lo que queda guardado', function () {
    $case = casOpen($this, ['what' => 'Secreto uno', 'subject' => 'Secreto dos', 'reference' => 'Secreto tres']);
    foreach ([
        fn (CaseDesk $d) => $d->note($case, 'Secreto cuatro', userId: $this->owner->id),
        fn (CaseDesk $d) => $d->tell($case, 'Secreto cinco', userId: $this->owner->id),
        fn (CaseDesk $d) => $d->add($case, 'customer', 'Secreto seis'),
        fn (CaseDesk $d) => $d->extend($case, '2027-02-03', 'Secreto siete', $this->owner->id),
        fn (CaseDesk $d) => $d->resolve($case, 'Secreto ocho', userId: $this->owner->id),
        fn (CaseDesk $d) => $d->reopen($case, 'customer', 'Secreto nueve'),
        fn (CaseDesk $d) => $d->cancel($case, 'Secreto diez', userId: $this->owner->id),
    ] as $step) {
        casDo($this, $step);
    }

    foreach (['hooks.simple.test', 'hooks.completo.test'] as $host) {
        expect($this->got[$host])->toHaveCount(7)->and(implode('', $this->got[$host]))->not->toContain('Secreto');
    }
    expect(WebhookDelivery::withoutWorkspaceScope()->pluck('payload')->implode(''))->not->toContain('Secreto')
        ->and(casIn($this, fn () => SupportCase::query()->sole())->status)->toBe('cancelled');
});
