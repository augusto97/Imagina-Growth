<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Facts;

use App\Domain\Campaigns\Audience\AudienceQuery;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Segments\Models\Segment;
use App\Domain\Templates\Models\Template;
use App\Support\Ids\PrefixedId;

/**
 * **La** huella de una campaña (0.94.0, docs/diseno/para-la-agencia.md §3): lo que alguien aprueba al aprobarla. Va por partes para poder decir
 * cuál cambió: el mensaje, el asunto, las versiones, por dónde sale, a quién, cuándo y el cupón. Lo que la persona no ve (el nombre interno,
 * quién la hizo, en qué número de plantilla quedó en Meta) no entra, así que no tumba nada.
 *
 * Cuántas personas son no va aquí: un grupo cambia solo cada día y eso lo mira `ApprovalGate` al salir.
 */
final class CampaignFacts
{
    public const MESSAGE = 'message';

    public const SUBJECT = 'subject';

    public const VERSIONS = 'versions';

    public const SENDER = 'sender';

    public const AUDIENCE = 'audience';

    public const WHEN = 'when';

    public const COUPON = 'coupon';

    /** La versión sin cupón (0.93.0, el cupón solo para quien lo necesita): se ve y se aprueba como las demás. */
    public const PLAIN = 'plain';

    /** Hasta dónde se siguen los grupos que nombran a otros grupos. */
    private const MAX_SEGMENTS = 200;

    /**
     * @param  array<string, string>  $parts  la huella de cada parte
     * @param  array<string, array<string, mixed>|null>  $messages  el mensaje de cada versión (`MessageFacts`)
     * @param  array{name: string, address: string|null}|null  $sender  null si hoy no hay nada conectado
     */
    private function __construct(public readonly array $parts, public readonly array $messages, public readonly ?array $sender) {}

    public static function of(Campaign $campaign): self
    {
        $variants = $campaign->variantList();
        $shown = self::versions($campaign);
        $templates = Template::query()->whereIn('id', array_values(array_filter(array_column($shown, 'template_id'))))->get()->keyBy('id');
        $messages = [];
        foreach ($shown as $variant) {
            $messages[$variant['key']] = MessageFacts::of($campaign, $templates->get((string) $variant['template_id']));
        }
        $account = self::account($campaign);
        $values = [
            self::MESSAGE => array_map(fn (?array $m): ?array => $m === null ? null : array_diff_key($m, ['subject' => true]), $messages),
            self::SUBJECT => array_map(fn (?array $m): ?string => $m['subject'] ?? null, $messages),
            self::VERSIONS => ['weights' => array_column($variants, 'weight', 'key'), 'test' => count($variants) > 1 ? $campaign->ab_config : null],
            self::SENDER => $account === null ? null : ['channel' => $campaign->channel, 'fixed' => $campaign->channel_account_id !== null] + self::address($account),
            self::AUDIENCE => self::audience($campaign),
            self::WHEN => ['mode' => $campaign->send_mode, 'at' => $campaign->send_mode === 'now' ? null : $campaign->send_at?->copy()->utc()->format('Y-m-d H:i:s'),
                'until' => $campaign->send_until?->copy()->utc()->format('Y-m-d H:i:s'), 'daily_cap' => $campaign->daily_cap, 'pace' => self::pace($campaign)],
            self::COUPON => self::coupon($campaign),
        ];

        return new self(array_map(fn (mixed $value): string => hash('sha256', self::canonical($value)), $values), $messages, $account === null ? null : ['name' => (string) $account->display_name] + self::address($account));
    }

    /**
     * Los mensajes que alguien puede recibir: las versiones de la campaña y, si el cupón es solo para quien lo necesita, el de los demás.
     *
     * @return list<array{key: string, template_id: string|null, weight: int}>
     */
    public static function versions(Campaign $campaign): array
    {
        $need = self::need($campaign);
        $template = $need['template_id'] ?? null;

        return $need === null ? $campaign->variantList() : [...$campaign->variantList(), ['key' => self::PLAIN, 'template_id' => is_string($template) && $template !== '' ? $template : null, 'weight' => 0]];
    }

    /**
     * El cupón con su regla de a quién se le da; null sin cupón.
     *
     * @return array<string, mixed>|null
     */
    public static function coupon(Campaign $campaign): ?array
    {
        $need = self::need($campaign);

        return ! $campaign->coupon ? null : $campaign->coupon + ($need === null ? [] : ['need' => array_intersect_key($need, ['share' => true, 'min_orders' => true, 'days' => true])]);
    }

