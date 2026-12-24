<?php

use App\Domain\Inbox\Quality\QualityRules;
use App\Domain\Inbox\Quality\ScorePeople;
use App\Domain\Inbox\Support\InboxCursor;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationTopic;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Tests\Support\TeamScores;

/*
 * «Métricas → Calidad» (0.88.0, `TeamQuality`, `ScoreCards` y `ScoreFeedback`, hub/CLAUDE.md §4): las notas, los comentarios y las personas de
 * un negocio nunca salen en otro, tampoco los de alguien que atiende en los dos; y cada rol puede lo suyo.
 */
uses(TeamScores::class);

beforeEach(function () {
    $this->travelTo($this->day());
    // Laura atiende en los dos negocios.
    $this->laura = $this->userWith2fa(['name' => 'Laura Restrepo']);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa(['name' => "Dueño {$k}"]);
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->users()->attach($this->laura->id, ['role' => WorkspaceRole::Agent->value]);
        $account = app(CurrentWorkspace::class)->run($ws, fn () => ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "300{$k}", 'config' => ['phone_number_id' => "300{$k}", 'access_token' => 'EAAB-prueba']]))->id;
        $score = $this->attended($this->laura, $k === 'a' ? 2 : 5, ['topic' => "Tema {$k}"], $ws, $account);
        $this->letPeopleSee(true, $ws);
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws->refresh(), 'account' => $account, 'score' => $score, 'api' => "/api/w/{$ws->publicId()}/inbox/quality",
            'topic' => app(CurrentWorkspace::class)->run($ws, fn () => ConversationTopic::query()->sole())];
    }
});

/** Lo que se puede hacer con una nota: [método, ruta, cuerpo]. */
function tqtActions(string $api, string $score): array
{
    $url = "{$api}/scores/{$score}";

    return ['ver' => ['GET', $url, []], 'comentar' => ['PUT', "{$url}/comment", ['text' => 'Hola']], 'quitar el comentario' => ['DELETE', "{$url}/comment", []], 'contestar' => ['PUT', "{$url}/reply", ['text' => 'Listo']],
        'no cuenta' => ['PUT', "{$url}/counted", ['counted' => false]], 'pedir que la revisen' => ['POST', "{$url}/recheck", []], 'dejarla igual' => ['POST', "{$url}/recheck/keep", []]];
}

it('la nota de otro negocio no se ve ni se toca, ni desde el suyo ni con su ID en el propio', function () {
    [$a, $b] = [$this->a, $this->b];
    $before = DB::table('ai_conversation_scores')->orderBy('id')->get()->all();
    foreach ([$b->owner, $this->laura] as $who) {
        foreach (tqtActions($b->api, $a->score->publicId()) as $what => [$method, $url, $body]) {
            $status = $this->actingAs($who)->json($method, $url, $body)->status();
            expect(in_array($status, [403, 404], true))->toBeTrue("{$what}: {$status}");
        }
    }
    // El dueño de B, sobre la dirección de A.
    foreach ([...tqtActions($a->api, $a->score->publicId()), ['GET', $a->api, []], ['GET', "{$a->api}/comments", []], ['PUT', "{$a->api}/settings", ['people_see' => false]],
        ['GET', "{$a->api}/people/{$this->laura->publicId()}/chats", []]] as [$method, $url, $body]) {
        $this->actingAs($b->owner)->json($method, $url, $body)->assertNotFound();
    }
    expect(DB::table('ai_conversation_scores')->orderBy('id')->get()->all())->toEqual($before)->and(QualityRules::peopleSee($a->ws->refresh()))->toBeTrue();
});

it('quien atiende en dos negocios tiene en cada uno lo de ese', function () {
    foreach (['a' => 2, 'b' => 5] as $k => $score) {
        $t = $this->{$k};
        $this->actingAs($t->owner);
        expect($this->getJson($t->api)->assertOk()->json('data.people'))->toHaveCount(1);
        $rows = $this->getJson("{$t->api}/people/{$this->laura->publicId()}/chats")->assertOk()->json('data');
        expect(array_column($rows, 'id'))->toBe([$t->score->publicId()])->and($rows[0])->toMatchArray(['score' => $score, 'topic' => "Tema {$k}"]);
        $this->putJson("{$t->api}/scores/{$t->score->publicId()}/comment", ['text' => "De la tienda {$k}"])->assertOk();
    }
    foreach (['a', 'b'] as $k) {
        $mine = $this->actingAs($this->laura)->getJson("{$this->{$k}->api}/comments")->assertOk()->json('data');
        expect($mine)->toHaveCount(1)->and($mine[0]['comment']['text'])->toBe("De la tienda {$k}");
    }
    // El aviso de cada uno queda en su negocio.
    foreach (['a', 'b'] as $k) {
        $url = app(CurrentWorkspace::class)->run($this->{$k}->ws, fn () => Notice::query()->where('user_id', $this->laura->id)->sole())->url;
        expect($url)->toContain($this->{$k}->ws->publicId())->toContain($this->{$k}->score->publicId());
    }
});

