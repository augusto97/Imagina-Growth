<?php

declare(strict_types=1);

use App\Domain\Flows\Models\Flow;
use App\Domain\Home\Actions\DismissTodayItem;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Home\Support\BriefFixtures;

uses(BriefFixtures::class);

/*
 * «Para hoy» es una sola lista (0.89.0, docs/diseno/se-mantiene-solo.md §2): el Inicio, el aviso de la mañana y «¿qué hago hoy?» la
 * piden a `MorningBrief`. Aquí, con puntos de ejemplo: el orden, un punto por grupo entre los tres primeros, lo que se descarta y lo
 * que no se repite.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
});

it('primero lo que pierde dinero, después lo que puede traer más y al final lo que mejora; dentro de cada uno, lo que más mueve', function () {
    $this->onlyPoints([
        $this->point('mejora', 'agent', BriefPoint::IMPROVE, money: 9_000_000),
        $this->point('trae_poco', 'insights', BriefPoint::GAIN, money: 100_000),
        $this->point('trae_mucho', 'strategy', BriefPoint::GAIN, money: 5_000_000),
        $this->point('pierde_sin_cifra', 'flows', BriefPoint::LOSING),
        $this->point('pierde', 'money', BriefPoint::LOSING, money: 20_000),
        $this->point('configurar', 'setup', BriefPoint::LOSING),
    ]);

    $brief = $this->brief($this->ws, $this->owner);
    expect($this->keys($brief->all()))->toBe(['configurar', 'pierde', 'pierde_sin_cifra', 'trae_mucho', 'trae_poco', 'mejora'])
        ->and($this->keys($brief->top))->toBe(['configurar', 'pierde', 'pierde_sin_cifra']);
});

it('entre los tres primeros nunca hay dos del mismo grupo; los demás quedan en «Ver los otros»', function () {
    $this->onlyPoints([
        $this->point('a1', 'flows', BriefPoint::LOSING, money: 900),
        $this->point('a2', 'flows', BriefPoint::LOSING, money: 800),
        $this->point('a3', 'flows', BriefPoint::LOSING, money: 700),
        $this->point('b1', 'agent', BriefPoint::IMPROVE),
    ]);

    $brief = $this->brief($this->ws, $this->owner);
    expect($this->keys($brief->top))->toBe(['a1', 'b1'])->and($this->keys($brief->more))->toBe(['a2', 'a3']);
});

it('lo que una persona descarta no lo ve ella, y los demás sí', function () {
    $this->onlyPoints([$this->point('uno', 'agent'), $this->point('dos', 'flows')]);
    $other = $this->addMember($this->ws, WorkspaceRole::Marketing);
    app(DismissTodayItem::class)->handle($this->ws, (string) $this->owner->id, 'uno', 'later');

    expect($this->keys($this->brief($this->ws, $this->owner)->all()))->toBe(['dos'])
        ->and($this->keys($this->brief($this->ws, $other, WorkspaceRole::Marketing)->all()))->toEqualCanonicalizing(['uno', 'dos']);
});

it('«Más tarde» son 3 días, «Ya lo hice» 30 y «No me interesa» 90', function (string $reason, int $days) {
    $this->onlyPoints([$this->point('uno')]);
    $until = app(DismissTodayItem::class)->handle($this->ws, (string) $this->owner->id, 'uno', $reason);
    expect(CarbonImmutable::now()->diffInDays($until))->toEqualWithDelta($days, 0.01);

    $this->travelTo($until->subMinute());
    expect($this->brief($this->ws, $this->owner)->all())->toBe([]);
    $this->travelTo($until->addMinute());
    expect($this->keys($this->brief($this->ws, $this->owner)->all()))->toBe(['uno']);
})->with([['later', 3], ['done', 30], ['not_relevant', 90]]);

it('la misma automatización o estrategia sale una sola vez, aunque la digan dos fuentes', function () {
    $flow = app(CurrentWorkspace::class)->run($this->ws, fn () => Flow::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Carrito', 'template_key' => 'abandoned_cart', 'status' => 'active', 'trigger' => []])->publicId());
    $this->onlyPoints([
        // Lo dice la fuente de automatizaciones, con su propio arreglo, y también la de estrategias.
        $this->point('strategy_attention:x', 'strategy', BriefPoint::LOSING, payload: ['strategies' => ['abandoned_cart']], to: 'estrategias/abandoned_cart'),
        $this->point('strategy_attention:y', 'strategy', BriefPoint::LOSING, payload: ['strategies' => ['abandoned_cart', 'back_in_stock']], to: 'estrategias'),
        $this->point('flow_stopped:'.$flow, 'flows', BriefPoint::LOSING, to: 'automatizaciones/'.$flow),
        // Prender la misma estrategia, como recomendación y como sugerencia.
        $this->point('insight:1', 'insights', BriefPoint::GAIN, money: 500, payload: ['strategy' => 'welcome']),
        $this->point('activate_strategy:welcome', 'strategy', BriefPoint::GAIN, to: 'estrategias/welcome'),
    ]);

    // La que habla de dos estrategias se queda: una de ellas todavía no la dice nadie más.
    expect($this->keys($this->brief($this->ws, $this->owner)->all()))->toBe(['flow_stopped:'.$flow, 'strategy_attention:y', 'insight:1']);
});

it('lo que ya dice un aviso de arriba del Inicio no se repite', function () {
    $this->onlyPoints([$this->point('flow:1', 'flows', BriefPoint::LOSING, payload: ['cause' => 'whatsapp_down']), $this->point('flow:2', 'agent', payload: ['cause' => 'otra'])]);
    DB::table('channel_accounts')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WhatsApp', 'status' => 'disconnected', 'is_default' => true, 'created_at' => now(), 'updated_at' => now()]);

    expect($this->keys($this->brief($this->ws, $this->owner)->all()))->toBe(['flow:2']);
});

it('lo que se arregla con una sola cosa sale una vez, aunque la cuenten varias fuentes', function () {
    $connect = fn (bool $noticeOnly) => $this->point('connect_channel', 'setup', BriefPoint::LOSING, payload: ['cause' => ['whatsapp_down', 'channel:whatsapp', 'channel:email']], noticeOnly: $noticeOnly);
    $rest = [
        $this->point('strategy_attention:channel_down', 'strategy', BriefPoint::LOSING, payload: ['strategies' => ['abandoned_cart', 'back_in_stock'], 'cause' => 'channel:email'], to: 'estrategias'),
        // Las automatizaciones llevan la causa en la clave.
        $this->point('flow_stopped:channel:email', 'flows', BriefPoint::LOSING, to: 'conexiones'),
        $this->point('flow_stopped:channel:sms', 'flows', BriefPoint::LOSING, to: 'conexiones'),
    ];
    $this->onlyPoints([$connect(false), ...$rest]);
    expect($this->keys($this->brief($this->ws, $this->owner)->all()))->toBe(['connect_channel', 'flow_stopped:channel:sms']);

    // El que solo va en el aviso no le quita el lugar en el Inicio a otro: allí nadie más lo dice.
    $this->onlyPoints([$connect(true), ...$rest]);
    $brief = $this->brief($this->ws, $this->owner);
    expect($this->keys($brief->all()))->toBe(['flow_stopped:channel:email', 'flow_stopped:channel:sms'])->and($brief->noticeOnly)->toBe([]);
});

it('lo que solo va en el aviso de la mañana no ocupa un lugar en el Inicio', function () {
    $this->onlyPoints([$this->point('solo_aviso', 'money', BriefPoint::LOSING, noticeOnly: true), $this->point('uno', 'agent')]);

    $brief = $this->brief($this->ws, $this->owner);
    expect($this->keys($brief->all()))->toBe(['uno'])->and($this->keys($brief->noticeOnly))->toBe(['solo_aviso']);
});

it('el Inicio trae los puntos de cualquier fuente, con su botón y sin lo que el servidor necesita para arreglarlo', function () {
    // Lo que cada arreglo necesita para dejarse listo; quien no lo trae, o un tipo que nadie atiende todavía, lleva al lugar.
    $payloads = ['campaign' => ['segments' => ['sg_1'], 'about' => 'el grupo', 'email' => 'winback_1'], 'answer' => ['question' => 'aqs_1'], 'flow' => ['strategy' => 'abandoned_cart']];
    $this->onlyPoints(array_map(fn (string $kind, string $group) => $this->point('p_'.$kind, $group, kind: $kind, payload: ['secreto' => 'x'] + ($payloads[$kind] ?? []), to: 'sitio/'.$kind),
        BriefPoint::FIXES, ['insights', 'agent', 'strategy', 'flows', 'money']));

    $today = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/home")->assertOk()->json('today');
    $all = [...$today['points'], ...$today['more']];
    expect($today['points'])->toHaveCount(3)->and($all)->toHaveCount(5)
        ->and(array_column(array_column($all, 'fix'), 'kind', 'to'))->toEqualCanonicalizing(['sitio/campaign' => 'campaign', 'sitio/answer' => 'answer', 'sitio/flow' => 'flow', 'sitio/flow_change' => 'link', 'sitio/link' => 'link'])
        ->and(json_encode($today))->not->toContain('secreto')
        ->and($today['points'][0])->toHaveKeys(['key', 'group', 'urgency', 'title', 'why', 'action', 'fix', 'dismissible', 'seen', 'requested_by'])
        ->and($today['quiet'])->toBeNull();
});

it('sin nada pendiente dice cómo fue ayer, con las mismas palabras del resumen de la mañana', function () {
    $this->onlyPoints([]);
    $at = CarbonImmutable::parse('2026-11-19 15:00', 'America/Bogota')->utc();
    DB::table('ai_agent_turns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'conversation_id' => strtoupper((string) Str::ulid()), 'mode' => 'auto', 'status' => 'replied',
        'is_test' => false, 'created_at' => $at, 'updated_at' => $at]);

    expect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/home")->assertOk()->json('today'))
        ->toMatchArray(['points' => [], 'more' => [], 'quiet' => ['date' => '2026-11-19', 'text' => 'Ayer la IA atendió 1 chat y lo resolvió sola.']]);
});

it('un día sin chats ni ventas no tiene nada que contar', function () {
    $this->onlyPoints([]);

    expect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/home")->assertOk()->json('today.quiet'))->toBe(['date' => '2026-11-19', 'text' => '']);
});
