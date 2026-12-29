# Copias de seguridad y vigilancia

Contrato: `docs/despliegue.md` §6. Todo corre con systemd en el servidor, sin Docker.

| Tarea | Unidad | Cuándo | Qué hace |
|---|---|---|---|
| Copia de MariaDB | `growth-backup-mariadb.timer` | 03:15 UTC | `mariadb-backup --backup` y `--prepare`, comprimida con zstd, más los binlogs cerrados (recuperar a un punto en el tiempo); manifiesto con conteos; sube con rclone. Después, los archivos de la app (`shared/storage/app`: fotos y documentos de la bandeja, reseñas, landing, «Lo que sabe», PDF, logos) a `files/current`, solo lo nuevo o cambiado; lo borrado o reemplazado queda en `files/deleted/<copia>` los días de conservación. Con un destino cifrado sube también, en `config/<copia>.tar.zst`, las **llaves que abren los datos** (0.84.0) |
| Copia de ClickHouse | `growth-backup-clickhouse.timer` | 03:45 UTC | `BACKUP DATABASE` nativo: completa los domingos (o si no hay ninguna), incremental sobre la última completa los demás días; manifiesto; sube con rclone |
| Prueba de restauración | `growth-backup-verify.timer` | domingos 05:00 UTC | baja la última copia, la restaura en una instancia temporal de MariaDB (127.0.0.1:3307) y en la base temporal `growth_restore_check` de ClickHouse, compara con el manifiesto, abre un dato cifrado con las llaves de esa copia (0.84.0) y borra todo |
| Vigilancia | `growth-monitor.timer` | cada minuto | `growth:monitor --ping`: salud, atraso de los streams de Redis, Horizon y colas; avisa a Better Stack solo de lo que está bien |

**Volver a una copia:** `sudo growth-restore restaurar <COPIA>`; el panel (Plataforma → Copias de seguridad → «Volver a una copia») muestra
cuáles hay y da el comando listo. Guarda lo de antes para poder deshacerlo (`docs/despliegue.md` §6.2, `RESTAURACION.md`).

Los scripts (`growth-backup-mariadb`, `growth-backup-clickhouse`, `growth-backup-verify`, el despachador del
panel `growth-backup-dispatch` y su librería `growth-backup-lib.sh`) se instalan como root en
`/usr/local/lib/growth/backup/`. La configuración está en `/etc/growth/backup.conf` (la escribe el panel; plantilla:
`backup.conf.example`) y las credenciales de ClickHouse, en el `.env` de la app o en `backup.conf`. Las copias quedan
en `/var/lib/growth-backups/{mariadb,clickhouse}` antes de subirse.

Cada copia avisa a su heartbeat de Better Stack al terminar bien y a `<url>/fail` si falla (también por un error
de configuración). Sin URL, no avisa. Además deja su resultado para el panel en
`/opt/growth/shared/state/backup-job-<tarea>.json` (estado, fecha, copia, tamaño y, si falló, el motivo; sin secretos).

## Las llaves de los datos (0.84.0)

Los nombres, correos y teléfonos van cifrados en la base con `APP_KEY`, y se buscan con `IGR_BLIND_INDEX_KEY`. Las dos están solo en
`/opt/growth/shared/.env`: sin ellas una copia se restaura, pero nadie la puede leer. Por eso, cada noche:

- **Destino cifrado** (el del panel, o cualquier remoto `crypt` hecho a mano): sube `config/<copia>.tar.zst` con el `.env` completo,
  la configuración de `/etc/growth` y las llaves del conector MCP, cifrado con la frase como el resto. Se conserva los mismos
  días que la copia de la base. Lo único que hay que guardar fuera del servidor es la **frase de cifrado**.
- **Destino sin cifrar** (un remoto puesto a mano que no es `crypt`): no se suben, y el panel lo dice con los pasos. Guárdalas tú:
  `sudo grep -E '^(APP_KEY|IGR_BLIND_INDEX_KEY)=' /opt/growth/shared/.env` y pega las dos líneas en el gestor de contraseñas.

La prueba de los domingos baja la copia y sus llaves, y abre un correo o un teléfono cifrado: si puede, el panel dice «Esta copia
se puede leer» con la fecha; si no, avisa por correo a quien administra la plataforma. Las llaves nunca salen en un registro, en
el estado que lee el panel ni en una línea de comandos.

## Configurar desde el panel (recomendado, sin consola)

Plataforma → **Copias de seguridad** (superadmin con 2FA). Contrato: `docs/despliegue.md` §6.1.

Desde la 0.80.0 se elige primero a dónde van las copias. Los tres destinos guardan lo mismo, cifrado con la misma frase:

