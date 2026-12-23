<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Models\Lead;
use App\Support\Tenancy\CurrentWorkspace;

/** «Deshacer» un movimiento (0.84.0): solo sobre un lead del espacio de trabajo de la URL y de quien lo puede abrir. */
it('deshacer un movimiento no llega a un lead de otro espacio de trabajo', function () {
    [$owner, $other] = [$this->userWith2fa(), $this->userWith2fa()];
    $mine = $this->workspaceFor($owner, 'Mía');
    $theirs = $this->workspaceFor($other, 'Ajena');
    $lead = app(CurrentWorkspace::class)->run($theirs, function () use ($theirs, $other): Lead {
        $contact = Contact::query()->create(['workspace_id' => $theirs->id, 'first_name' => 'Ana', 'phone' => '+573001112233']);
        $lead = Lead::query()->create(['workspace_id' => $theirs->id, 'contact_id' => $contact->id, 'origin' => 'manual', 'stage' => 'new', 'score' => 10, 'temperature' => 'cold', 'last_activity_at' => now()]);

        return app(ChangeLeadStage::class)->handle($theirs, $lead, 'contacted', 'user', $other->id);
    });

    $this->actingAs($owner)->postJson("/api/w/{$mine->publicId()}/leads/{$lead->publicId()}/stage/undo")->assertNotFound();
    $this->actingAs($owner)->postJson("/api/w/{$theirs->publicId()}/leads/{$lead->publicId()}/stage/undo")->assertNotFound();
    expect($lead->refresh()->stage)->toBe('contacted');

    $this->actingAs($other)->postJson("/api/w/{$theirs->publicId()}/leads/{$lead->publicId()}/stage/undo")->assertOk()->assertJsonPath('stage', 'new');
});
