<?php

use App\Domain\Services\Leads\Assistant\MorningDigest;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadAssistantMark;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/LeadsHelpers.php';

/*
 * «Hoy» con muchos leads abiertos (0.84.0, K19 y K22): antes miraba solo los 1.000 con actividad más reciente, y se perdían
 * justo los olvidados; y mandaba 60 en total, así que un motivo podía decir 73 y no dejar llegar a ellos.
 */

beforeEach(function () {
    leadsSetUp($this);
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00', 'America/Bogota'));
    $this->ana = leadsContact($this);
    $this->today = "/api/w/{$this->ws->publicId()}/leads/today";
});

/** @param array<string, mixed> $attrs */
function manyLead($test, array $attrs = []): array
{
    return $attrs + ['id' => (string) Str::ulid(), 'workspace_id' => $test->ws->id, 'contact_id' => $test->ana->id, 'origin' => 'whatsapp', 'stage' => 'new', 'score' => 10,
        'temperature' => 'cold', 'created_at' => now()->subDays(30), 'updated_at' => now(), 'last_activity_at' => now()->subHours(2), 'stage_changed_at' => now()->subDays(1),
        'next_step' => null, 'next_step_at' => null, 'first_response_at' => now()->subDays(29)];
}

/** @param list<array<string, mixed>> $rows */
function manyInsert(array $rows): void
{
    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('leads')->insert($chunk);
    }
}

it('con más de mil leads abiertos sigue avisando de los olvidados', function () {
    $next = manyLead($this, ['next_step' => 'Llamar para cerrar', 'next_step_at' => now()->addHours(2), 'last_activity_at' => now()->subDays(6), 'stage_changed_at' => now()->subDays(6)]);
    $hot = manyLead($this, ['temperature' => 'hot', 'first_response_at' => null, 'last_activity_at' => now()->subDays(5)]);
    $stale = manyLead($this, ['last_activity_at' => now()->subDays(20), 'stage_changed_at' => now()->subDays(20)]);
    manyInsert([$next, $hot, $stale, ...array_map(fn () => manyLead($this), range(1, 1100))]);

    $res = $this->actingAs($this->owner)->getJson($this->today)->assertOk();
    expect($res->json('counts'))->toMatchArray(['first_contact' => 1, 'next_step' => 1, 'stale' => 1])
        ->and(collect($res->json('items'))->pluck('lead.id')->all())->toBe(['ld_'.$hot['id'], 'ld_'.$next['id'], 'ld_'.$stale['id']]);
});

it('cada motivo trae los suyos: el conteo es el real y se puede llegar a todos', function () {
    $stale = array_map(fn (int $i) => manyLead($this, ['last_activity_at' => now()->subDays(20 + $i), 'stage_changed_at' => now()->subDays(20 + $i)]), range(1, 73));
    $next = array_map(fn (int $i) => manyLead($this, ['next_step' => "Paso {$i}", 'next_step_at' => now()->subMinutes($i)]), range(1, 70));
    manyInsert([...$stale, ...$next]);

    // Todos los motivos: los primeros de cada uno, no 60 en total.
    $all = $this->actingAs($this->owner)->getJson($this->today)->assertOk();
    expect($all->json('counts'))->toMatchArray(['next_step' => 70, 'stale' => 73])
        ->and(collect($all->json('items'))->countBy('kind')->all())->toBe(['next_step' => 10, 'stale' => 10])
        // Lo más viejo primero, menos los quietos: ahí van primero los que se quietaron hace poco.
        ->and($all->json('items.0.lead.next_step'))->toBe('Paso 70')
        ->and($all->json('items.10.days'))->toBe(21);

    // Un motivo, hasta donde se pida.
    $one = $this->actingAs($this->owner)->getJson($this->today.'?kind=stale&limit=100')->assertOk();
    expect($one->json('counts'))->toBe($all->json('counts'))
        ->and(collect($one->json('items'))->pluck('lead.id')->unique()->count())->toBe(73)
        ->and(collect($one->json('items'))->pluck('kind')->unique()->all())->toBe(['stale'])
        ->and($one->json('items.0.days'))->toBe(21)
        ->and($one->json('items.72.days'))->toBe(93);
    $this->actingAs($this->owner)->getJson($this->today.'?kind=stale&limit=5')->assertOk()->assertJsonCount(5, 'items')->assertJsonPath('counts.stale', 73);
    $this->actingAs($this->owner)->getJson($this->today.'?kind=inventado')->assertUnprocessable();
    $this->actingAs($this->owner)->getJson($this->today.'?kind=stale&limit=5000')->assertUnprocessable();
});

it('entre los calientes sin contactar, el que acaba de llegar va primero', function () {
    $old = array_map(fn (int $i) => manyLead($this, ['temperature' => 'hot', 'first_response_at' => null, 'created_at' => now()->subDays(20 + $i)]), range(1, 12));
    $new = manyLead($this, ['temperature' => 'hot', 'first_response_at' => null, 'created_at' => now()->subMinutes(5)]);
    manyInsert([...$old, $new]);

    $res = $this->actingAs($this->owner)->getJson($this->today)->assertOk();
    // Con el más viejo primero, el de hoy quedaba de último y ni siquiera venía en la lista.
    expect($res->json('counts.first_contact'))->toBe(13)->and($res->json('items.0.lead.id'))->toBe('ld_'.$new['id']);
});