| Destino | Conviene si… |
|---|---|
| Storage Box de Hetzner u otro servidor SFTP | tu servidor ya está en Hetzner: es lo más simple |
| Amazon S3 y compatibles | quieres que nadie pueda borrar las copias, ni entrando al servidor (versiones) |
| Google Drive | ya pagas espacio en Google y quieres empezar sin abrir otra cuenta |

Al cambiar de destino, las copias anteriores se quedan donde estaban (bórralas tú cuando ya no las necesites) y la primera
en el nuevo va completa. Si las copias pasan a otro proveedor, revisa «Proveedor de los servidores» en Plataforma →
Ajustes → Páginas legales: la política de privacidad nombra dónde se guardan los datos.

### Storage Box de Hetzner u otro SFTP

1. En la consola de Hetzner, en el Storage Box: activa **SSH** y el acceso desde afuera (*External reachability*) y,
   si quieres, crea una subcuenta solo para estas copias. Anota el servidor (`uXXXXXX.your-storagebox.de`) y el
   usuario (`uXXXXXX` o `uXXXXXX-subY`).
2. En el panel, completa el destino: servidor, usuario, puerto **23** y carpeta; elige **Llave SSH** (recomendado) o
   contraseña; escribe o genera la **frase de cifrado** y **guárdala en el gestor de contraseñas del equipo** (sin
   ella las copias no se pueden leer, ni siquiera desde el Storage Box); los días a conservar y, si quieres, los
   heartbeats de Better Stack. «Guardar destino» pide tu contraseña del panel.
3. Con llave SSH, el servidor la genera una sola vez y el panel muestra la pública. Agrégala al Storage Box con
   «Instalar la llave con la contraseña» (el servidor entra una vez con la contraseña del Storage Box, agrega la llave
   a `.ssh/authorized_keys` sin borrar las otras y prueba; la contraseña no se guarda) o pégala tú en la consola de
   Hetzner o en `.ssh/authorized_keys`.
4. «Probar conexión» crea la carpeta, escribe un archivo pequeño cifrado y lo borra; si falla, dice por qué en
   palabras (servidor que no existe, puerto cerrado, llave no aceptada, identidad cambiada, carpeta sin permiso…).
5. «Hacer una copia ahora» corre la de MariaDB y después la de ClickHouse; la pantalla muestra el resultado de cada
   una, la última prueba de restauración y el próximo horario.

**Que una intrusión no borre las copias (Storage Box; 0.67.0, F12).** La llave del Storage Box vive en el servidor: quien tome root
puede borrar lo que subió. En la consola de Hetzner, en el Storage Box:
1. **Snapshots → Automatic snapshots:** encender, diario, conservar 14 a 30. Las instantáneas no se pueden borrar por
   SSH/SFTP, solo desde la consola de Hetzner.
2. **Sub-accounts:** usar una subcuenta solo para estas copias, limitada a su carpeta, con **SSH** y sin Samba,
   WebDAV ni FTP; en el panel, el usuario `uXXXXXX-subY`.
3. **Usage alert:** encender el aviso de uso (p. ej. al 80 %).

### Amazon S3 y compatibles (0.80.0)

En los ocho servicios se crea **un bucket privado solo para las copias** y **una clave limitada a ese bucket**. En el panel
van el servicio, el bucket, la carpeta, la región (o el ID de la cuenta, en R2) y las dos claves.

**Amazon S3** (el que mejor protege las copias):
1. **S3 → Create bucket:** nombre, región (p. ej. `us-east-1`), *Block all public access* encendido y
   **Bucket Versioning → Enable**.
2. **S3 → el bucket → Management → Create lifecycle rule**, para todo el bucket: borrar del todo las versiones que ya no son
   la actual (*noncurrent versions*) a los **30 días** y las subidas a medias (*incomplete multipart uploads*) a los 7. Sin
   esta regla, lo que la plataforma borra se queda guardado para siempre y se sigue pagando.
3. **IAM → Users → Create user**, sin acceso a la consola, con esta política (cambia `MI-BUCKET`). No lleva
   `s3:DeleteObjectVersion` ni permisos sobre la configuración del bucket: con esta clave se puede «borrar» una copia, pero
   su versión queda 30 días y se recupera desde la consola de Amazon.
   ```json
   {"Version": "2012-10-17", "Statement": [
     {"Effect": "Allow", "Action": ["s3:ListBucket"], "Resource": "arn:aws:s3:::MI-BUCKET"},
     {"Effect": "Allow", "Action": ["s3:GetObject", "s3:PutObject", "s3:PutObjectAcl", "s3:DeleteObject",
      "s3:AbortMultipartUpload"], "Resource": "arn:aws:s3:::MI-BUCKET/*"}]}
   ```
4. En el usuario, **Security credentials → Create access key**: la clave de acceso y la secreta van en el panel.

