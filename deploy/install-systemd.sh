#!/usr/bin/env bash
# Instala (ou remove) os serviços do systemd do Financeiro (PROJETO.md, F4-05):
#   financeiro-bot        php artisan nutgram:run     o bot do Telegram
#   financeiro-scheduler  php artisan schedule:work   o agendador (pending:expire a cada minuto e o backup das 03:00)
#
# Rode com o SEU usuário (não com sudo): o script descobre o usuário, a pasta do projeto e o PHP em uso, confere a versão e
# as extensões, gera os arquivos a partir de deploy/systemd/*.template, verifica com systemd-analyze e só então usa `sudo`
# nos comandos que precisam (copiar para /etc/systemd/system, daemon-reload, enable e start).
#
# Uso: deploy/install-systemd.sh [--dry-run] [--no-start] [--out PASTA]
#      deploy/install-systemd.sh --uninstall
#   --dry-run    só gera e verifica os arquivos (em --out ou numa pasta temporária); não usa sudo e não muda nada
#   --no-start   instala e habilita no boot, mas não inicia agora
#   --uninstall  para, desabilita e apaga os dois serviços
#
# Variável opcional: PHP_BIN=/caminho/do/php (padrão: o `php` do seu terminal, com o link seguido até o binário real).
# Códigos de saída: 0 ok · 1 falhou · 2 uso errado.

set -euo pipefail

SERVICES=(financeiro-bot financeiro-scheduler)
UNIT_DIR=/etc/systemd/system

DRY_RUN=0
NO_START=0
UNINSTALL=0
OUT=""

usage() {
  sed -n '2,17p' "$0" | sed 's/^# \{0,1\}//'
}

die() {
  echo "ERRO: $*" >&2
  exit 1
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --dry-run) DRY_RUN=1 ;;
    --no-start) NO_START=1 ;;
    --uninstall) UNINSTALL=1 ;;
    --out)
      [[ $# -ge 2 ]] || { echo "ERRO: --out precisa de uma pasta" >&2; exit 2; }
      OUT="$2"
      shift
      ;;
    -h | --help)
      usage
      exit 0
      ;;
    *)
      echo "ERRO: opção desconhecida: $1" >&2
      usage >&2
      exit 2
      ;;
  esac
  shift
done

if [[ $EUID -eq 0 ]]; then
  die "rode com o seu usuário, não como root: o script usa sudo só onde precisa (e os serviços rodam com o seu usuário)."
fi

if [[ $UNINSTALL -eq 1 ]]; then
  echo "Removendo os serviços: ${SERVICES[*]}"
  for service in "${SERVICES[@]}"; do
    sudo systemctl disable --now "$service" 2>/dev/null || true
    sudo rm -f "$UNIT_DIR/$service.service"
  done
  sudo systemctl daemon-reload
  echo "Pronto. Os serviços foram removidos (o projeto e o banco não foram tocados)."
  exit 0
fi

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
USER_NAME="$(id -un)"
PHP_BIN="${PHP_BIN:-$(command -v php || true)}"

[[ -n "$PHP_BIN" ]] || die "não achei o php no PATH. Informe o caminho: PHP_BIN=/caminho/do/php $0"
PHP_BIN="$(readlink -f "$PHP_BIN")"
[[ -x "$PHP_BIN" ]] || die "o PHP em $PHP_BIN não é executável."
[[ -f "$PROJECT_DIR/artisan" ]] || die "não achei o artisan em $PROJECT_DIR (rode o script de dentro do projeto)."
[[ -f "$PROJECT_DIR/.env" ]] || die "não achei o .env em $PROJECT_DIR: crie-o a partir do .env.example antes (README.md, 'Primeira instalação')."

# O systemd lê espaços como separador de argumentos: caminho com espaço ou símbolo estranho quebraria o ExecStart.
for value in "$PROJECT_DIR" "$PHP_BIN" "$USER_NAME"; do
  [[ "$value" =~ ^[A-Za-z0-9._/@+-]+$ ]] || die "o valor «$value» tem espaço ou símbolo que o systemd leria errado. Use um caminho só com letras, números e . _ / @ + -"
done

"$PHP_BIN" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' \
  || die "o PHP $("$PHP_BIN" -r 'echo PHP_VERSION;') ($PHP_BIN) é velho: o Laravel 13 exige 8.3 ou mais. Informe o certo: PHP_BIN=/caminho/do/php8.3 $0"

