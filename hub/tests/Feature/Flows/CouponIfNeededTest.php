<?php

use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Flows\Actions\EnrollContacts;
use App\Domain\Flows\Actions\EnterFlow;
use App\Domain\Flows\Engine\FlowEngine;
use App\Domain\Flows\Engine\Outcome;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Campaigns\CouponNeedFixtures;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * «Dar un cupón» solo a quien lo necesita (0.94.0, docs/diseno/reglas-y-ritmo.md §6): a quien compra sin descuento no se le crea cupón y el
 * mensaje que sigue le llega sin lo que habla de él. En WhatsApp, donde el texto lo aprueba Meta, sigue por la salida «Si compra sin descuento».
 */
uses(FlowFixtures::class, CouponNeedFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    $this->fakeIssuer();
    $this->fake = FakeMessageDispatcher::install();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->gift = substr($this->couponMessage('email', 'Tu regalo'), 4);
    // Ana compra sin descuento; Beto casi siempre usó cupón y Caro nunca ha comprado.
    $this->beto = $this->flowContact('beto@ejemplo.com', '+573001234500');
    $this->caro = $this->flowContact('caro@ejemplo.com', '+573001234501');
    $this->bought([$this->contact], [20, 60, 90]);
    $this->bought([$this->beto], [20, 60, 90], coupon: true);

    $this->steps = fn (array $nodes, array $edges, array $coupon = []): array => [
        'nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []],
            ['id' => 'c', 'type' => 'coupon', 'config' => $coupon + ['kind' => 'percent', 'amount' => '10', 'expires_in_days' => 3, 'only_if_needed' => true]],
            ...array_map(fn (string $id, array $n) => ['id' => $id, 'type' => $n[0], 'config' => ['template_id' => 'tpl_'.$n[1]]], array_keys($nodes), $nodes)],
        'edges' => [['from' => 'trigger', 'to' => 'c'], ...$edges],
    ];
    $this->save = function (array $graph): string {
        $id = $this->actingAs($this->owner)->postJson($this->api(), ['name' => 'Regalo '.Str::random(4)])->assertCreated()->json('id');
        $this->actingAs($this->owner)->patchJson($this->api("/{$id}"), ['trigger' => ['type' => 'manual'], 'graph' => $graph])->assertOk();

        return $id;
    };
    $this->live = function (array $graph): Flow {
        $id = ($this->save)($graph);
        $this->actingAs($this->owner)->postJson($this->api("/{$id}/publish"))->assertOk();
        $this->actingAs($this->owner)->postJson($this->api("/{$id}/activate"))->assertOk();

        return ($this->in)(fn () => Flow::findByPublicId($id));
    };
    $this->enroll = fn (Flow $flow, array $people) => ($this->in)(fn () => app(EnrollContacts::class)->handle($flow, array_map(fn ($c) => $c->id, $people)));
    $this->got = fn ($contact): array => array_values(array_filter($this->fake->dispatched, fn ($m) => $m->contactId === $contact->id));
    $this->stepsOf = fn ($contact) => ($this->in)(fn () => FlowRunStep::query()->whereIn('run_id', DB::table('flow_runs')->where('contact_id', $contact->id)->pluck('id'))->orderBy('id')->get()->keyBy('node_id'));
});

it('a quien compra sin descuento no le crea cupón y le manda el mensaje sin lo que habla de él', function () {
    $flow = ($this->live)(($this->steps)(['m' => ['send_email', $this->gift]], [['from' => 'c', 'to' => 'm']]));
    ($this->enroll)($flow, [$this->contact, $this->beto, $this->caro]);

    expect($this->issuer->gave)->toEqualCanonicalizing([$this->beto->id, $this->caro->id]);
    $steps = ($this->stepsOf)($this->contact);
    expect($steps['c']->outcome)->toBe('skipped')->and($steps['c']->details['reason'])->toBe('buys_full_price')->and($steps['m']->outcome)->toBe('sent')
        ->and(($this->stepsOf)($this->beto)['c']->outcome)->toBe('continue');

    [$plain] = ($this->got)($this->contact);
    [$withCoupon] = ($this->got)($this->beto);
    expect($plain->withoutCoupon)->toBe('percent')->and($plain->context)->not->toHaveKey('cupon')
        ->and($withCoupon->withoutCoupon)->toBeNull()->and($withCoupon->context['cupon']['codigo'])->toStartWith('CMP-');

    // Lo que de verdad lee cada quien.
    $render = fn ($m, $contact) => ($this->in)(fn () => app(TemplateRenderer::class)->render($m->templateId, new RenderContext($this->ws, $contact, $m->context, withoutCoupon: $m->withoutCoupon)));
    $a = $render($plain, $this->contact);
    expect($a->html)->toContain('llegó la colección nueva', 'Darme de baja')->not->toContain('código')
        ->and($a->subject)->not->toContain('descuento')->not->toBe('')->and($a->text)->not->toContain('código');
    expect($render($withCoupon, $this->beto)->html)->toContain('Tu código: CMP-');
});

