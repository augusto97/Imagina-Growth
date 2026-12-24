<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Support;

use App\Domain\Campaigns\Http\CampaignPresenter;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\WithoutCoupon\CouponNeed;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\TemplateChecks;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * El mensaje de cada campaña es suyo (0.62.0, modulos.md M10): **la** regla de cómo nace, se une a una variante, se copia
 * y se borra. Un mensaje propio es una fila de `templates` con `campaign_id` (el resto del envío —render, A/B, cupón,
 * reportes— no cambia); nunca sale en Plantillas ni en los selectores (`Template::inLibrary`).
 *
 * - `blank`, `copy` y `design` crean el mensaje (nombre = el de la campaña, «· B» en las demás variantes; sin
 *   `library_key`). Una copia de WhatsApp conserva su aprobada de Meta (`wa_template_id` y `variables`) y el pie y los
 *   botones en `wa_compose`; cambiar el texto y enviarlo a Meta crea otra (`SubmitWhatsAppTemplate`, compartida).
 * - `attach` lo pone en la variante (A sin prueba → `template_id`; una letra nueva → otra variante) y `prune` borra los
 *   propios que la campaña ya no usa.
 * - `duplicateInto` copia los propios a la campaña duplicada; los de Plantillas se siguen compartiendo.
 *
 * El mensaje sin cupón (0.94.0, `WithoutCoupon\CouponNeed`) es otro mensaje propio con la clave `plain`: se edita, se copia y se borra como
 * los demás, pero va en `coupon_need.template_id` y no entre las versiones de la prueba A/B.
 */
final class CampaignMessages
{
    public const VARIANTS = ['A', 'B', 'C', 'D'];

    /** Marca de un salto entre párrafos mientras el texto pasa por el diseño y su limpiador. */
    private const BREAK = "\u{2029}";

    /** Estados de Meta con los que un diseño ya instalado se copia enlazado (aprobado o en revisión). */
    private const LIVE_WA = ['APPROVED', 'PENDING', 'IN_APPEAL'];

    /** El pie con la baja de un WhatsApp de marketing en blanco (el mismo del copiloto). */
    public static function optOutFooter(): string
    {
        return __('Responde BAJA si no quieres recibir más mensajes.');
    }

    /**
     * IDs internos de los mensajes que usa la campaña: el principal, los de las variantes y el que va sin cupón.
     *
     * @return list<string>
     */
    public static function ids(Campaign $campaign): array
    {
        $ids = [];
        if ($campaign->template_id !== null) {
            $ids[] = (string) $campaign->template_id;
        }
        foreach ($campaign->variants === null ? [] : $campaign->variantList() as $v) {
            if ($v['template_id'] !== null && $v['template_id'] !== '') {
                $ids[] = $v['template_id'];
            }
        }
        if (CouponNeed::templateId($campaign) !== null) {
            $ids[] = CouponNeed::templateId($campaign);
        }

        return array_values(array_unique($ids));
    }

    /**
     * Lo que ve la SPA de cada variante con mensaje: `owned` = es de la campaña; false = una campaña de antes que usa una
     * plantilla de Plantillas (se edita una copia).
     *
     * @return list<array{variant: string, id: string, owned: bool, name: string, channel: string, updated_at: string|null, shows_coupon: bool}>
     */
    public static function present(Campaign $campaign): array
    {
        $ids = self::ids($campaign);
        $rows = $ids === [] ? collect() : Template::query()->whereIn('id', $ids)->get(['id', 'campaign_id', 'name', 'channel', 'updated_at'])->keyBy('id');
        // Con la misma regla de la revisión del cupón: el asistente avisa antes si un mensaje no muestra el código.
        $withoutCode = $ids === [] ? [] : [...CampaignCoupon::variantsWithoutCode($campaign), CouponNeed::PLAIN];
        $out = [];
        foreach (CouponNeed::versions($campaign) as $v) {
            $row = $v['template_id'] !== null ? $rows->get($v['template_id']) : null;
            if (! $row instanceof Template) {
                continue;
            }
            $out[] = [
                'variant' => $v['key'], 'id' => (string) CampaignPresenter::template($row->id), 'owned' => $row->campaign_id === $campaign->id,
                'name' => $row->name, 'channel' => $row->channel, 'updated_at' => $row->updated_at?->toIso8601String(),
                'shows_coupon' => ! in_array($v['key'], $withoutCode, true),
            ];
        }

        return $out;
    }

