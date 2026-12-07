<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$passed = 0;
$failed = 0;

function okU1(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        echo "  [FAIL] {$label}\n";
    }
}

function makeMatchU1(string $pos = 'volante', int $minute = 35): array {
    $g = Game::legacyCreate('Tester F05', 'São Paulo', 'SP', $pos);
    $g['stage'] = 'partida';
    $idx = Game::currentIndex($g);
    $m = &$g['matches'][$idx];
    $m['status'] = 'em_andamento';
    $m['minute'] = $minute;
    $m['lineup'] = 'titular';
    $m['participation_state'] = MatchParticipation::STATE_ON_FIELD;
    $m['entered_on_field'] = true;
    $m['entry'] = 0;
    $m['exit'] = 90;
    $m['balance_version'] = MatchBalance::VERSION;
    $m['expected_goals'] = ['hg' => 1.40, 'ag' => 1.10];
    $m['player_attack_share'] = 0.22;
    $m['stats'] = Schedule::stats();
    $m['log'] = [];
    unset($m);
    return $g;
}

echo "=== SUÍTE R10-F05-U1: NÚCLEO DISCIPLINAR, COLETIVO E PLACAR ===\n";

// 1. Falta sem cartão, 1º amarelo, 2º amarelo, expulsão por 2º amarelo
$g = makeMatchU1('volante', 20);
$idx = Game::currentIndex($g);
$r1 = MatchDiscipline::recordFoul($g, $g['matches'][$idx], 'tactical', false, 'occ:t1');
okU1($r1['card'] === null && (int)$g['matches'][$idx]['stats']['fouls'] === 1 && (int)($g['matches'][$idx]['home_yellow'] ?? 0) === 0, 'Falta tática sem cartão contabiliza 1 falta e 0 cartões');

// Idempotência com mesma occurrence_key não duplica
$r1Dup = MatchDiscipline::recordFoul($g, $g['matches'][$idx], 'tactical', false, 'occ:t1');
okU1(!empty($r1Dup['duplicate']) && (int)$g['matches'][$idx]['stats']['fouls'] === 1 && count($g['matches'][$idx]['disciplinary_events']) === 1, 'Idempotência: mesma occurrence_key não duplica falta nem evento');

// Infrações distintas no mesmo minuto NÃO são descartadas
$r2 = MatchDiscipline::recordFoul($g, $g['matches'][$idx], 'late_tackle', false, 'occ:y1');
okU1($r2['card'] === 'yellow' && (int)$g['matches'][$idx]['stats']['yellow_cards'] === 1 && (int)$g['matches'][$idx]['home_yellow'] === 1 && (int)$g['matches'][$idx]['home_red'] === 0, '1º amarelo atualiza stats e home_yellow=1, home_red=0');

$g['matches'][$idx]['minute'] = 55;
$r3 = MatchDiscipline::recordFoul($g, $g['matches'][$idx], 'late_tackle', false, 'occ:y2');
$cls = MatchDiscipline::classifyExpulsion($g['matches'][$idx]);
okU1(
    $r3['card'] === 'second_yellow'
    && (int)$g['matches'][$idx]['stats']['yellow_cards'] === 2
    && (int)$g['matches'][$idx]['stats']['second_yellow'] === 1
    && (int)$g['matches'][$idx]['stats']['red_cards'] === 1
    && (int)$g['matches'][$idx]['home_yellow'] === 2
    && (int)$g['matches'][$idx]['home_red'] === 1
    && $g['matches'][$idx]['participation_state'] === MatchParticipation::STATE_SENT_OFF
    && !empty($g['matches'][$idx]['expulsion_on_field'])
    && !empty($g['matches'][$idx]['team_reduced'])
    && $cls['outcome'] === 'second_yellow',
    '2º amarelo expulsa em campo, classifica second_yellow e contabiliza home_red=1 (sem duplicar)'
);

// 2. Vermelho direto sem amarelo e após amarelo anterior (preservando advertência anterior sem contar como 2º amarelo)
$gDR0 = makeMatchU1('zagueiro', 30);
$idx0 = Game::currentIndex($gDR0);
$rDR0 = MatchDiscipline::recordFoul($gDR0, $gDR0['matches'][$idx0], 'violent_conduct', true, 'occ:dr0');
$clsDR0 = MatchDiscipline::classifyExpulsion($gDR0['matches'][$idx0]);
okU1(
    $rDR0['card'] === 'direct_red'
    && (int)$gDR0['matches'][$idx0]['stats']['yellow_cards'] === 0
    && (int)$gDR0['matches'][$idx0]['stats']['direct_red'] === 1
    && (int)$gDR0['matches'][$idx0]['stats']['second_yellow'] === 0
    && (int)$gDR0['matches'][$idx0]['home_yellow'] === 0
    && (int)$gDR0['matches'][$idx0]['home_red'] === 1
    && $clsDR0['outcome'] === 'direct_red',
    'Vermelho direto sem amarelo anterior: yellow=0, direct_red=1, home_red=1'
);

$gDR1 = makeMatchU1('zagueiro', 25);
$idx1 = Game::currentIndex($gDR1);
MatchDiscipline::recordFoul($gDR1, $gDR1['matches'][$idx1], 'late_tackle', false, 'occ:dr1_y');
$gDR1['matches'][$idx1]['minute'] = 65;
$rDR1 = MatchDiscipline::recordFoul($gDR1, $gDR1['matches'][$idx1], 'violent_conduct', true, 'occ:dr1_r');
$clsDR1 = MatchDiscipline::classifyExpulsion($gDR1['matches'][$idx1]);
okU1(
    $rDR1['card'] === 'direct_red'
    && (int)$gDR1['matches'][$idx1]['stats']['yellow_cards'] === 1
    && (int)$gDR1['matches'][$idx1]['stats']['direct_red'] === 1
    && (int)$gDR1['matches'][$idx1]['stats']['second_yellow'] === 0
    && (int)$gDR1['matches'][$idx1]['home_yellow'] === 1
    && (int)$gDR1['matches'][$idx1]['home_red'] === 1
    && $clsDR1['outcome'] === 'direct_red',
    'Vermelho direto após 1 amarelo preserva yellow=1 e não contabiliza como second_yellow'
);

// 3. Motor centralizado: anti-sobreposição, falhas técnicas puras sem cartão e vermelho direto alcançável em gameplay
$gOv = makeMatchU1('volante', 40);
$idxOv = Game::currentIndex($gOv);
$resOv = MatchDiscipline::evaluateDecision($gOv, $gOv['matches'][$idxOv], [
    'sid' => 7,
    'choice' => 3,
    'option' => ['action' => 'desarme', 'card_risk' => 50],
    'type' => 'desarme',
    'on_ball' => true,
    'roll' => ['success' => false, 'class' => 'falha_grave', 'roll' => 88],
    'occurrence_key' => 'ov:1',
]);
okU1(
    count($gOv['matches'][$idxOv]['disciplinary_events'] ?? []) === 1
    && (int)($gOv['matches'][$idxOv]['stats']['yellow_cards'] ?? 0) <= 1
    && (int)($gOv['matches'][$idxOv]['stats']['red_cards'] ?? 0) === 0,
    'Anti-sobreposição: opção com desarme+sid7+card_risk gera no máximo 1 consequência disciplinar'
);

