<?php

declare(strict_types=1);

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Actions\ArchiveOldMessages;
use App\Domain\Messaging\Email\Mailbox\MailVault;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Privacy\Support\ContactDataPdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Messaging\Support\MailboxFixtures;

/*
 * Los correos de una persona (0.96.0, docs/cumplimiento.md): se van enteros cuando lo pide, también los que no fueron un chat y lo que quedó
 * guardado en el disco; los de los demás, no. Lo que no es un chat no se guarda más de treinta días.
 */

uses(MailboxFixtures::class);

beforeEach(function () {
    $this->setUpMailbox();
    $this->travelTo('2026-12-17 15:00:00');
    $this->arrives($this->mail('¿Cuánto cuesta pintar una sala?'));
    $this->luisa = ($this->in)(fn () => Contact::query()->findOrFail($this->mailChats()->sole()->contact_id));
});

it('al borrar a una persona se van sus correos, estén o no en un chat, con lo guardado en el disco', function () {
    $other = $this->arrives($this->mail('Vuelvo el lunes', subject: 'Respuesta automática: Fuera de la oficina'));
    $spam = $this->arrives($this->mail('Oferta', from: 'Mario <mario@cliente.example>'), spam: true);
    expect($other->state)->toBe(InboundEmail::OTHER)->and(Storage::disk('local')->allFiles('mail'))->toHaveCount(2);

    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->luisa, $this->owner->id));

    expect(DB::table('inbound_emails')->pluck('id')->all())->toBe([$spam->id])->and(Storage::disk('local')->allFiles('mail'))->toBe([MailVault::path($this->ws->id, $spam->id)])
        ->and(DB::table('conversations')->where('contact_id', $this->luisa->id)->whereNotNull('subject')->count())->toBe(0);
});

it('la copia de sus datos trae lo que escribió y los correos que quedaron aparte', function () {
    $this->arrives($this->mail('Vuelvo el lunes', subject: 'Respuesta automática: Fuera de la oficina'));
    $this->arrives($this->mail('Oferta', from: 'Mario <mario@cliente.example>'), spam: true);
    $export = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $this->luisa));

    expect($export['other_emails'])->toHaveCount(1)->and($export['other_emails'][0])->toMatchArray(['from' => 'luisa@cliente.example', 'subject' => 'Respuesta automática: Fuera de la oficina'])
        ->and((string) json_encode($export['messages'], JSON_UNESCAPED_UNICODE))->toContain('pintar una sala');
    // En el PDF que recibe, con su fecha y su asunto.
    $section = collect(($this->in)(fn () => ContactDataPdf::view($this->ws, $export))['sections'])->firstWhere('title', 'Otros correos que mandaste');
    expect($section['rows'])->toHaveCount(1)->and($section['rows'][0][1])->toBe('Respuesta automática: Fuera de la oficina');
});

it('al unir dos fichas, cada tema sigue siendo un chat aparte', function () {
    $this->arrives($this->mail('¿Hacen domicilios?', from: 'Ana <ana@ejemplo.com>', subject: 'Domicilio'));
    ($this->in)(fn () => app(MergeContacts::class)->handle($this->contact, $this->luisa, 'manual', $this->owner->id));

    $chats = $this->mailChats();
    expect($chats)->toHaveCount(2)->and($chats->pluck('contact_id')->unique()->all())->toBe([$this->contact->id])->and($chats->pluck('subject')->sort()->values()->all())->toBe(['Domicilio', 'Pintura para la sala'])
        ->and(DB::table('inbound_emails')->where('contact_id', $this->luisa->id)->count())->toBe(0);
    // Lo que siga escribiendo con cualquiera de sus correos va al hilo de siempre.
    $this->arrives($this->mail('¿Entonces?', also: $this->replies('m1@cliente.example')));
    expect($this->mailChats())->toHaveCount(2);
});

it('lo que no fue un chat se borra a los treinta días, con su archivo; lo de un chat, con sus mensajes', function () {
    $old = $this->arrives($this->mail('Oferta'), spam: true);
    $this->travel(InboundEmail::KEEP_DAYS + 1)->days();
    $new = $this->arrives($this->mail('Otra oferta'), spam: true);
    $this->artisan('igr:retention:purge', ['--dry-run' => true])->assertSuccessful();
    expect(DB::table('inbound_emails')->count())->toBe(3);

    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(DB::table('inbound_emails')->whereIn('id', [$old->id])->count())->toBe(0)->and(DB::table('inbound_emails')->count())->toBe(2)
        ->and(Storage::disk('local')->allFiles('mail'))->toBe([MailVault::path($this->ws->id, $new->id)]);

    $this->travel(ArchiveOldMessages::retentionDays())->days();
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(DB::table('inbound_emails')->count())->toBe(0)->and(Storage::disk('local')->allFiles('mail'))->toBe([]);
});
