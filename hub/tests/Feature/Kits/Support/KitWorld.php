<?php

declare(strict_types=1);

namespace Tests\Feature\Kits\Support;

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Onboarding\Kits\ApplyKit;
use App\Domain\Onboarding\Kits\Kit;
use App\Domain\Onboarding\Kits\KitCatalog;
use App\Domain\Onboarding\Kits\KitPreview;
use App\Domain\Onboarding\Kits\UndoKit;
use App\Domain\Onboarding\Models\WorkspaceOnboarding;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Un negocio de servicios recién creado y lo que se mira de él antes y después de un oficio (0.89.0). */
trait KitWorld
{
    public User $owner;

    public Workspace $ws;

    /** Lo que respondería el dueño de una clínica en «Completa estos 7 datos». */
    public const DENTAL = [
        'primera_cita' => 'Es una valoración, dura media hora y entregan el plan',
        'precios' => "Limpieza desde 90 mil\nBlanqueamiento desde 400 mil.",
        'pagos' => 'Efectivo, tarjeta y transferencia',
        'seguros' => 'Atendemos particular',
        'cancelaciones' => 'Con un día de anticipación',
        'direccion' => 'Calle 10 número 20, al lado del parque',
        'horario' => 'Lunes a viernes, mañana y tarde',
    ];

    public function kitWorld(string $name = 'Clínica Dental Sonrisas', string $country = 'CO', string $vertical = 'health', string $type = 'services'): void
    {
        $this->owner = $this->userWith2fa();
        $this->ws = $this->workspaceFor($this->owner, $name);
        $this->ws->forceFill(['country' => $country, 'timezone' => 'America/Bogota', 'vertical' => $vertical])->save();
        $this->inWs(fn () => WorkspaceOnboarding::query()->updateOrCreate(['workspace_id' => $this->ws->id], ['business_type' => $type]));
        $this->ws = $this->ws->fresh();
    }

    public function inWs(callable $fn): mixed
    {
        return app(CurrentWorkspace::class)->run($this->ws, $fn);
    }

    public function kit(string $key = 'clinica_dental'): Kit
    {
        return KitCatalog::find($key, $this->ws->country) ?? throw new \RuntimeException("No existe el oficio {$key}");
    }

    /**
     * @param  array<string, string>  $answers
     * @param  list<string>|null  $parts
     * @param  array<string, string>  $shown
     * @return array{done: array<string, array<string, int>>, failed: list<array{part: string, message: string}>}
     */
    public function applyKit(array $answers = [], ?array $parts = null, string|Kit $kit = 'clinica_dental', array $shown = []): array
    {
        return app(ApplyKit::class)->handle($this->ws, is_string($kit) ? $this->kit($kit) : $kit, $parts, $answers, $shown, $this->owner->id);
    }

    /** @return array{removed: int, kept: list<string>, failed: list<array{part: string, message: string}>} */
    public function undoKit(string|Kit $kit = 'clinica_dental'): array
    {
        return app(UndoKit::class)->handle($this->ws, is_string($kit) ? $this->kit($kit) : $kit, $this->owner->id);
    }

    /** @return array<string, mixed> */
    public function previewKit(string|Kit $kit = 'clinica_dental'): array
    {
        return app(KitPreview::class)->for($this->ws, is_string($kit) ? $this->kit($kit) : $kit, $this->owner->id);
    }

    /** @return array<string, string> el estado de cada cosa de una parte, por su nombre */
    public function states(string $part, string|Kit $kit = 'clinica_dental'): array
    {
        $found = collect($this->previewKit($kit)['parts'])->firstWhere('key', $part);

        return $found === null ? [] : array_column($found['items'], 'state', 'title');
    }

    /** Lo que ya no se puede perder ni repetir: cuántas cosas hay de cada clase. */
    public function census(): array
    {
        return $this->inWs(fn (): array => [
            'procedures' => AgentProcedure::query()->count(), 'faqs' => KnowledgeSource::query()->count(), 'questions' => AgentQuestion::query()->count(), 'tests' => AgentTestCase::query()->count(),
            'fields' => ContactField::query()->count(), 'quick_replies' => QuickReply::query()->count(), 'services' => BookingService::query()->count(), 'flows' => Flow::query()->count(),
            'templates' => Template::query()->count(), 'pipelines' => LeadPipeline::query()->count(), 'labels' => count($this->agentDraft()->organizeRules()['labels']['list']),
            'sections' => count($this->agentDraft()->instructionSections()), 'profile' => count($this->agentDraft()->profileTexts()),
        ]);
    }

    /** El agente como lo ve el estudio. */
    public function agentDraft(): AgentSettings
    {
        return $this->inWs(fn (): AgentSettings => AgentConfig::draft($this->ws->id)->settings);
    }

    /** El agente como lo usan los chats. */
    public function agentLive(): AgentSettings
    {
        return $this->inWs(fn (): AgentSettings => AgentConfig::published($this->ws->id)->settings);
    }

    public function channel(string $provider = 'meta_cloud', string $channel = 'whatsapp'): string
    {
        $id = strtoupper((string) Str::ulid());
        DB::table('channel_accounts')->insert(['id' => $id, 'workspace_id' => $this->ws->id, 'channel' => $channel, 'provider' => $provider, 'display_name' => $channel,
            'identity' => '+57 300 1234567', 'status' => 'active', 'is_default' => true, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }
}
