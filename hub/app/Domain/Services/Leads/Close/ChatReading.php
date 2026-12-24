<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Contacts\Support\ContactFieldValues;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Lo que la lectura del chat que llena la ficha (`Brief\BriefExtractor`) saca además desde la 0.92.0, **en la misma llamada a la IA**: en qué quedó la
 * conversación, por qué no compró y los campos propios que pide alguna etapa. Cada cosa vale solo si trae la frase del chat de donde salió: sin
 * frase, o con una que nadie escribió, no hay propuesta. La IA no pone fechas: copia las palabras («el lunes») y el día lo saca `SaidDay`.
 */
final class ChatReading
{
    /** `sigue.tipo` => lo que guarda el lead (`StatusLine`). */
    private const KINDS = ['negocio_manda' => 'we_send', 'cliente_manda' => 'they_send', 'hablar' => 'talk', 'pasa' => 'visit', 'paga' => 'pay', 'consulta' => 'ask_someone', 'piensa' => 'thinking', 'compara' => 'comparing'];

    /** Motivos que no se leen en una frase del cliente: no contestar es un silencio, y «Otro» no dice nada. */
    private const UNSAID = ['no_answer', LostReasons::OTHER];

    /**
     * @param  array<string, string>  $reasons  los motivos que se pueden leer: clave => nombre
     * @param  array<string, ContactField>  $fields  los campos propios que faltan
     */
    private function __construct(private readonly array $reasons, private readonly array $fields, private readonly string $timezone) {}

    public static function for(Workspace $workspace, ?Lead $lead, ?Contact $contact): self
    {
        $list = LostReasons::for($workspace->id);
        $pipeline = $lead !== null ? Pipelines::for($lead) : Pipelines::existing();
        $asked = [];
        foreach ($pipeline !== null ? StageAsks::of($pipeline) : [] as $asks) {
            foreach ($asks as $ask) {
                $key = StageAsks::customKey($ask['field']);
                if ($key !== null) {
                    $asked[$key] = true;
                }
            }
        }
        $has = array_filter((array) ($contact?->getAttribute('custom_attributes') ?? []), fn ($v) => $v !== null && $v !== '');
        $wanted = array_slice(array_diff(array_map('strval', array_keys($asked)), array_map('strval', array_keys($has))), 0, StageAsks::MAX);
        $fields = $wanted === [] ? [] : ContactField::query()->whereIn('key', $wanted)->where('is_sensitive', false)->orderBy('position')->get()->keyBy('key')->all();

        return new self($list->on ? array_diff_key($list->live(), array_flip(self::UNSAID)) : [], $fields, $workspace->timezone ?: 'America/Bogota');
    }

    /** Las instrucciones que se suman a las de la ficha. */
    public function system(): string
    {
        $text = ' sigue: en qué quedó la conversación, solo si quedó algo pendiente y todavía no pasó. tipo: negocio_manda si el negocio quedó de mandarle algo o el cliente se lo pidió; '
            .'cliente_manda si el cliente quedó de mandar algo; hablar si el cliente pidió que lo llamen o le escriban otro día; pasa si el cliente va a ir al negocio; paga si el cliente dijo que va a pagar; '
            .'consulta si lo va a consultar con alguien; piensa si lo está pensando; compara si está comparando con otras opciones; vacío si no quedó nada claro. '
            .'que: qué cosa se espera o con quién lo consulta, con las mismas palabras del chat («los colores», «con mi socio»). '
            .'cuando: las palabras con las que se dijo el día o la hora («el lunes», «mañana a las 3»), sin convertirlas en una fecha; vacío si no se dijo. '
            .'frase: el fragmento exacto del mensaje, del Cliente o del Negocio, donde se dijo.';
        if ($this->reasons !== []) {
            $text .= ' no_compra: por qué el cliente dijo que no compra o que ya no quiere. motivo: '
                .implode('; ', array_map(fn (string $key, string $label) => $key.' («'.$label.'»)', array_keys($this->reasons), $this->reasons))
                .'; vacío si no dijo que no o no dijo por qué: preguntar el precio o pedir un descuento no es un motivo. frase: el fragmento exacto del Cliente que lo dice.';
        }
        if ($this->fields !== []) {
            $text .= ' otros: estos datos, solo si el Cliente los dijo; el valor con sus palabras (una fecha, AAAA-MM-DD; sí o no; o una de las opciones tal cual) y la frase exacta: '
                .implode('; ', array_map(fn (ContactField $f) => $f->key.' = '.$f->label.match ($f->type) {
                    'number' => ' (número)', 'date' => ' (fecha)', 'bool' => ' (sí o no)', 'enum' => ' (opciones: '.implode(', ', $f->optionList()).')', default => ''
                }, $this->fields)).'.';
        }

        return $text;
    }

