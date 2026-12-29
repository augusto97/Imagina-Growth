# Restauración y simulacro mensual

> Una copia que nunca se restauró no es una copia. La prueba automática (`growth-backup-verify`, cada domingo)
> restaura la última copia en una instancia temporal y compara los conteos; además, **cada mes** se hace un
> simulacro completo en un servidor aparte y se deja constancia en la tabla del final.

**Para volver a una copia, lo normal es un solo comando** (0.97.0, `docs/despliegue.md` §6.2):

```bash
sudo growth-restore lista                          # qué copias hay
sudo growth-restore restaurar 20261228T031500Z     # vuelve a esa (el panel da el comando listo para copiar)
sudo growth-restore volver                         # la deshace
sudo growth-restore terminar                       # todo quedó bien: borra lo de antes
```

Sirve en el mismo servidor y en uno nuevo: instala la app con el mismo dominio (§1), pon en Plataforma → Copias de seguridad el mismo
destino, la misma carpeta y la misma frase de cifrado, y corre el comando. Lo que sigue es cómo se hace **a mano**: para el simulacro
de cada mes, para volver a un momento exacto con los binlogs, o si la base está en un disco aparte (ahí `growth-restore` se niega).

Todo es nativo (systemd), sin Docker. Rutas y nombres: `docs/despliegue.md`. Las copias están en el remoto de
rclone de `/etc/growth/backup.conf` (`GROWTH_BACKUP_REMOTE`: `growth-backup:growth` si se configuró desde el panel,
con la configuración de rclone en `/etc/growth/backup-rclone.conf`; a mano, p. ej. `storagebox-crypt:growth`).
Con el panel, los comandos de rclone de abajo van con `RCLONE_CONFIG=/etc/growth/backup-rclone.conf`:

```
<remoto>/mariadb/<AAAAMMDDTHHMMSSZ>.tar.zst          copia física preparada (mariadb-backup)
<remoto>/mariadb/<AAAAMMDDTHHMMSSZ>.manifest.json    conteos de antes y después de la copia
<remoto>/mariadb/binlogs/mariadb-bin.NNNNNN          binlogs cerrados (punto en el tiempo)
<remoto>/config/<AAAAMMDDTHHMMSSZ>.tar.zst           las llaves de los datos y la configuración de esa copia (0.84.0)
<remoto>/clickhouse/full-AAAAMMDD.zip                copia completa (domingos)
<remoto>/clickhouse/incr-AAAAMMDD.zip                incremental sobre la última completa
<remoto>/clickhouse/*.manifest.json
```

## 1. Preparar el servidor de destino

- **Simulacro:** un VPS temporal con Ubuntu 24.04 instalado con `install.sh` (otro dominio, otro `.env`, mismos
  remotos de rclone en **solo lectura**: copia `/root/.config/rclone/rclone.conf` y las dos contraseñas del
  remoto cifrado desde el gestor de contraseñas).
- **Con el destino del panel:** en el servidor nuevo, Plataforma → Copias de seguridad con **el mismo destino, la misma
  carpeta y la misma frase de cifrado** (la del gestor de contraseñas) arma el mismo remoto `growth-backup:growth`, sea un
  Storage Box, S3 o Google Drive: los pasos 2 a 4 son iguales. No hagas «Copia ahora» antes de restaurar y, para que la
  copia de la noche no corra a la mitad, detén los timers: `systemctl stop growth-backup-{mariadb,clickhouse,verify}.timer`
  (al terminar, `systemctl start` de los tres).
  - **S3:** el mismo bucket y el mismo servicio; la clave puede ser nueva. Si alguien borró las copias y el bucket tiene
    versiones, recupéralas antes en la consola del proveedor (en Amazon, *Show versions* y borra los *Delete marker*).
  - **Google Drive:** la **misma app de Google** (el mismo ID de cliente, en Plataforma → Ajustes → Google) y la misma
    cuenta. Con otra app, Google no le muestra esos archivos a la plataforma aunque estén en el Drive: en ese caso, descarga
    la carpeta desde drive.google.com y pon el remoto `crypt` sobre la carpeta descargada.
