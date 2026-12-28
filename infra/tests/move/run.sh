#!/usr/bin/env bash
# Pruebas rápidas de bin/growth-move, sin red ni servidores: cómo compara los datos, la línea que une los dos servidores, el
# Caddyfile del servidor de antes y la confianza en su IP. La mudanza entera, con dos servidores de verdad, está en
# infra/tests/install/e2e-move.sh.
# shellcheck disable=SC1091,SC2015,SC2016,SC2034,SC2317  # «A && ok || bad» son las aserciones; varias variables las lee growth-move
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
PASS=0 FAILS=0 T=""
ok() { PASS=$((PASS + 1)); }
bad() { FAILS=$((FAILS + 1)); printf '  ✗ [%s] %s\n' "$T" "$*"; }
eq() { [[ $1 == "$2" ]] && ok || bad "${3:-}: esperaba «$2», obtuve «$1»"; }
has() { grep -qF -- "$2" <<<"$1" && ok || bad "${3:-}: falta «$2» en «$1»"; }
hasnt() { grep -qF -- "$2" <<<"$1" && bad "${3:-}: sobra «$2»" || ok; }

# shellcheck source=../../bin/growth-move
. "$HERE/../../bin/growth-move"
set +e +E
trap - ERR
W=$(mktemp -d)
trap 'rm -rf "$W"' EXIT
WORK=$W/estado ETC_DIR=$W/etc CADDYFILE=$W/Caddyfile CADDY_DATA=$W/caddy
mkdir -p "$WORK" "$ETC_DIR" "$CADDY_DATA/certificates/local/panel.ejemplo.test"

T="comparar los datos"
cat >"$W/alla" <<'EOF'
m contacts 1000
m jobs 40
m messages 5000
c events MergeTree 100000
c kpi SummingMergeTree 900
EOF
cp "$W/alla" "$W/aqui"
out=$(compare "$W/alla" "$W/aqui" exacto) && ok || bad "iguales: $out"
diff_as() { # diff_as <sed> <modo> <bien|mal> <lo que dice>
    local got=bien
    sed "$1" "$W/alla" >"$W/aqui"
    out=$(compare "$W/alla" "$W/aqui" "$2") || got=mal
    eq "$got" "$3" "$2 con «$1»"
    [[ -z ${4:-} ]] || has "$out" "$4" "$2 con «$1»"
}
diff_as 's/contacts 1000/contacts 999/' exacto mal "contacts: 1000 allá, 999 aquí"
diff_as 's/jobs 40/jobs 41/' exacto mal "jobs"
diff_as '/m jobs/d' exacto mal "falta la tabla jobs"
diff_as '/c kpi/d' exacto mal "falta la tabla de eventos kpi"
diff_as '$a m otra 1' exacto mal "sobra la tabla otra"
diff_as 's/MergeTree 100000/MergeTree 99000/' exacto bien
diff_as 's/MergeTree 100000/MergeTree 100001/' exacto mal "eventos en events"
diff_as 's/MergeTree 100000/MergeTree 60000/' exacto mal "eventos en events"
diff_as 's/contacts 1000/contacts 1005/;s/jobs 40/jobs 900/' ensayo bien
diff_as 's/contacts 1000/contacts 700/' ensayo mal "contacts"
: >"$W/aqui"
compare "$W/alla" "$W/aqui" exacto >/dev/null && bad "aceptó un servidor vacío" || ok

T="lo que se le cuenta a la persona"
addresses() { :; }
put domain panel.ejemplo.com
has "$(dns_help 1)" "No corre prisa" "con las visitas pasando"
out=$(dns_help 0)
has "$out" "Hazlo ya:" "sin las visitas pasando"
[[ $out != *"No corre prisa"* ]] && ok || bad "dijo que no corre prisa"
cp "$W/alla" "$WORK/cuentas.aqui"
eq "$(count_of contacts) $(count_events)" "1000 100000" "contactos y eventos"
: >"$WORK/cuentas.aqui"
eq "$(count_events)" 0 "sin eventos"
eq "$(size 0) $(size 640) $(size 337000)" "0 KB 640 KB 329 MB" "tamaños"

