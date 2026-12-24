<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout\Pieces;

use App\Domain\Agency\Rollout\Arrival;
use App\Domain\Campaigns\Audience\AudienceQuery;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Pace\Pace;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** Una campaña (0.94.0): solo mientras es un borrador. La que ya tiene fecha o ya salió no se cambia. */
final class CampaignPiece extends Piece
{
    private const COLUMNS = ['channel', 'audience', 'template_id', 'variants', 'ab_config', 'send_mode', 'pace'];

    public function find(string $id): ?Campaign
    {
        $campaign = Campaign::findByPublicId($id);

        return $campaign === null || $campaign->status === Campaign::CANCELLED ? null : $campaign;
    }

    public function name(Model $piece): string
    {
        return (string) $piece->getAttribute('name');
    }

    /** Solo mientras es un borrador. */
    public static function open(Campaign $campaign): bool
    {
        return $campaign->status === Campaign::DRAFT;
    }

    public function running(Workspace $workspace, Model $piece): bool
    {
        return $piece instanceof Campaign && ! self::open($piece);
    }

    public function before(Workspace $workspace, Model $piece): array
    {
        return $piece->only(self::COLUMNS);
    }

    public function write(Arrival $arrival, Model $piece): void
    {
        $data = [];
        foreach (['channel', 'ab_config'] as $field) {
            if ($arrival->touches($field)) {
                $data[$field] = $arrival->item($field) ?: null;
            }
        }
        // Con la fecha no viaja nada: solo si sale de una vez o a la mejor hora de cada persona.
        if ($arrival->touches('send_mode') && in_array($mode = $arrival->item('send_mode'), array_diff(Campaign::SEND_MODES, ['scheduled']), true)) {
            $data['send_mode'] = $mode;
        }
        if ($arrival->touches('pace')) {
            $data['pace'] = Pace::from(is_array($pace = $arrival->item('pace')) ? $pace : null)?->toArray();
        }
        if ($arrival->touches('audience')) {
            try {
                $data['audience'] = AudienceQuery::normalize((array) $arrival->item('audience'));
            } catch (InvalidArgumentException) {
                $arrival->notes[] = __('agency_rollout.notes.audience_not_here');
            }
        }
        if ($arrival->touches('template_id')) {
            $data['template_id'] = $this->message($arrival, $arrival->merged['item']['template_id'] ?? null, $arrival->trace['bundle']['item']['template_id'] ?? null, $arrival->trace['raw']['template_id'] ?? null);
        }
        if ($arrival->touches('variants')) {
            $by = fn (mixed $rows): array => array_column(array_filter((array) $rows, 'is_array'), null, 'key');
            $real = $by($arrival->trace['raw']['variants'] ?? []);
            $seen = $by($arrival->trace['bundle']['item']['variants'] ?? []);
            $rows = [];
            foreach ((array) $arrival->merged['item']['variants'] as $variant) {
                $key = $variant['key'] ?? '';
                $template = $this->message($arrival, $variant['template_id'] ?? null, $seen[$key]['template_id'] ?? null, $real[$key]['template_id'] ?? null);
                unset($variant['template_id']);
                $done = isset($real[$key], $seen[$key]) ? $arrival->graft->onto($variant, array_diff_key($real[$key], ['template_id' => 1]), array_diff_key($seen[$key], ['template_id' => 1])) : $arrival->graft->arrive($variant);
                $rows[] = (array) $done + ['template_id' => $template];
            }
            $data['variants'] = $rows ?: null;
        }
        $piece->forceFill($data)->save();
    }

    /** El mensaje de la campaña: el suyo si no cambió, uno nuevo con lo de los dos o el que llega. */
    private function message(Arrival $arrival, mixed $ref, mixed $was, mixed $real): ?string
    {
        if ($ref === $was) {
            return is_string($real) ? $real : null;
        }
        $key = is_array($ref) ? (string) ($ref['key'] ?? '') : '';
        if (str_starts_with($key, 'step:')) {
            return $arrival->message($key, is_array($was) ? (string) $was['key'] : null);
        }

        return $key === '' ? null : ($arrival->trace['ids'][$key] ?? $arrival->resolve('template', $key, 'raw'));
    }

    public function restore(Workspace $workspace, Model $piece, User $user, array $before): void
    {
        $piece->forceFill($before)->save();
    }

    public function remove(Workspace $workspace, Model $piece, User $user): void
    {
        $piece->delete();
    }
}
