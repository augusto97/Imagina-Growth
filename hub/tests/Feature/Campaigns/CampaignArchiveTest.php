<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Templates\Models\Template;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Campaigns\CampaignFixtures;

uses(CampaignFixtures::class);

/* Archivar y borrar campañas (0.84.0, revisión M29): una cancelada que no envió nada se borra; las demás se archivan y sus resultados siguen contando. */

beforeEach(function () {
    $this->campaignWorkspace();
    $this->make = fn (string $status, array $extra = []): Campaign => app(CurrentWorkspace::class)->run($this->ws, function () use ($status, $extra) {
        $campaign = new Campaign;
        $campaign->forceFill(['workspace_id' => $this->ws->id, 'name' => "Campaña {$status}", 'channel' => 'email', 'status' => $status] + $extra)->save();

        return $campaign;
    });
    $this->url = "/api/w/{$this->ws->publicId()}/campaigns";
    $this->names = fn (string $query = '') => collect($this->actingAs($this->owner)->getJson($this->url.$query)->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
});

it('una cancelada que no envió nada se borra con su mensaje; una que ya empezó, no', function () {
    $idle = ($this->make)('cancelled');
    $sent = ($this->make)('cancelled', ['started_at' => now()]);
    DB::table('templates')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'campaign_id' => $idle->id, 'channel' => 'email', 'name' => 'Su mensaje', 'category' => 'marketing', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);

    $this->actingAs($this->owner)->deleteJson("{$this->url}/{$idle->publicId()}")->assertOk();
    $this->deleteJson("{$this->url}/{$sent->publicId()}")->assertUnprocessable()->assertJsonPath('errors.status.0', 'Ya envió mensajes: archívala para quitarla de la lista. Sus resultados siguen contando.');
    expect(Campaign::withoutWorkspaceScope()->find($idle->id))->toBeNull()->and(Template::withoutWorkspaceScope()->where('campaign_id', $idle->id)->count())->toBe(0);
});

it('archivar la quita de la lista y de los filtros, y se puede volver a mostrar', function () {
    $sent = ($this->make)('sent', ['started_at' => now()]);
    ($this->make)('draft');
    $this->actingAs($this->owner)->postJson("{$this->url}/{$sent->publicId()}/archive")->assertOk()->assertJsonPath('archived', true);

    expect(($this->names)())->toBe(['Campaña draft'])->and(($this->names)('?group=sent'))->toBe([])
        ->and(($this->names)('?group=archived'))->toBe(['Campaña sent'])
        ->and(($this->names)('?basic=1'))->toBe(['Campaña draft', 'Campaña sent']); // el calendario las sigue mostrando en su día
    $counts = $this->getJson($this->url)->json('meta.counts');
    expect($counts)->toMatchArray(['all' => 1, 'sent' => 0, 'archived' => 1]);

    $this->postJson("{$this->url}/{$sent->publicId()}/restore")->assertOk()->assertJsonPath('archived', false);
    expect(($this->names)())->toBe(['Campaña draft', 'Campaña sent']);
});

it('una que está en curso o en borrador no se archiva', function () {
    foreach (['draft', 'scheduled', 'preparing', 'sending', 'paused', 'awaiting_meta'] as $status) {
        $this->actingAs($this->owner)->postJson("{$this->url}/".($this->make)($status)->publicId().'/archive')->assertUnprocessable();
    }
});
