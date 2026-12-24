<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Tools;

use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\SentFiles;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Knowledge\Support\SendableFile;
use App\Domain\Knowledge\Support\SendableFiles;
use Illuminate\Support\Str;

/**
 * El agente manda archivos (0.87.0, inteligencia.md §6.8): `send_file` con los archivos de la biblioteca que el negocio marcó.
 * Aquí solo se eligen: quedan en `AgentRun::$files` y salen después de la respuesta (`Actions\SendTurnFiles`), que vuelve a mirar
 * la marca. Sin archivos marcados la herramienta no existe para el modelo.
 *
 * También está en una sugerencia y en «Pruébalo», donde no sale nada: quien atiende ve qué archivo va con la respuesta y lo manda
 * él. En un seguimiento no: nadie pidió nada.
 */
final class SendFileTools
{
    public const NAME = 'send_file';

    /** Cuántos salen con una respuesta. */
    public const MAX = 2;

    /** Cuántas veces en un día le llega el mismo a la misma persona, aunque lo pida: más es una vuelta sin fin. */
    private const TIMES_A_DAY = 3;

    /** Lo que se le pide cuando dijo que mandaba un archivo y no lo mandó. */
    public const CORRECTION = 'Dices que mandas un archivo, pero no lo mandaste: la persona se quedaría esperándolo. Si le sirve, llama a send_file con el archivo de la lista y vuelve a escribir tu respuesta; si no, quita esa parte.';

    /** «Te envío», «aquí va», «te lo adjunto» (sin tildes, en minúsculas): lo que afirma que algo sale con el mensaje. */
    private const SENDS = '/\b(?:te|le|les)\s+(?:(?:lo|la|los|las)\s+)?(?:envio|mando|comparto|adjunto|paso|enviamos|mandamos|compartimos|adjuntamos)\b'
        .'|\baqui\s+(?:(?:te|le|les)\s+)?(?:(?:lo|la|los|las)\s+)?(?:va|van|envio|mando|comparto|adjunto)\b|\badjunt[oa]s?\b/';

    /** Lo ofrece, lo pregunta, lo hará otra persona o da los datos ahí mismo («te comparto el menú: bandeja paisa y sancocho»). */
    private const MAYBE = '/[?:]|\b(?:puedo|puede|podemos|podria\w*|quieres|quiere|gustas?|prefieres|prefiere|si\s+(?:te|le|lo|la)|cuando|equipo|asesor\w*|companer\w*|alguien)\b/';

    /** @return list<AiTool> */
    public function for(AgentRun $run): array
    {
        if (! $run->sendsFiles || ! $run->settings->allowsTool(self::NAME) || (! $run->isTest && ($run->conversation === null || $run->contact === null))) {
            return [];
        }
        $run->sendableFiles = SendableFiles::all($run->workspace->id);
        if ($run->sendableFiles === []) {
            return [];
        }

        return [new AiTool(self::NAME,
            "Le manda a la persona uno de estos archivos del negocio por este mismo chat, justo después de tu respuesta:\n".implode("\n", self::lines($run, true))."\n"
                .'Úsala cuando lo pida o cuando pase lo que dice «Cuándo», sin preguntarle antes si lo quiere. Si lo que pide no está en la lista, no lo ofrezcas ni digas que lo mandas.',
            ['type' => 'object', 'properties' => (object) [
                'file' => ['type' => 'string', 'enum' => array_map(fn (SendableFile $f): string => $f->id, $run->sendableFiles), 'description' => 'El id del archivo, tal cual está en la lista'],
                'again' => ['type' => ['boolean', 'null'], 'description' => 'true solo si ya se lo mandaste y dice que no le llegó o lo vuelve a pedir'],
            ], 'required' => ['file', 'again'], 'additionalProperties' => false],
            fn (array $in): array => $this->choose($run, (string) ($in['file'] ?? ''), ($in['again'] ?? null) === true))];
    }

    /** Los archivos como hechos del turno (`ReplyGuard`): el «2027» de «Lista de precios 2027» no es un precio inventado. Sin el id, que trae cifras al azar. */
    public static function facts(AgentRun $run): string
    {
        return implode("\n", self::lines($run, false));
    }

