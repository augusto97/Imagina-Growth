<?php

use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Messaging\Channels\Drivers\LinkedInPageDriver;
use App\Domain\Messaging\Comments\Actions\PollLinkedInComments;
use App\Domain\Messaging\Comments\AnswerCommentJob;
use App\Domain\Messaging\Comments\CommentAi;
use App\Domain\Messaging\Comments\Console\PollLinkedInCommentsCommand;
use App\Domain\Messaging\Comments\Jobs\PollLinkedInCommentsJob;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Comments\Support\CommentActionFailed;
use App\Domain\Messaging\Comments\Support\LinkedInComments;
use App\Domain\Messaging\Comments\Support\LinkedInPageAccount;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Connections\Support\ConnectionFixtures;

/*
 * Los comentarios de la página de LinkedIn en «Comentarios» (0.66.0, modulos.md M11): la página elegida en la conexión es
 * una cuenta `linkedin_page`, los avisos se consultan cada 5 minutos con cursor, la página contesta en público desde aquí
 * y la IA también, sin mensaje privado ni ocultar (LinkedIn no deja). Todo con Http::fake.
 */

uses(ConnectionFixtures::class);

const LIC_SCOPES = ['r_ads', 'r_organization_admin', 'r_marketing_leadgen_automation', 'rw_conversions', 'r_organization_social_feed', 'w_organization_social_feed', 'rw_organization_admin', 'r_organization_social'];
const LIC_ORG = 'urn:li:organization:2414183';
const LIC_POST = 'urn:li:share:7100';

beforeEach(function () {
    $this->setUpConnections();
    config([
        'igr-connections.linkedin.client_id' => '86abc123xyz',
        'igr-connections.linkedin.client_secret' => 'li-secret-de-prueba',
        'igr-connections.linkedin.api_url' => 'https://api.linkedin.test/rest',
    ]);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->notices = [];
    $this->comments = [];
    $this->li = [];
    $this->liStatus = null;
    Http::fake(['api.linkedin.test/*' => function (Request $r) {
        $path = rawurldecode((string) parse_url($r->url(), PHP_URL_PATH));
        $this->li[] = ['method' => $r->method(), 'path' => $path, 'query' => rawurldecode((string) parse_url($r->url(), PHP_URL_QUERY)), 'body' => $r->method() === 'GET' ? null : $r->data()];
        if ($this->liStatus !== null) {
            return Http::response(['message' => 'Not enough permissions to access: GET /organizationalEntityNotifications', 'status' => $this->liStatus], $this->liStatus);
        }
        if (str_ends_with($path, '/organizationalEntityNotifications')) {
            return Http::response(['elements' => $this->notices, 'paging' => ['start' => 0, 'count' => 50]]);
        }
        if ($r->method() === 'POST' && preg_match('#/socialActions/(urn:li:comment:\(.+\))/comments$#', $path) === 1) {
            return Http::response('', 201, ['x-restli-id' => '9001']);
        }
        if (preg_match('#/socialActions/[^/]+/comments/(\d+)$#', $path, $m) === 1) {
            return isset($this->comments[$m[1]]) ? Http::response($this->comments[$m[1]]) : Http::response(['status' => 404], 404);
        }
        if (str_contains($path, '/posts/')) {
            return Http::response(['commentary' => 'Abrimos la agenda de enero para asesorías.']);
        }

        return Http::response(['status' => 404], 404);
    }]);
});

function licConnection(object $test, array $scopes = LIC_SCOPES, ?string $page = LIC_ORG): OAuthConnection
{
    return ($test->in)(fn () => OAuthConnection::query()->create([
        'workspace_id' => $test->ws->id, 'provider' => 'linkedin', 'subject' => 'li-'.Str::lower(Str::random(10)), 'status' => 'active', 'account_name' => 'Consultores Ads',
        'scopes' => $scopes, 'credentials' => ['access_token' => 'AQV-acceso-linkedin', 'refresh_token' => 'AQX-refresh'], 'expires_at' => now()->addDays(50),
        'assets' => ['linkedin' => [
            'ad_accounts' => [['id' => '507404993', 'urn' => 'urn:li:sponsoredAccount:507404993', 'name' => 'Consultores Ads', 'currency' => 'COP', 'status' => 'ACTIVE', 'test' => false]],
            'pages' => [['id' => '2414183', 'urn' => LIC_ORG, 'name' => 'Consultores Andinos'], ['id' => '99', 'urn' => 'urn:li:organization:99', 'name' => 'Otra página']],
            'ad_account' => 'urn:li:sponsoredAccount:507404993', 'page' => $page,
        ]],
    ]));
}

