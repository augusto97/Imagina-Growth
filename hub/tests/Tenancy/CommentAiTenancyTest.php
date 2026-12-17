<?php

use App\Domain\Messaging\Comments\CommentAi;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Http;

/*
 * La IA responde los comentarios (0.65.0; hub/CLAUDE.md §4): nadie ve ni cambia los ajustes de la IA de una cuenta de
 * otro espacio de trabajo ni descarta lo que la IA propuso para un comentario ajeno, ni por la URL del otro ni por la
 * propia; las cifras de los ajustes y el filtro «Para revisar» solo cuentan lo propio.
 */

beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        [$page, $comment] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $page = ChannelAccount::query()->create([
                'workspace_id' => $ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger', 'display_name' => "Página {$k}", 'status' => 'active',
                'external_id' => '5551', 'config' => ['page_id' => '5551', 'page_access_token' => "token-{$k}",
                    'comment_ai' => CommentAi::normalize(['enabled' => true, 'public' => 'review', 'instructions' => "Indicación de {$k}"])],
            ]);
            $comment = SocialComment::query()->create(['workspace_id' => $ws->id, 'channel_account_id' => $page->id, 'network' => 'facebook',
                'external_id' => "111_{$k}", 'post_id' => '5551_900', 'author_id' => '4040', 'author_name' => "Persona {$k}", 'body' => "Comentario de {$k}",
                'status' => SocialComment::OPEN, 'hidden' => false, 'commented_at' => now(),
                'ai_status' => 'review', 'ai_public_draft' => "Propuesta de {$k}", 'ai_at' => now()]);

            return [$page, $comment];
        });
        $this->{$k} = compact('owner', 'ws', 'page', 'comment');
    }
});

it('no deja ver ni cambiar los ajustes de la IA de otra cuenta ni descartar lo propuesto en otro comentario', function () {
    Http::fake();
    foreach ([$this->a['ws']->publicId(), $this->b['ws']->publicId()] as $ws) {
        $as = $this->actingAs($this->a['owner']);
        $as->getJson("/api/w/{$ws}/channels/{$this->b['page']->publicId()}/comment-ai")->assertNotFound();
        $as->putJson("/api/w/{$ws}/channels/{$this->b['page']->publicId()}/comment-ai", [
            'enabled' => false, 'public' => 'off', 'private' => 'off', 'private_scope' => 'interest', 'private_intents' => [],
            'private_keywords' => [], 'hide_spam' => false, 'instructions' => '',
        ])->assertNotFound();
        $as->postJson("/api/w/{$ws}/inbox/comments/{$this->b['comment']->publicId()}/ai/dismiss", ['which' => 'all'])->assertNotFound();
    }
    Http::assertNothingSent();
    $page = app(CurrentWorkspace::class)->run($this->b['ws'], fn () => ChannelAccount::query()->findOrFail($this->b['page']->id));
    $comment = app(CurrentWorkspace::class)->run($this->b['ws'], fn () => SocialComment::query()->findOrFail($this->b['comment']->id));
    expect(CommentAi::of($page)['public'])->toBe('review')->and($comment->ai_public_draft)->toBe('Propuesta de b');
});

it('las cifras de la IA y «Para revisar» solo cuentan lo propio', function () {
    $show = $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->a['ws']->publicId()}/channels/{$this->a['page']->publicId()}/comment-ai")->assertOk();
    expect($show->json('data.stats.review'))->toBe(1)->and($show->json('data.settings.instructions'))->toBe('Indicación de a');

    $list = $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->a['ws']->publicId()}/inbox/comments?status=review")->assertOk();
    expect(collect($list->json('data'))->pluck('id')->all())->toBe([$this->a['comment']->publicId()])
        ->and($list->json('meta.review'))->toBe(1)->and($list->json('data.0.ai.public_draft'))->toBe('Propuesta de a');
});
