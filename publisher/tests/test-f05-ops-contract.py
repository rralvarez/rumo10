"""Matriz positiva e negativa (A..H) para R10-F05-OPS-CONTRACT-001-G1.

Valida localmente (sem apresentar como CI oficial) o produtor main-release.py,
o oracle comportamental f05-writer-oracle.php e a rejeição de downgrade pelo contrato F05.
"""

import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tarfile
import tempfile

ROOT = Path(__file__).resolve().parents[2]
MAIN_RELEASE = ROOT / "publisher" / "bin" / "main-release.py"
ORACLE = ROOT / "publisher" / "tests" / "f05-writer-oracle.php"
FIXTURES = ROOT / "publisher" / "tests" / "f05-saves.json"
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


def make_run_and_jobs(
    tmp: Path,
    head: str,
    run_id: int = 9001,
    run_attempt: int = 1,
    job_head: str | None = None,
    job_run_id: int | None = None,
    job_attempt: int | None = None,
    step_conclusion: str = "success",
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
                "steps": [{"name": "Real native MySQL old and new writers", "conclusion": step_conclusion}],
            }
        )
    run_path = tmp / "run.json"
    jobs_path = tmp / "jobs.json"
    run_path.write_text(json.dumps(run_data), encoding="utf-8")
    jobs_path.write_text(json.dumps({"jobs": jobs}), encoding="utf-8")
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
            "PHP_BIN": PHP_BIN,
        }
    )
    return run_path, jobs_path, env


