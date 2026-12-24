<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;

/**
 * **La** función que decide qué pasa con un comentario (0.86.0, docs/diseno/comentarios-ia.md §5): la usan la respuesta
 * automática (`AnswerComment`, que después lo cumple) y «Pruébala», que solo lo muestra. No publica ni guarda nada.
 *
 * La IA entiende y escribe (`CommentAnswer`); qué sale lo decide el código, en este orden:
 *
 * 1. No quiso responder o sigue inventando, usando una palabra prohibida o pasándose del largo → al equipo, sin textos.
 * 2. Spam → se oculta si la cuenta lo pide; si no, se deja pasar.
 * 3. Una queja → siempre al equipo, con la respuesta propuesta.
 * 4. Un tema que el negocio no trata en público (`topic`) o una clase que le dejó a su equipo (`chosen`) → al equipo, con lo
 *    propuesto. Si la IA no iba a hacer nada con ese comentario en esa cuenta, no se molesta a nadie.
 * 5. Lo demás: lo que está en `auto` sale solo y lo que está en `review` espera. Si el privado espera, la respuesta pública que
 *    dice «te escribimos» también.
 */
final class DecideComment
{
    public function __construct(private readonly CommentAnswer $writer) {}

    /** @throws AiUnavailable si la IA no está disponible */
    public function handle(CommentCase $case): CommentPlan
    {
        $answer = $this->writer->write($case);
        ['intent' => $intent, 'topic' => $topic, 'private' => $private, 'sources' => $sources] = $answer;
        $public = $answer['public'] !== null ? CommentStyle::sign($case->style, $answer['public']) : null;
        $team = fn (string $reason): CommentPlan => new CommentPlan('team', $reason, $intent, $topic, $public, $private, sources: $sources);

        if ($answer['problem'] !== null) {
            return $team($answer['problem']);
        }
        if ($intent === 'spam') {
            return new CommentPlan($case->settings['hide_spam'] ? 'hidden' : 'skipped', 'spam', $intent);
        }
        if ($intent === 'complaint') {
            return $team('complaint');
        }
        if ($case->action($intent, $topic) === 'team' && ($case->answersPublic() || $case->wantsPrivate($intent))) {
            return $team($topic !== null && $case->style['topic_action'] === 'team' ? 'topic' : 'chosen');
        }
        if ($public === null && $private === null) {
            return new CommentPlan('skipped', 'nothing', $intent, $topic);
        }
        $sendPrivate = $private !== null && $case->settings['private'] === 'auto';
        $sendPublic = $public !== null && $case->settings['public'] === 'auto' && ($private === null || $sendPrivate);
        $waits = ($public !== null && ! $sendPublic) || ($private !== null && ! $sendPrivate);

        return new CommentPlan($waits ? 'review' : 'answered', null, $intent, $topic, $public, $private, $sendPublic, $sendPrivate, $sources);
    }
}
