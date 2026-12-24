<?php

use App\Domain\Agency\Models\AgencyInstall;
use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Agency\Models\AgencyTemplateVersion;
use App\Domain\Agency\Rollout\Installs;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Segments\Models\Segment;
use App\Domain\Sites\Models\Site;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Agency\RolloutEdits;
use Tests\Feature\Agency\RolloutPieces;
use Tests\Feature\Agency\RolloutWorld;

/*
 * La tabla de «Llevar a mis clientes» (0.94.0, docs/diseno/para-la-agencia.md §2 y §7): las copias de antes que son iguales, las que siguen por su
 * lado, las que no se pueden y por qué, lo que se está usando, un kit completo y doscientos clientes de una vez.
 */

it('propone unir las copias de antes que son iguales y nunca une sola una que se parece', function () {
    $r = RolloutWorld::make($this, ['igual', 'vieja', 'parecida', 'otra']);
    $flow = RolloutPieces::flow($r->w->a, $r->w->owner);
    $template = $r->save('flow', $flow->publicId());
    $p = $r->give($template, ['igual', 'vieja', 'parecida']);
    RolloutPieces::flow($r->c['otra'], $r->w->owner); // la armó su equipo, con el mismo nombre
    RolloutPieces::in($r->c['otra'], fn () => Flow::query()->sole()->forceFill(['trigger' => ['type' => 'event', 'event' => 'order.completed']])->save());
    // Como antes de esta versión: nadie sabía qué copia salió de qué plantilla, y la plantilla no tenía versiones.
    AgencyInstall::query()->delete();
    AgencyTemplateVersion::query()->delete();
    RolloutEdits::setOther('flow', $r->c['parecida'], $p['parecida'], $r->w->owner);

    $table = $r->table($template);
    expect($table['igual'])->toMatchArray(['state' => 'lookalike'])->and($table['igual']['units'][0]['maybe']['id'])->toBe($p['igual'])
        ->and($table['parecida']['state'])->toBe('missing')->and($table['parecida']['units'][0]['maybe'])->toBe(['id' => $p['parecida'], 'name' => 'Gracias por tu compra'])
        ->and($table['otra']['state'])->toBe('missing')->and($table['otra']['units'][0]['maybe'])->not->toBeNull()
        ->and($table['a']['state'])->toBe('lookalike')->and(AgencyInstall::query()->count())->toBe(0);

    // Mirar otra vez no cambia nada; unirlas, sí. Y una mejora que ya se había guardado no se pierde.
    $join = fn (array $keys) => $this->postJson($r->url("templates/{$template}/join"), ['clients' => array_map(fn (string $k): array => ['id' => ($r->c[$k] ?? $r->w->a)->publicId(), 'piece' => $k === 'a' ? $flow->publicId() : $p[$k]], $keys)])->assertOk();
    expect($join(['a', 'igual'])->json())->toBe(['joined' => 2, 'left' => [], 'failed' => []])->and($r->table($template)['igual'])->toMatchArray(['state' => 'current', 'has' => true]);
    RolloutEdits::setOne('flow', $r->w->a, $flow->publicId(), $r->w->owner, 'La mejora');
    $r->improve($template);
    // La vieja es igual a la versión anterior: se une en esa, y entonces le falta la mejora.
    expect($r->table($template)['vieja'])->toMatchArray(['state' => 'lookalike'])->and($r->table($template)['vieja']['units'][0]['version'])->toBe(1);
    $join(['vieja', 'parecida']);
    expect($r->states($template))->toBe(['igual' => 'update', 'vieja' => 'update', 'parecida' => 'changed', 'otra' => 'missing']);
    // La parecida, unida por una persona, conserva lo suyo al sumar.
    $r->take($template, ['parecida' => 'merge', 'vieja' => 'update']);
    $r->clean();
    expect(RolloutEdits::one('flow', $r->c['parecida'], $p['parecida']))->toBe('La mejora')->and(RolloutEdits::other('flow', $r->c['parecida'], $p['parecida']))->toBe(5)
        ->and($this->postJson($r->url("templates/{$template}/join"), ['clients' => [['id' => $r->c['otra']->publicId(), 'piece' => 'fl_01J00000000000000000000000']]])->assertOk()->json('failed.0.error'))->toBe(__('agency_rollout.errors.piece_gone'))
        ->and(DB::table('audit_logs')->where('action', 'agency.installs_joined')->whereNotNull('workspace_id')->count())->toBe(0);
});

