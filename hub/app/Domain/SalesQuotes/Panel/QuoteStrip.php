<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Panel;

use App\Domain\SalesQuotes\Models\SalesQuote;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Las cotizaciones de una persona donde se le atiende (0.92.0, docs/diseno/venta-en-el-chat.md §2.4): la franja del chat y del lead lleva las que
 * todavía piden algo, y el perfil, todas. Abrir un chat de alguien sin cotizaciones cuesta una sola consulta por índice.
 */
final class QuoteStrip
{
    /** Hasta cuándo se sigue mostrando una que ya no se mueve: un borrador, una que venció o a la que dijeron que no. */
    private const STALE_DAYS = 14;

    /** Una aceptada que todavía debe se queda más: falta cobrarla. */
    private const OWED_DAYS = 90;

    private const MAX = 10;

    /** El orden en que importan: las que esperan respuesta, los borradores, las aceptadas y lo demás. */
    private const ORDER = ['viewed' => 0, 'sent' => 0, 'draft' => 1, 'accepted' => 2, 'expired' => 3, 'declined' => 3];

    public function __construct(private readonly QuotePresenter $show) {}

    /**
     * Las que siguen vivas, la más importante primero. Vacío si quien mira no usa el embudo.
     *
     * @return list<array<string, mixed>>
     */
    public function of(?string $contactId): array
    {
        if ($contactId === null || ! Gate::allows('ws.useLeads')) {
            return [];
        }
        $recent = now()->subDays(self::STALE_DAYS);
        $quotes = QuoteAccess::visible()->where('contact_id', $contactId)->where(fn (Builder $w) => $w
            // Las que esperan respuesta y las que vencieron hace poco, las haya marcado o no la tarea que las vence.
            ->where(fn (Builder $x) => $x->whereIn('status', [...SalesQuote::WAITING, 'expired'])->where('expires_at', '>=', $recent))
            ->orWhere(fn (Builder $x) => $x->where('status', 'accepted')->where('accepted_at', '>=', now()->subDays(self::OWED_DAYS)))
            ->orWhere(fn (Builder $x) => $x->where('status', 'declined')->where('declined_at', '>=', $recent))
            ->orWhere(fn (Builder $x) => $x->where('status', 'draft')->where('updated_at', '>=', $recent)))
            ->orderByDesc('id')->limit(self::MAX)->get()->all();
        // Una aceptada y ya pagada se queda unos días, para ver que ya quedó; las demás, mientras falte cobrarlas.
        $rows = array_values(array_filter($this->show->rows(array_values($quotes)), fn (array $r): bool => $r['state'] !== 'accepted' || ($r['money']['kind'] ?? null) !== null
            || max($r['accepted_at'], $r['money']['paid_at'] ?? '') >= $recent->toIso8601String()));
        usort($rows, fn (array $a, array $b): int => (self::ORDER[$a['state']] ?? 4) <=> (self::ORDER[$b['state']] ?? 4));

        return $rows;
    }

    /**
     * Las últimas de esa persona, con cualquier estado: para su perfil. Vacío si quien mira no usa el embudo.
     *
     * @return list<array<string, mixed>>
     */
    public function all(?string $contactId): array
    {
        if ($contactId === null || ! Gate::allows('ws.useLeads')) {
            return [];
        }

        return $this->show->rows(array_values(QuoteAccess::visible()->where('contact_id', $contactId)->orderByDesc('id')->limit(30)->get()->all()));
    }
}
