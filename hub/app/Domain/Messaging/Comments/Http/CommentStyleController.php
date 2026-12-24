<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Http;

use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Support\AiDown;
use App\Domain\Messaging\Comments\Actions\SaveCommentAi;
use App\Domain\Messaging\Comments\Actions\SaveCommentStyle;
use App\Domain\Messaging\Comments\CommentAi;
use App\Domain\Messaging\Comments\CommentCase;
use App\Domain\Messaging\Comments\CommentStyle;
use App\Domain\Messaging\Comments\DecideComment;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Comments\Queries\CommentAiPage;
use App\Domain\Messaging\Comments\Support\MetaComments;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * «La IA en los comentarios» (0.86.0, docs/diseno/comentarios-ia.md §6): cómo habla en redes y qué hace en cada cuenta, en una
 * sola página y una sola petición; «Pruébala» y «Usar como ejemplo». La ve quien usa la bandeja (`ws.useInbox`), la cambia quien
 * administra el negocio (`ws.manageWorkspace`) y la prueba quien puede usar la IA (`ws.useAi`).
 */
final class CommentStyleController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly CommentAiPage $page) {}

    /** GET inbox/comments/ai */
    public function show(): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json(['data' => $this->present()]);
    }

    /**
     * PUT inbox/comments/ai {version, style, accounts: [{id, …sus ajustes}]}: guarda solo lo que cambió. Si alguien cambió algo
     * entre tanto, 409 con lo de ahora y no se guarda nada. Una cuenta que Meta no dejó suscribir se guarda y va en
     * `subscription_errors`.
     */
    public function update(Request $request, SaveCommentStyle $style, SaveCommentAi $saveAccount): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'version' => ['required', 'string', 'max:64'],
            'style' => ['required', 'array'],
            ...Arr::prependKeysWith(SaveCommentStyle::rules(), 'style.'),
            'accounts' => ['present', 'array', 'max:200'],
            'accounts.*.id' => ['required', 'string', 'max:40', 'distinct'],
            ...Arr::prependKeysWith(SaveCommentAi::rules(), 'accounts.*.'),
        ], [], self::names());
        $userId = (string) $request->user()?->getKey();

        return $this->locked(function () use ($data, $style, $saveAccount, $userId): JsonResponse {
            $sent = array_column($data['accounts'], 'id');
            // Una cuenta que se conectó mientras tanto no estorba: no estaba en la pantalla.
            $accounts = CommentAiPage::accounts($this->current->id())->filter(fn (ChannelAccount $a) => in_array($a->publicId(), $sent, true))->keyBy(fn (ChannelAccount $a) => $a->publicId());
            if (CommentAiPage::version(CommentStyle::of($this->current->id()), $accounts) !== $data['version']) {
                return response()->json(['error' => 'comments_ai_conflict', 'message' => __('Alguien cambió esto mientras lo editabas. No se guardó nada todavía.'), 'data' => $this->present()], 409);
            }
            $changed = [];
            foreach ($data['accounts'] as $i => $input) {
                $account = $accounts->get($input['id']) ?? abort(404);
                $settings = $saveAccount->settings($account, $input, "accounts.{$i}.public");
                if ($settings !== CommentAi::of($account)) {
                    $changed[] = [$account, $settings];
                }
            }
            $style->handle($this->current->id(), $data['style'], $userId);
            $errors = [];
            foreach ($changed as [$account, $settings]) {
                $errors[$account->publicId()] = $saveAccount->handle($account, $settings);
            }

            return response()->json(['data' => $this->present() + ['subscription_errors' => (object) array_filter($errors)]]);
        });
    }

    /**
     * POST inbox/comments/ai/try {style, network, account?, comment, post?}: qué haría con ese comentario, con los ajustes de la
     * pantalla aunque no se hayan guardado. Decide la misma función que con uno de verdad (`DecideComment`); aquí no se publica, no
     * se le escribe a nadie ni se guarda nada. Una cuenta con la IA apagada se prueba como si la encendieran (`assumed`).
     */
    public function try(Request $request, DecideComment $decide, AiAvailability $availability): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        Gate::authorize('ws.useAi');
        $data = $request->validate([
            'style' => ['required', 'array'],
            ...Arr::prependKeysWith(SaveCommentStyle::rules(), 'style.'),
            'network' => ['required', Rule::in(SocialComment::NETWORKS)],
            'account' => ['nullable', 'array'],
            'comment' => ['required', 'string', 'max:1000'],
            'post' => ['nullable', 'string', 'max:'.MetaComments::POST_TEXT_MAX],
        ], [], self::names());
        $account = CommentAi::normalize((array) ($data['account'] ?? []), $data['network']);
        $assumed = ! $account['enabled'];
        if ($assumed) {
            $account = CommentAi::normalize(['enabled' => true] + (CommentAi::hasWork($account) ? [] : ['public' => 'auto', 'private' => 'auto']) + $account, $data['network']);
        }
        try {
            if ($availability->blocked($this->current->id())) {
                throw new AiUnavailable((string) $availability->reason($this->current->id()));
            }
            $plan = $decide->handle(new CommentCase($this->current->id(), $data['network'], trim($data['comment']), trim((string) ($data['post'] ?? '')), CommentStyle::normalize($data['style']), $account));
        } catch (AiUnavailable $e) {
            return AiDown::response($e, __('Mientras tanto, responde tu equipo.'));
        }

        return response()->json(['data' => [
            'intent' => $plan->intent, 'topic' => $plan->topic, 'public' => $plan->public, 'private' => $plan->private,
            'outcome' => $plan->status, 'reason' => $plan->reason, 'sends' => ['public' => $plan->sendPublic, 'private' => $plan->sendPrivate],
            'sources' => $plan->sources, 'assumed' => $assumed,
        ]]);
    }

    /** POST inbox/comments/{smc}/example: lo que respondió el equipo sirve de ejemplo */
    public function example(Request $request, string $comment, SaveCommentStyle $style): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $found = SocialComment::findByPublicId($comment) ?? abort(404);

        return $this->locked(fn (): JsonResponse => response()->json(['data' => $style->example($found, (string) $request->user()?->getKey())]));
    }

    /** @return array<string, mixed> */
    private function present(): array
    {
        return $this->page->handle($this->current->get(), Gate::allows('ws.manageWorkspace'));
    }

    /**
     * De a uno por negocio: se lee, se compara y se guarda sin que otro se meta. Si el otro se demora (Meta no contesta), se dice.
     *
     * @param  Closure(): JsonResponse  $fn
     */
    private function locked(Closure $fn): JsonResponse
    {
        try {
            return Cache::lock(RedisKey::for($this->current->id(), 'comments:ai'), 60)->block(10, $fn);
        } catch (LockTimeoutException) {
            return response()->json(['error' => 'busy', 'message' => __('Otra persona está guardando esto en este momento. Espera unos segundos y vuelve a intentarlo.')], 409);
        }
    }

    /** @return array<string, string> cómo se llama cada cosa en un error */
    private static function names(): array
    {
        return [
            'comment' => __('el comentario'), 'post' => __('el texto de la publicación'), 'network' => __('la red'),
            'style.signature' => __('la firma'), 'style.topics' => __('los temas'), 'style.topics.*' => __('el tema'),
            'style.banned' => __('las palabras'), 'style.banned.*' => __('la palabra'), 'style.examples' => __('los ejemplos'),
            'style.examples.*.comment' => __('lo que comentan'), 'style.examples.*.reply' => __('lo que respondes'),
            'accounts.*.instructions' => __('las indicaciones de la cuenta'), 'accounts.*.private_keywords' => __('las palabras'),
            'accounts.*.private_keywords.*' => __('la palabra'),
        ];
    }
}
