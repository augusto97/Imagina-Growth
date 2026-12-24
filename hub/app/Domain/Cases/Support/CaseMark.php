<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Cases\Models\SupportCase;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Segments\Support\SegmentSignals;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Si una persona tiene un caso abierto, anotado en su ficha (`contacts.case_open`, 0.91.0, docs/diseno/casos-pqr-ayuda.md §2.6). Así `SendPolicy`
 * lo sabe sin una consulta por persona, también en una campaña de 50.000, y un negocio sin casos no gasta ninguna.
 *
 * Solo esta clase escribe esa columna, y siempre contando otra vez los casos: nunca sumando ni restando, que con dos cambios a la vez dejaría a
 * alguien sin promociones para siempre. La llaman `SupportCase` (cuando uno cambia), `MoveContactData` (al unir o separar fichas), `CasePrivacy` (al
 * borrar sus datos) y, cada noche, `igr:cases:marks`.
 */
final class CaseMark
{
    public const NONE = 0;

    /** Una solicitud o una sugerencia: sigue recibiendo todo. */
    public const OPEN = 1;

    /** Una queja, un reclamo, una devolución o una garantía (`SupportCase::UPSET`). */
    public const UPSET = 2;

    private const CHUNK = 500;

    /** ¿No le llegan promociones porque está reclamando? Es la pregunta de `SendPolicy`; se apaga en los ajustes de los casos. */
    public static function quiet(Workspace $workspace, Contact $contact): bool
    {
        return self::of($contact) === self::UPSET && (bool) $workspace->setting('cases.quiet', true);
    }

    /** NONE, OPEN o UPSET. Con la ficha traída a medias se pregunta: no saberlo nunca cuenta como «no reclama». */
    public static function of(Contact $contact): int
    {
        $row = $contact->getAttributes();

        return (int) (array_key_exists('case_open', $row) ? $row['case_open'] : DB::table('contacts')->where('id', $contact->id)->value('case_open'));
    }

    /**
     * Cuenta otra vez los casos de esas personas, en una sola sentencia: si dos cambios de la misma persona llegan juntos, el segundo espera al primero
     * y ve lo que dejó.
     *
     * @param  array<array-key, string|null>  $contactIds
     */
    public static function refresh(string $workspaceId, array $contactIds): void
    {
        [$open, $upset] = [self::marks(SupportCase::OPEN), self::marks(SupportCase::UPSET)];
        foreach (array_chunk(array_values(array_unique(array_filter($contactIds))), self::CHUNK) as $ids) {
            $these = self::marks($ids);
            DB::transaction(fn (): int => DB::update("UPDATE contacts c LEFT JOIN (
                    SELECT contact_id, MAX(CASE WHEN kind IN ($upset) THEN ".self::UPSET.' ELSE '.self::OPEN." END) AS mark
                    FROM support_cases WHERE workspace_id = ? AND contact_id IN ($these) AND status IN ($open) GROUP BY contact_id
                ) s ON s.contact_id = c.id
                SET c.case_open = COALESCE(s.mark, ".self::NONE.") WHERE c.workspace_id = ? AND c.id IN ($these)",
                [...SupportCase::UPSET, $workspaceId, ...$ids, ...SupportCase::OPEN, $workspaceId, ...$ids]), 3);
        }
    }

    /**
     * El visitante del chat de la web comprobó quién es (0.93.0, `HandOver`): lo que abrió ahí ya va a su nombre, y ahora sí sabemos que es esa persona.
     */
    public static function handedOver(string $workspaceId, string $chatId, string $visitorId, string $personId): void
    {
        $cases = fn () => DB::table('support_cases')->where('workspace_id', $workspaceId)->where('conversation_id', $chatId)->where('contact_id', $personId);
        if ($cases()->exists()) {
            $cases()->where('known', false)->whereIn('created_via', ['agent', 'chat'])->update(['known' => true, 'updated_at' => now()]);
            self::refresh($workspaceId, [$visitorId, $personId]);
            foreach ([$visitorId, $personId] as $id) {
                DB::afterCommit(fn () => rescue(fn () => SegmentSignals::contact($workspaceId, $id, SegmentSignals::CASE_MOVED))); // sus grupos (0.94.0)
            }
        }
    }

    /** @param list<string> $values */
    private static function marks(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }
}
