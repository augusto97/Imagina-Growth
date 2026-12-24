<?php

use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Jobs\SuggestFlowChangeJob;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Flows\Suggestions\DecideSuggestion;
use App\Domain\Flows\Suggestions\ReviewSuggestions;
use App\Domain\Messaging\Models\WaTemplate;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\SuggestionFixtures;

uses(SuggestionFixtures::class);

/*
 * Lo de todos los días con las mejoras (0.89.0, `igr:flows:suggest`): la de la semana el lunes, cómo les fue a las aplicadas, las que ya no
 * vienen al caso y las que esperaban a Meta.
 */
beforeEach(function () {
    $this->suggestionWorld();
    $this->review = fn () => $this->in(fn () => app(ReviewSuggestions::class)->handle($this->ws->refresh()));
    $this->all = fn (): array => $this->in(fn () => FlowSuggestion::query()->orderBy('created_at')->orderBy('id')->pluck('status')->all());
});

it('la busca una vez por semana: los demás días ni la calcula', function () {
    $this->emailCart(25, 'Pocos');
    $this->emailCart(60, 'Muchos');
    $this->travelTo($this->bogota('2026-11-30 05:50'));
    ($this->review)();
    expect(($this->all)())->toBe([FlowSuggestion::OPEN]);

    // El martes no vuelve a leer los mensajes del mes.
    $this->travelTo($this->bogota('2026-12-01 05:50'));
    DB::enableQueryLog();
    ($this->review)();
    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, '`messages`') || str_contains($sql, '`flow_runs`'))->all())->toBe([]);
    DB::disableQueryLog();

    $this->travelTo($this->bogota('2026-12-07 05:50'));
    ($this->review)();
    expect(($this->all)())->toBe([FlowSuggestion::EXPIRED, FlowSuggestion::OPEN]);
});

it('si el lunes falló, la busca el martes', function () {
    $this->emailCart();
    $this->travelTo($this->bogota('2026-11-30 05:50'));
    $down = true;
    DB::listen(function (QueryExecuted $query) use (&$down): void {
        throw_if($down && str_contains($query->sql, '`contact_consents`'), new RuntimeException('sin base'));
    });
    ($this->review)();
    expect(($this->all)())->toBe([]);

    $down = false;
    $this->travelTo($this->bogota('2026-12-01 05:50'));
    ($this->review)();
    expect(($this->all)())->toBe([FlowSuggestion::OPEN]);
});

it('retira la que ya no viene al caso', function (Closure $change, string $status, int $days = 1) {
    $flow = $this->emailCart();
    $suggestion = $this->suggest();
    $this->in(fn () => $change($this, $flow->refresh(), $suggestion));

    $this->travelTo(now()->addDays($days));
    ($this->review)();

    expect($suggestion->refresh()->status)->toBe($status);
})->with([
    'publicaron otra versión' => [function ($t, Flow $flow) {
        app(SaveFlow::class)->saveDraft($flow, $flow->currentVersion()->graph);
        app(PublishFlow::class)->handle($flow->refresh());
    }, FlowSuggestion::EXPIRED],
    'la archivaron' => [fn ($t, Flow $flow) => app(ChangeFlowStatus::class)->handle($flow, Flow::ARCHIVED), FlowSuggestion::EXPIRED],
    'cuatro semanas sin respuesta' => [fn () => null, FlowSuggestion::EXPIRED, 29],
    'cuatro semanas en el borrador' => [fn ($t, Flow $flow, FlowSuggestion $s) => $s->fill(['status' => FlowSuggestion::DRAFTED, 'decided_at' => now()])->save(), FlowSuggestion::EXPIRED, 29],
    'en pausa sigue ahí: puede volver' => [fn ($t, Flow $flow) => app(ChangeFlowStatus::class)->handle($flow, Flow::PAUSED), FlowSuggestion::OPEN],
    'alguien la está cambiando: puede dejarla igual' => [fn ($t, Flow $flow) => app(SaveFlow::class)->saveDraft($flow, $flow->currentVersion()->graph), FlowSuggestion::OPEN],
]);

it('mide las aplicadas a los 14 días', function () {
    $this->libraryTemplate('wa_abandoned_cart_1');
    $flow = $this->emailCart(40);
    $suggestion = $this->suggest();
    $this->in(fn () => app(DecideSuggestion::class)->apply($this->ws, $suggestion, $this->owner->id));
    $this->travelTo(now()->addDays(14));
    $this->people($flow->refresh(), 40, ['wa1' => ''], ['ago' => 5, 'version' => $suggestion->refresh()->applied_version_id]);

    ($this->review)();

    expect($suggestion->refresh()->result)->toMatchArray(['verdict' => 'same', 'after' => ['people' => 40, 'reached' => 0]]);
});

it('cuando Meta aprueba el mensaje se publica sola, sin esperar a mañana', function () {
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => '777', 'status' => 'PENDING'])]);
    $flow = $this->emailCart();
    $suggestion = $this->suggest();
    $this->in(fn () => app(DecideSuggestion::class)->apply($this->ws, $suggestion, $this->owner->id));
    expect($suggestion->refresh()->status)->toBe(FlowSuggestion::WAITING);

    $this->in(fn () => WaTemplate::query()->first()->forceFill(['status' => 'APPROVED'])->save()); // el aviso de Meta

    expect($suggestion->refresh()->status)->toBe(FlowSuggestion::APPLIED)
        ->and($flow->refresh()->current_version_id)->toBe($suggestion->applied_version_id);
});

it('de respaldo, cada hora le pregunta a Meta por las que esperan', function () {
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => '777', 'status' => 'PENDING'])]);
    $this->emailCart();
    $suggestion = $this->suggest();
    $this->in(fn () => app(DecideSuggestion::class)->apply($this->ws, $suggestion, $this->owner->id));
    $sent = $this->in(fn () => WaTemplate::query()->first());
    Http::swap(new Factory);
    Http::fake(['graph.facebook.com/*' => Http::response(['data' => [['id' => '777', 'name' => $sent->name, 'language' => $sent->language, 'category' => 'MARKETING', 'status' => 'APPROVED', 'components' => $sent->components]]])]);

    $this->artisan('igr:flows:waiting')->assertSuccessful();

    expect($suggestion->refresh()->status)->toBe(FlowSuggestion::APPLIED);
});

it('encola un trabajo por cada negocio que tenga algo que mirar', function () {
    $this->emailCart();
    $asleep = $this->workspaceFor($this->userWith2fa(), 'Sin automatizaciones');
    $waiting = $this->workspaceFor($this->userWith2fa(), 'Pausada con una mejora sin medir');
    DB::table('flow_suggestions')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $waiting->id, 'flow_id' => str_repeat('A', 26), 'rule' => 'late', 'week' => '2026-11-02', 'status' => 'applied',
        'base_version_id' => str_repeat('B', 26), 'change' => '{}', 'applied_at' => now()->subDays(20), 'created_at' => now(), 'updated_at' => now()]);
    Queue::fake();

    $this->artisan('igr:flows:suggest')->assertSuccessful();

    Queue::assertPushedOn('analytics', SuggestFlowChangeJob::class);
    expect(Queue::pushed(SuggestFlowChangeJob::class)->map(fn ($job) => $job->workspaceIdValue)->sort()->values()->all())->toBe(collect([$this->ws->id, $waiting->id])->sort()->values()->all())
        ->not->toContain($asleep->id);
});
