# Despliegue nativo (systemd, versiones en zip y actualización desde el panel)

> Contrato del despliegue de producción del hub. Reemplaza a Docker Compose: el hub corre como servicios
> de systemd en un VPS de Ubuntu 24.04 o 26.04 LTS, cada versión es un zip publicado en GitHub Releases y el
> administrador de la plataforma actualiza con un clic. Lo que diga este documento manda sobre los
> scripts de `infra/`; si cambian, se cambia aquí en el mismo commit.

## 1. Componentes y puertos

Todo escucha en `127.0.0.1` salvo Caddy. El firewall (ufw) solo abre SSH, `80/tcp`, `443/tcp` y `443/udp`.

| Servicio (systemd) | Qué corre | Puerto |
|---|---|---|
| `growth-app` | FrankenPHP (`frankenphp run` con `config/frankenphp/Caddyfile`, admin apagado): panel, API, SPA, páginas públicas y lo que puede esperar a otro sistema (0.84.0, §7). Los archivos del build (`/build/assets/*`, con hash en el nombre) salen con `Cache-Control: public, max-age=31536000, immutable` solo si existen (docs/rendimiento.md §4) | 8080 |
| `growth-ingest-api@1`, `@2` | FrankenPHP: ingesta `/v1/*`, los avisos de los proveedores `/webhooks/*` (0.84.0) y lo liviano de `/p/*` (widgets, avisos, puntos, el chat de la web; las páginas públicas de `/p/` —landing, reservas, citas, cotizador, doble opt-in— van a `growth-app` desde la 0.67.0). Atienden también el panel mientras `growth-app` se reinicia (0.84.0) (dos réplicas detrás de Caddy, que las balancea con chequeo en `/up` para no sacarlas si ClickHouse va lento) | 8081, 8082 (`8080 + instancia`) |
| `growth-ingest@1` … `@4` | `artisan igr:ingest:work --shard=<instancia − 1>` | — |
| `growth-horizon` | `artisan horizon`. Al reiniciarlo, los trabajos en curso terminan solos y las colas vuelven en segundos (0.84.0, §5) | — |
| `growth-reverb` | `artisan reverb:start` | 8085 |
| `growth-scheduler` | `artisan schedule:work` | — |
| `growth-edge` | `nft -f /etc/growth/edge.nft` (oneshot, 0.67.0): el tope por IP en 80/443 para lo que no llega de Cloudflare (§7) | — |
| `growth-ml` | uvicorn (`hub/ml`, entorno de `uv`), un proceso (0.7.0: el modelo de vectores de la biblioteca, ~600 MB, vive una vez; se descarga la primera vez a `shared/models`, ~240 MB) y los ajustes de predicciones en procesos hijos (2, o 1 en el perfil pequeño) | 8095 |
| `mariadb` | MariaDB LTS del repositorio oficial: 11.4 en Ubuntu 24.04 y 11.8 en 26.04 (el repositorio no publica 11.4 para 26.04) | 3306 |
| `clickhouse-server` | ClickHouse 25.8 (repositorio oficial, fijado a 25.8.*) | 8123 HTTP, 9000 nativo |
| `redis-server@queue` | Redis del repositorio oficial, fijado por sistema: `7.4.*` en Ubuntu 24.04 (si no, instala Redis 8) y `8.*` en 26.04 (no hay Redis 7 para 26.04); la app usa lo mismo en ambas: colas, streams de ingesta, candados y los contadores de los límites de tasa (base 4, todos con vencimiento; desde la 0.67.0, para que un atacante no los borre llenando la caché). `noeviction` + AOF (`everysec`), sin instantáneas RDB y con `maxmemory` del 20% de la RAM (mínimo 192 MB): lleno, rechaza escrituras y el plugin reintenta, en vez de que el kernel mate procesos; `growth:monitor` avisa al 85%. El worker de ingesta recorta del stream lo ya confirmado. La plantilla `redis-server@.service` es nuestra: el paquete oficial no la trae | 6379 |
| `redis-server@cache` | La misma versión de Redis: caché. `allkeys-lru`, sin persistencia | 6380 |
| `redis-server@sessions` | La misma versión de Redis: sesiones del panel y de los visitantes (desde la 0.67.0; antes iban al de colas y una lluvia de visitas anónimas lo llenaba). `allkeys-lru` + AOF, `maxmemory` del 5 % de la RAM (mínimo 64 MB): lleno, borra las sesiones más viejas en vez de rechazar escrituras. `growth-system` la crea y la arranca al actualizar. Las tres instancias usan un usuario de Redis sin `FLUSHALL`, `SHUTDOWN`, `REPLICAOF`, `MODULE`, `DEBUG`, `MONITOR` ni `ACL` | 6381 |
| `caddy` | Caddy (repositorio oficial), TLS automático y bajo demanda. Su API de administración, solo en el socket `/var/lib/caddy/admin.sock` (0600, de `caddy`; desde la 0.67.0, antes en `localhost:2019`) | 80, 443 |

Todos los servicios `growth-*` tienen `PartOf=growth.target` y `WantedBy=growth.target`; `growth.target` está en
`multi-user.target`. Corren como el usuario sin privilegios `growth` (sin shell de inicio de sesión), con
`WorkingDirectory=/opt/growth/current/hub` y `Restart=always`.

- **PHP:** FrankenPHP y PHP 8.4 ZTS del repositorio oficial de FrankenPHP para Debian y Ubuntu
  (`pkg.henderkes.com`, línea `84`): `frankenphp`, `php-zts-cli` (trae opcache, pcntl, sockets, sodium, exif,
  mbstring…), `php-zts-pdo-mysql`, `php-zts-mysqlnd`, `php-zts-redis`, `php-zts-intl`, `php-zts-zip`,
  `php-zts-gd`, `php-zts-gmp` y `php-zts-bcmath`. Ajustes en `/etc/php-zts/conf.d/90-growth.ini` (los de la
  imagen anterior: memoria 512M, opcache con `validate_timestamps=0`, zona UTC…).
- **`/usr/local/bin/growth-php`:** el PHP de línea de comandos para todo (unidades y scripts). Lo crea
  `install.sh` apuntando a `/usr/bin/php-zts` (configuración en `/etc/php-zts/`). El paquete `frankenphp` trae su
  propio `frankenphp.service` en 80/443: el instalador lo desactiva y lo enmascara.
- **Python:** `uv` (instalador oficial de Astral) en `/usr/local/bin/uv`; Python lo baja `uv` a
  `/opt/growth/shared/python`; la caché de paquetes en `/opt/growth/shared/cache/uv`.

## 2. Estructura en disco

```
/opt/growth/                          root:root 0755
  releases/<versión>/                 root     una carpeta por versión (sin la «v»: 0.2.0), solo lectura para growth
  current -> releases/<versión>       root     symlink a la versión activa
  shared/                             root:growth 0755  growth escribe solo en sus subcarpetas (desde la 0.42.0; antes era de growth): no
                                               puede cambiar `.env` ni `state/` por un symlink que root siga
    .env                              root:growth 0640  arranque y secretos de la instalación (nunca en el repo); lo demás, Plataforma → Ajustes (§9).
                                               Desde la 0.67.0 es de root y la app solo lo lee (antes era de growth: quien tomara la app
                                               podía poner en `REDIS_PASSWORD` algo que root ejecutara)
    storage/                          Laravel storage: app/, framework/{cache,sessions,views}, logs/
    state/                            root:growth 1775 (sticky): pedidos del panel y estado que escribe root
      update-request.json             growth 0600  pedido de actualización (§5)
      update-status.json …            root 0644    estado, pedido en proceso e historial del actualizador (§5)
      latest-release.json             growth       la última versión publicada que vio el panel (§5)
      backup-request.json             growth 0600  pedido de Plataforma → Copias de seguridad; root lo toma enseguida (§6)
      backup-status.json              root 0644    destino, llave pública, último pedido y última prueba, sin secretos (§6)
      backup-job-<tarea>.json         root 0644    resultado de cada copia: mariadb, clickhouse y verify (§6)
    tmp/                              descargas en curso
    cache/uv/  python/                caché de uv y Pythons administrados por uv
    venvs/<versión>/                  entorno de Python del ML de cada versión (`hub/ml/.venv` apunta aquí)
    models/                           modelos del ML (vectores y transcripción), los baja el servicio la primera vez
/usr/local/lib/growth/                root:root 0755  scripts que corren como root (copiados de la versión verificada)
  bin/growth-update  bin/growth-update-dispatch  bin/growth-env
  backup/growth-backup-{mariadb,clickhouse,verify,dispatch}  backup/growth-backup-lib.sh
/etc/growth/                          root:root 0755
  updater.conf                        0644     repositorio y URL de la API de releases (§5)
  release-signing.pub.pem             0644     llave pública ed25519 que valida las versiones (opcional, §3)
  clickhouse-default.pass             0600     contraseña aleatoria del usuario `default` de ClickHouse (nadie lo usa)
  backup.conf                         0600     destino, retención y heartbeats de Better Stack (§6; lo escribe el panel)
  backup-rclone.conf                  0600     remotos de rclone del panel: el destino (sftp, S3 o Google Drive) y crypt encima (§6)
  backup-ssh/                         0700     llave SSH de las copias (id_ed25519 0600, se genera una vez) y known_hosts
/var/lib/growth/<unidad>/             estado interno de cada proceso de FrankenPHP
/var/lib/growth-backup/               root 0700    pedido de copias mientras se atiende, candado y estado interno (§6)
/var/lib/growth-backups/              root 0711    copias nocturnas antes de subirlas
  pre-update/                         root 0700    copia de MariaDB antes de cada actualización (se conservan 5; antes de la
                                               0.42.0 estaba en `shared/backups/pre-update` y el actualizador la mueve aquí)
  mariadb/                            root 0700
  clickhouse/                         clickhouse 0700 (disco `backups` de ClickHouse)
```

**Regla de seguridad:** root nunca ejecuta nada de una ruta que `growth` pueda escribir. Las versiones son de
root y de solo lectura para la app; los scripts de root viven en `/usr/local/lib/growth/` y se reemplazan solo
con los de una versión verificada (sha256, y la firma si el servidor tiene llave pública) que pasó el health-check
(uno que todavía no existe, como el despachador de las copias en un servidor anterior, lo instala `growth-system`
desde la versión verificada, que es de root; §6.1). Tampoco escribe ni cambia permisos en una carpeta que `growth`
pueda escribir sin revisar antes que no sea un symlink, y nunca toma de `shared/.env` opciones que pasen a un
programa de root: por eso `shared/` es de root (0.42.0), las copias previas viven en `/var/lib/growth-backups` y el
actualizador entra a MariaDB por el socket.

En cada versión: `hub/.env -> /opt/growth/shared/.env`, `hub/storage -> /opt/growth/shared/storage` y
`hub/public/storage -> /opt/growth/shared/storage/app/public`.

## 3. Paquete de versión (GitHub Releases)

El workflow `release.yml` publica cada versión **solo**: un push que cambia el archivo `VERSION` de la raíz (en
`main` o en la rama de trabajo que lista el workflow) crea el tag `vX.Y.Z` en ese commit y el release, con notas
generadas de los commits. Si el release ya existe no hace nada y, si `VERSION` es menor que la última publicada,
falla. También corre al publicar a mano un release con tag `vX.Y.Z` (falla si no coincide con `VERSION`). Arma el
paquete con `infra/release/build.sh <versión>` mientras corre la CI completa (`ci.yml`), y no firma ni publica nada hasta que
está en verde. Desde la 0.89.0, las pruebas van en partes que tardan lo mismo (`hub/tests/.pest/shards.json`, que se actualiza
con `infra/ci/pest_timings.py`): una publicación toma unos 8 minutos, no 20. Para revisar todo sin publicar nada, el mismo workflow se
corre a mano con «solo_revisar» (0.91.0): corre la CI completa del commit, en su propia fila, y termina ahí. Si un commit cambia algo de `.github/workflows`, no lo
subas mientras otra versión se publica: GitHub no deja crear la etiqueta en un commit cuyos workflows ya no son los de la rama («403,
Resource not accessible by integration»), y esa versión se queda sin publicar (así la 0.88.0 salió dentro de la 0.89.0). Sube estos
assets:

| Asset | Contenido |
|---|---|
| `growth-<v>.zip` | el paquete (abajo) |
| `growth-<v>.zip.sha256` | `<sha256 en hex>  growth-<v>.zip` |
| `growth-<v>.zip.sha256.sig` | **opcional:** firma ed25519 (64 bytes) del archivo `.sha256`, hecha con `openssl pkeyutl -sign -rawin` y la llave del secreto `GROWTH_RELEASE_SIGNING_KEY` (PEM). Sin el secreto, la versión se publica sin firma |
| `release.json` | el mismo de adentro del zip, para revisar espacio antes de descargar |
| `release-signing.pub.pem` | solo si se firmó: la llave pública (también va incrustada en `install.sh` y en la raíz del zip) |

