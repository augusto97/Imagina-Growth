<?php

declare(strict_types=1);

namespace Tests\Feature\Agency;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Segments\Models\Segment;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Las piezas que la agencia lleva de un cliente a los demás (0.94.0), una de cada tipo, con lo propio de ese negocio adentro: su nombre, su
 * teléfono y un enlace. `client` agrega más clientes a la agencia de `AgencyWorld`.
 */
final class RolloutPieces
{
    public static function in(Workspace $ws, Closure $fn): mixed
    {
        return app(CurrentWorkspace::class)->run($ws, $fn);
    }

    /** Otro cliente de la agencia, con su dueño y, si se pide, con correo y WhatsApp conectados. */
    public static function client(TestCase $t, AgencyWorld $w, string $name, bool $channels = true): Workspace
    {
        $ws = $t->workspaceFor($t->userWith2fa(), $name);
        $old = $ws->account_id;
        $ws->forceFill(['account_id' => $w->agency->id])->save();
        DB::table('accounts')->where('id', $old)->delete();
        if ($channels) {
            self::channels($ws->refresh());
        }

        return $ws->refresh();
    }

    public static function channels(Workspace $ws): void
    {
        self::in($ws, function () use ($ws): void {
            foreach (['whatsapp' => 'meta_cloud', 'email' => 'ses'] as $channel => $provider) {
                ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => $channel, 'provider' => $provider, 'display_name' => $channel, 'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => true]);
            }
        });
    }

    /** @param array<string, mixed> $attributes */
    public static function mail(Workspace $ws, string $name, string $subject, string $body, array $attributes = []): Template
    {
        return self::in($ws, fn () => Template::query()->create($attributes + ['workspace_id' => $ws->id, 'channel' => 'email', 'name' => $name, 'category' => 'marketing',
            'subject' => $subject, 'body_html' => $body, 'status' => 'ready']));
    }

    /** «Gracias por tu compra»: un correo, dos días y otro correo. */
    public static function flow(Workspace $ws, User $user, bool $publish = false): Flow
    {
        $thanks = self::mail($ws, 'Gracias', 'Gracias por tu compra', '<p>Gracias por comprar en '.$ws->name.'. Escríbenos al +57 300 123 4567.</p>');
        $tips = self::mail($ws, 'Consejos', 'Cómo aprovecharlo', '<p>Tres consejos para usarlo mejor.</p>');

        return self::in($ws, function () use ($user, $publish, $thanks, $tips): Flow {
            $flow = app(SaveFlow::class)->handle(null, [
                'name' => 'Gracias por tu compra', 'description' => 'Después de cada compra', 'trigger' => ['type' => 'event', 'event' => 'order.paid'],
                'reentry_policy' => ['mode' => 'every_days', 'days' => 30],
                'graph' => ['nodes' => [
                    ['id' => 'trigger', 'type' => 'trigger', 'config' => [], 'position' => ['x' => 0, 'y' => 0]],
                    ['id' => 'thanks', 'type' => 'send_email', 'config' => ['template_id' => $thanks->publicId()], 'position' => ['x' => 0, 'y' => 120]],
                    ['id' => 'pause', 'type' => 'wait', 'config' => ['duration' => ['value' => 2, 'unit' => 'days']], 'position' => ['x' => 0, 'y' => 240]],
                    ['id' => 'tips', 'type' => 'send_email', 'config' => ['template_id' => $tips->publicId()], 'position' => ['x' => 0, 'y' => 360]],
                ], 'edges' => [['from' => 'trigger', 'to' => 'thanks'], ['from' => 'thanks', 'to' => 'pause'], ['from' => 'pause', 'to' => 'tips']]],
            ], $user->id)['flow'];
            if ($publish) {
                app(PublishFlow::class)->handle($flow, $user->id);
                $flow->refresh()->forceFill(['status' => Flow::ACTIVE, 'activated_at' => now()])->save();
            }

            return $flow->refresh();
        });
    }

    /** «Compradores fieles»: tres compras o más en un país. */
    public static function segment(Workspace $ws): Segment
    {
        return self::in($ws, fn () => Segment::query()->create(['workspace_id' => $ws->id, 'name' => 'Compradores fieles', 'kind' => 'dynamic', 'is_system' => false, 'description' => 'Los que vuelven',
            'definition' => ['op' => 'and', 'conditions' => [['type' => 'purchase', 'field' => 'orders_count', 'operator' => 'gte', 'value' => 3], ['type' => 'attribute', 'field' => 'country', 'operator' => 'eq', 'value' => 'CO']]]]));
    }