function licAccount(object $test): ChannelAccount
{
    return LinkedInPageAccount::sync(licConnection($test)) ?? throw new RuntimeException('sin cuenta');
}

/** Un comentario de LinkedIn: su URN y lo que devuelve `socialActions/{post}/comments/{id}`. */
function licComment(object $test, string $id, string $text, string $actor = 'urn:li:person:abc123', ?string $parent = null, int $minutesAgo = 5): string
{
    $urn = "urn:li:comment:(urn:li:activity:7100,{$id})";
    $test->comments[$id] = array_filter([
        'actor' => $actor, 'message' => ['text' => $text], 'created' => ['time' => now()->subMinutes($minutesAgo)->getTimestampMs()],
        'parentComment' => $parent, 'object' => LIC_POST,
    ], fn ($v) => $v !== null);

    return $urn;
}

function licNotice(string $action, string $comment, int $minutesAgo = 5): array
{
    return ['action' => $action, 'sourcePost' => LIC_POST, 'generatedActivity' => $comment, 'lastModifiedAt' => now()->subMinutes($minutesAgo)->getTimestampMs(), 'organizationalEntity' => LIC_ORG];
}

function licPoll(object $test, ChannelAccount $account): array
{
    return ($test->in)(fn () => app(PollLinkedInComments::class)->handle($account->refresh()));
}

it('la página elegida con los permisos de comentarios es una cuenta de Comentarios que no aparece en Canales', function () {
    expect(LinkedInPageAccount::sync(licConnection($this, array_slice(LIC_SCOPES, 0, 4))))->toBeNull();
    expect(ChannelAccount::withoutWorkspaceScope()->where('provider', LinkedInPageDriver::PROVIDER)->count())->toBe(0);

    $account = licAccount($this);
    expect($account->channel->value)->toBe('linkedin')->and($account->external_id)->toBe('2414183')->and($account->identity)->toBe(LIC_ORG)
        ->and($account->display_name)->toBe('Consultores Andinos')->and($account->status)->toBe('active')
        ->and($account->config['comments']['subscribed_at'])->not->toBeNull();
    // Volver a sincronizar no crea otra.
    expect(LinkedInPageAccount::sync(OAuthConnection::withoutWorkspaceScope()->findOrFail($account->oauth_connection_id))?->id)->toBe($account->id);

    $channels = $this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk()->json('data');
    expect(collect($channels)->pluck('id'))->not->toContain($account->publicId());
    $meta = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/comments")->assertOk()->json('meta.accounts');
    expect($meta)->toHaveCount(1)->and($meta[0])->toMatchArray(['id' => $account->publicId(), 'network' => 'linkedin', 'name' => 'Consultores Andinos']);
});

it('elegir otra página o desconectar apaga la cuenta y volver a conectar la recupera con los ajustes de la IA', function () {
    $account = licAccount($this);
    $connection = OAuthConnection::withoutWorkspaceScope()->findOrFail($account->oauth_connection_id);
    $account->mergeConfig(['comment_ai' => CommentAi::normalize(['enabled' => true, 'public' => 'review'], 'linkedin')]);
    $account->save();

    // Elegir otra página: la de antes queda desconectada y nace la nueva.
    $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$connection->publicId()}/linkedin", ['page' => 'urn:li:organization:99'])->assertOk();
    expect($account->refresh()->status)->toBe('disconnected')
        ->and(ChannelAccount::withoutWorkspaceScope()->where('provider', LinkedInPageDriver::PROVIDER)->where('status', 'active')->value('external_id'))->toBe('99');

    // Desconectar LinkedIn apaga la cuenta pero guarda los ajustes de la IA.
    $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$connection->publicId()}/linkedin", ['page' => LIC_ORG])->assertOk();
    expect($account->refresh()->status)->toBe('active');
    $this->actingAs($this->owner)->deleteJson("{$this->api}/connections/{$connection->publicId()}")->assertSuccessful();
    $account->refresh();
    expect($account->status)->toBe('disconnected')->and(CommentAi::of($account)['public'])->toBe('review');

    // Una conexión nueva con la misma página recupera la misma cuenta.
    $again = LinkedInPageAccount::sync(licConnection($this));
    expect($again?->id)->toBe($account->id)->and($again?->status)->toBe('active')->and(CommentAi::of($again)['enabled'])->toBeTrue();
});

