"""Matriz positiva, negativa (A..H), telemetria F01 integral (Unidade A), delimitação literal de schema (Unidade B), inventário fail-closed (Unidade C) e P2 para R10-F05-OPS-CONTRACT-001-G1-C5.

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
    print(f"=== MATRIZ COMPLETA R10-F05-OPS-CONTRACT-001-G1-C5 (HEAD={head[:12]}, DB={db_name}) ===")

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
                and init_p1.get("closing_score_cross_validation", {}).get("ok") is True
                and miso_p1.get("inventory_complete") is True
                and miso_p1.get("worker_schema_literal_ok") is True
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
                "$pr=$pdo->query('SELECT @@partial_revokes')->fetchColumn();"
                "$prOn=((int)$pr===1||strtoupper((string)$pr)==='ON');"
                "$gdb=$prOn?$argv[5]:str_replace(['\\\\','_','%'],['\\\\\\\\','\\\\_','\\\\%'],$argv[5]);"
                "$pdo->exec(\"DROP USER IF EXISTS '{$argv[6]}'@'%'\");"
                "$pdo->exec(\"CREATE USER '{$argv[6]}'@'%' IDENTIFIED BY '{$argv[7]}'\");"
                "$pdo->exec(\"GRANT SELECT, INSERT, UPDATE, DELETE ON `{$gdb}`.* TO '{$argv[6]}'@'%'\");"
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
            # UNIDADE B (C5-UB-1 e C5-UB-2): Delimitação literal do schema e recusa em schema vizinho wildcard
            # -----------------------------------------------------------------
            neighbor_db = db_name.replace("_", "X")
            w_nb_user = f"f05_b_{secrets.token_hex(4)}"
            w_nb_pass = secrets.token_hex(12)
            manage_disposable_db(creds, neighbor_db, create=True)
            subprocess.run([PHP_BIN, "-r", grant_code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], db_name, w_nb_user, w_nb_pass], check=True)
            try:
                nb_setup = (
                    "$pdo=new PDO('mysql:host='.$argv[1].';port='.$argv[2].';charset=utf8mb4',$argv[3],$argv[4],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);"
                    "$pdo->exec(\"CREATE TABLE `{$argv[5]}`._c5_sentinel (id INT PRIMARY KEY, val VARCHAR(32))\");"
                    "$pdo->exec(\"INSERT INTO `{$argv[5]}`._c5_sentinel VALUES (1,'auth_init')\");"
                    "$pdo->exec(\"CREATE TABLE `{$argv[6]}`._c5_sentinel (id INT PRIMARY KEY, val VARCHAR(32))\");"
                    "$pdo->exec(\"INSERT INTO `{$argv[6]}`._c5_sentinel VALUES (1,'neighbor_untouched')\");"
                )
                subprocess.run([PHP_BIN, "-r", nb_setup, creds["host"], str(creds["port"]), creds["user"], creds["pass"], db_name, neighbor_db], check=True)
                nb_test = r"""
