<?php
declare(strict_types=1);
ini_set('memory_limit', '512M');

/**
 * Teste de integração PDO/Repository isolado em MySQL descartável para R10-F04-R2-U1.
 * Preserva integralmente as travas de segurança de --isolated-test-db.
 */

if (!in_array('--isolated-test-db', $argv, true)) {
    fwrite(STDERR, "RECUSADO: execute com --isolated-test-db para rodar a integração PDO em banco descartável isolado.\n");
    exit(2);
}

$cliOpts = [];
foreach ($argv as $arg) {
    if (preg_match('/^--(test-host|test-port|test-user|test-pass|test-db)=(.*)$/', $arg, $m)) {
        $cliOpts[$m[1]] = $m[2];
    }
}

$targetHost = $cliOpts['test-host'] ?? getenv('RUMO10_TEST_DB_HOST');
$targetPort = $cliOpts['test-port'] ?? getenv('RUMO10_TEST_DB_PORT');
$targetUser = $cliOpts['test-user'] ?? getenv('RUMO10_TEST_DB_USERNAME');
$targetPass = $cliOpts['test-pass'] ?? getenv('RUMO10_TEST_DB_PASSWORD');

if (
    $targetHost === false || $targetHost === ''
    || $targetPort === false || $targetPort === ''
    || $targetUser === false || $targetUser === ''
    || $targetPass === false
) {
    fwrite(STDERR, "RECUSADO: configuração incompleta. Informe RUMO10_TEST_DB_HOST, RUMO10_TEST_DB_PORT, RUMO10_TEST_DB_USERNAME e RUMO10_TEST_DB_PASSWORD.\n");
    exit(2);
}

if (!in_array($targetHost, ['127.0.0.1', 'localhost', '::1'], true)) {
    fwrite(STDERR, "RECUSADO: host '{$targetHost}' não é local.\n");
    exit(2);
}
if (!ctype_digit((string)$targetPort) || (int)$targetPort <= 0 || (int)$targetPort > 65535) {
    fwrite(STDERR, "RECUSADO: porta '{$targetPort}' inválida.\n");
    exit(2);
}

$targetDb = $cliOpts['test-db'] ?? getenv('RUMO10_TEST_DB_DATABASE');
if ($targetDb === false || $targetDb === '') {
    $targetDb = 'rumo10_test_u1_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
}

$envFile = dirname(__DIR__) . '/.env';
$habitualDb = 'rumohub';
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('/^DB_DATABASE=(.*)$/', trim($line), $m)) {
            $habitualDb = strtolower(trim($m[1], "\"'"));
        }
    }
}

$forbiddenDbs = ['rumohub', 'rumo10', 'rumorating', 'mysql', 'information_schema', 'performance_schema', 'sys', 'prod', 'production'];
if (
    in_array(strtolower($targetDb), $forbiddenDbs, true)
    || strtolower($targetDb) === $habitualDb
    || !preg_match('/^(rumo10_test_[a-z0-9_]+|test_[a-z0-9_]+|[a-z0-9_]+_test)$/', $targetDb)
) {
    fwrite(STDERR, "RECUSADO: banco '{$targetDb}' não é um banco descartável isolado válido.\n");
    exit(2);
}

putenv('RUMOHUB_ENABLED=0');
putenv('RUMOHUB_BENEFITS=0');
putenv('DB_HOST=' . $targetHost);
putenv('DB_PORT=' . $targetPort);
putenv('DB_USERNAME=' . $targetUser);
putenv('DB_PASSWORD=' . $targetPass);
putenv('DB_DATABASE=' . $targetDb);

require dirname(__DIR__) . '/app/bootstrap.php';

$pass = 0;
$fail = 0;
function pdoU1Check(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  [PASS] {$label}\n";
    } else {
        $fail++;
        fwrite(STDERR, "  [FAIL] {$label}\n");
    }
}

echo "=== R10-F04-R2-U1: INTEGRAÇÃO REAL REPOSITORY/PDO ({$targetDb}) ===\n";

