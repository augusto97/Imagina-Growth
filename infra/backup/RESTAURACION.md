# Restauración y simulacro mensual

> Una copia que nunca se restauró no es una copia. La prueba automática (`growth-backup-verify`, cada domingo)
> restaura la última copia en una instancia temporal y compara los conteos; además, **cada mes** se hace un
> simulacro completo en un servidor aparte y se deja constancia en la tabla del final.

Todo es nativo (systemd), sin Docker. Rutas y nombres: `docs/despliegue.md`. Las copias están en el remoto de
rclone de `/etc/growth/backup.conf` (`GROWTH_BACKUP_REMOTE`: `growth-backup:growth` si se configuró desde el panel,
con la configuración de rclone en `/etc/growth/backup-rclone.conf`; a mano, p. ej. `storagebox-crypt:growth`).
Con el panel, los comandos de rclone de abajo van con `RCLONE_CONFIG=/etc/growth/backup-rclone.conf`:

```
<remoto>/mariadb/<AAAAMMDDTHHMMSSZ>.tar.zst          copia física preparada (mariadb-backup)
<remoto>/mariadb/<AAAAMMDDTHHMMSSZ>.manifest.json    conteos de antes y después de la copia
<remoto>/mariadb/binlogs/mariadb-bin.NNNNNN          binlogs cerrados (punto en el tiempo)
<remoto>/clickhouse/full-AAAAMMDD.zip                copia completa (domingos)
<remoto>/clickhouse/incr-AAAAMMDD.zip                incremental sobre la última completa
<remoto>/clickhouse/*.manifest.json
<remoto>/files/current/…                             réplica de shared/storage/app de la última copia (0.10.1)
<remoto>/files/deleted/<AAAAMMDDTHHMMSSZ>/…          lo que la app borró o reemplazó antes de esa copia
```

## 1. Preparar el servidor de destino

- **Simulacro:** un VPS temporal con Ubuntu 24.04 instalado con `install.sh` (otro dominio, otro `.env`, mismos
  remotos de rclone en **solo lectura**: copia `/root/.config/rclone/rclone.conf` y las dos contraseñas del
  remoto cifrado desde el gestor de contraseñas).
- **Con el destino del panel:** en el servidor nuevo, Plataforma → Copias de seguridad con **el mismo Storage Box,
  la misma carpeta y la misma frase de cifrado** (la del gestor de contraseñas) arma el mismo remoto
  `growth-backup:growth`; no hagas «Copia ahora» antes de restaurar. Sin el panel, el mismo remoto a mano:
  `rclone config create growth-storagebox sftp host=<servidor> user=<usuario> port=23 pass=<contraseña> --obscure` y
  `rclone config create growth-backup crypt remote=growth-storagebox:<carpeta> filename_encryption=standard
  directory_name_encryption=true password=<frase de cifrado> --obscure`.
- **Desastre real:** el servidor nuevo instalado con `install.sh` y el `.env` original
  (`/opt/growth/shared/.env`) restaurado desde el gestor de contraseñas: **`APP_KEY` e `IGR_BLIND_INDEX_KEY`
  tienen que ser los mismos**, si no los datos cifrados y las búsquedas por correo o teléfono no funcionan.

Antes de restaurar, detén la app para que nada escriba, y los horarios de las copias para que ninguna corra a
mitad de la restauración (una copia de una base a medias sería «la última»):

```bash
systemctl stop growth.target
systemctl stop growth-backup-mariadb.timer growth-backup-clickhouse.timer growth-backup-verify.timer
```

Si una copia nocturna corre igual antes de traer los archivos, no vacía la copia de los archivos: con la carpeta del
servidor vacía, falla con `files_empty` y deja `files/current` como estaba (0.10.2).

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
«Lo que sabe», los PDF de reportes y facturas y los logos están en `<remoto>/files/current`: una réplica de
`/opt/growth/shared/storage/app` hecha justo después de la base de la última copia (desde la 0.10.1). Lo que la app
borró o reemplazó antes de una copia quedó en `<remoto>/files/deleted/<copia>` durante los días de conservación.

**1. La réplica, siempre** (con la base de la última copia no hace falta nada más que el paso 3):

```bash
rclone copy "<remoto>/files/current" /opt/growth/shared/storage/app
```

**2. Solo si restauraste una base más vieja que la última copia** (otra copia o un punto en el tiempo anterior): los
adjuntos de la bandeja que esa base nombra y que la app borró después están en la papelera de las copias siguientes.
Trae solo esos (la lista sale de la base restaurada), no la papelera entera: ahí también está lo que se borró por
privacidad.

