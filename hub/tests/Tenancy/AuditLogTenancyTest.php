<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\Flow;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Support\AuditActions;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Registro de actividad legible (0.31.0, A8): con cualquier filtro (persona, tipo, fechas, cursor) y en la descarga,
 * un espacio de trabajo nunca ve lo de otro, ni a sus personas en el filtro.
 */

beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa(['name' => "Dueña {$k}"]);
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $audit = app(RecordAuditLog::class);
        $audit->handle('flow.published', null, ['version' => 1, 'title' => "secreto-{$k}"], $ws->id, $ws->account_id, $owner->id);
        $audit->handle('agent.procedure_created', null, ['origin' => 'ai', 'title' => "secreto-{$k}"], $ws->id, $ws->account_id);
        $audit->handle('contacts.exported', null, ['count' => 5, 'title' => "secreto-{$k}"], $ws->id, $ws->account_id, $owner->id);
        $this->{$k} = compact('owner', 'ws');
    }
    // Alguien de soporte entró a B: no aparece en las personas de A.
    $this->supporter = $this->userWith2fa(['name' => 'Soporte B']);
    DB::table('support_sessions')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['ws']->id, 'user_id' => $this->supporter->id, 'reason' => 'agency', 'started_at' => now()]);
    app(RecordAuditLog::class)->handle('support.entered', null, ['title' => 'secreto-b'], $this->b['ws']->id, $this->b['ws']->account_id, $this->supporter->id);
});

it('ningún filtro del registro deja ver lo de otro espacio de trabajo', function () {
    $a = $this->a;
    $b = $this->b;
    $url = "/api/w/{$a['ws']->publicId()}/audit-logs";
    $bMax = (int) DB::table('audit_logs')->where('workspace_id', $b['ws']->id)->max('id') + 1;
    $queries = [
        '', 'user=ai', 'user=system', 'user=api', 'user='.$b['owner']->publicId(), 'user='.$this->supporter->publicId(),
        'from=2020-01-01&to=2030-12-31', 'cursor='.$bMax,
        ...array_map(fn (string $g) => 'type='.$g, AuditActions::GROUPS),
    ];
    foreach ($queries as $q) {
        $res = $this->actingAs($a['owner'])->getJson($url.'?'.$q)->assertOk();
        expect(json_encode($res->json('data')))->not->toContain('secreto-b', "?{$q} mostró lo de B")
            ->not->toContain('Soporte B');
    }
    expect($this->actingAs($a['owner'])->getJson($url.'?user='.$b['owner']->publicId())->json('data'))->toBe([])
        ->and(json_encode($this->actingAs($a['owner'])->getJson($url)->json('data')))->toContain('secreto-a');

    $people = collect($this->actingAs($a['owner'])->getJson($url)->json('meta.people'))->pluck('id')->all();
    expect($people)->toBe([$a['owner']->publicId()]);

    $csv = $this->actingAs($a['owner'])->get($url.'/export')->assertOk()->streamedContent();
    expect($csv)->not->toContain('Dueña b')->not->toContain('Soporte B')->not->toContain('secreto-b')->toContain('Dueña a')->toContain('secreto-a');
    expect(DB::table('audit_logs')->where('workspace_id', $b['ws']->id)->where('action', 'audit.exported')->exists())->toBeFalse();
});

it('el registro y la descarga de otro espacio de trabajo no existen para quien no es de él', function () {
    $b = $this->b['ws']->publicId();
    $this->actingAs($this->a['owner'])->getJson("/api/w/{$b}/audit-logs")->assertNotFound();
    $this->actingAs($this->a['owner'])->get("/api/w/{$b}/audit-logs/export")->assertNotFound();
});

it('qué se tocó (0.84.0) nunca sale de otro espacio de trabajo, ni su nombre ni su enlace', function () {
    $run = fn ($ws, Closure $fn) => app(CurrentWorkspace::class)->run($ws, $fn);
    $b = $this->b['ws'];
    $flow = $run($b, fn () => Flow::query()->create(['workspace_id' => $b->id, 'name' => 'Automatización de B', 'status' => 'active', 'trigger' => ['type' => 'manual']]));
    $contact = $run($b, fn () => Contact::query()->create(['workspace_id' => $b->id, 'first_name' => 'Persona de B']));
    $a = $this->a['ws'];
    foreach ([['Flow', $flow->id], ['Contact', $contact->id], ['User', $this->b['owner']->id], ['Segment', (string) Str::ulid()]] as [$type, $id]) {
        DB::table('audit_logs')->insert(['workspace_id' => $a->id, 'account_id' => $a->account_id, 'user_id' => $this->a['owner']->id, 'action' => 'flow.published',
            'subject_type' => $type, 'subject_id' => $id, 'created_at' => now()]);
    }

    $data = $this->actingAs($this->a['owner'])->getJson("/api/w/{$a->publicId()}/audit-logs")->assertOk()->json('data');
    expect(collect($data)->pluck('subject')->filter()->all())->toBe([])
        ->and(json_encode($data))->not->toContain('de B')->not->toContain($flow->id)->not->toContain($contact->id)->not->toContain('Dueña b');
});
