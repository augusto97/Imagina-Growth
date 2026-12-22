<?php

use App\Analytics\Ch;
use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

require_once __DIR__.'/BookingRulesFixtures.php';

/*
 * Quién puede agendar un servicio y si lo paga (0.79.0, docs/diseno/acciones-chat-citas-pago.md §6.1): lo decide solo
 * `BookingRules`, y ante un fallo nada queda abierto ni gratis.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
    $this->carlos = bookingContact($this->ws, ['first_name' => 'Carlos', 'last_name' => 'Pérez', 'tags' => ['Plan de Soporte']]);
    $this->ana = bookingContact($this->ws, ['email' => 'ana2@example.com', 'phone' => '+573009999999', 'tags' => ['mayorista']]);
    $this->decide = fn (BookingService $s, ?Contact $c, string $identity = 'chat', ?string $place = null, ?Workspace $ws = null): BookingDecision => bookingIn($ws ?? $this->ws,
        fn () => app(BookingRules::class)->decide($ws ?? $this->ws, $s, $c, $identity, $place));
});

/** Visitó la tienda: un grupo que necesita ClickHouse. */
function rulesEventDefinition(): array
{
    return ['op' => 'and', 'conditions' => [['type' => 'event', 'event' => 'page.viewed', 'filters' => [], 'operator' => 'ever']]];
}

it('un servicio de antes, sin reglas, lo agenda cualquiera y sin pago, sepamos o no quién es', function () {
    $service = bookingService($this->ws);
    $service = bookingIn($this->ws, fn () => BookingService::query()->findOrFail($service->id));

    foreach ([[null, 'typed', 'page'], [$this->carlos, 'typed', 'page'], [$this->carlos, 'chat', 'chat'], [$this->ana, 'link', 'link'], [$this->ana, 'team', 'panel'], [null, 'team', null]] as [$who, $identity, $place]) {
        $d = ($this->decide)($service, $who, $identity, $place);
        expect([$d->allowed, $d->reason, $d->payment, $d->amount])->toBe([true, null, 'none', null]);
    }
});

it('solo para quien tiene la etiqueta, sin fijarse en mayúsculas, tildes ni espacios', function () {
    $service = bookingService($this->ws, ['access' => 'restricted', 'access_rule' => ['tags' => [' plan de SOPÓRTE '], 'segments' => []]]);

    $yes = ($this->decide)($service, $this->carlos);
    $no = ($this->decide)($service, $this->ana);
    expect([$yes->allowed, trim((string) $yes->because)])->toBe([true, 'plan de SOPÓRTE'])
        ->and([$no->allowed, $no->reason])->toBe([false, 'restricted'])
        ->and(($this->decide)($service, null)->reason)->toBe('restricted');
});

it('lo que alguien escribe en la página no prueba quién es: ni abre el servicio ni deja de pagar', function () {
    rulesAccount($this->ws);
    $plan = bookingService($this->ws, ['access' => 'restricted', 'access_rule' => ['tags' => ['plan de soporte']]]);
    $paid = bookingService($this->ws, ['slug' => 'horas', 'payment_mode' => 'before', 'free_rule' => ['tags' => ['plan de soporte']]]);

    expect(($this->decide)($plan, $this->carlos, 'typed')->reason)->toBe('restricted')
        ->and(($this->decide)($paid, $this->carlos, 'typed')->payment)->toBe('before')
        ->and(($this->decide)($paid, $this->carlos, 'link')->payment)->toBe('free');
});

it('con un grupo manual o uno dinámico evaluado en vivo', function () {
    $manual = rulesSegment($this->ws);
    rulesMember($manual, $this->carlos);
    // Las pertenencias guardadas de un grupo dinámico pueden estar viejas: Ana ya no tiene la etiqueta y Carlos sí.
    $live = rulesSegment($this->ws, ['name' => 'Soporte', 'kind' => 'dynamic', 'definition' => ['op' => 'and', 'conditions' => [
        ['type' => 'attribute', 'field' => 'tags', 'operator' => 'contains_any', 'value' => ['Plan de Soporte']]]]]);
    rulesMember($live, $this->ana);

    foreach ([$manual, $live] as $i => $segment) {
        $service = bookingService($this->ws, ['slug' => 's'.$i, 'access' => 'restricted', 'access_rule' => ['tags' => [], 'segments' => [$segment->publicId()]]]);
        expect(($this->decide)($service, $this->carlos)->because)->toBe($segment->name)
            ->and(($this->decide)($service, $this->ana)->allowed)->toBeFalse();
    }
});

it('mira el perfil que quedó cuando dos perfiles se unieron', function () {
    $service = bookingService($this->ws, ['access' => 'restricted', 'access_rule' => ['tags' => ['plan de soporte']], 'max_per_contact' => 1]);
    $old = bookingContact($this->ws, ['email' => 'viejo@example.com', 'phone' => null]);
    $old->forceFill(['merged_into_id' => $this->carlos->id])->saveQuietly();

    expect(($this->decide)($service, $old)->allowed)->toBeTrue();
    rulesAppointment($this->ws, $service, $this->carlos, '2026-12-12 10:00');
    expect(($this->decide)($service, $old)->reason)->toBe('max_reached');
});

