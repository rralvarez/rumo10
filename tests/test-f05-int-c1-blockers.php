<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$passed = 0;
$failed = 0;

function okC1(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        echo "  [FAIL] {$label}\n";
    }
}

function makeMatchC1(string $pos = 'volante', int $minute = 40): array {
    $g = Game::legacyCreate('C1 Tester', 'São Paulo', 'SP', $pos);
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
    $m['expected_goals'] = ['hg' => 1.0, 'ag' => 1.0];
    $m['player_attack_share'] = 0.20;
    $m['stats'] = Schedule::stats();
    $m['log'] = [];
    unset($m);
    return $g;
}

echo "=== SUÍTE R10-F05-INT-C1: REGRESSÃO DOS 3 BLOQUEADORES P1 ===\n";

// -------------------------------------------------------------------------
// INT-C1-A (F05-AUD-04-01): Reconciliação disciplinar individual (Testes 3.1 A-F)
// -------------------------------------------------------------------------
// A. Save legado com cards=1, sem yellow_cards, recebendo novo amarelo -> 2º amarelo + expulsão
$gA = makeMatchC1('volante', 45);
$iA = Game::currentIndex($gA);
$gA['matches'][$iA]['stats'] = ['minutes'=>0,'goals'=>0,'assists'=>0,'passes'=>0,'completed'=>0,'shots'=>0,'tackles'=>0,'fouls'=>1,'cards'=>1,'rating'=>0];
$resA = MatchDiscipline::recordFoul($gA, $gA['matches'][$iA], 'late_tackle', false, 'c1a:A');
okC1(
    $resA['card'] === 'second_yellow'
    && $gA['matches'][$iA]['stats']['yellow_cards'] === 2
    && $gA['matches'][$iA]['stats']['second_yellow'] === 1
    && $gA['matches'][$iA]['stats']['red_cards'] === 1
    && $gA['matches'][$iA]['home_yellow'] === 2
    && $gA['matches'][$iA]['home_red'] === 1
    && $gA['matches'][$iA]['participation_state'] === MatchParticipation::STATE_SENT_OFF
    && !empty($gA['matches'][$iA]['team_reduced'])
    && MatchDiscipline::classifyExpulsion($gA['matches'][$iA])['outcome'] === 'second_yellow',
    '3.1-A: Save legado cards=1 (sem yellow_cards) + novo amarelo -> second_yellow, home_yellow===2, home_red===1, SENT_OFF'
);

// B. Save legado com cards=1 (sem yellow_cards) recebendo vermelho direto -> preserva 1 amarelo, direct_red=1, second_yellow=0
$gB = makeMatchC1('zagueiro', 50);
$iB = Game::currentIndex($gB);
$gB['matches'][$iB]['stats'] = ['minutes'=>0,'goals'=>0,'assists'=>0,'passes'=>0,'completed'=>0,'shots'=>0,'tackles'=>0,'fouls'=>1,'cards'=>1,'rating'=>0];
$resB = MatchDiscipline::recordFoul($gB, $gB['matches'][$iB], 'violent_conduct', true, 'c1a:B');
okC1(
    $resB['card'] === 'direct_red'
    && $gB['matches'][$iB]['stats']['yellow_cards'] === 1
    && $gB['matches'][$iB]['stats']['direct_red'] === 1
    && $gB['matches'][$iB]['stats']['second_yellow'] === 0
    && $gB['matches'][$iB]['home_yellow'] === 1
    && $gB['matches'][$iB]['home_red'] === 1
    && MatchDiscipline::classifyExpulsion($gB['matches'][$iB])['outcome'] === 'direct_red',
    '3.1-B: Save legado cards=1 + vermelho direto -> preserva yellow_cards===1, direct_red===1, second_yellow===0'
);

