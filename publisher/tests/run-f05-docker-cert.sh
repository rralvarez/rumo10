#!/usr/bin/env bash
# ==============================================================================
# RUMO10 | PROCEDIMENTO REPRODUZÍVEL DE CERTIFICAÇÃO CONTRATUAL F05 EM DOCKER
# Missão: R10-F05-OPS-CONTRACT-001-G1-C5-COMP-001 (Complementação B)
#
# Reproduz localmente, em ambiente Linux 100% descartável e sem credenciais
# produtivas, a topologia equivalente ao job `artifact` do GitHub Actions:
#   - Checkouts autossuficientes via `git bundle` (zero `--shared` / alternates)
#   - Serviço MySQL 8.0 em rede bridge dedicada com porta publicada em 127.0.0.1
#   - SEM `--network container:` (namespace de rede distinto entre executor e MySQL)
#   - Origem TCP efetiva registrada via `information_schema.PROCESSLIST`
#   - Socket Unix administrativo montado em diretório 0700 (travessia negada a nobody)
#   - Health check equivalente ao workflow (`mysqladmin ping -psynthetic-ci-only`)
#   - PHP 8.4 + pdo_mysql + mbstring + posix + Python 3 + sudo + worker nobody
#   - Preservação de logs sanitizados antes da limpeza verificável
#
# Modos suportados:
#   --mode host      (padrão — equivalente exato ao runner `ubuntu-latest`)
#   --mode container (executor em container `php:8.4-cli` SEPARADO na rede bridge)
#   --preflight-only (executa apenas verificação de pré-requisitos sem subir containers)
#
# Uso:
#   bash publisher/tests/run-f05-docker-cert.sh [--mode host|container] [--preflight-only] [CANDIDATE_SHA] [TRUSTED_SHA]
# ==============================================================================
set -euo pipefail

MODE="host"
PREFLIGHT_ONLY=0
POSITIONAL=()
while [[ $# -gt 0 ]]; do
  case "$1" in
    --mode) MODE="${2:-}"; shift 2 ;;
    --preflight-only) PREFLIGHT_ONLY=1; shift ;;
    -h|--help)
      sed -n '1,30p' "$0"
      exit 0
      ;;
    *) POSITIONAL+=("$1"); shift ;;
  esac
done

if [[ "$MODE" != "host" && "$MODE" != "container" ]]; then
  echo "ERRO: --mode inválido: $MODE (use 'host' ou 'container')." >&2
  exit 2
fi

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
CANDIDATE_SHA="${POSITIONAL[0]:-$(git -C "$REPO_ROOT" rev-parse HEAD)}"
TRUSTED_SHA="${POSITIONAL[1]:-a9156d8139fd3658f406b3e7e5b1a3822beeb51d}"

# ------------------------------------------------------------------------------
# PREFLIGHT DE DEPENDÊNCIAS
# ------------------------------------------------------------------------------
preflight() {
  local missing=0
  echo "=== PREFLIGHT (MODE=${MODE}, CANDIDATE=${CANDIDATE_SHA}, TRUSTED=${TRUSTED_SHA}) ==="
  for bin in git docker; do
    if ! command -v "$bin" >/dev/null 2>&1; then
      echo "FALTA: binário obrigatório '$bin' não encontrado." >&2
      missing=1
    fi
  done
  if ! docker info >/dev/null 2>&1; then
    echo "INDISPONÍVEL: daemon Docker não está acessível (docker info falhou)." >&2
    missing=1
  fi
  if [[ "$MODE" == "host" ]]; then
    for bin in php python3 sudo id; do
      if ! command -v "$bin" >/dev/null 2>&1; then
        echo "FALTA (modo host): binário '$bin' não encontrado." >&2
        missing=1
      fi
    done
    if command -v php >/dev/null 2>&1; then
      local php_ver
      php_ver="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
      if [[ "$php_ver" != "8.4" ]]; then
        echo "AVISO/FALTA (modo host): PHP 8.4 requerido, encontrado PHP ${php_ver}." >&2
        missing=1
      fi
      for ext in pdo_mysql mbstring posix; do
        if ! php -m | grep -qi "^${ext}$"; then
          echo "FALTA (modo host): extensão PHP '${ext}' ausente." >&2
          missing=1
        fi
      done
    fi
    if ! id -u nobody >/dev/null 2>&1; then
      echo "FALTA (modo host): usuário OS 'nobody' ausente." >&2
      missing=1
    fi
    if ! sudo -n -u nobody id -u >/dev/null 2>&1; then
      echo "FALTA (modo host): 'sudo -n -u nobody' sem senha não configurado." >&2
      missing=1
    fi
  fi
  git -C "$REPO_ROOT" cat-file -e "${CANDIDATE_SHA}^{commit}" 2>/dev/null || { echo "ERRO: CANDIDATE_SHA inexistente: ${CANDIDATE_SHA}" >&2; missing=1; }
  git -C "$REPO_ROOT" cat-file -e "${TRUSTED_SHA}^{commit}" 2>/dev/null || { echo "ERRO: TRUSTED_SHA inexistente: ${TRUSTED_SHA}" >&2; missing=1; }
  if [[ "$missing" -ne 0 ]]; then
    echo "PREFLIGHT FALHOU. No modo sem PHP 8.4 no host Linux, utilize: --mode container" >&2
    return 1
  fi
  echo "PREFLIGHT OK."
  return 0
}