it('con ClickHouse caído vale la última pertenencia guardada; sin ella no hay acceso ni gratuidad', function () {
    rulesAccount($this->ws);
    $segment = rulesSegment($this->ws, ['kind' => 'dynamic', 'definition' => rulesEventDefinition()]);
    rulesMember($segment, $this->carlos);
    $rule = ['segments' => [$segment->publicId()]];
    $plan = bookingService($this->ws, ['access' => 'restricted', 'access_rule' => $rule]);
    $paid = bookingService($this->ws, ['slug' => 'horas', 'payment_mode' => 'before', 'free_rule' => $rule]);
    config(['igr.clickhouse.url' => 'http://127.0.0.1:1']);
    app()->forgetInstance(Ch::class);

    expect(($this->decide)($plan, $this->carlos)->allowed)->toBeTrue()
        ->and(($this->decide)($plan, $this->ana)->reason)->toBe('restricted')
        ->and(($this->decide)($paid, $this->carlos)->payment)->toBe('free')
        ->and(($this->decide)($paid, $this->ana)->payment)->toBe('before');
});

it('un grupo borrado no lo cumple nadie: el servicio no queda abierto y se avisa', function () {
    $segment = rulesSegment($this->ws);
    rulesMember($segment, $this->carlos);
    $service = bookingService($this->ws, ['access' => 'restricted', 'access_rule' => ['segments' => [$segment->publicId()]]]);
    $issue = fn () => bookingIn($this->ws, fn () => app(BookingRules::class)->issue($this->ws, $service->refresh()));
    expect(($this->decide)($service, $this->carlos)->allowed)->toBeTrue()->and($issue())->toBeNull();

    bookingIn($this->ws, fn () => $segment->delete());
    expect(($this->decide)($service, $this->carlos)->reason)->toBe('restricted')->and($issue())->toBe('missing_rule');

    // Sin nada elegido tampoco entra nadie.
    bookingIn($this->ws, fn () => $service->update(['access_rule' => null]));
    expect(($this->decide)($service, $this->carlos)->reason)->toBe('restricted')->and($issue())->toBe('missing_rule');
});

it('respeta dónde se ofrece cada servicio', function (array $attrs, array $places) {
    $service = bookingService($this->ws, $attrs);
    foreach (['page' => 'typed', 'chat' => 'chat', 'link' => 'link', 'panel' => 'team'] as $place => $identity) {
        $d = ($this->decide)($service, $this->carlos, $identity, $place);
        expect($d->allowed)->toBe(in_array($place, $places, true), $place)
            ->and($d->allowed ? null : $d->reason)->toBe($d->allowed ? null : 'place', $place);
    }
})->with([
    'solo en la página' => [['on_chat' => false], ['page', 'link', 'panel']],
    'solo por el chat' => [['on_page' => false], ['chat', 'panel']],
    'solo el equipo' => [['on_page' => false, 'on_chat' => false], ['panel']],
    'solo algunas personas' => [['access' => 'restricted', 'access_rule' => ['tags' => ['plan de soporte']]], ['chat', 'link', 'panel']],
    'solo algunas personas, sin el chat' => [['access' => 'restricted', 'access_rule' => ['tags' => ['plan de soporte']], 'on_chat' => false], ['link', 'panel']],
]);

it('cuenta el máximo por persona: citas activas, cumplidas y no asistidas; una cancelada no', function () {
    $service = bookingService($this->ws, ['max_per_contact' => 1]);
    $other = bookingService($this->ws, ['slug' => 'otro']);
    rulesAppointment($this->ws, $other, $this->carlos, '2026-12-01 10:00', 'completed');
    $first = rulesAppointment($this->ws, $service, $this->carlos, '2026-09-01 10:00', 'cancelled');
    expect(($this->decide)($service, $this->carlos)->allowed)->toBeTrue();

    foreach (['completed', 'no_show', 'booked', 'confirmed'] as $status) {
        bookingIn($this->ws, fn () => $first->forceFill(['status' => $status])->save());
        expect(($this->decide)($service, $this->carlos)->reason)->toBe('max_reached', $status)
            ->and(($this->decide)($service, $this->ana)->allowed)->toBeTrue();
    }
    expect(bookingIn($this->ws, fn () => app(BookingRules::class)->lastUse($service, $this->carlos))?->toDateString())->toBe('2026-09-01');
});

it('con un máximo cada 30 días, la de hace más de 30 ya no cuenta', function () {
    $service = bookingService($this->ws, ['max_per_contact' => 1, 'max_per_contact_days' => 30]);
    $visit = rulesAppointment($this->ws, $service, $this->carlos, '2026-11-01 10:00', 'completed');
    expect(($this->decide)($service, $this->carlos)->allowed)->toBeTrue();

    bookingIn($this->ws, fn () => $visit->forceFill(['starts_at' => now()->subDays(29)])->save());
    expect(($this->decide)($service, $this->carlos)->reason)->toBe('max_reached');
    // Una por venir también cuenta, aunque sea para dentro de dos meses.
    bookingIn($this->ws, fn () => $visit->forceFill(['starts_at' => now()->addDays(60)])->save());
    expect(($this->decide)($service, $this->carlos)->reason)->toBe('max_reached');
});

