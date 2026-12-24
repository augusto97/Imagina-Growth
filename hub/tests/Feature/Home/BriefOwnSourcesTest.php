<?php

declare(strict_types=1);

use App\Domain\Home\Actions\DismissTodayItem;
use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\Sources\StrategySource;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Onboarding\Models\WorkspaceOnboarding;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Home\Support\BriefFixtures;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class, BriefFixtures::class);

/*
 * Lo que pone el Inicio en «Para hoy» (0.89.0, docs/diseno/se-mantiene-solo.md §2.3): configuración, dinero que se pierde, el agente, las
 * recomendaciones y las estrategias. La cifra de cada punto es la de la pantalla que abre.
 */

beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'America/Bogota')));

/** Un cobro por enlace; devuelve su ID interno. */
function briefCharge($test, string $amount, array $cols = []): void
{
    DB::table('payment_links')->insert($cols + ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'provider' => 'mercadopago', 'kind' => 'payment', 'concept' => 'Asesoría',
        'amount' => $amount, 'currency' => 'COP', 'status' => 'pending', 'created_via' => 'inbox', 'created_at' => now()->subDays(2), 'updated_at' => now()]);
}

function briefInsight($test, string $detector, string $severity, array $action = [], array $facts = [], ?int $impact = null, string $title = 'Una recomendación'): string
{
    DB::table('insights')->insert(['id' => $id = strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'detector_key' => $detector, 'severity' => $severity, 'title' => $title,
        'facts' => json_encode($facts), 'estimated_impact_ws' => $impact, 'status' => 'new', 'recommended_action' => json_encode($action), 'created_at' => now(), 'updated_at' => now()]);

    return 'ins_'.$id;
}

it('con la configuración abierta, conectar la web o un canal lo dice su tarjeta: en la lista no se repite y en el aviso abre ese paso', function () {
    $this->strategyWorld(site: false, channels: []);
    $brief = $this->brief($this->ws, $this->owner);
    expect($this->keys($brief->all()))->not->toContain('connect_site')
        ->and($brief->find('connect_site')?->fix)->toBe(['kind' => 'link', 'to' => 'configurar?paso=connect']);

    [$this->site] = $this->connectedSite($this->ws);
    $this->importDone();
    $brief = $this->brief($this->ws, $this->owner);
    expect($this->keys($brief->all()))->not->toContain('connect_channel')
        ->and($brief->find('connect_channel')?->fix)->toMatchArray(['kind' => 'link', 'to' => 'configurar?paso=channels']);
});

it('con el WhatsApp desconectado, que ya grita arriba del Inicio, no se pide además conectar un canal', function () {
    $this->strategyWorld(channels: []);
    $this->inWs(fn () => WorkspaceOnboarding::query()->create(['completed_at' => now()]));
    expect($this->brief($this->ws, $this->owner)->find('connect_channel'))->not->toBeNull();

    $this->channel('whatsapp', 'disconnected');
    expect($this->brief($this->ws, $this->owner)->find('connect_channel'))->toBeNull();
});

it('un negocio nuevo empieza por conectar su web, y quien ya atiende por WhatsApp sin tener una lo puede quitar', function () {
    $this->strategyWorld(site: false, channels: []);
    $this->inWs(fn () => WorkspaceOnboarding::query()->create(['completed_at' => now()]));
    $first = $this->brief($this->ws, $this->owner)->top[0];
    expect([$first->key, $first->urgency, $first->dismissible, $first->fix])->toBe(['connect_site', BriefPoint::LOSING, false, ['kind' => 'link', 'to' => 'sitios?conectar=1']]);

    $this->channel('whatsapp');
    $first = $this->brief($this->ws, $this->owner)->top[0];
    expect([$first->key, $first->urgency, $first->dismissible])->toBe(['connect_site', BriefPoint::GAIN, true]);

    // Quien no puede conectar un sitio no lo ve.
    expect($this->keys($this->brief($this->ws, null, WorkspaceRole::Marketing)->all()))->not->toContain('connect_site');
});