    /** Una ventana que pide el correo. */
    public static function widget(Workspace $ws, string $status = 'draft'): OnsiteWidget
    {
        return self::in($ws, fn () => OnsiteWidget::query()->create(['workspace_id' => $ws->id, 'site_id' => null, 'name' => 'Únete al club', 'kind' => 'popup', 'status' => $status, 'priority' => 100,
            'targeting' => ['trigger' => ['type' => 'time', 'seconds' => 8], 'pages' => ['include' => ['/tienda'], 'exclude' => []], 'devices' => ['mobile']],
            'design' => ['position' => 'center', 'accent' => '#4F46E5'],
            'content' => ['title' => 'Únete al club de '.$ws->name, 'body' => 'Novedades una vez al mes', 'cta' => 'Quiero entrar', 'success' => '¡Listo!', 'fields' => [['key' => 'email', 'type' => 'email', 'required' => true, 'label' => 'Tu correo']]],
            'consent_config' => ['channels' => ['email']], 'coupon_config' => ['enabled' => false]]));
    }

    public static function campaign(Workspace $ws): Campaign
    {
        $mail = self::mail($ws, 'Novedades', 'Lo nuevo de este mes', '<p>Mira lo que llegó a '.$ws->name.'</p>');

        return self::in($ws, fn () => Campaign::query()->create(['workspace_id' => $ws->id, 'name' => 'Novedades del mes', 'channel' => 'email', 'status' => 'draft', 'template_id' => $mail->id, 'send_mode' => 'now', 'holdout_pct' => 5,
            'audience' => ['segments_include' => [], 'segments_exclude' => [], 'all_contacts' => true, 'rules_include' => [], 'rules_exclude' => []]]));
    }

    /** El agente de un negocio lleno, publicado y sin prender. */
    public static function agent(Workspace $ws, User $user, bool $enabled = false): void
    {
        self::in($ws, function () use ($ws, $user, $enabled): void {
            AgentSettings::query()->updateOrCreate(['workspace_id' => $ws->id], [
                'enabled' => $enabled, 'default_mode' => 'auto', 'max_steps' => 6, 'persona_name' => 'Lucía',
                'personality' => ['style' => 'warm', 'address' => 'usted', 'emojis' => 'none', 'length' => 'short', 'greeting' => 'Hola, soy Lucía de '.$ws->name.'. ¿En qué te ayudo?'],
                'instruction_sections' => [['key' => 'general', 'title' => 'General', 'body' => 'Responde claro y con ejemplos.'], ['key' => 'envios', 'title' => 'Envíos', 'body' => 'Pide la ciudad antes de dar una fecha.']],
                'handoff_rules' => AgentSettings::defaultHandoff(), 'profile' => ['about' => 'Lo que es '.$ws->name],
            ]);
            AgentProcedure::query()->create(['workspace_id' => $ws->id, 'key' => 'cambios', 'name' => 'Cambios y devoluciones', 'trigger' => 'Quiere cambiar algo', 'steps' => '1. Pide el número del pedido.', 'tools' => ['search_products'],
                'status' => 'active', 'origin' => 'own', 'reviewed' => true, 'position' => 0]);
            self::faq($ws, '¿Hacen envíos?', 'Sí, a todo el país.');
            app(AgentConfig::class)->publish($ws, $user->id);
        });
    }

    public static function faq(Workspace $ws, string $question, string $answer): KnowledgeSource
    {
        return self::in($ws, fn () => KnowledgeSource::query()->create(['workspace_id' => $ws->id, 'kind' => 'faq', 'title' => $question, 'question' => $question, 'body' => $answer, 'status' => 'ready', 'words' => 8]));
    }

    /** Una de cada tipo en un cliente: tipo => su ID público. @return array<string, string> */
    public static function all(Workspace $ws, User $user): array
    {
        self::agent($ws, $user);

        return ['flow' => self::flow($ws, $user)->publicId(), 'segment' => self::segment($ws)->publicId(), 'widget' => self::widget($ws)->publicId(),
            'template' => 'tpl_'.self::mail($ws, 'Aviso', 'Tenemos noticias', '<p>Mira https://'.Str::slug($ws->name).'.test/novedades</p>')->id,
            'campaign' => self::campaign($ws)->publicId(), 'agent' => 'agent'];
    }
}
