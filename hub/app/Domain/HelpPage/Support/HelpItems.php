<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Carbon;

/**
 * **La** lista de lo que puede ir en la página de ayuda y cómo está cada cosa (0.91.0): las preguntas y los textos de la biblioteca y cuatro políticas
 * del negocio (las de la ficha publicada y su horario). Un archivo o una página web no entran: no están escritos para esto.
 *
 * «A la vista» no se guarda, se calcula (`HelpItem::visible`): alguien la eligió **y** no trae nada que parezca interno sin que alguien lo haya
 * leído. Así vale para cualquier camino que cambie lo que sabe el agente (el panel, «Entrenar», lo que aprende solo, un asistente por MCP): si un
 * cambio mete el correo de alguien, esa respuesta deja de verse hasta que una persona la lea. Corre dentro del contexto del espacio de trabajo.
 *
 * @phpstan-import-type Finding from InternalContent
 */
final class HelpItems
{
    /** Las políticas de la ficha que se pueden mostrar: su dirección y su tema de siempre. */
    public const POLICIES = [
        'shipping' => ['envios', 'envios'],
        'returns' => ['cambios-y-devoluciones', 'cambios'],
        'payment_methods' => ['medios-de-pago', 'pagos'],
        'hours' => ['horarios', 'horarios'],
    ];

    /** Las dos que en un negocio de servicios dicen otra cosa (`HelpAudience`): dónde atienden y cómo se cancela. */
    public const SERVICES = [
        'shipping' => ['donde-atienden', 'horarios'],
        'returns' => ['cancelaciones-y-cambios', 'cambios'],
    ];

    public const PROFILE = 'profile:';

    /** Lo que se aprendió de un chat, hasta que alguien lo lee. */
    public const CHAT = 'chat';

    private const COLUMNS = ['id', 'workspace_id', 'kind', 'title', 'question', 'body', 'public_at', 'public_topic', 'public_slug', 'public_checked', 'from_chat', 'updated_at'];

    /**
     * Todo, primero las políticas y después lo de la biblioteca, de lo más nuevo a lo más viejo. Con `$shown`, solo lo que alguien eligió.
     *
     * @return list<HelpItem>
     */
    public static function all(Workspace $workspace, bool $shown = false): array
    {
        $own = OwnContacts::of($workspace);
        $topics = HelpSettings::topics($workspace);
        $items = [];
        $settings = AgentSettings::current($workspace->id);
        foreach (self::policyTexts($workspace, $settings) as $key => $text) {
            if (! $shown || isset(self::shownPolicies($settings)[$key])) {
                $items[] = self::policy($workspace, $settings, $key, $text, $own, $topics);
            }
        }
        $query = KnowledgeSource::query()->whereIn('kind', ['faq', 'text'])->orderByDesc('created_at')->orderByDesc('id');
        if ($shown) {
            $query->whereNotNull('public_at');
        }
        foreach ($query->get(self::COLUMNS) as $source) {
            if (trim((string) $source->body) !== '') {
                $items[] = self::source($source, $own, $topics);
            }
        }

        return $items;
    }

    /** `kns_…` o `profile:shipping`; null si no existe o no se puede mostrar. */
    public static function find(Workspace $workspace, string $ref): ?HelpItem
    {
        $topics = HelpSettings::topics($workspace);
        if (str_starts_with($ref, self::PROFILE)) {
            $key = substr($ref, strlen(self::PROFILE));
            $settings = AgentSettings::current($workspace->id);
            $text = self::policyTexts($workspace, $settings)[$key] ?? null;

            return $text !== null ? self::policy($workspace, $settings, $key, $text, OwnContacts::of($workspace), $topics) : null;
        }
        $id = PrefixedId::decode(KnowledgeSource::ID_PREFIX, $ref);
        $source = $id !== null ? KnowledgeSource::query()->whereKey($id)->whereIn('kind', ['faq', 'text'])->first(self::COLUMNS) : null;

        return $source !== null ? self::source($source, OwnContacts::of($workspace), $topics) : null;
    }

