<?php
declare(strict_types=1);

/**
 * Suíte determinística R10-F05-INT-C2:
 * - Identidade e proveniência disciplinar (F05-AUD-05-02)
 * - Matriz mínima de cenários (1..12 + serialização/recarga + controles determinísticos F07 pós-expulsão)
 * - Coerência entre ledger, contadores, minutos de expulsão, inferioridade numérica, MatchBalance e estatísticas
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

$pass = 0;
$fail = 0;

function okC2(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
    } else {
        $fail++;
        echo "FAIL: {$label}\n";
    }
}

function makeBaseGame(string $club = 'Club A', string $position = 'centroavante'): array {
    $g = Game::legacyCreate('Teste C2', 'São Paulo', 'SP', $position);
    $g['club'] = $club;
    $g['official'] = true;
    $g['skills']['finalizacao']['value'] = 78;
    $g['states']['lideranca'] = 75;
    $g['states']['confianca_treinador'] = 75;
    return $g;
}

function makeBaseMatch(string $home = 'Club A', string $away = 'Club B', int $minute = 35): array {
    return [
        'home' => $home,
        'away' => $away,
        'home_overall' => 70,
        'away_overall' => 70,
        'minute' => $minute,
        'entry' => 0,
        'exit' => 90,
        'status' => 'em_andamento',
        'participation_state' => MatchParticipation::STATE_ON_FIELD,
        'balance_version' => MatchBalance::VERSION,
        'expected_goals' => ['hg' => 1.5, 'ag' => 1.5],
        'player_attack_share' => 0.5,
        'stats' => Schedule::stats(),
        'log' => [],
    ];
}

echo "=== SUÍTE R10-F05-INT-C2: IDENTIDADE DISCIPLINAR E MULTIPLICIDADE (AUD-05-02) ===\n";

// -------------------------------------------------------------------------
// CENÁRIO 1: Protagonista e companheiro expulsos no mesmo minuto (35')
// 1A: Companheiro estruturado + Protagonista via evidência externa (repro exata AUD-05-02)
// -------------------------------------------------------------------------
$g1 = makeBaseGame('Club A');
$m1 = makeBaseMatch('Club A', 'Club B', 35);
MatchDiscipline::recordTeamEvent($m1, 'home', 'teammate', 35, 'direct_red', 'team_expulsion', 'min:35:home:r:H1', true, 'H1');
$m1['participation_state'] = MatchParticipation::STATE_SENT_OFF;
$m1['exited_minute'] = 35;
$m1['exit_reason'] = 'sent_off';
$m1['red_card_minute'] = 35;
$m1['team_reduced'] = true;
$m1['expulsion_on_field'] = true;
$m1['stats']['red_cards'] = 1;
$m1['stats']['direct_red'] = 1;
$m1['stats']['cards'] = 1;
MatchDiscipline::syncCollectiveCounters($m1, $g1);
$r1 = MatchDiscipline::onFieldRedMinutes($m1, 'Club A');
okC2(
    $m1['home_red'] === 2 && $m1['away_red'] === 0 && $m1['home_on_field_red_minutes'] === [35, 35] && $r1['home'] === [35, 35],
    'C1A: Companheiro estruturado (35) + protagonista externo (35) preservam home_red=2 e onFieldRedMinutes=[35,35]'
);

// 1B: Companheiro estruturado + Protagonista estruturado no mesmo minuto (35')
$g1b = makeBaseGame('Club A');
$m1b = makeBaseMatch('Club A', 'Club B', 35);
MatchDiscipline::recordTeamEvent($m1b, 'home', 'teammate', 35, 'direct_red', 'team_expulsion', 'min:35:home:r:H1', true, 'H1');
MatchDiscipline::recordFoul($g1b, $m1b, 'violent_conduct', true, 'cmd:c1b:35');
$r1b = MatchDiscipline::onFieldRedMinutes($m1b, 'Club A');
okC2(
    $m1b['home_red'] === 2 && $r1b['home'] === [35, 35] && count($m1b['disciplinary_events']) === 2,
    'C1B: Companheiro estruturado (35) + protagonista estruturado (35) preservam home_red=2 e [35,35]'
);

// -------------------------------------------------------------------------
// CENÁRIO 2: Dois companheiros distintos expulsos no mesmo minuto (35')
// -------------------------------------------------------------------------
$g2 = makeBaseGame('Club A');
$m2 = makeBaseMatch('Club A', 'Club B', 35);
MatchDiscipline::recordTeamEvent($m2, 'home', 'teammate', 35, 'direct_red', 'team_expulsion', 'min:35:home:r:H1', true, 'H1');
MatchDiscipline::recordTeamEvent($m2, 'home', 'teammate', 35, 'direct_red', 'team_expulsion', 'min:35:home:r:H2', true, 'H2');
MatchDiscipline::syncCollectiveCounters($m2, $g2);
$r2 = MatchDiscipline::onFieldRedMinutes($m2, 'Club A');
okC2(
    $m2['home_red'] === 2 && $r2['home'] === [35, 35],
    'C2: Dois companheiros distintos (H1, H2) expulsos aos 35 preservam [35,35]'
);

// -------------------------------------------------------------------------
// CENÁRIO 3: Expulsões simultâneas em equipes opostas + coerência MatchBalance
// Mandante: 2 expulsões aos 35' (companheiro + protagonista externo); Visitante: 1 expulsão aos 35'
// Em [40, 80], net = 2 - 1 = +1 -> mandante em inferioridade (0.75) e visitante em superioridade (1.20)
// -------------------------------------------------------------------------
$g3 = makeBaseGame('Club A');
$m3 = makeBaseMatch('Club A', 'Club B', 35);
MatchDiscipline::recordTeamEvent($m3, 'home', 'teammate', 35, 'direct_red', 'team_expulsion', 'min:35:home:r:H1', true, 'H1');
MatchDiscipline::recordTeamEvent($m3, 'away', 'opponent', 35, 'direct_red', 'team_expulsion', 'min:35:away:r:A1', true, 'A1');
$m3['participation_state'] = MatchParticipation::STATE_SENT_OFF;
$m3['exited_minute'] = 35;
$m3['exit_reason'] = 'sent_off';
$m3['red_card_minute'] = 35;
$m3['team_reduced'] = true;
$m3['expulsion_on_field'] = true;
$m3['stats']['red_cards'] = 1;
$m3['stats']['direct_red'] = 1;
$m3['stats']['cards'] = 1;
MatchDiscipline::syncCollectiveCounters($m3, $g3);
$r3 = MatchDiscipline::onFieldRedMinutes($m3, 'Club A');
$m3CopyH = $m3;
$m3CopyA = $m3;
$meanHome = MatchBalance::collectiveMean($m3CopyH, 'hg', 'Club A', 40, 80);
$meanAway = MatchBalance::collectiveMean($m3CopyA, 'ag', 'Club A', 40, 80);
$expectedHome = (1.5 * 40 / 90.0) * 0.75;
$expectedAway = (1.5 * 40 / 90.0) * 1.20;
okC2(
    $r3['home'] === [35, 35] && $r3['away'] === [35]
    && abs($meanHome - $expectedHome) < 1e-6
    && abs($meanAway - $expectedAway) < 1e-6,
    'C3: Expulsões simultâneas em equipes opostas (2 vs 1 aos 35) produzem inferioridade real (0.75 / 1.20) no MatchBalance'
);

// -------------------------------------------------------------------------
// CENÁRIO 4: Expulsões em minutos diferentes (20' e 65')
// -------------------------------------------------------------------------
$g4 = makeBaseGame('Club A');
$m4 = makeBaseMatch('Club A', 'Club B', 65);
MatchDiscipline::recordTeamEvent($m4, 'home', 'teammate', 65, 'direct_red', 'team_expulsion', 'min:65:home:r:H2', true, 'H2');
MatchDiscipline::recordTeamEvent($m4, 'home', 'teammate', 20, 'direct_red', 'team_expulsion', 'min:20:home:r:H1', true, 'H1');
MatchDiscipline::syncCollectiveCounters($m4, $g4);
$r4 = MatchDiscipline::onFieldRedMinutes($m4, 'Club A');
okC2(
    $m4['home_red'] === 2 && $r4['home'] === [20, 65],
    'C4: Expulsões em minutos diferentes (65 e 20) são ordenadas como [20,65]'
);

// -------------------------------------------------------------------------
// CENÁRIO 5: Mesmo evento repetido com o mesmo identificador (id ou occurrence_key)
// -------------------------------------------------------------------------
$g5 = makeBaseGame('Club A');
$m5 = makeBaseMatch('Club A', 'Club B', 35);
$ev5a = MatchDiscipline::recordTeamEvent($m5, 'home', 'teammate', 35, 'direct_red', 'team_expulsion', 'min:35:home:r:H1', true, 'H1');
$ev5b = MatchDiscipline::recordTeamEvent($m5, 'home', 'teammate', 35, 'direct_red', 'team_expulsion', 'min:35:home:r:H1', true, 'H1');
// Mesmo se duplicado diretamente no array disciplinary_events com mesmo id ou mesma occurrence_key:
$m5['disciplinary_events'][] = $ev5a['event'];
$dupOcc = $ev5a['event'];
$dupOcc['id'] = 'ev:different:id:same:occ';
$m5['disciplinary_events'][] = $dupOcc;
MatchDiscipline::syncCollectiveCounters($m5, $g5);
$r5 = MatchDiscipline::onFieldRedMinutes($m5, 'Club A');
okC2(
    $ev5a['recorded'] === true && $ev5b['recorded'] === false
    && $m5['home_red'] === 1 && $r5['home'] === [35],
    'C5: Mesmo evento repetido (por id ou occurrence_key) é deduplicado sem perder nem duplicar'
);

// -------------------------------------------------------------------------
// CENÁRIO 6: Expulsão legada já representada na baseline (não duplica, mas soma companheiro no mesmo minuto)
// -------------------------------------------------------------------------
$g6 = makeBaseGame('Club A');
$m6 = makeBaseMatch('Club A', 'Club B', 30);
$m6['participation_state'] = MatchParticipation::STATE_SENT_OFF;
$m6['exited_minute'] = 30;
$m6['exit_reason'] = 'sent_off';
$m6['red_card_minute'] = 30;
$m6['team_reduced'] = true;
$m6['expulsion_on_field'] = true;
$m6['stats']['red_cards'] = 1;
$m6['stats']['direct_red'] = 1;
$m6['stats']['cards'] = 1;
MatchDiscipline::ensureLedgerInitialized($m6, $g6);
MatchDiscipline::syncCollectiveCounters($m6, $g6);
$r6a = MatchDiscipline::onFieldRedMinutes($m6, 'Club A');
okC2(
    $m6['home_red'] === 1 && $r6a['home'] === [30] && count($m6['disciplinary_events']) === 0,
    'C6A: Expulsão legada na baseline (30) conta 1 única vez sem fabricar evento histórico'
);
// Companheiro expulso aos 30' além da expulsão legada do protagonista aos 30':
MatchDiscipline::recordTeamEvent($m6, 'home', 'teammate', 30, 'direct_red', 'team_expulsion', 'min:30:home:r:H1', true, 'H1');
MatchDiscipline::syncCollectiveCounters($m6, $g6);
$r6b = MatchDiscipline::onFieldRedMinutes($m6, 'Club A');
okC2(
    $m6['home_red'] === 2 && $r6b['home'] === [30, 30],
    'C6B: Expulsão legada na baseline (30) + companheiro estruturado (30) preservam multiplicidade [30,30]'
);

// -------------------------------------------------------------------------
// CENÁRIO 7: Expulsão individual externa ainda não representada (sem baseline e sem evento estruturado)
// -------------------------------------------------------------------------
$g7 = makeBaseGame('Club A');
$m7 = makeBaseMatch('Club A', 'Club B', 42);
MatchDiscipline::ensureLedgerInitialized($m7, $g7); // inicializado limpo (sem expulsão prévia)
$m7['participation_state'] = MatchParticipation::STATE_SENT_OFF;
$m7['exited_minute'] = 42;
$m7['exit_reason'] = 'sent_off';
$m7['red_card_minute'] = 42;
$m7['team_reduced'] = true;
$m7['expulsion_on_field'] = true;
$m7['stats']['red_cards'] = 1;
$m7['stats']['direct_red'] = 1;
$m7['stats']['cards'] = 1;
MatchDiscipline::syncCollectiveCounters($m7, $g7);
$r7 = MatchDiscipline::onFieldRedMinutes($m7, 'Club A');
okC2(
    $m7['home_red'] === 1 && $r7['home'] === [42] && count($m7['disciplinary_events']) === 0,
    'C7: Expulsão individual externa não representada entra em home_red=1 e [42] sem fabricar evento'
);

// -------------------------------------------------------------------------
// CENÁRIO 8: Protagonista já representado em evento estruturado (não duplica por team_reduced)
// -------------------------------------------------------------------------
$g8 = makeBaseGame('Club A');
$m8 = makeBaseMatch('Club A', 'Club B', 50);
MatchDiscipline::recordFoul($g8, $m8, 'violent_conduct', true, 'cmd:c8:50');
MatchDiscipline::syncCollectiveCounters($m8, $g8);
$r8 = MatchDiscipline::onFieldRedMinutes($m8, 'Club A');
okC2(
    $m8['home_red'] === 1 && $r8['home'] === [50] && !empty($m8['team_reduced']),
    'C8: Protagonista já representado em evento estruturado (50) não é duplicado por team_reduced'
);

// -------------------------------------------------------------------------
// CENÁRIO 9: Expulsão fora de campo (banco e pós-substituição)
// -------------------------------------------------------------------------
$g9a = makeBaseGame('Club A');
$m9a = makeBaseMatch('Club A', 'Club B', 55);
$m9a['participation_state'] = MatchParticipation::STATE_ON_BENCH;
MatchDiscipline::recordOffFieldSanction($g9a, $m9a, 'violent_conduct', true, 'off:c9a:55');
$r9a = MatchDiscipline::onFieldRedMinutes($m9a, 'Club A');
okC2(
    $m9a['home_red'] === 1 && $r9a['home'] === [] && empty($m9a['team_reduced']),
    'C9A: Expulsão no banco contabiliza home_red=1 mas não entra em onFieldRedMinutes ([])'
);

$g9b = makeBaseGame('Club A');
$m9b = makeBaseMatch('Club A', 'Club B', 75);
$m9b['participation_state'] = MatchParticipation::STATE_SUBSTITUTED_OUT;
$m9b['exited_minute'] = 60;
$m9b['exit_reason'] = 'substituted';
MatchDiscipline::recordOffFieldSanction($g9b, $m9b, 'violent_conduct', true, 'off:c9b:75');
$r9b = MatchDiscipline::onFieldRedMinutes($m9b, 'Club A');
okC2(
    $m9b['home_red'] === 1 && $r9b['home'] === [] && ($m9b['expulsion_on_field'] ?? null) === false,
    'C9B: Expulsão após substituição contabiliza home_red=1 sem inferioridade numérica ([])'
);

// -------------------------------------------------------------------------
// CENÁRIO 10: Segundo amarelo e vermelho direto (no mesmo jogo e mesmo minuto entre companheiro/protagonista)
// -------------------------------------------------------------------------
$g10 = makeBaseGame('Club A');
$m10 = makeBaseMatch('Club A', 'Club B', 20);
MatchDiscipline::recordFoul($g10, $m10, 'late_tackle', false, 'cmd:c10:y1');
$m10['minute'] = 60;
MatchDiscipline::recordTeamEvent($m10, 'home', 'teammate', 60, 'direct_red', 'team_expulsion', 'min:60:home:r:H3', true, 'H3');
MatchDiscipline::recordFoul($g10, $m10, 'late_tackle', false, 'cmd:c10:y2');
$r10 = MatchDiscipline::onFieldRedMinutes($m10, 'Club A');
okC2(
    $m10['stats']['yellow_cards'] === 2 && $m10['stats']['second_yellow'] === 1 && $m10['stats']['red_cards'] === 1
    && $m10['home_yellow'] === 2 && $m10['home_red'] === 2 && $r10['home'] === [60, 60],
    'C10: Segundo amarelo do protagonista (60) + vermelho direto de companheiro (60) preservam home_yellow=2, home_red=2 e [60,60]'
);

// -------------------------------------------------------------------------
// CENÁRIO 11: Evidências contraditórias ou incompletas (conflito causal e subtipo desconhecido)
// -------------------------------------------------------------------------
// 11A: Conflito causal (substituído aos 60' mas com red_cards=1 e team_reduced=true sem off_field_expulsion)
$g11a = makeBaseGame('Club A');
$m11a = makeBaseMatch('Club A', 'Club B', 60);
$m11a['participation_state'] = MatchParticipation::STATE_SUBSTITUTED_OUT;
$m11a['exited_minute'] = 60;
$m11a['exit_reason'] = 'substituted';
$m11a['team_reduced'] = true;
$m11a['red_card_minute'] = 60;
$m11a['stats']['red_cards'] = 1;
$m11a['stats']['cards'] = 1;
$cls11a = MatchDiscipline::classifyExpulsion($m11a);
MatchDiscipline::ensureLedgerInitialized($m11a, $g11a);
MatchDiscipline::syncCollectiveCounters($m11a, $g11a);
$r11a = MatchDiscipline::onFieldRedMinutes($m11a, 'Club A');
okC2(
    $cls11a['outcome'] === 'conflict' && !empty($m11a['legacy_discipline_baseline']['legacy_conflict'])
    && $r11a['home'] === [],
    'C11A: Conflito causal é preservado sem fabricar expulsão em campo nem evento histórico'
);

// 11B: Expulsão legada com subtipo desconhecido (sent_off_unspecified) + cards=1 (sem yellow_cards)
$g11b = makeBaseGame('Club A');
$m11b = makeBaseMatch('Club A', 'Club B', 40);
$m11b['participation_state'] = MatchParticipation::STATE_SENT_OFF;
$m11b['exited_minute'] = 40;
$m11b['exit_reason'] = 'sent_off';
$m11b['team_reduced'] = true;
$m11b['red_card_minute'] = 40;
$m11b['stats'] = ['cards' => 1, 'red_cards' => 1, 'fouls' => 1];
$cls11b = MatchDiscipline::classifyExpulsion($m11b);
MatchDiscipline::ensureLedgerInitialized($m11b, $g11b);
MatchDiscipline::syncCollectiveCounters($m11b, $g11b);
$r11b = MatchDiscipline::onFieldRedMinutes($m11b, 'Club A');
okC2(
    $cls11b['outcome'] === 'sent_off_unspecified'
    && !empty($m11b['legacy_discipline_baseline']['legacy_yellow_unknown'])
    && $m11b['home_red'] === 1 && $r11b['home'] === [40]
    && !array_key_exists('yellow_cards', $m11b['stats']),
    'C11B: Subtipo desconhecido preserva incerteza (legacy_yellow_unknown) sem fabricar yellow_cards, mantendo home_red=1 e [40]'
);

// -------------------------------------------------------------------------
// CENÁRIO 12: Recálculo repetido e idempotente (syncCollectiveCounters + onFieldRedMinutes + finalizeOfficialCounters)
// -------------------------------------------------------------------------
$snap1 = [$m1['home_yellow'], $m1['home_red'], $m1['home_on_field_red_minutes'], MatchDiscipline::onFieldRedMinutes($m1, 'Club A')];
for ($k = 0; $k < 5; $k++) {
    MatchDiscipline::syncCollectiveCounters($m1, $g1);
    MatchDiscipline::onFieldRedMinutes($m1, 'Club A');
}
MatchDiscipline::finalizeOfficialCounters($g1, $m1);
MatchDiscipline::finalizeOfficialCounters($g1, $m1);
$snap2 = [$m1['home_yellow'], $m1['home_red'], $m1['home_on_field_red_minutes'], MatchDiscipline::onFieldRedMinutes($m1, 'Club A')];
okC2(
    $snap1 === $snap2 && !empty($m1['collective_cards_finalized']),
    'C12: Recálculo repetido de syncCollectiveCounters, onFieldRedMinutes e finalizeOfficialCounters é 100% idempotente'
);

// -------------------------------------------------------------------------
// CONTROLES DETERMINÍSTICOS F07 (Seção 7): Elegibilidade do cobrador após expulsões
// -------------------------------------------------------------------------
$gPen = makeBaseGame('Club A', 'centroavante');
$mPen = makeBaseMatch('Club A', 'Club B', 35);
okC2(
    MatchPenalty::isProtagonistOfficialTaker($gPen, $mPen) === true,
    'F07-Det1: Protagonista elegível em campo é reconhecido como cobrador oficial'
);
// Expulsão em campo torna protagonista inelegível imediatamente
MatchDiscipline::recordFoul($gPen, $mPen, 'violent_conduct', true, 'cmd:f07:red');
okC2(
    MatchPenalty::isProtagonistOfficialTaker($gPen, $mPen) === false
    && MatchParticipation::canActOnField($mPen) === false,
    'F07-Det2: Após vermelho direto em campo, protagonista perde elegibilidade de cobrador oficial e não pode atuar em campo'
);
// Expulsão fora de campo (banco) mantém inelegibilidade
$gPenB = makeBaseGame('Club A', 'centroavante');
$mPenB = makeBaseMatch('Club A', 'Club B', 50);
$mPenB['participation_state'] = MatchParticipation::STATE_ON_BENCH;
MatchDiscipline::recordOffFieldSanction($gPenB, $mPenB, 'violent_conduct', true, 'off:f07:red');
okC2(
    MatchPenalty::isProtagonistOfficialTaker($gPenB, $mPenB) === false
    && MatchParticipation::canActOnField($mPenB) === false,
    'F07-Det3: Após expulsão fora de campo (banco), protagonista permanece inelegível para cobrança de pênalti'
);

echo "\n=======================================================\n";
echo "RESULTADO R10-F05-INT-C2: {$pass} PASS | {$fail} FAIL\n";
echo "=======================================================\n";
exit($fail > 0 ? 1 : 0);