**La firma es opcional.** Sin el secreto `GROWTH_RELEASE_SIGNING_KEY`, el workflow publica la versión sin `.sig` y
`install.sh` no lleva llave: el servidor valida solo el sha256. Si el servidor tiene
`/etc/growth/release-signing.pub.pem` (por `install.sh` con llave incrustada o `--pubkey`), la firma se **exige**: una
versión sin `.sig` o con una firma de otra llave no se instala. Para activarla después: crear la llave
(`infra/release/keygen.sh`), guardar el secreto y copiar la llave pública a `/etc/growth/release-signing.pub.pem`
(root, 0644) en cada servidor.

**Quién ve qué en el workflow (0.67.0, F7).** El token es de solo lectura en todo el workflow y en `ci.yml`; solo el
job final `publish` puede escribir en el release, y no hace checkout ni corre dependencias (baja lo que armaron los
otros jobs). La llave privada solo entra a dos jobs cortos del entorno `release`: `pubkey` (saca la llave pública,
sin checkout) y `sign` (solo `openssl`, `sign.sh` y `verify.sh`; comprueba que la llave pública del paquete y la de
`install.sh` sean las del secreto). El job `package`, que corre composer, npm y uv, nunca ve el secreto. Las acciones
van fijadas por SHA (con la versión en un comentario) y los checkout sin credenciales (`persist-credentials: false`).
El secreto puede estar en el repositorio o, mejor, en el entorno `release` (Settings → Environments), limitado a las
ramas que publican.
| `install.sh` | instalador para un servidor limpio |
| `imagina-growth-connector.zip` (y `-<versión>.zip`) | el plugin de WordPress, listo para subir en Plugins → Añadir nuevo → Subir plugin (`connector/bin/build-zip.sh`). El zip del hub lo trae también en `hub/public/downloads/` para el botón «Descargar plugin» del panel |

Contenido del zip (sin carpeta raíz):

```
VERSION                     X.Y.Z
release.json                versión, commit, fecha, php, bytes y archivos descomprimidos, variables de entorno nuevas
hub/                        Laravel listo para correr: app, bootstrap (cache vacío), config, database (migraciones de
                            MariaDB y clickhouse/), lang, public (con build/ de la SPA), todo resources/ menos js y css
                            (views, schemas, assistant…: lo que la app lee en ejecución; widget-bundles con los
                            igr-widgets.js e igr-w-*.js del plugin para la vista previa de los widgets, y web-bundles
                            con los de una web sin el plugin, que el hub sirve en /p/js/, 0.95.0), routes, artisan,
                            composer.json/lock y vendor (composer install --no-dev, autoloader optimizado). Sin tests,
                            node_modules, resources/js, resources/css ni storage
hub/ml/                     app/, pyproject.toml y uv.lock (el entorno se crea en el servidor con uv sync --frozen)
bin/                        scripts del servidor (infra/bin)
backup/                     copias y su verificación (infra/backup), se instalan en /usr/local/lib/growth/backup
systemd/                    unidades (infra/systemd)
config/                     plantillas de configuración (infra/config)
caddy/Caddyfile             plantilla del Caddyfile (infra/caddy)
install.sh                  el instalador
```

`release.json`:

```json
{
  "version": "0.2.0",
  "commit": "abc1234",
  "built_at": "2026-11-20T15:00:00Z",
  "php": "8.4",
  "unpacked_bytes": 123456789,
  "files": 23456,
  "env": [
    { "name": "REDIS_CACHE_PORT", "default": "6380", "secret": false },
    { "name": "IGR_ML_TOKEN", "default": null, "secret": true }
  ]
}
```

`env` lista **todas** las variables que la versión necesita, con su valor por defecto seguro
(`growth-env repair` agrega las que falten sin tocar las que ya existen). Campos de cada entrada:

- `secret: true`: se genera solo si falta, con el formato de `generate`: `hex32` (por defecto), `base64_32` o
  `laravel_key` (`base64:` + 32 bytes, el de `APP_KEY`). Con `generate: "none"` o `null` (las llaves VAPID, las
  de Meta o Anthropic) queda vacía: el administrador las pone en Plataforma → Ajustes (§9), donde el valor del panel
  manda sobre el del `.env`. El `.env` sigue siendo el respaldo de esos ajustes, pero nadie necesita editarlo.
- Los valores por defecto no usan `${VAR}`: se escriben literales (la configuración ya cae a `APP_URL` o `APP_NAME`
  cuando hace falta).
- `never_regenerate: true` (`APP_KEY`, `IGR_BLIND_INDEX_KEY`, `DB_PASSWORD`, `CLICKHOUSE_PASSWORD`,
  `REDIS_PASSWORD`): en una actualización nunca se generan; si faltan, la actualización se detiene (sin ellas los
  datos cifrados, los índices ciegos y las conexiones ya configuradas dejan de funcionar).

## 4. Salud y versión

- `GET /health/ready` (sin dominio, cualquier host): `200 {"status":"ok","version":"X.Y.Z","checks":{...}}` si
  MariaDB, ClickHouse y los Redis (`redis_queue`, `redis_cache` y, con sesiones en Redis, `redis_sessions`) responden; `503` si no. La versión sale del archivo `VERSION` de la raíz de la
  versión (`base_path('../VERSION')`; en desarrollo, el `VERSION` del repositorio).
- `GET /health` (ya existe) sigue siendo la salud de la ingesta con el atraso de los streams.
- **Detalle solo para la máquina o con token** (S16): lo que llega por Caddy (siempre con `X-Forwarded-For`) o desde
  otra IP recibe solo `{"status":"ok"}` o `{"status":"degraded"}` con el mismo 200/503. La versión, los `checks` y los
  streams salen cuando la conexión viene de 127.0.0.1 o ::1 sin encabezados de proxy (el health-check de
  `growth-update`, que llama a `http://127.0.0.1:<puerto>`) o con `IGR_HEALTH_TOKEN` en `X-IGR-Health-Token` o
  `Authorization: Bearer` (un monitor externo que quiera el detalle). Los monitores de Better Stack solo miran el
  código de respuesta y siguen igual.
- **En público, con tope y respuesta reutilizada** (0.67.0, F15): la respuesta pública se reutiliza 5 s
  (`IGR_HEALTH_PUBLIC_CACHE_SECONDS`) y cada IP tiene 60 consultas por minuto entre las dos rutas
  (`IGR_HEALTH_PUBLIC_PER_MINUTE`; luego `429` con `Retry-After`). Desde la máquina o con el token no hay tope y se mide
  en el momento.
- El health-check del actualizador exige `status = ok` **y** `version` igual a la versión instalada en
  `growth-app` (8080) y en cada `growth-ingest-api@N`, para no confundirse con un proceso viejo.

## 5. Actualización desde el panel

1. **Detectar:** `growth:updates:check` (cada hora, en el scheduler) consulta
   `GET {GROWTH_UPDATE_API}/repos/{GROWTH_UPDATE_REPO}/releases/latest` y guarda el resultado en
   `shared/state/latest-release.json`. El panel `/plataforma` muestra la versión actual, la nueva y sus notas.
2. **Pedir:** solo un administrador de la plataforma (`is_platform_admin`, con 2FA y confirmando su contraseña).
   La app escribe (atómico: temporal + rename) `shared/state/update-request.json`:
   `{"version":"0.2.0","requested_by":"usr_…","requested_at":"…","id":"upd_…"}`. Si ya hay un pedido o una
   actualización en curso, responde 409. La app **no** actualiza nada. Un pedido que ya terminó (el estado final
   es de ese mismo pedido o posterior a cuando se aceptó) o que el servidor no tomó en 15 minutos
   (`GROWTH_UPDATE_REQUEST_STALE_MINUTES`) no cuenta como «en curso» ni bloquea volver a pedir; `growth-system`
   (en cada arranque de `growth-app`, si el candado de `growth-update` está libre) borra el pedido en proceso que
   haya quedado y reactiva `growth-update.path` si se cayó. `growth-update` borra el pedido apenas escribe el
   estado final.
3. **Despachar:** `growth-update.path` (root) vigila ese archivo y arranca `growth-update-dispatch.service`
   (root, oneshot): valida la versión (`^[0-9]+\.[0-9]+\.[0-9]+$`), mueve el pedido a
   `update-request.processing.json` y lanza `systemd-run --unit=growth-update-<id> --collect
   /usr/local/lib/growth/bin/growth-update <versión>` (el script de root instalado desde la última versión
   verificada, nunca uno de `current/` ni de `shared/`). Al correr en su propia unidad transitoria, reiniciar
   `growth.target` no lo mata.
4. **Actualizar** (`growth-update`, root; lo que toca la app corre como `growth` con `runuser`), en este orden:
   1. candado `flock /run/lock/growth-update.lock` (si está tomado, termina sin hacer nada);
   2. **preflight:** espacio libre ≥ 3 × `unpacked_bytes` + tamaño de la base, e inodos ≥ 2 × `files`, en
      `/opt/growth`; si no alcanza, termina **sin descargar** el zip;
   0. **nunca hacia atrás:** una versión menor que la instalada se rechaza (volver atrás solo lo hace el propio
      actualizador cuando la nueva falla);
   3. **descargar** zip y `.sha256` (y el `.sig` si hay llave pública) a `/var/lib/growth-update` (solo de root;
      nunca a `shared/`, que «growth» puede escribir); **verificar** la firma con
      `/etc/growth/release-signing.pub.pem` (si existe) y luego el sha256 del zip;
   4. **extraer** en `releases/<v>.partial` y renombrar a `releases/<v>`; **enlazar** `shared/` (§2);
      `uv sync --frozen --no-dev` en `hub/ml`; reparar `shared/.env` con `release.json` (`growth-env repair`);
   5. `config:cache`, `route:cache`, `view:cache` y `event:cache` con la versión nueva;
   6. **copia de MariaDB** (`mariadb-dump --single-transaction`, comprimida) en `/var/lib/growth-backups/pre-update`
      (solo de root). El actualizador entra a MariaDB como root por el socket, igual que la copia nocturna: nunca con
      el usuario y la clave del `.env`, que la app pudo escribir hasta la 0.66.0; del `.env` solo toma `DB_DATABASE`, y solo si tiene letras,
      números y `_`;
   7. **migraciones** de MariaDB (`migrate --force`) y de ClickHouse (`igr:clickhouse:migrate`), con el código
      nuevo, antes del cambio; tienen que ser compatibles con la versión anterior. Antes espera a que MariaDB
      responda (hasta 2 minutos) e `igr:clickhouse:migrate` espera a ClickHouse (`--wait`, 120 s): en un servidor
      pequeño el kernel puede reiniciarlos por falta de memoria a mitad de la actualización. Por lo mismo, en el
      perfil pequeño el ML se detiene desde la extracción hasta el reinicio (y vuelve a arrancar si algo falla), y
      la copia de MariaDB se comprime con un solo hilo;
   8. **cambio:** primero deja en la versión nueva los archivos compilados del panel de las que siguen instaladas
      (`growth-system carry-assets <v>`, 0.84.0; abajo); cambia el symlink de forma atómica (`ln -s` a un temporal y
      `mv -T`); instala las unidades de `systemd/` si cambiaron (`daemon-reload`); aplica la **configuración del
      sistema** de la versión (`bin/growth-system apply --update`, más abajo) y **reinicia sin cortes**:
      `growth-ingest-api@1`, espera su health-check, luego `@2`; `growth-ingest@1..4` de a uno (SIGTERM: terminan el
      lote); `growth-horizon`; enseguida `growth-app` (así lo que el panel nuevo mande a la cola nunca lo toma un
      proceso con el código viejo); y `growth-scheduler`, `growth-reverb` y `growth-ml`;
   9. **health-check** (§4) hasta `GROWTH_HEALTH_TIMEOUT` segundos (120). Si falla: lleva a la versión anterior los
      archivos del panel de la nueva, vuelve el symlink y reinicia otra vez en el mismo orden. Las migraciones no se
      revierten (son compatibles); la copia queda para restaurar a mano;
   10. **scripts de root:** con el health-check bien, instala los `bin/growth-update*`, `bin/growth-env` y
       `backup/*` de la versión nueva en `/usr/local/lib/growth/` (atómico). Si volvió atrás, deja los anteriores;
   11. **limpieza:** deja 3 versiones (nunca borra `current` ni la anterior), 5 copias previas y borra
       `*.partial` y descargas viejas.
   Si falla en cualquier paso antes del cambio, borra el zip y la carpeta a medio extraer y deja `current` como
   estaba.

   **Quien está usando el panel no nota la actualización** (0.84.0):
   - *Los archivos del panel.* Cada versión trae los suyos, con una huella en el nombre. Entre el cambio y el reinicio de
     `growth-app` el servidor entrega todavía la página anterior, y una pestaña abierta pide los suyos durante días: sin
     ellos se veía la pantalla en blanco. `carry-assets` los suma a la versión nueva con enlaces duros (no ocupan más
     disco), solo los propios de cada versión instalada (los que trajo quedan en `.carried-assets` y no se vuelven a llevar,
     así no se acumulan). El actualizador de antes de la 0.84.0 no lo conoce: ahí lo hace `apply --update`, apenas cambia
     el symlink.
   - *Las colas.* Al reiniciar, Horizon sale enseguida y cada trabajo en curso termina con el código con que empezó, en su
     proceso, mientras el Horizon nuevo ya atiende (`KillMode=process` y `fast_termination`, que la unidad pide con
     `GROWTH_HORIZON_FAST_STOP=1`: van juntas; si una actualización vuelve a una versión con la unidad anterior, Horizon
     espera como antes, `App\Support\Queue\HorizonFastStop`). Antes esperaba al trabajo más largo, hasta 10 minutos, y
     después lo cortaba. Medido con Horizon real y un trabajo de 30 segundos en `analytics`: un mensaje del chat pasó de
     esperar 37 s a 8 s (31 s a 6 s en el perfil pequeño), casi todo lo que tarda Horizon en arrancar.
   - *Una pestaña abierta se entera* y ofrece «Hay una versión nueva · Actualizar», sin recargarse sola (`/api/me` dice la
     versión publicada; `app/AppNotice.tsx`). Si es tan vieja que ya no está un archivo suyo, se recarga una vez, yendo a donde
     la persona iba, salvo que tenga algo sin guardar. Sin conexión no se recarga nada: la pantalla se queda, el aviso «Sin
     conexión» lo dice y lo que faltaba se abre solo cuando vuelve (`lib/deployRecovery.ts`, `lib/connection.ts`). Lo que se
     estaba escribiendo en un chat sobrevive a la recarga y a que venza la sesión (`lib/tabMemory.ts`).
   - *Los trabajos largos* (importar personas, declarar el permiso del historial, predicciones, gasto de anuncios y
     audiencias) se retoman donde iban si el servidor se reinicia o se queda sin memoria; con un error no se repiten.
