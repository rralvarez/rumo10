#!/usr/bin/env bash
# ==============================================================================
# RUMO10 | PROCEDIMENTO REPRODUZÍVEL DE CERTIFICAÇÃO CONTRATUAL F05 EM DOCKER
# Missão: R10-F05-OPS-CONTRACT-001-G1-C5 (Seção 7)
#
# Reproduz localmente, em ambiente 100% descartável e sem credenciais produtivas,
# as condições exatas do job `artifact` (ubuntu-latest + mysql:8.0 + php:8.4 +
# socket Unix 0700 + bridge TCP + worker `nobody` + --require-os-isolation).
#
# Uso:
#   bash publisher/tests/run-f05-docker-cert.sh [CANDIDATE_SHA] [TRUSTED_SHA]
# ==============================================================================
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
CANDIDATE_SHA="${1:-$(git -C "$REPO_ROOT" rev-parse HEAD)}"
TRUSTED_SHA="${2:-f8d94f6f35b43e378606aecde88067e6cc87ae7b}"
RUN_TAG="r10-f05-cert-$$"
NET_NAME="${RUN_TAG}-net"
MYSQL_CTR="${RUN_TAG}-mysql"
WORKDIR="$(mktemp -d "/tmp/${RUN_TAG}.XXXXXX")"
SOCK_DIR="${WORKDIR}/mysql-admin"
OUT_DIR="${WORKDIR}/sealed"
SRC_DIR="${WORKDIR}/source"
TRUSTED_DIR="${WORKDIR}/trusted"

cleanup() {
  docker rm -f "$MYSQL_CTR" >/dev/null 2>&1 || true
  docker network rm "$NET_NAME" >/dev/null 2>&1 || true
  rm -rf "$WORKDIR" >/dev/null 2>&1 || true
}
trap cleanup EXIT

echo "=== R10 F05 Docker Certification (CANDIDATE=${CANDIDATE_SHA}, TRUSTED=${TRUSTED_SHA}) ==="
docker info >/dev/null 2>&1 || { echo "ERRO: Docker daemon indisponível." >&2; exit 2; }

mkdir -p "$SOCK_DIR" "$OUT_DIR" "$SRC_DIR" "$TRUSTED_DIR"
chmod 0777 "$SOCK_DIR"

# 1. Exporta checkouts isolados dos SHAs fixados (zero .env local)
git clone --quiet --shared "$REPO_ROOT" "$SRC_DIR"
git -C "$SRC_DIR" checkout --quiet "$CANDIDATE_SHA"
git clone --quiet --shared "$REPO_ROOT" "$TRUSTED_DIR"
git -C "$TRUSTED_DIR" checkout --quiet "$TRUSTED_SHA"

# 2. Sobe serviço MySQL 8.0 descartável com rede bridge dedicada, health check e socket montado
docker network create "$NET_NAME" >/dev/null
docker run -d --name "$MYSQL_CTR" --network "$NET_NAME" \
  -p 127.0.0.1::3306 \
  -v "${SOCK_DIR}:/var/run/mysqld" \
  -e MYSQL_ROOT_PASSWORD=synthetic-ci-only \
  -e MYSQL_DATABASE=rumo_compatible_synthetic \
  --health-cmd='mysqladmin ping -psynthetic-ci-only' \
  --health-interval=5s --health-timeout=5s --health-retries=20 \
  mysql:8.0 >/dev/null

echo "Aguardando health check do MySQL 8.0..."
for _ in $(seq 1 40); do
  STATUS="$(docker inspect -f '{{.State.Health.Status}}' "$MYSQL_CTR" 2>/dev/null || echo starting)"
  [ "$STATUS" = "healthy" ] && break
  sleep 2
done
[ "$(docker inspect -f '{{.State.Health.Status}}' "$MYSQL_CTR")" = "healthy" ] || { echo "ERRO: MySQL não ficou healthy." >&2; exit 3; }

# 3. Gera metadados sintéticos de run.json e jobs.json vinculados ao CANDIDATE_SHA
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
  "repository": {"full_name": "rralvarez/rumo10"}
}
EOF
cat > "${WORKDIR}/jobs.json" <<EOF
{
  "total_count": 1,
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

# 4. Executa produtor confiável em container PHP 8.4 + Python3 + sudo na mesma rede bridge
#    (supervisor UID 1000, worker UID 65534/nobody, socket 0700, remoção dinâmica de contas não-localhost)
docker run --rm --network "container:${MYSQL_CTR}" \
  -v "${WORKDIR}:/work" \
  -e GITHUB_SHA="${CANDIDATE_SHA}" \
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
    apt-get update -qq && apt-get install -y -qq git python3 sudo >/dev/null
    docker-php-ext-install -j"$(nproc)" pdo_mysql >/dev/null 2>&1
    useradd -m -u 1000 runner 2>/dev/null || true
    echo "runner ALL=(nobody) NOPASSWD: ALL" > /etc/sudoers.d/runner-nobody
    chmod 0440 /etc/sudoers.d/runner-nobody
    chown -R runner:runner /work/sealed /work/source /work/trusted /work/mysql-admin
    chmod 0700 /work/mysql-admin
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

echo "=== PASS: Certificação Docker F05 concluída com sucesso (saída descartável em ${OUT_DIR}) ==="
