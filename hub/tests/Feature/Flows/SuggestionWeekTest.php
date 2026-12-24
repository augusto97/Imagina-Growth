<?php

use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowHealthCheck;
use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Templates\Models\Template;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Support\SuggestionFixtures;

uses(SuggestionFixtures::class);

/*
 * La mejora de la semana (0.89.0, docs/diseno/se-mantiene-solo.md §4): una por negocio, la que le llega a más gente, probada antes de
 * proponerla, y sin insistir en lo que ya se decidió.
 */
beforeEach(fn () => $this->suggestionWorld());

it('propone una sola, la que le llega a más gente, y nada más hasta el otro lunes', function () {
    $this->emailCart(25, 'Pocos');
    $busy = $this->emailCart(60, 'Muchos');

    $first = $this->suggest();
    expect($first?->flow_id)->toBe($busy->id)
        ->and($first->rule)->toBe('missing_channel')
        ->and($first->status)->toBe(FlowSuggestion::OPEN)
        ->and($first->base_version_id)->toBe($busy->current_version_id)
        ->and($first->week->toDateString())->toBe('2026-11-23')
        ->and($first->facts)->toMatchArray(['entered' => 60, 'people' => 60, 'whatsapp' => ['CO' => 60]])
        ->and($this->suggest())->toBeNull();

    // Domingo a la noche en Bogotá ya es lunes en UTC: la semana es la del negocio.
    $this->travelTo($this->bogota('2026-11-29 23:00'));
    expect($this->suggest())->toBeNull();

    $this->travelTo($this->bogota('2026-11-30 05:50'));
    $second = $this->suggest();
    expect($second?->flow_id)->not->toBe($busy->id)
        ->and($second->week->toDateString())->toBe('2026-11-30')
        ->and($first->refresh()->status)->toBe(FlowSuggestion::EXPIRED);
});

it('si no hay otra, la que nadie ha contestado sigue ahí', function () {
    $this->emailCart();
    $first = $this->suggest();

    $this->travelTo($this->bogota('2026-11-30 05:50'));

    expect($this->suggest())->toBeNull()
        ->and($first->refresh()->status)->toBe(FlowSuggestion::OPEN);
});

it('no toca la que alguien está cambiando, la recién publicada, la apagada, la que no está enviando ni la que ya tiene una mejora andando', function (Closure $case) {
    $flow = $this->emailCart();
    $this->in(fn () => $case($this, $flow));

    expect($this->suggest())->toBeNull();
})->with([
    'con cambios sin publicar' => [fn ($t, Flow $flow) => app(SaveFlow::class)->saveDraft($flow, $flow->currentVersion()->graph)],
    'publicada hace diez días' => [fn ($t, Flow $flow) => FlowVersion::query()->whereKey($flow->current_version_id)->update(['published_at' => now()->subDays(10)])],
    'en pausa' => [fn ($t, Flow $flow) => app(ChangeFlowStatus::class)->handle($flow, Flow::PAUSED)],
    'sin enviar' => [fn ($t, Flow $flow) => FlowHealthCheck::query()->create(['flow_id' => $flow->id, 'workspace_id' => $t->ws->id, 'state' => 'stopped', 'cause' => 'quiet', 'checked_at' => now()])],
    'esperando a Meta' => [fn ($t, Flow $flow) => pastSuggestion($t, $flow, ['rule' => 'idle_last', 'status' => FlowSuggestion::WAITING])],
    'en el borrador' => [fn ($t, Flow $flow) => pastSuggestion($t, $flow, ['rule' => 'idle_last', 'status' => FlowSuggestion::DRAFTED])],
    'aplicada y sin medir' => [fn ($t, Flow $flow) => pastSuggestion($t, $flow, ['rule' => 'idle_last', 'status' => FlowSuggestion::APPLIED, 'applied_at' => now()->subDays(15)])],
]);

it('no insiste: lo que dijeron que no, nunca; lo aplicado, en tres meses; lo que quedó sin contestar, en cuatro semanas', function (array $past, bool $again) {
    $flow = $this->emailCart();
    $this->in(fn () => pastSuggestion($this, $flow, $past));

    expect($this->suggest() !== null)->toBe($again);
})->with([
    'no, gracias' => [['status' => 'dismissed', 'ago' => 400], false],
    'volvió a como estaba' => [['status' => 'reverted', 'ago' => 400], false],
    'aplicada hace 80 días' => [['status' => 'applied', 'ago' => 80], false],
    'aplicada hace 100 días' => [['status' => 'applied', 'ago' => 100], true],
    'sin contestar hace 20 días' => [['status' => 'expired', 'ago' => 20], false],
    'sin contestar hace 30 días' => [['status' => 'expired', 'ago' => 30], true],
]);