"$PHP_BIN" -r 'foreach (["pcntl", "pdo_mysql", "mbstring", "bcmath"] as $e) { if (! extension_loaded($e)) { fwrite(STDERR, "ERRO: falta a extensão PHP «{$e}» em ".PHP_BINARY."\n"); exit(1); } }' \
  || exit 1

if [[ -z "$OUT" ]]; then
  OUT="$(mktemp -d)"
fi
mkdir -p "$OUT"

echo "Usuário:  $USER_NAME"
echo "Projeto:  $PROJECT_DIR"
echo "PHP:      $PHP_BIN ($("$PHP_BIN" -r 'echo PHP_VERSION;'))"

# Primeiro confere TODAS as peças, depois gera: faltando qualquer uma, nenhum arquivo é escrito (nem o do serviço que estava ok).
for service in "${SERVICES[@]}"; do
  template="$PROJECT_DIR/deploy/systemd/$service.service.template"
  [[ -f "$template" ]] || die "não achei o modelo $template."
done

for service in "${SERVICES[@]}"; do
  template="$PROJECT_DIR/deploy/systemd/$service.service.template"
  sed -e "s|@USER@|$USER_NAME|g" -e "s|@PROJECT_DIR@|$PROJECT_DIR|g" -e "s|@PHP@|$PHP_BIN|g" "$template" > "$OUT/$service.service"

  if grep -nE '@[A-Z_]+@' "$OUT/$service.service" >&2; then
    die "sobrou um marcador sem trocar em $OUT/$service.service."
  fi
done

if command -v systemd-analyze > /dev/null 2>&1; then
  # O verify também comenta unidades ALHEIAS do sistema (netplan, snapd...): só conta como erro o que citar as nossas.
  VERIFY_OUT="$(systemd-analyze verify "$OUT"/*.service 2>&1 || true)"
  if grep -qE 'financeiro-(bot|scheduler)\.service' <<< "$VERIFY_OUT"; then
    echo "$VERIFY_OUT" >&2
    die "o systemd-analyze achou problema nos arquivos gerados em $OUT."
  fi
  echo "Arquivos conferidos com o systemd-analyze (avisos de outras unidades do sistema, se houver, não são nossos)."
else
  echo "AVISO: systemd-analyze não encontrado: os arquivos não foram conferidos." >&2
fi

if [[ $DRY_RUN -eq 1 ]]; then
  echo "Ensaio: arquivos gerados em $OUT (nada foi instalado, nenhum sudo foi usado)."
  exit 0
fi

# Dois bots em polling com o mesmo token brigam (o Telegram responde 409 Conflict). Se há um nutgram:run que NÃO é o serviço
# (por exemplo, um aberto num terminal), o serviço do bot é instalado mas não é iniciado.
START_BOT=1
if ! systemctl is-active --quiet financeiro-bot 2>/dev/null; then
  OTHER="$(pgrep -u "$USER_NAME" -f 'artisan nutgram:run' | tr '\n' ' ' || true)"
  if [[ -n "${OTHER// /}" ]]; then
    echo "AVISO: já existe um 'php artisan nutgram:run' rodando (pid ${OTHER% }), fora do systemd." >&2
    echo "       Pare-o (Ctrl+C no terminal dele) e inicie o serviço depois: sudo systemctl start financeiro-bot" >&2
    START_BOT=0
  fi
fi

echo "Instalando em $UNIT_DIR (vai pedir a senha do sudo)..."
for service in "${SERVICES[@]}"; do
  sudo install -m 0644 -o root -g root "$OUT/$service.service" "$UNIT_DIR/$service.service"
done
sudo systemctl daemon-reload
sudo systemctl enable "${SERVICES[@]}"

if [[ $NO_START -eq 1 ]]; then
  echo "Instalado e habilitado no boot; não iniciado (--no-start). Para iniciar: sudo systemctl start ${SERVICES[*]}"
  exit 0
fi

sudo systemctl restart financeiro-scheduler
if [[ $START_BOT -eq 1 ]]; then
  sudo systemctl restart financeiro-bot
fi

sleep 2
for service in "${SERVICES[@]}"; do
  printf '%-22s %s\n' "$service" "$(systemctl is-active "$service" || true)"
done
echo "Logs: journalctl -u financeiro-bot -f   (README.md, seção 'Subir, parar e acompanhar')"