    /**
     * El ritmo por tandas que ve quien aprueba: cuántas personas, cada cuánto y en qué horario. Con cuántos chats esperando se detiene lo
     * decide el equipo cada día y no cambia lo que se aprobó.
     *
     * @return array<string, mixed>|null
     */
    public static function pace(Campaign $campaign): ?array
    {
        $pace = self::raw($campaign, 'pace');

        return isset($pace['size'], $pace['every']) ? ['size' => (int) $pace['size'], 'every' => (int) $pace['every'], 'hours' => $pace['hours'] ?? 'legal'] : null;
    }

    public function fingerprint(): string
    {
        return hash('sha256', self::canonical($this->parts));
    }

    /**
     * Lo que ya no es igual a lo que se vio. Si hoy no hay por dónde enviar, eso no cuenta como un cambio: la campaña no sale y se dice aparte.
     * Tampoco una parte que la copia no trae porque la agregó una versión nueva de la app: actualizar no tumba lo que ya se aprobó.
     *
     * @param  array<string, string>  $seen  las partes de la copia guardada
     * @return list<string>
     */
    public function changedFrom(array $seen): array
    {
        return array_values(array_filter(array_keys($this->parts), fn (string $part): bool => ($seen === [] || isset($seen[$part])) && ($seen[$part] ?? null) !== $this->parts[$part]
            && ! ($part === self::SENDER && $this->sender === null)));
    }

    /**
     * A quién va, por las condiciones de sus grupos y no por sus nombres: cambiarle el nombre a un grupo no cambia a nadie. Sigue también los
     * grupos que un grupo nombra.
     *
     * @return array<string, mixed>
     */
    private static function audience(Campaign $campaign): array
    {
        $audience = AudienceQuery::normalize($campaign->audience ?? []);
        if ($audience['all_contacts']) {
            $audience['segments_include'] = [];
        }
        sort($audience['segments_include']);
        sort($audience['segments_exclude']);
        $definitions = [];
        $pending = AudienceQuery::segmentIds($campaign->audience ?? []);
        while ($pending !== [] && count($definitions) < self::MAX_SEGMENTS) {
            $rows = Segment::query()->whereIn('id', $pending)->get(['id', 'kind', 'definition'])->keyBy('id');
            $next = [];
            foreach ($pending as $id) {
                $row = $rows->get($id);
                $definition = $row->definition ?? [];
                $definitions[$id] = $row === null ? null : ['kind' => $row->kind, 'definition' => $definition];
                array_walk_recursive($definition, function (mixed $value, int|string $key) use (&$next): void {
                    $named = $key === 'segment_id' ? PrefixedId::decode(Segment::ID_PREFIX, (string) $value) : null;
                    if ($named !== null) {
                        $next[$named] = true;
                    }
                });
            }
            $pending = array_values(array_diff(array_map(strval(...), array_keys($next)), array_map(strval(...), array_keys($definitions))));
        }

        return $audience + ['groups' => $definitions, 'control' => (int) $campaign->holdout_pct];
    }

    /** Por dónde sale: el número elegido o el de siempre del canal. */
    private static function account(Campaign $campaign): ?ChannelAccount
    {
        return $campaign->channel_account_id !== null ? ChannelAccount::query()->find($campaign->channel_account_id) : ChannelAccount::defaultFor(Channel::from($campaign->channel));
    }

    /** @return array{address: string|null, from?: string} */
    private static function address(ChannelAccount $account): array
    {
        return $account->channel === Channel::Email
            ? ['address' => $account->credential('from_email') ?? $account->identity, 'from' => (string) ($account->credential('from_name') ?? $account->display_name)]
            : ['address' => $account->identity !== null && preg_match('/^\+?[\d\s()-]+$/', $account->identity) === 1 ? '+'.preg_replace('/\D+/', '', $account->identity) : $account->identity];
    }

    /** @return array<mixed>|null a quién se le da el cupón, si no es a todas las personas */
    private static function need(Campaign $campaign): ?array
    {
        return $campaign->coupon ? self::raw($campaign, 'coupon_need') : null;
    }

    /**
     * Una columna que trae la 0.93.0, si esta base ya la tiene.
     *
     * @return array<mixed>|null
     */
    private static function raw(Campaign $campaign, string $column): ?array
    {
        $value = $campaign->getAttributes()[$column] ?? null;
        $value = is_string($value) ? json_decode($value, true) : $value;

        return is_array($value) && $value !== [] ? $value : null;
    }

    /** Lo mismo escrito siempre igual, sin importar en qué orden lo guardó la base. */
    private static function canonical(mixed $value): string
    {
        return json_encode(self::sorted($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sorted(...), $value);
    }
}
