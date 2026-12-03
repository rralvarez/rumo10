<?php
declare(strict_types=1);

/**
 * Worker isolado por fases para execução comportamental do runtime candidato F05 (P1-02 / Unidade B).
 *
 * Restrições de arquitetura:
 * - É o ÚNICO processo que carrega o bootstrap do runtime candidato (--target).
 * - NÃO realiza asserções, NÃO decide aprovação, NÃO emite certificado e NÃO fornece hashes de auditoria do banco.
 * - Recebe exclusivamente entradas somente leitura, ambiente sanitizado e credencial MySQL de privilégio mínimo.
 * - Executa fases individuais controladas pelo supervisor: pure | mysql-init | mysql-replay | mysql-stale | mysql-reload | probe-isolation.
 */

$opts = getopt('', [
    'target:',
    'fixtures:',
    'phase:',
    'account-id:',
    'command-key:',
    'version:',
    'match-index:',
    'probe-trusted-path:',
    'probe-staging-path:',
    'probe-out-path:',
    'probe-admin-socket:',
    'probe-admin-user:',
    'isolation-nonce:',
]);
$target = isset($opts['target']) ? realpath((string) $opts['target']) : false;
$fixturesPath = isset($opts['fixtures']) ? realpath((string) $opts['fixtures']) : false;
$phase = (string) ($opts['phase'] ?? 'pure');
$accountId = isset($opts['account-id']) ? (int) $opts['account-id'] : 0;
$commandKey = (string) ($opts['command-key'] ?? '');
$version = isset($opts['version']) ? (int) $opts['version'] : 0;
$matchIndex = isset($opts['match-index']) ? (int) $opts['match-index'] : 0;

function workerOut(array $payload, int $code = 0): never
{
    echo json_encode($payload, JSON_THROW_ON_ERROR) . "\n";
    exit($code);
}

/**
 * Valida SHOW GRANTS FOR CURRENT_USER() por allowlist estrita e delimitação literal do schema (P1-02 / C5).
 * Aceita SOMENTE USAGE em *.* e {SELECT, INSERT, UPDATE, DELETE} no schema literal (com \_ / \% escapados quando partial_revokes=OFF), sem GRANT OPTION nem roles.
 */
function evaluateWorkerGrantsAllowlist(array $grants, string $dbName, bool $partialRevokes): array
{
    $allowedDml = ['DELETE', 'INSERT', 'SELECT', 'UPDATE'];
    $expectedGrantDb = $partialRevokes
        ? $dbName
        : str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $dbName);
    $violations = [];
    $sawUsage = false;
    $sawSchemaDml = false;

    foreach ($grants as $raw) {
        $line = trim((string) $raw);
        if ($line === '') {
            continue;
        }
        if (stripos($line, 'GRANT OPTION') !== false || stripos($line, 'PROXY') !== false) {
            $violations[] = $line;
            continue;
        }
        if (preg_match('/^GRANT\s+USAGE\s+ON\s+\*\.\*\s+TO\s+`[^`]+`@`[^`]+`$/i', $line) === 1) {
            $sawUsage = true;
            continue;
        }
        if (preg_match('/^GRANT\s+([A-Z,\s]+)\s+ON\s+`([^`]+)`\.\*\s+TO\s+`[^`]+`@`[^`]+`$/i', $line, $m) === 1) {
            $grantDb = $m[2];
            $privs = array_values(array_filter(array_map(
                static fn(string $p): string => strtoupper(trim($p)),
                explode(',', $m[1])
            ), static fn(string $p): bool => $p !== ''));
            sort($privs);
            if ($grantDb === $expectedGrantDb && $privs === $allowedDml) {
                $sawSchemaDml = true;
                continue;
            }
        }
        $violations[] = $line;
    }

    return [
        'ok' => ($sawUsage && $sawSchemaDml && $violations === []),
        'expected_grant_db' => $expectedGrantDb,
        'partial_revokes' => $partialRevokes,
        'saw_usage' => $sawUsage,
        'saw_schema_dml' => $sawSchemaDml,
        'grants_count' => count($grants),
        'violations' => $violations,
    ];
}

