<?php

use App\Domain\Cases\Support\CaseForm;
use App\Domain\Cases\Support\CaseSettings;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/../Feature/Cases/CaseFormFixtures.php';

uses(MessagingFixtures::class);

/*
 * El formulario público de peticiones, quejas y reclamos (0.91.0) no cruza negocios: ni sus ajustes, ni la vista previa, ni la plantilla.
 */

it('nadie ve ni cambia el formulario de otro negocio, ni usa su vista previa ni su plantilla', function () {
    casSetup($this);
    cfoOn($this, ['title' => 'El de ellos']);
    $boss = $this->userWith2fa();
    $mine = $this->workspaceFor($boss, 'Mi negocio');
    $theirs = "/api/w/{$this->ws->publicId()}/cases/form";
    $own = "/api/w/{$mine->publicId()}/cases/form";

    foreach ([['GET', ''], ['PATCH', ''], ['POST', '/preview'], ['POST', '/template']] as [$method, $path]) {
        expect($this->actingAs($boss)->json($method, $theirs.$path, ['on' => false])->status())->toBeIn([403, 404]);
    }
    expect(CaseForm::for($this->ws->refresh())['title'])->toBe('El de ellos');
    $this->getJson($own)->assertOk()->assertJsonPath('settings.on', false)->assertJsonPath('settings.title', null)->assertJsonPath('news.whatsapp.status', 'none');

    // Una vista previa solo abre la página de quien la pidió.
    $see = $this->postJson($own.'/preview', ['title' => 'El mío'])->assertOk()->json('url');
    $token = substr((string) strrchr($see, '='), 1);
    $this->get($see)->assertOk()->assertSee('El mío');
    $this->get(cfoBase($this).'/pqr?vista='.$token)->assertOk()->assertSee('El de ellos')->assertDontSee('El mío');

    // La plantilla de otro negocio no cuenta como propia, aunque alguien ponga su clave.
    Http::fake(['graph.test/*' => Http::response(['id' => '777', 'status' => 'APPROVED', 'category' => 'UTILITY'])]);
    $this->actingAs($this->owner)->postJson($theirs.'/template')->assertOk()->assertJsonPath('news.whatsapp.status', 'approved');
    $id = CaseSettings::for($this->ws->refresh())['template'];
    CaseSettings::save($mine->refresh(), ['template' => $id]);
    $this->actingAs($boss)->getJson($own)->assertOk()->assertJsonPath('news.whatsapp.template', null);
    $this->patchJson($own, ['on' => true, 'template' => $id])->assertOk();
    expect(CaseForm::for($mine->refresh()))->toBe(['on' => true] + CaseForm::defaults());
});
