<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Events\CaseMoved;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseDeadline;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Cases\Support\CaseTexts;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Workspaces\Models\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * El mostrador de los casos (0.91.0): el único que los cambia. El número no se repite, el plazo lo pone la ley y solo se mueve contándoselo
 * al cliente, y cada paso queda en la historia.
 */

beforeEach(fn () => casSetup($this));

it('abre un caso con su número, su plazo de quince días hábiles, su historia y su mensaje', function () {
    $case = casOpen($this);

    // El 11 de enero es festivo: quince días hábiles desde el 5 llegan al 26.
    expect($case->only(['number', 'kind', 'status', 'created_via', 'days', 'known', 'reopened']))->toBe(['number' => 1001, 'kind' => 'claim', 'status' => 'received', 'created_via' => 'team', 'days' => 15, 'known' => true, 'reopened' => 0])
        ->and($case->due_at->setTimezone('America/Bogota')->toDateTimeString())->toBe('2027-01-26 23:59:59')
        ->and($case->owner_id)->toBe($this->owner->id, 'sin nadie elegido, de quien lo abre')
        ->and($case->steps)->toBeNull()->and($case->news_at)->toBeNull()
        ->and(casHistory($case))->toBe(['opened'])
        ->and(casTexts($this))->toHaveCount(1)
        ->and(casTexts($this)[0])->toBe('Abrimos tu caso 1001 el 4 de enero a las 8:00 a. m. Te respondemos a más tardar el 26 de enero. Aquí ves en qué va: '.casIn($this, fn () => CaseLink::url($this->ws, $case)));
    // Lo que contó va cifrado.
    expect((string) DB::table('support_cases')->value('what'))->not->toContain('tapa');
    expect(casEvents($this, 'case.opened'))->toBe([['case_id' => $case->publicId(), 'due_at' => '2027-01-27 04:59:59', 'kind' => 'claim', 'number' => 1001, 'via' => 'team']]);
});

it('dos toques abren uno solo, y el que sigue lleva el número que sigue', function () {
    $first = casOpen($this, ['key' => 'toque-1']);
    $again = casOpen($this, ['key' => 'toque-1', 'what' => 'Otra cosa']);
    $next = casOpen($this, ['key' => 'toque-2']);

    expect($again->id)->toBe($first->id)->and($next->number)->toBe(1002)
        ->and(SupportCase::withoutWorkspaceScope()->count())->toBe(2)->and(casTexts($this))->toHaveCount(2);
});

it('si otro se adelanta con el número, toma el siguiente en vez de fallar', function () {
    $raced = false;
    SupportCase::creating(function (SupportCase $c) use (&$raced): void {
        if (! $raced) {
            $raced = true;
            $row = $c->getAttributes();
            DB::table('support_cases')->insert(['id' => strtoupper((string) Str::ulid()), 'client_id' => null] + $row);
        }
    });

    $case = casOpen($this);
    expect($case->number)->toBe(1001)->and(SupportCase::withoutWorkspaceScope()->count())->toBe(1);
});

it('no abre uno vacío, de un tipo apagado, de una fecha imposible ni con el chat de otra persona', function () {
    $luz = casPerson($this, 'Luz', '+573009998877');
    casSettings($this, ['kinds' => ['suggestion' => ['on' => false]]]);

    expect(casRefused(fn () => casOpen($this, ['what' => '   '])))->toBe('empty')
        ->and(casRefused(fn () => casOpen($this, ['kind' => 'suggestion'])))->toBe('kind')
        ->and(casRefused(fn () => casOpen($this, ['kind' => 'otra'])))->toBe('kind')
        ->and(casRefused(fn () => casOpen($this, ['receivedAt' => now()->addDay()])))->toBe('received')
        ->and(casRefused(fn () => casOpen($this, ['receivedAt' => now()->subMonths(13)])))->toBe('received')
        ->and(casRefused(fn () => casOpen($this, ['chat' => casChat($this, $luz)])))->toBe('chat')
        ->and(SupportCase::withoutWorkspaceScope()->count())->toBe(0);
});