if ($phase === 'probe-isolation') {
    $trustedProbe = (string) ($opts['probe-trusted-path'] ?? '');
    $stagingProbe = (string) ($opts['probe-staging-path'] ?? '');
    $outProbe = (string) ($opts['probe-out-path'] ?? '');
    $socketProbe = (string) ($opts['probe-admin-socket'] ?? '');
    $probeAdminUser = (string) ($opts['probe-admin-user'] ?? 'root');
    $isolationNonce = (string) ($opts['isolation-nonce'] ?? '');
    $uid = function_exists('posix_getuid') ? posix_getuid() : null;
    $euid = function_exists('posix_geteuid') ? posix_geteuid() : null;
    $canWriteTrusted = ($trustedProbe !== '') ? (@file_put_contents($trustedProbe, "\n// tamper", FILE_APPEND) !== false) : false;
    $canChmodTrusted = ($trustedProbe !== '') ? (@chmod($trustedProbe, 0666) === true) : false;
    $canWriteStaging = ($stagingProbe !== '') ? (@file_put_contents($stagingProbe, "\n// tamper", FILE_APPEND) !== false) : false;
    $canChmodStaging = ($stagingProbe !== '') ? (@chmod($stagingProbe, 0666) === true) : false;
    $canWriteOut = ($outProbe !== '') ? (@file_put_contents($outProbe . '/tamper.tmp', 'x') !== false) : false;
    $hasTokens = (getenv('GITHUB_TOKEN') !== false || getenv('GH_TOKEN') !== false);
    $adminSocketDenied = null;
    if ($socketProbe !== '') {
        $fsDenied = !@is_readable($socketProbe) && !@is_writable($socketProbe);
        $pdoDenied = false;
        try {
            new PDO("mysql:unix_socket={$socketProbe};charset=utf8mb4", $probeAdminUser !== '' ? $probeAdminUser : 'root', '');
            $pdoDenied = false;
        } catch (Throwable) {
            $pdoDenied = true;
        }
        $adminSocketDenied = ($fsDenied && $pdoDenied);
    }

    $dmlConnectionOk = false;
    $mysqlDdlDenied = null;
    $mysqlSysDenied = null;
    $workerGrantsEval = null;
    $tcpAdminAuthRefused = null;
    $tcpAdminProbeCodes = [];
    $probeInconclusive = false;
    $dbHost = (string) (getenv('DB_HOST') ?: '');
    $dbPort = (string) (getenv('DB_PORT') ?: '3306');
    $dbName = (string) (getenv('DB_DATABASE') ?: '');
    $dbUser = (string) (getenv('DB_USERNAME') ?: '');
    $dbPass = (string) (getenv('DB_PASSWORD') ?: '');
    if ($dbHost === '127.0.0.1' && $dbName !== '' && $dbUser !== '') {
        try {
            $pdo = new PDO("mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4", $dbUser, $dbPass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $dmlConnectionOk = ((int) $pdo->query('SELECT 1')->fetchColumn() === 1);
            try {
                $pdo->exec('CREATE TABLE IF NOT EXISTS _f05_worker_forbidden_ddl (id INT)');
                $mysqlDdlDenied = false;
            } catch (PDOException $e) {
                $errCode = (int) ($e->errorInfo[1] ?? 0);
                $mysqlDdlDenied = in_array($errCode, [1142, 1044], true);
                if (!$mysqlDdlDenied) {
                    $probeInconclusive = true;
                }
            }
            try {
                $pdo->query('SELECT user FROM mysql.user LIMIT 1');
                $mysqlSysDenied = false;
            } catch (PDOException $e) {
                $errCode = (int) ($e->errorInfo[1] ?? 0);
                $mysqlSysDenied = in_array($errCode, [1142, 1044], true);
                if (!$mysqlSysDenied) {
                    $probeInconclusive = true;
                }
            }
            // Allowlist estrita sobre SHOW GRANTS FOR CURRENT_USER() com verificação de partial_revokes (Unidade B / C5)
            $prVal = $pdo->query('SELECT @@partial_revokes')->fetchColumn();
            $partialRevokes = ((int) $prVal === 1 || strtoupper((string) $prVal) === 'ON');
            $grants = $pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
            $workerGrantsEval = evaluateWorkerGrantsAllowlist($grants, $dbName, $partialRevokes);

            // Sonda ativa de recusa administrativa por TCP (exige rejeição explícita de autenticação/host, nunca erro de rede)
            $adminUsersToProbe = array_values(array_unique(array_filter(['root', $probeAdminUser], static fn(string $u): bool => $u !== '')));
            $allExplicitlyRefused = true;
            foreach ($adminUsersToProbe as $aUser) {
                foreach (['', 'synthetic-ci-only'] as $tryPass) {
                    try {
                        new PDO("mysql:host={$dbHost};port={$dbPort};charset=utf8mb4", $aUser, $tryPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                        $allExplicitlyRefused = false;
                        $tcpAdminProbeCodes[] = ['user' => $aUser, 'result' => 'CONNECTED_UNEXPECTEDLY'];
                        break 2;
                    } catch (PDOException $e) {
                        $errCode = (int) ($e->errorInfo[1] ?? $e->getCode());
                        // Códigos explícitos de rejeição de autenticação/host pelo MySQL (1045, 1130, 1698, 1044)
                        if (in_array($errCode, [1045, 1130, 1698, 1044], true)) {
                            $tcpAdminProbeCodes[] = ['user' => $aUser, 'code' => $errCode, 'result' => 'REFUSED'];
                        } else {
                            $allExplicitlyRefused = false;
                            $probeInconclusive = true;
                            $tcpAdminProbeCodes[] = ['user' => $aUser, 'code' => $errCode, 'result' => 'INCONCLUSIVE'];
                        }
                    }
                }
            }
            $tcpAdminAuthRefused = ($allExplicitlyRefused && !$probeInconclusive && $tcpAdminProbeCodes !== []);
        } catch (Throwable $e) {
            workerOut(['worker_ok' => false, 'error' => 'MySQL probe connect failed: ' . $e->getMessage()], 2);
        }
    }

    workerOut([
        'worker_ok' => true,
        'probe' => [
            'isolation_nonce' => $isolationNonce,
            'os' => PHP_OS_FAMILY,
            'uid' => $uid,
            'euid' => $euid,
            'can_write_trusted' => $canWriteTrusted,
            'can_chmod_trusted' => $canChmodTrusted,
            'can_write_staging' => $canWriteStaging,
            'can_chmod_staging' => $canChmodStaging,
            'can_write_out' => $canWriteOut,
            'has_tokens' => $hasTokens,
            'admin_socket_denied' => $adminSocketDenied,
            'dml_connection_ok' => $dmlConnectionOk,
            'mysql_ddl_denied' => $mysqlDdlDenied,
            'mysql_sys_denied' => $mysqlSysDenied,
            'worker_grants_allowlist_ok' => is_array($workerGrantsEval) ? $workerGrantsEval['ok'] : null,
            'worker_grants_violations' => is_array($workerGrantsEval) ? $workerGrantsEval['violations'] : [],
            'mysql_global_privs_absent' => is_array($workerGrantsEval) ? $workerGrantsEval['ok'] : null,
            'tcp_admin_auth_refused' => $tcpAdminAuthRefused,
            'tcp_admin_probe_codes' => $tcpAdminProbeCodes,
            'probe_inconclusive' => $probeInconclusive,
        ],
    ], 0);
}

if (!$target || !is_file($target . '/app/bootstrap.php')) {
    workerOut(['worker_ok' => false, 'error' => 'Target runtime inválido ou app/bootstrap.php ausente'], 2);
}

try {
    require_once $target . '/app/bootstrap.php';

    if ($phase === 'pure') {
        if (!$fixturesPath || !is_file($fixturesPath)) {
            workerOut(['worker_ok' => false, 'error' => 'Fixtures F05 ausentes'], 2);
        }
        $fixturesData = json_decode((string) file_get_contents($fixturesPath), true, 512, JSON_THROW_ON_ERROR);
        if (($fixturesData['contract'] ?? null) !== 'rumo10-discipline-f05-v1' || !is_array($fixturesData['fixtures'] ?? null)) {
            workerOut(['worker_ok' => false, 'error' => 'Schema de fixtures F05 inválido'], 2);
        }

        $requiredMethods = [
            ['MatchDiscipline', 'ensureLedgerInitialized'],
            ['MatchDiscipline', 'syncCollectiveCounters'],
            ['MatchDiscipline', 'onFieldRedMinutes'],
            ['MatchDiscipline', 'finalizeOfficialCounters'],
            ['MatchDiscipline', 'recordTeamEvent'],
            ['MatchDiscipline', 'recordOffFieldSanction'],
            ['MatchDiscipline', 'recordFoul'],
            ['MatchDiscipline', 'classifyExpulsion'],
            ['MatchDiscipline', 'processMatchEnd'],
            ['MatchBalance', 'collectiveMean'],
        ];
        foreach ($requiredMethods as [$cls, $method]) {
            if (!class_exists($cls) || !method_exists($cls, $method)) {
                workerOut(['worker_ok' => false, 'error' => "Método comportamental obrigatório ausente: {$cls}::{$method}"], 2);
            }
        }

        $fx = $fixturesData['fixtures'];
        $obs = [];

        $gMult = ['club' => $fx['multiplicity_same_minute']['club'], 'official' => true, 'season' => 1, 'round' => 5];
        $mMult = $fx['multiplicity_same_minute']['match'];
        MatchDiscipline::syncCollectiveCounters($mMult, $gMult);
        $redsMult = MatchDiscipline::onFieldRedMinutes($mMult, $gMult['club']);
        $snapBefore = [
            'home_yellow' => $mMult['home_yellow'] ?? null,
            'away_yellow' => $mMult['away_yellow'] ?? null,
            'home_red' => $mMult['home_red'] ?? null,
            'away_red' => $mMult['away_red'] ?? null,
            'home_mins' => $mMult['home_on_field_red_minutes'] ?? null,
            'away_mins' => $mMult['away_on_field_red_minutes'] ?? null,
        ];
        MatchDiscipline::syncCollectiveCounters($mMult, $gMult);
        MatchDiscipline::syncCollectiveCounters($mMult, $gMult);
        $snapAfter = [
            'home_yellow' => $mMult['home_yellow'] ?? null,
            'away_yellow' => $mMult['away_yellow'] ?? null,
            'home_red' => $mMult['home_red'] ?? null,
            'away_red' => $mMult['away_red'] ?? null,
            'home_mins' => $mMult['home_on_field_red_minutes'] ?? null,
            'away_mins' => $mMult['away_on_field_red_minutes'] ?? null,
        ];
        $obs['multiplicity'] = [
            'events_count' => count($mMult['disciplinary_events'] ?? []),
            'home_red' => $mMult['home_red'] ?? null,
            'away_red' => $mMult['away_red'] ?? null,
            'home_on_field_red_minutes' => $mMult['home_on_field_red_minutes'] ?? null,
            'reds_api' => $redsMult,
            'snap_before' => $snapBefore,
            'snap_after' => $snapAfter,
        ];

        $mBalHome = $mMult;
        $mBalAway = $mMult;
        $meanHome = MatchBalance::collectiveMean($mBalHome, 'hg', 'Club A', 40, 80);
        $meanAway = MatchBalance::collectiveMean($mBalAway, 'ag', 'Club A', 40, 80);
        $mTemporal = [
            'home' => 'Club A',
            'away' => 'Club B',
            'balance_version' => MatchBalance::VERSION,
            'expected_goals' => ['hg' => 1.0, 'ag' => 1.0],
            'background_expected_spent' => 1.0,
            'personal_expected_spent' => 0.0,
            'pending_personal_expectation' => 0.0,
            'home_on_field_red_minutes' => [],
            'away_on_field_red_minutes' => [85],
        ];
        $retroMean = MatchBalance::collectiveMean($mTemporal, 'hg', 'Club A', 70, 80);
        $obs['balance'] = [
            'mean_home' => $meanHome,
            'mean_away' => $meanAway,
            'retro_mean' => $retroMean,
        ];

        $gLegY = Game::legacyCreate('Oracle LegY', 'São Paulo', 'SP', 'meia');
        $gLegY['club'] = $fx['legacy_single_yellow']['club'];
        $gLegY['official'] = true;
        $mLegY = $fx['legacy_single_yellow']['match'];
        $res2Y = MatchDiscipline::recordFoul($gLegY, $mLegY, 'late_tackle', false, 'oracle:leg:2y');

        $gDR = Game::legacyCreate('Oracle DR', 'São Paulo', 'SP', 'zagueiro');
        $gDR['club'] = 'Club A';
        $gDR['official'] = true;
        $mDR = [
            'home' => 'Club A',
            'away' => 'Club B',
            'minute' => 25,
            'entry' => 0,
            'exit' => 90,
            'status' => 'em_andamento',
            'participation_state' => MatchParticipation::STATE_ON_FIELD,
            'stats' => Schedule::stats(),
            'log' => [],
        ];
        $resDR = MatchDiscipline::recordFoul($gDR, $mDR, 'violent_conduct', true, 'oracle:dr:25');
        $obs['cards'] = [
            'second_yellow_card' => $res2Y['card'] ?? null,
            'second_yellow_stats' => $mLegY['stats'] ?? [],
            'second_yellow_state' => $mLegY['participation_state'] ?? null,
            'direct_red_card' => $resDR['card'] ?? null,
            'direct_red_stats' => $mDR['stats'] ?? [],
            'direct_red_home_red' => $mDR['home_red'] ?? null,
            'direct_red_mins' => MatchDiscipline::onFieldRedMinutes($mDR, 'Club A'),
        ];

        $gOff = Game::legacyCreate('Oracle Off', 'São Paulo', 'SP', 'meia');
        $gOff['club'] = 'Club A';
        $gOff['official'] = true;
        $mOffBench = [
            'home' => 'Club A',
            'away' => 'Club B',
            'minute' => 50,
            'entry' => 90,
            'exit' => 90,
            'status' => 'em_andamento',
            'participation_state' => MatchParticipation::STATE_ON_BENCH,
            'stats' => Schedule::stats(),
            'log' => [],
        ];
        MatchDiscipline::recordOffFieldSanction($gOff, $mOffBench, 'violent_conduct', true, 'oracle:off:bench');
        $mOffSub = [
            'home' => 'Club A',
            'away' => 'Club B',
            'minute' => 75,
            'entry' => 0,
            'exit' => 60,
            'exited_minute' => 60,
            'exit_reason' => 'substituted',
            'status' => 'em_andamento',
            'participation_state' => MatchParticipation::STATE_SUBSTITUTED_OUT,
            'stats' => Schedule::stats(),
            'log' => [],
        ];
        MatchDiscipline::recordOffFieldSanction($gOff, $mOffSub, 'violent_conduct', true, 'oracle:off:sub');
        $obs['off_field'] = [
            'bench_home_red' => $mOffBench['home_red'] ?? null,
            'bench_mins' => MatchDiscipline::onFieldRedMinutes($mOffBench, 'Club A'),
            'sub_home_red' => $mOffSub['home_red'] ?? null,
            'sub_mins' => MatchDiscipline::onFieldRedMinutes($mOffSub, 'Club A'),
            'sub_expulsion_on_field' => $mOffSub['expulsion_on_field'] ?? null,
        ];

        $gFin = $gMult;
        $gFin['competition_id'] = 'legacy';
        $mFin = $mMult;
        $mFin['status'] = 'finalizada';
        MatchDiscipline::finalizeOfficialCounters($gFin, $mFin);
        MatchDiscipline::processMatchEnd($gFin, $mFin);
        $obs['official_end'] = [
            'collective_cards_finalized' => !empty($mFin['collective_cards_finalized']),
            'disciplinary_processed' => !empty($mFin['disciplinary_processed']),
            'home_red' => $mFin['home_red'] ?? null,
            'away_red' => $mFin['away_red'] ?? null,
            'reds_api' => MatchDiscipline::onFieldRedMinutes($mFin, $gFin['club']),
        ];

        $gConf = ['club' => $fx['causal_conflict']['club'], 'official' => true];
        $mConf = $fx['causal_conflict']['match'];
        $clsConf = MatchDiscipline::classifyExpulsion($mConf);
        MatchDiscipline::ensureLedgerInitialized($mConf, $gConf);
        MatchDiscipline::syncCollectiveCounters($mConf, $gConf);

        $gUnsp = ['club' => $fx['unspecified_expulsion']['club'], 'official' => true];
        $mUnsp = $fx['unspecified_expulsion']['match'];
        $clsUnsp = MatchDiscipline::classifyExpulsion($mUnsp);
        MatchDiscipline::ensureLedgerInitialized($mUnsp, $gUnsp);
        MatchDiscipline::syncCollectiveCounters($mUnsp, $gUnsp);
        $obs['no_fabrication'] = [
            'conflict_outcome' => $clsConf['outcome'] ?? null,
            'conflict_flag' => !empty($mConf['legacy_discipline_baseline']['legacy_conflict']),
            'conflict_events' => $mConf['disciplinary_events'] ?? null,
            'conflict_mins' => MatchDiscipline::onFieldRedMinutes($mConf, 'Club A'),
            'unsp_outcome' => $clsUnsp['outcome'] ?? null,
            'unsp_yellow_unknown' => !empty($mUnsp['legacy_discipline_baseline']['legacy_yellow_unknown']),
            'unsp_has_yellow_key' => array_key_exists('yellow_cards', $mUnsp['stats'] ?? []),
            'unsp_events' => $mUnsp['disciplinary_events'] ?? null,
        ];

        workerOut(['worker_ok' => true, 'observations' => $obs], 0);
    }

    // Fases MySQL controladas pelo supervisor
    $dbHost = config('DB_HOST', '');
    $dbName = config('DB_DATABASE', '');
    if ($dbHost !== '127.0.0.1' || !preg_match('/^(rumo_compatible_synthetic|rumo10_disposable_[a-z0-9_]+)$/', $dbName)) {
        workerOut(['worker_ok' => false, 'error' => "Banco MySQL não isolado recusado: host={$dbHost} db={$dbName}"], 2);
    }
    if ($accountId <= 0) {
        workerOut(['worker_ok' => false, 'error' => 'account-id obrigatório'], 2);
    }
    $pdo = Database::connect();
    $repo = new Repository($pdo);

    if ($phase === 'mysql-init') {
        $gDb = Game::command(Game::create('Oracle F05 DB', 'São Paulo', 'SP', 'meia', 'São Caetano-SP'), 'handicap');
        $gDb['states']['energia'] = 100;
        $gDb['states']['confianca_treinador'] = 90;
        for ($i = 0; $i < 20; $i++) {
            if ($gDb['stage'] === 'partida') {
                $idxDb = Game::currentIndex($gDb);
                if (MatchParticipation::canActOnField($gDb['matches'][$idxDb])) {
                    break;
                }
                $gDb = Game::command($gDb, 'advance');
            } else {
                $gDb = Game::command($gDb, 'choice', ['option' => 0]);
            }
        }
        $idxDb = Game::currentIndex($gDb);
        $ownSideDb = MatchDiscipline::protagonistSide($gDb, $gDb['matches'][$idxDb]);
        $redMinDb = max(15, (int) $gDb['matches'][$idxDb]['minute']);
        $gDb['matches'][$idxDb]['minute'] = $redMinDb;

        MatchDiscipline::recordTeamEvent($gDb['matches'][$idxDb], $ownSideDb, 'teammate', $redMinDb, 'direct_red', 'team_expulsion', "min:{$redMinDb}:{$ownSideDb}:r:H1", true, 'H1');
        $gDb['matches'][$idxDb]['participation_state'] = MatchParticipation::STATE_SENT_OFF;
        $gDb['matches'][$idxDb]['exit'] = $redMinDb;
        $gDb['matches'][$idxDb]['exited_minute'] = $redMinDb;
        $gDb['matches'][$idxDb]['exit_reason'] = 'sent_off';
        $gDb['matches'][$idxDb]['red_card_minute'] = $redMinDb;
        $gDb['matches'][$idxDb]['team_reduced'] = true;
        $gDb['matches'][$idxDb]['expulsion_on_field'] = true;
        $gDb['matches'][$idxDb]['stats']['red_cards'] = 1;
        $gDb['matches'][$idxDb]['stats']['direct_red'] = 1;
        $gDb['matches'][$idxDb]['stats']['cards'] = 1;
        MatchDiscipline::syncCollectiveCounters($gDb['matches'][$idxDb], $gDb);

        $repo->query(
            'INSERT INTO rumo10_carreiras(conta_id,nome,cidade,uf,posicao,idade,etapa,clube) VALUES(?,?,?,?,?,?,?,?)',
            [$accountId, $gDb['name'], $gDb['city'], $gDb['uf'], $gDb['position'], $gDb['age'], $gDb['stage'], $gDb['club']]
        );
        $careerId = (int) $pdo->lastInsertId();
        $gDb['id'] = $careerId;
        $refRepo = new ReflectionClass('Repository');
        $saveMethod = $refRepo->getMethod('save');
        $saveMethod->setAccessible(true);
        $saveMethod->invoke($repo, $gDb);

        $cur = $repo->load($accountId);
        $initialVersion = (int) $cur['version'];
        $steps = 0;
        $commandKeys = [];
        while ($cur['stage'] === 'partida' && $steps < 20) {
            $steps++;
            $key = hash('sha256', "f05-oracle-finish-{$accountId}-{$steps}");
            $commandKeys[] = $key;
            $cur = $repo->command($accountId, 'advance', [], $key, (int) $cur['version']);
        }
        workerOut([
            'worker_ok' => true,
            'mysql_init' => [
                'career_id' => $careerId,
                'account_id' => $accountId,
                'club' => $gDb['club'],
                'match_index' => $idxDb,
                'own_side' => $ownSideDb,
                'red_minute' => $redMinDb,
                'home' => $gDb['matches'][$idxDb]['home'],
                'away' => $gDb['matches'][$idxDb]['away'],
                'initial_version' => $initialVersion,
                'final_version' => (int) $cur['version'],
                'steps' => $steps,
                'command_keys' => $commandKeys,
            ],
        ], 0);
    }

    if ($phase === 'mysql-replay') {
        $replayed = $repo->command($accountId, 'advance', [], $commandKey, $version);
        workerOut([
            'worker_ok' => true,
            'mysql_replay' => ['replayed_version' => (int) $replayed['version']],
        ], 0);
    }

    if ($phase === 'mysql-stale') {
        $rejected = false;
        $errClass = null;
        try {
            $repo->command($accountId, 'advance', [], $commandKey, $version);
        } catch (Throwable $e) {
            $rejected = true;
            $errClass = $e::class;
        }
        workerOut([
            'worker_ok' => true,
            'mysql_stale' => ['stale_rejected' => $rejected, 'stale_error_class' => $errClass],
        ], 0);
    }

    if ($phase === 'mysql-reload') {
        $reloaded = $repo->load($accountId);
        $mReloaded = $reloaded['matches'][$matchIndex] ?? [];
        workerOut([
            'worker_ok' => true,
            'mysql_reload' => [
                'reloaded_stage' => $reloaded['stage'] ?? null,
                'reloaded_match_status' => $mReloaded['status'] ?? null,
                'reloaded_reds_api' => MatchDiscipline::onFieldRedMinutes($mReloaded, $reloaded['club']),
            ],
        ], 0);
    }

    workerOut(['worker_ok' => false, 'error' => "Fase desconhecida: {$phase}"], 2);
} catch (Throwable $e) {
    workerOut([
        'worker_ok' => false,
        'error' => $e::class . ': ' . $e->getMessage(),
    ], 2);
}
// tamper
// tamper