it('trae los comentarios nuevos sin repetirlos, con el texto de la publicación y el cursor al día', function () {
    $account = licAccount($this);
    $first = licComment($this, '501', '¿Tienen cupos para la asesoría de enero?');
    $second = licComment($this, '502', 'Me interesa, ¿cuánto cuesta?', minutesAgo: 3);
    $this->notices = [licNotice('COMMENT', $second, 3), licNotice('COMMENT', $first)];

    expect(licPoll($this, $account))->toBe(['notices' => 2, 'stored' => 2, 'answered' => 0]);
    $rows = SocialComment::withoutWorkspaceScope()->where('channel_account_id', $account->id)->orderBy('commented_at')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->network)->toBe('linkedin')->and($rows[0]->external_id)->toBe($first)->and($rows[0]->post_id)->toBe(LIC_POST)
        ->and($rows[0]->body)->toBe('¿Tienen cupos para la asesoría de enero?')->and($rows[0]->author_id)->toBe('urn:li:person:abc123')
        ->and($rows[0]->author_name)->toBeNull()->and($rows[0]->status)->toBe(SocialComment::OPEN)
        ->and($rows[0]->refresh()->post)->toMatchArray(['url' => 'https://www.linkedin.com/feed/update/urn:li:share:7100/', 'text' => 'Abrimos la agenda de enero para asesorías.']);

    // La primera consulta mira 7 días atrás; la segunda, desde el cursor con 10 minutos de traslapo.
    $calls = array_values(array_filter($this->li, fn ($c) => str_ends_with($c['path'], '/organizationalEntityNotifications')));
    expect($calls[0]['query'])->toContain('q=criteria')->toContain('actions=List(COMMENT,ADMIN_COMMENT,COMMENT_EDIT,COMMENT_DELETE)')
        ->toContain('organizationalEntity='.LIC_ORG)->toContain('timeRange.start='.now()->subDays(7)->getTimestampMs());
    expect($account->refresh()->config['comments']['linkedin_cursor'])->toBe(now()->getTimestampMs());

    $this->travel(5)->minutes();
    $this->li = [];
    expect(licPoll($this, $account))->toBe(['notices' => 2, 'stored' => 0, 'answered' => 0]);
    expect(SocialComment::withoutWorkspaceScope()->count())->toBe(2)
        ->and($this->li[0]['query'])->toContain('timeRange.start='.now()->subMinutes(15)->getTimestampMs())
        // Lo que ya está guardado no se vuelve a leer.
        ->and(collect($this->li)->filter(fn ($c) => str_contains($c['path'], '/comments/'))->count())->toBe(0);
});

it('lo que contesta la página lo marca respondido; editar cambia el texto y borrar lo saca', function () {
    $account = licAccount($this);
    $question = licComment($this, '601', '¿Atienden empresas en Medellín?');
    $this->notices = [licNotice('COMMENT', $question, 8)];
    licPoll($this, $account);

    $answer = licComment($this, '602', 'Sí, te escribimos.', actor: LIC_ORG, parent: $question);
    $this->comments['601']['message']['text'] = '¿Atienden empresas en Medellín y Cali?';
    $this->notices = [licNotice('ADMIN_COMMENT', $answer, 4), licNotice('COMMENT_EDIT', $question, 2)];
    licPoll($this, $account);

    $row = SocialComment::withoutWorkspaceScope()->where('external_id', $question)->sole();
    expect($row->status)->toBe(SocialComment::DONE)->and($row->reply_external_id)->toBe($answer)->and($row->replied_by)->toBeNull()
        ->and($row->reply_body)->toBe('Sí, te escribimos.')->and($row->body)->toBe('¿Atienden empresas en Medellín y Cali?')
        ->and(SocialComment::withoutWorkspaceScope()->where('external_id', $answer)->exists())->toBeFalse();

    $this->notices = [licNotice('COMMENT_DELETE', $question, 1)];
    licPoll($this, $account);
    expect($row->refresh()->status)->toBe(SocialComment::REMOVED);
});

