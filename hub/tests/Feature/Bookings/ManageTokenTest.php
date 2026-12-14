<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Support\ManageToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * El token del enlace de una cita nunca queda en claro en la base (CLAUDE.md §3.9, 0.42.0): se guarda cifrado, se
 * busca por su huella y una cita de antes con el token en claro sigue abriendo su enlace.
 */

function manageTokenAppointment(string $workspaceId, array $extra = []): Appointment
{
    $contact = (string) Str::ulid();
    $service = (string) Str::ulid();

    return Appointment::withoutWorkspaceScope()->forceCreate(array_merge([
        'workspace_id' => $workspaceId, 'contact_id' => $contact, 'service_id' => $service,
        'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHour(), 'status' => 'booked', 'channel' => 'page',
    ], $extra));
}

it('guarda el token cifrado con su huella y lo devuelve en claro', function () {
    $ws = $this->workspaceFor($this->userWith2fa());
    $token = ManageToken::generate();
    $appointment = manageTokenAppointment($ws->id, ['manage_token' => $token]);

    $row = DB::table('appointments')->where('id', $appointment->id)->first();

    expect($row->manage_token)->not->toBe($token)->not->toContain($token)
        ->and($row->manage_token_hash)->toBe(hash('sha256', $token))
        ->and($appointment->fresh()->manage_token)->toBe($token)
        ->and($appointment->toArray())->not->toHaveKey('manage_token')->not->toHaveKey('manage_token_hash')
        ->and(ManageToken::find($ws->id, $token)?->id)->toBe($appointment->id);
});

it('encuentra una cita de antes con el token en claro y no cruza espacios de trabajo', function () {
    $owner = $this->userWith2fa();
    [$ws, $other] = [$this->workspaceFor($owner), $this->workspaceFor($owner)];
    $old = ManageToken::generate();
    $appointment = manageTokenAppointment($ws->id);
    DB::table('appointments')->where('id', $appointment->id)->update(['manage_token' => $old, 'manage_token_hash' => null]);

    expect(ManageToken::find($ws->id, $old)?->id)->toBe($appointment->id)
        ->and($appointment->fresh()->manage_token)->toBe($old)
        ->and(ManageToken::find($other->id, $old))->toBeNull()
        ->and(ManageToken::find($ws->id, ManageToken::generate()))->toBeNull()
        ->and(ManageToken::find($ws->id, 'corto'))->toBeNull();
});

it('pasa los tokens en claro a cifrados con la migración y el enlace sigue sirviendo', function () {
    $ws = $this->workspaceFor($this->userWith2fa());
    $old = ManageToken::generate();
    $appointment = manageTokenAppointment($ws->id);
    DB::table('appointments')->where('id', $appointment->id)->update(['manage_token' => $old, 'manage_token_hash' => null]);

    expect(ManageToken::sealPlain())->toBe(1)->and(ManageToken::sealPlain())->toBe(0);

    $row = DB::table('appointments')->where('id', $appointment->id)->first();
    expect($row->manage_token)->not->toBe($old)
        ->and($row->manage_token_hash)->toBe(hash('sha256', $old))
        ->and(ManageToken::find($ws->id, $old)?->id)->toBe($appointment->id)
        ->and($appointment->fresh()->manage_token)->toBe($old);
});
