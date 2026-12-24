<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Messaging\Models\Suppression;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Support\Pii\BlindIndex;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * Lo que alguien escribió al abrir el caso en el formulario público (0.91.0, `support_cases.sender`): nadie lo comprobó, así que no cambia la
 * ficha de la persona, pero las novedades del caso van al correo que escribió.
 */

it('las novedades van al correo que escribió, aunque la ficha tenga otro, y la ficha no cambia', function () {
    casSetup($this);
    $case = casOpen($this, ['via' => 'form', 'by' => null, 'known' => false, 'sender' => ['name' => 'Ana', 'email' => 'nuevo@ejemplo.com', 'phone' => '+573001234567']]);
    $before = $this->contact->refresh()->email;

    expect(casLast($case, 'opened')->sent_by)->toBe('email')->and($this->mailer->dispatched[0]->to)->toBe('nuevo@ejemplo.com')
        ->and($this->mailer->dispatched[0]->contactId)->toBe($this->contact->id)->and(casRoute($this, $case)->to)->toBe('nuevo@ejemplo.com')
        ->and($before)->not->toBe('nuevo@ejemplo.com');

    // El mismo de la ficha: sale como siempre, con sus reglas.
    $same = casOpen($this, ['via' => 'form', 'by' => null, 'known' => false, 'sender' => ['name' => 'Ana', 'email' => $before, 'phone' => null]]);
    expect(casRoute($this, $same)->via)->toBe('email')->and(casRoute($this, $same)->to)->toBeNull();
});

it('a quien la ficha no le tiene correo le llega al que escribió', function () {
    casSetup($this);
    $luz = casPerson($this, 'Luz', '+573009998877');
    $case = casOpen($this, ['via' => 'form', 'by' => null, 'known' => false, 'contact' => $luz, 'sender' => ['name' => 'Luz', 'email' => 'luz@ejemplo.com', 'phone' => '+573009998877']]);

    expect(casLast($case, 'opened')->sent_by)->toBe('email')->and($this->mailer->dispatched[0]->to)->toBe('luz@ejemplo.com')
        ->and(DB::table('contacts')->where('id', $luz->id)->value('email_bidx'))->toBeNull('escribirlo en una página no lo pone en la ficha');
});

it('si ese correo rebotó no se insiste, y lo dice', function () {
    casSetup($this);
    casIn($this, fn () => Suppression::add($this->ws->id, 'email', BlindIndex::email($this->ws->id, 'nuevo@ejemplo.com'), 'bounce'));
    $case = casOpen($this, ['via' => 'form', 'by' => null, 'known' => false, 'sender' => ['name' => 'Ana', 'email' => 'nuevo@ejemplo.com', 'phone' => null]]);

    expect(casLast($case, 'opened')->sent_by)->toBe('page')->and(casRoute($this, $case)->missing)->toContain('blocked')->and($this->mailer->dispatched)->toBe([]);
});

it('lo que escribió va cifrado, sale en sus datos y no aparece en la respuesta de la app', function () {
    casSetup($this);
    $case = casOpen($this, ['via' => 'form', 'by' => null, 'known' => false, 'sender' => ['name' => 'Ana Ruiz', 'email' => 'nuevo@ejemplo.com', 'phone' => null]]);
    casDo($this, fn (CaseDesk $d) => $d->review($case, $this->owner->id));

    expect(DB::table('support_cases')->where('id', $case->id)->value('sender'))->not->toContain('nuevo@')->not->toContain('Ruiz')
        ->and(casNow($this, $case)->sender['name'])->toBe('Ana Ruiz')->and(json_encode(casNow($this, $case)))->not->toContain('nuevo@')
        ->and(casIn($this, fn () => app(ExportContactData::class)->handle($this->ws, $this->contact->refresh()))['support_cases'][0]['form']['email'])->toBe('nuevo@ejemplo.com');
});