it('los pagos por revisar y los cobros sin pagar llevan la misma cifra de «Cobros»', function () {
    $this->strategyWorld(channels: ['whatsapp']);
    briefCharge($this, '100000.00', ['review_reason' => 'short', 'received_amount' => '60000.00', 'created_at' => now()->subHours(3)]);
    briefCharge($this, '250000.00');
    briefCharge($this, '50000.00', ['created_at' => now()->subHour()]);

    $points = collect($this->brief($this->ws, $this->owner)->all())->keyBy('key');
    $totals = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/payments/links?state=pending")->assertOk()->json('totals');
    expect($points['payments_review']->title)->toBe('1 pago por revisar')->and($points['payments_review']->money)->toBe(40000.0)
        ->and($points['payments_unpaid']->title)->toBe($totals['pending']['count'].' cobros sin pagar')
        ->and($points['payments_unpaid']->money)->toBe((float) $totals['pending']['amounts'][0]['amount'])
        ->and($points['payments_unpaid']->why)->toContain('$340.000');

    // Con dólares de por medio no se suman: se dicen los dos.
    briefCharge($this, '20.00', ['currency' => 'USD']);
    $unpaid = collect($this->brief($this->ws, $this->owner)->all())->keyBy('key')['payments_unpaid'];
    expect($unpaid->money)->toBeNull()->and($unpaid->why)->toContain('$340.000 COP + $20,00 USD');
    // Quien solo mira no ve cobros.
    expect($this->keys($this->brief($this->ws, null, WorkspaceRole::Viewer)->all()))->not->toContain('payments_review', 'payments_unpaid');
});

it('un cobro de esta mañana todavía no es un problema', function () {
    $this->strategyWorld(channels: ['whatsapp']);
    briefCharge($this, '250000.00', ['created_at' => now()->subHours(5)]);
    expect($this->keys($this->brief($this->ws, $this->owner)->all()))->not->toContain('payments_unpaid');
});

it('las preguntas del agente se contestan desde el Inicio, y lo que aprendió espera un visto bueno', function () {
    $this->strategyWorld(channels: ['whatsapp']);
    $ask = fn (string $text, int $asks) => $this->inWs(fn () => AgentQuestion::query()->create(['workspace_id' => $this->ws->id, 'question' => $text, 'kind' => 'unknown', 'target' => 'faq',
        'origin' => 'unanswered', 'question_hash' => sha1($text), 'status' => 'pending', 'asks' => $asks]));
    $ask('¿Abren los domingos?', 1);
    $top = $ask('¿Hacen envíos a Pasto?', 4);
    $this->inWs(fn () => AgentLesson::query()->create(['workspace_id' => $this->ws->id, 'lesson' => 'Saluda por el nombre.', 'kind' => 'behavior', 'status' => 'pending', 'source' => 'learned', 'lesson_hash' => sha1('saluda')]));

    $points = collect($this->brief($this->ws, $this->owner)->all())->keyBy('key');
    expect($points['agent_questions']->title)->toBe('Tu agente tiene 2 preguntas para ti')
        ->and($points['agent_questions']->why)->toBe('«¿Hacen envíos a Pasto?» Se la hicieron 4 veces.')
        ->and($points['agent_questions']->fix)->toBe(['kind' => 'answer', 'to' => 'bandeja/agente?seccion=revisar&parte=preguntas', 'payload' => ['question' => $top->publicId()]])
        ->and($points['agent_review']->title)->toBe('Tu agente aprendió 1 cosa y espera tu visto bueno')
        ->and($points['agent_review']->fix['to'])->toBe('bandeja/agente?seccion=revisar&parte=reglas');
    // Solo quien administra al agente puede contestarlas.
    expect($this->keys($this->brief($this->ws, null, WorkspaceRole::Marketing)->all()))->not->toContain('agent_questions', 'agent_review');
});

