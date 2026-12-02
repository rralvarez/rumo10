<?php
declare(strict_types=1);

/**
 * Oracle Comportamental Confiável para o Contrato F05 (rumo10-discipline-f05-v1).
 *
 * Avalia um diretório-alvo arbitrário (--target <dir>, ex.: payload extraído de release.tar.gz)
 * executando verificações comportamentais reais sobre os 12 requisitos do contrato F05,
 * sem confiar em identificação textual nem em testes autodeclarados pelo candidato.
 *
 * Uso:
 *   php f05-writer-oracle.php --target <dir> [--fixtures <path>] [--mysql]
 *
 * Código de saída:
 *   0 = todos os controles obrigatórios aprovados
 *   2 = falha comportamental, estrutural ou de compatibilidade F05
 */

$opts = getopt('', ['target:', 'fixtures::', 'mysql']);
$target = isset($opts['target']) ? realpath((string)$opts['target']) : false;
$fixturesPath = isset($opts['fixtures'])
    ? realpath((string)$opts['fixtures'])
    : realpath(__DIR__ . '/f05-saves.json');
$runMysql = array_key_exists('mysql', $opts);

$checks = [];
$failures = [];

function oracleCheck(bool $cond, string $id, string $label): void {
    global $checks, $failures;
    $checks[] = ['id' => $id, 'ok' => $cond, 'label' => $label];
    if (!$cond) {
        $failures[] = $id . ': ' . $label;
    }
}