it('«que siga por su lado»: no se vuelve a preguntar por ese cliente hasta que alguien lo una de nuevo', function () {
    $r = RolloutWorld::make($this, ['uno', 'dos']);
    $flow = RolloutPieces::flow($r->w->a, $r->w->owner);
    $template = $r->save('flow', $flow->publicId());
    $p = $r->give($template, ['uno', 'dos']);
    RolloutEdits::setOther('flow', $r->c['uno'], $p['uno'], $r->w->owner);
    $this->postJson($r->url("templates/{$template}/clients/{$r->c['uno']->publicId()}/detach"))->assertOk();
    RolloutEdits::setOne('flow', $r->w->a, $flow->publicId(), $r->w->owner, 'La mejora');
    $r->improve($template);
    expect($r->states($template))->toBe(['uno' => 'detached', 'dos' => 'update'])->and($this->getJson($r->url('rollouts/outdated'))->assertOk()->json('templates'))->toHaveCount(1)
        ->and($this->getJson($r->url('rollouts/outdated'))->json('templates.0.clients'))->toBe(1)
        // La biblioteca dice en cuántos clientes está (el de donde salió y «dos») y a cuántos les falta la última.
        ->and($this->getJson($r->url('templates'))->assertOk()->json('templates.0'))->toMatchArray(['version' => 2, 'clients' => 2, 'behind' => 1]);
    // Aunque alguien lo pida con la tabla vieja abierta, no se le lleva.
    $rollout = $r->take($template, ['uno' => 'merge', 'dos' => 'update']);
    expect($r->piece($rollout['id'], 'uno'))->toMatchArray(['status' => 'skipped', 'notes' => [__('agency_rollout.notes.detached')]])->and(RolloutEdits::one('flow', $r->c['uno'], $p['uno']))->toBe('Cómo aprovecharlo');
    $this->postJson($r->url("templates/{$template}/clients/{$r->c['uno']->publicId()}/attach"))->assertOk();
    expect($r->states($template))->toBe(['uno' => 'changed', 'dos' => 'current'])->and($this->getJson($r->url('rollouts/outdated'))->json('templates.0'))->toMatchArray(['name' => 'Gracias por tu compra', 'clients' => 1])
        ->and($this->getJson($r->url("clients/{$r->c['uno']->publicId()}/pieces"))->assertOk()->json('pieces.0'))->toMatchArray(['state' => 'behind', 'version' => 1, 'changed' => true, 'kind' => 'flow']);
});

