<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Ids\PrefixedId;

/**
 * Los canales que necesita una automatización y cuáles le faltan (0.78.0): para activarla, para marcar en la lista la que se
 * quedó sin canal y para decir, antes de desconectar uno, cuáles dejan de enviar.
 */
final class FlowChannels
{
    /** @param list<ChannelAccount> $accounts las cuentas con las que se cuenta */
    private function __construct(private readonly array $accounts) {}

    /** Con las cuentas conectadas del negocio que envían; `$without` hace de cuenta que esa ya no está. */
    public static function connected(?ChannelAccount $without = null): self
    {
        return new self(array_values(ChannelAccount::query()->sends()->whereIn('status', ChannelAccount::CONNECTED)->get(['id', 'channel', 'status'])
            ->filter(fn (ChannelAccount $a): bool => $a->id !== $without?->id)->all()));
    }

    public function has(string $channel): bool
    {
        foreach ($this->accounts as $account) {
            if ($account->channel->value === $channel) {
                return true;
            }
        }

        return false;
    }

    /**
     * Los que le faltan. Un reparto o un seguimiento por varios canales sigue con que quede uno; un paso con un número elegido
     * necesita ese número.
     *
     * @param  array<string, mixed>|null  $graph
     * @return list<string>
     */
    public function missing(?array $graph): array
    {
        return array_values(array_unique($this->stuck($graph)));
    }

    /**
     * Los pasos que no pueden salir por eso y el canal que les falta (0.89.0).
     *
     * @param  array<string, mixed>|null  $graph
     * @return array<string, string> paso → canal
     */
    public function stuck(?array $graph): array
    {
        $stuck = [];
        foreach ((array) ($graph['nodes'] ?? []) as $node) {
            $type = (string) ($node['type'] ?? '');
            $config = (array) ($node['config'] ?? []);
            $options = self::options($type, $config);
            if ($options === []) {
                continue;
            }
            $number = $type === NodeTypes::SEND_WHATSAPP && is_string($config['channel_account_id'] ?? null) && $config['channel_account_id'] !== '' ? $config['channel_account_id'] : null;
            if (! ($number !== null ? $this->number($number) : array_filter($options, $this->has(...)) !== [])) {
                $stuck[(string) ($node['id'] ?? '')] = $options[0];
            }
        }

        return $stuck;
    }

    /**
     * Por cuáles canales puede salir un paso; ninguno si no manda nada.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function options(string $type, array $config): array
    {
        return match (true) {
            $type === NodeTypes::SEND_WHATSAPP => ['whatsapp'],
            $type === NodeTypes::SEND_EMAIL => ['email'],
            $type === NodeTypes::SEND_SMS => ['sms'],
            $type === NodeTypes::NOTIFY_TEAM => [(string) ($config['channel'] ?? 'email')],
            in_array($type, [NodeTypes::CHANNEL_SPLIT, NodeTypes::LEAD_FOLLOWUP, NodeTypes::AI_REACTIVATE], true) => array_values(array_map(strval(...), (array) ($config['channels'] ?? []))),
            default => [],
        };
    }

    /** El nombre del canal en una frase: «Conecta WhatsApp y el correo». */
    public static function name(string $channel): string
    {
        return match ($channel) {
            'whatsapp' => 'WhatsApp', 'sms' => 'SMS', 'messenger' => 'Messenger', 'instagram' => 'Instagram', default => __('el correo'),
        };
    }

    private function number(string $id): bool
    {
        $id = PrefixedId::decode(ChannelAccount::ID_PREFIX, $id) ?? $id;
        foreach ($this->accounts as $account) {
            if ($account->id === $id && $account->channel === Channel::WhatsApp) {
                return true;
            }
        }

        return false;
    }
}