preflight
if [[ "$PREFLIGHT_ONLY" -eq 1 ]]; then
  exit 0
fi

# ------------------------------------------------------------------------------
# RECURSOS DESCARTÁVEIS E LOGS SANITIZADOS
# ------------------------------------------------------------------------------
RUN_TAG="r10-f05-cert-$$"
NET_NAME="${RUN_TAG}-net"
MYSQL_CTR="${RUN_TAG}-mysql"
RUNNER_CTR="${RUN_TAG}-runner"
WORKDIR="$(mktemp -d "/tmp/${RUN_TAG}.XXXXXX")"
LOG_PRESERVE="/tmp/${RUN_TAG}-sanitized.log"
SOCK_DIR="${WORKDIR}/mysql-admin"
OUT_DIR="${WORKDIR}/sealed"
SRC_DIR="${WORKDIR}/source"
TRUSTED_DIR="${WORKDIR}/trusted"
BUNDLE_FILE="${WORKDIR}/repo.bundle"

cleanup() {
  local rc=$?
  echo "=== LIMPEZA VERIFICÁVEL ===" | tee -a "$LOG_PRESERVE"
  docker rm -f "$RUNNER_CTR" "$MYSQL_CTR" >/dev/null 2>&1 || true
  docker network rm "$NET_NAME" >/dev/null 2>&1 || true
  chmod -R u+rwX "$WORKDIR" >/dev/null 2>&1 || true
  rm -rf "$WORKDIR" >/dev/null 2>&1 || true

  local rem_ctr rem_net rem_dir
  rem_ctr="$(docker ps -a --format '{{.Names}}' | grep -E "^(${MYSQL_CTR}|${RUNNER_CTR})$" || true)"
  rem_net="$(docker network ls --format '{{.Name}}' | grep -E "^${NET_NAME}$" || true)"
  rem_dir="$(test -e "$WORKDIR" && echo EXISTS || echo REMOVED)"
  echo "CLEANUP_VERIFY: containers=${rem_ctr:-NONE} networks=${rem_net:-NONE} workdir=${rem_dir} log=${LOG_PRESERVE}" | tee -a "$LOG_PRESERVE"
  exit "$rc"
}
trap cleanup EXIT

exec > >(tee -a "$LOG_PRESERVE") 2>&1

# Permissões de travessia no WORKDIR (0755 para permitir acesso apenas ao que for 0555/0444; SOCK_DIR ficará 0700)
chmod 0755 "$WORKDIR"
mkdir -p "$SOCK_DIR" "$OUT_DIR"
chmod 0777 "$SOCK_DIR"

# ------------------------------------------------------------------------------
# 1. CHECKOUTS 100% AUTOSSUFICIENTES VIA GIT BUNDLE (ZERO --shared / ALTERNATES)
# ------------------------------------------------------------------------------
echo "=== 1. Criando checkouts autossuficientes via git bundle ==="
git -C "$REPO_ROOT" bundle create "$BUNDLE_FILE" "$CANDIDATE_SHA" "$TRUSTED_SHA" HEAD >/dev/null 2>&1
git clone --quiet "$BUNDLE_FILE" "$SRC_DIR"
git -C "$SRC_DIR" checkout --quiet "$CANDIDATE_SHA"
git clone --quiet "$BUNDLE_FILE" "$TRUSTED_DIR"
git -C "$TRUSTED_DIR" checkout --quiet "$TRUSTED_SHA"
rm -f "$BUNDLE_FILE"