it('no la ofrece donde no se puede, y dice por qué', function () {
    $r = RolloutWorld::make($this, ['plan', 'cerrado', 'correo', 'sitio']);
    $widget = RolloutPieces::widget($r->w->a);
    $flow = RolloutPieces::flow($r->w->a, $r->w->owner);
    $popup = $r->save('widget', $widget->publicId());
    $mail = $r->save('flow', $flow->publicId());
    DB::table('workspace_feature_overrides')->insert(['workspace_id' => $r->c['plan']->id, 'feature' => 'onsite', 'enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('channel_accounts')->where('workspace_id', $r->c['correo']->id)->where('channel', 'email')->delete();
    Site::query()->withoutGlobalScopes()->where('workspace_id', $r->c['sitio']->id)->delete();
    $r->c['cerrado']->forceFill(['status' => 'closed'])->save();

    $why = fn (string $template, string $key): array => array_intersect_key($r->table($template)[$key]['units'][0], ['state' => 1, 'why' => 1]);
    expect($why($popup, 'plan'))->toBe(['state' => 'blocked', 'why' => 'Su plan no incluye formularios y popups'])->and($why($popup, 'sitio'))->toBe(['state' => 'blocked', 'why' => 'No tiene un sitio conectado'])
        ->and($why($mail, 'correo'))->toBe(['state' => 'blocked', 'why' => 'No tiene el correo conectado'])->and($why($mail, 'plan')['state'])->toBe('missing')->and($r->table($mail))->not->toHaveKey('cerrado');
    // Lo que dijo la tabla vale también si lo piden de todas formas.
    $rollout = $r->take($mail, ['correo' => 'add', 'sitio' => 'add']);
    expect($r->piece($rollout['id'], 'correo'))->toMatchArray(['status' => 'failed', 'error' => 'No tiene el correo conectado'])->and($r->piece($rollout['id'], 'sitio')['status'])->toBeIn(['live', 'draft'])
        ->and(Flow::query()->withoutGlobalScopes()->where('workspace_id', $r->c['correo']->id)->exists())->toBeFalse();
});

it('un grupo que se usa no cambia hasta que alguien lo publique, viendo en qué y a cuántas personas pasa', function () {
    $r = RolloutWorld::make($this, ['usa', 'libre']);
    $segment = RolloutPieces::segment($r->w->a);
    $template = $r->save('segment', $segment->publicId());
    $p = $r->give($template, ['usa', 'libre']);
    $ws = $r->c['usa'];
    RolloutPieces::in($ws, function () use ($ws, $p): void {
        $id = Segment::findByPublicId($p['usa'])->id;
        foreach (['Fin de mes', 'Aniversario'] as $name) {
            Campaign::query()->create(['workspace_id' => $ws->id, 'name' => $name, 'channel' => 'email', 'status' => 'scheduled', 'send_mode' => 'scheduled', 'send_at' => now()->addDay(),
                'audience' => ['segments_include' => [$p['usa']], 'segments_exclude' => []]]);
        }
        app(SaveFlow::class)->handle(null, ['name' => 'Bienvenida al club', 'trigger' => ['type' => 'segment', 'segment_id' => $p['usa'], 'event' => 'entered'], 'reentry_policy' => ['mode' => 'once'], 'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []]], 'edges' => []]]);
        // Tres personas con tres compras y una con cinco.
        foreach ([3, 3, 3, 5] as $orders) {
            DB::table('contacts')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'country' => 'CO', 'orders_count' => $orders, 'lifecycle_stage' => 'customer', 'created_at' => now(), 'updated_at' => now()]);
        }
        Segment::query()->whereKey($id)->update(['member_count' => 4]);
    });
    RolloutPieces::in($r->w->a, fn () => $segment->update(['definition' => array_replace_recursive($segment->definition, ['conditions' => [0 => ['value' => 5]]])]));
    $r->improve($template);
    $look = $r->detail($template, 'usa');
    expect($look['uses'])->toBe('2 campañas y 1 automatización')->and(collect($look['used_in'])->pluck('name')->all())->toContain('Fin de mes', 'Bienvenida al club')
        ->and($look['people'])->toBe(['now' => 4, 'merge' => 1, 'replace' => null])
        // La tabla también lo dice, para verlo antes de publicarla de una vez en varios.
        ->and(array_map(fn (array $c): ?string => $c['units'][0]['uses'], array_intersect_key($r->table($template), $r->c)))->toBe(['usa' => '2 campañas y 1 automatización', 'libre' => null]);

    $rollout = $r->take($template, ['usa' => 'update', 'libre' => 'update']);
    $r->clean();
    expect(RolloutEdits::one('segment', $ws, $p['usa']))->toBe(3)->and(RolloutEdits::one('segment', $r->c['libre'], $p['libre']))->toBe(5)
        ->and($r->piece($rollout['id'], 'usa'))->toMatchArray(['status' => 'draft', 'can_publish' => true, 'notes' => ['Se está usando (2 campañas y 1 automatización): espera a que la publiques.']])
        ->and($r->states($template))->toBe(['usa' => 'draft', 'libre' => 'current'])->and($this->getJson($r->url('rollouts/outdated'))->assertOk()->json('templates'))->toBe([]);
    $r->act($rollout['id'], 'publish', ['usa'])->assertStatus(202);
    $r->clean();
    expect(RolloutEdits::one('segment', $ws, $p['usa']))->toBe(5)->and($r->piece($rollout['id'], 'usa'))->toMatchArray(['status' => 'live', 'notes' => []])->and($r->states($template))->toBe(['usa' => 'current', 'libre' => 'current']);
    $r->act($rollout['id'], 'undo', ['usa'])->assertStatus(202);
    $r->clean();
    expect(RolloutEdits::one('segment', $ws, $p['usa']))->toBe(3)->and($r->states($template))->toBe(['usa' => 'update', 'libre' => 'current'])->and($this->getJson($r->url('rollouts/outdated'))->json('templates.0.clients'))->toBe(1);
});

it('un popup que se está viendo y un mensaje en uso esperan igual; apagados, cambian y siguen apagados', function () {
    $r = RolloutWorld::make($this, ['usa', 'libre']);
    $widget = RolloutPieces::widget($r->w->a);
    $mail = RolloutPieces::mail($r->w->a, 'Aviso', 'Tenemos noticias', '<p>Mira lo que llegó. <a href="{{ enlaces.baja }}">Darme de baja</a></p>');
    $popup = $r->save('widget', $widget->publicId());
    $message = $r->save('template', $mail->publicId());
    $w = $r->give($popup, ['usa', 'libre']);
    $m = $r->give($message, ['usa', 'libre']);
    RolloutPieces::in($r->c['usa'], function () use ($r, $w, $m): void {
        OnsiteWidget::findByPublicId($w['usa'])->forceFill(['status' => 'active'])->save();
        app(SaveFlow::class)->handle(null, ['name' => 'Avisa', 'trigger' => ['type' => 'event', 'event' => 'order.paid'], 'reentry_policy' => ['mode' => 'once'],
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'm', 'type' => 'send_email', 'config' => ['template_id' => $m['usa']]]], 'edges' => [['from' => 'trigger', 'to' => 'm']]]], $r->w->owner->id);
    });
    RolloutEdits::setOne('widget', $r->w->a, $widget->publicId(), $r->w->owner, 'Entra al club');
    RolloutEdits::setOne('template', $r->w->a, $mail->publicId(), $r->w->owner, 'Llegó algo nuevo');
    $r->improve($popup);
    $r->improve($message);
    foreach ([[$popup, 'widget', $w, 'Entra al club'], [$message, 'template', $m, 'Llegó algo nuevo']] as [$template, $kind, $p, $new]) {
        $was = RolloutEdits::one($kind, $r->c['usa'], $p['usa']);
        $rollout = $r->take($template, ['usa' => 'update', 'libre' => 'update'], publish: true);
        $r->clean();
        // «Publicarla en los que están igual» también publica la que esperaba por estar en uso.
        expect(RolloutEdits::one($kind, $r->c['usa'], $p['usa']))->toBe($new, $kind)->and(RolloutEdits::one($kind, $r->c['libre'], $p['libre']))->toBe($new, $kind)
            ->and($r->piece($rollout['id'], 'usa')['status'])->toBe('live');
        $r->act($rollout['id'], 'undo')->assertStatus(202);
        $r->clean();
        expect(RolloutEdits::one($kind, $r->c['usa'], $p['usa']))->toBe($was, $kind);
        $rollout = $r->take($template, ['usa' => 'update']);
        expect(RolloutEdits::one($kind, $r->c['usa'], $p['usa']))->toBe($was, $kind)->and($r->piece($rollout['id'], 'usa')['status'])->toBe('draft');
        // Deshacer lo que esperaba no toca nada.
        $r->act($rollout['id'], 'undo')->assertStatus(202);
        expect($r->piece($rollout['id'], 'usa')['status'])->toBe('undone')->and(RolloutEdits::one($kind, $r->c['usa'], $p['usa']))->toBe($was, $kind)->and($r->states($template)['usa'])->toBe('update');
    }
    expect(RolloutPieces::in($r->c['libre'], fn () => OnsiteWidget::findByPublicId($w['libre'])->status))->toBe('draft')
        ->and(RolloutPieces::in($r->c['usa'], fn () => OnsiteWidget::findByPublicId($w['usa'])->status))->toBe('active');
});