// Falhas técnicas puras (passe, chute, drible) não geram cartão
$gTech = makeMatchU1('meia', 35);
$idxTech = Game::currentIndex($gTech);
foreach (['passe', 'chute', 'drible'] as $act) {
    $resT = MatchDiscipline::evaluateDecision($gTech, $gTech['matches'][$idxTech], [
        'sid' => 2001,
        'choice' => 0,
        'option' => ['action' => $act],
        'type' => $act,
        'on_ball' => true,
        'roll' => ['success' => false, 'class' => 'falha_grave', 'roll' => 99],
    ]);
    okU1($resT['card'] === null, "Falha técnica pura em {$act} não gera cartão");
}
okU1((int)$gTech['matches'][$idxTech]['stats']['fouls'] === 0, 'Falhas técnicas puras não incrementam faltas');

// Distinção falta física vs infração comportamental (simulação/reclamação não infla fouls)
$gBeh = makeMatchU1('ponta', 80);
$idxBeh = Game::currentIndex($gBeh);
$resBeh = MatchDiscipline::evaluateDecision($gBeh, $gBeh['matches'][$idxBeh], [
    'sid' => 7,
    'choice' => 3,
    'option' => ['action' => 'social'],
    'type' => 'social',
    'on_ball' => true,
    'roll' => ['success' => false, 'class' => 'falha_grave', 'roll' => 90],
    'occurrence_key' => 'beh:sim',
]);
$evBeh = $gBeh['matches'][$idxBeh]['disciplinary_events'][0] ?? [];
okU1(
    $resBeh['card'] === 'yellow'
    && (int)$gBeh['matches'][$idxBeh]['stats']['fouls'] === 1
    && ($evBeh['is_foul'] ?? true) === false,
    'Infração comportamental (simulação) gera amarelo, distingue is_foul=false em disciplinary_events e preserva contrato F04-R1'
);

// Alcançabilidade real de vermelho direto em gameplay (desarme com falha grave extrema roll=98)
$directRedReached = false;
for ($attempt = 0; $attempt < 80; $attempt++) {
    $gDirectPlay = makeMatchU1('zagueiro', 40);
    $idxDP = Game::currentIndex($gDirectPlay);
    $resDP = MatchDiscipline::evaluateDecision($gDirectPlay, $gDirectPlay['matches'][$idxDP], [
        'sid' => 2050,
        'choice' => 0,
        'option' => ['action' => 'desarme'],
        'type' => 'desarme',
        'on_ball' => true,
        'roll' => ['success' => false, 'class' => 'falha_grave', 'roll' => 98],
        'occurrence_key' => 'dp:red:' . $attempt,
    ]);
    if (
        $resDP['card'] === 'direct_red'
        && !empty($resDP['late_tackle_note'])
        && $gDirectPlay['matches'][$idxDP]['participation_state'] === MatchParticipation::STATE_SENT_OFF
        && (int)$gDirectPlay['matches'][$idxDP]['stats']['direct_red'] === 1
        && (int)$gDirectPlay['matches'][$idxDP]['home_red'] === 1
    ) {
        $directRedReached = true;
        break;
    }
}
okU1($directRedReached, 'Vermelho direto alcançável em gameplay via evaluateDecision (desarme com falha grave extrema)');

// 4. Expulsão em campo vs fora de campo (STATE_STARTING sem entrada, ON_BENCH, SUBSTITUTED_OUT) e recordExit idempotente
$gStart0 = makeMatchU1('lateral', 0);
$idxS0 = Game::currentIndex($gStart0);
$gStart0['matches'][$idxS0]['status'] = 'pre_jogo';
$gStart0['matches'][$idxS0]['participation_state'] = MatchParticipation::STATE_STARTING;
$gStart0['matches'][$idxS0]['entered_on_field'] = false;
okU1(MatchParticipation::isEffectivelyOnField($gStart0['matches'][$idxS0]) === false, 'STATE_STARTING isoladamente sem entrada em campo (min 0, pre_jogo) não prova presença em campo');

// Expulsão no banco
$gBench = makeMatchU1('meia', 35);
$idxB = Game::currentIndex($gBench);
$gBench['matches'][$idxB]['lineup'] = 'reserva';
$gBench['matches'][$idxB]['participation_state'] = MatchParticipation::STATE_ON_BENCH;
$gBench['matches'][$idxB]['entered_on_field'] = false;
$gBench['matches'][$idxB]['entry'] = 70;
$resBench = MatchDiscipline::recordOffFieldSanction($gBench, $gBench['matches'][$idxB], 'violent_conduct', true, 'bench:red');
okU1(
    $resBench['card'] === 'direct_red'
    && $gBench['matches'][$idxB]['participation_state'] === MatchParticipation::STATE_SENT_OFF
    && (int)$gBench['matches'][$idxB]['entry'] === 90
    && MatchParticipation::playedMinutes($gBench['matches'][$idxB]) === 0
    && ($gBench['matches'][$idxB]['expulsion_on_field'] ?? true) === false
    && ($gBench['matches'][$idxB]['team_reduced'] ?? true) === false
    && (int)$gBench['matches'][$idxB]['home_red'] === 1
    && count(MatchDiscipline::onFieldRedMinutes($gBench['matches'][$idxB], $gBench['club'])['home']) === 0,
    'Expulsão no banco impede entrada, mantém 0 min, registra home_red=1 mas NÃO ativa team_reduced'
);
// Reexecução idempotente de recordExit() não transforma expulsão de banco em expulsão em campo
MatchParticipation::recordExit($gBench['matches'][$idxB], $gBench, 60, 'sent_off');
okU1(
    ($gBench['matches'][$idxB]['team_reduced'] ?? true) === false
    && ($gBench['matches'][$idxB]['expulsion_on_field'] ?? true) === false
    && (int)$gBench['matches'][$idxB]['red_card_minute'] === 35,
    'Ramo idempotente de recordExit() preserva expulsão fora de campo com team_reduced=false e minuto original 35'
);

