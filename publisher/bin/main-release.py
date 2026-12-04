"""Package immutable Git objects using the independently pinned tooling checkout."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import tarfile
import tempfile

from produce import permitted, produce

REPOSITORY = "rralvarez/rumo10"
F01 = "907427dabc363d055ff32ad53853d322639992fb"
V8 = "f23c2c3be2fbc322daf817fa14346ab02073a97b"
V8_BUILD = "baeec12bc0153980e4fdce31d897343ed753214d"

V3_CONTRACT = "rumo10-development-v3"
F05_CONTRACT = "rumo10-discipline-f05-v1"

# Digests canônicos (LF) pinados no produtor confiável (P1-01 / P1-02 / G1-C5)
TRUSTED_F05_SUPERVISOR_SHA256 = "0958a5bd394278e800b11c8242b93456f947319682b3e5c9514ab572718b39ea"
TRUSTED_F05_WORKER_SHA256 = "99c60b35f0e4c7f93a21f6b36602998b33a48e03a77d5e243178f334ddfb901c"
TRUSTED_F05_FIXTURES_SHA256 = "5ffa60edb82ed65fd527a9dd4d686f5a18605603fa7f8a254c0239d8849e11d7"
TRUSTED_F05_AUX_MANIFEST_SHA256 = "b68cf021911fa2e732511534c8f868fe6a93a714d2a89669c47d35f722839abd"
EXPECTED_F05_CHECKS_TOTAL = 13

MANDATORY_COMPAT_STEP = "Real native MySQL old and new writers"


def git(repo, *args):
    return subprocess.check_output(["git", "-C", str(repo), *args])


def file_sha256(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def canonical_text_sha256(path: Path) -> str:
    return hashlib.sha256(path.read_bytes().replace(b"\r\n", b"\n")).hexdigest()


def verify_compatibility_job(jobs_path: Path, head: str, run: dict) -> dict:
    """Valida formato efetivo da API GitHub Actions e exige conclusão positiva explícita (P2)."""
    raw = json.loads(jobs_path.read_text(encoding="utf-8"))
    if isinstance(raw, dict):
        jobs = raw.get("jobs")
        if "total_count" in raw and (not isinstance(raw["total_count"], int) or raw["total_count"] < len(jobs or [])):
            raise SystemExit("Invalid GitHub Actions jobs response total_count")
    else:
        jobs = raw
    if not isinstance(jobs, list):
        raise SystemExit("Invalid jobs evidence payload")

    found = [j for j in jobs if isinstance(j, dict) and j.get("name") == "compatibility"]
    if len(found) != 1:
        raise SystemExit("Mandatory compatibility job evidence missing or duplicated")
    job = found[0]
    if (
        not isinstance(job.get("id"), int)
        or job.get("id") <= 0
        or job.get("status") != "completed"
        or job.get("conclusion") != "success"
        or job.get("head_sha") != head
        or job.get("run_id") != run["id"]
        or job.get("run_attempt") != run["run_attempt"]
    ):
        raise SystemExit("Compatibility job evidence does not match SHA, run, or attempt")

    steps = job.get("steps")
    if not isinstance(steps, list) or not steps:
        raise SystemExit("Compatibility job evidence contains no executed steps")

    mandatory_step_ok = False
    for step in steps:
        if not isinstance(step, dict):
            raise SystemExit("Invalid step entry in compatibility job")
        if step.get("status") not in ("completed", None):
            raise SystemExit(f"Compatibility step not completed: {step.get('name')}")
        if step.get("conclusion") != "success":
            raise SystemExit(
                f"Compatibility step lacks positive success conclusion: {step.get('name')} ({step.get('conclusion')!r})"
            )
        if step.get("name") == MANDATORY_COMPAT_STEP:
            mandatory_step_ok = True

    if not mandatory_step_ok:
        raise SystemExit(f"Mandatory compatibility step missing or not approved: {MANDATORY_COMPAT_STEP}")

    return {
        "job_id": job["id"],
        "head_sha": job["head_sha"],
        "run_id": job["run_id"],
        "run_attempt": job["run_attempt"],
        "conclusion": job["conclusion"],
        "steps_verified": len(steps),
    }


def extract_and_verify_payload(tar_path: Path, dest: Path) -> tuple[str, dict]:
    pkg_sha = file_sha256(tar_path)
    manifest = None
    hashes = {}
    with tarfile.open(tar_path, "r:gz") as tf:
        for member in tf.getmembers():
            if member.isdir():
                continue
            if not member.isfile() or ".." in member.name.split("/") or "\\" in member.name:
                raise SystemExit(f"Unsafe archive member during F05 verification: {member.name}")
            data = tf.extractfile(member).read()
            if member.name == "release.json":
                manifest = json.loads(data.decode("utf-8"))
                continue
            target = dest / member.name
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(data)
            hashes[member.name] = hashlib.sha256(data).hexdigest()
    if not isinstance(manifest, dict) or manifest.get("files") != hashes:
        raise SystemExit("Extracted payload digest mismatch against release.json")
    return pkg_sha, manifest


def bootstrap_disposable_schema_trusted(
    trusted_repo_root: Path,
    aux_manifest_path: Path,
    php_bin: str,
    db_env: dict,
) -> None:
    """A3: Inicializa schema e seed EXCLUSIVAMENTE a partir da referência confiável verificada por SHA-256."""
    aux_manifest = json.loads(aux_manifest_path.read_text(encoding="utf-8"))
    schema_files = aux_manifest.get("schema_files")
    if not isinstance(schema_files, dict) or not schema_files:
        raise SystemExit("Trusted schema_files missing from f05-aux-manifest.json")

    for rel_path, expected_sha in schema_files.items():
        p = trusted_repo_root / rel_path
        if not p.is_file() or canonical_text_sha256(p) != expected_sha:
            raise SystemExit(f"Trusted schema/seed file integrity mismatch: {rel_path}")

    bootstrap_code = r"""
