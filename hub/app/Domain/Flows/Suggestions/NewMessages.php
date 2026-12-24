<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions;

use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Flows\Support\WaitingForMeta;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Library\InstallLibraryTemplate;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Library\WhatsAppLibrary;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Los mensajes que una mejora necesita y el negocio todavía no tiene (0.89.0). Mientras es una propuesta no se crea ninguno: el recorrido los
 * nombra con `new:1`, o por su clave si son de la biblioteca, y se crean al aplicarla o al llevarla al borrador.
 *
 * @phpstan-type NewMessage array{ref: string, how: string, name: string, library_key?: string, copy?: array<string, string>, of?: string, subject?: string}
 * @phpstan-type Change array{graph: array<string, mixed>, marks: array{added: list<string>, changed: list<string>, removed: list<string>}, templates: list<NewMessage>, created?: list<string>}
 */
final class NewMessages
{
    private const REWRITE = 'rewrite';

    private const SUBJECT = 'subject';

    public static function ref(int $n): string
    {
        return 'new:'.$n;
    }

    /**
     * Un correo de la biblioteca con otros textos.
     *
     * @param  array<string, string>  $copy
     * @return NewMessage
     */
    public static function rewrite(int $n, string $key, string $name, array $copy): array
    {
        return ['ref' => self::ref($n), 'how' => self::REWRITE, 'library_key' => $key, 'name' => $name, 'copy' => $copy];
    }

    /** @return NewMessage el mismo correo con otro asunto */
    public static function subject(int $n, Template $of, string $subject): array
    {
        return ['ref' => self::ref($n), 'how' => self::SUBJECT, 'of' => $of->publicId(), 'subject' => $subject, 'name' => mb_substr(__(':name · otro asunto', ['name' => $of->name]), 0, 160)];
    }

    /**
     * El mensaje como quedaría, sin guardarlo.
     *
     * @param  NewMessage  $message
     */
    public static function draft(Workspace $workspace, array $message): Template
    {
        if ($message['how'] === self::SUBJECT) {
            $of = Template::findByPublicId($message['of'] ?? '') ?? throw new InvalidFlow(['graph' => __('El correo original ya no existe.')]);
            $copy = $of->replicate(['library_key', 'campaign_id', 'wa_next_template_id', 'wa_next_variables']);

            return $copy->forceFill(['campaign_id' => null, 'library_key' => null, 'name' => $message['name'], 'subject' => $message['subject'] ?? '', 'status' => $of->status]);
        }

        // Sin la clave de la biblioteca: si la llevara, las automatizaciones que la piden por clave tomarían este en lugar del de siempre.
        return new Template(['workspace_id' => $workspace->id, 'name' => $message['name'], 'library_key' => null]
            + self::attributes($workspace, $message['library_key'] ?? '', $message['copy'] ?? []));
    }

    /**
     * Uno de la biblioteca como lo instalaría este negocio, sin guardarlo.
     *
     * @param  array<string, string>  $copy
     * @return array<string, mixed>
     */
    public static function attributes(Workspace $workspace, string $key, array $copy = []): array
    {
        return TemplateLibrary::attributes($key, is_string($workspace->getAttribute('industry')) ? $workspace->getAttribute('industry') : null, $copy, BrandKit::color($workspace), TemplateLibrary::servicesFor($workspace, $key));
    }

    public function __construct(private readonly InstallLibraryTemplate $install) {}

    /**
     * Instala los de la biblioteca que falten; los de WhatsApp que lo necesiten van a la revisión de Meta. Repetirlo no los manda dos veces.
     *
     * @param  Change  $change
     *
     * @throws InvalidFlow si Meta no aceptó alguno, en palabras
     */
    public function install(Workspace $workspace, array $change, ?string $userId): void
    {
        foreach (self::missing($workspace, $change) as [$key, $account]) {
            $sent = $this->install->handle($workspace, $key, userId: $userId, account: $account)['whatsapp'];
            if ($sent !== null && ! in_array($sent['status'], ['linked', 'submitted'], true)) {
                throw new InvalidFlow(['graph' => $sent['message'] ?? __('Meta no aceptó el mensaje de WhatsApp. Inténtalo otra vez en unos minutos.')]);
            }
        }
    }

    /**
     * Crea los propios de la propuesta y devuelve el recorrido con todos.
     *
     * @param  Change  $change
     * @return array{graph: array<string, mixed>, pending: list<string>, created: list<string>} `pending`: los mensajes que Meta todavía está
     *                                                                                          revisando; `created`: los que se crearon
     *
     * @throws InvalidFlow si uno ya no se puede usar, en palabras
     */
    public function create(Workspace $workspace, array $change, ?string $userId): array
    {
        [$graph, $created] = self::own($workspace, $change, $userId);
        $check = WaitingForMeta::check($workspace->id, $graph);
        if ($check['blocked'] !== []) {
            throw new InvalidFlow(['graph' => $check['blocked'][0]]);
        }

        return ['graph' => $graph, 'pending' => $check['pending'], 'created' => $created];
    }

