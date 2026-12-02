<?php
declare(strict_types=1);

/**
 * Suíte contratual da biblioteca Publisher G3 real com hooks simulados (P1-03 / Unidade C).
 *
 * Classificação e escopo:
 * - Exercita a biblioteca real Rumo\Publisher\Publisher em sandbox local com hooks simulados.
 * - O Ensaio H utiliza arquivo JSON sintético em storage/saves/ (não carreira real em MySQL);
 *   as provas independentes de recuperação real em MySQL encontram-se registradas em G2-R2, G2-R3 e AUD-001.
 * - O Publisher G3 valida presença/ausência de contratos e integridade de pacote, mas NÃO detecta
 *   autonomamente um writer antigo que declare falsamente rumo10-discipline-f05-v1 (garantia do produtor confiável).
 * - Não modifica nenhuma biblioteca de publisher/lib/, política privada ou ambiente de produção.
 */

require_once dirname(__DIR__) . '/lib/Publisher.php';

use Rumo\Publisher\{Package, Publisher};
use function Rumo\Publisher\{digest, json, record};

$pass = 0;
$fail = 0;

function okG3(bool $cond, string $label, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "PASS: {$label}\n";
    } else {
        $fail++;
        echo "FAIL: {$label}" . ($detail !== '' ? " :: {$detail}" : '') . "\n";
    }
}

function makeTarGzG3(string $path, array $files): void {
    $tar = '';
    ksort($files);
    foreach ($files as $name => $data) {
        $size = strlen($data);
        $header = pack('a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155a12',
            $name, '0000640', '0000000', '0000000',
            sprintf('%011o', $size), sprintf('%011o', 0), '        ', '0',
            '', 'ustar', '00', '', '', '0000000', '0000000', '', ''
        );
        $sum = 0;
        for ($i = 0; $i < 512; $i++) {
            $sum += ord($header[$i]);
        }
        $header = substr($header, 0, 148) . sprintf('%06o', $sum) . "\0 " . substr($header, 156);
        $tar .= $header . $data . ($size % 512 ? str_repeat("\0", 512 - ($size % 512)) : '');
    }
    $tar .= str_repeat("\0", 1024);
    file_put_contents($path, gzencode($tar, 6));
}

function removeTreeG3(string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}

final class SandboxPublisherG3 extends Publisher {
    public ?string $failAtCheckpoint = null;
    protected function assertWriterDrain(): void {}
    protected function assertBackupPrerequisites(bool $skipAutomaticDbBackup = false): void {}
    protected function checkpoint(string $point): void {
        if ($this->failAtCheckpoint !== null && $this->failAtCheckpoint === $point) {
            throw new \RuntimeException("Simulated interruption at {$point}");
        }
    }
    protected function hook(string $name, array $request): array {
        if ($name === 'backup') {
            $bDir = (string)($request['backup'] ?? '');
            if ($bDir !== '' && !is_dir($bDir)) {
                mkdir($bDir, 0700, true);
            }
            $dumpFile = $bDir . '/sandbox.sql';
            file_put_contents($dumpFile, "-- sandbox backup\n");
            return [
                'ok' => true,
                'consistent' => true,
                'restore_tested' => true,
                'attempt' => $request['attempt'] ?? '',
                'files' => [$dumpFile => digest($dumpFile)],
            ];
        }
        return match ($name) {
            'preflight' => ['ok' => true, 'legacy_publishers_fenced' => true, 'source_unchanged' => true],
            'fence' => ['ok' => true, 'legacy_publishers_fenced' => true],
            'migrate' => ['ok' => true, 'versions' => ['009']],
            'maintenance' => ['ok' => true, 'http_status' => 503, 'writes_blocked' => true, 'inflight_writers' => 0],
            'smoke' => ['ok' => true, 'http_status' => 200, 'status' => 200, 'checks' => ['ok' => true]],
            default => ['ok' => true],
        };
    }
}

