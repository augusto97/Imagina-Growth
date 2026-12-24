<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Panel;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistantWords;
use App\Domain\Messaging\Support\CatalogOrder;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Brief\UpdateLeadBrief;
use App\Domain\Services\Leads\Models\Lead;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * **Con qué empieza una cotización** (0.92.0, docs/diseno/venta-en-el-chat.md §2.1): lo que la persona pidió. Si mandó un pedido desde el catálogo
 * de WhatsApp, ese; si no, la IA lee el chat (función `quote_items`) y dice **qué buscar y cuánto**; sin chat o sin IA, lo que dice el lead.
 *
 * **Ningún precio lo escribe la IA**: ni se le pide ni tiene dónde ponerlo. Sale de `QuoteCatalog`, con el valor de hoy; lo que no está queda
 * en blanco con su aviso (`hint`). Lo que diga y no esté en el chat se descarta, y una cantidad que nadie dijo queda en 1.
 *
 * Nunca da error: sin nada que proponer, el editor empieza en blanco. Lo que leyó la IA se guarda mientras no llegue otro mensaje, para no
 * pagarla dos veces por abrir la misma pantalla.
 *
 * @phpstan-import-type Found from QuoteCatalog
 *
 * @phpstan-type Wanted array{name: string, search: string, quantity: string, unit: string|null, detail: string|null}
 * @phpstan-type Proposed array{name: string, detail: string|null, unit: string|null, quantity: string, price: string|null, source: 'ai'|'catalog'|'service', product_id: string|null, service_id: string|null, hint: 'missing'|'options'|'similar'|null, similar: int, search: string}
 */
final class QuoteProposal
{
    public const FEATURE = 'quote_items';

    private const MESSAGES = 40;

    /** Un pedido de más días ya se habló o se cerró. */
    private const ORDER_DAYS = 7;

    private const MAX_ITEMS = 25;

    private const NUMBERS = [1 => 'un|uno|una', 2 => 'dos|par', 3 => 'tres', 4 => 'cuatro', 5 => 'cinco', 6 => 'seis', 7 => 'siete', 8 => 'ocho', 9 => 'nueve', 10 => 'diez', 11 => 'once', 12 => 'doce', 13 => 'trece',
        14 => 'catorce', 15 => 'quince', 16 => 'dieciseis', 17 => 'diecisiete', 18 => 'dieciocho', 19 => 'diecinueve', 20 => 'veinte', 30 => 'treinta', 40 => 'cuarenta', 50 => 'cincuenta', 100 => 'cien|ciento'];

    public function __construct(private readonly AiGateway $ai, private readonly QuoteCatalog $catalog, private readonly NumberValidator $numbers) {}

    /** @return array{title: string|null, from: 'order'|'chat'|'lead'|null, lines: list<Proposed>} */
    public function for(Contact $contact, ?Conversation $chat, ?Lead $lead, string $currency): array
    {
        $rows = $chat !== null ? Message::query()->where('conversation_id', $chat->id)->where('created_at', '>=', now()->subDays(30))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::MESSAGES)->get()->all() : [];
        $order = $this->order(array_values($rows), $currency);
        if ($order !== []) {
            return ['title' => null, 'from' => 'order', 'lines' => $order];
        }
        $read = $chat !== null ? $this->read($chat, $contact, array_reverse(array_values($rows))) : null;
        if ($read !== null && $read['wanted'] !== []) {
            return ['title' => $read['title'], 'from' => 'chat', 'lines' => array_map(fn (array $w) => $this->line($w, $currency), $read['wanted'])];
        }
        $lead ??= UpdateLeadBrief::openLead($contact->id);
        $wants = $lead !== null ? (LeadBrief::value($lead->brief, 'need') ?? $lead->service) : null;
        if ($wants === null || trim($wants) === '') {
            return ['title' => null, 'from' => null, 'lines' => []];
        }
        $quantity = preg_match('/^\s*(\d{1,6}(?:[.,]\d{1,2})?)\b/', (string) LeadBrief::value($lead->brief, 'quantity'), $m) === 1 ? (float) strtr($m[1], ',', '.') : 1.0;

