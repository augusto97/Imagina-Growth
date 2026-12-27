<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Support;

use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;

/** Lo que se le avisa a quien administra las conexiones sobre los productos del archivo (0.95.0, docs/avisos.md §1): una vez por problema y una por pregunta. */
final class FeedNotices
{
    /** Dos veces seguidas sin poder actualizarlos. */
    public static function failing(ProductFeed $feed, Site $site, Workspace $workspace): void
    {
        $text = FeedProblemText::of((string) ($feed->problem['reason'] ?? ''), (array) ($feed->problem['params'] ?? []), $site->platform);
        $since = $feed->data_at?->timezone($workspace->timezone)->translatedFormat('j \d\e F');

        self::send($workspace, $site, 'product_feed.failing', __('Los productos de :site no se están actualizando', ['site' => $site->host]),
            $text['title'].'. '.$text['help'].($since !== null ? ' '.__('Mientras tanto tu agente usa los del :date.', ['date' => $since]) : ''), $feed);
    }

    /** Llegó algo que solo el dueño sabe si está bien. */
    public static function question(ProductFeed $feed, Site $site, Workspace $workspace): void
    {
        $question = (array) $feed->question;
        [$title, $body] = match ($question['kind'] ?? '') {
            'fewer' => [__('Hoy vienen :after de tus :before productos', ['after' => self::number($question['after'] ?? 0), 'before' => self::number($question['before'] ?? 0)]), __('¿Quitamos los demás? Hasta que contestes, tu agente sigue ofreciendo los que ya estaban.')],
            'prices' => [__('Cambiaron de golpe los precios de :site', ['site' => $site->host]), __(':after de :before cambiaron más del 60 %. Míralos y dinos si están bien: hasta entonces valen los de antes.', ['after' => self::number($question['after'] ?? 0), 'before' => self::number($question['before'] ?? 0)])],
            default => [__('Tenemos una pregunta sobre los precios de :site', ['site' => $site->host]), __('El archivo cambió y no sabemos cómo leer un precio. Contesta una vez y seguimos: mientras tanto valen los de antes.')],
        };
        self::send($workspace, $site, 'product_feed.question', $title, $body, $feed);
    }

    private static function send(Workspace $workspace, Site $site, string $kind, string $title, string $body, ProductFeed $feed): void
    {
        DeliverTeamNotice::for($workspace, new TeamNotice(kind: $kind, group: 'connections', title: $title, body: $body, path: 'sitios/'.$site->publicId().'#productos', dedupe: $kind.':'.$feed->id.':'.now()->getTimestamp()));
    }

    private static function number(mixed $value): string
    {
        return number_format((int) $value, 0, ',', '.');
    }
}
