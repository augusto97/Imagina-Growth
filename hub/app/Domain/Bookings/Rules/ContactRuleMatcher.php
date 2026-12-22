<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Rules;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Segments\Compiler\CompileContext;
use App\Domain\Segments\Compiler\SegmentCompiler;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Models\SegmentMembership;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Pii\Pii;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Si una persona cumple la regla de un servicio (0.79.0, docs/diseno/acciones-chat-citas-pago.md §6.1): basta con una
 * etiqueta o un grupo. Los grupos dinámicos se evalúan en vivo para esa persona; si ClickHouse no responde, vale la última
 * pertenencia guardada y, sin ella, la respuesta es no. Se crea uno por consulta: recuerda lo que ya evaluó.
 */
final class ContactRuleMatcher
{
    /** Segundos que se le dan a la evaluación en vivo: del otro lado hay alguien esperando horarios. */
    private const LIVE_TIMEOUT = 3;

    /** @var array<string, string|null> ID del grupo ⇒ su nombre si la persona está, o null */
    private array $groups = [];

    /** @var list<string>|null las etiquetas de la persona, normalizadas */
    private ?array $tags = null;

    private bool $eventsDown = false;

    public function __construct(
        private readonly SegmentCompiler $compiler,
        private readonly Workspace $workspace,
        private readonly ?Contact $contact,
    ) {}

    /**
     * La etiqueta o el grupo con el que cumple, o null si no cumple (o no se sabe quién es).
     *
     * @param  array{tags?: list<string>, segments?: list<string>}|null  $rule
     */
    public function match(?array $rule): ?string
    {
        if ($this->contact === null || $rule === null) {
            return null;
        }
        $this->tags ??= array_map(self::plain(...), array_values(array_filter((array) $this->contact->getAttribute('tags'), 'is_string')));
        foreach ((array) ($rule['tags'] ?? []) as $tag) {
            if (is_string($tag) && ($plain = self::plain($tag)) !== '' && in_array($plain, $this->tags, true)) {
                return $tag;
            }
        }
        foreach (self::segmentIds($rule) as $id) {
            if (! array_key_exists($id, $this->groups)) {
                $this->groups[$id] = $this->inGroup($this->contact, $id);
            }
            if ($this->groups[$id] !== null) {
                return $this->groups[$id];
            }
        }

        return null;
    }

    /**
     * Los grupos de una regla (`sg_…`) como ULID.
     *
     * @param  array{tags?: list<string>, segments?: list<string>}|null  $rule
     * @return list<string>
     */
    public static function segmentIds(?array $rule): array
    {
        $ids = array_map(fn ($id) => is_string($id) ? (PrefixedId::decode(Segment::ID_PREFIX, $id) ?? $id) : '', (array) ($rule['segments'] ?? []));

        return array_values(array_unique(array_filter($ids, fn (string $id) => $id !== '')));
    }

    /** Sin mayúsculas, tildes ni espacios de más: «Plan de Soporte» y «plan de soporte» son la misma etiqueta. */
    private static function plain(string $tag): string
    {
        return Str::lower(Str::ascii(Str::squish($tag)));
    }

    private function inGroup(Contact $contact, string $id): ?string
    {
        $segment = Segment::query()->find($id);
        if ($segment === null) {
            return null;
        }
        $live = $segment->isDynamic() ? $this->evaluate($contact, $segment) : null;
        $in = $live ?? SegmentMembership::query()->where('segment_id', $segment->id)->where('contact_id', $contact->id)->exists();

        return $in ? $segment->name : null;
    }

    /** Si está en el grupo ahora mismo; null si no se pudo evaluar. */
    private function evaluate(Contact $contact, Segment $segment): ?bool
    {
        $definition = (array) $segment->definition;
        // Si ClickHouse ya falló en esta consulta, no se espera otra vez por cada grupo.
        if ($this->eventsDown && array_intersect(SegmentCompiler::dependencies($definition)['kinds'], ['event', 'cart']) !== []) {
            return null;
        }
        $ctx = null;
        try {
            $anonymous = CompileContext::forContact($this->workspace, $contact->id)->anonymousIds;
            $ctx = new CompileContext($this->workspace, $contact->id, $anonymous, self::LIVE_TIMEOUT);

            return $this->compiler->query($definition, $ctx)->exists();
        } catch (Throwable $e) {
            $this->eventsDown = true;
            Log::warning('booking_rules.segment_not_evaluated', ['workspace_id' => $this->workspace->id, 'segment_id' => $segment->id, 'error' => Pii::error($e)]);

            return null;
        } finally {
            $ctx?->cleanup();
        }
    }
}
