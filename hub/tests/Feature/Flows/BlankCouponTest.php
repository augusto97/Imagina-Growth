<?php

use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Flows\Actions\EnrollContacts;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * Un mensaje que muestra un cupón no sale con el código en blanco (0.84.0): si la tienda no lo pudo crear, ese mensaje no se manda, el
 * recorrido sigue y los resultados del paso dicen por qué.
 */
uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    $this->fakeCoupons();
    $this->fake = FakeMessageDispatcher::install();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $email = fn (string $name, string $text) => substr($this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/templates", ['channel' => 'email', 'name' => $name, 'category' => 'marketing', 'subject' => $name, 'status' => 'ready',
        'body_html' => '<html><body><p>'.$text.'</p><a href="{{ enlaces.baja }}">Darme de baja</a></body></html>'])->assertCreated()->json('id'), 4);
    $this->gift = $email('Tu regalo', 'Usa el código {{ cupon.codigo }} antes del {{ cupon.vence | fecha }}.');
    $this->maybe = $email('Novedades', 'Hola.{% if cupon.codigo %} Tu código es {{ cupon.codigo }}.{% endif %}');
    $this->plain = $email('Quiénes somos', 'Así trabajamos.');
    $this->graph = fn (string ...$templates): array => [
        'nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'c', 'type' => 'coupon', 'config' => ['kind' => 'percent', 'amount' => '10', 'expires_in_days' => 3]],
            ...array_map(fn (string $id, int $i) => ['id' => "m{$i}", 'type' => 'send_email', 'config' => ['template_id' => "tpl_{$id}"]], $templates, array_keys($templates))],
        'edges' => [['from' => 'trigger', 'to' => 'c'], ['from' => 'c', 'to' => 'm0'], ...array_map(fn (int $i) => ['from' => 'm'.($i - 1), 'to' => "m{$i}"], range(1, count($templates) - 1))],
    ];
    $this->live = function (array $graph): Flow {
        $id = $this->actingAs($this->owner)->postJson($this->api(), ['name' => 'Regalo'])->assertCreated()->json('id');
        $this->actingAs($this->owner)->patchJson($this->api("/{$id}"), ['trigger' => ['type' => 'manual'], 'graph' => $graph])->assertOk();
        $this->actingAs($this->owner)->postJson($this->api("/{$id}/publish"))->assertOk();
        $this->actingAs($this->owner)->postJson($this->api("/{$id}/activate"))->assertOk();

        return ($this->in)(fn () => Flow::findByPublicId($id));
    };
    $this->sent = fn (): array => array_map(fn ($m) => $m->templateId, $this->fake->dispatched);
});

it('si la tienda no crea el cupón, no sale el mensaje que lo muestra y los demás sí', function () {
    app()->instance(CouponIssuer::class, new class implements CouponIssuer
    {
        public function issue(CouponSpec $spec): CouponIssued
        {
            throw new CouponIssueException('El sitio no respondió');
        }
    });
    $flow = ($this->live)(($this->graph)($this->gift, $this->maybe, $this->plain));
    ($this->in)(fn () => app(EnrollContacts::class)->handle($flow, [$this->contact->id]));
    foreach ([6, 16, 61] as $minutes) {
        $this->travel($minutes)->minutes();
        $this->artisan('igr:flows:tick')->assertSuccessful();
    }
    // El que solo lo nombra si existe sale sin él; el que no habla de cupones, igual que siempre.
    expect(($this->sent)())->toBe([$this->maybe, $this->plain]);
    $steps = ($this->in)(fn () => FlowRunStep::query()->orderBy('id')->get()->keyBy('node_id'));
    expect($steps['c']->outcome)->toBe('failed')->and($steps['m0']->outcome)->toBe('failed')->and($steps['m0']->details['reason'])->toBe('no_coupon')->and($steps['m1']->outcome)->toBe('sent')->and($steps['m2']->outcome)->toBe('sent');
});

it('con el cupón creado sale todo, y una publicada antes sin el paso «Cupón» tampoco manda el código en blanco', function () {
    $flow = ($this->live)(($this->graph)($this->gift, $this->plain));
    ($this->in)(fn () => app(EnrollContacts::class)->handle($flow, [$this->contact->id]));
    expect(($this->sent)())->toBe([$this->gift, $this->plain])->and($this->fake->dispatched[0]->context['cupon']['codigo'])->not->toBe('');

    // Una versión de antes de que se revisara al publicar: el mensaje con cupón, sin el paso que lo crea.
    $old = ($this->graph)($this->gift, $this->plain);
    $old['nodes'] = array_values(array_filter($old['nodes'], fn (array $n): bool => $n['id'] !== 'c'));
    $old['edges'] = [['from' => 'trigger', 'to' => 'm0'], ['from' => 'm0', 'to' => 'm1']];
    ($this->in)(fn () => FlowVersion::query()->whereKey($flow->current_version_id)->update(['graph' => json_encode($old)]));
    $this->fake->dispatched = [];
    ($this->in)(fn () => app(EnrollContacts::class)->handle($flow->refresh(), [$this->flowContact('sol@ejemplo.com', '+573009998855')->id]));
    expect(($this->sent)())->toBe([$this->plain]);
});
