<?php

use App\Domain\Contacts\Models\Contact;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/*
 * «Deshacer» una nota o un vendedor borrados (0.84.0, hub/CLAUDE.md §4): lo que permite devolverlos solo sirve en el espacio de
 * trabajo donde se borraron, aunque la misma persona sea dueña de los dos.
 */

it('lo borrado en un negocio no se devuelve desde otro', function () {
    $owner = $this->userWith2fa();
    $a = $this->workspaceFor($owner, 'Negocio A');
    $b = $this->workspaceFor($owner, 'Negocio B');
    $contact = app(CurrentWorkspace::class)->run($a, fn () => Contact::query()->create(['workspace_id' => $a->id, 'first_name' => 'Ana']));
    $this->actingAs($owner)->postJson("/api/w/{$a->publicId()}/contacts/{$contact->publicId()}/notes", ['body' => 'Solo del negocio A'])->assertOk();
    $note = 'nt_'.DB::table('contact_notes')->value('id');
    $undoNote = $this->actingAs($owner)->deleteJson("/api/w/{$a->publicId()}/notes/{$note}")->assertOk()->json('undo');
    $seller = $this->actingAs($owner)->postJson("/api/w/{$a->publicId()}/leads/sellers", ['user_id' => $owner->publicId()])->assertCreated()->json('sellers.0.id');
    $undoSeller = $this->actingAs($owner)->deleteJson("/api/w/{$a->publicId()}/leads/sellers/{$seller}")->assertOk()->json('undo');

    $this->actingAs($owner)->postJson("/api/w/{$b->publicId()}/notes/undo", ['undo' => $undoNote])->assertUnprocessable();
    $this->actingAs($owner)->postJson("/api/w/{$b->publicId()}/leads/sellers/undo", ['undo' => $undoSeller])->assertUnprocessable();
    expect(DB::table('contact_notes')->count())->toBe(0)->and(DB::table('lead_sellers')->count())->toBe(0);

    $this->actingAs($owner)->postJson("/api/w/{$a->publicId()}/notes/undo", ['undo' => $undoNote])->assertOk();
    $this->actingAs($owner)->postJson("/api/w/{$a->publicId()}/leads/sellers/undo", ['undo' => $undoSeller])->assertOk();
    expect(DB::table('contact_notes')->value('workspace_id'))->toBe($a->id)->and(DB::table('lead_sellers')->value('workspace_id'))->toBe($a->id);
});

it('nadie deshace nada en un negocio del que no es parte', function () {
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner);
    $other = $this->userWith2fa();
    $this->workspaceFor($other, 'Otro');
    $this->actingAs($other)->postJson("/api/w/{$ws->publicId()}/notes/undo", ['undo' => 'x'])->assertNotFound();
    $this->actingAs($other)->postJson("/api/w/{$ws->publicId()}/leads/sellers/undo", ['undo' => 'x'])->assertNotFound();
});
