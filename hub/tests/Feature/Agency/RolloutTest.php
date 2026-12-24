<?php

use App\Domain\Agency\Models\AgencyInstall;
use App\Domain\Agency\Models\AgencyRolloutClient;
use App\Domain\Flows\Models\Flow;
use App\Domain\Templates\Models\Template;
use Tests\Feature\Agency\RolloutEdits;
use Tests\Feature\Agency\RolloutPieces;
use Tests\Feature\Agency\RolloutWorld;

/*
 * Mejorar una vez y llevarlo a todos los clientes (0.94.0, docs/diseno/para-la-agencia.md §2), con cada tipo de pieza en cinco clientes: el que la
 * tiene igual, el que la cambió en otra parte, el que la cambió en lo mismo, el que la borró y el que nunca la tuvo.
 */

it('la lleva a cinco clientes, cada uno en lo suyo, y la devuelve igual', function (string $kind) {
    $r = RolloutWorld::make($this);
    $a = $r->w->a;
    $user = $r->w->owner;
    $id = RolloutPieces::all($a, $user)[$kind];
    $template = $r->save($kind, $id);
    $p = $r->give($template, $kind === 'agent' ? ['igual', 'otra', 'misma'] : ['igual', 'otra', 'misma', 'borrada']);
    if ($kind === 'agent') {
        array_map(fn (string $key) => $r->turnOn($key, 'agent', 'agent'), array_keys($p));
    }
    $one = fn (string $key): mixed => RolloutEdits::one($kind, $r->c[$key], $p[$key]);
    $other = fn (string $key): mixed => RolloutEdits::other($kind, $r->c[$key], $p[$key]);

    // Recién llegada, todos la tienen igual aunque el importador haya ajustado algo al llegar.
    $table = $r->table($template);
    foreach (array_keys($p) as $key) {
        expect($table[$key]['state'])->toBe('current', $key)->and($table[$key]['units'][0]['changed'])->toBeFalse($key);
    }
    expect($table['a'])->toMatchArray(['state' => 'current', 'origin' => true])->and($table['nunca']['state'])->toBe('missing');

    // Cada cliente hace lo suyo y la agencia la mejora en el primero.
    $mineOther = RolloutEdits::setOther($kind, $r->c['otra'], $p['otra'], $user);
    RolloutEdits::setOne($kind, $r->c['misma'], $p['misma'], $user, 'Escrito por su equipo');
    $mineSame = $one('misma');
    if ($kind !== 'agent') {
        RolloutEdits::drop($kind, $r->c['borrada'], $p['borrada']);
    }
    $theirs = ['igual' => $one('igual'), 'otra' => $one('otra')];
    $was = RolloutEdits::one($kind, $a, $id);
    RolloutEdits::setOne($kind, $a, $id, $user, 'La mejora de la agencia');
    $new = RolloutEdits::one($kind, $a, $id);
    expect($new)->not->toBe($was)->and($r->improve($template))->toBe(2);
    $this->postJson($r->url("templates/{$template}/versions"))->assertStatus(422); // ya no hay nada nuevo

    $table = $r->table($template);
    expect($r->states($template))->toBe(['igual' => 'update', 'otra' => 'changed', 'misma' => 'changed', 'borrada' => 'missing', 'nunca' => 'missing'])
        ->and($table['a']['state'])->toBe('current')->and($table['borrada']['units'][0]['deleted'])->toBe($kind !== 'agent');

    // El detalle: qué cambió él, qué trae la nueva y qué cambiaron los dos.
    $look = $r->detail($template, 'otra');
    expect($look['mine'])->not->toBe([])->and($look['kept'])->toBe([])->and($look['merge']['ok'])->toBeTrue()->and($look['merge']['changes'])->not->toBe([]);
    $look = $r->detail($template, 'misma');
    expect($look['kept'])->toHaveCount(1)->and($look['merge']['changes'])->toBe([])->and($look['replace']['changes'])->toHaveCount(1);
    // Mirar no cambia nada.
    expect($one('otra'))->toBe($theirs['otra'])->and($other('otra'))->toBe($mineOther);

    $rollout = $r->take($template, ['igual' => 'update', 'otra' => 'merge', 'misma' => 'merge', 'borrada' => 'add', 'nunca' => 'add']);
    $r->clean();
    expect($rollout['busy'])->toBeFalse();

    // Lo de la agencia entra; lo suyo se queda; si los dos cambiaron lo mismo, manda lo suyo y se dice.
    expect($one('igual'))->toBe($new)->and($one('otra'))->toBe($new)->and($other('otra'))->toBe($mineOther)->and($one('misma'))->toBe($mineSame);
    $same = $r->piece($rollout['id'], 'misma');
    expect($same['status'])->toBe('skipped')->and($same['kept'])->toHaveCount(1);
    foreach (['borrada', 'nunca'] as $key) {
        $added = $r->piece($rollout['id'], $key);
        expect($added['status'])->toBeIn(['live', 'draft'], $key)->and(RolloutEdits::one($kind, $r->c[$key], $added['piece']))->toBe($new, $key);
    }
    $table = $r->table($template);
    expect(array_diff($r->states($template), ['current', 'draft']))->toBe([])->and($table['otra']['units'][0]['changed'])->toBeTrue()
        ->and($table['misma']['units'][0]['changed'])->toBeTrue()->and($table['igual']['units'][0]['changed'])->toBeFalse();

    // Deshacer en todos: lo de antes, exacto; lo que se agregó se va.
    $r->act($rollout['id'], 'undo')->assertStatus(202);
    $r->clean();
    expect($one('igual'))->toBe($theirs['igual'])->and($one('otra'))->toBe($theirs['otra'])->and($other('otra'))->toBe($mineOther)
        ->and(AgencyRolloutClient::query()->where('status', 'undone')->count())->toBe(4)
        // Al que se le quedó lo suyo no se le puso nada: no hay qué devolverle y ya está al día.
        ->and($r->states($template))->toBe(['igual' => 'update', 'otra' => 'changed', 'misma' => 'current', 'borrada' => 'missing', 'nunca' => 'missing'])
        // Quien la había borrado vuelve a quedar así: en un kit, no se le agrega otra vez sola.
        ->and($r->table($template)['borrada']['units'][0]['deleted'])->toBe($kind !== 'agent');

    // Y se puede volver a llevar.
    $again = $r->take($template, ['igual' => 'update', 'otra' => 'replace']);
    expect($one('igual'))->toBe($new)->and($one('otra'))->toBe($new)
        // Su texto no tenía un enlace: queda a la vista dónde va, y así no sale.
        ->and($other('otra'))->toBe($kind === 'template' ? '<p>Mira [enlace]</p>' : RolloutEdits::other($kind, $a, $id))
        ->and($again['counts']['total'])->toBe(2)->and(AgencyInstall::query()->where('version', 2)->count())->toBeGreaterThanOrEqual(4);
})->with(RolloutEdits::KINDS);