No uses *Object Lock* con retención por defecto: Amazon exige entonces un `Content-MD5` en cada subida y el rclone 1.60 de
Ubuntu 24.04 puede no mandarlo en los archivos grandes. Las versiones con esta clave dan la misma protección.

**Cloudflare R2:**
1. **R2 → Create bucket.** El **ID de la cuenta** está en la página de R2 (*Account Details*).
2. **R2 → API Tokens → Manage → Create API token:** permiso **Object Read & Write**, limitado a ese bucket. Al crearlo salen
   el *Access Key ID* y el *Secret Access Key*.
3. R2 no guarda versiones. Tiene **Bucket locks** (Settings del bucket), que impiden borrar o cambiar por un tiempo, pero no
   sirven sobre toda la carpeta: la prueba de conexión borra su archivo, la retención borra las copias viejas y los archivos
   de la app se actualizan en `files/current`. Como los nombres van cifrados, tampoco es práctico elegir una parte. Si
   quieres esa protección, usa un servicio con versiones.

**Los demás:**
- **Backblaze B2:** bucket *Private*; la región sale de su *Endpoint* (`s3.us-east-005.backblazeb2.com` → `us-east-005`).
  *Application Keys*: una clave solo para ese bucket, *Read and Write*. La clave maestra no sirve para S3. B2 guarda las
  versiones anteriores: en *Lifecycle Settings*, conserva las viejas 30 días.
- **Wasabi:** bucket y su región; la clave, en *Access Keys*. Revisa su plazo mínimo de cobro por archivo antes de poner
  pocos días de conservación.
- **DigitalOcean Spaces:** la región está en la dirección (`nyc3`); *Access Keys* limitada a ese bucket, *Read/Write/Delete*.
- **Hetzner Object Storage:** la ubicación (`fsn1`, `nbg1` o `hel1`); las claves, en las credenciales de S3 del proyecto.
- **Google Cloud Storage:** *Settings → Interoperability*, clave HMAC para una cuenta de servicio con permiso sobre ese
  bucket. Necesita rclone 1.63 o más nuevo (`rclone version`; Ubuntu 24.04 trae el 1.60).
- **Otro compatible con S3:** su dirección pública por https y, si la usa, la región.

### Google Drive (0.80.0)

1. La app de Google de la plataforma tiene que estar en Plataforma → Ajustes → Google (la misma de Google Calendar y Google
   Ads; `docs/guia-apps-oauth.md` §2). En Google Cloud: habilita **Google Drive API**, agrega el alcance `drive.file` y deja
   la app **En producción**: en «Prueba» el permiso vence a los 7 días y las copias dejan de salir.
2. En el panel, elige **Google Drive → Conectar Google Drive**, escribe tu contraseña del panel y elige la cuenta en Google.
3. Al volver, revisa la carpeta (por defecto «Imagina Growth – Copias», en «Mi unidad») y **Guardar destino**.

Ten en cuenta:
- La plataforma solo ve lo que ella misma subió (`drive.file`). Los nombres de adentro van cifrados: no los cambies ni los
  muevas.
- El espacio es el de esa cuenta (compartido con Gmail y Fotos) y Google deja subir 750 GB al día.
- **Protege menos que S3 con versiones o un Storage Box con instantáneas:** lo que la plataforma borra se borra del todo,
  sin papelera, y quien entre al servidor puede hacer lo mismo.
- No borres el cliente OAuth de la app: los archivos quedan atados a ese cliente y con otro no se ven (siguen en tu Drive,
  pero la plataforma no los lee).