it('si su equipo la publica o la descarta desde su cuenta, aquí se sabe', function () {
    $r = RolloutWorld::make($this, ['publica', 'descarta', 'borra']);
    $flow = RolloutPieces::flow($r->w->a, $r->w->owner, publish: true);
    $template = $r->save('flow', $flow->publicId());
    $p = $r->give($template, ['publica', 'descarta', 'borra']);
    array_map(fn (string $k) => $r->turnOn($k, 'flow', $p[$k]), array_keys($p));
    RolloutEdits::setOne('flow', $r->w->a, $flow->publicId(), $r->w->owner, 'La mejora');
    $r->improve($template);
    $rollout = $r->take($template, ['publica' => 'update', 'descarta' => 'update', 'borra' => 'update']);
    $r->clean();
    expect($r->states($template))->toBe(['publica' => 'draft', 'descarta' => 'draft', 'borra' => 'draft']);
    $r->turnOn('publica', 'flow', $p['publica']);
    RolloutPieces::in($r->c['descarta'], fn () => Flow::findByPublicId($p['descarta'])->draftVersion()->delete());
    RolloutEdits::drop('flow', $r->c['borra'], $p['borra']);
    expect($r->states($template))->toBe(['publica' => 'current', 'descarta' => 'update', 'borra' => 'missing'])
        ->and($r->piece($rollout['id'], 'publica'))->toMatchArray(['status' => 'live', 'notes' => [__('agency_rollout.notes.published_there')]])
        ->and($r->piece($rollout['id'], 'descarta'))->toMatchArray(['status' => 'undone', 'notes' => [__('agency_rollout.notes.discarded_there')]])
        ->and($r->piece($rollout['id'], 'borra'))->toMatchArray(['status' => 'undone', 'notes' => [__('agency_rollout.notes.deleted_there')]]);
});