    /**
     * Los que se crearon para una propuesta que descartaron: se archivan, salvo los que ya usen en otra parte. Cuenta cualquier versión de una
     * automatización, no solo la última: la que envía puede llevarlo aunque su borrador ya no, y siempre hay quien va por la mitad de una anterior.
     *
     * @param  list<string>  $ids
     */
    public static function discard(string $workspaceId, array $ids): void
    {
        foreach (Template::query()->whereKey(array_map(TemplateRef::decode(...), $ids))->get() as $template) {
            $named = '%'.$template->id.'%';
            $used = FlowVersion::query()->whereIn('flow_id', Flow::query()->select('id'))->where('graph', 'like', $named)->exists()
                || DB::table('campaigns')->where('workspace_id', $workspaceId)->where(fn (Builder $q) => $q->where('template_id', $template->id)->orWhere('variants', 'like', $named))->exists();
            if (! $used) {
                $template->forceFill(['status' => 'archived'])->save();
            }
        }
    }

    /**
     * Lo mismo para la prueba en seco, sin hablar con Meta: los de WhatsApp quedan como si ya los hubiera aprobado. Va dentro de una transacción
     * que se deshace.
     *
     * @param  Change  $change
     * @return array<string, mixed>
     */
    public static function pretend(Workspace $workspace, array $change): array
    {
        foreach (self::missing($workspace, $change) as [$key, $account]) {
            $template = TemplateLibrary::install($workspace, $key);
            if ($template->channel !== 'whatsapp') {
                continue;
            }
            $compiled = WhatsAppLibrary::compile((array) TemplateLibrary::entry($key), (string) $template->body_text);
            $number = $account !== null ? ChannelAccount::findByPublicId($account)
                : ChannelAccount::query()->where('channel', 'whatsapp')->whereIn('status', ChannelAccount::CONNECTED)->orderByRaw("provider = 'meta_cloud' DESC")->orderByDesc('is_default')->first();
            $approved = WaTemplate::query()->create([
                'workspace_id' => $workspace->id, 'channel_account_id' => $number?->id, 'name' => 'prueba_'.strtolower($template->id), 'language' => WhatsAppLibrary::language($workspace->country),
                'category' => $compiled['category'], 'status' => 'APPROVED', 'components' => WhatsAppLibrary::components($compiled),
            ]);
            $template->forceFill(['wa_template_id' => $approved->id, 'variables' => $compiled['variables']])->save();
        }

        return self::own($workspace, $change, null)[0];
    }

    /**
     * Los de la biblioteca que piden los pasos nuevos o cambiados y no están listos, con el número elegido en su paso. Los de los demás pasos no se
     * tocan: si el negocio archivó uno, no vuelve por una mejora.
     *
     * @param  Change  $change
     * @return array<string, array{0: string, 1: string|null}>
     */
    private static function missing(Workspace $workspace, array $change): array
    {
        $out = [];
        $mine = [...$change['marks']['added'], ...$change['marks']['changed']];
        foreach ((array) ($change['graph']['nodes'] ?? []) as $node) {
            if (! in_array($node['id'] ?? null, $mine, true)) {
                continue;
            }
            $config = (array) ($node['config'] ?? []);
            $key = $config['template_key'] ?? null;
            $channel = NodeTypes::channelOf((string) ($node['type'] ?? '')) ?? (($node['type'] ?? null) === NodeTypes::NOTIFY_TEAM ? (string) ($config['channel'] ?? 'email') : null);
            if (is_string($key) && $key !== '' && $channel !== null && TemplateRef::resolve($workspace->id, $channel, $config['template_id'] ?? null, $key) === null) {
                $out[$key] = [$key, $channel === 'whatsapp' ? self::account($config['channel_account_id'] ?? null) : null];
            }
        }

        return $out;
    }

    /**
     * Guarda los mensajes propios de la propuesta y pone su ID en el recorrido.
     *
     * @param  Change  $change
     * @return array{0: array<string, mixed>, 1: list<string>} el recorrido y los ID
     */
    private static function own(Workspace $workspace, array $change, ?string $userId): array
    {
        $graph = $change['graph'];
        $ids = [];
        foreach ($change['templates'] as $message) {
            $template = self::draft($workspace, $message)->forceFill(['created_by' => $userId]);
            $template->save();
            $ids[$message['ref']] = $template->publicId();
        }
        foreach ((array) ($graph['nodes'] ?? []) as $i => $node) {
            $ref = $node['config']['template_id'] ?? null;
            if (is_string($ref) && isset($ids[$ref])) {
                $graph['nodes'][$i]['config']['template_id'] = $ids[$ref];
            }
        }

        return [$graph, array_values($ids)];
    }

    /** El número elegido en el paso, si es uno oficial: con él se manda a la revisión de Meta. */
    private static function account(mixed $id): ?string
    {
        $account = is_string($id) && $id !== '' ? ChannelAccount::query()->find(TemplateRef::decode($id)) : null;

        return $account !== null && $account->provider === 'meta_cloud' ? $account->publicId() : null;
    }
}
