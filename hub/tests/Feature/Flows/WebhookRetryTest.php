<?php

use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\EnrollContacts;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Engine\Handlers\WebhookHandler;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Notices\Models\Notice;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Flows\Support\FlowFixtures;

uses(FlowFixtures::class);

/*
 * «Avisar a otro sistema» (0.84.0, revisión M13): si el otro sistema no responde, se vuelve a intentar con espera y con la misma clave
 * de entrega; si se agotan los intentos, el equipo se entera y la automatización dice «Revisar» hasta que vuelva a responder.
 */

beforeEach(function () {
    $this->flowWorld();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->answer = 503;
    Http::fake(['1.1.1.1/*' => function () {
        if ($this->answer === null) {
            throw new ConnectionException('timeout');
        }

        return Http::response('', $this->answer);
    }]);
    // También se graban las consultas de la analítica: aquí solo cuentan los avisos.
    $this->sent = fn () => Http::recorded(fn (Request $request): bool => str_starts_with($request->url(), 'https://1.1.1.1/'));
    $this->flow = ($this->in)(function () {
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Avisa al ERP', 'trigger' => ['type' => 'manual'], 'reentry_policy' => ['mode' => 'always'], 'graph' => [
            'nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'hook', 'type' => 'webhook', 'config' => ['url' => 'https://1.1.1.1/avisos']]],
            'edges' => [['from' => 'trigger', 'to' => 'hook']],
        ]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow->refresh();
    });
    $this->enter = fn () => ($this->in)(fn () => app(EnrollContacts::class)->handle($this->flow, [$this->flowContact('persona'.random_int(1, 99999).'@ejemplo.com', null)->id]));
    $this->step = fn (): FlowRunStep => ($this->in)(fn () => FlowRunStep::query()->where('node_id', 'hook')->orderByDesc('id')->firstOrFail());
    $this->later = function (int $minutes) {
        $this->travel($minutes + 1)->minutes();
        $this->artisan('igr:flows:tick')->assertSuccessful();
    };
    $this->notices = fn () => Notice::withoutWorkspaceScope()->where('kind', 'flow.webhook_down')->get();
    $this->health = fn () => $this->actingAs($this->owner)->getJson($this->api())->assertOk()->json('data.0.health');
});

it('si no responde, lo vuelve a intentar con la misma clave de entrega y sigue cuando responde', function () {
    ($this->enter)();
    expect(($this->step)()->details['tries'])->toBe(1);
    ($this->later)(WebhookHandler::RETRY_MINUTES[0]);
    $this->answer = 200;
    ($this->later)(WebhookHandler::RETRY_MINUTES[1]);

    expect(($this->step)()->details['status'])->toBe(200)->and(($this->sent)())->toHaveCount(3)
        ->and(($this->sent)()->map(fn (array $pair) => $pair[0]->header('X-IGR-Delivery')[0])->unique())->toHaveCount(1)
        ->and(($this->notices)())->toHaveCount(0)->and(($this->health)()['cause'])->toBeNull();
});

it('si se agotan los intentos, avisa una vez y la lista dice qué pasa hasta que vuelva a responder', function () {
    ($this->enter)();
    foreach (WebhookHandler::RETRY_MINUTES as $minutes) {
        ($this->later)($minutes);
    }
    expect(($this->step)()->outcome)->toBe('failed')->and(($this->sent)())->toHaveCount(count(WebhookHandler::RETRY_MINUTES) + 1)
        ->and(($this->notices)()->first()?->body)->toContain('1.1.1.1')->toContain('503');
    $health = ($this->health)();
    expect($health['cause'])->toBe('webhook')->and($health['message'])->toContain('1.1.1.1')->and($health['action'])->toBe(['label' => 'Ver el paso', 'path' => "flujos/{$this->flow->publicId()}?paso=hook"]);

    // A otra persona le pasa igual: no se repite el aviso. Cuando responde, se quita la marca.
    $this->answer = 404;
    ($this->enter)();
    expect(($this->notices)())->toHaveCount(1);
    $this->answer = 200;
    ($this->enter)();
    expect(($this->health)()['cause'])->toBeNull();
});

it('una dirección que no existe no se reintenta: avisa de una', function () {
    $this->answer = 404;
    ($this->enter)();
    expect(($this->step)()->outcome)->toBe('failed')->and(($this->sent)())->toHaveCount(1)->and(($this->notices)())->toHaveCount(1);
});

it('sin conexión también espera y vuelve a intentar', function () {
    $this->answer = null;
    ($this->enter)();
    expect(($this->step)()->details['tries'])->toBe(1)->and(($this->notices)())->toHaveCount(0);
});