// C. Reserva com advertência anterior (cards=1) recebendo nova sanção fora de campo -> 2º amarelo sem team_reduced
$gC = makeMatchC1('meia', 40);
$iC = Game::currentIndex($gC);
$gC['matches'][$iC]['lineup'] = 'reserva';
$gC['matches'][$iC]['participation_state'] = MatchParticipation::STATE_ON_BENCH;
$gC['matches'][$iC]['entered_on_field'] = false;
$gC['matches'][$iC]['entry'] = 70;
$gC['matches'][$iC]['stats']['cards'] = 1;
unset($gC['matches'][$iC]['stats']['yellow_cards']);
$resC = MatchDiscipline::recordOffFieldSanction($gC, $gC['matches'][$iC], 'dissent', false, 'c1a:C');
okC1(
    $resC['card'] === 'second_yellow'
    && $gC['matches'][$iC]['stats']['yellow_cards'] === 2
    && $gC['matches'][$iC]['stats']['second_yellow'] === 1
    && ($gC['matches'][$iC]['team_reduced'] ?? true) === false
    && MatchParticipation::playedMinutes($gC['matches'][$iC]) === 0
    && $gC['matches'][$iC]['home_yellow'] === 2
    && $gC['matches'][$iC]['home_red'] === 1,
    '3.1-C: Reserva com cards=1 recebendo sanção fora de campo -> second_yellow, 0 min, team_reduced=false'
);

// D. Jogador substituído aos 60' com cards=1 recebendo nova sanção fora de campo aos 75' -> preserva saída 60' + 2º amarelo
$gD = makeMatchC1('lateral', 60);
$iD = Game::currentIndex($gD);
$gD['matches'][$iD]['stats']['cards'] = 1;
unset($gD['matches'][$iD]['stats']['yellow_cards']);
MatchParticipation::recordExit($gD['matches'][$iD], $gD, 60, 'tactical');
$gD['matches'][$iD]['minute'] = 75;
$resD = MatchDiscipline::recordOffFieldSanction($gD, $gD['matches'][$iD], 'dissent', false, 'c1a:D');
okC1(
    $resD['card'] === 'second_yellow'
    && $gD['matches'][$iD]['participation_state'] === MatchParticipation::STATE_SUBSTITUTED_OUT
    && (int)$gD['matches'][$iD]['exit'] === 60
    && MatchParticipation::playedMinutes($gD['matches'][$iD]) === 60
    && ($gD['matches'][$iD]['team_reduced'] ?? true) === false
    && MatchDiscipline::classifyExpulsion($gD['matches'][$iD])['outcome'] === 'second_yellow'
    && MatchDiscipline::classifyExpulsion($gD['matches'][$iD])['minute'] === 75,
    '3.1-D: Substituído aos 60\' com cards=1 + sanção aos 75\' -> preserva 60 min, second_yellow aos 75\', team_reduced=false'
);

// E. Save com subtipo desconhecido ou conflito disciplinar não inventa yellow_cards
$gE = makeMatchC1('volante', 55);
$iE = Game::currentIndex($gE);
$gE['matches'][$iE]['stats'] = ['minutes'=>55,'goals'=>0,'assists'=>0,'passes'=>0,'completed'=>0,'shots'=>0,'tackles'=>0,'fouls'=>1,'cards'=>1,'rating'=>5.0];
$gE['matches'][$iE]['exit_reason'] = 'sent_off';
$gE['matches'][$iE]['participation_state'] = MatchParticipation::STATE_SENT_OFF;
$gE['matches'][$iE]['red_card_minute'] = 55;
$infE = MatchDiscipline::reconcileIndividualStats($gE['matches'][$iE]);
okC1(
    $infE['yellow_unknown'] === true
    && !array_key_exists('yellow_cards', $gE['matches'][$iE]['stats']),
    '3.1-E: Expulsão legada de subtipo desconhecido com cards=1 não inventa yellow_cards'
);

// F. Recarga JSON + encerramento oficial preserva contadores exatos
$jsonA = json_encode($gA, JSON_THROW_ON_ERROR);
$reA = json_decode($jsonA, true, 512, JSON_THROW_ON_ERROR);
$reA['official'] = true;
MatchDiscipline::finalizeOfficialCounters($reA, $reA['matches'][$iA]);
MatchDiscipline::finalizeOfficialCounters($reA, $reA['matches'][$iA]);
okC1($reA['matches'][$iA]['home_yellow'] === 2 && $reA['matches'][$iA]['home_red'] === 1, '3.1-F: Recarga e encerramento idempotente preservam home_yellow===2 e home_red===1');

