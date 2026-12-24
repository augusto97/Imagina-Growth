<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Knowledge\Actions\IndexKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeSource;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * **La** puerta de los archivos de la biblioteca que se le pueden mandar a un cliente (0.87.0): el agente, el «@» de la bandeja y
 * el enlace pasan por aquí. Un archivo es del negocio hasta que lo marca (`knowledge_sources.sendable`).
 *
 * Siempre se lee de la base y del disco en el momento de usarlo, nunca de una copia: quitar la marca, borrarlo o reemplazarlo se
 * nota de una vez. No importa si se pudo leer: un certificado escaneado no le enseña nada al agente, pero sí se puede mandar.
 */
final class SendableFiles
{
    /** Cuántos puede tener marcados un negocio: la lista va en las instrucciones de cada respuesta del agente. */
    public const MAX = 30;

    /** Lo que reciben WhatsApp, Messenger, Instagram y el chat de la web. */
    private const TYPES = [
        'pdf' => ['document', 'application/pdf'], 'jpg' => ['image', 'image/jpeg'], 'jpeg' => ['image', 'image/jpeg'], 'png' => ['image', 'image/png'],
    ];

    /** ¿Es de los que se pueden marcar? Un PDF o una foto. */
    public static function fits(KnowledgeSource $source): bool
    {
        return $source->kind === 'file' && self::type($source) !== null;
    }

    /** ¿Un archivo con esta extensión se podría mandar? (una WebP se guarda como JPG) */
    public static function accepts(string $extension): bool
    {
        return strtolower($extension) === 'pdf' || KnowledgePhoto::is($extension);
    }

    /**
     * Los que se pueden mandar ahora mismo.
     *
     * @return list<SendableFile>
     */
    public static function all(string $workspaceId): array
    {
        $files = KnowledgeSource::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('sendable', true)->where('kind', 'file')
            ->orderBy('title')->orderBy('id')->limit(self::MAX)->get();

        return array_values(array_filter($files->map(fn (KnowledgeSource $s) => self::of($s))->all()));
    }

    /** Uno, si sigue marcado, es de este negocio y su archivo está; si no, null. Pregúntalo siempre antes de mandarlo. */
    public static function find(string $workspaceId, string $publicId): ?SendableFile
    {
        $source = self::source($publicId);

        return $source !== null && $source->workspace_id === $workspaceId ? self::of($source) : null;
    }

    /** ¿Hay alguno marcado? */
    public static function any(string $workspaceId): bool
    {
        return KnowledgeSource::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('sendable', true)->where('kind', 'file')->exists();
    }

    /** ¿Cabe uno más marcado? */
    public static function hasRoom(string $workspaceId, ?string $exceptId = null): bool
    {
        return KnowledgeSource::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('sendable', true)
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))->count() < self::MAX;
    }

    /** Con qué nombre le llega: el que escribió el negocio o el título, con la extensión de verdad. */
    public static function name(KnowledgeSource $source): string
    {
        return self::label($source).'.'.(self::extension($source) === 'jpeg' ? 'jpg' : self::extension($source));
    }

    /** Un nombre que cualquier celular puede guardar: sin barras, comillas rectas ni signos raros, y sin la extensión (la pone el hub). */
    public static function clean(string $name): string
    {
        $name = (string) preg_replace('#[\\\\/:*?"<>|\p{C}]+#u', ' ', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name), ' .');
        $name = (string) preg_replace('/\.(?:pdf|jpe?g|png|webp)$/iu', '', $name);

        return trim(mb_substr($name, 0, 80), ' .');
    }

    /**
     * El enlace para un canal que no recibe archivos: abre solo ese archivo, siempre el último, y deja de abrir al quitarle la
     * marca. No vence: el cliente lo puede volver a abrir desde el chat. La firma evita que alguien llegue a otro cambiando la
     * dirección, y no dice de qué negocio es.
     */
    public static function link(SendableFile $file): string
    {
        return URL::signedRoute('knowledge.file.public', ['source' => $file->id, 'name' => InboxMedia::urlName($file->name)]);
    }

    /** Lo mismo que abre el cliente, para que el negocio lo revise en la biblioteca. Null si no se puede mandar. */
    public static function linkOf(KnowledgeSource $source): ?string
    {
        $file = self::of($source);

        return $file !== null ? self::link($file) : null;
    }

    /** «Lista de precios 2027: https://…», lo que se escribe en un canal que no recibe archivos. */
    public static function text(SendableFile $file): string
    {
        return $file->label.': '.self::link($file);
    }

    /** El archivo de un enlace, sin sesión: la firma ya se revisó. */
    public static function shared(string $publicId): ?SendableFile
    {
        $source = self::source($publicId);

        return $source !== null ? self::of($source) : null;
    }

    private static function source(string $publicId): ?KnowledgeSource
    {
        $prefix = KnowledgeSource::ID_PREFIX.'_';

        return str_starts_with($publicId, $prefix) ? KnowledgeSource::withoutWorkspaceScope()->find(substr($publicId, strlen($prefix))) : null;
    }

    private static function of(KnowledgeSource $source): ?SendableFile
    {
        $type = self::type($source);
        $path = (string) $source->file_path;
        if (! $source->sendable || $type === null || $source->kind !== 'file' || ! Storage::disk(IndexKnowledgeSource::DISK)->exists($path)) {
            return null;
        }

        return new SendableFile(
            id: $source->publicId(), workspaceId: $source->workspace_id, label: self::label($source), name: self::name($source), kind: $type[0], mime: $type[1],
            path: $path, size: $source->bytes, version: substr(sha1($path), 0, 12),
            when: $source->send_when, about: $source->isPhoto() ? $source->body : null,
        );
    }

    private static function label(KnowledgeSource $source): string
    {
        foreach ([(string) $source->send_name, $source->title, (string) pathinfo((string) $source->file_name, PATHINFO_FILENAME)] as $name) {
            if (($clean = self::clean($name)) !== '') {
                return $clean;
            }
        }

        return __('Archivo');
    }

    private static function extension(KnowledgeSource $source): string
    {
        return strtolower((string) pathinfo((string) $source->file_name, PATHINFO_EXTENSION));
    }

    /** @return array{0: 'document'|'image', 1: string}|null */
    private static function type(KnowledgeSource $source): ?array
    {
        return self::TYPES[self::extension($source)] ?? null;
    }
}