5. **Estado:** el script escribe `shared/state/update-status.json` en cada paso y agrega una línea a
   `shared/state/update-history.jsonl` al terminar, siempre con un temporal + rename y como archivos de root
   (legibles por el panel). `shared/state` es `root:growth 1775` (sticky): el panel deja sus pedidos, pero no
   puede reemplazar ni borrar lo de root. Formato:

```json
{
  "id": "upd_…", "from": "0.1.0", "to": "0.2.0", "requested_by": "usr_…",
  "state": "running",
  "step": "migrate",
  "steps": [{ "key": "preflight", "status": "done", "started_at": "…", "finished_at": "…", "message": null }],
  "started_at": "…", "finished_at": null, "error": null
}
```

`state`: `queued | running | succeeded | failed | rolled_back`. Pasos (`key`): `preflight`, `download`,
`verify`, `extract`, `caches`, `backup`, `migrate`, `switch`, `restart`, `health`, `prune` (y `rollback` si
hace falta). `status` de un paso: `pending | running | done | failed | skipped`.

`/etc/growth/updater.conf` (dotenv, root):

```
GROWTH_UPDATE_REPO=augusto97/Imagina-Growth
GROWTH_UPDATE_API=https://api.github.com
GROWTH_HEALTH_TIMEOUT=120
```

La app usa `GROWTH_UPDATE_REPO` y `GROWTH_UPDATE_API` del `.env` solo para **mostrar** la versión nueva; el
script descarga con lo que dice `updater.conf` (root) y, si hay llave, valida con la de `/etc/growth`; así una app
comprometida no puede instalar un zip de otro repositorio.

**En la app** (`app/Domain/Updates`, `config/growth.php`): `GROWTH_STATE_PATH` (por defecto
`/opt/growth/shared/state`; una ruta relativa se resuelve desde la raíz del hub), `GROWTH_UPDATE_REPO` y
`GROWTH_UPDATE_API`. Rutas del panel: `GET /api/platform/updates`, `POST /api/platform/updates/check` y
`POST /api/platform/updates/install {version, password}` (422 con la contraseña equivocada o una versión que no es
la última; 409 si ya hay un pedido o una actualización en curso).

## 6. Copias y vigilancia

- `growth-backup-mariadb.timer` (03:15 UTC): `mariadb-backup --backup` + `--prepare`, comprimida, binlogs
  cerrados, subida con `rclone` al remoto de `/etc/growth/backup.conf` (cifrado, en el destino que se eligió: Storage Box, S3 o Google Drive; §6.1). Después, los
  **archivos de la app** (0.10.1, paso `files`): `rclone sync` de `shared/storage/app` (fotos y documentos de la
  bandeja, fotos de reseñas, imágenes de las landing, documentos de «Lo que sabe», PDF de reportes y facturas,
  logos) a `files/current`, sin los temporales cifrados (`private/imports`, `private/exports`). Solo viaja lo nuevo o
  cambiado; lo que la app borró o reemplazó pasa a `files/deleted/<copia>` y se borra del todo a los
  `GROWTH_BACKUP_KEEP_DAYS` días (por la fecha de la copia), como las copias de la base. Si falla, la copia queda
  fallida con el código `files_failed` (la base ya se subió). Restauración: `infra/backup/RESTAURACION.md` §2.
- **Las llaves de los datos viajan con la copia** (0.84.0, paso `keys`, antes de los archivos): sin `APP_KEY` e `IGR_BLIND_INDEX_KEY` una
  copia se restaura, pero nadie puede leer los nombres, correos ni teléfonos. Cada noche sube `config/<copia>.tar.zst` con
  `shared/.env`, `/etc/growth` y las llaves del conector MCP, **solo si el destino va cifrado con la frase** (`remote_encrypted`:
  el remoto, o el que envuelve, es de tipo `crypt`, con contraseña y sin `no_data_encryption`). Si no lo está, no se suben y el
  panel dice cómo guardarlas a mano. Si no se pueden subir, la copia queda fallida con `keys_failed`, con la base y los archivos
  ya a salvo. Las llaves nunca salen en un registro, en el estado ni en una línea de comandos. A quien ya tiene copias
  configuradas le llega con la actualización: la primera noche después de instalarla.
- `growth-backup-clickhouse.timer` (03:45 UTC): `BACKUP DATABASE … TO Disk('backups', …)` nativo, completa los
  domingos e incremental los demás días, subida con `rclone`. Su unidad va después de la de MariaDB
  (`After=growth-backup-mariadb.service`): si la de MariaDB sigue corriendo, espera; «copia ahora» las corre en orden.
- `growth-backup-verify.timer` (domingos 05:00 UTC): restaura la última copia de MariaDB en una instancia
  temporal (otro datadir y puerto) y la de ClickHouse en una base temporal (`RESTORE … AS growth_restore_check`),
  compara conteos y borra todo al terminar. Además **abre un dato cifrado** de esa copia con las llaves que viajaron con ella
  (`growth-env check-data`: un correo o un teléfono y su índice) y anota «Esta copia se puede leer»; si las llaves no abren los
  datos, termina en `keys_mismatch`, el panel lo dice y sale un correo a quien administra la plataforma (0.84.0).
- Los scripts de copias corren como root desde `/usr/local/lib/growth/backup/` y leen `/etc/growth/backup.conf` y
  `shared/.env` con un lector dotenv propio en bash (`growth-backup-lib.sh`), no con `source` ni con código de la
  versión. Para ClickHouse usan el usuario del `.env` (o `CLICKHOUSE_BACKUP_USER/PASSWORD` si existe), con
  `GRANT BACKUP ON igr.*` y permisos sobre `growth_restore_check.*`. MariaDB con `log-bin` (punto en el tiempo) y
  root por `unix_socket`.
- `growth-monitor.timer` (cada minuto): `artisan growth:monitor` mide el atraso de los streams de Redis, la cola
  pendiente de Horizon y la salud, y avisa a los heartbeats de Better Stack solo si todo está bien (si un
  heartbeat no llega, Better Stack alerta). Cada copia y la prueba de restauración también avisan a su heartbeat
  (y a `/fail` si fallan). Los heartbeats de las copias los guarda el panel en `/etc/growth/backup.conf` (§6.1); los
  de `growth:monitor` (salud, streams y colas) y sus umbrales, en Plataforma → Ajustes → Monitoreo (§9; de respaldo,
  `shared/.env`). Nunca en el repo.
  Además (0.77.0), escribe a quienes administran la plataforma cuando algo falla y no se arregla solo: un correo por problema,
  con qué hacer y un enlace a la pestaña donde se ve, y otro al resolverse. Mientras dura, hay un punto rojo en Plataforma →
  Instalación. El correo sale directo, sin pasar por las colas. Avisa de:

  | Qué | Cuándo |
  |---|---|
  | Copias de seguridad | sin una buena en 48 horas, o que no se podría leer |
  | Horizon | 5 minutos detenido o en pausa |
  | Colas | 15 minutos atrasadas |
  | Tareas programadas (0.84.0) | 2 minutos sin correr: no salen campañas, recordatorios ni cobros |
  | MariaDB (0.84.0) | 5 minutos sin responder. Con la base caída, el estado y los correos de quienes administran salen de la caché de Redis (cifrados) |
  | ClickHouse (0.84.0) | 5 minutos sin responder: los resultados no cargan |
  | Datos de los sitios (0.84.0) | 15 minutos tarde, o la memoria de las colas casi llena |
  | Google Sheets (0.90.0) | 5 minutos con la API sin activar en el proyecto de Google: ningún negocio puede guardar en sus hojas. Se quita solo cuando vuelve a responder |
  | Los correos de los negocios (0.96.0) | 75 minutos sin poder recibirlos, con direcciones conectadas: la revisión de Amazon dice que falta algo (se repite cada hora hasta que esté) o la otra puerta rechaza lo que llega. También si las direcciones de varios negocios dejaron de recibir a la vez y a nadie le llega nada: a ellos no se les dice que revisen su reenvío |
  | Una tarea que falla en cada vuelta (0.84.0) | tres seguidas en diez minutos o más, o dos si corre pocas veces al día. Dice cuál, en qué negocio y desde cuándo (`platform_task_failures`); si aparece otra, vuelve a avisar como mucho cada 6 horas |

  Los minutos se cambian en `config/igr-monitor.php` (`alert_after_minutes`).
- **«Por resolver»** (0.84.0), arriba de Plataforma → Instalación: todo lo que falla ahora, lo del servidor primero y después lo de
  cada cliente (un canal que no envía, una conexión vencida, una clave de IA que no sirve), con el motivo, desde cuándo y «Ver el
  cliente». Sin números, correos ni nombres de personas. Si no hay nada, no aparece. Quien administra la plataforma la abre
  en `https://<dominio>/plataforma?pestana=doctor` aunque no tenga un negocio propio.
- **Better Stack:** monitores de uptime sobre `https://<dominio>/health/ready` y `/health` (ingesta), y seis
  heartbeats: salud, streams y colas (cada minuto), copia de MariaDB y de ClickHouse (diarias) y verificación
  (semanal). Pasos en `infra/backup/README.md`.

**Avisos (0.77.0, 0.79.0 y 0.84.0):** con el destino guardado, la última copia buena de hace más de 48 horas sale en rojo en Plataforma →
Instalación y manda un correo, igual que una copia que no se podría leer (`unreadable`). Un destino sin cifrar sale en ámbar: a
esas copias les faltan las llaves. Sin destino no es una falla: aparece ahí como «Configura las copias de seguridad», sin punto rojo ni
correo.

### 6.1 Copias desde el panel (Plataforma → Copias de seguridad, F18)

Nada se configura por consola: el superadmin (con 2FA) guarda el destino, prueba la conexión, lanza una copia y ve
el resultado de cada una desde `/plataforma` → «Copias de seguridad». La app nunca corre como root: deja un pedido y
lo atiende un despachador de root, igual que el actualizador (§5).

**Destino:** se elige uno de tres (0.80.0; `type`, y sin él es `sftp`, como antes). Los pasos para crear cada uno están
en `infra/backup/README.md`.

| Destino | Qué se escribe | Protección si alguien toma root |
|---|---|---|
| **Storage Box u otro SFTP** (`sftp`) | servidor (`uXXXXXX.your-storagebox.de`), usuario, puerto (23 en Hetzner) y carpeta. Entra con una **llave SSH que genera el servidor** (recomendado; el panel muestra la pública y los pasos) o con la contraseña | instantáneas automáticas de Hetzner |
| **S3 y compatibles** (`s3`) | servicio (Amazon S3, Cloudflare R2, Backblaze B2, Wasabi, DigitalOcean Spaces, Hetzner Object Storage, Google Cloud Storage u otro), bucket, carpeta, región o dirección, clave de acceso y clave secreta | versiones del bucket y una clave que no las puede borrar (la más fuerte) |
| **Google Drive** (`drive`) | carpeta (por defecto «Imagina Growth – Copias»); la cuenta se conecta con un botón, con la app de Google de la plataforma y el alcance `drive.file` | ninguna: quien tenga el permiso puede borrar lo que la app subió |

