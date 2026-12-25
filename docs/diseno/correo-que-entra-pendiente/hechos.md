# Hechos con fuente para la 0.96.0 (leídos el 24 de diciembre de 2026)

La única fuente. Lo que dice «sin confirmar» se comprueba con un correo real antes de afirmarlo en la pantalla.

## Recibir con Amazon SES (el camino elegido: la plataforma ya usa SES)

- **Regiones** (https://docs.aws.amazon.com/general/latest/gr/ses.html, «Email Receiving endpoints»): us-east-1, us-east-2, us-west-1, us-west-2, af-south-1, ap-southeast-3, ap-south-1, ap-northeast-3, ap-northeast-2, ap-southeast-1, ap-southeast-2, ap-northeast-1, ca-central-1, eu-central-1, eu-west-1, eu-west-2, eu-south-1, eu-west-3, eu-north-1, il-central-1, me-south-1, sa-east-1. En otra región no se recibe.
- **MX** (https://docs.aws.amazon.com/ses/latest/dg/receiving-email-mx-record.html): `10 inbound-smtp.<región>.amazonaws.com` sobre el dominio que recibe.
- **Reglas:** hace falta un «receipt rule set» **activo** en esa región; solo hay uno activo por región (si la cuenta ya tiene otro activo se le agrega la regla, **nunca** se reemplaza). La condición de destinatario puede ser el dominio entero (https://docs.aws.amazon.com/ses/latest/dg/receiving-email-receipt-rules-console-walkthrough.html). Todo lo que usa la regla va en la misma región que SES, menos el bucket de S3 (https://docs.aws.amazon.com/ses/latest/DeveloperGuide/regions.html).
- **Tamaño:** por SNS hasta 150 KB (más grande, rebota: https://docs.aws.amazon.com/ses/latest/dg/receiving-email-action-sns.html); por S3 hasta 40 MB (https://docs.aws.amazon.com/ses/latest/dg/receiving-email-action-s3.html). Por eso: **S3 + aviso por SNS**. Sin cifrado KMS del cliente (solo lo descifran los SDK de Java y Ruby).
- **Veredictos** en la notificación, dentro de `receipt` (https://docs.aws.amazon.com/ses/latest/dg/receiving-email-notifications-contents.html): `spamVerdict`, `virusVerdict`, `spfVerdict`, `dkimVerdict`, `dmarcVerdict`, cada uno con `status` PASS, FAIL, GRAY o PROCESSING_FAILED; `mail.source`, `mail.destination`, `mail.messageId` (= la clave del objeto en S3), `mail.commonHeaders`.
- **Qué dominio firmó** (`Authentication-Results: amazonses.com; … dkim=pass header.i=@…`): sin confirmar en la documentación; se comprueba con un correo real. Mientras tanto, `dkimVerdict` solo no dice quién firmó: el cruce de pagos exige las dos cosas.
- La librería `aws/aws-sdk-php` ya está (SesClientFactory). `SnsMessageVerifier` ya valida la firma de SNS.

## Recibir con Cloudflare (la otra puerta, para quien no usa SES)

- (https://developers.cloudflare.com/email-routing/setup/subdomains/, …/email-routing-addresses/, …/email-workers/, …/limits/, …/postmaster/)
- El **catch-all solo existe en el dominio raíz**, no en subdominios. En un subdominio, una regla literal (`entra@…`) con la opción de subdirecciones «+» recibe `entra+loquesea@…` y conserva lo que va después del «+» en `message.to`. 200 reglas por dominio.
- Un Worker recibe `email(message, env, ctx)`: `message.from`, `message.to`, `message.headers`, `message.raw` (el correo entero, se lee una vez) y `message.rawSize`. Hasta 25 MiB.
- Rechaza los que no pasan SPF **ni** DKIM, y los que no pasan el DMARC de su dominio. Antepone `Authentication-Results`; el bueno es el **primero** y su autor es `mx.cloudflare.net`.
- Si el Worker lanza un error, el que manda recibe un 4xx y reintenta.
- Mandar el correo crudo con `fetch` no sale en un ejemplo de su documentación (sin confirmar; se prueba).

## Reenviar desde el buzón del negocio

- **Gmail** (https://support.google.com/mail/answer/10957): Configuración → «Ver todos los ajustes» → **Reenvío y correo POP/IMAP** → «Añadir una dirección de reenvío» → escribirla → Siguiente → Continuar → Aceptar. Gmail manda un **mensaje de verificación a esa dirección** (con enlace y código): lo recibimos nosotros y hay que mostrárselo. Después: «Reenviar una copia del correo entrante a…» → «conservar la copia de Gmail en Recibidos» → Guardar cambios. Solo algunos: un **filtro** con «Reenviarlo a». El reenvío automático **no** incluye el spam.
- **Google Workspace** (https://support.google.com/a/answer/14724207, https://support.google.com/a/answer/2491924): el administrador puede tener apagado el reenvío automático.
- **Outlook** (https://support.microsoft.com/en-us/office/turn-on-automatic-forwarding-in-outlook-7f2670a1-7fff-4475-8a3c-5822d63b0c8e): Configuración → Correo → **Reenvío** → «Habilitar reenvío» → la dirección → Guardar. En Outlook.com: Configuración → Correo → «Reenvío e IMAP».
- **Microsoft 365** (https://learn.microsoft.com/en-us/defender-office-365/outbound-spam-policies-external-email-forwarding): por defecto las organizaciones nuevas **bloquean** el reenvío hacia afuera; el que manda recibe `5.7.520 Access denied, Your organization does not allow external forwarding`. Lo permite quien administra, en la política de correo saliente («On - Forwarding is enabled»).

## Mandar con SES un correo ya armado (leído el 24 de diciembre de 2026)

https://docs.aws.amazon.com/ses/latest/dg/header-fields.html y https://docs.aws.amazon.com/ses/latest/dg/mime-types.html

- **`Message-ID` y `Date`: SES los cambia por los suyos** («If you provide a Message-ID header, Amazon SES overrides the header with its own value»). Por eso el hilo no se arma con el que ponemos: `MailReply` guarda lo que se mandó y `MailThread` reconoce la respuesta por `In-Reply-To`/`References` del cliente, por la dirección con subdirección y por el asunto.
- **Sin confirmar:** la forma del `Message-ID` que pone SES y si es el `MessageId` que devuelve la API con `@<región>.amazonses.com` (en la práctica se ve `<MessageId@email.amazonses.com>` en us-east-1 y `<MessageId@<región>.amazonses.com>` en las demás). Se comprueba con un correo real; el código no depende solo de eso.
- `In-Reply-To` y `References` se mandan; solo dicen que no pueden salir más de una vez.
- 40 MB por correo ya codificado y 500 partes como mucho.
- Adjuntos que SES rechaza por su terminación: .ade .adp .app .asp .bas .bat .cer .chm .cmd .com .cpl .crt .csh .der .exe .fxp .gadget .hlp .hta .inf .ins .isp .its .js .jse .ksh .lib .lnk .mad .maf .mag .mam .maq .mar .mas .mat .mau .mav .maw .mda .mdb .mde .mdt .mdw .mdz .msc .msh .msh1 .msh2 .mshxml .msh1xml .msh2xml .msi .msp .mst .ops .pcd .pif .plg .prf .prg .reg .scf .scr .sct .shb .shs .sys .ps1 .ps1xml .ps2 .ps2xml .psc1 .psc2 .tmp .url .vb .vbe .vbs .vps .vsmacros .vss .vst .vsw .vxd .ws .wsc .wsf .wsh .xnk (de `.mad` a `.mde` y de `.msh` a `.ops` la lista es la publicada; se escribe la que diga la página al programarla).
