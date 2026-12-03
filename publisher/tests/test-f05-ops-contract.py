"""Matriz positiva, negativa (A..H), outbox matches=[], estado inicial F01 (P1-01), allowlist/inventário MySQL (P1-02), snapshot 53 colunas/4 fronteiras e P2 para R10-F05-OPS-CONTRACT-001-G1-C4.

Executa localmente com MySQL descartável isolado (sem apresentar como CI oficial).
"""

import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import sys
import tarfile
import tempfile

ROOT = Path(__file__).resolve().parents[2]
MAIN_RELEASE = ROOT / "publisher" / "bin" / "main-release.py"
SUPERVISOR = ROOT / "publisher" / "tests" / "f05-oracle-supervisor.php"
WORKER = ROOT / "publisher" / "tests" / "f05-oracle-worker.php"
FIXTURES = ROOT / "publisher" / "tests" / "f05-saves.json"
AUX_MANIFEST = ROOT / "publisher" / "tests" / "f05-aux-manifest.json"
PHP_BIN = os.environ.get("PHP_BIN", r"C:\PHP\php-8.3.22\php.exe" if os.name == "nt" else "php")

BASELINE_SHA = "47c77158cb7e105cc2e10c64c17b6b7f80bf3049"
EE52BBE_SHA = "ee52bbe6f58ace7891a6adb26e3c1aeced88ab8f"

passed = 0
failed = 0


def check(cond: bool, label: str, detail: str = "") -> None:
    global passed, failed
    if cond:
        passed += 1
        print(f"PASS: {label}")
    else:
        failed += 1
        print(f"FAIL: {label}" + (f" :: {detail}" if detail else ""))


def git_head(repo: Path) -> str:
    return subprocess.check_output(["git", "-C", str(repo), "rev-parse", "HEAD"], text=True).strip()


def load_local_mysql_creds() -> dict:
    """Lê apenas credenciais locais do .env para criar/destruir banco descartável sem tocar no banco real."""
    code = (
        "require '" + str(ROOT / "app" / "bootstrap.php").replace("\\", "/") + "';"
        "echo json_encode(["
        "'host'=>config('DB_HOST','127.0.0.1'),"
        "'port'=>config('DB_PORT','3306'),"
        "'user'=>config('DB_USERNAME',''),"
        "'pass'=>config('DB_PASSWORD','')"
        "]);"
    )
    out = subprocess.check_output([PHP_BIN, "-r", code], text=True)
    return json.loads(out)


def manage_disposable_db(creds: dict, db_name: str, create: bool) -> None:
    sql = (
        f"DROP DATABASE IF EXISTS `{db_name}`; CREATE DATABASE `{db_name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
        if create
        else f"DROP DATABASE IF EXISTS `{db_name}`;"
    )
    code = (
        "$pdo=new PDO('mysql:host='.$argv[1].';port='.$argv[2].';charset=utf8mb4',$argv[3],$argv[4],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);"
        "$pdo->exec($argv[5]);"
    )
    subprocess.run(
        [PHP_BIN, "-r", code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], sql],
        check=True,
        capture_output=True,
        text=True,
    )


def make_run_and_jobs(
    tmp: Path,
    head: str,
    creds: dict | None = None,
    db_name: str | None = None,
    run_id: int = 9001,
    run_attempt: int = 1,
    job_head: str | None = None,
    job_run_id: int | None = None,
    job_attempt: int | None = None,
    step_conclusion: str | None = "success",
    step_name: str = "Real native MySQL old and new writers",
    omit_compat_job: bool = False,
) -> tuple[Path, Path, dict]:
    run_data = {
        "id": run_id,
        "workflow_id": 77,
        "run_number": 42,
        "run_attempt": run_attempt,
        "head_sha": head,
        "head_branch": "main",
        "event": "push",
        "status": "completed",
        "conclusion": "success",
        "repository": {"full_name": "rralvarez/rumo10"},
    }
    jobs = []
    if not omit_compat_job:
        jobs.append(
            {
                "id": 5001,
                "name": "compatibility",
                "status": "completed",
                "conclusion": "success",
                "head_sha": job_head or head,
                "run_id": job_run_id if job_run_id is not None else run_id,
                "run_attempt": job_attempt if job_attempt is not None else run_attempt,
                "steps": [{"name": step_name, "status": "completed", "conclusion": step_conclusion}],
            }
        )
    run_path = tmp / "run.json"
    jobs_path = tmp / "jobs.json"
    run_path.write_text(json.dumps(run_data), encoding="utf-8")
    jobs_path.write_text(json.dumps({"total_count": len(jobs), "jobs": jobs}), encoding="utf-8")
    env = os.environ.copy()
    env.update(
        {
            "GITHUB_SHA": head,
            "GITHUB_REPOSITORY": "rralvarez/rumo10",
            "GITHUB_REF": "refs/heads/main",
            "GITHUB_EVENT_NAME": "push",
            "GITHUB_RUN_ID": str(run_id),
            "GITHUB_RUN_NUMBER": "42",
            "GITHUB_RUN_ATTEMPT": str(run_attempt),
            "GITHUB_TOKEN": "sentinel-secret-must-not-reach-worker",
            "GH_TOKEN": "sentinel-secret-must-not-reach-worker",
            "PHP_BIN": PHP_BIN,
        }
    )
    if creds and db_name:
        env.update(
            {
                "DB_HOST": "127.0.0.1",
                "DB_PORT": str(creds["port"]),
                "DB_DATABASE": db_name,
                "DB_USERNAME": creds["user"],
                "DB_PASSWORD": creds["pass"],
            }
        )
    else:
        for k in ("DB_HOST", "DB_PORT", "DB_DATABASE", "DB_USERNAME", "DB_PASSWORD"):
            env.pop(k, None)
    return run_path, jobs_path, env