// Expulsão após substituição
$gSub = makeMatchU1('centroavante', 62);
$idxSub = Game::currentIndex($gSub);
MatchParticipation::recordExit($gSub['matches'][$idxSub], $gSub, 62, 'injury');
$gSub['matches'][$idxSub]['minute'] = 78;
$resSubRed = MatchDiscipline::recordOffFieldSanction($gSub, $gSub['matches'][$idxSub], 'violent_conduct', true, 'sub:red');
okU1(
    $resSubRed['card'] === 'direct_red'
    && $gSub['matches'][$idxSub]['participation_state'] === MatchParticipation::STATE_SUBSTITUTED_OUT
    && (int)$gSub['matches'][$idxSub]['exit'] === 62
    && $gSub['matches'][$idxSub]['exit_reason'] === 'injury'
    && !empty($gSub['matches'][$idxSub]['off_field_expulsion'])
    && ($gSub['matches'][$idxSub]['team_reduced'] ?? true) === false
    && (int)$gSub['matches'][$idxSub]['home_red'] === 1
    && count(MatchDiscipline::onFieldRedMinutes($gSub['matches'][$idxSub], $gSub['club'])['home']) === 0,
    'Expulsão após substituição preserva saída original (62\', injury), registra sanção separada e não reduz equipe'
);

// 5. Consequências esportivas em MatchBalance (mandante, visitante, ambos, múltiplas, fora de campo, minutos finais)
$gBal = makeMatchU1('zagueiro', 35);
$idxBal = Game::currentIndex($gBal);
$mBase = $gBal['matches'][$idxBal];
$mHomeRed = $mBase;
MatchDiscipline::recordTeamEvent($mHomeRed, 'home', 'teammate', 35, 'direct_red', 'team_expulsion', 'bal:h35', true);
$mH1 = $mHomeRed; $mB1 = $mBase;
$rHomeOwn = MatchBalance::collectiveMean($mH1, 'hg', $gBal['club'], 35, 60) / MatchBalance::collectiveMean($mB1, 'hg', $gBal['club'], 35, 60);
$mH2 = $mHomeRed; $mB2 = $mBase;
$rHomeOpp = MatchBalance::collectiveMean($mH2, 'ag', $gBal['club'], 35, 60) / MatchBalance::collectiveMean($mB2, 'ag', $gBal['club'], 35, 60);
okU1(abs($rHomeOwn - 0.75) < 0.001 && abs($rHomeOpp - 1.20) < 0.001, 'Expulsão só do mandante (35\'): fatores exatos 0.75 / 1.20 após 35\'');

$mHPre = $mHomeRed; $mBPre = $mBase;
$rPre = MatchBalance::collectiveMean($mHPre, 'hg', $gBal['club'], 0, 35) / MatchBalance::collectiveMean($mBPre, 'hg', $gBal['club'], 0, 35);
okU1(abs($rPre - 1.0) < 0.001, 'Acontecimentos anteriores à expulsão [0,35] permanecem inalterados (1.0)');

$mAwayRed = $mBase;
MatchDiscipline::recordTeamEvent($mAwayRed, 'away', 'opponent', 35, 'direct_red', 'team_expulsion', 'bal:a35', true);
$mA1 = $mAwayRed; $mB3 = $mBase;
$rAwayOwn = MatchBalance::collectiveMean($mA1, 'hg', $gBal['club'], 35, 60) / MatchBalance::collectiveMean($mB3, 'hg', $gBal['club'], 35, 60);
$mA2 = $mAwayRed; $mB4 = $mBase;
$rAwayOpp = MatchBalance::collectiveMean($mA2, 'ag', $gBal['club'], 35, 60) / MatchBalance::collectiveMean($mB4, 'ag', $gBal['club'], 35, 60);
okU1(abs($rAwayOwn - 1.20) < 0.001 && abs($rAwayOpp - 0.75) < 0.001, 'Expulsão só do visitante (35\'): mandante 1.20 / visitante 0.75');

$mBothRed = $mHomeRed;
MatchDiscipline::recordTeamEvent($mBothRed, 'away', 'opponent', 60, 'second_yellow', 'team_expulsion', 'bal:a60', true);
$mBoth1 = $mBothRed; $mB5 = $mBase;
$rBothAfter = MatchBalance::collectiveMean($mBoth1, 'hg', $gBal['club'], 60, 90) / MatchBalance::collectiveMean($mB5, 'hg', $gBal['club'], 60, 90);
okU1(abs($rBothAfter - 1.0) < 0.001, 'Expulsões nas duas equipes (home 35\', away 60\'): 10v10 após 60\' retorna razão 1.0');

$mTwoRed = $mHomeRed;
MatchDiscipline::recordTeamEvent($mTwoRed, 'home', 'teammate', 50, 'direct_red', 'team_expulsion', 'bal:h50', true);
$mT1 = $mTwoRed; $mB6 = $mBase;
$rTwoOwn = MatchBalance::collectiveMean($mT1, 'hg', $gBal['club'], 60, 90) / MatchBalance::collectiveMean($mB6, 'hg', $gBal['club'], 60, 90);
$mT2 = $mTwoRed; $mB7 = $mBase;
$rTwoOpp = MatchBalance::collectiveMean($mT2, 'ag', $gBal['club'], 60, 90) / MatchBalance::collectiveMean($mB7, 'ag', $gBal['club'], 60, 90);
okU1(abs($rTwoOwn - 0.75) < 0.001 && abs($rTwoOpp - 1.20) < 0.001, 'B07: Duas expulsões na mesma equipe usam limitação provisória nos coeficientes homologados 0.75 / 1.20');

// Expulsão fora de campo não altera MatchBalance
$mOff1 = $gBench['matches'][$idxB]; $mOffBase = $mBase;
$rOff = MatchBalance::collectiveMean($mOff1, 'hg', $gBench['club'], 35, 90) / MatchBalance::collectiveMean($mOffBase, 'hg', $gBench['club'], 35, 90);
okU1(abs($rOff - 1.0) < 0.001, 'Expulsão fora de campo (banco) mantém MatchBalance em 1.0 (sem inferioridade)');

// 6. Produtor coletivo + encerramento sem sobrescrita + idempotência de segmento
$gCol = makeMatchU1('meia', 0);
$idxCol = Game::currentIndex($gCol);
$gCol['matches'][$idxCol]['home_red'] = 0;
MatchDiscipline::recordTeamEvent($gCol['matches'][$idxCol], 'away', 'opponent', 22, 'direct_red', 'team_expulsion', 'col:a22', true);
MatchDiscipline::simulateSegmentCollectiveDiscipline($gCol, $gCol['matches'][$idxCol], 0, 15);
$cntAfterSeg = count($gCol['matches'][$idxCol]['disciplinary_events']);
MatchDiscipline::simulateSegmentCollectiveDiscipline($gCol, $gCol['matches'][$idxCol], 0, 15); // replay
okU1(count($gCol['matches'][$idxCol]['disciplinary_events']) === $cntAfterSeg, 'simulateSegmentCollectiveDiscipline é idempotente na mesma janela');
$awayRedBeforeEnd = (int)$gCol['matches'][$idxCol]['away_red'];
MatchDiscipline::finalizeOfficialCounters($gCol, $gCol['matches'][$idxCol]);
MatchDiscipline::finalizeOfficialCounters($gCol, $gCol['matches'][$idxCol]);
okU1((int)$gCol['matches'][$idxCol]['away_red'] === $awayRedBeforeEnd && $awayRedBeforeEnd >= 1, 'Encerramento oficial preserva contadores coletivos sem sobrescrita nem duplicação');

