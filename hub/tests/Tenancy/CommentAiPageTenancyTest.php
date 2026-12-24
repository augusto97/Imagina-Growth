<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Comments\CommentAi;
use App\Domain\Messaging\Comments\CommentStyle;
use App\Domain\Messaging\Comments\Models\CommentAiStyle;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * «La IA en los comentarios» (0.86.0; hub/CLAUDE.md §4): un negocio no ve ni cambia cómo responde la IA de otro ni sus cuentas,
 * no usa sus comentarios de ejemplo y «Pruébala» solo sabe lo propio (la ficha, la biblioteca y los productos).
 */

beforeEach(function () {
    Http::fake();
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        [$site] = $this->connectedSite($ws, "tienda-{$k}.co");
        DB::table('products')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'site_id' => $site->id, 'external_id' => '1', 'type' => 'simple',
            'name' => "Silla de {$k}", 'price' => $k === 'a' ? 100000 : 200000, 'regular_price' => 0, 'stock_status' => 'instock', 'status' => 'publish', 'content_hash' => 'x']);
        [$page, $comment] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k, $owner) {
            AgentSettings::query()->create(['workspace_id' => $ws->id, 'profile' => ['about' => "Ficha de {$k}"]]);
            $source = KnowledgeSource::query()->create(['workspace_id' => $ws->id, 'kind' => 'faq', 'title' => "Pregunta de {$k}", 'status' => 'ready', 'content_hash' => 'h']);
            $source->chunks()->create(['workspace_id' => $ws->id, 'position' => 0, 'text' => "El armado de {$k} cuesta $".($k === 'a' ? '10.000' : '20.000'), 'search_text' => 'armado silla cuesta']);
            CommentAiStyle::query()->create(['workspace_id' => $ws->id, 'settings' => CommentStyle::normalize(['signature' => "Firma {$k}", 'topics' => ["Tema {$k}"]])]);
            $page = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger', 'display_name' => "Página {$k}", 'status' => 'active',
                'external_id' => "555{$k}", 'config' => ['page_id' => "555{$k}", 'page_access_token' => "token-{$k}", 'comment_ai' => CommentAi::normalize(['enabled' => true, 'public' => 'review'])]]);
            $comment = SocialComment::query()->create(['workspace_id' => $ws->id, 'channel_account_id' => $page->id, 'network' => 'facebook', 'external_id' => "111_{$k}", 'post_id' => '900',
                'author_id' => '4040', 'author_name' => "Persona {$k}", 'body' => "Comentario de {$k}", 'status' => SocialComment::DONE, 'hidden' => false, 'commented_at' => now(),
                'reply_body' => "Respuesta de {$k}", 'replied_at' => now(), 'replied_by' => $owner->id, 'ai_status' => 'team', 'ai_at' => now()]);

            return [$page, $comment];
        });
        $this->{$k} = compact('owner', 'ws', 'page', 'comment');
    }
    $this->url = fn (string $k): string => "/api/w/{$this->{$k}['ws']->publicId()}/inbox/comments";
    $this->style = fn (string $k): array => app(CurrentWorkspace::class)->run($this->{$k}['ws'], fn () => CommentStyle::of($this->{$k}['ws']->id));
});

it('muestra solo la voz, las cuentas y lo que sabe el propio negocio', function () {
    $as = $this->actingAs($this->a['owner']);
    $as->getJson(($this->url)('b').'/ai')->assertNotFound();
    $data = $as->getJson(($this->url)('a').'/ai')->assertOk()->json('data');
    expect($data['style']['signature'])->toBe('Firma a')->and(array_column($data['accounts'], 'name'))->toBe(['Página a'])
        ->and($data['accounts'][0]['stats']['team'])->toBe(1)->and($data['knowledge'])->toMatchArray(['faqs' => 1, 'products' => 1]);
});

it('no guarda en otro negocio, ni con una cuenta o un comentario ajenos', function () {
    $as = $this->actingAs($this->a['owner']);
    $data = $as->getJson(($this->url)('a').'/ai')->json('data');
    $account = $this->b['page']->publicId();
    $other = CommentAi::normalize(['enabled' => true, 'public' => 'auto']) + ['id' => $account];
    $as->putJson(($this->url)('b').'/ai', ['version' => $data['version'], 'style' => $data['style'], 'accounts' => []])->assertNotFound();
    // Con la cuenta del otro en la propia dirección: no existe, y tampoco se guarda lo demás.
    $as->putJson(($this->url)('a').'/ai', ['version' => $data['version'], 'style' => ['tone' => 'direct'] + $data['style'], 'accounts' => [$data['accounts'][0]['settings'] + ['id' => $data['accounts'][0]['id']], $other]])->assertNotFound();
    foreach (['a', 'b'] as $ws) {
        $as->postJson(($this->url)($ws)."/{$this->b['comment']->publicId()}/example")->assertNotFound();
    }
    $page = app(CurrentWorkspace::class)->run($this->b['ws'], fn () => ChannelAccount::query()->findOrFail($this->b['page']->id));
    expect(($this->style)('a')['tone'])->toBe('warm')->and(($this->style)('b'))->toMatchArray(['signature' => 'Firma b', 'examples' => []])->and(CommentAi::of($page)['public'])->toBe('review');
});

it('«Pruébala» y los avisos de los ejemplos solo saben lo propio', function () {
    $ai = FakeAiGateway::install();
    $ai->replyJson(['intencion' => 'price', 'publica' => 'Hola', 'privada' => '']);
    $as = $this->actingAs($this->a['owner']);
    $body = ['style' => CommentStyle::normalize([]), 'network' => 'facebook', 'comment' => '¿Cuánto cuesta la silla y el armado?'];
    $as->postJson(($this->url)('b').'/ai/try', $body)->assertNotFound();
    $as->postJson(($this->url)('a').'/ai/try', $body)->assertOk();
    $asked = $ai->requests[0]['request'];
    expect($ai->requests)->toHaveCount(1)->and($asked->system)->toContain('Ficha de a')->not->toContain('Ficha de b')
        ->and((string) $asked->messages[0]['content'])->toContain('Silla de a')->not->toContain('Silla de b')->not->toContain('armado de b');

    // El precio y el dato del otro negocio no respaldan un ejemplo de este.
    $data = $as->getJson(($this->url)('a').'/ai')->json('data');
    $saved = $as->putJson(($this->url)('a').'/ai', ['version' => $data['version'], 'accounts' => [$data['accounts'][0]['settings'] + ['id' => $data['accounts'][0]['id']]],
        'style' => ['examples' => [['comment' => 'Hola', 'reply' => 'A $100.000 y el armado a $10.000'], ['comment' => 'Hola', 'reply' => 'A $200.000 y el armado a $20.000']]] + $data['style']])->assertOk()->json('data');
    expect($saved['examples_unknown'])->toBe([$saved['style']['examples'][1]['id'] => ['$200.000', '$20.000']]);
});