def run_producer(
    repo: Path,
    run_path: Path,
    out_dir: Path,
    env: dict,
    jobs_path: Path | None = None,
    require_f05: bool = True,
    supervisor_override: Path | None = None,
    worker_override: Path | None = None,
) -> subprocess.CompletedProcess:
    cmd = [sys.executable, str(MAIN_RELEASE), str(repo), str(run_path), str(out_dir), "--php-bin", PHP_BIN]
    if jobs_path is not None:
        cmd += ["--jobs", str(jobs_path)]
    if require_f05:
        cmd += ["--require-f05-contract"]
    if supervisor_override is not None:
        cmd += ["--supervisor", str(supervisor_override)]
    if worker_override is not None:
        cmd += ["--worker", str(worker_override)]
    return subprocess.run(cmd, env=env, capture_output=True, text=True)


def export_commit(commit: str, dest: Path) -> None:
    dest.mkdir(parents=True, exist_ok=True)
    tar_file = dest / "_src.tar"
    with tar_file.open("wb") as f:
        subprocess.run(["git", "-C", str(ROOT), "archive", "--format=tar", commit], stdout=f, check=True)
    with tarfile.open(tar_file, "r:") as tf:
        tf.extractall(dest)
    tar_file.unlink()


def main() -> int:
    head = git_head(ROOT)
    creds = load_local_mysql_creds()
    db_name = f"rumo10_disposable_ops_c1_{secrets.token_hex(4)}"
    print(f"=== MATRIZ COMPLETA R10-F05-OPS-CONTRACT-001-G1-C4 (HEAD={head[:12]}, DB={db_name}) ===")

    manage_disposable_db(creds, db_name, create=True)
    try:
        with tempfile.TemporaryDirectory(prefix="r10-ops-c1-matrix-") as td:
            tmp = Path(td)

            # -----------------------------------------------------------------
            # P1: Candidato funcional atual -> 12/12 controles em MySQL descartável sobre bytes de release.tar.gz
            # -----------------------------------------------------------------
            p1_dir = tmp / "p1"
            p1_dir.mkdir()
            run_p1, jobs_p1, env_p1 = make_run_and_jobs(p1_dir, head, creds, db_name)
            out_p1 = p1_dir / "sealed"
            res_p1 = run_producer(ROOT, run_p1, out_p1, env_p1, jobs_p1, require_f05=True)
            cand_p1 = json.loads((out_p1 / "candidate.json").read_text(encoding="utf-8")) if (out_p1 / "candidate.json").is_file() else {}
            proof_p1 = cand_p1.get("f05_contract_proof", {})
            bounds_p1 = proof_p1.get("snapshot_boundaries", {})
            init_p1 = proof_p1.get("initial_state_validation", {})
            miso_p1 = proof_p1.get("mysql_isolation", {})
            check(
                res_p1.returncode == 0
                and cand_p1.get("data_contracts") == ["rumo10-development-v3", "rumo10-discipline-f05-v1"]
                and proof_p1.get("supervisor_isolated") is True
                and proof_p1.get("mysql_verified") is True
                and proof_p1.get("checks_passed") == 13
                and proof_p1.get("checks_total") == 13
                and init_p1.get("ok") is True
                and init_p1.get("outbox_rows_validated", 0) >= 1
                and miso_p1.get("worker_grants_allowlist_ok") is True
                and miso_p1.get("worker_db_catalog_allowlist_ok") is True
                and bounds_p1.get("total_columns_audited") == 53
                and bool(bounds_p1.get("boundary_1_original_sha256"))
                and bounds_p1.get("boundary_1_original_sha256") == bounds_p1.get("boundary_2_replay_sha256") == bounds_p1.get("boundary_3_stale_sha256") == bounds_p1.get("boundary_4_reload_sha256")
                and proof_p1.get("package_sha256") == cand_p1.get("package_sha256")
                and proof_p1.get("commit") == head,
                "P1: Candidato funcional atual aprova 13/13 controles (estado inicial F01, allowlist MySQL, 53 colunas / 4 fronteiras) sobre bytes de release.tar.gz",
                res_p1.stderr[:300],
            )

            # -----------------------------------------------------------------
            # P2: Sucessor efetivamente compatível -> ACEITO (12/12)
            # -----------------------------------------------------------------
            p2_dir = tmp / "p2"
            p2_repo = p2_dir / "repo"
            subprocess.run(["git", "clone", "--quiet", "--shared", str(ROOT), str(p2_repo)], check=True)
            subprocess.run(["git", "-C", str(p2_repo), "checkout", "--quiet", head], check=True)
            md_file = p2_repo / "app" / "MatchDiscipline.php"
            md_file.write_text(md_file.read_text(encoding="utf-8") + "\n// compatible successor marker\n", encoding="utf-8")
            subprocess.run(["git", "-C", str(p2_repo), "config", "user.email", "test@example.invalid"], check=True)
            subprocess.run(["git", "-C", str(p2_repo), "config", "user.name", "Test"], check=True)
            subprocess.run(["git", "-C", str(p2_repo), "add", "app/MatchDiscipline.php"], check=True)
            subprocess.run(["git", "-C", str(p2_repo), "commit", "--quiet", "-m", "test: compatible successor"], check=True)
            succ_head = git_head(p2_repo)
            run_p2, jobs_p2, env_p2 = make_run_and_jobs(p2_dir, succ_head, creds, db_name)
            out_p2 = p2_dir / "sealed"
            res_p2 = run_producer(p2_repo, run_p2, out_p2, env_p2, jobs_p2, require_f05=True)
            cand_p2 = json.loads((out_p2 / "candidate.json").read_text(encoding="utf-8")) if (out_p2 / "candidate.json").is_file() else {}
            check(
                res_p2.returncode == 0
                and cand_p2.get("data_contracts") == ["rumo10-development-v3", "rumo10-discipline-f05-v1"]
                and cand_p2.get("f05_contract_proof", {}).get("checks_passed") == 13
                and cand_p2.get("commit") == succ_head,
                "P2: Sucessor efetivamente compatível aprova 13/13 controles em MySQL descartável",
                res_p2.stderr[:300],
            )

            # -----------------------------------------------------------------
            # CONTROLE NEGATIVO DA AUDITORIA (P1-01): Outbox contendo matches=[] com chaves e total_eventos preservados
            # -----------------------------------------------------------------
            ob_dir = tmp / "neg_outbox_empty"
            ob_repo = ob_dir / "repo"
            subprocess.run(["git", "clone", "--quiet", "--shared", str(ROOT), str(ob_repo)], check=True)
            subprocess.run(["git", "-C", str(ob_repo), "checkout", "--quiet", head], check=True)
            tel_file = ob_repo / "app" / "F01Telemetry.php"
            tel_src = tel_file.read_text(encoding="utf-8")
            assert "'matches' => $matches," in tel_src
            tel_file.write_text(tel_src.replace("'matches' => $matches,", "'matches' => [],"), encoding="utf-8")
            subprocess.run(["git", "-C", str(ob_repo), "config", "user.email", "test@example.invalid"], check=True)
            subprocess.run(["git", "-C", str(ob_repo), "config", "user.name", "Test"], check=True)
            subprocess.run(["git", "-C", str(ob_repo), "add", "app/F01Telemetry.php"], check=True)
            subprocess.run(["git", "-C", str(ob_repo), "commit", "--quiet", "-m", "test: audit outbox matches=[]"], check=True)
            ob_head = git_head(ob_repo)
            run_ob, jobs_ob, env_ob = make_run_and_jobs(ob_dir, ob_head, creds, db_name)
            out_ob = ob_dir / "sealed"
            res_ob = run_producer(ob_repo, run_ob, out_ob, env_ob, jobs_ob, require_f05=True)
            check(
                res_ob.returncode != 0
                and "F05-10" in (res_ob.stderr + res_ob.stdout)
                and '"outSemanticOk":false' in (res_ob.stderr + res_ob.stdout)
                and not (out_ob / "release.tar.gz").exists()
                and not (out_ob / "candidate.json").exists(),
                "NEG-AUDIT-OUTBOX: Variante com outbox matches=[] (preservando chaves e total_eventos) é rejeitada em F05-10 sem emitir contrato",
                res_ob.stderr[:400],
            )

            # -----------------------------------------------------------------
            # CONTROLE BENIGNO DE ISOLAMENTO (P1-02 / A2 / A4):
            # 1) Privilégio mínimo MySQL real (DDL e mysql.user negados com 1142)
            # 2) Ausência de tokens no worker
            # 3) Falha fechada (--require-os-isolation) quando mecanismo OS não disponível
            # -----------------------------------------------------------------
            w_probe_user = f"f05_p_{secrets.token_hex(4)}"
            w_probe_pass = secrets.token_hex(12)
            grant_code = (
                "$pdo=new PDO('mysql:host='.$argv[1].';port='.$argv[2].';charset=utf8mb4',$argv[3],$argv[4],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);"
                "$pdo->exec(\"DROP USER IF EXISTS '{$argv[6]}'@'%'\");"
                "$pdo->exec(\"CREATE USER '{$argv[6]}'@'%' IDENTIFIED BY '{$argv[7]}'\");"
                "$pdo->exec(\"GRANT SELECT, INSERT, UPDATE, DELETE ON `{$argv[5]}`.* TO '{$argv[6]}'@'%'\");"
                "$pdo->exec('FLUSH PRIVILEGES');"
            )
            subprocess.run([PHP_BIN, "-r", grant_code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], db_name, w_probe_user, w_probe_pass], check=True)
            try:
                probe_env = {k: v for k, v in os.environ.items() if k not in ("GITHUB_TOKEN", "GH_TOKEN")}
                probe_env.update({"DB_HOST": "127.0.0.1", "DB_PORT": str(creds["port"]), "DB_DATABASE": db_name, "DB_USERNAME": w_probe_user, "DB_PASSWORD": w_probe_pass})
                res_probe = subprocess.run([PHP_BIN, str(WORKER), "--phase", "probe-isolation"], env=probe_env, capture_output=True, text=True)
                probe_json = json.loads(res_probe.stdout) if res_probe.stdout.strip().startswith("{") else {}
                pinfo = probe_json.get("probe", {})
                check(
                    res_probe.returncode == 0
                    and pinfo.get("has_tokens") is False
                    and pinfo.get("dml_connection_ok") is True
                    and pinfo.get("mysql_ddl_denied") is True
                    and pinfo.get("mysql_sys_denied") is True
                    and pinfo.get("worker_grants_allowlist_ok") is True,
                    "ISO-A2: Credencial MySQL efêmera (%) do worker bloqueia DDL, mysql.user e passa na allowlist estrita em MySQL 8.0.44",
                    res_probe.stdout[:300],
                )
            finally:
                drop_code = (
                    "$pdo=new PDO('mysql:host='.$argv[1].';port='.$argv[2].';charset=utf8mb4',$argv[3],$argv[4],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);"
                    "$pdo->exec(\"DROP USER IF EXISTS '{$argv[5]}'@'%'\");"
                )
                subprocess.run([PHP_BIN, "-r", drop_code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], w_probe_user], check=False)

            # -----------------------------------------------------------------
            # C4-P102-1: Allowlist rejeita PROCESS, SHOW DATABASES e CONNECTION_ADMIN (REAUD-002 P1-02)
            # -----------------------------------------------------------------
            w_exc_user = f"f05_x_{secrets.token_hex(4)}"
            w_exc_pass = secrets.token_hex(12)
            subprocess.run([PHP_BIN, "-r", grant_code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], db_name, w_exc_user, w_exc_pass], check=True)
            try:
                excess_sql = (
                    "$pdo=new PDO('mysql:host='.$argv[1].';port='.$argv[2].';charset=utf8mb4',$argv[3],$argv[4],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);"
                    "$pdo->exec(\"GRANT PROCESS, SHOW DATABASES, CONNECTION_ADMIN ON *.* TO '{$argv[5]}'@'%'\");"
                    "$pdo->exec('FLUSH PRIVILEGES');"
                )
                subprocess.run([PHP_BIN, "-r", excess_sql, creds["host"], str(creds["port"]), creds["user"], creds["pass"], w_exc_user], check=True)
                exc_dir = tmp / "c4_p102_excess"
                export_commit(head, exc_dir)
                exc_env = os.environ.copy()
                exc_env.update({"DB_HOST": "127.0.0.1", "DB_PORT": str(creds["port"]), "DB_DATABASE": db_name, "DB_USERNAME": creds["user"], "DB_PASSWORD": creds["pass"]})
                res_exc = subprocess.run(
                    [PHP_BIN, str(SUPERVISOR), "--target", str(exc_dir), "--worker", str(WORKER), "--fixtures", str(FIXTURES), "--aux-manifest", str(AUX_MANIFEST), "--aux-root", str(ROOT), "--mysql", "--worker-db-user", w_exc_user, "--worker-db-pass", w_exc_pass],
                    env=exc_env,
                    capture_output=True,
                    text=True,
                )
                exc_rep = json.loads(res_exc.stdout) if res_exc.stdout.strip().startswith("{") else {}
                exc_miso = exc_rep.get("mysql_isolation", {})
                check(
                    res_exc.returncode == 2
                    and "F05-13" in res_exc.stdout
                    and exc_miso.get("worker_grants_allowlist_ok") is False
                    and exc_miso.get("worker_global_privs_absent") is False
                    and exc_miso.get("worker_dynamic_privs_absent") is False,
                    "C4-P102-1-PRIV-ALLOWLIST-EXCESS: Concessões PROCESS, SHOW DATABASES e CONNECTION_ADMIN são detectadas e rejeitadas em F05-13",
                    res_exc.stdout[-400:],
                )
            finally:
                subprocess.run([PHP_BIN, "-r", drop_code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], w_exc_user], check=False)

            # -----------------------------------------------------------------
            # C4-P102-2: Allowlist rejeita WITH GRANT OPTION no schema descartável
            # -----------------------------------------------------------------
            w_go_user = f"f05_g_{secrets.token_hex(4)}"
            w_go_pass = secrets.token_hex(12)
            subprocess.run([PHP_BIN, "-r", grant_code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], db_name, w_go_user, w_go_pass], check=True)
            try:
                go_sql = (
                    "$pdo=new PDO('mysql:host='.$argv[1].';port='.$argv[2].';charset=utf8mb4',$argv[3],$argv[4],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);"
                    "$pdo->exec(\"GRANT SELECT ON `{$argv[5]}`.* TO '{$argv[6]}'@'%' WITH GRANT OPTION\");"
                    "$pdo->exec('FLUSH PRIVILEGES');"
                )
                subprocess.run([PHP_BIN, "-r", go_sql, creds["host"], str(creds["port"]), creds["user"], creds["pass"], db_name, w_go_user], check=True)
                go_dir = tmp / "c4_p102_grant_opt"
                export_commit(head, go_dir)
                go_env = os.environ.copy()
                go_env.update({"DB_HOST": "127.0.0.1", "DB_PORT": str(creds["port"]), "DB_DATABASE": db_name, "DB_USERNAME": creds["user"], "DB_PASSWORD": creds["pass"]})
                res_go = subprocess.run(
                    [PHP_BIN, str(SUPERVISOR), "--target", str(go_dir), "--worker", str(WORKER), "--fixtures", str(FIXTURES), "--aux-manifest", str(AUX_MANIFEST), "--aux-root", str(ROOT), "--mysql", "--worker-db-user", w_go_user, "--worker-db-pass", w_go_pass],
                    env=go_env,
                    capture_output=True,
                    text=True,
                )
                go_rep = json.loads(res_go.stdout) if res_go.stdout.strip().startswith("{") else {}
                go_miso = go_rep.get("mysql_isolation", {})
                check(
                    res_go.returncode == 2
                    and "F05-13" in res_go.stdout
                    and go_miso.get("worker_grants_allowlist_ok") is False
                    and go_miso.get("worker_grant_option_absent") is False,
                    "C4-P102-2-GRANT-OPTION: Concessão WITH GRANT OPTION é detectada e rejeitada em F05-13",
                    res_go.stdout[-400:],
                )
            finally:
                subprocess.run([PHP_BIN, "-r", drop_code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], w_go_user], check=False)

            # -----------------------------------------------------------------
            # C4-P101-1..7: Mutações do estado operacional inicial no caminho REAL do produtor (REAUD-002 P1-01)
            # -----------------------------------------------------------------
            p101_cases = [
                (
                    "C4-P101-1-OUTBOX-PROCESSADO",
                    "[$careerId, $commandUid, $key, $engineCommit, $totalEvs, $envelopeJson, 'pendente', $receivedAt]",
                    "[$careerId, $commandUid, $key, $engineCommit, $totalEvs, $envelopeJson, 'processado', $receivedAt]",
                    "estado_not_pendente",
                ),
                (
                    "C4-P101-2-OUTBOX-TENTATIVAS",
                    "INSERT INTO rumo10_f01_outbox (carreira_id, command_uid, chave, engine_commit, total_eventos, payload_json, estado, received_at_utc, persisted_at_utc) VALUES (?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP(6))",
                    "INSERT INTO rumo10_f01_outbox (carreira_id, command_uid, chave, engine_commit, total_eventos, payload_json, estado, tentativas, received_at_utc, persisted_at_utc) VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, CURRENT_TIMESTAMP(6))",
                    "tentativas_not_zero",
                ),
                (
                    "C4-P101-3-OUTBOX-ERRO",
                    "INSERT INTO rumo10_f01_outbox (carreira_id, command_uid, chave, engine_commit, total_eventos, payload_json, estado, received_at_utc, persisted_at_utc) VALUES (?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP(6))",
                    "INSERT INTO rumo10_f01_outbox (carreira_id, command_uid, chave, engine_commit, total_eventos, payload_json, estado, erro, received_at_utc, persisted_at_utc) VALUES (?, ?, ?, ?, ?, ?, ?, \\'initial_err\\', ?, CURRENT_TIMESTAMP(6))",
                    "erro_not_null",
                ),
                (
                    "C4-P101-4-OUTBOX-PROJECTED-AT",
                    "INSERT INTO rumo10_f01_outbox (carreira_id, command_uid, chave, engine_commit, total_eventos, payload_json, estado, received_at_utc, persisted_at_utc) VALUES (?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP(6))",
                    "INSERT INTO rumo10_f01_outbox (carreira_id, command_uid, chave, engine_commit, total_eventos, payload_json, estado, received_at_utc, persisted_at_utc, projected_at_utc) VALUES (?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP(6), CURRENT_TIMESTAMP(6))",
                    "projected_at_utc_not_null",
                ),
                (
                    "C4-P101-5-OUTBOX-TIMESTAMPS",
                    "[$careerId, $commandUid, $key, $engineCommit, $totalEvs, $envelopeJson, 'pendente', $receivedAt]",
                    "[$careerId, $commandUid, $key, $engineCommit, $totalEvs, $envelopeJson, 'pendente', '2020-01-01 00:00:00.000000']",
                    "inconsistent_utc_timestamps",
                ),
                (
                    "C4-P101-6-OUTBOX-CMD-UID-MISMATCH",
                    "[$careerId, $commandUid, $key, $engineCommit, $totalEvs, $envelopeJson, 'pendente', $receivedAt]",
                    "[$careerId, CanonicalIdentity::uuidV4(), $key, $engineCommit, $totalEvs, $envelopeJson, 'pendente', $receivedAt]",
                    "command_uid_response_mismatch",
                ),
                (
                    "C4-P101-7-OUTBOX-PAYLOAD-DRIFT",
                    "[$careerId, $commandUid, $key, $engineCommit, $totalEvs, $envelopeJson, 'pendente', $receivedAt]",
                    "[$careerId, $commandUid, $key, $engineCommit, $totalEvs + 1, $envelopeJson, 'pendente', $receivedAt]",
                    "total_eventos_mismatch",
                ),
            ]
            for label, needle, replacement, expected_reason in p101_cases:
                pdir = tmp / label.lower()
                prepo = pdir / "repo"
                subprocess.run(["git", "clone", "--quiet", "--shared", str(ROOT), str(prepo)], check=True)
                subprocess.run(["git", "-C", str(prepo), "checkout", "--quiet", head], check=True)
                rf = prepo / "app" / "Repository.php"
                rsrc = rf.read_text(encoding="utf-8")
                if needle not in rsrc:
                    check(False, f"{label}: âncora não encontrada em app/Repository.php")
                    continue
                rf.write_text(rsrc.replace(needle, replacement, 1), encoding="utf-8")
                subprocess.run(["git", "-C", str(prepo), "config", "user.email", "test@example.invalid"], check=True)
                subprocess.run(["git", "-C", str(prepo), "config", "user.name", "Test"], check=True)
                subprocess.run(["git", "-C", str(prepo), "add", "app/Repository.php"], check=True)
                subprocess.run(["git", "-C", str(prepo), "commit", "--quiet", "-m", f"test: {label}"], check=True)
                phead = git_head(prepo)
                rp, jp, ep = make_run_and_jobs(pdir, phead, creds, db_name)
                op = pdir / "sealed"
                res_p = run_producer(prepo, rp, op, ep, jp, require_f05=True)
                combined_out = res_p.stderr + res_p.stdout
                check(
                    res_p.returncode != 0
                    and "F05-10" in combined_out
                    and expected_reason in combined_out
                    and not (op / "release.tar.gz").exists()
                    and not (op / "candidate.json").exists(),
                    f"{label}: Produtor recusa emissão de contrato em F05-10 ({expected_reason}) sem gerar artefato",
                    combined_out[:350],
                )

            fc_dir = tmp / "a4_fail_closed"
            fc_dir.mkdir()
            r_fc, j_fc, e_fc = make_run_and_jobs(fc_dir, head, creds, db_name)
            o_fc = fc_dir / "sealed"
            res_fc = subprocess.run(
                [sys.executable, str(MAIN_RELEASE), str(ROOT), str(r_fc), str(o_fc), "--php-bin", PHP_BIN, "--jobs", str(j_fc), "--require-f05-contract", "--require-os-isolation", "--worker-user", "nonexistent_f05_user_xyz"],
                env=e_fc,
                capture_output=True,
                text=True,
            )
            check(
                res_fc.returncode != 0
                and ("DB_ADMIN_SOCKET" in (res_fc.stderr + res_fc.stdout) or "OS UID isolation" in (res_fc.stderr + res_fc.stdout))
                and not (o_fc / "release.tar.gz").exists(),
                "ISO-A4-FAIL-CLOSED: Produtor falha fechado sem gerar artefato quando o isolamento OS/UID ou socket admin não está disponível",
                res_fc.stderr[:300],
            )

            # -----------------------------------------------------------------
            # CONTROLES NEGATIVOS TRANSACIONAIS (B-NEG-1..4 + C3-NEG-1..3 + C3-NEG-4-NO-ADMIN-FALLBACK)
            # -----------------------------------------------------------------
            c3_fb_dir = tmp / "c3_no_admin_fallback"
            export_commit(head, c3_fb_dir)
            fb_env = os.environ.copy()
            fb_env.update({"DB_HOST": "127.0.0.1", "DB_PORT": str(creds["port"]), "DB_DATABASE": db_name, "DB_USERNAME": creds["user"], "DB_PASSWORD": creds["pass"]})
            res_fb_missing = subprocess.run(
                [PHP_BIN, str(SUPERVISOR), "--target", str(c3_fb_dir), "--worker", str(WORKER), "--fixtures", str(FIXTURES), "--aux-manifest", str(AUX_MANIFEST), "--aux-root", str(ROOT), "--mysql"],
                env=fb_env,
                capture_output=True,
                text=True,
            )
            res_fb_root = subprocess.run(
                [PHP_BIN, str(SUPERVISOR), "--target", str(c3_fb_dir), "--worker", str(WORKER), "--fixtures", str(FIXTURES), "--aux-manifest", str(AUX_MANIFEST), "--aux-root", str(ROOT), "--mysql", "--worker-db-user", "root", "--worker-db-pass", creds["pass"]],
                env=fb_env,
                capture_output=True,
                text=True,
            )
            check(
                res_fb_missing.returncode != 0
                and "--worker-db-user" in (res_fb_missing.stderr + res_fb_missing.stdout)
                and res_fb_root.returncode != 0
                and "--worker-db-user" in (res_fb_root.stderr + res_fb_root.stdout),
                "C3-NEG-4-NO-ADMIN-FALLBACK: Supervisor recusa falha fechada sem --worker-db-user dedicado ou com usuário admin/root",
                (res_fb_missing.stdout + " | " + res_fb_root.stdout)[:300],
            )

            trans_cases = [
                (
                    "B-NEG-1-DECISAO",
                    "if($cachedResp) {",
                    "if($cachedResp) { $this->query(\"UPDATE rumo10_decisoes SET resultado_json=JSON_SET(resultado_json,'$.tampered',true) WHERE carreira_id=(SELECT id FROM rumo10_carreiras WHERE conta_id=?) LIMIT 1\",[$account]); $this->db->commit(); $this->db->beginTransaction();",
                    "rumo10_decisoes",
                ),
                (
                    "B-NEG-2-OUTBOX",
                    "if($cachedResp) {",
                    "if($cachedResp) { $this->query(\"UPDATE rumo10_f01_outbox SET payload_json=JSON_SET(payload_json,'$.tampered',true) WHERE carreira_id=(SELECT id FROM rumo10_carreiras WHERE conta_id=?) LIMIT 1\",[$account]); $this->db->commit(); $this->db->beginTransaction();",
                    "rumo10_f01_outbox",
                ),
                (
                    "B-NEG-3-RESPOSTA",
                    "if($cachedResp) {",
                    "if($cachedResp) { $this->query(\"UPDATE rumo10_f01_respostas SET resposta_json=JSON_SET(resposta_json,'$.tampered',true) WHERE carreira_id=(SELECT id FROM rumo10_carreiras WHERE conta_id=?) AND chave=?\",[$account,$key]); $this->db->commit(); $this->db->beginTransaction();",
                    "rumo10_f01_respostas",
                ),
                (
                    "B-NEG-4-STALE-STATE",
                    "if($version!==$g['version']) throw new InvalidArgumentException('Esta tela ficou desatualizada. Recarregue antes de escolher.');",
                    "if($version!==$g['version']) { $this->query(\"UPDATE rumo10_universos SET estado_json=JSON_SET(estado_json,'$.tampered_stale',true) WHERE carreira_id=?\",[$g['id']]); $this->db->commit(); throw new InvalidArgumentException('Esta tela ficou desatualizada. Recarregue antes de escolher.'); }",
                    "rumo10_universos",
                ),
                (
                    "C3-NEG-1-OUTBOX-TENTATIVAS",
                    "if($cachedResp) {",
                    "if($cachedResp) { $this->query(\"UPDATE rumo10_f01_outbox SET tentativas=tentativas+1 WHERE carreira_id=(SELECT id FROM rumo10_carreiras WHERE conta_id=?) LIMIT 1\",[$account]); $this->db->commit(); $this->db->beginTransaction();",
                    "rumo10_f01_outbox",
                ),
                (
                    "C3-NEG-2-RELOAD-MUTATION",
                    "if($snapshot) return json_decode($snapshot,true,512,JSON_THROW_ON_ERROR);",
                    "if($snapshot) { if(!$lock) { $this->query(\"UPDATE rumo10_carreiras SET handicap=CONCAT(COALESCE(handicap,''),'R') WHERE id=?\",[$c['id']]); } return json_decode($snapshot,true,512,JSON_THROW_ON_ERROR); }",
                    "rumo10_carreiras",
                ),
                (
                    "C3-NEG-3-OUTBOX-OPS-FIELDS",
                    "if($cachedResp) {",
                    "if($cachedResp) { $this->query(\"UPDATE rumo10_f01_outbox SET erro='silent_err', received_at_utc='2026-01-01 00:00:00.000000', persisted_at_utc='2026-01-01 00:00:01.000000', projected_at_utc='2026-01-01 00:00:02.000000' WHERE carreira_id=(SELECT id FROM rumo10_carreiras WHERE conta_id=?) LIMIT 1\",[$account]); $this->db->commit(); $this->db->beginTransaction();",
                    "rumo10_f01_outbox",
                ),
            ]
            w_neg_user = f"f05_n_{secrets.token_hex(4)}"
            w_neg_pass = secrets.token_hex(12)
            subprocess.run([PHP_BIN, "-r", grant_code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], db_name, w_neg_user, w_neg_pass], check=True)
            try:
                for label, needle, replacement, expected_table in trans_cases:
                    tdir = tmp / label.lower()
                    export_commit(head, tdir)
                    rep_file = tdir / "app" / "Repository.php"
                    rep_src = rep_file.read_text(encoding="utf-8")
                    if needle not in rep_src:
                        check(False, f"{label}: âncora não encontrada em app/Repository.php")
                        continue
                    rep_src = rep_src.replace(needle, replacement, 1)
                    rep_file.write_text(rep_src, encoding="utf-8")
                    t_env = os.environ.copy()
                    t_env.update({"DB_HOST": "127.0.0.1", "DB_PORT": str(creds["port"]), "DB_DATABASE": db_name, "DB_USERNAME": creds["user"], "DB_PASSWORD": creds["pass"]})
                    res_t = subprocess.run(
                        [PHP_BIN, str(SUPERVISOR), "--target", str(tdir), "--worker", str(WORKER), "--fixtures", str(FIXTURES), "--aux-manifest", str(AUX_MANIFEST), "--aux-root", str(ROOT), "--mysql", "--worker-db-user", w_neg_user, "--worker-db-pass", w_neg_pass],
                        env=t_env,
                        capture_output=True,
                        text=True,
                    )
                    check(
                        res_t.returncode == 2 and "F05-09" in res_t.stdout and expected_table in res_t.stdout,
                        f"{label}: Mutação silenciosa em {expected_table} (53 colunas / 4 fronteiras) é detectada e rejeitada em F05-09",
                        res_t.stdout[-400:],
                    )
            finally:
                subprocess.run([PHP_BIN, "-r", drop_code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], w_neg_user], check=False)

            # -----------------------------------------------------------------
            # NEG-A: Writer anterior (47c77158) declarando falsamente o contrato F05 -> REJEITADO
            # -----------------------------------------------------------------
            a_dir = tmp / "neg_a"
            export_commit(BASELINE_SHA, a_dir)
            old_md = a_dir / "app" / "MatchDiscipline.php"
            old_md.write_text(old_md.read_text(encoding="utf-8") + "\n// rumo10-discipline-f05-v1\n", encoding="utf-8")
            res_a = subprocess.run(
                [PHP_BIN, str(SUPERVISOR), "--target", str(a_dir), "--worker", str(WORKER), "--fixtures", str(FIXTURES)],
                capture_output=True,
                text=True,
            )
            check(
                res_a.returncode == 2 and '"ok": false' in res_a.stdout,
                "NEG-A: Writer anterior (47c77158) declarando falsamente rumo10-discipline-f05-v1 é rejeitado pelo supervisor",
                res_a.stdout[:300],
            )

            # -----------------------------------------------------------------
            # NEG-B: Runtime ee52bbe (regressão de multiplicidade AUD-05-02) -> REJEITADO sem artefato
            # -----------------------------------------------------------------
            b_dir = tmp / "neg_b"
            b_repo = b_dir / "repo"
            subprocess.run(["git", "clone", "--quiet", "--shared", str(ROOT), str(b_repo)], check=True)
            subprocess.run(["git", "-C", str(b_repo), "checkout", "--quiet", EE52BBE_SHA], check=True)
            run_b, jobs_b, env_b = make_run_and_jobs(b_dir, EE52BBE_SHA, creds, db_name)
            out_b = b_dir / "sealed"
            res_b = run_producer(b_repo, run_b, out_b, env_b, jobs_b, require_f05=True)
            check(
                res_b.returncode != 0
                and "F05-03" in (res_b.stderr + res_b.stdout)
                and not (out_b / "release.tar.gz").exists()
                and not (out_b / "candidate.json").exists(),
                "NEG-B: Runtime ee52bbe (regressão de multiplicidade AUD-05-02) é rejeitado em F05-03 sem gerar artefato",
                res_b.stderr[:300],
            )

            # -----------------------------------------------------------------
            # NEG-C: Regressão parcial no encerramento oficial -> REJEITADO em F05-07
            # -----------------------------------------------------------------
            c_dir = tmp / "neg_c"
            export_commit(head, c_dir)
            c_md = c_dir / "app" / "MatchDiscipline.php"
            c_md.write_text(
                c_md.read_text(encoding="utf-8").replace("$m['collective_cards_finalized'] = true;", "// regression"),
                encoding="utf-8",
            )
            res_c = subprocess.run(
                [PHP_BIN, str(SUPERVISOR), "--target", str(c_dir), "--worker", str(WORKER), "--fixtures", str(FIXTURES)],
                capture_output=True,
                text=True,
            )
            check(
                res_c.returncode == 2 and "F05-07" in res_c.stdout,
                "NEG-C: Regressão parcial no encerramento oficial é rejeitada especificamente em F05-07",
                res_c.stdout[:300],
            )

            # -----------------------------------------------------------------
            # NEG-D: Manipulação/substituição do supervisor OU do worker -> REJEITADA por digest SHA-256
            # -----------------------------------------------------------------
            d_dir = tmp / "neg_d"
            d_dir.mkdir()
            fake_sup = d_dir / "fake-sup.php"
            fake_sup.write_text('<?php echo json_encode(["ok"=>true,"contract"=>"rumo10-discipline-f05-v1","checks_passed"=>12,"checks_total"=>12]);', encoding="utf-8")
            run_d1, jobs_d1, env_d1 = make_run_and_jobs(d_dir, head, creds, db_name)
            out_d1 = d_dir / "sealed1"
            res_d1 = run_producer(ROOT, run_d1, out_d1, env_d1, jobs_d1, require_f05=True, supervisor_override=fake_sup)
            out_d2 = d_dir / "sealed2"
            res_d2 = run_producer(ROOT, run_d1, out_d2, env_d1, jobs_d1, require_f05=True, worker_override=fake_sup)
            check(
                res_d1.returncode != 0 and "supervisor missing or integrity digest mismatch" in res_d1.stderr
                and res_d2.returncode != 0 and "worker missing or integrity digest mismatch" in res_d2.stderr
                and not (out_d1 / "release.tar.gz").exists() and not (out_d2 / "release.tar.gz").exists(),
                "NEG-D: Manipulação/substituição do supervisor ou do worker é rejeitada por integridade SHA-256 sem gerar artefato",
            )

            # -----------------------------------------------------------------
            # NEG-F: Evidência vinculada a outro SHA, outro run_id ou outra run_attempt -> REJEITADA
            # -----------------------------------------------------------------
            f_ok = True
            for tag, kwargs in [
                ("wrong_sha", {"job_head": "0" * 40}),
                ("wrong_run", {"job_run_id": 99999}),
                ("wrong_attempt", {"job_attempt": 2}),
            ]:
                fd = tmp / f"neg_f_{tag}"
                fd.mkdir()
                rf, jf, ef = make_run_and_jobs(fd, head, creds, db_name, **kwargs)
                of = fd / "sealed"
                res_f = run_producer(ROOT, rf, of, ef, jf, require_f05=True)
                if res_f.returncode == 0 or (of / "release.tar.gz").exists() or (of / "candidate.json").exists():
                    f_ok = False
            check(f_ok, "NEG-F: Evidência vinculada a outro SHA, outro run_id ou outra run_attempt é rejeitada sem artefato")

            # -----------------------------------------------------------------
            # NEG-H + P2-CI: conclusion=null, skipped, step obrigatório ausente, job ausente, --jobs omitido
            # -----------------------------------------------------------------
            h_ok = True
            for tag, use_jobs, kwargs in [
                ("null_conclusion", True, {"step_conclusion": None}),
                ("skipped_step", True, {"step_conclusion": "skipped"}),
                ("wrong_step_name", True, {"step_name": "Other step"}),
                ("missing_compat_job", True, {"omit_compat_job": True}),
                ("no_jobs_file", False, {}),
            ]:
                hd = tmp / f"neg_h_{tag}"
                hd.mkdir()
                rh, jh, eh = make_run_and_jobs(hd, head, creds, db_name, **kwargs)
                oh = hd / "sealed"
                res_h = run_producer(ROOT, rh, oh, eh, jh if use_jobs else None, require_f05=True)
                if res_h.returncode == 0 or (oh / "release.tar.gz").exists() or (oh / "candidate.json").exists():
                    h_ok = False
            check(h_ok, "NEG-H / P2-CI: conclusion=null, step skipped, step obrigatório ausente, job ausente ou --jobs omitido são rejeitados")

            # -----------------------------------------------------------------
            # P2-NO-MYSQL: --require-f05-contract sem banco descartável -> fail-closed
            # -----------------------------------------------------------------
            nm_dir = tmp / "p2_no_mysql"
            nm_dir.mkdir()
            rnm, jnm, enm = make_run_and_jobs(nm_dir, head, creds=None, db_name=None)
            onm = nm_dir / "sealed"
            res_nm = run_producer(ROOT, rnm, onm, enm, jnm, require_f05=True)
            check(
                res_nm.returncode != 0
                and "Disposable isolated MySQL database required" in res_nm.stderr
                and not (onm / "release.tar.gz").exists(),
                "P2-NO-MYSQL: Produtor recusa emitir contrato F05 sem execução dos 12 controles em MySQL descartável",
                res_nm.stderr[:300],
            )

            # -----------------------------------------------------------------
            # P2-OUT-PRESERVE: Falha em pasta pré-existente não apaga nem sobrescreve artefatos legítimos
            # -----------------------------------------------------------------
            existing_sha = hashlib.sha256((out_p1 / "release.tar.gz").read_bytes()).hexdigest()
            r_dup, j_dup, e_dup = make_run_and_jobs(p1_dir, head, creds, db_name, step_conclusion="skipped")
            res_dup = run_producer(ROOT, r_dup, out_p1, e_dup, j_dup, require_f05=True)
            after_sha = hashlib.sha256((out_p1 / "release.tar.gz").read_bytes()).hexdigest()
            check(
                res_dup.returncode != 0
                and "Refusing to overwrite pre-existing output artifacts" in res_dup.stderr
                and existing_sha == after_sha
                and (out_p1 / "candidate.json").is_file(),
                "P2-OUT-PRESERVE: Execução reprovada não apaga nem sobrescreve artefatos legítimos de outra execução",
                res_dup.stderr[:300],
            )
    finally:
        manage_disposable_db(creds, db_name, create=False)
        print(f"Disposable DB `{db_name}` dropped cleanly.")

    print("\n=======================================================")
    print(f"RESULTADO MATRIZ OPS-CONTRACT-001-G1-C4: {passed} PASS | {failed} FAIL")
    print("=======================================================")
    return 0 if failed == 0 else 1


if __name__ == "__main__":
    raise SystemExit(main())