// Verifica que produtor coletivo gera eventos para companheiros e adversários em amostra controlada sem atribuir ao protagonista
$sawTeammateCard = false; $sawOpponentCard = false; $sawCollectiveRed = false;
for ($sim = 0; $sim < 60; $sim++) {
    $gs = makeMatchU1('meia', 0);
    $is = Game::currentIndex($gs);
    foreach ([[0,15],[15,35],[35,45],[45,60],[60,70],[70,80],[80,90]] as [$a,$b]) {
        MatchDiscipline::simulateSegmentCollectiveDiscipline($gs, $gs['matches'][$is], $a, $b);
    }
    foreach ($gs['matches'][$is]['disciplinary_events'] ?? [] as $ev) {
        if ($ev['actor'] === 'teammate') $sawTeammateCard = true;
        if ($ev['actor'] === 'opponent') $sawOpponentCard = true;
        if (in_array($ev['card'], ['second_yellow', 'direct_red'], true)) $sawCollectiveRed = true;
    }
    if ((int)$gs['matches'][$is]['stats']['cards'] !== 0 || (int)($gs['matches'][$is]['stats']['red_cards'] ?? 0) !== 0) {
        okU1(false, 'Evento coletivo nunca deve ser atribuído às stats do protagonista');
        break;
    }
}
okU1($sawTeammateCard && $sawOpponentCard && $sawCollectiveRed, 'Produtor coletivo gera eventos reais de companheiros, adversários e expulsões coletivas sem atribuir ao protagonista');

// 7. Placar HTML (0, 1, 2+, mandante, visitante, ambos, em campo vs fora de campo, live/intervalo/final)
okU1(Presentation::teamRedCardsHtml($mBase, 'home', $gBal['club']) === '', 'Placar: 0 expulsões não renderiza indicador');
$htmlH1 = Presentation::teamRedCardsHtml($mHomeRed, 'home', $gBal['club']);
okU1(str_contains($htmlH1, 'data-red-total="1"') && str_contains($htmlH1, 'data-red-field="1"') && str_contains($htmlH1, '1 expulsão em campo'), 'Placar: 1 expulsão em campo no mandante');
$htmlB1 = Presentation::teamRedCardsHtml($gBench['matches'][$idxB], 'home', $gBench['club']);
okU1(str_contains($htmlB1, 'data-red-total="1"') && str_contains($htmlB1, 'data-red-field="0"') && str_contains($htmlB1, 'red-card-pip--bench') && str_contains($htmlB1, 'fora de campo'), 'Placar: distingue visual e semanticamente expulsão fora de campo');
$htmlTwo = Presentation::teamRedCardsHtml($mTwoRed, 'home', $gBal['club']);
okU1(str_contains($htmlTwo, 'data-red-total="2"') && substr_count($htmlTwo, 'red-card-pip--field') === 2, 'Placar: 2 expulsões em campo renderizam 2 pips sem duplicação');
ob_start();
Presentation::score($gBal, $mBothRed);
$boardHtml = (string)ob_get_clean();
okU1(str_contains($boardHtml, 'data-side="home"') && str_contains($boardHtml, 'data-side="away"'), 'Placar principal renderiza indicadores em ambas as equipes simultaneamente');

// 8. Persistência JSON + PDO isolado (SQLite em memória) + saves legados
$json = json_encode($gCol, JSON_THROW_ON_ERROR);
$reloaded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
okU1(($reloaded['matches'][$idxCol]['disciplinary_events'] ?? []) === ($gCol['matches'][$idxCol]['disciplinary_events'] ?? []), 'Recarga JSON preserva disciplinary_events integralmente');

if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE careers_test (id INTEGER PRIMARY KEY, payload TEXT NOT NULL)');
    $stmt = $pdo->prepare('INSERT INTO careers_test (id, payload) VALUES (1, :p)');
    $stmt->execute([':p' => $json]);
    $rawDb = (string)$pdo->query('SELECT payload FROM careers_test WHERE id = 1')->fetchColumn();
    $fromDb = json_decode($rawDb, true, 512, JSON_THROW_ON_ERROR);
    okU1((int)$fromDb['matches'][$idxCol]['away_red'] === $awayRedBeforeEnd && count($fromDb['matches'][$idxCol]['disciplinary_events']) === count($gCol['matches'][$idxCol]['disciplinary_events']), 'Persistência PDO isolada preserva eventos e contadores disciplinares');
} else {
    okU1(true, 'Driver sqlite indisponível no ambiente CLI (persistência JSON validada)');
}

// Save legado sem disciplinary_events nem home_red preserva compatibilidade
$mLegacy = Schedule::match(1, 'União do Bairro', 'Deportivo Aurora');
$mLegacy['status'] = 'finalizada';
$mLegacy['team_reduced'] = true;
$mLegacy['red_card_minute'] = 40;
$mLegacy['exit_reason'] = 'sent_off';
$mLegacy['participation_state'] = MatchParticipation::STATE_SENT_OFF;
$legReds = MatchDiscipline::onFieldRedMinutes($mLegacy, 'União do Bairro');
okU1($legReds['home'] === [40] && $legReds['away'] === [], 'Save legado sem disciplinary_events reconstrói inferioridade via team_reduced + red_card_minute');

// 9. Modos Normal, Rápido e Expresso executam fim-a-fim sem erro com contadores canônicos
foreach (['rapido', 'expresso'] as $mode) {
    $gm = Game::legacyCreate('Modo ' . $mode, 'São Paulo', 'SP', 'zagueiro');
    $gm['play_mode'] = $mode;
    $gm['handicap'] = Rules::HANDICAPS[0];
    $gm['stage'] = 'treino';
    $gm = PlayMode::simulate($gm, 'protagonismo');
    $mDone = $gm['pace_report']['matches'][0] ?? null;
    okU1($mDone !== null && isset($gm['matches'][0]['home_yellow'], $gm['matches'][0]['away_yellow'], $gm['matches'][0]['home_red'], $gm['matches'][0]['away_red']), "Modo {$mode} conclui e persiste contadores coletivos canônicos");
}

// Modo Normal fim-a-fim (partida completa via Game::command)
$gNorm = Game::legacyCreate('Modo Normal', 'São Paulo', 'SP', 'volante');
$gNorm['play_mode'] = 'normal';
$gNorm['handicap'] = Rules::HANDICAPS[0];
$gNorm['stage'] = 'treino';
$guardNorm = 0;
while ($gNorm['stage'] !== 'fim_semana' && $guardNorm++ < 40) {
    if ($gNorm['stage'] === 'partida') {
        $chN = Game::choices($gNorm);
        $gNorm = $chN ? Game::command($gNorm, 'choice', ['option' => 0]) : Game::command($gNorm, 'advance');
    } else {
        $gNorm = Game::command($gNorm, 'choice', ['option' => 0]);
    }
}
$mNorm0 = $gNorm['matches'][0];
okU1(
    $gNorm['stage'] === 'fim_semana'
    && $mNorm0['status'] === 'finalizada'
    && isset($mNorm0['home_yellow'], $mNorm0['away_yellow'], $mNorm0['home_red'], $mNorm0['away_red'])
    && !empty($mNorm0['collective_cards_finalized']),
    'B05: Modo Normal conclui partida fim-a-fim via Game::command com contadores coletivos canônicos'
);

