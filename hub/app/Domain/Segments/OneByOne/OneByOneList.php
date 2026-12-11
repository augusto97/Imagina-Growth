<?php

declare(strict_types=1);

namespace App\Domain\Segments\OneByOne;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Queries\LastInbound;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * La lista de «Escribirles uno por uno» (0.27.0, K4), por páginas de `PER_PAGE`: cada persona con lo último que
 * escribió (`LastInbound`, recortado, en una consulta), por dónde saldría el mensaje y si se le puede escribir ahora
 * (`OneByOneReach::check`, sin reservar) y si ya le escribiste desde esta lista (`sent`). El mensaje sugerido no va
 * aquí: lo pide la pantalla solo para la persona que abre (`POST one-by-one/suggest`). Corre con el espacio de trabajo
 * activo.
 */
final class OneByOneList
{
    public const PER_PAGE = 25;

    /** Cuánto se recuerda que ya le escribiste a alguien desde una lista. */
    public const SENT_DAYS = 7;

    public function __construct(private readonly OneByOneReach $reach) {}

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int, pages: int}
     */
    public function handle(Workspace $workspace, OneByOneSource $source, int $page = 1, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $page = max(1, $page);
        $total = $source->contacts($now)->reorder()->count();
        /** @var list<Contact> $contacts */
        $contacts = $source->contacts($now)->forPage($page, self::PER_PAGE)->get()->all();
        $ids = array_map(fn (Contact $c) => $c->id, $contacts);
        $lastIn = LastInbound::forContacts($ids);
        $sentKeys = array_map(fn (string $id) => self::sentKey($workspace->id, $source->key, $id), $ids);
        $sent = $sentKeys === [] ? [] : Cache::many($sentKeys);

        $items = [];
        foreach ($contacts as $contact) {
            $reach = $this->reach->check($workspace, $contact, $now);
            $mark = $sent[self::sentKey($workspace->id, $source->key, $contact->id)] ?? null;
            $name = $contact->displayName();
            $items[] = [
                'contact' => ['id' => $contact->publicId(), 'name' => $name !== '' ? $name : null],
                'last_message' => $lastIn[$contact->id] ?? null,
                'reach' => ['mode' => $reach['mode'], 'channel' => $reach['channel'], 'reason' => $reach['reason']],
                'policy' => $reach['policy'],
                'facts' => self::facts($contact),
                'sent' => is_array($mark) ? ['at' => $mark['at'] ?? null, 'channel' => $mark['channel'] ?? null] : null,
            ];
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => self::PER_PAGE, 'pages' => max(1, (int) ceil($total / self::PER_PAGE))];
    }

    /**
     * Lo que ayuda a escribirle, sin datos personales: compras y lo que se predijo de la persona.
     *
     * @return array{orders_count: int, last_order_at: string|null, expected_next_order_at: string|null, churn_band: string|null, rfm_segment: string|null}
     */
    public static function facts(Contact $contact): array
    {
        $date = fn (string $key): ?string => ($v = $contact->getAttribute($key)) instanceof \DateTimeInterface ? CarbonImmutable::instance($v)->toIso8601String() : null;

        return [
            'orders_count' => (int) $contact->getAttribute('orders_count'),
            'last_order_at' => $date('last_order_at'),
            'expected_next_order_at' => $date('expected_next_order_at'),
            'churn_band' => is_string($contact->getAttribute('churn_band')) ? $contact->getAttribute('churn_band') : null,
            'rfm_segment' => is_string($contact->getAttribute('rfm_segment')) ? $contact->getAttribute('rfm_segment') : null,
        ];
    }

    /** La marca de «ya le escribiste desde esta lista» (la deja `SendOneByOne`). */
    public static function sentKey(string $workspaceId, string $sourceKey, string $contactId): string
    {
        return RedisKey::for($workspaceId, 'onebyone:sent:'.$sourceKey.':'.$contactId);
    }
}