T="la memoria de los dos"
has "$(memory_help 1900 3814 2>&1)" "Memoria: 2 GB allá · 4 GB aquí" "se ve"
has "$(memory_help 1900 3814 2>&1)" "poca memoria" "4 GB es poco"
has "$(memory_help 15900 7700 2>&1)" "menos memoria que el de ahora" "más pequeño que el de ahora"
[[ $(memory_help 3814 7700 2>&1) != *Aviso* ]] && ok || bad "avisó sin motivo"

T="si el nuevo recibe visitas"
WEB_PORTS=(18080 18443) # sin ser root, las de verdad no se pueden abrir
eq "$(act_alcanza 127.0.0.1 | tr '\n' ' ')" "18080 18443 " "las dos cerradas"
nuevo_antes=$(get nuevo_ip)
put nuevo_ip 127.0.0.1
old() { act_"${1#_}" "${@:2}"; }
(check_ports) >"$W/puertos" 2>&1 && ok || bad "abiertas: $(cat "$W/puertos")"
old() { printf '443\n'; }
(check_ports) >"$W/puertos" 2>&1 && bad "siguió con el 443 cerrado" || has "$(cat "$W/puertos")" "por el puerto 443. Suele ser" "una cerrada"
old() { printf '80\n443\n'; }
(check_ports) >"$W/puertos" 2>&1 && bad "siguió con las dos cerradas" || has "$(cat "$W/puertos")" "puerto 80 ni el 443" "las dos"
old() { return 255; }
(check_ports) >"$W/puertos" 2>&1 && bad "siguió sin poder comprobar" || has "$(cat "$W/puertos")" "no se pudo comprobar" "sin conexión"
unset -f old
put nuevo_ip "$nuevo_antes"

T="la línea que une los dos servidores"
key=AAAAC3NzaC1lZDI1NTE5AAAAIESx+yyRyFzQs1rRnkLq+riQZ1ruOR5DveJ6URIA6aJ/
put nuevo_ip 203.0.113.9
line() { printf '%s' "$1" | base64 -w0; }
read_token "$(line "1 198.51.100.7 22 ssh-ed25519 $key 203.0.113.9")" && ok || bad "no aceptó una línea buena"
eq "$(get viejo_ip) $(get viejo_puerto)" "198.51.100.7 22" "servidor"
eq "$(cat "$WORK/known_hosts")" "198.51.100.7 ssh-ed25519 $key" "llave del servidor"
read_token "$(line "1 198.51.100.7 2222 ssh-ed25519 $key 203.0.113.9")" && eq "$(cut -d' ' -f1 "$WORK/known_hosts")" "[198.51.100.7]:2222" "otro puerto"
for wrong in "" "hola" "$(line "1 198.51.100.7 22 ssh-ed25519 $key 203.0.113.10")" "$(line "1 198.51.100.7;reboot 22 ssh-ed25519 $key 203.0.113.9")" \
    "$(line "1 198.51.100.7 22 ssh-rsa $key 203.0.113.9")" "$(line "2 198.51.100.7 22 ssh-ed25519 $key 203.0.113.9")"; do
    read_token "$wrong" 2>/dev/null && bad "aceptó «$wrong»" || ok
done
eq "$(get viejo_puerto)" 2222 "una línea mala no cambia nada"

T="el Caddyfile del servidor de antes"
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 5 -subj /CN=panel.ejemplo.test -keyout /dev/null \
    -out "$CADDY_DATA/certificates/local/panel.ejemplo.test/panel.ejemplo.test.crt" 2>/dev/null
