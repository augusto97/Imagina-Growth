<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

use App\Support\Images\ImageReencoder;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

/**
 * Una foto de la biblioteca (0.87.0): la carta, el plano, la fachada. No se lee sola, porque sería gastar IA en cada subida: lo
 * que el agente sabe de ella es «Qué trae», que escribe el negocio.
 *
 * Como le puede llegar a cualquier cliente, al subirla se vuelve a codificar: queda derecha, sin el lugar ni la hora en que se
 * tomó, y en un tipo y un peso que WhatsApp acepta (JPG o PNG de hasta 5 MB; una WebP queda en JPG).
 */
final class KnowledgePhoto
{
    public const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    /** «Qué trae»: va completo a lo que sabe el agente. */
    public const MAX_ABOUT = 2000;

    /** El tope de WhatsApp para una imagen. */
    private const MAX_BYTES = 5 * 1024 * 1024;

    private const MAX_PIXELS = 40_000_000;

    /** El lado más largo: el primero deja leer la letra pequeña de una carta; el segundo, si con ese pesa demasiado. */
    private const SIDES = [2560, 1600];

    public static function is(string $extension): bool
    {
        return in_array(strtolower($extension), self::EXTENSIONS, true);
    }

    /**
     * @return array{bytes: string, ext: 'jpg'|'png', mime: string}
     *
     * @throws InvalidArgumentException con el mensaje para la persona
     */
    public static function read(UploadedFile $file): array
    {
        foreach (self::SIDES as $side) {
            $image = ImageReencoder::reencode($file, intdiv(KnowledgeLimits::maxFileBytes(), 1024), self::MAX_PIXELS, $side, 85);
            if (strlen($image['bytes']) <= self::MAX_BYTES) {
                return $image + ['mime' => $image['ext'] === 'png' ? 'image/png' : 'image/jpeg'];
            }
        }

        throw new InvalidArgumentException(__('La foto pesa demasiado para mandarla por WhatsApp. Guárdala como JPG y súbela otra vez.'));
    }

    /** El título de una foto sin título: el comienzo de «Qué trae», no «IMG_2041». */
    public static function title(string $about): string
    {
        $first = trim((preg_split('/[.:;\n]/u', trim($about), 2) ?: [''])[0]);

        return mb_strlen($first) <= 60 ? $first : rtrim((string) preg_replace('/\s+\S*$/u', '', mb_substr($first, 0, 60)), ' ,');
    }
}
