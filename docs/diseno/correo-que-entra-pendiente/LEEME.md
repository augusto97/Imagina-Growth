# 0.96.0 «El correo que entra»: en qué quedó

En pausa desde el 25 de diciembre de 2026, por decisión del dueño. Nada de esto está publicado. El diseño es `docs/diseno/correo-que-entra.md`.

| Parte | Estado |
|---|---|
| Contrato común (tablas, eventos, permisos) | Hecho |
| A. Recibir los correos y conectar una dirección | Hecha y con pruebas, contra un servicio de correo simulado (`notas-parte-a.md`) |
| B. Leer y responder desde la bandeja, con ayuda de la IA | Sin empezar (`PARTE-B.md`) |
| C. Avisos de pago del banco | Sin empezar (`PARTE-C.md`) |

## Para retomarla

1. **Unir la 0.95.0 publicada.** Esta rama salió antes de su última parte. Un ensayo del contrato con la 0.95.0 dio choques en `docs/modelo-de-datos.md`,
   `RetentionPurgeCommand.php`, `PromptBuilder.php`, `OutboundMessage.php`, `DefaultMessageDispatcher.php` y `PurgeClosedWorkspace.php`; con la parte A
   puede haber más.
2. **Probar la parte A con cuentas reales** antes de construir el resto: el mensaje de confirmación de Gmail, si a Amazon le basta el dominio principal
   comprobado, cómo marca el spam y el envío de 25 MB desde Cloudflare.
3. **Validar el Caddyfile** con `caddy validate`: aquí no se pudo. La plantilla anterior quedó en `infra/caddy/history/0.95.0.Caddyfile`; hay que compararla
   con la de la 0.95.0 publicada.
4. Construir la B y la C, unir, documentar y publicar. Las migraciones siguen el bloque `2027_11_27_96XXXX`.

El archivo `VERSION` de esta rama dice 0.84.0 porque aquí nunca se cambió: al unir, manda el de la rama de trabajo. Esta carpeta se borra al publicar.
