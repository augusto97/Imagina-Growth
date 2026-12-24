<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadTask;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Support\WaitingFlows;
use Tests\Feature\Flows\Support\WaitingThings;

uses(WaitingFlows::class);

/*
 * «Crear tarea» en una que empezó porque algo no pasa (0.93.0): si el lead no tiene vendedor, le queda a quien atiende eso (quien mandó el
 * enlace, quien tiene el chat…). Sin nadie, solo la verían quienes ven todo, y nadie llamaría.
 */

beforeEach(function () {
    $this->waitingWorld();
    $this->things = $this->inside(fn () => WaitingThings::in($this->ws, $this->site))['things'];
    $this->laura = $this->seller('Laura');
});

/** @param  array<string, mixed>  $step */
function wtkOwner($test, string $moment, array $step = [], int $value = 1, string $unit = 'days'): ?string
{
    $test->waitingFlow($test->watchOf($moment, $value, $unit), [['id' => 'task', 'type' => 'crm_task', 'config' => $step + ['title' => 'Llámalo', 'kind' => 'call', 'assign' => 'lead_owner', 'due_in' => null]]], onlyNew: false);
    $test->later(1);

    return $test->inside(fn () => LeadTask::query()->latest('id')->firstOrFail()->owner_id);
}

it('le queda a quien atiende lo que espera', function (string $moment, int $value, string $unit, Closure $own) {
    $this->inside(fn () => $own($this->things[$moment], $this->laura->id, $this->ws->id));

    expect(wtkOwner($this, $moment, [], $value, $unit))->toBe($this->laura->id);
})->with([
    'quien tiene el chat' => ['chat_unanswered', 30, 'minutes', fn (string $id, string $laura) => Conversation::query()->whereKey($id)->update(['assignee_id' => $laura])],
    'quien mandó el enlace' => ['payment_link_unpaid', 1, 'days', fn (string $id, string $laura) => PaymentLink::query()->whereKey($id)->update(['created_by' => $laura])],
    'quien mandó la cotización' => ['quote_unanswered', 2, 'days', fn (string $id, string $laura) => SalesQuote::query()->whereKey($id)->update(['owner_id' => $laura])],
    'quien tiene el caso' => ['case_due_soon', 2, 'days', fn (string $id, string $laura) => SupportCase::query()->whereKey($id)->update(['owner_id' => $laura])],
    'con quien es la cita' => ['appointment_unconfirmed', 1, 'days', fn (string $id, string $laura, string $ws) => Appointment::query()->whereKey($id)
        ->update(['staff_id' => BookingStaff::query()->create(['workspace_id' => $ws, 'user_id' => $laura, 'name' => 'Laura', 'active' => true])->id])],
]);

it('primero el vendedor de su lead, y la persona elegida manda sobre todas', function () {
    $other = $this->seller('Otra persona');
    $this->inside(function () use ($other) {
        PaymentLink::query()->whereKey($this->things['payment_link_unpaid'])->update(['created_by' => $this->laura->id]);
        Lead::query()->whereKey($this->things['lead_in_stage'])->update(['owner_id' => $other->id]);
    });

    expect(wtkOwner($this, 'payment_link_unpaid'))->toBe($other->id);
    DB::table('flows')->update(['status' => 'paused']);
    DB::table('flow_runs')->delete();
    expect(wtkOwner($this, 'payment_link_unpaid', ['assign' => 'user', 'user_id' => $this->owner->publicId()]))->toBe($this->owner->id);
});

it('quien ya no es del equipo no se queda con la tarea: la ven quienes ven todo', function () {
    $this->inside(fn () => PaymentLink::query()->whereKey($this->things['payment_link_unpaid'])->update(['created_by' => $this->laura->id]));
    DB::table('workspace_user')->where('user_id', $this->laura->id)->delete();

    expect(wtkOwner($this, 'payment_link_unpaid'))->toBeNull();
});