function buildSandboxEnv(string $root): array {
    foreach (['private', 'control', 'current/app', 'current/public', 'current/storage/saves', 'public'] as $sub) {
        mkdir($root . '/' . $sub, 0700, true);
    }
    $initFiles = [
        'app/bootstrap.php' => "<?php // boot-v0\n",
        'app/PlayerDevelopment.php' => "<?php // development-v3-isolated\n",
        'app/MatchDiscipline.php' => "<?php // pre-f05\n",
        'public/index.php' => "<?php // idx-v0\n",
        'public/.htaccess' => "RewriteEngine On\n",
    ];
    $initHashes = [];
    foreach ($initFiles as $rel => $content) {
        file_put_contents($root . '/current/' . $rel, $content);
        $initHashes[$rel] = hash('sha256', $content);
        if (str_starts_with($rel, 'public/')) {
            file_put_contents($root . '/' . $rel, $content);
        }
    }
    ksort($initHashes);
    record($root . '/current/release.json', ['project' => 'rumo10', 'commit' => str_repeat('0', 40), 'files' => $initHashes]);
    // Save e registro F01 preservados fora do runtime gerenciado (storage/)
    file_put_contents($root . '/current/storage/saves/f05-career.json', json_encode(['career_id' => 77, 'f05' => true]));

    $hookScript = $root . '/private/dummy-hook.php';
    file_put_contents($hookScript, "<?php echo json_encode(['ok'=>true]);\n");
    $hookSha = digest($hookScript);
    $tokenFile = $root . '/private/token.txt';
    file_put_contents($tokenFile, "dummy-token\n");
    $dummyEnvDir = $root . '/private/env-dir';
    mkdir($dummyEnvDir, 0700, true);
    file_put_contents($dummyEnvDir . '/.env', "DB_DATABASE=sandbox\n");

    $baseCfg = [
        'schema' => 'rumo-pull-v1',
        'php' => PHP_BINARY,
        'project' => 'rumo10',
        'repository' => 'rralvarez/rumo10',
        'branch' => 'main',
        'workflow_id' => 7,
        'required_jobs' => ['syntax', 'regression', 'compatibility', 'publisher-safety', 'rumo10-ci-gate', 'artifact'],
        'data_contracts' => ['rumo10-development-v3'],
        'baseline_data_contracts' => ['rumo10-development-v3'],
        'pinned_controls' => [
            $root . '/public/.htaccess' => digest($root . '/public/.htaccess'),
            $root . '/public/index.php' => digest($root . '/public/index.php'),
        ],
        'backup_roots' => ['env' => $dummyEnvDir],
        'token_file' => $tokenFile,
        'account_mutex' => $root . '/private/account.mutex',
        'private' => $root . '/private',
        'control' => $root . '/control',
        'current' => $root . '/current',
        'public' => $root . '/public',
        'apply_enabled' => true,
        'homologation' => ['maintenance' => true, 'recovery' => true, 'backup' => true, 'legacy_publishers_fenced' => true],
        'hooks' => [
            'fence' => ['script' => $hookScript, 'sha256' => $hookSha, 'args' => []],
            'backup' => ['script' => $hookScript, 'sha256' => $hookSha, 'args' => []],
            'migrate' => ['script' => $hookScript, 'sha256' => $hookSha, 'args' => []],
            'smoke' => ['script' => $hookScript, 'sha256' => $hookSha, 'args' => []],
            'maintenance' => ['script' => $hookScript, 'sha256' => $hookSha, 'args' => []],
        ],
    ];
    return $baseCfg;
}

