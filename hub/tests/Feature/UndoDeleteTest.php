<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Services\Leads\Models\LeadSeller;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\UndoDelete;
use Illuminate\Support\Facades\DB;

/*
 * «Deshacer» lo pequeño que se borra al primer toque (0.84.0, U11): una nota y un vendedor vuelven iguales, con su fecha y su
 * autor. Lo borrado se borra de verdad: lo que permite devolverlo viaja cerrado en la respuesta y dura unos minutos.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->base = "/api/w/{$this->ws->publicId()}";
    $this->inWs = fn (Closure $do) => app(CurrentWorkspace::class)->run($this->ws, $do);
    $this->contact = ($this->inWs)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana']));
    $this->note = function (string $body) {
        $this->actingAs($this->owner)->postJson("{$this->base}/contacts/{$this->contact->publicId()}/notes", ['body' => $body])->assertOk();

        return DB::table('contact_notes')->orderByDesc('created_at')->first();
    };
});

it('una nota borrada vuelve con el mismo texto, el mismo autor y la misma fecha', function () {
    $this->travelTo(now()->subDays(3));
    $before = ($this->note)('Prefiere entregas en la tarde');
    $this->travelBack();

    $res = $this->actingAs($this->owner)->deleteJson("{$this->base}/notes/nt_{$before->id}")->assertOk();
    expect(DB::table('contact_notes')->count())->toBe(0)
        ->and($res->json('undo'))->toBeString()->not->toContain('Prefiere');

    $back = $this->actingAs($this->owner)->postJson("{$this->base}/notes/undo", ['undo' => $res->json('undo')])->assertOk();
    expect($back->json('data.0.body'))->toBe('Prefiere entregas en la tarde')
        ->and((array) DB::table('contact_notes')->first())->toBe((array) $before);

    // Tocar «Deshacer» dos veces no la repite ni falla.
    $this->actingAs($this->owner)->postJson("{$this->base}/notes/undo", ['undo' => $res->json('undo')])->assertOk();
    expect(DB::table('contact_notes')->count())->toBe(1);
});

it('un vendedor quitado vuelve con su WhatsApp, sus servicios y su turno', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $id = $this->actingAs($this->owner)->postJson("{$this->base}/leads/sellers", ['user_id' => $agent->publicId(), 'phone' => '300 111 2233', 'services' => ['laboral']])->assertCreated()->json('sellers.0.id');
    ($this->inWs)(fn () => LeadSeller::query()->update(['last_assigned_seq' => 7, 'last_assigned_at' => now()->subHour()]));
    $before = (array) DB::table('lead_sellers')->first();

    $res = $this->actingAs($this->owner)->deleteJson("{$this->base}/leads/sellers/{$id}")->assertOk()->assertJsonPath('sellers', []);
    expect($res->json('undo'))->not->toContain('3001112233');
    $this->actingAs($this->owner)->postJson("{$this->base}/leads/sellers/undo", ['undo' => $res->json('undo')])->assertOk()->assertJsonPath('sellers.0.id', $id);
    expect((array) DB::table('lead_sellers')->first())->toBe($before)
        ->and(($this->inWs)(fn () => LeadSeller::query()->first()->phone))->toBe('+573001112233');
});

it('no devuelve a alguien que ya no es del equipo ni a quien ya volvieron a agregar', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $add = fn () => $this->actingAs($this->owner)->postJson("{$this->base}/leads/sellers", ['user_id' => $agent->publicId()])->assertCreated()->json('sellers.0.id');
    $undo = $this->actingAs($this->owner)->deleteJson("{$this->base}/leads/sellers/".$add())->assertOk()->json('undo');
    $add();
    $this->actingAs($this->owner)->postJson("{$this->base}/leads/sellers/undo", ['undo' => $undo])->assertUnprocessable()->assertJsonValidationErrors('user_id');
    expect(DB::table('lead_sellers')->count())->toBe(1);

    $undo = $this->actingAs($this->owner)->deleteJson("{$this->base}/leads/sellers/lsl_".DB::table('lead_sellers')->value('id'))->assertOk()->json('undo');
    $this->ws->users()->detach($agent->id);
    $this->actingAs($this->owner)->postJson("{$this->base}/leads/sellers/undo", ['undo' => $undo])->assertUnprocessable()->assertJsonValidationErrors('user_id');
    expect(DB::table('lead_sellers')->count())->toBe(0);
});

it('solo sirve unos minutos, a quien la borró, para esa clase de cosa y si la persona sigue', function () {
    $note = ($this->note)('Llamar el lunes');
    $undo = $this->actingAs($this->owner)->deleteJson("{$this->base}/notes/nt_{$note->id}")->assertOk()->json('undo');

    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    $this->actingAs($admin)->postJson("{$this->base}/notes/undo", ['undo' => $undo])->assertUnprocessable()->assertJsonValidationErrors('undo');
    $this->actingAs($this->owner)->postJson("{$this->base}/leads/sellers/undo", ['undo' => $undo])->assertUnprocessable();
    foreach (['', 'algo', substr($undo, 0, -6)] as $bad) {
        $this->actingAs($this->owner)->postJson("{$this->base}/notes/undo", ['undo' => $bad])->assertUnprocessable();
    }
    $this->travel(UndoDelete::MINUTES * 60 + 1)->seconds();
    $this->actingAs($this->owner)->postJson("{$this->base}/notes/undo", ['undo' => $undo])->assertUnprocessable()->assertJsonValidationErrors('undo');
    $this->travelBack();

    // Si entretanto borraron a la persona, su nota no vuelve.
    ($this->inWs)(fn () => $this->contact->delete());
    $this->actingAs($this->owner)->postJson("{$this->base}/notes/undo", ['undo' => $undo])->assertNotFound();
    expect(DB::table('contact_notes')->count())->toBe(0);
});