$host = getenv('DB_HOST'); $port = getenv('DB_PORT') ?: '3306'; $db = getenv('DB_DATABASE');
$user = getenv('DB_USERNAME'); $pass = getenv('DB_PASSWORD'); $sock = getenv('DB_ADMIN_SOCKET') ?: ''; $root = $argv[1];
$dsn = ($sock !== '') ? "mysql:unix_socket={$sock};dbname={$db};charset=utf8mb4" : "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";
$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$has009 = $pdo->query("SHOW TABLES LIKE 'rumo10_f01_respostas'")->fetchColumn();
if ($has009 !== false) { exit(0); }
foreach (['001.sql','002.sql','003.sql','004.sql','005-growth.sql','006-balance-and-maintenance.sql'] as $sql) {
    $pdo->exec(file_get_contents($root . '/database/' . $sql));
}
require_once $root . '/database/seed_balance.php';
seed_balance_data($pdo);
foreach (['007-recalibracao-ofensiva.sql','008-penalties-balance.sql','009-f01-canonical-telemetry.sql'] as $sql) {
    $pdo->exec(file_get_contents($root . '/database/' . $sql));
}
"""
    proc = subprocess.run(
        [php_bin, "-r", bootstrap_code, str(trusted_repo_root)],
        env=db_env,
        capture_output=True,
        text=True,
    )
    if proc.returncode != 0:
        raise SystemExit(f"Trusted disposable MySQL schema bootstrap failed: {(proc.stderr or proc.stdout)[:400]}")


def create_least_privilege_worker_db_user(php_bin: str, admin_env: dict, db_name: str) -> tuple[str, str, str]:
    """Unidade B / §5: Cria credencial MySQL efêmera com delimitação literal do schema (escaping de _ / % quando partial_revokes=OFF)."""
    worker_user = f"f05_w_{secrets.token_hex(4)}"
    worker_pass = secrets.token_hex(16)
    worker_host = admin_env.get("DB_WORKER_HOST", "%") or "%"
    code = r"""
