<?php

use App\Domain\Agency\Models\AgencyInstall;
use App\Domain\Agency\Models\AgencyRollout;
use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Agency\RolloutEdits;
use Tests\Feature\Agency\RolloutPieces;
use Tests\Feature\Agency\RolloutWorld;

/*
 * «Llevar a mis clientes» (0.94.0, hub/CLAUDE.md §4): cada agencia ve y toca solo sus plantillas, sus envíos y sus clientes; un cliente nunca ve a
 * otro, ni sabe que existe, ni en un registro, ni en un nombre, ni en un error.
 */

beforeEach(function () {
    $this->r = $r = RolloutWorld::make($this, ['uno', 'dos']);
    $flow = RolloutPieces::flow($r->w->a, $r->w->owner);
    $this->template = $r->save('flow', $flow->publicId());
    $this->p = $r->give($this->template, ['uno', 'dos']);
    RolloutEdits::setOne('flow', $r->w->a, $flow->publicId(), $r->w->owner, 'La mejora');
    $r->improve($this->template);
    $this->flow = $flow;
});

/** Cada dirección de «Llevar a mis clientes» con lo de esta agencia. @return list<array{0: string, 1: string, 2: array<string, mixed>}> */
function agrTnCalls(string $template, string $rollout, string $client, string $piece): array
{
    return array_map(fn (array $call): array => $call + [2 => []], [
        ['get', "templates/{$template}/clients"], ['get', "templates/{$template}/clients/{$client}"], ['get', "templates/{$template}/improvement"], ['post', "templates/{$template}/versions"],
        ['post', "templates/{$template}/join", ['clients' => [['id' => $client, 'piece' => $piece]]]], ['post', "templates/{$template}/rollouts", ['publish' => true, 'clients' => [['id' => $client, 'action' => 'update']]]],
        ['post', "templates/{$template}/clients/{$client}/detach"], ['post', "templates/{$template}/clients/{$client}/attach"], ['get', "clients/{$client}/pieces"],
        ['get', "pieces?workspace={$client}&kind=flow&id={$piece}"], ['get', "rollouts/{$rollout}"], ['post', "rollouts/{$rollout}/publish"], ['post', "rollouts/{$rollout}/retry"], ['post', "rollouts/{$rollout}/undo"],
    ]);
}

/** El dueño de un cliente. */
function agrTnOwner(Workspace $ws): User
{
    return User::query()->findOrFail(DB::table('workspace_user')->where('workspace_id', $ws->id)->value('user_id'));
}

it('otra agencia no ve ni toca nada: todo es 404, y su lista de pendientes sale vacía', function () {
    $r = $this->r;
    $rollout = $r->take($this->template, ['uno' => 'update'])['id'];
    $was = [DB::table('agency_installs')->orderBy('id')->get()->all(), AgencyTemplate::query()->sole()->version, DB::table('agency_rollout_clients')->get()->all()];
    $this->actingAs($r->w->foreignOwner);
    foreach (agrTnCalls($this->template, $rollout, $r->c['uno']->publicId(), $this->p['uno']) as [$verb, $path, $body]) {
        $this->{$verb.'Json'}($r->w->api($r->w->c, 'agency/'.$path), $body)->assertNotFound();
    }
    expect($this->getJson($r->w->api($r->w->c, 'agency/rollouts/outdated'))->assertOk()->json('templates'))->toBe([])
        ->and([DB::table('agency_installs')->orderBy('id')->get()->all(), AgencyTemplate::query()->sole()->version, DB::table('agency_rollout_clients')->get()->all()])->toEqual($was);
});

it('quien solo es de un cliente recibe 403 en todas, aunque pida lo suyo', function () {
    $r = $this->r;
    $rollout = $r->take($this->template, ['uno' => 'update'])['id'];
    foreach ([$r->w->clientOwnerA, agrTnOwner($r->c['uno'])] as $i => $person) {
        $ws = $i === 0 ? $r->w->a : $r->c['uno'];
        $this->actingAs($person);
        foreach ([...agrTnCalls($this->template, $rollout, $ws->publicId(), $this->p['uno']), ['get', 'rollouts/outdated', []]] as [$verb, $path, $body]) {
            $this->{$verb.'Json'}($r->w->api($ws, 'agency/'.$path), $body)->assertForbidden();
        }
    }
});

it('un cliente de otra agencia no entra en la tabla ni en un envío, aunque lo pida quien es de las dos', function () {
    $r = $this->r;
    // Beto trabaja en las dos agencias: lo de una no llega a los clientes de la otra.
    $r->w->foreign->users()->attach($r->w->member->id, ['role' => 'agency_member']);
    $ids = array_column($r->sheet($this->template)['clients'], 'id');
    expect($ids)->not->toContain($r->w->c->publicId())->toContain($r->w->b->publicId());
    $post = fn (string $path, array $body = []) => $this->postJson($r->url($path), $body);
    $c = $r->w->c->publicId();
    $this->getJson($r->url("templates/{$this->template}/clients?only={$c}"))->assertNotFound();
    $this->getJson($r->url("templates/{$this->template}/clients/{$c}"))->assertNotFound();
    $post("templates/{$this->template}/rollouts", ['publish' => false, 'clients' => [['id' => $r->c['uno']->publicId(), 'action' => 'update'], ['id' => $c, 'action' => 'add']]])->assertNotFound();
    $post("templates/{$this->template}/versions", ['source_workspace' => $c, 'id' => $this->p['uno']])->assertNotFound();
    $post("templates/{$this->template}/join", ['clients' => [['id' => $c, 'piece' => $this->p['uno']]]])->assertNotFound();
    $post("templates/{$this->template}/clients/{$c}/detach")->assertNotFound();
    $r->act($r->take($this->template, ['uno' => 'update'])['id'], 'undo', ['uno'])->assertStatus(202);
    expect(AgencyRollout::query()->count())->toBe(1)->and(DB::table('flows')->where('workspace_id', $r->w->c->id)->count())->toBe(0)
        ->and(AgencyInstall::query()->where('workspace_id', $r->w->c->id)->count())->toBe(0);
});

it('la pieza de un cliente no se une ni se guarda desde otro', function () {
    $r = $this->r;
    AgencyInstall::query()->where('workspace_id', $r->c['dos']->id)->delete();
    // El ID es de «uno»: en la cuenta de «dos» no existe.
    $this->postJson($r->url("templates/{$this->template}/join"), ['clients' => [['id' => $r->c['dos']->publicId(), 'piece' => $this->p['uno']]]])->assertOk()->assertJsonPath('joined', 0)
        ->assertJsonPath('failed.0.error', __('agency_rollout.errors.piece_gone'));
    $this->postJson($r->url("templates/{$this->template}/versions"), ['source_workspace' => $r->c['dos']->publicId(), 'id' => $this->p['uno']])->assertNotFound();
    $this->getJson($r->url("pieces?workspace={$r->c['dos']->publicId()}&kind=flow&id={$this->p['uno']}"))->assertOk()->assertJsonPath('templates', []);
    expect(AgencyInstall::query()->where('workspace_id', $r->c['dos']->id)->count())->toBe(0);
});