**Qué hacer afuera, en la misma pantalla (0.81.0).** Google Drive muestra sus cinco pasos (habilitar la API, agregar el
permiso, app en producción, conectar y guardar) y cada servicio de S3, los suyos, con el enlace a su consola. Cada error que
se arregla fuera del panel trae «Cómo se arregla» (`fixFor` en `backups-model.ts`, textos en `platform.backups.fix`): al
agregar un código a `infra/backup/lib-admin.sh` se decide si necesita pasos. Los demás ya lo dicen todo en su mensaje.

El panel arma la dirección del servicio de S3 cuando se puede deducir: R2, con el ID de la cuenta; B2, Wasabi, Spaces y
Hetzner, con la región; Amazon no la necesita. Se usa siempre por https y se rechaza una dirección interna. Google Cloud
Storage necesita rclone 1.63 o más nuevo: con el 1.60 de Ubuntu 24.04 la copia sube pero no se puede leer, y la prueba lo
dice. Al cambiar de destino, las copias anteriores se quedan donde estaban y la primera en el nuevo va completa.

Las copias van **cifradas** antes de salir, sea cual sea el destino, con una
frase de cifrado que el dueño escribe (o genera en el navegador) y guarda en su gestor de contraseñas: sin ella las
copias no se pueden leer. Con ellas viajan las llaves de los datos (§6): esa frase es lo único que hace falta guardar fuera del
servidor. Además: días a conservar y los tres heartbeats de Better Stack de las copias.

**Puente app → root:**

1. **Pedido** (`PUT /api/platform/backups/settings`, `POST …/test`, `…/run`, `…/install-key`, `…/drive/connect`, `…/refresh`;
   `App\Domain\Backups`): la app valida con las mismas listas blancas que root, pide la contraseña del panel para
   guardar el destino o instalar la llave, y escribe (temporal + rename, **0600** de growth)
   `shared/state/backup-request.json`. Responde 409 si hay otro pedido sin atender (uno que root no tomó en
   10 minutos ya no bloquea: el panel avisa que el servidor no lo tomó). Los secretos se leen del cuerpo tal cual
   (sin el recorte de espacios de Laravel) y nunca vuelven en una respuesta ni van a `audit_logs`.

   ```json
   {"id": "bkp_…", "action": "configure", "requested_by": "usr_…", "requested_at": "…",
    "config": {"type": "sftp", "host": "u123456.your-storagebox.de", "port": 23, "user": "u123456", "path": "imagina-growth",
               "auth": "key", "keep_days": 30,
               "heartbeats": {"mariadb": "https://uptime.betterstack.com/api/v1/heartbeat/…", "clickhouse": null, "verify": ""}},
    "secrets": {"password": null, "encryption_password": "…"}}
   ```

   Con `type = s3`, `config` lleva `provider` (`aws | r2 | b2 | wasabi | spaces | hetzner | gcs | other`), `bucket`,
   `path`, `region` y `endpoint` (solo el servidor, sin https), y `secrets`, `access_key` y `secret_key` (`null` conserva
   las guardadas, si el servicio es el mismo). Con `type = drive`, `config` lleva solo `path`.

   `action`: `configure | test | backup_now | install_key | connect_drive | refresh`. Heartbeats: una URL la pone, `""` la quita y
   `null` deja la guardada. Secretos: `null` conserva el guardado (`encryption_password` es obligatoria la primera
   vez; `password`, con `auth = password` si no hay una). `install_key` solo trae `secrets.password`.

   **Google Drive:** `POST …/drive/connect` (contraseña del panel) devuelve la dirección de Google con un `state` firmado
   de un solo uso, atado a ese superadmin. Google vuelve a la misma `/oauth/google/callback` de las conexiones: ahí se
   comprueba otra vez que es superadmin con 2FA, se cambia el código por el permiso y se deja el pedido `connect_drive`
   (`config`: `client_id` y la cuenta; `secrets`: `client_secret`, `access_token`, `refresh_token` y `expires_at`). El
   permiso no se guarda en la base de datos ni en los registros. Vuelve a `/plataforma?pestana=backups&drive=ok|cancelado|error`.
2. **Despacho:** `growth-backup.path` (root) vigila el pedido y arranca `growth-backup-dispatch.service`
   (`/usr/local/lib/growth/backup/growth-backup-dispatch`, oneshot, hasta 5 min). El despachador:
   - toma un candado (`/var/lib/growth-backup/dispatch.lock`) y **mueve** el pedido a `/var/lib/growth-backup`
     (root 0700) con `mv`, que no sigue symlinks: un symlink, una carpeta o un FIFO se rechazan y desde ahí la app ya
     no lo puede cambiar; máximo 32 KB;
   - valida cada campo del lado de root, sin confiar en el JSON: `id` `^bkp_[A-Za-z0-9]{6,40}$`, servidor (nombre
     de host o IPv4, nunca empieza con guion), usuario `^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$`, carpeta relativa (hasta
     5 partes que empiezan con letra o número: sin `..`, `.ssh` ni `/`), puerto 1–65535, días 1–365, heartbeats
     `https://uptime.betterstack.com/api/v1/heartbeat/<token>` (o `betteruptime.com`), y secretos sin caracteres de
     control (la frase, 12 a 256);
   - `configure`: genera la llave `/etc/growth/backup-ssh/id_ed25519` **si falta** (nunca la reemplaza), anota la
     identidad del servidor con `ssh-keyscan` (`known_hosts`; se confía en ella al guardar el destino), escribe
     `/etc/growth/backup-rclone.conf` (remoto `growth-storagebox` sftp con la llave o la contraseña y
     `known_hosts_file`, y `growth-backup` crypt sobre la carpeta, nombres cifrados) y `/etc/growth/backup.conf`
     (`GROWTH_BACKUP_REMOTE=growth-backup:growth`, `GROWTH_RCLONE_CONFIG`, el destino, la retención y los heartbeats;
     con S3 el remoto es `growth-s3` y con Drive, `growth-drive`; el crypt se llama siempre `growth-backup`, así que
     las tareas de la noche y la restauración son las mismas; conserva lo puesto a mano que el panel no maneja: `GROWTH_BACKUP_LOCAL_DAYS`, `GROWTH_VERIFY_FROM_REMOTE` y
     `CLICKHOUSE_BACKUP_*`), los dos **0600** con un temporal + rename; enciende los tres timers y prueba la conexión;
   - `connect_drive`: guarda el permiso en la sección `[growth-drive]` de `backup-rclone.conf` (rclone lo renueva ahí
     mismo; por eso ese archivo está en `/etc/growth` y no en `/root`, de solo lectura para las unidades);
   - `test`: crea la carpeta, escribe un archivo pequeño (cifrado) y lo borra (en S3 y Drive también lo lista y lo lee), y
     anota el espacio libre si el destino lo dice;
   - `backup_now`: si no hay una copia corriendo, deja las dos «en cola» y `systemctl start --no-block
     growth-backup-mariadb.service growth-backup-clickhouse.service`;
   - `list_copies` (0.97.0): lee el destino y publica qué copias hay (§6.2);
   - `install_key`: con la contraseña (de un solo uso, en una configuración temporal 0600 que se borra) agrega la
     llave pública a `.ssh/authorized_keys` del Storage Box sin borrar las otras y prueba con la llave;
   - los secretos nunca van en la línea de comandos (`rclone obscure -` los lee de la entrada) ni en los logs.
3. **Estado** (root 0644, temporal + rename en la carpeta sticky: la app lo lee y no lo puede reemplazar):
   `backup-status.json` (sin secretos: de cada uno solo si está):

   ```json
   {"version": 1, "updated_at": "…", "configured": true, "managed": true, "encrypted": true, "manual_remote": null,
    "destination": {"type": "sftp", "host": "…", "port": 23, "user": "…", "path": "…", "auth": "key", "keep_days": 30},
    "secrets": {"password": false, "encryption": true, "s3": false}, "drive": null,
    "heartbeats": {"mariadb": true, "clickhouse": false, "verify": false},
    "timers_enabled": true, "ssh_key": {"public": "ssh-ed25519 …", "fingerprint": "SHA256:…", "created_at": "…"},
    "host_key": {"fingerprint": "SHA256:…"},
    "last_request": {"id": "bkp_…", "action": "test", "requested_by": "usr_…", "state": "running|succeeded|failed",
                     "code": null, "message": null, "started_at": "…", "finished_at": "…"},
    "last_test": {"ok": true, "code": null, "message": null, "at": "…", "free_bytes": 1099511627776}}
   ```

   Con S3, `destination` trae `provider`, `bucket`, `path`, `region`, `endpoint` y `access_key_hint` (los últimos 4 de la
   clave de acceso); con Drive, `path`. `drive` es `{"account": "…", "connected_at": "…"}` si hay una cuenta conectada.
   El panel le agrega `project`: el número del proyecto de Google Cloud, que es el comienzo del ID de cliente, para abrir
   la consola en ese proyecto (0.81.0).

   `encrypted` dice si el destino va cifrado con la frase (`null` sin destino): de eso depende que viajen las llaves (0.84.0).

   y cada copia deja `backup-job-{mariadb,clickhouse,verify}.json`: `state` (`queued | running | succeeded |
   failed`), fechas, `name`, `size_bytes`, `code` y `message` si falló, y `last_success` (la última buena). En las de MariaDB y la
   prueba, `keys.state` dice qué pasó con las llaves (`saved | failed | not_encrypted`, y `readable | missing | not_encrypted |
   no_data | unknown | mismatch`), y con eso el panel arma `keys` (`BackupHealth::keys`): «Con esta copia se recupera todo» y «Esta copia se
   puede leer: probada el…», o «Faltan las llaves: guárdalas así». Los
   códigos (`auth_failed`, `connection_refused`, `timeout`, `host_not_found`, `host_key_changed`, `upload_failed`,
   `verify_mismatch`, `missing_tool`, y los de cada destino: `s3_key_invalid`, `s3_secret_invalid`, `bucket_not_found`,
   `region_wrong`, `drive_reconnect`, `drive_api_off`, `daily_limit`…) los explica el panel en palabras y con el nombre del
   destino. El próximo horario lo calcula la app con los
   mismos horarios de los timers (`growth.backups.schedule`).

**Cómo llega a un servidor que ya está en 0.1.9, sin consola:** con el botón de actualizar. El `growth-update` de
0.1.9 copia las unidades nuevas (`growth-backup.path`, `growth-backup-dispatch.service`) y corre el
`bin/growth-system apply --update` de la versión nueva, que instala el despachador y su librería en
`/usr/local/lib/growth/backup` **si faltan** (nunca reemplaza uno que ya está), habilita y arranca la unidad `.path` y
publica el primer estado (así el panel ve también una configuración hecha a mano). Después del health-check, el
mismo `growth-update` reemplaza los `backup/*` con los de la versión sana, como siempre. `growth-system.service`
(`--hook`) hace lo mismo si la versión la instala un actualizador más viejo. `install.sh` lo habilita en una
instalación nueva. Si la unidad todavía no existe, el panel dice que el servidor no respondió y pide actualizar.

Una configuración hecha a mano (remoto en `/root/.config/rclone/rclone.conf`) sigue funcionando: el panel la muestra,
la prueba y lanza copias con ella; guardar un destino en el panel la reemplaza. Para restaurar en otro servidor hacen
falta el mismo destino con su carpeta y la frase de cifrado (las llaves de los datos vienen adentro de la copia, 0.84.0), y con
Google Drive también la misma app de Google (`infra/backup/RESTAURACION.md`).

### 6.2 Volver a una copia (`growth-restore`, 0.97.0)

El panel (Plataforma → Copias de seguridad → «Volver a una copia») muestra las copias por fecha y, al elegir una, el comando:
`sudo growth-restore restaurar <COPIA>`. **No hay un botón que restaure, a propósito:** cambia los datos de todos los clientes a la vez y un
clic por error borraría lo que hicieron desde entonces. Se corre en la consola y pide escribir RESTAURAR.

**La lista.** `shared/state/backup-copies.json` (root, 0644): `updated_at`, `copies` (`stamp`, `at`, `size_bytes`, `keys` —si trae las llaves de los
datos— y `events` —la copia de la actividad más cercana, a menos de dos días—) y `error` (`code`, `message`, `at`). La escribe `copies_publish`
(`growth-backup-lib.sh`) al terminar cada copia, cuando la prueba de conexión sale bien y con el pedido `list_copies` (`POST
/api/platform/backups/copies`). Una copia sin manifiesto no terminó de subir y no sale. Si el destino no contesta, se queda la lista que había con el
motivo. La app solo deja pasar nombres con la forma exacta de una copia: van dentro de un comando.