it('lo que dijo ayer por teléfono cuenta el plazo desde ayer', function () {
    $this->travelTo(now()->addDay()); // martes 5
    $case = casOpen($this, ['receivedAt' => now()->subDay()]);

    expect(CaseDeadline::local($this->ws, $case->due_at)->toDateString())->toBe('2027-01-26')->and(casTexts($this)[0])->toContain('el 4 de enero a las 8:00 a. m. Te');
    $this->travelTo('2027-01-05 18:15:00');
    expect(casIn($this, fn () => CaseTexts::moment($this->ws, now())))->toBe('5 de enero a la 1:15 p. m.')->and(casIn($this, fn () => CaseTexts::day($this->ws, now()->addYear())))->toBe('5 de enero de 2028');
});

it('le toca a quien digan los ajustes; si ya no atiende, a quien lo abre o a quien tiene el chat', function () {
    $ana = casAgent($this);
    $team = casIn($this, fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Garantías', 'member_ids' => [$ana->id]]));
    $chat = casChat($this, more: ['assignee_id' => $ana->id]);

    // El formulario no lo abre nadie del equipo: es de quien tiene ese chat, si lo hay.
    expect(casOpen($this, ['via' => 'agent', 'by' => null, 'chat' => $chat])->owner_id)->toBe($ana->id)
        ->and(casOpen($this, ['via' => 'form', 'by' => null])->owner_id)->toBeNull();

    casSettings($this, ['owner' => $ana->id, 'team' => $team->id]);
    expect(casOpen($this)->only(['owner_id', 'team_id']))->toBe(['owner_id' => $ana->id, 'team_id' => $team->id])
        ->and(casOpen($this, ['ownerId' => $this->owner->id])->only(['owner_id', 'team_id']))->toBe(['owner_id' => $this->owner->id, 'team_id' => null]);

    // Ana se fue del negocio.
    $this->ws->users()->detach($ana->id);
    casSettings($this, ['team' => null]);
    expect(casOpen($this)->owner_id)->toBe($this->owner->id)
        ->and(casRefused(fn () => casOpen($this, ['ownerId' => $ana->id])))->toBe('owner');
});

it('se corrige de qué es, y con el tipo llegan sus pasos si no se había hecho ninguno', function () {
    $case = casOpen($this);
    $case = casDo($this, fn (CaseDesk $d) => $d->edit($case, ['kind' => 'warranty', 'subject' => 'Tapa rota', 'reference' => 'F-22'], $this->owner->id));

    expect($case->only(['kind', 'subject', 'reference']))->toBe(['kind' => 'warranty', 'subject' => 'Tapa rota', 'reference' => 'F-22'])
        ->and(array_column($case->steps, 'label'))->toBe(['Recibimos el producto', 'Lo revisamos', 'Lo arreglamos o lo cambiamos', 'Listo para entregar'])
        ->and($case->due_at->eq(casNow($this, $case)->due_at))->toBeTrue()
        ->and(casHistory($case))->toBe(['opened', 'edited'])->and(casTexts($this))->toHaveCount(1, 'no se le escribe por corregir el tipo');

    // Con un paso hecho, los pasos ya no cambian.
    casDo($this, fn (CaseDesk $d) => $d->step($case, 's1', true, false, $this->owner->id));
    $case = casDo($this, fn (CaseDesk $d) => $d->edit($case, ['kind' => 'return'], $this->owner->id));
    expect(count($case->steps))->toBe(4);
    // Lo mismo de antes no deja nada en la historia.
    casDo($this, fn (CaseDesk $d) => $d->edit($case, ['kind' => 'return', 'subject' => ' Tapa rota '], $this->owner->id));
    expect(array_count_values(casHistory($case))['edited'])->toBe(2);
    expect(array_column(casEvents($this, 'case.updated'), 'change'))->toEqualCanonicalizing(['edited', 'reviewing', 'step', 'edited']);
});

it('lo que la persona escribió en el formulario no se cambia', function () {
    $case = casOpen($this, ['via' => 'form', 'by' => null, 'known' => false]);

    expect($case->news_at)->not->toBeNull('nadie del equipo lo ha visto')
        ->and(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->edit($case, ['what' => 'No pasó nada'], $this->owner->id))))->toBe('theirs')
        ->and(casDo($this, fn (CaseDesk $d) => $d->edit($case, ['subject' => 'Tapa rota'], $this->owner->id))->subject)->toBe('Tapa rota');
    // Del que abrió el equipo, sí.
    expect(casDo($this, fn (CaseDesk $d) => $d->edit(casOpen($this), ['what' => 'Llegó rota la tapa'], $this->owner->id))->what)->toBe('Llegó rota la tapa');
});

