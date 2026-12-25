<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Health\FlowHealthText;
use App\Domain\Flows\Health\TriggerKind;
use App\Domain\Flows\Models\Flow;
use App\Domain\Segments\Models\Segment;
use App\Domain\Sites\Models\WebInstall;
use App\Ingest\Pipeline\PiiSanitizer;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\HealthFixtures;

/*
 * Por qué dejó de entrar gente (0.89.0, docs/diseno/se-mantiene-solo.md §3.2): la causa se comprueba con lo que llegó de verdad, dice qué
 * revisar y lleva al lugar donde se arregla. Hoy es jueves 26 de noviembre y nadie entra desde el viernes 20.
 */

uses(HealthFixtures::class);

beforeEach(function () {
    $this->healthWorld();
    /** La deja quieta desde el 20 y la revisa; devuelve lo que dice la lista. */
    $this->quiet = function (Flow $flow, bool $moving = true): array {
        $this->entered($flow, $this->daily($this->bogota('2026-11-20 11:00')));
        if ($moving) {
            $this->arrivedEvents('order.paid', [['at' => $this->bogota('2026-11-26 08:00'), 'contact' => $this->contact->id]]);
        }
        $this->review();

        return $this->healthOf($flow);
    };
    $this->carts = fn (int $n, array $props = [], array $row = []) => $this->arrivedEvents('cart.abandoned', array_map(fn (int $i): array => $row + [
        'at' => $this->bogota('2026-11-21 09:00')->addHours($i), 'contact' => $this->contact->id, 'props' => $props + ['subtotal' => '120000.00', 'items_count' => 1],
    ], range(1, $n)));
});

it('dice qué le pasa a la web y lleva a ella', function (array $site, string $message, ?string $hint, string $label) {
    $flow = $this->liveFlow();
    if (isset($site['silent'])) {
        $this->siteSilentSince($this->bogota($site['silent']));
    }
    $this->site->forceFill(array_diff_key($site, ['silent' => 1]))->save();
    $health = ($this->quiet)($flow);
    expect($health)->toMatchArray(['state' => 'stopped', 'cause' => 'site', 'message' => $message, 'hint' => $hint, 'can_accept' => false])
        ->and($health['action'])->toBe(['label' => $label, 'path' => 'sitios/'.$this->site->publicId()]);
})->with([
    'no manda datos' => [['silent' => '2026-11-24 12:00'], 'Tu web tienda.co no manda datos desde el martes.', 'Revisa que la web abra y que el plugin Imagina Growth siga activo.', 'Revisar tu web'],
    'desconectada' => [['status' => 'disconnected'], 'Tu web tienda.co está desconectada.', null, 'Reconectar'],
    'a medio conectar' => [['status' => 'pending'], 'Tu web tienda.co quedó a medio conectar.', null, 'Terminar de conectarla'],
]);

it('una web con la línea de código dice lo suyo: nada de plugins', function (array $site, array $line, string $message, ?string $hint, string $label) {
    $flow = $this->liveFlow();
    $this->site->forceFill($site + ['platform' => 'shopify', 'install' => 'script', 'secret' => null, 'plugin_version' => null, 'status' => 'connected'])->save();
    if ($line !== []) {
        app(CurrentWorkspace::class)->run($this->site->workspace, fn () => WebInstall::for($this->site)->forceFill($line)->save());
    }
    $health = ($this->quiet)($flow);
    expect($health)->toMatchArray(['state' => 'stopped', 'cause' => 'site', 'message' => $message, 'hint' => $hint])
        ->and($health['action'])->toBe(['label' => $label, 'path' => 'sitios/'.$this->site->publicId()]);
})->with([
    'sin pegar' => [['status' => 'pending'], [], 'En tu web tienda.co falta pegar el código.', null, 'Ver los pasos'],
    'desconectada aquí' => [['status' => 'disconnected'], [], 'Tu web tienda.co está desconectada.', null, 'Reconectar'],
    'ya no está' => [[], ['missing_since' => '2026-11-24 15:00:00', 'misses' => 2], 'Tu web tienda.co ya no tiene el código.', 'Sin él no llega nada de ahí.', 'Ver los pasos'],
    'su web no la deja cargar' => [[], ['last_check' => ['result' => 'csp', 'allow' => []], 'checked_at' => '2026-11-26 10:00:00'], 'Tu web tienda.co no deja cargar nuestro código.', null, 'Ver qué permitir'],
]);

