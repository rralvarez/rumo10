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
    'worker-db-user:', 'worker-db-pass:', 'isolation-nonce:',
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
$isolationNonce = isset($opts['isolation-nonce']) && trim((string)$opts['isolation-nonce']) !== ''
    ? trim((string)$opts['isolation-nonce'])
    : bin2hex(random_bytes(16));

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
 * Auxiliares de validação semântica independente (P1-01 / C4) e inventário MySQL (P1-02 / C4).
 */
function parseUtcTimestamp(mixed $ts): ?float {
    if (!is_string($ts) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d{1,6})?$/', $ts)) {
        return null;
    }
    try {
        $dt = new DateTimeImmutable($ts, new DateTimeZone('UTC'));
        return (float)$dt->format('U.u');
    } catch (Throwable) {
        return null;
    }
}

function isUuidV4(mixed $v): bool {
    return is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $v) === 1;
}

function isHex64(mixed $v): bool {
    return is_string($v) && preg_match('/^[0-9a-f]{64}$/', $v) === 1;
}

function isValidEngineCommit(mixed $v): bool {
    return is_string($v) && preg_match('/^([0-9a-f]{40}|desconhecido)$/', $v) === 1;
}

/**
 * Deriva a proveniência esperada (engine_commit) de forma independente do runtime candidato (OS-F01-P1-006 / C5-COMP-001).
 * Em pacote extraído sem .git e sem build-manifest.json, o contrato exige literalmente 'desconhecido'.
 */
function expectedEngineCommitForTarget(string $targetDir): ?string {
    $hasGit = is_dir($targetDir . DIRECTORY_SEPARATOR . '.git') || is_file($targetDir . DIRECTORY_SEPARATOR . '.git');
    if (!$hasGit && !is_file($targetDir . DIRECTORY_SEPARATOR . 'build-manifest.json')) {
        return 'desconhecido';
    }
    return null;
}

/**
 * Deriva competicao_codigo conforme as regras confiáveis de Competition::label() lendo apenas JSONs do catálogo confiável (C5-COMP-001).
 * NUNCA carrega código executável do runtime candidato.
 */
function resolveExpectedCompetitionLabel(array $uni, string $trustedRoot): ?string {
    if (empty($uni['official'])) {
        return 'Liga regional';
    }
    $catalogFiles = [
        'competitions-2026.json',
        'state-competitions-2026.json',
        'international-competitions-2026.json',
        'europe-competitions-2026.json',
        'concacaf-competitions-2026.json',
        'africa-south-competitions-2026.json',
        'top250-competitions-2026.json',
    ];
    $catalogById = [];
    foreach ($catalogFiles as $cf) {
        $p = $trustedRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . $cf;
        if (!is_file($p)) {
            continue;
        }
        $decoded = json_decode((string)file_get_contents($p), true);
        if (is_array($decoded)) {
            foreach ($decoded as $entry) {
                if (is_array($entry) && isset($entry['id'], $entry['name'])) {
                    $catalogById[(string)$entry['id']] = $entry;
                }
            }
        }
    }
    if (!empty($uni['starting'])) {
        if (!isset($uni['entry_division'])) {
            return 'Seu primeiro contrato';
        }
        $entryId = (string)$uni['entry_division'];
        return isset($catalogById[$entryId]['name']) ? (string)$catalogById[$entryId]['name'] : null;
    }
    $compId = (string)($uni['competition_id'] ?? '');
    if ($compId === '' || !isset($catalogById[$compId]['name'])) {
        return null;
    }
    $club = (string)($uni['club'] ?? '');
    $teams = is_array($catalogById[$compId]['teams'] ?? null) ? $catalogById[$compId]['teams'] : [];
    if ($club !== '' && $teams !== [] && !in_array($club, $teams, true)) {
        return null;
    }
    return (string)$catalogById[$compId]['name'];
}

function inferExpectedF01EventType(string $text): string {
    $t = mb_strtolower($text);
    if (str_contains($t, 'gol')) return 'gol';
    if (str_contains($t, 'pênalti') || str_contains($t, 'penalti')) return 'penalti';
    if (str_contains($t, 'cartão') || str_contains($t, 'cartao')) return 'cartao';
    if (str_contains($t, 'falta')) return 'falta';
    if (str_contains($t, 'finalização') || str_contains($t, 'chute')) return 'finalizacao';
    if (str_contains($t, 'passe')) return 'passe';
    if (str_contains($t, 'desarme')) return 'desarme';
    return 'lance';
}

/**
 * Validação cruzada independente entre o placar persistido (universo, resposta, outbox)
 * e o evento legítimo de encerramento regulamentar da mesma partida (R10-F05-OPS-CONTRACT-001-G1-C6).
 *
 * Regras derivadas exclusivamente do runtime aprovado (app/Game.php:675):
 * - Evento regulamentar: `text === 'Placar: <H> × <A>.'` com `minute >= 90` (igual ao minuto final da partida).
 * - Preserva orientação mandante (<H>) × visitante (<A>), sem teto arbitrário de gols e sem contar "gol".
 * - Falha fechada diante de ausência, duplicidade/conflito, ordem temporal inválida ou divergência em qualquer representação.
 */