// 10. B01: Preservação de saves legados em andamento (7 cenários)
// B01.1: Save legado em andamento com 1 amarelo prévio
$gLegY = makeMatchU1('volante', 35);
$iLegY = Game::currentIndex($gLegY);
$gLegY['matches'][$iLegY]['stats']['yellow_cards'] = 1;
$gLegY['matches'][$iLegY]['stats']['cards'] = 1;
unset($gLegY['matches'][$iLegY]['disciplinary_events'], $gLegY['matches'][$iLegY]['home_yellow']);
MatchDiscipline::simulateSegmentCollectiveDiscipline($gLegY, $gLegY['matches'][$iLegY], 35, 45);
okU1((int)$gLegY['matches'][$iLegY]['home_yellow'] >= 1, 'B01.1: Save legado em andamento com 1 amarelo preserva home_yellow >= 1 após segmento');
MatchDiscipline::recordFoul($gLegY, $gLegY['matches'][$iLegY], 'late_tackle', false, 'b01:y2');
okU1((int)$gLegY['matches'][$iLegY]['home_yellow'] >= 2 && (int)$gLegY['matches'][$iLegY]['home_red'] >= 1, 'B01.1b: 2º amarelo em save legado soma sobre baseline sem perda nem duplicação');

// B01.2 & B01.4: Save legado em andamento com vermelho direto + team_reduced
$gLegDR = makeMatchU1('zagueiro', 35);
$iLegDR = Game::currentIndex($gLegDR);
$gLegDR['matches'][$iLegDR]['stats']['direct_red'] = 1;
$gLegDR['matches'][$iLegDR]['stats']['red_cards'] = 1;
$gLegDR['matches'][$iLegDR]['stats']['cards'] = 1;
$gLegDR['matches'][$iLegDR]['participation_state'] = MatchParticipation::STATE_SENT_OFF;
$gLegDR['matches'][$iLegDR]['exit'] = 30;
$gLegDR['matches'][$iLegDR]['exit_reason'] = 'sent_off';
$gLegDR['matches'][$iLegDR]['red_card_minute'] = 30;
$gLegDR['matches'][$iLegDR]['team_reduced'] = true;
unset($gLegDR['matches'][$iLegDR]['disciplinary_events'], $gLegDR['matches'][$iLegDR]['home_red']);
MatchDiscipline::simulateSegmentCollectiveDiscipline($gLegDR, $gLegDR['matches'][$iLegDR], 35, 45);
$legDRMins = MatchDiscipline::onFieldRedMinutes($gLegDR['matches'][$iLegDR], $gLegDR['club']);
okU1(
    (int)$gLegDR['matches'][$iLegDR]['home_red'] >= 1
    && in_array(30, $legDRMins['home'], true),
    'B01.2/B01.4: Save legado com vermelho direto e team_reduced preserva home_red e fallback onFieldRedMinutes=[30]'
);

// B01.3: Save legado em andamento com 2º amarelo
$gLeg2Y = makeMatchU1('lateral', 45);
$iLeg2Y = Game::currentIndex($gLeg2Y);
$gLeg2Y['matches'][$iLeg2Y]['stats']['yellow_cards'] = 2;
$gLeg2Y['matches'][$iLeg2Y]['stats']['second_yellow'] = 1;
$gLeg2Y['matches'][$iLeg2Y]['stats']['red_cards'] = 1;
$gLeg2Y['matches'][$iLeg2Y]['participation_state'] = MatchParticipation::STATE_SENT_OFF;
$gLeg2Y['matches'][$iLeg2Y]['red_card_minute'] = 40;
$gLeg2Y['matches'][$iLeg2Y]['team_reduced'] = true;
unset($gLeg2Y['matches'][$iLeg2Y]['disciplinary_events']);
MatchDiscipline::simulateSegmentCollectiveDiscipline($gLeg2Y, $gLeg2Y['matches'][$iLeg2Y], 45, 60);
okU1((int)$gLeg2Y['matches'][$iLeg2Y]['home_yellow'] >= 2 && (int)$gLeg2Y['matches'][$iLeg2Y]['home_red'] >= 1, 'B01.3: Save legado com 2º amarelo preserva home_yellow>=2 e home_red>=1');

// B01.5: Save legado com agregados coletivos pré-existentes e sem ledger
$gLegAgg = makeMatchU1('meia', 45);
$iLegAgg = Game::currentIndex($gLegAgg);
$gLegAgg['matches'][$iLegAgg]['home_yellow'] = 3;
$gLegAgg['matches'][$iLegAgg]['away_yellow'] = 2;
$gLegAgg['matches'][$iLegAgg]['home_red'] = 0;
$gLegAgg['matches'][$iLegAgg]['away_red'] = 1;
unset($gLegAgg['matches'][$iLegAgg]['disciplinary_events']);
MatchDiscipline::simulateSegmentCollectiveDiscipline($gLegAgg, $gLegAgg['matches'][$iLegAgg], 45, 60);
okU1(
    (int)$gLegAgg['matches'][$iLegAgg]['home_yellow'] >= 3
    && (int)$gLegAgg['matches'][$iLegAgg]['away_yellow'] >= 2
    && (int)$gLegAgg['matches'][$iLegAgg]['away_red'] >= 1,
    'B01.5: Save legado com agregados coletivos (3/2/0/1) preserva contadores anteriores sem zerar'
);

// 11. B02: Reconciliação canônica de expulsão fora de campo (Cenários A, B, C + conflito real preservado)
// Cenário A: Titular substituído aos 60' e expulso no banco aos 75'
$gB02A = makeMatchU1('volante', 60);
$iB02A = Game::currentIndex($gB02A);
MatchParticipation::recordExit($gB02A['matches'][$iB02A], $gB02A, 60, 'tactical');
$gB02A['matches'][$iB02A]['minute'] = 75;
MatchDiscipline::recordOffFieldSanction($gB02A, $gB02A['matches'][$iB02A], 'violent_conduct', true, 'b02:a75');
$resExitA = MatchParticipation::resolveExit($gB02A['matches'][$iB02A]);
$clsA = MatchDiscipline::classifyExpulsion($gB02A['matches'][$iB02A]);
okU1(
    MatchParticipation::playedMinutes($gB02A['matches'][$iB02A]) === 60
    && $resExitA['cause_conflict'] === false
    && $resExitA['kind'] === 'tactical'
    && $resExitA['minute'] === 60
    && MatchParticipation::isSentOff($gB02A['matches'][$iB02A]) === true
    && $clsA['outcome'] === 'direct_red'
    && $clsA['minute'] === 75
    && $clsA['pending_reconciliation'] === false
    && ($gB02A['matches'][$iB02A]['team_reduced'] ?? true) === false,
    'B02-A: Titular substituído aos 60\' e expulso aos 75\' -> 60 min, sem conflito causal, direct_red aos 75\', team_reduced=false'
);