it('una hora apartada sin pagar no gasta el cupo (se puede cambiar); una pagada sin hora sí', function () {
    $service = bookingService($this->ws, ['max_per_contact' => 1]);
    $hold = bookingHold($this->ws, $this->carlos, $service);
    expect(($this->decide)($service, $this->carlos)->allowed)->toBeTrue();

    bookingIn($this->ws, fn () => $hold->forceFill(['status' => 'unplaced'])->save());
    expect(($this->decide)($service, $this->carlos)->reason)->toBe('max_reached');
});

it('se paga antes, con el valor y la moneda del negocio, y no para quien está en la lista de gratis', function () {
    rulesAccount($this->ws);
    $service = bookingService($this->ws, ['payment_mode' => 'before', 'hold_minutes' => 60, 'free_rule' => ['tags' => ['plan de soporte']]]);
    $pays = ($this->decide)($service, $this->ana);
    $free = ($this->decide)($service, $this->carlos);

    expect([$pays->allowed, $pays->payment, $pays->amount, $pays->currency, $pays->holdMinutes])->toBe([true, 'before', '80000.00', 'COP', 60])
        ->and([$free->allowed, $free->payment, $free->amount, $free->because])->toBe([true, 'free', null, 'plan de soporte']);
});

it('si no se puede cobrar no se agenda: nunca pasa a gratis', function (Closure $break) {
    $account = rulesAccount($this->ws);
    $service = bookingService($this->ws, ['payment_mode' => 'before', 'free_rule' => ['tags' => ['plan de soporte']]]);
    expect(($this->decide)($service, $this->ana)->allowed)->toBeTrue();
    bookingIn($this->ws, fn () => $break($this, $service, $account));

    $d = ($this->decide)($service->refresh(), $this->ana);
    expect([$d->allowed, $d->reason, $d->payment])->toBe([false, 'payment_off', 'before'])
        ->and(bookingIn($this->ws, fn () => app(BookingRules::class)->issue($this->ws->refresh(), $service)))->toBe('payment_off');
    // A quien no se le cobra no lo frena la cuenta: no hay nada que cobrarle.
    expect(($this->decide)($service, $this->carlos)->payment)->toBe('free');
})->with([
    'cuenta desconectada' => [fn ($t, $s, $a) => $a->forceFill(['status' => 'disconnected'])->save()],
    'sin precio' => [fn ($t, $s, $a) => $s->update(['price' => null])],
    'precio en cero' => [fn ($t, $s, $a) => $s->update(['price' => 0])],
    'otra moneda' => [fn ($t, $s, $a) => $t->ws->forceFill(['currency' => 'USD'])->save()],
    'la cuenta elegida ya no está' => [fn ($t, $s, $a) => $s->update(['payment_account_id' => strtoupper((string) Str::ulid())])],
]);

it('aunque no pueda agendar dice lo que pagaría, para «Agendar de todas formas»', function () {
    rulesAccount($this->ws);
    $service = bookingService($this->ws, ['access' => 'restricted', 'access_rule' => ['tags' => ['plan de soporte']], 'payment_mode' => 'before']);
    $d = ($this->decide)($service, $this->ana, 'team', 'panel');

    expect([$d->reason, $d->payment, $d->amount])->toBe(['restricted', 'before', '80000.00']);
});

it('un servicio apagado o sin la agenda en el plan no se ofrece', function () {
    $off = bookingService($this->ws, ['active' => false]);
    expect(($this->decide)($off, $this->carlos, 'team', 'panel')->reason)->toBe('inactive');

    $on = bookingService($this->ws, ['slug' => 'activo']);
    $rows = bookingIn($this->ws, fn () => app(BookingRules::class)->offered($this->ws, $this->carlos, 'chat', 'chat'));
    expect(array_map(fn ($r) => [$r['service']->slug, $r['decision']->allowed], $rows))->toBe([['activo', true]]);

    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function allows(Workspace $workspace, string $module): bool
        {
            return $module !== 'bookings';
        }

        public function limit(Workspace $workspace, string $key): ?int
        {
            return null;
        }

        public function planFor(Workspace $workspace): ?string
        {
            return 'basico';
        }
    });
    expect(($this->decide)($on, $this->carlos)->reason)->toBe('plan');
});

it('las reglas de un negocio no miran personas ni grupos de otro', function () {
    $otherWs = $this->workspaceFor($this->userWith2fa());
    $stranger = bookingContact($otherWs, ['tags' => ['plan de soporte']]);
    $foreign = rulesSegment($otherWs);
    rulesMember($foreign, $stranger);
    $service = bookingService($this->ws, ['access' => 'restricted', 'access_rule' => ['tags' => ['plan de soporte'], 'segments' => [$foreign->publicId()]]]);

    expect(($this->decide)($service, $stranger)->reason)->toBe('restricted')
        ->and(bookingIn($this->ws, fn () => app(BookingRules::class)->issue($this->ws, $service)))->toBe('missing_rule');
});
