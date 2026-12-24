<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseFile;
use App\Domain\Cases\Queries\CaseList;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\XlsxReader;
use App\Domain\Inbox\Models\InboxTeam;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/../Feature/Cases/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * Los casos en el panel (0.91.0): quien administra un negocio no ve, no cambia ni descarga nada de los casos de otro, ni con la dirección exacta.
 */

beforeEach(function () {
    Storage::fake('local');
    casSetup($this); // el otro negocio, con un caso, su foto y un chat
    $this->theirChat = casChat($this);
    $this->theirs = casDo($this, fn (CaseDesk $d) => $d->add(casOpen($this, ['chat' => $this->theirChat, 'subject' => 'Tapa rota', 'files' => [UploadedFile::fake()->image('foto.jpg', 5, 5)]]), 'customer', 'Falta la factura'));
    $this->theirFile = casIn($this, fn () => SupportCaseFile::query()->first());
    $this->theirTeam = casIn($this, fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Garantías', 'member_ids' => [$this->owner->id], 'method' => 'round_robin']));
    $this->boss = $this->userWith2fa();
    $this->mine = $this->workspaceFor($this->boss, 'Mi negocio');
    $this->mine->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    $this->luz = app(CurrentWorkspace::class)->run($this->mine, fn () => Contact::query()->create(['workspace_id' => $this->mine->id, 'first_name' => 'Luz', 'country' => 'CO']));
    $this->url = "/api/w/{$this->mine->publicId()}/cases";
    $this->actingAs($this->boss);
});

it('ni por la dirección exacta del caso de otro negocio se ve, se cambia, se descarga ni se abre su archivo', function () {
    $case = $this->url.'/'.$this->theirs->publicId();
    foreach (['', '/pdf', '/pdf?notes=1', '/files/'.$this->theirFile->publicId()] as $path) {
        $this->getJson($case.$path)->assertNotFound();
    }
    $this->patchJson($case, ['subject' => 'x'])->assertNotFound();
    foreach (['seen' => [], 'note' => ['body' => 'Hola'], 'tell' => ['body' => 'Hola'], 'assign' => ['owner' => null], 'review' => [], 'wait' => ['on' => 'customer'], 'step' => ['key' => 's1', 'done' => true],
        'extend' => ['until' => '2027-03-01', 'reason' => 'Falta una pieza'], 'answer' => [], 'resolve' => ['answer' => 'Listo'], 'reopen' => [], 'cancel' => ['reason' => 'Repetido']] as $step => $body) {
        $this->postJson("{$case}/{$step}", $body)->assertNotFound();
    }
    expect(casHistory($this->theirs))->toBe(['opened', 'added'])->and(casNow($this, $this->theirs)->status)->toBe('received');
    // El mío, con el archivo de ellos: tampoco.
    $mine = $this->postJson($this->url, ['contact' => $this->luz->publicId(), 'kind' => 'request', 'what' => 'Una pregunta', 'client_id' => 'abcdefgh-1', 'tell' => false])->assertCreated()->json('data.id');
    $this->getJson("{$this->url}/{$mine}/files/{$this->theirFile->publicId()}")->assertNotFound();
});

it('la lista, las cifras, el buscador, el registro y «Para hoy» son solo de este negocio', function () {
    expect($this->getJson($this->url.'?state=all&days=0')->assertOk()->json())->toMatchArray(['data' => [], 'any' => false, 'figures' => ['open' => 0, 'late' => 0, 'resolved' => 0, 'on_time' => 0, 'days' => null]]);
    foreach (['1001', 'Ana', 'Tapa'] as $q) {
        expect($this->getJson($this->url.'?q='.$q)->assertOk()->json('data'))->toBe([]);
    }
    $sheet = XlsxReader::rows($this->get($this->url.'/export?days=0')->assertOk()->baseResponse->getFile()->getPathname());
    expect(count($sheet))->toBe(3, 'el título, el periodo y el encabezado');
    $this->travelTo(now()->addDays(60));
    expect(app(CurrentWorkspace::class)->run($this->mine, fn () => app(CaseList::class)->late($this->mine, $this->boss->id, true)))->toBe(['count' => 0, 'oldest' => null, 'cases' => []])
        ->and(casIn($this, fn () => app(CaseList::class)->late($this->ws, $this->owner->id, true))['count'])->toBe(1);
});

it('no se abre un caso con la persona, el chat, la foto, el responsable o el equipo de otro negocio', function () {
    $open = fn (array $more) => $this->postJson($this->url, $more + ['kind' => 'request', 'what' => 'Una pregunta', 'client_id' => 'abcdefgh-2', 'tell' => false]);
    foreach (['new?contact='.$this->contact->publicId(), 'new?conversation='.$this->theirChat->publicId(), 'new/dates?conversation='.$this->theirChat->publicId(), 'for?contact='.$this->contact->publicId()] as $path) {
        $this->getJson($this->url.'/'.$path)->assertNotFound();
    }
    $this->postJson($this->url.'/new/ai', ['conversation' => $this->theirChat->publicId()])->assertNotFound();
    $open(['contact' => $this->contact->publicId()])->assertNotFound();
    $open(['conversation' => $this->theirChat->publicId()])->assertNotFound();
    $open(['contact' => $this->luz->publicId(), 'owner' => $this->owner->publicId()])->assertUnprocessable();
    $open(['contact' => $this->luz->publicId(), 'team' => $this->theirTeam->publicId()])->assertUnprocessable();
    expect(app(CurrentWorkspace::class)->run($this->mine, fn () => SupportCase::query()->count()))->toBe(0);
});

it('los ajustes y el menú de un negocio no cambian los del otro', function () {
    $this->patchJson($this->url.'/settings', ['owner' => $this->owner->publicId()])->assertUnprocessable();
    $this->patchJson($this->url.'/settings', ['team' => $this->theirTeam->publicId()])->assertUnprocessable();
    $this->patchJson($this->url.'/settings', ['kinds' => ['claim' => ['days' => 3]], 'quiet' => false])->assertOk();
    expect(CaseSettings::for($this->ws->refresh())['kinds']['claim']['days'])->toBe(15)->and(CaseSettings::for($this->ws)['quiet'])->toBeTrue();
    // El otro sí tiene casos: solo a él le sale «Casos» en el menú.
    expect(collect($this->actingAs($this->boss->fresh())->getJson('/api/me')->json('workspaces'))->firstWhere('id', $this->mine->publicId())['connections']['cases'])->toBeFalse();
});

it('quien no es del negocio no entra a sus casos', function () {
    $url = "/api/w/{$this->ws->publicId()}/cases";
    foreach (['', '/new?contact='.$this->contact->publicId(), '/for?contact='.$this->contact->publicId(), '/settings', '/export', '/'.$this->theirs->publicId(), '/'.$this->theirs->publicId().'/pdf'] as $path) {
        expect($this->getJson($url.$path)->status())->toBeIn([403, 404], $path);
    }
});
