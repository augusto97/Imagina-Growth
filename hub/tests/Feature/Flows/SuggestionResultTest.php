<?php

use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Flows\Suggestions\DecideSuggestion;
use App\Domain\Flows\Suggestions\MeasureSuggestion;
use App\Domain\Flows\Suggestions\SuggestionText;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\SuggestionFixtures;

uses(SuggestionFixtures::class);

/*
 * Cómo le fue a una mejora (0.89.0, docs/diseno/se-mantiene-solo.md §4): el mismo tramo de días antes y después, con el criterio de
 * `FlowAnalytics`; con pocas personas espera, y si no alcanza lo dice.
 */
beforeEach(function () {
    $this->suggestionWorld();
    $this->libraryTemplate('wa_abandoned_cart_1');
});

/** El carrito que ya tiene la mejora puesta, con quienes pasaron en los 14 días de antes. */
function improved($t, int $people, int $won, array $more = []): FlowSuggestion
{
    $flow = $t->emailCart($people - $won);
    $t->people($flow, $won, ['em1' => 'opened'], ['whatsapp' => true, 'won' => true]);
    if ($more !== []) {
        $flow->forceFill($more)->save();
    }

    return $t->in(fn () => app(DecideSuggestion::class)->apply($t->ws, $t->suggest(), $t->owner->id));
}

/** Quienes entraron con el cambio, a los tantos días de aplicarlo. */
function since($t, FlowSuggestion $suggestion, int $people, int $won, int $day = 5, array $got = ['wa1' => ''], array $more = []): void
{
    $flow = $t->in(fn () => Flow::query()->find($suggestion->flow_id));
    $ago = (int) CarbonImmutable::parse($suggestion->applied_at)->addDays($day)->diffInDays(now(), false);
    $t->people($flow, $people - $won, $got, $more + ['ago' => $ago, 'version' => $suggestion->applied_version_id]);
    $t->people($flow, $won, $got, $more + ['ago' => $ago, 'version' => $suggestion->applied_version_id, 'won' => true]);
}

function measure($t, FlowSuggestion $suggestion): ?array
{
    $done = $t->in(fn () => app(MeasureSuggestion::class)->handle($suggestion->refresh()));
    expect($suggestion->refresh()->result_at !== null)->toBe($done);

    return $suggestion->result;
}

it('compara los 14 días de después con los 14 de antes', function (array $before, array $after, string $verdict, string $text, string $advice) {
    $suggestion = improved($this, ...$before);
    $this->travelTo(now()->addDays(13));
    since($this, $suggestion, ...$after);
    expect(measure($this, $suggestion))->toBeNull(); // todavía no

    $this->travelTo(now()->addDay());
    $result = measure($this, $suggestion);

    expect($result)->toMatchArray(['verdict' => $verdict, 'kind' => 'goal', 'days' => 14, 'before' => ['people' => $before[0], 'reached' => $before[1]], 'after' => ['people' => $after[0], 'reached' => $after[1]]])
        ->and($suggestion->closed_at)->toBeNull()
        ->and($this->in(fn () => SuggestionText::result($suggestion)))->toBe(['text' => $text, 'advice' => $advice, 'span' => 'Comparamos los 14 días de antes con los 14 de después.']);
})->with([
    'mejor' => [[60, 5], [60, 18], 'better', 'Desde el cambio compran 30 de cada 100 personas; antes, 8,3.', 'Funcionó: déjala así.'],
    'peor' => [[60, 18], [60, 5], 'worse', 'Desde el cambio compran 8,3 de cada 100 personas; antes, 30.', 'Te conviene volver a como estaba.'],
    'parecido' => [[60, 12], [60, 15], 'same', 'Desde el cambio compran 25 de cada 100 personas; antes, 20.', 'La diferencia es pequeña y puede ser casualidad.'],
    'igual' => [[60, 12], [60, 12], 'same', 'Desde el cambio compran 20 de cada 100 personas; antes, 20.', 'Todo sigue igual que antes.'],
]);

