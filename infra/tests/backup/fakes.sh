#!/usr/bin/env bash
# Comandos falsos para probar las copias sin MariaDB, ClickHouse, rclone ni Better Stack reales.
# Cada uno anota su llamada en $CALLS. Se crean en $FAKEBIN con make_fakes.

make_fakes() {
    # Nunca fuera de la carpeta temporal de la prueba: estos comandos reemplazarían a los reales.
    case ${FAKEBIN:-} in /tmp/growth-backup-test.?*/bin) ;; *) echo "FAKEBIN inválido: «${FAKEBIN:-}»" >&2; exit 2 ;; esac
    mkdir -p "$FAKEBIN"

    # mariadb-backup: --backup crea un datadir de mentira, --prepare lo marca. FAKE_FAIL=mariadb-backup falla.
    cat >"$FAKEBIN/mariadb-backup" <<'SH'
#!/usr/bin/env bash
echo "mariadb-backup $*" >>"$CALLS"
[ "${FAKE_FAIL:-}" = "mariadb-backup" ] && exit 3
for a in "$@"; do case $a in --target-dir=*) dir=${a#--target-dir=} ;; esac; done
case " $* " in
  *" --backup "*) mkdir -p "$dir/igr"; echo "datos" >"$dir/ibdata1"; echo "tabla" >"$dir/igr/contacts.ibd" ;;
  *" --prepare "*) touch "$dir/prepared" ;;
esac
SH

    # mariadb: responde las consultas que hacen los scripts. Con --socket=…restore-check, responde la
    # instancia temporal (FAKE_RESTORED_*).
    cat >"$FAKEBIN/mariadb" <<'SH'
#!/usr/bin/env bash
q=""; restored=0
while [ $# -gt 0 ]; do
  case $1 in
    -e) q=$2; shift ;;
    --socket=*restore-check*) restored=1 ;;
  esac
  shift
done
echo "mariadb[$restored] $q" >>"$CALLS"
case $q in
  "SHOW BINARY LOGS")
    [ "${FAKE_BINLOGS:-1}" = "1" ] || exit 1
    printf 'mariadb-bin.000001\t100\nmariadb-bin.000002\t200\nmariadb-bin.000003\t300\n' ;;
  "SELECT @@datadir") echo "$FAKE_DATADIR/" ;;
  # Datos cifrados de la copia restaurada (0.84.0): los correos y teléfonos de FAKE_ENC_ROWS y, si no hay, el secreto de FAKE_ENC_USERS.
  *"email_bidx"* | *"phone_bidx"*)
    kind=email; [[ $q == *phone_bidx* ]] && kind=phone
    if [ $restored = 1 ] && [ -f "${FAKE_ENC_ROWS:-}" ]; then grep "^$kind	" "$FAKE_ENC_ROWS" || true; fi ;;
  *"two_factor_secret"*) if [ $restored = 1 ] && [ -f "${FAKE_ENC_USERS:-}" ]; then cat "$FAKE_ENC_USERS"; fi ;;
  *"table_schema = 'igr' AND table_name = '"*)
    t=${q##*table_name = \'}; t=${t%\'*}
    case " ${FAKE_KEY_TABLES:-workspaces users contacts orders} " in *" $t "*) echo 1 ;; *) echo 0 ;; esac ;;
  *"information_schema.tables WHERE table_schema = 'igr'"*)
    if [ $restored = 1 ]; then echo "${FAKE_RESTORED_TABLES:-${FAKE_TABLES:-120}}"; else echo "${FAKE_TABLES:-120}"; fi ;;
  "SELECT COUNT(*) FROM \`igr\`.\`"*)
    t=${q#*\`igr\`.\`}; t=${t%\`}
    var=FAKE_COUNT_$t; rvar=FAKE_RESTORED_COUNT_$t
    if [ $restored = 1 ]; then echo "${!rvar:-${!var:-10}}"; else echo "${!var:-10}"; fi ;;
  *) echo 0 ;;
esac
SH

    # mariadbd: «arranca» la instancia temporal: crea el socket y el pid y se queda corriendo.
    cat >"$FAKEBIN/mariadbd" <<'SH'
#!/usr/bin/env bash
echo "mariadbd $*" >>"$CALLS"
for a in "$@"; do
  case $a in --socket=*) sock=${a#--socket=} ;; --pid-file=*) pid=${a#--pid-file=} ;; --datadir=*) data=${a#--datadir=} ;; esac
done
[ -f "$data/prepared" ] || { echo "datadir sin preparar" >>"$CALLS"; exit 1; }
echo $$ >"$pid"
touch "$sock"
exec -a growth-fake-mariadbd sleep 300
SH

    # mariadb-admin: ping responde si el socket existe; shutdown mata la instancia temporal.
    cat >"$FAKEBIN/mariadb-admin" <<'SH'
#!/usr/bin/env bash
for a in "$@"; do case $a in --socket=*) sock=${a#--socket=} ;; esac; done
echo "mariadb-admin $*" >>"$CALLS"
case " $* " in
  *" ping "*) [ -e "$sock" ] ;;
  *" shutdown "*) pidf=$(dirname "$sock")/mariadbd.pid; [ -f "$pidf" ] && kill "$(cat "$pidf")" 2>/dev/null; rm -f "$sock" ;;
