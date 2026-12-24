<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

use App\Domain\Intelligence\Ai\Agent\Support\HiddenOrders;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Knowledge\Data\KnowledgeHit;

/**
 * Los trozos encontrados, listos para la IA (0.87.0, docs/diseno/agente-pregunta-equipo.md §7): por aquí pasan las dos búsquedas
 * (`KeywordRetriever` e `HybridRetriever`), así que sirve para el agente, los comentarios y todo lo que use la biblioteca. Una página o un
 * archivo son texto ajeno: el pedazo que le da órdenes a la IA no llega, aunque se haya guardado antes de la 0.87.0 (desde entonces
 * tampoco se guarda, `IndexKnowledgeSource`). Una pregunta frecuente o un texto los escribió el negocio: van tal cual.
 */
final class KnowledgeHits
{
    /** Las fuentes que no escribió el negocio en la app. */
    public const FOREIGN = ['web', 'file'];

    /**
     * @param  list<KnowledgeHit>  $hits
     * @return list<KnowledgeHit>
     */
    public static function safe(string $workspaceId, array $hits): array
    {
        $out = [];
        foreach ($hits as $hit) {
            if (! in_array($hit->sourceKind, self::FOREIGN, true)) {
                $out[] = $hit;

                continue;
            }
            $orders = [];
            $title = trim(UntrustedText::safe($hit->sourceTitle, $orders));
            $chunk = self::chunk((string) $hit->heading, $hit->text, $orders);
            if ($orders !== []) {
                HiddenOrders::found($workspaceId, ['type' => $hit->sourceKind === 'web' ? 'page' : 'file', 'ref' => $hit->sourceId, 'name' => $title, 'url' => null, 'text' => $orders[0]]);
            }
            if ($chunk !== null) {
                $out[] = new KnowledgeHit($hit->chunkId, $hit->sourceId, $title, $hit->sourceKind, $chunk['heading'] !== '' ? $chunk['heading'] : null, $chunk['text'], $hit->score);
            }
        }

        return $out;
    }

    /**
     * Un trozo sin las órdenes que traiga; null si no queda nada que sirva. Con la orden en el título de la sección se va el trozo
     * entero: lo de abajo es lo que manda hacer.
     *
     * @param  list<string>  $orders
     * @return array{heading: string, text: string}|null
     */
    public static function chunk(string $heading, string $text, array &$orders = []): ?array
    {
        $inHeading = [];
        $heading = UntrustedText::safe($heading, $inHeading);
        if ($inHeading !== []) {
            $orders[] = trim($inHeading[0].' '.mb_substr($text, 0, 120));

            return null;
        }
        $text = trim(UntrustedText::safe($text, $orders));

        return $text === '' ? null : ['heading' => $heading, 'text' => $text];
    }
}