it('solo cuenta lo que pasó en ese tramo, sin el grupo de control ni las pruebas', function () {
    $suggestion = improved($this, 40, 4);
    $flow = $this->in(fn () => Flow::query()->find($suggestion->flow_id));
    // Antes del tramo de antes, el grupo de control y una prueba: ninguno entra en la cuenta.
    $this->people($flow, 30, [], ['ago' => 20, 'won' => true, 'version' => $suggestion->base_version_id]);
    $this->people($flow, 30, [], ['ago' => 5, 'won' => true, 'holdout' => true, 'version' => $suggestion->base_version_id]);
    $this->people($flow, 30, [], ['ago' => 5, 'won' => true, 'test' => true, 'version' => $suggestion->base_version_id]);
    // Quien entró antes del cambio y compró después ya no cuenta para «antes».
    $this->people($flow, 10, [], ['ago' => 1, 'won' => true, 'version' => $suggestion->base_version_id]);
    $this->travelTo(now()->addDays(14));
    since($this, $suggestion, 40, 6);
    // Entró a los 13 días y compró a los 16: cuenta como persona, no como venta.
    since($this, $suggestion, 5, 5, day: 13);
    // Terminó en un filtro: no recibió nada.
    since($this, $suggestion, 8, 0);
    DB::table('flow_runs')->where('flow_version_id', $suggestion->applied_version_id)->where('exit_reason', 'completed')->orderByDesc('id')->limit(8)->update(['exit_reason' => 'filter']);

    expect(measure($this, $suggestion))->toMatchArray(['before' => ['people' => 50, 'reached' => 4], 'after' => ['people' => 45, 'reached' => 6]]);
});

it('con pocas personas espera hasta los 28 días y compara ese mismo tramo', function () {
    $suggestion = improved($this, 25, 2);
    $this->people($this->in(fn () => Flow::query()->find($suggestion->flow_id)), 15, [], ['ago' => 22, 'version' => $suggestion->base_version_id]);
    $this->travelTo(now()->addDays(14));
    since($this, $suggestion, 20, 3);
    expect(measure($this, $suggestion))->toBeNull();

    $this->travelTo(now()->addDays(14));
    since($this, $suggestion, 20, 4, day: 20);

    expect(measure($this, $suggestion))->toMatchArray(['verdict' => 'same', 'days' => 28, 'before' => ['people' => 40, 'reached' => 2], 'after' => ['people' => 40, 'reached' => 7]]);
});

it('si no alcanza ni en 28 días, lo dice sin comparar', function () {
    $suggestion = improved($this, 25, 2);
    $this->travelTo(now()->addDays(28));
    since($this, $suggestion, 11, 3);

    expect(measure($this, $suggestion))->toMatchArray(['verdict' => 'few'])
        ->and($this->in(fn () => SuggestionText::result($suggestion)))->toBe([
            'text' => 'Pasaron pocas personas para saber si sirvió: 11 desde el cambio y 25 antes. Déjala así o vuelve a como estaba.', 'advice' => null, 'span' => null,
        ]);
});

it('si la cambiaron otra vez no compara: no se sabe qué hizo cada cambio', function () {
    $suggestion = improved($this, 60, 5);
    $this->in(function () use ($suggestion) {
        $flow = Flow::query()->find($suggestion->flow_id);
        app(SaveFlow::class)->saveDraft($flow, $flow->currentVersion()->graph);
        app(PublishFlow::class)->handle($flow->refresh());
    });
    $this->travelTo(now()->addDays(14));

    expect(measure($this, $suggestion))->toBe(['verdict' => 'changed'])
        ->and($suggestion->closed_at)->not->toBeNull();
});

it('sin una meta cuenta quién hizo clic o respondió', function () {
    $suggestion = improved($this, 40, 0, ['goal' => null]);
    $flow = $this->in(fn () => Flow::query()->find($suggestion->flow_id));
    $this->people($flow, 4, ['em1' => 'clicked'], ['version' => $suggestion->base_version_id]);
    $this->travelTo(now()->addDays(14));
    since($this, $suggestion, 30, 0);
    since($this, $suggestion, 14, 0, got: ['wa1' => 'replied']);

    expect(measure($this, $suggestion))->toMatchArray(['kind' => 'engaged', 'verdict' => 'better', 'before' => ['people' => 44, 'reached' => 4], 'after' => ['people' => 44, 'reached' => 14]])
        ->and($this->in(fn () => SuggestionText::result($suggestion))['text'])->toBe('Desde el cambio hacen clic o responden 31,8 de cada 100 personas; antes, 9,1.');
});

