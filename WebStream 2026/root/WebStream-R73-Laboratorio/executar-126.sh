#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
ROOT=/var/www/webstream
PKG=$(cd -- "$(dirname -- "$0")" && pwd -P)
[[ "$(hostname -s)" == vmi3626084 && "$(id -u)" -eq 0 ]]
[[ -f /var/tmp/webstream-r7-lab01.QwUQKv/semente.json ]]
cd "$PKG"
sha256sum -c SHA256SUMS
python3 -B tests/testar.py --raiz "$ROOT" --require-sqlite
cd "$ROOT"
sha256sum -c "$PKG/BASE-R71.sha256"
# stdin is opened by root. No need to grant the webstream user access to root's directory.
lab() {
  runuser -u webstream -- env \
    WS_R73_MODE="$1" WS_R73_PROOF="${2:-}" WS_R73_ACK="${3:-}" \
    WS_R73_HOST=webstream.com.br WS_R73_TENANT=0 WS_R73_SERVER=1 \
    WS_R73_LINE=126 WS_R73_OWNER=1 WS_R73_PLAN=30 \
    WS_R73_SEED=/var/tmp/webstream-r7-lab01.QwUQKv/semente.json \
    php < "$PKG/lab.php"
}
echo '=== PREVIA REAL: SEM POST ==='
PREVIEW=$(lab preview)
printf '%s\n' "$PREVIEW"
PROOF=$(python3 -c 'import json,sys; d=json.load(sys.stdin); assert d["post"] is False and d["linha"]=="126"; assert d["bouquets_preservar"]==[1,2,3,4,5,6,7,8]; print(d["prova_previa"])' <<< "$PREVIEW")
echo
echo 'Nenhuma renovacao executada ate aqui.'
echo 'Confira no XUI a linha 126 e o saldo/extrato da conta.'
echo 'O custo real deste edit_line e desconhecido e pode consumir creditos.'
echo 'Se aceitar essa possibilidade, autorize UM unico POST na descartavel 126.'
read -r -p 'Digite TESTAR-126 ou pressione Enter para encerrar sem POST: ' OK </dev/tty
if [[ "$OK" != TESTAR-126 ]]; then
  echo 'PREVIA CONCLUIDA. POST: NAO.'
  exit 0
fi
echo '=== ENSAIO REAL: UM POST, SEM RETENTATIVA ==='
set +e
lab send "$PROOF" ACEITO-UM-POST-CUSTO-DESCONHECIDO
RC=$?
set -e
if [[ "$RC" -ne 0 ]]; then
  echo 'Ensaio bloqueado ou inconclusivo. NAO REPITA. Consulte a linha e o extrato.'
  exit "$RC"
fi
echo 'Ensaio concluido. Confira o extrato individual; nao certifique nem ative o servidor.'