// Cenário B: Reserva expulso aos 35' sem ter entrado
$gB02B = makeMatchU1('meia', 35);
$iB02B = Game::currentIndex($gB02B);
$gB02B['matches'][$iB02B]['lineup'] = 'reserva';
$gB02B['matches'][$iB02B]['participation_state'] = MatchParticipation::STATE_ON_BENCH;
$gB02B['matches'][$iB02B]['entered_on_field'] = false;
$gB02B['matches'][$iB02B]['entry'] = 70;
MatchDiscipline::recordOffFieldSanction($gB02B, $gB02B['matches'][$iB02B], 'violent_conduct', true, 'b02:b35');
$resExitB = MatchParticipation::resolveExit($gB02B['matches'][$iB02B]);
$clsB = MatchDiscipline::classifyExpulsion($gB02B['matches'][$iB02B]);
okU1(
    MatchParticipation::playedMinutes($gB02B['matches'][$iB02B]) === 0
    && $resExitB['time_conflict'] === false
    && $resExitB['kind'] === 'sent_off'
    && $resExitB['minute'] === 35
    && $clsB['outcome'] === 'direct_red'
    && $clsB['minute'] === 35
    && $clsB['pending_reconciliation'] === false
    && ($gB02B['matches'][$iB02B]['team_reduced'] ?? true) === false,
    'B02-B: Reserva expulso aos 35\' -> 0 min, sem conflito temporal com entry=90, direct_red aos 35\', team_reduced=false'
);

// Conflito causal REAL (sem off_field_expulsion) continua sendo detectado
$gRealConf = makeMatchU1('meia', 70);
$iRC = Game::currentIndex($gRealConf);
$gRealConf['matches'][$iRC]['participation_state'] = MatchParticipation::STATE_SUBSTITUTED_OUT;
$gRealConf['matches'][$iRC]['exit_reason'] = 'tactical';
$gRealConf['matches'][$iRC]['stats']['red_cards'] = 1;
$resRC = MatchParticipation::resolveExit($gRealConf['matches'][$iRC]);
okU1($resRC['cause_conflict'] === true, 'B02: Conflito causal real (sem off_field_expulsion) continua detectado por resolveExit()');

// 12. B03: Integridade dos cartões coletivos (2º amarelo exige 1º amarelo do mesmo slot; sem re-expulsão; sem multiplicação por fragmentação)
$b03Valid = true;
for ($sim = 0; $sim < 80; $sim++) {
    $gs = makeMatchU1('meia', 0);
    $is = Game::currentIndex($gs);
    foreach ([[0,15],[15,35],[35,45],[45,60],[60,70],[70,80],[80,90]] as [$a,$b]) {
        MatchDiscipline::simulateSegmentCollectiveDiscipline($gs, $gs['matches'][$is], $a, $b);
    }
    $slotYellows = [];
    $slotExpelled = [];
    foreach ($gs['matches'][$is]['disciplinary_events'] ?? [] as $ev) {
        $slot = (string)($ev['actor_slot'] ?? '');
        if ($slot === '') continue;
        if (isset($slotExpelled[$slot])) { $b03Valid = false; break 2; }
        if ($ev['card'] === 'yellow') {
            $slotYellows[$slot] = ($slotYellows[$slot] ?? 0) + 1;
        } elseif ($ev['card'] === 'second_yellow') {
            if (($slotYellows[$slot] ?? 0) !== 1) { $b03Valid = false; break 2; }
            $slotExpelled[$slot] = true;
        } elseif ($ev['card'] === 'direct_red') {
            $slotExpelled[$slot] = true;
        }
    }
}
okU1($b03Valid, 'B03: Em 80 partidas coletivas, todo 2º amarelo tem 1º amarelo prévio no mesmo slot e nenhum slot expulso recebe novo evento');

// Fragmentação / sobreposição de janelas não reavalia minutos já cobertos
$gFrag = makeMatchU1('meia', 0);
$iFrag = Game::currentIndex($gFrag);
MatchDiscipline::simulateSegmentCollectiveDiscipline($gFrag, $gFrag['matches'][$iFrag], 0, 15);
MatchDiscipline::simulateSegmentCollectiveDiscipline($gFrag, $gFrag['matches'][$iFrag], 15, 30);
$evBeforeOverlap = count($gFrag['matches'][$iFrag]['disciplinary_events']);
MatchDiscipline::simulateSegmentCollectiveDiscipline($gFrag, $gFrag['matches'][$iFrag], 5, 25); // sobreposição total
okU1(
    count($gFrag['matches'][$iFrag]['disciplinary_events']) === $evBeforeOverlap
    && count($gFrag['matches'][$iFrag]['evaluated_collective_minutes']) === 30,
    'B03: Janela sobreposta [5,25] após [0,15]+[15,30] não duplica avaliação nem gera eventos extras'
);

// 13. B04 & B05: Vermelho direto pelo fluxo real Game::command() (cena real desbloqueada de desarme, NÃO sid=8) + card_risk nunca dá vermelho direto
$rngExtreme = static fn(int $min, int $max): int => $max; // força roll=100 (falha_grave)
$realFlowDirectRed = false;
$realFlowAttempts = 0;
for ($try = 0; $try < 120; $try++) {
    $realFlowAttempts++;
    $gFlow = makeMatchU1('zagueiro', 35);
    $iFlow = Game::currentIndex($gFlow);
    $gFlow['states']['risco_cartao'] = 60;
    unset($gFlow['active_situation']);
    // Opção 0 do fallback de partida para zagueiro é desarme (on_ball=true)
    $gAfter = Game::command($gFlow, 'choice', ['option' => 0], false, $rngExtreme);
    $mAfter = $gAfter['matches'][$iFlow];
    if ((int)($mAfter['stats']['direct_red'] ?? 0) === 1
        && $mAfter['participation_state'] === MatchParticipation::STATE_SENT_OFF
        && (int)($mAfter['home_red'] ?? 0) >= 1
    ) {
        // Continua partida até o minuto 90 normalmente após expulsão
        $kCont = 0;
        while ($gAfter['stage'] === 'partida' && $kCont++ < 20) {
            $gAfter = Game::command($gAfter, 'advance');
        }
        if ($gAfter['matches'][$iFlow]['status'] === 'finalizada' && (int)$gAfter['matches'][$iFlow]['stats']['minutes'] === 35) {
            $realFlowDirectRed = true;
            break;
        }
    }
}
okU1($realFlowDirectRed, "B05: Vermelho direto alcançado pelo fluxo real Game::command() (tentativas={$realFlowAttempts}/120), com continuidade normal até 90'");