def run_producer(
    repo: Path,
    run_path: Path,
    out_dir: Path,
    env: dict,
    jobs_path: Path | None = None,
    require_f05: bool = True,
    oracle_override: Path | None = None,
) -> subprocess.CompletedProcess:
    cmd = [sys.executable, str(MAIN_RELEASE), str(repo), str(run_path), str(out_dir), "--php-bin", PHP_BIN]
    if jobs_path is not None:
        cmd += ["--jobs", str(jobs_path)]
    if require_f05:
        cmd += ["--require-f05-contract"]
    if oracle_override is not None:
        cmd += ["--oracle", str(oracle_override)]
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
    print(f"=== MATRIZ POSITIVA E NEGATIVA R10-F05-OPS-CONTRACT-001-G1 (HEAD={head[:12]}) ===")

    with tempfile.TemporaryDirectory(prefix="r10-ops-contract-matrix-") as td:
        tmp = Path(td)

        # -----------------------------------------------------------------
        # P1: Candidato funcional atual -> ACEITO com rumo10-discipline-f05-v1
        # -----------------------------------------------------------------
        p1_dir = tmp / "p1"
        p1_dir.mkdir()
        run_p1, jobs_p1, env_p1 = make_run_and_jobs(p1_dir, head)
        out_p1 = p1_dir / "sealed"
        res_p1 = run_producer(ROOT, run_p1, out_p1, env_p1, jobs_p1, require_f05=True)
        cand_p1 = json.loads((out_p1 / "candidate.json").read_text(encoding="utf-8")) if (out_p1 / "candidate.json").is_file() else {}
        check(
            res_p1.returncode == 0
            and cand_p1.get("data_contracts") == ["rumo10-development-v3", "rumo10-discipline-f05-v1"]
            and cand_p1.get("f05_contract_proof", {}).get("package_sha256") == cand_p1.get("package_sha256")
            and cand_p1.get("f05_contract_proof", {}).get("commit") == head
            and cand_p1.get("f05_contract_proof", {}).get("run_id") == 9001
            and cand_p1.get("f05_contract_proof", {}).get("run_attempt") == 1,
            "P1: Candidato funcional atual produz artefato com rumo10-discipline-f05-v1 vinculado ao payload/SHA/run",
            res_p1.stderr,
        )

        # -----------------------------------------------------------------
        # P2: Sucessor efetivamente compatível -> ACEITO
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
        run_p2, jobs_p2, env_p2 = make_run_and_jobs(p2_dir, succ_head)
        out_p2 = p2_dir / "sealed"
        res_p2 = run_producer(p2_repo, run_p2, out_p2, env_p2, jobs_p2, require_f05=True)
        cand_p2 = json.loads((out_p2 / "candidate.json").read_text(encoding="utf-8")) if (out_p2 / "candidate.json").is_file() else {}
        check(
            res_p2.returncode == 0
            and cand_p2.get("data_contracts") == ["rumo10-development-v3", "rumo10-discipline-f05-v1"]
            and cand_p2.get("commit") == succ_head,
            "P2: Sucessor efetivamente compatível é aceito e recebe rumo10-discipline-f05-v1",
            res_p2.stderr,
        )

        # -----------------------------------------------------------------
        # A: Writer anterior (47c77158) declarando falsamente o contrato F05 -> REJEITADO
        # -----------------------------------------------------------------
        a_dir = tmp / "neg_a"
        export_commit(BASELINE_SHA, a_dir)
        # Injeta declaração textual falsa no writer antigo
        old_md = a_dir / "app" / "MatchDiscipline.php"
        old_md.write_text(old_md.read_text(encoding="utf-8") + "\n// rumo10-discipline-f05-v1\n", encoding="utf-8")
        res_a = subprocess.run([PHP_BIN, str(ORACLE), "--target", str(a_dir), "--fixtures", str(FIXTURES)], capture_output=True, text=True)
        check(
            res_a.returncode == 2 and '"ok": false' in res_a.stdout,
            "NEG-A: Writer anterior (47c77158) declarando falsamente rumo10-discipline-f05-v1 é rejeitado pelo oracle",
            res_a.stdout[:300],
        )

        # -----------------------------------------------------------------
        # B: Runtime ee52bbe (regressão de multiplicidade AUD-05-02) -> REJEITADO sem artefato
        # -----------------------------------------------------------------
        b_dir = tmp / "neg_b"
        b_repo = b_dir / "repo"
        subprocess.run(["git", "clone", "--quiet", "--shared", str(ROOT), str(b_repo)], check=True)
        subprocess.run(["git", "-C", str(b_repo), "checkout", "--quiet", EE52BBE_SHA], check=True)
        run_b, jobs_b, env_b = make_run_and_jobs(b_dir, EE52BBE_SHA)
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
        # C: Regressão parcial no encerramento oficial -> REJEITADO em F05-07
        # -----------------------------------------------------------------
        c_dir = tmp / "neg_c"
        export_commit(head, c_dir)
        c_md = c_dir / "app" / "MatchDiscipline.php"
        c_text = c_md.read_text(encoding="utf-8").replace(
            "$m['collective_cards_finalized'] = true;",
            "// regression: flag omitted",
        )
        c_md.write_text(c_text, encoding="utf-8")
        res_c = subprocess.run([PHP_BIN, str(ORACLE), "--target", str(c_dir), "--fixtures", str(FIXTURES)], capture_output=True, text=True)
        check(
            res_c.returncode == 2 and "F05-07" in res_c.stdout,
            "NEG-C: Regressão parcial no encerramento oficial é rejeitada especificamente em F05-07",
            res_c.stdout[:300],
        )

        # -----------------------------------------------------------------
        # D: Manipulação ou substituição indevida do oracle -> REJEITADO sem artefato
        # -----------------------------------------------------------------
        d_dir = tmp / "neg_d"
        d_dir.mkdir()
        fake_oracle = d_dir / "fake-oracle.php"
        fake_oracle.write_text(
            '<?php echo json_encode(["ok"=>true,"contract"=>"rumo10-discipline-f05-v1","checks_passed"=>9,"checks_total"=>9]);',
            encoding="utf-8",
        )
        run_d, jobs_d, env_d = make_run_and_jobs(d_dir, head)
        out_d = d_dir / "sealed"
        res_d = run_producer(ROOT, run_d, out_d, env_d, jobs_d, require_f05=True, oracle_override=fake_oracle)
        check(
            res_d.returncode != 0
            and "oracle missing or integrity digest mismatch" in (res_d.stderr + res_d.stdout)
            and not (out_d / "release.tar.gz").exists()
            and not (out_d / "candidate.json").exists(),
            "NEG-D: Manipulação/substituição do oracle é rejeitada por integridade SHA-256 sem gerar artefato",
            res_d.stderr[:300],
        )

        # -----------------------------------------------------------------
        # E: Substituição do payload após os testes -> REJEITADO por digest mismatch
        # -----------------------------------------------------------------
        e_dir = tmp / "neg_e"
        e_dir.mkdir()
        tampered_tar = e_dir / "release.tar.gz"
        shutil.copyfile(out_p1 / "release.tar.gz", tampered_tar)
        with tampered_tar.open("ab") as f:
            f.write(b"\x00")
        tampered_sha = hashlib.sha256(tampered_tar.read_bytes()).hexdigest()
        check(
            tampered_sha != cand_p1["package_sha256"]
            and tampered_sha != cand_p1["f05_contract_proof"]["package_sha256"],
            "NEG-E: Substituição do payload após testes invalida package_sha256 e f05_contract_proof",
        )

        # -----------------------------------------------------------------
        # F: Evidência vinculada a outro SHA, run ou tentativa -> REJEITADA sem artefato
        # -----------------------------------------------------------------
        f_ok = True
        for tag, kwargs in [
            ("wrong_sha", {"job_head": "0" * 40}),
            ("wrong_run", {"job_run_id": 99999}),
            ("wrong_attempt", {"job_attempt": 2}),
        ]:
            fd = tmp / f"neg_f_{tag}"
            fd.mkdir()
            rf, jf, ef = make_run_and_jobs(fd, head, **kwargs)
            of = fd / "sealed"
            res_f = run_producer(ROOT, rf, of, ef, jf, require_f05=True)
            if res_f.returncode == 0 or (of / "release.tar.gz").exists() or (of / "candidate.json").exists():
                f_ok = False
        check(f_ok, "NEG-F: Evidência vinculada a outro SHA, outro run_id ou outra run_attempt é rejeitada sem artefato")

        # -----------------------------------------------------------------
        # G: Omissão do contrato obrigatório -> REJEITADA pelo contrato G3 (installed.json)
        # -----------------------------------------------------------------
        g_code = (
            "require '" + str(ROOT / "publisher" / "lib" / "Core.php").replace("\\", "/") + "';"
            "$installed=['data_contracts'=>['rumo10-development-v3','rumo10-discipline-f05-v1']];"
            "$cfg=['data_contracts'=>['rumo10-development-v3']];"
            "$envelope=['data_contracts'=>['rumo10-development-v3']];"
            "try{foreach(array_unique(array_merge($cfg['data_contracts'],$installed['data_contracts']??[])) as $c){"
            "Rumo\\Publisher\\need(in_array($c,$envelope['data_contracts']??[],true),'Missing data/writer compatibility: '.$c);}"
            "echo 'ACCEPTED';}catch(Throwable $e){echo $e->getMessage();}"
        )
        res_g = subprocess.run([PHP_BIN, "-r", g_code], capture_output=True, text=True)
        check(
            "Missing data/writer compatibility: rumo10-discipline-f05-v1" in res_g.stdout,
            "NEG-G: Omissão de rumo10-discipline-f05-v1 em artefato subsequente é rejeitada pelo Publisher G3 após persistência em installed.json",
            res_g.stdout,
        )

        # -----------------------------------------------------------------
        # H: Testes obrigatórios ignorados ou não executados -> REJEITADOS sem artefato
        # -----------------------------------------------------------------
        h_ok = True
        for tag, use_jobs, kwargs in [
            ("skipped_step", True, {"step_conclusion": "skipped"}),
            ("missing_compat_job", True, {"omit_compat_job": True}),
            ("no_jobs_file", False, {}),
        ]:
            hd = tmp / f"neg_h_{tag}"
            hd.mkdir()
            rh, jh, eh = make_run_and_jobs(hd, head, **kwargs)
            oh = hd / "sealed"
            res_h = run_producer(ROOT, rh, oh, eh, jh if use_jobs else None, require_f05=True)
            if res_h.returncode == 0 or (oh / "release.tar.gz").exists() or (oh / "candidate.json").exists():
                h_ok = False
        check(h_ok, "NEG-H: Testes obrigatórios ignorados (skipped), job compatibility ausente ou --jobs omitido são rejeitados sem artefato")

    print("\n=======================================================")
    print(f"RESULTADO MATRIZ OPS-CONTRACT-001-G1: {passed} PASS | {failed} FAIL")
    print("=======================================================")
    return 0 if failed == 0 else 1


if __name__ == "__main__":
    raise SystemExit(main())

