<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Queries\ConversationQuality;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Support\NarrativeWriter;
use App\Domain\Intelligence\Insights\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * «Qué cambió esta semana» en los chats (0.18.0, función `conversation_trends`, económica; inteligencia.md §6.14): dos o
 * tres frases con lo que más cambió (temas que subieron o aparecieron, la nota, lo que resolvió la IA) y qué revisar.
 * **Solo con cifras de los hechos** (`NarrativeWriter`: se corrige una vez y si no, el texto sin IA con los mismos
 * hechos). Va en «Desempeño» (una vez al día por negocio, en caché) y en el correo del lunes.
 */
final class QualityTrends
{
    public const FEATURE = 'conversation_trends';

    /** Con menos chats calificados en la semana no hay tendencia que contar. */
    public const MIN_SCORED = 3;

    public function __construct(private readonly NarrativeWriter $writer, private readonly ConversationQuality $quality) {}

    /**
     * La semana (los últimos 7 días, o la que empieza en `$weekStart`) con su texto.
     *
     * @return array{text: string, source: 'ai'|'fallback'|'empty', facts: array<string, mixed>}
     */
    public function week(string $workspaceId, string $currency, ?CarbonInterface $weekStart = null, bool $cached = true): array
    {
        $raw = $this->quality->weekFacts($workspaceId, $weekStart);
        $facts = self::facts($raw, $currency);
        if ((int) $raw['week']['n'] < self::MIN_SCORED) {
            return ['text' => __('Todavía hay pocos chats calificados esta semana para ver qué cambió.'), 'source' => 'empty', 'facts' => $facts];
        }
        $make = function () use ($workspaceId, $facts): array {
            $request = AiRequest::ask($workspaceId, self::FEATURE, self::system(), "Hechos de los chats (JSON):\n".json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), self::schema());
            $result = $this->writer->write($request, $facts, fn (): string => self::fallback($facts), fn ($r) => (string) ($r->json['cambios'] ?? $r->text));

            return ['text' => trim($result->text), 'source' => $result->fromAi() ? 'ai' : 'fallback'];
        };
        $out = $cached ? Cache::remember('ws:'.$workspaceId.':agent:quality:trends:'.md5((string) json_encode($facts)).':'.now()->toDateString(), 86400, $make) : $make();

        return $out + ['facts' => $facts];
    }

    /**
     * Los hechos con las cifras listas para citar (porcentajes, notas y dinero), sin datos de clientes.
     *
     * @param  array<string, mixed>  $f  ConversationQuality::weekFacts()
     * @return array<string, mixed>
     */
    public static function facts(array $f, string $currency): array
    {
        $pct = fn (mixed $r): ?string => is_numeric($r) ? Money::percent((float) $r, 0) : null;
        $note = fn (mixed $a): ?string => is_numeric($a) ? number_format((float) $a, 1, ',', '.') : null;
        $totals = fn (array $t): array => array_filter([
            'chats_calificados' => $t['n'], 'nota_promedio' => $note($t['average']), 'resueltos_por_la_ia' => $pct($t['ai_rate']),
            'sin_resolver' => $pct($t['unresolved_rate']), 'con_nota_baja' => $t['low'], 'ventas' => $t['sales'],
            'valor_ventas' => $t['sales'] > 0 ? Money::format((float) $t['revenue'], $currency) : null,
        ], fn ($v) => $v !== null);
        $topic = fn (array $t): array => array_filter([
            'tema' => $t['name'], 'chats' => $t['chats'], 'semana_anterior' => $t['previous'], 'nota_promedio' => $note($t['average']),
            'resueltos_por_la_ia' => $pct($t['ai_rate']), 'ventas' => $t['sales'],
        ], fn ($v) => $v !== null);

        return array_filter([
            'semana' => $f['from'].' a '.$f['to'],
            'esta_semana' => $totals($f['week']),
            'semana_anterior' => $totals($f['previous']),
            'temas_principales' => array_map($topic, (array) $f['top']),
            'temas_que_subieron' => array_map($topic, (array) $f['rising']),
            'temas_nuevos' => array_map($topic, (array) $f['new']),
            'temas_con_peor_nota' => array_map($topic, (array) $f['worst']),
        ], fn ($v) => $v !== []);
    }

    public static function system(): string
    {
        return 'Eres el analista de atención al cliente de un negocio de Latinoamérica que atiende por WhatsApp con un asistente IA y su equipo. '
            .'Con los hechos de los chats calificados de la semana escribe para el dueño 2 o 3 frases en español neutro: qué cambió frente a la semana anterior '
            .'(temas que subieron o aparecieron, la nota promedio, cuánto resolvió la IA sola) y qué conviene revisar o enseñarle a la IA. '
            .'Usa solo cifras que estén en los hechos, tal como están; no calcules cifras nuevas. Si no cambió nada importante, dilo. Sin datos personales ni nombres de clientes.';
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return ['type' => 'object', 'properties' => ['cambios' => ['type' => 'string']], 'required' => ['cambios'], 'additionalProperties' => false];
    }

    /**
     * El texto sin IA, con los mismos hechos.
     *
     * @param  array<string, mixed>  $facts
     */
    public static function fallback(array $facts): string
    {
        $parts = [];
        $w = (array) ($facts['esta_semana'] ?? []);
        $p = (array) ($facts['semana_anterior'] ?? []);
        if (isset($w['nota_promedio'])) {
            $parts[] = isset($p['nota_promedio'])
                ? __('La nota promedio de tus chats fue :now (la semana anterior, :before).', ['now' => $w['nota_promedio'], 'before' => $p['nota_promedio']])
                : __('La nota promedio de tus chats fue :now.', ['now' => $w['nota_promedio']]);
        }
        if (isset($w['resueltos_por_la_ia'])) {
            $parts[] = __('La IA resolvió sola :rate de los chats.', ['rate' => $w['resueltos_por_la_ia']]);
        }
        $up = $facts['temas_que_subieron'][0] ?? ($facts['temas_nuevos'][0] ?? null);
        if (is_array($up)) {
            $parts[] = __('«:topic» subió a :n chats (antes :before).', ['topic' => $up['tema'], 'n' => $up['chats'], 'before' => $up['semana_anterior']]);
        }
        $bad = $facts['temas_con_peor_nota'][0] ?? null;
        if (is_array($bad) && isset($bad['nota_promedio'])) {
            $parts[] = __('Revisa «:topic»: tiene la nota más baja (:note).', ['topic' => $bad['tema'], 'note' => $bad['nota_promedio']]);
        }

        return $parts !== [] ? implode(' ', $parts) : __('Todavía hay pocos chats calificados esta semana para ver qué cambió.');
    }
}
