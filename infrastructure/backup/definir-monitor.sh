#!/bin/bash
# Grava no servidor os endereços do monitor de sinal de vida (Healthchecks.io). Rode você mesmo, no terminal da VPS:
#   /opt/viaobras/backup-tool/definir-monitor.sh
# Os endereços não aparecem na tela nem ficam no histórico. Valem como senha: nunca os envie em conversa.
set -euo pipefail
CONFIG="${CONFIG:-/etc/viaobras-backup/config}"
[ -f "$CONFIG" ] || { echo "Não achei $CONFIG"; exit 1; }

gravar() {
  local nome="$1" url="$2"
  case "$url" in https://*) ;; *) echo "O endereço de $nome precisa começar com https://"; exit 1;; esac
  case "$url" in *'"'*|*'\'*|*'$'*|*' '*) echo "O endereço de $nome tem caracteres inválidos."; exit 1;; esac
  grep -v "^$nome=" "$CONFIG" > "$CONFIG.novo" || true
  printf '%s="%s"\n' "$nome" "$url" >> "$CONFIG.novo"
  chmod 600 "$CONFIG.novo"
  mv "$CONFIG.novo" "$CONFIG"
  echo "$nome gravado (${#url} caracteres)."
}

read -rs -p 'Endereço do monitor "backup": ' A; echo
read -rs -p 'Endereço do monitor "integridade": ' B; echo
gravar HEARTBEAT_URL "$A"
gravar HEARTBEAT_CHECK_URL "$B"
echo "Pronto. Avise o Claude para testar."