esac
SH

    # clickhouse-client: BACKUP crea el zip en el disco «backups»; conteos con FAKE_CH_*.
    # Guarda el archivo de configuración que recibió para revisar que la contraseña va ahí y no en la línea.
    cat >"$FAKEBIN/clickhouse-client" <<'SH'
#!/usr/bin/env bash
cfg=""; q=""
while [ $# -gt 0 ]; do
  case $1 in --config-file) cfg=$2; shift ;; --query) q=$2; shift ;; esac
  shift
done
echo "clickhouse $q" >>"$CALLS"
echo "argv: $*" >>"$CALLS"
if [ -n "$cfg" ]; then
  cp "$cfg" "$TMPROOT/last-ch-config.xml"
  stat -c '%a' "$cfg" >"$TMPROOT/last-ch-config.mode"
fi
disk=$GROWTH_BACKUP_DIR/clickhouse
case $q in
  "BACKUP DATABASE"*)
    name=${q#*Disk(\'backups\', \'}; name=${name%%\'*}
    echo "parcial" >"$disk/$name"
    [ "${FAKE_FAIL:-}" = "ch-backup" ] && exit 4
    echo "copia" >"$disk/$name" ;;
  "RESTORE DATABASE"*)
    name=${q#*Disk(\'backups\', \'}; name=${name%%\'*}
    [ -f "$disk/$name" ] || { echo "no existe $name" >&2; exit 5; } ;;
  *"FROM system.tables WHERE database = 'growth_restore_check'"*) echo "${FAKE_CH_RESTORED_TABLES:-${FAKE_CH_TABLES:-5}}" ;;
  *"FROM system.tables WHERE database = 'igr'"*) echo "${FAKE_CH_TABLES:-5}" ;;
  *"\`growth_restore_check\`.events"*) echo "${FAKE_CH_RESTORED_EVENTS:-${FAKE_CH_EVENTS:-1000}}" ;;
  *"\`igr\`.events"*) echo "${FAKE_CH_EVENTS:-1000}" ;;
  "DROP DATABASE"*) : ;;
  *) echo 0 ;;
esac
SH

    # rclone: el remoto «remote:…» es la carpeta $FAKE_REMOTE/….
    cat >"$FAKEBIN/rclone" <<'SH'
#!/usr/bin/env bash
echo "rclone $*" >>"$CALLS"
map() { case $1 in remote:*) echo "$FAKE_REMOTE/${1#remote:}" ;; *) echo "$1" ;; esac; }
cmd=$1; shift
args=(); includes=(); excludes=(); minage=""; backupdir=""; dirsonly=0; filesonly=0; ignore=0
while [ $# -gt 0 ]; do
  case $1 in
    --include) includes+=("$2"); shift ;;
    --exclude) excludes+=("$2"); shift ;;
    --min-age) minage=$2; shift ;;
    --backup-dir) backupdir=$2; shift ;;
    --dirs-only) dirsonly=1 ;;
    --files-only) filesonly=1 ;;
    --ignore-existing) ignore=1 ;;
    --*) ;;
    *) args+=("$1") ;;
  esac
  shift
