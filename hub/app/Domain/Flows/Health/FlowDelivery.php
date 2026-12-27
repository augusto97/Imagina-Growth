<?php

declare(strict_types=1);

namespace App\Domain\Flows\Health;

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Flows\Engine\Handlers\CouponHandler;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Support\DeliveryProblem;
use App\Domain\Messaging\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ¿Una automatización funciona a medias? (0.89.0, docs/diseno/se-mantiene-solo.md §3.1, «Por revisar»). En los últimos 30 días y con la
 * versión que está enviando:
 *
 * - `not_reached`: la mitad o más de quienes llegaron a un mensaje no recibió ninguno. Dice por qué a la mayoría.
 * - `failing`: uno de cada cinco mensajes que salieron no llegó.
 *
 * Con menos de 20 no se dice nada. Quien ya había comprado, cuyo pedido se cerró o que está reclamando no cuenta: a esa persona no había que
 * escribirle.
 */
final class FlowDelivery
{
    public const NOT_REACHED = 'not_reached';

    public const FAILING = 'failing';

    public const DAYS = 30;

    public const MIN = 20;

    private const NOT_REACHED_SHARE = 0.5;

    private const FAILING_SHARE = 0.2;

    /** Los pasos con los que a la persona le llega algo. */
    public const SENDS = [
        NodeTypes::SEND_WHATSAPP, NodeTypes::SEND_EMAIL, NodeTypes::SEND_SMS, NodeTypes::SEND_PUSH,
        NodeTypes::CHAT_REPLY, NodeTypes::CHAT_FORM, NodeTypes::LEAD_FOLLOWUP, NodeTypes::AI_REACTIVATE,
    ];

    /** No escribirle fue lo correcto. */
    private const RIGHT = [PolicyDecision::ALREADY_BOUGHT, PolicyDecision::ORDER_CLOSED, PolicyDecision::QUOTE_CLOSED, PolicyDecision::NOT_NEEDED, PolicyDecision::EXPIRED, PolicyDecision::CANCELLED, PolicyDecision::TOO_LATE, PolicyDecision::OPEN_CASE, 'already_customer', 'no_open_lead', CouponHandler::FULL_PRICE];

    /** Los motivos juntos según lo que hay que hacer, del que más ayuda arreglar al que menos. */
    private const REASONS = [
        'permission' => [PolicyDecision::NO_CONSENT],
        'address' => [PolicyDecision::NO_ADDRESS, 'no_contact'],
        'coupon' => ['no_coupon', 'coupon_failed'],
        'text' => ['no_template', 'template', 'template_error', 'no_text', PolicyDecision::TEMPLATE_PROBLEM, PolicyDecision::TEMPLATE_OTHER_NUMBER],
        'channel' => ['no_channel', PolicyDecision::CHANNEL_UNAVAILABLE, PolicyDecision::EMAIL_NO_SENDER, PolicyDecision::CHANNEL_PROBLEM, PolicyDecision::CHANNEL_RESTRICTED, PolicyDecision::CHANNEL_RECONNECTING, PolicyDecision::QUALITY_LOW, PolicyDecision::UNOFFICIAL_MARKETING, PolicyDecision::CHANNEL_NO_MARKETING],
        'limit' => [PolicyDecision::FREQUENCY_DAY, PolicyDecision::FREQUENCY_WEEK, PolicyDecision::FREQUENCY_CHANNEL_WEEK, PolicyDecision::FREQUENCY_PREFERENCE, PolicyDecision::META_MARKETING_LIMIT],
        'window' => ['no_open_chat', PolicyDecision::OUTSIDE_24H_WINDOW, PolicyDecision::OUTSIDE_HUMAN_AGENT_WINDOW, PolicyDecision::WEB_CHAT_SERVICE_ONLY, PolicyDecision::EMAIL_CHAT_SERVICE_ONLY],
        'left' => [PolicyDecision::UNSUBSCRIBED, PolicyDecision::SUPPRESSED, PolicyDecision::EXCLUDED_REGISTRY, PolicyDecision::CONTACT_BLOCKED],
        'push' => [PolicyDecision::PUSH_NOT_SUBSCRIBED],
    ];

    private const LOOK_AT = 1000;

    public static function trouble(Flow $flow, CarbonImmutable $now): ?HealthFinding
    {
        $graph = $flow->currentVersion()?->parsed();
        if ($graph === null) {
            return null;
        }
        $sends = $splits = [];
        foreach ($graph->nodes as $id => $node) {
            if (in_array($node['type'], self::SENDS, true)) {
                $sends[] = (string) $id;
            } elseif ($node['type'] === NodeTypes::CHANNEL_SPLIT) {
                $splits[] = (string) $id;
            }
        }
        if ($sends === []) {
            return null;
        }
        $since = $now->subDays(self::DAYS);

        return self::notReached($flow, $since, $sends, $splits) ?? self::failing($flow, $since);
    }

