<?php

use App\Domain\Cases\Jobs\SendLostCaseLink;
use App\Domain\Cases\Support\CaseClaim;
use App\Domain\Cases\Support\CaseForm;
use App\Domain\Privacy\Actions\DeleteContactData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFormFixtures.php';

uses(MessagingFixtures::class);

/*
 * «¿Ya tienes un caso? Pide tu enlace» (0.91.0, docs/diseno/casos-pqr-ayuda.md §4): se manda al contacto con que se abrió, nunca a lo que alguien
 * escribe ahora, y la página nunca dice si ese caso existe.
 */

beforeEach(fn () => casSetup($this));

function cfoLost($test, string $number, string $contact, array $more = []): TestResponse
{
    return $test->post(cfoBase($test).'/pqr/mi-caso', $more + ['number' => $number, 'contact' => $contact, 'website' => '', 't' => cfoStamp($test)]);
}

/** Cuántos mensajes salieron desde la última vez que se preguntó. */
function cfoSentNow($test): array
{
    $all = $test->mailer->dispatched;
    $test->mailer->dispatched = [];

    return array_map(fn ($m) => [$m->channel->value, $m->to], $all);
}

it('le llega el enlace al correo con el que lo abrió, escriba su correo o su WhatsApp', function () {
    $case = cfoCase($this, ['sender' => ['name' => 'Luz', 'email' => 'luz@ejemplo.com', 'phone' => null]]);
    cfoSentNow($this);
    $this->get(cfoBase($this).'/pqr/mi-caso')->assertOk()->assertSee('Pide el enlace de tu caso')->assertHeader('X-Robots-Tag', 'noindex, nofollow');

    cfoLost($this, '1001', 'luz@ejemplo.com')->assertRedirect(cfoBase($this).'/pqr/mi-caso?listo=1001');
    expect($this->mailer->dispatched[0]->context['html'])->toContain(cfoPage($this, $case))->and(cfoSentNow($this))->toBe([['email', 'luz@ejemplo.com']]);

    // Con el teléfono de su ficha también, y le llega al mismo correo: nunca a algo que se escriba ahora.
    $this->travelTo(now()->addMinutes(5));
    cfoLost($this, 'Caso #1001', '300 123 4567')->assertRedirect();
    expect(cfoSentNow($this))->toHaveCount(1);
});

it('contesta lo mismo exista o no, y sin buscarlo: ni el texto ni el tiempo lo dicen', function () {
    cfoCase($this);
    cfoSentNow($this);
    Queue::fake();
    $ask = function (string $number, string $contact): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $sent = cfoLost($this, $number, $contact)->assertStatus(303);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $page = $this->get($sent->headers->get('Location'))->assertOk()->getContent();

        return [$queries, preg_replace(['/nonce="[^"]+"/', '/ref%3A%20\w+/', '/1001|9999/'], '', $page)];
    };
    $ask('1001', 'ana@ejemplo.com'); // la primera carga los ajustes de la plataforma
    [$q1, $right] = $ask('1001', 'ana@ejemplo.com');
    [$q2, $wrongPerson] = $ask('1001', 'otra@ejemplo.com');
    [$q3, $noCase] = $ask('9999', 'ana@ejemplo.com');

    expect([$wrongPerson, $noCase])->toBe([$right, $right])->and([$q2, $q3])->toBe([$q1, $q1])->and(implode(' ', $q1))->not->toContain('support_cases');
    Queue::assertPushed(SendLostCaseLink::class, 4);
});

it('solo sale si el número y el contacto son del mismo caso', function () {
    cfoCase($this);
    cfoCase($this, ['what' => 'Otro.', 'contact' => casPerson($this, 'Pablo', '+573002223344', 'pablo@ejemplo.com')]);
    cfoSentNow($this);
    foreach ([['1002', 'ana@ejemplo.com'], ['1001', 'pablo@ejemplo.com'], ['1001', 'nadie@ejemplo.com'], ['5000', 'ana@ejemplo.com'], ['1001', '3002223344']] as [$number, $contact]) {
        cfoLost($this, $number, $contact)->assertStatus(303);
    }
    expect(cfoSentNow($this))->toBe([]);

    // Quien pidió borrar sus datos ya no tiene a dónde.
    casIn($this, fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact->refresh()));
    cfoLost($this, '1001', 'ana@ejemplo.com')->assertStatus(303);
    expect(cfoSentNow($this))->toBe([]);
});

it('nadie le llena el correo a otro: dos toques son uno, y hay un tope por caso y por conexión', function () {
    config(['igr-public.cases.links_per_case_per_day' => 2, 'igr-public.cases.links_per_network_per_day' => 5]);
    cfoCase($this);
    cfoSentNow($this);
    cfoLost($this, '1001', 'ana@ejemplo.com')->assertStatus(303);
    cfoLost($this, '1001', 'ana@ejemplo.com')->assertStatus(303);
    expect(cfoSentNow($this))->toHaveCount(1);
    $this->travelTo(now()->addMinutes(5));
    cfoLost($this, '1001', 'ana@ejemplo.com')->assertStatus(303);
    $this->travelTo(now()->addMinutes(5));
    cfoLost($this, '1001', 'ana@ejemplo.com')->assertStatus(303);
    expect(cfoSentNow($this))->toHaveCount(1);
    $this->travelTo(now()->addMinutes(5));
    cfoLost($this, '1001', 'ana@ejemplo.com')->assertStatus(303);
    cfoLost($this, '1001', 'ana@ejemplo.com')->assertStatus(429)->assertSee('Hoy ya se pidieron muchos enlaces desde tu conexión.')->assertSee('https://wa.me/573000000000', false);
});

it('dice qué falta sin perder lo escrito, y a un robot no le finge que salió', function () {
    cfoCase($this);
    cfoSentNow($this);
    cfoLost($this, 'no sé', 'ana@')->assertStatus(422)->assertSee('Escribe el número de tu caso.')->assertSee('Escribe el correo o el WhatsApp completo')->assertSee('value="ana@"', false);
    foreach ([['website' => 'x'], ['t' => ''], ['t' => cfoStamp($this, 0)]] as $sign) {
        cfoLost($this, '1001', 'ana@ejemplo.com', $sign)->assertStatus(422)->assertSee('value="ana@ejemplo.com"', false);
    }
    expect(cfoSentNow($this))->toBe([]);
});

it('abre aunque el formulario esté apagado, y ofrece pedirlo por WhatsApp solo si hay uno conectado', function () {
    $this->get(cfoBase($this).'/pqr/mi-caso')->assertOk()->assertDontSee('Abrir un caso nuevo');
    $done = $this->get(cfoBase($this).'/pqr/mi-caso?listo=1042')->assertOk()->assertSee('Si los datos son los del caso 1042')->assertSee('Pedirlo por WhatsApp')->getContent();
    expect($done)->toContain(rawurlencode('ref: '.CaseClaim::ask(1042)));
    $this->get(cfoBase($this).'/pqr/mi-caso?listo=<b>1</b>')->assertOk()->assertDontSee('Si los datos son');

    casIn($this, fn () => $this->wa->forceFill(['status' => 'disconnected'])->save());
    CaseForm::save($this->ws, ['on' => true]);
    $this->get(cfoBase($this).'/pqr/mi-caso?listo=1042')->assertOk()->assertDontSee('Pedirlo por WhatsApp')->assertSee('Abrir un caso nuevo');
});
