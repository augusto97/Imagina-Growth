<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Services\Leads\Models\Lead;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * Buscar leads (K14, hub/CLAUDE.md §4): las llaves del índice ciego son de cada espacio de trabajo. La misma persona
 * con el mismo teléfono en otro negocio nunca aparece en la búsqueda, ni en la lista ni en el tablero.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $lead = app(CurrentWorkspace::class)->run($ws, function () use ($ws) {
            $contact = Contact::query()->create([
                'workspace_id' => $ws->id, 'first_name' => 'Ana', 'last_name' => 'Ruiz', 'country' => 'CO',
                'phone' => '+573001234567', 'phone_bidx' => BlindIndex::phone($ws->id, '+573001234567'),
                'name_prefix_bidx' => IdentityResolver::namePrefixes($ws->id, 'Ana Ruiz'),
            ]);

            return Lead::query()->create([
                'workspace_id' => $ws->id, 'contact_id' => $contact->id, 'stage' => 'new', 'origin' => 'whatsapp', 'score' => 30,
                'temperature' => 'warm', 'score_reasons' => [], 'source' => ['channel' => 'whatsapp'], 'last_activity_at' => now(),
            ]);
        });
        $this->{$k} = compact('owner', 'ws', 'lead');
    }
});

it('la búsqueda de un negocio solo encuentra sus leads', function () {
    foreach (['ana', '3001234567'] as $q) {
        $data = $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->a['ws']->publicId()}/leads?q={$q}")->assertOk()->json('data');
        expect(collect($data)->pluck('id')->all())->toBe([$this->a['lead']->publicId()]);

        $columns = $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->a['ws']->publicId()}/leads/board?q={$q}")->assertOk()->json('columns');
        $found = collect($columns)->flatMap(fn (array $c) => collect($c['leads'])->pluck('id'))->all();
        expect($found)->toBe([$this->a['lead']->publicId()]);
    }
});

it('nadie busca en los leads de otro espacio de trabajo', function () {
    $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->b['ws']->publicId()}/leads?q=ana")->assertNotFound();
});