**Qué hace** (`infra/backup/growth-restore`, en `/usr/local/lib/growth/backup` con su nombre corto en `/usr/local/sbin`; corre como unidad de systemd
aparte, así que cerrar la consola no lo corta):

1. **Con la app atendiendo:** baja la copia, la abre en un MariaDB temporal, compara los conteos con su manifiesto, revisa que las llaves abran los datos y
   que la versión instalada conozca todas sus migraciones; restaura la actividad al lado (`igr_copia`) y trae los archivos que falten
   (`files/deleted/<copias siguientes>` y `files/current`, sin cambiar ni borrar ninguno). Si algo no cuadra, se detiene sin tocar nada. Tampoco empieza
   con una actualización o una copia en curso, sin espacio para tener las dos bases, o con `/var/lib/mysql` en un disco aparte.
2. **La pausa:** aviso «Volvemos en unos minutos» en Caddy, espera a que terminen los trabajos en curso y apaga todo (`growth.target` y los horarios quedan
   deshabilitados: un reinicio a la mitad no enciende la app con datos a medias). Aparta lo que ya pasó por fuera, cambia las carpetas de
   MariaDB, renombra las bases de ClickHouse, corre las migraciones, pone encima lo apartado y ordena lo pendiente.
3. **Comprueba** `/health/ready` y los conteos, y recién ahí enciende los servicios, los horarios y la página. **Si algo falla, vuelve solo** a lo de antes.

**Lo que no retrocede** (`App\Domain\Backups\Restore\KeptTables`, comando `igr:restore:keep`): solo en el mismo servidor. Los mensajes enviados o
recibidos desde la hora de la copia, los chats, los destinatarios de las campañas, los pasos de las automatizaciones, los programados, las solicitudes de
reseña y encuesta, los consentimientos y las bajas, las conexiones y el registro de auditoría. Sin eso, la app volvería a mandar lo que ya mandó.
Después `igr:restore:settle` quita lo que quedó sin dueño (un chat de alguien que no está en la copia), vacía las colas, deja en borrador las campañas que
estaban por salir y en pausa las que iban saliendo —con un aviso al equipo—, vuelve a abrir las solicitudes de borrado de datos que la copia deshizo y le
pide a cada tienda sus pedidos desde ese día. En un servidor nuevo no hay nada que conservar: se detiene lo que ya tenía que haber salido.

**Las llaves.** Si las de este servidor abren la copia, el `.env` no se toca. Si no (un servidor nuevo), se usan `APP_KEY`, `IGR_BLIND_INDEX_KEY` y lo demás
del `.env` de la copia, menos lo propio de la máquina (`DB_*`, `REDIS_*`, `CLICKHOUSE_*`, `IGR_ML_*`, `REVERB_SERVER_*`), y las llaves de OAuth. El dominio tiene que ser el mismo.

**Deshacer y cerrar.** Lo de antes queda en `/var/lib/growth-restore/antes` y en la base `igr_antes` hasta `growth-restore terminar`; mientras tanto,
`growth-restore volver` deja todo como estaba (y se pierde lo hecho desde la restauración). `estado` dice en qué va, también después de un
reinicio. El panel lo recuerda (`shared/state/backup-restore.json`).

**Lo que hay que saber antes:** se pierde lo hecho en la app después de la copia —contactos y leads nuevos, citas, ventas anotadas, cobros en línea de ese
rato, equipo, ajustes y contraseñas— y no se puede volver solo un negocio. Los pagos en línea hechos después de la copia hay que revisarlos en la
pasarela. El equipo puede recibir otra vez un aviso o un resumen de ese día.

Pruebas: `infra/tests/restore/run.sh` (comandos falsos, en el CI), `infra/tests/install/e2e-restore.sh` (servidores de verdad en contenedores) y
`hub/tests/Feature/Backups/{RestoreSettleTest,BackupCopiesTest}.php`.

## 7. Instalación (`install.sh`)

`curl -fsSL https://github.com/augusto97/Imagina-Growth/releases/latest/download/install.sh | sudo bash -s -- --domain growth.ejemplo.com`

Instala los repositorios oficiales y los paquetes (§1), crea el usuario `growth`, la estructura (§2), el
`.env` con secretos nuevos (de root, 0640 con el grupo `growth`; las contraseñas solo con letras y números), las bases (MariaDB `igr` y usuario, ClickHouse `igr` y usuario), las tres
instancias de Redis, la configuración de PHP, las unidades y el firewall; escribe `/etc/growth/*`, el
Caddyfile (si no existe; después lo mantiene `growth-system`) y baja e instala la última versión con `growth-update --install`.
**Idempotente:** correrlo otra vez no pisa el `.env`, ni las bases, ni el Caddyfile, ni los datos, y nunca reemplaza
una versión ya instalada (para eso está el panel; `--version` solo cuenta en la primera instalación). Si se le pasa
`--domain` o `--email` y el Caddyfile ya existe, deja la propuesta en `/etc/caddy/Caddyfile.growth.new`.

**Un solo dominio y un solo registro DNS.** El panel, la API, la ingesta de los sitios (`/v1`, `/p`, que Caddy manda a
las réplicas de ingesta) y los enlaces rastreados, la baja y las preferencias van en `--domain`
(`IGR_INGEST_URL` = `IGR_LINKS_URL` = `https://<dominio>`, y `IGR_CUSTOM_DOMAINS_CNAME` = `<dominio>`). Las
instalaciones anteriores a 0.1.4 usaban `in.`, `go.` y `domains.`: si esos nombres no existen en el DNS, el
instalador los pasa al dominio principal (si existen, los respeta), y el plugin hace lo mismo por su cuenta cuando
el host de ingesta no resuelve. Al terminar, avisa qué nombres en uso no tienen registro DNS.

**Configuración del sistema (`bin/growth-system`): nunca hace falta la consola para recibirla.** Todo lo que depende
de la versión y de la RAM vive en un solo script de la versión: el perfil de procesos (`IGR_WORKERS_PROFILE` en el
`.env`), la memoria y la configuración de MariaDB, ClickHouse y Redis, las prioridades ante falta de memoria, los
workers de ingesta, los permisos de `shared/state`, el Caddyfile y el despachador de las copias del panel (§6.1). Lo aplican:

- `install.sh` (`apply --install`), en la primera instalación y si se vuelve a correr;
- `growth-update` en cada actualización desde el panel (`apply --update`, después del cambio y antes de reiniciar;
  el resultado se ve en el paso «Activar la versión nueva»);
- la unidad `growth-system.service` (`apply --hook`), que corre antes de `growth-app`: así una versión nueva aplica
  su configuración aunque la instale un actualizador anterior que no conoce el script (copia las unidades nuevas y
  reinicia `growth-app`). Si ya se aplicó para esa versión y esa RAM (`/var/lib/growth-system/applied`), termina
  enseguida.

Es idempotente: solo escribe lo que cambió y aplica en caliente lo que se puede (`maxmemory` y `save` de Redis con
`CONFIG SET`, `innodb_buffer_pool_size` con `SET GLOBAL`, `oom_score_adj` de los procesos en marcha); ClickHouse se
reinicia solo si cambió su configuración, y si no vuelve a responder en ~90 s se restaura la configuración anterior,
se reinicia otra vez y no se sella (la próxima corrida lo reintenta). Nunca hace fallar la actualización: si algo no se puede aplicar, lo avisa
y sigue. `growth-system status` muestra el perfil sin cambiar nada. Ampliar o reducir el servidor se ajusta solo en
la próxima actualización (o al reiniciar `growth-app`). Después de cambiar el `.env` a mano o de restaurarlo de una copia,
`sudo /opt/growth/current/bin/growth-system reload-env` aplica lo que sale de él (contraseñas de Redis y ClickHouse), rearma la
caché de configuración y reinicia los servicios (0.84.0).

**Qué proceso atiende cada cosa (0.84.0; números en docs/rendimiento.md §10).** Una petición que espera a otro sistema (la
IA, la tienda de un cliente, una pasarela) ocupa un hilo de PHP todo ese rato. Para que nadie haga fila detrás de ella:
- *Los avisos y los eventos van aparte.* `/webhooks/*` (WhatsApp, Messenger, correo, SMS, formularios de anuncios…), `/v1/*` y
  lo liviano de `/p/*` van a las dos réplicas de ingesta. Al panel van las páginas públicas y lo que puede esperar: lo que
  crea un cupón en la tienda (`/p/*/widgets/*/submit`, `/p/*/me/redeem`, `/p/*/affiliate/code`, `/v1/s/wallet/redeem`) y los
  avisos de pago (`/webhooks/pagos/*`, `/webhooks/cobros/*`), que se confirman con la pasarela. Una dirección pública nueva
  que espere a otro sistema se agrega a esa lista en `infra/caddy/Caddyfile`; lo cuida
  `hub/tests/Unit/Config/EdgeRoutingTest.php`.
- *Hilos de más cuando hacen falta.* Cada proceso arranca con sus hilos de siempre (2 en un servidor pequeño, el doble de los
  núcleos en los demás) y, mientras haya fila y procesador libre, suma hasta cuatro veces esos (entre 16 y 64,
  `GROWTH_PHP_MAX_THREADS`); se apagan solos. Cada uno ocupa unos 5 MB. Si la FrankenPHP instalada no lo entiende (antes de
  la 1.5), arranca sin ellos.
- *El panel no se corta al reiniciar.* Mientras `growth-app` no está, lo atienden las réplicas, que corren el mismo código; el
  borde vuelve a él a los 10 s. Y `growth-app` sale en 15 s como mucho (`grace_period`): antes, una sola conexión abierta del
  chat de la web lo dejaba 30 s cerrado y el panel respondía 502.