it('contesta en público como la página, sin privado ni ocultar, y la consulta no toma la respuesta por un comentario nuevo', function () {
    $account = licAccount($this);
    $question = licComment($this, '701', '¿Cuánto cuesta la asesoría?');
    $this->notices = [licNotice('COMMENT', $question)];
    licPoll($this, $account);
    $row = SocialComment::withoutWorkspaceScope()->where('external_id', $question)->sole();

    $listed = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/comments?network=linkedin")->assertOk()->json('data.0');
    expect($listed)->toMatchArray(['id' => $row->publicId(), 'network' => 'linkedin', 'author' => null, 'can_private' => false, 'can_hide' => false]);

    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$row->publicId()}/hide", ['hidden' => true])
        ->assertUnprocessable()->assertJsonPath('message', 'LinkedIn no deja ocultar comentarios de otras personas. Puedes contestarlo o marcarlo atendido.');
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$row->publicId()}/private", ['text' => 'Hola'])
        ->assertUnprocessable()->assertJsonPath('reason', 'not_supported');
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$row->publicId()}/draft", ['mode' => 'private'])->assertUnprocessable();

    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/comments/{$row->publicId()}/reply", ['text' => 'Hola, te escribimos con los detalles.'])->assertOk()
        ->assertJsonPath('data.reply.body', 'Hola, te escribimos con los detalles.');
    $post = collect($this->li)->firstWhere('method', 'POST');
    expect($post['path'])->toEndWith("/socialActions/{$question}/comments")
        ->and($post['body'])->toBe(['actor' => LIC_ORG, 'object' => LIC_POST, 'parentComment' => $question, 'message' => ['text' => 'Hola, te escribimos con los detalles.']]);
    $row->refresh();
    $reply = 'urn:li:comment:(urn:li:activity:7100,9001)';
    expect($row->status)->toBe(SocialComment::DONE)->and($row->reply_external_id)->toBe($reply)->and($row->replied_by)->toBe($this->owner->id);

    // El aviso de esa respuesta llega en la próxima vuelta y no se guarda como comentario ni se vuelve a leer.
    licComment($this, '9001', 'Hola, te escribimos con los detalles.', actor: LIC_ORG, parent: $question);
    $this->notices = [licNotice('ADMIN_COMMENT', $reply, 1)];
    $this->li = [];
    licPoll($this, $account);
    expect(SocialComment::withoutWorkspaceScope()->count())->toBe(1)->and($row->refresh()->replied_by)->toBe($this->owner->id)
        ->and(collect($this->li)->filter(fn ($c) => str_contains($c['path'], '/comments/'))->count())->toBe(0);
});