done
[ "${FAKE_FAIL:-}" = "rclone-$cmd" ] && { echo "ERROR : ${FAKE_RCLONE_ERR:-falla de prueba}" >&2; exit 5; }
# --exclude '/carpeta/**' (anclado a la raíz del origen), como lo usa la copia de los archivos de la app.
excluded() { local f=$1 p; for p in "${excludes[@]}"; do p=${p#/}; p=${p%/\*\*}; [[ $f == "$p"/* ]] && return 0; done; return 1; }
matches() { local f=$1 p; [ ${#includes[@]} -eq 0 ] && return 0; for p in "${includes[@]}"; do
  if [[ $p == */\*\* ]]; then [[ $f == "${p%/\*\*}"/* ]] && return 0; else [[ $f == $p ]] && return 0; fi; done; return 1; }
case $cmd in
  # Como el de verdad: varios remotos en varias escrituras (con «grep -q» detrás y pipefail, la segunda fallaba al azar).
  listremotes) echo "remote:"; sleep 0.02; echo "zz-destino:" || exit 1 ;;
  config)
    # config show REMOTO: cifrado (crypt) salvo que FAKE_REMOTE_TYPE diga otra cosa; FAKE_NO_DATA=1: solo cifra los nombres.
    [ "${args[0]:-}" = show ] || exit 1
    case ${args[1]:-} in
      remote) echo "[remote]"; echo "type = ${FAKE_REMOTE_TYPE:-crypt}"
        case ${FAKE_REMOTE_TYPE:-crypt} in
          crypt) echo "remote = caja:growth"; echo "password = *** ENCRYPTED ***"; [ -z "${FAKE_NO_DATA:-}" ] || echo "no_data_encryption = true" ;;
          alias) echo "remote = ${FAKE_ALIAS_TO:-cifrado:growth}" ;;
        esac ;;
      cifrado) printf '[cifrado]\ntype = crypt\nremote = caja:growth\npassword = *** ENCRYPTED ***\n' ;;
      caja) printf '[caja]\ntype = sftp\nhost = caja.test\n' ;;
      *) echo "Couldn't find type of fs" >&2; exit 1 ;;
    esac ;;
  copy)
    src=$(map "${args[0]}"); dst=$(map "${args[1]}"); mkdir -p "$dst"
    (cd "$src" && find . -type f | sed 's|^\./||') | while IFS= read -r f; do
      excluded "$f" && continue
      [ $ignore = 1 ] && [ -e "$dst/$f" ] && continue
      if matches "$f"; then mkdir -p "$dst/$(dirname "$f")"; cp -p "$src/$f" "$dst/$f"; fi
    done ;;
  lsjson)
    # Como el de verdad: sin la carpeta, falla y lo dice.
    dir=$(map "${args[0]}"); [ -d "$dir" ] || { echo "ERROR : : error listing: directory not found" >&2; exit 3; }
    (cd "$dir" && find . -maxdepth 1 -type f -printf '%P\t%s\t%TY-%Tm-%TdT%TH:%TM:%TSZ\n') | jq -Rcs 'split("\n") | map(select(. != "") | split("\t") | {Path: .[0], Name: .[0], Size: (.[1] | tonumber), ModTime: .[2], IsDir: false})' ;;
  copyto)
    src=$(map "${args[0]}"); dst=$(map "${args[1]}"); mkdir -p "$(dirname "$dst")"; cp -p "$src" "$dst" ;;
  lsf)
    dir=$(map "${args[0]}"); [ -d "$dir" ] || exit 0
    dirs() { (cd "$dir" && find . -mindepth 1 -maxdepth 1 -type d | sed 's|^\./||; s|$|/|'); }
    if [ $dirsonly = 1 ]; then dirs; exit 0; fi
    # Como el de verdad: --include filtra los archivos, pero las carpetas salen igual.
    [ $filesonly = 1 ] || dirs
    (cd "$dir" && find . -maxdepth 1 -type f | sed 's|^\./||') | while IFS= read -r f; do if matches "$f"; then echo "$f"; fi; done ;;
  sync)
    # Réplica: copia lo nuevo o cambiado; lo que sobra en el destino (y lo que se reemplaza) va a --backup-dir.
    src=$(map "${args[0]}"); dst=$(map "${args[1]}"); bdir=""; [ -n "$backupdir" ] && bdir=$(map "$backupdir")
    mkdir -p "$dst"
    keep() { if [ -n "$bdir" ]; then mkdir -p "$bdir/$(dirname "$1")"; mv "$dst/$1" "$bdir/$1"; else rm -f "$dst/$1"; fi; }
    (cd "$src" && find . -type f | sed 's|^\./||') | while IFS= read -r f; do
      excluded "$f" && continue
      if [ -f "$dst/$f" ] && ! cmp -s "$src/$f" "$dst/$f"; then keep "$f"; fi
      [ -f "$dst/$f" ] || { mkdir -p "$dst/$(dirname "$f")"; cp -p "$src/$f" "$dst/$f"; }
    done
    (cd "$dst" && find . -type f | sed 's|^\./||') | while IFS= read -r f; do
      excluded "$f" && continue
      [ -f "$src/$f" ] || keep "$f"
    done ;;
  purge)
    dir=$(map "${args[0]}"); rm -rf "$dir" ;;
  delete)
    dir=$(map "${args[0]}"); days=${minage%d}; [ -d "$dir" ] || exit 0
    (cd "$dir" && find . -type f -mmin +$((days * 1440)) | sed 's|^\./||') | while IFS= read -r f; do
      if matches "$f"; then rm -f "$dir/$f"; fi
    done ;;
esac
SH

    # curl: anota la URL (el último argumento). FAKE_CURL_EXIT simula una caída de Better Stack.
    cat >"$FAKEBIN/curl" <<'SH'
#!/usr/bin/env bash
echo "curl ${*: -1}" >>"$CALLS"
exit "${FAKE_CURL_EXIT:-0}"
SH

    chmod +x "$FAKEBIN"/*
}
