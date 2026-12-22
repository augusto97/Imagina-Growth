<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Forms\Actions;

use App\Domain\Messaging\Forms\Exceptions\ChatFormFailed;
use App\Domain\Messaging\Forms\Models\WaForm;
use App\Domain\Messaging\Forms\Support\FlowJson;
use App\Domain\Messaging\Forms\Support\MetaFlows;
use App\Domain\Messaging\Forms\Support\TemplateForms;
use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Support\Facades\Cache;

/**
 * El formulario publicado en Meta para un número, un tipo y una fuente (0.52.0). Se reutiliza mientras el JSON sea el
 * mismo (`FlowJson::fingerprint`); si el cotizador o las preguntas cambiaron, se publica uno nuevo y el anterior se retira
 * (`deprecate`). Agendar es uno por número (`source_id` null): el servicio y los horarios van como datos en cada envío.
 *
 * Una falla queda en `wa_forms` (`failed`, `last_error`) y se lanza `ChatFormFailed` con el motivo en palabras.
 */
final class PublishChatForm
{
    public function __construct(private readonly MetaFlows $meta) {}

    /**
     * @param  array<string, mixed>  $json
     *
     * @throws ChatFormFailed
     */
    public function handle(ChannelAccount $account, string $kind, ?string $sourceId, array $json): WaForm
    {
        $fingerprint = FlowJson::fingerprint($json);

        return Cache::lock('ws:'.$account->workspace_id.':waform:'.$account->id.':'.$kind.':'.($sourceId ?? '-'), 60)
            ->block(20, function () use ($account, $kind, $sourceId, $json, $fingerprint): WaForm {
                $published = WaForm::query()->where('channel_account_id', $account->id)->where('kind', $kind)->where('source_id', $sourceId)
                    ->where('status', WaForm::PUBLISHED)->orderByDesc('published_at')->get();
                $same = $published->first(fn (WaForm $f) => $f->fingerprint === $fingerprint);
                if ($same !== null) {
                    return $same;
                }
                $name = 'igr_'.$kind.'_'.substr($sourceId ?? 'num', -8).'_'.substr($fingerprint, 0, 8).'_'.base_convert((string) time(), 10, 36);
                try {
                    $flowId = $this->meta->publish($account, $name, $kind, $json);
                } catch (ChatFormFailed $e) {
                    WaForm::query()->updateOrCreate(
                        ['workspace_id' => $account->workspace_id, 'channel_account_id' => $account->id, 'kind' => $kind, 'source_id' => $sourceId,
                            'fingerprint' => $fingerprint, 'status' => WaForm::FAILED],
                        ['last_error' => mb_substr($e->getMessage(), 0, 500)],
                    );

                    throw $e;
                }
                $form = WaForm::query()->create([
                    'workspace_id' => $account->workspace_id, 'channel_account_id' => $account->id, 'kind' => $kind, 'source_id' => $sourceId,
                    'fingerprint' => $fingerprint, 'meta_flow_id' => $flowId, 'status' => WaForm::PUBLISHED, 'published_at' => now(),
                ]);
                foreach ($published as $old) {
                    $old->forceFill(['status' => WaForm::RETIRED])->save();
                    // El que abre una plantilla sigue en Meta: retirado, esa plantilla ya no saldría (0.81.0).
                    if ($old->meta_flow_id !== null && ! TemplateForms::uses($old->meta_flow_id)) {
                        $this->meta->retire($account, $old->meta_flow_id);
                    }
                }

                return $form;
            });
    }
}
