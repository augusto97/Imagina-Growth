<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * La plantilla de WhatsApp con la que sale el código (0.90.0): de autenticación, que es la única categoría con la que Meta deja
 * mandar códigos, y de un número oficial. El texto lo escribe Meta en el idioma de la plantilla; el negocio no lo cambia, así que no
 * tiene una plantilla de la app detrás. Se crea con un clic del dueño, nunca sola: cada código cuesta.
 *
 * [verificar con Meta] El formato es el de «Authentication templates» de la documentación de la API de la nube: cuerpo con la
 * recomendación de seguridad, pie con los minutos que vale y el botón «Copiar código» (`OTP`, `COPY_CODE`). Al enviarla, el código va
 * dos veces: en el cuerpo y en el botón, que se manda como botón de enlace.
 */
final class CheckTemplate
{
    public const CATEGORY = 'AUTHENTICATION';

    public const NAME = 'codigo_de_comprobacion';

    public const LANGUAGE = 'es';

    /** Con estos estados ya no se puede usar ni cambiar: hace falta otra, con otro nombre. */
    private const GONE = ['DELETED', 'PENDING_DELETION', 'DISABLED'];

    /** Meta las recibe otra vez con un cambio: vuelven a revisión con su mismo nombre. */
    private const AGAIN = ['REJECTED', 'PAUSED'];

    /**
     * Por dónde sale: un número oficial con una plantilla de autenticación aprobada (la nuestra primero).
     *
     * @return array{account: ChannelAccount, template: WaTemplate}|null
     */
    public static function ready(Workspace $workspace): ?array
    {
        foreach (self::numbers($workspace) as $account) {
            $template = self::of($account)->first(fn (WaTemplate $t): bool => $t->isApproved());
            if ($template !== null) {
                return ['account' => $account, 'template' => $template];
            }
        }

        return null;
    }

    /**
     * Los números oficiales por los que se puede mandar, el principal primero.
     *
     * @return list<ChannelAccount>
     */
    public static function numbers(Workspace $workspace): array
    {
        return array_values(array_filter((new WhatsAppSender($workspace->id))->numbers(), fn (ChannelAccount $a): bool => $a->provider === 'meta_cloud'));
    }

    /**
     * Las de autenticación de ese número: la nuestra primero y después las que ya tuviera.
     *
     * @return Collection<int, WaTemplate>
     */
    public static function of(ChannelAccount $account): Collection
    {
        return WaTemplate::query()->where('channel_account_id', $account->id)->where('category', self::CATEGORY)->whereNotIn('status', self::GONE)
            ->orderByDesc('synced_at')->get()->sortByDesc(fn (WaTemplate $t): int => str_starts_with($t->name, self::NAME) ? 1 : 0)->values()->toBase();
    }

    /**
     * Cómo va en ese número: `ready` (aprobada), `pending`, `rejected`, `paused` o `missing` (no hay, o la que había ya no sirve).
     *
     * @return array{state: string, template: WaTemplate|null}
     */
    public static function state(ChannelAccount $account): array
    {
        $all = self::of($account);
        $template = $all->first(fn (WaTemplate $t): bool => $t->isApproved()) ?? $all->first();

        return ['template' => $template, 'state' => match ($template !== null ? strtoupper($template->status) : null) {
            null => 'missing',
            'APPROVED' => 'ready',
            'REJECTED' => 'rejected',
            'PAUSED' => 'paused',
            default => 'pending',
        }];
    }

    /**
     * La crea en Meta y la deja en revisión. Si ya está allá, no la repite: la que Meta rechazó o pausó se manda otra vez, y si la de antes
     * ya no sirve (deshabilitada o borrada, con el nombre ocupado), sale con otro nombre.
     *
     * @throws RuntimeException con el motivo de Meta
     */
    public static function create(ChannelAccount $account, MetaCloudDriver $meta): WaTemplate
    {
        $components = [
            ['type' => 'BODY', 'add_security_recommendation' => true],
            ['type' => 'FOOTER', 'code_expiration_minutes' => CheckRules::get('minutes', 10)],
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE', 'text' => __('Copiar código')]]],
        ];
        $mine = WaTemplate::query()->where('channel_account_id', $account->id)->where('language', self::LANGUAGE)->where('name', 'like', self::NAME.'%')->orderByDesc('id')->get();
        $alive = $mine->first(fn (WaTemplate $t): bool => ! in_array(strtoupper($t->status), self::GONE, true));
        if ($alive !== null) {
            if (in_array(strtoupper($alive->status), self::AGAIN, true)) {
                $meta->editTemplate($account, $alive, $components);
                $alive->fill(['components' => self::readable($components), 'status' => 'PENDING', 'rejected_reason' => null, 'synced_at' => now()])->save();
            }

            return $alive;
        }
        for ($i = 1, $name = self::NAME; $mine->contains('name', $name); $i++) {
            $name = self::NAME.'_'.($i + 1);
        }
        $template = new WaTemplate(['channel_account_id' => $account->id, 'name' => $name, 'language' => self::LANGUAGE, 'category' => self::CATEGORY, 'components' => $components]);
        [$metaId, $status] = $meta->submitTemplate($account, $template);
        $template->fill(['workspace_id' => $account->workspace_id, 'components' => self::readable($components), 'meta_template_id' => $metaId, 'status' => $status, 'synced_at' => now()])->save();

        return $template;
    }

    /**
     * Con el texto que Meta le pone, para que se lea en la lista de plantillas: cada noche llega el de verdad (`syncTemplates`).
     *
     * @param  list<array<string, mixed>>  $components
     * @return list<array<string, mixed>>
     */
    private static function readable(array $components): array
    {
        return array_map(fn (array $c): array => match ($c['type']) {
            'BODY' => $c + ['text' => __('{{1}} es tu código de verificación. Por tu seguridad, no lo compartas.')],
            'FOOTER' => $c + ['text' => __('Este código vence en :minutes minutos.', ['minutes' => CheckRules::get('minutes', 10)])],
            default => $c,
        }, $components);
    }

    /**
     * Los componentes para enviarla con ese código.
     *
     * @return list<array{type: string, sub_type?: string, index?: string, parameters: list<array{type: string, text: string}>}>
     */
    public static function components(WaTemplate $template, string $code): array
    {
        $value = [['type' => 'text', 'text' => $code]];
        $buttons = collect($template->components)->first(fn (mixed $c): bool => is_array($c) && strtoupper((string) ($c['type'] ?? '')) === 'BUTTONS');

        return [
            ['type' => 'body', 'parameters' => $value],
            ...(($buttons['buttons'] ?? []) !== [] ? [['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => $value]] : []),
        ];
    }
}
