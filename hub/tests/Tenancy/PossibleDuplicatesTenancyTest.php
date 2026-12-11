<?php

use Illuminate\Support\Facades\DB;

/*
 * Posibles duplicados (0.33.0, K15; hub/CLAUDE.md §4): el mismo nombre en otro negocio no se sugiere (el índice ciego
 * del nombre es por espacio de trabajo y la consulta va con su scope), y nadie descarta un par con un contacto ajeno.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $this->{$k} = compact('owner', 'ws');
    }
    $add = fn (array $who, string $name, array $data) => $this->actingAs($who['owner'])
        ->postJson("/api/w/{$who['ws']->publicId()}/contacts", ['name' => $name, ...$data])->assertCreated()->json('id');
    $this->mine = $add($this->a, 'Ana Ruiz', ['phone' => '+57 300 111 2222']);
    $this->theirs = $add($this->b, 'Ana Ruiz', ['email' => 'ana.ruiz@ejemplo.com']);
    $this->theirsToo = $add($this->b, 'Ana Ruiz', ['phone' => '+57 300 999 8888']);
});

it('no sugiere a la persona con el mismo nombre de otro negocio', function () {
    $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->a['ws']->publicId()}/contacts/{$this->mine}/duplicates")
        ->assertOk()->assertJsonCount(0, 'data');
    // En su negocio, las dos de allá sí se encuentran entre ellas.
    $this->actingAs($this->b['owner'])->getJson("/api/w/{$this->b['ws']->publicId()}/contacts/{$this->theirs}/duplicates")
        ->assertOk()->assertJsonCount(1, 'data');
});

it('nadie ve ni descarta duplicados de un contacto ajeno', function () {
    $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->a['ws']->publicId()}/contacts/{$this->theirs}/duplicates")->assertNotFound();
    $this->actingAs($this->a['owner'])->postJson("/api/w/{$this->a['ws']->publicId()}/contacts/{$this->mine}/duplicates/dismiss", ['other_id' => $this->theirs])->assertNotFound();
    $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->b['ws']->publicId()}/contacts/{$this->theirs}/duplicates")->assertNotFound();
    expect(DB::table('contact_not_duplicates')->count())->toBe(0);
});
