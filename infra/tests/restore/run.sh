#!/usr/bin/env bash
# Pruebas rápidas de backup/growth-restore (docs/despliegue.md §6.2) con comandos falsos: qué copias muestra, con cuáles llaves
# abre los datos, cuándo se niega y cómo vuelve atrás. La restauración entera, en un Ubuntu de verdad, está en
# infra/tests/install/e2e-restore.sh.
# shellcheck disable=SC1091,SC2015,SC2016,SC2034,SC2317  # «A && ok || bad» son las aserciones; varias variables las lee growth-restore
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
# shellcheck source=../backup/fakes.sh
. "$HERE/../backup/fakes.sh"
PASS=0 FAILS=0 T=""
ok() { PASS=$((PASS + 1)); }
bad() { FAILS=$((FAILS + 1)); printf '  ✗ [%s] %s\n' "$T" "$*"; }
eq() { [[ $1 == "$2" ]] && ok || bad "${3:-}: esperaba «$2», obtuve «$1»"; }
has() { grep -qF -- "$2" <<<"$1" && ok || bad "${3:-}: falta «$2» en «$1»"; }
hasnt() { grep -qF -- "$2" <<<"$1" && bad "${3:-}: sobra «$2»" || ok; }

TMPROOT=$(mktemp -d /tmp/growth-backup-test.XXXXXX) || exit 2
trap 'pkill -f growth-fake-mariadbd 2>/dev/null; rm -rf "$TMPROOT"' EXIT
export TMPROOT FAKEBIN=$TMPROOT/bin CALLS=$TMPROOT/calls.log FAKE_REMOTE=$TMPROOT/remote FAKE_DATADIR=$TMPROOT/mysql
export GROWTH_BACKUP_DIR=$TMPROOT/backups GROWTH_BACKUP_CONF=$TMPROOT/backup.conf GROWTH_ENV_FILE=$TMPROOT/shared/.env GROWTH_STATE_DIR=$TMPROOT/shared/state
export GROWTH_FILES_DIR=$TMPROOT/shared/storage/app GROWTH_STORAGE_DIR=$TMPROOT/shared/storage GROWTH_ETC=$TMPROOT/etc GROWTH_ROOT=$TMPROOT/growth
export GROWTH_RESTORE_DIR=$TMPROOT/restore GROWTH_MYSQL_DIR=$TMPROOT/mysql GROWTH_REDIS_QUEUE_DIR=$TMPROOT/redis-queue GROWTH_CADDYFILE=$TMPROOT/Caddyfile GROWTH_CADDY_DATA=$TMPROOT/caddy
export GROWTH_MYSQL_USER=- GROWTH_CLICKHOUSE_OWNER=- GROWTH_APP_USER=- GROWTH_RESTORE_TEST=1 GROWTH_RESTORE_INLINE=1 GROWTH_LOCK_FILE=$TMPROOT/lock
export MARIADBD=$FAKEBIN/mariadbd PHP=${GROWTH_TEST_PHP:-php} PATH="$FAKEBIN:$PATH"
unset RCLONE_CONFIG
make_fakes
: >"$CALLS"
printf '#!/usr/bin/env bash\necho "systemctl $*" >>"$CALLS"\ncase $1 in is-active) echo inactive; exit 3 ;; is-enabled) exit 1 ;; show) echo inactive ;; esac\n' >"$FAKEBIN/systemctl"
chmod +x "$FAKEBIN/systemctl"
R=$FAKE_REMOTE/growth
mkdir -p "$R/mariadb" "$R/config" "$R/clickhouse" "$GROWTH_BACKUP_DIR" "$GROWTH_STATE_DIR" "$GROWTH_STORAGE_DIR" "$GROWTH_ETC" "$GROWTH_RESTORE_DIR" "$GROWTH_MYSQL_DIR" "$GROWTH_ROOT/releases/1.2.3/hub/database/migrations"
ln -s "$GROWTH_ROOT/releases/1.2.3" "$GROWTH_ROOT/current"
echo 'GROWTH_BACKUP_REMOTE=remote:growth' >"$GROWTH_BACKUP_CONF"
APP=base64:TExBVkVERUxBQVBQREVQUlVFQkExMjM0NTY3ODkwMTI= INDEX=base64:SU5ESUNFQ0lFR09ERVBSVUVCQTEyMzQ1Njc4OTAxMjM=
OTHER=base64:T1RSQUxMQVZFREVMQUFQUERFUFJVRUJBMTIzNDU2Nzg=
cat >"$GROWTH_ENV_FILE" <<ENV
APP_URL=https://panel.ejemplo.test
APP_KEY=$APP
IGR_BLIND_INDEX_KEY=$INDEX
DB_DATABASE=igr
DB_USERNAME=igr
DB_PASSWORD=la-de-este-servidor
REDIS_PASSWORD=redis-de-aqui
CLICKHOUSE_PASSWORD=ch-de-aqui
IGR_ML_TOKEN=ml-de-aqui
REVERB_APP_KEY=reverb-de-aqui
ENV