        return ['title' => mb_substr(trim($wants), 0, 120), 'from' => 'lead', 'lines' => [$this->line(['name' => mb_substr(trim($wants), 0, 200), 'search' => $wants,
            'quantity' => self::quantity($quantity), 'unit' => null, 'detail' => null], $currency)]];
    }

    /**
     * El último pedido que mandó desde el catálogo de WhatsApp, si después no siguió hablando de otra cosa por días.
     *
     * @param  list<Message>  $rows  del más nuevo al más viejo
     * @return list<Proposed>
     */
    private function order(array $rows, string $currency): array
    {
        foreach ($rows as $m) {
            $order = $m->direction === 'in' ? (((array) $m->payload)['order'] ?? null) : null;
            if (! is_array($order) || ! is_array($order['items'] ?? null) || $m->created_at?->lt(now()->subDays(self::ORDER_DAYS))) {
                continue;
            }
            $items = array_values(array_filter($order['items'], is_array(...)));
            $products = CatalogOrder::products($m->workspace_id, array_map(fn (array $i): string => (string) ($i['id'] ?? ''), $items));

            return array_map(function (array $item) use ($products, $currency): array {
                $id = (string) ($item['id'] ?? '');
                $name = (string) ($item['name'] ?? $id);
                $wanted = ['name' => mb_substr($name, 0, 200), 'search' => $name, 'quantity' => self::quantity((float) ($item['qty'] ?? 1)), 'unit' => null, 'detail' => null];

                return isset($products[$id]) ? self::found($wanted, QuoteCatalog::product($products[$id], $currency), 0) : self::blank($wanted);
            }, $items);
        }

        return [];
    }

    /**
     * Lo que dice la IA que pidió, ya revisado contra el chat. Null si no hay nada que leer o no se pudo.
     *
     * @param  list<Message>  $rows  del más viejo al más nuevo
     * @return array{title: string|null, wanted: list<Wanted>}|null
     */
    private function read(Conversation $chat, Contact $contact, array $rows): ?array
    {
        $lines = [];
        $asked = false;
        foreach ($rows as $m) {
            $payload = (array) $m->payload;
            $text = trim(SharedContent::forAi($payload));
            if ($text === '') {
                continue;
            }
            $asked = $asked || $m->direction === 'in';
            $lines[] = ($m->direction === 'in' ? 'Cliente' : (OtherAssistantWords::wrote($m) ? OtherAssistantWords::SPEAKER : 'Negocio')).': '.PiiScrubber::chat(mb_substr($text, 0, 1200), $contact);
        }
        if (! $asked) {
            return null;
        }
        $said = mb_substr(implode("\n", $lines), -9000);
        $key = 'igr:quote-items:'.$chat->workspace_id.':'.$chat->id.':'.hash('xxh128', $said);
        $kept = Cache::get($key);
        if (is_array($kept)) {
            /** @var array{title: string|null, wanted: list<Wanted>} $kept */
            return $kept;
        }
        if (! $this->ai->available($chat->workspace_id)) {
            return null;
        }
        try {
            $result = $this->ai->generate(AiRequest::ask($chat->workspace_id, self::FEATURE, self::system(), "Conversación (la última línea es el mensaje más reciente):\n".$said, self::schema()));
        } catch (AiUnavailable) {
            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        if ($result->refused() || ! is_array($result->json)) {
            return null;
        }
        $read = $this->checked($result->json, $said);
        Cache::put($key, $read, now()->addHours(6));

        return $read;
    }

    /**
     * @param  array<string, mixed>  $json
     * @return array{title: string|null, wanted: list<Wanted>}
     */
    private function checked(array $json, string $said): array
    {
        $words = LeadBrief::normalize($said);
        $true = fn (string $text): bool => $text === '' || $this->numbers->validate($text, [$said])->ok();
        $wanted = [];
        foreach (is_array($json['pide'] ?? null) ? array_slice($json['pide'], 0, self::MAX_ITEMS) : [] as $item) {
            $text = fn (string $k, int $max): string => is_array($item) && is_string($item[$k] ?? null) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $item[$k])), 0, $max) : '';
            [$name, $unit, $detail] = [$text('nombre', 200), $text('unidad', 20), $text('detalle', 300)];
            if ($name === '' || ! $true($name) || ! self::spoken($name, $words)) {
                continue;
            }
            $quantity = is_array($item) && is_numeric($item['cantidad'] ?? null) ? (float) $item['cantidad'] : 1.0;
            $row = ['name' => $name, 'search' => $text('buscar', 200) ?: $name, 'quantity' => self::quantity(self::said($quantity, $said) ? $quantity : 1.0), 'unit' => $unit !== '' && $true($unit) ? $unit : null,
                'detail' => $detail !== '' && $true($detail) ? $detail : null];
            // Dos veces lo mismo, sin nada que lo distinga, es una.
            $wanted[mb_strtolower($row['name'].'|'.$row['detail'])] ??= $row;
        }
        $title = is_string($json['titulo'] ?? null) ? mb_substr(trim($json['titulo']), 0, 120) : '';

        return ['title' => $title !== '' && $true($title) ? $title : null, 'wanted' => array_values($wanted)];
    }

    /**
     * @param  Wanted  $wanted
     * @return Proposed
     */
    private function line(array $wanted, string $currency): array
    {
        $best = $this->catalog->best($wanted['search'], $wanted['name'].' '.$wanted['detail'], $currency);

        return $best !== null ? self::found($wanted, $best['found'], $best['similar']) : self::blank($wanted);
    }

    /**
     * @param  Wanted  $wanted
     * @param  Found  $found
     * @return Proposed
     */
    private static function found(array $wanted, array $found, int $similar): array
    {
        return ['name' => mb_substr($found['name'], 0, 200), 'detail' => $wanted['detail'], 'unit' => null, 'quantity' => $wanted['quantity'], 'price' => $found['price'],
            'source' => $found['kind'] === 'service' ? 'service' : 'catalog', 'product_id' => $found['kind'] === 'product' ? $found['id'] : null, 'service_id' => $found['kind'] === 'service' ? $found['id'] : null,
            'hint' => $found['options'] ? 'options' : ($similar > 0 ? 'similar' : null), 'similar' => $similar, 'search' => $wanted['search']];
    }

    /**
     * No está en el catálogo ni en la agenda: con las palabras del chat y el precio en blanco.
     *
     * @param  Wanted  $wanted
     * @return Proposed
     */
    private static function blank(array $wanted): array
    {
        return ['name' => $wanted['name'], 'detail' => $wanted['detail'], 'unit' => $wanted['unit'], 'quantity' => $wanted['quantity'], 'price' => null, 'source' => 'ai', 'product_id' => null, 'service_id' => null, 'hint' => 'missing',
            'similar' => 0, 'search' => $wanted['search']];
    }

    /** ¿Alguien lo nombró? Con la mitad de sus palabras basta: la IA lo escribe más corto, en singular o con otra terminación. */
    private static function spoken(string $name, string $words): bool
    {
        $own = array_filter(explode(' ', LeadBrief::normalize($name)), fn (string $w) => mb_strlen($w) >= 4);
        $said = array_filter($own, fn (string $w) => str_contains($words, mb_substr($w, 0, max(4, mb_strlen($w) - 2))));

        return $own === [] ? str_contains($words, LeadBrief::normalize($name)) : count($said) * 2 >= count($own);
    }

    /** ¿Alguien dijo esa cantidad? En cifras («1.200», «24,5»), en letras o en docenas. */
    private static function said(float $n, string $text): bool
    {
        if ($n <= 0 || $n > 999999) {
            return false;
        }
        preg_match_all('/\d+(?:[.,]\d+)*/', $text, $m);
        foreach ($m[0] as $raw) {
            $thousands = (float) preg_replace('/[.,](?=\d{3}(?:\D|$))/', '', $raw);
            if (abs($thousands - $n) < 0.0005 || abs((float) strtr($raw, ',', '.') - $n) < 0.0005 || abs((float) strtr(preg_replace('/[.,](?=\d{3}(?:\D|$))/', '', $raw) ?? '', ',', '.') - $n) < 0.0005) {
                return true;
            }
        }
        $words = ' '.LeadBrief::normalize($text).' ';
        $spelled = self::NUMBERS[(int) $n] ?? null;

        return ($spelled !== null && $n === floor($n) && preg_match('/ (?:'.$spelled.') /', $words) === 1)
            || ($n === 0.5 && preg_match('/ medi[oa] /', $words) === 1)
            || (fmod($n, 6.0) === 0.0 && preg_match('/ docenas? /', $words) === 1);
    }

    private static function quantity(float $n): string
    {
        return number_format($n > 0 ? min($n, 999999.0) : 1.0, 3, '.', '');
    }

    public static function system(): string
    {
        return 'Lees la conversación entre un cliente y un negocio de Latinoamérica (de cualquier tipo) y haces la lista de lo que el cliente quiere que le coticen, para que una persona del negocio le ponga los precios. '
            .'Usa solo lo que se dijo en la conversación. Si el cliente cambió de idea, vale lo último; si ya compró algo o dijo que no lo quiere, no va. No escribas precios ni descuentos, aunque se hayan dicho. '
            .'pide: un elemento por cada producto o servicio distinto. nombre: cómo llamarlo en la cotización, corto y claro. buscar: de una a cinco palabras para encontrarlo en el catálogo, en singular y sin la cantidad. '
            .'cantidad: cuántos pidió; 1 si no lo dijo. unidad: solo si se mide (m², horas, kilos, noches); si no, vacía. '
            .'detalle: lo que lo distingue y que el cliente dijo (color, talla, tamaño, lugar, fecha), en pocas palabras; si no dijo nada, vacío. '
            .'titulo: de qué es la cotización, en menos de seis palabras. Si no pide que le coticen nada, deja la lista vacía.';
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        $fields = ['nombre' => ['type' => 'string'], 'buscar' => ['type' => 'string'], 'cantidad' => ['type' => 'number'], 'unidad' => ['type' => 'string'], 'detalle' => ['type' => 'string']];

        return [
            'type' => 'object',
            'properties' => ['titulo' => ['type' => 'string'], 'pide' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => $fields, 'required' => array_keys($fields), 'additionalProperties' => false]]],
            'required' => ['titulo', 'pide'],
            'additionalProperties' => false,
        ];
    }
}
