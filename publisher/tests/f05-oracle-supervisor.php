<?php
declare(strict_types=1);

/**
 * Supervisor Confiável do Contrato F05 (rumo10-discipline-f05-v1) — P1-01 e P1-02.
 *
 * Garantias de separação:
 * - NUNCA carrega app/bootstrap.php nem qualquer arquivo do runtime candidato neste processo.
 * - Executa o runtime candidato exclusivamente via subprocesso isolado (f05-oracle-worker.php)
 *   com ambiente sanitizado, entradas somente leitura e timeout rígido.
 * - Realiza todas as 12 asserções (F05-01..F05-12) independentemente, incluindo auditoria
 *   direta de conteúdo no MySQL descartável via conexão PDO independente do supervisor.
 */

$opts = getopt('', ['target:', 'fixtures:', 'worker:', 'aux-manifest:', 'aux-root:', 'mysql', 'timeout:']);
$target = isset($opts['target']) ? realpath((string)$opts['target']) : false;
$fixturesPath = isset($opts['fixtures']) ? realpath((string)$opts['fixtures']) : realpath(__DIR__ . '/f05-saves.json');
$workerPath = isset($opts['worker']) ? realpath((string)$opts['worker']) : realpath(__DIR__ . '/f05-oracle-worker.php');
$auxManifestPath = isset($opts['aux-manifest']) ? realpath((string)$opts['aux-manifest']) : realpath(__DIR__ . '/f05-aux-manifest.json');
$auxRoot = isset($opts['aux-root']) ? realpath((string)$opts['aux-root']) : false;
$runMysql = array_key_exists('mysql', $opts);
$timeoutSec = isset($opts['timeout']) ? max(5, (int)$opts['timeout']) : 60;

function canonicalSha(string $path): string {
    return hash('sha256', str_replace("\r\n", "\n", (string)file_get_contents($path)));
}

function supFail(string $reason, array $extra = []): never {
    echo json_encode(array_merge([
        'ok' => false,
        'contract' => 'rumo10-discipline-f05-v1',
        'supervisor_isolated' => true,
        'error' => $reason,
    ], $extra), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
    exit(2);
}

function copyDirRecursive(string $src, string $dst): void {
    if (!is_dir($dst) && !mkdir($dst, 0700, true)) {
        throw new RuntimeException("Falha ao criar diretório de staging: {$dst}");
    }
    $allowedRoots = ['app', 'bin', 'database', 'deploy', 'public'];
    foreach ($allowedRoots as $rootSub) {
        $subSrc = $src . DIRECTORY_SEPARATOR . $rootSub;
        if (!is_dir($subSrc)) {
            continue;
        }
        $subDst = $dst . DIRECTORY_SEPARATOR . $rootSub;
        if (!is_dir($subDst) && !mkdir($subDst, 0700, true)) {
            throw new RuntimeException("Falha ao criar subdiretório: {$subDst}");
        }
        $dirIt = new RecursiveDirectoryIterator($subSrc, FilesystemIterator::SKIP_DOTS);
        $filterIt = new RecursiveCallbackFilterIterator($dirIt, static function (SplFileInfo $current) use ($rootSub): bool {
            if ($rootSub === 'database' && $current->isDir() && in_array($current->getFilename(), ['rosters', 'production'], true)) {
                return false;
            }
            if ($rootSub === 'public' && $current->isDir() && $current->getFilename() === 'clubs') {
                return false;
            }
            return true;
        });
        $it = new RecursiveIteratorIterator($filterIt, RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $item) {
            $rel = substr($item->getPathname(), strlen($subSrc) + 1);
            $destPath = $subDst . DIRECTORY_SEPARATOR . $rel;
            if ($item->isDir()) {
                if (!is_dir($destPath) && !mkdir($destPath, 0700, true)) {
                    throw new RuntimeException("Falha ao criar subdiretório: {$destPath}");
                }
            } else {
                if (!copy($item->getPathname(), $destPath)) {
                    throw new RuntimeException("Falha ao copiar arquivo para staging: {$rootSub}/{$rel}");
                }
            }
        }
    }
}

function setTreeReadOnly(string $dir): void {
    if (PHP_OS_FAMILY === 'Windows') {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        @chmod($item->getPathname(), $item->isDir() ? 0555 : 0444);
    }
    @chmod($dir, 0555);
}

function removeTreeRecursive(string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    if (PHP_OS_FAMILY !== 'Windows') {
        @chmod($dir, 0700);
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($item->getPathname(), $item->isDir() ? 0700 : 0600);
        }
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}

function runWorkerIsolated(array $cmd, array $env, int $timeoutSec): array {
    $stdoutFile = tmpfile();
    $stderrFile = tmpfile();
    if (!$stdoutFile || !$stderrFile) {
        throw new RuntimeException('Streams temporários indisponíveis para worker');
    }
    try {
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => $stdoutFile, 2 => $stderrFile], $pipes, null, $env);
        if (!is_resource($proc)) {
            throw new RuntimeException('Falha ao iniciar processo worker isolado');
        }
        fclose($pipes[0]);
        $deadline = microtime(true) + $timeoutSec;
        $exitCode = -1;
        while (true) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $exitCode = (int)$status['exitcode'];
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc);
                proc_close($proc);
                throw new RuntimeException("Timeout ({$timeoutSec}s) excedido no worker isolado");
            }
            usleep(20000);
        }
        $closed = proc_close($proc);
        if ($exitCode < 0) {
            $exitCode = $closed;
        }
        rewind($stdoutFile);
        rewind($stderrFile);
        $stdout = (string)stream_get_contents($stdoutFile, 4 * 1024 * 1024);
        $stderr = (string)stream_get_contents($stderrFile, 256 * 1024);
        return [$exitCode, $stdout, $stderr];
    } finally {
        fclose($stdoutFile);
        fclose($stderrFile);
    }
}