    /** @param array<string, string> $topics */
    public static function source(KnowledgeSource $source, OwnContacts $own, array $topics): HelpItem
    {
        $title = $source->kind === 'faq' ? trim((string) $source->question) ?: $source->title : $source->title;
        $body = (string) $source->body;

        return new HelpItem(ref: $source->publicId(), kind: $source->kind === 'faq' ? 'faq' : 'text', title: $title, body: $body, slug: $source->public_slug,
            topic: self::topic($source->public_topic, $title, $body, $topics), shown: $source->public_at !== null,
            findings: self::pending($title, $body, $own, (array) $source->public_checked, $source->from_chat), updatedAt: $source->updated_at);
    }

    /** @param array<string, string> $topics */
    private static function policy(Workspace $workspace, AgentSettings $settings, string $key, string $text, OwnContacts $own, array $topics): HelpItem
    {
        $public = self::shownPolicies($settings)[$key] ?? null;
        $services = isset(self::SERVICES[$key]) && HelpAudience::services($workspace);
        $title = self::policyTitle($key, $services);
        [$slug, $topic] = $services ? self::SERVICES[$key] : self::POLICIES[$key];

        return new HelpItem(ref: self::PROFILE.$key, kind: 'profile', title: $title, body: $text, slug: $slug,
            topic: self::topic($public['topic'] ?? $topic, $title, $text, $topics), shown: $public !== null,
            findings: self::pending($title, $text, $own, $public['checked'] ?? [], $public['chat'] ?? false), updatedAt: $settings->updated_at instanceof Carbon ? $settings->updated_at : null);
    }

    /**
     * Las cuatro políticas, como se las dice el agente a un cliente. El horario es el único del negocio (Ajustes → Tu negocio), con lo que aclara la
     * ficha: se cambia allá y cambia aquí.
     *
     * @return array<string, string>
     */
    public static function policyTexts(Workspace $workspace, AgentSettings $settings): array
    {
        $texts = $settings->profileTexts();
        $hours = BusinessHours::of($workspace);
        if ($hours !== null && BusinessHours::openDays($hours) !== []) {
            $texts['hours'] = trim(BusinessHours::describe($hours)."\n\n".($texts['hours'] ?? ''));
        }
        $out = [];
        foreach (array_keys(self::POLICIES) as $key) {
            if (trim($texts[$key] ?? '') !== '') {
                $out[$key] = $texts[$key];
            }
        }

        return $out;
    }

    /** Como una pregunta más: «Envíos» dentro del tema «Envíos» no dice nada, y en Google es la pregunta que se contesta. */
    private static function policyTitle(string $key, bool $services): string
    {
        return (string) match ($key) {
            'shipping' => $services ? __('¿Dónde atienden?') : __('¿Cómo son los envíos?'),
            'returns' => $services ? __('¿Cómo son las cancelaciones y los cambios?') : __('¿Cómo son los cambios y las devoluciones?'),
            'payment_methods' => __('¿Cómo puedo pagar?'),
            default => __('¿En qué horario atienden?'),
        };
    }

    /** De qué política es esa dirección, la de una tienda o la de servicios: si el negocio cambia de tipo, el enlace de antes lleva a la misma respuesta. */
    public static function policyAt(string $slug): ?string
    {
        foreach ([self::POLICIES, self::SERVICES] as $policies) {
            foreach ($policies as $key => [$address]) {
                if ($address === $slug) {
                    return self::PROFILE.$key;
                }
            }
        }

        return null;
    }