it('una mejora se guarda también desde otro cliente que la tenga al día, y así vuelve al primero', function () {
    $r = RolloutWorld::make($this, ['uno', 'dos']);
    $flow = RolloutPieces::flow($r->w->a, $r->w->owner);
    $template = $r->save('flow', $flow->publicId());
    $p = $r->give($template, ['uno', 'dos']);
    RolloutEdits::setOne('flow', $r->c['uno'], $p['uno'], $r->w->owner, 'Mejor aquí');
    // Al abrir esa pieza se ofrece llevarla a los demás.
    $offer = $this->getJson($r->url("pieces?workspace={$r->c['uno']->publicId()}&kind=flow&id={$p['uno']}"))->assertOk()->assertJsonPath('others', 3)->json('templates');
    expect($offer)->toHaveCount(1)->and($offer[0])->toMatchArray(['id' => $template, 'news' => true, 'behind' => false, 'installed' => 2]);
    $this->postJson($r->url("templates/{$template}/versions"), ['source_workspace' => $r->c['uno']->publicId(), 'id' => $p['uno']])->assertCreated()->assertJsonPath('template.source.name', 'Zapatos Uno');
    expect($r->table($template)['a']['state'])->toBe('update')->and($r->states($template))->toBe(['uno' => 'current', 'dos' => 'update'])
        ->and($this->getJson($r->url("pieces?workspace={$r->c['uno']->publicId()}&kind=flow&id={$p['uno']}"))->json('templates.0.news'))->toBeFalse();
    // Desde uno que se quedó atrás, no: echaría para atrás lo último.
    $this->postJson($r->url("templates/{$template}/versions"), ['source_workspace' => $r->c['dos']->publicId(), 'id' => $p['dos']])->assertStatus(422)
        ->assertJsonPath('errors.source_workspace.0', 'Zapatos Dos tiene una versión anterior: ponla al día antes de guardar desde ahí, o se perdería lo último que mejoraste.');
});

