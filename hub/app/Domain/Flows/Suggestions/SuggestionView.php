<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions;

use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Support\TemplatePreview;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Exceptions\TemplateRenderException;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Rendering\LiquidTemplateRenderer;
use App\Domain\Templates\Rendering\SampleData;
use App\Domain\Templates\Rendering\TemplateVariables;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Las mejoras como las ve el panel (0.89.0, docs/diseno/se-mantiene-solo.md §4): la de la semana, su antes y después con los mensajes nuevos como
 * le llegan a la persona, y lo que hay que contar de las que ya se decidieron.
 *
 * @phpstan-type Note array{id: string, status: string, flow: array{id: string, name: string}, title: string, verdict: string|null, text: string, advice: string|null, span: string|null, actions: list<string>}
 */
final class SuggestionView
{
    /** Lo que se queda a la vista un resultado que nadie cerró. */
    private const TOLD_DAYS = 60;

    /** Lo que se dice primero: lo que salió mal, lo que no se pudo y lo demás. */
    private const FIRST = [MeasureSuggestion::WORSE => 0, 'problem' => 1];

    public function __construct(private readonly WhatsappCost $cost, private readonly LiquidTemplateRenderer $renderer) {}

    /**
     * La de la semana, si se puede aplicar ahora, y las notas de las demás.
     *
     * @return array{suggestion: array<string, mixed>|null, notes: list<Note>}
     */
    public function overview(): array
    {
        $since = now()->subDays(self::TOLD_DAYS);
        $all = FlowSuggestion::query()->whereNull('closed_at')
            ->where(fn ($q) => $q->whereIn('status', [FlowSuggestion::OPEN, FlowSuggestion::WAITING, FlowSuggestion::DRAFTED])
                ->orWhere(fn ($q) => $q->where('status', FlowSuggestion::APPLIED)->where('result_at', '>=', $since))
                ->orWhere(fn ($q) => $q->where('status', FlowSuggestion::EXPIRED)->whereNotNull('problem')->where('updated_at', '>=', $since)))
            ->orderByDesc('created_at')->orderByDesc('id')->get();
        if ($all->isEmpty()) {
            return ['suggestion' => null, 'notes' => []];
        }
        $flows = Flow::query()->whereKey($all->pluck('flow_id')->all())->get()->keyBy('id');
        $drafts = FlowVersion::query()->whereIn('flow_id', $flows->keys()->all())->whereNull('published_at')->pluck('id', 'flow_id')->all();
        $open = null;
        $notes = [];
        foreach ($all as $suggestion) {
            $flow = $flows->get($suggestion->flow_id);
            if ($flow === null || $flow->status === Flow::ARCHIVED) {
                continue;
            }
            if ($suggestion->status !== FlowSuggestion::OPEN) {
                $notes[] = self::note($suggestion, $flow, isset($drafts[$flow->id]));
            } elseif ($open === null && $flow->isActive() && $flow->current_version_id === $suggestion->base_version_id && ! isset($drafts[$flow->id])) {
                $open = self::card($suggestion, $flow);
            }
        }
        usort($notes, fn (array $a, array $b): int => (self::FIRST[$a['verdict'] ?? ''] ?? 2) <=> (self::FIRST[$b['verdict'] ?? ''] ?? 2));

        return ['suggestion' => $open, 'notes' => $notes];
    }