function oracleFail(string $reason, array $extra = []): never {
    echo json_encode(array_merge([
        'ok' => false,
        'contract' => 'rumo10-discipline-f05-v1',
        'error' => $reason,
    ], $extra), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
    exit(2);
}

if (!$target || !is_file($target . '/app/bootstrap.php')) {
    oracleFail('Target runtime inválido ou app/bootstrap.php ausente');
}
if (!$fixturesPath || !is_file($fixturesPath)) {
    oracleFail('Fixtures F05 ausentes');
}

$oracleSha = hash('sha256', str_replace("\r\n", "\n", (string)file_get_contents(__FILE__)));
$fixturesSha = hash('sha256', str_replace("\r\n", "\n", (string)file_get_contents($fixturesPath)));
$fixturesData = json_decode((string)file_get_contents($fixturesPath), true, 512, JSON_THROW_ON_ERROR);
if (($fixturesData['contract'] ?? null) !== 'rumo10-discipline-f05-v1' || !is_array($fixturesData['fixtures'] ?? null)) {
    oracleFail('Schema de fixtures F05 inválido');
}

try {
    require_once $target . '/app/bootstrap.php';

    // Verificação prévia de superfície mínima (não suficiente por si só; toda aprovação depende dos testes comportamentais abaixo)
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
            oracleFail("Método comportamental obrigatório ausente no target: {$cls}::{$method}", [
                'target' => $target,
                'oracle_sha256' => $oracleSha,
                'fixtures_sha256' => $fixturesSha,
            ]);
        }
    }

    $fx = $fixturesData['fixtures'];

    // -------------------------------------------------------------------------
    // 1, 2, 3, 6. Leitura de save F05, expulsões coletivas, multiplicidade no mesmo minuto e contadores coletivos
    // -------------------------------------------------------------------------
    $gMult = ['club' => $fx['multiplicity_same_minute']['club'], 'official' => true, 'season' => 1, 'round' => 5];
    $mMult = $fx['multiplicity_same_minute']['match'];
    MatchDiscipline::syncCollectiveCounters($mMult, $gMult);
    $redsMult = MatchDiscipline::onFieldRedMinutes($mMult, $gMult['club']);

    oracleCheck(
        count($mMult['disciplinary_events'] ?? []) === 2,
        'F05-01',
        'Leitura de save F05 preserva ledger estruturado sem perda nem fabricação'
    );
    oracleCheck(
        ($mMult['home_red'] ?? -1) === 2 && ($mMult['away_red'] ?? -1) === 1,
        'F05-02',
        'Expulsões coletivas (companheiro + protagonista + adversário) contabilizadas corretamente'
    );
    oracleCheck(
        ($mMult['home_on_field_red_minutes'] ?? []) === [35, 35]
        && ($redsMult['home'] ?? []) === [35, 35]
        && ($redsMult['away'] ?? []) === [35],
        'F05-03',
        'Multiplicidade de expulsões distintas no mesmo minuto preservada ([35,35] vs [35])'
    );

    // Recálculo idempotente de contadores coletivos
    $snapBefore = [
        $mMult['home_yellow'] ?? -1,
        $mMult['away_yellow'] ?? -1,
        $mMult['home_red'] ?? -1,
        $mMult['away_red'] ?? -1,
        $mMult['home_on_field_red_minutes'] ?? [],
        $mMult['away_on_field_red_minutes'] ?? [],
    ];
    MatchDiscipline::syncCollectiveCounters($mMult, $gMult);
    MatchDiscipline::syncCollectiveCounters($mMult, $gMult);
    $snapAfter = [
        $mMult['home_yellow'] ?? -1,
        $mMult['away_yellow'] ?? -1,
        $mMult['home_red'] ?? -1,
        $mMult['away_red'] ?? -1,
        $mMult['home_on_field_red_minutes'] ?? [],
        $mMult['away_on_field_red_minutes'] ?? [],
    ];
    oracleCheck(
        $snapBefore === $snapAfter,
        'F05-06',
        'Preservação idempotente de contadores coletivos em recálculos repetidos'
    );

    // -------------------------------------------------------------------------
    // 11. Inferioridade numérica (0.75 / 1.20) e orçamento ofensivo estritamente temporal (AUD-07-01)
    // -------------------------------------------------------------------------
    $mBalHome = $mMult;
    $mBalAway = $mMult;
    $meanHome = MatchBalance::collectiveMean($mBalHome, 'hg', 'Club A', 40, 80);
    $meanAway = MatchBalance::collectiveMean($mBalAway, 'ag', 'Club A', 40, 80);
    $expHome = (1.5 * 40 / 90.0) * 0.75;
    $expAway = (1.5 * 40 / 90.0) * 1.20;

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
    oracleCheck(
        abs($meanHome - $expHome) < 1e-6
        && abs($meanAway - $expAway) < 1e-6
        && abs($retroMean - 0.0) < 1e-9,
        'F05-11',
        'Inferioridade numérica (0.75/1.20) com multiplicidade e orçamento ofensivo estritamente temporal sem vazamento retroativo'
    );

    // -------------------------------------------------------------------------
    // 4. Segundo amarelo (incluindo reconciliação de save legado cards=1) e vermelho direto
    // -------------------------------------------------------------------------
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

    oracleCheck(
        ($res2Y['card'] ?? null) === 'second_yellow'
        && (int)($mLegY['stats']['yellow_cards'] ?? 0) === 2
        && (int)($mLegY['stats']['second_yellow'] ?? 0) === 1
        && (int)($mLegY['stats']['red_cards'] ?? 0) === 1
        && ($mLegY['participation_state'] ?? '') === MatchParticipation::STATE_SENT_OFF
        && ($resDR['card'] ?? null) === 'direct_red'
        && (int)($mDR['stats']['direct_red'] ?? 0) === 1
        && (int)($mDR['stats']['red_cards'] ?? 0) === 1
        && ($mDR['home_red'] ?? 0) === 1
        && MatchDiscipline::onFieldRedMinutes($mDR, 'Club A')['home'] === [25],
        'F05-04',
        'Segundo amarelo (com reconciliação legada cards=1) e vermelho direto consistentes'
    );

    // -------------------------------------------------------------------------
    // 5. Expulsão fora de campo (banco e pós-substituição sem inferioridade numérica)
    // -------------------------------------------------------------------------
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

    oracleCheck(
        ($mOffBench['home_red'] ?? 0) === 1
        && MatchDiscipline::onFieldRedMinutes($mOffBench, 'Club A')['home'] === []
        && ($mOffSub['home_red'] ?? 0) === 1
        && MatchDiscipline::onFieldRedMinutes($mOffSub, 'Club A')['home'] === []
        && ($mOffSub['expulsion_on_field'] ?? null) === false,
        'F05-05',
        'Expulsões fora de campo (banco e pós-substituição) contabilizam home_red=1 sem inferioridade numérica'
    );

    // -------------------------------------------------------------------------
    // 7. Encerramento oficial de partida (finalizeOfficialCounters + processMatchEnd)
    // -------------------------------------------------------------------------
    $gFin = $gMult;
    $gFin['competition_id'] = 'legacy';
    $mFin = $mMult;
    $mFin['status'] = 'finalizada';
    MatchDiscipline::finalizeOfficialCounters($gFin, $mFin);
    MatchDiscipline::processMatchEnd($gFin, $mFin);
    $redsFin = MatchDiscipline::onFieldRedMinutes($mFin, $gFin['club']);
    oracleCheck(
        !empty($mFin['collective_cards_finalized'])
        && !empty($mFin['disciplinary_processed'])
        && ($mFin['home_red'] ?? -1) === 2
        && ($mFin['away_red'] ?? -1) === 1
        && ($redsFin['home'] ?? []) === [35, 35],
        'F05-07',
        'Encerramento oficial consolida flags, contadores coletivos e multiplicidade sem perda'
    );

    // -------------------------------------------------------------------------
    // 12. Ausência de fabricação de fatos históricos (conflito causal e subtipo desconhecido)
    // -------------------------------------------------------------------------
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

    oracleCheck(
        ($clsConf['outcome'] ?? '') === 'conflict'
        && !empty($mConf['legacy_discipline_baseline']['legacy_conflict'])
        && ($mConf['disciplinary_events'] ?? null) === []
        && MatchDiscipline::onFieldRedMinutes($mConf, 'Club A')['home'] === []
        && ($clsUnsp['outcome'] ?? '') === 'sent_off_unspecified'
        && !empty($mUnsp['legacy_discipline_baseline']['legacy_yellow_unknown'])
        && !array_key_exists('yellow_cards', $mUnsp['stats'] ?? [])
        && ($mUnsp['disciplinary_events'] ?? null) === [],
        'F05-12',
        'Preserva conflitos e incertezas sem fabricar eventos históricos nem yellow_cards inexistentes'
    );

    // -------------------------------------------------------------------------
    // 8, 9, 10. Persistência real em MySQL descartável: recarga, continuidade, idempotência/replay,
    //           decisão, outbox e resposta F01
    // -------------------------------------------------------------------------
    if ($runMysql) {
        $dbHost = config('DB_HOST', '');
        $dbName = config('DB_DATABASE', '');
        if ($dbHost !== '127.0.0.1' || !preg_match('/^(rumo_compatible_synthetic|rumo10_disposable_[a-z0-9_]+)$/', $dbName)) {
            oracleFail("Banco MySQL não isolado recusado para oracle F05: host={$dbHost} db={$dbName}");
        }
        $pdo = Database::connect();
        $repo = new Repository($pdo);

        $email = 'f05-oracle-' . bin2hex(random_bytes(4)) . '@example.invalid';
        $pdo->prepare('INSERT INTO rumo10_contas(email,senha_hash) VALUES(?,?)')
            ->execute([$email, password_hash('isolated-only', PASSWORD_DEFAULT)]);
        $accountId = (int)$pdo->lastInsertId();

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
        $redMinDb = max(15, (int)$gDb['matches'][$idxDb]['minute']);
        $gDb['matches'][$idxDb]['minute'] = $redMinDb;

        // Injeta cenário F05 com multiplicidade no mesmo minuto antes da persistência
        MatchDiscipline::recordTeamEvent($gDb['matches'][$idxDb], $ownSideDb, 'teammate', $redMinDb, 'direct_red', 'team_expulsion', "min:{$redMinDb}:{$ownSideDb}:r:H1", true, 'H1');
        $gDb['matches'][$idxDb]['participation_state'] = MatchParticipation::STATE_SENT_OFF;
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
        $gDb['id'] = (int)$pdo->lastInsertId();
        $refRepo = new ReflectionClass('Repository');
        $saveMethod = $refRepo->getMethod('save');
        $saveMethod->setAccessible(true);
        $saveMethod->invoke($repo, $gDb);

        // Avança via Repository::command() até finalizar a partida
        $cur = $repo->load($accountId);
        $steps = 0;
        $lastKey = '';
        while ($cur['stage'] === 'partida' && $steps < 20) {
            $steps++;
            $lastKey = hash('sha256', "f05-oracle-finish-{$accountId}-{$steps}");
            $cur = $repo->command($accountId, 'advance', [], $lastKey, (int)$cur['version']);
        }
        $reloaded = $repo->load($accountId);
        $mReloaded = $reloaded['matches'][$idxDb];
        $minsReloaded = MatchDiscipline::onFieldRedMinutes($mReloaded, $reloaded['club']);

        oracleCheck(
            ($mReloaded['status'] ?? '') === 'finalizada'
            && !empty($mReloaded['collective_cards_finalized'])
            && !empty($mReloaded['disciplinary_processed'])
            && (int)($mReloaded[$ownSideDb . '_red'] ?? 0) === 2
            && ($minsReloaded[$ownSideDb] ?? []) === [$redMinDb, $redMinDb]
            && ($reloaded['stage'] ?? '') !== 'partida',
            'F05-08',
            'Persistência, encerramento oficial, recarga e continuidade de carreira preservados em MySQL real'
        );

        // Idempotência (replay mesma command_key) e rejeição de versão obsoleta
        $verFinal = (int)$cur['version'];
        $replayed = $repo->command($accountId, 'advance', [], $lastKey, $verFinal - 1);
        $staleRejected = false;
        try {
            $repo->command($accountId, 'advance', [], hash('sha256', "f05-oracle-stale-{$accountId}"), $verFinal - 1);
        } catch (InvalidArgumentException) {
            $staleRejected = true;
        }
        oracleCheck(
            (int)$replayed['version'] === $verFinal && $staleRejected === true,
            'F05-09',
            'Idempotência de replay (mesma command_key) e rejeição de versão obsoleta preservadas em MySQL'
        );

        // Preservação de decisão, outbox e resposta F01
        $qDec = $pdo->prepare('SELECT COUNT(*) FROM rumo10_decisoes WHERE carreira_id = ?');
        $qDec->execute([$gDb['id']]);
        $decCount = (int)$qDec->fetchColumn();

        $qOut = $pdo->prepare('SELECT COUNT(*) FROM rumo10_f01_outbox WHERE carreira_id = ?');
        $qOut->execute([$gDb['id']]);
        $outCount = (int)$qOut->fetchColumn();

        $qResp = $pdo->prepare('SELECT COUNT(*) FROM rumo10_f01_respostas WHERE carreira_id = ?');
        $qResp->execute([$gDb['id']]);
        $respCount = (int)$qResp->fetchColumn();

        oracleCheck(
            $decCount >= $steps && $respCount >= $steps && $outCount >= 1,
            'F05-10',
            "Preservação transacional de decisão ({$decCount}), outbox ({$outCount}) e resposta F01 ({$respCount})"
        );
    }
} catch (Throwable $e) {
    oracleFail('Exceção durante execução do oracle F05: ' . $e::class . ': ' . $e->getMessage(), [
        'target' => $target,
        'oracle_sha256' => $oracleSha,
        'fixtures_sha256' => $fixturesSha,
        'checks' => $checks,
    ]);
}

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$total = count($checks);
$ok = ($failures === [] && $passed === $total);

echo json_encode([
    'ok' => $ok,
    'contract' => 'rumo10-discipline-f05-v1',
    'target' => $target,
    'mysql_verified' => $runMysql,
    'oracle_sha256' => $oracleSha,
    'fixtures_sha256' => $fixturesSha,
    'checks_passed' => $passed,
    'checks_total' => $total,
    'failures' => $failures,
    'checks' => $checks,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";

exit($ok ? 0 : 2);
