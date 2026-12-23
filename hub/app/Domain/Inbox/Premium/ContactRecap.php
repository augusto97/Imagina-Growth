<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Premium;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Features\Summaries\ProfileSummary;
use App\Domain\Intelligence\Ai\Support\NarrativeWriter;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\NumberStyle;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Resumen del contacto en 3 líneas con «Regenerar» (0.19.0, función `profile_summary`; competencia-experiencia.md §3
 * #27): quién es, qué pasa ahora y qué conviene hacer, **el mismo** en el perfil del contacto y en el del chat.
 *
 * - Hechos = los agregados del perfil (`ProfileSummary::facts`, sin correo, teléfono ni dirección) y los destacados
 *   (`ContactHighlights::facts`); toda cifra del resumen está ahí (`NarrativeWriter`, CLAUDE.md §3.6). Sin IA, tres
 *   líneas armadas con los mismos hechos.
 * - En caché mientras los hechos no cambien (30 días). «Regenerar» pide otra versión aunque no cambien, hasta 6 veces por
 *   hora por contacto (`RateLimiter`).
 */
final class ContactRecap
{
    public const REGENERATE_PER_HOUR = 6;

    public function __construct(private readonly NarrativeWriter $writer) {}

    /**
     * @return array{lines: list<string>, source: string, generated_at: string, kind: string}
     */
    public function for(Workspace $workspace, Contact $contact, bool $regenerate = false): array
    {
        $highlights = ContactHighlights::for($contact);
        $facts = self::facts($workspace, $contact, $highlights);
        $key = RedisKey::for($workspace->id, 'contact-recap:'.$contact->id.':'.md5((string) json_encode($facts)));
        if (! $regenerate) {
            /** @var array{lines: list<string>, source: string, generated_at: string, kind: string}|null $cached */
            $cached = Cache::get($key);
            if ($cached !== null) {
                // Lo escrito sin IA se arma cada vez: no cuesta nada y toma los textos de hoy.
                return $cached['source'] === 'ai' ? $cached : ['lines' => self::template($facts, (string) $workspace->currency)] + $cached;
            }
        }
        $result = $this->writer->write(
            AiRequest::ask($workspace->id, 'profile_summary', self::system(), ($regenerate ? "Escribe una versión nueva, con otras palabras.\n\n" : '')."Datos del cliente (JSON):\n".json_encode($facts, JSON_UNESCAPED_UNICODE), self::schema()),
            $facts,
            fn () => implode("\n", self::template($facts, (string) $workspace->currency)),
        );
        $lines = $result->fromAi() && is_array($result->json)
            ? array_values(array_filter(array_map(fn ($k) => trim((string) ($result->json[$k] ?? '')), ['quien', 'ahora', 'siguiente']), fn (string $l) => $l !== ''))
            : self::template($facts, (string) $workspace->currency);
        if (count($lines) < 3) {
            $lines = self::template($facts, (string) $workspace->currency);
        }
        $out = ['lines' => array_map(fn (string $l) => mb_substr($l, 0, 220), $lines), 'source' => $result->source, 'generated_at' => now()->toIso8601String(), 'kind' => $highlights['kind']];
        Cache::put($key, $out, now()->addDays(30));

        return $out;
    }

    /** Si todavía se puede regenerar en esta hora (y lo cuenta). */
    public static function regenerateAllowed(Contact $contact): bool
    {
        return RateLimiter::attempt('contact-recap:'.$contact->id, self::REGENERATE_PER_HOUR, fn () => true, 3600) !== false;
    }

    /**
     * @param  array{kind: 'store'|'services', items: list<array{key: string, value: array<string, mixed>|null, empty?: string}>}  $highlights
     * @return array<string, mixed>
     */
    public static function facts(Workspace $workspace, Contact $contact, array $highlights): array
    {
        $profile = ProfileSummary::facts($workspace, $contact);
        if ($highlights['kind'] === 'services' && (int) ($profile['pedidos'] ?? 0) === 0) {
            unset($profile['pedidos'], $profile['gasto_total'], $profile['ticket_promedio']);
        }

        return $profile + ContactHighlights::facts($highlights, $workspace->timezone ?: 'America/Bogota');
    }

    public static function system(): string
    {
        return 'Eres un asesor comercial de un negocio de Latinoamérica (tienda o servicios). Con los datos de un cliente escribe en español neutro tres líneas cortas (máximo 20 palabras cada una): '
            .'«quien», quién es para el negocio (cuánto compra o qué busca); «ahora», qué está pasando con él (último pedido o contacto, próxima cita o compra, riesgo); '
            .'«siguiente», la acción concreta que conviene hacer hoy. Usa solo cifras de los datos, tal como están o redondeadas; si un dato falta, no lo menciones ni lo supongas. '
            .NumberStyle::reportRule().' Sin listas, títulos ni saludos.';
    }

    /** @return array<string, mixed> */
    private static function schema(): array
    {
        return ['type' => 'object', 'properties' => ['quien' => ['type' => 'string'], 'ahora' => ['type' => 'string'], 'siguiente' => ['type' => 'string']],
            'required' => ['quien', 'ahora', 'siguiente'], 'additionalProperties' => false];
    }

    /** «hoy», «ayer» o «hace N días»: nunca «hace 0 días». */
    private static function lastContact(int $days): string
    {
        return match (true) {
            $days <= 0 => __('El último contacto fue hoy.'),
            $days === 1 => __('El último contacto fue ayer.'),
            default => trans_choice('El último contacto fue hace :count día.|El último contacto fue hace :count días.', $days),
        };
    }

    /** «30 de diciembre», y con el año si es otro. */
    private static function day(mixed $date): string
    {
        $day = CarbonImmutable::parse((string) $date);

        return PublicBooking::es($day)->isoFormat($day->isSameYear(CarbonImmutable::now()) ? 'D [de] MMMM' : 'D [de] MMMM [de] YYYY');
    }

    /**
     * Las tres líneas sin IA, con los mismos hechos.
     *
     * @param  array<string, mixed>  $facts
     * @return list<string>
     */
    public static function template(array $facts, string $currency): array
    {
        if (($facts['tipo'] ?? 'tienda') === 'servicios') {
            $who = isset($facts['etapa_del_lead'])
                ? (isset($facts['servicio_de_interes']) ? __('Lead en «:stage», interesado en :service.', ['stage' => $facts['etapa_del_lead'], 'service' => $facts['servicio_de_interes']]) : __('Lead en «:stage».', ['stage' => $facts['etapa_del_lead']]))
                : __('Todavía no tiene un lead abierto.');
            $now = isset($facts['proxima_cita'])
                ? __('Tiene una cita el :date.', ['date' => self::day($facts['proxima_cita'])])
                : (isset($facts['dias_desde_el_ultimo_contacto']) ? self::lastContact((int) $facts['dias_desde_el_ultimo_contacto']) : __('No tiene cita agendada.'));
            $next = isset($facts['proxima_cita']) ? __('Confírmale la cita y lo que debe traer.') : (($facts['temperatura'] ?? null) === 'hot' ? __('Llámalo o escríbele hoy: está caliente.') : __('Proponle una cita o el siguiente paso.'));

            return [$who, $now, $next];
        }
        $who = ProfileSummary::template($facts, $currency);
        $now = match ($facts['riesgo_de_abandono'] ?? null) {
            'high' => __('Tiene riesgo alto de no volver a comprar.'),
            'medium' => __('Tiene riesgo medio de no volver a comprar.'),
            default => isset($facts['proxima_compra_esperada']) ? __('Se espera su próxima compra cerca del :date.', ['date' => self::day($facts['proxima_compra_esperada'])]) : __('Sin señales de riesgo por ahora.'),
        };
        $next = (int) ($facts['pedidos'] ?? 0) === 0
            ? __('Ayúdalo a hacer su primera compra.')
            : (in_array($facts['riesgo_de_abandono'] ?? null, ['high', 'medium'], true) ? __('Escríbele con una razón para volver.') : __('Recomiéndale algo que combine con lo que ya compró.'));

        return [$who, $now, $next];
    }
}
