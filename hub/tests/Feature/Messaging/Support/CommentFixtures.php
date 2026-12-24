<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging\Support;

use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Comments\AnswerComment;
use App\Domain\Messaging\Comments\CommentAi;
use App\Domain\Messaging\Comments\CommentStyle;
use App\Domain\Messaging\Comments\Models\CommentAiStyle;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Comentarios de redes para las pruebas de la voz (0.86.0): una página de Facebook, una cuenta de Instagram y una página de
 * LinkedIn conectadas, Meta sin red (`$graph` guarda cada llamada) y la IA con guion. Va junto con `MessagingFixtures`.
 *
 * @property Workspace $ws
 * @property ChannelAccount $facebook
 * @property ChannelAccount $instagram
 * @property ChannelAccount $linkedin
 */
trait CommentFixtures
{
    public FakeAiGateway $ai;

    /** @var list<array{method: string, path: string, body: mixed}> */
    public array $graph = [];

    /** Meta rechaza todo. */
    public bool $graphError = false;

    private int $comments = 0;

    public function setUpComments(): void
    {
        $this->setUpMessaging();
        [$this->facebook, $this->instagram, $this->linkedin] = $this->inWs(fn () => [
            ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger', 'display_name' => 'La Montaña',
                'status' => 'active', 'is_default' => true, 'external_id' => '5551', 'identity' => 'La Montaña', 'config' => ['page_id' => '5551', 'page_access_token' => 'EAAP-token']]),
            ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'instagram', 'provider' => 'meta_instagram', 'display_name' => '@lamontana',
                'status' => 'active', 'is_default' => true, 'external_id' => '1784', 'identity' => '@lamontana', 'config' => ['page_id' => '5551', 'ig_user_id' => '1784', 'page_access_token' => 'EAAP-token']]),
            ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'linkedin', 'provider' => 'linkedin_page', 'display_name' => 'La Montaña SAS',
                'status' => 'active', 'is_default' => true, 'external_id' => '777', 'identity' => 'La Montaña SAS', 'config' => ['organization' => '777', 'access_token' => 'li-token']]),
        ]);
        Http::fake(['graph.test/*' => function (HttpRequest $r) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            $this->graph[] = ['method' => $r->method(), 'path' => $path, 'body' => $r->method() === 'GET' ? null : $r->data()];

            return match (true) {
                $this->graphError => Http::response(['error' => ['message' => 'Permissions error', 'code' => 200]], 400),
                str_ends_with($path, '/messages') => Http::response(['recipient_id' => '7001', 'message_id' => 'm_PRIV'.count($this->graph)]),
                str_ends_with($path, '/subscribed_apps') && $r->method() === 'GET' => Http::response(['data' => []]),
                str_ends_with($path, '/comments'), str_ends_with($path, '/replies') => Http::response(['id' => 'R'.count($this->graph)]),
                $r->method() === 'POST' => Http::response(['success' => true]),
                default => Http::response(['first_name' => 'Luisa', 'last_name' => 'Gómez']),
            };
        }]);
        $this->ai = FakeAiGateway::install();
    }

    public function inWs(callable $fn): mixed
    {
        return app(CurrentWorkspace::class)->run($this->ws, $fn);
    }

    /** Enciende la IA en la cuenta con estos ajustes. @param array<string, mixed> $settings */
    public function commentAi(array $settings, ?ChannelAccount $account = null): ChannelAccount
    {
        $account ??= $this->facebook;
        $account->mergeConfig(['comment_ai' => CommentAi::normalize($settings + ['enabled' => true], $account->provider === 'linkedin_page' ? 'linkedin' : 'facebook')]);
        $account->save();

        return $account->refresh();
    }

    /** Guarda cómo responde el negocio en redes. @param array<string, mixed> $style */
    public function commentStyle(array $style): void
    {
        $this->inWs(fn () => CommentAiStyle::query()->updateOrCreate(['workspace_id' => $this->ws->id], ['settings' => CommentStyle::normalize($style)]));
    }

    /** @param array<string, mixed> $attributes */
    public function comment(string $body, array $attributes = [], ?ChannelAccount $account = null): SocialComment
    {
        $n = ++$this->comments;
        $account ??= $this->facebook;

        return $this->inWs(fn () => SocialComment::query()->create($attributes + [
            'workspace_id' => $this->ws->id, 'channel_account_id' => $account->id, 'network' => match ($account->provider) {
                'linkedin_page' => 'linkedin', 'meta_instagram' => 'instagram', default => 'facebook',
            },
            'external_id' => 'c_'.$n, 'post_id' => '5551_900', 'author_id' => (string) (4000 + $n), 'author_name' => 'Persona '.$n, 'body' => $body,
            'status' => SocialComment::OPEN, 'hidden' => false, 'commented_at' => now()->subMinutes(5),
            'post' => ['url' => 'https://facebook.com/p/900', 'text' => 'Llegó la silla Eames blanca para tu comedor', 'image' => null],
        ]));
    }

    public function answerComment(SocialComment $comment): ?string
    {
        return $this->inWs(fn () => app(AnswerComment::class)->handle($comment));
    }

    /** Lo último que se le pidió a la IA: `[instrucciones, mensaje]`. @return array{0: string, 1: string} */
    public function asked(int $back = 1): array
    {
        $request = $this->ai->requests[count($this->ai->requests) - $back]['request'];

        return [$request->system, (string) $request->messages[0]['content']];
    }

    /** Un producto publicado del catálogo sincronizado. @param array<string, mixed> $extra */
    public function catalogProduct(Site $site, string $name, int $price, array $extra = []): void
    {
        DB::table('products')->insert($extra + ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $site->workspace_id, 'site_id' => $site->id, 'external_id' => (string) random_int(1000, 999999),
            'type' => 'simple', 'name' => $name, 'price' => $price, 'regular_price' => $price, 'stock_status' => 'instock', 'status' => 'publish', 'content_hash' => 'x',
            'permalink' => 'https://'.$site->host.'/p/'.Str::slug($name)]);
    }
}
