<?php
declare(strict_types=1);

/**
 * R10-DB-CAP-002: Suíte obrigatória de validação em MySQL real (isolado) para recibos compactos F01 (contract_version=2).
 * Cobre: duplicados, reenvio de antigos, concorrência real, falhas transacionais, recuperação de respostas,
 * carreiras existentes (v1 legado), modos Normal/Rápido/Expresso, integração F01, compatibilidade F05
 * e benchmark de crescimento após 2.000 comandos.
 */

ini_set('memory_limit', '512M');
putenv('RUMOHUB_ENABLED=0');
putenv('RUMOHUB_BENEFITS=0');

require_once dirname(__DIR__) . '/app/bootstrap.php';

$pass = 0;
$fail = 0;

function capCheck(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "PASS: {$label}\n";
    } else {
        $fail++;
        echo "FAIL: {$label}\n";
    }
}

function nextActionFor(array $g): array {
    $choices = Game::choices($g);
    if ($choices !== []) {
        return ['choice', ['option' => array_key_first($choices)]];
    }
    return ['advance', []];
}

// Worker mode for real multi-process concurrency test
if (isset($argv[1]) && $argv[1] === '--worker') {
    $dbName = $argv[2];
    $accountId = (int)$argv[3];
    $action = $argv[4];
    $input = json_decode($argv[5], true, 512, JSON_THROW_ON_ERROR);
    $key = $argv[6];
    $version = (int)$argv[7];
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', config('DB_HOST', '127.0.0.1'), config('DB_PORT', '3306'), $dbName),
        config('DB_USERNAME', 'root'),
        config('DB_PASSWORD', ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $repo = new Repository($pdo);
    try {
        $res = $repo->command($accountId, $action, $input, $key, $version);
        echo json_encode(['ok' => true, 'version' => (int)$res['version']], JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'class' => $e::class, 'msg' => $e->getMessage()], JSON_THROW_ON_ERROR);
    }
    exit(0);
}

echo "=== SUÍTE R10-DB-CAP-002: PERSISTÊNCIA COMPACTA F01 (MYSQL REAL ISOLADO) ===\n";

$host = config('DB_HOST', '127.0.0.1');
$port = config('DB_PORT', '3306');
$user = config('DB_USERNAME', 'root');
$passDb = config('DB_PASSWORD', '');
$testDb = 'rumo10_cap002_test_' . bin2hex(random_bytes(4));

