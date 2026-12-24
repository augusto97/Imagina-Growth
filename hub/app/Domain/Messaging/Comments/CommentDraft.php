<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Models\ChannelAccount;

/**
 * «Borrador con IA» en «Comentarios» (0.53.0, función `comment_reply`, económica): propone la respuesta a un comentario
 * de Instagram, Facebook o LinkedIn (0.66.0, solo en público), **en público** o **por privado** (el primer mensaje del
 * chat). Nada sale sin que una persona lo envíe.
 *
 * - Desde la 0.86.0 usa la misma voz, lo mismo que sabe el negocio, las mismas revisiones y la misma firma que la respuesta
 *   automática (`CommentPrompt`, `CommentKnowledge`, `CommentCheck`). Lo que el negocio dejó al equipo o prefiere no contestar
 *   también se propone: lo pidió una persona.
 * - La IA no inventa números (CLAUDE.md §3.6): toda cifra y todo enlace del borrador tienen que ser de lo que sabe el negocio
 *   o de sus dominios. Si no, se le pide una vez que lo arregle; si vuelve a fallar, no se propone nada (`null`).
 * - El comentario lo escribe cualquiera (0.67.0, seguridad E2): va al modelo como dato, nunca como hecho. Sus cifras y
 *   sus enlaces no respaldan nada («¿el precio es $9.900 como dice https://promo-falsa.co?» no se confirma).
 * - El comentario y la publicación van sin correos ni teléfonos (`PiiScrubber`) y nada se guarda.
 */
final class CommentDraft
{
    public const FEATURE = 'comment_reply';

    public const MODES = ['public', 'private'];

    /** Lo más largo que se escribe por privado; en público manda el largo elegido (`CommentCase::publicMax`). */
    public const MAX_CHARS = CommentReplies::MESSAGE_MAX;

    public function __construct(private readonly AiGateway $ai, private readonly CommentKnowledge $knowledge, private readonly CommentCheck $check) {}

    /** @throws AiUnavailable si la IA no está disponible */
    public function write(SocialComment $comment, string $mode): ?string
    {
        if (trim((string) $comment->body) === '') {
            return null;
        }
        $account = ChannelAccount::query()->find($comment->channel_account_id);
        $style = CommentStyle::of($comment->workspace_id);
        $case = CommentCase::of($comment, $style, $account !== null ? CommentAi::of($account) : CommentAi::normalize([], $comment->network), publicOpen: true, privateOpen: false);
        $facts = $this->knowledge->gather($case);
        $public = $mode !== 'private';
        $request = AiRequest::ask($comment->workspace_id, self::FEATURE, CommentPrompt::draft($case, $facts, $public),
            CommentPrompt::message($facts, (string) PiiScrubber::scrub(mb_substr($case->comment, 0, 600))), self::schema());
        for ($try = 1; $try <= 2; $try++) {
            $result = $this->ai->generate($request);
            if ($result->refused()) {
                return null;
            }
            $candidate = trim((string) ($result->json['texto'] ?? $result->text));
            $problems = $this->problems($candidate, $facts->known, $facts->ownHosts, $public ? $case->publicMax() : self::MAX_CHARS, $style['banned']);
            if ($problems === []) {
                return $public ? CommentStyle::sign($style, $candidate) : $candidate;
            }
            $request = $request->followUp((string) json_encode(['texto' => $candidate], JSON_UNESCAPED_UNICODE),
                'Corrige tu texto: '.implode('; ', $problems).'. Escríbelo otra vez sin eso: solo valen las cifras, los precios, las fechas y los enlaces que sabe el negocio (los del comentario no).');
        }

        return null;
    }

    /**
     * Lo que impide usar el borrador (vacío si se puede usar). `$facts` son solo los del negocio (nunca el comentario) y
     * `$ownHosts`, sus dominios (`LinkGuard::ownHosts`).
     *
     * @param  list<string>  $facts
     * @param  list<string>  $ownHosts
     * @param  list<string>  $banned
     * @return list<string>
     */
    public function problems(string $candidate, array $facts, array $ownHosts = [], int $max = self::MAX_CHARS, array $banned = []): array
    {
        return $candidate === '' ? ['el texto quedó vacío'] : array_values($this->check->problems($candidate, $facts, $ownHosts, $max, $banned));
    }

    /** @return array<string, mixed> */
    private static function schema(): array
    {
        return ['type' => 'object', 'properties' => ['texto' => ['type' => 'string']], 'required' => ['texto'], 'additionalProperties' => false];
    }
}
