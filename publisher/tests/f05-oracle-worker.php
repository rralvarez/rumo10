<?php
declare(strict_types=1);

/**
 * Worker isolado para execução comportamental do runtime candidato F05 (P1-02).
 *
 * Restrições de arquitetura:
 * - É o ÚNICO processo que carrega o bootstrap do runtime candidato (--target).
 * - NÃO realiza asserções, NÃO decide aprovação e NÃO emite certificado de contrato.
 * - Recebe exclusivamente entradas somente leitura (--target, --fixtures) e ambiente sanitizado.
 * - Devolve exclusivamente observações brutas em JSON para validação independente pelo supervisor.
 */

$opts = getopt('', ['target:', 'fixtures:', 'mysql', 'account-id:']);
$target = isset($opts['target']) ? realpath((string)$opts['target']) : false;
$fixturesPath = isset($opts['fixtures']) ? realpath((string)$opts['fixtures']) : false;
$runMysql = array_key_exists('mysql', $opts);
$accountId = isset($opts['account-id']) ? (int)$opts['account-id'] : 0;

function workerOut(array $payload, int $code = 0): never {
    echo json_encode($payload, JSON_THROW_ON_ERROR) . "\n";
    exit($code);
}

if (!$target || !is_file($target . '/app/bootstrap.php')) {
    workerOut(['worker_ok' => false, 'error' => 'Target runtime inválido ou app/bootstrap.php ausente'], 2);
}
if (!$fixturesPath || !is_file($fixturesPath)) {
    workerOut(['worker_ok' => false, 'error' => 'Fixtures F05 ausentes'], 2);
}

$fixturesData = json_decode((string)file_get_contents($fixturesPath), true, 512, JSON_THROW_ON_ERROR);
if (($fixturesData['contract'] ?? null) !== 'rumo10-discipline-f05-v1' || !is_array($fixturesData['fixtures'] ?? null)) {
    workerOut(['worker_ok' => false, 'error' => 'Schema de fixtures F05 inválido'], 2);
}