it('publica donde nadie cambió nada, deja por publicar lo demás y lo deshace aunque ya estuviera andando', function () {
    $r = RolloutWorld::make($this, ['prendida', 'medias', 'apagada']);
    $flow = RolloutPieces::flow($r->w->a, $r->w->owner, publish: true);
    $template = $r->save('flow', $flow->publicId());
    $p = $r->give($template, ['prendida', 'medias', 'apagada']);
    // Para prenderla completan su teléfono: es de su negocio, no un cambio.
    $r->turnOn('prendida', 'flow', $p['prendida']);
    $r->turnOn('medias', 'flow', $p['medias']);
    RolloutEdits::setOther('flow', $r->c['medias'], $p['medias'], $r->w->owner);

    RolloutEdits::setOne('flow', $r->w->a, $flow->publicId(), $r->w->owner, 'La mejora de la agencia');
    $r->improve($template);
    expect($r->states($template))->toBe(['prendida' => 'update', 'medias' => 'changed', 'apagada' => 'update']);
    $rollout = $r->take($template, ['prendida' => 'update', 'medias' => 'merge', 'apagada' => 'update'], publish: true);

    expect($r->piece($rollout['id'], 'prendida'))->toMatchArray(['status' => 'live', 'error' => null])
        ->and($r->piece($rollout['id'], 'prendida')['published_at'])->not->toBeNull()
        ->and($r->piece($rollout['id'], 'medias'))->toMatchArray(['status' => 'draft', 'can_publish' => false])
        ->and($r->piece($rollout['id'], 'medias')['notes'])->toContain(__('agency_rollout.notes.own_draft'))
        ->and($r->piece($rollout['id'], 'apagada')['status'])->toBe('live')
        ->and($r->piece($rollout['id'], 'apagada')['notes'])->toContain(__('agency_rollout.notes.is_off'));
    $state = fn (string $key): array => RolloutPieces::in($r->c[$key], function () use ($p, $key): array {
        $f = Flow::findByPublicId($p[$key]);
        $subject = fn (string $step): ?string => ($node = collect($f->currentVersion()?->graph['nodes'])->firstWhere('id', $step)) === null ? null : Template::findByPublicId($node['config']['template_id'])?->subject;

        return ['status' => $f->status, 'live' => $subject('tips'), 'draft' => $f->draftVersion() !== null];
    });
    expect(RolloutPieces::in($r->c['prendida'], fn () => RolloutEdits::step(Flow::findByPublicId($p['prendida']), 'thanks')?->body_html))->toContain('+57 310 555 0000');
    // Prendida sigue prendida y ya con la nueva; con cambios a medias de su equipo, sale la de siempre; apagada sigue apagada.
    expect($state('prendida'))->toBe(['status' => 'active', 'live' => 'La mejora de la agencia', 'draft' => false])
        ->and($state('medias'))->toBe(['status' => 'active', 'live' => 'Cómo aprovecharlo', 'draft' => true])
        ->and($state('apagada'))->toBe(['status' => 'draft', 'live' => null, 'draft' => true]);

    $r->act($rollout['id'], 'undo')->assertStatus(202);
    expect($state('prendida'))->toBe(['status' => 'active', 'live' => 'Cómo aprovecharlo', 'draft' => false])
        ->and($state('medias'))->toBe(['status' => 'active', 'live' => 'Cómo aprovecharlo', 'draft' => true])
        ->and(RolloutEdits::other('flow', $r->c['medias'], $p['medias']))->toBe(5);
});