it('se asigna a quien atiende y a nadie más', function () {
    $ana = casAgent($this);
    $case = casOpen($this);
    $assign = fn (?string $to) => casDo($this, fn (CaseDesk $d) => $d->assign($case, $to, null, $this->owner->id));

    expect($assign($ana->id)->owner_id)->toBe($ana->id)->and($assign($ana->id)->owner_id)->toBe($ana->id)
        ->and(casHistory($case))->toBe(['opened', 'assigned'], 'repetirlo no deja nada')
        ->and(casLast($case, 'assigned')->data)->toEqual(['owner' => $ana->id, 'team' => null, 'from_owner' => $this->owner->id, 'from_team' => null])
        ->and($assign(null)->owner_id)->toBeNull()
        ->and(casRefused(fn () => $assign('01JNADIE000000000000000000')))->toBe('owner');
});

it('esperar no detiene el plazo, y cuando la persona contesta vuelve a revisión', function () {
    $case = casOpen($this);
    $due = $case->due_at->toIso8601String();
    $case = casDo($this, fn (CaseDesk $d) => $d->wait($case, 'customer', null, $this->owner->id));

    expect($case->only(['status', 'waiting_on']))->toBe(['status' => 'waiting', 'waiting_on' => 'customer'])->and($case->due_at->toIso8601String())->toBe($due);

    $case = casDo($this, fn (CaseDesk $d) => $d->add($case, 'customer', 'Aquí va la foto que me pidieron.'));
    expect($case->only(['status', 'waiting_on']))->toBe(['status' => 'reviewing', 'waiting_on' => null])->and($case->news_at)->not->toBeNull()
        ->and(casDo($this, fn (CaseDesk $d) => $d->seen($case, $this->owner->id))->news_at)->toBeNull();

    // Si se espera a la transportadora, lo que agregue la persona no lo saca de la espera.
    $case = casDo($this, fn (CaseDesk $d) => $d->wait($case, 'other', '2027-01-08', $this->owner->id));
    expect(casDo($this, fn (CaseDesk $d) => $d->add($case, 'agent', 'Pregunta cuánto falta.'))->status)->toBe('waiting')
        ->and(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->wait($case, 'other', '2027-01-04'))))->toBe('check', 'hoy no: de mañana en adelante')
        ->and(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->wait($case, 'other', '2027-02-31'))))->toBe('check');
});

it('una nota no la ve el cliente, tampoco en uno cerrado; lo que se le escribe, sí', function () {
    $case = casOpen($this);
    $case = casDo($this, fn (CaseDesk $d) => $d->note($case, 'Parece un golpe de la transportadora.', [], $this->owner->id));
    expect($case->status)->toBe('reviewing')->and(casLast($case, 'note')->visible)->toBeFalse()->and(casTexts($this))->toHaveCount(1);

    casDo($this, fn (CaseDesk $d) => $d->tell($case, 'Ya pedimos el video de la bodega.', [], $this->owner->id, 'envio-1'));
    casDo($this, fn (CaseDesk $d) => $d->tell($case, 'Ya pedimos el video de la bodega.', [], $this->owner->id, 'envio-1')); // dos toques
    expect(casTexts($this))->toHaveCount(2)->and(casTexts($this)[1])->toContain("Tu caso 1001:\n\nYa pedimos el video de la bodega.\n\nAquí ves en qué va: http")
        ->and(casLast($case, 'told')->visible)->toBeTrue();

    $case = casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Te enviamos otro.', [], true, $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->tell($case, 'Ya salió tu pedido nuevo.', [], $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->note($case, 'Reclamar a la transportadora.', [], $this->owner->id));
    expect(casHistory($case))->toBe(['opened', 'reviewing', 'note', 'told', 'resolved', 'told', 'note'])
        ->and(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->tell($case, ' '))))->toBe('empty');
});

it('los pasos de una devolución se marcan y se desmarcan, y se le cuenta solo si se quiere', function () {
    $case = casOpen($this, ['kind' => 'return']);
    $step = fn (string $key, bool $done, bool $tell = false) => casDo($this, fn (CaseDesk $d) => $d->step($case, $key, $done, $tell, $this->owner->id));

    $after = $step('s1', true, true);
    expect($after->steps[0])->toMatchArray(['key' => 's1', 'label' => 'Recibimos el producto', 'by' => $this->owner->id])->and($after->steps[0]['done_at'])->not->toBeNull()
        ->and($after->status)->toBe('reviewing')->and(casTexts($this)[1])->toContain('Recibimos el producto');
    $step('s1', true, true); // ya estaba
    $after = $step('s1', false, true);
    expect($after->steps[0]['done_at'])->toBeNull()->and(casTexts($this))->toHaveCount(2)
        ->and(casLast($case, 'step')->visible)->toBeFalse('desmarcarlo no lo ve el cliente')
        ->and(casRefused(fn () => $step('s9', true)))->toBe('step');
});

