<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Queries;

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\PromptBuilder;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Comments\CommentAi;
use App\Domain\Messaging\Comments\CommentReplies;
use App\Domain\Messaging\Comments\CommentStyle;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Comments\Support\CommentApi;
use App\Domain\Messaging\Comments\Support\CommentProducts;
use App\Domain\Messaging\Comments\Support\ExampleFigures;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;

/**
 * Lo que muestra la página «La IA en los comentarios» (0.86.0, docs/diseno/comentarios-ia.md §3 y §6): cómo habla en redes
 * (`CommentStyle`) con los valores de fábrica y los topes, qué hace en cada cuenta (`CommentAi`) y lo que hizo en `DAYS` días, y
 * cuánto sabe del negocio.
 *
 * `version` es la huella de lo que se puede cambiar ahí: al guardar tiene que ser la misma, así nadie pisa lo que otra persona
 * cambió entre tanto (también si lo cambió en otra parte: el panel de antes o «Usar como ejemplo»).
 *
 * @phpstan-import-type Style from CommentStyle
 */
final class CommentAiPage
{
    public const DAYS = 30;

    public function __construct(private readonly AiAvailability $availability, private readonly CommentProducts $products, private readonly ExampleFigures $figures) {}

    /** @return Collection<int, ChannelAccount> las cuentas que responden comentarios, las más viejas primero */
    public static function accounts(string $workspaceId): Collection
    {
        return ChannelAccount::query()->where('workspace_id', $workspaceId)->whereIn('provider', CommentAi::PROVIDERS)->where('status', '!=', 'disconnected')
            ->orderBy('created_at')->orderBy('id')->get();
    }

    /**
     * @param  Style  $style
     * @param  iterable<ChannelAccount>  $accounts
     */
    public static function version(array $style, iterable $accounts): string
    {
        $all = [];
        foreach ($accounts as $account) {
            $all[$account->publicId()] = CommentAi::of($account);
        }
        ksort($all);

        return sha1((string) json_encode([$style, $all]));
    }

    /** @return array<string, mixed> */
    public function handle(Workspace $workspace, bool $canEdit): array
    {
        $style = CommentStyle::of($workspace->id);
        $accounts = self::accounts($workspace->id);
        $stats = self::stats($accounts->pluck('id')->all());

        return [
            'version' => self::version($style, $accounts),
            'style' => $style,
            'defaults' => CommentStyle::normalize([]),
            'accounts' => $accounts->map(function (ChannelAccount $a) use ($stats): array {
                $network = CommentApi::network($a);

                return [
                    'id' => $a->publicId(), 'name' => $a->display_name, 'network' => $network, 'active' => $a->isActive(),
                    'comments_since' => $a->config['comments']['subscribed_at'] ?? null,
                    'settings' => CommentAi::of($a),
                    'supports' => ['private' => CommentApi::canReplyPrivately($network), 'hide' => CommentApi::canHide($network)],
                    'stats' => ['days' => self::DAYS] + $stats[$a->id],
                ];
            })->values()->all(),
            'knowledge' => $this->knowledge($workspace),
            'examples_unknown' => (object) $this->figures->unknown($workspace, $style, array_values($accounts->map(fn (ChannelAccount $a) => CommentAi::of($a)['instructions'])->filter()->all())),
            'limits' => [
                'signature' => CommentStyle::SIGNATURE_MAX, 'topics' => CommentStyle::TOPICS_MAX, 'topic' => CommentStyle::TOPIC_MAX,
                'banned' => CommentStyle::BANNED_MAX, 'banned_word' => CommentStyle::BANNED_WORD_MAX, 'examples' => CommentStyle::EXAMPLES_MAX,
                'example_comment' => CommentStyle::EXAMPLE_COMMENT_MAX, 'example_reply' => CommentStyle::EXAMPLE_REPLY_MAX,
                'instructions' => CommentAi::INSTRUCTIONS_MAX, 'keywords' => CommentAi::KEYWORDS_MAX, 'keyword' => CommentReplies::KEYWORD_MAX,
                'per_hour' => CommentAi::MAX_PER_HOUR, 'reply_days' => CommentReplies::REPLY_DAYS,
            ],
            'ai_unavailable' => $this->availability->reason($workspace->id),
            'can_edit' => $canEdit,
        ];
    }

    /**
     * Cuánto sabe ya el agente: la ficha (qué parte tiene llena), las preguntas frecuentes, los documentos y páginas listos y los
     * productos publicados.
     *
     * @return array{profile: int, faqs: int, documents: int, products: int}
     */
    private function knowledge(Workspace $workspace): array
    {
        $sources = KnowledgeSource::query()->where('workspace_id', $workspace->id)->where('status', KnowledgeSource::STATUS_READY)
            ->selectRaw("SUM(kind = 'faq') as faqs, SUM(kind != 'faq') as documents")->toBase()->first();

        return [
            'profile' => (int) round(100 * count(PromptBuilder::profileParts($workspace, AgentSettings::current($workspace->id))) / count(AgentSettings::PROFILE_KEYS)),
            'faqs' => (int) ($sources->faqs ?? 0),
            'documents' => (int) ($sources->documents ?? 0),
            'products' => $this->products->count($workspace->id),
        ];
    }

    /**
     * Lo que hizo la IA en cada cuenta, en una consulta para todas; lo que espera aprobación, sin importar de cuándo es.
     *
     * @param  array<int, string>  $accounts
     * @return array<string, array{public: int, private: int, review: int, team: int, hidden: int}>
     */
    private static function stats(array $accounts): array
    {
        $rows = SocialComment::query()->whereIn('channel_account_id', $accounts)->whereNotNull('ai_status')
            ->where(fn ($q) => $q->where('ai_at', '>=', now()->subDays(self::DAYS))->orWhere('ai_status', 'review'))
            ->selectRaw('channel_account_id, SUM(reply_by_ai AND ai_at >= ?) as public, SUM(private_by_ai AND ai_at >= ?) as private, SUM(ai_status = ? AND status != ?) as review, SUM(ai_status = ?) as team, SUM(ai_status = ?) as hidden',
                [now()->subDays(self::DAYS), now()->subDays(self::DAYS), 'review', SocialComment::REMOVED, 'team', 'hidden'])
            ->groupBy('channel_account_id')->toBase()->get()->keyBy('channel_account_id');
        $out = [];
        foreach ($accounts as $id) {
            $row = $rows->get($id);
            $out[$id] = ['public' => (int) ($row->public ?? 0), 'private' => (int) ($row->private ?? 0), 'review' => (int) ($row->review ?? 0),
                'team' => (int) ($row->team ?? 0), 'hidden' => (int) ($row->hidden ?? 0)];
        }

        return $out;
    }
}