it('antes de proponer prueba que se pueda publicar, sin dejar nada creado ni mandar nada a Meta', function () {
    $flow = $this->emailCart();
    $before = [DB::table('templates')->count(), DB::table('wa_templates')->count(), DB::table('flow_versions')->count()];

    expect($this->suggest()?->rule)->toBe('missing_channel')
        ->and([DB::table('templates')->count(), DB::table('wa_templates')->count(), DB::table('flow_versions')->count()])->toBe($before)
        ->and($this->in(fn () => $flow->refresh()->draftVersion()))->toBeNull();
});

it('si el recorrido como quedaría no se puede publicar, no lo propone', function () {
    $flow = $this->emailCart();
    // El negocio archivó el segundo correo: no vuelve por una mejora, y así no se podría publicar.
    $this->in(fn () => Template::query()->where('library_key', 'abandoned_checkout')->update(['status' => 'archived']));

    expect($this->suggest())->toBeNull()
        ->and($this->in(fn () => $flow->refresh()->draftVersion()))->toBeNull()
        ->and($this->in(fn () => Template::query()->where('library_key', 'abandoned_checkout')->pluck('status')->all()))->toBe(['archived']);
});

it('sin gente suficiente no propone nada', function () {
    $this->emailCart(12);

    expect($this->suggest())->toBeNull();
});

describe('el asunto lo escribe la IA', function () {
    /** Un correo que abren 10 de 120. */
    function unopened($t): Flow
    {
        $t->whatsappNumber(null);
        $t->libraryTemplate('post_purchase');
        $flow = $t->handmade('order.completed', ['em1' => ['send_email', ['template_key' => 'post_purchase', 'kind' => 'marketing']]]);
        $t->people($flow, 110, ['em1' => ''], ['ago' => 20]);
        $t->people($flow, 10, ['em1' => 'opened'], ['ago' => 20]);

        return $flow;
    }

    it('toma el primero que se puede enviar: distinto, corto y con los datos que ya usa', function () {
        $flow = unopened($this);
        $now = $this->in(fn () => Template::query()->where('channel', 'email')->orderBy('created_at')->first()->subject);
        $ai = FakeAiGateway::install()->replyJson(['variants' => [$now, 'Tu pedido {{ pedido.numero }} te espera', '«{{ contacto.nombre | default: \'Hola\' }}, esto te va a gustar»']]);

        $suggestion = $this->suggest();

        expect($suggestion?->rule)->toBe('no_opens')
            ->and($suggestion->change['templates'][0]['subject'])->toBe("{{ contacto.nombre | default: 'Hola' }}, esto te va a gustar")
            ->and($suggestion->facts)->toMatchArray(['sent' => 120, 'opened' => 10, 'subject' => $now])
            ->and($ai->requests)->toHaveCount(1)
            ->and($flow->id)->toBe($suggestion->flow_id);
    });

    it('sin IA, sin saldo o si nada sirve, no la propone', function (Closure $ai) {
        unopened($this);
        $ai(FakeAiGateway::install());

        expect($this->suggest())->toBeNull();
    })->with([
        'sin saldo' => [fn (FakeAiGateway $ai) => $ai->failWith('budget')],
        'con datos que no hay' => [fn (FakeAiGateway $ai) => $ai->replyJson(['variants' => ['Tu pedido {{ pedido.numero }} te espera']])],
        'muy largo' => [fn (FakeAiGateway $ai) => $ai->replyJson(['variants' => [str_repeat('Muy largo ', 11)]])],
        'con la plantilla rota' => [fn (FakeAiGateway $ai) => $ai->replyJson(['variants' => ['Hola {{ contacto.nombre', '']])],
    ]);

    it('si gana otra mejora, no gasta IA', function () {
        $this->emailCart(200);
        $ai = FakeAiGateway::install();

        expect($this->suggest()?->rule)->toBe('missing_channel')
            ->and($ai->requests)->toBe([]);
    });
});

/** Una mejora de antes de esa automatización. */
function pastSuggestion($t, Flow $flow, array $more): FlowSuggestion
{
    $at = CarbonImmutable::now()->subDays($more['ago'] ?? 10);
    $past = new FlowSuggestion;
    $past->forceFill(array_diff_key($more, ['ago' => 1]) + [
        'workspace_id' => $t->ws->id, 'flow_id' => $flow->id, 'rule' => 'missing_channel', 'week' => $at->startOfWeek()->toDateString(), 'status' => 'open',
        'base_version_id' => $flow->current_version_id, 'change' => ['graph' => [], 'marks' => ['added' => [], 'changed' => [], 'removed' => []], 'templates' => []],
        'applied_at' => ($more['status'] ?? '') === 'applied' ? $at : null, 'result_at' => isset($more['ago']) ? $at->addDays(14) : null, 'created_at' => $at,
    ])->save();

    return $past;
}