it('sin ninguna web, lo dice', function () {
    $flow = $this->liveFlow();
    $this->site->forceFill(['removed_at' => now(), 'status' => 'disconnected'])->save();
    expect(($this->quiet)($flow))->toMatchArray(['cause' => 'site', 'message' => 'Empieza con lo que pasa en tu web, y ya no hay ninguna conectada.', 'action' => ['label' => 'Conectar tu web', 'path' => 'sitios']]);
});

it('no culpa a la web si lo que la inicia sí está llegando hoy', function () {
    $flow = $this->liveFlow(more: ['trigger' => ['type' => 'event', 'event' => 'cart.abandoned', 'filters' => [['prop' => 'subtotal', 'operator' => 'gte', 'value' => 500000]]]]);
    $this->site->forceFill(['status' => 'disconnected'])->save();
    $this->arrivedEvents('cart.abandoned', [['at' => $this->bogota('2026-11-26 08:00'), 'contact' => $this->contact->id, 'props' => ['subtotal' => '90000']]]);
    expect(($this->quiet)($flow)['cause'])->toBe('conditions');
});

it('no llega lo que la inicia: dice desde cuándo, qué revisar y dónde', function (string $event, string $message, string $path) {
    $flow = $this->liveFlow($event, 'Esta');
    $health = ($this->quiet)($flow);
    expect($health['cause'])->toBe('no_events')->and($health['message'])->toBe($message)->and($health['hint'])->not->toBeNull()
        ->and($health['action']['path'])->toBe(str_replace('{sitio}', $this->site->publicId(), $path))->and($health['can_accept'])->toBeTrue();
})->with([
    'carritos' => ['cart.abandoned', 'No ha llegado ningún carrito abandonado desde el viernes.', 'sitios/{sitio}'],
    'solicitudes' => ['lead.created', 'No ha llegado ninguna solicitud nueva desde el viernes.', 'leads'],
    'mensajes' => ['whatsapp.inbound', 'No ha llegado ningún mensaje de WhatsApp de un cliente desde el viernes.', 'conexiones'],
]);

it('hay carritos, pero nadie dejó cómo escribirle', function () {
    $flow = $this->liveFlow();
    foreach (range(1, 3) as $i) {
        DB::table('carts')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'token' => 'c_'.$i, 'status' => 'active', 'items_count' => 2, 'contact_id' => null,
            'currency' => 'COP', 'last_activity_at' => $this->bogota('2026-11-22 10:00')->utc(), 'created_at' => now(), 'updated_at' => now()]);
    }
    expect(($this->quiet)($flow))->toMatchArray(['message' => 'Hay 3 carritos sin terminar desde el viernes, pero nadie dejó su correo ni su WhatsApp.', 'action' => ['label' => 'Crear un formulario', 'path' => 'en-el-sitio']]);
});

it('llegan, pero no se sabe de quién son, o llegan tarde', function () {
    $anonymous = $this->liveFlow('form.submitted', 'Formulario');
    $this->arrivedEvents('form.submitted', [['at' => $this->bogota('2026-11-22 10:00')], ['at' => $this->bogota('2026-11-23 10:00')]]);
    expect(($this->quiet)($anonymous))->toMatchArray(['cause' => 'no_contact', 'message' => 'Llegaron 2 formularios desde el viernes, pero nadie dejó su correo ni su WhatsApp.']);

    $late = $this->liveFlow('order.completed', 'Entregado');
    $this->entered($late, $this->daily($this->bogota('2026-11-14 11:00')));
    $this->arrivedEvents('order.completed', [['at' => $this->bogota('2026-11-16 10:00'), 'received' => $this->bogota('2026-11-21 10:00'), 'contact' => $this->contact->id]]);
    $this->review();
    expect($this->healthOf($late))->toMatchArray(['cause' => 'late', 'message' => 'Llegó un pedido completado con más de tres días de atraso y no empezó nada: ya no venía al caso.']);
});

it('llegan y ninguno cumple las condiciones: cuántos y cuál falla', function () {
    $filters = [['prop' => 'items_count', 'operator' => 'gte', 'value' => 1], ['prop' => 'subtotal', 'operator' => 'gte', 'value' => 500000]];
    $flow = $this->liveFlow(['type' => 'event', 'event' => 'cart.abandoned', 'filters' => $filters]);
    ($this->carts)(34);
    $health = ($this->quiet)($flow);
    expect($health)->toMatchArray(['cause' => 'conditions', 'message' => 'Llegaron 34 carritos abandonados desde el viernes y ninguno cumple tus condiciones.', 'failing' => [1],
        'action' => ['label' => 'Ver las condiciones', 'path' => 'flujos/'.$flow->publicId().'?paso=trigger']]);
});