it('el asunto nuevo se mide contra el de siempre, que salió los mismos días', function (int $old, int $new, string $verdict, string $text, string $advice) {
    $this->whatsappNumber(null);
    $this->libraryTemplate('post_purchase');
    $flow = $this->handmade('order.completed', ['em1' => ['send_email', ['template_key' => 'post_purchase', 'kind' => 'marketing']]]);
    $this->people($flow, 110, ['em1' => ''], ['ago' => 20]);
    $this->people($flow, 10, ['em1' => 'opened'], ['ago' => 20]);
    FakeAiGateway::install()->replyJson(['variants' => ['Tenemos algo para ti']]);
    $suggestion = $this->in(fn () => app(DecideSuggestion::class)->apply($this->ws, $this->suggest(), $this->owner->id));
    [$a, $b] = [$suggestion->fact('a'), $suggestion->fact('b')];
    $this->travelTo(now()->addDays(14));
    foreach ([$a => $old, $b => $new] as $node => $opened) {
        since($this, $suggestion, 60 - $opened, 0, got: [$node => '']);
        since($this, $suggestion, $opened, 0, got: [$node => 'opened']);
    }

    expect(measure($this, $suggestion))->toMatchArray(['kind' => 'opens', 'verdict' => $verdict, 'before' => ['people' => 60, 'reached' => $old], 'after' => ['people' => 60, 'reached' => $new]])
        ->and($this->in(fn () => SuggestionText::result($suggestion)))->toBe(['text' => $text, 'advice' => $advice, 'span' => 'Los dos salieron en los mismos 14 días.']);
})->with([
    'lo abren más' => [6, 21, 'better', 'El asunto nuevo lo abren 35 de cada 100 personas; el de siempre, 10.', 'El asunto nuevo funciona mejor.'],
    'lo abren menos' => [21, 6, 'worse', 'El asunto nuevo lo abren 10 de cada 100 personas; el de siempre, 35.', 'Te conviene dejar el de siempre.'],
    'parecido' => [9, 12, 'same', 'El asunto nuevo lo abren 20 de cada 100 personas; el de siempre, 15.', 'La diferencia es pequeña y puede ser casualidad.'],
]);

it('con el aviso puesto, cuenta cuántas respuestas se contestaron en un día', function () {
    $this->libraryTemplate('wa_abandoned_checkout');
    $flow = $this->handmade('cart.abandoned', ['w1' => ['wait', ['mode' => 'duration', 'duration' => ['value' => 1, 'unit' => 'hours']]], 'wa1' => ['send_whatsapp', ['template_key' => 'wa_abandoned_cart_1', 'kind' => 'marketing']],
        'w2' => ['wait', ['mode' => 'duration', 'duration' => ['value' => 1, 'unit' => 'days']]], 'wa2' => ['send_whatsapp', ['template_key' => 'wa_abandoned_checkout', 'kind' => 'marketing']]]);
    $this->people($flow, 7, ['wa1' => 'replied']);
    $suggestion = $this->suggest();
    expect($suggestion?->rule)->toBe('unseen_replies');
    $this->in(fn () => app(DecideSuggestion::class)->apply($this->ws, $suggestion, $this->owner->id));
    $this->travelTo(now()->addDays(14));
    $people = $this->people($flow, 6, ['wa1' => 'replied'], ['ago' => 9, 'version' => $suggestion->refresh()->applied_version_id]);
    // A cinco les contestaron a las dos horas.
    $answered = DB::table('messages')->whereIn('contact_id', array_slice($people, 0, 5))->get(['contact_id', 'replied_at']);
    DB::table('messages')->insert($answered->map(fn ($m): array => [
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $m->contact_id, 'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'source_id' => null,
        'idempotency_key' => 'inbox:'.$m->contact_id, 'status' => 'delivered', 'created_at' => CarbonImmutable::parse($m->replied_at)->addHours(2), 'updated_at' => $m->replied_at,
    ])->all());

    expect(measure($this, $suggestion))->toMatchArray(['kind' => 'replies', 'verdict' => 'told', 'before' => ['people' => 7, 'reached' => 0], 'after' => ['people' => 6, 'reached' => 5]])
        ->and($this->in(fn () => SuggestionText::result($suggestion)))->toBe([
            'text' => 'Desde el cambio respondieron 6 personas y 5 recibieron respuesta en menos de un día. Antes, ninguna de 7.', 'advice' => null, 'span' => 'Comparamos los 14 días de antes con los 14 de después.',
        ]);
});

it('con el descuento al final también dice cuántos se entregaron', function () {
    $suggestion = improved($this, 40, 8);
    $suggestion->forceFill(['rule' => 'coupon_first'])->save();
    $coupon = fn (int $n, int $ago) => DB::table('coupons_issued')->insert(array_map(fn (): array => [
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'code' => Str::random(12), 'source_type' => 'flow', 'source_id' => $suggestion->flow_id,
        'kind' => 'percent', 'amount' => 10, 'status' => 'active', 'created_at' => now()->subDays($ago), 'updated_at' => now(),
    ], range(1, $n)));
    $this->travelTo(now()->addDays(14));
    since($this, $suggestion, 40, 9);
    $coupon(38, 20);
    $coupon(12, 5);

    expect(measure($this, $suggestion))->toMatchArray(['coupons' => ['before' => 38, 'after' => 12]])
        ->and($this->in(fn () => SuggestionText::result($suggestion))['text'])->toBe('Desde el cambio compran 23 de cada 100 personas; antes, 20. Descuentos entregados: 12; antes, 38.');
});
