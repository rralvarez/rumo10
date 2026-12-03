<?php
declare(strict_types=1);

/**
 * Supervisor Confiável do Contrato F05 (rumo10-discipline-f05-v1) — P1-01 / P1-02 / G1-C2.
 *
 * Garantias:
 * - NUNCA carrega app/bootstrap.php nem qualquer arquivo do runtime candidato neste processo.
 * - Executa o runtime candidato exclusivamente via worker isolado por fases (f05-oracle-worker.php),
 *   com suporte a usuário distinto do SO (--worker-user nobody via sudo -n -u) e falha fechada (--require-os-isolation).
 * - Separa credenciais MySQL: o supervisor usa sua conexão independente; o worker recebe credenciais de privilégio mínimo.
 * - Captura snapshots completos e independentes de todas as 5 tabelas após cada fase (init, replay, stale).
 */

$opts = getopt('', [
    'target:', 'fixtures:', 'worker:', 'aux-manifest:', 'aux-root:',
    'mysql', 'timeout:', 'worker-user:', 'require-os-isolation',
    'worker-db-user:', 'worker-db-pass:',
]);
$target = isset($opts['target']) ? realpath((string)$opts['target']) : false;
$fixturesPath = isset($opts['fixtures']) ? realpath((string)$opts['fixtures']) : realpath(__DIR__ . '/f05-saves.json');
$workerPath = isset($opts['worker']) ? realpath((string)$opts['worker']) : realpath(__DIR__ . '/f05-oracle-worker.php');
$auxManifestPath = isset($opts['aux-manifest']) ? realpath((string)$opts['aux-manifest']) : realpath(__DIR__ . '/f05-aux-manifest.json');
$auxRoot = isset($opts['aux-root']) ? realpath((string)$opts['aux-root']) : false;
$runMysql = array_key_exists('mysql', $opts);
$timeoutSec = isset($opts['timeout']) ? max(5, (int)$opts['timeout']) : 60;
$workerUser = isset($opts['worker-user']) ? trim((string)$opts['worker-user']) : '';
$requireOsIsolation = array_key_exists('require-os-isolation', $opts);
$workerDbUser = isset($opts['worker-db-user']) ? (string)$opts['worker-db-user'] : '';
$workerDbPass = isset($opts['worker-db-pass']) ? (string)$opts['worker-db-pass'] : '';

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