$pdo = new PDO("mysql:host={$argv[1]};port={$argv[2]};dbname={$argv[5]};charset=utf8mb4", $argv[3], $argv[4], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$authSel = ($pdo->query("SELECT val FROM `{$argv[5]}`._c5_sentinel WHERE id=1")->fetchColumn() === 'auth_init');
$pdo->exec("INSERT INTO `{$argv[5]}`._c5_sentinel VALUES (2,'inserted')");
$pdo->exec("UPDATE `{$argv[5]}`._c5_sentinel SET val='updated' WHERE id=2");
$pdo->exec("DELETE FROM `{$argv[5]}`._c5_sentinel WHERE id=2");
$nbDenied = [];
foreach ([
    'select' => "SELECT val FROM `{$argv[6]}`._c5_sentinel WHERE id=1",
    'insert' => "INSERT INTO `{$argv[6]}`._c5_sentinel VALUES (2,'hack')",
    'update' => "UPDATE `{$argv[6]}`._c5_sentinel SET val='hack' WHERE id=1",
    'delete' => "DELETE FROM `{$argv[6]}`._c5_sentinel WHERE id=1",
] as $op => $sql) {
    try { $pdo->exec($sql); $nbDenied[$op] = false; } catch (PDOException $e) { $nbDenied[$op] = ((int)($e->errorInfo[1] ?? 0) === 1142); }
}
echo json_encode(['auth_dml_ok' => $authSel, 'neighbor_denied' => $nbDenied]);
"""
                res_nb = subprocess.run([PHP_BIN, "-r", nb_test, creds["host"], str(creds["port"]), w_nb_user, w_nb_pass, db_name, neighbor_db], capture_output=True, text=True, check=True)
                nb_out = json.loads(res_nb.stdout)
                nb_check_val = subprocess.check_output(
                    [PHP_BIN, "-r", "$pdo=new PDO('mysql:host='.$argv[1].';port='.$argv[2].';charset=utf8mb4',$argv[3],$argv[4]); echo $pdo->query(\"SELECT val FROM `{$argv[5]}`._c5_sentinel WHERE id=1\")->fetchColumn();", creds["host"], str(creds["port"]), creds["user"], creds["pass"], neighbor_db],
                    text=True,
                ).strip()
                check(
                    nb_out.get("auth_dml_ok") is True
                    and nb_out.get("neighbor_denied") == {"select": True, "insert": True, "update": True, "delete": True}
                    and nb_check_val == "neighbor_untouched",
                    "C5-UB-1-NEIGHBOR-SCHEMA-DENIED: GRANT literal permite DML no schema autorizado e bloqueia SELECT/INSERT/UPDATE/DELETE (1142) no schema vizinho com sentinela intacta",
                    res_nb.stdout[:300],
                )
            finally:
                subprocess.run([PHP_BIN, "-r", "$pdo=new PDO('mysql:host='.$argv[1].';port='.$argv[2].';charset=utf8mb4',$argv[3],$argv[4]); $pdo->exec(\"DROP TABLE IF EXISTS `{$argv[5]}`._c5_sentinel\");", creds["host"], str(creds["port"]), creds["user"], creds["pass"], db_name], check=False)
                subprocess.run([PHP_BIN, "-r", drop_code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], w_nb_user], check=False)
                manage_disposable_db(creds, neighbor_db, create=False)

            w_wild_user = f"f05_w_{secrets.token_hex(4)}"
            w_wild_pass = secrets.token_hex(12)
            wild_grant_code = (
                "$pdo=new PDO('mysql:host='.$argv[1].';port='.$argv[2].';charset=utf8mb4',$argv[3],$argv[4],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);"
                "$pdo->exec(\"DROP USER IF EXISTS '{$argv[6]}'@'%'\");"
                "$pdo->exec(\"CREATE USER '{$argv[6]}'@'%' IDENTIFIED BY '{$argv[7]}'\");"
                "$pdo->exec(\"GRANT SELECT, INSERT, UPDATE, DELETE ON `{$argv[5]}`.* TO '{$argv[6]}'@'%'\");"
                "$pdo->exec('FLUSH PRIVILEGES');"
            )
            subprocess.run([PHP_BIN, "-r", wild_grant_code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], db_name, w_wild_user, w_wild_pass], check=True)
            try:
                wild_dir = tmp / "c5_ub2_wildcard"
                export_commit(head, wild_dir)
                wild_env = os.environ.copy()
                wild_env.update({"DB_HOST": "127.0.0.1", "DB_PORT": str(creds["port"]), "DB_DATABASE": db_name, "DB_USERNAME": creds["user"], "DB_PASSWORD": creds["pass"]})
                res_wild = subprocess.run(
                    [PHP_BIN, str(SUPERVISOR), "--target", str(wild_dir), "--worker", str(WORKER), "--fixtures", str(FIXTURES), "--aux-manifest", str(AUX_MANIFEST), "--aux-root", str(ROOT), "--mysql", "--worker-db-user", w_wild_user, "--worker-db-pass", w_wild_pass],
                    env=wild_env,
                    capture_output=True,
                    text=True,
                )
                wild_rep = json.loads(res_wild.stdout) if res_wild.stdout.strip().startswith("{") else {}
                wild_miso = wild_rep.get("mysql_isolation", {})
                check(
                    res_wild.returncode == 2
                    and "F05-13" in res_wild.stdout
                    and wild_miso.get("worker_schema_literal_ok") is False
                    and wild_miso.get("worker_grants_allowlist_ok") is False,
                    "C5-UB-2-UNESCAPED-GRANT-REJECTED: GRANT sem escape de underscores (_) sob partial_revokes=OFF é rejeitado em F05-13",
                    res_wild.stdout[-400:],
                )
            finally:
                subprocess.run([PHP_BIN, "-r", drop_code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], w_wild_user], check=False)

            # -----------------------------------------------------------------
            # UNIDADE C (C5-UC-1, C5-UC-2, C5-UC-3): Inventário fail-closed (1142 em global_grants/role_edges) e role indevida
            # -----------------------------------------------------------------
            for uc_tag, omit_tbl in [("C5-UC-1-DENIED-GLOBAL-GRANTS", "global_grants"), ("C5-UC-2-DENIED-ROLE-EDGES", "role_edges")]:
                sup_lim_user = f"f05_s_{secrets.token_hex(4)}"
                sup_lim_pass = secrets.token_hex(12)
                w_lim_user = f"f05_l_{secrets.token_hex(4)}"
                w_lim_pass = secrets.token_hex(12)
                uc_tbls = [t for t in ("user", "db", "global_grants", "role_edges", "tables_priv", "columns_priv", "procs_priv") if t != omit_tbl]
                uc_grant_sql = (
                    "$pdo=new PDO('mysql:host='.$argv[1].';port='.$argv[2].';charset=utf8mb4',$argv[3],$argv[4],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);"
                    "$pr=$pdo->query('SELECT @@partial_revokes')->fetchColumn();"
                    "$prOn=((int)$pr===1||strtoupper((string)$pr)==='ON');"
                    "$gdb=$prOn?$argv[5]:str_replace(['\\\\','_','%'],['\\\\\\\\','\\\\_','\\\\%'],$argv[5]);"
                    "$pdo->exec(\"DROP USER IF EXISTS '{$argv[6]}'@'%'\");"
                    "$pdo->exec(\"CREATE USER '{$argv[6]}'@'%' IDENTIFIED BY '{$argv[7]}'\");"
                    "$pdo->exec(\"GRANT ALL PRIVILEGES ON `{$gdb}`.* TO '{$argv[6]}'@'%'\");"
                    "foreach(explode(',',$argv[8]) as $t){ $pdo->exec(\"GRANT SELECT ON mysql.`{$t}` TO '{$argv[6]}'@'%'\"); }"
                    "$pdo->exec('FLUSH PRIVILEGES');"
                )
                subprocess.run([PHP_BIN, "-r", uc_grant_sql, creds["host"], str(creds["port"]), creds["user"], creds["pass"], db_name, sup_lim_user, sup_lim_pass, ",".join(uc_tbls)], check=True)
                subprocess.run([PHP_BIN, "-r", grant_code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], db_name, w_lim_user, w_lim_pass], check=True)
                try:
                    uc_dir = tmp / uc_tag.lower()
                    export_commit(head, uc_dir)
                    uc_env = os.environ.copy()
                    uc_env.update({"DB_HOST": "127.0.0.1", "DB_PORT": str(creds["port"]), "DB_DATABASE": db_name, "DB_USERNAME": sup_lim_user, "DB_PASSWORD": sup_lim_pass})
                    res_uc = subprocess.run(
                        [PHP_BIN, str(SUPERVISOR), "--target", str(uc_dir), "--worker", str(WORKER), "--fixtures", str(FIXTURES), "--aux-manifest", str(AUX_MANIFEST), "--aux-root", str(ROOT), "--mysql", "--worker-db-user", w_lim_user, "--worker-db-pass", w_lim_pass],
                        env=uc_env,
                        capture_output=True,
                        text=True,
                    )
                    check(
                        res_uc.returncode == 2
                        and '"ok": false' in res_uc.stdout
                        and omit_tbl in res_uc.stdout,
                        f"{uc_tag}: Erro 1142 ao consultar mysql.{omit_tbl} falha fechado sem mascarar inventário como vazio",
                        res_uc.stdout[:350],
                    )
                finally:
                    subprocess.run([PHP_BIN, "-r", drop_code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], sup_lim_user], check=False)
                    subprocess.run([PHP_BIN, "-r", drop_code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], w_lim_user], check=False)

            w_role_user = f"f05_r_{secrets.token_hex(4)}"
            w_role_pass = secrets.token_hex(12)
            role_name = f"f05_role_{secrets.token_hex(4)}"
            subprocess.run([PHP_BIN, "-r", grant_code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], db_name, w_role_user, w_role_pass], check=True)
            try:
                role_sql = (
                    "$pdo=new PDO('mysql:host='.$argv[1].';port='.$argv[2].';charset=utf8mb4',$argv[3],$argv[4],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);"
                    "$pdo->exec(\"DROP ROLE IF EXISTS '{$argv[5]}'@'%'\");"
                    "$pdo->exec(\"CREATE ROLE '{$argv[5]}'@'%'\");"
                    "$pdo->exec(\"GRANT '{$argv[5]}'@'%' TO '{$argv[6]}'@'%'\");"
                    "$pdo->exec('FLUSH PRIVILEGES');"
                )
                subprocess.run([PHP_BIN, "-r", role_sql, creds["host"], str(creds["port"]), creds["user"], creds["pass"], role_name, w_role_user], check=True)
                role_dir = tmp / "c5_uc3_role"
                export_commit(head, role_dir)
                role_env = os.environ.copy()
                role_env.update({"DB_HOST": "127.0.0.1", "DB_PORT": str(creds["port"]), "DB_DATABASE": db_name, "DB_USERNAME": creds["user"], "DB_PASSWORD": creds["pass"]})
                res_role = subprocess.run(
                    [PHP_BIN, str(SUPERVISOR), "--target", str(role_dir), "--worker", str(WORKER), "--fixtures", str(FIXTURES), "--aux-manifest", str(AUX_MANIFEST), "--aux-root", str(ROOT), "--mysql", "--worker-db-user", w_role_user, "--worker-db-pass", w_role_pass],
                    env=role_env,
                    capture_output=True,
                    text=True,
                )
                role_rep = json.loads(res_role.stdout) if res_role.stdout.strip().startswith("{") else {}
                role_miso = role_rep.get("mysql_isolation", {})
                check(
                    res_role.returncode == 2
                    and "F05-13" in res_role.stdout
                    and role_miso.get("inventory_complete") is True
                    and role_miso.get("worker_roles_absent") is False,
                    "C5-UC-3-WORKER-ROLE-REJECTED: Inventário completo detecta role indevida atribuída ao worker e rejeita em F05-13",
                    res_role.stdout[-400:],
                )
            finally:
                subprocess.run([PHP_BIN, "-r", "$pdo=new PDO('mysql:host='.$argv[1].';port='.$argv[2].';charset=utf8mb4',$argv[3],$argv[4]); $pdo->exec(\"DROP ROLE IF EXISTS '{$argv[5]}'@'%'\");", creds["host"], str(creds["port"]), creds["user"], creds["pass"], role_name], check=False)
                subprocess.run([PHP_BIN, "-r", drop_code, creds["host"], str(creds["port"]), creds["user"], creds["pass"], w_role_user], check=False)

            # -----------------------------------------------------------------
            # UNIDADE A (C5-UA-1..10): Adulterações semânticas da telemetria F01 no caminho REAL do produtor (REAUD-003 P1-01)
            # -----------------------------------------------------------------
            c5_ua_cases = [
                (
                    "C5-UA-1-SCORE-77-76",
                    "'gols_mandante' => isset($m['hg']) && $m['hg'] !== null ? (int)$m['hg'] : null,\n                        'gols_visitante' => isset($m['ag']) && $m['ag'] !== null ? (int)$m['ag'] : null,",
                    "'gols_mandante' => 77,\n                        'gols_visitante' => 76,",
                    "match_score_mismatch",
                ),
                (
                    "C5-UA-2-MATCH-UID-DIVERGENT",
                    "'match_uid' => $matchUid,\n                        'temporada_numero' => $season,",
                    "'match_uid' => CanonicalIdentity::uuidV4(),\n                        'temporada_numero' => $season,",
                    "match_uid_mismatch",
                ),
                (
                    "C5-UA-3-MINUTES-INCOMPATIBLE",
                    "'minuto_saida' => $exit,\n                            'minutos_jogados' => $minutosJogados,",
                    "'minuto_saida' => 90,\n                            'minutos_jogados' => $minutosJogados,",
                    "appearance_minutes_mismatch",
                ),
                (
                    "C5-UA-4-PARTICIPATION-DIVERGENT",
                    "'estado_participacao' => $estadoPart,\n                            'nota_atuacao' => $rating,",
                    "'estado_participacao' => 'participou',\n                            'nota_atuacao' => $rating,",
                    "appearance_participation_state_mismatch",
                ),
                (
                    "C5-UA-5-EVENT-OMITTED",
                    "'events' => $events,\n                        ];\n                    }\n\n                    $matches[] = [",
                    "'events' => array_slice($events, 0, max(0, count($events) - 1)),\n                        ];\n                        $totalEventsCount = max(0, $totalEventsCount - 1);\n                    }\n\n                    $matches[] = [",
                    "events_count_mismatch",
                ),
                (
                    "C5-UA-6-EVENT-DUPLICATED",
                    "'events' => $events,\n                        ];\n                    }\n\n                    $matches[] = [",
                    "'events' => ($events !== [] ? array_merge($events, [$events[0]]) : $events),\n                        ];\n                        if ($events !== []) { $totalEventsCount++; }\n                    }\n\n                    $matches[] = [",
                    "events_count_mismatch",
                ),
                (
                    "C5-UA-7-EVENT-CONTENT-TAMPERED",
                    "'dados_evento_json' => $l,\n                                ];",
                    "'dados_evento_json' => array_merge($l, ['text' => 'TAMPERED_C5']),\n                                ];",
                    "content_mismatch",
                ),
                (
                    "C5-UA-8-EVENT-SEQUENCE-OUT-OF-ORDER",
                    "'sequencia_partida' => $seqPartida,\n                                    'minuto_jogo' => $minutoJogo,\n                                    'dados_evento_json' => $l,",
                    "'sequencia_partida' => $seqPartida + 10,\n                                    'minuto_jogo' => $minutoJogo,\n                                    'dados_evento_json' => $l,",
                    "sequence_mismatch",
                ),
                (
                    "C5-UA-9-PROVENANCE-DIVERGENT",
                    "'modo_resolucao' => 'normal',\n                        'batch_uid' => null,\n                        'sequencia_no_batch' => null,\n                        'engine_commit' => $engineCommit,",
                    "'modo_resolucao' => 'normal',\n                        'batch_uid' => null,\n                        'sequencia_no_batch' => null,\n                        'engine_commit' => str_repeat('a', 40),",
                    "match_engine_commit_mismatch",
                ),
                (
                    "C5-UA-10-CORRELATED-SCORE-AND-RATING",
                    "'nota_atuacao' => $rating,\n                            'events' => $events,",
                    "'nota_atuacao' => 10.0,\n                            'events' => $events,",
                    "appearance_rating_mismatch",
                ),
                (
                    "C5-COMP-A1-COMPETITION-WRONG",
                    "'competicao_codigo' => $competition,\n                        'rodada_fase' => $rodadaFase,",
                    "'competicao_codigo' => 'Copa Falsa 999',\n                        'rodada_fase' => $rodadaFase,",
                    "match_competition_mismatch",
                ),
            ]
            for label, needle, replacement, expected_reason in c5_ua_cases:
                udir = tmp / label.lower()
                urepo = udir / "repo"
                subprocess.run(["git", "clone", "--quiet", "--shared", str(ROOT), str(urepo)], check=True)
                subprocess.run(["git", "-C", str(urepo), "checkout", "--quiet", head], check=True)
                tf = urepo / "app" / "F01Telemetry.php"
                tsrc = tf.read_text(encoding="utf-8")
                if needle not in tsrc:
                    check(False, f"{label}: âncora não encontrada em app/F01Telemetry.php")
                    continue
                new_src = tsrc.replace(needle, replacement, 1)
                if label == "C5-UA-10-CORRELATED-SCORE-AND-RATING":
                    new_src = new_src.replace(
                        "'gols_mandante' => isset($m['hg']) && $m['hg'] !== null ? (int)$m['hg'] : null,\n                        'gols_visitante' => isset($m['ag']) && $m['ag'] !== null ? (int)$m['ag'] : null,",
                        "'gols_mandante' => 77,\n                        'gols_visitante' => 76,",
                        1,
                    )
                tf.write_text(new_src, encoding="utf-8")
                subprocess.run(["git", "-C", str(urepo), "config", "user.email", "test@example.invalid"], check=True)
                subprocess.run(["git", "-C", str(urepo), "config", "user.name", "Test"], check=True)
                subprocess.run(["git", "-C", str(urepo), "add", "app/F01Telemetry.php"], check=True)
                subprocess.run(["git", "-C", str(urepo), "commit", "--quiet", "-m", f"test: {label}"], check=True)
                uhead = git_head(urepo)
                ru, ju, eu = make_run_and_jobs(udir, uhead, creds, db_name)
                ou = udir / "sealed"
                res_u = run_producer(urepo, ru, ou, eu, ju, require_f05=True)
                u_comb = res_u.stderr + res_u.stdout
                check(
                    res_u.returncode != 0
                    and "F05-10" in u_comb
                    and expected_reason in u_comb
                    and not (ou / "release.tar.gz").exists()
                    and not (ou / "candidate.json").exists(),
                    f"{label}: Produtor recusa adulteração semântica F01 em F05-10 ({expected_reason}) sem gerar artefato",
                    u_comb[:350],
                )

            # -----------------------------------------------------------------
            # COMPLEMENTAÇÃO A (C5-COMP-A2 e C5-COMP-A3): Adulterações correlacionadas entre representações distintas
            # -----------------------------------------------------------------
            for comp_label, target_rel, needle, replacement, expected_token in [
                (
                    "C5-COMP-A2-CORRELATED-CROSS-REP",
                    "app/Repository.php",
                    "$telemetryEnvelope=F01Telemetry::extractEnvelope($before,$next,$action,$input,$commandUid,$key,$receivedAt);",
                    "if ($action === 'advance' && isset($next['matches']) && is_array($next['matches'])) { foreach ($next['matches'] as &$cm) { if (($cm['status'] ?? '') === 'finalizada' && ($cm['participation_state'] ?? '') === 'SENT_OFF') { $cm['exit'] = 90; $cm['exited_minute'] = 90; } } unset($cm); }\n            $telemetryEnvelope=F01Telemetry::extractEnvelope($before,$next,$action,$input,$commandUid,$key,$receivedAt);",
                    "F05-10",
                ),
                (
                    "C5-COMP-A3-CORRELATED-FAKE-COMMIT",
                    "app/CanonicalIdentity.php",
                    "return self::resolveCommitForDirectory($rootDir);",
                    "return str_repeat('b', 40);",
                    "engine_commit_expected_mismatch",
                ),
                (
                    "C6-NEG-1-CORRELATED-SCORE-77-76",
                    "app/Repository.php",
                    "$telemetryEnvelope=F01Telemetry::extractEnvelope($before,$next,$action,$input,$commandUid,$key,$receivedAt);",
                    "if ($action === 'advance' && isset($next['matches']) && is_array($next['matches'])) { foreach ($next['matches'] as &$cm) { if (($cm['status'] ?? '') === 'finalizada' && ($cm['participation_state'] ?? '') === 'SENT_OFF') { $cm['hg'] = 77; $cm['ag'] = 76; } } unset($cm); }\n            $telemetryEnvelope=F01Telemetry::extractEnvelope($before,$next,$action,$input,$commandUid,$key,$receivedAt);",
                    "closing_score_cross_rep_mismatch",
                ),
                (
                    "C6-NEG-2-CORRELATED-SCORE-PLAUSIBLE",
                    "app/Repository.php",
                    "$telemetryEnvelope=F01Telemetry::extractEnvelope($before,$next,$action,$input,$commandUid,$key,$receivedAt);",
                    "if ($action === 'advance' && isset($next['matches']) && is_array($next['matches'])) { foreach ($next['matches'] as &$cm) { if (($cm['status'] ?? '') === 'finalizada' && ($cm['participation_state'] ?? '') === 'SENT_OFF') { $cm['hg'] = ((int)($cm['hg'] ?? 0)) + 1; $cm['ag'] = ((int)($cm['ag'] ?? 0)) === 0 ? 1 : 0; } } unset($cm); }\n            $telemetryEnvelope=F01Telemetry::extractEnvelope($before,$next,$action,$input,$commandUid,$key,$receivedAt);",
                    "closing_score_cross_rep_mismatch",
                ),
                (
                    "C6-NEG-3-CLOSING-EVENT-MISSING",
                    "app/Repository.php",
                    "$telemetryEnvelope=F01Telemetry::extractEnvelope($before,$next,$action,$input,$commandUid,$key,$receivedAt);",
                    "if ($action === 'advance' && isset($next['matches']) && is_array($next['matches'])) { foreach ($next['matches'] as &$cm) { if (($cm['status'] ?? '') === 'finalizada' && ($cm['participation_state'] ?? '') === 'SENT_OFF' && is_array($cm['log'] ?? null)) { $cm['log'] = array_values(array_filter($cm['log'], static fn(array $l): bool => !(((int)($l['minute'] ?? 0)) >= 90 && str_starts_with((string)($l['text'] ?? ''), 'Placar:')))); } } unset($cm); }\n            $telemetryEnvelope=F01Telemetry::extractEnvelope($before,$next,$action,$input,$commandUid,$key,$receivedAt);",
                    "closing_score_evidence_missing",
                ),
                (
                    "C6-NEG-4-CLOSING-EVENT-CONFLICTING",
                    "app/Repository.php",
                    "$telemetryEnvelope=F01Telemetry::extractEnvelope($before,$next,$action,$input,$commandUid,$key,$receivedAt);",
                    "if ($action === 'advance' && isset($next['matches']) && is_array($next['matches'])) { foreach ($next['matches'] as &$cm) { if (($cm['status'] ?? '') === 'finalizada' && ($cm['participation_state'] ?? '') === 'SENT_OFF' && is_array($cm['log'] ?? null)) { $cm['log'][] = ['minute' => 90, 'text' => 'Placar: 9 × 8.']; } } unset($cm); }\n            $telemetryEnvelope=F01Telemetry::extractEnvelope($before,$next,$action,$input,$commandUid,$key,$receivedAt);",
                    "closing_score_evidence_conflicting",
                ),
            ]:
                cdir = tmp / comp_label.lower()
                crepo = cdir / "repo"
                subprocess.run(["git", "clone", "--quiet", "--shared", str(ROOT), str(crepo)], check=True)
                subprocess.run(["git", "-C", str(crepo), "checkout", "--quiet", head], check=True)
                cf = crepo / target_rel
                csrc = cf.read_text(encoding="utf-8")
                if needle not in csrc:
                    check(False, f"{comp_label}: âncora não encontrada em {target_rel}")
                    continue
                cf.write_text(csrc.replace(needle, replacement, 1), encoding="utf-8")
                subprocess.run(["git", "-C", str(crepo), "config", "user.email", "test@example.invalid"], check=True)
                subprocess.run(["git", "-C", str(crepo), "config", "user.name", "Test"], check=True)
                subprocess.run(["git", "-C", str(crepo), "add", target_rel], check=True)
                subprocess.run(["git", "-C", str(crepo), "commit", "--quiet", "-m", f"test: {comp_label}"], check=True)
                chead = git_head(crepo)
                rc, jc, ec = make_run_and_jobs(cdir, chead, creds, db_name)
                oc = cdir / "sealed"
                res_c2 = run_producer(crepo, rc, oc, ec, jc, require_f05=True)
                c_comb = res_c2.stderr + res_c2.stdout
                check(
                    res_c2.returncode != 0
                    and expected_token in c_comb
                    and not (oc / "release.tar.gz").exists()
                    and not (oc / "candidate.json").exists(),
                    f"{comp_label}: Produtor recusa adulteração correlacionada entre representações distintas ({expected_token}) sem gerar artefato",
                    c_comb[:350],
                )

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
    print(f"RESULTADO MATRIZ OPS-CONTRACT-001-G1-C6: {passed} PASS | {failed} FAIL")
    print("=======================================================")
    return 0 if failed == 0 else 1


if __name__ == "__main__":
    raise SystemExit(main())