try {
    require_once $target . '/app/bootstrap.php';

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

    // Cenários 1, 2, 3, 6: leitura F05, expulsões coletivas, multiplicidade e recálculo idempotente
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

    // Cenário 11: MatchBalance inferioridade (0.75/1.20) e orçamento ofensivo estritamente temporal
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

    // Cenário 4: segundo amarelo (save legado cards=1) e vermelho direto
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

    // Cenário 5: expulsão fora de campo (banco e pós-substituição)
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

    // Cenário 7: encerramento oficial de partida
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

    // Cenário 12: ausência de fabricação de fatos históricos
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

    // Cenários 8, 9, 10: execução real em MySQL descartável (validação independente feita pelo supervisor!)
    if ($runMysql) {
        $dbHost = config('DB_HOST', '');
        $dbName = config('DB_DATABASE', '');
        if ($dbHost !== '127.0.0.1' || !preg_match('/^(rumo_compatible_synthetic|rumo10_disposable_[a-z0-9_]+)$/', $dbName)) {
            workerOut(['worker_ok' => false, 'error' => "Banco MySQL não isolado recusado: host={$dbHost} db={$dbName}"], 2);
        }
        if ($accountId <= 0) {
            workerOut(['worker_ok' => false, 'error' => 'account-id obrigatório para execução MySQL isolada'], 2);
        }
        $pdo = Database::connect();
        $repo = new Repository($pdo);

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

        // Injeta cenário F05 com multiplicidade no mesmo minuto (companheiro estruturado + protagonista externo)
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
        $careerId = (int)$pdo->lastInsertId();
        $gDb['id'] = $careerId;
        $refRepo = new ReflectionClass('Repository');
        $saveMethod = $refRepo->getMethod('save');
        $saveMethod->setAccessible(true);
        $saveMethod->invoke($repo, $gDb);

        $cur = $repo->load($accountId);
        $initialVersion = (int)$cur['version'];
        $steps = 0;
        $commandKeys = [];
        $firstCommandVersion = null;
        while ($cur['stage'] === 'partida' && $steps < 20) {
            $steps++;
            $key = hash('sha256', "f05-oracle-finish-{$accountId}-{$steps}");
            $commandKeys[] = $key;
            $cur = $repo->command($accountId, 'advance', [], $key, (int)$cur['version']);
            if ($steps === 1) {
                $firstCommandVersion = (int)$cur['version'];
            }
        }
        $finalVersion = (int)$cur['version'];
        $lastKey = $commandKeys[count($commandKeys) - 1] ?? '';

        // Captura snapshot de estado no banco ANTES do replay (para o supervisor auditar imutabilidade)
        $preReplayJson = (string)$pdo->query("SELECT estado_json FROM rumo10_universos WHERE carreira_id={$careerId}")->fetchColumn();
        $preReplayCounts = [
            'decisoes' => (int)$pdo->query("SELECT COUNT(*) FROM rumo10_decisoes WHERE carreira_id={$careerId}")->fetchColumn(),
            'outbox' => (int)$pdo->query("SELECT COUNT(*) FROM rumo10_f01_outbox WHERE carreira_id={$careerId}")->fetchColumn(),
            'respostas' => (int)$pdo->query("SELECT COUNT(*) FROM rumo10_f01_respostas WHERE carreira_id={$careerId}")->fetchColumn(),
        ];

        // Replay com mesma command_key
        $replayed = $repo->command($accountId, 'advance', [], $lastKey, $finalVersion - 1);
        $postReplayJson = (string)$pdo->query("SELECT estado_json FROM rumo10_universos WHERE carreira_id={$careerId}")->fetchColumn();
        $postReplayCounts = [
            'decisoes' => (int)$pdo->query("SELECT COUNT(*) FROM rumo10_decisoes WHERE carreira_id={$careerId}")->fetchColumn(),
            'outbox' => (int)$pdo->query("SELECT COUNT(*) FROM rumo10_f01_outbox WHERE carreira_id={$careerId}")->fetchColumn(),
            'respostas' => (int)$pdo->query("SELECT COUNT(*) FROM rumo10_f01_respostas WHERE carreira_id={$careerId}")->fetchColumn(),
        ];

        // Tentativa com versão obsoleta e nova command_key
        $staleRejected = false;
        $staleErrorClass = null;
        try {
            $repo->command($accountId, 'advance', [], hash('sha256', "f05-oracle-stale-{$accountId}"), $finalVersion - 1);
        } catch (Throwable $e) {
            $staleRejected = true;
            $staleErrorClass = $e::class;
        }
        $postStaleJson = (string)$pdo->query("SELECT estado_json FROM rumo10_universos WHERE carreira_id={$careerId}")->fetchColumn();
        $postStaleCounts = [
            'decisoes' => (int)$pdo->query("SELECT COUNT(*) FROM rumo10_decisoes WHERE carreira_id={$careerId}")->fetchColumn(),
            'outbox' => (int)$pdo->query("SELECT COUNT(*) FROM rumo10_f01_outbox WHERE carreira_id={$careerId}")->fetchColumn(),
            'respostas' => (int)$pdo->query("SELECT COUNT(*) FROM rumo10_f01_respostas WHERE carreira_id={$careerId}")->fetchColumn(),
        ];

        $reloaded = $repo->load($accountId);
        $mReloaded = $reloaded['matches'][$idxDb];
        $obs['mysql'] = [
            'career_id' => $careerId,
            'account_id' => $accountId,
            'club' => $gDb['club'],
            'match_index' => $idxDb,
            'own_side' => $ownSideDb,
            'red_minute' => $redMinDb,
            'home' => $gDb['matches'][$idxDb]['home'],
            'away' => $gDb['matches'][$idxDb]['away'],
            'initial_version' => $initialVersion,
            'first_command_version' => $firstCommandVersion,
            'final_version' => $finalVersion,
            'steps' => $steps,
            'command_keys' => $commandKeys,
            'replayed_version' => (int)$replayed['version'],
            'stale_rejected' => $staleRejected,
            'stale_error_class' => $staleErrorClass,
            'reloaded_stage' => $reloaded['stage'] ?? null,
            'reloaded_match_status' => $mReloaded['status'] ?? null,
            'reloaded_reds_api' => MatchDiscipline::onFieldRedMinutes($mReloaded, $reloaded['club']),
            'pre_replay_sha256' => hash('sha256', $preReplayJson),
            'post_replay_sha256' => hash('sha256', $postReplayJson),
            'post_stale_sha256' => hash('sha256', $postStaleJson),
            'pre_replay_counts' => $preReplayCounts,
            'post_replay_counts' => $postReplayCounts,
            'post_stale_counts' => $postStaleCounts,
        ];
    }

    workerOut([
        'worker_ok' => true,
        'observations' => $obs,
    ], 0);
} catch (Throwable $e) {
    workerOut([
        'worker_ok' => false,
        'error' => $e::class . ': ' . $e->getMessage(),
    ], 2);
}