it('si llegaron más de los que se revisan, lo dice', function () {
    $flow = $this->liveFlow(['type' => 'event', 'event' => 'cart.abandoned', 'filters' => [['prop' => 'subtotal', 'operator' => 'gte', 'value' => 500000]]]);
    $this->arrivedEvents('cart.abandoned', array_map(fn (int $i): array => ['at' => $this->bogota('2026-11-21 09:00')->addMinutes($i), 'contact' => $this->contact->id, 'props' => ['subtotal' => '1000']], range(1, 340)));
    expect(($this->quiet)($flow)['message'])->toBe('De los últimos 300 carritos abandonados, ninguno cumple tus condiciones.');
});

it('una respuesta que no queda guardada no se puede volver a comprobar: no dice que nadie cumple', function () {
    $flow = $this->liveFlow(['type' => 'event', 'event' => 'form.submitted', 'filters' => [['prop' => 'form_name', 'operator' => 'eq', 'value' => 'Eventos'], ['prop' => 'fields.event_date', 'operator' => 'exists']]], 'Eventos');
    $this->arrivedEvents('form.submitted', [['at' => $this->bogota('2026-11-22 10:00'), 'contact' => $this->contact->id, 'props' => ['form_name' => 'Eventos', 'fields' => ['city' => 'Cali']]]]);
    expect(($this->quiet)($flow))->toMatchArray(['cause' => 'unchecked', 'failing' => [1],
        'message' => 'Llegó un formulario desde el viernes. Una de tus condiciones usa una respuesta que no queda guardada: no sabemos si la cumple.']);
});

it('cumplen, pero ya la recibieron', function (array $policy, string $message) {
    $flow = $this->liveFlow(more: ['reentry_policy' => $policy]);
    $this->entered($flow, [$this->bogota('2026-11-10 08:00')]);
    DB::table('flow_runs')->where('flow_id', $flow->id)->update(['contact_id' => $this->contact->id]);
    ($this->carts)(3);
    expect(($this->quiet)($flow))->toMatchArray(['cause' => 'reentry', 'message' => $message, 'action' => ['label' => 'Cambiar cada cuánto entra', 'path' => 'flujos/'.$flow->publicId().'?paso=trigger']]);
})->with([
    'una vez' => [['mode' => 'once'], 'Llegaron 3 carritos abandonados de una persona que ya la recibió, y entra una sola vez por persona.'],
    'cada 30 días' => [['mode' => 'every_days', 'days' => 30], 'Llegaron 3 carritos abandonados de una persona que ya la recibió en los últimos 30 días.'],
]);

it('cumplen, pero todavía van por la mitad; con un pedido distinto sí podían entrar', function () {
    Log::spy();
    $flow = $this->liveFlow('order.paid', 'Gracias');
    $this->entered($flow, $this->daily($this->bogota('2026-11-20 11:00')));
    DB::table('flow_runs')->where('flow_id', $flow->id)->where('started_at', $this->bogota('2026-11-20 11:00')->utc()->toDateTimeString())->update(['contact_id' => $this->contact->id, 'status' => 'waiting', 'ended_at' => null, 'exit_reason' => null,
        'context' => json_encode(['trigger' => 'order.paid', 'site_id' => $this->site->id, 'props' => ['order_id' => '501']])]);
    $this->arrivedEvents('order.created', [['at' => $this->bogota('2026-11-26 08:00'), 'contact' => $this->contact->id]]);
    $this->arrivedEvents('order.paid', [['at' => $this->bogota('2026-11-22 11:00'), 'contact' => $this->contact->id, 'props' => ['order_id' => '501']]]);
    $this->review();
    expect($this->healthOf($flow))->toMatchArray(['cause' => 'reentry', 'message' => 'Llegó un pedido pagado de una persona que todavía va por la mitad.']);

    // Otro pedido de la misma persona tiene su propio recorrido: si no entró, no sabemos por qué y lo decimos.
    $this->arrivedEvents('order.paid', [['at' => $this->bogota('2026-11-23 11:00'), 'contact' => $this->contact->id, 'props' => ['order_id' => '777']]]);
    $this->review();
    expect($this->healthOf($flow))->toMatchArray(['cause' => 'unknown', 'message' => 'Llegaron 2 pedidos pagados que cumplen lo que pide, y nadie entró. No encontramos la causa.', 'can_accept' => false,
        'action' => ['label' => 'Hacer una prueba', 'path' => 'flujos/'.$flow->publicId().'?probar=1']]);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $what, array $context): bool => $what === 'igr.flows.silence_unknown' && $context['flow'] === $flow->id)->once();
});