// -------------------------------------------------------------------------
// INT-C1-B (F05-AUD-05-01): Reconciliação de mutação de writer antigo em memória
// -------------------------------------------------------------------------
$gMW = makeMatchC1('volante', 20);
$iMW = Game::currentIndex($gMW);
MatchDiscipline::ensureLedgerInitialized($gMW['matches'][$iMW], $gMW);
// Writer antigo grava 1º amarelo sem tocar em disciplinary_events
$gMW['matches'][$iMW]['stats']['yellow_cards'] = 1;
$gMW['matches'][$iMW]['stats']['cards'] = 1;
MatchDiscipline::syncCollectiveCounters($gMW['matches'][$iMW]);
okC1($gMW['matches'][$iMW]['home_yellow'] === 1 && $gMW['matches'][$iMW]['home_red'] === 0, '4.1-Unit: syncCollectiveCounters() reconcilia amarelo gravado por writer antigo (home_yellow===1)');
// Reexecução não duplica
MatchDiscipline::syncCollectiveCounters($gMW['matches'][$iMW]);
okC1($gMW['matches'][$iMW]['home_yellow'] === 1, '4.1-Unit: reexecução de syncCollectiveCounters() não duplica delta de writer antigo');

// -------------------------------------------------------------------------
// INT-C1-C (F05-AUD-07-01): Orçamento ofensivo estritamente temporal (Testes 5.1 A-I)
// -------------------------------------------------------------------------
function makeBudgetMatch(): array {
    $m = Schedule::match(1, 'HomeFC', 'AwayFC');
    $m['balance_version'] = MatchBalance::VERSION;
    $m['expected_goals'] = ['hg' => 1.0, 'ag' => 1.0];
    $m['player_attack_share'] = 0.20;
    $m['background_expected_spent'] = 1.0;
    $m['personal_expected_spent'] = 0.0;
    return $m;
}

// A. Teto consumido, sem expulsão -> 0.0
$m5A = makeBudgetMatch();
okC1(abs(MatchBalance::collectiveMean($m5A, 'hg', 'HomeFC', 70, 80) - 0.0) < 1e-9, '5.1-A: Teto consumido sem expulsão retorna 0.0');

// B. Reprodução exata do Codex: teto consumido (1.0), vermelho adversário aos 85', consulta [70,80] -> 0.0
$m5B = makeBudgetMatch();
MatchDiscipline::recordTeamEvent($m5B, 'away', 'opponent', 85, 'direct_red', 'team_expulsion', 'c1c:a85', true, 'A4');
okC1(abs(MatchBalance::collectiveMean($m5B, 'hg', 'HomeFC', 70, 80) - 0.0) < 1e-9, '5.1-B (Codex repro): Teto consumido + vermelho adversário aos 85\' retorna 0.0 em [70,80]');

// C. Teto consumido (1.0), vermelho adversário no interior [70,80] aos 75' -> somente parcela [75,80] = 0.20 * 5/90
$m5C = makeBudgetMatch();
MatchDiscipline::recordTeamEvent($m5C, 'away', 'opponent', 75, 'direct_red', 'team_expulsion', 'c1c:a75', true, 'A4');
$val5C = MatchBalance::collectiveMean($m5C, 'hg', 'HomeFC', 70, 80);
$exp5C = 1.0 * 0.20 * (5.0 / 90.0);
okC1(abs($val5C - $exp5C) < 1e-6, sprintf('5.1-C: Vermelho adversário aos 75\' libera apenas parcela pós-75 (obtido=%.6f, esperado=%.6f)', $val5C, $exp5C));

// D. Expulsão no minuto final do segmento (80' em [70,80]) -> 0.0
$m5D = makeBudgetMatch();
MatchDiscipline::recordTeamEvent($m5D, 'away', 'opponent', 80, 'direct_red', 'team_expulsion', 'c1c:a80', true, 'A4');
okC1(abs(MatchBalance::collectiveMean($m5D, 'hg', 'HomeFC', 70, 80) - 0.0) < 1e-9, '5.1-D: Expulsão no minuto final (80\') de [70,80] retorna 0.0');

