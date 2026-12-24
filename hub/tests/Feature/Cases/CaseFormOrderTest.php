<?php

use App\Domain\Sites\Models\Site;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFormFixtures.php';
require_once __DIR__.'/OrderProofFixtures.php';

uses(MessagingFixtures::class);

/*
 * «Tengo un problema con este pedido» llega al formulario con la firma de la tienda (0.91.0, docs/api-connector.md §7.3): el caso queda unido al
 * pedido y a la cuenta, sin mostrar nada de esa persona. Sin una firma buena, el número es lo que alguien escribió.
 */

beforeEach(function () {
    casSetup($this);
    cfoOn($this);
    $this->site = Site::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->sole();
    $this->laura = oprBuyer($this->ws, $this->site, 77, '1234');
    $this->luis = oprBuyer($this->ws, $this->site, 88, '5678');
    $this->laura->contact->forceFill(['first_name' => 'Laura', 'email' => 'laura@cuenta.test'])->save();
    $this->open = fn (string $token, string $number = 'T-1234') => $this->get(cfoBase($this).'/pqr?tipo=claim&pedido='.$number.'&firma='.$token);
});

it('con la firma el caso queda unido al pedido y a su cuenta, aunque escriba otro correo', function () {
    $token = oprToken($this->site, '1234', 'wc:77');
    ($this->open)($token)->assertOk()->assertSee('T-1234')->assertSee('name="firma" value="'.$token.'"', false)->assertDontSee('Laura')->assertDontSee('laura@cuenta.test');
    $page = cfoSend($this, ['order' => 'T-1234', 'firma' => $token, 'email' => 'otro@ejemplo.com'])->assertStatus(303)->headers->get('Location');
    [$case] = cfoCases($this);
    expect([$case->contact_id, $case->order_id, $case->reference, $case->known, $case->sender['email']])->toBe([$this->laura->contact->id, $this->laura->order->id, null, true, 'otro@ejemplo.com'])
        ->and($this->laura->contact->refresh()->first_name)->toBe('Laura');
    $this->get($page)->assertOk()->assertDontSee('Laura')->assertDontSee('laura@cuenta.test');
    // Volver atrás y mandar lo mismo es el mismo caso.
    cfoSend($this, ['order' => 'T-1234', 'firma' => $token, 'email' => 'otro@ejemplo.com', 't' => cfoStamp($this, 90)])->assertStatus(303);
    expect(cfoCases($this))->toHaveCount(1);
});

it('manda el número que firmó la tienda, no el de la dirección ni el del campo', function () {
    $token = oprToken($this->site, '1234', 'wc:77');
    ($this->open)($token, 'T-5678')->assertOk()->assertSee('T-1234')->assertDontSee('T-5678');
    cfoSend($this, ['order' => 'T-5678', 'firma' => $token])->assertStatus(303);
    [$case] = cfoCases($this);
    expect([$case->order_id, $case->contact_id])->toBe([$this->laura->order->id, $this->laura->contact->id]);
});

it('el pedido de otra persona o una firma vencida es como sin firma: se recibe con el número escrito', function (Closure $make) {
    $token = $make($this->site);
    ($this->open)($token, 'T-5678')->assertOk()->assertDontSee('name="firma"', false)->assertSee('value="T-5678"', false);
    cfoSend($this, ['order' => 'T-5678', 'firma' => $token])->assertStatus(303);
    [$case] = cfoCases($this);
    expect([$case->order_id, $case->reference, $case->known])->toBe([null, 'T-5678', false])->and($case->contact_id)->not->toBe($this->laura->contact->id)->not->toBe($this->luis->contact->id);
})->with([
    'el de otra persona' => [fn (Site $site) => oprToken($site, '5678', 'wc:77')],
    'vencida' => [fn (Site $site) => oprToken($site, '1234', 'wc:77', ['exp' => time() - 1])],
    'cambiada' => [fn (Site $site) => oprToken($site, '1234', 'wc:77', secret: 'otra-clave')],
]);

it('si falta algo vuelve con el pedido y su firma', function () {
    $token = oprToken($this->site, '1234', 'wc:77');
    cfoSend($this, ['order' => 'T-1234', 'firma' => $token, 'what' => ''])->assertStatus(422)->assertSee('name="firma" value="'.$token.'"', false)->assertSee('T-1234');
    expect(cfoCases($this))->toBe([]);
});