BIN="$HERE/../../backup/growth-restore"
export GROWTH_ENV_TOOL="$HERE/../../bin/growth-env"
# shellcheck source=../../backup/growth-restore
. "$BIN"
set +e +E
trap - ERR
artisan() { echo "artisan $*" >>"$CALLS"; }
apply_env() { echo "apply_env" >>"$CALLS"; }
start_db() { echo "start_db" >>"$CALLS"; }
ch() { echo "ch $1" >>"$CALLS"; case $1 in *"system.databases WHERE name = 'igr_antes'"*) echo "${FAKE_CH_ANTES:-0}" ;; *"system.databases"*) echo 0 ;; *) echo 0 ;; esac; }

T="qué copias hay"
copy() { echo "$1" >"$R/mariadb/$1.tar.zst"; printf '{"stamp":"%s","database":"igr","before":{"tables":120,"contacts":10,"orders":10},"after":{"tables":120,"contacts":12,"orders":10}}\n' "$1" >"$R/mariadb/$1.manifest.json"; }
for d in 20261226 20261227 20261228; do copy "${d}T031500Z"; done
echo a >"$R/mariadb/20261229T031500Z.tar.zst" # subió a medias: sin manifiesto
echo x >"$R/config/20261228T031500Z.tar.zst"
for n in full-20261227-034500 incr-20261228-034500; do echo x >"$R/clickhouse/$n.zip"; echo '{}' >"$R/clickhouse/$n.manifest.json"; done
echo x >"$R/clickhouse/incr-20261225-034500.zip" # sin manifiesto
touch -d 2026-12-27T03:46:00Z "$R"/clickhouse/full-*
touch -d 2026-12-28T03:46:00Z "$R"/clickhouse/incr-20261228*
json=$(TZ=UTC copies_json remote:growth)
eq "$(jq -r '[.[].stamp] | join(" ")' <<<"$json")" "20261228T031500Z 20261227T031500Z 20261226T031500Z" "de la más nueva a la más vieja, sin la que no terminó"
eq "$(jq -c '[.[].keys]' <<<"$json")" "[true,false,false]" "cuáles traen las llaves"
eq "$(jq -r '[.[].events] | join(" ")' <<<"$json")" "incr-20261228-034500.zip full-20261227-034500.zip full-20261227-034500.zip" "la actividad más cercana"
out=$(TZ=UTC YES=0 cmd_lista 2>&1)
has "$out" "28 de diciembre de 2026, 03:15 UTC" "la fecha, legible"
has "$out" "sin las llaves" "avisa si no trae las llaves"
has "$out" "sudo growth-restore restaurar 20261228T031500Z" "el comando"
eq "$(stamp_time 20261228T031500Z)" "2026-12-28 03:15:00" "la hora de una copia"
stamp_time '20261228T031500Z;x' >/dev/null && bad "aceptó un nombre raro" || ok

T="la lista para el panel"
copies_publish remote:growth
eq "$(jq -c '[.copies | length, .[]?] | .[0]' "$GROWTH_STATE_DIR/backup-copies.json")" 3 "se publica"
eq "$(stat -c %a "$GROWTH_STATE_DIR/backup-copies.json")" 644 "la app la puede leer"
FAKE_FAIL=rclone-lsjson copies_publish remote:growth
eq "$(jq -c '[(.copies | length), (.error.code != null), (.updated_at != null)]' "$GROWTH_STATE_DIR/backup-copies.json")" "[3,true,true]" "si el destino no contesta, deja la que había y dice por qué"
mkdir -p "$FAKE_REMOTE/vacio"
copies_publish remote:vacio
eq "$(jq -c '[.copies, .error]' "$GROWTH_STATE_DIR/backup-copies.json")" "[[],null]" "un destino nuevo no es un error"