    /** @return array<string, array<string, mixed>> lo que se suma al esquema de la ficha, por clave */
    public function schema(): array
    {
        $object = fn (array $properties): array => ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
        $text = ['type' => 'string'];
        $out = ['sigue' => $object(['tipo' => ['type' => 'string', 'enum' => [...array_keys(self::KINDS), '']], 'que' => $text, 'cuando' => $text, 'frase' => $text])];
        if ($this->reasons !== []) {
            $out['no_compra'] = $object(['motivo' => ['type' => 'string', 'enum' => [...array_map('strval', array_keys($this->reasons)), '']], 'frase' => $text]);
        }
        if ($this->fields !== []) {
            $out['otros'] = $object(array_map(fn () => $object(['valor' => $text, 'frase' => $text]), $this->fields));
        }

        return $out;
    }

    /**
     * Lo que se puede comprobar en el chat.
     *
     * @param  array<string, mixed>  $json
     * @param  list<array{role: 'customer'|'business'|'other', text: string, at?: CarbonImmutable}>  $transcript  del más viejo al más nuevo
     * @return array{line: array<string, mixed>|null, lost: array{key: string, quote: string}|null, custom: array<string, array{value: string|int|float|bool, quote: string}>}
     */
    public function read(array $json, array $transcript): array
    {
        $customer = array_values(array_map(fn (array $m) => $m['text'], array_filter($transcript, fn (array $m) => $m['role'] === 'customer' && trim($m['text']) !== '')));
        $custom = [];
        foreach ($this->fields as $key => $field) {
            $item = is_array($json['otros'][$key] ?? null) ? $json['otros'][$key] : [];
            $found = ContactFieldValues::fromCustomer($field, (string) ($item['valor'] ?? ''), (string) ($item['frase'] ?? ''), $customer);
            if ($found['ok']) {
                $custom[(string) $key] = ['value' => $found['value'], 'quote' => mb_substr(trim((string) $item['frase']), 0, LeadBrief::QUOTE_MAX)];
            }
        }

        return ['line' => $this->line($json['sigue'] ?? null, $transcript), 'lost' => $this->lost($json['no_compra'] ?? null, $transcript), 'custom' => $custom];
    }

    /**
     * @param  list<array{role: 'customer'|'business'|'other', text: string, at?: CarbonImmutable}>  $transcript
     * @return array<string, mixed>|null
     */
    private function line(mixed $item, array $transcript): ?array
    {
        $kind = is_array($item) ? (self::KINDS[(string) ($item['tipo'] ?? '')] ?? null) : null;
        $quote = is_array($item) ? trim((string) ($item['frase'] ?? '')) : '';
        // Lo que promete el negocio lo puede decir él; lo demás es algo que hace o pide el cliente, y lo dice el cliente.
        $said = $kind !== null ? self::message($quote, $transcript, $kind === 'we_send' ? ['customer', 'business'] : ['customer']) : null;
        if ($said === null) {
            return null;
        }
        $what = trim((string) ($item['que'] ?? ''), " \t\n.,;:¿?¡!");
        $what = $what !== '' && mb_strlen($what) <= 60 && PiiScrubber::scrub($what) === $what && self::message($what, $transcript, ['customer', 'business']) !== null ? $what : null;
        if ($what === null && in_array($kind, ['we_send', 'they_send'], true)) {
            return null; // «espera algo» no le sirve a nadie
        }
        $when = trim((string) ($item['cuando'] ?? ''));
        $day = $when !== '' && LeadBrief::containsWords($said['text'], $when) ? SaidDay::read($when, ($said['at'] ?? CarbonImmutable::now())->setTimezone($this->timezone)) : null;

        return array_filter(['kind' => $kind, 'what' => $what, 'by' => $said['role'], 'at' => ($said['at'] ?? CarbonImmutable::now())->toIso8601String(), 'quote' => mb_substr((string) PiiScrubber::scrub($quote), 0, LeadBrief::QUOTE_MAX)] + ($day ?? []), fn ($v) => $v !== null);
    }

    /**
     * @param  list<array{role: 'customer'|'business'|'other', text: string, at?: CarbonImmutable}>  $transcript
     * @return array{key: string, quote: string}|null
     */
    private function lost(mixed $item, array $transcript): ?array
    {
        $key = is_array($item) ? (string) ($item['motivo'] ?? '') : '';
        $quote = is_array($item) ? trim((string) ($item['frase'] ?? '')) : '';

        return isset($this->reasons[$key]) && self::message($quote, $transcript, ['customer']) !== null ? ['key' => $key, 'quote' => mb_substr((string) PiiScrubber::scrub($quote), 0, LeadBrief::QUOTE_MAX)] : null;
    }

    /**
     * El mensaje más reciente donde alguien escribió esas palabras.
     *
     * @param  list<array{role: 'customer'|'business'|'other', text: string, at?: CarbonImmutable}>  $transcript
     * @param  list<string>  $roles
     * @return array{role: 'customer'|'business'|'other', text: string, at?: CarbonImmutable}|null
     */
    private static function message(string $words, array $transcript, array $roles): ?array
    {
        foreach (array_reverse($transcript) as $m) {
            if ($words !== '' && in_array($m['role'], $roles, true) && LeadBrief::containsWords($m['text'], $words)) {
                return $m;
            }
        }

        return null;
    }
}