it('una automatización que quedaría rota al sumar no se ofrece así: se deja o se reemplaza', function () {
    $r = RolloutWorld::make($this, ['uno']);
    $flow = RolloutPieces::flow($r->w->a, $r->w->owner);
    $template = $r->save('flow', $flow->publicId());
    $p = $r->give($template, ['uno']);
    $edit = fn (Workspace $ws, string $id, callable $change) => RolloutPieces::in($ws, function () use ($id, $change, $r): void {
        $f = Flow::findByPublicId($id);
        app(SaveFlow::class)->handle($f, ['graph' => $change(RolloutEdits::graph($f))], $r->w->owner->id);
    });
    // Él pone un paso después de la espera; la agencia quita la espera y lo que sigue.
    $edit($r->c['uno'], $p['uno'], fn (array $g): array => ['nodes' => [...$g['nodes'], ['id' => 'tag', 'type' => 'tag', 'config' => ['add' => ['fiel']], 'position' => ['x' => 0, 'y' => 480]]], 'edges' => [...$g['edges'], ['from' => 'tips', 'to' => 'tag']]]);
    $edit($r->w->a, $flow->publicId(), fn (array $g): array => ['nodes' => array_values(array_filter($g['nodes'], fn (array $n): bool => ! in_array($n['id'], ['pause', 'tips'], true))), 'edges' => [['from' => 'trigger', 'to' => 'thanks']]]);
    $r->improve($template);
    $look = $r->detail($template, 'uno');
    $nodes = fn (): array => RolloutPieces::in($r->c['uno'], fn () => array_column(RolloutEdits::graph(Flow::findByPublicId($p['uno']))['nodes'], 'id'));
    if ($look['merge']['ok']) {
        // Lo suyo se queda con lo que necesita para funcionar: nunca un paso suelto.
        $r->take($template, ['uno' => 'merge']);
        $r->clean();
        expect($nodes())->toContain('tag');
        $graph = RolloutPieces::in($r->c['uno'], fn () => RolloutEdits::graph(Flow::findByPublicId($p['uno'])));
        expect(collect($graph['edges'])->contains(fn (array $e): bool => $e['to'] === 'tag'))->toBeTrue();
    } else {
        expect($look['merge']['why'])->toBe(__('agency_rollout.errors.merge_breaks'))->and($look['replace']['ok'])->toBeTrue();
        $rollout = $r->take($template, ['uno' => 'merge']);
        expect($r->piece($rollout['id'], 'uno'))->toMatchArray(['status' => 'failed', 'error' => __('agency_rollout.errors.merge_breaks')])->and($nodes())->toContain('tag', 'pause', 'tips');
        $r->take($template, ['uno' => 'replace']);
        expect($nodes())->toBe(['trigger', 'thanks']);
    }
});

