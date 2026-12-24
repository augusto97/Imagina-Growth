<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\MentionInNote;
use App\Domain\Inbox\Outcomes\CloseOutcomes;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * «Cómo terminaron los chats» (0.88.0, docs/diseno/equipo-en-orden.md §4). Lo que más importa: cada cifra abre exactamente esos chats, por
 * resultado, persona, canal y periodo, para quien ve todo y para quien solo ve los suyos, y en la descarga son las mismas.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota')); // martes
    $this->laura = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->laura->forceFill(['name' => 'Laura Gómez'])->save();
    $this->mateo = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->mateo->forceFill(['name' => 'Mateo Ruiz'])->save();
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->in = fn (callable $cb) => app(CurrentWorkspace::class)->run($this->ws, $cb);
    $this->fb = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'messenger', 'provider' => 'meta_cloud', 'display_name' => 'Página', 'status' => 'active', 'external_id' => '9999', 'config' => []]));
});

/** Un chat cerrado así, por esa persona, hace tantos días y a esa hora del negocio. */
function endedChat($test, string $name, ?string $outcome, string $by, int $days, array $with = [], string $time = '15:00'): Conversation
{
    return ($test->in)(function () use ($test, $name, $outcome, $by, $days, $with, $time) {
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => $name, 'country' => 'CO', 'relationship' => $with['relationship'] ?? null]);
        unset($with['relationship']);
        $at = CarbonImmutable::parse(CarbonImmutable::now('America/Bogota')->subDays($days)->toDateString().' '.$time, 'America/Bogota')->utc();
        $c = Conversation::query()->create($with + ['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id, 'status' => 'closed', 'ai_mode' => 'off', 'last_message_at' => $at]);
        $c->forceFill(['outcome' => $outcome, 'outcome_at' => $at, 'outcome_by' => $by])->save();

        return $c;
    });
}

function endedStats($test, User $as, string $query): array
{
    return $test->actingAs($as)->getJson("{$test->api}/outcomes/stats?{$query}")->assertOk()->json();
}

/** @return list<string> los chats que abre una cifra, ordenados */
function endedList($test, User $as, array $filters): array
{
    $ids = [];
    $before = '';
    do {
        $page = $test->actingAs($as)->getJson("{$test->api}/conversations?".http_build_query(['view' => 'all', 'status' => 'all'] + $filters + ($before !== '' ? ['before' => $before] : [])))->assertOk()->json();
        array_push($ids, ...array_column($page['data'], 'id'));
        $before = (string) ($page['next_before'] ?? '');
    } while ($before !== '');
    sort($ids);

    return $ids;
}

/** Los de siempre: de dos personas, la IA y la inactividad, por dos canales, en dos meses. */
function endedMix($test): void
{
    $own = ['assignee_id' => $test->laura->id];
    endedChat($test, 'Uno', 'sold', $test->laura->id, 1, $own);
    endedChat($test, 'Dos', 'sold', $test->laura->id, 2, $own + ['channel_account_id' => $test->fb->id]);
    endedChat($test, 'Tres', 'expensive', $test->laura->id, 3, $own + ['status' => 'open']); // volvió a escribir: su último cierre sigue contando
    endedChat($test, 'Cuatro', null, $test->mateo->id, 4, ['assignee_id' => $test->mateo->id]);
    endedChat($test, 'Cinco', 'expensive', $test->mateo->id, 5, ['assignee_id' => $test->mateo->id]);
    endedChat($test, 'Seis', 'no_reply', 'system', 6);
    endedChat($test, 'Siete', 'resolved', 'ai', 6, ['channel_account_id' => $test->fb->id]);
    endedChat($test, 'Viejo', 'sold', $test->laura->id, 45, $own);
    // No cuentan: la familia, uno abierto que nunca se cerró y uno cerrado antes de que se preguntara.
    endedChat($test, 'Mamá', 'sold', $test->laura->id, 2, $own + ['relationship' => 'personal']);
    ($test->in)(function () use ($test) {
        foreach (['Abierto' => 'open', 'Cerrado antes' => 'closed'] as $name => $status) {
            $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => $name, 'country' => 'CO']);
            Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id, 'status' => $status, 'last_message_at' => now()->subDay()]);
        }
    });
}

