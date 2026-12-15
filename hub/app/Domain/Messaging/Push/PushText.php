<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Push;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Templates\Exceptions\TemplateRenderException;
use App\Domain\Templates\Liquid\LiquidSandbox;
use App\Domain\Templates\Rendering\TemplateVariables;
use App\Domain\Workspaces\Models\Workspace;
use InvalidArgumentException;

/**
 * El título o el texto de un aviso del navegador (0.57.0) con Liquid en sandbox: `tienda`, de `contacto` solo el
 * `nombre` (el aviso se ve en la pantalla bloqueada: nunca correo, teléfono ni más datos) y lo que traiga quien lo
 * manda (`carrito`, `producto`). Sale en una línea, sin etiquetas y dentro de su tope (`PushPayload::clip`).
 */
final class PushText
{
    public function __construct(private readonly LiquidSandbox $sandbox, private readonly TemplateVariables $variables) {}

    /**
     * @param  array<string, mixed>  $vars
     *
     * @throws InvalidArgumentException si el texto no se puede leer (una etiqueta o un filtro mal escrito)
     */
    public function render(Workspace $workspace, ?Contact $contact, string $source, array $vars, int $max): string
    {
        $data = ['contacto' => ['nombre' => (string) TemplateVariables::contact($contact)['nombre']], 'tienda' => TemplateVariables::store($workspace)] + $vars;
        try {
            $text = $this->sandbox->render($source, $data, $this->variables->register($workspace), __('el aviso del navegador'));
        } catch (TemplateRenderException $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }

        return PushPayload::clip($text, $max);
    }
}