    /**
     * ¿Dice que manda uno de los archivos y no lo mandó? Solo mira las frases que lo afirman y lo nombran: ofrecerlo, preguntar o dar
     * los datos ahí mismo («te comparto los precios», con una lista o con los valores) no es mandar un archivo.
     */
    public static function claims(AgentRun $run, string $reply): bool
    {
        if ($run->sendableFiles === [] || $run->files !== [] || $run->productPhotos !== [] || preg_match('~https?://|\$\s?\d|\d[.,]\d{3}|^\s*(?:-|\d+[.)])\s~mu', $reply) === 1) {
            return false;
        }
        $named = array_merge(['archivo', 'pdf', 'documento'], ...array_map(fn (SendableFile $f): array => self::words($f->label), $run->sendableFiles));
        $words = array_filter($named, fn (string $w): bool => strlen($w) >= 3 && ! ctype_digit($w) && ! in_array($w, ['para', 'por', 'con', 'los', 'las', 'del', 'una'], true));
        foreach (preg_split('/(?<=[.!?])\s+|\n+/u', $reply) ?: [] as $sentence) {
            $plain = Str::lower(Str::ascii($sentence));
            $said = self::words($sentence);
            if (preg_match(self::SENDS, $plain) === 1 && preg_match(self::MAYBE, $plain) !== 1 && array_intersect($said, $words) !== []
                && array_diff(array_filter($said, fn (string $w): bool => preg_match('/\d/', $w) === 1), $named) === []) {
                return true;
            }
        }

        return false;
    }

    /** Mandó el archivo y no escribió nada: el archivo es la respuesta, con esta frase. */
    public static function withoutWords(AgentRun $run): string
    {
        $names = array_map(fn (array $f): string => (string) pathinfo($f['name'], PATHINFO_FILENAME), array_values($run->files));

        return count($names) > 1 ? __('Aquí van :first y :second.', ['first' => $names[0], 'second' => $names[1]]) : __('Aquí va :file.', ['file' => $names[0] ?? '']);
    }

    /** @return array<string, mixed> */
    private function choose(AgentRun $run, string $id, bool $again): array
    {
        // Siempre se vuelve a mirar: quitarle la marca, borrarlo o reemplazarlo se nota aunque la conversación ya hubiera empezado.
        $file = SendableFiles::find($run->workspace->id, $id);
        if ($file === null) {
            return ['ok' => false, 'note' => 'Ese archivo no se puede mandar. No digas que lo mandas: responde con lo que sabes o di que alguien del equipo se lo comparte.'];
        }
        if (! isset($run->files[$file->id])) {
            if (count($run->files) >= self::MAX) {
                return ['ok' => false, 'file' => $file->name, 'note' => 'Con esta respuesta ya van '.self::MAX.' archivos. Este no sale: ofrécelo para el siguiente mensaje.'];
            }
            $times = SentFiles::times(SentFiles::for($run), $file);
            if ($times > 0 && (! $again || $times >= self::TIMES_A_DAY)) {
                return ['ok' => false, 'already_sent' => true, 'file' => $file->name, 'note' => $times >= self::TIMES_A_DAY
                    ? 'Ya se lo mandaste varias veces hoy. Si dice que no le llega, pasa el chat al equipo.'
                    : 'Ya se lo mandaste en este chat hace poco: dile que lo tiene más arriba. Solo si dice que no le llegó o lo vuelve a pedir, llama otra vez con again en true.'];
            }
            $run->files[$file->id] = ['source' => $file->id, 'name' => $file->name, 'status' => 'pending'];
        }

        return array_filter(['ok' => true, 'file' => $file->name, 'about' => $file->about,
            'note' => 'Sale justo después de tu respuesta. Dilo en pocas palabras, sin escribir un enlace, y contesta también lo demás que te preguntó.'], fn (mixed $v): bool => $v !== null);
    }

    /** @return list<string> */
    private static function lines(AgentRun $run, bool $ids): array
    {
        $clean = fn (string $text, int $max): string => Str::limit(trim((string) preg_replace('/\s+/u', ' ', $text)), $max, '…');

        return array_map(fn (SendableFile $f): string => '- '.($ids ? $f->id.': ' : '').($f->kind === 'image' ? 'foto ' : '')."«{$f->label}»"
            .($f->when !== null ? '. Cuándo: '.$clean($f->when, 200) : '').($f->about !== null ? '. Trae: '.$clean($f->about, 160) : ''), $run->sendableFiles);
    }

    /** @return list<string> sin tildes y en minúsculas */
    private static function words(string $text): array
    {
        return array_values(array_filter(preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($text))) ?: []));
    }
}
