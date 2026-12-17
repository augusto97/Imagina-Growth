<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Support;

use App\Domain\Messaging\Channels\Drivers\LinkedInPageDriver;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Models\ChannelAccount;

/**
 * **La** puerta a la red de un comentario de «Comentarios» (0.66.0): Facebook e Instagram van por `MetaComments`, la página
 * de LinkedIn por `LinkedInComments`. Quien contesta, oculta o lee la publicación pasa por aquí y no pregunta por la red.
 *
 * LinkedIn no deja ocultar un comentario ajeno ni escribirle por privado a quien comentó: `canHide` y `canReplyPrivately`
 * lo dicen y `hide` lo rechaza con el motivo en palabras.
 */
final class CommentApi
{
    /** Las redes de «Comentarios», en el orden de los filtros. */
    public const NETWORKS = ['facebook', 'instagram', 'linkedin'];

    public function __construct(private readonly MetaComments $meta, private readonly LinkedInComments $linkedIn) {}

    public static function network(ChannelAccount $account): string
    {
        return match ($account->provider) {
            LinkedInPageDriver::PROVIDER => 'linkedin',
            default => MetaComments::network($account),
        };
    }

    /** El nombre de la red para los textos («Facebook», «Instagram», «LinkedIn»). */
    public static function networkName(string $network): string
    {
        return match ($network) {
            'instagram' => 'Instagram',
            'linkedin' => 'LinkedIn',
            default => 'Facebook',
        };
    }

    public static function canHide(string $network): bool
    {
        return $network !== 'linkedin';
    }

    public static function canReplyPrivately(string $network): bool
    {
        return $network !== 'linkedin';
    }

    /**
     * Contesta en público como la página o la cuenta.
     *
     * @return string el ID de la respuesta en la red
     *
     * @throws CommentActionFailed
     */
    public function reply(ChannelAccount $account, SocialComment $comment, string $text): string
    {
        return self::network($account) === 'linkedin'
            ? $this->linkedIn->reply($account, $comment->external_id, $comment->post_id, $text)
            : $this->meta->reply($account, $comment->external_id, $text);
    }

    /** @throws CommentActionFailed */
    public function hide(ChannelAccount $account, SocialComment $comment, bool $hidden): void
    {
        if (! self::canHide(self::network($account))) {
            throw new CommentActionFailed(__('LinkedIn no deja ocultar comentarios de otras personas. Puedes contestarlo o marcarlo atendido.'));
        }
        $this->meta->hide($account, $comment->external_id, $hidden);
    }

    /**
     * Lo público de la publicación, o null si la red no la deja leer.
     *
     * @return array{url: string|null, text: string|null, image: string|null}|null
     */
    public function post(ChannelAccount $account, string $postId): ?array
    {
        return self::network($account) === 'linkedin' ? $this->linkedIn->post($account, $postId) : $this->meta->post($account, $postId);
    }
}