it('un kit se lleva completo: cada pieza en lo suyo, sin repetir lo que no cambió, y la que el cliente borró no vuelve sola', function () {
    FakeAiGateway::install();
    $r = RolloutWorld::make($this, ['uno']);
    $a = $r->w->a;
    RolloutPieces::agent($a, $r->w->owner);
    Site::query()->withoutGlobalScopes()->update(['backfill_state' => json_encode(['status' => 'completed', 'entities' => []])]);
    foreach (['welcome_popup', 'abandoned_cart'] as $key) {
        $this->actingAs($r->w->clientOwnerA)->postJson($r->w->api($a, "strategies/{$key}/activate"))->assertOk();
    }
    $this->actingAs($r->w->member);
    $kit = $this->postJson($r->url('kits'), ['source_workspace' => $a->publicId(), 'name' => 'Base', 'business' => 'store', 'agent' => true, 'strategies' => ['welcome_popup', 'abandoned_cart']])->assertCreated()->json('kit.id');
    $sheet = $r->sheet($kit);
    expect(array_count_values(array_column($sheet['units'], 'kind')))->toEqual(['agent' => 1, 'flow' => 2, 'widget' => 1])->and($r->table($kit)['a'])->toMatchArray(['state' => 'current', 'origin' => true, 'has' => true]);
    $id = $this->postJson($r->url('clients'), ['account_id' => $r->w->agency->publicId(), 'name' => 'Cliente Nuevo', 'country' => 'CO', 'currency' => 'COP', 'timezone' => 'America/Bogota', 'kit_id' => $kit])->assertCreated()->json('workspace_id');
    $r->c['nuevo'] = Workspace::findByPublicId($id);
    $this->connectedSite($r->c['nuevo'], 'nuevo.test');
    $units = fn (string $key): array => collect($r->table($kit)[$key]['units'])->mapWithKeys(fn (array $u): array => [$u['unit'] => $u['state']])->all();
    expect(array_unique(array_values($units('nuevo'))))->toBe(['current'])->and($r->states($kit))->toBe(['uno' => 'missing', 'nuevo' => 'current']);

    // La agencia mejora el agente y el carrito; el cliente quitó el popup.
    RolloutEdits::setOne('agent', $a, 'agent', $r->w->owner, 'Pide la ciudad y el barrio.');
    $cart = collect($sheet['units'])->first(fn (array $u): bool => $u['kind'] === 'flow' && $r->table($kit)['a']['units'][array_search($u['unit'], array_column($sheet['units'], 'unit'), true)]['piece'] !== null && str_contains(mb_strtolower($u['name']), 'carrito'));
    $source = collect($r->table($kit)['a']['units'])->firstWhere('unit', $cart['unit'])['piece'];
    RolloutPieces::in($a, fn () => Flow::findByPublicId($source)->update(['description' => 'Recupera más carritos']));
    $popup = collect($r->table($kit)['nuevo']['units'])->firstWhere('kind', 'widget');
    RolloutPieces::in($r->c['nuevo'], fn () => OnsiteWidget::findByPublicId($popup['piece'])->forceFill(['status' => 'archived'])->save());
    expect($r->improve($kit))->toBe(2);
    $now = $units('nuevo');
    expect($now['agent'])->toBe('update')->and($now[$cart['unit']])->toBe('update')->and($now[$popup['unit']])->toBe('missing')->and(array_count_values($now))->toEqual(['update' => 2, 'current' => 1, 'missing' => 1])
        ->and($r->states($kit))->toBe(['uno' => 'missing', 'nuevo' => 'update'])->and($r->sheet($kit)['changes'][0]['summary'])->not->toBe([]);

    $clients = array_map(fn (string $unit): array => ['id' => $id, 'unit' => $unit, 'action' => 'update'], ['agent', $cart['unit']]);
    $rollout = $this->postJson($r->url("templates/{$kit}/rollouts"), ['publish' => false, 'clients' => $clients])->assertStatus(202)->json('rollout');
    $r->clean();
    expect(RolloutEdits::one('agent', $r->c['nuevo'], 'agent'))->toBe('Pide la ciudad y el barrio.')
        ->and($rollout['clients'])->toHaveCount(1)->and($rollout['clients'][0]['pieces'])->toHaveCount(2)
        ->and($units('nuevo')[$popup['unit']])->toBe('missing')->and($r->table($kit)['nuevo']['state'])->toBe('draft');
    // Quien no tenía nada lo recibe completo.
    $all = array_map(fn (array $u): array => ['id' => $r->c['uno']->publicId(), 'unit' => $u['unit'], 'action' => 'add'], $sheet['units']);
    $this->postJson($r->url("templates/{$kit}/rollouts"), ['publish' => false, 'clients' => $all])->assertStatus(202);
    $r->clean();
    expect(array_diff($units('uno'), ['current', 'draft']))->toBe([])->and(DB::table('audit_logs')->where('workspace_id', $r->c['nuevo']->id)->pluck('changes')->implode(' '))->not->toContain('Pinturas')->not->toContain('Base')
        ->and($this->getJson($r->url('kits'))->assertOk()->json('kits.0'))->toMatchArray(['version' => 2, 'clients' => 3, 'behind' => 0]);
    // Una pieza del kit que se parece a una que el cliente ya tiene no se lleva sola: quedaría repetida.
    $row = $r->table($kit)['uno'];
    $own = collect($row['units'])->firstWhere('kind', 'widget');
    AgencyInstall::query()->where('workspace_id', $r->c['uno']->id)->where('kind', 'widget')->delete();
    RolloutPieces::in($r->c['uno'], fn () => OnsiteWidget::findByPublicId($own['piece'])->update(['priority' => 77]));
    $row = $r->table($kit)['uno'];
    expect(collect($row['units'])->firstWhere('kind', 'widget'))->toMatchArray(['state' => 'missing', 'maybe' => ['id' => $own['piece'], 'name' => $own['name']]])->and($row['state'])->not->toBe('update');
});

