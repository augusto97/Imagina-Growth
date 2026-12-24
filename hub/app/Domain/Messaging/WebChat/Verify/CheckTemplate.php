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
        return WaTemplate::query()->where('channel_account_id', $account->id)->where('category', self::CATEGORY)->whereNotIn('status', ['DELETED'])
            ->orderByDesc('synced_at')->get()->sortByDesc(fn (WaTemplate $t): int => $t->name === self::NAME ? 1 : 0)->values()->toBase();
    }

    /**
     * La crea en Meta y la deja en revisión.
     *
     * @throws RuntimeException con el motivo de Meta
     */
    public static function create(ChannelAccount $account, MetaCloudDriver $meta): WaTemplate
    {
        $template = WaTemplate::query()->where('channel_account_id', $account->id)->where('name', self::NAME)->where('language', self::LANGUAGE)->first()
            ?? new WaTemplate(['channel_account_id' => $account->id, 'name' => self::NAME, 'language' => self::LANGUAGE]);
        $template->fill(['category' => self::CATEGORY, 'components' => [
            ['type' => 'BODY', 'add_security_recommendation' => true],
            ['type' => 'FOOTER', 'code_expiration_minutes' => CheckRules::get('minutes', 10)],
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE', 'text' => __('Copiar código')]]],
        ]]);
        [$metaId, $status] = $meta->submitTemplate($account, $template);
        $template->fill(['workspace_id' => $account->workspace_id, 'meta_template_id' => $metaId, 'status' => $status, 'rejected_reason' => null, 'synced_at' => now()])->save();

        return $template;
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