it('cada cifra abre exactamente esos chats: por resultado, persona, canal y periodo', function () {
    endedMix($this);
    foreach ([$this->owner, $this->laura, $this->mateo] as $who) {
        foreach (['days=7', 'days=30', 'from=2026-10-01&to=2026-11-14', 'from=2026-11-12&to=2026-11-12'] as $period) {
            $s = endedStats($this, $who, $period);
            $dates = ['closed_from' => $s['from'], 'closed_to' => $s['to']];
            $sum = fn (?array $only = null): int => array_sum(array_column(array_filter($s['cells'], fn (array $c) => $only === null || array_intersect_assoc($only, $c) === $only), 'chats'));
            expect(endedList($this, $who, $dates))->toHaveCount($s['total'])->and($sum())->toBe($s['total']);
            foreach ($s['cells'] as $cell) {
                $filters = $dates + ['outcome' => $cell['outcome'] ?? 'none', 'closed_by' => $cell['by'], 'channel' => $cell['channel']];
                expect(endedList($this, $who, $filters))->toHaveCount($cell['chats'], json_encode([$who->name, $period, $cell]));
            }
            foreach ($s['people'] as $p) {
                expect(endedList($this, $who, $dates + ['closed_by' => $p['id']]))->toHaveCount($sum(['by' => $p['id']]));
            }
            foreach ($s['channels'] as $channel) {
                expect(endedList($this, $who, $dates + ['channel' => $channel]))->toHaveCount($sum(['channel' => $channel]));
            }
        }
    }
});

it('quien ve todo ve a todos; quien solo ve los suyos, solo los suyos', function () {
    endedMix($this);
    $all = endedStats($this, $this->owner, 'days=30');
    expect($all['total'])->toBe(7)->and($all['people'])->toBe([['id' => $this->laura->publicId(), 'name' => 'Laura Gómez'], ['id' => $this->mateo->publicId(), 'name' => 'Mateo Ruiz'], ['id' => 'ai', 'name' => null], ['id' => 'system', 'name' => null]])
        ->and($all['channels'])->toBe(['whatsapp', 'messenger'])
        ->and(array_column($all['outcomes'], 'key'))->toBe(['sold', 'quoted', 'resolved', 'expensive', 'unavailable', 'no_reply']);
    $own = endedStats($this, $this->laura, 'days=30');
    expect($own['total'])->toBe(3)->and(array_column($own['people'], 'id'))->toBe([$this->laura->publicId()]);
    // Que la hayan nombrado en un chat de otro no lo vuelve suyo: ni en la cifra ni en la lista que abre.
    ($this->in)(function () {
        $chat = Conversation::query()->where('assignee_id', $this->mateo->id)->where('outcome', 'expensive')->sole();
        app(MentionInNote::class)->handle($chat, '@Laura Gómez mira', $this->mateo->id);
    });
    expect(endedStats($this, $this->laura, 'days=30')['total'])->toBe(3)->and(endedList($this, $this->laura, ['outcome' => 'expensive']))->toHaveCount(1);
});

it('dice desde cuándo se cuenta: lo que se cerró antes no dice cómo terminó', function () {
    expect(endedStats($this, $this->owner, 'days=30')['since'])->toBeNull();
    endedChat($this, 'Primero', 'sold', $this->laura->id, 12, [], '23:30'); // en UTC ya es el día siguiente
    endedChat($this, 'Segundo', null, $this->mateo->id, 3);
    foreach ([$this->owner, $this->mateo] as $who) {
        expect(endedStats($this, $who, 'days=7')['since'])->toBe('2026-11-05');
    }
});