$host = getenv('DB_HOST'); $port = getenv('DB_PORT') ?: '3306'; $sock = getenv('DB_ADMIN_SOCKET') ?: '';
$user = getenv('DB_USERNAME'); $pass = getenv('DB_PASSWORD');
$db = $argv[1]; $wUser = $argv[2]; $wPass = $argv[3]; $wHost = $argv[4];
$dsn = ($sock !== '') ? "mysql:unix_socket={$sock};charset=utf8mb4" : "mysql:host={$host};port={$port};charset=utf8mb4";
$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$prRaw = $pdo->query('SELECT @@partial_revokes')->fetchColumn();
$partialRevokes = ((int)$prRaw === 1 || strtoupper((string)$prRaw) === 'ON');
$grantDb = $partialRevokes ? $db : str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $db);
$pdo->exec("DROP USER IF EXISTS '{$wUser}'@'{$wHost}'");
$pdo->exec("CREATE USER '{$wUser}'@'{$wHost}' IDENTIFIED BY '{$wPass}'");
$pdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON `{$grantDb}`.* TO '{$wUser}'@'{$wHost}'");
$pdo->exec("FLUSH PRIVILEGES");
"""
    proc = subprocess.run([php_bin, "-r", code, db_name, worker_user, worker_pass, worker_host], env=admin_env, capture_output=True, text=True)
    if proc.returncode != 0:
        raise SystemExit(f"Failed to provision least-privilege MySQL worker user: {(proc.stderr or proc.stdout)[:400]}")
    return worker_user, worker_pass, worker_host


def drop_least_privilege_worker_db_user(php_bin: str, admin_env: dict, worker_user: str, worker_host: str) -> None:
    code = r"""