function validateClosingScoreCrossInvariant(
    array $events,
    array $uniMatch,
    array $lastRespMatch,
    array $outboxMatch
): array {
    $matchUid = (string)($outboxMatch['match_uid'] ?? '');
    $matchFinalMinute = isset($uniMatch['minute']) && is_numeric($uniMatch['minute']) ? (int)$uniMatch['minute'] : -1;
    $uniGoals = [
        isset($uniMatch['hg']) && $uniMatch['hg'] !== null ? (int)$uniMatch['hg'] : null,
        isset($uniMatch['ag']) && $uniMatch['ag'] !== null ? (int)$uniMatch['ag'] : null,
    ];
    $respGoals = [
        isset($lastRespMatch['hg']) && $lastRespMatch['hg'] !== null ? (int)$lastRespMatch['hg'] : null,
        isset($lastRespMatch['ag']) && $lastRespMatch['ag'] !== null ? (int)$lastRespMatch['ag'] : null,
    ];
    $outGoals = [
        array_key_exists('gols_mandante', $outboxMatch) && is_int($outboxMatch['gols_mandante']) ? $outboxMatch['gols_mandante'] : null,
        array_key_exists('gols_visitante', $outboxMatch) && is_int($outboxMatch['gols_visitante']) ? $outboxMatch['gols_visitante'] : null,
    ];

    $violations = [];
    $closingCandidates = [];
    $allScoreEvents = [];

    foreach ($events as $idx => $ev) {
        if (!is_array($ev)) {
            continue;
        }
        $evMin = array_key_exists('minuto_jogo', $ev) && is_int($ev['minuto_jogo']) ? $ev['minuto_jogo'] : null;
        $evSeq = isset($ev['sequencia_partida']) && is_int($ev['sequencia_partida']) ? $ev['sequencia_partida'] : ($idx + 1);
        $dados = is_array($ev['dados_evento_json'] ?? null) ? $ev['dados_evento_json'] : [];
        $text = isset($dados['text']) && is_string($dados['text']) ? trim($dados['text']) : '';

        if ($text !== '' && preg_match('/^Placar:\s*(\d+)\s*×\s*(\d+)\.$/u', $text, $pm) === 1) {
            $parsed = [
                'index' => $idx,
                'sequence' => $evSeq,
                'event_uid' => (string)($ev['event_uid'] ?? ''),
                'minute' => $evMin,
                'hg' => (int)$pm[1],
                'ag' => (int)$pm[2],
                'text' => $text,
            ];
            $allScoreEvents[] = $parsed;
            if ($evMin !== null && $evMin >= 90) {
                $closingCandidates[] = $parsed;
            }
        }
    }

    if ($matchFinalMinute < 90) {
        $violations[] = 'closing_score_temporal_order_invalid';
    }

    if (count($closingCandidates) === 0) {
        $violations[] = 'closing_score_evidence_missing';
        return [
            'ok' => false,
            'match_uid' => $matchUid,
            'closing_candidates_count' => 0,
            'closing_event_uid' => null,
            'closing_minute' => null,
            'closing_sequence' => null,
            'closing_goals' => null,
            'universe_goals' => $uniGoals,
            'response_goals' => $respGoals,
            'outbox_goals' => $outGoals,
            'violations' => $violations,
        ];
    }

    if (count($closingCandidates) > 1) {
        $violations[] = 'closing_score_evidence_conflicting';
        return [
            'ok' => false,
            'match_uid' => $matchUid,
            'closing_candidates_count' => count($closingCandidates),
            'closing_event_uid' => null,
            'closing_minute' => null,
            'closing_sequence' => null,
            'closing_goals' => null,
            'universe_goals' => $uniGoals,
            'response_goals' => $respGoals,
            'outbox_goals' => $outGoals,
            'violations' => $violations,
        ];
    }

    $closing = $closingCandidates[0];
    $closingGoals = [$closing['hg'], $closing['ag']];

    if (!isUuidV4($closing['event_uid']) || $closing['minute'] !== $matchFinalMinute) {
        $violations[] = 'closing_score_temporal_order_invalid';
    }

    // Verifica monotonicidade temporal entre eventos de log da partida (excluindo bloco sound_events audio_* que F01Telemetry serializa após o log)
    foreach ($events as $idx => $ev) {
        if ($idx > $closing['index'] && is_array($ev)) {
            $evType = (string)($ev['tipo_evento'] ?? '');
            if (str_starts_with($evType, 'audio_')) {
                continue;
            }
            $laterMin = array_key_exists('minuto_jogo', $ev) && is_int($ev['minuto_jogo']) ? $ev['minuto_jogo'] : null;
            if ($laterMin !== null && $laterMin < $closing['minute']) {
                $violations[] = 'closing_score_temporal_order_invalid';
                break;
            }
        }
    }
    foreach ($allScoreEvents as $se) {
        if ($se['index'] < $closing['index']) {
            if (($se['minute'] !== null && $se['minute'] > $closing['minute'])
                || $se['hg'] > $closing['hg']
                || $se['ag'] > $closing['ag']
            ) {
                $violations[] = 'closing_score_temporal_order_invalid';
                break;
            }
        }
    }

    // Confronto cruzado mandante × visitante contra universo, resposta e outbox
    if ($uniGoals !== $closingGoals || $respGoals !== $closingGoals || $outGoals !== $closingGoals) {
        $violations[] = sprintf(
            'closing_score_cross_rep_mismatch(closing=%dx%d,uni=%sx%s,resp=%sx%s,out=%sx%s)',
            $closing['hg'],
            $closing['ag'],
            (string)($uniGoals[0] ?? 'null'),
            (string)($uniGoals[1] ?? 'null'),
            (string)($respGoals[0] ?? 'null'),
            (string)($respGoals[1] ?? 'null'),
            (string)($outGoals[0] ?? 'null'),
            (string)($outGoals[1] ?? 'null')
        );
    }

    return [
        'ok' => ($violations === []),
        'match_uid' => $matchUid,
        'closing_candidates_count' => 1,
        'closing_event_uid' => $closing['event_uid'],
        'closing_minute' => $closing['minute'],
        'closing_sequence' => $closing['sequence'],
        'closing_goals' => $closingGoals,
        'universe_goals' => $uniGoals,
        'response_goals' => $respGoals,
        'outbox_goals' => $outGoals,
        'violations' => $violations,
    ];
}

function escapeMysqlGrantSchema(string $dbName, bool $partialRevokes): string {
    return $partialRevokes
        ? $dbName
        : str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $dbName);
}

/**
 * Inventário administrativo MySQL estritamente fail-closed (Unidades B e C / P1-02 / C5).
 * NUNCA engole exceções ou erros 1142; exige sucesso e estrutura válida em todas as tabelas de catálogo.
 */