it('lo que se marcó hecho o se pospuso no cuenta, y vuelve en su fecha', function () {
    manyInsert(array_map(fn (int $i) => manyLead($this, ['last_activity_at' => now()->subDays(20 + $i), 'stage_changed_at' => now()->subDays(20 + $i)]), range(1, 15)));
    $keys = collect($this->actingAs($this->owner)->getJson($this->today)->json('items'))->pluck('key');
    $this->actingAs($this->owner)->postJson($this->today.'/done', ['key' => $keys[0]])->assertOk();
    $this->actingAs($this->owner)->postJson($this->today.'/snooze', ['key' => $keys[1], 'days' => 1])->assertOk();

    $res = $this->actingAs($this->owner)->getJson($this->today)->assertOk();
    expect($res->json('counts.stale'))->toBe(13)->and($res->json('items.0.key'))->toBe($keys[2])->and($res->json('items'))->toHaveCount(10);

    $this->travel(1)->days();
    expect($this->actingAs($this->owner)->getJson($this->today)->json('counts.stale'))->toBe(14);
});

it('el interés que dijo en el chat también cuenta, sin abrir la ficha cifrada de cada lead', function () {
    $said = leadsRun($this, fn () => Lead::query()->forceCreate(manyLead($this, ['first_response_at' => null, 'brief' => ['temperature' => ['value' => 'hot', 'by' => 'ai']]])));
    expect($said->fresh()->brief_temperature)->toBe('hot');
    expect($this->actingAs($this->owner)->getJson($this->today)->json('counts.first_contact'))->toBe(1);

    // Si la persona lo corrige en la ficha, cambia enseguida.
    $this->actingAs($this->owner)->patchJson("/api/w/{$this->ws->publicId()}/leads/{$said->publicId()}/brief", ['temperature' => 'cold'])->assertOk();
    expect($this->actingAs($this->owner)->getJson($this->today)->json('counts.first_contact'))->toBe(0);
});

it('al actualizar, los leads que ya tenían ficha quedan con su interés a la mano', function () {
    $brief = fn (string $value) => Crypt::encryptString((string) json_encode(['temperature' => ['value' => $value, 'by' => 'ai'], 'need' => ['value' => 'Pintar', 'by' => 'ai']]));
    $rows = [manyLead($this, ['brief' => $brief('hot'), 'first_response_at' => null]), manyLead($this, ['brief' => $brief('warm')]), manyLead($this, ['brief' => 'dañada']), manyLead($this, ['brief' => null])];
    foreach ($rows as $row) {
        DB::table('leads')->insert($row);
    }
    $migration = require database_path('migrations/2027_11_09_840504_add_brief_temperature_to_leads.php');
    $migration->up();
    expect(array_map(fn (array $r) => DB::table('leads')->where('id', $r['id'])->value('brief_temperature'), $rows))->toBe(['hot', 'warm', null, null])
        ->and(LeadBrief::value(leadsRun($this, fn () => Lead::query()->find($rows[0]['id'])->brief), 'need'))->toBe('Pintar');
    $migration->up(); // otra vez no falla ni cambia nada
    expect($this->actingAs($this->owner)->getJson($this->today)->json('counts.first_contact'))->toBe(1);
});

it('el resumen de la mañana y el Inicio dicen el número real', function () {
    manyInsert(array_map(fn () => manyLead($this, ['last_activity_at' => now()->subDays(20), 'stage_changed_at' => now()->subDays(20)]), range(1, 75)));
    $counts = $this->actingAs($this->owner)->getJson($this->today)->json('counts');
    expect(MorningDigest::text($this->owner, $counts))->toContain('75 leads quietos');
});

it('con 5.000 leads y muchas marcas responde rápido', function () {
    $rows = array_map(fn (int $i) => manyLead($this, $i % 2 === 0 ? ['last_activity_at' => now()->subDays(20), 'stage_changed_at' => now()->subDays(20)] : []), range(1, 5000));
    manyInsert($rows);
    $marks = [];
    foreach (array_slice(array_values(array_filter($rows, fn (array $r) => $r['stage_changed_at']->lessThan(now()->subDays(10)))), 0, 1000) as $r) {
        $marks[] = ['workspace_id' => $this->ws->id, 'item_key' => 'stale:ld_'.$r['id'].':'.$r['stage_changed_at']->getTimestamp(), 'lead_id' => $r['id'], 'status' => 'done', 'created_at' => now(), 'updated_at' => now()];
    }
    foreach (array_chunk($marks, 500) as $chunk) {
        LeadAssistantMark::withoutWorkspaceScope()->insert($chunk);
    }
    $this->actingAs($this->owner)->getJson($this->today)->assertOk();
    DB::enableQueryLog();
    $t = microtime(true);
    $res = $this->actingAs($this->owner)->getJson($this->today)->assertOk();
    $ms = (int) round((microtime(true) - $t) * 1000);
    if (getenv('IGR_MEDIR')) {
        fwrite(STDERR, "\nHoy con 5.000 leads abiertos: {$ms} ms, ".count(DB::getQueryLog()).' consultas, '.strlen((string) $res->getContent())." bytes\n");
    }
    expect($res->json('counts.stale'))->toBe(1500)->and(count(DB::getQueryLog()))->toBeLessThan(30);
});
