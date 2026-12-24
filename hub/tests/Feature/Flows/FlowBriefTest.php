<?php

use App\Domain\Flows\Brief\FlowBriefSource;
use App\Domain\Flows\Health\FlowHealth;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowHealthCheck;
use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefSources;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Support\SuggestionFixtures;

uses(SuggestionFixtures::class);

/*
 * Lo de las automatizaciones en «Para hoy» (0.89.0, docs/diseno/se-mantiene-solo.md §2.3): la que no está enviando o dejó de correr, la mejora de
 * la semana y la que quedó peor con un cambio.
 */
beforeEach(function () {
    $this->suggestionWorld();
    $this->libraryTemplate('post_purchase');
    /** @return list<BriefPoint> los de las automatizaciones, como los ve esa persona */
    $this->points = fn (WorkspaceRole $role = WorkspaceRole::Owner): array => $this->in(fn () => array_values(array_filter(
        app(BriefSources::class)->points($this->ws, BriefContext::for($this->ws, $role)), fn (BriefPoint $p): bool => $p->group === 'flows')));
});

it('con todo en orden no dice nada, y cuesta pocas consultas', function () {
    foreach (['cart.abandoned', 'order.paid', 'order.completed', 'lead.created', 'form.submitted', 'review.requested'] as $i => $event) {
        $this->entered($this->liveFlow($event, "Automatización {$i}"), $this->daily(now()->toImmutable()->subHour()));
    }
    $this->review();
    $context = $this->in(fn () => BriefContext::for($this->ws, WorkspaceRole::Owner));
    DB::enableQueryLog();
    expect($this->in(fn () => app(FlowBriefSource::class)->points($this->ws, $context)))->toBe([]);
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(9);
});

it('la que dejó de correr dice desde cuándo y lleva a donde se arregla', function () {
    $flow = $this->liveFlow('cart.abandoned', 'Carrito');
    $this->entered($flow, $this->daily($this->bogota('2026-11-20 11:00')));
    $this->arrivedEvents('order.created', [['at' => $this->bogota('2026-11-25 15:00')]]);
    $this->review();

    $points = ($this->points)();
    expect($points)->toHaveCount(1)->and($points[0])->toEqual(new BriefPoint('flow_stopped:events:store', 'flows', BriefPoint::LOSING, '«Carrito» no está enviando',
        'No ha llegado ningún carrito abandonado desde el 20 de noviembre.', 'Ver qué pasó', ['kind' => 'link', 'to' => 'flujos/'.$flow->publicId(), 'payload' => ['flows' => [$flow->publicId()]]],
        ability: 'manageMarketing', dismissible: false));

    // «Es normal» lo quita, y quien no administra las automatizaciones no lo ve.
    expect(($this->points)(WorkspaceRole::Viewer))->toBe([]);
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/flows/{$flow->publicId()}/health/accept")->assertOk();
    expect(($this->points)())->toBe([]);
});

it('las que paran por lo mismo son un solo punto; la web caída ya se ve en el Inicio y solo va en el aviso', function () {
    foreach (['cart.abandoned' => 'Carrito', 'order.paid' => 'Gracias'] as $event => $name) {
        $flows[$name] = $this->liveFlow($event, $name);
        $this->entered($flows[$name], $this->daily($this->bogota('2026-11-20 11:00')));
    }
    $this->arrivedEvents('form.submitted', [['at' => $this->bogota('2026-11-25 15:00')]]);
    $this->review();
    $points = ($this->points)();
    expect($points)->toHaveCount(1)->and($points[0]->title)->toBe('2 automatizaciones no están enviando')->and($points[0]->fix['to'])->toBe('flujos?estado=stopped')->and($points[0]->noticeOnly)->toBeFalse()
        ->and($points[0]->fix['payload']['flows'])->toBe([$flows['Carrito']->publicId(), $flows['Gracias']->publicId()]);

    $this->siteSilentSince($this->bogota('2026-11-20 12:00'));
    $this->review();
    $points = ($this->points)();
    expect($points)->toHaveCount(1)->and($points[0]->noticeOnly)->toBeTrue()->and($points[0]->why)->toBe('Tu web tienda.co no manda datos desde el 20 de noviembre.')
        ->and($points[0]->action)->toBe('Revisar tu web')->and($points[0]->fix['to'])->toBe('sitios/'.$this->site->publicId());
});

it('no dice nada de la que lleva callada menos que su ritmo', function () {
    $flow = $this->liveFlow('order.refunded', 'Devoluciones');
    $this->entered($flow, $this->daily($this->bogota('2026-11-19 11:00'), 56, 7));
    $this->siteSilentSince($this->bogota('2026-11-20 12:00'));
    $this->review();
    expect($this->healthOf($flow)['state'])->toBe(FlowHealth::STOPPED)->and(($this->points)())->toBe([]);
});

it('sin el canal conectado sale una vez para todas; si la conexión se cayó, ya tiene su aviso', function () {
    $flows = array_map(fn (string $event): Flow => $this->liveFlow($event, $event), ['cart.abandoned', 'order.paid']);
    foreach ($flows as $flow) {
        $this->entered($flow, $this->daily(now()->toImmutable()->subHour()));
    }
    $this->review();
    $email = DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'email');
    (clone $email)->update(['problem' => 'auth', 'problem_since' => now()]);
    expect($this->healthOf($flows[0]))->toMatchArray(['state' => 'stopped', 'cause' => 'channel'])->and(($this->points)())->toBe([]);

    (clone $email)->update(['problem' => null, 'status' => 'disconnected']);
    $points = ($this->points)();
    expect($points)->toHaveCount(1)->and($points[0])->key->toBe('flow_stopped:channel:email')->title->toBe('2 automatizaciones no están enviando')->noticeOnly->toBeFalse()
        ->and($points[0]->why)->toBe('No tienes conectado el correo, y sus mensajes salen por ahí.')->and($points[0]->action)->toBe('Conectar')->and($points[0]->fix['to'])->toBe('conexiones');
});