    /**
     * @param  non-empty-list<string>  $sends
     * @param  list<string>  $splits
     */
    private static function notReached(Flow $flow, CarbonImmutable $since, array $sends, array $splits): ?HealthFinding
    {
        $steps = fn (): Builder => DB::table('flow_runs as r')->join('flow_run_steps as s', 's.run_id', '=', 'r.id')
            ->where('r.workspace_id', $flow->workspace_id)->where('r.flow_id', $flow->id)->where('r.started_at', '>=', $since->utc())
            ->where('r.flow_version_id', $flow->current_version_id)->where('r.is_holdout', false)
            ->where(fn ($q) => $q->whereNull('r.trigger_key')->orWhere('r.trigger_key', 'not like', 'test:%'))
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereIn('s.node_id', $sends)->whereIn('s.outcome', ['sent', 'denied', 'failed', 'skipped']))
                ->orWhere(fn ($q) => $q->whereIn('s.node_id', $splits)->whereRaw("JSON_EXTRACT(s.details, '$.denied') IS NOT NULL")))
            ->whereRaw("COALESCE(JSON_VALUE(s.details, '$.reason'), '') NOT IN (".implode(', ', array_fill(0, count(self::RIGHT), '?')).')', self::RIGHT);
        $people = $steps()->groupBy('r.contact_id')->selectRaw("r.contact_id, MAX(s.outcome = 'sent') AS reached");
        $total = DB::query()->fromSub($people, 'p')->selectRaw('COUNT(*) AS people, COALESCE(SUM(reached), 0) AS reached')->first();
        $all = (int) ($total->people ?? 0);
        $missed = $all - (int) ($total->reached ?? 0);
        if ($all < self::MIN || $missed < $all * self::NOT_REACHED_SHARE) {
            return null;
        }

        $some = DB::query()->fromSub($people, 'p')->where('reached', 0)->limit(self::LOOK_AT)->pluck('contact_id');
        $rows = $steps()->whereIn('r.contact_id', $some)->get(['r.contact_id', 's.details'])->groupBy('contact_id');
        /** @var array<string, int> $why */
        $why = [];
        $channels = [];
        foreach ($rows as $steps) {
            $reasons = [];
            foreach ($steps as $step) {
                $details = (array) json_decode((string) $step->details, true);
                foreach (is_array($details['denied'] ?? null) ? $details['denied'] : [(string) ($details['channel'] ?? '') => $details['reason'] ?? ''] as $channel => $reason) {
                    foreach (explode(',', (string) $reason) as $one) {
                        $reasons[self::group(trim($one))][(string) $channel] = true;
                    }
                }
            }
            $first = array_values(array_intersect([...array_keys(self::REASONS), 'other'], array_keys($reasons)))[0] ?? 'other';
            $why[$first] = ($why[$first] ?? 0) + 1;
            foreach (array_keys($reasons[$first] ?? []) as $channel) {
                $channels[$first][$channel] = true;
            }
        }
        if ($why === []) {
            return null;
        }
        arsort($why);
        $reason = (string) array_key_first($why);

        return new HealthFinding(FlowHealth::REVIEW, self::NOT_REACHED, [
            'people' => $all, 'missed' => $missed, 'reason' => $reason,
            // Con más de mil que no recibieron nada se miran mil: la cifra del motivo solo se dice cuando son todos.
            'reason_people' => array_sum($why) >= $missed ? $why[$reason] ?? null : null,
            'channels' => array_values(array_intersect(['whatsapp', 'email', 'sms', 'push'], array_keys($channels[$reason] ?? []))),
        ]);
    }

    private static function group(string $reason): string
    {
        foreach (self::REASONS as $group => $reasons) {
            if (in_array($reason, $reasons, true)) {
                return $group;
            }
        }

        return 'other';
    }

    private static function failing(Flow $flow, CarbonImmutable $since): ?HealthFinding
    {
        $published = $flow->currentVersion()?->published_at;
        $since = $published !== null ? $since->max($published) : $since;
        $out = fn (): Builder => DB::table('messages')->where('workspace_id', $flow->workspace_id)->where('flow_id', $flow->id)->where('created_at', '>=', $since->utc())->where('direction', 'out');
        $row = $out()->whereIn('status', ['sent', 'delivered', 'read', ...Message::FINAL])
            ->selectRaw('COUNT(*) AS total, COALESCE(SUM(status IN (?, ?)), 0) AS failed', Message::FINAL)->first();
        $total = (int) ($row->total ?? 0);
        $failed = (int) ($row->failed ?? 0);
        if ($total < self::MIN || $failed < $total * self::FAILING_SHARE) {
            return null;
        }
        // El motivo que más se repite, con las palabras del chat para ese mismo error.
        $top = $out()->whereIn('status', Message::FINAL)->groupBy('channel', 'error_code')->orderByRaw('COUNT(*) DESC')
            ->selectRaw('channel, error_code, MAX(id) AS example')->first();
        $example = Message::query()->whereKey((string) ($top->example ?? '-'))->first();

        return new HealthFinding(FlowHealth::REVIEW, self::FAILING, [
            'messages' => $total, 'failed' => $failed, 'channel' => (string) ($top->channel ?? ''),
            'why' => $example !== null ? mb_substr(DeliveryProblem::of($example)['text'], 0, 300) : null,
        ]);
    }
}