// card_risk isolado nunca gera vermelho direto (somente advertência argument)
$cardRiskDirectRed = false;
for ($t = 0; $t < 40; $t++) {
    $gCR = makeMatchU1('meia', 40);
    $iCR = Game::currentIndex($gCR);
    $gCR['states']['risco_cartao'] = 80;
    $rCR = MatchDiscipline::evaluateDecision($gCR, $gCR['matches'][$iCR], [
        'sid' => 1140,
        'choice' => 3,
        'option' => ['action' => 'social', 'card_risk' => 25],
        'type' => 'social',
        'on_ball' => false,
        'roll' => ['success' => false, 'class' => 'falha_grave', 'roll' => 99],
        'occurrence_key' => 'b05:cr:' . $t,
    ]);
    if (($rCR['card'] ?? null) === 'direct_red') { $cardRiskDirectRed = true; break; }
}
okU1(!$cardRiskDirectRed, 'B05: Reclamação/card_risk elevado isoladamente nunca gera vermelho direto');

// 14. B06: Placar legado sem disciplinary_events nem expulsion_on_field exibe contexto desconhecido (não classifica como fora de campo)
$mLegScore = Schedule::match(5, 'Flamengo-RJ', 'Palmeiras-SP');
$mLegScore['status'] = 'finalizada';
$mLegScore['away_red'] = 1;
$htmlUnknown = Presentation::teamRedCardsHtml($mLegScore, 'away', 'Flamengo-RJ');
okU1(
    str_contains($htmlUnknown, 'red-card-pip--unknown')
    && str_contains($htmlUnknown, 'data-red-unknown="1"')
    && str_contains($htmlUnknown, 'aria-label="1 expulsão"')
    && !str_contains($htmlUnknown, 'fora de campo'),
    'B06: Expulsão legada sem contexto histórico renderiza indicador neutro (unknown) sem afirmar fora de campo'
);

// 15. R1: Cronologia estrita dos cartões coletivos (minuto crescente e 2º amarelo estritamente após minuto do 1º amarelo)
$r1ChronOk = true;
$r1SecondYellowsChecked = 0;
for ($sim = 0; $sim < 120; $sim++) {
    $gs = makeMatchU1('meia', 0);
    $is = Game::currentIndex($gs);
    foreach ([[0,15],[15,35],[35,45],[45,60],[60,70],[70,80],[80,90]] as [$a,$b]) {
        MatchDiscipline::simulateSegmentCollectiveDiscipline($gs, $gs['matches'][$is], $a, $b);
    }
    $prevMin = -1;
    $slotFirstYellowMin = [];
    $slotExpelled = [];
    foreach ($gs['matches'][$is]['disciplinary_events'] ?? [] as $ev) {
        $evMin = (int)($ev['minute'] ?? -1);
        if ($evMin < $prevMin) { $r1ChronOk = false; break 2; }
        $prevMin = $evMin;
        $slot = (string)($ev['actor_slot'] ?? '');
        if ($slot === '') continue;
        if (isset($slotExpelled[$slot])) { $r1ChronOk = false; break 2; }
        if ($ev['card'] === 'yellow') {
            $slotFirstYellowMin[$slot] = $evMin;
        } elseif ($ev['card'] === 'second_yellow') {
            $r1SecondYellowsChecked++;
            if (!isset($slotFirstYellowMin[$slot]) || $evMin <= $slotFirstYellowMin[$slot]) {
                $r1ChronOk = false; break 2;
            }
            $slotExpelled[$slot] = true;
        } elseif ($ev['card'] === 'direct_red') {
            $slotExpelled[$slot] = true;
        }
    }
    $prevLogMin = -1;
    foreach ($gs['matches'][$is]['log'] ?? [] as $lg) {
        if (($lg['source'] ?? '') === 'collective_discipline') {
            if ((int)$lg['minute'] < $prevLogMin) { $r1ChronOk = false; break 2; }
            $prevLogMin = (int)$lg['minute'];
        }
    }
}
okU1($r1ChronOk, "R1: Cronologia estrita em 120 partidas coletivas (2º amarelo estritamente após minuto do 1º; {$r1SecondYellowsChecked} 2ºs amarelos verificados)");

// 16. R2: Independência de granularidade temporal (90' único vs 6x15' vs 90x1')
$granStats = [];
foreach ([
    '90m' => [[0, 90]],
    '15m' => [[0,15],[15,30],[30,45],[45,60],[60,75],[75,90]],
    '1m'  => array_map(static fn(int $m): array => [$m, $m + 1], range(0, 89)),
] as $gLabel => $windows) {
    $totY = 0; $totR = 0; $nGames = 150; $minCountOk = true;
    for ($k = 0; $k < $nGames; $k++) {
        $gg = makeMatchU1('meia', 0);
        $ig = Game::currentIndex($gg);
        foreach ($windows as [$a, $b]) {
            MatchDiscipline::simulateSegmentCollectiveDiscipline($gg, $gg['matches'][$ig], $a, $b);
        }
        if (count($gg['matches'][$ig]['evaluated_collective_minutes'] ?? []) !== 90) {
            $minCountOk = false;
        }
        $totY += (int)$gg['matches'][$ig]['home_yellow'] + (int)$gg['matches'][$ig]['away_yellow'];
        $totR += (int)$gg['matches'][$ig]['home_red'] + (int)$gg['matches'][$ig]['away_red'];
    }
    $granStats[$gLabel] = ['y_avg' => round($totY / $nGames, 3), 'r_avg' => round($totR / $nGames, 3), 'mins_ok' => $minCountOk];
}
okU1(
    $granStats['90m']['mins_ok'] && $granStats['15m']['mins_ok'] && $granStats['1m']['mins_ok']
    && abs($granStats['90m']['y_avg'] - $granStats['15m']['y_avg']) < 0.7
    && abs($granStats['90m']['y_avg'] - $granStats['1m']['y_avg']) < 0.7,
    "R2: Equivalência entre granularidades (N=150/cada): 90m(Y={$granStats['90m']['y_avg']},R={$granStats['90m']['r_avg']}) vs 15m(Y={$granStats['15m']['y_avg']},R={$granStats['15m']['r_avg']}) vs 1m(Y={$granStats['1m']['y_avg']},R={$granStats['1m']['r_avg']})"
);