T="se niega antes de tocar nada"
YES=1
out=$(cmd_restaurar 20200101T000000Z 2>&1) && bad "aceptó una copia que no está" || has "$out" "no está en" "dice que no está"
out=$(cmd_restaurar 'x;rm' 2>&1) && bad "aceptó un nombre raro" || has "$out" "no es el nombre de una copia" "dice que no es una copia"
out=$(cmd_restaurar 2>&1) && bad "siguió sin decir a cuál" || has "$out" "falta decir a cuál copia" "pide la copia"
out=$(GROWTH_BACKUP_REMOTE=nada:x cmd_lista 2>&1) && bad "siguió sin destino" || has "$out" "la misma frase de cifrado" "dice cómo poner el destino"
out=$(GROWTH_BACKUP_REMOTE=remote:vacio cmd_lista 2>&1) && bad "dijo que hay copias" || has "$out" "con otra frase, las copias no se ven" "destino vacío"
mkdir -p "$OLD"
out=$(cmd_restaurar 20261228T031500Z 2>&1) && bad "empezó otra encima" || has "$out" "restauración sin cerrar" "una a la vez"
put fase pausa
out=$(cmd_terminar 2>&1) && bad "cerró una a medias" || has "$out" "no terminó" "no se cierra una a medias"
out=$(cmd_estado 2>&1) && bad "dijo que está bien" || has "$out" "quedó a medias" "estado lo dice"
rmdir "$OLD"
out=$(cmd_volver 2>&1) && bad "deshizo sin nada que deshacer" || has "$out" "no hay ninguna restauración" "nada que deshacer"
eq "$(ls -A "$GROWTH_MYSQL_DIR")" "" "la base no se tocó"

T="con cuáles llaves se abre"
enc() { # enc APP_KEY IGR_BLIND_INDEX_KEY: un correo cifrado como lo guarda la app
    "$PHP" -r '
        [, $app, $index] = $argv; $key = base64_decode(substr($app, 7)); $iv = random_bytes(16);
        $enc = openssl_encrypt("ana@cliente.test", "aes-256-cbc", $key, 0, $iv); $iv64 = base64_encode($iv);
        $payload = base64_encode(json_encode(["iv" => $iv64, "value" => $enc, "mac" => hash_hmac("sha256", $iv64.$enc, $key), "tag" => ""]));
        $wk = hash_hkdf("sha256", base64_decode(substr($index, 7)), 32, "igr-blind-index", "7");
        echo "email\t7\t", $payload, "\t", hash_hmac("sha256", "email:ana@cliente.test", $wk), "\n";' "$1" "$2"
}
export FAKE_ENC_ROWS=$TMPROOT/filas
S=20261228T031500Z
SOCK=$TMPROOT/restore-check.sock
mkdir -p "$WORK/llaves/$S"
sed "s#^APP_KEY=.*#APP_KEY=$OTHER#; s#=la-de-este-servidor#=la-de-antes#; s#=redis-de-aqui#=redis-de-antes#; s#=reverb-de-aqui#=reverb-de-antes#; s#=ml-de-aqui#=ml-de-antes#" "$GROWTH_ENV_FILE" >"$WORK/llaves/$S/env"
enc "$APP" "$INDEX" >"$FAKE_ENC_ROWS"
pick_keys igr "$S"; eq "$(get llaves)" servidor "las de este servidor abren la copia"
enc "$OTHER" "$INDEX" >"$FAKE_ENC_ROWS"
pick_keys igr "$S"; eq "$(get llaves)" copia "un servidor nuevo usa las de la copia"
: >"$FAKE_ENC_ROWS"
pick_keys igr "$S"; eq "$(get llaves)" copia "sin datos cifrados y con otras llaves, las de la copia"
enc "$OTHER" "$INDEX" >"$FAKE_ENC_ROWS"
out=$(pick_keys igr 20261227T031500Z 2>&1) && bad "siguió con datos que no se pueden leer" || has "$out" "no trae las suyas" "nadie las abre"
hasnt "$out" "$OTHER" "no muestra una llave"
sed -i 's#^APP_URL=.*#APP_URL=https://otro.ejemplo.test#' "$WORK/llaves/$S/env"
out=$(pick_keys igr "$S" 2>&1) && bad "aceptó la copia de otro dominio" || has "$out" "otro.ejemplo.test" "otro dominio"
sed -i 's#^APP_URL=.*#APP_URL=https://panel.ejemplo.test/#' "$WORK/llaves/$S/env"