    /** El nombre del mensaje: el de la campaña y, fuera de la A, su letra (o «sin cupón»). */
    public static function name(Campaign $campaign, string $variant): string
    {
        $base = mb_substr(trim($campaign->name) !== '' ? trim($campaign->name) : __('Campaña'), 0, 145);

        return match ($variant) {
            'A' => $base,
            CouponNeed::PLAIN => $base.' · '.__('sin cupón'),
            default => $base.' · '.$variant,
        };
    }

    /** Un mensaje vacío del canal de la campaña (un WhatsApp, con el pie de la baja). */
    public static function blank(Campaign $campaign, string $variant, ?string $userId): Template
    {
        $attributes = ['channel' => $campaign->channel, 'category' => 'marketing', 'status' => 'draft'];
        if ($campaign->channel === 'email') {
            $attributes += ['subject' => '', 'preheader' => ''];
        } else {
            $attributes['body_text'] = '';
        }
        if ($campaign->channel === 'whatsapp') {
            $attributes['wa_compose'] = ['footer' => self::optOutFooter(), 'buttons' => []];
        }

        return self::create($campaign, $variant, $attributes, $userId);
    }

    /**
     * El mensaje escrito por fuera (0.81.0, `draft_campaign` del servidor MCP), para revisarlo en la campaña: un correo con
     * el diseño sencillo y sus párrafos, o el texto de un WhatsApp (falta enviarlo a Meta) o un SMS. Listo solo si pasa las
     * revisiones de siempre; si no, en borrador.
     */
    public static function written(Workspace $workspace, Campaign $campaign, string $text, ?string $subject = null): Template
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($campaign->channel !== 'email') {
            $message = self::blank($campaign, 'A', null);
            $message->body_text = $text;
        } else {
            $title = trim((string) $subject) !== '' ? trim((string) $subject) : $campaign->name;
            $parts = array_values(array_filter(array_map('trim', preg_split('/\n\s*\n/u', $text) ?: []), fn (string $p): bool => $p !== ''));
            // El diseño lleva un texto por bloque: los demás párrafos van en el segundo, con la marca que después es un salto.
            $attributes = self::designAttributes($workspace, 'gal_news', [
                'subject' => $title, 'preheader' => mb_strimwidth(trim((string) preg_replace('/\{[{%].*?[}%]\}/s', '', $parts[0] ?? $title)), 0, 100, '…'), 'headline' => $title, 'intro' => $parts[0] ?? $title,
                'body' => self::BREAK.implode(self::BREAK.self::BREAK, array_slice($parts, 1)), 'cta' => __('Conocer más'),
            ]);
            foreach (['body_mjml', 'body_html'] as $key) {
                $attributes[$key] = str_replace([self::BREAK.self::BREAK, self::BREAK], ['<br><br>', ''], (string) $attributes[$key]);
            }
            $message = self::create($campaign, 'A', $attributes, null);
        }
        $ready = $campaign->channel !== 'whatsapp' && ! TemplateChecks::hasErrors(TemplateChecks::run($message, $workspace));
        $message->forceFill(['status' => $ready ? 'ready' : 'draft'])->save();