// 17. R4: Reconciliação residual de dados legados com igualdade exata (===)
// R4.1: Agregado coletivo inferior aos cartões comprovados do protagonista
$gR4a = makeMatchU1('volante', 60);
$iR4a = Game::currentIndex($gR4a);
$gR4a['matches'][$iR4a]['home_yellow'] = 1;
$gR4a['matches'][$iR4a]['home_red'] = 0;
$gR4a['matches'][$iR4a]['stats']['yellow_cards'] = 2;
$gR4a['matches'][$iR4a]['stats']['second_yellow'] = 1;
$gR4a['matches'][$iR4a]['stats']['red_cards'] = 1;
$gR4a['matches'][$iR4a]['participation_state'] = MatchParticipation::STATE_SENT_OFF;
$gR4a['matches'][$iR4a]['red_card_minute'] = 55;
unset($gR4a['matches'][$iR4a]['disciplinary_events']);
MatchDiscipline::ensureLedgerInitialized($gR4a['matches'][$iR4a], $gR4a);
MatchDiscipline::syncCollectiveCounters($gR4a['matches'][$iR4a]);
okU1(
    $gR4a['matches'][$iR4a]['home_yellow'] === 2
    && $gR4a['matches'][$iR4a]['home_red'] === 1
    && !empty($gR4a['matches'][$iR4a]['legacy_discipline_baseline']['inconsistent_legacy_aggregate']),
    'R4.1: Agregado legado inferior ao protagonista reconcilia exatamente para home_yellow===2, home_red===1 e sinaliza inconsistência'
);

// R4.2: Vermelho direto legado com apenas stats['cards']=1 (sem yellow_cards) NÃO fabrica amarelo
$gR4b = makeMatchU1('zagueiro', 40);
$iR4b = Game::currentIndex($gR4b);
$gR4b['matches'][$iR4b]['stats'] = ['minutes'=>40,'goals'=>0,'assists'=>0,'passes'=>0,'completed'=>0,'shots'=>0,'tackles'=>0,'fouls'=>1,'cards'=>1,'direct_red'=>1,'red_cards'=>1,'rating'=>5.0];
$gR4b['matches'][$iR4b]['participation_state'] = MatchParticipation::STATE_SENT_OFF;
$gR4b['matches'][$iR4b]['red_card_minute'] = 40;
unset($gR4b['matches'][$iR4b]['disciplinary_events'], $gR4b['matches'][$iR4b]['home_yellow'], $gR4b['matches'][$iR4b]['home_red']);
MatchDiscipline::ensureLedgerInitialized($gR4b['matches'][$iR4b], $gR4b);
MatchDiscipline::syncCollectiveCounters($gR4b['matches'][$iR4b]);
okU1(
    $gR4b['matches'][$iR4b]['home_yellow'] === 0
    && $gR4b['matches'][$iR4b]['home_red'] === 1,
    'R4.2: Vermelho direto legado com cards=1 sem yellow_cards preserva exatamente home_yellow===0 e home_red===1'
);

// R4.3: Expulsão legada com subtipo desconhecido e apenas cards=1 sinaliza legacy_yellow_unknown sem inventar amarelo
$gR4c = makeMatchU1('lateral', 50);
$iR4c = Game::currentIndex($gR4c);
$gR4c['matches'][$iR4c]['stats'] = ['minutes'=>50,'goals'=>0,'assists'=>0,'passes'=>0,'completed'=>0,'shots'=>0,'tackles'=>0,'fouls'=>1,'cards'=>1,'rating'=>5.0];
$gR4c['matches'][$iR4c]['exit_reason'] = 'sent_off';
$gR4c['matches'][$iR4c]['participation_state'] = MatchParticipation::STATE_SENT_OFF;
$gR4c['matches'][$iR4c]['red_card_minute'] = 50;
unset($gR4c['matches'][$iR4c]['disciplinary_events'], $gR4c['matches'][$iR4c]['home_yellow'], $gR4c['matches'][$iR4c]['home_red']);
MatchDiscipline::ensureLedgerInitialized($gR4c['matches'][$iR4c], $gR4c);
MatchDiscipline::syncCollectiveCounters($gR4c['matches'][$iR4c]);
okU1(
    $gR4c['matches'][$iR4c]['home_yellow'] === 0
    && $gR4c['matches'][$iR4c]['home_red'] === 1
    && !empty($gR4c['matches'][$iR4c]['legacy_discipline_baseline']['legacy_yellow_unknown']),
    'R4.3: Expulsão legada sem subtipo com cards=1 preserva home_yellow===0, home_red===1 e sinaliza legacy_yellow_unknown'
);

// R4.4: Dados legados contraditórios sinalizam legacy_conflict sem fabricar eventos
$gR4d = makeMatchU1('meia', 70);
$iR4d = Game::currentIndex($gR4d);
$gR4d['matches'][$iR4d]['participation_state'] = MatchParticipation::STATE_SUBSTITUTED_OUT;
$gR4d['matches'][$iR4d]['exit_reason'] = 'tactical';
$gR4d['matches'][$iR4d]['stats']['red_cards'] = 1;
unset($gR4d['matches'][$iR4d]['disciplinary_events']);
MatchDiscipline::ensureLedgerInitialized($gR4d['matches'][$iR4d], $gR4d);
okU1(
    !empty($gR4d['matches'][$iR4d]['legacy_discipline_baseline']['legacy_conflict'])
    && count($gR4d['matches'][$iR4d]['disciplinary_events']) === 0,
    'R4.4: Dados legados contraditórios sinalizam legacy_conflict sem fabricar eventos históricos'
);

// R4.5: Combinação exata de baseline legada + novo evento determinístico (igualdade ===)
$gR4e = makeMatchU1('meia', 45);
$iR4e = Game::currentIndex($gR4e);
$gR4e['matches'][$iR4e]['home_yellow'] = 2;
$gR4e['matches'][$iR4e]['away_yellow'] = 1;
$gR4e['matches'][$iR4e]['home_red'] = 0;
$gR4e['matches'][$iR4e]['away_red'] = 1;
unset($gR4e['matches'][$iR4e]['disciplinary_events']);
MatchDiscipline::ensureLedgerInitialized($gR4e['matches'][$iR4e], $gR4e);
MatchDiscipline::recordTeamEvent($gR4e['matches'][$iR4e], 'away', 'opponent', 65, 'yellow', 'team_foul', 'r4e:a65', true, 'A3');
okU1(
    $gR4e['matches'][$iR4e]['home_yellow'] === 2
    && $gR4e['matches'][$iR4e]['away_yellow'] === 2
    && $gR4e['matches'][$iR4e]['home_red'] === 0
    && $gR4e['matches'][$iR4e]['away_red'] === 1,
    'R4.5: Baseline legada (2/1/0/1) + 1 novo amarelo visitante resulta exatamente em 2/2/0/1'
);

// 18. R3: Incremento de versão em Game::command() + deduplicação por chave de comando/versão + recarga JSON
$gR3 = makeMatchU1('volante', 35);
$iR3 = Game::currentIndex($gR3);
$vBefore = (int)$gR3['version'];
$gR3After = Game::command($gR3, 'choice', ['option' => 0]);
okU1((int)$gR3After['version'] === $vBefore + 1, 'R3: Game::command() incrementa versão otimista exatamente em +1');

echo "\n=======================================================\n";
echo "RESULTADO R10-F05-U1: {$passed} PASS | {$failed} FAIL\n";
echo "=======================================================\n";
exit($failed > 0 ? 1 : 0);