- Para quitar el permiso: [myaccount.google.com/connections](https://myaccount.google.com/connections). Cambiar de destino en
  el panel lo borra del servidor, pero no de la cuenta de Google.

### Lo que queda en el servidor

Todo de root: `/etc/growth/backup.conf` y `/etc/growth/backup-rclone.conf` (0600: el remoto del destino,
`growth-storagebox`, `growth-s3` o `growth-drive`, y encima `growth-backup` crypt; `GROWTH_BACKUP_REMOTE=growth-backup:growth`) y
`/etc/growth/backup-ssh/` (0700: `id_ed25519` y `known_hosts`). La app nunca puede leerlos.

## Storage Box de Hetzner con rclone, a mano (alternativa)

Sigue funcionando para quien ya lo tenía así: el panel muestra esa configuración, la prueba y lanza copias con ella;
guardar un destino en el panel la reemplaza.

Las copias van **cifradas**: un remoto `sftp` hacia el Storage Box y, encima, un remoto `crypt`. Los nombres de
abajo son ejemplos; las contraseñas no van en el repositorio.

1. En la consola de Hetzner, en el Storage Box: activa **SSH** (puerto **23**) y, si quieres, crea una subcuenta
   solo para estas copias. Anota el usuario (`uXXXXXX` o `uXXXXXX-subY`) y el host (`uXXXXXX.your-storagebox.de`).
2. En el servidor, como root, crea una llave SSH para las copias y agrégala al Storage Box:
   ```bash
   ssh-keygen -t ed25519 -N "" -f /root/.ssh/storagebox
   cat /root/.ssh/storagebox.pub | ssh -p 23 uXXXXXX@uXXXXXX.your-storagebox.de install-ssh-key
   ```
3. `rclone config` (como root) → **New remote**:
   - nombre `storagebox`, tipo `sftp`, host `uXXXXXX.your-storagebox.de`, usuario `uXXXXXX`, puerto `23`,
     `key_file = /root/.ssh/storagebox`, sin contraseña;
   - **New remote** otra vez: nombre `storagebox-crypt`, tipo `crypt`, `remote = storagebox:growth-backups`,
     cifrado de nombres `standard`, y dos contraseñas largas generadas por rclone.
   - **Guarda esas dos contraseñas en el gestor de contraseñas del equipo.** Sin ellas las copias no se pueden
     leer, ni siquiera desde el Storage Box.
4. Prueba: `rclone mkdir storagebox-crypt:growth && rclone lsd storagebox-crypt:` y pon
   `GROWTH_BACKUP_REMOTE=storagebox-crypt:growth` en `/etc/growth/backup.conf`.
5. Corre una vez cada tarea a mano y mira el journal:
   ```bash
   systemctl start growth-backup-mariadb growth-backup-clickhouse growth-backup-verify
   journalctl -u growth-backup-mariadb -u growth-backup-clickhouse -u growth-backup-verify -n 100
   ```

La configuración de rclone queda en `/root/.config/rclone/rclone.conf` (0600). Para un remoto de Google Drive hecho a mano,
en cambio, ponla en `/etc/growth` con `GROWTH_RCLONE_CONFIG`: las unidades ven `/root` en solo lectura y rclone no podría
guardar el permiso renovado.

## Better Stack

- **Monitores de disponibilidad (Uptime → Monitors):** `https://<dominio del panel>/health/ready` (la app, su
  versión y las bases) y `https://<dominio de ingesta>/health` (ingesta y atraso de los streams), cada minuto.
- **Heartbeats (Uptime → Heartbeats)**, con el periodo y la gracia indicados:

  | Heartbeat | Dónde va la URL | Periodo | Gracia |
  |---|---|---|---|
  | Copia de MariaDB | Plataforma → Copias de seguridad (queda en `/etc/growth/backup.conf`) | 1 día | 2 h |
  | Copia de ClickHouse | Plataforma → Copias de seguridad (queda en `/etc/growth/backup.conf`) | 1 día | 2 h |
  | Prueba de restauración | Plataforma → Copias de seguridad (queda en `/etc/growth/backup.conf`) | 7 días | 6 h |
  | Salud (MariaDB, ClickHouse, Redis) | `BETTERSTACK_HEARTBEAT_HEALTH` en `/opt/growth/shared/.env` | 1 min | 3 min |
  | Streams de ingesta al día | `BETTERSTACK_HEARTBEAT_STREAMS` en `/opt/growth/shared/.env` | 1 min | 5 min |
  | Horizon y colas | `BETTERSTACK_HEARTBEAT_QUEUES` en `/opt/growth/shared/.env` | 1 min | 5 min |

- Umbrales de `growth:monitor` (en el `.env`): `GROWTH_MONITOR_MAX_STREAM_LAG` (5000 eventos sin procesar),
  `GROWTH_MONITOR_MAX_STREAM_AGE` (120 s para el más viejo) y `GROWTH_MONITOR_MAX_QUEUE_BACKLOG` (10000 trabajos).
- Para ver lo que midió: `journalctl -u growth-monitor -n 5` (una línea JSON por minuto) o
  `growth-php /opt/growth/current/hub/artisan growth:monitor` a mano.

## Pruebas

`bash infra/tests/backup/run.sh` prueba los tres scripts con comandos falsos (sin bases reales): copia y subida,
fallas con aviso a `/fail` y sin basura, retención, la prueba de restauración (también cuando un conteo no
coincide o la instancia temporal no arranca), el resultado para el panel (sin secretos, sin seguir symlinks) y el
lector de `.env` con valores raros. Al final corre `infra/tests/backup/dispatch.sh`: el despachador del panel con
rclone, ssh-keygen, ssh-keyscan y systemctl falsos (pedidos válidos e inválidos, symlinks, carpetas y FIFO, archivos
0600, la llave generada una sola vez, los tres destinos, el estado sin secretos, los errores en palabras, copia ahora,
instalar la llave y el candado). Corre en el CI (job `backup-scripts`) junto con shellcheck.