        return $message;
    }

    /** Una copia de una plantilla (de Plantillas o de otra variante de la misma campaña) como mensaje propio. */
    public static function copy(Campaign $campaign, Template $source, string $variant, ?string $userId): Template
    {
        $attributes = $source->only(['channel', 'category', 'subject', 'preheader', 'body_mjml', 'body_html', 'body_text', 'sms_allow_multipart', 'editor_state', 'wa_template_id', 'variables', 'wa_compose']);
        if ($source->channel === 'whatsapp') {
            // Sin la clave de la biblioteca, el pie y los botones salen de `wa_compose`: se copian los que tenía.
            $attributes['wa_compose'] = SubmitWhatsAppTemplate::compose($source);
            // Con un cambio en revisión, el texto que se copia es el nuevo: la campaña espera esa aprobación (0.78.0).
            if ($source->wa_next_template_id !== null) {
                $attributes = ['wa_template_id' => $source->wa_next_template_id, 'variables' => $source->wa_next_variables] + $attributes;
            }
        }
        $attributes['status'] = $source->status === 'archived' ? 'draft' : $source->status;
        if ($source->channel !== 'whatsapp' && $attributes['status'] === 'ready') {
            // Lista solo si pasa las revisiones de hoy (p. ej. el enlace de baja del correo): si no, se edita en borrador.
            $workspace = Workspace::query()->findOrFail($campaign->workspace_id);
            if (TemplateChecks::hasErrors(TemplateChecks::run(new Template($attributes), $workspace))) {
                $attributes['status'] = 'draft';
            }
        }

        return self::create($campaign, $variant, $attributes, $userId);
    }

    /**
     * Un diseño de la galería como mensaje propio. En WhatsApp, si el negocio ya tiene ese diseño aprobado por Meta, se
     * copia el aprobado (no pide otra aprobación); si no, el texto propuesto queda para revisarlo y enviarlo a Meta.
     */
    public static function design(Workspace $workspace, Campaign $campaign, string $key, string $variant, ?string $userId): Template
    {
        if ($campaign->channel === 'whatsapp') {
            $installed = Template::query()->inLibrary()->where('library_key', $key)->where('status', '!=', 'archived')
                ->whereNotNull('wa_template_id')->orderBy('created_at')->orderBy('id')->get();
            foreach ($installed as $candidate) {
                $wa = WaTemplate::query()->find($candidate->wa_template_id);
                if ($wa !== null && in_array(strtoupper((string) $wa->status), self::LIVE_WA, true)) {
                    return self::copy($campaign, $candidate, $variant, $userId);
                }
            }
        }

        return self::create($campaign, $variant, self::designAttributes($workspace, $key), $userId);
    }

    /**
     * Lo de un diseño de la biblioteca para un mensaje propio, con los textos propuestos si los hay (el copiloto): sin
     * nombre ni clave, y en WhatsApp con el pie y los botones del diseño en `wa_compose`.
     *
     * @param  array<string, string>  $copy
     * @return array<string, mixed>
     */
    public static function designAttributes(Workspace $workspace, string $key, array $copy = []): array
    {
        $industry = is_string($workspace->getAttribute('industry')) ? $workspace->getAttribute('industry') : null;
        $attributes = TemplateLibrary::attributes($key, $industry, $copy, BrandKit::color($workspace), TemplateLibrary::servicesFor($workspace, $key));
        if ($attributes['channel'] === 'whatsapp') {
            $attributes['wa_compose'] = SubmitWhatsAppTemplate::compose(new Template(['channel' => 'whatsapp', 'library_key' => $key]));
        }
        unset($attributes['library_key'], $attributes['name']);

        return $attributes;
    }

    /**
     * Pone el mensaje en la variante y borra el propio que reemplaza. A sin prueba A/B va en `template_id`; una letra que
     * no está se agrega como variante (la campaña queda con prueba A/B). No guarda la campaña.
     */
    public static function attach(Campaign $campaign, string $variant, Template $message): void
    {
        if ($variant === CouponNeed::PLAIN) {
            $campaign->coupon_need = ['template_id' => $message->id] + ($campaign->coupon_need ?? []);

            return;
        }
        $list = $campaign->variantList();
        $found = false;
        foreach ($list as $i => $v) {
            if ($v['key'] === $variant) {
                $list[$i]['template_id'] = $message->id;
                $found = true;
            }
        }
        if (! $found) {
            $list[] = ['key' => $variant, 'template_id' => $message->id, 'weight' => 1];
        }
        usort($list, fn (array $a, array $b) => strcmp($a['key'], $b['key']));
        if (count($list) > 1) {
            $campaign->variants = $list;
            $campaign->template_id = $list[0]['template_id'];
        } else {
            $campaign->variants = null;
            $campaign->template_id = $message->id;
        }
    }

    /**
     * Borra los mensajes propios que la campaña ya no usa (una variante quitada, un mensaje reemplazado o el canal
     * cambiado). Devuelve cuántos.
     */
    public static function prune(Campaign $campaign): int
    {
        return Template::query()->where('campaign_id', $campaign->id)->whereNotIn('id', self::ids($campaign))->delete();
    }

    /** Los mensajes propios siguen el nombre de la campaña (y su letra fuera de la A). */
    public static function rename(Campaign $campaign): void
    {
        foreach (CouponNeed::versions($campaign) as $v) {
            if ($v['template_id'] !== null) {
                Template::query()->where('campaign_id', $campaign->id)->whereKey($v['template_id'])->update(['name' => self::name($campaign, $v['key'])]);
            }
        }
    }

    /** Los mensajes propios de la campaña duplicada pasan a la copia como mensajes nuevos de ella. */
    public static function duplicateInto(Campaign $from, Campaign $to, ?string $userId): void
    {
        $own = Template::query()->where('campaign_id', $from->id)->whereIn('id', self::ids($from))->get()->keyBy('id');
        if ($own->isEmpty()) {
            return;
        }
        $letters = [];
        foreach (CouponNeed::versions($from) as $v) {
            if ($v['template_id'] !== null) {
                $letters[$v['template_id']] ??= $v['key'];
            }
        }
        $map = [];
        foreach ($own as $id => $message) {
            $copy = $message->replicate(['campaign_id', 'created_by']);
            $copy->forceFill(['campaign_id' => $to->id, 'created_by' => $userId, 'name' => self::name($to, $letters[(string) $id] ?? 'A')])->save();
            $map[(string) $id] = $copy->id;
        }
        if ($to->template_id !== null && isset($map[(string) $to->template_id])) {
            $to->template_id = $map[(string) $to->template_id];
        }
        if ($to->variants !== null) {
            $to->variants = array_map(fn (array $v) => ['key' => $v['key'], 'template_id' => $v['template_id'] !== null ? ($map[$v['template_id']] ?? $v['template_id']) : null, 'weight' => $v['weight']], $to->variantList());
        }
        if (isset($map[(string) CouponNeed::templateId($to)])) {
            $to->coupon_need = ['template_id' => $map[(string) CouponNeed::templateId($to)]] + ($to->coupon_need ?? []);
        }
        $to->save();
    }

    /**
     * Cambiar el contenido invalida la revisión: el costo y el cumplimiento se recalculan, deja de esperar a Meta y una
     * campaña aprobada vuelve a borrador (la misma regla de `PATCH campaigns/{id}`).
     */
    public static function resetReview(Campaign $campaign): void
    {
        $campaign->forceFill(['cost_estimate' => null, 'compliance_check' => null, 'meta_wait' => null, 'coupon_need' => CouponNeed::fresh($campaign->coupon_need)]);
        if (in_array($campaign->status, [Campaign::SCHEDULED, Campaign::PREPARING, Campaign::AWAITING_META], true)) {
            $campaign->status = Campaign::DRAFT;
        }
    }

    /**
     * Guardar un cambio en el mensaje propio de una campaña (0.84.0): se cambia como la campaña, solo mientras no haya
     * empezado a salir (si no, el resto de la lista recibiría otro mensaje), y si ya estaba aprobada vuelve a borrador.
     * La fila de la campaña se bloquea para que no arranque a la vez.
     */
    public static function save(Template $message): void
    {
        DB::transaction(function () use ($message): void {
            $campaign = Campaign::query()->lockForUpdate()->find($message->campaign_id);
            if ($campaign !== null && $message->isDirty()) {
                self::assertOpen($campaign);
                self::resetReview($campaign);
                $campaign->save();
            }
            $message->save();
        });
    }

    /** Con la campaña en marcha, en pausa o terminada, su mensaje ya no se cambia. */
    private static function assertOpen(Campaign $campaign): void
    {
        if ($campaign->isEditable()) {
            return;
        }
        throw ValidationException::withMessages(['template' => $campaign->started_at !== null
            ? __('La campaña ya empezó a enviarse: su mensaje no se puede cambiar. Para usar otro texto, duplícala.')
            : __('La campaña está en pausa o cancelada: su mensaje no se puede cambiar. Para usar otro texto, duplícala.')]);
    }

    /**
     * El mensaje propio de la variante con estos datos (nombre de la campaña, sin clave de la biblioteca).
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function create(Campaign $campaign, string $variant, array $attributes, ?string $userId): Template
    {
        return Template::query()->create(array_replace($attributes, [
            'workspace_id' => $campaign->workspace_id,
            'campaign_id' => $campaign->id,
            'name' => self::name($campaign, $variant),
            'library_key' => null,
            'created_by' => $userId,
        ]));
    }
}