    /**
     * El antes y después. Si ya no se puede aplicar, por qué (`note`) y nada más.
     *
     * @return array<string, mixed>
     */
    public function detail(Workspace $workspace, FlowSuggestion $suggestion, Flow $flow): array
    {
        $card = self::card($suggestion, $flow) + ['note' => self::settled($suggestion) ?? DecideSuggestion::blocker($suggestion, $flow)];
        $base = FlowVersion::query()->find($suggestion->base_version_id);
        if ($card['note'] !== null || $base === null) {
            return $card + ['graph' => null];
        }
        $new = $this->newMessages($workspace, $suggestion);

        return $card + [
            'graph' => ['before' => $base->graph, 'after' => $suggestion->change['graph']],
            'marks' => $suggestion->change['marks'],
            'trigger' => $flow->trigger,
            'goal' => $flow->goal,
            'templates' => $new['templates'],
            'messages' => (object) $new['messages'],
            'subjects' => $suggestion->rule === 'no_opens' ? ['before' => (string) $suggestion->fact('subject'), 'after' => (string) ($suggestion->change['templates'][0]['subject'] ?? '')] : null,
            'cost' => $this->cost->of($workspace, array_map(intval(...), (array) $suggestion->fact('whatsapp', [])), $new['marketing']),
            'approval' => $new['approval'] ? __('flow_suggestions.meta') : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function card(FlowSuggestion $suggestion, Flow $flow): array
    {
        return [
            'id' => $suggestion->publicId(), 'rule' => $suggestion->rule, 'status' => $suggestion->status, 'flow' => ['id' => $flow->publicId(), 'name' => $flow->name],
            'title' => SuggestionText::title($suggestion->rule), 'why' => SuggestionText::why($suggestion), 'change' => SuggestionText::change($suggestion),
        ];
    }

    /** Lo que ya se decidió, para quien llega con un enlace de antes. */
    private static function settled(FlowSuggestion $suggestion): ?string
    {
        return $suggestion->status === FlowSuggestion::OPEN ? null : (string) __('flow_suggestions.settled.'.$suggestion->status);
    }

    /** @return Note */
    private static function note(FlowSuggestion $suggestion, Flow $flow, bool $hasDraft): array
    {
        $note = ['id' => $suggestion->publicId(), 'status' => $suggestion->status, 'flow' => ['id' => $flow->publicId(), 'name' => $flow->name], 'title' => SuggestionText::title($suggestion->rule),
            'verdict' => null, 'text' => '', 'advice' => null, 'span' => null, 'actions' => []];
        if ($suggestion->status === FlowSuggestion::APPLIED) {
            $verdict = (string) ($suggestion->result['verdict'] ?? '');
            $can = $flow->current_version_id === $suggestion->applied_version_id && ! $hasDraft;

            return ['verdict' => $verdict, 'actions' => ! $can ? [] : match (true) {
                // La prueba de asuntos termina con uno de los dos.
                $suggestion->rule === 'no_opens' => $verdict === MeasureSuggestion::WORSE ? ['revert', 'keep'] : ['keep', 'revert'],
                in_array($verdict, [MeasureSuggestion::WORSE, MeasureSuggestion::SAME, MeasureSuggestion::FEW], true) => ['revert'],
                default => [], // funcionó: se queda
            }] + SuggestionText::result($suggestion) + $note;
        }
        $problem = $suggestion->problem;

        return ['verdict' => $problem !== null ? 'problem' : null, 'actions' => $suggestion->status === FlowSuggestion::EXPIRED ? [] : ['dismiss'], 'text' => $problem ?? (string) __('flow_suggestions.settled.'.match (true) {
            $suggestion->status === FlowSuggestion::WAITING && ! $flow->isActive() => 'paused',
            default => $suggestion->status,
        })] + $note;
    }

    /**
     * Los mensajes que el cambio pone o cambia: como le llegan a la persona con datos de ejemplo, los que todavía no existen en el negocio y si
     * alguno necesita a Meta.
     *
     * @return array{templates: list<array<string, mixed>>, messages: array<string, array<string, mixed>>, approval: bool, marketing: bool}
     */
    private function newMessages(Workspace $workspace, FlowSuggestion $suggestion): array
    {
        $own = array_column($suggestion->change['templates'], null, 'ref');
        $out = ['templates' => [], 'messages' => [], 'approval' => false, 'marketing' => true];
        $sample = self::sample($workspace, $suggestion);
        $marks = $suggestion->change['marks'];
        foreach ([...$marks['added'], ...$marks['changed']] as $id) {
            $node = $suggestion->graph()->node($id);
            $channel = NodeTypes::channelOf($node['type'] ?? '');
            if ($node === null || $channel === null) {
                continue;
            }
            $ref = $node['config']['template_id'] ?? null;
            $key = $node['config']['template_key'] ?? null;
            $template = null;
            if (is_string($ref) && isset($own[$ref])) {
                $template = NewMessages::draft($workspace, $own[$ref]);
                $out['templates'][$ref] = TemplatePreview::unsaved($ref, $template);
            } elseif (is_string($ref) && $ref !== '') {
                $template = Template::findByPublicId($ref);
            } elseif (is_string($key) && $key !== '') {
                $template = Template::query()->where('channel', $channel)->where('library_key', $key)->where('status', '!=', 'archived')->orderByDesc('updated_at')->first();
                if ($template === null) {
                    $template = (new Template)->forceFill(['workspace_id' => $workspace->id, 'library_key' => $key] + NewMessages::attributes($workspace, $key));
                    $out['templates'][$key] = TemplatePreview::unsaved('lib:'.$key, $template);
                }
                $account = $node['config']['channel_account_id'] ?? null;
                $out['approval'] = $out['approval'] || LibraryMessages::state($workspace, $key, is_string($account) && $account !== '' ? $account : null) === LibraryMessages::NEEDS_META;
                $out['marketing'] = $out['marketing'] && ($channel !== 'whatsapp' || (TemplateLibrary::entry($key)['category'] ?? 'marketing') === 'marketing');
            }
            $message = $template === null || $suggestion->rule === 'no_opens' ? null : $this->message($workspace, $template, $sample);
            if ($message !== null) {
                $out['messages'][$id] = $message;
            }
        }

        return ['templates' => array_values($out['templates'])] + $out;
    }

    /** @return array<string, mixed> los datos de ejemplo, con el descuento de este recorrido */
    private static function sample(Workspace $workspace, FlowSuggestion $suggestion): array
    {
        $sample = SampleData::forWorkspace($workspace, (string) (TemplateVariables::store($workspace)['url'] ?? ''));
        $coupon = $suggestion->graph()->nodesOfType(NodeTypes::COUPON)[0]['config'] ?? null;
        if ($coupon !== null) {
            $sample['cupon'] = ['descuento' => CampaignCoupon::discount((string) ($coupon['kind'] ?? 'percent'), number_format((float) ($coupon['amount'] ?? 0), 2, '.', ''), (string) ($workspace->currency ?: 'COP')),
                'vence' => now()->addDays((int) ($coupon['expires_in_days'] ?? 7))->toDateString()] + (array) ($sample['cupon'] ?? []);
        }

        return $sample;
    }

    /**
     * @param  array<string, mixed>  $sample
     * @return array<string, mixed>|null
     */
    private function message(Workspace $workspace, Template $template, array $sample): ?array
    {
        $whatsapp = $template->channel === 'whatsapp';
        $source = $template;
        if ($whatsapp) {
            // Lo que va a leer la persona es el texto, aunque Meta todavía no lo haya aprobado.
            $source = $template->replicate();
            $source->channel = 'sms';
        }
        try {
            $rendered = $this->renderer->renderTemplate($source, new RenderContext($workspace, null, $sample));
        } catch (TemplateRenderException) {
            return null;
        }
        if (trim((string) $rendered->text) === '') {
            return null;
        }
        $compose = $whatsapp ? SubmitWhatsAppTemplate::compose($template) : ['footer' => null, 'buttons' => []];

        return [
            'channel' => $template->channel, 'subject' => $rendered->subject, 'preheader' => $rendered->preheader, 'html' => $rendered->html, 'text' => trim((string) $rendered->text), 'footer' => $compose['footer'],
            'buttons' => array_map(fn (array $b): array => ['text' => $b['text'], 'url' => $b['type'] === 'URL', 'call' => $b['type'] === 'VOICE_CALL'], $compose['buttons']),
        ];
    }
}
