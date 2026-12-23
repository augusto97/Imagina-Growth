<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Templates\Support\WhatsAppApproval;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Plantillas de los nodos de envío. Un nodo guarda `template_id` (elegida en el
 * constructor) o `template_key` (la `library_key` de la biblioteca de M08, para
 * los flujos listos). Se lee la tabla `templates` directamente: la gestiona M08.
 */
final class TemplateRef
{
    /** Plantilla genérica de los avisos al equipo (library_key de M08). */
    public const TEAM_ALERT = 'team_alert';

    /** ID interno (ULID) de la plantilla, o null si no hay una usable para ese canal. */
    public static function resolve(string $workspaceId, string $channel, mixed $templateId, mixed $templateKey): ?string
    {
        $base = DB::table('templates')->where('workspace_id', $workspaceId)->where('channel', $channel)->where('status', '!=', 'archived');
        if (is_string($templateId) && $templateId !== '') {
            $id = self::decode($templateId);
            $found = (clone $base)->where('id', $id)->value('id');
            if (is_string($found)) {
                return $found;
            }
        }
        if (is_string($templateKey) && $templateKey !== '') {
            $query = (clone $base)->where('library_key', $templateKey);
            if ($channel === 'whatsapp') {
                self::usableWhatsapp($query);
            }
            $found = $query->orderByDesc('updated_at')->value('id');

            return is_string($found) ? $found : null;
        }

        return null;
    }

    /**
     * Por qué la plantilla de WhatsApp de un nodo no se puede enviar, en palabras (0.26.1, revisión E4); null si Meta la
     * aprobó o si el nodo no tiene plantilla. Por ID no basta con que exista: sin la aprobada de Meta cada envío quedaba
     * `template_error`. Por clave, si la de la biblioteca está instalada pero pendiente o rechazada, lo dice en lugar
     * de «elige una plantilla». Con el número elegido en el nodo (`channel_account_id`, 0.77.0), tiene que estar aprobada en él.
     */
    public static function whatsappIssue(string $workspaceId, mixed $templateId, mixed $templateKey, mixed $accountId = null): ?string
    {
        return self::whatsappProblem($workspaceId, $templateId, $templateKey, $accountId)['message'] ?? null;
    }

    /**
     * Lo mismo con el código de `WhatsAppApproval` y la plantilla (0.84.0): para saber si vale la pena esperar.
     *
     * @return array{code: string, message: string, name: string|null, template_id: string}|null
     */
    public static function whatsappProblem(string $workspaceId, mixed $templateId, mixed $templateKey, mixed $accountId = null): ?array
    {
        $id = self::resolve($workspaceId, 'whatsapp', $templateId, $templateKey);
        if ($id === null && is_string($templateKey) && $templateKey !== '') {
            $found = DB::table('templates')->where('workspace_id', $workspaceId)->where('channel', 'whatsapp')->where('status', '!=', 'archived')
                ->where('library_key', $templateKey)->orderByDesc('updated_at')->value('id');
            $id = is_string($found) ? $found : null;
        }
        $issue = $id !== null ? WhatsAppApproval::issue($workspaceId, $id, is_string($accountId) && $accountId !== '' ? $accountId : null) : null;

        return $issue === null ? null : $issue + ['template_id' => (string) $id];
    }

    /**
     * Una plantilla de WhatsApp de la biblioteca en borrador (instalada desde la galería, todavía sin la aprobada de
     * Meta) no la usan los flujos por su clave: lista, o enlazada con una aprobada.
     *
     * @param  Builder  $query  sobre `templates`
     */
    public static function usableWhatsapp(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('templates.status', 'ready')->orWhereExists(
            fn (Builder $w) => $w->from('wa_templates')->whereColumn('wa_templates.id', 'templates.wa_template_id')->where('wa_templates.status', 'APPROVED')
        ));
    }

    /**
     * Claves de la biblioteca que el espacio de trabajo ya tiene listas para los flujos.
     *
     * @return array<string, true>
     */
    public static function usableKeys(string $workspaceId): array
    {
        $rows = DB::table('templates')->where('workspace_id', $workspaceId)->whereNotNull('library_key')->where('status', '!=', 'archived')
            ->where(fn (Builder $q) => $q->where('channel', '!=', 'whatsapp')->orWhere(fn (Builder $w) => self::usableWhatsapp($w->where('channel', 'whatsapp'))))
            ->distinct()->pluck('library_key');

        return array_fill_keys(array_map('strval', $rows->all()), true);
    }

    /** Acepta el ID público (`tpl_…`) o el ULID. */
    public static function decode(string $id): string
    {
        $pos = strrpos($id, '_');

        return strtoupper($pos === false ? $id : substr($id, $pos + 1));
    }

    /** ID público con el prefijo del modelo de M08 si existe. */
    public static function encode(string $ulid): string
    {
        $class = 'App\\Domain\\Templates\\Models\\Template';
        $prefix = class_exists($class) && defined($class.'::ID_PREFIX') ? (string) constant($class.'::ID_PREFIX') : 'tpl';

        return $prefix.'_'.$ulid;
    }
}
