<?php

use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Messaging\Comments\Actions\PollLinkedInComments;
use App\Domain\Messaging\Comments\Jobs\PollLinkedInCommentsJob;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Comments\Support\LinkedInPageAccount;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * Los comentarios de la página de LinkedIn (0.66.0; hub/CLAUDE.md §4) no cruzan negocios: la misma página conectada en
 * dos espacios de trabajo es una cuenta en cada uno, cada consulta usa el token de su conexión y guarda en su cuenta, y
 * nadie lista, contesta, oculta, marca ni cambia la IA de un comentario o una cuenta ajena, ni por la URL del otro ni
 * por la propia. El comando con `--workspace` solo encola lo de ese negocio. Prefijo: «lct».
 */

const LCT_ORG = 'urn:li:organization:2414183';

beforeEach(function () {
    config([
        'igr-connections.linkedin.client_id' => '86abc123xyz',
        'igr-connections.linkedin.client_secret' => 'li-secret-de-prueba',
        'igr-connections.linkedin.api_url' => 'https://api.linkedin.test/rest',
    ]);
    $this->tokens = [];
    Http::fake(['api.linkedin.test/*' => function (Request $r) {
        $this->tokens[] = $r->header('Authorization')[0] ?? null;
        $path = rawurldecode((string) parse_url($r->url(), PHP_URL_PATH));
        if (str_ends_with($path, '/organizationalEntityNotifications')) {
            return Http::response(['elements' => [[
                'action' => 'COMMENT', 'sourcePost' => 'urn:li:share:7100', 'generatedActivity' => 'urn:li:comment:(urn:li:activity:7100,501)',
                'lastModifiedAt' => now()->subMinutes(5)->getTimestampMs(), 'organizationalEntity' => LCT_ORG,
            ]]]);
        }
        if (str_ends_with($path, '/comments/501')) {
            return Http::response(['actor' => 'urn:li:person:abc123', 'message' => ['text' => '¿Tienen cupos?'],
                'created' => ['time' => now()->subMinutes(5)->getTimestampMs()], 'object' => 'urn:li:share:7100']);
        }

        return Http::response(['commentary' => 'Agenda abierta.']);
    }]);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $connection = app(CurrentWorkspace::class)->run($ws, fn () => OAuthConnection::query()->create([
            'workspace_id' => $ws->id, 'provider' => 'linkedin', 'subject' => "li-{$k}", 'status' => 'active', 'account_name' => "Cuenta {$k}",
            'scopes' => ['r_organization_admin', 'r_organization_social_feed', 'w_organization_social_feed', 'rw_organization_admin', 'r_organization_social'],
            'credentials' => ['access_token' => "AQV-{$k}", 'refresh_token' => "AQX-{$k}"], 'expires_at' => now()->addDays(50),
            'assets' => ['linkedin' => ['ad_accounts' => [], 'pages' => [['id' => '2414183', 'urn' => LCT_ORG, 'name' => 'Consultores Andinos']], 'page' => LCT_ORG]],
        ]));
        $page = LinkedInPageAccount::sync($connection) ?? throw new RuntimeException('sin cuenta');
        $this->{$k} = compact('owner', 'ws', 'page');
    }
    // Solo B consulta: el comentario es de B.
    app(CurrentWorkspace::class)->run($this->b['ws'], fn () => app(PollLinkedInComments::class)->handle($this->b['page']));
    $this->bComment = app(CurrentWorkspace::class)->run($this->b['ws'], fn () => SocialComment::query()->sole());
});

it('la misma página en dos negocios es una cuenta en cada uno y la consulta usa el token de su conexión', function () {
    expect($this->a['page']->id)->not->toBe($this->b['page']->id)
        ->and($this->a['page']->workspace_id)->toBe($this->a['ws']->id)->and($this->b['page']->workspace_id)->toBe($this->b['ws']->id)
        ->and(array_unique(array_filter($this->tokens)))->toBe(['Bearer AQV-b'])
        ->and($this->bComment->channel_account_id)->toBe($this->b['page']->id)
        ->and(SocialComment::withoutWorkspaceScope()->where('workspace_id', $this->a['ws']->id)->count())->toBe(0);

    $list = $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->a['ws']->publicId()}/inbox/comments?status=all&network=linkedin")->assertOk();
    expect($list->json('data'))->toBe([])
        ->and(collect($list->json('meta.accounts'))->pluck('id')->all())->toBe([$this->a['page']->publicId()]);
    $other = $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->a['ws']->publicId()}/inbox/comments?status=all&account={$this->b['page']->publicId()}")->assertOk();
    expect($other->json('data'))->toBe([]);
});

it('no deja actuar sobre un comentario ni la IA de una cuenta de LinkedIn de otro negocio', function () {
    $this->tokens = [];
    foreach ([$this->a['ws']->publicId(), $this->b['ws']->publicId()] as $ws) {
        $base = "/api/w/{$ws}/inbox/comments/{$this->bComment->publicId()}";
        $as = $this->actingAs($this->a['owner']);
        $as->postJson("{$base}/reply", ['text' => 'Hola'])->assertNotFound();
        $as->postJson("{$base}/hide", ['hidden' => true])->assertNotFound();
        $as->postJson("{$base}/status", ['status' => 'done'])->assertNotFound();
        $as->postJson("{$base}/draft", ['mode' => 'public'])->assertNotFound();
        $as->getJson("/api/w/{$ws}/channels/{$this->b['page']->publicId()}/comment-ai")->assertNotFound();
        $as->putJson("/api/w/{$ws}/channels/{$this->b['page']->publicId()}/comment-ai", [
            'enabled' => true, 'public' => 'auto', 'private' => 'off', 'private_scope' => 'interest', 'private_intents' => [],
            'private_keywords' => [], 'hide_spam' => false, 'instructions' => '',
        ])->assertNotFound();
    }
    expect($this->tokens)->toBe([]);
    $b = app(CurrentWorkspace::class)->run($this->b['ws'], fn () => SocialComment::query()->findOrFail($this->bComment->id));
    expect($b->status)->toBe(SocialComment::OPEN)->and($b->replied_at)->toBeNull();
    $page = app(CurrentWorkspace::class)->run($this->b['ws'], fn () => ChannelAccount::query()->findOrFail($this->b['page']->id));
    expect($page->config['comment_ai'] ?? null)->toBeNull();
});

it('el comando con --workspace solo encola la página de ese negocio', function () {
    Queue::fake([PollLinkedInCommentsJob::class]);
    $this->artisan('igr:linkedin:comments', ['--workspace' => [$this->a['ws']->publicId()]])->assertSuccessful();
    Queue::assertPushed(PollLinkedInCommentsJob::class, 1);
    Queue::assertPushed(PollLinkedInCommentsJob::class, fn (PollLinkedInCommentsJob $job) => $job->accountId === $this->a['page']->id && $job->workspaceId() === $this->a['ws']->id);
});