it('la plantilla que Meta rechazó ya sale arriba del Inicio; la que nadie mandó a revisión, no', function () {
    $template = $this->libraryTemplate('wa_abandoned_cart_1');
    $flow = $this->handmade('cart.abandoned', ['wa1' => ['send_whatsapp', ['template_id' => $template->publicId(), 'kind' => 'marketing']]]);
    expect(($this->points)())->toBe([]);

    DB::table('wa_templates')->where('id', $template->wa_template_id)->update(['status' => 'PAUSED']);
    $points = ($this->points)();
    expect($points)->toHaveCount(1)->and($points[0])->key->toBe('flow_stopped:'.$template->publicId())->noticeOnly->toBeTrue()->title->toBe("«{$flow->name}» no está enviando")
        ->and($points[0]->fix['to'])->toBe('plantillas/'.$template->publicId());

    // Lo que solo espera a Meta no se arregla desde aquí.
    DB::table('wa_templates')->where('id', $template->wa_template_id)->update(['status' => 'PENDING']);
    expect(($this->points)())->toBe([]);
    DB::table('templates')->where('id', $template->id)->update(['wa_template_id' => null]);
    expect(($this->points)()[0])->noticeOnly->toBeFalse()->why->toContain('todavía no tiene su versión aprobada por Meta');

    // Sin WhatsApp, el Inicio dice arriba que está desconectado.
    DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->update(['status' => 'disconnected']);
    expect(($this->points)()[0])->key->toBe('flow_stopped:channel:whatsapp')->noticeOnly->toBeTrue();
    DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->delete();
    expect(($this->points)()[0])->key->toBe('flow_stopped:channel:whatsapp')->noticeOnly->toBeFalse();
});

it('la mejora de la semana lleva a su antes y después, y se quita al decidir', function () {
    $flow = $this->emailCart(25);
    $suggestion = $this->suggest();

    $points = ($this->points)();
    expect($points)->toHaveCount(1)->and($points[0])->toEqual(new BriefPoint('flow_suggestion:'.$suggestion->publicId(), 'flows', BriefPoint::GAIN, '«Carrito»: escribe también por WhatsApp',
        'En los últimos 30 días entraron 25 personas y 25 aceptaron que les escribas por WhatsApp. Hoy les llegan correos.', 'Ver el cambio',
        ['kind' => 'flow_change', 'to' => "flujos/{$flow->publicId()}?mejora={$suggestion->publicId()}", 'payload' => ['suggestion' => $suggestion->publicId(), 'flows' => [$flow->publicId()]]], ability: 'manageMarketing'));

    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/flows/suggestions/{$suggestion->publicId()}/dismiss")->assertOk();
    expect(($this->points)())->toBe([]);
});

it('si un cambio empeoró las cosas, lo dice; si funcionó o no se sabe, no molesta', function (string $verdict, int $count) {
    $this->libraryTemplate('wa_abandoned_cart_1');
    $flow = $this->emailCart();
    $suggestion = $this->suggest();
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/flows/suggestions/{$suggestion->publicId()}/apply")->assertOk();
    $suggestion->refresh()->forceFill(['result' => ['kind' => 'goal', 'days' => 14, 'before' => ['people' => 60, 'reached' => 18], 'after' => ['people' => 60, 'reached' => 5], 'event' => 'order.paid', 'verdict' => $verdict], 'result_at' => now()])->save();

    $points = ($this->points)();
    expect($points)->toHaveCount($count);
    if ($count === 1) {
        expect($points[0])->toEqual(new BriefPoint('flow_worse:'.$suggestion->publicId(), 'flows', BriefPoint::LOSING, '«Carrito» funciona peor desde el último cambio', 'Desde el cambio compran 8,3 de cada 100 personas; antes, 30.',
            'Ver qué pasó', ['kind' => 'link', 'to' => 'flujos/'.$flow->publicId(), 'payload' => ['flows' => [$flow->publicId()]]], ability: 'manageMarketing'));
    }
})->with([['worse', 1], ['better', 0], ['same', 0], ['few', 0]]);

it('una automatización de otro negocio no entra', function () {
    $flow = $this->liveFlow('cart.abandoned', 'Carrito');
    $other = $this->workspaceFor($this->userWith2fa(), 'Otra');
    FlowHealthCheck::withoutWorkspaceScope()->insert(['flow_id' => $flow->id, 'workspace_id' => $this->ws->id, 'state' => 'stopped', 'cause' => 'no_events', 'alarm' => true, 'facts' => '{}', 'since' => now()->subWeek(), 'checked_at' => now()]);
    expect(($this->points)())->toHaveCount(1)
        ->and(app(CurrentWorkspace::class)->run($other, fn () => app(FlowBriefSource::class)->points($other, BriefContext::for($other, WorkspaceRole::Owner))))->toBe([])
        ->and(FlowSuggestion::withoutWorkspaceScope()->count())->toBe(0);
});
