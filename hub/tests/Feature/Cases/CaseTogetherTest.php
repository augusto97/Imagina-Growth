<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * Dos personas en el mismo caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4): la segunda ve lo que hizo la primera antes de escribirle al
 * cliente. Y lo que tardó la respuesta, que se anota al resolverlo.
 */

beforeEach(function () {
    casSetup($this);
    $this->laura = $this->addMember($this->ws, WorkspaceRole::Admin, true);
});

/** El último paso de la historia: lo que tenía en la pantalla quien lo abrió. */
function casSeen(SupportCase $case): string
{
    return (string) SupportCaseEvent::withoutWorkspaceScope()->where('case_id', $case->id)->max('id');
}

it('no manda una respuesta si otra persona ya le escribió, y repetirla después de leerla sí', function () {
    $case = casOpen($this);
    $seen = casSeen($case);
    casDo($this, fn (CaseDesk $d) => $d->tell($case, 'Ya pedimos uno nuevo a la bodega.', [], $this->laura->id));

    expect(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->since($seen, $this->owner->id)->resolve($case, 'Te devolvemos el dinero.', [], true, $this->owner->id, 'k1'))))->toBe('changed')
        ->and(casNow($this, $case)->status)->toBe('reviewing');

    $case = casDo($this, fn (CaseDesk $d) => $d->since(casSeen($case), $this->owner->id)->resolve($case, 'Mañana te llega el nuevo.', [], true, $this->owner->id, 'k1'));
    expect($case->status)->toBe('resolved');
});

it('tampoco si la persona agregó algo mientras se escribía, y lo de uno mismo no estorba', function () {
    $case = casOpen($this);
    $seen = casSeen($case);
    casDo($this, fn (CaseDesk $d) => $d->note($case, 'Hablé con la bodega.', [], $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->since($seen, $this->owner->id)->tell($case, 'Estamos en eso.', [], $this->owner->id, 'k2'));
    casDo($this, fn (CaseDesk $d) => $d->add($case, 'customer', 'Ya apareció la tapa, no se preocupen.'));

    expect(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->since($seen, $this->owner->id)->tell($case, '¿Nos mandas una foto?', [], $this->owner->id, 'k3'))))->toBe('changed');
    // La red falló y el mismo mensaje se manda otra vez: ya salió, no es un choque.
    casDo($this, fn (CaseDesk $d) => $d->since($seen, $this->owner->id)->tell($case, 'Estamos en eso.', [], $this->owner->id, 'k2'));
    expect(array_count_values(casHistory($case)))->toMatchArray(['told' => 1, 'added' => 1]);
});

it('si la otra persona ya lo resolvió, también se dice que cambió y no solo que está cerrado', function () {
    $case = casOpen($this);
    $seen = casSeen($case);
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Te mandamos otro.', [], true, $this->laura->id));
    expect(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->since($seen, $this->owner->id)->resolve($case, 'No aplica.', [], true, $this->owner->id))))->toBe('changed')
        ->and(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->since(casSeen($case), $this->owner->id)->resolve($case, 'No aplica.', [], true, $this->owner->id))))->toBe('closed')
        ->and(casNow($this, $case)->answer)->toBe('Te mandamos otro.');
});

it('una nota nunca choca, y cambiar el responsable solo choca con otro cambio de responsable', function () {
    $case = casOpen($this);
    $seen = casSeen($case);
    $agent = casAgent($this);
    casDo($this, fn (CaseDesk $d) => $d->note($case, 'Yo lo reviso.', [], $this->laura->id));
    casDo($this, fn (CaseDesk $d) => $d->since($seen, $this->owner->id)->note($case, 'Dale.', [], $this->owner->id));
    $case = casDo($this, fn (CaseDesk $d) => $d->since($seen, $this->owner->id)->assign($case, $agent->id, null, $this->owner->id));
    expect($case->owner_id)->toBe($agent->id)
        ->and(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->since($seen, $this->laura->id)->assign($case, $this->laura->id, null, $this->laura->id))))->toBe('changed');
});

it('sin decir qué se había leído, todo sigue como siempre', function () {
    $case = casOpen($this);
    casDo($this, fn (CaseDesk $d) => $d->add($case, 'customer', 'Otra cosa.'));
    expect(casDo($this, fn (CaseDesk $d) => $d->tell($case, 'Listo.', [], $this->owner->id))->status)->toBe('reviewing');
});

it('anota los días hábiles que tardó la respuesta y los borra al volver a abrirlo', function () {
    $case = casOpen($this);
    $this->travelTo(CarbonImmutable::parse('2027-01-08 10:00', 'America/Bogota'));
    $case = casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Listo.', [], true, $this->owner->id));
    expect($case->took)->toBe(4);
    $case = casDo($this, fn (CaseDesk $d) => $d->reopen($case, 'customer', 'No llegó.'));
    expect($case->took)->toBeNull();
    // El lunes 11 es festivo: del 4 al 12 hay cinco días hábiles.
    $this->travelTo(CarbonImmutable::parse('2027-01-12 10:00', 'America/Bogota'));
    expect(casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Ahora sí.', [], true, $this->owner->id))->took)->toBe(5);
});
