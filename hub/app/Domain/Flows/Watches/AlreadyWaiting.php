<?php

declare(strict_types=1);

namespace App\Domain\Flows\Watches;

use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Support\RunSubject;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\SalesQuotes\Support\QuotePath;
use App\Domain\Templates\Liquid\TemplateFilters;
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

        return ['what' => is_string($what) && $what !== '' ? $what : null, 'amount' => is_scalar($amount) ? (string) $amount : null,
            'currency' => is_scalar($amount) && is_string($currency) ? $currency : null, 'path' => self::path($subject, $props, $contact)];
    }

    /**
     * De qué habla el aviso al equipo de una que empezó porque algo no pasaba: «Pedido 1001 · $ 89.000 · desde el 16 de noviembre a las 10:00 am».
     * Sin el nombre de la persona; quien lo abre la ve. Null si empezó por otra cosa.
     */
    public static function about(Workspace $workspace, FlowRun $run): ?string
    {
        $watch = (array) (($run->context ?? [])['watch'] ?? []);
        $moment = app(WatchedMoments::class)->get((string) ($watch['moment'] ?? ''));
        if ($moment === null || ! is_string($watch['since'] ?? null)) {
            return null;
        }
        $subject = $moment->subject();
        $stages = $subject === 'lead' ? array_column($moment->choices($workspace)['stages'] ?? [], 'label', 'value') : [];
        $line = self::line($subject, (array) ($run->context['props'] ?? []), $stages, null);
        $locale = str_replace('-', '_', $workspace->locale ?: 'es_CO');
        $at = CarbonImmutable::parse($watch['since'], 'UTC')->setTimezone($workspace->timezone ?: 'America/Bogota')->settings(['locale' => $locale]);
        // Lo que tiene una fecha (la cita, el caso, el cobro) dice cuándo es; lo demás, desde cuándo espera. La hora, si dice algo.
        $when = match (true) {
            $moment->direction() !== WatchedMoment::BEFORE => __('desde el :date', ['date' => $at->isoFormat('D [de] MMMM [a las] h:mm a')]),
            $subject === 'appointment' => __('el :date', ['date' => $at->isoFormat('D [de] MMMM [a las] h:mm a')]),
            default => __('el :date', ['date' => $at->isoFormat('D [de] MMMM')]),
        };
        $amount = $line['amount'] !== null && is_numeric($line['amount']) ? TemplateFilters::money((float) $line['amount'], $line['currency'] ?? $workspace->currency, $locale) : null;

        return implode(' · ', array_filter([$line['what'], $amount, $when]));
    }

    /**
     * La pantalla donde se atiende lo que espera: el chat, la cita, el lead, el caso, la cotización o, si no tiene una propia, la persona. También es
     * a donde lleva el aviso al equipo de una automatización que empezó por eso (`NotifyTeamHandler`).
     *
     * @param  array<string, mixed>  $props
     */
    public static function path(string $subject, array $props, ?Contact $contact): ?string
    {
        return match (true) {
            $subject === 'chat' && isset($props['conversation_id']) => 'bandeja/'.$props['conversation_id'],
            $subject === 'appointment' && isset($props['appointment_id']) => 'agenda?cita='.$props['appointment_id'],
            $subject === 'lead' && isset($props['lead_id']) => 'leads?lead='.$props['lead_id'],
            $subject === 'case' && isset($props['case_id']) => 'casos?caso='.$props['case_id'],
            $subject === 'quote' && isset($props['quote_id']) => QuotePath::of((string) $props['quote_id']),
            default => $contact !== null ? 'contactos/'.$contact->publicId() : null,
        };
    }
}