$host = getenv('DB_HOST'); $port = getenv('DB_PORT') ?: '3306'; $sock = getenv('DB_ADMIN_SOCKET') ?: '';
$user = getenv('DB_USERNAME'); $pass = getenv('DB_PASSWORD'); $wUser = $argv[1]; $wHost = $argv[2];
$dsn = ($sock !== '') ? "mysql:unix_socket={$sock};charset=utf8mb4" : "mysql:host={$host};port={$port};charset=utf8mb4";
$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("DROP USER IF EXISTS '{$wUser}'@'{$wHost}'");
"""
    subprocess.run([php_bin, "-r", code, worker_user, worker_host], env=admin_env, capture_output=True, text=True)


def verify_f05_payload(
    tar_path: Path,
    php_bin: str,
    supervisor_path: Path,
    worker_path: Path,
    fixtures_path: Path,
    aux_manifest_path: Path,
    trusted_repo_root: Path,
    aux_root: Path,
    worker_user: str,
    require_os_isolation: bool,
) -> dict:
    if not supervisor_path.is_file() or canonical_text_sha256(supervisor_path) != TRUSTED_F05_SUPERVISOR_SHA256:
        raise SystemExit("Trusted F05 supervisor missing or integrity digest mismatch")
    if not worker_path.is_file() or canonical_text_sha256(worker_path) != TRUSTED_F05_WORKER_SHA256:
        raise SystemExit("Trusted F05 worker missing or integrity digest mismatch")
    if not fixtures_path.is_file() or canonical_text_sha256(fixtures_path) != TRUSTED_F05_FIXTURES_SHA256:
        raise SystemExit("Trusted F05 fixtures missing or integrity digest mismatch")
    if not aux_manifest_path.is_file() or canonical_text_sha256(aux_manifest_path) != TRUSTED_F05_AUX_MANIFEST_SHA256:
        raise SystemExit("Trusted F05 auxiliary manifest missing or integrity digest mismatch")

    db_host = os.environ.get("DB_HOST", "")
    db_name = os.environ.get("DB_DATABASE", "")
    if db_host != "127.0.0.1" or not (
        db_name == "rumo_compatible_synthetic" or db_name.startswith("rumo10_disposable_")
    ):
        raise SystemExit(
            f"Disposable isolated MySQL database required for mandatory 12-control F05 verification (got host={db_host!r}, db={db_name!r})"
        )

    sup_env = {}
    for k in ("PATH", "Path", "SYSTEMROOT", "SystemRoot", "WINDIR", "COMSPEC", "PATHEXT", "TEMP", "TMP",
              "DB_HOST", "DB_PORT", "DB_DATABASE", "DB_USERNAME", "DB_PASSWORD", "DB_ADMIN_SOCKET", "DB_WORKER_HOST"):
        if k in os.environ:
            sup_env[k] = os.environ[k]

    admin_sock = sup_env.get("DB_ADMIN_SOCKET", "")
    if require_os_isolation:
        if not admin_sock or not Path(admin_sock).exists():
            raise SystemExit("Protected Unix admin socket (DB_ADMIN_SOCKET) required under --require-os-isolation")

    bootstrap_disposable_schema_trusted(trusted_repo_root, aux_manifest_path, php_bin, sup_env)
    w_db_user, w_db_pass, w_db_host = create_least_privilege_worker_db_user(php_bin, sup_env, db_name)
    isolation_nonce = secrets.token_hex(16)
    expected_worker_user = worker_user or "nobody"

    try:
        with tempfile.TemporaryDirectory(prefix="r10-f05-verify-") as tmp:
            payload_dir = Path(tmp) / "payload"
            payload_dir.mkdir(parents=True, exist_ok=True)
            pkg_sha_before, manifest = extract_and_verify_payload(tar_path, payload_dir)

            cmd = [
                php_bin,
                str(supervisor_path),
                "--target", str(payload_dir),
                "--worker", str(worker_path),
                "--fixtures", str(fixtures_path),
                "--aux-manifest", str(aux_manifest_path),
                "--aux-root", str(aux_root),
                "--worker-db-user", w_db_user,
                "--worker-db-pass", w_db_pass,
                "--isolation-nonce", isolation_nonce,
                "--mysql",
            ]
            if require_os_isolation:
                cmd += ["--require-os-isolation", "--worker-user", expected_worker_user]
            elif worker_user:
                cmd += ["--worker-user", worker_user]

            proc = subprocess.run(cmd, env=sup_env, capture_output=True, text=True, check=False)
            try:
                report = json.loads(proc.stdout)
            except Exception as exc:
                raise SystemExit(
                    f"F05 supervisor returned non-JSON output (exit {proc.returncode}): {proc.stderr[:400]}"
                ) from exc

            snap_bounds = report.get("snapshot_boundaries")
            init_state = report.get("initial_state_validation")
            mysql_iso = report.get("mysql_isolation")
            os_iso = report.get("os_isolation")

            b1 = snap_bounds.get("boundary_1_original_sha256") if isinstance(snap_bounds, dict) else None
            closing_cross = init_state.get("closing_score_cross_validation") if isinstance(init_state, dict) else None
            basic_ok = (
                proc.returncode == 0
                and report.get("ok") is True
                and report.get("supervisor_isolated") is True
                and report.get("mysql_verified") is True
                and report.get("isolation_nonce") == isolation_nonce
                and isinstance(snap_bounds, dict)
                and int(snap_bounds.get("total_columns_audited", 0)) == 53
                and bool(b1)
                and snap_bounds.get("boundary_2_replay_sha256") == b1
                and snap_bounds.get("boundary_3_stale_sha256") == b1
                and snap_bounds.get("boundary_4_reload_sha256") == b1
                and isinstance(init_state, dict)
                and init_state.get("ok") is True
                and int(init_state.get("decisoes_rows_validated", 0)) >= 1
                and int(init_state.get("respostas_rows_validated", 0)) >= 1
                and int(init_state.get("outbox_rows_validated", 0)) >= 1
                and isinstance(closing_cross, dict)
                and closing_cross.get("ok") is True
                and closing_cross.get("closing_candidates_count") == 1
                and report.get("contract") == F05_CONTRACT
                and report.get("supervisor_sha256") == TRUSTED_F05_SUPERVISOR_SHA256
                and report.get("worker_sha256") == TRUSTED_F05_WORKER_SHA256
                and report.get("fixtures_sha256") == TRUSTED_F05_FIXTURES_SHA256
                and report.get("aux_manifest_sha256") == TRUSTED_F05_AUX_MANIFEST_SHA256
                and int(report.get("checks_passed", 0)) == EXPECTED_F05_CHECKS_TOTAL
                and int(report.get("checks_total", 0)) == EXPECTED_F05_CHECKS_TOTAL
            )

            inv_q = mysql_iso.get("inventory_queries_verified") if isinstance(mysql_iso, dict) else None
            required_inv_keys = (
                "mysql.user", "mysql.db", "mysql.global_grants", "mysql.role_edges",
                "mysql.tables_priv", "mysql.columns_priv", "mysql.procs_priv", "partial_revokes",
            )
            inv_queries_ok = (
                isinstance(inv_q, dict)
                and all(k in inv_q and isinstance(inv_q[k], int) and inv_q[k] >= 0 for k in required_inv_keys)
            )
            mysql_iso_ok = (
                isinstance(mysql_iso, dict)
                and mysql_iso.get("isolation_nonce") == isolation_nonce
                and mysql_iso.get("inventory_complete") is True
                and inv_queries_ok
                and mysql_iso.get("dml_connection_ok") is True
                and mysql_iso.get("worker_grants_allowlist_ok") is True
                and mysql_iso.get("worker_schema_literal_ok") is True
                and mysql_iso.get("worker_db_catalog_allowlist_ok") is True
                and mysql_iso.get("worker_global_privs_absent") is True
                and mysql_iso.get("worker_dynamic_privs_absent") is True
                and mysql_iso.get("worker_roles_absent") is True
                and mysql_iso.get("worker_grant_option_absent") is True
                and mysql_iso.get("worker_extra_object_privs_absent") is True
                and mysql_iso.get("mysql_ddl_denied") is True
                and mysql_iso.get("mysql_sys_denied") is True
                and mysql_iso.get("probe_inconclusive") is False
                and isinstance(mysql_iso.get("account_inventory"), list)
            )

            os_iso_ok = True
            if require_os_isolation:
                os_iso_ok = (
                    isinstance(os_iso, dict)
                    and os_iso.get("isolation_nonce") == isolation_nonce
                    and isinstance(os_iso.get("supervisor_uid"), int)
                    and isinstance(os_iso.get("worker_uid"), int)
                    and os_iso.get("worker_uid") > 0
                    and os_iso.get("worker_uid") != os_iso.get("supervisor_uid")
                    and os_iso.get("worker_user") == expected_worker_user
                    and os_iso.get("has_tokens") is False
                    and os_iso.get("trusted_write_denied") is True
                    and os_iso.get("trusted_chmod_denied") is True
                    and os_iso.get("staging_write_denied") is True
                    and os_iso.get("staging_chmod_denied") is True
                    and os_iso.get("admin_socket_denied") is True
                    and isinstance(mysql_iso, dict)
                    and mysql_iso.get("admin_socket_used") is True
                    and mysql_iso.get("admin_socket_path") == admin_sock
                    and mysql_iso.get("admin_socket_dir_mode") == "0700"
                    and mysql_iso.get("admin_socket_worker_denied") is True
                    and mysql_iso.get("non_localhost_admin_accounts_absent") is True
                    and mysql_iso.get("tcp_admin_auth_refused") is True
                )

            if not (basic_ok and mysql_iso_ok and os_iso_ok):
                raise SystemExit(
                    f"F05 behavioral/isolation verification failed (basic={basic_ok}, mysql_iso={mysql_iso_ok}, os_iso={os_iso_ok}): "
                    f"{report.get('error') or report.get('failures')}"
                )

            pkg_sha_after = file_sha256(tar_path)
            if pkg_sha_after != pkg_sha_before:
                raise SystemExit("Payload modified after F05 behavioral verification")

            return {
                "contract": F05_CONTRACT,
                "supervisor_isolated": True,
                "isolation_nonce": isolation_nonce,
                "os_isolation": os_iso,
                "mysql_isolation": {
                    "inventory_complete": mysql_iso["inventory_complete"],
                    "partial_revokes": mysql_iso["partial_revokes"],
                    "inventory_queries_verified": mysql_iso["inventory_queries_verified"],
                    "dml_connection_ok": mysql_iso["dml_connection_ok"],
                    "worker_grants_allowlist_ok": mysql_iso["worker_grants_allowlist_ok"],
                    "worker_schema_literal_ok": mysql_iso["worker_schema_literal_ok"],
                    "worker_db_catalog_allowlist_ok": mysql_iso["worker_db_catalog_allowlist_ok"],
                    "worker_global_privs_absent": mysql_iso["worker_global_privs_absent"],
                    "worker_dynamic_privs_absent": mysql_iso["worker_dynamic_privs_absent"],
                    "worker_roles_absent": mysql_iso["worker_roles_absent"],
                    "worker_grant_option_absent": mysql_iso["worker_grant_option_absent"],
                    "mysql_ddl_denied": mysql_iso["mysql_ddl_denied"],
                    "mysql_sys_denied": mysql_iso["mysql_sys_denied"],
                    "probe_inconclusive": mysql_iso["probe_inconclusive"],
                    "admin_socket_used": mysql_iso["admin_socket_used"],
                    "admin_socket_dir_mode": mysql_iso["admin_socket_dir_mode"],
                    "admin_socket_worker_denied": mysql_iso["admin_socket_worker_denied"],
                    "non_localhost_admin_accounts_absent": mysql_iso["non_localhost_admin_accounts_absent"],
                    "tcp_admin_auth_refused": mysql_iso["tcp_admin_auth_refused"],
                },
                "initial_state_validation": {
                    "ok": init_state["ok"],
                    "decisoes_rows_validated": init_state["decisoes_rows_validated"],
                    "respostas_rows_validated": init_state["respostas_rows_validated"],
                    "outbox_rows_validated": init_state["outbox_rows_validated"],
                    "closing_score_cross_validation": closing_cross,
                },
                "mysql_least_privilege_user": True,
                "mysql_verified": True,
                "snapshot_boundaries": snap_bounds,
                "supervisor_sha256": TRUSTED_F05_SUPERVISOR_SHA256,
                "worker_sha256": TRUSTED_F05_WORKER_SHA256,
                "fixtures_sha256": TRUSTED_F05_FIXTURES_SHA256,
                "aux_manifest_sha256": TRUSTED_F05_AUX_MANIFEST_SHA256,
                "package_sha256": pkg_sha_after,
                "runtime_file_count": len(manifest.get("files", {})),
                "checks_passed": report["checks_passed"],
                "checks_total": report["checks_total"],
            }
    finally:
        drop_least_privilege_worker_db_user(php_bin, sup_env, w_db_user, w_db_host)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("repo", type=Path)
    parser.add_argument("run", type=Path)
    parser.add_argument("out", type=Path)
    parser.add_argument("--recovery", action="store_true")
    parser.add_argument("--jobs", type=Path, default=None)
    parser.add_argument("--require-f05-contract", action="store_true")
    parser.add_argument("--require-os-isolation", action="store_true")
    parser.add_argument("--worker-user", default="nobody")
    parser.add_argument("--php-bin", default=os.environ.get("PHP_BIN", "php"))
    parser.add_argument("--supervisor", type=Path, default=None)
    parser.add_argument("--worker", type=Path, default=None)
    parser.add_argument("--fixtures", type=Path, default=None)
    parser.add_argument("--aux-manifest", type=Path, default=None)
    parser.add_argument("--aux-root", type=Path, default=None)
    args = parser.parse_args()

    if args.out.exists() and any((args.out / name).exists() for name in ("release.tar.gz", "candidate.json")):
        raise SystemExit("Refusing to overwrite pre-existing output artifacts in output directory")

    run = json.loads(args.run.read_text(encoding="utf-8"))
    head = os.environ["GITHUB_SHA"]
    event = "workflow_dispatch" if args.recovery else "push"
    if (os.environ["GITHUB_REPOSITORY"], os.environ["GITHUB_REF"], os.environ["GITHUB_EVENT_NAME"]) != (REPOSITORY, "refs/heads/main", event):
        raise SystemExit("Publication event not authorized")
    expected = {
        "head_sha": head,
        "head_branch": "main",
        "event": event,
        "id": int(os.environ["GITHUB_RUN_ID"]),
        "run_number": int(os.environ["GITHUB_RUN_NUMBER"]),
        "run_attempt": int(os.environ["GITHUB_RUN_ATTEMPT"]),
    }
    if any(run.get(key) != value for key, value in expected.items()) or run["repository"]["full_name"] != REPOSITORY:
        raise SystemExit("Run does not identify this build")

    compat_proof = None
    if args.jobs is not None:
        compat_proof = verify_compatibility_job(args.jobs, head, run)
    elif args.require_f05_contract and not args.recovery:
        raise SystemExit("Mandatory compatibility job evidence (--jobs) required for F05 contract")

    source = V8_BUILD if args.recovery else head
    if not args.recovery and git(args.repo, "rev-parse", "HEAD").decode().strip() != source:
        raise SystemExit("Checkout does not match the integrated SHA")
    if args.recovery:
        reference = V8
        subprocess.run(
            ["git", "-C", str(args.repo), "diff", "--quiet", reference, source, "--", "app", "database", "public", "bin", "deploy"],
            check=True,
        )
    else:
        diff = git(args.repo, "diff", "--name-only", F01, source, "--", "app", "database", "public", "run_tests_f01.php")
        reference = source if diff else F01

    paths = git(args.repo, "ls-tree", "-rz", "--name-only", source).decode().split("\0")
    runtime = {path for path in paths if permitted(path, "rumo10")}
    inventory = json.loads(git(args.repo, "show", f"{source}:publisher/config/runtime-files.json"))
    if isinstance(inventory, dict):
        inventory = inventory["files"]
    if len(inventory) != len(set(inventory)) or set(inventory) != runtime:
        raise SystemExit("Unregistered runtime path change")

    attempt_stage = Path(tempfile.mkdtemp(prefix=f"r10-attempt-{run['id']}-{run['run_attempt']}-{secrets.token_hex(4)}-"))
    if os.name != "nt":
        os.chmod(attempt_stage, 0o700)
    stage_out = attempt_stage / "sealed"
    try:
        data_contracts = [V3_CONTRACT]
        metadata = {
            "repository": REPOSITORY,
            "workflow_id": run["workflow_id"],
            "run_id": run["id"],
            "run_number": run["run_number"],
            "run_attempt": run["run_attempt"],
            "data_contracts": data_contracts,
        }
        envelope = produce(args.repo, source, "rumo10", metadata, stage_out, functional_reference=reference)
        tar_path = stage_out / "release.tar.gz"

        if not args.recovery and args.require_f05_contract:
            trusted_root = Path(__file__).resolve().parents[1]
            trusted_repo_root = Path(__file__).resolve().parents[2]
            supervisor_path = args.supervisor or (trusted_root / "tests" / "f05-oracle-supervisor.php")
            worker_path = args.worker or (trusted_root / "tests" / "f05-oracle-worker.php")
            fixtures_path = args.fixtures or (trusted_root / "tests" / "f05-saves.json")
            aux_manifest_path = args.aux_manifest or (trusted_root / "tests" / "f05-aux-manifest.json")
            aux_root = args.aux_root or trusted_repo_root

            f05_proof = verify_f05_payload(
                tar_path,
                args.php_bin,
                supervisor_path,
                worker_path,
                fixtures_path,
                aux_manifest_path,
                trusted_repo_root,
                aux_root,
                args.worker_user if args.require_os_isolation else "",
                args.require_os_isolation,
            )
            if f05_proof["package_sha256"] != envelope["package_sha256"]:
                raise SystemExit("Sealed package digest differs from F05 verified payload")
            envelope["data_contracts"] = [V3_CONTRACT, F05_CONTRACT]
            envelope["f05_contract_proof"] = {
                **f05_proof,
                "commit": head,
                "run_id": run["id"],
                "run_attempt": run["run_attempt"],
                "compatibility_job": compat_proof,
            }

        envelope.update(commit=head, source_commit=source, release_channel="recovery-v8" if args.recovery else "main")
        if not args.recovery:
            envelope["required_migrations"] = ["009"]
        (stage_out / "candidate.json").write_text(json.dumps(envelope, indent=2) + "\n", encoding="utf-8")

        args.out.mkdir(mode=0o700, parents=True, exist_ok=True)
        shutil.move(str(tar_path), str(args.out / "release.tar.gz"))
        shutil.move(str(stage_out / "candidate.json"), str(args.out / "candidate.json"))

        print(
            json.dumps(
                {
                    "commit": head,
                    "source": source,
                    "functional_commit": reference,
                    "data_contracts": envelope["data_contracts"],
                    "sha256": file_sha256(args.out / "release.tar.gz"),
                }
            )
        )
    finally:
        shutil.rmtree(attempt_stage, ignore_errors=True)


if __name__ == "__main__":
    main()