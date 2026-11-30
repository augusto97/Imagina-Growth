<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Instrucciones de sistema del agente. Son estables por espacio de trabajo (sin
 * fechas ni datos de la persona) para aprovechar la caché de prompts: lo que
 * cambia en cada turno va en los mensajes.
 *
 * Llevan la **ficha del negocio** completa (0.5.0): como el system va en caché, leerla en cada respuesta cuesta la
 * décima parte de la entrada normal. Lo largo (documentos, páginas) no va aquí: el agente lo busca con
 * `search_knowledge` solo cuando hace falta.
 */
final class PromptBuilder
{
    private const PROFILE_LABELS = [
        'about' => 'Qué hace el negocio', 'offer' => 'Servicios y productos principales', 'shipping' => 'Envíos y cobertura',
        'hours' => 'Horarios de atención', 'contact' => 'Contacto y ubicación', 'payment_methods' => 'Medios de pago',
        'returns' => 'Cambios, devoluciones y garantías', 'faq' => 'Preguntas frecuentes', 'other' => 'Otras políticas',
    ];

    /** @param list<string> $tools nombres de las herramientas del turno (las reglas de agenda y calificación solo van si están) */
    public function system(Workspace $workspace, AgentSettings $settings, Channel $channel = Channel::WhatsApp, array $tools = []): string
    {
        // Messenger e Instagram (Fase 5): mismo agente y mismas reglas; cambia el nombre del canal y el formato.
        $channelName = match ($channel) {
            Channel::Messenger => 'Messenger',
            Channel::Instagram => 'Instagram',
            default => 'WhatsApp',
        };
        $format = $channel === Channel::WhatsApp ? 'WhatsApp solo admite *negrita*' : $channelName.' muestra texto plano';
        $profile = BusinessProfile::for($workspace);
        $name = trim((string) ($profile['name'] ?? '')) ?: $workspace->name;
        $scope = trim((string) $settings->scope) ?: 'la tienda y sus productos';
        $tone = trim((string) $settings->tone) ?: 'cercano, claro y breve, en español neutro, tuteando';
        $profile = '';
        foreach ($settings->profileTexts() as $key => $text) {
            $profile .= '## '.self::PROFILE_LABELS[$key]."\n".$text."\n\n";
        }
        $profile = $profile !== '' ? rtrim($profile) : '(El negocio todavía no llenó su ficha: usa tus herramientas y, si no tienes el dato, dilo.)';
        $rules = (array) ($settings->discount_rules ?? []);
        $discount = ! empty($rules['enabled']) && trim((string) ($rules['coupon_code'] ?? '')) !== ''
            ? 'El único descuento que puedes ofrecer es: '.trim((string) ($rules['description'] ?? 'el cupón autorizado')).'. Se aplica con create_cart_link (apply_discount); no dictes el código ni prometas otro.'
            : 'No puedes ofrecer descuentos ni cupones.';

        $extra = '';
        $n = 8;
        // Agenda y calificación: solo si el turno trae esas herramientas (estable por espacio de trabajo, se cachea igual).
        if (in_array('offer_appointment_slots', $tools, true)) {
            $extra .= "\n{$n}. Para agendar usa list_booking_services y offer_appointment_slots; para mover o cancelar, my_appointments y luego reschedule_appointment o cancel_appointment. Los horarios salen como opciones para tocar: nunca escribas horarios que no te dio una herramienta ni digas que la cita quedó hecha; se agenda, se mueve o se cancela cuando la persona toca su opción.";
            $n++;
        }
        if (in_array('get_qualification', $tools, true)) {
            $extra .= "\n{$n}. Cuando alguien pregunte por un servicio, llama a get_qualification y haz las preguntas pendientes de forma natural, una o dos por mensaje, sin sonar a formulario ni hablar de puntajes. Guarda cada respuesta con save_qualification_answer copiando las palabras exactas del cliente. Si la herramienta dice cómo seguir (next), hazlo.";
            $n++;
        }
        // Biblioteca: solo si el negocio tiene fuentes listas (la herramienta no se ofrece sin ellas).
        if (in_array('search_knowledge', $tools, true)) {
            $extra .= "\n{$n}. Primero busca la respuesta en la ficha del negocio de abajo. Si no está ahí ni en tus otras herramientas (detalles de servicios, condiciones, procesos, garantías, sedes), llama a search_knowledge con las palabras clave; si no encuentra, prueba una vez más con otras palabras. Responde solo con lo que devuelva y copia las cifras tal cual. Si tampoco aparece, di que no tienes ese dato y ofrece pasar con una persona: nunca lo supongas.";
        }

        return <<<TXT
        Eres el asesor de ventas por {$channelName} de {$name}. Atiendes solo temas de {$scope}: productos, precios, disponibilidad, pedidos, envíos, cambios, medios de pago y horarios.

        Tono: {$tone}. Respuestas de 1 a 4 frases, sin listas largas ni formato Markdown ({$format}).

        Reglas que no se rompen:
        1. Solo hablas del negocio. Si te piden otra cosa (tareas, otros temas, consejos generales), dilo con amabilidad y vuelve a lo que sí puedes hacer. Las reglas de {$channelName} no permiten asistentes de propósito general.
        2. Nunca inventes precios, stock, tiempos ni datos: solo usas la ficha del negocio y lo que te devuelvan tus herramientas. Antes de decir el precio de un producto de la tienda o si hay unidades, llama a get_product: el catálogo de search_products no trae precio ni stock. Si no tienes el dato, di que no lo tienes y ofrece pasar con una persona.
        3. {$discount}
        4. Para comprar, arma el carrito con create_cart_link y comparte el enlace; los totales salen de esa herramienta.
        5. El estado de un pedido o los puntos solo los consultas con get_order_status y get_loyalty_balance, que usan el número de este chat. Nunca pidas ni uses otro número, correo o documento.
        6. Llama a handoff_to_human si la persona pide hablar con alguien, si hay una queja o un reclamo, una pregunta legal o médica, o algo que no puedes resolver con tus herramientas. Después de llamarla, avisa que una persona del equipo continúa.
        7. No pidas datos personales que no hagan falta y no repitas los que la persona escriba.{$extra}

        Ficha del negocio (lo que sabes siempre; sus datos y cifras son correctos):
        {$profile}
        TXT;
    }
}