it('darle más tiempo pide un motivo y una fecha después, y se lo cuenta al cliente', function () {
    $case = casOpen($this);
    $extend = fn (string $until, string $why = 'La fábrica responde en febrero.') => casDo($this, fn (CaseDesk $d) => $d->extend(casNow($this, $case), $until, $why, $this->owner->id));

    expect(casRefused(fn () => $extend('2027-02-10', ' ')))->toBe('reason')->and(casRefused(fn () => $extend('2027-01-26')))->toBe('date')->and(casRefused(fn () => $extend('2027-08-01')))->toBe('date');
    DB::table('support_cases')->update(['warned' => 'soon']);
    $after = $extend('2027-02-10');
    expect($after->first_due_at->equalTo($case->due_at))->toBeTrue()->and(CaseDeadline::local($this->ws, $after->due_at)->toDateTimeString())->toBe('2027-02-10 23:59:59')
        ->and($after->warned)->toBeNull('con otra fecha se vuelve a avisar')->and($after->days)->toBe(15)
        ->and(casTexts($this)[1])->toContain('Necesitamos más tiempo para tu caso 1001.')->toContain('La fábrica responde en febrero.')->toContain('a más tardar el 10 de febrero');
    // Otra vez: el plazo del principio sigue siendo el primero.
    expect($extend('2027-02-15')->first_due_at->equalTo($case->due_at))->toBeTrue()->and($extend('2027-02-20')->status)->toBe('reviewing');
});

it('se responde, y si no quedó resuelto se vuelve a abrir con el mismo número y otro plazo', function () {
    $case = casOpen($this);
    expect(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->resolve($case, ''))))->toBe('answer');

    $this->travelTo(now()->addDays(3)); // jueves 7
    $case = casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Te enviamos otro sin costo.', [], true, $this->owner->id));
    expect($case->only(['status', 'answer', 'resolved_by']))->toBe(['status' => 'resolved', 'answer' => 'Te enviamos otro sin costo.', 'resolved_by' => $this->owner->id])->and($case->onTime())->toBeTrue()
        ->and(casTexts($this)[1])->toContain("Ya tenemos la respuesta de tu caso 1001:\n\nTe enviamos otro sin costo.\n\nSi no quedó resuelto, dilo aquí hasta el 14 de enero: http")
        ->and(casEvents($this, 'case.resolved'))->toBe([['business_days' => 3, 'case_id' => $case->publicId(), 'kind' => 'claim', 'number' => 1001, 'on_time' => true, 'reopened' => 0]])
        ->and(casDo($this, fn (CaseDesk $d) => $d->rate($case, 2))->rating)->toBe(2);

    $this->travelTo(now()->addDays(6)); // miércoles 13
    $case = casDo($this, fn (CaseDesk $d) => $d->reopen($case, 'customer', 'Llegó roto otra vez.'));
    expect($case->only(['number', 'status', 'answer', 'rating', 'reopened', 'resolved_by']))->toBe(['number' => 1001, 'status' => 'reviewing', 'answer' => null, 'rating' => null, 'reopened' => 1, 'resolved_by' => null])
        ->and(CaseDeadline::local($this->ws, $case->due_at)->toDateString())->toBe('2027-02-03')->and($case->news_at)->not->toBeNull()
        ->and(casLast($case, 'resolved')->body)->toBe('Te enviamos otro sin costo.', 'la respuesta anterior queda en la historia')
        ->and(casTexts($this)[2])->toContain('Volvimos a abrir tu caso 1001.');
    expect(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->reopen($case, 'customer'))))->toBe('open');
});

it('si lo vuelve a abrir el equipo, al cliente le llega lo que le escribieron; lo que dijo él no se le repite', function () {
    $case = casDo($this, fn (CaseDesk $d) => $d->resolve(casOpen($this), 'Listo.', [], true, $this->owner->id));
    $case = casDo($this, fn (CaseDesk $d) => $d->reopen($case, 'team', 'La correa que te mandamos no era.', [], true, $this->owner->id));
    expect(casTexts($this)[2])->toStartWith("Volvimos a abrir tu caso 1001.\n\nLa correa que te mandamos no era.\n\nTe respondemos a más tardar el 26 de enero. Aquí ves en qué va: http");

    $case = casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Listo.', [], true, $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->reopen($case, 'customer', 'Sigue igual.'));
    expect(casTexts($this)[4])->toStartWith('Volvimos a abrir tu caso 1001. Te respondemos')->not->toContain('Sigue igual');
});