if (!$target || !is_file($target . '/app/bootstrap.php')) {
    supFail('Target runtime inválido ou app/bootstrap.php ausente');
}
if (!$fixturesPath || !is_file($fixturesPath)) {
    supFail('Fixtures F05 ausentes');
}
if (!$workerPath || !is_file($workerPath)) {
    supFail('Worker isolado F05 ausente');
}

$supervisorSha = canonicalSha(__FILE__);
$workerSha = canonicalSha($workerPath);
$fixturesSha = canonicalSha($fixturesPath);
$auxManifestSha = ($auxManifestPath && is_file($auxManifestPath)) ? canonicalSha($auxManifestPath) : null;

$checks = [];
$failures = [];
function supCheck(bool $cond, string $id, string $label): void {
    global $checks, $failures;
    $checks[] = ['id' => $id, 'ok' => $cond, 'label' => $label];
    if (!$cond) {
        $failures[] = $id . ': ' . $label;
    }
}

$stagingDir = null;
$supPdo = null;
$accountId = 0;

try {
    // Monta staging somente leitura isolado para o worker (e injeta dados auxiliares verificados se necessário)
    $stagingDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'r10-f05-worker-ro-' . bin2hex(random_bytes(8));
    $workerTarget = $stagingDir . DIRECTORY_SEPARATOR . 'runtime';
    $workerFixtures = $stagingDir . DIRECTORY_SEPARATOR . 'f05-saves.json';
    copyDirRecursive($target, $workerTarget);
    if (!copy($fixturesPath, $workerFixtures)) {
        throw new RuntimeException('Falha ao copiar fixtures para staging isolado');
    }

    // Se o staging não contém player-catalog.json ou rosters necessários, injeta exclusivamente no staging a partir de --aux-root verificado criptograficamente
    if ($runMysql) {
        if (!$auxManifestPath || !is_file($auxManifestPath)) {
            throw new RuntimeException('Manifesto auxiliar (f05-aux-manifest.json) ausente para execução MySQL');
        }
        $auxManifest = json_decode((string)file_get_contents($auxManifestPath), true, 512, JSON_THROW_ON_ERROR);
        $auxFiles = $auxManifest['files'] ?? null;
        if (!is_array($auxFiles) || $auxFiles === []) {
            throw new RuntimeException('Manifesto auxiliar inválido');
        }
        $resolvedAuxRoot = $auxRoot ?: dirname(__DIR__, 2);
        foreach ($auxFiles as $relPath => $expectedSha) {
            if (!is_string($relPath) || str_contains($relPath, '..') || str_starts_with($relPath, '/')) {
                throw new RuntimeException("Caminho auxiliar inseguro: {$relPath}");
            }
            $dstAux = $workerTarget . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
            if (is_file($dstAux) && hash_file('sha256', $dstAux) === $expectedSha) {
                continue;
            }
            $srcAux = $resolvedAuxRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
            if (!is_file($srcAux)) {
                throw new RuntimeException("Arquivo auxiliar obrigatório ausente em aux-root: {$relPath}");
            }
            $actualSha = hash_file('sha256', $srcAux);
            if ($actualSha !== $expectedSha) {
                throw new RuntimeException("Divergência criptográfica em arquivo auxiliar {$relPath}: esperado {$expectedSha}, obtido {$actualSha}");
            }
            $dstParent = dirname($dstAux);
            if (!is_dir($dstParent) && !mkdir($dstParent, 0700, true)) {
                throw new RuntimeException("Falha ao criar diretório auxiliar no staging: {$dstParent}");
            }
            if (!copy($srcAux, $dstAux)) {
                throw new RuntimeException("Falha ao copiar arquivo auxiliar para staging: {$relPath}");
            }
        }
    }

    setTreeReadOnly($workerTarget);
    if (PHP_OS_FAMILY !== 'Windows') {
        @chmod($workerFixtures, 0444);
    }

    // Ambiente sanitizado: zero tokens GitHub/CI, zero credenciais produtivas, zero caminhos do produtor
    $sanitizedEnv = [];
    foreach (['PATH', 'Path', 'SYSTEMROOT', 'SystemRoot', 'WINDIR', 'COMSPEC', 'PATHEXT', 'TEMP', 'TMP'] as $sysVar) {
        $val = getenv($sysVar);
        if ($val !== false && $val !== '') {
            $sanitizedEnv[$sysVar] = $val;
        }
    }

    $cmd = [PHP_BINARY, $workerPath, '--target', $workerTarget, '--fixtures', $workerFixtures];

    if ($runMysql) {
        $dbHost = (string)(getenv('DB_HOST') ?: '');
        $dbPort = (string)(getenv('DB_PORT') ?: '3306');
        $dbName = (string)(getenv('DB_DATABASE') ?: '');
        $dbUser = (string)(getenv('DB_USERNAME') ?: '');
        $dbPass = (string)(getenv('DB_PASSWORD') ?: '');

        if ($dbHost !== '127.0.0.1' || !preg_match('/^(rumo_compatible_synthetic|rumo10_disposable_[a-z0-9_]+)$/', $dbName)) {
            supFail("Banco MySQL não isolado recusado pelo supervisor: host={$dbHost} db={$dbName}");
        }
        $supPdo = new PDO(
            "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4",
            $dbUser,
            $dbPass,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
        $supPdo->exec("SET time_zone = '+00:00'");

        // Supervisor cria conta descartável isolada para o worker
        $email = 'f05-sup-' . bin2hex(random_bytes(5)) . '@example.invalid';
        $supPdo->prepare('INSERT INTO rumo10_contas(email,senha_hash) VALUES(?,?)')
            ->execute([$email, password_hash('isolated-only', PASSWORD_DEFAULT)]);
        $accountId = (int)$supPdo->lastInsertId();

        $sanitizedEnv['DB_HOST'] = $dbHost;
        $sanitizedEnv['DB_PORT'] = $dbPort;
        $sanitizedEnv['DB_DATABASE'] = $dbName;
        $sanitizedEnv['DB_USERNAME'] = $dbUser;
        $sanitizedEnv['DB_PASSWORD'] = $dbPass;

        $cmd[] = '--mysql';
        $cmd[] = '--account-id';
        $cmd[] = (string)$accountId;
    }

    [$wCode, $wStdout, $wStderr] = runWorkerIsolated($cmd, $sanitizedEnv, $timeoutSec);
    $wData = json_decode($wStdout, true);
    if ($wCode !== 0 || !is_array($wData) || ($wData['worker_ok'] ?? false) !== true || !is_array($wData['observations'] ?? null)) {
        supFail(
            'Worker isolado falhou: ' . ($wData['error'] ?? ('exit ' . $wCode . ' stderr=' . substr(trim($wStderr), 0, 300))),
            [
                'target' => $target,
                'supervisor_sha256' => $supervisorSha,
                'worker_sha256' => $workerSha,
                'fixtures_sha256' => $fixturesSha,
                'aux_manifest_sha256' => $auxManifestSha,
            ]
        );
    }

    $obs = $wData['observations'];

    // -------------------------------------------------------------------------
    // ASSERÇÕES INDEPENDENTES NO PROCESSO DO SUPERVISOR (F05-01..F05-12)
    // -------------------------------------------------------------------------
    $mObs = $obs['multiplicity'] ?? [];
    supCheck(
        ($mObs['events_count'] ?? -1) === 2,
        'F05-01',
        'Leitura de save F05 preserva ledger estruturado sem perda nem fabricação'
    );
    supCheck(
        ($mObs['home_red'] ?? -1) === 2 && ($mObs['away_red'] ?? -1) === 1,
        'F05-02',
        'Expulsões coletivas (companheiro + protagonista + adversário) contabilizadas corretamente'
    );
    supCheck(
        ($mObs['home_on_field_red_minutes'] ?? null) === [35, 35]
        && ($mObs['reds_api']['home'] ?? null) === [35, 35]
        && ($mObs['reds_api']['away'] ?? null) === [35],
        'F05-03',
        'Multiplicidade de expulsões distintas no mesmo minuto preservada ([35,35] vs [35])'
    );
    supCheck(
        ($mObs['snap_before'] ?? null) === ($mObs['snap_after'] ?? null)
        && ($mObs['snap_before']['home_red'] ?? -1) === 2,
        'F05-06',
        'Preservação idempotente de contadores coletivos em recálculos repetidos'
    );

    $bObs = $obs['balance'] ?? [];
    $expHome = (1.5 * 40 / 90.0) * 0.75;
    $expAway = (1.5 * 40 / 90.0) * 1.20;
    supCheck(
        isset($bObs['mean_home'], $bObs['mean_away'], $bObs['retro_mean'])
        && abs((float)$bObs['mean_home'] - $expHome) < 1e-6
        && abs((float)$bObs['mean_away'] - $expAway) < 1e-6
        && abs((float)$bObs['retro_mean'] - 0.0) < 1e-9,
        'F05-11',
        'Inferioridade numérica (0.75/1.20) com multiplicidade e orçamento ofensivo estritamente temporal sem vazamento retroativo'
    );

    $cObs = $obs['cards'] ?? [];
    supCheck(
        ($cObs['second_yellow_card'] ?? null) === 'second_yellow'
        && (int)($cObs['second_yellow_stats']['yellow_cards'] ?? 0) === 2
        && (int)($cObs['second_yellow_stats']['second_yellow'] ?? 0) === 1
        && (int)($cObs['second_yellow_stats']['red_cards'] ?? 0) === 1
        && ($cObs['second_yellow_state'] ?? '') === 'SENT_OFF'
        && ($cObs['direct_red_card'] ?? null) === 'direct_red'
        && (int)($cObs['direct_red_stats']['direct_red'] ?? 0) === 1
        && (int)($cObs['direct_red_stats']['red_cards'] ?? 0) === 1
        && ($cObs['direct_red_home_red'] ?? 0) === 1
        && ($cObs['direct_red_mins']['home'] ?? null) === [25],
        'F05-04',
        'Segundo amarelo (com reconciliação legada cards=1) e vermelho direto consistentes'
    );

    $oObs = $obs['off_field'] ?? [];
    supCheck(
        ($oObs['bench_home_red'] ?? 0) === 1
        && ($oObs['bench_mins']['home'] ?? null) === []
        && ($oObs['sub_home_red'] ?? 0) === 1
        && ($oObs['sub_mins']['home'] ?? null) === []
        && ($oObs['sub_expulsion_on_field'] ?? null) === false,
        'F05-05',
        'Expulsões fora de campo (banco e pós-substituição) contabilizam home_red=1 sem inferioridade numérica'
    );

    $fObs = $obs['official_end'] ?? [];
    supCheck(
        ($fObs['collective_cards_finalized'] ?? false) === true
        && ($fObs['disciplinary_processed'] ?? false) === true
        && ($fObs['home_red'] ?? -1) === 2
        && ($fObs['away_red'] ?? -1) === 1
        && ($fObs['reds_api']['home'] ?? null) === [35, 35],
        'F05-07',
        'Encerramento oficial consolida flags, contadores coletivos e multiplicidade sem perda'
    );

    $nObs = $obs['no_fabrication'] ?? [];
    supCheck(
        ($nObs['conflict_outcome'] ?? '') === 'conflict'
        && ($nObs['conflict_flag'] ?? false) === true
        && ($nObs['conflict_events'] ?? null) === []
        && ($nObs['conflict_mins']['home'] ?? null) === []
        && ($nObs['unsp_outcome'] ?? '') === 'sent_off_unspecified'
        && ($nObs['unsp_yellow_unknown'] ?? false) === true
        && ($nObs['unsp_has_yellow_key'] ?? true) === false
        && ($nObs['unsp_events'] ?? null) === [],
        'F05-12',
        'Preserva conflitos e incertezas sem fabricar eventos históricos nem yellow_cards inexistentes'
    );

    // -------------------------------------------------------------------------
    // AUDITORIA INDEPENDENTE EM MYSQL DESCARTÁVEL (F05-08, F05-09, F05-10)
    // Conexão PDO própria do supervisor: valida conteúdo integral, não apenas contagens!
    // -------------------------------------------------------------------------
    if ($runMysql && $supPdo instanceof PDO) {
        $dbObs = $obs['mysql'] ?? [];
        $careerId = (int)($dbObs['career_id'] ?? 0);
        $idxDb = (int)($dbObs['match_index'] ?? -1);
        $ownSideDb = (string)($dbObs['own_side'] ?? '');
        $redMinDb = (int)($dbObs['red_minute'] ?? 0);
        $expectedSteps = (int)($dbObs['steps'] ?? 0);
        $initialVersion = (int)($dbObs['initial_version'] ?? -1);
        $finalVersion = (int)($dbObs['final_version'] ?? -1);
        $commandKeys = is_array($dbObs['command_keys'] ?? null) ? $dbObs['command_keys'] : [];

        // 1. Audita rumo10_carreiras + rumo10_universos diretamente no MySQL
        $qCar = $supPdo->prepare('SELECT id, conta_id, nome, posicao, clube, versao, etapa FROM rumo10_carreiras WHERE id = ?');
        $qCar->execute([$careerId]);
        $carRow = $qCar->fetch();

        $qUni = $supPdo->prepare('SELECT estado_json FROM rumo10_universos WHERE carreira_id = ?');
        $qUni->execute([$careerId]);
        $uniRaw = (string)$qUni->fetchColumn();
        $uni = $uniRaw !== '' ? json_decode($uniRaw, true) : null;
        $uniMatch = (is_array($uni) && isset($uni['matches'][$idxDb]) && is_array($uni['matches'][$idxDb]))
            ? $uni['matches'][$idxDb]
            : [];

        $uniHasTeammateEvent = false;
        foreach (($uniMatch['disciplinary_events'] ?? []) as $ev) {
            if (is_array($ev)
                && ($ev['actor'] ?? '') === 'teammate'
                && ($ev['side'] ?? '') === $ownSideDb
                && (int)($ev['minute'] ?? -1) === $redMinDb
                && ($ev['card'] ?? '') === 'direct_red'
                && !empty($ev['on_field'])
                && ($ev['occurrence_key'] ?? '') === "min:{$redMinDb}:{$ownSideDb}:r:H1"
            ) {
                $uniHasTeammateEvent = true;
                break;
            }
        }

        $uniOnFieldMins = is_array($uniMatch[$ownSideDb . '_on_field_red_minutes'] ?? null)
            ? array_values(array_map('intval', $uniMatch[$ownSideDb . '_on_field_red_minutes']))
            : [];
        $reloadedOnFieldMins = is_array($dbObs['reloaded_reds_api'][$ownSideDb] ?? null)
            ? array_values(array_map('intval', $dbObs['reloaded_reds_api'][$ownSideDb]))
            : [];
        $uniAtRedMinCount = count(array_filter($uniOnFieldMins, static fn(int $m): bool => $m === $redMinDb));
        $reloadedAtRedMinCount = count(array_filter($reloadedOnFieldMins, static fn(int $m): bool => $m === $redMinDb));

        $f08Ok = is_array($carRow)
            && (int)$carRow['conta_id'] === $accountId
            && ($carRow['nome'] ?? '') === 'Oracle F05 DB'
            && ($carRow['clube'] ?? '') === 'São Caetano-SP'
            && (int)$carRow['versao'] === $finalVersion
            && $finalVersion === ($initialVersion + $expectedSteps)
            && $expectedSteps >= 1
            && ($carRow['etapa'] ?? '') !== 'partida'
            && is_array($uni)
            && ($uniMatch['status'] ?? '') === 'finalizada'
            && !empty($uniMatch['collective_cards_finalized'])
            && !empty($uniMatch['disciplinary_processed'])
            && (int)($uniMatch[$ownSideDb . '_red'] ?? -1) >= 2
            && (int)($uniMatch[$ownSideDb . '_red'] ?? -1) === count($uniOnFieldMins)
            && $uniAtRedMinCount === 2
            && $reloadedAtRedMinCount === 2
            && $uniOnFieldMins === $reloadedOnFieldMins
            && $uniHasTeammateEvent
            && (int)($uniMatch['stats']['red_cards'] ?? 0) === 1
            && (int)($uniMatch['stats']['direct_red'] ?? 0) === 1
            && (int)($uniMatch['exited_minute'] ?? -1) === $redMinDb
            && ($uniMatch['participation_state'] ?? '') === 'SENT_OFF';

        supCheck(
            $f08Ok,
            'F05-08',
            'Auditoria independente MySQL: carreira, universo, partida finalizada, evento disciplinar e multiplicidade preservados integralmente'
        );

        // 2. Audita idempotência de replay, rejeição de versão obsoleta e imutabilidade de estado/contagens
        $actualUniSha = hash('sha256', $uniRaw);
        $f09Ok = (int)($dbObs['replayed_version'] ?? -1) === $finalVersion
            && ($dbObs['stale_rejected'] ?? false) === true
            && ($dbObs['stale_error_class'] ?? '') === 'InvalidArgumentException'
            && ($dbObs['pre_replay_sha256'] ?? '') !== ''
            && ($dbObs['pre_replay_sha256'] ?? '') === ($dbObs['post_replay_sha256'] ?? '')
            && ($dbObs['pre_replay_sha256'] ?? '') === ($dbObs['post_stale_sha256'] ?? '')
            && ($dbObs['pre_replay_sha256'] ?? '') === $actualUniSha
            && ($dbObs['pre_replay_counts'] ?? null) === ($dbObs['post_replay_counts'] ?? null)
            && ($dbObs['pre_replay_counts'] ?? null) === ($dbObs['post_stale_counts'] ?? null);

        supCheck(
            $f09Ok,
            'F05-09',
            'Idempotência de replay, rejeição de versão obsoleta e imutabilidade exata de estado e tabelas confirmadas externamente'
        );

        // 3. Audita conteúdo semântico integral de rumo10_decisoes, rumo10_f01_outbox e rumo10_f01_respostas
        $qDec = $supPdo->prepare('SELECT id, chave, comando, request_hash, versao_anterior, resultado_json FROM rumo10_decisoes WHERE carreira_id = ? ORDER BY id ASC');
        $qDec->execute([$careerId]);
        $decRows = $qDec->fetchAll();
        $decKeys = array_column($decRows, 'chave');
        $decNoDup = count($decKeys) === count(array_unique($decKeys));
        $decFirstRes = isset($decRows[0]['resultado_json']) ? json_decode((string)$decRows[0]['resultado_json'], true) : null;
        $decFirstOk = isset($decRows[0])
            && ($decRows[0]['comando'] ?? '') === 'advance'
            && ($decRows[0]['chave'] ?? '') === ($commandKeys[0] ?? null)
            && (int)$decRows[0]['versao_anterior'] === $initialVersion
            && is_array($decFirstRes);
        $decExactCount = count($decRows) === $expectedSteps;

        $qResp = $supPdo->prepare('SELECT chave, command_uid, request_hash, versao_anterior, versao_resultante, resposta_json FROM rumo10_f01_respostas WHERE carreira_id = ? ORDER BY versao_resultante ASC');
        $qResp->execute([$careerId]);
        $respRows = $qResp->fetchAll();
        $respKeys = array_column($respRows, 'chave');
        $respUids = array_column($respRows, 'command_uid');
        $respNoDup = count($respKeys) === count(array_unique($respKeys))
            && count($respUids) === count(array_unique($respUids));
        $respExactCount = count($respRows) === $expectedSteps;
        $firstRespBody = isset($respRows[0]['resposta_json']) ? json_decode((string)$respRows[0]['resposta_json'], true) : null;
        $respFirstOk = isset($respRows[0])
            && ($respRows[0]['chave'] ?? '') === ($commandKeys[0] ?? null)
            && (int)$respRows[0]['versao_anterior'] === $initialVersion
            && (int)$respRows[0]['versao_resultante'] === ($initialVersion + 1)
            && is_array($firstRespBody)
            && (int)($firstRespBody['contract_version'] ?? 0) === 1
            && (int)($firstRespBody['carreira_id'] ?? 0) === $careerId
            && ($firstRespBody['command_uid'] ?? '') === ($respRows[0]['command_uid'] ?? '')
            && (int)($firstRespBody['versao_resultante'] ?? -1) === ($initialVersion + 1)
            && is_array($firstRespBody['game_state'] ?? null);
        $lastRespRow = $respRows !== [] ? $respRows[count($respRows) - 1] : null;
        $lastRespBody = is_array($lastRespRow) ? json_decode((string)$lastRespRow['resposta_json'], true) : null;
        $lastRespState = is_array($lastRespBody['game_state'] ?? null) ? $lastRespBody['game_state'] : [];
        $lastRespMatch = (isset($lastRespState['matches'][$idxDb]) && is_array($lastRespState['matches'][$idxDb])) ? $lastRespState['matches'][$idxDb] : [];
        $lastRespMins = is_array($lastRespMatch[$ownSideDb . '_on_field_red_minutes'] ?? null)
            ? array_values(array_map('intval', $lastRespMatch[$ownSideDb . '_on_field_red_minutes']))
            : [];
        $respLastOk = is_array($lastRespRow)
            && (int)$lastRespRow['versao_resultante'] === $finalVersion
            && is_array($lastRespBody)
            && (int)($lastRespBody['contract_version'] ?? 0) === 1
            && (int)($lastRespBody['carreira_id'] ?? 0) === $careerId
            && ($lastRespBody['command_uid'] ?? '') === ($lastRespRow['command_uid'] ?? '')
            && (int)($lastRespBody['versao_resultante'] ?? -1) === $finalVersion
            && (int)($lastRespState['id'] ?? 0) === $careerId
            && (int)($lastRespState['version'] ?? -1) === $finalVersion
            && ($lastRespMatch['status'] ?? '') === 'finalizada'
            && (int)($lastRespMatch[$ownSideDb . '_red'] ?? -1) >= 2
            && $lastRespMins === $uniOnFieldMins
            && count(array_filter($lastRespMins, static fn(int $m): bool => $m === $redMinDb)) === 2;

        // Outbox F01: valida conteúdo semântico completo — REJEITA matches=[] mesmo com chaves e total_eventos preservados!
        $qOut = $supPdo->prepare('SELECT id, command_uid, chave, total_eventos, payload_json, estado FROM rumo10_f01_outbox WHERE carreira_id = ? ORDER BY id ASC');
        $qOut->execute([$careerId]);
        $outRows = $qOut->fetchAll();
        $outKeys = array_column($outRows, 'chave');
        $outUids = array_column($outRows, 'command_uid');
        $outNoDup = count($outKeys) === count(array_unique($outKeys))
            && count($outUids) === count(array_unique($outUids));
        $outSemanticOk = false;
        foreach ($outRows as $oRow) {
            $payload = json_decode((string)($oRow['payload_json'] ?? ''), true);
            if (!is_array($payload)) {
                continue;
            }
            $matches = $payload['matches'] ?? null;
            if (!is_array($matches) || count($matches) < 1) {
                // Rejeita explicitamente outbox com matches=[]!
                $outSemanticOk = false;
                break;
            }
            $firstMatch = $matches[0] ?? null;
            $apps = is_array($firstMatch['appearances'] ?? null) ? $firstMatch['appearances'] : [];
            $firstApp = $apps[0] ?? null;
            $rowValid = (int)($payload['carreira_id'] ?? 0) === $careerId
                && ($payload['command_uid'] ?? '') === ($oRow['command_uid'] ?? '')
                && ($payload['chave'] ?? '') === ($oRow['chave'] ?? '')
                && (int)($payload['total_eventos'] ?? 0) >= 1
                && (int)($oRow['total_eventos'] ?? 0) === (int)($payload['total_eventos'] ?? -1)
                && is_array($firstMatch)
                && !empty($firstMatch['match_uid'])
                && ($firstMatch['mandante'] ?? '') === ($dbObs['home'] ?? '')
                && ($firstMatch['visitante'] ?? '') === ($dbObs['away'] ?? '')
                && is_array($firstApp)
                && (int)($firstApp['carreira_id'] ?? 0) === $careerId
                && ($firstApp['estado_participacao'] ?? '') === 'SENT_OFF'
                && (int)($firstApp['minuto_saida'] ?? -1) === $redMinDb;
            if ($rowValid) {
                $outSemanticOk = true;
            } else {
                $outSemanticOk = false;
                break;
            }
        }

        $f10Detail = [
            'decNoDup' => $decNoDup,
            'decFirstOk' => $decFirstOk,
            'decExactCount' => $decExactCount,
            'decCount' => count($decRows),
            'expectedSteps' => $expectedSteps,
            'respNoDup' => $respNoDup,
            'respExactCount' => $respExactCount,
            'respFirstOk' => $respFirstOk,
            'respLastOk' => $respLastOk,
            'outCount' => count($outRows),
            'outNoDup' => $outNoDup,
            'outSemanticOk' => $outSemanticOk,
        ];
        supCheck(
            $decNoDup && $decFirstOk && $decExactCount
            && $respNoDup && $respExactCount && $respFirstOk && $respLastOk
            && count($outRows) >= 1 && $outNoDup && $outSemanticOk,
            'F05-10',
            'Validação semântica integral de rumo10_decisoes, rumo10_f01_respostas e rumo10_f01_outbox (matches[] não vazio, aparência SENT_OFF e zero duplicações) :: ' . json_encode($f10Detail)
        );
    }
} catch (Throwable $e) {
    supFail('Exceção no supervisor F05: ' . $e::class . ': ' . $e->getMessage(), [
        'target' => $target,
        'supervisor_sha256' => $supervisorSha,
        'worker_sha256' => $workerSha,
        'fixtures_sha256' => $fixturesSha,
        'aux_manifest_sha256' => $auxManifestSha,
        'checks' => $checks,
    ]);
} finally {
    if ($stagingDir !== null) {
        removeTreeRecursive($stagingDir);
    }
}

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$total = count($checks);
$ok = ($failures === [] && $passed === $total);

echo json_encode([
    'ok' => $ok,
    'contract' => 'rumo10-discipline-f05-v1',
    'supervisor_isolated' => true,
    'target' => $target,
    'mysql_verified' => $runMysql,
    'supervisor_sha256' => $supervisorSha,
    'worker_sha256' => $workerSha,
    'fixtures_sha256' => $fixturesSha,
    'aux_manifest_sha256' => $auxManifestSha,
    'checks_passed' => $passed,
    'checks_total' => $total,
    'failures' => $failures,
    'checks' => $checks,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";

exit($ok ? 0 : 2);