it('cumplen, pero iban por otra que no la deja entrar', function () {
    $other = $this->liveFlow('order.created', 'Bienvenida');
    $flow = $this->liveFlow();
    $flow->forceFill(['exclusions' => [$other->id]])->save();
    $this->entered($other, [$this->bogota('2026-11-21 08:00')], ['contact_id' => $this->contact->id, 'status' => 'waiting', 'ended_at' => null, 'exit_reason' => null]);
    ($this->carts)(2);
    expect(($this->quiet)($flow))->toMatchArray(['cause' => 'exclusion', 'message' => 'Llegaron 2 carritos abandonados de personas que iban por «Bienvenida», y esta no entra al mismo tiempo.']);
});

it('quien se unió a otra persona o se borró se mira bien', function () {
    $flow = $this->liveFlow(more: ['reentry_policy' => ['mode' => 'once']]);
    $old = $this->flowContact('vieja@ejemplo.com', null);
    $gone = $this->flowContact('borrada@ejemplo.com', null);
    $this->entered($flow, [$this->bogota('2026-11-10 08:00')], ['contact_id' => $this->contact->id]);
    $this->arrivedEvents('cart.abandoned', [['at' => $this->bogota('2026-11-22 10:00'), 'contact' => $old->id], ['at' => $this->bogota('2026-11-22 12:00'), 'contact' => $gone->id]]);
    $this->in(function () use ($old, $gone): void {
        Contact::query()->whereKey($old->id)->update(['merged_into_id' => $this->contact->id]);
        Contact::query()->whereKey($gone->id)->forceDelete();
    });
    expect(($this->quiet)($flow))->toMatchArray(['cause' => 'reentry', 'message' => 'Llegó un carrito abandonado de una persona que ya la recibió, y entra una sola vez por persona.']);
});