function stageCandidate(string $root, array &$cfg, string $stageName, string $commit, int $runNumber, array $contracts, string $marker, bool $tamperTar = false): string {
    $stage = $root . '/private/' . $stageName;
    mkdir($stage, 0700, true);
    $pkgFiles = [
        'app/bootstrap.php' => "<?php // boot-{$marker}\n",
        'app/PlayerDevelopment.php' => "<?php // development-v3-isolated\n",
        'app/MatchDiscipline.php' => "<?php // {$marker}\n",
        'public/index.php' => "<?php // idx-v0\n",
        'public/.htaccess' => "RewriteEngine On\n",
    ];
    $hashes = [];
    foreach ($pkgFiles as $rel => $content) {
        $hashes[$rel] = hash('sha256', $content);
    }
    ksort($hashes);
    $cfg['authorized_releases'][$commit] = [
        'authorized_build_commits' => [$commit],
        'requires_migration' => [],
        'required_migrations' => [],
        'mandatory_files' => $hashes,
    ];
    $pkgFiles['release.json'] = json_encode(['project' => 'rumo10', 'files' => $hashes], JSON_THROW_ON_ERROR);
    mkdir($stage . '/payload/app', 0700, true);
    mkdir($stage . '/payload/public', 0700, true);
    foreach ($pkgFiles as $rel => $content) {
        file_put_contents($stage . '/payload/' . $rel, $content);
    }
    $tarPath = $stage . '/release.tar.gz';
    makeTarGzG3($tarPath, $pkgFiles);
    $pkgSha = digest($tarPath);
    if ($tamperTar) {
        file_put_contents($tarPath, "\x00", FILE_APPEND);
    }

    $runId = 1000 + $runNumber;
    $reqJobs = ['syntax', 'regression', 'compatibility', 'publisher-safety', 'rumo10-ci-gate', 'artifact'];
    $run = [
        'id' => $runId, 'run_attempt' => 1, 'run_number' => $runNumber, 'workflow_id' => 7,
        'head_sha' => $commit, 'head_branch' => 'main', 'event' => 'push',
        'status' => 'completed', 'conclusion' => 'success',
        'repository' => ['full_name' => 'rralvarez/rumo10'], 'merged_pr' => 29,
    ];
    $artifact = [
        'id' => 20000 + $runNumber, 'name' => 'release-rumo10-' . $commit,
        'expired' => false, 'digest' => 'sha256:' . str_repeat('b', 64),
        'workflow_run' => ['id' => $runId, 'head_sha' => $commit],
    ];
    $jobs = array_map(static fn(string $name) => [
        'name' => $name, 'status' => 'completed', 'conclusion' => 'success',
        'head_sha' => $commit, 'run_id' => $runId, '_requested_attempt' => 1,
        'steps' => [['name' => 'ok', 'conclusion' => 'success']],
    ], $reqJobs);
    $envelope = [
        'schema' => 'rumo-pull-v1', 'project' => 'rumo10', 'repository' => 'rralvarez/rumo10',
        'commit' => $commit, 'source_commit' => $commit, 'functional_commit' => $commit,
        'workflow_id' => 7, 'run_id' => $runId, 'run_attempt' => 1, 'run_number' => $runNumber,
        'package_sha256' => $pkgSha, 'data_contracts' => $contracts, 'required_migrations' => [],
    ];
    record($stage . '/ready.json', compact('run', 'artifact', 'jobs', 'envelope'));
    return $stage;
}