it('un mensaje que no habla del cupón le llega igual a todos, y la salida «Si compra sin descuento» manda a cada quien por su lado', function () {
    $news = substr($this->couponMessage('email', 'Novedades'), 4);
    DB::table('templates')->where('id', $news)->update(['subject' => 'Llegó lo nuevo', 'body_text' => 'Mira lo nuevo con 20 % de descuento en pinturas.', 'body_html' => '<p>Mira lo nuevo con 20 % de descuento en pinturas.</p>']);
    $flow = ($this->live)(($this->steps)(
        ['m' => ['send_email', $this->gift], 'n' => ['send_email', $news]],
        [['from' => 'c', 'to' => 'm'], ['from' => 'c', 'branch' => 'not_needed', 'to' => 'n'], ['from' => 'm', 'to' => 'n']],
    ));
    ($this->enroll)($flow, [$this->contact, $this->beto]);
    // Esa promoción es de otra cosa: el mensaje sale tal como está.
    expect(array_map(fn ($m) => [$m->templateId, $m->withoutCoupon], ($this->got)($this->contact)))->toBe([[$news, null]])
        ->and(array_map(fn ($m) => $m->templateId, ($this->got)($this->beto)))->toBe([$this->gift, $news]);
});

it('con la regla cambiada decide con esa', function () {
    // Ana tiene 3 compras completas, la última hace 20 días: con «compró en los últimos 30 días» sigue; con la última hace 60, no.
    $this->bought([$this->caro], [45, 70]);
    $flow = ($this->live)(($this->steps)(['m' => ['send_email', $this->gift]], [['from' => 'c', 'to' => 'm']], ['need' => ['share' => 80, 'min_orders' => 3, 'days' => 30]]));
    ($this->enroll)($flow, [$this->contact, $this->caro]);
    expect($this->issuer->gave)->toBe([$this->caro->id]);

    $id = ($this->save)(($this->steps)(['m' => ['send_email', $this->gift]], [['from' => 'c', 'to' => 'm']], ['need' => ['share' => 33, 'min_orders' => 3, 'days' => 30]]));
    $issues = $this->actingAs($this->owner)->postJson($this->api("/{$id}/publish"))->assertUnprocessable()->json('errors')['graph.nodes.c'];
    expect($issues)->toBe(['Elige otra vez quién compra sin descuento.']);
});

it('un segundo paso «Cupón» de siempre sí le da uno, y ese mensaje lo muestra', function () {
    $graph = ($this->steps)(['m' => ['send_email', $this->gift], 'z' => ['send_email', $this->gift]], [['from' => 'c', 'to' => 'm'], ['from' => 'm', 'to' => 'c2'], ['from' => 'c2', 'to' => 'z']]);
    $graph['nodes'][] = ['id' => 'c2', 'type' => 'coupon', 'config' => ['kind' => 'percent', 'amount' => '15', 'expires_in_days' => 3]];
    ($this->enroll)(($this->live)($graph), [$this->contact]);
    [$first, $second] = ($this->got)($this->contact);
    expect($first->withoutCoupon)->toBe('percent')->and($second->withoutCoupon)->toBeNull()->and($second->context['cupon']['descuento'])->toBe('15%')
        ->and($this->issuer->gave)->toBe([$this->contact->id]);
});

it('en WhatsApp pide otro mensaje para quien no lleva cupón, y al que compra sin descuento nunca le llega el que lo muestra', function () {
    $wa = substr($this->couponMessage('whatsapp', 'Tu regalo por WhatsApp'), 4);
    $other = DB::table('templates')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->where('id', '!=', $wa)->value('id');
    $one = ($this->steps)(['w' => ['send_whatsapp', $wa]], [['from' => 'c', 'to' => 'w']]);
    $id = ($this->save)($one);
    $issues = $this->actingAs($this->owner)->postJson($this->api("/{$id}/publish"))->assertUnprocessable()->json('errors');
    expect($issues)->toBe(['graph.nodes.w' => ['«Tu regalo por WhatsApp» muestra el cupón y a quien compra sin descuento no se le da. Conecta la salida «Si compra sin descuento» del paso «Cupón» con otro mensaje de WhatsApp, sin cupón.']]);

    // Con las dos salidas, cada quien recibe el suyo; y si más adelante se juntan en otro que lo muestra, también avisa.
    $both = ($this->steps)(['w' => ['send_whatsapp', $wa], 'o' => ['send_whatsapp', $other]], [['from' => 'c', 'to' => 'w'], ['from' => 'c', 'branch' => 'not_needed', 'to' => 'o']]);
    $flow = ($this->live)($both);
    ($this->enroll)($flow, [$this->contact, $this->beto]);
    expect(array_map(fn ($m) => $m->templateId, ($this->got)($this->contact)))->toBe([$other])->and(array_map(fn ($m) => $m->templateId, ($this->got)($this->beto)))->toBe([$wa]);
    $joined = $both;
    $joined['edges'][] = ['from' => 'o', 'to' => 'w'];
    $id = ($this->save)($joined);
    expect($this->actingAs($this->owner)->postJson($this->api("/{$id}/publish"))->assertUnprocessable()->json('errors')['graph.nodes.w'] ?? null)->toHaveCount(1);

    // Una publicada cuya plantilla empezó a mostrar el cupón después: ese paso no le escribe y lo dice, sin contar como falla.
    ($this->in)(fn () => FlowVersion::query()->whereKey($flow->current_version_id)->update(['graph' => json_encode($one)]));
    $this->fake->dispatched = [];
    $dora = $this->flowContact('dora@ejemplo.com', '+573001234502');
    $this->bought([$dora], [20, 60, 90]);
    ($this->enroll)($flow->refresh(), [$dora]);
    $step = ($this->stepsOf)($dora)['w'];
    expect($this->fake->dispatched)->toBe([])->and($step->outcome)->toBe('skipped')->and($step->details['reason'])->toBe('buys_full_price')->and(Outcome::DONE)->toContain('skipped');
});

