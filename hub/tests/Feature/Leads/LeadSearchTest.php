<?php

require_once __DIR__.'/LeadsHelpers.php';

use App\Domain\Contacts\Models\Contact;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Buscar leads por nombre, teléfono o correo (0.33.0, revisión de módulos K14): con el índice ciego de los contactos,
 * igual que Personas. Nunca se busca en claro ni por partes del medio de una palabra.
 */

beforeEach(function () {
    leadsSetUp($this);
    FakeAiGateway::install()->enabled = false;
    $this->base = "/api/w/{$this->ws->publicId()}/leads";
});

function leadSearchPerson($test, string $first, string $last, string $phone, array $lead = []): Lead
{
    $email = Str::lower($first).'.'.Str::random(5).'@correo.co';
    $contact = leadsContact($test, [
        'email' => $email,
        'email_bidx' => BlindIndex::email($test->ws->id, $email),
        'phone' => $phone,
        'phone_bidx' => BlindIndex::phone($test->ws->id, $phone),
        'first_name' => $first,
        'last_name' => $last,
        'name_prefix_bidx' => IdentityResolver::namePrefixes($test->ws->id, $first.' '.$last),
    ]);

    return leadsRun($test, fn () => Lead::query()->create($lead + [
        'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'stage' => 'new', 'origin' => 'whatsapp', 'score' => 30,
        'temperature' => 'warm', 'score_reasons' => [], 'source' => ['channel' => 'whatsapp'], 'last_activity_at' => now(),
    ]));
}

it('busca por el comienzo del nombre, por el teléfono escrito como sea y por el correo, en la lista y el tablero', function () {
    $ana = leadSearchPerson($this, 'Ana María', 'Ruiz', '+573001234567');
    $carlos = leadSearchPerson($this, 'Carlos', 'Gómez', '+573109876543', ['stage' => 'contacted']);
    $email = leadsRun($this, fn () => Contact::query()->findOrFail($ana->contact_id)->email);

    $ids = fn (string $q) => collect($this->actingAs($this->owner)->getJson($this->base.'?q='.urlencode($q))->assertOk()->json('data'))->pluck('id')->all();
    expect($ids('ana'))->toBe([$ana->publicId()])
        ->and($ids('ru'))->toBe([$ana->publicId()])
        ->and($ids('maría ruiz'))->toBe([$ana->publicId()])
        ->and($ids('GOMEZ'))->toBe([$carlos->publicId()])
        ->and($ids('300 123 4567'))->toBe([$ana->publicId()])
        ->and($ids('+57 310-987-6543'))->toBe([$carlos->publicId()])
        ->and($ids((string) $email))->toBe([$ana->publicId()])
        // Ni una parte del medio de una palabra ni un número incompleto: el índice ciego no lo permite.
        ->and($ids('uiz'))->toBe([])
        ->and($ids('1234'))->toBe([]);

    $board = collect($this->actingAs($this->owner)->getJson($this->base.'/board?q=carlos')->assertOk()->json('columns'))->keyBy('key');
    expect($board['new']['count'])->toBe(0)->and($board['contacted']['count'])->toBe(1)
        ->and($board['contacted']['leads'][0]['id'])->toBe($carlos->publicId());

    // El tablero muestra los ganados de 30 días (0.81.0), pero buscar a alguien encuentra también lo que se cerró antes.
    leadSearchPerson($this, 'Marta', 'Díaz', '+573205551122', ['stage' => 'won', 'won_at' => now()->subYear()]);
    $found = $this->actingAs($this->owner)->getJson($this->base.'/board?q=marta')->assertOk();
    expect(collect($found->json('columns'))->firstWhere('key', 'won')['count'])->toBe(1)->and($found->json('closed'))->toBe('all');
});

it('nunca busca en claro: la consulta solo lleva las llaves del índice ciego', function () {
    leadSearchPerson($this, 'Valentina', 'Ríos', '+573001112233');
    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($this->owner)->getJson($this->base.'?q=valentina')->assertOk()->assertJsonCount(1, 'data');
    $log = collect(DB::getQueryLog());
    DB::disableQueryLog();

    $sql = $log->map(fn (array $q) => $q['query'].' '.json_encode($q['bindings']))->implode("\n");
    expect(Str::lower($sql))->not->toContain('valentina')->and($sql)->toContain('name_prefix_bidx');
});

it('el agente solo encuentra sus leads aunque busque a otro', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    leadSearchPerson($this, 'Ana', 'Ruiz', '+573001234567');
    $mine = leadSearchPerson($this, 'Andrés', 'Mora', '+573004445566', ['owner_id' => $agent->id]);

    $data = $this->actingAs($agent)->getJson($this->base.'?q=an')->assertOk()->json('data');
    expect(collect($data)->pluck('id')->all())->toBe([$mine->publicId()]);
});