**Caddyfile al día sin consola (lote 4).** `growth-system` vuelve a escribir `/etc/caddy/Caddyfile` con la plantilla
de la versión (`caddy/Caddyfile`; el dominio sale de `APP_URL` y el correo de Let's Encrypt del Caddyfile actual)
**solo si nadie lo editó a mano**: si, sin comentarios, espacios, correo ni dominio, es igual a la plantilla actual o
a una anterior (`caddy/history/`), o es el que escribió la última vez (`/var/lib/growth-system/caddyfile.sha256`).
Antes de instalarlo lo valida con `caddy validate`, guarda el anterior en `Caddyfile.growth.bak` y recarga Caddy; si
la recarga falla vuelve al anterior (si el Caddy en marcha todavía tiene la API en `localhost:2019`, la configuración
nueva se le carga por ahí, o con un reinicio corto). Si se editó a mano, no lo toca: la versión nueva queda en
`Caddyfile.growth.new` y lo avisa una vez. Los subdominios `in.` y `go.` de las instalaciones anteriores a 0.1.4 se
conservan en el bloque principal. Lo que trae la plantilla:
- **IP real detrás de Cloudflare (S8):** `servers { trusted_proxies static <rangos de Cloudflare> }`,
  `trusted_proxies_strict` y `client_ip_headers CF-Connecting-IP` (desde la 0.67.0 nunca `X-Forwarded-For`); la IP del
  visitante solo se toma de ese encabezado si la petición llega desde una IP de Cloudflare. Si no viene de Cloudflare,
  `CF-IPCountry`, `CF-IPCity`, `CF-Connecting-IP` y `True-Client-IP` se borran antes de llegar a la app. Los rangos se descargan de `cloudflare.com/ips-v4` e `ips-v6` en cada
  aplicación (`/var/lib/growth-system/cloudflare-ips`; sin internet, la última lista o `caddy/cloudflare-ips.txt`).
  Hacia la app, `X-Forwarded-For` lleva solo la IP ya resuelta (`header_up X-Forwarded-For {client_ip}`) y el hub
  confía únicamente en Caddy (`IGR_TRUSTED_PROXIES`, por defecto `127.0.0.1` y `::1`).
- **Registros sin datos sensibles (S7):** IP con máscara, la consulta borrada entera (códigos de OAuth, carritos,
  correos del restablecimiento) y, como `***`, todo lo que sigue a las rutas con token: `/u/`, `/preferencias/`, `/r/`,
  `/r/nps/`, `/invitacion/`, `/invitations/`, `/restablecer/`, `/c/`, `/cita/`, `/confirmar/`, `/m/`, `/creadores/`,
  `/webhooks/flows/` y `/webhooks/google/lead-forms/`, también dentro de `/p/{clave}/…` (el enlace de la cita, el de la
  cotización, `calendario.ics`); sin `Cookie`, `Authorization`, firmas, `Referer`, `CF-Connecting-IP`,
  `X-Forwarded-For`, `Set-Cookie` ni `Location`. La plantilla anterior queda en `infra/caddy/history/0.1.9.Caddyfile`
  para que `growth-system` reconozca y reemplace los Caddyfile que nadie editó; la regla la prueba
  `hub/tests/Unit/Config/CaddyLogRedactionTest.php`. Desde la 0.67.0 no se guarda ninguna cabecera de la petición
  (`request>headers delete`) y también se tapan `/webhooks/infobip/` y `/webhooks/bulkgate/`; desde la
  0.74.0, `/pagar/` (la página para pagar una factura de la plataforma); desde la 0.91.0, `/caso/` (la página de un caso, donde
  el cliente ve en qué va lo que reclamó); desde la 0.92.0, `/cotizacion/` (la página de una cotización, que muestra cuánto vale
  y deja aceptarla); desde la 0.94.0, `/aprobar/` (donde el cliente ve una campaña y la aprueba); desde la 0.95.0, `/instalar/` (los
  pasos y el código para quien maneja la web de un negocio), y desde la 0.96.0, `/webhooks/mail/` (la clave de la otra puerta
  del correo, §8.2). La plantilla de cada versión anterior queda en `infra/caddy/history/`, para que
  al actualizar se reemplace sola donde nadie la editó.
- **Borde endurecido (0.67.0):** `strict_sni_host on` (el `Host` tiene que ser el nombre del TLS); `timeouts`
  (`read_header 10s`, `read_body 5m`, `idle 2m`: una conexión que manda la petición byte a byte se corta; los WebSocket
  no, porque al pasar a WebSocket la conexión deja de contar) y `max_header_size 32KB`; cuerpos de hasta 30 MB en el
  panel (25 MB hasta la 0.95.0; PHP acepta 28 MB, `post_max_size`: un correo entero con sus archivos llega en una sola
  petición) y 4 MB en la ingesta, con el primer MB recibido entero antes de pasarlo a PHP (`request_buffers 1MB`);
  `/internal/*` y la API HTTP de Reverb (`/apps/*`) dan 404 desde afuera (en un `handle` antes de los demás; el hub
  publica por 127.0.0.1:8085). Reverb tiene techo (`config/reverb.php`): 5.000 conexiones
  (`REVERB_APP_MAX_CONNECTIONS`), 100 canales por conexión y 300 mensajes por minuto por conexión, y corta a quien se
  pasa; pasado el techo, el panel sigue consultando cada pocos segundos. El origen queda en `*` por los paneles de
  marca blanca (`REVERB_ALLOWED_ORIGINS` para fijarlo);
  `request_header -X-Forwarded-Host` (y el hub ya no lo cree, `bootstrap/app.php`); `Permissions-Policy` con cámara,
  ubicación, pagos y USB apagados y el micrófono solo para la propia página. FrankenPHP: `max_wait_time 15s` si la
  versión instalada lo entiende (`bin/growth-web` lo prueba con `frankenphp adapt`) y solo ejecuta `public/index.php`.
- **«Solo Cloudflare» (0.67.0, apagado por defecto):** `sudo /opt/growth/current/bin/growth-system cloudflare-only on`
  (o `install.sh --cloudflare-only`) hace que el bloque del panel corte sin respuesta lo que no llega desde Cloudflare;
  `cloudflare-only aop` exige además el certificado de Cloudflare (Authenticated Origin Pulls; primero se enciende en
  Cloudflare, SSL/TLS → Origin Server) y `cloudflare-only off` lo apaga. Solo se enciende si el DNS del dominio apunta
  solo a Cloudflare y el panel responde a través de Cloudflare; queda en `GROWTH_CLOUDFLARE_ONLY` de `updater.conf` y en
  cada actualización se vuelve a revisar el DNS: si ya no pasa por Cloudflare, queda apagado solo (nadie queda fuera
  de su panel). Los dominios de los clientes (seguimiento, enlaces, marca blanca) no pasan por ese bloque y siguen
  llegando directo.
- **Tope por IP en 80/443 (0.67.0, nftables):** `growth-system` escribe `/etc/growth/edge.nft` (plantilla
  `config/nftables/growth-edge.nft`, revisada con `nft -c`) y la carga `growth-edge.service`: una tabla propia
  (`inet growth_edge`, no toca ufw) que, para lo que **no** llega desde Cloudflare, corta más de 100 conexiones nuevas
  por segundo (ráfaga 400) o más de 1.024 abiertas a la vez por IPv4, y 50/s o 256 por red /64 de IPv6. Altos a
  propósito por el CGNAT de los operadores móviles. Se apaga con `GROWTH_EDGE_LIMITS=0` en `updater.conf` (o
  `install.sh --skip-firewall`) y `growth-system apply --update`. Para ver a quién frenó:
  `sudo nft list set inet growth_edge rate4`.

**Endurecimiento del servidor (0.67.0).** `growth-system` mantiene además, en cada actualización:
`/etc/php-zts/conf.d/90-growth.ini` (sin errores en la respuesta ni argumentos en las trazas:
`display_errors`/`display_startup_errors`/`html_errors` apagados, `zend.exception_ignore_args = On`);
`/etc/sysctl.d/90-growth.conf` (enlaces y FIFO protegidos, SYN cookies, colas de 4.096/8.192);
`/etc/systemd/journald.conf.d/90-growth.conf` (diario de hasta 2 GB, deja 5 GB libres); MariaDB con binlogs de hasta
4 GB (`loose-max-binlog-total-size`, se aplica al próximo reinicio de MariaDB) y sin `LOAD DATA LOCAL`; ClickHouse con
registros de 5 × 100 MB y cada consulta con la mitad del tope de memoria del servidor (`max_memory_usage` en
`users.d/growth-users.xml`). Las unidades `growth-*` que corren como `growth` van sin capacidades, sin espacios de
nombres propios, solo con sockets de red y locales y con `TasksMax=4096`; Reverb con `MemoryMax=15%` (si una lluvia
de WebSocket lo llena, solo él reinicia).

**SSH y parches (0.67.0, F11).** `install.sh` abre SSH con `ufw limit` (más de 6 conexiones en 30 s desde una IP se
cortan) e instala fail2ban; `growth-system` mantiene `/etc/fail2ban/jail.d/growth.conf` (5 intentos fallidos en 10
min: una hora afuera, y más si repite) si fail2ban está instalado, y `/etc/apt/apt.conf.d/52growth-unattended` (Caddy,
que atiende a Internet, recibe sus parches solo; nunca reinicia el servidor). PHP/FrankenPHP, MariaDB, Redis y
ClickHouse reinician servicios: se actualizan a mano en una ventana (`sudo apt update && sudo apt upgrade`).
`sudo /opt/growth/current/bin/growth-system harden-ssh` (o `install.sh --harden-ssh`) deja SSH solo con llave
(`/etc/ssh/sshd_config.d/10-growth.conf`: sin contraseñas, root solo con llave, 3 intentos por conexión), pero solo si
root o alguien del grupo sudo ya tiene una llave y `sshd -t` acepta la configuración; la sesión abierta sigue. Los
túneles SSH (p. ej. hacia MariaDB) siguen permitidos.

**Memoria y perfil de procesos.** `growth-system` mide la RAM y elige el perfil. La RAM es, en este orden: la fijada a
mano (`GROWTH_MEMORY_MB` en `/etc/growth/updater.conf`; el instalador la guarda si se la pasaron), o la de
`/proc/meminfo` recortada al límite del cgroup de PID 1 (el menor `memory.max` hasta la raíz, o
`memory.limit_in_bytes` en cgroups v1): en VPS que en realidad son contenedores (LXC), `meminfo` muestra la RAM de
la máquina anfitriona.

| | Pequeño (menos de ~6 GB) | Estándar |
|---|---|---|
| ClickHouse (`config.d/growth-memory.xml`) | 25 % de la RAM; cachés de marcas 1/64 y 1/128; sin caché sin comprimir y caché de expresiones de 16 MB (los pools de fondo no se tocan: ClickHouse valida sus mínimos al arrancar) | 30 %; 1/32 y 1/64 |
| MariaDB `innodb_buffer_pool_size` | 1/8 de la RAM (mínimo 128 MB) | 1/4 |
| Workers de ingesta | `growth-ingest@1` lee los 4 shards (drop-in `growth-profile.conf`); 2 a 4 enmascarados | uno por shard (`@1..4`) |
| Horizon (`IGR_WORKERS_PROFILE` en el `.env`) | `small`: 3 supervisores, 4 o 5 procesos de trabajo | `standard`: los supervisores de `hub/CLAUDE.md` §15 |
| Procesos de la IA que contesta en el chat (`IGR_AI_LIVE_PROCESSES` en el `.env`, 0.72.0) | 1 con menos de 2 GB; 2 con menos de 3,5 GB; 3 si no | un 12 % de la RAM a 80 MB cada uno: 12 con 8 GB, 24 con 16 GB, 49 con 32 GB (de 4 a 60) |
| Procesos de la IA que puede esperar (`IGR_AI_PROCESSES`) | 2 | la cuarta parte de los de arriba (de 2 a 10) |
| `GROWTH_INGEST_WORKERS` en `updater.conf` | `"1"` | `"1 2 3 4"` |
| Hilos de PHP por proceso web (`bin/growth-web` lee `IGR_WORKERS_PROFILE`) | 2 | el doble de CPU |
| Procesos del ML (`bin/growth-ml`) | 1 | 2 |
| Redis de colas `maxmemory` | 20 % de la RAM (mínimo 192 MB) | 20 % |
| Redis de sesiones `maxmemory` | 5 % de la RAM (mínimo 64 MB) | 5 % |

En los dos perfiles ClickHouse va sin los logs de sistema que la app no usa (`trace_log`, `text_log`, `metric_log`,
`asynchronous_metric_log`, `query_thread_log`, `processors_profile_log`, `opentelemetry_span_log`, `latency_log`,
`error_log`); sin un límite, ClickHouse toma hasta el 90 % de la RAM y el kernel lo mata en bucle. Con menos de
1,4 GB el instalador se detiene. El perfil pequeño sirve para empezar (pocos sitios y poco tráfico); con carga real
conviene 8 GB o más. Hasta la 0.96.1 el estándar empezaba en 3,5 GB: en un servidor de 4 GB sin memoria de respaldo el kernel
apagaba ClickHouse, Horizon y el ML una y otra vez. **Memoria de respaldo (0.96.2):** con menos de 8 GB, sin swap y con espacio
en el disco, el instalador crea `/swapfile` (4 GB, `vm.swappiness=10`): un pico pone lento el servidor en vez de apagar procesos. Los trabajos que necesitan otro número de intentos lo declaran en su clase (`$tries`), porque en
el perfil pequeño todas las colas cortas comparten un supervisor.

Los procesos de la IA se recalculan en cada actualización y al arrancar con otra RAM: en un servidor más grande crecen solos. Para fijarlos
a mano, `GROWTH_AI_LIVE_PROCESSES` en `/etc/growth/updater.conf`. PHP va con `opcache.enable_cli = 0` desde la 0.72.0:
cada proceso de cola usa ~16 MB menos y cada tarea programada gasta la mitad de CPU (docs/rendimiento.md §9.1).

**Prioridad ante falta de memoria** (`OOMScoreAdjust`): primero el ML (900), después Horizon (300) y ClickHouse
(200, drop-in de `growth-system`); el panel (-100), la ingesta (-200), MariaDB (-300) y los Redis (-400) son lo
último. Todo se aplica al actualizar desde el panel.

Si el servidor ya se quedó sin memoria (la app no responde), primero `systemctl stop growth.target clickhouse-server`
y después el instalador: con la memoria llena ni `apt` avanza. Al terminar, el instalador vuelve a arrancar la app
(`systemctl enable --now growth.target`) y rearma la caché de configuración, como `growth-update`.

**Primer administrador.** Lo único que se hace en el servidor después de instalar es crear a la primera persona que
administra la plataforma: `growth-php artisan igr:admin:create admin@ejemplo.com` (o promueve, si ya existe). Pide la
contraseña dos veces sin mostrarla; con `--generate` la genera y la muestra una sola vez (sin terminal, `--generate` es
obligatorio). Sus cuentas sin plan quedan con el plan `plataforma`. Al entrar, se le pide la verificación en dos pasos.
Desde ahí, todo lo demás se hace en el panel (§9), sin consola ni archivos:

- **Plataforma → Ajustes:** correo, Amazon SES, las apps de Meta, Google y TikTok, la IA, registro y seguridad, avisos
  push, facturación, monitoreo, retención y la fuente de las tasas de cambio; también los demás administradores, los
  festivos y las tarifas de WhatsApp.
- **`https://<dominio>/plataforma`** abre este panel (0.84.0): dentro de un negocio propio, con el menú de siempre, o solo, para
  quien administra la plataforma y no tiene uno. Es la dirección de los correos que le llegan.
- **Plataforma → Instalación** dice qué falta y lleva a la sección que lo arregla (lo mismo que `growth-php artisan
  igr:doctor`, que sale con código 1 si hay errores; `--json` para scripts).
- **«Preparar ahora»** (Ajustes → Amazon SES) deja listo el SES de la plataforma en el momento (lo hace solo cada
  noche; §8). Antes: `igr:ses:setup`, que sigue existiendo.
- **«Actualizar ahora»** (Plataforma → Tasas de cambio) trae las tasas del día (lo hace solo el programador dos veces
  al día; la fuente se cambia en Ajustes → Tasas de cambio, por defecto el acceso libre de ExchangeRate-API, sin llave).
  Antes: `igr:fx:update`, que sigue existiendo.

**Perdió el celular quien administra la plataforma (0.81.0).** `growth-php artisan igr:two-factor:reset
admin@ejemplo.com --reason="Perdió el celular"` le quita la verificación en dos pasos, cierra todas sus sesiones, le avisa
por correo y lo deja en el registro; al volver a entrar con su contraseña, el panel le pide activarla otra vez. Antes de
usarlo, comprueba que es esa persona. A las demás personas se les restablece desde Plataforma → Clientes → ficha del
cliente; a quien administra la plataforma, solo así, para que una sesión robada no pueda quitarle la llave a nadie más.

**Notas de voz en el servidor (0.16.0, inteligencia.md §6.13):** con «En este servidor» en Plataforma → Ajustes → IA
→ Notas de voz, `growth-ml` transcribe con faster-whisper en CPU (int8). El modelo se baja la primera vez a
`shared/models/whisper` (`IGR_ML_MODELS_DIR`): `base` ~150 MB en disco y ~400 MB de RAM (de fábrica, `IGR_ML_WHISPER_MODEL`),
`small` ~480 MB y ~900 MB (entiende mejor el español con ruido; con 4 GB o más). Medido con los modelos reales (0.20.0,
4 núcleos, una nota OGG/Opus de 10 s): `small` la transcribió sin errores en ~2,3 s; `base`, con más errores y en 6 a 8 s
porque reintenta cuando no está seguro. Con la RAM suficiente, `small` es la mejor opción. PyAV va fijo en el uv.lock
(`av==18.1.1`): con PyAV 19, faster-whisper 1.2.1 no abre ningún audio. Transcribe de a una nota a la vez con
`IGR_ML_WHISPER_THREADS` hilos (2 por defecto) para no competir con el panel; mientras carga, el hub reintenta.
Plataforma → Instalación dice si está listo (`media.transcription`). Con poca RAM conviene «Con un servicio externo» o
dejarlo apagado.

**Python del ML:** `uv sync --frozen` usa el Python 3.12 de Ubuntu si cumple `requires-python`; si una versión
necesitara otro, `uv` lo baja de GitHub (el servidor necesita salida a GitHub).

## 8. Amazon SES de la plataforma

Las credenciales y los datos de esta sección van en **Plataforma → Ajustes → Amazon SES** (§9; de respaldo,
`AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `IGR_SES_REGION`, `IGR_SES_SNS_TOPIC_ARN`, `IGR_SES_CONFIGURATION_SET` e
`IGR_SES_RATE` del `.env`). Los clientes que envían correo con el SES de la plataforma verifican su dominio en esa cuenta
de AWS, y todo correo sale con el configuration set (`igr-events`). Sus eventos (entregas, rebotes, quejas, aperturas,
rechazos) llegan por un tema de SNS a `https://<panel>/webhooks/ses`.

1. **Tema de SNS** estándar (SES no admite FIFO) en la misma región de SES, con su ARN en el campo «Tema de SNS de los
   avisos» y una suscripción HTTPS a `https://<panel>/webhooks/ses` (el hub confirma la suscripción solo; el panel
   muestra la dirección para copiarla). Su política debe dejar publicar a SES:
   `{"Effect": "Allow", "Principal": {"Service": "ses.amazonaws.com"}, "Action": "sns:Publish", "Resource": "<ARN del tema>",
   "Condition": {"StringEquals": {"AWS:SourceAccount": "<cuenta>", "AWS:SourceArn": "arn:aws:ses:<región>:<cuenta>:configuration-set/igr-events"}}}`
   (https://docs.aws.amazon.com/ses/latest/dg/event-publishing-add-event-destination-sns.html).
2. **Usuario de IAM** de la clave de acceso de AWS, además de enviar (`ses:SendEmail` sobre las
   identidades y el configuration set) y crear identidades (`ses:CreateEmailIdentity`, `ses:GetEmailIdentity`), necesita
   `ses:CreateConfigurationSet`, `ses:GetConfigurationSet`, `ses:GetConfigurationSetEventDestinations`,
   `ses:CreateConfigurationSetEventDestination` y `ses:UpdateConfigurationSetEventDestination` sobre
   `arn:aws:ses:<región>:<cuenta>:configuration-set/igr-events`
   (https://docs.aws.amazon.com/service-authorization/latest/reference/list_sesv2.html).
3. El configuration set y su destino de eventos `igr-sns` se crean solos (o se corrige el destino si apunta a otro
   tema; idempotente): cada noche a las 03:47 si hay credenciales de SES, al conectar un dominio por SES y al probar un
   canal SES. No hace falta la consola: «Preparar ahora» en Plataforma → Ajustes → Amazon SES lo hace en el momento
   (antes, `growth-php artisan igr:ses:setup`, que sigue existiendo). Si a IAM le falta un permiso, el panel y Plataforma
   → Instalación dicen cuál.

### 8.1 Recibir correos con Amazon (0.96.0)

Para que los negocios reciban los correos de sus clientes en Conversaciones (`docs/diseno/correo-que-entra.md`), la plataforma
necesita **un subdominio solo para recibir**. Se prepara en **Plataforma → Ajustes → Correo que entra** y no hace falta abrir la
consola de Amazon, salvo para dar un permiso:

1. **El subdominio.** La app propone `entra.` más el dominio de la plataforma. Tiene que ser uno nuevo: no puede ser el del panel ni
   uno que ya reciba correo (se mira su MX antes de seguir, para no dejar a nadie sin sus correos).
2. **La política de IAM** para el usuario de la misma llave de §8: la pantalla la trae lista para copiar. Solo toca lo que empieza por
   `igr-mail-` en S3 y SNS; en SES, las reglas para recibir.
3. **«Preparar ahora»** crea, en este orden, lo que falte: la identidad del subdominio (sirve la del dominio principal si ya está
   comprobada), un sitio privado en S3 que se vacía a los 7 días, el tema de SNS con su suscripción a
   `https://<panel>/webhooks/ses/inbound` y la regla que guarda ahí lo que llegue al subdominio. Si la cuenta ya tiene **otro conjunto de
   reglas activo**, la regla se agrega a ese conjunto y lo demás queda igual: nunca se activa otro.
4. **El registro MX** que muestra la pantalla: `10 inbound-smtp.<región>.amazonaws.com`. Cuando se vea en el DNS, vuelve a usar
   «Preparar ahora» y queda en «Listo». Desde ese momento los negocios ven «Recibir correos aquí» en Conexiones → Correo.

- **La región** es la misma de envío si ahí Amazon recibe; si no, se elige otra en «Región donde se recibe». Reciben: us-east-1,
  us-east-2, us-west-1, us-west-2, ca-central-1, sa-east-1, eu-central-1, eu-west-1, eu-west-2, eu-west-3, eu-south-1, eu-north-1,
  af-south-1, il-central-1, me-south-1, ap-south-1, ap-northeast-1, ap-northeast-2, ap-northeast-3, ap-southeast-1, ap-southeast-2 y
  ap-southeast-3.
- **Nada se pierde:** cuando llega un correo Amazon avisa; el hub lo baja, lo guarda cifrado y lo borra de Amazon. Si el hub no
  responde (una actualización), Amazon insiste durante casi una hora y, pasado ese tiempo, `igr:mail:sweep` (cada 10 minutos) recoge lo
  que quedó. Uno de más de 40 MB no se baja: el negocio ve quién lo mandó y que pesaba mucho.
- **Cada noche** (03:51), y cada hora mientras algo falle, `igr:mail:setup` revisa todo otra vez y repone lo que falte. Plataforma →
  Instalación lo dice, y si había negocios recibiendo y la regla o el MX desaparecieron, sale como error.
- **La política de privacidad** de la plataforma (`/legal/privacidad`) dice sola que Amazon recibe esos correos y cuánto se guardan,
  apenas la recepción queda lista. Si recibes por la otra puerta, el servicio que uses no sale: dilo en tu propia política.
- De respaldo en el `.env`: `IGR_INBOUND_MAIL_DOMAIN`, `IGR_INBOUND_MAIL_REGION`, `IGR_INBOUND_MAIL_VIA` (`amazon` o `door`) e
  `IGR_INBOUND_MAIL_ALIAS`.

### 8.2 La otra puerta: recibir sin Amazon (0.96.0)

Cualquier servicio que entregue el correo entero puede mandarlo a `POST https://<panel>/webhooks/mail/<clave>`, con el correo tal como
llegó en el cuerpo (`message/rfc822`, hasta 26 MB) y tres cabeceras:

| Cabecera | Qué lleva |
|---|---|
| `X-IGR-Recipient` | La dirección a la que llegó (la del sobre, no la que dice «Para») |
| `X-IGR-Timestamp` | La hora, en segundos. Se aceptan cinco minutos de diferencia |
| `X-IGR-Signature` | `HMAC-SHA256` en hexadecimal, con el secreto, de `{hora}.{dirección}.{SHA-256 del cuerpo en hexadecimal}` |

- **Responde 200 solo cuando el correo ya quedó guardado** (`received`), si ya había llegado (`duplicate`) o si no es para nadie de aquí
  (`unknown_address`). Con cualquier otra respuesta, quien lo entrega tiene que decirle al que lo mandó que lo intente más tarde.
- La clave y el secreto se crean en Plataforma → Ajustes → Correo que entra, se ven una sola vez y se pueden cambiar: los de antes dejan
  de servir en el momento. La clave no queda en los registros del servidor.
- Si llega algo con otra firma o con la hora mal, esa misma pantalla lo dice.

**Con Cloudflare** (Email Routing y un Worker). El dominio tiene que tener su DNS en Cloudflare:

1. En **Email → Email Routing** agrega el subdominio que va a recibir y deja que Cloudflare ponga sus registros. En un subdominio no hay
   «todas las direcciones» (*catch-all*): solo existe en el dominio principal. Por eso se usa **una dirección fija con subdirecciones**.
2. En **Workers** crea uno con el código de abajo y ponle dos variables de tipo «Secret»: `IGR_URL` (la dirección que dio la pantalla) e
   `IGR_SECRET` (el secreto).
3. Enciende las **subdirecciones** («+») en Email Routing y crea la dirección `entra@<subdominio>` con la acción de mandarla a ese Worker.
4. En Plataforma → Ajustes → Correo que entra elige «Otro servicio», escribe el subdominio y pon `entra` en «Dirección fija»: a cada
   negocio se le da `entra+su-nombre-7k2m@<subdominio>`.
5. Manda un correo a `entra+prueba@<subdominio>`. En la pantalla aparece cuándo llegó y la recepción queda en «Listo».

```js
// Entrega a Imagina Growth cada correo que llega a Cloudflare, firmado con el secreto de Plataforma → Ajustes → Correo que entra.
// En Settings → Variables and Secrets: IGR_URL (la dirección) e IGR_SECRET (el secreto), las dos como «Secret».
const worker = {
    async email(message, env) {
        const body = await new Response(message.raw).arrayBuffer();
        const text = new TextEncoder();
        const hex = (bytes) => [...new Uint8Array(bytes)].map((b) => b.toString(16).padStart(2, '0')).join('');
        const time = String(Math.floor(Date.now() / 1000));
        const digest = hex(await crypto.subtle.digest('SHA-256', body));
        const key = await crypto.subtle.importKey('raw', text.encode(env.IGR_SECRET), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
        const signature = hex(await crypto.subtle.sign('HMAC', key, text.encode(`${time}.${message.to}.${digest}`)));
        const answer = await fetch(env.IGR_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'message/rfc822', 'X-IGR-Recipient': message.to, 'X-IGR-Timestamp': time, 'X-IGR-Signature': signature },
            body,
        });
        // Si quedó guardado, no hay nada más que hacer: no lo reenvíes a otra parte desde aquí. Si no, el error le pide a quien lo mandó que
        // lo intente más tarde, y así no se pierde.
        if (!answer.ok) throw new Error(`Imagina Growth respondió ${answer.status}`);
    },
};

export default worker;
```

- El Worker **nunca vuelve a mandar el correo** si la plataforma respondió bien, y lanza un error si no: quien lo escribió recibe un
  aviso temporal y su servidor lo intenta otra vez.
- Cloudflare entrega correos de hasta 25 MB y rechaza antes los que no pasan ni SPF ni DKIM. Lo que ya comprobó no reemplaza la revisión
  de la app (`DkimCheck`), que es la que decide si se le cree a quien dice que escribió.
- **Por comprobar con una cuenta de verdad:** mandar el cuerpo con `fetch` no sale en un ejemplo de su documentación, si el plan
  gratuito alcanza para firmar uno de 25 MB y cómo se llama hoy cada menú.

## 9. Ajustes de la plataforma (el `.env` solo para el arranque)

Desde la F17 de la auditoría (lote 4), todo lo que un administrador puede necesitar cambiar se hace en **Plataforma → Ajustes** (solo
superadmin, siempre con la verificación en dos pasos), sin consola ni archivos. El `.env` del servidor queda para el
arranque, y lo escribe el instalador: nadie necesita tocarlo.

**Qué queda en el `.env` (lo escribe `install.sh` o `growth-env repair`):** `APP_KEY` y `IGR_BLIND_INDEX_KEY`, `APP_URL`
y `APP_ENV`/`APP_DEBUG`, las bases de datos (MariaDB y ClickHouse), los dos Redis, Reverb, la sesión y Sanctum, el
perfil de procesos (`IGR_WORKERS_PROFILE`), el servicio de predicciones (`IGR_ML_URL`, `IGR_ML_TOKEN`), los registros,
el actualizador (`GROWTH_*`) y los proxies de confianza. Tampoco se editan en el panel, a propósito:

- **Los dominios de ingesta y de enlaces** (`IGR_INGEST_URL`, `IGR_LINKS_URL`, `IGR_CUSTOM_DOMAINS_CNAME`): todo va en el
  dominio del panel (§7). Cambiarlos sin su registro DNS y su bloque de Caddy deja a los sitios sin enviar datos y a los
  enlaces de los mensajes sin abrir.
- **Las versiones de las API** de Meta, Google y TikTok: vienen fijadas en cada versión de la plataforma y se ponen al
  día con el botón de Actualizaciones.

**Qué está en el panel** (registro `App\Domain\Platform\Settings\PlatformSettingsRegistry`, con el `.env` de respaldo):

| Sección | Ajustes | Respaldo en el `.env` |
|---|---|---|
| Correo de la plataforma | cómo se envía (SMTP, Amazon SES o solo registro), servidor, puerto, cifrado, usuario, contraseña, EHLO, remitente y nombre; botón «Enviar correo de prueba» | `MAIL_*` |
| Amazon SES | llave y secreto de AWS, región, tema de SNS, configuration set, correos por segundo; botón «Preparar ahora» | `AWS_*`, `IGR_SES_*` |
| Correo que entra (0.96.0) | por dónde llegan (Amazon SES u otro servicio), subdominio, región y dirección fija; botones «Preparar ahora» (§8.1) y «Crear la dirección y el secreto» (§8.2) | `IGR_INBOUND_MAIL_*` |
| Meta | identificador y clave secreta de la app, token de verificación del webhook («Generar»), configuraciones de Embedded Signup y de Login for Business, llamadas de WhatsApp y «Ofrecer WhatsApp no oficial» (Zender e Imagina Whats; apagado, solo la API oficial); las direcciones para registrar en la app | `IGR_META_*`, `IGR_WHATSAPP_CALLS`, `IGR_UNOFFICIAL_WHATSAPP` |
| Google / TikTok | cliente y secreto (el developer token de Ads, ya opcional, y desde la 0.90.0 la clave de API para elegir una hoja y el número del proyecto, los dos opcionales) / app y secreto | `IGR_GOOGLE_*`, `IGR_TIKTOK_*` |
| IA | encendida, clave de Anthropic, tope mensual por cliente, búsqueda por significado de la biblioteca del agente (0.7.0) | `IGR_AI_ENABLED`, `IGR_ANTHROPIC_API_KEY`, `IGR_AI_MONTHLY_BUDGET_USD`, `IGR_AI_SEMANTIC_SEARCH` |
| Registro y seguridad | registro abierto, 2FA obligatoria, plan de una cuenta nueva, token de `/health` («Generar»), aceptar la firma v1 del plugin (con los sitios que faltan), negocios gratis que una persona crea sola (2) e invitaciones por día en cada negocio (50) (0.67.0) | `IGR_OPEN_REGISTRATION`, `IGR_REQUIRE_2FA`, `IGR_DEFAULT_PLAN`, `IGR_HEALTH_TOKEN`, `IGR_SIGNATURE_ACCEPT_V1`, `IGR_SELF_SERVICE_ACCOUNTS`, `IGR_INVITATIONS_PER_DAY` |
| Avisos en el celular | llaves VAPID («Generar llaves»; la privada nunca se muestra) y contacto | `IGR_PUSH_VAPID_*` |
| Facturación | correo de facturación, prefijo de las facturas, enlace de pago (`{number}`, `{total}`, `{currency}`) | `IGR_PLATFORM_BILLING_EMAIL`, `IGR_INVOICE_PREFIX`, `IGR_PAYMENT_MANUAL_URL` |
| Páginas legales | nombre, correo, dirección y país de la empresa, vigencia, dónde están los servidores, política y términos propios, y el texto con el que OpenAI comprueba el dominio para el directorio de ChatGPT (0.90.0, `docs/guia-directorios.md`) | `IGR_LEGAL_*`, `IGR_MCP_OPENAI_CHALLENGE` |
| Monitoreo | heartbeats de salud, streams y colas de Better Stack y los umbrales de `growth:monitor` | `BETTERSTACK_HEARTBEAT_*`, `GROWTH_MONITOR_*` |
| Retención | días de mensajes (desde 90), trabajos fallidos, pasos de los flujos y turnos del agente | `IGR_RETENTION_*` |
| Tasas de cambio | dirección de la fuente | `IGR_FX_URL` |

Y lo que antes eran comandos: **Administradores** (agregar o quitar, con la contraseña de quien lo hace; antes
`igr:admin:create`), **Festivos** (agregar uno decretado o quitar uno de la ley por país y año; antes `igr:holidays`),
**Tarifas de WhatsApp** (la tabla de Meta por mercado y tipo, con su fecha de vigencia; si ya está cargada la que
viene, se ve aparte; y «Cargar las tarifas incluidas»; antes `igr:wa-rates --seed` y editar el código) y, en Plataforma → Planes, **«Agregar los planes incluidos
que falten»** (antes `igr:plans:sync --missing`). Los comandos siguen existiendo.

**Cómo funciona:**

- Tabla `platform_settings`: una fila por ajuste; los secretos van cifrados con la llave de la app y nunca vuelven al
  navegador (solo «configurado» y, si son largos, sus últimos 4 caracteres). Cada cambio queda en `audit_logs`
  (`platform.settings_updated`) con las claves, nunca con los valores.
- **El valor del panel manda; vacío vuelve al `.env`** (o al valor por defecto). El respaldo se toma de la configuración
  que cargó el proceso, así que funciona igual con `config:cache`; `config:cache` nunca guarda en disco los valores del
  panel.
- **Se aplica al arrancar cada proceso** (cada petición de FrankenPHP, cada comando, cada `schedule:run` del
  programador, que corre en un proceso nuevo cada minuto) y **en caliente** en los procesos largos: antes de cada
  trabajo de Horizon y cada 5 segundos en los workers de ingesta se compara la versión guardada en la caché; si cambió,
  se vuelve a aplicar y se olvida lo que se armó con la configuración anterior (los mailers, el cliente de la IA, los
  festivos en memoria). Nadie reinicia nada. Reverb no lee ninguno de estos ajustes.
- Sin la tabla (instalación, migraciones) o sin base, rige el `.env` y nada falla.

---

## 10. Crecer: un servidor más grande (0.72.0)

Cuánto aguanta cada tamaño está en docs/rendimiento.md §9.5. **Plataforma → Instalación** avisa cuando el servidor pasa más
de media hora al día al límite y dice qué le falta (núcleos o RAM). Nada de esto borra datos.

### 10.1 Ampliar el mismo servidor (lo normal)
1. Plataforma → Copias de seguridad → «Copia ahora», y espera a que quede en verde.
2. En el panel del proveedor, cambia el plan del servidor. Conserva el disco y la IP; se reinicia. Son unos minutos sin
   servicio: hazlo de madrugada. Los sitios guardan sus eventos y los mandan al volver; Meta reintenta los webhooks.
3. No hay nada que configurar: al arrancar, `growth-system` ve la RAM nueva y reparte otra vez la memoria de MariaDB,
   ClickHouse y Redis, los hilos y los procesos de cola (§7). Plataforma → Instalación muestra los núcleos y la RAM nuevos.

En un servidor instalado antes de la 0.72.0, si va a haber más de ~800 pestañas del panel abiertas a la vez, una sola vez
(root): `apt-get install -y php-zts-uv && systemctl restart growth-reverb`.

### 10.2 Pasar a otro servidor
Si el proveedor no puede ampliarlo, o para cambiar de proveedor: `growth-move` (0.96.1) pasa la app entera a un servidor nuevo
con el mismo dominio y las mismas llaves, así que **nada se reconecta** (WhatsApp, Instagram, tiendas, pagos, correo). El nuevo
necesita Ubuntu 24.04 o 26.04, igual o más reciente que el de ahora, y nada más instalado.

| Dónde | Orden | Qué hace |
|---|---|---|
| Nuevo | `curl -fsSL https://github.com/augusto97/Imagina-Growth/releases/latest/download/growth-move -o growth-move && sudo bash growth-move` | Muestra el comando para el servidor de ahora, pide la línea que ese devuelve, instala la misma versión, trae una copia, la compara y la ensaya. **Sin pausa**: el de ahora sigue atendiendo. Al final dice de cuántos minutos será la pausa |
| Nuevo | `sudo growth-move cambiar` | La pausa: detiene el de ahora, trae lo último, compara tabla por tabla, comprueba la app y enciende el nuevo |
| Nuevo | `sudo growth-move estado` | En qué va, y qué dominios (el panel y los de los clientes) todavía apuntan al de antes |
| Nuevo | `sudo growth-move terminar` | Cuando el DNS ya cambió: quita el acceso al de antes |
| Cualquiera | `sudo growth-move volver` | Vuelve al de antes, como estaba al momento del cambio |

**Qué pasa.** Bases de datos (con la misma versión de MariaDB, copia física; entre 11.4 y 11.8, como texto), eventos, archivos,
colas y sesiones de Redis, `.env`, configuración de las copias de seguridad y certificados. No pasan `updater.conf` ni `edge.nft`
(se rehacen para la máquina nueva; se conservan los ajustes propios) ni un pedido de actualización pendiente.

**Antes de la pausa** comprueba que el servidor de ahora llegue al nuevo por los puertos 80 y 443: si el firewall de red del
proveedor los bloquea, lo dice y no cambia nada.

**Lo que nunca hace.** Los dos servidores no trabajan a la vez: el nuevo queda apagado, y la app se ensaya sin salida a internet
(tabla `inet growth_move`), hasta que el de ahora confirma que se detuvo. Antes de esa confirmación, cualquier falla vuelve a
encender el de ahora, y si el nuevo desaparece, un temporizador (`growth-move-rescate`) lo enciende solo. En el de ahora no se
borra nada. Ninguna contraseña se muestra ni queda en el registro (`/var/lib/growth-move/registro.log`).

**Durante la pausa** el panel, el chat de la web y los popups muestran un aviso (503) y unas visitas quedan sin contar; los pedidos
los guarda cada tienda y los mensajes de WhatsApp los reintenta Meta: entran solos después. **Al terminar**, el Caddy del servidor
de antes le pasa las visitas al nuevo con la IP de cada una, así que el DNS se cambia con calma y no hace falta bajar el TTL.

**Lo que queda para la persona:** cambiar el registro A del panel (y borrar el AAAA si había); avisar la IP nueva a quien permitió
la de antes en su firewall; en Plataforma → Ajustes → Páginas legales, el proveedor y el país del servidor; y dejar el de antes
encendido uno o dos días. Las copias (snapshots) del proveedor sirven como complemento de las de la app, no las reemplazan.

**El acceso entre los dos** es una llave SSH creada para la mudanza: solo desde la IP del nuevo, sin terminal ni reenvíos, y vence a
los 30 días. Pruebas: `infra/tests/move/run.sh` (rápida) e `infra/tests/install/e2e-move.sh` (dos servidores de verdad).

A mano sigue siendo posible: `install.sh` con el `.env` original y `infra/backup/RESTAURACION.md`.

### 10.3 Separar la base de datos (desde unos 1.000 negocios)
La app ya lee del `.env` dónde están MariaDB (`DB_HOST`), ClickHouse (`CLICKHOUSE_URL`) y cada Redis (`REDIS_*_HOST`), y no
guarda nada en la memoria de un proceso salvo las conexiones abiertas del chat de la web. **Todavía no es un cambio de solo
configuración:** la copia previa a cada actualización, las copias diarias y `growth-system` suponen que las bases están en
la misma máquina. Antes de hacerlo hay que adaptar esas tres piezas y poner los archivos subidos en un almacenamiento
compartido. Conviene prepararlo cuando el aviso de §10 aparezca con 16 núcleos.
