<?php

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Onboarding\Models\BusinessKit;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Templates\Models\Template;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/*
 * Un oficio se aplica en un solo espacio de trabajo (0.89.0): nadie ve, aplica ni deshace el de otro negocio, y lo que crea o quita
 * es siempre suyo.
 */

beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Clínica dental {$k}");
        $ws->forceFill(['vertical' => 'health', 'country' => 'CO'])->save();
        $this->{$k} = compact('owner', 'ws');
    }
});

it('nadie ve, aplica ni deshace el oficio de otro negocio', function () {
    $theirs = "/api/w/{$this->b['ws']->publicId()}/onboarding/kits";
    $this->actingAs($this->b['owner'])->postJson("{$theirs}/clinica_dental/apply", ['answers' => ['direccion' => 'Calle secreta 1']])->assertOk();

    $this->actingAs($this->a['owner'])->getJson($theirs)->assertNotFound();
    $this->actingAs($this->a['owner'])->getJson("{$theirs}/clinica_dental")->assertNotFound();
    $this->actingAs($this->a['owner'])->postJson("{$theirs}/clinica_dental/apply")->assertNotFound();
    $this->actingAs($this->a['owner'])->postJson("{$theirs}/clinica_dental/undo")->assertNotFound();
});

it('lo que se aplica en uno no se ve ni se toca en el otro', function () {
    $mine = "/api/w/{$this->a['ws']->publicId()}/onboarding/kits";
    $theirs = "/api/w/{$this->b['ws']->publicId()}/onboarding/kits";
    $this->actingAs($this->b['owner'])->postJson("{$theirs}/clinica_dental/apply", ['answers' => ['direccion' => 'Calle secreta 1']])->assertOk();
    $count = fn (string $ws): array => array_map(fn (string $model): int => DB::table((new $model)->getTable())->where('workspace_id', $ws)->count(),
        [AgentProcedure::class, AgentQuestion::class, AgentTestCase::class, KnowledgeSource::class, ContactField::class, QuickReply::class, BookingService::class, Flow::class, Template::class, LeadPipeline::class, BusinessKit::class]);
    $before = $count($this->b['ws']->id);

    $preview = $this->actingAs($this->a['owner'])->getJson("{$mine}/clinica_dental")->assertOk()->json();
    expect($preview['applied'])->toBeNull()->and(json_encode($preview))->not->toContain('secreta')->and(array_unique(array_column($preview['parts'][0]['items'], 'state')))->toBe(['new']);
    $this->actingAs($this->a['owner'])->postJson("{$mine}/clinica_dental/undo")->assertUnprocessable();
    $this->actingAs($this->a['owner'])->postJson("{$mine}/clinica_dental/apply")->assertOk();
    $this->actingAs($this->a['owner'])->postJson("{$mine}/clinica_dental/undo")->assertOk();

    expect($count($this->b['ws']->id))->toBe($before)
        ->and(app(CurrentWorkspace::class)->run($this->b['ws'], fn () => BusinessKit::query()->sole()->undone_at))->toBeNull();
});