it('un grupo sin nadie nuevo, o que ya no existe', function () {
    $segment = $this->in(fn () => Segment::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Clientes VIP', 'kind' => 'dynamic', 'definition' => ['match' => 'all', 'rules' => []], 'is_system' => false, 'created_by' => $this->owner->id]));
    $flow = $this->liveFlow(['type' => 'segment', 'segment_id' => $segment->publicId(), 'event' => 'entered'], 'VIP');
    // Los grupos esperan más: que nadie entre es normal.
    $this->entered($flow, $this->daily($this->bogota('2026-10-10 11:00')));
    $this->review();
    expect($this->healthOf($flow))->toMatchArray(['cause' => 'no_events', 'message' => 'Nadie nuevo ha entrado al grupo «Clientes VIP» desde el 10 de octubre.', 'action' => ['label' => 'Ver el grupo', 'path' => 'segmentos/'.$segment->publicId()]]);

    $this->in(fn () => $segment->delete());
    $this->review();
    expect($this->healthOf($flow))->toMatchArray(['cause' => 'segment_gone', 'message' => 'El grupo con el que empieza ya no existe.', 'action' => ['label' => 'Elegir otro grupo', 'path' => 'flujos/'.$flow->publicId().'?paso=trigger']]);
});

it('el otro sistema dejó de mandar personas', function () {
    $flow = $this->liveFlow(['type' => 'webhook'], 'Desde el ERP');
    $this->entered($flow, $this->daily($this->bogota('2026-11-17 11:00')));
    DB::table('flow_runs')->where('flow_id', $flow->id)->update(['trigger_key' => DB::raw("CONCAT('webhook:lote:', contact_id)")]);
    $this->review();
    expect($this->healthOf($flow))->toMatchArray(['cause' => 'no_events', 'message' => 'El otro sistema no ha mandado a nadie desde el 17 de noviembre.', 'action' => ['label' => 'Ver la dirección', 'path' => 'flujos/'.$flow->publicId().'?paso=trigger']]);
});

it('la que nunca ha tenido a nadie espera; si llega lo que la inicia y nadie pasa, dice por qué', function () {
    $flow = $this->liveFlow(['type' => 'event', 'event' => 'cart.abandoned', 'filters' => [['prop' => 'subtotal', 'operator' => 'gte', 'value' => 500000]]], days: 6);
    $this->review();
    expect($this->healthOf($flow))->toMatchArray(['state' => 'waiting', 'cause' => null, 'message' => 'Espera el primer carrito abandonado.', 'action' => null]);
    ($this->carts)(5);
    $this->review();
    expect($this->healthOf($flow))->toMatchArray(['state' => 'waiting', 'cause' => 'conditions', 'message' => 'Llegaron 5 carritos abandonados desde el viernes y ninguno cumple tus condiciones.', 'failing' => [0]])
        ->and($this->stopNotices())->toHaveCount(0);
});

it('dice cuándo es la próxima fecha de las que empiezan en un día de cada persona', function (string $attribute, array $contact, string $message) {
    $flow = $this->liveFlow(['type' => 'date', 'attribute' => $attribute, 'hour' => 9] + ($attribute === 'renewal_at' ? ['offset_days' => -7] : []), 'Fecha');
    if ($contact !== []) {
        DB::table('contacts')->where('id', $this->contact->id)->update($contact);
    }
    $this->review();
    expect($this->healthOf($flow))->toMatchArray(['state' => 'waiting', 'cause' => null, 'message' => $message]);
})->with([
    'cumpleaños de este año' => ['birthday', ['birthday' => '1990-12-03'], 'El próximo cumpleaños es el 3 de diciembre.'],
    'cumpleaños del año que viene' => ['birthday', ['birthday' => '1992-02-29'], 'El próximo cumpleaños es el 28 de febrero.'],
    'nadie lo tiene guardado' => ['birthday', [], 'Ningún cliente tiene guardado su cumpleaños: se guarda en su ficha o al importar tu lista.'],
    'aniversario de la primera compra' => ['first_order_anniversary', ['first_order_at' => '2025-01-10 02:00:00'], 'La próxima fecha es el 9 de enero.'],
    'renovación, una semana antes' => ['renewal_at', ['renewal_at' => '2026-12-20'], 'La próxima fecha es el 13 de diciembre.'],
    'segunda compra' => ['second_purchase_due', ['orders_count' => 1, 'first_order_at' => '2026-11-01 15:00:00'], 'La próxima fecha es el 16 de diciembre.'],
]);

it('cada evento con el que puede empezar una automatización se dice con su nombre', function () {
    // Los mismos que ofrece el panel (`eventGroups.ts`): los que pasan por dentro no se ofrecen.
    $hidden = ['banner.viewed', 'conversion.delivered', 'message.complained', 'message.queued', 'order.updated', 'page.vitals', 'recommendation.viewed', 'review.updated', 'shipment.updated'];
    $offered = $this->actingAs($this->owner)->getJson($this->api('/options'))->assertOk()->json('events');
    expect($offered)->toContain('cart.abandoned', 'appointment.booked')
        ->and(array_values(array_filter(array_diff($offered, $hidden), fn (string $event): bool => ! FlowHealthText::known($event))))->toBe([])
        ->and(array_values(array_filter(array_diff($offered, $hidden), fn (string $event): bool => TriggerKind::of($event) === TriggerKind::OTHER)))->toBe([])
        ->and(FlowHealthText::none('evento.nuevo'))->toBe('ningún aviso de lo que la inicia');
});

it('sabe qué datos quedan guardados con cada evento', function () {
    $clean = new PiiSanitizer;
    $props = ['form_name' => 'Contacto', 'email' => 'a@b.co', 'fields' => ['city' => 'Cali', 'event_date' => 'mañana'], 'billing' => ['city' => 'Cali', 'phone' => '300'], 'rating' => 5, 'body' => 'Muy bueno'];
    foreach (['form.submitted', 'review.submitted', 'order.paid'] as $event) {
        $kept = $clean->clean($event, $props);
        foreach (['form_name', 'email', 'fields.city', 'fields.event_date', 'billing.city', 'billing.phone', 'rating', 'body'] as $path) {
            expect($clean->keeps($event, $path))->toBe(data_get($kept, $path) !== null, "$event: $path");
        }
    }
});
