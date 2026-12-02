"""Package immutable Git objects using the independently pinned tooling checkout."""

import argparse
import hashlib
import json
import os
from pathlib import Path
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
TRUSTED_F05_ORACLE_SHA256 = "4021fee53bd1df91a27085f8dcba2aae1e8956f7cde7661190235b4856a049f2"
TRUSTED_F05_FIXTURES_SHA256 = "5ffa60edb82ed65fd527a9dd4d686f5a18605603fa7f8a254c0239d8849e11d7"


def git(repo, *args):
    return subprocess.check_output(["git", "-C", str(repo), *args])


def file_sha256(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def canonical_text_sha256(path: Path) -> str:
    return hashlib.sha256(path.read_bytes().replace(b"\r\n", b"\n")).hexdigest()


def verify_compatibility_job(jobs_path: Path, head: str, run: dict) -> dict:
    raw = json.loads(jobs_path.read_text(encoding="utf-8"))
    jobs = raw.get("jobs", raw) if isinstance(raw, dict) else raw
    if not isinstance(jobs, list):
        raise SystemExit("Invalid jobs evidence payload")
    found = [j for j in jobs if isinstance(j, dict) and j.get("name") == "compatibility"]
    if len(found) != 1:
        raise SystemExit("Mandatory compatibility job evidence missing or duplicated")
    job = found[0]
    if (
        job.get("status") != "completed"
        or job.get("conclusion") != "success"
        or job.get("head_sha") != head
        or job.get("run_id") != run["id"]
        or job.get("run_attempt") != run["run_attempt"]
    ):
        raise SystemExit("Compatibility job evidence does not match SHA, run, or attempt")
    steps = job.get("steps") or []
    if not steps:
        raise SystemExit("Compatibility job evidence contains no executed steps")
    for step in steps:
        if step.get("conclusion") in ("failure", "cancelled", "timed_out", "skipped"):
            raise SystemExit("Compatibility job contains unsuccessful or skipped step")
    return {
        "job_id": job.get("id"),
        "head_sha": job.get("head_sha"),
        "run_id": job.get("run_id"),
        "run_attempt": job.get("run_attempt"),
        "conclusion": job.get("conclusion"),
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


def verify_f05_payload(
    tar_path: Path,
    php_bin: str,
    oracle_path: Path,
    fixtures_path: Path,
) -> dict:
    if not oracle_path.is_file() or canonical_text_sha256(oracle_path) != TRUSTED_F05_ORACLE_SHA256:
        raise SystemExit("Trusted F05 oracle missing or integrity digest mismatch")
    if not fixtures_path.is_file() or canonical_text_sha256(fixtures_path) != TRUSTED_F05_FIXTURES_SHA256:
        raise SystemExit("Trusted F05 fixtures missing or integrity digest mismatch")

    with tempfile.TemporaryDirectory(prefix="r10-f05-verify-") as tmp:
        payload_dir = Path(tmp) / "payload"
        payload_dir.mkdir(parents=True, exist_ok=True)
        pkg_sha_before, manifest = extract_and_verify_payload(tar_path, payload_dir)

        proc = subprocess.run(
            [php_bin, str(oracle_path), "--target", str(payload_dir), "--fixtures", str(fixtures_path)],
            capture_output=True,
            text=True,
            check=False,
        )
        try:
            report = json.loads(proc.stdout)
        except Exception as exc:
            raise SystemExit(f"F05 oracle returned non-JSON output (exit {proc.returncode}): {proc.stderr[:400]}") from exc

        if (
            proc.returncode != 0
            or report.get("ok") is not True
            or report.get("contract") != F05_CONTRACT
            or report.get("oracle_sha256") != TRUSTED_F05_ORACLE_SHA256
            or report.get("fixtures_sha256") != TRUSTED_F05_FIXTURES_SHA256
            or int(report.get("checks_passed", 0)) < 9
            or report.get("checks_passed") != report.get("checks_total")
        ):
            raise SystemExit(
                f"F05 behavioral verification failed: {report.get('error') or report.get('failures')}"
            )

        pkg_sha_after = file_sha256(tar_path)
        if pkg_sha_after != pkg_sha_before:
            raise SystemExit("Payload modified after F05 behavioral verification")

        return {
            "contract": F05_CONTRACT,
            "oracle_sha256": TRUSTED_F05_ORACLE_SHA256,
            "fixtures_sha256": TRUSTED_F05_FIXTURES_SHA256,
            "package_sha256": pkg_sha_after,
            "runtime_file_count": len(manifest.get("files", {})),
            "checks_passed": report["checks_passed"],
            "checks_total": report["checks_total"],
        }


def cleanup_artifacts(out_dir: Path) -> None:
    for name in ("release.tar.gz", "candidate.json"):
        p = out_dir / name
        if p.exists():
            p.unlink()


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("repo", type=Path)
    parser.add_argument("run", type=Path)
    parser.add_argument("out", type=Path)
    parser.add_argument("--recovery", action="store_true")
    parser.add_argument("--jobs", type=Path, default=None)
    parser.add_argument("--require-f05-contract", action="store_true")
    parser.add_argument("--php-bin", default=os.environ.get("PHP_BIN", "php"))
    parser.add_argument("--oracle", type=Path, default=None)
    parser.add_argument("--fixtures", type=Path, default=None)
    args = parser.parse_args()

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

    data_contracts = [V3_CONTRACT]
    metadata = {
        "repository": REPOSITORY,
        "workflow_id": run["workflow_id"],
        "run_id": run["id"],
        "run_number": run["run_number"],
        "run_attempt": run["run_attempt"],
        "data_contracts": data_contracts,
    }
    envelope = produce(args.repo, source, "rumo10", metadata, args.out, functional_reference=reference)
    tar_path = args.out / "release.tar.gz"

    f05_proof = None
    if not args.recovery and args.require_f05_contract:
        trusted_root = Path(__file__).resolve().parents[1]
        oracle_path = args.oracle or (trusted_root / "tests" / "f05-writer-oracle.php")
        fixtures_path = args.fixtures or (trusted_root / "tests" / "f05-saves.json")
        try:
            f05_proof = verify_f05_payload(tar_path, args.php_bin, oracle_path, fixtures_path)
        except BaseException:
            cleanup_artifacts(args.out)
            raise
        if f05_proof["package_sha256"] != envelope["package_sha256"]:
            cleanup_artifacts(args.out)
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
    (args.out / "candidate.json").write_text(json.dumps(envelope, indent=2) + "\n", encoding="utf-8")
    print(
        json.dumps(
            {
                "commit": head,
                "source": source,
                "functional_commit": reference,
                "data_contracts": envelope["data_contracts"],
                "sha256": file_sha256(tar_path),
            }
        )
    )


if __name__ == "__main__":
    main()
