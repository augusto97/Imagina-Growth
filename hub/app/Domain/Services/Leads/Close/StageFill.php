<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactFieldValues;
use App\Domain\Segments\Support\SegmentSignals;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\LeadMoney;
use App\Domain\Services\Leads\Support\NextStep;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lo que contestó quien mueve la tarjeta (0.92.0, docs/diseno/venta-en-el-chat.md §3): los datos que confirmó o escribió (`values`; null: todavía
 * no se le ha preguntado) y si la mueve sin lo que falta (`anyway`). Cada dato se guarda donde vive: el valor, el servicio y el próximo paso
 * en el lead; lo que necesita, para cuándo, el presupuesto y la ciudad en su ficha, como puestos por esa persona; los campos propios en el
 * contacto. Devuelve también cómo estaban, para «Deshacer».
 *
 * @phpstan-import-type Ask from StageAsks
 *
 * @phpstan-type Change array{at: 'lead'|'brief'|'city'|'custom', key: string, old: mixed, new: mixed}
 */
final class StageFill
{
    private const BRIEF = ['need', 'timing', 'budget', 'city'];

    /**
     * @param  array<string, mixed>|null  $values
     * @param  list<string>|null  $without  lo que le falta, si ya se revisó con los demás (varios a la vez)
     */
    public function __construct(public readonly ?array $values = null, public readonly bool $anyway = false, public readonly ?array $without = null) {}

