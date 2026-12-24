<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says;

use App\Domain\Inbox\Support\InboxRouting;
use App\Domain\Workspaces\Models\Workspace;

/** Las frases con las que el negocio reparte sus chats (0.93.0). Con el reparto apagado no están en uso. */
final class RoutingPhrases implements PhraseUser
{
    public const OWNER = 'routing';

    public const PATH = 'ajustes?seccion=bandeja';

    public function phrases(string $workspaceId): array
    {
        $workspace = Workspace::query()->find($workspaceId);
        if ($workspace === null || $workspace->setting('inbox.auto_assign', true) === false) {
            return [];
        }

        return array_map(fn (string $p): PhraseUse => new PhraseUse($p, PhraseUse::ROUTING, self::OWNER, self::PATH), self::of(InboxRouting::rules($workspace)));
    }

    /** ¿Al guardar el negocio cambiaron las reglas o se prendió o apagó el reparto? */
    public static function changed(Workspace $workspace): bool
    {
        $inbox = fn (mixed $settings): array => array_intersect_key((array) (((array) $settings)['inbox'] ?? []), ['rules' => 1, 'auto_assign' => 1]);

        return $workspace->wasChanged('settings') && $inbox($workspace->getOriginal('settings')) != $inbox($workspace->settings);
    }

    /**
     * Las frases de unas reglas, sin repetir.
     *
     * @param  list<array{when: array<string, string|bool>, to: array<string, string>}>  $rules
     * @return list<string>
     */
    public static function of(array $rules): array
    {
        $out = [];
        foreach ($rules as $rule) {
            $phrase = $rule['when']['says'] ?? null;
            if (is_string($phrase)) {
                $out[Phrase::key($phrase)] ??= $phrase;
            }
        }

        return array_values($out);
    }
}
