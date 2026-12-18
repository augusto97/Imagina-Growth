<?php

declare(strict_types=1);

namespace App\Domain\Capture\Console;

use App\Domain\Capture\LeadAds\MetaLeadgenWebhook;
use App\Domain\Capture\LeadAds\ProcessAdLead;
use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\MetaPageSubscription;
use Illuminate\Console\Command;

/**
 * Soporte de Meta Lead Ads (0.69.4), para correr en el servidor:
 *
 * - `--check`: qué espacio de trabajo recibe los leads de la página y a qué campos está suscrita en Meta (con `leadgen`
 *   o sin él). No cambia nada.
 * - `--subscribe`: vuelve a suscribir la página con la lista completa (`MetaPageSubscription`).
 * - Con el ID de un lead: lo registra como si acabara de llegar el aviso (o reintenta uno que falló) y espera hasta 30 s
 *   a que la cola lo guarde. Sirve para los leads que llegaron antes de un arreglo: Meta los guarda 90 días.
 */
final class MetaLeadCommand extends Command
{
    protected $signature = 'igr:lead-ads:meta {leadgen? : ID del lead (leadgen_id)} {--page= : ID de la página de Facebook}
        {--workspace= : ID público del espacio de trabajo (ws_…)} {--check : Solo revisar} {--subscribe : Volver a suscribir la página}';

    protected $description = 'Revisa la página de Meta Lead Ads, la vuelve a suscribir o reprocesa un lead';

    private const WAIT_SECONDS = 30;

    public function handle(MetaLeadgenWebhook $webhook): int
    {
        $page = (string) $this->option('page');
        $leadgen = (string) $this->argument('leadgen');
        $workspace = is_string($this->option('workspace')) && $this->option('workspace') !== '' ? (string) preg_replace('/^ws_/', '', $this->option('workspace')) : null;
        if (preg_match('/^\d{1,40}$/', $page) !== 1 || ($leadgen !== '' && preg_match('/^\d{1,40}$/', $leadgen) !== 1)) {
            $this->error('Falta --page=ID de la página (solo dígitos) o el ID del lead no es válido.');

            return self::INVALID;
        }
        if ($this->option('check') || $this->option('subscribe') || $leadgen === '') {
            return $this->check($page, $workspace, (bool) $this->option('subscribe'));
        }

        $result = $webhook->receive(['leadgen_id' => $leadgen, 'page_id' => $page], $workspace);
        if ($result['status'] === 'unmatched') {
            $this->error("Ningún espacio de trabajo recibe los leads de la página {$page} (motivo: {$result['via']}). Conéctala en Leads de anuncios o en Messenger.");

            return self::FAILURE;
        }
        $this->line("Espacio de trabajo: ws_{$result['workspace_id']} (encontrado por: {$result['via']}).");
        $row = LeadAdLead::withoutWorkspaceScope()->where('workspace_id', $result['workspace_id'])->where('platform', LeadAdSource::META)
            ->where('external_id', $leadgen)->first();
        if ($row === null) {
            $this->error('No se pudo registrar el lead.');

            return self::FAILURE;
        }
        if ($result['status'] === 'duplicate') {
            if ($row->status === 'processed') {
                $this->info("Ese lead ya estaba guardado (lead ld_{$row->lead_id}).");

                return self::SUCCESS;
            }
            // Como «Reintentar» en el panel: la página vuelve a activa y el lead se procesa otra vez.
            LeadAdSource::withoutWorkspaceScope()->where('id', $row->source_id)->where('status', 'error')->update(['status' => 'active', 'last_error' => null]);
            $row->forceFill(['status' => 'received', 'error' => null])->save();
            ProcessAdLead::dispatch($row->workspace_id, $row->id);
        }

        return $this->wait($row);
    }

    private function wait(LeadAdLead $row): int
    {
        $this->line('En cola. Esperando a que se guarde…');
        for ($i = 0; $i < self::WAIT_SECONDS; $i++) {
            $row->refresh();
            if ($row->status === 'processed') {
                $this->info("Listo: el lead quedó en Clientes → Leads (lead ld_{$row->lead_id}).");

                return self::SUCCESS;
            }
            if ($row->status === 'failed') {
                $this->error('No se pudo guardar: '.(string) $row->error);

                return self::FAILURE;
            }
            sleep(1);
        }
        $this->warn('Sigue en cola: revisa que Horizon esté corriendo y míralo en Clientes → Leads → Leads de anuncios.');

        return self::SUCCESS;
    }

    private function check(string $page, ?string $workspace, bool $subscribe): int
    {
        $sources = LeadAdSource::withoutWorkspaceScope()->where('platform', LeadAdSource::META)->where('external_id', $page)
            ->when($workspace !== null, fn ($q) => $q->where('workspace_id', $workspace))->get();
        foreach ($sources as $s) {
            $this->line("Leads de anuncios: ws_{$s->workspace_id} · {$s->status}".($s->last_error !== null ? " · {$s->last_error}" : ''));
        }
        $accounts = ChannelAccount::withoutWorkspaceScope()->whereIn('provider', ['meta_messenger', 'meta_instagram'])->where('status', '!=', 'disconnected')
            ->when($workspace !== null, fn ($q) => $q->where('workspace_id', $workspace))->get()
            ->filter(fn (ChannelAccount $a) => $a->credential('page_id') === $page || ($a->provider === 'meta_messenger' && $a->external_id === $page));
        foreach ($accounts as $a) {
            $this->line("Canal: ws_{$a->workspace_id} · {$a->provider} · {$a->status}");
        }
        $token = $sources->first(fn (LeadAdSource $s) => is_string($s->secret) && $s->secret !== '')?->secret
            ?? $accounts->map(fn (ChannelAccount $a) => $a->credential('page_access_token'))->filter()->first();
        if (! is_string($token) || $token === '') {
            $this->warn('No hay un token de la página guardado: no se puede preguntar a Meta.');

            return $sources->isEmpty() && $accounts->isEmpty() ? self::FAILURE : self::SUCCESS;
        }
        if ($subscribe) {
            $result = MetaPageSubscription::ensure($page, $token);
            $this->line($result['ok'] ? 'Suscripción enviada.' : 'Meta rechazó la suscripción: '.(string) $result['error']);
        }
        $fields = MetaPageSubscription::current($page, $token);
        if ($fields === null) {
            $this->warn('Meta no dijo a qué campos está suscrita la página (revisa el ID de la app en Plataforma → Ajustes → Meta).');

            return self::FAILURE;
        }
        $this->line('Campos suscritos: '.($fields === [] ? '(ninguno)' : implode(', ', $fields)));
        $missing = array_values(array_diff(MetaPageSubscription::FIELDS, $fields));
        if (in_array('leadgen', $fields, true)) {
            $this->info('La página está suscrita a leadgen.'.($missing !== [] ? ' Faltan: '.implode(', ', $missing).'.' : ''));

            return self::SUCCESS;
        }
        $this->error('La página NO está suscrita a leadgen. Corre el comando con --subscribe.');

        return self::FAILURE;
    }
}
