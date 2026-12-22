<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Collection;

/**
 * Encuentra un mensaje guardado por el ID que dice el proveedor: el que alguien citó, al que reaccionó o el que editó
 * (0.79.0). Primero por el ID completo y, si no está, por el número interno de WhatsApp (`WaMessageId`) entre los últimos
 * mensajes de esa persona en la misma cuenta. Corre con el espacio de trabajo activo.
 */
final class ProviderMessages
{
    /** Cuántos mensajes de la persona se miran por su número interno. */
    private const RECENT = 1500;

    /** @param list<string> $columns */
    public static function find(string $accountId, ?string $id, ?string $contactId, array $columns = ['*']): ?Message
    {
        return $id === null || $id === '' ? null : self::many($accountId, [$id], $contactId, $columns)->get($id);
    }

    /**
     * @param  list<string>  $ids
     * @param  string|null  $contactId  de quién es el chat; sin él solo se busca por el ID completo
     * @param  list<string>  $columns
     * @return Collection<string, Message> por el ID que se buscó
     */
    public static function many(string $accountId, array $ids, ?string $contactId, array $columns = ['*']): Collection
    {
        $ids = array_values(array_unique(array_filter($ids, fn (string $id): bool => $id !== '')));
        if ($ids === []) {
            return new Collection;
        }
        if ($columns !== ['*']) {
            $columns = array_values(array_unique([...$columns, 'id', 'provider_message_id']));
        }
        /** @var Collection<string, Message> $found */
        $found = Message::query()->where('channel_account_id', $accountId)->whereIn('provider_message_id', $ids)
            ->when($contactId !== null, fn ($q) => $q->where('contact_id', $contactId))
            ->get($columns)->keyBy('provider_message_id')->toBase();
        $cores = [];
        foreach ($ids as $id) {
            if (! $found->has($id) && ($core = WaMessageId::core($id)) !== null) {
                $cores[$core][] = $id;
            }
        }
        if ($cores === [] || $contactId === null) {
            return $found;
        }
        $matches = [];
        $recent = Message::query()->where('channel_account_id', $accountId)->where('contact_id', $contactId)
            ->whereNotNull('provider_message_id')->orderByDesc('id')->limit(self::RECENT)->toBase()->pluck('provider_message_id', 'id');
        foreach ($recent as $key => $provider) {
            $core = WaMessageId::core((string) $provider);
            if ($core !== null && isset($cores[$core])) {
                $matches[(string) $key] = $core;
            }
        }
        if ($matches === []) {
            return $found;
        }
        foreach (Message::query()->whereIn('id', array_keys($matches))->get($columns) as $message) {
            foreach ($cores[$matches[$message->id]] as $id) {
                $found->put($id, $message);
            }
        }

        return $found;
    }
}