T="las llaves de la copia, sin lo propio de este servidor"
mkdir -p "$OLD"
cp "$GROWTH_ENV_FILE" "$TMPROOT/env-antes"
chmod 640 "$GROWTH_ENV_FILE"
put copia "$S"
swap_keys
eq "$(env_get APP_KEY)" "$OTHER" "la llave de los datos es la de la copia"
eq "$(env_get REVERB_APP_KEY)" reverb-de-antes "lo demás también"
eq "$(env_get DB_PASSWORD) $(env_get REDIS_PASSWORD) $(env_get IGR_ML_TOKEN) $(env_get CLICKHOUSE_PASSWORD)" "la-de-este-servidor redis-de-aqui ml-de-aqui ch-de-aqui" "las contraseñas de los servicios son las de aquí"
eq "$(grep -c ^DB_PASSWORD= "$GROWTH_ENV_FILE")" 1 "sin repetir"
eq "$(stat -c %a "$GROWTH_ENV_FILE")" 640 "con sus permisos"
cmp -s "$OLD/env" "$TMPROOT/env-antes" && ok || bad "guarda el de antes"

T="la copia tiene que estar completa"
mkdir -p "$WORK/mysql"; touch "$WORK/mysql/prepared"
cp "$R/mariadb/$S.manifest.json" "$TMPROOT/m.json"
FAKE_COUNT_contacts=11 FAKE_TABLES=120 open_copy igr "$TMPROOT/m.json" >/dev/null 2>&1 && ok || bad "rechazó una copia buena"
stop_copy
out=$(export FAKE_COUNT_contacts=7; open_copy igr "$TMPROOT/m.json" 2>&1) && bad "aceptó una copia a la que le faltan contactos" || has "$out" "contacts: 7, y se copiaron 10" "dice qué falta"
pkill -f growth-fake-mariadbd 2>/dev/null
rm -f "$WORK/mysql/prepared"
out=$(open_copy igr "$TMPROOT/m.json" 2>&1) && bad "aceptó una base que no abre" || has "$out" "no abre" "una base que no abre"

T="una copia más nueva que la app"
touch "$GROWTH_ROOT/current/hub/database/migrations/2026_01_01_000000_una.php"
csql() { printf '2026_01_01_000000_una\n'; }
(check_version igr) >/dev/null 2>&1 && ok || bad "rechazó una que conoce"
csql() { printf '2026_01_01_000000_una\n2027_01_01_000000_dos\n'; }
out=$(check_version igr 2>&1) && bad "aceptó una más nueva" || has "$out" "versión más nueva que la 1.2.3" "lo dice"

T="los archivos"
mkdir -p "$GROWTH_FILES_DIR/a" "$R/files/current/a" "$R/files/deleted/20261227T031500Z/a" "$R/files/deleted/20261229T031500Z/a" "$R/files/deleted/20261230T031500Z/a" "$R/files/current/private/exports"
echo hoy >"$GROWTH_FILES_DIR/a/queda"; echo copia >"$R/files/current/a/queda"
echo si >"$R/files/current/a/falta"
echo viejo >"$R/files/deleted/20261227T031500Z/a/borrado-antes"
echo "el de ese día" >"$R/files/deleted/20261229T031500Z/a/cambio"; echo "uno después" >"$R/files/deleted/20261230T031500Z/a/cambio"; echo "el de hoy" >"$R/files/current/a/cambio"
echo no >"$R/files/current/private/exports/datos.csv"
REMOTE=remote:growth bring_files "$S" >/dev/null 2>&1 || bad "falló"
eq "$(cat "$GROWTH_FILES_DIR/a/queda")" hoy "lo que hay no se cambia"
eq "$(cat "$GROWTH_FILES_DIR/a/falta")" si "lo que falta, llega"
eq "$(cat "$GROWTH_FILES_DIR/a/cambio")" "el de ese día" "lo que se cambió después, como estaba ese día"
[[ ! -e $GROWTH_FILES_DIR/a/borrado-antes ]] && ok || bad "trajo algo que ya no estaba el día de la copia"
[[ ! -e $GROWTH_FILES_DIR/private/exports/datos.csv ]] && ok || bad "trajo una exportación"