it('la IA en LinkedIn solo responde en público y atiende solo comentarios nuevos de primer nivel', function () {
    $account = licAccount($this);
    $url = "{$this->api}/channels/{$account->publicId()}/comment-ai";
    $show = $this->actingAs($this->owner)->getJson($url)->assertOk();
    expect($show->json('data.network'))->toBe('linkedin')->and($show->json('data.supports'))->toBe(['private' => false, 'hide' => false]);

    $body = ['enabled' => true, 'public' => 'off', 'private' => 'auto', 'private_scope' => 'interest', 'private_intents' => [], 'private_keywords' => [], 'hide_spam' => true, 'instructions' => ''];
    $this->actingAs($this->owner)->putJson($url, $body)->assertUnprocessable()
        ->assertJsonPath('errors.public.0', 'Elige cómo responde la IA en público: sola o para que una persona apruebe.');
    $saved = $this->actingAs($this->owner)->putJson($url, ['public' => 'auto'] + $body)->assertOk();
    expect($saved->json('data.settings'))->toMatchArray(['enabled' => true, 'public' => 'auto', 'private' => 'off', 'hide_spam' => false])
        ->and($saved->json('data.subscription_error'))->toBeNull();

    Queue::fake([AnswerCommentJob::class]);
    $fresh = licComment($this, '801', '¿Dan factura electrónica?');
    $old = licComment($this, '802', '¿Siguen activos?', minutesAgo: 60 * 30);
    $child = licComment($this, '803', 'Yo también quiero saber', parent: $fresh);
    $this->notices = [licNotice('COMMENT', $old, 60 * 30), licNotice('COMMENT', $child, 2), licNotice('COMMENT', $fresh)];
    expect(licPoll($this, $account->refresh()))->toMatchArray(['stored' => 3, 'answered' => 1]);
    $target = SocialComment::withoutWorkspaceScope()->where('external_id', $fresh)->sole();
    Queue::assertPushed(AnswerCommentJob::class, 1);
    Queue::assertPushed(AnswerCommentJob::class, fn (AnswerCommentJob $job) => $job->workspaceId() === $this->ws->id && $job->commentId === $target->id);
});

it('una falla de LinkedIn deja el cursor donde estaba: la pasajera se reintenta y la de permisos queda a la vista', function () {
    $account = licAccount($this);
    $this->liStatus = 503;
    expect(fn () => licPoll($this, $account))->toThrow(CommentActionFailed::class);
    expect($account->refresh()->config['comments']['linkedin_cursor'] ?? null)->toBeNull()->and($account->last_error)->toBeNull();

    $this->liStatus = 403;
    expect(licPoll($this, $account))->toBe(['notices' => 0, 'stored' => 0, 'answered' => 0]);
    expect($account->refresh()->last_error)->toContain('permissions')->and($account->config['comments']['linkedin_cursor'] ?? null)->toBeNull();
    // «Comentarios» lo muestra en la cuenta.
    $meta = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/comments")->assertOk()->json('meta.accounts.0');
    expect($meta['error'])->toContain('LinkedIn no dio permiso');

    $this->liStatus = null;
    licPoll($this, $account);
    expect($account->refresh()->last_error)->toBeNull()->and($account->config['comments']['linkedin_cursor'])->toBe(now()->getTimestampMs())
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/inbox/comments")->json('meta.accounts.0.error'))->toBeNull();
});

it('el comando cada 5 minutos encola una revisión por página activa y rechaza un espacio de trabajo que no existe', function () {
    Queue::fake([PollLinkedInCommentsJob::class]);
    licConnection($this);
    licConnection($this, array_slice(LIC_SCOPES, 0, 4)); // sin los permisos de comentarios: nada

    $this->artisan('igr:linkedin:comments')->assertSuccessful();
    $account = ChannelAccount::withoutWorkspaceScope()->where('provider', LinkedInPageDriver::PROVIDER)->sole();
    Queue::assertPushed(PollLinkedInCommentsJob::class, 1);
    Queue::assertPushed(PollLinkedInCommentsJob::class, fn (PollLinkedInCommentsJob $job) => $job->accountId === $account->id && $job->workspaceId() === $this->ws->id);

    // Mientras esa revisión espera en la cola, otra vuelta no encola una segunda (ShouldBeUnique).
    $this->artisan('igr:linkedin:comments', ['--workspace' => [$this->ws->publicId()]])->assertSuccessful();
    Queue::assertPushed(PollLinkedInCommentsJob::class, 1);
    $this->artisan('igr:linkedin:comments', ['--workspace' => ['ws_01JZZZZZZZZZZZZZZZZZZZZZZZ']])->assertFailed();
});

it('un agente ve y contesta los comentarios de LinkedIn pero no cambia los ajustes de la IA', function () {
    $account = licAccount($this);
    $question = licComment($this, '901', '¿Tienen cupos?');
    $this->notices = [licNotice('COMMENT', $question)];
    licPoll($this, $account);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);

    expect($this->actingAs($agent)->getJson("{$this->api}/inbox/comments")->assertOk()->json('data'))->toHaveCount(1);
    $this->actingAs($agent)->getJson("{$this->api}/channels/{$account->publicId()}/comment-ai")->assertForbidden();
});