    /** @return array<string, list<mixed>> las reglas del envío (`fill` y `anyway`) */
    public static function rules(): array
    {
        return [
            'fill' => ['nullable', 'array'],
            'fill.value' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'fill.service' => ['nullable', 'string', 'max:160'],
            'fill.need' => ['nullable', 'string', 'max:'.LeadBrief::TEXT_FIELDS['need']],
            'fill.city' => ['nullable', 'string', 'max:'.LeadBrief::TEXT_FIELDS['city']],
            'fill.timing' => ['nullable', 'string', 'max:'.LeadBrief::TEXT_FIELDS['timing']],
            'fill.budget' => ['nullable', 'string', 'max:'.LeadBrief::TEXT_FIELDS['budget']],
            'fill.next_step' => ['nullable', 'string', 'max:255'],
            'fill.next_step_at' => ['nullable', 'date'],
            'fill.custom' => ['nullable', 'array', 'max:'.StageAsks::MAX],
            // Los que confirmó tal como le salieron escritos.
            'fill.offered' => ['nullable', 'array', 'max:'.StageAsks::MAX],
            'fill.offered.*' => ['string', 'max:64'],
            'anyway' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Con `fill` vacío la persona ya vio lo que falta y no escribió nada: no es lo mismo que no mandarlo.
     *
     * @param  array<string, mixed>  $data  lo validado
     */
    public static function from(Request $request, array $data): self
    {
        return new self(is_array($request->input('fill')) ? (array) ($data['fill'] ?? []) : null, (bool) ($data['anyway'] ?? false));
    }

    /**
     * Guarda lo que vino de los datos que pide la etapa. El lead queda sin guardar (lo guarda quien lo mueve); el contacto, guardado.
     *
     * @param  list<Ask>  $asks
     * @return array{filled: list<string>, undo: list<Change>}
     */
    public function apply(Workspace $workspace, Lead $lead, array $asks, AskedData $data, string $actor): array
    {
        $values = $this->values ?? [];
        $filled = [];
        $undo = [];
        $custom = [];
        $city = null;
        $aiCity = ($lead->brief['city']['contact'] ?? false) === true; // la ciudad del contacto la puso la IA
        foreach ($asks as $ask) {
            $field = $ask['field'];
            $key = StageAsks::customKey($field);
            $state = $data->state($lead, $field);
            // Confirmar lo propuesto no pisa lo que otra persona escribió mientras la hoja estaba abierta.
            if ($state === AskedData::GONE || ($state === AskedData::READY && in_array($field, (array) ($values['offered'] ?? []), true))) {
                continue;
            }
            if ($key !== null) {
                if (array_key_exists($key, (array) ($values['custom'] ?? []))) {
                    $custom[$key] = $values['custom'][$key];
                }

                continue;
            }
            if (! array_key_exists($field, $values)) {
                continue;
            }
            $new = is_scalar($values[$field]) ? trim((string) $values[$field]) : '';
            // En blanco es «no lo sé»: solo borra lo que había leído la IA.
            if ($new === '' && $state !== AskedData::READ) {
                continue;
            }
            $changes = match (true) {
                $field === 'value' => $this->value($workspace, $lead, $new),
                $field === 'next_step' => $this->nextStep($workspace, $lead, $new, $values['next_step_at'] ?? null),
                $field === 'service' => $this->service($lead, $new, $actor),
                in_array($field, self::BRIEF, true) => $this->brief($lead, $field, $new, $actor),
                default => [],
            };
            array_push($undo, ...$changes);
            $city = $field === 'city' && $changes !== [] ? $new : $city;
            if ($new !== '' && $changes !== []) {
                $filled[] = StageAsks::label($field);
            }
        }
        [$names, $changes] = $this->contact($workspace, $lead, $custom, $city, $aiCity, $data);

        return ['filled' => array_merge($filled, $names), 'undo' => array_merge($undo, $changes)];
    }

    /** @return list<Change> */
    private function value(Workspace $workspace, Lead $lead, string $new): array
    {
        $value = number_format((float) $new, 2, '.', '');
        $paid = LeadMoney::paidOver($lead, $value);
        if ($paid !== null) {
            throw ValidationException::withMessages(['fill.value' => __('Ya pagó :amount: el valor no puede ser menor.', ['amount' => OrderActions::money($paid, $workspace->currency)])]);
        }
        $old = $lead->value_ws;
        $lead->value_ws = $value;

        return $old === $value ? [] : [['at' => 'lead', 'key' => 'value_ws', 'old' => $old, 'new' => $value]];
    }

    /** @return list<Change> */
    private function nextStep(Workspace $workspace, Lead $lead, string $new, mixed $at): array
    {
        if ($new === '') {
            return [];
        }
        $old = ['next_step' => $lead->next_step, 'next_step_at' => $lead->getRawOriginal('next_step_at')];
        $lead->next_step = mb_substr($new, 0, 255);
        $lead->next_step_at = is_string($at) && $at !== '' ? NextStep::at($workspace, $at) : null;

        return [['at' => 'lead', 'key' => 'next_step', 'old' => $old, 'new' => $lead->next_step]];
    }

    /** @return list<Change> */
    private function service(Lead $lead, string $new, string $actor): array
    {
        $old = $lead->service;
        // Si el servicio era lo que la IA leyó que necesita, confirmarlo confirma las dos cosas.
        $changes = $new !== '' && LeadBrief::normalize($new) === LeadBrief::normalize((string) LeadBrief::value($lead->brief, 'need')) ? $this->brief($lead, 'need', (string) LeadBrief::value($lead->brief, 'need'), $actor) : [];
        $lead->service = $new !== '' ? mb_substr($new, 0, 160) : null;

        return $old === $lead->service ? $changes : [...$changes, ['at' => 'lead', 'key' => 'service', 'old' => $old, 'new' => $lead->service]];
    }

    /** @return list<Change> */
    private function brief(Lead $lead, string $key, string $new, string $actor): array
    {
        $old = is_array($lead->brief[$key] ?? null) ? $lead->brief[$key] : null;
        [$brief, $changed] = LeadBrief::edit($lead->brief, [$key => $new !== '' ? $new : null], now()->toIso8601String(), $actor);
        if ($changed === []) {
            return [];
        }
        // Confirmar lo que leyó la IA no pierde la frase de donde salió.
        if ($old !== null && is_string($old['quote'] ?? null) && LeadBrief::normalize((string) ($old['value'] ?? '')) === LeadBrief::normalize($new)) {
            $brief[$key] += array_intersect_key($old, ['quote' => true, 'message_id' => true]);
        }
        $lead->brief = $brief;
        $lead->brief_updated_at = now();

        return [['at' => 'brief', 'key' => $key, 'old' => $old, 'new' => $brief[$key]['value']]];
    }

    /**
     * La ciudad y los campos propios, en el contacto. La ciudad que ya tenía no se cambia, salvo la que puso la IA.
     *
     * @param  array<string, mixed>  $custom
     * @return array{0: list<string>, 1: list<Change>}
     */
    private function contact(Workspace $workspace, Lead $lead, array $custom, ?string $city, bool $aiCity, AskedData $data): array
    {
        if ($custom === [] && $city === null) {
            return [[], []];
        }
        $contact = Contact::query()->whereKey($lead->contact_id)->lockForUpdate()->first();
        if ($contact === null) {
            return [[], []];
        }
        $names = [];
        $changes = [];
        $errors = [];
        $now = $contact->getAttribute('city');
        $city = $city === '' ? null : ($city ?? $now);
        if ($now !== $city && ($aiCity || ! is_string($now) || trim($now) === '')) {
            $contact->setAttribute('city', $city);
            $changes[] = ['at' => 'city', 'key' => 'city', 'old' => $now, 'new' => $city];
        }
        $attributes = (array) ($contact->getAttribute('custom_attributes') ?? []);
        $before = $attributes;
        foreach ($custom as $key => $raw) {
            $field = $data->customField($key);
            if ($field === null) {
                continue;
            }
            $check = ContactFieldValues::normalize($field, $raw);
            if (! $check['ok']) {
                $errors['fill.custom.'.$key] = $field->label.': '.$check['error'];

                continue;
            }
            if ($check['value'] === null || ($attributes[$key] ?? null) === $check['value']) {
                continue;
            }
            $changes[] = ['at' => 'custom', 'key' => $key, 'old' => $attributes[$key] ?? null, 'new' => $check['value']];
            $attributes[$key] = $check['value'];
            $names[] = $field->label;
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        LeadProposals::forget($lead, array_keys($custom));
        if ($attributes !== $before) {
            $contact->setAttribute('custom_attributes', $attributes);
        }
        if ($contact->isDirty()) {
            $contact->save();
            // Quien ya leyó el contacto en esta petición ve lo nuevo.
            $data->contact($lead)?->setRawAttributes($contact->getAttributes(), true);
            DB::afterCommit(fn () => SegmentSignals::profileChanged($workspace->id, $contact->id));
        }

        return [$names, $changes];
    }

    /**
     * Deja los datos como estaban, menos lo que alguien cambió después.
     *
     * @param  string  $sealed  los cambios cifrados que guardó la historia (`before.fill`)
     */
    public static function revert(Workspace $workspace, Lead $lead, string $sealed): void
    {
        /** @var list<Change> $changes */
        $changes = rescue(fn () => (array) decrypt($sealed), [], false);
        $contact = null;
        foreach ($changes as $c) {
            if ($c['at'] === 'lead' && $c['key'] === 'next_step') {
                if ($lead->next_step === $c['new']) {
                    $lead->setRawAttributes(array_merge($lead->getAttributes(), array_intersect_key((array) $c['old'], ['next_step' => true, 'next_step_at' => true])));
                }
            } elseif ($c['at'] === 'lead' && $c['key'] === 'service') {
                $lead->service = $lead->service === $c['new'] ? $c['old'] : $lead->service;
            } elseif ($c['at'] === 'brief') {
                $brief = (array) ($lead->brief ?? []);
                if (($brief[$c['key']]['value'] ?? null) === $c['new'] && ($brief[$c['key']]['by'] ?? null) === 'user') {
                    unset($brief[$c['key']]);
                    $lead->brief = is_array($c['old']) ? [...$brief, $c['key'] => $c['old']] : $brief;
                }
            } elseif (in_array($c['at'], ['city', 'custom'], true)) {
                $contact ??= Contact::query()->whereKey($lead->contact_id)->lockForUpdate()->first();
                if ($contact === null) {
                    continue;
                }
                if ($c['at'] === 'city') {
                    $contact->setAttribute('city', $contact->getAttribute('city') === $c['new'] ? $c['old'] : $contact->getAttribute('city'));

                    continue;
                }
                $attributes = (array) ($contact->getAttribute('custom_attributes') ?? []);
                if (($attributes[$c['key']] ?? null) === $c['new']) {
                    unset($attributes[$c['key']]);
                    $contact->setAttribute('custom_attributes', $c['old'] !== null ? [...$attributes, $c['key'] => $c['old']] : $attributes);
                }
            }
        }
        if ($contact !== null && $contact->isDirty()) {
            $contact->save();
            $id = $contact->id;
            DB::afterCommit(fn () => SegmentSignals::profileChanged($workspace->id, $id));
        }
    }
}