T="volver atrás desde cualquier punto"
echo nueva >"$GROWTH_MYSQL_DIR/base"; mkdir -p "$OLD/mysql" "$OLD/redis-queue" "$GROWTH_REDIS_QUEUE_DIR" "$GROWTH_BACKUP_DIR/mariadb/binlogs"
echo vieja >"$OLD/mysql/base"; echo colas >"$OLD/redis-queue/dump"
put binlog 000007
touch "$GROWTH_BACKUP_DIR/mariadb/binlogs/mariadb-bin.000007" "$GROWTH_BACKUP_DIR/mariadb/binlogs/mariadb-bin.000009"
: >"$CALLS"
(FAKE_CH_ANTES=1 put_back) && ok || bad "no volvió"
eq "$(cat "$GROWTH_MYSQL_DIR/base") $(cat "$GROWTH_REDIS_QUEUE_DIR/dump")" "vieja colas" "la base y las colas de antes"
cmp -s "$GROWTH_ENV_FILE" "$TMPROOT/env-antes" && ok || bad "las llaves de antes"
has "$(cat "$CALLS")" 'RENAME DATABASE `igr_antes` TO `igr`' "la actividad de antes"
eq "$(ls "$GROWTH_BACKUP_DIR/mariadb/binlogs")" mariadb-bin.000007 "quita los binlogs de la base que se quitó"
: >"$CALLS"
(put_back) && ok || bad "la segunda vez falla"
eq "$(cat "$GROWTH_MYSQL_DIR/base")" vieja "otra vez: nada cambia"
hasnt "$(cat "$CALLS")" "DROP DATABASE" "ni borra la actividad que ya volvió"

T="el aviso de la pausa"
printf '{\n\tadmin unix//run/caddy/admin.sock\n\tservers {\n\t\ttrusted_proxies static 10.0.0.0/8 173.245.48.0/20\n\t}\n}\n' >"$GROWTH_CADDYFILE"
mkdir -p "$GROWTH_CADDY_DATA/certificates/x/tienda.ejemplo.test"; touch "$GROWTH_CADDY_DATA/certificates/x/tienda.ejemplo.test/tienda.ejemplo.test.crt"
out=$(caddy_pause)
has "$out" "admin unix//run/caddy/admin.sock" "conserva cómo se le habla a Caddy"
has "$out" "panel.ejemplo.test {" "el panel"
has "$out" "tienda.ejemplo.test {" "los dominios de los clientes"
has "$out" "respond 503" "con el aviso"

T="el avance en pantalla"
# systemctl contesta, en orden, lo de este archivo (una línea por pregunta); vacío es que no contestó.
printf 'active\n\n\nactive\nfailed\nexit-code\n' >"$TMPROOT/responde"
systemctl() {
    [[ $1 == show ]] || return 0
    local line
    line=$(head -n1 "$TMPROOT/responde")
    sed -i 1d "$TMPROOT/responde"
    [[ $line != failed && $line != inactive ]] || printf 'lo último: qué hacer ahora' >>"$LOG" # justo antes de terminar
    [[ -n $line ]] || return 1
    echo "$line"
}
sleep() { :; }
printf 'va por la mitad\n' >"$LOG"
out=$(follow) && bad "dijo que salió bien" || eq "$out" "$(printf 'va por la mitad\nlo último: qué hacer ahora')" "muestra todo el registro, una vez, hasta la última línea"
eq "$(wc -l <"$TMPROOT/responde")" 0 "esperó hasta que terminó de verdad"
printf 'inactive\nsuccess\n' >"$TMPROOT/responde"
follow >/dev/null && ok || bad "no vio que terminó bien"
unset -f systemctl sleep

T="ayuda"
out=$(bash "$BIN" 2>&1); has "$out" "sudo growth-restore volver" "la ayuda"
bash "$BIN" borrar-todo >/dev/null 2>&1 && bad "aceptó un comando que no existe" || ok

printf '\n%d bien, %d mal\n' "$PASS" "$FAILS"
[[ $FAILS -eq 0 ]]
