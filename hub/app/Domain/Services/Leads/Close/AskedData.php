<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\StageRules;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;

/**
 * Qué se sabe ya de los datos que pide una etapa (0.92.0, docs/diseno/venta-en-el-chat.md §3) y qué falta, para uno o para muchos leads con las
 * mismas pocas consultas (los contactos, los campos propios y `LeadPending`).
 *
 * Un dato está **listo** (lo puso una persona, un formulario o un pago), **leído** (la IA lo sacó del chat y nadie lo ha confirmado) o
 * **vacío**, y en ese caso puede traer una propuesta: la última cotización o el presupuesto que dijo (`SaidMoney`) para el valor, lo que
 * necesita para el servicio, el compromiso que quedó en el chat para el próximo paso. Lo propuesto lleva siempre de dónde salió.
 *
 * @phpstan-import-type Ask from StageAsks
 *
 * @phpstan-type Field array{key: string, label: string, type: string, options: list<string>, must: bool, value: string|int|float|bool|null, at: string|null, quote: string|null, from: string|null}
 */
final class AskedData
{
    public const READY = 'ready';

    public const READ = 'read';

    public const BLANK = 'blank';

    /** El campo propio ya no existe, o no hay de quién. */
    public const GONE = 'gone';

    /** @var array<string, ContactField>|null */
    private ?array $custom = null;

    /**
     * @param  Collection<string, Contact>  $contacts
     */
    private function __construct(private readonly Workspace $workspace, private readonly Collection $contacts, private readonly LeadPending $pending) {}

    /**
     * @param  iterable<int, Lead>  $leads
     * @param  Collection<string, Contact>|null  $contacts  si quien llama ya los leyó
     */
    public static function for(Workspace $workspace, iterable $leads, ?Collection $contacts = null, ?LeadPending $pending = null): self
    {
        $list = collect($leads);
        /** @var Collection<string, Contact> $people */
        $people = $contacts ?? Contact::query()->whereIn('id', $list->pluck('contact_id')->unique()->values()->all())->get()->keyBy('id');

        return new self($workspace, $people, $pending ?? LeadPending::for($list));
    }

    /**
     * Lo que se le pregunta a quien la mueve: lo obligatorio que no está listo (también lo que leyó la IA, para confirmarlo con un toque) y
     * lo opcional que nadie sabe. Con `$strict` (ya contestó, o van varias a la vez), solo lo obligatorio que está vacío.
     *
     * @param  list<Ask>  $asks
     * @return list<Field>
     */
    public function gaps(Lead $lead, array $asks, bool $strict = false): array
    {
        $out = [];
        foreach ($asks as $ask) {
            $state = $this->state($lead, $ask['field']);
            $missing = $ask['must'] ? ($strict ? $state === self::BLANK : in_array($state, [self::BLANK, self::READ], true)) : (! $strict && $state === self::BLANK);
            if ($missing) {
                $out[] = $this->field($lead, $ask, $state);
            }
        }

        return $out;
    }

    /**
     * Lo obligatorio de su etapa que le falta, si ya se pedía cuando entró: la tarjeta lo dice y en la ficha se completa.
     *
     * @return list<Field>
     */
    public function missing(Lead $lead, LeadPipeline $pipeline): array
    {
        $asks = $lead->lost_at !== null ? [] : StageAsks::for($pipeline, $lead->stage);
        $entered = StageRules::since($lead);

        return $asks === [] ? [] : $this->gaps($lead, array_values(array_filter($asks, fn (array $a) => $a['must'] && StageAsks::applies($a, $entered))), true);
    }

    /** @return 'ready'|'read'|'blank'|'gone' */
    public function state(Lead $lead, string $field): string
    {
        $key = StageAsks::customKey($field);
        if ($key !== null) {
            $contact = $this->contacts->get($lead->contact_id);
            if ($contact === null || $this->customField($key) === null) {
                return self::GONE;
            }
            $value = ((array) ($contact->getAttribute('custom_attributes') ?? []))[$key] ?? null;

            return $value !== null && $value !== '' ? self::READY : (LeadProposals::custom($lead, $key) !== null ? self::READ : self::BLANK);
        }

        return match ($field) {
            'value' => (float) ($lead->value_ws ?? 0) > 0 ? self::READY : self::BLANK,
            'service' => trim((string) $lead->service) === '' ? self::BLANK : (self::readFromNeed($lead) ? self::READ : self::READY),
            'next_step' => $this->hasNextStep($lead) ? self::READY : self::BLANK,
            'city' => $this->cityState($lead),
            default => self::briefState($lead, $field),
        };
    }

