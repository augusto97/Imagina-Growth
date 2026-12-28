# infra/

Despliegue del hub **sin Docker**: servicios nativos de systemd en Ubuntu 24.04 o 26.04 LTS, versiones en zip (firma opcional) en
GitHub Releases, el symlink `current` y actualización con un clic desde el panel de la plataforma. El contrato
completo (procesos, puertos, rutas, paquete, actualizador, copias y vigilancia) está en
[`docs/despliegue.md`](../docs/despliegue.md); lo que diga ese documento manda sobre los scripts.

| Carpeta o archivo | Para qué |
|---|---|
| `install.sh` | Instalador para un servidor limpio: repositorios oficiales, MariaDB 11.4 (11.8 en 26.04), ClickHouse 25.8, tres Redis 7.4 (8 en 26.04: colas, caché y sesiones), FrankenPHP con PHP 8.4, uv, Caddy, usuario `growth`, `/opt/growth`, `.env` con secretos, unidades, firewall y la última versión. Idempotente |
| `systemd/` | Unidades: `growth.target`, `growth-app`, `growth-ingest-api@`, `growth-ingest@`, `growth-horizon`, `growth-reverb`, `growth-scheduler`, `growth-ml`, `growth-update.path` + `growth-update-dispatch`, `growth-backup.path` + `growth-backup-dispatch` (pedidos de Plataforma → Copias de seguridad), `growth-system` (configuración del sistema antes de `growth-app`), las copias y la vigilancia (timers) y nuestra plantilla `redis-server@` |
| `bin/` | Scripts del servidor: `growth-update` (actualiza o instala una versión), `growth-update-dispatch` (atiende el pedido del panel con `systemd-run`), `growth-env` (lee y repara el `.env` sin `source`), `growth-system` (memoria, Redis, MariaDB, ClickHouse, prioridades, perfil de procesos y el despachador de las copias; lo aplican el instalador y cada actualización), `growth-move` (pasa la app entera a otro servidor; también se publica suelto en cada versión, docs/despliegue.md §10.2), `growth-web` (FrankenPHP con los hilos del perfil) y los envoltorios de los servicios |
| `config/` | Plantillas de PHP, MariaDB, ClickHouse, Redis (colas, caché y sesiones) y el Caddyfile interno de FrankenPHP |
| `caddy/Caddyfile` | Caddy de entrada: panel, ingesta (dos réplicas con reintento), Reverb y dominios de clientes con TLS bajo demanda; IP real detrás de Cloudflare y registros sin tokens. `install.sh` lo escribe si no existe y `growth-system` lo pone al día en cada actualización mientras nadie lo edite a mano (si no, deja `Caddyfile.growth.new`). `caddy/history/` guarda las plantillas anteriores para reconocerlo y `caddy/cloudflare-ips.txt` es la lista de respaldo |
| `backup/` | Copias de MariaDB y ClickHouse a un Storage Box, S3 o Google Drive, prueba semanal de restauración, `growth-backup-dispatch` (atiende los pedidos de Plataforma → Copias de seguridad como root: destino, llave SSH, prueba y copia ahora) y guías (`README.md`, `RESTAURACION.md`) |
| `release/` | Paquete de versión: `build.sh`, `sign.sh`, `verify.sh`, `keygen.sh` y `env.json` (las variables del `.env`) |
| `dev/` | Desarrollo local sin Docker: `setup-local.sh` y su guía |
| `tests/` | Pruebas de los scripts: `release/`, `updater/` (el «deployer falso»), `backup/` e `install/` (Ubuntu limpio en un contenedor desechable, solo para verificar) |
| `e2e/` | Recorridos de punta a punta de cada fase |
| `wordpress/igr-setup.sh` | Tienda WooCommerce de prueba con el plugin (WP-CLI) |

## Desarrollo local

Ver [`dev/README.md`](dev/README.md): `sudo infra/dev/setup-local.sh` instala MariaDB, ClickHouse y Redis nativos y
crea los usuarios y bases de desarrollo. En el CI las pruebas usan los service containers de GitHub Actions (son del
CI, no de la app).

## Publicar una versión

1. **Firma (opcional, se puede activar después):** `infra/release/keygen.sh` crea el par de llaves ed25519. La
   privada va al secreto `GROWTH_RELEASE_SIGNING_KEY` (mejor en el entorno `release` de GitHub, que solo ven los
   jobs de la firma) y **nunca** al repositorio. Sin el secreto,
   las versiones salen sin firma y los servidores validan solo el sha256 (`docs/despliegue.md` §3).
2. Sube el número en `VERSION` (por ejemplo `0.2.0`) y haz push a `main` (o a la rama de trabajo que lista
   `release.yml`). El workflow crea solo el tag `v0.2.0` y el release, y sube `growth-0.2.0.zip`, su `.sha256`,
   `release.json`, `install.sh` y el plugin de WordPress (`imagina-growth-connector.zip`; y, con el secreto, el
   `.sig` y `release-signing.pub.pem`). Si el release ya existe no hace nada, y una versión menor que la última se
   rechaza.
3. También se puede publicar a mano un release con tag `v0.2.0` en GitHub: el workflow sube los mismos archivos y
   falla si el tag no coincide con `VERSION`.
4. Los servidores lo ven en la próxima consulta horaria; el administrador de la plataforma lo instala desde
   `/plataforma` → «Actualizaciones».

## Instalar un servidor

Requisitos: Ubuntu 24.04 o 26.04 LTS limpio y al menos 1,5 GB de RAM. Con menos de ~3,5 GB el instalador usa el
perfil pequeño (menos memoria para ClickHouse y MariaDB, un worker de ingesta y 3 procesos de Horizon; ver
`docs/despliegue.md` §7).

```bash
curl -fsSL https://github.com/augusto97/Imagina-Growth/releases/latest/download/install.sh \
  | sudo bash -s -- --domain growth.ejemplo.com --email ops@ejemplo.com
```

Después:
- Un solo registro DNS: el dominio hacia el servidor. El panel, la ingesta de los sitios y los enlaces van en ese
  mismo dominio, y los dominios propios de las agencias le apuntan con CNAME. El instalador avisa al final si el
  dominio todavía no tiene DNS.
- Completar en `/opt/growth/shared/.env` lo que no se puede generar: correo (SES), Meta, Anthropic.
- Configurar las copias desde el panel, **Plataforma → Copias de seguridad**: a dónde van (Storage Box de
  Hetzner u otro SFTP, S3 y compatibles o Google Drive) y sus datos, frase de cifrado (guárdala en el gestor de
  contraseñas), días a conservar y heartbeats de Better Stack; «Probar conexión» y «Hacer una copia
  ahora». Sin consola ([`backup/README.md`](backup/README.md)). Los monitores de Better Stack se crean en Better
  Stack.
- Crear el primer administrador de la plataforma (`growth-php artisan tinker` como `growth`).

Correr `install.sh` otra vez no pisa el `.env`, las bases, el Caddyfile ni la versión instalada.
