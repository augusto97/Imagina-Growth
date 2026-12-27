<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Copilot\Support;

use App\Domain\Campaigns\Http\CampaignPresenter;
use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Campaigns\Support\CommercialCalendar;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Segments\Models\Segment;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Support\TemplateNeeds;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Lo que el copiloto puede usar del espacio de trabajo, sin datos personales:
 * segmentos con sus tamaños, plantillas (las de WhatsApp solo si Meta las
 * aprobó), diseños de correo de la biblioteca con sus textos editables, canales
 * conectados y el calendario comercial.
 */
final class CopilotCatalog
{
    /** Textos de un diseño de la biblioteca que el copiloto puede escribir. */
    public const COPY_SLOTS = ['subject', 'preheader', 'headline', 'intro', 'cta'];

    /** @return array<int, array<string, mixed>> */
    public function segments(int $limit = 80): array
    {
        return Segment::query()->orderByDesc('is_system')->orderByDesc('member_count')->limit($limit)->get()
            ->map(fn (Segment $s) => [
                'id' => $s->publicId(),
                'name' => $s->name,
                'members' => (int) $s->member_count,
                'reach' => array_map('intval', array_intersect_key((array) $s->channel_counts, array_flip(['email', 'whatsapp', 'sms']))),
                'system' => (bool) $s->is_system,
                'system_key' => $s->system_key,
            ])->values()->all();
    }

    /** @return array<int, string> */
    public function activeChannels(Workspace $workspace): array
    {
        return DB::table('channel_accounts')->where('workspace_id', $workspace->id)->where('provider', '!=', ChannelAccount::MAILBOX)->whereIn('status', ChannelAccount::CONNECTED)
            ->pluck('channel')->map(fn ($c) => (string) $c)->unique()->values()->all();
    }

    /**
     * Plantillas existentes del canal; las de WhatsApp, con el estado de Meta. Para una campaña no se ofrecen las que necesitan un
     * carrito, un pedido o una cita (0.84.0): a todas las personas les saldrían vacías y la campaña no se podría enviar.
     *
     * @return array<int, array<string, mixed>>
     */
    public function templates(Workspace $workspace, string $channel, bool $campaign = false): array
    {
        $rows = DB::table('templates as t')->leftJoin('wa_templates as w', 'w.id', '=', 't.wa_template_id')
            ->where('t.workspace_id', $workspace->id)->whereNull('t.campaign_id')->where('t.channel', $channel)->where('t.status', '!=', 'archived')
            ->orderByDesc('t.updated_at')->limit(60)
            ->select(['t.id', 't.name', 't.category', 't.subject', 't.library_key', 't.body_text', 'w.status as wa_status', 'w.name as wa_name', 'w.category as wa_category'])
            // ¿Muestra el código del cupón? (0.34.0: cada persona recibe el suyo al enviarse la campaña)
            ->selectRaw("(COALESCE(t.subject, '') LIKE '%cupon.codigo%' OR COALESCE(t.body_mjml, '') LIKE '%cupon.codigo%' OR COALESCE(t.body_text, '') LIKE '%cupon.codigo%') AS shows_coupon")
            ->get();

        if ($campaign) {
            $needs = TemplateNeeds::forWorkspace($workspace->id, array_values($rows->map(fn ($t): string => (string) $t->id)->all()));
            $rows = $rows->reject(fn ($t): bool => $needs[(string) $t->id]['automation_only'] ?? false);
        }

        return $rows->map(fn ($t) => array_filter([
            'id' => CampaignPresenter::template((string) $t->id),
            'name' => (string) $t->name,
            'category' => (string) $t->category,
            'subject' => $t->subject,
            'library_key' => $t->library_key,
            'text' => $channel !== 'email' ? mb_substr((string) $t->body_text, 0, 300) : null,
            'approved' => $channel === 'whatsapp' ? $t->wa_status === 'APPROVED' : null,
            'meta_category' => $t->wa_category,
            'coupon' => (bool) $t->shows_coupon ?: null,
        ], fn ($v) => $v !== null && $v !== ''))->values()->all();
    }

    /**
     * Diseños de correo de marketing de la biblioteca (M08) con sus textos editables; para una campaña, sin los que solo sirven en una
     * automatización.
     *
     * @return list<array{key: string, name: string, description: string, slots: list<string>, coupon: bool}>
     */
    public function emailLayouts(bool $campaign = false): array
    {
        $out = [];
        foreach (TemplateLibrary::catalog() as $entry) {
            if ($entry['channel'] !== 'email' || $entry['category'] !== 'marketing' || ($campaign && self::automationOnly((string) $entry['key']))) {
                continue;
            }
            $out[] = ['key' => (string) $entry['key'], 'name' => (string) $entry['name'], 'description' => (string) $entry['description'], 'slots' => self::slots((string) $entry['key']),
                'coupon' => self::showsCoupon((string) $entry['key'])];
        }

        return $out;
    }

    /** ¿El diseño de la biblioteca muestra algo que una campaña no tiene (un carrito, un pedido…)? */
    private static function automationOnly(string $libraryKey): bool
    {
        $file = app_path('Domain/Templates/Library/email/'.basename($libraryKey).'.mjml');

        return is_file($file) && TemplateNeeds::automationOnly(TemplateNeeds::ofParts([(string) file_get_contents($file)]), $libraryKey);
    }

    /** @return list<string> */
    public static function slots(string $libraryKey): array
    {
        $file = app_path('Domain/Templates/Library/email/'.basename($libraryKey).'.mjml');
        $found = is_file($file) && preg_match_all('/\[\[([a-z_]+)\]\]/', (string) file_get_contents($file), $m) > 0 ? $m[1] : [];

        return array_values(array_intersect(self::COPY_SLOTS, array_unique(['subject', 'preheader', ...$found])));
    }

    /** ¿El diseño de la biblioteca muestra el código del cupón (`{{ cupon.codigo }}`)? (0.34.0, cupón por persona) */
    public static function showsCoupon(string $libraryKey): bool
    {
        $file = app_path('Domain/Templates/Library/email/'.basename($libraryKey).'.mjml');

        return is_file($file) && CampaignCoupon::mentionsCode((string) file_get_contents($file));
    }

    /** @return list<array<string, mixed>> */
    public function calendar(Workspace $workspace, ?int $year = null): array
    {
        $tz = $workspace->timezone ?: 'America/Bogota';
        $today = CarbonImmutable::now($tz)->toDateString();
        $year ??= (int) CarbonImmutable::now($tz)->year;
        $country = in_array($workspace->country, ['CO', 'MX', 'VE'], true) ? (string) $workspace->country : 'CO';
        $events = [...CommercialCalendar::forYear($year, $country), ...CommercialCalendar::forYear($year + 1, $country)];

        return array_values(array_slice(array_filter($events, fn (array $e) => $e['ends'] >= $today), 0, 8));
    }
}
