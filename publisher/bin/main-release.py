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

# Digests canônicos (LF) pinados no produtor confiável (P1-01 / P1-02 / G1-C3)
TRUSTED_F05_SUPERVISOR_SHA256 = "4a36d3050704bab396a36e934c857ff0381cec12caf6b8743337862cd1d6100a"
TRUSTED_F05_WORKER_SHA256 = "a1a05d167fd1fc08e9077d408a51ee3311465a9070ec938891656654fd3371e7"
TRUSTED_F05_FIXTURES_SHA256 = "5ffa60edb82ed65fd527a9dd4d686f5a18605603fa7f8a254c0239d8849e11d7"
TRUSTED_F05_AUX_MANIFEST_SHA256 = "b68cf021911fa2e732511534c8f868fe6a93a714d2a89669c47d35f722839abd"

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


def create_least_privilege_worker_db_user(php_bin: str, admin_env: dict, db_name: str) -> tuple[str, str]:
    """A2 / Unidade B: Cria credencial MySQL efêmera de privilégio mínimo (somente DML no banco descartável)."""
    worker_user = f"f05_w_{secrets.token_hex(4)}"
    worker_pass = secrets.token_hex(16)
    code = r"""
$host = getenv('DB_HOST'); $port = getenv('DB_PORT') ?: '3306'; $sock = getenv('DB_ADMIN_SOCKET') ?: '';
$user = getenv('DB_USERNAME'); $pass = getenv('DB_PASSWORD');
$db = $argv[1]; $wUser = $argv[2]; $wPass = $argv[3];
$dsn = ($sock !== '') ? "mysql:unix_socket={$sock};charset=utf8mb4" : "mysql:host={$host};port={$port};charset=utf8mb4";
$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("DROP USER IF EXISTS '{$wUser}'@'127.0.0.1'");
$pdo->exec("CREATE USER '{$wUser}'@'127.0.0.1' IDENTIFIED BY '{$wPass}'");
$pdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON `{$db}`.* TO '{$wUser}'@'127.0.0.1'");
$pdo->exec("FLUSH PRIVILEGES");
"""
    proc = subprocess.run([php_bin, "-r", code, db_name, worker_user, worker_pass], env=admin_env, capture_output=True, text=True)
    if proc.returncode != 0:
        raise SystemExit(f"Failed to provision least-privilege MySQL worker user: {(proc.stderr or proc.stdout)[:400]}")
    return worker_user, worker_pass


def drop_least_privilege_worker_db_user(php_bin: str, admin_env: dict, worker_user: str) -> None:
    code = r"""
$host = getenv('DB_HOST'); $port = getenv('DB_PORT') ?: '3306'; $sock = getenv('DB_ADMIN_SOCKET') ?: '';
$user = getenv('DB_USERNAME'); $pass = getenv('DB_PASSWORD'); $wUser = $argv[1];
$dsn = ($sock !== '') ? "mysql:unix_socket={$sock};charset=utf8mb4" : "mysql:host={$host};port={$port};charset=utf8mb4";
$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("DROP USER IF EXISTS '{$wUser}'@'127.0.0.1'");
"""
    subprocess.run([php_bin, "-r", code, worker_user], env=admin_env, capture_output=True, text=True)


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
              "DB_HOST", "DB_PORT", "DB_DATABASE", "DB_USERNAME", "DB_PASSWORD", "DB_ADMIN_SOCKET"):
        if k in os.environ:
            sup_env[k] = os.environ[k]

    if require_os_isolation:
        admin_sock = sup_env.get("DB_ADMIN_SOCKET", "")
        if not admin_sock or not Path(admin_sock).exists():
            raise SystemExit("Protected Unix admin socket (DB_ADMIN_SOCKET) required under --require-os-isolation")

    bootstrap_disposable_schema_trusted(trusted_repo_root, aux_manifest_path, php_bin, sup_env)
    w_db_user, w_db_pass = create_least_privilege_worker_db_user(php_bin, sup_env, db_name)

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
                "--mysql",
            ]
            if require_os_isolation:
                cmd += ["--require-os-isolation", "--worker-user", worker_user or "nobody"]
            elif worker_user:
                cmd += ["--worker-user", worker_user]

            proc = subprocess.run(cmd, env=sup_env, capture_output=True, text=True, check=False)
            try:
                report = json.loads(proc.stdout)
            except Exception as exc:
                raise SystemExit(
                    f"F05 supervisor returned non-JSON output (exit {proc.returncode}): {proc.stderr[:400]}"
                ) from exc

            snap_bounds = report.get("snapshot_boundaries") or {}
            b1 = snap_bounds.get("boundary_1_original_sha256")
            if (
                proc.returncode != 0
                or report.get("ok") is not True
                or report.get("supervisor_isolated") is not True
                or report.get("mysql_verified") is not True
                or (require_os_isolation and not isinstance(report.get("os_isolation"), dict))
                or (require_os_isolation and snap_bounds.get("admin_socket_used") is not True)
                or int(snap_bounds.get("total_columns_audited", 0)) != 53
                or not b1
                or snap_bounds.get("boundary_2_replay_sha256") != b1
                or snap_bounds.get("boundary_3_stale_sha256") != b1
                or snap_bounds.get("boundary_4_reload_sha256") != b1
                or report.get("contract") != F05_CONTRACT
                or report.get("supervisor_sha256") != TRUSTED_F05_SUPERVISOR_SHA256
                or report.get("worker_sha256") != TRUSTED_F05_WORKER_SHA256
                or report.get("fixtures_sha256") != TRUSTED_F05_FIXTURES_SHA256
                or report.get("aux_manifest_sha256") != TRUSTED_F05_AUX_MANIFEST_SHA256
                or int(report.get("checks_passed", 0)) != 12
                or int(report.get("checks_total", 0)) != 12
            ):
                raise SystemExit(
                    f"F05 behavioral verification failed: {report.get('error') or report.get('failures')}"
                )

            pkg_sha_after = file_sha256(tar_path)
            if pkg_sha_after != pkg_sha_before:
                raise SystemExit("Payload modified after F05 behavioral verification")

            return {
                "contract": F05_CONTRACT,
                "supervisor_isolated": True,
                "os_isolation": report.get("os_isolation"),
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
        drop_least_privilege_worker_db_user(php_bin, sup_env, w_db_user)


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