it('cada recomendación trae su arreglo: dejar lista la campaña, prender algo o ir al lugar', function () {
    $this->strategyWorld(channels: ['email']);
    $risk = briefInsight($this, 'valuable_at_risk', 'critical', ['kind' => 'create_campaign', 'label' => 'Crear campaña', 'to' => 'campanas', 'payload' => ['system_key' => 'rfm_at_risk']],
        ['customers' => 49, 'historical_revenue' => 95_981_800], 9_598_180);
    $flow = briefInsight($this, 'first_purchase_stalled', 'warning', ['kind' => 'activate_flow', 'label' => 'Prender', 'to' => 'flujos', 'payload' => ['library_key' => 'second_purchase']], impact: 1_234_000);
    $link = briefInsight($this, 'slow_pages', 'info', ['label' => 'Ver las páginas', 'to' => 'web']);

    $points = collect($this->brief($this->ws, $this->owner)->all())->keyBy('key');
    expect($points['insight:'.$risk]->title)->toBe('49 clientes valiosos llevan más de lo normal sin comprar')
        ->and($points['insight:'.$risk]->why)->toBe('Han comprado $95.981.800 en total. Un mensaje a tiempo los trae de vuelta.')
        ->and($points['insight:'.$risk]->action)->toBe('Dejar lista la campaña')
        ->and($points['insight:'.$risk]->fix['kind'])->toBe('campaign')
        ->and($points['insight:'.$flow]->fix)->toMatchArray(['kind' => 'flow'])
        ->and($points['insight:'.$flow]->why)->toBe('Calculamos que hay unos $1.200.000 en juego.')
        ->and($points['insight:'.$link]->fix)->toMatchArray(['kind' => 'link', 'to' => 'web'])
        ->and($points['insight:'.$link]->action)->toBe('Ver las páginas');
    // Quien no puede enviar campañas ve la campaña (la deja para aprobación), pero no lo que se prende.
    expect($this->keys($this->brief($this->ws, null, WorkspaceRole::Viewer)->all()))->toContain('insight:'.$risk, 'insight:'.$link)->not->toContain('insight:'.$flow);
});

it('la recomendación que una persona quitó, o que su rol no puede atender, le deja el lugar a la que sigue', function () {
    $this->strategyWorld(channels: ['email']);
    $flow = briefInsight($this, 'first_purchase_stalled', 'critical', ['kind' => 'activate_flow', 'label' => 'Prender', 'to' => 'flujos', 'payload' => ['library_key' => 'second_purchase']], impact: 9_000_000);
    [$a, $b, $c, $d] = array_map(fn (int $n) => briefInsight($this, 'slow_pages', 'warning', ['label' => 'Ver '.$n, 'to' => 'web'], impact: 5_000_000 - $n * 1_000_000), [1, 2, 3, 4]);
    $shown = fn (WorkspaceRole $role = WorkspaceRole::Owner) => array_values(array_filter($this->keys($this->brief($this->ws, $this->owner, $role)->all()), fn (string $key) => str_starts_with($key, 'insight:')));

    expect($shown())->toBe(['insight:'.$flow, 'insight:'.$a, 'insight:'.$b])
        ->and($shown(WorkspaceRole::Viewer))->toBe(['insight:'.$a, 'insight:'.$b, 'insight:'.$c]);

    app(DismissTodayItem::class)->handle($this->ws, $this->owner->id, 'insight:'.$a, 'not_relevant');
    expect($shown())->toBe(['insight:'.$flow, 'insight:'.$b, 'insight:'.$c]);
    app(DismissTodayItem::class)->handle($this->ws, $this->owner->id, 'insight:'.$b, 'not_relevant');
    expect($shown())->toBe(['insight:'.$flow, 'insight:'.$c, 'insight:'.$d]);
});

