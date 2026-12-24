<?php

declare(strict_types=1);

namespace App\Domain\Flows\Watches;

use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Support\RunSubject;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Lo que ya está así antes de prender una automatización «Cuando algo no pasa» (0.93.0), uno por uno: «43 ya están así» no deja decidir si no se
 * ven. Son los mismos que cuenta `WatchList::already` y los mismos que entrarían, en el mismo orden. Cada fila dice quién, desde cuándo y qué
 * es, y lleva a donde se atiende. Los nombres, solo los que quien pregunta ya puede ver.
 */
final class AlreadyWaiting
{
    public const PER_PAGE = 25;

    public function __construct(private readonly WatchedMoments $moments, private readonly WatchList $list) {}

    /**
     * @param  array<string, mixed>  $trigger  el que se va a encender o a publicar
     * @return array{data: list<array{id: string, contact: array{id: string, name: string}|null, since: string, what: string|null, amount: string|null, currency: string|null, path: string|null}>, meta: array{total: int, page: int, last_page: int, moment: string|null, direction: string|null}}
     */
    public function handle(Workspace $workspace, string $flowId, array $trigger, int $page): array
    {
        $rule = WatchRule::of($trigger);
        $moment = $rule !== null ? $this->moments->get($rule->moment) : null;
        $query = $rule !== null && $moment !== null ? $this->list->due($workspace, $flowId, $rule, null, CarbonImmutable::now()) : null;
        if ($moment === null || $query === null) {
            return ['data' => [], 'meta' => ['total' => 0, 'page' => 1, 'last_page' => 1, 'moment' => $rule?->moment, 'direction' => null]];
        }
        $total = (clone $query)->reorder()->count();
        $last = max(1, (int) ceil($total / self::PER_PAGE));
        $page = max(1, min($page, $last));
        $rows = $query->forPage($page, self::PER_PAGE)->get();
        $props = $moment->props($workspace, array_values($rows->map(fn ($r): string => (string) $r->thing_id)->all()));
        $visible = Contact::query()->whereKey($rows->pluck('contact_id')->filter()->unique()->all());
        ContactAccess::scope($visible);
        $contacts = $visible->get()->keyBy('id');
        $stages = $moment->subject() === 'lead' ? array_column($moment->choices($workspace)['stages'] ?? [], 'label', 'value') : [];
        $data = [];
        foreach ($rows as $row) {
            $contact = $contacts->get((string) $row->contact_id);
            $about = $props[(string) $row->thing_id] ?? null;
            if ($about === null) {
                continue; // la borraron entre una consulta y la otra
            }
            $data[] = ['id' => (string) RunSubject::ofContext(['watch' => ['subject' => $moment->subject()], 'props' => $about])?->id, 'contact' => $contact === null ? null : ['id' => $contact->publicId(), 'name' => $contact->displayName()],
                'since' => CarbonImmutable::parse((string) $row->since, 'UTC')->toIso8601ZuluString()]
                + self::line($moment->subject(), $about, $stages, $contact);
        }

        return ['data' => $data, 'meta' => ['total' => $total, 'page' => $page, 'last_page' => $last, 'moment' => $moment->key(), 'direction' => $moment->direction()]];
    }

    /**
     * Qué es lo que espera, con lo mismo que llevaría su recorrido, y a dónde se va a atenderlo.
     *
     * @param  array<string, mixed>  $props
     * @param  array<string, string>  $stages
     * @return array{what: string|null, amount: string|null, currency: string|null, path: string|null}
     */
    private static function line(string $subject, array $props, array $stages, ?Contact $contact): array
    {
        $order = (array) ($props['order'] ?? []);
        $what = match ($subject) {
            'chat' => mb_ucfirst(Channel::tryFrom((string) ($props['channel'] ?? ''))?->label() ?? ''),
            'appointment' => $props['service_name'] ?? null,
            'lead' => $stages[($props['pipeline_id'] ?? '').':'.($props['stage'] ?? '')] ?? null,
            'quote' => $props['service'] ?? null,
            'case' => isset($props['number']) ? __('Caso :number', ['number' => $props['number']]) : null,
            'order' => isset($order['number']) ? __('Pedido :number', ['number' => $order['number']]) : null,
            default => null,
        };
        $amount = match ($subject) {
            'payment_link' => $props['amount'] ?? null, 'quote' => $props['value'] ?? null, 'order' => $order['totals']['total'] ?? null, 'subscription' => $props['total'] ?? null, default => null,
        };
        $currency = $subject === 'order' ? $order['currency'] ?? null : $props['currency'] ?? null;
        $path = match ($subject) {
            'chat' => isset($props['conversation_id']) ? 'bandeja/'.$props['conversation_id'] : null,
            'appointment' => isset($props['appointment_id']) ? 'agenda?cita='.$props['appointment_id'] : null,
            'lead' => isset($props['lead_id']) ? 'leads?lead='.$props['lead_id'] : null,
            default => $contact !== null ? 'contactos/'.$contact->publicId() : null,
        };

        return ['what' => is_string($what) && $what !== '' ? $what : null, 'amount' => is_scalar($amount) ? (string) $amount : null,
            'currency' => is_scalar($amount) && is_string($currency) ? $currency : null, 'path' => $path];
    }
}
