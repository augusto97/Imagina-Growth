<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Jobs;

use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * El último paso del borrado de una persona (cumplimiento.md §9, 0.45.0): el comando firmado `privacy.erase_local`
 * (api-connector.md §6, plugin 0.1.15) borra en el sitio los eventos del outbox que aún no salieron y que la mencionan,
 * y el nivel VIP que el hub puso en su cuenta. Va cifrado (lleva su correo y su teléfono) y reintenta con espera
 * creciente si el sitio no responde; nunca guarda esos datos en el log.
 */
final class EraseSiteLocalData implements ShouldBeEncrypted, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Lo que acepta el plugin por lista. */
    public const MAX = 10;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 600, 3600, 21600];

    /**
     * @param  list<string>  $emails
     * @param  list<string>  $phones  E.164
     * @param  list<string>  $customerRefs  `wc:123`
     */
    public function __construct(
        public string $workspaceIdValue,
        public string $siteId,
        public array $emails,
        public array $phones,
        public array $customerRefs,
    ) {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    /** ¿Ese sitio entiende el comando? Activo y con el plugin 0.1.15 o más nuevo. */
    public static function supports(Site $site): bool
    {
        return $site->isActive() && $site->can(SiteCapabilities::COMMANDS) && ! PluginRelease::behind($site, PluginRelease::ERASE_LOCAL);
    }

    public function handle(SendSiteCommand $command): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site === null || ! self::supports($site) || ($this->emails === [] && $this->phones === [] && $this->customerRefs === [])) {
            return;
        }
        try {
            $command->handle($site, 'privacy.erase_local', array_filter([
                'emails' => array_slice($this->emails, 0, self::MAX),
                'phones' => array_slice($this->phones, 0, self::MAX),
                'customer_refs' => array_slice($this->customerRefs, 0, self::MAX),
            ], fn (array $list) => $list !== []));
        } catch (RuntimeException $e) {
            // El mensaje del sitio no lleva los datos de la persona: solo el código o el motivo.
            Log::warning('igr.privacy.erase_local_failed', ['workspace' => $this->workspaceIdValue, 'site' => $this->siteId, 'attempt' => $this->attempts(), 'error' => mb_substr($e->getMessage(), 0, 200)]);
            if ($this->attempts() < $this->tries) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 21600);
            }
        }
    }
}