it('el botón de una recomendación dice lo que hace: lo que se arregla fuera de la app, o no cabe en un botón, abre la recomendación', function () {
    $this->strategyWorld(channels: ['email']);
    $outside = briefInsight($this, 'low_stock_stars', 'critical', ['kind' => 'url', 'label' => 'Repón Tijeras de podar Truper en tu tienda', 'url' => 'https://tienda.co/wp-admin/post.php?post=9']);
    $long = briefInsight($this, 'data_drift', 'warning', ['label' => 'Abre el sitio y revisa la conexión y la importación', 'to' => 'sitios/st_1']);
    $click = briefInsight($this, 'fatigue', 'info', ['kind' => 'limit_frequency', 'label' => 'Baja el límite a 2 mensajes', 'to' => 'campanas', 'payload' => ['marketing_per_week' => 2]]);

    $points = collect($this->brief($this->ws, $this->owner)->all())->keyBy('key');
    foreach ([$outside, $long, $click] as $insight) {
        expect($points['insight:'.$insight]->action)->toBe('Ver la recomendación')->and($points['insight:'.$insight]->fix)->toMatchArray(['kind' => 'link', 'to' => 'hallazgos/'.$insight]);
    }
});

it('las estrategias con el mismo problema son un solo punto', function () {
    $this->strategyWorld(channels: ['email', 'whatsapp']);
    $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/activate'))->assertOk();
    DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'email')->update(['status' => 'disconnected']);

    // La fuente sola: en la lista, el correo desconectado lo puede decir antes la automatización que se detuvo por lo mismo.
    $points = $this->inWs(fn () => app(StrategySource::class)->points($this->ws, BriefContext::for($this->ws, WorkspaceRole::Owner)));
    $points = array_values(array_filter($points, fn (BriefPoint $p) => str_starts_with($p->key, 'strategy_attention:')));
    expect($points)->toHaveCount(1)
        ->and($points[0]->title)->toBe('2 estrategias necesitan tu atención')
        ->and($points[0]->why)->toContain('desconectado')
        ->and($points[0]->fix['payload']['strategies'])->toBe(['abandoned_cart', 'back_in_stock']);
    // A quien solo mira no se le pide algo que no puede arreglar: lo ve en «Tus estrategias».
    expect(implode(' ', $this->keys($this->brief($this->ws, null, WorkspaceRole::Viewer)->all())))->not->toContain('strategy_attention');
});

it('con el único canal desconectado hay una sola cosa por arreglar: conectar y «2 estrategias necesitan tu atención» no salen las dos', function () {
    $this->strategyWorld(channels: ['email']);
    $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/activate'))->assertOk();
    $this->inWs(fn () => WorkspaceOnboarding::query()->create(['completed_at' => now()]));
    DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'email')->update(['status' => 'disconnected']);

    $about = function (): array {
        $brief = $this->brief($this->ws, $this->owner);

        return array_values(array_intersect($this->keys([...$brief->all(), ...$brief->noticeOnly]), ['connect_channel', 'strategy_attention:channel_down', 'strategy_attention:no_channel']));
    };
    expect($about())->toHaveCount(1);

    DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->delete();
    expect($about())->toHaveCount(1);
});

it('los chats que esperan salen en la lista solo si su tarjeta de arriba no está', function () {
    $this->strategyWorld(channels: ['whatsapp']);
    $account = (string) DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->value('id');
    DB::table('conversations')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => strtoupper((string) Str::ulid()), 'channel_account_id' => $account,
        'status' => 'open', 'awaiting_since' => now()->subHours(3), 'last_inbound_at' => now()->subMonths(2), 'created_at' => now()->subMonths(2), 'updated_at' => now()]);
    expect($this->keys($this->brief($this->ws, $this->owner)->all()))->not->toContain('reply_conversations');

    DB::table('channel_accounts')->where('id', $account)->update(['status' => 'disconnected']);
    expect($this->keys($this->brief($this->ws, $this->owner)->all()))->toContain('reply_conversations');
});
