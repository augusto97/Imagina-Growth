<?php

use App\Domain\Contacts\Models\Contact;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/*
 * Agregar una persona a mano (K1, hub/CLAUDE.md §4): la identidad se resuelve solo dentro del espacio de trabajo. El
 * mismo WhatsApp en otro negocio es otra persona, y nadie agrega personas en un espacio de trabajo que no es el suyo.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $this->{$k} = compact('owner', 'ws');
    }
    $id = $this->actingAs($this->b['owner'])->postJson("/api/w/{$this->b['ws']->publicId()}/contacts", ['name' => 'Rosa', 'phone' => '+57 300 123 4567'])
        ->assertCreated()->json('id');
    $this->theirs = app(CurrentWorkspace::class)->run($this->b['ws'], fn () => Contact::findByPublicId($id));
});

it('el mismo WhatsApp en otro negocio crea otra persona y no toca la de allá', function () {
    $res = $this->actingAs($this->a['owner'])->postJson("/api/w/{$this->a['ws']->publicId()}/contacts", [
        'name' => 'Ana', 'phone' => '3001234567', 'permissions' => [['channel' => 'whatsapp', 'how' => 'in_person']],
    ])->assertCreated()->assertJson(['created' => true]);

    expect($res->json('id'))->not->toBe($this->theirs->publicId());
    $mine = app(CurrentWorkspace::class)->run($this->a['ws'], fn () => Contact::findByPublicId($res->json('id')));
    expect($mine->workspace_id)->toBe($this->a['ws']->id);
    expect(DB::table('contact_consents')->where('contact_id', $this->theirs->id)->count())->toBe(0);
    $theirs = app(CurrentWorkspace::class)->run($this->b['ws'], fn () => Contact::query()->findOrFail($this->theirs->id));
    expect($theirs->first_name)->toBe('Rosa')->and($theirs->first_source['by'] ?? null)->toBe('usr_'.$this->b['owner']->id);
});

it('nadie agrega personas en un espacio de trabajo que no es el suyo', function () {
    $this->actingAs($this->a['owner'])->postJson("/api/w/{$this->b['ws']->publicId()}/contacts", ['name' => 'Intruso', 'phone' => '3001234567'])
        ->assertNotFound();
    expect(app(CurrentWorkspace::class)->run($this->b['ws'], fn () => Contact::query()->count()))->toBe(1);
});