it('con doscientos clientes sale en pocas consultas y sin comparar ninguna que no se haya movido', function () {
    $r = RolloutWorld::make($this, ['uno']);
    $segment = RolloutPieces::segment($r->w->a);
    $template = $r->save('segment', $segment->publicId());
    $p = $r->give($template, ['uno']);
    $install = AgencyInstall::query()->where('workspace_id', $r->c['uno']->id)->sole();
    $row = (array) DB::table('segments')->where('id', substr($p['uno'], 3))->first();
    $ws = array_diff_key((array) DB::table('workspaces')->where('id', $r->c['uno']->id)->first(), ['ch_id' => 1]);
    $many = $segments = $installs = [];
    foreach (range(1, 200) as $i) {
        $id = strtoupper((string) Str::ulid());
        $many[] = ['id' => $id, 'name' => "Cliente {$i}", 'slug' => "cliente-{$i}"] + $ws;
        $segments[] = ['id' => $sid = strtoupper((string) Str::ulid()), 'workspace_id' => $id] + $row;
        $installs[] = ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $id, 'piece_id' => 'sg_'.$sid] + (array) DB::table('agency_installs')->where('id', $install->id)->first();
    }
    $unique = array_filter(array_keys($ws), fn (string $c): bool => str_contains($c, 'key') || str_contains($c, 'token') || str_contains($c, 'slug'));
    foreach ($many as $i => $m) {
        foreach ($unique as $c) {
            $many[$i][$c] = $m[$c] === null ? null : $m[$c].$i;
        }
    }
    foreach ([['workspaces', $many], ['segments', $segments], ['agency_installs', $installs]] as [$table, $rows]) {
        foreach (array_chunk($rows, 50) as $part) {
            DB::table($table)->insert($part);
        }
    }
    RolloutPieces::in($r->w->a, fn () => $segment->update(['definition' => array_replace_recursive($segment->definition, ['conditions' => [0 => ['value' => 5]]])]));
    $r->improve($template);
    foreach (array_slice($segments, 0, 60) as $s) {
        DB::table('campaigns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $s['workspace_id'], 'name' => 'Fin de mes', 'channel' => 'email', 'status' => 'draft', 'send_mode' => 'now',
            'audience' => json_encode(['segments_include' => ['sg_'.$s['id']]]), 'created_at' => now(), 'updated_at' => now()]);
    }
    $r->sheet($template); // la primera vez revisa los sellos
    DB::flushQueryLog();
    DB::enableQueryLog();
    $sheet = $r->sheet($template);
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect(count($sheet['clients']))->toBeGreaterThan(200)->and(collect($sheet['clients'])->where('state', 'update')->count())->toBeGreaterThanOrEqual(200)->and($sheet['checking'])->toBeFalse()->and($queries)->toBeLessThan(60)
        ->and(collect($sheet['clients'])->pluck('units.0.uses')->countBy(fn (?string $u): string => (string) $u)->all())->toHaveKey('1 campaña', 60)
        ->and(app(Installs::class)->check(AgencyInstall::query()->get(), Workspace::query()->get()->keyBy('id'), 0.0))->not->toContain('checking');
    expect(Template::query()->withoutGlobalScopes()->count())->toBe(0)->and(AgencyTemplate::query()->count())->toBe(1);
});
