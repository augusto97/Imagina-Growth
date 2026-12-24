<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\CaseMessenger;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Cases\Models\SupportCaseFile;
use App\Domain\Cases\Support\CaseAccess;
use App\Domain\Cases\Support\CaseInput;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Cases\Support\CasePrivacy;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Contacts\Models\Contact;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/../Feature/Cases/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * Los casos (0.91.0) no cruzan negocios: ni verlos, ni cambiarlos, ni abrir su enlace, ni unirlos a un chat, ni darlos a alguien de otro.
 */

it('un negocio no ve ni cambia los casos de otro, y cada uno lleva su cuenta', function () {
    Storage::fake('local');
    casSetup($this); // el otro negocio, con un caso, su foto y un chat
    casSettings($this, ['kinds' => ['suggestion' => ['on' => false]], 'owner' => $this->owner->id]);
    $theirs = casDo($this, fn (CaseDesk $d) => $d->add(casOpen($this, ['files' => [UploadedFile::fake()->image('foto.jpg', 5, 5)]]), 'customer', 'Falta la factura'));
    $chat = casChat($this);
    $boss = $this->userWith2fa();
    $mine = $this->workspaceFor($boss, 'Mi negocio');
    $mine->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    $in = fn (Closure $do) => app(CurrentWorkspace::class)->run($mine, fn () => $do(app(CaseDesk::class)));
    $luz = $in(fn () => Contact::query()->create(['workspace_id' => $mine->id, 'first_name' => 'Luz', 'country' => 'CO']));

    expect($in(fn () => [SupportCase::query()->count(), SupportCaseEvent::query()->count(), SupportCaseFile::query()->count()]))->toBe([0, 0, 0])
        ->and($in(fn () => CaseLink::find($mine, CaseLink::token($theirs))))->toBeNull()
        ->and($in(fn () => CaseAccess::visible(SupportCase::query(), $this->owner->id, true)->count()))->toBe(0)
        ->and($in(fn () => CaseSettings::for($mine)['owner']))->toBeNull()->and($in(fn () => CaseSettings::kinds($mine)))->toContain('suggestion')
        ->and($in(fn () => CasePrivacy::export([$this->contact->id])))->toBe([])->and($in(fn () => CasePrivacy::forget($mine->id, [$this->contact->id])))->toBe(0);
    foreach ([
        fn (CaseDesk $d) => $d->note($theirs, 'Hola'), fn (CaseDesk $d) => $d->tell($theirs, 'Hola'), fn (CaseDesk $d) => $d->add($theirs, 'customer', 'Hola'), fn (CaseDesk $d) => $d->resolve($theirs, 'Listo'),
        fn (CaseDesk $d) => $d->cancel($theirs, 'No era'), fn (CaseDesk $d) => $d->assign($theirs, null), fn (CaseDesk $d) => $d->edit($theirs, ['subject' => 'x']), fn (CaseDesk $d) => $d->extend($theirs, '2027-02-20', 'Falta'),
        fn (CaseDesk $d) => $d->join($theirs, $chat, true), fn (CaseDesk $d) => $d->tick($theirs), fn (CaseDesk $d) => $d->seen($theirs), fn (CaseDesk $d) => $d->reopen($theirs, 'customer'),
    ] as $step) {
        expect(fn () => $in($step))->toThrow(ModelNotFoundException::class);
    }

    // Ni con el chat, ni con la gente de ellos.
    $open = fn (array $more) => casRefused(fn () => $in(fn (CaseDesk $d) => $d->open(new CaseInput(...$more + ['kind' => 'request', 'what' => 'Una pregunta', 'contact' => $luz]), 'team', $boss->id)));
    expect($open(['chat' => $chat]))->toBe('chat')->and($open(['ownerId' => $this->owner->id]))->toBe('owner');
    $own = $in(fn (CaseDesk $d) => $d->open(new CaseInput('request', 'Una pregunta', $luz), 'team', $boss->id));
    expect($own->number)->toBe(1001)->and($own->owner_id)->toBe($boss->id)
        ->and(casRefused(fn () => $in(fn (CaseDesk $d) => $d->join($own, $chat, true))))->toBe('chat', 'ni con la clave de la página')
        ->and(casNow($this, $theirs)->status)->toBe('received')->and(casHistory($theirs))->toBe(['opened', 'added'])->and(casNow($this, $theirs)->news_at)->not->toBeNull()->and(Storage::disk('local')->allFiles('cases'))->toHaveCount(1);
});

it('el reloj manda lo de cada negocio por sus canales, no por los del otro', function () {
    casSetup($this);
    $theirs = casOpen($this, ['tell' => false]);
    $mine = $this->workspaceFor($boss = $this->userWith2fa(), 'Mi negocio');
    $mine->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    $in = fn (Closure $do) => app(CurrentWorkspace::class)->run($mine, $do);
    $luz = $in(fn () => Contact::query()->create(['workspace_id' => $mine->id, 'first_name' => 'Luz', 'country' => 'CO', 'phone' => '+573009998877', 'email' => 'luz@ejemplo.com']));
    $own = $in(fn () => app(CaseDesk::class)->open(new CaseInput('request', 'Una pregunta', $luz), 'team', $boss->id));

    // Mi negocio no tiene WhatsApp ni correo: aunque el otro sí, no sale nada.
    expect($this->mailer->dispatched)->toBe([])->and($in(fn () => app(CaseMessenger::class)->route($mine, $own)->via))->toBe('page');
    DB::table('support_case_events')->update(['sent_by' => 'pending']);
    $this->travelTo(now()->addMinutes(10));
    $this->artisan('igr:cases:tick')->assertSuccessful();
    expect(array_map(fn ($m) => [$m->workspaceId, $m->contactId], $this->mailer->dispatched))->toBe([[$this->ws->id, $this->contact->id]])
        ->and(casLast($theirs, 'opened')->sent_by)->toBe('email')->and(casLast($own, 'opened')->sent_by)->toBe('page');
});

it('los grupos por casos (0.94.0) solo miran los de su negocio', function () {
    casSetup($this);
    $case = casOpen($this, ['tell' => false]);
    $boss = $this->userWith2fa();
    $mine = $this->workspaceFor($boss, 'Mi negocio');
    $luz = app(CurrentWorkspace::class)->run($mine, fn () => Contact::query()->create(['workspace_id' => $mine->id, 'first_name' => 'Luz']));
    // Aunque el caso de ellos dijera que es de Luz, para mi negocio no existe.
    DB::table('support_cases')->where('id', $case->id)->update(['contact_id' => $luz->id]);
    $count = fn (string $field, string $operator, ?int $days = null): int => (int) $this->actingAs($boss)->postJson("/api/w/{$mine->publicId()}/segments/preview",
        ['definition' => ['op' => 'and', 'conditions' => [['type' => 'case', 'field' => $field, 'operator' => $operator, 'value' => $days]]]])->assertOk()->json('count');
    expect($count('has_open', 'is_true'))->toBe(0)->and($count('has_open', 'is_false'))->toBe(1)->and($count('opened_at', 'within_last_days', 30))->toBe(0)
        ->and($this->getJson("/api/w/{$mine->publicId()}/segments/options")->assertOk()->json('cases'))->toBeFalse();
});
