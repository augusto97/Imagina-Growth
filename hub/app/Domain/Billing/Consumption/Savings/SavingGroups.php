<?php

declare(strict_types=1);

namespace App\Domain\Billing\Consumption\Savings;

use App\Domain\Segments\Actions\SaveSegment;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;

/**
 * A quién se deja por fuera de la próxima campaña de WhatsApp (0.94.0). Son grupos como los demás, con condiciones que se ven y se cambian en
 * Clientes, y se calculan otra vez justo antes de cada envío: quien lee, responde o compra sale solo. No le cambian el permiso a nadie ni borran
 * a nadie.
 */
final class SavingGroups
{
    public const NEVER_READ = 'never_read';

    public const EMAIL_READERS = 'email_readers';

    /** Las promociones de WhatsApp que tiene que haber dejado sin leer, y en cuántos días. */
    public const UNREAD = 3;

    public const QUIET_DAYS = 90;

    /** Cuánto después de leer un correo cuenta como recibir lo mismo por WhatsApp. */
    public const SAME_DAYS = 3;

    public function __construct(private readonly SaveSegment $save) {}

    /**
     * Las condiciones, como las guarda un grupo.
     *
     * @return array<string, mixed>
     */
    public static function definition(string $key): array
    {
        $message = fn (string $action, string $channel, string $kind, int $days, array $times): array => ['type' => 'messaging', 'action' => $action, 'channel' => $channel, 'kind' => $kind]
            + $times + ['window' => ['kind' => 'last_days', 'days' => $days]];
        $quiet = fn (string ...$actions): array => array_map(fn (string $a): array => $message($a, 'whatsapp', 'any', self::QUIET_DAYS, ['operator' => 'never']), $actions);

        if ($key === self::EMAIL_READERS) {
            return ['op' => 'and', 'conditions' => [
                ['op' => 'or', 'conditions' => [$message('opened', 'email', 'marketing', self::SAME_DAYS, ['operator' => 'ever']), $message('clicked', 'email', 'marketing', self::SAME_DAYS, ['operator' => 'ever'])]],
                ...$quiet('clicked', 'replied'),
            ]];
        }

        return ['op' => 'and', 'conditions' => [
            $message('received', 'whatsapp', 'marketing', self::QUIET_DAYS, ['operator' => 'count_gte', 'value' => self::UNREAD]),
            ...$quiet('read', 'clicked', 'replied'),
            ['type' => 'chat', 'field' => 'wrote', 'channel' => 'whatsapp', 'operator' => 'never', 'window' => ['kind' => 'last_days', 'days' => self::QUIET_DAYS]],
            // Con los vistos apagados WhatsApp no avisa que leyó: a quien compró sí le siguen llegando.
            ['op' => 'or', 'conditions' => [
                ['type' => 'purchase', 'field' => 'last_order_at', 'operator' => 'is_not_set'],
                ['type' => 'purchase', 'field' => 'last_order_at', 'operator' => 'more_than_days_ago', 'value' => self::QUIET_DAYS],
            ]],
        ]];
    }

    /** El grupo de ese consejo si ya existe, con el nombre que tenga: se reconoce por sus condiciones. */
    public static function existing(string $key, Workspace $workspace): ?Segment
    {
        $wanted = self::definition($key);

        return Segment::query()->where('workspace_id', $workspace->id)->where('kind', Segment::KIND_DYNAMIC)->where('is_system', false)->get()
            ->first(fn (Segment $s): bool => $s->definition == $wanted); // `==`: MariaDB no guarda el orden de las claves
    }

    public function ensure(string $key, Workspace $workspace, User $user): Segment
    {
        return self::existing($key, $workspace) ?? $this->save->handle(null, [
            'name' => $key === self::NEVER_READ ? __('No leen tus WhatsApp') : __('Ya leyeron tu correo y no responden por WhatsApp'),
            'description' => $key === self::NEVER_READ
                ? __('Les llegaron :n promociones o más por WhatsApp en :days días y no leyeron, no tocaron, no respondieron ni compraron. Déjalas por fuera de tus campañas de WhatsApp. Quien vuelva a leer o a escribir sale solo.', ['n' => self::UNREAD, 'days' => self::QUIET_DAYS])
                : __('Leyeron un correo tuyo en los últimos :days días y no suelen tocar ni responder tus WhatsApp. Déjalas por fuera cuando mandes lo mismo por los dos lados: primero el correo y después el WhatsApp.', ['days' => self::SAME_DAYS]),
            'definition' => self::definition($key),
        ], $user);
    }
}
