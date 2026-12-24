<?php

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Support\UnfilledBlanks;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Onboarding\Kits\KitItem;
use App\Domain\Services\Verticals\VerticalCatalog;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Kits\Support\KitWorld;

uses(KitWorld::class);

/*
 * Cada oficio de resources/kits, de punta a punta (0.89.0): en un negocio nuevo de su tipo entra completo y en borrador, aplicarlo
 * otra vez no repite nada y deshacerlo lo deja como estaba. Uno nuevo queda cubierto sin escribir nada aquí.
 */

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake();
});

it('entra completo, en borrador, y se puede deshacer', function (string $key) {
    // Uno por país: las palabras que cambian en México y Venezuela también tienen que caber.
    $at = (int) array_search($key, kitKeys(), true);
    $vertical = (string) (json_decode((string) file_get_contents(resource_path("kits/{$key}.json")), true)['vertical'] ?? '');
    $this->kitWorld('Un negocio nuevo', ['CO', 'MX', 'VE'][$at % 3], $vertical, (string) (VerticalCatalog::find($vertical)['business_type'] ?? 'services'));
    $this->channel();
    $kit = $this->kit($key);
    $before = $this->census();

    $result = $this->applyKit(array_column($kit->blanks, 'example', 'key'), null, $key);
    expect($result['failed'])->toBe([])->and(array_keys($result['done']))->toContain('agent', 'procedures', 'faqs', 'labels', 'fields', 'flows', 'templates', 'quick_replies', 'tests');
    $left = collect($this->previewKit($key)['parts'])->flatMap(fn (array $part) => array_map(fn (array $i): string => "{$part['key']} · {$i['title']}: {$i['state']} {$i['reason']}", array_filter($part['items'], fn (array $i): bool => ! in_array($i['state'], [KitItem::HAVE, KitItem::ASKED], true))))->values()->all();
    expect($left)->toBe([]);

    // Nada atiende, nada se envía y nada queda con un espacio sin llenar.
    $this->inWs(function () {
        expect($this->agentLive()->enabled)->toBeFalse()->and($this->agentLive()->instructionSections())->toBe([])
            ->and(AgentProcedure::query()->whereNotNull('published')->count())->toBe(0)->and(Flow::query()->where('status', '!=', 'draft')->count())->toBe(0)
            ->and(WaTemplate::query()->count())->toBe(0)->and(BookingService::query()->where(fn ($q) => $q->where('active', true)->orWhereNotNull('price'))->count())->toBe(0);
        $texts = [...AgentProcedure::query()->get()->flatMap(fn ($p) => [$p->trigger, $p->steps, $p->cautions, $p->handoff])->all(), ...KnowledgeSource::query()->pluck('body')->all(),
            ...QuickReply::query()->pluck('body')->all(), ...AgentTestCase::query()->get()->flatMap(fn ($t) => array_column((array) $t->criteria, 'text'))->all(), ...array_column($this->agentDraft()->instructionSections(), 'body')];
        expect(array_values(array_filter($texts, fn ($text): bool => is_string($text) && UnfilledBlanks::in($text) !== [])))->toBe([]);
    });

    $full = $this->census();
    $this->applyKit(array_column($kit->blanks, 'example', 'key'), null, $key);
    expect($this->census())->toBe($full);

    expect($this->undoKit($key)['failed'])->toBe([])->and($this->census())->toBe($before);
})->with(fn () => kitKeys());

/** @return list<string> */
function kitKeys(): array
{
    return array_map(fn (string $path): string => basename($path, '.json'), glob(__DIR__.'/../../../resources/kits/*.json') ?: []);
}