// E. Superioridade (away 30') seguida de igualdade (home 60'): [60,90] sem ganho adicional de orçamento
$m5E = makeBudgetMatch();
$m5E['background_expected_spent'] = 1.0 + 1.0 * 0.20 * (30.0 / 90.0); // orçamento até 60' já integralmente consumido
MatchDiscipline::recordTeamEvent($m5E, 'away', 'opponent', 30, 'direct_red', 'team_expulsion', 'c1c:e30', true, 'A4');
MatchDiscipline::recordTeamEvent($m5E, 'home', 'teammate', 60, 'direct_red', 'team_expulsion', 'c1c:e60', true, 'H4');
okC1(abs(MatchBalance::collectiveMean($m5E, 'hg', 'HomeFC', 60, 90) - 0.0) < 1e-9, '5.1-E: Superioridade seguida de igualdade (10v10 aos 60\') não libera orçamento extra em [60,90]');

// F. Inferioridade (home 30') seguida de igualdade (away 60'): [60,90] volta à razão 1.0
$m5F = makeBudgetMatch();
$m5F['background_expected_spent'] = 0.0;
MatchDiscipline::recordTeamEvent($m5F, 'home', 'teammate', 30, 'direct_red', 'team_expulsion', 'c1c:f30', true, 'H4');
MatchDiscipline::recordTeamEvent($m5F, 'away', 'opponent', 60, 'direct_red', 'team_expulsion', 'c1c:f60', true, 'A4');
$val5F = MatchBalance::collectiveMean($m5F, 'hg', 'HomeFC', 60, 90);
okC1(abs($val5F - (1.0 * 30.0 / 90.0)) < 1e-6, '5.1-F: Inferioridade seguida de igualdade retorna expectativa normal 1.0 em [60,90]');

// G. Múltiplas expulsões em minutos distintos (away 40', away 70') preservam teto provisório 1.20
$m5G = makeBudgetMatch();
$m5G['background_expected_spent'] = 0.0;
MatchDiscipline::recordTeamEvent($m5G, 'away', 'opponent', 40, 'direct_red', 'team_expulsion', 'c1c:g40', true, 'A4');
MatchDiscipline::recordTeamEvent($m5G, 'away', 'opponent', 70, 'direct_red', 'team_expulsion', 'c1c:g70', true, 'A5');
$val5G = MatchBalance::collectiveMean($m5G, 'hg', 'HomeFC', 70, 80);
okC1(abs($val5G - (1.0 * (10.0 / 90.0) * 1.20)) < 1e-6, '5.1-G: Múltiplas expulsões adversárias preservam fator 1.20 sem empilhamento arbitrário');

// H. Expulsão fora de campo (banco) nunca amplia orçamento ofensivo
$m5H = makeBudgetMatch();
MatchDiscipline::recordTeamEvent($m5H, 'away', 'opponent', 30, 'direct_red', 'team_expulsion', 'c1c:h30', false, 'A9');
okC1(abs(MatchBalance::collectiveMean($m5H, 'hg', 'HomeFC', 70, 80) - 0.0) < 1e-9, '5.1-H: Expulsão adversária fora de campo (on_field=false) mantém orçamento inalterado (0.0)');

// I. Segmentos fragmentados [70,75]+[75,80] produzem soma exata igual a [70,80]
$m5I = makeBudgetMatch();
MatchDiscipline::recordTeamEvent($m5I, 'away', 'opponent', 75, 'direct_red', 'team_expulsion', 'c1c:i75', true, 'A4');
$p1 = MatchBalance::collectiveMean($m5I, 'hg', 'HomeFC', 70, 75);
$p2 = MatchBalance::collectiveMean($m5I, 'hg', 'HomeFC', 75, 80);
okC1(abs($p1 - 0.0) < 1e-9 && abs(($p1 + $p2) - $val5C) < 1e-9, '5.1-I: Fragmentação [70,75]+[75,80] produz [70,75]===0.0 e soma idêntica a [70,80]');

echo "\n=======================================================\n";
echo "RESULTADO R10-F05-INT-C1: {$passed} PASS | {$failed} FAIL\n";
echo "=======================================================\n";
exit($failed > 0 ? 1 : 0);