$adminPdo = new PDO(
    sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $host, $port),
    $user,
    $passDb,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$adminPdo->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $testDb),
        $user,
        $passDb,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );

    // Aplicar schema canônico completo + seed_balance + 009
    $schemaFiles = [
        'database/001.sql',
        'database/002.sql',
        'database/003.sql',
        'database/004.sql',
        'database/005-growth.sql',
        'database/006-balance-and-maintenance.sql',
    ];
    foreach ($schemaFiles as $sf) {
        $full = dirname(__DIR__) . '/' . $sf;
        if (is_file($full)) {
            $sql = file_get_contents($full);
            if ($sql !== false && trim($sql) !== '') {
                $pdo->exec($sql);
            }
        }
    }
    require_once dirname(__DIR__) . '/database/seed_balance.php';
    seed_balance_data($pdo);
    foreach (['database/007-recalibracao-ofensiva.sql', 'database/008-penalties-balance.sql', 'database/009-f01-canonical-telemetry.sql'] as $sf) {
        $full = dirname(__DIR__) . '/' . $sf;
        if (is_file($full)) {
            $sql = file_get_contents($full);
            if ($sql !== false && trim($sql) !== '') {
                $pdo->exec($sql);
            }
        }
    }

    // Criar conta de teste
    $pdo->exec("INSERT INTO rumo10_contas (email, senha_hash) VALUES ('cap002@test.local', 'hash-test')");
    $accountId = (int)$pdo->lastInsertId();
    $repo = new Repository($pdo);

    // Criar carreira oficial real
    $career = Game::create('Carlos Cap002', 'São Paulo', 'SP', 'meia', 'São Caetano-SP', 'normal');
    $career['stage'] = 'treino';
    $repo->create($accountId, $career, false);
    $loaded0 = $repo->load($accountId);
    $careerId = (int)$loaded0['id'];
    $v0 = (int)$loaded0['version'];
    $universeBytes = (int)$pdo->query("SELECT OCTET_LENGTH(estado_json) FROM rumo10_universos WHERE carreira_id = {$careerId}")->fetchColumn();

    // =========================================================================
    // 1. Comando confirmado grava recibo compacto (contract_version=2) + duplicado imediato
    // =========================================================================
    $key1 = hash('sha256', 'cap002-cmd-1');
    $input1 = ['option' => 0];
    $res1 = $repo->command($accountId, 'choice', $input1, $key1, $v0);
    $v1 = (int)$res1['version'];

    $row1 = $repo->query('SELECT contract_version, command_uid, request_hash, versao_anterior, versao_resultante, OCTET_LENGTH(resposta_json) AS bytes, resposta_json FROM rumo10_f01_respostas WHERE carreira_id=? AND chave=?', [$careerId, $key1])->fetch();
    $env1 = json_decode((string)$row1['resposta_json'], true, 512, JSON_THROW_ON_ERROR);
    capCheck(
        (int)$row1['contract_version'] === Repository::F01_RESPONSE_CONTRACT_VERSION
        && ($env1['replay_mode'] ?? '') === Repository::F01_REPLAY_MODE_COMPACT
        && !array_key_exists('game_state', $env1)
        && isset($env1['state_sha256']) && preg_match('/^[a-f0-9]{64}$/', (string)$env1['state_sha256']) === 1
        && (int)$row1['bytes'] <= Repository::F01_RECEIPT_MAX_BYTES
        && (int)$row1['bytes'] < (int)($universeBytes / 100),
        "1.1: Recibo compacto v2 sem game_state ({$row1['bytes']} B vs universo {$universeBytes} B)"
    );

    // Duplicado imediato (mesma chave, mesmo payload, carreira ainda em v1)
    $res1Dup = $repo->command($accountId, 'choice', $input1, $key1, $v0);
    $cntDec1 = (int)$repo->query('SELECT COUNT(*) FROM rumo10_decisoes WHERE carreira_id=?', [$careerId])->fetchColumn();
    $cntResp1 = (int)$repo->query('SELECT COUNT(*) FROM rumo10_f01_respostas WHERE carreira_id=?', [$careerId])->fetchColumn();
    capCheck(
        (int)$res1Dup['version'] === $v1 && $cntDec1 === 1 && $cntResp1 === 1,
        '1.2: Comando duplicado imediato retorna estado exato sem reexecutar (idempotência durável)'
    );

    // Reuso de chave com payload diferente -> bloqueado
    $mismatchBlocked = false;
    try {
        $repo->command($accountId, 'choice', ['option' => 1], $key1, $v0);
    } catch (InvalidArgumentException $e) {
        $mismatchBlocked = str_contains($e->getMessage(), 'Token já usado para outra ação');
    }
    capCheck($mismatchBlocked, '1.3: Reuso de chave com payload divergente é recusado');

    // =========================================================================
    // 2. Reenvio de comando antigo após avanço da carreira (NÃO mascarar estado atual)
    // =========================================================================
    $key2 = hash('sha256', 'cap002-cmd-2');
    [$nextAct2, $nextIn2] = nextActionFor($res1);
    $res2 = $repo->command($accountId, $nextAct2, $nextIn2, $key2, $v1);
    $v2 = (int)$res2['version'];
    capCheck($v2 > $v1, '2.1: Carreira avança para v2 normalmente');

    $oldReplayRejected = false;
    $oldReplayMsg = '';
    try {
        $repo->command($accountId, 'choice', $input1, $key1, $v0);
    } catch (InvalidArgumentException $e) {
        $oldReplayRejected = str_contains($e->getMessage(), "v{$v1}") && str_contains($e->getMessage(), "v{$v2}");
        $oldReplayMsg = $e->getMessage();
    }
    $afterOldReplay = $repo->load($accountId);
    $cntDec2 = (int)$repo->query('SELECT COUNT(*) FROM rumo10_decisoes WHERE carreira_id=?', [$careerId])->fetchColumn();
    capCheck(
        $oldReplayRejected && (int)$afterOldReplay['version'] === $v2 && $cntDec2 === 2,
        '2.2: Reenvio de comando antigo (v1 com carreira em v2) não reexecuta nem mascara estado atual como resposta histórica'
    );

    // =========================================================================
    // 3. Recuperação de respostas (/api/v1/command/response via findCommandResponse)
    // =========================================================================
    $apiResp1 = $repo->findCommandResponse($careerId, $key1);
    capCheck(
        is_array($apiResp1)
        && $apiResp1['contract_version'] === 2
        && $apiResp1['replay_mode'] === 'compact_receipt'
        && $apiResp1['command_uid'] === $row1['command_uid']
        && $apiResp1['versao_anterior'] === $v0
        && $apiResp1['versao_resultante'] === $v1
        && !empty($apiResp1['state_sha256'])
        && (int)($apiResp1['command_summary']['version'] ?? -1) === $v1,
        '3.1: Endpoint de recuperação retorna metadados, hash e resumo histórico do comando antigo v2'
    );

    // =========================================================================
    // 4. Compatibilidade com respostas legadas v1 (carreiras existentes)
    // =========================================================================
    $legacyKey = hash('sha256', 'cap002-legacy-v1');
    $legacyHash = hash('sha256', json_encode(['train', ['focus' => 'drible']], JSON_THROW_ON_ERROR));
    $legacyUid = CanonicalIdentity::uuidV4();
    $legacyHistState = ['id' => $careerId, 'version' => 0, 'stage' => 'treino', 'feedback' => ['title' => 'Legado V1', 'text' => 'Resposta histórica preservada']];
    $legacyEnvelope = [
        'contract_version' => 1,
        'command_uid' => $legacyUid,
        'carreira_id' => $careerId,
        'versao_anterior' => 0,
        'versao_resultante' => 0,
        'game_state' => $legacyHistState,
    ];
    $repo->query(
        'INSERT INTO rumo10_f01_respostas (carreira_id, chave, command_uid, request_hash, versao_anterior, versao_resultante, contract_version, resposta_json, received_at_utc, persisted_at_utc) VALUES (?, ?, ?, ?, 0, 0, 1, ?, CURRENT_TIMESTAMP(6), CURRENT_TIMESTAMP(6))',
        [$careerId, $legacyKey, $legacyUid, $legacyHash, json_encode($legacyEnvelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]
    );
    $legacyReplay = $repo->command($accountId, 'train', ['focus' => 'drible'], $legacyKey, 0);
    $legacyApi = $repo->findCommandResponse($careerId, $legacyKey);
    capCheck(
        ($legacyReplay['feedback']['title'] ?? '') === 'Legado V1'
        && (int)($legacyReplay['version'] ?? -1) === 0
        && is_array($legacyApi)
        && $legacyApi['contract_version'] === 1
        && $legacyApi['replay_mode'] === 'legacy_full_snapshot'
        && ($legacyApi['command_summary']['feedback']['title'] ?? '') === 'Legado V1',
        '4.1: Resposta legada v1 permanece compatível no replay e no endpoint de recuperação'
    );

    // =========================================================================
    // 5. Falhas transacionais e recuperação segura após interrupção
    // =========================================================================
    $vBeforeFail = (int)$repo->load($accountId)['version'];
    $cntRespBefore = (int)$repo->query('SELECT COUNT(*) FROM rumo10_f01_respostas WHERE carreira_id=?', [$careerId])->fetchColumn();
    $cntOutBefore = (int)$repo->query('SELECT COUNT(*) FROM rumo10_f01_outbox WHERE carreira_id=?', [$careerId])->fetchColumn();
    $cntDecBefore = (int)$repo->query('SELECT COUNT(*) FROM rumo10_decisoes WHERE carreira_id=?', [$careerId])->fetchColumn();

    $failKey = hash('sha256', 'cap002-fail-pre-resp');
    $hookFired = false;
    Repository::$testPreResponseHook = static function () use (&$hookFired): void {
        $hookFired = true;
        throw new RuntimeException('Falha transacional simulada antes de f01_respostas');
    };
    $stFail = $repo->load($accountId);
    [$failAct, $failIn] = nextActionFor($stFail);
    $caughtFail = false;
    try {
        $repo->command($accountId, $failAct, $failIn, $failKey, $vBeforeFail);
    } catch (RuntimeException) {
        $caughtFail = true;
    } finally {
        Repository::$testPreResponseHook = null;
    }
    capCheck(
        $hookFired && $caughtFail
        && (int)$repo->load($accountId)['version'] === $vBeforeFail
        && (int)$repo->query('SELECT COUNT(*) FROM rumo10_f01_respostas WHERE carreira_id=?', [$careerId])->fetchColumn() === $cntRespBefore
        && (int)$repo->query('SELECT COUNT(*) FROM rumo10_f01_outbox WHERE carreira_id=?', [$careerId])->fetchColumn() === $cntOutBefore
        && (int)$repo->query('SELECT COUNT(*) FROM rumo10_decisoes WHERE carreira_id=?', [$careerId])->fetchColumn() === $cntDecBefore,
        '5.1: Falha antes de f01_respostas reverte atomicamente estado, outbox, decisões e respostas'
    );

    // Recuperação após interrupção: reenviar a mesma chave após rollback deve concluir normalmente
    $recovered = $repo->command($accountId, $failAct, $failIn, $failKey, $vBeforeFail);
    capCheck(
        (int)$recovered['version'] === $vBeforeFail + 1
        && $repo->findCommandResponse($careerId, $failKey) !== null,
        '5.2: Recuperação após interrupção transacional conclui com a mesma chave e grava recibo v2'
    );

    // =========================================================================
    // 6. Concorrência real (2 processos PHP paralelos no mesmo MySQL)
    // =========================================================================
    $phpBin = PHP_BINARY;
    $stConc = $repo->load($accountId);
    $vConc = (int)$stConc['version'];
    $concKey = hash('sha256', 'cap002-conc-same-key');
    [$concAction, $concInput] = nextActionFor($stConc);

    $cmdWorker = static function (string $k, int $ver) use ($phpBin, $testDb, $accountId, $concAction, $concInput): array {
        $cmd = [
            $phpBin,
            __FILE__,
            '--worker',
            $testDb,
            (string)$accountId,
            $concAction,
            json_encode($concInput, JSON_THROW_ON_ERROR),
            $k,
            (string)$ver,
        ];
        $spec = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $spec, $pipes);
        return ['proc' => $proc, 'pipes' => $pipes];
    };

    // 6a: mesma chave em paralelo
    $w1 = $cmdWorker($concKey, $vConc);
    $w2 = $cmdWorker($concKey, $vConc);
    $o1 = json_decode((string)stream_get_contents($w1['pipes'][1]), true);
    $o2 = json_decode((string)stream_get_contents($w2['pipes'][1]), true);
    proc_close($w1['proc']);
    proc_close($w2['proc']);
    $cntSameKey = (int)$repo->query('SELECT COUNT(*) FROM rumo10_f01_respostas WHERE carreira_id=? AND chave=?', [$careerId, $concKey])->fetchColumn();
    capCheck(
        ($o1['ok'] ?? false) === true && ($o2['ok'] ?? false) === true
        && (int)$o1['version'] === $vConc + 1 && (int)$o2['version'] === $vConc + 1
        && $cntSameKey === 1,
        '6.1: Concorrência real (mesma chave em 2 processos) executa 1 vez e responde de forma idempotente a ambos'
    );

    // 6b: chaves distintas competindo pela mesma versão
    $stConc2 = $repo->load($accountId);
    $vConc2 = (int)$stConc2['version'];
    [$concAction, $concInput] = nextActionFor($stConc2);
    $w3 = $cmdWorker(hash('sha256', 'cap002-race-a'), $vConc2);
    $w4 = $cmdWorker(hash('sha256', 'cap002-race-b'), $vConc2);
    $o3 = json_decode((string)stream_get_contents($w3['pipes'][1]), true);
    $o4 = json_decode((string)stream_get_contents($w4['pipes'][1]), true);
    proc_close($w3['proc']);
    proc_close($w4['proc']);
    $okCount = (($o3['ok'] ?? false) ? 1 : 0) + (($o4['ok'] ?? false) ? 1 : 0);
    capCheck(
        $okCount === 1 && (int)$repo->load($accountId)['version'] === $vConc2 + 1,
        '6.2: Concorrência real (chaves distintas na mesma versão) aceita exatamente 1 comando e bloqueia o obsoleto'
    );

    // =========================================================================
    // 7. Modos Normal, Rápido e Expresso + Integração F01 (outbox + drainer)
    // =========================================================================
    $modesOk = true;
    $outboxMatched = 0;
    $rapidoDrained = 0;
    foreach (['rapido', 'expresso'] as $mName) {
        $pdo->exec("INSERT INTO rumo10_contas (email, senha_hash) VALUES ('cap002-{$mName}@test.local', 'hash-test')");
        $accM = (int)$pdo->lastInsertId();
        $carM = Game::create("Atleta {$mName}", 'São Paulo', 'SP', 'volante', 'São Caetano-SP', $mName);
        $carM['play_mode'] = $mName;
        $carM['stage'] = 'treino';
        $repo->create($accM, $carM, false);
        $lm = $repo->load($accM);
        $km = hash('sha256', "cap002-sim-{$mName}");
        $rm = $repo->command($accM, 'simulate', ['plan' => 'equilibrio'], $km, (int)$lm['version']);
        $recM = $repo->query('SELECT contract_version, command_uid, OCTET_LENGTH(resposta_json) AS bytes, resposta_json FROM rumo10_f01_respostas WHERE carreira_id=? AND chave=?', [(int)$lm['id'], $km])->fetch();
        $envM = json_decode((string)$recM['resposta_json'], true, 512, JSON_THROW_ON_ERROR);
        if ((int)$recM['contract_version'] !== 2
            || array_key_exists('game_state', $envM)
            || (int)$recM['bytes'] > Repository::F01_RECEIPT_MAX_BYTES
            || ($envM['command_summary']['play_mode'] ?? '') !== $mName
        ) {
            $modesOk = false;
        }
        $obRow = $repo->query('SELECT command_uid, chave FROM rumo10_f01_outbox WHERE carreira_id=? AND chave=?', [(int)$lm['id'], $km])->fetch();
        if ($obRow && ($obRow['command_uid'] ?? '') === ($recM['command_uid'] ?? '')) {
            $outboxMatched++;
        }
        if ($mName === 'rapido') {
            F01Drainer::drain($repo, $accM, (int)$lm['id'], 20);
            $rapidoDrained = (int)$repo->query("SELECT COUNT(*) FROM rumo10_f01_outbox WHERE carreira_id=? AND estado='processado'", [(int)$lm['id']])->fetchColumn();
        }
    }
    capCheck($modesOk && $outboxMatched === 2 && $rapidoDrained >= 1, "7.1: Modos Rápido e Expresso gravam recibo compacto v2 (<=4KiB), vinculam outbox F01 ({$outboxMatched}/2) e drenam outbox ({$rapidoDrained} lote processado)");

    // =========================================================================
    // 8. Compatibilidade com payloads disciplinares F05
    // =========================================================================
    $pdo->exec("INSERT INTO rumo10_contas (email, senha_hash) VALUES ('cap002-f05@test.local', 'hash-test')");
    $accF05 = (int)$pdo->lastInsertId();
    $carF05 = Game::create('Zagueiro F05', 'São Paulo', 'SP', 'zagueiro', 'São Caetano-SP', 'normal');
    $carF05['stage'] = 'treino';
    $carF05['collective_disciplinary'] = [
        'sp-a4' => [
            'Santo André-SP' => [
                'ath-1' => ['athlete_name' => 'Carlos Eduardo', 'yellow_accumulated' => 2, 'pending_suspension' => 1, 'suspensions_served' => 0, 'regulatory_status' => 'suspended'],
            ],
        ],
    ];
    $repo->create($accF05, $carF05, false);
    $lf05 = $repo->load($accF05);
    $kf05 = hash('sha256', 'cap002-f05-cmd');
    $rf05 = $repo->command($accF05, 'choice', ['option' => 0], $kf05, (int)$lf05['version']);
    $recF05 = $repo->query('SELECT OCTET_LENGTH(resposta_json) AS bytes, resposta_json FROM rumo10_f01_respostas WHERE carreira_id=? AND chave=?', [(int)$lf05['id'], $kf05])->fetch();
    $envF05 = json_decode((string)$recF05['resposta_json'], true, 512, JSON_THROW_ON_ERROR);
    capCheck(
        isset($rf05['collective_disciplinary']['sp-a4']['Santo André-SP']['ath-1'])
        && (int)$rf05['collective_disciplinary']['sp-a4']['Santo André-SP']['ath-1']['pending_suspension'] === 1
        && !array_key_exists('game_state', $envF05)
        && (int)$recF05['bytes'] <= Repository::F01_RECEIPT_MAX_BYTES,
        "8.1: Compatibilidade F05 preservada integralmente em rumo10_universos sem amplificação em f01_respostas ({$recF05['bytes']} B)"
    );

    // =========================================================================
    // 9. Benchmark quantitativo de crescimento após 2.000 comandos
    // =========================================================================
    $pdo->exec("INSERT INTO rumo10_contas (email, senha_hash) VALUES ('cap002-bench@test.local', 'hash-test')");
    $accBench = (int)$pdo->lastInsertId();
    $carBench = Game::create('Benchmark 2K', 'São Paulo', 'SP', 'centroavante', 'São Caetano-SP', 'normal');
    $repo->create($accBench, $carBench, false);
    $lb = $repo->load($accBench);
    $benchCareerId = (int)$lb['id'];
    $benchUniverseBytes = (int)$pdo->query("SELECT OCTET_LENGTH(estado_json) FROM rumo10_universos WHERE carreira_id = {$benchCareerId}")->fetchColumn();

    $insStmt = $pdo->prepare(
        'INSERT INTO rumo10_f01_respostas (carreira_id, chave, command_uid, request_hash, versao_anterior, versao_resultante, contract_version, resposta_json, received_at_utc, persisted_at_utc) VALUES (?, ?, ?, ?, ?, ?, 2, ?, CURRENT_TIMESTAMP(6), CURRENT_TIMESTAMP(6))'
    );
    $pdo->beginTransaction();
    for ($i = 1; $i <= 2000; $i++) {
        $k = hash('sha256', "bench-{$i}");
        $uid = CanonicalIdentity::uuidV4();
        $rh = hash('sha256', "req-{$i}");
        $sh = hash('sha256', "state-{$i}");
        $rj = Repository::encodeCompactResponseReceipt($uid, $benchCareerId, $k, 'choice', $rh, $i - 1, $i, $sh, '2026-12-07 12:00:00.000000', [
            'feedback' => ['title' => 'Passe decisivo', 'text' => 'Você encontrou o companheiro livre na área.', 'class' => 'ok', 'chance' => 68, 'roll' => 41],
            'stage' => 'partida',
            'version' => $i,
            'season' => 1,
            'round' => ($i % 15) + 1,
            'club' => 'São Caetano-SP',
            'play_mode' => 'normal',
        ]);
        $insStmt->execute([$benchCareerId, $k, $uid, $rh, $i - 1, $i, $rj]);
    }
    $pdo->commit();

    $benchStats = $pdo->query("SELECT COUNT(*) AS cnt, SUM(OCTET_LENGTH(resposta_json)) AS total_bytes, AVG(OCTET_LENGTH(resposta_json)) AS avg_bytes, MAX(OCTET_LENGTH(resposta_json)) AS max_bytes FROM rumo10_f01_respostas WHERE carreira_id = {$benchCareerId}")->fetch();
    $v2TotalBytes = (int)$benchStats['total_bytes'];
    $v1ProjectedBytes = $benchUniverseBytes * 2000;
    $reductionPct = $v1ProjectedBytes > 0 ? round((1.0 - ($v2TotalBytes / $v1ProjectedBytes)) * 100.0, 4) : 0.0;

    echo sprintf(
        "BENCHMARK 2.000 COMANDOS: v2_total=%.2f MiB (avg=%.0f B, max=%d B) vs v1_projetado=%.2f MiB | reducao=%.4f%%\n",
        $v2TotalBytes / 1048576.0,
        (float)$benchStats['avg_bytes'],
        (int)$benchStats['max_bytes'],
        $v1ProjectedBytes / 1048576.0,
        $reductionPct
    );
    capCheck(
        (int)$benchStats['cnt'] === 2000
        && (int)$benchStats['max_bytes'] <= Repository::F01_RECEIPT_MAX_BYTES
        && $v2TotalBytes < 3 * 1048576
        && $reductionPct >= 99.0,
        '9.1: Crescimento após 2.000 comandos estritamente dentro do orçamento (< 3 MiB, redução >= 99,0%)'
    );

    // =========================================================================
    // 10. Hardening pós-auditoria Codex: teto rígido 4KiB + divergência state_sha256 na mesma versão
    // =========================================================================
    $oversizedReceipt = Repository::encodeCompactResponseReceipt(
        CanonicalIdentity::uuidV4(),
        $benchCareerId,
        hash('sha256', 'oversized-test'),
        str_repeat('action_', 100),
        hash('sha256', 'req-over'),
        1,
        2,
        hash('sha256', 'state-over'),
        '2026-12-07 12:00:00.000000',
        [
            'feedback' => [
                'title' => str_repeat('T', 6000),
                'text' => str_repeat('X', 6000),
                'class' => ['not-a-scalar' => str_repeat('Y', 5000)],
                'chance' => 50,
            ],
            'stage' => str_repeat('S', 500),
            'club' => str_repeat('C', 500),
            'play_mode' => str_repeat('M', 500),
            'extra_unbounded_key' => str_repeat('Z', 10000),
        ]
    );
    $oversizedDec = json_decode($oversizedReceipt, true, 512, JSON_THROW_ON_ERROR);
    capCheck(
        strlen($oversizedReceipt) <= Repository::F01_RECEIPT_MAX_BYTES
        && ($oversizedDec['command_summary']['feedback']['truncated'] ?? false) === true
        && !isset($oversizedDec['command_summary']['extra_unbounded_key']),
        '10.1: encodeCompactResponseReceipt() garante teto rígido <= 4096 B mesmo com payload anômalo (' . strlen($oversizedReceipt) . ' B)'
    );

    // Divergência de state_sha256 na mesma versão (mutação in-place em rumo10_universos sem incrementar version)
    $stMut = $repo->load($accF05);
    $stMut['club'] = 'Clube Mutado In-Place';
    $repo->query('UPDATE rumo10_universos SET estado_json=? WHERE carreira_id=?', [json_encode($stMut, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), (int)$stMut['id']]);
    $shaDivergenceBlocked = false;
    try {
        $repo->command($accF05, 'choice', ['option' => 0], $kf05, (int)$lf05['version']);
    } catch (InvalidArgumentException $e) {
        $shaDivergenceBlocked = str_contains($e->getMessage(), 'diverge do hash registrado');
    }
    capCheck($shaDivergenceBlocked, '10.2: Replay v2 na mesma versão recusa retornar estado se state_sha256 divergir');

    // =========================================================================
    // 11. R10-DB-CAP-002-R1 §1: Replay seguro (hash ausente, vazio, inválido, migrado, legítimo)
    // =========================================================================
    $pdo->exec("INSERT INTO rumo10_contas (email, senha_hash) VALUES ('cap002-r1@test.local', 'hash-test')");
    $accR1 = (int)$pdo->lastInsertId();
    $carR1 = Game::create('Replay R1', 'São Paulo', 'SP', 'volante', 'São Caetano-SP', 'normal');
    $carR1['stage'] = 'treino';
    $repo->create($accR1, $carR1, false);
    $lr1 = $repo->load($accR1);
    $cidR1 = (int)$lr1['id'];
    $vr1 = (int)$lr1['version'];

    $kR1Legit = hash('sha256', 'r1-legit');
    $resR1 = $repo->command($accR1, 'choice', ['option' => 0], $kR1Legit, $vr1);
    $vr1After = (int)$resR1['version'];
    // 11.4 Correspondência legítima (mesma versão + state_sha256 válido e coincidente)
    $resR1Replay = $repo->command($accR1, 'choice', ['option' => 0], $kR1Legit, $vr1);
    capCheck((int)$resR1Replay['version'] === $vr1After, '11.1: Replay v2 com state_sha256 legítimo e coincidente retorna estado exato');

    $r1ReqHash = hash('sha256', json_encode(['choice', ['option' => 0]], JSON_THROW_ON_ERROR));
    $insertSyntheticV2 = static function (string $k, array $env) use ($repo, $cidR1, $r1ReqHash, $vr1, $vr1After): void {
        $repo->query(
            'INSERT INTO rumo10_f01_respostas (carreira_id, chave, command_uid, request_hash, versao_anterior, versao_resultante, contract_version, resposta_json, received_at_utc, persisted_at_utc) VALUES (?, ?, ?, ?, ?, ?, 2, ?, CURRENT_TIMESTAMP(6), CURRENT_TIMESTAMP(6))',
            [$cidR1, $k, CanonicalIdentity::uuidV4(), $r1ReqHash, $vr1, $vr1After, json_encode($env, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]
        );
    };

    // 11.2 Hash ausente
    $kAbsent = hash('sha256', 'r1-absent-sha');
    $insertSyntheticV2($kAbsent, ['contract_version' => 2, 'replay_mode' => 'compact_receipt', 'command_summary' => ['stage' => 'treino', 'version' => $vr1After]]);
    $absentBlocked = false;
    try { $repo->command($accR1, 'choice', ['option' => 0], $kAbsent, $vr1); }
    catch (InvalidArgumentException $e) { $absentBlocked = str_contains($e->getMessage(), 'sem state_sha256 válido'); }
    capCheck($absentBlocked, '11.2: Replay v2 recusa state_sha256 ausente mesmo na mesma versão');

    // 11.3 Hash vazio ou inválido (não 64-hex)
    $kEmpty = hash('sha256', 'r1-empty-sha');
    $insertSyntheticV2($kEmpty, ['contract_version' => 2, 'replay_mode' => 'compact_receipt', 'state_sha256' => '', 'command_summary' => ['stage' => 'treino', 'version' => $vr1After]]);
    $kInvalid = hash('sha256', 'r1-invalid-sha');
    $insertSyntheticV2($kInvalid, ['contract_version' => 2, 'replay_mode' => 'compact_receipt', 'state_sha256' => 'NOT_A_VALID_SHA256', 'command_summary' => ['stage' => 'treino', 'version' => $vr1After]]);
    $emptyBlocked = false;
    try { $repo->command($accR1, 'choice', ['option' => 0], $kEmpty, $vr1); }
    catch (InvalidArgumentException $e) { $emptyBlocked = str_contains($e->getMessage(), 'sem state_sha256 válido'); }
    $invalidBlocked = false;
    try { $repo->command($accR1, 'choice', ['option' => 0], $kInvalid, $vr1); }
    catch (InvalidArgumentException $e) { $invalidBlocked = str_contains($e->getMessage(), 'sem state_sha256 válido'); }
    capCheck($emptyBlocked && $invalidBlocked, '11.3: Replay v2 recusa state_sha256 vazio ou inválido (não 64-hex)');

    // 11.4 Recibo histórico migrado (CAP-003) sem replay integral
    $kMigrated = hash('sha256', 'r1-migrated');
    $insertSyntheticV2($kMigrated, ['contract_version' => 2, 'replay_mode' => Repository::F01_REPLAY_MODE_MIGRATED, 'command_summary' => ['stage' => 'treino', 'version' => $vr1After, 'feedback' => ['title' => 'Migrado CAP-003']]]);
    $migratedBlocked = false;
    try { $repo->command($accR1, 'choice', ['option' => 0], $kMigrated, $vr1); }
    catch (InvalidArgumentException $e) { $migratedBlocked = str_contains($e->getMessage(), 'Recibo histórico migrado'); }
    $migApi = $repo->findCommandResponse($cidR1, $kMigrated);
    capCheck(
        $migratedBlocked && is_array($migApi) && ($migApi['replay_mode'] ?? '') === Repository::F01_REPLAY_MODE_MIGRATED && ($migApi['command_summary']['feedback']['title'] ?? '') === 'Migrado CAP-003',
        '11.4: Recibo histórico migrado (compact_receipt_migrated) recusa replay integral e preserva resumo em /api/v1/command/response'
    );

    // =========================================================================
    // 12. R10-DB-CAP-002-R1 §2: Procedimento CAP-003 validado em MySQL real + DatabaseSchemaValidator G3
    // =========================================================================
    // Registrar migrations 006..009 para validação integral do DatabaseSchemaValidator
    $pdo->exec("INSERT IGNORE INTO rumo10_migrations (version) VALUES ('006'),('006-seed'),('007'),('008'),('009')");
    // Inserir 20 linhas legadas v1 volumosas (~120 KiB cada) para simular amplificação real
    $bigUniverseJson = (string)$pdo->query("SELECT estado_json FROM rumo10_universos WHERE carreira_id = {$benchCareerId}")->fetchColumn();
    $insV1 = $pdo->prepare(
        'INSERT INTO rumo10_f01_respostas (carreira_id, chave, command_uid, request_hash, versao_anterior, versao_resultante, contract_version, resposta_json, received_at_utc, persisted_at_utc) VALUES (?, ?, ?, ?, ?, ?, 1, ?, CURRENT_TIMESTAMP(6), CURRENT_TIMESTAMP(6))'
    );
    $v1MigratedKeys = [];
    for ($j = 1; $j <= 20; $j++) {
        $kv1 = hash('sha256', "cap003-v1-{$j}");
        $v1MigratedKeys[] = $kv1;
        $u1 = CanonicalIdentity::uuidV4();
        $envV1 = json_encode([
            'contract_version' => 1,
            'command_uid' => $u1,
            'carreira_id' => $benchCareerId,
            'versao_anterior' => 5000 + $j,
            'versao_resultante' => 5001 + $j,
            'game_state' => json_decode($bigUniverseJson, true, 512, JSON_THROW_ON_ERROR),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $insV1->execute([$benchCareerId, $kv1, $u1, hash('sha256', "req-v1-{$j}"), 5000 + $j, 5001 + $j, $envV1]);
    }
    $pdo->query('ANALYZE TABLE rumo10_f01_respostas')->fetchAll();
    $filePerTable = (int)$pdo->query('SELECT @@innodb_file_per_table')->fetchColumn();
    $origTotalRows = (int)$pdo->query('SELECT COUNT(*) FROM rumo10_f01_respostas')->fetchColumn();
    $origTableBytes = (int)$pdo->query("SELECT DATA_LENGTH + INDEX_LENGTH FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rumo10_f01_respostas'")->fetchColumn();

    // Criar tabela compacta preservando PRIMARY KEY e UNIQUE KEY uk_f01_respostas_command
    $pdo->exec("
        CREATE TABLE rumo10_f01_respostas_new (
            carreira_id BIGINT UNSIGNED NOT NULL,
            chave CHAR(64) NOT NULL,
            command_uid CHAR(36) NOT NULL,
            request_hash CHAR(64) NOT NULL,
            versao_anterior INT NOT NULL,
            versao_resultante INT NOT NULL,
            contract_version INT UNSIGNED NOT NULL DEFAULT 1,
            resposta_json JSON NOT NULL,
            received_at_utc TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
            persisted_at_utc TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
            PRIMARY KEY (carreira_id, chave),
            UNIQUE KEY uk_f01_respostas_command (command_uid),
            CONSTRAINT fk_f01_respostas_carreira_cap003 FOREIGN KEY (carreira_id)
                REFERENCES rumo10_carreiras(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Transferir linhas v2 intactas e converter legadas v1 -> v2 (compact_receipt_migrated, sem game_state)
    $pdo->exec("
        INSERT INTO rumo10_f01_respostas_new
            (carreira_id, chave, command_uid, request_hash, versao_anterior, versao_resultante, contract_version, resposta_json, received_at_utc, persisted_at_utc)
        SELECT carreira_id, chave, command_uid, request_hash, versao_anterior, versao_resultante, contract_version, resposta_json, received_at_utc, persisted_at_utc
        FROM rumo10_f01_respostas
        WHERE contract_version >= 2
    ");
    $pdo->exec("
        INSERT INTO rumo10_f01_respostas_new
            (carreira_id, chave, command_uid, request_hash, versao_anterior, versao_resultante, contract_version, resposta_json, received_at_utc, persisted_at_utc)
        SELECT carreira_id, chave, command_uid, request_hash, versao_anterior, versao_resultante, 2,
               JSON_OBJECT(
                   'contract_version', 2,
                   'replay_mode', 'compact_receipt_migrated',
                   'command_uid', command_uid,
                   'carreira_id', carreira_id,
                   'chave', chave,
                   'request_hash', request_hash,
                   'versao_anterior', versao_anterior,
                   'versao_resultante', versao_resultante,
                   'received_at_utc', DATE_FORMAT(received_at_utc, '%Y-%m-%d %H:%i:%s.%f'),
                   'command_summary', JSON_OBJECT(
                       'feedback', JSON_EXTRACT(resposta_json, '$.game_state.feedback'),
                       'stage', JSON_UNQUOTE(JSON_EXTRACT(resposta_json, '$.game_state.stage')),
                       'version', JSON_EXTRACT(resposta_json, '$.game_state.version')
                   )
               ),
               received_at_utc, persisted_at_utc
        FROM rumo10_f01_respostas
        WHERE contract_version = 1
    ");

    $pdo->query('ANALYZE TABLE rumo10_f01_respostas_new')->fetchAll();
    $newTotalRows = (int)$pdo->query('SELECT COUNT(*) FROM rumo10_f01_respostas_new')->fetchColumn();
    $missingUids = (int)$pdo->query('SELECT COUNT(*) FROM rumo10_f01_respostas o LEFT JOIN rumo10_f01_respostas_new n ON n.command_uid = o.command_uid WHERE n.command_uid IS NULL')->fetchColumn();
    $maxNewBytes = (int)$pdo->query('SELECT MAX(OCTET_LENGTH(resposta_json)) FROM rumo10_f01_respostas_new')->fetchColumn();
    $newTableBytes = (int)$pdo->query("SELECT DATA_LENGTH + INDEX_LENGTH FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rumo10_f01_respostas_new'")->fetchColumn();

    echo sprintf(
        "CAP-003 MYSQL REAL: innodb_file_per_table=%d | rows=%d/%d | orig_table=%.2f MiB -> new_table=%.2f MiB | max_row=%d B\n",
        $filePerTable,
        $newTotalRows,
        $origTotalRows,
        $origTableBytes / 1048576.0,
        $newTableBytes / 1048576.0,
        $maxNewBytes
    );
    capCheck(
        $newTotalRows === $origTotalRows && $missingUids === 0 && $maxNewBytes <= Repository::F01_RECEIPT_MAX_BYTES && $newTableBytes < $origTableBytes,
        '12.1: CAP-003 converte legadas v1 -> v2 preservando 100% dos registros/UIDs e reduzindo espaço transitório'
    );

    // Troca atômica + teste de reversão ANTES do DROP TABLE + reaplicação + DROP + restauração do nome da FK
    $pdo->exec('RENAME TABLE rumo10_f01_respostas TO rumo10_f01_respostas_old, rumo10_f01_respostas_new TO rumo10_f01_respostas');
    // Reversão atômica antes do DROP
    $pdo->exec('RENAME TABLE rumo10_f01_respostas TO rumo10_f01_respostas_failed, rumo10_f01_respostas_old TO rumo10_f01_respostas');
    $revertedV1Count = (int)$pdo->query('SELECT COUNT(*) FROM rumo10_f01_respostas WHERE contract_version = 1')->fetchColumn();
    capCheck($revertedV1Count >= 20, '12.2: Reversão atômica antes do DROP restaura integralmente a tabela original');

    // Reaplicar troca definitiva, remover _old e restaurar nome canônico da FK
    $pdo->exec('RENAME TABLE rumo10_f01_respostas TO rumo10_f01_respostas_old, rumo10_f01_respostas_failed TO rumo10_f01_respostas');
    $pdo->exec('DROP TABLE rumo10_f01_respostas_old');
    $pdo->exec('ALTER TABLE rumo10_f01_respostas DROP FOREIGN KEY fk_f01_respostas_carreira_cap003, ADD CONSTRAINT fk_f01_respostas_carreira FOREIGN KEY (carreira_id) REFERENCES rumo10_carreiras(id) ON DELETE CASCADE');

    // Validar compatibilidade real com DatabaseSchemaValidator do Publisher G3
    require_once dirname(__DIR__) . '/publisher/lib/DatabaseSchemaValidator.php';
    $schemaReport = \Rumo\Publisher\DatabaseSchemaValidator::validate($pdo, null, ['009']);
    $ukExists = (int)$pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rumo10_f01_respostas' AND INDEX_NAME = 'uk_f01_respostas_command'")->fetchColumn();
    $fkExists = (int)$pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rumo10_f01_respostas' AND CONSTRAINT_NAME = 'fk_f01_respostas_carreira' AND CONSTRAINT_TYPE = 'FOREIGN KEY'")->fetchColumn();
    $migratedSample = $repo->findCommandResponse($benchCareerId, $v1MigratedKeys[0]);
    capCheck(
        ($schemaReport['ok'] ?? false) === true
        && (int)($schemaReport['table_count'] ?? 0) === (int)($schemaReport['expected_table_count'] ?? -1)
        && $ukExists > 0
        && $fkExists > 0
        && is_array($migratedSample)
        && ($migratedSample['replay_mode'] ?? '') === Repository::F01_REPLAY_MODE_MIGRATED,
        '12.3: Pós-troca CAP-003 passa integralmente no DatabaseSchemaValidator G3 (uk_f01_respostas_command + fk_f01_respostas_carreira)'
    );
} finally {
    Repository::$testPostProcessHook = null;
    Repository::$testPreResponseHook = null;
    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
}

echo "\n=======================================================\n";
echo "RESULTADO R10-DB-CAP-002: {$pass} PASS | {$fail} FAIL\n";
echo "=======================================================\n";
exit($fail > 0 ? 1 : 0);