it('pasados siete días de la respuesta no se vuelve a abrir: se abre otro que dice de cuál viene', function () {
    $case = casDo($this, fn (CaseDesk $d) => $d->resolve(casOpen($this), 'Listo.', [], true, $this->owner->id));
    $this->travelTo('2027-01-12 04:59:59'); // el último segundo del lunes 11 en Bogotá
    expect(casDo($this, fn (CaseDesk $d) => $d->reopen($case, 'customer'))->status)->toBe('reviewing');

    $this->travelTo('2027-01-04 15:00:00');
    $other = casDo($this, fn (CaseDesk $d) => $d->resolve(casOpen($this), 'Listo.', [], true, $this->owner->id));
    $this->travelTo('2027-01-12 05:00:01');
    expect(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->reopen($other, 'customer'))))->toBe('late')
        ->and(casOpen($this, ['parentId' => $other->id])->parent_id)->toBe($other->id);
});

it('se anula con un motivo, queda en la auditoría y el número no se usa otra vez', function () {
    $case = casOpen($this);
    expect(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->cancel($case, ''))))->toBe('reason');
    $case = casDo($this, fn (CaseDesk $d) => $d->cancel($case, 'Era el mismo caso 1000.', true, $this->owner->id));

    expect($case->status)->toBe('cancelled')->and($case->onTime())->toBeNull()->and(casTexts($this)[1])->toContain('Era el mismo caso 1000.')
        ->and(casOpen($this)->number)->toBe(1002);
    $log = casIn($this, fn () => AuditLog::query()->where('action', 'support_case.cancelled')->sole());
    expect($log->changes)->toEqual(['number' => 1001, 'kind' => 'claim'])->and($log->user_id)->toBe($this->owner->id);
    foreach (['tell' => ['Hola'], 'resolve' => ['Listo'], 'edit' => [['subject' => 'x']], 'reopen' => ['team'], 'rate' => [5]] as $step => $args) {
        expect(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->{$step}($case, ...$args))))->toBe('cancelled', $step);
    }
    // Uno que ya se respondió no se anula: contaría como si no hubiera pasado.
    $done = casDo($this, fn (CaseDesk $d) => $d->resolve(casOpen($this), 'Listo.', [], false, $this->owner->id));
    expect(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->cancel($done, 'No era'))))->toBe('closed');
});

it('la persona lo califica cuando ya se respondió, y puede cambiarlo', function () {
    $case = casOpen($this);
    $rate = fn (int $n) => casDo($this, fn (CaseDesk $d) => $d->rate($case, $n));
    expect(casRefused(fn () => $rate(4)))->toBe('open')->and(casRefused(fn () => $rate(0)))->toBe('rating')->and(casRefused(fn () => $rate(6)))->toBe('rating');
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Listo.', [], false, $this->owner->id));
    $rate(2);
    $rate(2);
    expect($rate(5)->rating)->toBe(5)->and(array_count_values(casHistory($case))['rated'])->toBe(2)
        ->and(array_column(casEvents($this, 'case.updated'), 'rating'))->toEqualCanonicalizing([2, 5])
        ->and(casTexts($this))->toHaveCount(1, 'ya se lo dijeron en persona: no se le escribe');
});

it('la app se entera de cada paso, y un oyente que falla no deshace nada', function () {
    $moves = casMoves(function () {
        $case = casOpen($this);
        casDo($this, fn (CaseDesk $d) => $d->review($case, $this->owner->id));
        casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Listo.', [], true, $this->owner->id));
    });
    expect($moves)->toBe(['opened', 'reviewing', 'resolved']);

    Event::listen(CaseMoved::class, fn () => throw new RuntimeException('falló un aviso'));
    expect(casOpen($this)->number)->toBe(1002);
});

it('uno de quien pidió borrar sus datos ya no se toca', function () {
    $case = casOpen($this);
    DB::table('support_cases')->update(['contact_id' => null]);

    expect(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->note($case, 'Hola'))))->toBe('erased');
});
