<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;

/**
 * Lo que el agente aprendió de un chat puede traer el nombre o el caso de una persona (0.91.0): en la página de ayuda espera a que alguien lo lea,
 * también si cambia algo que ya estaba a la vista. Aquí se decide qué viene de un chat; quien escribe en la biblioteca o en la ficha lo dice al
 * guardar (`from_chat` en SaveKnowledgeSource, `policies` en la ficha).
 */
final class FromChat
{
    /** De dónde salen las reglas que se aprendieron de lo que pasó en un chat. */
    private const LESSONS = ['correction', 'team_reply', 'edited', 'question'];

    /**
     * ¿Estos cambios traen algo de un chat? Se corrigió una respuesta ahí, o juntan una regla o una pregunta que salió de uno y que nadie ha leído
     * para mostrarla. Juntar dos que ya son de todos no la aparta.
     *
     * @param  list<array<string, string>>  $changes
     */
    public static function brings(Workspace $workspace, array $changes, ?string $conversationId = null): bool
    {
        if ($conversationId !== null) {
            return true;
        }
        $ids = fn (string $prefix): array => array_values(array_filter(array_map(fn (array $c): ?string => PrefixedId::decode($prefix, (string) ($c['ref'] ?? '')), $changes)));
        [$lessons, $sources] = [$ids(AgentLesson::ID_PREFIX), $ids(KnowledgeSource::ID_PREFIX)];
        if ($lessons !== [] && AgentLesson::query()->where('workspace_id', $workspace->id)->whereIn('id', $lessons)
            ->where(fn ($q) => $q->whereIn('source', self::LESSONS)->orWhereNotNull('conversation_id'))->exists()) {
            return true;
        }

        return $sources !== [] && KnowledgeSource::query()->where('workspace_id', $workspace->id)->whereIn('id', $sources)->where('from_chat', true)->get(['id', 'public_checked'])
            ->contains(fn (KnowledgeSource $s): bool => ! in_array(HelpItems::CHAT, (array) $s->public_checked, true));
    }

    /** La fuente queda por leer: lo que alguien ya leyó fue el texto de antes. */
    public static function mark(KnowledgeSource $source): void
    {
        $source->forceFill(['from_chat' => true, 'public_checked' => self::unread((array) $source->public_checked)]);
    }

    /**
     * Las políticas de la ficha que están en la página y cambiaron con algo de un chat. Se llama con la ficha ya cambiada y antes de guardarla.
     *
     * @param  array<string, string>  $before  la ficha como estaba (`AgentSettings::profileTexts`)
     */
    public static function policies(AgentSettings $settings, array $before): void
    {
        $public = HelpItems::shownPolicies($settings);
        $now = $settings->profileTexts();
        $touched = array_filter(array_keys($public), fn (string $key): bool => trim($now[$key] ?? '') !== trim($before[$key] ?? ''));
        foreach ($touched as $key) {
            $public[$key] = ['checked' => self::unread($public[$key]['checked']) ?? [], 'chat' => true] + $public[$key];
        }
        if ($touched !== []) {
            $settings->forceFill(['public_profile' => $public]);
        }
    }

    /**
     * @param  array<mixed>  $checked
     * @return list<string>|null
     */
    private static function unread(array $checked): ?array
    {
        return array_values(array_filter($checked, fn ($mark): bool => is_string($mark) && $mark !== HelpItems::CHAT)) ?: null;
    }
}