it('el periodo va por días del negocio, con el último incluido', function () {
    endedChat($this, 'Tarde', 'sold', $this->laura->id, 1, [], '23:30'); // en UTC ya es el día siguiente
    endedChat($this, 'Temprano', 'sold', $this->laura->id, 1, [], '00:10');
    expect(endedStats($this, $this->owner, 'from=2026-11-16&to=2026-11-16')['total'])->toBe(2)
        ->and(endedStats($this, $this->owner, 'from=2026-11-17&to=2026-11-17')['total'])->toBe(0)
        ->and(endedList($this, $this->owner, ['closed_from' => '2026-11-16', 'closed_to' => '2026-11-16']))->toHaveCount(2);
    $this->actingAs($this->owner)->getJson("{$this->api}/outcomes/stats?from=2024-01-01&to=2026-01-01")->assertStatus(422)->assertJsonValidationErrors('from');
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations?closed_by=laura")->assertStatus(422);
});

it('un resultado archivado conserva sus cifras y se puede seguir abriendo', function () {
    endedMix($this);
    $list = array_values(array_diff(array_keys(CloseOutcomes::FACTORY), ['expensive', 'unavailable']));
    $this->actingAs($this->owner)->putJson("{$this->api}/outcomes", ['mode' => 'ask', 'outcomes' => array_map(fn (string $k) => ['key' => $k], $list)])->assertOk();
    $s = endedStats($this, $this->owner, 'days=30');
    expect(collect($s['outcomes'])->firstWhere('key', 'expensive'))->toMatchArray(['name' => 'Muy caro', 'archived' => true])
        // Archivado y sin chats en el periodo no estorba.
        ->and(array_column($s['outcomes'], 'key'))->not->toContain('unavailable')
        ->and($s['total'])->toBe(7)->and(endedList($this, $this->owner, ['outcome' => 'expensive']))->toHaveCount(2);
});

it('la descarga trae las mismas cifras, por resultado y por persona y canal', function () {
    endedMix($this);
    $download = fn (User $as): array => array_map(fn (string $line) => str_getcsv($line, ',', '"', ''),
        explode("\n", str_replace("\r", '', $this->actingAs($as)->get("{$this->api}/metrics/export?days=30")->assertOk()->streamedContent())));
    $rows = $download($this->owner);
    $of = fn (string $first): array => array_values(array_filter($rows, fn (array $r) => ($r[0] ?? '') === $first));
    expect($of('Vendido')[0])->toBe(['Vendido', '2', '28.6'])->and($of('Muy caro')[0][1])->toBe('2')->and($of('Sin resultado')[0][1])->toBe('1')
        ->and($of('Quién lo cerró')[0])->toBe(['Quién lo cerró', 'Canal', 'Vendido', 'Cotizado', 'Resuelto', 'Muy caro', 'No lo tenemos', 'No respondió', 'Sin resultado', 'Chats'])
        ->and(array_values(array_filter($rows, fn (array $r) => ($r[0] ?? '') === 'Laura Gómez' && in_array($r[1] ?? '', ['WhatsApp', 'Messenger'], true))))->toBe([
            ['Laura Gómez', 'WhatsApp', '1', '0', '0', '1', '0', '0', '0', '2'], ['Laura Gómez', 'Messenger', '1', '0', '0', '0', '0', '0', '0', '1']])
        ->and($of('Por inactividad')[0])->toBe(['Por inactividad', 'WhatsApp', '0', '0', '0', '0', '0', '1', '0', '1']);
    // Quien solo ve los suyos descarga los suyos.
    $closed = fn (array $rows): array => array_values(array_filter($rows, fn (array $r) => in_array($r[1] ?? '', ['WhatsApp', 'Messenger'], true) && count($r) === 10));
    expect($closed($download($this->mateo)))->toBe([['Mateo Ruiz', 'WhatsApp', '0', '0', '0', '1', '0', '0', '1', '2']]);
});

it('«Cómo terminaron los chats» cuesta las mismas consultas con pocos que con muchos', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        endedStats($this, $this->owner, 'days=30');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    endedMix($this);
    $count(); // la primera petición carga lo que después ya está
    $few = $count();
    foreach (range(1, 12) as $i) {
        endedChat($this, "Otro {$i}", ['sold', 'quoted', 'expensive'][$i % 3], $this->addMember($this->ws, WorkspaceRole::Agent)->id, $i);
    }
    expect($count())->toBe($few);
});