function copyRuntimeToStaging(string $src, string $dst): void {
    if (!is_dir($dst) && !mkdir($dst, 0755, true)) {
        throw new RuntimeException("Falha ao criar diretório de staging: {$dst}");
    }
    $allowedRoots = ['app', 'bin', 'database', 'deploy', 'public'];
    foreach ($allowedRoots as $rootSub) {
        $subSrc = $src . DIRECTORY_SEPARATOR . $rootSub;
        if (!is_dir($subSrc)) {
            continue;
        }
        $subDst = $dst . DIRECTORY_SEPARATOR . $rootSub;
        if (!is_dir($subDst) && !mkdir($subDst, 0755, true)) {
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
                if (!is_dir($destPath) && !mkdir($destPath, 0755, true)) {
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

function setTreeReadOnlyForDistinctUid(string $dir): void {
    if (PHP_OS_FAMILY === 'Windows') {
        return;
    }
    // Owned by supervisor UID: 0555 dirs / 0444 files -> worker sob UID distinto (nobody) pode apenas ler, jamais escrever ou chmod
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

function verifyOsUserIsolation(string $workerUser): array {
    if (PHP_OS_FAMILY === 'Windows') {
        throw new RuntimeException('OS UID isolation (--require-os-isolation) unavailable on Windows host');
    }
    if ($workerUser === '' || !preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $workerUser)) {
        throw new RuntimeException("Invalid worker OS username: {$workerUser}");
    }
    $supUid = function_exists('posix_getuid') ? posix_getuid() : (int)trim((string)shell_exec('id -u'));
    $probe = runRawProcess(['sudo', '-n', '-u', $workerUser, '--', 'id', '-u'], ['PATH' => '/usr/bin:/bin'], 10);
    if ($probe[0] !== 0 || !ctype_digit(trim($probe[1]))) {
        throw new RuntimeException("OS UID isolation failed for user {$workerUser}: " . trim($probe[2]));
    }
    $wUid = (int)trim($probe[1]);
    if ($wUid === 0 || $wUid === $supUid) {
        throw new RuntimeException("Worker UID ({$wUid}) must be unprivileged and distinct from supervisor UID ({$supUid})");
    }
    return ['supervisor_uid' => $supUid, 'worker_uid' => $wUid, 'worker_user' => $workerUser];
}

function runRawProcess(array $cmd, array $env, int $timeoutSec): array {
    $stdoutFile = tmpfile();
    $stderrFile = tmpfile();
    if (!$stdoutFile || !$stderrFile) {
        throw new RuntimeException('Streams temporários indisponíveis');
    }
    try {
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => $stdoutFile, 2 => $stderrFile], $pipes, null, $env);
        if (!is_resource($proc)) {
            throw new RuntimeException('Falha ao iniciar subprocesso');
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
                throw new RuntimeException("Timeout ({$timeoutSec}s) excedido no subprocesso");
            }
            usleep(20000);
        }
        $closed = proc_close($proc);
        if ($exitCode < 0) {
            $exitCode = $closed;
        }
        rewind($stdoutFile);
        rewind($stderrFile);
        return [
            $exitCode,
            (string)stream_get_contents($stdoutFile, 4 * 1024 * 1024),
            (string)stream_get_contents($stderrFile, 256 * 1024),
        ];
    } finally {
        fclose($stdoutFile);
        fclose($stderrFile);
    }
}

function runWorkerPhase(array $phpCmd, array $sanitizedEnv, int $timeoutSec, string $workerUser): array {
    if ($workerUser !== '') {
        // Propaga apenas as variáveis sanitizadas explicitamente via env -i sob UID distinto
        $envPairs = [];
        foreach ($sanitizedEnv as $k => $v) {
            $envPairs[] = $k . '=' . $v;
        }
        $cmd = array_merge(['sudo', '-n', '-u', $workerUser, '--', 'env', '-i'], $envPairs, $phpCmd);
        $procEnv = ['PATH' => '/usr/bin:/bin'];
    } else {
        $cmd = $phpCmd;
        $procEnv = $sanitizedEnv;
    }
    [$code, $stdout, $stderr] = runRawProcess($cmd, $procEnv, $timeoutSec);
    $data = json_decode($stdout, true);
    if ($code !== 0 || !is_array($data) || ($data['worker_ok'] ?? false) !== true) {
        $err = is_array($data) ? (string)($data['error'] ?? '') : '';
        if ($err === '') {
            $err = 'exit ' . $code . ' stderr=' . substr(trim($stderr), 0, 300);
        }
        throw new RuntimeException("Worker isolado falhou: {$err}");
    }
    return $data;
}

/**
 * Schema canônico esperado das 5 tabelas auditadas (53 colunas no total — Unidade A / P1-01).
 * Garante cobertura integral de identidades, valores nulos, timestamps e campos operacionais.
 */
function expectedAuditedSchema(): array {
    return [
        'rumo10_carreiras' => [
            'id', 'conta_id', 'nome', 'cidade', 'uf', 'posicao', 'idade',
            'temporada', 'rodada', 'etapa', 'clube', 'tier', 'handicap', 'versao', 'feedback_json',
        ],
        'rumo10_universos' => [
            'carreira_id', 'estado_json', 'atualizado_em',
        ],
        'rumo10_decisoes' => [
            'id', 'carreira_id', 'chave', 'comando', 'request_hash', 'versao_anterior',
            'chance', 'sorteio', 'classe', 'regras', 'resultado_json', 'created_at',
        ],
        'rumo10_f01_outbox' => [
            'id', 'carreira_id', 'command_uid', 'chave', 'engine_commit', 'total_eventos',
            'payload_json', 'estado', 'tentativas', 'erro', 'received_at_utc', 'persisted_at_utc', 'projected_at_utc',
        ],
        'rumo10_f01_respostas' => [
            'carreira_id', 'chave', 'command_uid', 'request_hash', 'versao_anterior',
            'versao_resultante', 'contract_version', 'resposta_json', 'received_at_utc', 'persisted_at_utc',
        ],
    ];
}

/**
 * Captura snapshot completo e independente de TODAS as 53 colunas das 5 tabelas no MySQL descartável (P1-01 / C3).
 * Exige cobertura exata contra SHOW COLUMNS e ordenação determinística.
 */
function captureFullDbSnapshot(PDO $pdo, int $careerId): array {
    $expected = expectedAuditedSchema();
    $coverage = [];
    foreach ($expected as $tbl => $expCols) {
        $actualCols = $pdo->query("SHOW COLUMNS FROM `{$tbl}`")->fetchAll(PDO::FETCH_COLUMN);
        if ($actualCols !== $expCols) {
            throw new RuntimeException(
                "Schema coverage mismatch on {$tbl}: expected [" . implode(',', $expCols) . '], got [' . implode(',', $actualCols) . ']'
            );
        }
        $coverage[$tbl] = count($actualCols);
    }

    $colSql = static fn(string $t): string => implode(', ', array_map(static fn(string $c): string => "`{$c}`", $expected[$t]));

    $qCar = $pdo->prepare('SELECT ' . $colSql('rumo10_carreiras') . ' FROM rumo10_carreiras WHERE id = ? ORDER BY id ASC');
    $qCar->execute([$careerId]);
    $career = $qCar->fetch() ?: null;

    $qUni = $pdo->prepare('SELECT ' . $colSql('rumo10_universos') . ' FROM rumo10_universos WHERE carreira_id = ? ORDER BY carreira_id ASC');
    $qUni->execute([$careerId]);
    $universe = $qUni->fetch() ?: null;

    $qDec = $pdo->prepare('SELECT ' . $colSql('rumo10_decisoes') . ' FROM rumo10_decisoes WHERE carreira_id = ? ORDER BY id ASC');
    $qDec->execute([$careerId]);
    $decisoes = $qDec->fetchAll();

    $qOut = $pdo->prepare('SELECT ' . $colSql('rumo10_f01_outbox') . ' FROM rumo10_f01_outbox WHERE carreira_id = ? ORDER BY id ASC');
    $qOut->execute([$careerId]);
    $outbox = $qOut->fetchAll();

    $qResp = $pdo->prepare('SELECT ' . $colSql('rumo10_f01_respostas') . ' FROM rumo10_f01_respostas WHERE carreira_id = ? ORDER BY versao_resultante ASC, chave ASC');
    $qResp->execute([$careerId]);
    $respostas = $qResp->fetchAll();

    $tables = [
        'rumo10_carreiras' => $career,
        'rumo10_universos' => $universe,
        'rumo10_decisoes' => $decisoes,
        'rumo10_f01_outbox' => $outbox,
        'rumo10_f01_respostas' => $respostas,
    ];
    $tableHashes = [];
    foreach ($tables as $tName => $rows) {
        $tableHashes[$tName] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }
    return [
        'tables' => $tables,
        'table_hashes' => $tableHashes,
        'schema_coverage' => $coverage,
        'total_columns_audited' => array_sum($coverage),
        'canonical_sha256' => hash('sha256', json_encode($tableHashes, JSON_THROW_ON_ERROR)),
    ];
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
$osIsolationInfo = null;

try {
    if ($requireOsIsolation) {
        $effectiveUser = $workerUser !== '' ? $workerUser : 'nobody';
        $osIsolationInfo = verifyOsUserIsolation($effectiveUser);
        $workerUser = $effectiveUser;
    } elseif ($workerUser !== '') {
        $osIsolationInfo = verifyOsUserIsolation($workerUser);
    }

    // Monta staging somente leitura isolado para o worker (0555/0444 owned by supervisor)
    $stagingDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'r10-f05-worker-ro-' . bin2hex(random_bytes(8));
    $workerTarget = $stagingDir . DIRECTORY_SEPARATOR . 'runtime';
    $workerFixtures = $stagingDir . DIRECTORY_SEPARATOR . 'f05-saves.json';
    $workerScriptCopy = $stagingDir . DIRECTORY_SEPARATOR . 'f05-oracle-worker.php';
    copyRuntimeToStaging($target, $workerTarget);
    if (!copy($fixturesPath, $workerFixtures) || !copy($workerPath, $workerScriptCopy)) {
        throw new RuntimeException('Falha ao copiar fixtures/worker para staging isolado');
    }

    if ($runMysql) {
        if (!$auxManifestPath || !is_file($auxManifestPath)) {
            throw new RuntimeException('Manifesto auxiliar (f05-aux-manifest.json) ausente para execução MySQL');
        }
        $auxManifest = json_decode((string)file_get_contents($auxManifestPath), true, 512, JSON_THROW_ON_ERROR);
        $auxFiles = $auxManifest['aux_files'] ?? ($auxManifest['files'] ?? null);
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
            if (!is_dir($dstParent) && !mkdir($dstParent, 0755, true)) {
                throw new RuntimeException("Falha ao criar diretório auxiliar no staging: {$dstParent}");
            }
            if (!copy($srcAux, $dstAux)) {
                throw new RuntimeException("Falha ao copiar arquivo auxiliar para staging: {$relPath}");
            }
        }
    }

    setTreeReadOnlyForDistinctUid($stagingDir);

    // Ambiente estritamente sanitizado (zero tokens GitHub/CI, zero segredos produtivos)
    $sanitizedEnv = [];
    foreach (['PATH', 'Path', 'SYSTEMROOT', 'SystemRoot', 'WINDIR', 'COMSPEC', 'PATHEXT', 'TEMP', 'TMP'] as $sysVar) {
        $val = getenv($sysVar);
        if ($val !== false && $val !== '') {
            $sanitizedEnv[$sysVar] = $val;
        }
    }

    // FASE 0: Execução em memória (F05-01..07, F05-11, F05-12)
    $pureData = runWorkerPhase(
        [PHP_BINARY, $workerScriptCopy, '--target', $workerTarget, '--fixtures', $workerFixtures, '--phase', 'pure'],
        $sanitizedEnv,
        $timeoutSec,
        $workerUser
    );
    $obs = $pureData['observations'] ?? [];

    $mObs = $obs['multiplicity'] ?? [];
    supCheck(($mObs['events_count'] ?? -1) === 2, 'F05-01', 'Leitura de save F05 preserva ledger estruturado sem perda nem fabricação');
    supCheck(($mObs['home_red'] ?? -1) === 2 && ($mObs['away_red'] ?? -1) === 1, 'F05-02', 'Expulsões coletivas (companheiro + protagonista + adversário) contabilizadas corretamente');
    supCheck(
        ($mObs['home_on_field_red_minutes'] ?? null) === [35, 35]
        && ($mObs['reds_api']['home'] ?? null) === [35, 35]
        && ($mObs['reds_api']['away'] ?? null) === [35],
        'F05-03',
        'Multiplicidade de expulsões distintas no mesmo minuto preservada ([35,35] vs [35])'
    );
    supCheck(
        ($mObs['snap_before'] ?? null) === ($mObs['snap_after'] ?? null) && ($mObs['snap_before']['home_red'] ?? -1) === 2,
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
    // FASES MYSQL CONTROLADAS PELO SUPERVISOR (Unidades A e B — C3)
    // - Zero fallback administrativo: --worker-db-user obrigatório, efêmero e != admin/root
    // - Suporte a DB_ADMIN_SOCKET (socket Unix protegido 0700) obrigatório sob --require-os-isolation
    // - 4 fronteiras completas (init, replay, stale, reload) cobrindo todas as 53 colunas
    // -------------------------------------------------------------------------
    $snapshotSummary = null;
    if ($runMysql) {
        $dbHost = (string)(getenv('DB_HOST') ?: '');
        $dbPort = (string)(getenv('DB_PORT') ?: '3306');
        $dbName = (string)(getenv('DB_DATABASE') ?: '');
        $supDbUser = (string)(getenv('DB_USERNAME') ?: '');
        $supDbPass = (string)(getenv('DB_PASSWORD') ?: '');
        $adminSocket = (string)(getenv('DB_ADMIN_SOCKET') ?: '');

        if ($dbHost !== '127.0.0.1' || !preg_match('/^(rumo_compatible_synthetic|rumo10_disposable_[a-z0-9_]+)$/', $dbName)) {
            supFail("Banco MySQL não isolado recusado pelo supervisor: host={$dbHost} db={$dbName}");
        }
        // Unidade B: elimina fallback administrativo — worker DEVE receber credencial DML efêmera dedicada
        if ($workerDbUser === '' || strtolower($workerDbUser) === 'root' || $workerDbUser === $supDbUser) {
            supFail('Credencial DML efêmera distinta (--worker-db-user) obrigatória; fallback administrativo recusado');
        }
        if ($requireOsIsolation) {
            if ($adminSocket === '' || !file_exists($adminSocket)) {
                supFail('Socket Unix administrativo protegido (DB_ADMIN_SOCKET) obrigatório sob --require-os-isolation');
            }
            $sockDirPerms = fileperms(dirname($adminSocket)) & 0777;
            if ($sockDirPerms !== 0700) {
                supFail(sprintf('Diretório do socket administrativo deve ter permissão 0700 (obtido %04o)', $sockDirPerms));
            }
            $sockProbe = runRawProcess(['sudo', '-n', '-u', $workerUser, '--', 'test', '-r', $adminSocket], ['PATH' => '/usr/bin:/bin'], 10);
            if ($sockProbe[0] === 0) {
                supFail('Worker tem permissão de leitura no socket administrativo MySQL — violação de isolamento');
            }
        }

        $supDsn = ($adminSocket !== '')
            ? "mysql:unix_socket={$adminSocket};dbname={$dbName};charset=utf8mb4"
            : "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";
        $supPdo = new PDO(
            $supDsn,
            $supDbUser,
            $supDbPass,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
        $supPdo->exec("SET time_zone = '+00:00'");

        $email = 'f05-sup-' . bin2hex(random_bytes(5)) . '@example.invalid';
        $supPdo->prepare('INSERT INTO rumo10_contas(email,senha_hash) VALUES(?,?)')
            ->execute([$email, password_hash('isolated-only', PASSWORD_DEFAULT)]);
        $accountId = (int)$supPdo->lastInsertId();

        // Worker recebe EXCLUSIVAMENTE a credencial DML efêmera via TCP 127.0.0.1 (sem DB_ADMIN_SOCKET)
        $workerDbEnv = $sanitizedEnv;
        $workerDbEnv['DB_HOST'] = $dbHost;
        $workerDbEnv['DB_PORT'] = $dbPort;
        $workerDbEnv['DB_DATABASE'] = $dbName;
        $workerDbEnv['DB_USERNAME'] = $workerDbUser;
        $workerDbEnv['DB_PASSWORD'] = $workerDbPass;

        // FASE 1: criação + comandos originais até finalizar partida
        $initRes = runWorkerPhase(
            [PHP_BINARY, $workerScriptCopy, '--target', $workerTarget, '--phase', 'mysql-init', '--account-id', (string)$accountId],
            $workerDbEnv,
            $timeoutSec,
            $workerUser
        );
        $dbObs = $initRes['mysql_init'] ?? [];
        $careerId = (int)($dbObs['career_id'] ?? 0);
        $idxDb = (int)($dbObs['match_index'] ?? -1);
        $ownSideDb = (string)($dbObs['own_side'] ?? '');
        $redMinDb = (int)($dbObs['red_minute'] ?? 0);
        $expectedSteps = (int)($dbObs['steps'] ?? 0);
        $initialVersion = (int)($dbObs['initial_version'] ?? -1);
        $finalVersion = (int)($dbObs['final_version'] ?? -1);
        $commandKeys = is_array($dbObs['command_keys'] ?? null) ? $dbObs['command_keys'] : [];
        $lastKey = $commandKeys !== [] ? (string)$commandKeys[count($commandKeys) - 1] : '';

        // FRONTEIRA 1: Snapshot completo (53 colunas) após comando original
        $snapOriginal = captureFullDbSnapshot($supPdo, $careerId);

        // FASE 2: replay com mesma command_key
        $replayRes = runWorkerPhase(
            [
                PHP_BINARY, $workerScriptCopy, '--target', $workerTarget,
                '--phase', 'mysql-replay', '--account-id', (string)$accountId,
                '--command-key', $lastKey, '--version', (string)($finalVersion - 1),
            ],
            $workerDbEnv,
            $timeoutSec,
            $workerUser
        );
        $replayedVersion = (int)($replayRes['mysql_replay']['replayed_version'] ?? -1);

        // FRONTEIRA 2: Snapshot completo (53 colunas) após replay
        $snapAfterReplay = captureFullDbSnapshot($supPdo, $careerId);

        // FASE 3: tentativa com versão obsoleta e nova command_key
        $staleKey = hash('sha256', "f05-oracle-stale-{$accountId}-" . bin2hex(random_bytes(4)));
        $staleRes = runWorkerPhase(
            [
                PHP_BINARY, $workerScriptCopy, '--target', $workerTarget,
                '--phase', 'mysql-stale', '--account-id', (string)$accountId,
                '--command-key', $staleKey, '--version', (string)($finalVersion - 1),
            ],
            $workerDbEnv,
            $timeoutSec,
            $workerUser
        );
        $staleRejected = (bool)($staleRes['mysql_stale']['stale_rejected'] ?? false);
        $staleErrClass = (string)($staleRes['mysql_stale']['stale_error_class'] ?? '');

        // FRONTEIRA 3: Snapshot completo (53 colunas) após tentativa com versão obsoleta
        $snapAfterStale = captureFullDbSnapshot($supPdo, $careerId);

        // FASE 4: recarga da carreira pelo worker
        $reloadRes = runWorkerPhase(
            [
                PHP_BINARY, $workerScriptCopy, '--target', $workerTarget,
                '--phase', 'mysql-reload', '--account-id', (string)$accountId,
                '--match-index', (string)$idxDb,
            ],
            $workerDbEnv,
            $timeoutSec,
            $workerUser
        );
        $reloadedObs = $reloadRes['mysql_reload'] ?? [];

        // FRONTEIRA 4: Snapshot completo (53 colunas) após recarga
        $snapAfterReload = captureFullDbSnapshot($supPdo, $careerId);

        $snapshotSummary = [
            'schema_coverage' => $snapOriginal['schema_coverage'],
            'total_columns_audited' => $snapOriginal['total_columns_audited'],
            'boundary_1_original_sha256' => $snapOriginal['canonical_sha256'],
            'boundary_2_replay_sha256' => $snapAfterReplay['canonical_sha256'],
            'boundary_3_stale_sha256' => $snapAfterStale['canonical_sha256'],
            'boundary_4_reload_sha256' => $snapAfterReload['canonical_sha256'],
            'admin_socket_used' => ($adminSocket !== ''),
        ];

        // Validação semântica de F05-08 sobre Snapshot #1 (conteúdo integral de carreira, universo, partida e recarga)
        $carRow = $snapOriginal['tables']['rumo10_carreiras'];
        $uniRaw = (string)($snapOriginal['tables']['rumo10_universos']['estado_json'] ?? '');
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
        $reloadedOnFieldMins = is_array($reloadedObs['reloaded_reds_api'][$ownSideDb] ?? null)
            ? array_values(array_map('intval', $reloadedObs['reloaded_reds_api'][$ownSideDb]))
            : [];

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
            && count(array_filter($uniOnFieldMins, static fn(int $m): bool => $m === $redMinDb)) === 2
            && $uniOnFieldMins === $reloadedOnFieldMins
            && $uniHasTeammateEvent
            && (int)($uniMatch['stats']['red_cards'] ?? 0) === 1
            && (int)($uniMatch['stats']['direct_red'] ?? 0) === 1
            && (int)($uniMatch['exited_minute'] ?? -1) === $redMinDb
            && ($uniMatch['participation_state'] ?? '') === 'SENT_OFF';

        supCheck($f08Ok, 'F05-08', 'Auditoria independente MySQL: carreira, universo, partida finalizada, evento disciplinar e multiplicidade preservados integralmente');

        // F05-09: Imutabilidade integral das 53 colunas das 5 tabelas nas 4 fronteiras (original, replay, stale, reload)
        $replayImmutable = $snapAfterReplay['canonical_sha256'] === $snapOriginal['canonical_sha256']
            && $snapAfterReplay['table_hashes'] === $snapOriginal['table_hashes'];
        $staleImmutable = $snapAfterStale['canonical_sha256'] === $snapOriginal['canonical_sha256']
            && $snapAfterStale['table_hashes'] === $snapOriginal['table_hashes'];
        $reloadImmutable = $snapAfterReload['canonical_sha256'] === $snapOriginal['canonical_sha256']
            && $snapAfterReload['table_hashes'] === $snapOriginal['table_hashes'];
        $f09Detail = [
            'replayedVersionOk' => ($replayedVersion === $finalVersion),
            'staleRejectedOk' => ($staleRejected && $staleErrClass === 'InvalidArgumentException'),
            'replayImmutable' => $replayImmutable,
            'staleImmutable' => $staleImmutable,
            'reloadImmutable' => $reloadImmutable,
            'diffReplayTables' => array_keys(array_diff_assoc($snapAfterReplay['table_hashes'], $snapOriginal['table_hashes'])),
            'diffStaleTables' => array_keys(array_diff_assoc($snapAfterStale['table_hashes'], $snapOriginal['table_hashes'])),
            'diffReloadTables' => array_keys(array_diff_assoc($snapAfterReload['table_hashes'], $snapOriginal['table_hashes'])),
        ];
        supCheck(
            $f09Detail['replayedVersionOk'] && $f09Detail['staleRejectedOk'] && $replayImmutable && $staleImmutable && $reloadImmutable,
            'F05-09',
            'Imutabilidade integral das 53 colunas das 5 tabelas nas 4 fronteiras (original, replay, stale, reload) :: ' . json_encode($f09Detail)
        );

        // F05-10: Validação semântica integral de rumo10_decisoes, rumo10_f01_respostas e rumo10_f01_outbox (Snapshot #1)
        $decRows = $snapOriginal['tables']['rumo10_decisoes'];
        $decKeys = array_column($decRows, 'chave');
        $decNoDup = count($decKeys) === count(array_unique($decKeys));
        $decFirstRes = isset($decRows[0]['resultado_json']) ? json_decode((string)$decRows[0]['resultado_json'], true) : null;
        $decFirstOk = isset($decRows[0])
            && ($decRows[0]['comando'] ?? '') === 'advance'
            && ($decRows[0]['chave'] ?? '') === ($commandKeys[0] ?? null)
            && (int)$decRows[0]['versao_anterior'] === $initialVersion
            && is_array($decFirstRes);
        $decExactCount = count($decRows) === $expectedSteps;

        $respRows = $snapOriginal['tables']['rumo10_f01_respostas'];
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

        $outRows = $snapOriginal['tables']['rumo10_f01_outbox'];
        $outKeys = array_column($outRows, 'chave');
        $outUids = array_column($outRows, 'command_uid');
        $outNoDup = count($outKeys) === count(array_unique($outKeys))
            && count($outUids) === count(array_unique($outUids));
        $outSemanticOk = false;
        foreach ($outRows as $oRow) {
            $payload = json_decode((string)($oRow['payload_json'] ?? ''), true);
            if (!is_array($payload)) {
                $outSemanticOk = false;
                break;
            }
            $matches = $payload['matches'] ?? null;
            if (!is_array($matches) || count($matches) < 1) {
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
            if (!$rowValid) {
                $outSemanticOk = false;
                break;
            }
            $outSemanticOk = true;
        }

        $f10Detail = [
            'decNoDup' => $decNoDup,
            'decFirstOk' => $decFirstOk,
            'decExactCount' => $decExactCount,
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
            'Validação semântica integral de rumo10_decisoes, rumo10_f01_respostas e rumo10_f01_outbox :: ' . json_encode($f10Detail)
        );
    }
} catch (Throwable $e) {
    supFail('Exceção no supervisor F05: ' . $e::class . ': ' . $e->getMessage(), [
        'target' => $target,
        'supervisor_sha256' => $supervisorSha,
        'worker_sha256' => $workerSha,
        'fixtures_sha256' => $fixturesSha,
        'aux_manifest_sha256' => $auxManifestSha,
        'os_isolation' => $osIsolationInfo,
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
    'os_isolation' => $osIsolationInfo,
    'target' => $target,
    'mysql_verified' => $runMysql,
    'snapshot_boundaries' => $snapshotSummary,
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