- **Sin el panel**, el mismo remoto a mano. Primero el del destino:
  - SFTP: `rclone config create growth-storagebox sftp host=<servidor> user=<usuario> port=23 pass=<contraseña> --obscure`
  - S3: `rclone config create growth-s3 s3 provider=Other access_key_id=<clave> secret_access_key=<secreta> region=<región>
    endpoint=https://<dirección> no_check_bucket=true` (en Amazon, `provider=AWS` y sin `endpoint`)
  - Google Drive: `rclone config create growth-drive drive client_id=<ID> client_secret=<secreto> scope=drive.file` (pide
    abrir Google en un navegador; la app necesita además `http://127.0.0.1:53682/` como URI de redireccionamiento)

  Y encima el cifrado, con `growth-storagebox:<carpeta>`, `growth-s3:<bucket>/<carpeta>` o `growth-drive:<carpeta>`:
  `rclone config create growth-backup crypt remote=<lo de arriba> filename_encryption=standard
  directory_name_encryption=true password=<frase de cifrado> --obscure`.
- **Desastre real:** el servidor nuevo instalado con `install.sh`, el mismo remoto (con el panel o a mano, como arriba) y las
  **llaves de la copia** (paso 1.1). Lo único que tienes que traer de afuera es la **frase de cifrado**.

Antes de restaurar, detén la app para que nada escriba. Los trabajos que estén a la mitad (una importación, por ejemplo)
terminan solos aunque el servicio ya esté detenido (0.84.0): espera a que no quede ninguno.

```bash
systemctl stop growth.target
while pgrep -u growth -f 'horizon:work' >/dev/null; do sleep 2; done   # si no quieres esperar: pkill -9 -u growth -f horizon:work
```

### 1.1 Las llaves de los datos

`APP_KEY` abre los nombres, correos y teléfonos, e `IGR_BLIND_INDEX_KEY` los busca: **tienen que ser las de la copia**, no las que
creó `install.sh` en el servidor nuevo. Desde la 0.84.0 viajan con cada copia si el destino va cifrado:

```bash
STAMP=20261122T031500Z                                     # la misma copia de MariaDB que vas a restaurar
install -d -m 0700 /root/llaves && cd /root/llaves
rclone copy "<remoto>/config" . --include "$STAMP.tar.zst"
tar -I zstd -xf "$STAMP.tar.zst"                           # queda $STAMP/env, $STAMP/etc-growth/ y $STAMP/oauth-*.key
cp -p /opt/growth/shared/.env /root/llaves/env.instalador  # por si hay que volver
install -o root -g growth -m 0640 "$STAMP/env" /opt/growth/shared/.env
# Las llaves del conector MCP (si están): así no hay que volver a conectar los asistentes de cada cliente.
for k in private public; do
  [ -f "$STAMP/oauth-$k.key" ] && install -o growth -g growth -m 0600 "$STAMP/oauth-$k.key" /opt/growth/shared/storage/oauth-$k.key
done
```

- Va **el `.env` completo**, no solo las dos llaves: la copia de MariaDB trae también los usuarios de la base con sus
  contraseñas de antes, y son las que están en ese `.env`. Las de Redis y ClickHouse se ponen al día en el paso 4.
- `$STAMP/etc-growth/` es la configuración de `/etc/growth` de aquel día (destino de las copias, actualizador). En el servidor
  nuevo ya hay una: úsala solo para consultar o copiar lo que falte.
- Si la dirección del panel va a ser otra (un simulacro), cambia `APP_URL` y las demás direcciones en el `.env`.
- Al terminar, borra `/root/llaves`: ahí quedan las llaves en claro.
- **¿No hay carpeta `config/`?** La copia es de antes de la 0.84.0 o el destino no iba cifrado: pon `APP_KEY` e
  `IGR_BLIND_INDEX_KEY` desde el gestor de contraseñas en el `.env` del servidor nuevo, y conserva lo demás. En ese caso, después
  del paso 2 vuelve a darle a la app su usuario de MariaDB con la contraseña de este `.env` (`DB_PASSWORD`):
  `mariadb -e "ALTER USER 'igr'@'localhost' IDENTIFIED BY '…'; ALTER USER 'igr'@'127.0.0.1' IDENTIFIED BY '…'"`.

## 2. MariaDB

```bash
STAMP=20261122T031500Z                                     # la copia que vas a restaurar
mkdir -p /var/lib/growth-backups/restore && cd /var/lib/growth-backups/restore
rclone copy "<remoto>/mariadb" . --include "$STAMP.*"
tar -I zstd -xf "$STAMP.tar.zst"                           # queda la carpeta $STAMP, ya preparada

systemctl stop mariadb
mv /var/lib/mysql "/var/lib/mysql.antes-$(date +%s)"       # no borres nada hasta comprobar
mkdir /var/lib/mysql
mariadb-backup --copy-back --target-dir="/var/lib/growth-backups/restore/$STAMP"
chown -R mysql:mysql /var/lib/mysql
systemctl start mariadb
```