echo "=== ENSAIOS OBRIGATÓRIOS A–H + NEG-E + NEG-G CONTRA PUBLISHER G3 REAL EM SANDBOX ===\n";

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'r10-g3-sandbox-' . bin2hex(random_bytes(6));
try {
    $cfg = buildSandboxEnv($root);
    $cF05_1 = str_repeat('1', 40);
    $cF05_2 = str_repeat('2', 40);
    $cF05_3 = str_repeat('3', 40);
    $cOld = str_repeat('4', 40);
    $cFwd = str_repeat('5', 40);
    $cfg['authorized_releases'] = [];

    // -------------------------------------------------------------------------
    // ENSAIO B: Interrupção antes da persistência do recibo + recuperação da tentativa interrompida
    // -------------------------------------------------------------------------
    $stageB = stageCandidate($root, $cfg, 'stage-b', $cF05_1, 11, ['rumo10-development-v3', 'rumo10-discipline-f05-v1'], 'f05-v1');
    $pubB = new SandboxPublisherG3($cfg);
    $pubB->failAtCheckpoint = 'after-manifest';
    $interrupted = false;
    $errB = '';
    try {
        $pubB->apply($stageB);
    } catch (\Throwable $e) {
        $errB = $e->getMessage();
        $interrupted = str_contains($errB, 'Simulated interruption');
    }
    if (!$interrupted) {
        echo "DEBUG ENSAIO-B unexpected error: {$errB}\n";
    }
    $pubB->failAtCheckpoint = null;
    $recB = $pubB->recover();
    unset($pubB);
    $installedAfterB = is_file($root . '/private/installed.json') ? json(file_get_contents($root . '/private/installed.json')) : null;
    okG3(
        $interrupted && ($recB['state'] ?? '') === 'recovered' && $installedAfterB === null
        && str_contains((string)file_get_contents($root . '/current/app/MatchDiscipline.php'), 'pre-f05'),
        'ENSAIO-B: Interrupção antes do recibo e recover() no G3 real restauram estado anterior sem persistir contrato F05 prematuramente'
    );

    // -------------------------------------------------------------------------
    // ENSAIO A + C: Primeira instalação F05 com configuração genérica + persistência dos dois contratos
    // -------------------------------------------------------------------------
    $stageA = stageCandidate($root, $cfg, 'stage-a', $cF05_1, 12, ['rumo10-development-v3', 'rumo10-discipline-f05-v1'], 'f05-v1');
    $pubA = new SandboxPublisherG3($cfg);
    $resA = $pubA->apply($stageA);
    unset($pubA);
    $installedA = json(file_get_contents($root . '/private/installed.json'));
    okG3(
        ($resA['state'] ?? '') === 'validated'
        && ($installedA['commit'] ?? '') === $cF05_1,
        'ENSAIO-A: Primeira instalação F05 com configuração privada genérica (somente V3) sucede no G3 real'
    );
    okG3(
        ($installedA['data_contracts'] ?? []) === ['rumo10-development-v3', 'rumo10-discipline-f05-v1'],
        'ENSAIO-C: Publisher G3 persiste automaticamente os dois contratos em installed.json'
    );

    // -------------------------------------------------------------------------
    // ENSAIO D: Instalação de sucessor compatível mantendo a configuração genérica
    // -------------------------------------------------------------------------
    $stageD = stageCandidate($root, $cfg, 'stage-d', $cF05_2, 13, ['rumo10-development-v3', 'rumo10-discipline-f05-v1'], 'f05-v2');
    $pubD = new SandboxPublisherG3($cfg);
    $resD = $pubD->apply($stageD);
    unset($pubD);
    $installedD = json(file_get_contents($root . '/private/installed.json'));
    okG3(
        ($resD['state'] ?? '') === 'validated'
        && ($installedD['commit'] ?? '') === $cF05_2
        && ($installedD['data_contracts'] ?? []) === ['rumo10-development-v3', 'rumo10-discipline-f05-v1'],
        'ENSAIO-D: Sucessor compatível F05 instala normalmente mantendo a configuração privada genérica'
    );

    // -------------------------------------------------------------------------
    // ENSAIO F / NEG-G (G3 real): Omissão do contrato F05 é rejeitada pelo Publisher G3
    // -------------------------------------------------------------------------
    $stageF = stageCandidate($root, $cfg, 'stage-f', $cOld, 14, ['rumo10-development-v3'], 'pre-f05-downgrade');
    $pubF = new SandboxPublisherG3($cfg);
    $errF = '';
    try {
        $pubF->apply($stageF);
    } catch (\Throwable $e) {
        $errF = $e->getMessage();
    }
    unset($pubF);
    okG3(
        str_contains($errF, 'Missing data/writer compatibility: rumo10-discipline-f05-v1'),
        'ENSAIO-F / NEG-G (G3 real): Omissão de rumo10-discipline-f05-v1 é rejeitada pelo Publisher G3 após installed.json',
        $errF
    );

    // -------------------------------------------------------------------------
    // NEG-E (G3 real): Substituição de bytes do payload após selagem é rejeitada pelo G3 real
    // -------------------------------------------------------------------------
    $stageE_neg = stageCandidate($root, $cfg, 'stage-neg-e', $cF05_3, 15, ['rumo10-development-v3', 'rumo10-discipline-f05-v1'], 'f05-v3', true);
    $pubNegE = new SandboxPublisherG3($cfg);
    $errNegE = '';
    try {
        $pubNegE->apply($stageE_neg);
    } catch (\Throwable $e) {
        $errNegE = $e->getMessage();
    }
    unset($pubNegE);
    okG3(
        $errNegE !== '' && (str_contains($errNegE, 'digest') || str_contains($errNegE, 'Package') || str_contains($errNegE, 'sha256') || str_contains($errNegE, 'hash') || str_contains($errNegE, 'mismatch')),
        'NEG-E (G3 real): Payload alterado após selagem é rejeitado pelo Publisher G3 real',
        $errNegE
    );

    // -------------------------------------------------------------------------
    // ENSAIO E: Prova de falha da promoção desalinhada + sucesso da promoção reconciliada
    // -------------------------------------------------------------------------
    $cfgMisaligned = array_replace($cfg, [
        'data_contracts' => ['rumo10-development-v3', 'rumo10-discipline-f05-v1'],
        'baseline_data_contracts' => ['rumo10-development-v3'],
    ]);
    $stageE_mis = stageCandidate($root, $cfgMisaligned, 'stage-e-mis', $cF05_3, 16, ['rumo10-development-v3', 'rumo10-discipline-f05-v1'], 'f05-v3');
    $pubMis = new SandboxPublisherG3($cfgMisaligned);
    $errMis = '';
    try {
        $pubMis->apply($stageE_mis);
    } catch (\Throwable $e) {
        $errMis = $e->getMessage();
    }
    unset($pubMis);

    $cfgReconciled = array_replace($cfg, [
        'data_contracts' => ['rumo10-development-v3', 'rumo10-discipline-f05-v1'],
        'baseline_data_contracts' => ['rumo10-development-v3', 'rumo10-discipline-f05-v1'],
    ]);
    $stageE_ok = stageCandidate($root, $cfgReconciled, 'stage-e-ok', $cF05_3, 16, ['rumo10-development-v3', 'rumo10-discipline-f05-v1'], 'f05-v3');
    $pubRec = new SandboxPublisherG3($cfgReconciled);
    $resE = $pubRec->apply($stageE_ok);
    unset($pubRec);
    okG3(
        str_contains($errMis, 'Baseline writer incompatible')
        && ($resE['state'] ?? '') === 'validated',
        'ENSAIO-E: Promoção desalinhada é bloqueada pelo G3 (confirma P1-03) e promoção reconciliada (data_contracts + baseline_data_contracts) sucede',
        $errMis
    );

    // -------------------------------------------------------------------------
    // ENSAIO H: Recuperação forward após primeira escrita F05 preservando saves/F01
    // -------------------------------------------------------------------------
    $stageH = stageCandidate($root, $cfgReconciled, 'stage-h', $cFwd, 17, ['rumo10-development-v3', 'rumo10-discipline-f05-v1'], 'f05-forward-recovery');
    $pubH = new SandboxPublisherG3($cfgReconciled);
    $resH = $pubH->apply($stageH);
    unset($pubH);
    $saveStillIntact = is_file($root . '/current/storage/saves/f05-career.json')
        && json(file_get_contents($root . '/current/storage/saves/f05-career.json'))['f05'] === true;
    okG3(
        ($resH['state'] ?? '') === 'validated'
        && $saveStillIntact
        && str_contains((string)file_get_contents($root . '/current/app/MatchDiscipline.php'), 'f05-forward-recovery'),
        'ENSAIO-H: Recuperação forward F05 sucede na biblioteca G3 real preservando arquivo sintético em storage/saves/'
    );
} finally {
    removeTreeG3($root);
}

echo "\n=======================================================\n";
echo "RESULTADO SANDBOX PUBLISHER G3 REAL: {$pass} PASS | {$fail} FAIL\n";
echo "=======================================================\n";
exit($fail > 0 ? 1 : 0);