    /**
     * @param  Ask  $ask
     * @return Field
     */
    private function field(Lead $lead, array $ask, string $state): array
    {
        $field = $ask['field'];
        $key = StageAsks::customKey($field);
        $custom = $key !== null ? $this->customField($key) : null;
        $found = $key !== null ? LeadProposals::custom($lead, $key) : $this->proposal($lead, $field, $state);

        return [
            'key' => $field,
            'label' => $custom !== null ? $custom->label : StageAsks::label($field),
            'type' => $custom !== null ? $custom->type : match ($field) {
                'value' => 'money', 'next_step' => 'step', default => 'text'
            },
            'options' => $custom?->type === 'enum' ? $custom->optionList() : [],
            'must' => $ask['must'],
            'value' => $found['value'] ?? null,
            'at' => $found['at'] ?? null,
            'quote' => $found['quote'] ?? null,
            'from' => $found['from'] ?? null,
        ];
    }

    /**
     * Lo que se puede dejar escrito, con de dónde salió.
     *
     * @return array{value: string|null, at?: string|null, quote: string|null, from: string|null}|null
     */
    private function proposal(Lead $lead, string $field, string $state): ?array
    {
        $said = fn (string $key): ?array => ($value = LeadBrief::value($lead->brief, $key)) === null ? null
            : ['value' => $value, 'quote' => LeadBrief::present($lead->brief)[$key]['quote'] ?? null, 'from' => ($lead->brief[$key]['by'] ?? null) === 'user' ? null : 'customer'];

        switch ($field) {
            case 'value':
                $quote = $this->pending->quote($lead);
                if ($quote !== null && $quote->currency === $this->workspace->currency && (float) $quote->total > 0 && in_array($quote->state(), ['sent', 'viewed', 'accepted', 'expired'], true)) {
                    return ['value' => $quote->total, 'quote' => (string) __('Cotización :number', ['number' => $quote->number]), 'from' => 'quote'];
                }
                $budget = $said('budget');

                return $budget === null ? null : ['value' => SaidMoney::amount($budget['value'], $budget['quote'], (string) $this->workspace->currency), 'quote' => $budget['quote'] ?? $budget['value'], 'from' => 'customer'];
            case 'service':
                return $said('need') ?? null;
            case 'next_step':
                // Lo que se leyó en el chat, con su día; si no, el que ya estaba y se venció.
                return (new StatusLine($this->workspace, $this->pending))->nextStep($lead) ?? (trim((string) $lead->next_step) !== '' ? ['value' => $lead->next_step, 'at' => null, 'quote' => null, 'from' => null] : null);
            case 'need':
                return $said('need') ?? (trim((string) $lead->service) !== '' ? ['value' => $lead->service, 'quote' => null, 'from' => null] : null);
            default:
                return $state === self::READ ? $said($field) : null;
        }
    }

    /** Un próximo paso con su fecha por venir, una tarea o una cita: hay algo que sigue. Lo vencido no cuenta. */
    private function hasNextStep(Lead $lead): bool
    {
        $today = now($this->workspace->timezone ?: 'America/Bogota')->startOfDay();
        if (trim((string) $lead->next_step) !== '' && ($lead->next_step_at === null || $lead->next_step_at->gte($today))) {
            return true;
        }

        return $this->pending->appointment($lead) !== null || ($this->pending->task($lead)?->due_at->gte($today) ?? false);
    }

    /** @return 'ready'|'read'|'blank' */
    private function cityState(Lead $lead): string
    {
        $contact = $this->contacts->get($lead->contact_id);
        $said = $lead->brief['city'] ?? null;
        $value = is_array($said) && is_string($said['value'] ?? null) ? $said['value'] : null;
        $read = $value !== null && ($said['by'] ?? null) !== 'user';
        $city = $contact?->getAttribute('city');
        if (is_string($city) && trim($city) !== '') {
            // La puso la IA con lo que dijo el cliente (`UpdateLeadBrief`): falta que alguien la confirme.
            return $read && ($said['contact'] ?? false) === true && LeadBrief::normalize($city) === LeadBrief::normalize($value) ? self::READ : self::READY;
        }

        return $value === null ? self::BLANK : ($read ? self::READ : self::READY);
    }

    /** @return 'ready'|'read'|'blank' */
    private static function briefState(Lead $lead, string $key): string
    {
        return LeadBrief::value($lead->brief, $key) === null ? self::BLANK : (($lead->brief[$key]['by'] ?? null) === 'user' ? self::READY : self::READ);
    }

    /** El servicio es lo que la IA leyó que necesita (`UpdateLeadBrief`), y nadie lo ha confirmado. */
    public static function readFromNeed(Lead $lead): bool
    {
        $need = LeadBrief::value($lead->brief, 'need');

        return $need !== null && ($lead->brief['need']['by'] ?? null) !== 'user' && LeadBrief::normalize((string) $lead->service) === LeadBrief::normalize($need);
    }

    public function contact(Lead $lead): ?Contact
    {
        return $this->contacts->get($lead->contact_id);
    }

    public function customField(string $key): ?ContactField
    {
        $this->custom ??= ContactField::query()->orderBy('position')->get()->keyBy('key')->all();

        return $this->custom[$key] ?? null;
    }
}