it('el correo de verdad sale sin el bloque del cupón y conserva el pie y los enlaces', function () {
    app()->forgetInstance(MessageDispatcher::class);
    Queue::fake([SendMessageJob::class]);
    $flow = ($this->live)(($this->steps)(['m' => ['send_email', $this->gift]], [['from' => 'c', 'to' => 'm']]));
    ($this->enroll)($flow, [$this->contact]);
    $message = ($this->in)(fn () => Message::query()->where('contact_id', $this->contact->id)->sole());
    expect($message->payload['html'])->toContain('llegó la colección nueva')->not->toContain('código')->not->toContain('cupon')
        ->and(CouponIssued::withoutWorkspaceScope()->count())->toBe(0);
});

it('una prueba muestra el mensaje completo, con el código de ejemplo', function () {
    $id = ($this->save)(($this->steps)(['m' => ['send_email', $this->gift]], [['from' => 'c', 'to' => 'm']]));
    $this->actingAs($this->owner)->postJson($this->api("/{$id}/test"), ['email' => 'yo@ejemplo.com', 'contact_id' => $this->contact->publicId()])->assertSuccessful();
    expect($this->fake->dispatched[0]->context['cupon']['codigo'])->toStartWith('PRUEBA-')->and($this->fake->dispatched[0]->withoutCoupon)->toBeNull();
});

it('lo que un formulario del sitio ya le ofreció se cumple, aunque compre sin descuento', function () {
    $widget = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/onsite/widgets", ['name' => 'Regalo', 'kind' => 'popup'])->assertCreated()->json('id');
    $this->actingAs($this->owner)->patchJson("/api/w/{$this->ws->publicId()}/onsite/widgets/{$widget}", ['coupon_config' => ['enabled' => true, 'kind' => 'percent', 'amount' => '10', 'first_purchase_only' => false]])->assertOk();
    $flow = ($this->live)(($this->steps)(['m' => ['send_email', $this->gift]], [['from' => 'c', 'to' => 'm']]));
    $run = ($this->in)(fn () => app(EnterFlow::class)->handle($flow, $this->contact->id, 'form:1', ['trigger' => 'form.submitted', 'props' => ['widget_id' => $widget]]));
    ($this->in)(fn () => app(FlowEngine::class)->advance($run->id));
    $this->travel(4)->minutes();
    $this->artisan('igr:flows:tick')->assertSuccessful();
    expect($this->issuer->gave)->toBe([$this->contact->id])->and(($this->got)($this->contact)[0]->withoutCoupon)->toBeNull();
});

it('en un WhatsApp de solo texto y en un SMS también se quita, y la baja se queda', function () {
    ChannelAccount::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->update(['provider' => 'zender']);
    $wa = substr($this->couponMessage('whatsapp', 'Tu regalo por WhatsApp'), 4);
    DB::table('templates')->where('id', $wa)->update(['wa_template_id' => null, 'variables' => null]);
    $flow = ($this->live)(($this->steps)(['w' => ['send_whatsapp', $wa]], [['from' => 'c', 'to' => 'w']]));
    ($this->enroll)($flow, [$this->contact]);
    [$message] = ($this->got)($this->contact);
    $sms = substr($this->couponMessage('sms', 'Regalo por SMS'), 4);
    $text = fn (string $template, ?string $kind): ?string => ($this->in)(fn () => app(TemplateRenderer::class)->render($template, new RenderContext($this->ws, $this->contact, $kind === null ? ['cupon' => ['codigo' => 'CMP-1', 'descuento' => '10%', 'vence' => '2026-11-20']] : [], withoutCoupon: $kind)))->text;
    expect($message->withoutCoupon)->toBe('percent')
        ->and($text($message->templateId, 'percent'))->toBe("Hola Ana, llegó la colección nueva.\n\nMírala cuando quieras.")
        ->and($text($sms, 'percent'))->toBe("Hola Ana, llegó la colección nueva.\n\nMírala cuando quieras.\nResponde BAJA para salir")
        ->and($text($sms, null))->toContain('Con el código CMP-1');
});