test ! -f "$SRC_DIR/.git/objects/info/alternates"
test ! -f "$TRUSTED_DIR/.git/objects/info/alternates"
test "$(git -C "$SRC_DIR" rev-parse HEAD)" = "$CANDIDATE_SHA"
test "$(git -C "$TRUSTED_DIR" rev-parse HEAD)" = "$TRUSTED_SHA"
git -C "$SRC_DIR" fsck --no-progress >/dev/null
git -C "$TRUSTED_DIR" fsck --no-progress >/dev/null
echo "SELF_CONTAINED_CLONES_OK: source=${CANDIDATE_SHA} trusted=${TRUSTED_SHA} alternates=NONE"

# ------------------------------------------------------------------------------
# 2. SERVIÇO MYSQL 8.0 EM REDE BRIDGE DEDICADA COM PORTA PUBLICADA E HEALTH CHECK
# ------------------------------------------------------------------------------
echo "=== 2. Subindo serviço MySQL 8.0 descartável ==="
docker network create "$NET_NAME" >/dev/null
docker run -d --name "$MYSQL_CTR" --network "$NET_NAME" \
  -p 127.0.0.1::3306 \
  -v "${SOCK_DIR}:/var/run/mysqld" \
  -e MYSQL_ROOT_PASSWORD=synthetic-ci-only \
  -e MYSQL_DATABASE=rumo_compatible_synthetic \
  --health-cmd='mysqladmin ping -psynthetic-ci-only' \
  --health-interval=10s --health-timeout=5s --health-retries=10 \
  mysql:8.0 >/dev/null

for _ in $(seq 1 40); do
  STATUS="$(docker inspect -f '{{.State.Health.Status}}' "$MYSQL_CTR" 2>/dev/null || echo starting)"
  [[ "$STATUS" == "healthy" ]] && break
  sleep 2
done
[[ "$(docker inspect -f '{{.State.Health.Status}}' "$MYSQL_CTR")" == "healthy" ]] || { echo "ERRO: MySQL não ficou healthy." >&2; exit 3; }

PUBLISHED_PORT="$(docker port "$MYSQL_CTR" 3306/tcp | head -n 1 | awk -F: '{print $NF}')"
[[ -n "$PUBLISHED_PORT" ]] || { echo "ERRO: Porta publicada do MySQL não encontrada." >&2; exit 3; }
echo "MYSQL_READY: container=${MYSQL_CTR} network=${NET_NAME} published=127.0.0.1:${PUBLISHED_PORT} health=healthy"

# ------------------------------------------------------------------------------
# 3. METADADOS SINTÉTICOS DE RUN E JOBS (NÃO PRODUÇÃO / NÃO CI OFICIAL)
# ------------------------------------------------------------------------------
cat > "${WORKDIR}/run.json" <<EOF
{
  "id": 99001,
  "workflow_id": 77,
  "run_number": 1,
  "run_attempt": 1,
  "head_sha": "${CANDIDATE_SHA}",
  "head_branch": "main",
  "event": "push",
  "status": "completed",
  "conclusion": "success",
  "repository": {"full_name": "rralvarez/rumo10"},
  "synthetic_certification_only": true
}
EOF
cat > "${WORKDIR}/jobs.json" <<EOF
{
  "total_count": 1,
  "synthetic_certification_only": true,
  "jobs": [{
    "id": 55001,
    "name": "compatibility",
    "status": "completed",
    "conclusion": "success",
    "head_sha": "${CANDIDATE_SHA}",
    "run_id": 99001,
    "run_attempt": 1,
    "steps": [{"name": "Real native MySQL old and new writers", "status": "completed", "conclusion": "success"}]
  }]
}
EOF