function auditMysqlAccountInventory(PDO $supPdo, string $workerDbUser, string $dbName): array {
    $systemUsers = ['mysql.infoschema', 'mysql.session', 'mysql.sys'];

    $prRaw = $supPdo->query('SELECT @@partial_revokes')->fetchColumn();
    if ($prRaw === false || $prRaw === null) {
        throw new RuntimeException('Falha ao consultar @@partial_revokes no inventário MySQL (fail-closed)');
    }
    $partialRevokes = ((int)$prRaw === 1 || strtoupper((string)$prRaw) === 'ON');

    $userStmt = $supPdo->query('SELECT * FROM mysql.user ORDER BY User, Host');
    $userRows = $userStmt->fetchAll(PDO::FETCH_ASSOC);
    if ($userRows === []) {
        throw new RuntimeException('Inventário mysql.user retornou conjunto vazio inesperado (fail-closed)');
    }
    if (!array_key_exists('User', $userRows[0]) || !array_key_exists('Host', $userRows[0])) {
        throw new RuntimeException('Estrutura inesperada em mysql.user (fail-closed)');
    }

    $dbStmt = $supPdo->query('SELECT * FROM mysql.db ORDER BY User, Host, Db');
    $dbRows = $dbStmt->fetchAll(PDO::FETCH_ASSOC);

    // Unidade C: consultas obrigatórias SEM catch silencioso — qualquer erro (ex.: 1142) aborta fail-closed!
    $globalGrantStmt = $supPdo->query('SELECT USER, HOST, PRIV, WITH_GRANT_OPTION FROM mysql.global_grants ORDER BY USER, HOST, PRIV');
    $globalGrantRows = $globalGrantStmt->fetchAll(PDO::FETCH_ASSOC);
    if ($globalGrantRows !== [] && (!array_key_exists('USER', $globalGrantRows[0]) || !array_key_exists('PRIV', $globalGrantRows[0]))) {
        throw new RuntimeException('Estrutura inesperada em mysql.global_grants (fail-closed)');
    }

    $roleEdgeStmt = $supPdo->query('SELECT FROM_USER, FROM_HOST, TO_USER, TO_HOST, WITH_ADMIN_OPTION FROM mysql.role_edges ORDER BY TO_USER, TO_HOST, FROM_USER');
    $roleEdgeRows = $roleEdgeStmt->fetchAll(PDO::FETCH_ASSOC);
    if ($roleEdgeRows !== [] && (!array_key_exists('FROM_USER', $roleEdgeRows[0]) || !array_key_exists('TO_USER', $roleEdgeRows[0]))) {
        throw new RuntimeException('Estrutura inesperada em mysql.role_edges (fail-closed)');
    }

    $tblPrivStmt = $supPdo->prepare('SELECT COUNT(*) FROM mysql.tables_priv WHERE User = ?');
    $tblPrivStmt->execute([$workerDbUser]);
    $tblPrivCount = $tblPrivStmt->fetchColumn();
    $colPrivStmt = $supPdo->prepare('SELECT COUNT(*) FROM mysql.columns_priv WHERE User = ?');
    $colPrivStmt->execute([$workerDbUser]);
    $colPrivCount = $colPrivStmt->fetchColumn();
    $procPrivStmt = $supPdo->prepare('SELECT COUNT(*) FROM mysql.procs_priv WHERE User = ?');
    $procPrivStmt->execute([$workerDbUser]);
    $procPrivCount = $procPrivStmt->fetchColumn();
    if ($tblPrivCount === false || $colPrivCount === false || $procPrivCount === false) {
        throw new RuntimeException('Falha ao consultar privilégios de objeto do worker no catálogo MySQL (fail-closed)');
    }
    $workerExtraObjectPrivs = (int)$tblPrivCount + (int)$colPrivCount + (int)$procPrivCount;

    $sanitizedAccounts = [];
    $nonLocalhostAdminAccounts = [];
    $workerStaticGlobalPrivs = [];
    $workerDynamicGlobalPrivs = [];
    $workerRoles = [];
    $workerGrantOptionFound = false;
    $workerDbGrants = [];

    foreach ($userRows as $u) {
        $uName = (string)($u['User'] ?? '');
        $uHost = (string)($u['Host'] ?? '');
        if (in_array($uName, $systemUsers, true)) {
            continue;
        }
        if (($u['account_locked'] ?? 'N') === 'Y') {
            continue;
        }
        $staticPrivs = [];
        foreach ($u as $col => $val) {
            if (str_ends_with((string)$col, '_priv') && $val === 'Y') {
                $staticPrivs[] = $col;
            }
        }
        sort($staticPrivs);

        $dynPrivs = [];
        foreach ($globalGrantRows as $gg) {
            if (($gg['USER'] ?? '') === $uName && ($gg['HOST'] ?? '') === $uHost) {
                $dynPrivs[] = (string)$gg['PRIV'] . (($gg['WITH_GRANT_OPTION'] ?? 'N') === 'Y' ? ':GRANT_OPTION' : '');
                if ($uName === $workerDbUser && ($gg['WITH_GRANT_OPTION'] ?? 'N') === 'Y') {
                    $workerGrantOptionFound = true;
                }
            }
        }
        $roles = [];
        foreach ($roleEdgeRows as $re) {
            if (($re['TO_USER'] ?? '') === $uName && ($re['TO_HOST'] ?? '') === $uHost) {
                $roles[] = (string)$re['FROM_USER'] . '@' . (string)$re['FROM_HOST'];
            }
        }
        $acctDbGrants = [];
        foreach ($dbRows as $dr) {
            if (($dr['User'] ?? '') === $uName && ($dr['Host'] ?? '') === $uHost) {
                $dPrivs = [];
                foreach ($dr as $col => $val) {
                    if (str_ends_with((string)$col, '_priv') && $val === 'Y') {
                        $dPrivs[] = $col;
                    }
                }
                sort($dPrivs);
                $acctDbGrants[] = ['db' => (string)$dr['Db'], 'privs' => $dPrivs];
                if ($uName === $workerDbUser && in_array('Grant_priv', $dPrivs, true)) {
                    $workerGrantOptionFound = true;
                }
            }
        }

        $isWorker = ($uName === $workerDbUser);
        if ($isWorker) {
            $workerStaticGlobalPrivs = array_merge($workerStaticGlobalPrivs, $staticPrivs);
            $workerDynamicGlobalPrivs = array_merge($workerDynamicGlobalPrivs, $dynPrivs);
            $workerRoles = array_merge($workerRoles, $roles);
            if (in_array('Grant_priv', $staticPrivs, true)) {
                $workerGrantOptionFound = true;
            }
            $workerDbGrants = array_merge($workerDbGrants, $acctDbGrants);
        } elseif ($uHost !== 'localhost') {
            $hasPrivilegedAccess = ($staticPrivs !== [] || $dynPrivs !== [] || $roles !== [] || $acctDbGrants !== []);
            if ($hasPrivilegedAccess) {
                $nonLocalhostAdminAccounts[] = [
                    'user' => $uName,
                    'host' => $uHost,
                    'plugin' => (string)($u['plugin'] ?? ''),
                    'static_global_privs_count' => count($staticPrivs),
                    'dynamic_global_privs_count' => count($dynPrivs),
                    'roles_count' => count($roles),
                    'db_grants_count' => count($acctDbGrants),
                ];
            }
        }

        $sanitizedAccounts[] = [
            'user' => $uName,
            'host' => $uHost,
            'plugin' => (string)($u['plugin'] ?? ''),
            'is_worker' => $isWorker,
            'static_global_privs' => $staticPrivs,
            'dynamic_global_privs' => $dynPrivs,
            'roles' => $roles,
            'db_grants' => $acctDbGrants,
        ];
    }

    // Unidade B: delimitação literal exata no catálogo mysql.db (exige \_ / \% escapados quando partial_revokes=OFF)
    $expectedDmlCols = ['Delete_priv', 'Insert_priv', 'Select_priv', 'Update_priv'];
    $expectedCatalogDb = escapeMysqlGrantSchema($dbName, $partialRevokes);
    $workerSchemaLiteralOk = (count($workerDbGrants) === 1) && ($workerDbGrants[0]['db'] === $expectedCatalogDb);
    $workerDbCatalogOk = $workerSchemaLiteralOk && ($workerDbGrants[0]['privs'] === $expectedDmlCols);

    return [
        'inventory_complete' => true,
        'partial_revokes' => $partialRevokes,
        'expected_catalog_db' => $expectedCatalogDb,
        'inventory_queries_verified' => [
            'mysql.user' => count($userRows),
            'mysql.db' => count($dbRows),
            'mysql.global_grants' => count($globalGrantRows),
            'mysql.role_edges' => count($roleEdgeRows),
            'mysql.tables_priv' => (int)$tblPrivCount,
            'mysql.columns_priv' => (int)$colPrivCount,
            'mysql.procs_priv' => (int)$procPrivCount,
            'partial_revokes' => $partialRevokes ? 1 : 0,
        ],
        'account_inventory' => $sanitizedAccounts,
        'non_localhost_admin_accounts' => $nonLocalhostAdminAccounts,
        'non_localhost_admin_accounts_absent' => ($nonLocalhostAdminAccounts === []),
        'worker_global_privs_absent' => ($workerStaticGlobalPrivs === []),
        'worker_dynamic_privs_absent' => ($workerDynamicGlobalPrivs === []),
        'worker_roles_absent' => ($workerRoles === []),
        'worker_grant_option_absent' => (!$workerGrantOptionFound),
        'worker_extra_object_privs_absent' => ($workerExtraObjectPrivs === 0),
        'worker_schema_literal_ok' => $workerSchemaLiteralOk,
        'worker_db_catalog_allowlist_ok' => $workerDbCatalogOk,
    ];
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
    // FASES MYSQL CONTROLADAS PELO SUPERVISOR (Unidades A e B — C4)
    // - Zero fallback administrativo: --worker-db-user obrigatório, efêmero e != admin/root
    // - Inventário completo de contas/privilégios + allowlist estrita + sonda ativa de isolamento (F05-13)
    // - 4 fronteiras completas (init, replay, stale, reload) cobrindo todas as 53 colunas (F05-09)
    // - Validação semântica independente do estado operacional inicial na Fronteira 1 (F05-10)
    // -------------------------------------------------------------------------
    $snapshotSummary = null;
    $mysqlIsolationInfo = null;
    $initialStateValidation = null;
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
        $adminSocketDirMode = null;
        $adminSocketWorkerDenied = null;
        if ($requireOsIsolation) {
            if ($adminSocket === '' || !file_exists($adminSocket)) {
                supFail('Socket Unix administrativo protegido (DB_ADMIN_SOCKET) obrigatório sob --require-os-isolation');
            }
            $sockDirPerms = fileperms(dirname($adminSocket)) & 0777;
            $adminSocketDirMode = sprintf('%04o', $sockDirPerms);
            if ($sockDirPerms !== 0700) {
                supFail("Diretório do socket administrativo deve ter permissão 0700 (obtido {$adminSocketDirMode})");
            }
            $sockProbe = runRawProcess(['sudo', '-n', '-u', $workerUser, '--', 'test', '-r', $adminSocket], ['PATH' => '/usr/bin:/bin'], 10);
            $adminSocketWorkerDenied = ($sockProbe[0] !== 0);
            if (!$adminSocketWorkerDenied) {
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

        // Worker recebe EXCLUSIVAMENTE a credencial DML efêmera via TCP 127.0.0.1 (sem DB_ADMIN_SOCKET)
        $workerDbEnv = $sanitizedEnv;
        $workerDbEnv['DB_HOST'] = $dbHost;
        $workerDbEnv['DB_PORT'] = $dbPort;
        $workerDbEnv['DB_DATABASE'] = $dbName;
        $workerDbEnv['DB_USERNAME'] = $workerDbUser;
        $workerDbEnv['DB_PASSWORD'] = $workerDbPass;

        // FASE DE ISOLAMENTO (P1-02 / F05-13): inventário MySQL do supervisor + sonda ativa do worker
        $inventory = auditMysqlAccountInventory($supPdo, $workerDbUser, $dbName);
        $probeCmd = [
            PHP_BINARY, $workerScriptCopy, '--phase', 'probe-isolation',
            '--isolation-nonce', $isolationNonce,
            '--probe-admin-user', $supDbUser,
        ];
        if ($workerUser !== '') {
            // Sonda de escrita/chmod somente sob UID distinto (staging 0555/0444 pertence ao supervisor; nunca muta arquivo real sem UID distinto)
            $probeCmd[] = '--probe-trusted-path';
            $probeCmd[] = $workerScriptCopy;
            $probeCmd[] = '--probe-staging-path';
            $probeCmd[] = $workerFixtures;
        }
        if ($adminSocket !== '') {
            $probeCmd[] = '--probe-admin-socket';
            $probeCmd[] = $adminSocket;
        }
        $probeRes = runWorkerPhase($probeCmd, $workerDbEnv, $timeoutSec, $workerUser);
        $probe = is_array($probeRes['probe'] ?? null) ? $probeRes['probe'] : [];

        if ($osIsolationInfo !== null) {
            $osIsolationInfo['isolation_nonce'] = $isolationNonce;
            $osIsolationInfo['has_tokens'] = ($probe['has_tokens'] ?? true) === true;
            $osIsolationInfo['trusted_write_denied'] = ($probe['can_write_trusted'] ?? true) === false;
            $osIsolationInfo['trusted_chmod_denied'] = ($probe['can_chmod_trusted'] ?? true) === false;
            $osIsolationInfo['staging_write_denied'] = ($probe['can_write_staging'] ?? true) === false;
            $osIsolationInfo['staging_chmod_denied'] = ($probe['can_chmod_staging'] ?? true) === false;
            $osIsolationInfo['admin_socket_denied'] = ($probe['admin_socket_denied'] ?? false) === true;
        }

        $mysqlIsolationInfo = [
            'isolation_nonce' => $isolationNonce,
            'inventory_complete' => ($inventory['inventory_complete'] ?? false) === true,
            'partial_revokes' => ($inventory['partial_revokes'] ?? false) === true,
            'expected_catalog_db' => $inventory['expected_catalog_db'] ?? null,
            'inventory_queries_verified' => $inventory['inventory_queries_verified'] ?? [],
            'dml_connection_ok' => ($probe['dml_connection_ok'] ?? false) === true,
            'worker_grants_allowlist_ok' => ($probe['worker_grants_allowlist_ok'] ?? false) === true,
            'worker_grants_violations' => is_array($probe['worker_grants_violations'] ?? null) ? $probe['worker_grants_violations'] : [],
            'worker_schema_literal_ok' => ($inventory['worker_schema_literal_ok'] ?? false) === true,
            'worker_db_catalog_allowlist_ok' => $inventory['worker_db_catalog_allowlist_ok'],
            'worker_global_privs_absent' => $inventory['worker_global_privs_absent'],
            'worker_dynamic_privs_absent' => $inventory['worker_dynamic_privs_absent'],
            'worker_roles_absent' => $inventory['worker_roles_absent'],
            'worker_grant_option_absent' => $inventory['worker_grant_option_absent'],
            'worker_extra_object_privs_absent' => $inventory['worker_extra_object_privs_absent'],
            'mysql_ddl_denied' => ($probe['mysql_ddl_denied'] ?? false) === true,
            'mysql_sys_denied' => ($probe['mysql_sys_denied'] ?? false) === true,
            'probe_inconclusive' => ($probe['probe_inconclusive'] ?? true) === true,
            'admin_socket_used' => ($adminSocket !== ''),
            'admin_socket_path' => ($adminSocket !== '' ? $adminSocket : null),
            'admin_socket_dir_mode' => $adminSocketDirMode,
            'admin_socket_worker_denied' => $adminSocketWorkerDenied,
            'non_localhost_admin_accounts_absent' => $inventory['non_localhost_admin_accounts_absent'],
            'non_localhost_admin_accounts' => $inventory['non_localhost_admin_accounts'],
            'tcp_admin_auth_refused' => ($probe['tcp_admin_auth_refused'] ?? false) === true,
            'tcp_admin_probe_codes' => is_array($probe['tcp_admin_probe_codes'] ?? null) ? $probe['tcp_admin_probe_codes'] : [],
            'account_inventory' => $inventory['account_inventory'],
        ];

        $f13Ok = ($probe['isolation_nonce'] ?? '') === $isolationNonce
            && ($probe['has_tokens'] ?? true) === false
            && $mysqlIsolationInfo['inventory_complete']
            && $mysqlIsolationInfo['dml_connection_ok']
            && $mysqlIsolationInfo['worker_grants_allowlist_ok']
            && $mysqlIsolationInfo['worker_schema_literal_ok']
            && $mysqlIsolationInfo['worker_db_catalog_allowlist_ok']
            && $mysqlIsolationInfo['worker_global_privs_absent']
            && $mysqlIsolationInfo['worker_dynamic_privs_absent']
            && $mysqlIsolationInfo['worker_roles_absent']
            && $mysqlIsolationInfo['worker_grant_option_absent']
            && $mysqlIsolationInfo['worker_extra_object_privs_absent']
            && $mysqlIsolationInfo['mysql_ddl_denied']
            && $mysqlIsolationInfo['mysql_sys_denied']
            && !$mysqlIsolationInfo['probe_inconclusive'];

        if ($requireOsIsolation) {
            $f13Ok = $f13Ok
                && $mysqlIsolationInfo['admin_socket_used']
                && $mysqlIsolationInfo['admin_socket_dir_mode'] === '0700'
                && $mysqlIsolationInfo['admin_socket_worker_denied'] === true
                && ($probe['admin_socket_denied'] ?? false) === true
                && $mysqlIsolationInfo['non_localhost_admin_accounts_absent']
                && $mysqlIsolationInfo['tcp_admin_auth_refused'] === true
                && is_array($osIsolationInfo)
                && $osIsolationInfo['trusted_write_denied'] === true
                && $osIsolationInfo['trusted_chmod_denied'] === true
                && $osIsolationInfo['staging_write_denied'] === true
                && $osIsolationInfo['staging_chmod_denied'] === true;
        }

        supCheck(
            $f13Ok,
            'F05-13',
            'Isolamento administrativo MySQL, inventário de contas e allowlist estrita de privilégios efetivos :: ' . json_encode([
                'dml_connection_ok' => $mysqlIsolationInfo['dml_connection_ok'],
                'worker_grants_allowlist_ok' => $mysqlIsolationInfo['worker_grants_allowlist_ok'],
                'worker_db_catalog_allowlist_ok' => $mysqlIsolationInfo['worker_db_catalog_allowlist_ok'],
                'worker_global_privs_absent' => $mysqlIsolationInfo['worker_global_privs_absent'],
                'worker_dynamic_privs_absent' => $mysqlIsolationInfo['worker_dynamic_privs_absent'],
                'worker_roles_absent' => $mysqlIsolationInfo['worker_roles_absent'],
                'worker_grant_option_absent' => $mysqlIsolationInfo['worker_grant_option_absent'],
                'mysql_ddl_denied' => $mysqlIsolationInfo['mysql_ddl_denied'],
                'mysql_sys_denied' => $mysqlIsolationInfo['mysql_sys_denied'],
                'probe_inconclusive' => $mysqlIsolationInfo['probe_inconclusive'],
                'non_localhost_admin_accounts_absent' => $mysqlIsolationInfo['non_localhost_admin_accounts_absent'],
                'tcp_admin_auth_refused' => $mysqlIsolationInfo['tcp_admin_auth_refused'],
                'require_os_isolation' => $requireOsIsolation,
            ])
        );

        $email = 'f05-sup-' . bin2hex(random_bytes(5)) . '@example.invalid';
        $supPdo->prepare('INSERT INTO rumo10_contas(email,senha_hash) VALUES(?,?)')
            ->execute([$email, password_hash('isolated-only', PASSWORD_DEFAULT)]);
        $accountId = (int)$supPdo->lastInsertId();

        // FASE 1: criação + comandos originais até finalizar partida
        $initWindowStart = microtime(true);
        $initRes = runWorkerPhase(
            [PHP_BINARY, $workerScriptCopy, '--target', $workerTarget, '--phase', 'mysql-init', '--account-id', (string)$accountId],
            $workerDbEnv,
            $timeoutSec,
            $workerUser
        );
        $initWindowEnd = microtime(true);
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

        // F05-10: Validação semântica independente do estado operacional inicial na Fronteira 1 (P1-01 / C4)
        $expectedAdvanceReqHash = hash('sha256', json_encode(['advance', []], JSON_THROW_ON_ERROR));
        $winMin = $initWindowStart - 10.0;
        $winMax = $initWindowEnd + 10.0;

        $decRows = $snapOriginal['tables']['rumo10_decisoes'];
        $decKeys = array_column($decRows, 'chave');
        $decNoDup = count($decKeys) === count(array_unique($decKeys));
        $decExactCount = count($decRows) === $expectedSteps && $expectedSteps >= 1;
        $decByKey = [];
        $decAllOk = $decExactCount;
        $decErrors = [];
        foreach ($decRows as $i => $dRow) {
            $dKey = (string)($dRow['chave'] ?? '');
            $dRes = isset($dRow['resultado_json']) ? json_decode((string)$dRow['resultado_json'], true) : null;
            $dCreatedTs = parseUtcTimestamp($dRow['created_at'] ?? null);
            $okRow = (int)($dRow['carreira_id'] ?? 0) === $careerId
                && isHex64($dKey)
                && $dKey === ($commandKeys[$i] ?? null)
                && ($dRow['comando'] ?? '') === 'advance'
                && ($dRow['request_hash'] ?? '') === $expectedAdvanceReqHash
                && (int)($dRow['versao_anterior'] ?? -1) === ($initialVersion + $i)
                && is_string($dRow['regras'] ?? null) && trim((string)$dRow['regras']) !== ''
                && is_array($dRes) && isset($dRes['before'], $dRes['after'])
                && $dCreatedTs !== null;
            if (!$okRow) {
                $decAllOk = false;
                $decErrors[] = "dec_row_{$i}";
            }
            $decByKey[$dKey] = $dRow;
        }

        $respRows = $snapOriginal['tables']['rumo10_f01_respostas'];
        $respKeys = array_column($respRows, 'chave');
        $respUids = array_column($respRows, 'command_uid');
        $respNoDup = count($respKeys) === count(array_unique($respKeys))
            && count($respUids) === count(array_unique($respUids));
        $respExactCount = count($respRows) === $expectedSteps && $expectedSteps >= 1;
        $respByKey = [];
        $respAllOk = $respExactCount;
        $respErrors = [];
        foreach ($respRows as $i => $rRow) {
            $rKey = (string)($rRow['chave'] ?? '');
            $rBody = isset($rRow['resposta_json']) ? json_decode((string)$rRow['resposta_json'], true) : null;
            $rRecvTs = parseUtcTimestamp($rRow['received_at_utc'] ?? null);
            $rPersTs = parseUtcTimestamp($rRow['persisted_at_utc'] ?? null);
            $linkedDec = $decByKey[$rKey] ?? null;
            $expectedPrevVer = is_array($linkedDec) ? (int)$linkedDec['versao_anterior'] : -999;
            $okRow = (int)($rRow['carreira_id'] ?? 0) === $careerId
                && isHex64($rKey)
                && is_array($linkedDec)
                && isUuidV4($rRow['command_uid'] ?? null)
                && ($rRow['request_hash'] ?? '') === $expectedAdvanceReqHash
                && (int)($rRow['versao_anterior'] ?? -1) === $expectedPrevVer
                && (int)($rRow['versao_resultante'] ?? -1) === ($expectedPrevVer + 1)
                && (int)($rRow['contract_version'] ?? 0) === 1
                && $rRecvTs !== null && $rPersTs !== null
                && $rRecvTs >= $winMin && $rRecvTs <= $winMax
                && $rPersTs >= $winMin && $rPersTs <= $winMax
                && $rPersTs >= ($rRecvTs - 1.0)
                && is_array($rBody)
                && (int)($rBody['contract_version'] ?? 0) === 1
                && (int)($rBody['carreira_id'] ?? 0) === $careerId
                && ($rBody['command_uid'] ?? '') === ($rRow['command_uid'] ?? '')
                && (int)($rBody['versao_anterior'] ?? -1) === $expectedPrevVer
                && (int)($rBody['versao_resultante'] ?? -1) === ($expectedPrevVer + 1)
                && is_array($rBody['game_state'] ?? null);
            if (!$okRow) {
                $respAllOk = false;
                $respErrors[] = "resp_row_{$i}";
            }
            $respByKey[$rKey] = $rRow;
        }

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
            && (int)($lastRespState['id'] ?? 0) === $careerId
            && (int)($lastRespState['version'] ?? -1) === $finalVersion
            && ($lastRespMatch['status'] ?? '') === 'finalizada'
            && (int)($lastRespMatch[$ownSideDb . '_red'] ?? -1) >= 2
            && $lastRespMins === $uniOnFieldMins
            && count(array_filter($lastRespMins, static fn(int $m): bool => $m === $redMinDb)) === 2;

        // Validação semântica independente de TODAS as linhas de rumo10_f01_outbox (sem drainer executado)
        $outRows = $snapOriginal['tables']['rumo10_f01_outbox'];
        $outKeys = array_column($outRows, 'chave');
        $outUids = array_column($outRows, 'command_uid');
        $outNoDup = count($outKeys) === count(array_unique($outKeys))
            && count($outUids) === count(array_unique($outUids));
        $outCardinalityOk = count($outRows) >= 1 && count($outRows) <= count($respRows);
        $outSemanticOk = $outCardinalityOk;
        $outErrors = [];
        $closingScoreCross = null;
        foreach ($outRows as $oi => $oRow) {
            $oKey = (string)($oRow['chave'] ?? '');
            $linkedDec = $decByKey[$oKey] ?? null;
            $linkedResp = $respByKey[$oKey] ?? null;
            $oRecvTs = parseUtcTimestamp($oRow['received_at_utc'] ?? null);
            $oPersTs = parseUtcTimestamp($oRow['persisted_at_utc'] ?? null);
            $payload = json_decode((string)($oRow['payload_json'] ?? ''), true);

            $rowViolations = [];
            // 1. Estado operacional inicial obrigatório (cenário sem drainer)
            if (($oRow['estado'] ?? null) !== 'pendente') {
                $rowViolations[] = 'estado_not_pendente:' . var_export($oRow['estado'] ?? null, true);
            }
            if ((int)($oRow['tentativas'] ?? -1) !== 0) {
                $rowViolations[] = 'tentativas_not_zero:' . var_export($oRow['tentativas'] ?? null, true);
            }
            if (($oRow['erro'] ?? null) !== null) {
                $rowViolations[] = 'erro_not_null';
            }
            if (($oRow['projected_at_utc'] ?? null) !== null) {
                $rowViolations[] = 'projected_at_utc_not_null';
            }
            // 2. Timestamps operacionais válidos e coerentes
            if ($oRecvTs === null || $oPersTs === null) {
                $rowViolations[] = 'invalid_utc_timestamps';
            } elseif ($oRecvTs < $winMin || $oRecvTs > $winMax || $oPersTs < $winMin || $oPersTs > $winMax || $oPersTs < ($oRecvTs - 1.0)) {
                $rowViolations[] = 'inconsistent_utc_timestamps';
            }
            // 3. Identidades, proveniência e vínculos com decisões e respostas
            if ((int)($oRow['carreira_id'] ?? 0) !== $careerId) {
                $rowViolations[] = 'career_id_mismatch';
            }
            if (!isUuidV4($oRow['command_uid'] ?? null)) {
                $rowViolations[] = 'invalid_command_uid';
            }
            if (!isHex64($oKey)) {
                $rowViolations[] = 'invalid_chave';
            }
            if (!is_array($linkedDec) || !is_array($linkedResp)) {
                $rowViolations[] = 'missing_decision_or_response_link';
            } else {
                if (($oRow['command_uid'] ?? '') !== ($linkedResp['command_uid'] ?? '')) {
                    $rowViolations[] = 'command_uid_response_mismatch';
                }
                if (($oRow['received_at_utc'] ?? '') !== ($linkedResp['received_at_utc'] ?? '')) {
                    $rowViolations[] = 'received_at_response_mismatch';
                }
            }
            if (!isValidEngineCommit($oRow['engine_commit'] ?? null)) {
                $rowViolations[] = 'invalid_engine_commit';
            } else {
                $expTargetCommit = expectedEngineCommitForTarget($target);
                if ($expTargetCommit !== null && ($oRow['engine_commit'] ?? null) !== $expTargetCommit) {
                    $rowViolations[] = "engine_commit_expected_mismatch(exp={$expTargetCommit})";
                }
            }
            // 4. Integridade do payload e correspondência exata com colunas persistidas
            if (!is_array($payload)) {
                $rowViolations[] = 'invalid_payload_json';
            } else {
                if ((int)($payload['contract_version'] ?? 0) !== 1) {
                    $rowViolations[] = 'payload_contract_version_invalid';
                }
                if ((int)($payload['carreira_id'] ?? 0) !== (int)($oRow['carreira_id'] ?? -1)) {
                    $rowViolations[] = 'payload_career_id_mismatch';
                }
                if (($payload['command_uid'] ?? '') !== ($oRow['command_uid'] ?? '')) {
                    $rowViolations[] = 'payload_command_uid_mismatch';
                }
                if (($payload['chave'] ?? '') !== $oKey) {
                    $rowViolations[] = 'payload_chave_mismatch';
                }
                if (($payload['received_at_utc'] ?? '') !== ($oRow['received_at_utc'] ?? '')) {
                    $rowViolations[] = 'payload_received_at_mismatch';
                }
                if (($payload['engine_commit'] ?? null) !== ($oRow['engine_commit'] ?? null)) {
                    $rowViolations[] = 'payload_engine_commit_mismatch';
                }
                $matches = $payload['matches'] ?? null;
                if (!is_array($matches) || count($matches) !== 1) {
                    $rowViolations[] = 'payload_matches_count_invalid';
                } else {
                    $mItem = $matches[0] ?? null;
                    if (!is_array($mItem)) {
                        $rowViolations[] = 'payload_match_not_array';
                    } else {
                        // 4.1 Partida: validação integral contra estado canônico (rumo10_universos + rumo10_carreiras + resposta + invariantes)
                        $expMatchUid = (string)($uniMatch['canonical_match_uid'] ?? '');
                        $expHome = (string)($uniMatch['home'] ?? '');
                        $expAway = (string)($uniMatch['away'] ?? '');
                        $expHg = (isset($uniMatch['hg']) && $uniMatch['hg'] !== null) ? (int)$uniMatch['hg'] : null;
                        $expAg = (isset($uniMatch['ag']) && $uniMatch['ag'] !== null) ? (int)$uniMatch['ag'] : null;
                        $expSeason = (int)($carRow['temporada'] ?? -1);
                        $expRound = (isset($uniMatch['round']) && $uniMatch['round'] !== '' && $uniMatch['round'] !== null) ? (string)$uniMatch['round'] : null;

                        if (!isUuidV4($mItem['match_uid'] ?? null) || ($mItem['match_uid'] ?? '') !== $expMatchUid || ($lastRespMatch['canonical_match_uid'] ?? '') !== $expMatchUid) {
                            $rowViolations[] = 'match_uid_mismatch';
                        }
                        if (($mItem['mandante'] ?? '') !== $expHome || ($mItem['visitante'] ?? '') !== $expAway || ($expHome !== 'São Caetano-SP' && $expAway !== 'São Caetano-SP')) {
                            $rowViolations[] = 'match_teams_mismatch';
                        }
                        $payHg = array_key_exists('gols_mandante', $mItem) ? $mItem['gols_mandante'] : '__MISSING__';
                        $payAg = array_key_exists('gols_visitante', $mItem) ? $mItem['gols_visitante'] : '__MISSING__';
                        if ($payHg !== $expHg || $payAg !== $expAg
                            || (isset($lastRespMatch['hg']) ? (int)$lastRespMatch['hg'] : null) !== $expHg
                            || (isset($lastRespMatch['ag']) ? (int)$lastRespMatch['ag'] : null) !== $expAg
                            || ($payHg !== null && (!is_int($payHg) || $payHg < 0))
                            || ($payAg !== null && (!is_int($payAg) || $payAg < 0))
                        ) {
                            $rowViolations[] = 'match_score_mismatch';
                        }
                        if ((int)($mItem['temporada_numero'] ?? -1) !== $expSeason || (int)($uni['season'] ?? -2) !== $expSeason) {
                            $rowViolations[] = 'match_season_mismatch';
                        }
                        $expCompetitionLabel = resolveExpectedCompetitionLabel($uni, $resolvedAuxRoot);
                        $payCompetition = array_key_exists('competicao_codigo', $mItem) ? $mItem['competicao_codigo'] : '__MISSING__';
                        if ($expCompetitionLabel === null || $payCompetition !== $expCompetitionLabel) {
                            $rowViolations[] = 'match_competition_mismatch';
                        }
                        $payRound = array_key_exists('rodada_fase', $mItem) ? $mItem['rodada_fase'] : '__MISSING__';
                        if ($payRound !== $expRound) {
                            $rowViolations[] = 'match_round_mismatch';
                        }
                        if (($mItem['modo_resolucao'] ?? '') !== 'normal') {
                            $rowViolations[] = 'match_resolution_mode_mismatch';
                        }
                        if (!array_key_exists('batch_uid', $mItem) || $mItem['batch_uid'] !== null
                            || !array_key_exists('sequencia_no_batch', $mItem) || $mItem['sequencia_no_batch'] !== null
                        ) {
                            $rowViolations[] = 'match_batch_fields_unexpected_in_normal_mode';
                        }
                        if (!array_key_exists('engine_commit', $mItem) || $mItem['engine_commit'] !== ($oRow['engine_commit'] ?? null)) {
                            $rowViolations[] = 'match_engine_commit_mismatch';
                        }

                        // 4.2 Aparição: validação integral contra estado esportivo e disciplinar canônico
                        $apps = $mItem['appearances'] ?? null;
                        if (!is_array($apps) || count($apps) !== 1 || !is_array($apps[0] ?? null)) {
                            $rowViolations[] = 'appearances_count_invalid';
                        } else {
                            $app = $apps[0];
                            $uniStats = is_array($uniMatch['stats'] ?? null) ? $uniMatch['stats'] : [];
                            $expAppUid = (string)($uniMatch['canonical_appearance_uid'] ?? '');
                            $expLineup = !empty($uniMatch['lineup']) ? (string)$uniMatch['lineup'] : null;
                            $expEntry = (isset($uniMatch['entry']) && $uniMatch['entry'] !== null) ? (int)$uniMatch['entry'] : null;
                            $expExit = (isset($uniMatch['exit']) && $uniMatch['exit'] !== null) ? (int)$uniMatch['exit'] : null;
                            $expMinutes = (array_key_exists('minutes', $uniStats) && $uniStats['minutes'] !== null) ? (int)$uniStats['minutes'] : null;
                            $expPartState = (string)($uniMatch['participation_state'] ?? '');
                            $expRating = (array_key_exists('rating', $uniStats) && $uniStats['rating'] !== null) ? (float)$uniStats['rating'] : null;

                            if (!isUuidV4($app['appearance_uid'] ?? null) || ($app['appearance_uid'] ?? '') !== $expAppUid || ($lastRespMatch['canonical_appearance_uid'] ?? '') !== $expAppUid) {
                                $rowViolations[] = 'appearance_uid_mismatch';
                            }
                            if ((int)($app['carreira_id'] ?? 0) !== $careerId) {
                                $rowViolations[] = 'appearance_career_id_mismatch';
                            }
                            $payLineup = array_key_exists('condicao_escalacao', $app) ? $app['condicao_escalacao'] : '__MISSING__';
                            if ($payLineup !== $expLineup) {
                                $rowViolations[] = 'appearance_lineup_mismatch';
                            }
                            $payEntry = array_key_exists('minuto_entrada', $app) ? $app['minuto_entrada'] : '__MISSING__';
                            $payExit = array_key_exists('minuto_saida', $app) ? $app['minuto_saida'] : '__MISSING__';
                            $payMinutes = array_key_exists('minutos_jogados', $app) ? $app['minutos_jogados'] : '__MISSING__';
                            if ($payEntry !== $expEntry || $payExit !== $expExit || $payExit !== $redMinDb || $payMinutes !== $expMinutes) {
                                $rowViolations[] = 'appearance_minutes_mismatch';
                            }
                            if (($app['estado_participacao'] ?? '') !== $expPartState || ($app['estado_participacao'] ?? '') !== 'SENT_OFF') {
                                $rowViolations[] = 'appearance_participation_state_mismatch';
                            }
                            $payRating = array_key_exists('nota_atuacao', $app) ? $app['nota_atuacao'] : '__MISSING__';
                            $ratingOk = ($expRating === null)
                                ? ($payRating === null)
                                : (is_numeric($payRating) && abs((float)$payRating - $expRating) < 1e-6);
                            if (!$ratingOk) {
                                $rowViolations[] = 'appearance_rating_mismatch';
                            }

                            // 4.3 Eventos: correspondência 1:1 integral com log + sound_events do estado canônico
                            $events = $app['events'] ?? null;
                            $uniLog = is_array($uniMatch['log'] ?? null) ? array_values($uniMatch['log']) : [];
                            $uniSound = is_array($uniMatch['sound_events'] ?? null) ? array_values($uniMatch['sound_events']) : [];
                            $expectedTotalEvents = count($uniLog) + count($uniSound);

                            if (!is_array($events) || count($events) !== $expectedTotalEvents || $expectedTotalEvents < 1) {
                                $rowViolations[] = "events_count_mismatch(got=" . (is_array($events) ? count($events) : -1) . ",exp={$expectedTotalEvents})";
                            } else {
                                $seenEventUids = [];
                                $logCount = count($uniLog);
                                foreach ($events as $ei => $ev) {
                                    if (!is_array($ev)) {
                                        $rowViolations[] = "event_{$ei}_not_array";
                                        break;
                                    }
                                    $evUid = $ev['event_uid'] ?? null;
                                    if (!isUuidV4($evUid)) {
                                        $rowViolations[] = "event_{$ei}_uid_invalid";
                                        break;
                                    }
                                    if (isset($seenEventUids[$evUid])) {
                                        $rowViolations[] = "event_{$ei}_uid_duplicate";
                                        break;
                                    }
                                    $seenEventUids[$evUid] = true;

                                    if (($ev['sequencia_partida'] ?? -1) !== ($ei + 1)) {
                                        $rowViolations[] = "event_{$ei}_sequence_mismatch";
                                        break;
                                    }

                                    if ($ei < $logCount) {
                                        $src = $uniLog[$ei];
                                        $expEvUid = (string)($src['canonical_event_uid'] ?? '');
                                        $expEvMin = (isset($src['minute']) && $src['minute'] !== null) ? (int)$src['minute'] : null;
                                        $expEvType = inferExpectedF01EventType((string)($src['text'] ?? ''));
                                    } else {
                                        $src = $uniSound[$ei - $logCount];
                                        $expEvUid = (string)($src['canonical_event_uid'] ?? '');
                                        $expEvMin = (isset($src['minute']) && $src['minute'] !== null) ? (int)$src['minute'] : null;
                                        $expEvType = 'audio_' . strtolower((string)($src['type'] ?? 'efeito'));
                                    }

                                    if ($evUid !== $expEvUid) {
                                        $rowViolations[] = "event_{$ei}_canonical_uid_mismatch";
                                        break;
                                    }
                                    if (($ev['tipo_evento'] ?? '') !== $expEvType) {
                                        $rowViolations[] = "event_{$ei}_type_mismatch";
                                        break;
                                    }
                                    $payEvMin = array_key_exists('minuto_jogo', $ev) ? $ev['minuto_jogo'] : '__MISSING__';
                                    if ($payEvMin !== $expEvMin) {
                                        $rowViolations[] = "event_{$ei}_minute_mismatch";
                                        break;
                                    }
                                    if (($ev['dados_evento_json'] ?? null) !== $src) {
                                        $rowViolations[] = "event_{$ei}_content_mismatch";
                                        break;
                                    }
                                }
                            }

                            $colTotalEvents = (int)($oRow['total_eventos'] ?? -1);
                            $payTotalEvents = (int)($payload['total_eventos'] ?? -2);
                            $countedEvents = is_array($events) ? count($events) : -3;
                            if ($colTotalEvents < 1 || $colTotalEvents !== $payTotalEvents || $colTotalEvents !== $countedEvents || $colTotalEvents !== $expectedTotalEvents) {
                                $rowViolations[] = "total_eventos_mismatch(col={$colTotalEvents},pay={$payTotalEvents},counted={$countedEvents},exp={$expectedTotalEvents})";
                            }

                            // 4.4 Invariante cruzada C6: placar persistido (universo, resposta, outbox) vs evento de encerramento
                            if (is_array($events)) {
                                $closingScoreCross = validateClosingScoreCrossInvariant($events, $uniMatch, $lastRespMatch, $mItem);
                                if (!$closingScoreCross['ok']) {
                                    foreach ($closingScoreCross['violations'] as $cv) {
                                        $rowViolations[] = $cv;
                                    }
                                }
                            }
                        }
                    }
                }
            }
            if ($rowViolations !== []) {
                $outSemanticOk = false;
                $outErrors["outbox_row_{$oi}"] = $rowViolations;
            }
        }

        $closingCrossOk = is_array($closingScoreCross) && ($closingScoreCross['ok'] ?? false) === true;
        $f10Ok = $decNoDup && $decAllOk && $decExactCount
            && $respNoDup && $respExactCount && $respAllOk && $respLastOk
            && $outCardinalityOk && $outNoDup && $outSemanticOk && $closingCrossOk;

        $initialStateValidation = [
            'ok' => $f10Ok,
            'decisoes_rows_validated' => count($decRows),
            'respostas_rows_validated' => count($respRows),
            'outbox_rows_validated' => count($outRows),
            'decNoDup' => $decNoDup,
            'decAllOk' => $decAllOk,
            'decErrors' => $decErrors,
            'respNoDup' => $respNoDup,
            'respAllOk' => $respAllOk,
            'respLastOk' => $respLastOk,
            'respErrors' => $respErrors,
            'outCardinalityOk' => $outCardinalityOk,
            'outNoDup' => $outNoDup,
            'outSemanticOk' => $outSemanticOk,
            'outErrors' => $outErrors,
            'closing_score_cross_validation' => $closingScoreCross,
        ];

        supCheck(
            $f10Ok,
            'F05-10',
            'Validação semântica independente do estado operacional inicial (decisões, respostas e outbox) :: ' . json_encode($initialStateValidation)
        );
    }
} catch (Throwable $e) {
    supFail('Exceção no supervisor F05: ' . $e::class . ': ' . $e->getMessage(), [
        'target' => $target,
        'isolation_nonce' => $isolationNonce,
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
    'isolation_nonce' => $isolationNonce,
    'os_isolation' => $osIsolationInfo,
    'mysql_isolation' => $mysqlIsolationInfo,
    'initial_state_validation' => $initialStateValidation,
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