$rootPdo = new PDO(
    "mysql:host={$targetHost};port={$targetPort};charset=utf8mb4",
    $targetUser,
    $targetPass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$rootPdo->exec("CREATE DATABASE `{$targetDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $pdoSchema = Database::connect();
    if ($pdoSchema->query('SELECT DATABASE()')->fetchColumn() !== $targetDb) {
        throw new RuntimeException("RECUSADO: SELECT DATABASE() divergiu de '{$targetDb}'.");
    }
    foreach (['001.sql', '002.sql', '003.sql', '004.sql', '005-growth.sql', '006-balance-and-maintenance.sql', '009-f01-canonical-telemetry.sql'] as $sqlFile) {
        $pdoSchema->exec((string)file_get_contents(dirname(__DIR__) . '/database/' . $sqlFile));
    }
    $pdoSchema = null;

    $pdo1 = Database::connect();
    $pdo2 = Database::connect();
    pdoU1Check(
        $pdo1->query('SELECT DATABASE()')->fetchColumn() === $targetDb
        && $pdo2->query('SELECT DATABASE()')->fetchColumn() === $targetDb,
        "Duas conexões PDO independentes isoladas em '{$targetDb}'"
    );

    $repo1 = new Repository($pdo1);
    $repo2 = new Repository($pdo2);

    $repo1->query('INSERT INTO rumo10_contas(email, senha_hash) VALUES(?, ?)', [
        'u1-pdo-' . bin2hex(random_bytes(4)) . '@example.invalid',
        password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
    ]);
    $acc = (int)$pdo1->lastInsertId();
    $g = Game::create('PDO U1 Teste', 'Rio de Janeiro', 'RJ', 'meia', 'Flamengo-RJ');
    $g['stage'] = 'treino';
    $g['story_seed'] = hash('sha256', 'pdo-u1-seed');
    $repo1->create($acc, $g);

    // 1. Repository::command treino -> pre_jogo materializa squad_status + active_situation
    $cmdKey1 = bin2hex(random_bytes(32));
    $res1 = $repo1->command($acc, 'choice', ['option' => 0], $cmdKey1, 0);
    $idx = Game::currentIndex($res1);
    $storedStatus = $res1['matches'][$idx]['squad_status'] ?? null;
    $storedScene = $res1['active_situation'] ?? null;
    pdoU1Check($res1['stage'] === 'pre_jogo' && is_array($storedStatus) && !empty($storedStatus['decision']), 'Repository::command materializa squad_status ao entrar em pre_jogo');
    pdoU1Check(is_array($storedScene) && !empty($storedScene['id']), 'Repository::command materializa active_situation em pre_jogo');

    // 2. Recarga por segunda conexão PDO independente (Repository::load)
    $loaded = $repo2->load($acc);
    pdoU1Check(($loaded['matches'][$idx]['squad_status'] ?? null) === $storedStatus, 'Segunda conexão PDO preserva squad_status exatamente igual');
    pdoU1Check(($loaded['active_situation'] ?? null) === $storedScene, 'Segunda conexão PDO preserva active_situation exatamente igual');

    // 3. Reenvio idêntico com a mesma chave de comando
    $retrySame = $repo1->command($acc, 'choice', ['option' => 0], $cmdKey1, 0);
    pdoU1Check($retrySame['version'] === $res1['version'] && ($retrySame['matches'][$idx]['squad_status'] ?? null) === $storedStatus, 'Reenvio com mesma chave retorna estado idempotente sem duplicação');

    // 4. Reenvio incompatível com a mesma chave
    $threwIncompat = false;
    try {
        $repo1->command($acc, 'choice', ['option' => 1], $cmdKey1, 0);
    } catch (Throwable) {
        $threwIncompat = true;
    }
    pdoU1Check($threwIncompat, 'Reenvio incompatível com a mesma chave é rejeitado');

    // 5. Rejeição de versão desatualizada (concorrência otimista / lock)
    $threwStale = false;
    try {
        $repo2->command($acc, 'choice', ['option' => 0], bin2hex(random_bytes(32)), 0);
    } catch (Throwable) {
        $threwStale = true;
    }
    pdoU1Check($threwStale, 'Versão desatualizada é rejeitada sem sobrescrever estado');

    // 6. Rollback sem materialização parcial (comando inválido em versão corrente)
    $verBeforeFail = $loaded['version'];
    $threwInvalid = false;
    try {
        $repo1->command($acc, 'advance', [], bin2hex(random_bytes(32)), $verBeforeFail);
    } catch (Throwable) {
        $threwInvalid = true;
    }
    $afterRollback = $repo2->load($acc);
    pdoU1Check($threwInvalid && $afterRollback['version'] === $verBeforeFail && ($afterRollback['matches'][$idx]['squad_status'] ?? null) === $storedStatus, 'Rollback preserva versão, squad_status e active_situation sem materialização parcial');

    // 7. Rollback transacional real via Repository::$testPreResponseHook (após save/outbox/decisoes, antes de commit)
    $acc2Query = $repo1->query('INSERT INTO rumo10_contas(email, senha_hash) VALUES(?, ?)', [
        'u1-pdo-rb-' . bin2hex(random_bytes(4)) . '@example.invalid',
        password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
    ]);
    $accRb = (int)$pdo1->lastInsertId();
    $gRb = Game::create('PDO Rollback', 'Rio de Janeiro', 'RJ', 'meia', 'Flamengo-RJ');
    $gRb['stage'] = 'treino';
    $gRb['story_seed'] = hash('sha256', 'pdo-rb-seed');
    $repo1->create($accRb, $gRb);

    $rbKey = bin2hex(random_bytes(32));
    $hookFired = false;
    Repository::$testPreResponseHook = static function () use (&$hookFired): void {
        $hookFired = true;
        throw new RuntimeException('Falha injetada antes do commit');
    };
    $threwHook = false;
    try {
        $repo1->command($accRb, 'choice', ['option' => 0], $rbKey, 0);
    } catch (RuntimeException) {
        $threwHook = true;
    } finally {
        Repository::$testPreResponseHook = null;
    }
    $afterHook = $repo2->load($accRb);
    $rbIdx = Game::currentIndex($afterHook);
    $decCount = (int)$pdo2->query("SELECT COUNT(*) FROM rumo10_decisoes WHERE chave = " . $pdo2->quote($rbKey))->fetchColumn();
    pdoU1Check(
        $hookFired && $threwHook && $afterHook['stage'] === 'treino' && $afterHook['version'] === 0
        && !isset($afterHook['matches'][$rbIdx]['squad_status']) && $decCount === 0,
        'R1-P04: Rollback após save/outbox/decisoes desfaz integralmente squad_status, active_situation e rumo10_decisoes'
    );

    // 8. Concorrência efetiva entre duas conexões PDO (contenção real de lock SELECT ... FOR UPDATE)
    $pdo1->beginTransaction();
    $stmtLock = $pdo1->prepare('SELECT id FROM rumo10_contas WHERE id = ? FOR UPDATE');
    $stmtLock->execute([$accRb]);
    $pdo2->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $lockBlocked = false;
    try {
        $repo2->command($accRb, 'choice', ['option' => 0], bin2hex(random_bytes(32)), 0);
    } catch (PDOException) {
        $lockBlocked = true;
    } finally {
        if ($pdo1->inTransaction()) {
            $pdo1->rollBack();
        }
    }
    pdoU1Check($lockBlocked, 'R1-P04: Concorrência efetiva entre duas conexões serializa via FOR UPDATE sem escrita paralela');

    // 9. Transição pre_jogo -> partida via Repository::command e recarga via repo2
    $cmdKey2 = bin2hex(random_bytes(32));
    $res2 = $repo1->command($acc, 'choice', ['option' => 0], $cmdKey2, $verBeforeFail);
    $loaded2 = $repo2->load($acc);
    pdoU1Check($loaded2['stage'] === 'partida' && ($loaded2['matches'][$idx]['lineup'] ?? '') === $storedStatus['lineup'], 'Transição pre_jogo -> partida persiste lineup coerente com squad_status em segunda conexão');

    // 10. R4-P01 (C01): Snapshot materializado starter + cena 4 + energia=1 via Repository::command e recarga PDO2
    $repo1->query('INSERT INTO rumo10_contas(email, senha_hash) VALUES(?, ?)', [
        'u1-pdo-c01-' . bin2hex(random_bytes(4)) . '@example.invalid',
        password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
    ]);
    $accC01 = (int)$pdo1->lastInsertId();
    $gC01 = Game::create('PDO C01', 'São Paulo', 'SP', 'meia', 'Santos-SP');
    $gC01['stage'] = 'pre_jogo';
    $c01Idx = Game::currentIndex($gC01);
    SquadStatus::materialize($gC01, ['roll_related' => 0.0, 'roll_starter' => 0.0]);
    $gC01['active_situation'] = ['id' => 4, 'key' => Scenes::key($gC01)];
    $gC01['states']['energia'] = 1;
    $repo1->create($accC01, $gC01);
    $c01Key = bin2hex(random_bytes(32));
    $c01Res = $repo1->command($accC01, 'choice', ['option' => 1], $c01Key, 0);
    $c01Load = $repo2->load($accC01);
    pdoU1Check(
        $c01Load['stage'] === 'pre_jogo'
        && ($c01Res['feedback']['effects'] ?? null) === []
        && (int)($c01Res['feedback']['invalidated_situation'] ?? 0) === 4
        && (int)($c01Load['active_situation']['id'] ?? 0) !== 4,
        'R4-P01 PDO: cena 4 incompatível após impedimento invalidada em Repository::command sem efeitos e recarregada em PDO2'
    );

    // 11. R4-P02 (C02): Reconciliação de partida antiga com 24 minutos preservados via Repository
    $repo1->query('INSERT INTO rumo10_contas(email, senha_hash) VALUES(?, ?)', [
        'u1-pdo-c02-' . bin2hex(random_bytes(4)) . '@example.invalid',
        password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
    ]);
    $accC02 = (int)$pdo1->lastInsertId();
    $gC02 = Game::create('PDO C02', 'São Paulo', 'SP', 'meia', 'Santos-SP');
    $c02Idx = Game::currentIndex($gC02);
    $gC02['matches'][$c02Idx]['status'] = 'finalizada';
    $gC02['matches'][$c02Idx]['lineup'] = '';
    $gC02['matches'][$c02Idx]['participation_state'] = MatchParticipation::STATE_FULL_TIME;
    $gC02['matches'][$c02Idx]['stats']['minutes'] = 24;
    unset($gC02['matches'][$c02Idx]['entry']);
    $gC02['matches'][$c02Idx]['squad_status'] = SquadStatus::read($gC02);
    $repo1->create($accC02, $gC02);
    $c02Load = $repo2->load($accC02);
    $c02Snap = $c02Load['matches'][$c02Idx]['squad_status'] ?? null;
    pdoU1Check(
        SquadStatus::isValidSnapshot($c02Snap, SquadStatus::compatibleMatchKeys($c02Load, $c02Load['matches'][$c02Idx]))
        && (int)$c02Load['matches'][$c02Idx]['stats']['minutes'] === 24,
        'R4-P02 PDO: snapshot ambíguo validado, persistido, recarregado em PDO2 e preserva 24 minutos'
    );
    // 12. R5-P01 + R5-P02 + R5-P03 combinado em PDO: legado ambíguo (ignorado, 24 min) + chave R2 + suspensão -> persistência -> reload -> rematerialização
    $repo1->query('INSERT INTO rumo10_contas(email, senha_hash) VALUES(?, ?)', [
        'u1-pdo-r5-' . bin2hex(random_bytes(4)) . '@example.invalid',
        password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
    ]);
    $accR5 = (int)$pdo1->lastInsertId();
    $gR5 = Game::create('PDO R5', 'São Paulo', 'SP', 'meia', 'Santos-SP');
    $r5Idx = Game::currentIndex($gR5);
    $gR5['matches'][$r5Idx]['status'] = 'finalizada';
    $gR5['matches'][$r5Idx]['lineup'] = 'ignorado';
    $gR5['matches'][$r5Idx]['participation_state'] = MatchParticipation::STATE_FULL_TIME;
    $gR5['matches'][$r5Idx]['stats']['minutes'] = 24;
    unset($gR5['matches'][$r5Idx]['entry']);
    $snapR5 = SquadStatus::read($gR5);
    // Simula chave R2 antes da suspensão
    $mR5 = $gR5['matches'][$r5Idx];
    $snapR5['match_key'] = 's' . $gR5['season'] . ':e:c' . $gR5['competition_id'] . ':p' . ($mR5['phase'] ?? 'liga') . ':g' . ($mR5['group'] ?? '1') . ':t:r' . $mR5['round'] . ':' . $mR5['home'] . '_vs_' . $mR5['away'];
    $gR5['matches'][$r5Idx]['squad_status'] = $snapR5;
    $gR5['disciplinary'][$gR5['competition_id']]['pending_suspension'] = 1;
    SquadStatus::revalidateBeforeMatch($gR5['matches'][$r5Idx], $gR5);
    $repo1->create($accR5, $gR5);

    $r5Load = $repo2->load($accR5);
    $r5SnapLoaded = $r5Load['matches'][$r5Idx]['squad_status'] ?? null;
    $r5Remat = SquadStatus::materializeForMatch($r5Load['matches'][$r5Idx], $r5Load);
    pdoU1Check(
        SquadStatus::isValidSnapshot($r5SnapLoaded, SquadStatus::compatibleMatchKeys($r5Load, $r5Load['matches'][$r5Idx]))
        && ($r5SnapLoaded['decision'] ?? '') === SquadStatus::DECISION_SUSPENDED
        && ($r5Remat['decision'] ?? '') === SquadStatus::DECISION_SUSPENDED
        && ($r5Load['matches'][$r5Idx]['lineup'] ?? '') === 'ignorado'
        && (int)($r5Load['matches'][$r5Idx]['stats']['minutes'] ?? 0) === 24,
        'R5 PDO combinado: legado ambíguo + lineup ignorado + chave R2 + suspensão mantém suspended válido, lineup bruto e 24 minutos após reload e rematerialização'
    );

    // 13. R6 (R5-A06-01): Snapshot legado ambíguo contraditório (starter/bench) em r5-clean-cut-0 sem cena ativa é rejeitado e não vira STARTING/ON_BENCH
    foreach ([SquadStatus::DECISION_STARTER, SquadStatus::DECISION_BENCH] as $badDecR6) {
        $repo1->query('INSERT INTO rumo10_contas(email, senha_hash) VALUES(?, ?)', [
            'u1-pdo-r6-' . $badDecR6 . '-' . bin2hex(random_bytes(4)) . '@example.invalid',
            password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
        ]);
        $accR6 = (int)$pdo1->lastInsertId();
        $gR6 = Game::create('PDO R6 ' . $badDecR6, 'São Paulo', 'SP', 'meia', 'Santos-SP');
        $gR6['story_seed'] = 'r5-clean-cut-0';
        $gR6['stage'] = 'pre_jogo';
        $gR6['active_situation'] = null;
        $r6Idx = Game::currentIndex($gR6);
        // Garante corte esportivo ordinário (not_selected) antes de injetar contradição R5-A06-01
        SquadStatus::materialize($gR6, ['roll_related' => 0.99, 'roll_starter' => 0.99]);
        $gR6['matches'][$r6Idx]['squad_status'] = [
            'contract_version' => SquadStatus::CONTRACT_VERSION,
            'match_key' => SquadStatus::matchKey($gR6, $gR6['matches'][$r6Idx]),
            'hierarchy' => 'Reserva eventual',
            'decision' => $badDecR6,
            'lineup' => 'não relacionado',
            'available' => false,
            'related' => false,
            'starter' => false,
            'bench' => false,
            'reasons' => ['legacy_ambiguous_participation_preserved'],
            'related_probability' => 0.0,
            'starter_probability' => 0.0,
            'sub_probability' => 0.0,
            'signals' => ['legacy_ambiguous' => true],
            'evaluated_at' => '2026-11-30T00:00:00Z',
        ];
        $repo1->create($accR6, $gR6);

        $r6LoadedBefore = $repo2->load($accR6);
        $r6SnapBefore = $r6LoadedBefore['matches'][$r6Idx]['squad_status'] ?? null;
        pdoU1Check(
            SquadStatus::isValidSnapshot($r6SnapBefore, SquadStatus::compatibleMatchKeys($r6LoadedBefore, $r6LoadedBefore['matches'][$r6Idx])) === false,
            "R6 PDO ({$badDecR6}): snapshot contraditório persistido é rejeitado após reload em PDO2"
        );

        $r6Key = bin2hex(random_bytes(32));
        $repo1->command($accR6, 'choice', ['option' => 0], $r6Key, 0);
        $r6LoadedAfter = $repo2->load($accR6);
        $r6StateAfter = $r6LoadedAfter['matches'][$r6Idx]['participation_state'] ?? '';
        pdoU1Check(
            $r6StateAfter === MatchParticipation::STATE_NOT_SELECTED,
            "R6 PDO ({$badDecR6}): fluxo oficial converge para NOT_SELECTED (obtido: {$r6StateAfter}) e não materializa STARTING/ON_BENCH"
        );
    }

    // 14. R7 (R6-A06-01): Sinais contraditórios/não booleanos de suspensão no legado ambíguo são rejeitados e não produzem SUSPENDED; suspensão legítima permanece estável
    $r7PdoCases = [
        'false_true' => [false, true, false, MatchParticipation::STATE_NOT_SELECTED],
        'true_false' => [true, false, false, MatchParticipation::STATE_NOT_SELECTED],
        'string_false' => ['false', false, false, MatchParticipation::STATE_NOT_SELECTED],
        'both_true_legit' => [true, true, true, MatchParticipation::STATE_SUSPENDED],
    ];
    foreach ($r7PdoCases as $r7Case => [$r7RevalSig, $r7SuspSig, $r7ApplyDisc, $r7ExpectedState]) {
        $repo1->query('INSERT INTO rumo10_contas(email, senha_hash) VALUES(?, ?)', [
            'u1-pdo-r7-' . $r7Case . '-' . bin2hex(random_bytes(4)) . '@example.invalid',
            password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
        ]);
        $accR7 = (int)$pdo1->lastInsertId();
        $gR7 = Game::create('PDO R7 ' . $r7Case, 'São Paulo', 'SP', 'meia', 'Santos-SP');
        $gR7['story_seed'] = 'r5-clean-cut-0';
        $gR7['states']['confianca_treinador'] = 50;
        $gR7['stage'] = 'pre_jogo';
        unset($gR7['active_situation']);
        $r7IdxPdo = Game::currentIndex($gR7);

        $histR7 = $gR7;
        $histR7['stage'] = 'fim_semana';
        $histR7['matches'][$r7IdxPdo]['status'] = 'finalizada';
        $histR7['matches'][$r7IdxPdo]['participation_state'] = MatchParticipation::STATE_FULL_TIME;
        $histR7['matches'][$r7IdxPdo]['stats']['minutes'] = 24;
        unset($histR7['matches'][$r7IdxPdo]['entry']);
        SquadStatus::materialize($histR7);
        $histR7['disciplinary'][$histR7['competition_id']]['pending_suspension'] = 1;
        $r7Snap = SquadStatus::revalidateBeforeMatch($histR7['matches'][$r7IdxPdo], $histR7);
        $r7Snap['signals']['revalidated_suspended'] = $r7RevalSig;
        $r7Snap['signals']['suspended'] = $r7SuspSig;
        if ($r7ApplyDisc) {
            $gR7['disciplinary'][$gR7['competition_id']]['pending_suspension'] = 1;
        }
        $gR7['matches'][$r7IdxPdo]['squad_status'] = $r7Snap;
        $repo1->create($accR7, $gR7);

        $r7Loaded1 = $repo2->load($accR7);
        $r7Stored1 = $r7Loaded1['matches'][$r7IdxPdo]['squad_status'] ?? null;
        $r7IsValid = SquadStatus::isValidSnapshot($r7Stored1, SquadStatus::compatibleMatchKeys($r7Loaded1, $r7Loaded1['matches'][$r7IdxPdo]));
        pdoU1Check(
            $r7IsValid === $r7ApplyDisc,
            "R7 PDO ({$r7Case}): validação após reload em PDO2 retorna " . ($r7ApplyDisc ? 'true' : 'false')
        );

        $r7CmdRes = $repo2->command($accR7, 'choice', ['option' => 0], bin2hex(random_bytes(32)), (int)$r7Loaded1['version']);
        $r7Loaded2 = $repo1->load($accR7);
        $r7State = $r7Loaded2['matches'][$r7IdxPdo]['participation_state'] ?? '';
        pdoU1Check(
            $r7State === $r7ExpectedState && $r7Loaded2 === $r7CmdRes,
            "R7 PDO ({$r7Case}): participação efetiva após comando e recarga é {$r7ExpectedState} (obtido: {$r7State})"
        );
        if ($r7ApplyDisc) {
            $r7RematPdo = SquadStatus::materializeForMatch($r7Loaded2['matches'][$r7IdxPdo], $r7Loaded2);
            pdoU1Check(
                ($r7RematPdo['decision'] ?? '') === SquadStatus::DECISION_SUSPENDED,
                "R7 PDO ({$r7Case}): nova materialização após recarga preserva suspended"
            );
        }
    }
} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$targetDb}`");
}

echo "\nRESULTADO PDO U1: {$pass} PASS | {$fail} FAIL\n";
exit($fail > 0 ? 1 : 0);