it('ni el tema ni la página de otro negocio traen nada suyo', function () {
    [$a, $b] = [$this->a, $this->b];
    $url = "{$b->api}/people/{$this->laura->publicId()}/chats";
    $this->actingAs($b->owner)->getJson("{$url}?topic={$a->topic->publicId()}")->assertOk()->assertJsonPath('data', []);
    $cursor = urlencode(InboxCursor::encode(now()->addDay(), $a->score->publicId()));
    expect($this->getJson("{$url}?before={$cursor}")->assertOk()->json('data.*.id'))->toBe([$b->score->publicId()]);
    // Alguien que no está en ese negocio no tiene chats ahí.
    $this->getJson("{$b->api}/people/{$a->owner->publicId()}/chats")->assertOk()->assertJsonPath('data', []);
});

it('completar las notas de un negocio no toca las de otro ni cruza quién escribió', function () {
    DB::table('ai_conversation_scores')->update(['user_id' => null, 'people_at' => null]);
    // Pedir las de B con el ID de una de A no hace nada.
    ScorePeople::complete($this->b->ws->id, [$this->a->score->id]);
    expect(DB::table('ai_conversation_scores')->whereNotNull('people_at')->count())->toBe(0);
    expect(ScorePeople::old(100, $this->a->ws->id))->toBe(1);
    expect(DB::table('ai_conversation_scores')->whereNotNull('people_at')->pluck('workspace_id')->all())->toBe([$this->a->ws->id]);
});

it('cada rol puede lo suyo', function () {
    $a = $this->a;
    $manages = ['ver' => 200, 'comentar' => 200, 'quitar el comentario' => 200, 'contestar' => 409, 'no cuenta' => 200, 'pedir que la revisen' => 403, 'dejarla igual' => 409];
    $nothing = ['ver' => 404, 'comentar' => 403, 'quitar el comentario' => 403, 'contestar' => 404, 'no cuenta' => 403, 'pedir que la revisen' => 404, 'dejarla igual' => 403];
    $expected = [
        WorkspaceRole::Owner->value => $manages, WorkspaceRole::Admin->value => $manages,
        WorkspaceRole::Marketing->value => $nothing, WorkspaceRole::Agent->value => $nothing,
        WorkspaceRole::Viewer->value => array_fill_keys(array_keys($nothing), 403),
    ];
    foreach ($expected as $role => $statuses) {
        $who = $role === 'owner' ? $a->owner : $this->addMember($a->ws, WorkspaceRole::from($role), true);
        $got = [];
        foreach (tqtActions($a->api, $a->score->publicId()) as $what => [$method, $url, $body]) {
            $got[$what] = $this->actingAs($who)->json($method, $url, $body)->status();
        }
        expect($got)->toBe($statuses, $role);
        $this->getJson($a->api)->assertStatus($role === 'viewer' ? 403 : 200);
        $this->getJson("{$a->api}/people/{$this->laura->publicId()}/chats")->assertStatus(match ($role) {
            'owner', 'admin' => 200, 'viewer' => 403, default => 404,
        });
        $this->putJson("{$a->api}/settings", ['people_see' => true])->assertStatus($role === 'owner' ? 200 : 403);
        ConversationScore::withoutWorkspaceScope()->whereKey($a->score->id)->update(['excluded_by' => null, 'excluded_at' => null, 'recheck' => null]);
    }
    // La persona de la nota: la ve, la contesta si le comentaron y pide que la revisen. Lo demás es de quien administra.
    $got = [];
    foreach (tqtActions($a->api, $a->score->publicId()) as $what => [$method, $url, $body]) {
        $got[$what] = $this->actingAs($this->laura)->json($method, $url, $body)->status();
    }
    expect($got)->toBe(['ver' => 200, 'comentar' => 403, 'quitar el comentario' => 403, 'contestar' => 409, 'no cuenta' => 403, 'pedir que la revisen' => 200, 'dejarla igual' => 403]);
});