```bash
STAMP=20261122T031500Z                                     # la copia de la base que restauraste
cd /opt/growth/shared/storage/app
mariadb --batch --skip-column-names -e "SELECT CONCAT('private/', disk_path) FROM igr.message_attachments
  WHERE disk_path <> ''" | LC_ALL=C sort -u >/root/adjuntos.txt
for d in $(rclone lsf --dirs-only "<remoto>/files/deleted" | tr -d / | LC_ALL=C sort); do
  [[ $d < $STAMP ]] || rclone copy "<remoto>/files/deleted/$d" . --files-from /root/adjuntos.txt --ignore-existing
done
```

Los demás archivos (reseñas, landing, logos…) vuelven en su versión de la réplica. Para recuperar uno puntual que se
reemplazó o borró, búscalo con `rclone lsf -R "<remoto>/files/deleted/<copia>"` y tráelo con `rclone copyto`.

**3. Quitar los huérfanos de la bandeja y devolver los permisos.** Un archivo de la bandeja que la base restaurada no
nombra se borró después (por ejemplo, la supresión de los datos de un contacto): si se queda, nada lo vuelve a borrar.

```bash
cd /opt/growth/shared/storage/app
mariadb --batch --skip-column-names -e "SELECT CONCAT('private/', disk_path) FROM igr.message_attachments
  WHERE disk_path <> ''" | LC_ALL=C sort -u >/root/adjuntos.txt
find private/inbox -type f | LC_ALL=C sort >/root/en-disco.txt
LC_ALL=C comm -13 /root/adjuntos.txt /root/en-disco.txt >/root/huerfanos.txt    # en el disco y sin fila en la base
wc -l /root/huerfanos.txt                                  # revísalo antes de borrar
xargs -r -d '\n' rm -f -- </root/huerfanos.txt
LC_ALL=C comm -23 /root/adjuntos.txt /root/en-disco.txt | wc -l                 # los que nombra la base y faltan
chown -R growth:growth /opt/growth/shared/storage/app
rm -f /root/adjuntos.txt /root/en-disco.txt /root/huerfanos.txt
```

Los que nombra la base y faltan tienen que ser 0. La excepción: si aplicaste binlogs más allá de la última copia,
los adjuntos que llegaron después de esa copia no están en ninguna (la bandeja los muestra como «no disponible»).
Tampoco vuelven las importaciones de contactos ni las exportaciones de datos personales en curso (temporales): si
había una a medias, se vuelve a pedir desde el panel.

**Supresiones posteriores a la copia.** Con los binlogs hasta el final (punto en el tiempo), las supresiones que se
hicieron después de la copia se vuelven a aplicar solas. Si restauraste una base más vieja sin llegar hasta el final,
esos contactos volvieron: repite sus supresiones (las solicitudes de `data_requests` y las entradas `contact.deleted`
de `audit_logs` posteriores a la fecha de la copia, de la base original si sigue accesible, o del registro de
solicitudes del responsable) antes de abrir la app (`docs/cumplimiento.md` §9).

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
systemctl start growth.target
curl -fsS http://127.0.0.1:8080/health/ready        # status ok y la versión
```

- `growth-php /opt/growth/current/hub/artisan migrate:status`: sin migraciones pendientes inesperadas.
- `growth-php /opt/growth/current/hub/artisan igr:clickhouse:migrate`: «ClickHouse ya está al día».
- Compara con el manifiesto de la copia: `SELECT COUNT(*) FROM contacts`, `orders`, `workspaces`… y
  `SELECT count() FROM igr.events` tienen que quedar entre los valores `before` y `after`.
- En el panel: un espacio de trabajo con datos, la conciliación de un sitio y los eventos de las últimas 24 h de
  la copia; en la bandeja, un chat con fotos o documentos (se ven dentro del chat, no «Foto · no disponible»).
- Vuelve a encender los horarios de las copias:
  `systemctl start growth-backup-mariadb.timer growth-backup-clickhouse.timer growth-backup-verify.timer`.
- Mide el tiempo total (objetivo: menos de 2 horas).
- Cuando todo esté bien, borra `/var/lib/mysql.antes-*` y `/var/lib/growth-backups/restore`.

## 5. Registro del simulacro mensual

| Fecha | Copia restaurada | Tiempo | Resultado | Responsable |
|---|---|---|---|---|
| | | | | |