### Recuperar hasta un momento exacto (binlogs)

La copia trae la posición del binlog en que quedó: `cat $STAMP/mariadb_backup_binlog_info` (archivo y posición).
Para llegar, por ejemplo, a las 14:32 del día siguiente:

```bash
rclone copy "<remoto>/mariadb/binlogs" ./binlogs
# Desde el archivo y la posición de mariadb_backup_binlog_info, aplicando los binlogs siguientes en orden:
mariadb-binlog --start-position=<posición> --stop-datetime="2026-11-23 14:32:00" \
  binlogs/<archivo> binlogs/<los siguientes…> | mariadb
```

Los binlogs del día en curso que todavía no se cerraron están solo en el servidor original
(`/var/lib/mysql/mariadb-bin.*`): si sigue accesible, cópialos también.

### Los archivos de la app

Las fotos, audios y documentos de la bandeja, las fotos de las reseñas, las imágenes de las landing, los documentos de
«Lo que sabe», los PDF de reportes y facturas y los logos están en `<remoto>/files/current` (una réplica de
`/opt/growth/shared/storage/app` de la última copia; desde la 0.10.1). Lo que la app borró o reemplazó en una copia
queda en `<remoto>/files/deleted/<copia>` durante los días de conservación.

```bash
rclone copy "<remoto>/files/current" /opt/growth/shared/storage/app
chown -R growth:growth /opt/growth/shared/storage/app
# Recuperar algo que se borró después de la copia del 22: está en la papelera de la copia siguiente.
rclone lsf --dirs-only "<remoto>/files/deleted"
rclone copy "<remoto>/files/deleted/20261123T031500Z" /opt/growth/shared/storage/app --include "private/inbox/**"
```

No traen las importaciones de contactos ni las exportaciones de datos personales en curso (temporales): si había
una a medias, se vuelve a pedir desde el panel.

## 3. ClickHouse

El disco `backups` de ClickHouse apunta a `/var/lib/growth-backups/clickhouse/`. Una incremental necesita su
completa en el mismo disco (el manifiesto dice cuál es, campo `base`).

```bash
cd /var/lib/growth-backups/clickhouse
rclone copy "<remoto>/clickhouse" . --include "incr-20261125.*" --include "full-20261122.*"
chown clickhouse:clickhouse ./*.zip
clickhouse-client --query "DROP DATABASE IF EXISTS igr SYNC"     # solo en el servidor de destino
clickhouse-client --query "RESTORE DATABASE igr FROM Disk('backups', 'incr-20261125.zip')"
```

ClickHouse no tiene binlogs: lo que llegó después de la última copia se pierde en ClickHouse. Si el plugin de
los sitios guardaba esos eventos en su outbox, se pueden volver a pedir con una importación histórica
(`wp igr backfill --from=AAAA-MM-DD` en cada sitio).

## 4. Volver a levantar y verificar

```bash
# Redis y ClickHouse con las contraseñas del .env restaurado, la caché de configuración y los servicios (0.84.0).
/opt/growth/current/bin/growth-system reload-env
curl -fsS http://127.0.0.1:8080/health/ready        # status ok y la versión
```

En el panel abre un cliente: si se ven su nombre, correo y teléfono, las llaves son las correctas. Si salen vacíos o la pantalla
falla, el `.env` no es el de esa copia: repite el paso 1.1 con la carpeta `config/` de la misma fecha.


- `growth-php /opt/growth/current/hub/artisan migrate:status`: sin migraciones pendientes inesperadas.
- `growth-php /opt/growth/current/hub/artisan igr:clickhouse:migrate`: «ClickHouse ya está al día».
- Compara con el manifiesto de la copia: `SELECT COUNT(*) FROM contacts`, `orders`, `workspaces`… y
  `SELECT count() FROM igr.events` tienen que quedar entre los valores `before` y `after`.
- En el panel: un espacio de trabajo con datos, la conciliación de un sitio y los eventos de las últimas 24 h de
  la copia; en la bandeja, un chat con fotos o documentos (se ven dentro del chat).
- Mide el tiempo total (objetivo: menos de 2 horas).
- Cuando todo esté bien, borra `/var/lib/mysql.antes-*` y `/var/lib/growth-backups/restore`.

## 5. Registro del simulacro mensual

| Fecha | Copia restaurada | Tiempo | Resultado | Responsable |
|---|---|---|---|---|
| | | | | |
