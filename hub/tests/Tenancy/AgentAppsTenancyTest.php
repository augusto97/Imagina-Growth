<?php

use App\Domain\AgentApps\Actions\ConnectApp;
use App\Domain\AgentApps\Actions\SetAppTool;
use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\AgentApps\Support\AppCheck;
use App\Domain\AgentApps\Support\AppLink;
use App\Domain\AgentApps\Support\AppState;
use App\Domain\AgentApps\Testing\FakeMcpServer;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunners;
use App\Domain\Notices\Models\Notice;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * Las apps conectadas (0.90.0) son de cada negocio: ni se ven, ni se usan, ni se revisan las de otro, y su permiso no sirve en ningún otro.
 */

beforeEach(function () {
    $this->server = FakeMcpServer::install()->needsKey('clave-de-a-123')->tool('search_orders', 'Search orders.', ['number' => ['type' => 'string']], ['number'], ['readOnlyHint' => true]);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $this->{$k} = (object) compact('ws', 'owner');
    }
    $this->app1 = app(CurrentWorkspace::class)->run($this->a->ws, fn () => app(ConnectApp::class)->handle($this->a->ws, AppLink::read($this->server->url, null, 'clave-de-a-123'), $this->a->owner->id));
    $this->on = fn (object $who, AgentApp $app): AgentAction => app(SetAppTool::class)->on($who->ws, $app, ['tool' => 'search_orders', 'seen' => $app->tool('search_orders')['hash'], 'name' => 'Buscar', 'when' => 'x', 'kind' => 'read', 'permission' => 'alone'], $who->owner->id);
});

it('cada negocio ve solo sus apps', function () {
    $id = $this->app1->publicId();
    $this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/agent/apps")->assertOk()->assertJsonPath('apps', [])->assertJsonPath('limits.connected', 0);
    foreach ([$this->a, $this->b] as $where) {
        // Desde el suyo no la encuentra; al de otro no entra.
        foreach ([['getJson', ''], ['putJson', ''], ['deleteJson', ''], ['postJson', '/check'], ['postJson', '/login'], ['putJson', '/tools']] as [$method, $path]) {
            $this->{$method}("/api/w/{$where->ws->publicId()}/agent/apps/{$id}{$path}", ['name' => 'Mía', 'tool' => 'search_orders', 'on' => false])->assertNotFound();
        }
    }
    $this->postJson("/api/w/{$this->a->ws->publicId()}/agent/apps", ['link' => $this->server->url])->assertNotFound();
    expect(app(CurrentWorkspace::class)->run($this->a->ws, fn () => $this->app1->refresh()->name))->toBe('App de prueba');
});

it('una acción que apunta a la app de otro no la usa', function () {
    $current = app(CurrentWorkspace::class);
    $action = $current->run($this->a->ws, fn () => ($this->on)($this->a, $this->app1));
    $stolen = $current->run($this->b->ws, function () use ($action): AgentAction {
        $copy = new AgentAction(array_intersect_key($action->getAttributes(), array_flip(['key', 'type', 'name', 'when', 'kind', 'permission'])) + ['workspace_id' => $this->b->ws->id, 'status' => 'active']);
        $copy->forceFill(['fields' => [], 'request' => $action->request, 'version_hash' => 'x', 'agent_app_id' => $this->app1->id])->save();

        return $copy;
    });
    $before = count($this->server->requests);
    $outcome = $current->run($this->b->ws, fn () => app(ActionRunners::class)->for($stolen)->run(ActionCall::for($stolen, ['number' => '1'], null, null)));
    expect([$outcome->ok, $outcome->error])->toBe([false, 'gone'])->and($this->server->requests)->toHaveCount($before);
});

it('lo que le pasa a una app no toca las acciones ni avisa al equipo de otro', function () {
    $current = app(CurrentWorkspace::class);
    $theirs = $current->run($this->b->ws, function (): AgentAction {
        $app = app(ConnectApp::class)->handle($this->b->ws, AppLink::read($this->server->url, null, 'clave-de-a-123'), $this->b->owner->id);

        return ($this->on)($this->b, $app);
    });
    $mine = $current->run($this->a->ws, fn () => ($this->on)($this->a, $this->app1));
    $current->run($this->a->ws, function (): void {
        expect(AppState::actions($this->app1))->toHaveCount(1);
        $this->server->remove('search_orders');
        app(AppCheck::class)->now($this->app1);
    });
    expect($current->run($this->a->ws, fn () => $mine->refresh()->status))->toBe('paused')
        ->and($current->run($this->b->ws, fn () => $theirs->refresh()->status))->toBe('active')
        ->and($current->run($this->b->ws, fn () => Notice::query()->where('kind', 'like', 'agent.app_%')->count()))->toBe(0)
        ->and($current->run($this->a->ws, fn () => Notice::query()->where('kind', 'agent.app_changed')->count()))->toBe(1);
});
