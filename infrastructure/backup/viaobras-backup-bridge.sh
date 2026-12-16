#!/usr/bin/env bash
# Ponte entre a tela Plataforma → Backup e o backup do servidor. Roda a cada minuto (cron), como root.
#
# O app NÃO executa nada aqui: só deixa um pedido na pasta compartilhada. Este script lê SOMENTE o nome da ação do
# pedido, aceita apenas "run" e "restore-test" e executa comandos FIXOS. Nada do conteúdo do pedido vira comando.
# Devolve ao app: status.json (situação) e snapshots.json (lista de cópias), só com texto controlado.
set -uo pipefail
umask 022

BRIDGE="${BRIDGE:-/var/lib/docker/volumes/viaobras_api_storage/_data/app/backup-bridge}"
TOOL="${TOOL:-/opt/viaobras/backup-tool}"
LOG="${LOG:-/var/log/viaobras-backup.log}"
CONFIG="${BACKUP_CONFIG:-/etc/viaobras-backup/config}"
LOCK="${LOCK:-/run/lock/viaobras-bridge.lock}"
RUN_CMD="${RUN_CMD:-$TOOL/viaobras-backup.sh run}"
RESTORE_CMD="${RESTORE_CMD:-$TOOL/viaobras-restore-test.sh}"
SNAPSHOTS_CMD="${SNAPSHOTS_CMD:-}"
SNAPSHOTS_MAX_AGE="${SNAPSHOTS_MAX_AGE:-1800}"
RUN_TIMEOUT="${RUN_TIMEOUT:-1800}"
OWNER="${BRIDGE_OWNER:-}"

REQUEST="$BRIDGE/requests/pedido.json"
STATUS="$BRIDGE/status.json"
SNAPSHOTS="$BRIDGE/snapshots.json"
now() { date -u +%Y-%m-%dT%H:%M:%SZ; }

[ -d "$BRIDGE" ] || exit 0   # app ainda não criou a pasta: nada a fazer

if command -v flock >/dev/null 2>&1; then
  exec 9>"$LOCK"
  flock -n 9 || exit 0       # a execução anterior ainda está rodando
fi

# Só letras, números, espaço e pontuação simples; sem aspas, barras nem controle; no máximo 300 caracteres.
clean() { printf '%s' "$1" | tr -cd 'A-Za-z0-9 .,:;()%/_+-\303\241\303\240\303\242\303\243\303\251\303\252\303\255\303\263\303\264\303\265\303\272\303\247' | tr '/' ' ' | head -c 300; }

# Datas do registro do backup (a última linha de cada tipo).
last_log() { [ -r "$LOG" ] && grep -a "$1" "$LOG" | tail -n 1 | cut -d' ' -f1; }
iso_or_null() { [ -n "$1" ] && printf '"%s"' "$1" || printf 'null'; }

write_status() { # $1 = JSON do "running" ou null; $2 = JSON do "last_request" ou null
  local b f i tmp
  b="$(last_log 'backup concluído')"; f="$(last_log 'FALHOU')"; i="$(last_log 'repositório íntegro')"
  tmp="$STATUS.tmp"
  printf '{"updated_at":"%s","last_backup_at":%s,"last_failure_at":%s,"last_integrity_at":%s,"running":%s,"last_request":%s}\n' \
    "$(now)" "$(iso_or_null "$b")" "$(iso_or_null "$f")" "$(iso_or_null "$i")" "${1:-null}" "${2:-null}" > "$tmp" && mv -f "$tmp" "$STATUS"
  [ -z "$OWNER" ] || chown "$OWNER" "$STATUS" 2>/dev/null || true
}

LAST_REQUEST="null"
if [ -r "$STATUS" ]; then
  # preserva o último resultado de pedido já gravado (o app só lê)
  prev="$(sed -n 's/.*"last_request":\(.*\)}$/\1/p' "$STATUS" | head -n 1)"
  [ -n "$prev" ] && LAST_REQUEST="$prev"
fi

refresh_snapshots() {
  local out tmp items="" sep="" id day time
  if [ -n "$SNAPSHOTS_CMD" ]; then out="$($SNAPSHOTS_CMD 2>/dev/null)"
  else
    set -a; . "$CONFIG"; set +a
    export RCLONE_CONFIG
    out="$(timeout 120 restic snapshots --compact --host "${BACKUP_HOST:-viaobras-vps}" --tag viaobras 2>/dev/null)"
  fi
  # linhas de dados começam com o id (8 hexadecimais), seguido de data e hora (UTC do restic)
  while read -r id day time _; do
    printf '%s' "$id" | grep -qE '^[0-9a-f]{8}$' || continue
    printf '%s' "$day" | grep -qE '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' || continue
    printf '%s' "$time" | grep -qE '^[0-9]{2}:[0-9]{2}:[0-9]{2}$' || continue
    items="$items$sep{\"id\":\"$id\",\"time\":\"${day}T${time}\"}"; sep=","
  done < <(printf '%s\n' "$out" | tac)
  tmp="$SNAPSHOTS.tmp"
  printf '{"updated_at":"%s","items":[%s]}\n' "$(now)" "$items" > "$tmp" && mv -f "$tmp" "$SNAPSHOTS"
}

action=""
if [ -f "$REQUEST" ]; then
  # lê só o valor de "action" e só o aceita se for uma das duas palavras permitidas
  candidate="$(sed -n 's/.*"action"[[:space:]]*:[[:space:]]*"\([a-z-]*\)".*/\1/p' "$REQUEST" | head -n 1)"
  case "$candidate" in run|restore-test) action="$candidate";; esac
  rm -f -- "$REQUEST"
fi

if [ -n "$action" ]; then
  started="$(now)"
  write_status "{\"action\":\"$action\",\"started_at\":\"$started\"}" "$LAST_REQUEST"
  if [ "$action" = "run" ]; then cmd="$RUN_CMD"; else cmd="$RESTORE_CMD"; fi
  output="$(timeout "$RUN_TIMEOUT" $cmd < /dev/null 2>&1)"; code=$?
  if [ "$action" = "run" ]; then
    if [ "$code" -eq 0 ]; then msg="Backup concluído."; elif [ "$code" -eq 3 ]; then msg="Já havia um backup em andamento."; else msg="O backup falhou (código $code). Veja o registro do servidor."; fi
  else
    if [ "$code" -eq 0 ]; then msg="$(clean "$(printf '%s\n' "$output" | grep -a 'restauração comprovada' | tail -n 1 | cut -d' ' -f2-)")"; else msg="A restauração NÃO foi comprovada (código $code). Veja o registro do servidor."; fi
  fi
  ok=false; [ "$code" -eq 0 ] && ok=true
  LAST_REQUEST="{\"action\":\"$action\",\"finished_at\":\"$(now)\",\"ok\":$ok,\"message\":\"$(clean "$msg")\"}"
  write_status null "$LAST_REQUEST"
  refresh_snapshots
  exit 0
fi

write_status null "$LAST_REQUEST"
# lista de cópias: renova se estiver velha (consulta o Google Drive, então não a cada minuto)
if [ ! -f "$SNAPSHOTS" ] || [ $(( $(date +%s) - $(stat -c %Y "$SNAPSHOTS" 2>/dev/null || echo 0) )) -ge "$SNAPSHOTS_MAX_AGE" ]; then
  refresh_snapshots
fi
exit 0