# ------------------------------------------------------------------------------
# 4. EXECUÇÃO DO PRODUTOR CONFIÁVEL (HOST LINUX OU CONTAINER SEPARADO NA BRIDGE)
# ------------------------------------------------------------------------------
if [[ "$MODE" == "host" ]]; then
  echo "=== 4. Executando produtor confiável no HOST Linux via porta publicada 127.0.0.1:${PUBLISHED_PORT} ==="
  sudo chown "$(id -u):$(id -g)" "$SOCK_DIR"
  sudo chmod 0700 "$SOCK_DIR"
  test -S "${SOCK_DIR}/mysqld.sock"
  ! sudo -n -u nobody test -r "${SOCK_DIR}/mysqld.sock"

  # Remove dinamicamente todas as contas não-sistema com Host <> 'localhost' e registra origem TCP via porta publicada
  php -r '
    $pdo = new PDO("mysql:unix_socket=" . $argv[1] . ";charset=utf8mb4", "root", "synthetic-ci-only", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $rows = $pdo->query("SELECT User, Host FROM mysql.user WHERE Host <> '\''localhost'\'' AND User NOT IN ('\''mysql.infoschema'\'','\''mysql.session'\'','\''mysql.sys'\'')")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
      $u = str_replace("'\''", "'\'''\''", $r["User"]);
      $h = str_replace("'\''", "'\'''\''", $r["Host"]);
      $pdo->exec("DROP USER IF EXISTS '\''{$u}'\''@'\''{$h}'\''");
    }
    $pdo->exec("CREATE USER '\''f05_tcp_probe'\''@'\''%'\'' IDENTIFIED BY '\''probe-only'\''");
    $pdo->exec("FLUSH PRIVILEGES");
  ' "${SOCK_DIR}/mysqld.sock"

  php -r '
    $pdo = new PDO("mysql:host=127.0.0.1;port=" . $argv[1] . ";charset=utf8mb4", "f05_tcp_probe", "probe-only", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $row = $pdo->query("SELECT USER() AS u, CURRENT_USER() AS cu, SUBSTRING_INDEX(HOST, '\'':'\'', 1) AS peer_ip FROM information_schema.PROCESSLIST WHERE ID = CONNECTION_ID()")->fetch(PDO::FETCH_ASSOC);
    echo "TCP_ORIGIN_OBSERVED: " . json_encode($row) . "\n";
  ' "$PUBLISHED_PORT"

  php -r '
    $pdo = new PDO("mysql:unix_socket=" . $argv[1] . ";charset=utf8mb4", "root", "synthetic-ci-only", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("DROP USER IF EXISTS '\''f05_tcp_probe'\''@'\''%'\''");
    $pdo->exec("FLUSH PRIVILEGES");
  ' "${SOCK_DIR}/mysqld.sock"

  GITHUB_SHA="$CANDIDATE_SHA" \
  GITHUB_REPOSITORY="rralvarez/rumo10" \
  GITHUB_REF="refs/heads/main" \
  GITHUB_EVENT_NAME="push" \
  GITHUB_RUN_ID="99001" \
  GITHUB_RUN_NUMBER="1" \
  GITHUB_RUN_ATTEMPT="1" \
  DB_HOST="127.0.0.1" \
  DB_PORT="$PUBLISHED_PORT" \
  DB_DATABASE="rumo_compatible_synthetic" \
  DB_USERNAME="root" \
  DB_PASSWORD="synthetic-ci-only" \
  DB_ADMIN_SOCKET="${SOCK_DIR}/mysqld.sock" \
  python3 "${TRUSTED_DIR}/publisher/bin/main-release.py" \
    "$SRC_DIR" "${WORKDIR}/run.json" "$OUT_DIR" \
    --jobs "${WORKDIR}/jobs.json" \
    --require-f05-contract \
    --require-os-isolation \
    --worker-user nobody
else
  echo "=== 4. Executando produtor em CONTAINER SEPARADO (${RUNNER_CTR}) na rede bridge (${NET_NAME}) ==="
  docker run --rm --name "$RUNNER_CTR" --network "$NET_NAME" \
    -v "${WORKDIR}:/work" \
    -e MYSQL_CTR="$MYSQL_CTR" \
    -e GITHUB_SHA="$CANDIDATE_SHA" \
    -e GITHUB_REPOSITORY="rralvarez/rumo10" \
    -e GITHUB_REF="refs/heads/main" \
    -e GITHUB_EVENT_NAME="push" \
    -e GITHUB_RUN_ID="99001" \
    -e GITHUB_RUN_NUMBER="1" \
    -e GITHUB_RUN_ATTEMPT="1" \
    -e DB_HOST="127.0.0.1" \
    -e DB_PORT="3306" \
    -e DB_DATABASE="rumo_compatible_synthetic" \
    -e DB_USERNAME="root" \
    -e DB_PASSWORD="synthetic-ci-only" \
    -e DB_ADMIN_SOCKET="/work/mysql-admin/mysqld.sock" \
    php:8.4-cli bash -lc '
      set -euo pipefail
      apt-get update -qq && apt-get install -y -qq git python3 sudo socat >/dev/null
      docker-php-ext-install -j"$(nproc)" pdo_mysql >/dev/null 2>&1
      php -m | grep -qi "^pdo_mysql$" && php -m | grep -qi "^mbstring$" && php -m | grep -qi "^posix$"
      useradd -m -u 1000 runner 2>/dev/null || true
      echo "runner ALL=(nobody) NOPASSWD: ALL" > /etc/sudoers.d/runner-nobody
      chmod 0440 /etc/sudoers.d/runner-nobody
      chmod 0755 /work
      chown -R runner:runner /work/sealed /work/source /work/trusted /work/mysql-admin
      chmod 0700 /work/mysql-admin
      # Encaminha 127.0.0.1:3306 pelo namespace próprio do runner através da rede bridge até ${MYSQL_CTR}:3306
      socat TCP-LISTEN:3306,bind=127.0.0.1,reuseaddr,fork TCP:"${MYSQL_CTR}":3306 &
      SOCAT_PID=$!
      trap "kill $SOCAT_PID 2>/dev/null || true" EXIT
      sleep 0.5
      su -s /bin/bash runner -c "
        set -euo pipefail
        test -S /work/mysql-admin/mysqld.sock
        ! sudo -n -u nobody test -r /work/mysql-admin/mysqld.sock
        php -r '\''
          \$pdo = new PDO(\"mysql:unix_socket=/work/mysql-admin/mysqld.sock;charset=utf8mb4\", \"root\", \"synthetic-ci-only\", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
          \$rows = \$pdo->query(\"SELECT User, Host FROM mysql.user WHERE Host <> \x27localhost\x27 AND User NOT IN (\x27mysql.infoschema\x27,\x27mysql.session\x27,\x27mysql.sys\x27)\")->fetchAll(PDO::FETCH_ASSOC);
          foreach (\$rows as \$r) {
            \$u = str_replace(\"\x27\", \"\x27\x27\", \$r[\"User\"]);
            \$h = str_replace(\"\x27\", \"\x27\x27\", \$r[\"Host\"]);
            \$pdo->exec(\"DROP USER IF EXISTS \x27{\$u}\x27@\x27{\$h}\x27\");
          }
          \$pdo->exec(\"CREATE USER \x27f05_tcp_probe\x27@\x27%\x27 IDENTIFIED BY \x27probe-only\x27\");
          \$pdo->exec(\"FLUSH PRIVILEGES\");
        '\''
        php -r '\''
          \$pdo = new PDO(\"mysql:host=127.0.0.1;port=3306;charset=utf8mb4\", \"f05_tcp_probe\", \"probe-only\", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
          \$row = \$pdo->query(\"SELECT USER() AS u, CURRENT_USER() AS cu, SUBSTRING_INDEX(HOST, \x27:\x27, 1) AS peer_ip FROM information_schema.PROCESSLIST WHERE ID = CONNECTION_ID()\")->fetch(PDO::FETCH_ASSOC);
          echo \"TCP_ORIGIN_OBSERVED: \" . json_encode(\$row) . \"\n\";
        '\''
        php -r '\''
          \$pdo = new PDO(\"mysql:unix_socket=/work/mysql-admin/mysqld.sock;charset=utf8mb4\", \"root\", \"synthetic-ci-only\", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
          \$pdo->exec(\"DROP USER IF EXISTS \x27f05_tcp_probe\x27@\x27%\x27\");
          \$pdo->exec(\"FLUSH PRIVILEGES\");
        '\''
        python3 /work/trusted/publisher/bin/main-release.py \
          /work/source /work/run.json /work/sealed \
          --jobs /work/jobs.json \
          --require-f05-contract \
          --require-os-isolation \
          --worker-user nobody
      "
    '
fi

echo "=== PASS: Certificação Docker F05 concluída com sucesso (log sanitizado em ${LOG_PRESERVE}) ==="
