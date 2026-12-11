<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Api;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\WhatsAppProfile\WhatsAppProfile;
use App\Domain\Messaging\WhatsAppProfile\WhatsAppProfileFailed;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Perfil de WhatsApp Business y preguntas sugeridas de un número oficial (0.32.0, revisión de módulos C11). Solo
 * `meta_cloud`; ver y cambiar, `ws.manageWorkspace` (como conectar y editar el canal). Las llamadas a Meta están en
 * `WhatsAppProfile`; aquí, la validación con los topes de Meta y la auditoría (los nombres de los campos, nunca los
 * valores).
 */
final class WhatsAppProfileController
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly WhatsAppProfile $profiles,
        private readonly RecordAuditLog $audit,
    ) {}

    /** GET /api/w/{ws}/channels/{id}/whatsapp-profile */
    public function show(string $channel): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $account = $this->find($channel);
        try {
            $data = $this->profiles->read($account);
        } catch (WhatsAppProfileFailed $e) {
            throw ValidationException::withMessages(['account' => $e->getMessage()]);
        }

        return response()->json(['data' => $this->present($data)]);
    }

    /** PUT /api/w/{ws}/channels/{id}/whatsapp-profile {about, address, description, email, websites, vertical, prompts} */
    public function update(Request $request, string $channel): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $account = $this->find($channel);
        $data = $request->validate([
            'about' => ['required', 'string', 'max:'.WhatsAppProfile::ABOUT_MAX],
            'address' => ['nullable', 'string', 'max:'.WhatsAppProfile::ADDRESS_MAX],
            'description' => ['nullable', 'string', 'max:'.WhatsAppProfile::DESCRIPTION_MAX],
            'email' => ['nullable', 'string', 'email:rfc', 'max:'.WhatsAppProfile::EMAIL_MAX],
            'websites' => ['present', 'array', 'max:'.WhatsAppProfile::WEBSITES_MAX],
            'websites.*' => ['nullable', 'string', 'max:'.WhatsAppProfile::WEBSITE_MAX, 'regex:#^https?://[^\s]+\.[^\s]+$#i'],
            'vertical' => ['nullable', 'string', Rule::in(WhatsAppProfile::VERTICALS)],
            'prompts' => ['present', 'array', 'max:'.WhatsAppProfile::PROMPTS_MAX],
            'prompts.*' => ['nullable', 'string', 'max:'.WhatsAppProfile::PROMPT_MAX],
        ], [
            'websites.*.regex' => __('Escribe la dirección completa, con https://'),
        ]);
        $profile = [
            'about' => trim((string) $data['about']),
            'address' => trim((string) ($data['address'] ?? '')),
            'description' => trim((string) ($data['description'] ?? '')),
            'email' => trim((string) ($data['email'] ?? '')),
            'websites' => array_values(array_unique(array_filter(array_map(fn ($w) => trim((string) $w), $data['websites']), fn (string $w) => $w !== ''))),
            'vertical' => (string) ($data['vertical'] ?? ''),
        ];
        if ($profile['about'] === '') {
            throw ValidationException::withMessages(['about' => __('Escribe una frase corta sobre tu negocio.')]);
        }
        $prompts = self::prompts($data['prompts']);

        try {
            $this->profiles->save($account, $profile);
        } catch (WhatsAppProfileFailed $e) {
            throw ValidationException::withMessages(['profile' => $e->getMessage()]);
        }
        try {
            $this->profiles->savePrompts($account, $prompts);
        } catch (WhatsAppProfileFailed $e) {
            $this->audit->handle('channel.whatsapp_profile_saved', $account, ['fields' => array_keys($profile), 'prompts' => null], $account->workspace_id);
            throw ValidationException::withMessages(['prompts' => __('El perfil se guardó, pero las preguntas no. :msg', ['msg' => $e->getMessage()])]);
        }
        $this->audit->handle('channel.whatsapp_profile_saved', $account, ['fields' => array_keys($profile), 'prompts' => count($prompts)], $account->workspace_id);

        return response()->json(['data' => $this->present(['profile' => $profile + ['photo_url' => null], 'prompts' => $prompts])]);
    }

    /** POST /api/w/{ws}/channels/{id}/whatsapp-profile/photo (multipart `photo`, JPG o PNG) */
    public function photo(Request $request, string $channel): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $account = $this->find($channel);
        $request->validate(['photo' => ['required', 'file', 'max:'.intdiv(WhatsAppProfile::PHOTO_MAX_BYTES, 1024)]]);
        /** @var UploadedFile $file */
        $file = $request->file('photo');
        $bytes = (string) file_get_contents((string) $file->getRealPath());
        $type = match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'image/png',
            default => null,
        };
        if ($type === null) {
            throw ValidationException::withMessages(['photo' => __('La foto debe ser JPG o PNG.')]);
        }
        $size = @getimagesizefromstring($bytes);
        if ($size === false || min($size[0], $size[1]) < WhatsAppProfile::PHOTO_MIN_SIDE) {
            throw ValidationException::withMessages(['photo' => __('La foto debe medir al menos :min × :min píxeles (mejor 640 × 640).', ['min' => WhatsAppProfile::PHOTO_MIN_SIDE])]);
        }
        try {
            $this->profiles->savePhoto($account, $bytes, $type, $type === 'image/png' ? 'perfil.png' : 'perfil.jpg');
        } catch (WhatsAppProfileFailed $e) {
            throw ValidationException::withMessages(['photo' => $e->getMessage()]);
        }
        $this->audit->handle('channel.whatsapp_photo_saved', $account, ['bytes' => strlen($bytes)], $account->workspace_id);

        return response()->json(['ok' => true]);
    }

    /**
     * Sin vacías ni repetidas (sin distinguir mayúsculas), en el orden en que se escribieron.
     *
     * @param  array<mixed>  $values
     * @return list<string>
     */
    public static function prompts(array $values): array
    {
        $out = [];
        foreach ($values as $value) {
            $text = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
            if ($text !== '' && ! in_array(mb_strtolower($text), array_map('mb_strtolower', $out), true)) {
                $out[] = $text;
            }
        }

        return array_slice($out, 0, WhatsAppProfile::PROMPTS_MAX);
    }

    /**
     * @param  array{profile: array<string, mixed>, prompts: list<string>}  $data
     * @return array<string, mixed>
     */
    private function present(array $data): array
    {
        return [
            'profile' => $data['profile'],
            'prompts' => $data['prompts'],
            'hours' => BusinessHours::of($this->current->get()),
            'limits' => WhatsAppProfile::limits(),
            'verticals' => WhatsAppProfile::VERTICALS,
        ];
    }

    private function find(string $publicId): ChannelAccount
    {
        $account = ChannelAccount::findByPublicId($publicId) ?? abort(404);
        if ($account->provider !== 'meta_cloud' || $account->status === 'disconnected') {
            throw ValidationException::withMessages(['account' => __('Solo un número de WhatsApp oficial conectado tiene perfil de empresa para editar desde aquí.')]);
        }

        return $account;
    }
}
