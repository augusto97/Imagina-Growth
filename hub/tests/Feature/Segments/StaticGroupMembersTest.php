<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/*
 * Quitar personas de un grupo fijo (0.33.0, revisión de módulos K15): solo de un grupo fijo propio, con quien maneja el
 * marketing y ve toda la base; queda en la actividad y volver a ponerlas es `POST contacts/group`.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->base = "/api/w/{$this->ws->publicId()}";
    $ws = $this->ws;
    $mk = fn (string $name, string $email) => app(CurrentWorkspace::class)->run($ws, fn () => Contact::query()->create([
        'workspace_id' => $ws->id, 'first_name' => $name, 'email' => $email, 'email_bidx' => BlindIndex::email($ws->id, $email), 'lifecycle_stage' => 'customer', 'city' => 'Manizales',
    ]));
    $this->ana = $mk('Ana', 'ana@ejemplo.com');
    $this->luis = $mk('Luis', 'luis@ejemplo.com');
    $this->group = $this->actingAs($this->owner)->postJson("{$this->base}/segments/static", ['name' => 'Feria', 'values' => ['ana@ejemplo.com', 'luis@ejemplo.com']])
        ->assertCreated()->json('segment.id');
});

it('quita personas de un grupo fijo, lo registra y se pueden volver a poner', function () {
    $res = $this->actingAs($this->owner)->postJson("{$this->base}/segments/{$this->group}/members/remove", ['contact_ids' => [$this->ana->publicId(), 'ct_inventado']])
        ->assertOk();
    expect($res->json('removed'))->toBe(1)->and($res->json('segment.member_count'))->toBe(1);

    $members = $this->actingAs($this->owner)->getJson("{$this->base}/segments/{$this->group}/members")->assertOk()->json('data');
    expect(collect($members)->pluck('id')->all())->toBe([$this->luis->publicId()]);
    $log = DB::table('audit_logs')->where('action', 'segment.members_removed')->first();
    expect($log)->not->toBeNull()->and(json_decode((string) $log->changes, true))->toMatchArray(['removed' => 1]);

    // «Deshacer»: la misma persona vuelve con el endpoint de siempre.
    $this->actingAs($this->owner)->postJson("{$this->base}/contacts/group", ['ids' => [$this->ana->publicId()], 'segment_id' => $this->group])
        ->assertOk()->assertJsonPath('added', 1)->assertJsonPath('segment.member_count', 2);
});

it('no quita a nadie de un grupo que se arma con condiciones ni de uno del sistema', function () {
    $dynamic = $this->actingAs($this->owner)->postJson("{$this->base}/segments", [
        'name' => 'Manizales', 'definition' => ['op' => 'and', 'conditions' => [['type' => 'attribute', 'field' => 'city', 'operator' => 'eq', 'value' => 'Manizales']]],
    ])->assertCreated()->json('id');
    $this->actingAs($this->owner)->postJson("{$this->base}/segments/{$dynamic}/members/remove", ['contact_ids' => [$this->ana->publicId()]])
        ->assertUnprocessable()->assertJsonValidationErrors('segment');

    $system = app(CurrentWorkspace::class)->run($this->ws, fn () => Segment::query()->where('system_key', 'rfm_champions')->firstOrFail());
    $this->actingAs($this->owner)->postJson("{$this->base}/segments/{$system->publicId()}/members/remove", ['contact_ids' => [$this->ana->publicId()]])
        ->assertUnprocessable();
    expect(DB::table('segment_memberships')->where('segment_id', substr($dynamic, 3))->count())->toBe(2);
});

it('pide manejar el marketing y ver toda la base', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->postJson("{$this->base}/segments/{$this->group}/members/remove", ['contact_ids' => [$this->ana->publicId()]])->assertForbidden();
    $this->actingAs($this->owner)->postJson("{$this->base}/segments/{$this->group}/members/remove", ['contact_ids' => []])->assertUnprocessable();
    expect(DB::table('segment_memberships')->where('segment_id', substr($this->group, 3))->count())->toBe(2);
});