    /**
     * Las políticas que alguien eligió mostrar.
     *
     * @return array<string, array{at: string, topic: string|null, checked: list<string>, chat: bool}>
     */
    public static function shownPolicies(AgentSettings $settings): array
    {
        $out = [];
        foreach ((array) ($settings->public_profile ?? []) as $key => $row) {
            if (isset(self::POLICIES[$key]) && is_array($row) && is_string($row['at'] ?? null)) {
                $out[(string) $key] = ['at' => $row['at'], 'topic' => is_string($row['topic'] ?? null) ? $row['topic'] : null,
                    'checked' => array_values(array_filter((array) ($row['checked'] ?? []), is_string(...))), 'chat' => (bool) ($row['chat'] ?? false)];
            }
        }

        return $out;
    }

    /**
     * Lo que parece interno y nadie ha leído todavía.
     *
     * @param  array<mixed>  $checked
     * @return list<Finding>
     */
    public static function pending(string $title, string $body, OwnContacts $own, array $checked = [], bool $fromChat = false): array
    {
        $found = InternalContent::find($title."\n".$body, $own);
        if ($fromChat && ! in_array(self::CHAT, $checked, true)) {
            // La marca es la del texto: quien la acepta leyó este y no el que quede si cambia antes de guardar.
            $found[] = ['kind' => self::CHAT, 'text' => '', 'mark' => self::CHAT.':'.substr(sha1($title.$body), 0, 12)];
        }

        return array_values(array_filter($found, fn (array $f): bool => ! in_array($f['mark'], $checked, true)));
    }

    /**
     * Lo que acepta quien la muestra: todo lo que trae hoy, también el contacto del negocio. Si mañana cambia de número, esta respuesta no se
     * esconde sola por tener el de antes.
     *
     * @return list<string>
     */
    public static function marks(string $title, string $body, string $country): array
    {
        return array_values(array_unique([...array_column(InternalContent::find($title."\n".$body, new OwnContacts(country: $country)), 'mark'), self::CHAT]));
    }

    /**
     * El que eligió alguien, si todavía existe; si nadie ha elegido, el que parece por sus palabras. null: «Otras preguntas».
     *
     * @param  array<string, string>  $topics
     */
    public static function topic(?string $saved, string $title, string $body, array $topics): ?string
    {
        $topic = $saved ?? HelpTopics::guess($title, $body);

        return $topic !== null && isset($topics[$topic]) ? $topic : null;
    }

    /**
     * Cómo está cada fuente de la biblioteca, para la lista del panel; las que no se pueden mostrar no salen.
     *
     * @param  iterable<KnowledgeSource>  $sources
     * @return array<string, array{state: string, topic: string|null, url: string|null}> por `kns_…`
     */
    public static function brief(Workspace $workspace, iterable $sources): array
    {
        [$own, $topics, $base] = [OwnContacts::of($workspace), HelpSettings::topics($workspace), HelpLinks::open($workspace)];
        $out = [];
        foreach ($sources as $source) {
            if (in_array($source->kind, ['faq', 'text'], true)) {
                $item = self::source($source, $own, $topics);
                $out[$item->ref] = self::line($item, $base);
            }
        }

        return $out;
    }

    /**
     * Las políticas de la ficha que alguien eligió mostrar, para decirlo al lado de cada una.
     *
     * @return array<string, array{state: string, topic: string|null, url: string|null}> por parte de la ficha
     */
    public static function briefPolicies(Workspace $workspace): array
    {
        $settings = AgentSettings::current($workspace->id);
        $texts = array_intersect_key(self::policyTexts($workspace, $settings), self::shownPolicies($settings));
        if ($texts === []) {
            return [];
        }
        [$own, $topics, $base] = [OwnContacts::of($workspace), HelpSettings::topics($workspace), HelpLinks::open($workspace)];

        $out = [];
        foreach ($texts as $key => $text) {
            $out[$key] = self::line(self::policy($workspace, $settings, $key, $text, $own, $topics), $base);
        }

        return $out;
    }

    /** @return array{state: string, topic: string|null, url: string|null} */
    private static function line(HelpItem $item, ?string $base): array
    {
        return ['state' => $item->state(), 'topic' => $item->topic, 'url' => $base !== null && $item->visible() ? $base.'/'.$item->slug : null];
    }
}