mkdir -p "$CADDY_DATA/certificates/local/viejo.cliente.test"
echo "no es un certificado" >"$CADDY_DATA/certificates/local/viejo.cliente.test/viejo.cliente.test.crt"
printf '{\n\tadmin "unix//var/lib/caddy/admin.sock|0600"\n\tservers {\n\t\ttrusted_proxies static 173.245.48.0/20 2400:cb00::/32\n\t}\n}\n(common) {\n\t@not_cloudflare_peer not remote_ip 173.245.48.0/20 2400:cb00::/32\n}\n' >"$CADDYFILE"
env_get() { [[ $1 != APP_URL ]] || echo https://app.ejemplo.test; }
eq "$(hosts_here | tr '\n' ' ')" "app.ejemplo.test panel.ejemplo.test " "los nombres con certificado"
pause=$(old_caddyfile pausa) relay=$(old_caddyfile reenvio 203.0.113.9)
has "$pause" "respond 503" pausa
has "$pause" 'admin "unix//var/lib/caddy/admin.sock|0600"' pausa
hasnt "$pause" reverse_proxy pausa
has "$relay" "reverse_proxy https://203.0.113.9:443" reenvío
has "$relay" "header_up CF-Connecting-IP {client_ip}" reenvío
has "$relay" "request_header @ajeno -Cf-Connecting-Ip" reenvío
has "$relay" "import mudanza app.ejemplo.test" reenvío
if command -v caddy >/dev/null; then
    for f in "$pause" "$relay"; do
        printf '%s\n' "$f" >"$W/C"
        caddy validate --adapter caddyfile --config "$W/C" >"$W/caddy.log" 2>&1 && ok || bad "Caddy no lo acepta: $(tail -1 "$W/caddy.log")"
    done
fi

T="la confianza en el servidor de antes"
nft() { :; }
active() { false; }
OLD_IP=198.51.100.7
printf 'table inet growth_edge {\n\tset cloudflare4 {\n\t\telements = { 173.245.48.0/20, 103.21.244.0/22 }\n\t}\n\tset cloudflare6 {\n\t\telements = { 2400:cb00::/32 }\n\t}\n}\n' >"$ETC_DIR/edge.nft"
cp "$CADDYFILE" "$W/caddy.antes"
cp "$ETC_DIR/edge.nft" "$W/edge.antes"
trust_old add
trust_old add
eq "$(grep -c "2400:cb00::/32 198.51.100.7/32\$" "$CADDYFILE")" 2 "una vez en cada línea"
eq "$(grep -c "elements = { 198.51.100.7, 173" "$ETC_DIR/edge.nft") $(grep -c 198.51 "$ETC_DIR/edge.nft")" "1 1" "una vez en el firewall"
T="a dónde llega un dominio"
put viejo_ip 198.51.100.7
declare -A DNS4=([viejo.test]=198.51.100.7 [nuevo.test]=203.0.113.9 [v6.test]=203.0.113.9 [nube.test]=173.245.48.9 [nube-vieja.test]=173.245.48.9 [otro.test]=192.0.2.1) DNS6=([v6.test]=2001:db8::1)
addresses() { [[ $1 == 4 ]] && echo "${DNS4[$2]:-}" || echo "${DNS6[$2]:-}"; }
curl() { [[ ${*: -1} != https://nube-vieja.test/up ]] || printf 'HTTP/2 200\r\nx-growth-mudanza: reenvio\r\n'; }
for pair in viejo.test:viejo nuevo.test:aqui v6.test:aaaa nube.test:cloudflare nube-vieja.test:viejo otro.test:otro nada.test:nada; do
    eq "$(where_is "${pair%:*}")" "${pair#*:}" "${pair%:*}"
done
unset -f curl
is_cloudflare 198.51.100.7 && bad "el servidor de antes no es de Cloudflare" || ok
is_cloudflare 2400:cb00::1 && ok || bad "una IPv6 de Cloudflare"

T="la confianza en el servidor de antes"
trust_old del
cmp -s "$CADDYFILE" "$W/caddy.antes" && cmp -s "$ETC_DIR/edge.nft" "$W/edge.antes" && ok || bad "al quitarla no quedó como antes"

printf 'growth-move: %d comprobaciones bien, %d mal.\n' "$PASS" "$FAILS"
[[ $FAILS -eq 0 ]]