it('LinkedInComments reconoce las URN de comentarios y publicaciones', function () {
    expect(LinkedInComments::commentId('urn:li:comment:(urn:li:activity:7100,501)'))->toBe('501')
        ->and(LinkedInComments::commentId('urn:li:comment:(urn:li:activity:7100,abc)'))->toBeNull()
        ->and(LinkedInComments::isPost('urn:li:ugcPost:123'))->toBeTrue()
        ->and(LinkedInComments::isPost('urn:li:comment:1'))->toBeFalse()
        ->and(LinkedInComments::isActor('urn:li:person:abc_123'))->toBeTrue()
        ->and(LinkedInComments::isActor('javascript:alert(1)'))->toBeFalse();
});

it('con el cupo de LinkedIn agotado (429) pausa la página hasta la medianoche UTC sin reintentar, y el comando la salta (0.69.7)', function () {
    $account = licAccount($this);
    $this->liStatus = 429;
    expect(licPoll($this, $account))->toBe(['notices' => 0, 'stored' => 0, 'answered' => 0]);
    $account->refresh();
    expect($account->config['comments']['linkedin_paused_until'])->toBe(PollLinkedInComments::pausedUntil()->toIso8601String())
        ->and(PollLinkedInComments::pausedUntil()->format('H:i'))->toBe('00:05')
        ->and($account->last_error)->toContain('límite diario')->toContain('Standard');

    // Mientras dura la pausa no se llama a LinkedIn.
    $this->li = [];
    $this->liStatus = null;
    expect(licPoll($this, $account))->toBe(['notices' => 0, 'stored' => 0, 'answered' => 0])->and($this->li)->toBe([]);
    Queue::fake([PollLinkedInCommentsJob::class]);
    $this->artisan('igr:linkedin:comments')->assertSuccessful();
    Queue::assertNotPushed(PollLinkedInCommentsJob::class);

    // Pasada la medianoche UTC vuelve a revisar y la pausa se borra.
    $this->travelTo(PollLinkedInComments::pausedUntil()->addMinute());
    licPoll($this, $account);
    $account->refresh();
    expect($account->last_error)->toBeNull()->and($account->config['comments'])->not->toHaveKey('linkedin_paused_until');
});

it('el comando respeta el intervalo de la configuración (0.69.7)', function () {
    Queue::fake([PollLinkedInCommentsJob::class]);
    config(['igr-connections.linkedin.comments_every_minutes' => 30]);
    $account = licAccount($this);
    $this->artisan('igr:linkedin:comments')->assertSuccessful();
    Queue::assertPushed(PollLinkedInCommentsJob::class, 1);

    $account->mergeConfig(['comments' => ['checked_at' => now()->subMinutes(10)->toIso8601String()]]);
    $account->save();
    expect(PollLinkedInCommentsCommand::due($account->refresh()))->toBeFalse();
    $account->mergeConfig(['comments' => ['checked_at' => now()->subMinutes(30)->toIso8601String()]]);
    $account->save();
    expect(PollLinkedInCommentsCommand::due($account->refresh()))->toBeTrue();
});

it('una publicación «activity» no se pide a la API de publicaciones: queda el enlace (0.69.7)', function () {
    $account = licAccount($this);
    expect(LinkedInComments::readablePost('urn:li:share:7100'))->toBeTrue()
        ->and(LinkedInComments::readablePost('urn:li:ugcPost:7100'))->toBeTrue()
        ->and(LinkedInComments::readablePost('urn:li:activity:7100'))->toBeFalse();
    $post = ($this->in)(fn () => app(LinkedInComments::class)->post($account, 'urn:li:activity:7100'));
    expect($post)->toBe(['url' => 'https://www.linkedin.com/feed/update/urn:li:activity:7100/', 'text' => null, 'image' => null])
        ->and(collect($this->li)->filter(fn ($c) => str_contains($c['path'], '/posts/'))->count())->toBe(0);
});
