<?php
declare(strict_types=1);

/**
 * R10-F05-HOM-001-R2 | Suíte focal C01, C02, C03, C05, C06, C07 e C08.
 */

require dirname(__DIR__) . '/app/bootstrap.php';

$pass = 0;
$fail = 0;

function r2Check(bool $cond, string $label, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "PASS: {$label}\n";
    } else {
        $fail++;
        echo "FAIL: {$label}" . ($detail !== '' ? " :: {$detail}" : '') . "\n";
    }
}

function captureOut(callable $fn): string {
    ob_start();
    $fn();
    return (string)ob_get_clean();
}

// =========================================================================
// C01: Identificação nominal persistente via ClubSquad::players (sem sorteio na renderização)
// =========================================================================
$gC1 = Game::legacyCreate('Matheus Lima', 'São Paulo', 'SP', 'meia');
$gC1['club'] = 'São Caetano-SP';
$gC1['competition_id'] = 'sp-a4';
$mC1 = [
    'home' => 'São Caetano-SP',
    'away' => 'Santo André-SP',
    'hg' => 1, 'ag' => 1, 'minute' => 0, 'status' => 'em_andamento',
    'lineup' => 'titular', 'entry' => 0, 'exit' => 90,
    'participation_state' => MatchParticipation::STATE_ON_FIELD,
    'stats' => Schedule::stats(), 'log' => [],
];
for ($try = 0; $try < 10; $try++) {
    $mTry = $mC1;
    MatchDiscipline::simulateSegmentCollectiveDiscipline($gC1, $mTry, 0, 90);
    if (!empty($mTry['disciplinary_events'])) {
        $mC1 = $mTry;
        break;
    }
}
$firstColl = $mC1['disciplinary_events'][0] ?? [];
r2Check(
    !empty($firstColl['athlete_id']) && !empty($firstColl['athlete_name']) && !empty($firstColl['actor_slot']),
    'C01: Evento disciplinar coletivo vincula athlete_id e athlete_name persistentes do elenco'
);
$htmlRender1 = captureOut(static fn() => Presentation::matchDisciplineFeed($gC1, $mC1, true));
$htmlRender2 = captureOut(static fn() => Presentation::matchDisciplineFeed($gC1, $mC1, true));
r2Check(
    $htmlRender1 === $htmlRender2 && str_contains($htmlRender1, (string)($firstColl['athlete_name'] ?? '')),
    'C01: Renderização é 100% determinística e exibe nome real persistido (sem sorteio na renderização)'
);

// Verifica que 1º e 2º amarelo do mesmo slot preservam exatamente o mesmo athlete_id e athlete_name
$rosterH1 = $mC1['collective_discipline_state']['home']['roster']['H1'] ?? null;
r2Check(
    is_array($rosterH1) && !empty($rosterH1['athlete_id']) && !empty($rosterH1['athlete_name']),
    'C01: Binding persistente slot -> atleta armazenado em collective_discipline_state.roster'
);
$mPair = [
    'home' => 'São Caetano-SP', 'away' => 'Santo André-SP', 'hg' => 0, 'ag' => 0,
    'minute' => 70, 'status' => 'em_andamento', 'lineup' => 'titular', 'entry' => 0, 'exit' => 90,
    'participation_state' => MatchParticipation::STATE_ON_FIELD, 'stats' => Schedule::stats(), 'log' => [],
];
MatchDiscipline::recordTeamEvent($mPair, 'home', 'teammate', 20, 'yellow', 'team_foul', 'min:20:home:y:H1', true, 'H1', $rosterH1['athlete_id'], $rosterH1['athlete_name']);
MatchDiscipline::recordTeamEvent($mPair, 'home', 'teammate', 65, 'second_yellow', 'team_expulsion', 'min:65:home:r:H1', true, 'H1', $rosterH1['athlete_id'], $rosterH1['athlete_name']);
r2Check(
    ($mPair['disciplinary_events'][0]['athlete_id'] ?? '') === ($mPair['disciplinary_events'][1]['athlete_id'] ?? 'x')
    && ($mPair['disciplinary_events'][0]['athlete_name'] ?? '') === ($mPair['disciplinary_events'][1]['athlete_name'] ?? 'y'),
    'C01: Primeiro e segundo amarelo do mesmo slot correspondem exatamente ao mesmo atleta'
);

// =========================================================================
// C02 & C03: Hierarquia visual e representação CSS dos cartões
// =========================================================================
$gC2 = Game::legacyCreate('Gabriel Rocha', 'Belo Horizonte', 'MG', 'volante');
$gC2['club'] = 'São Caetano-SP';
$mC2 = [
    'home' => 'São Caetano-SP', 'away' => 'Santo André-SP', 'hg' => 2, 'ag' => 1,
    'minute' => 80, 'status' => 'em_andamento', 'lineup' => 'titular', 'entry' => 0, 'exit' => 90,
    'participation_state' => MatchParticipation::STATE_ON_FIELD,
    'stats' => array_merge(Schedule::stats(), ['fouls' => 2, 'yellow_cards' => 2, 'second_yellow' => 1, 'red_cards' => 1, 'cards' => 2]),
    'home_yellow' => 3, 'away_yellow' => 1, 'home_red' => 1, 'away_red' => 1,
    'disciplinary_events' => [
        ['id' => 'p0', 'occurrence_key' => 'p0', 'minute' => 12, 'side' => 'home', 'actor' => 'protagonist', 'card' => null, 'is_foul' => true, 'on_field' => true],
        ['id' => 'p1', 'occurrence_key' => 'p1', 'minute' => 25, 'side' => 'home', 'actor' => 'protagonist', 'card' => 'yellow', 'is_foul' => true, 'on_field' => true],
        ['id' => 'p2', 'occurrence_key' => 'p2', 'minute' => 62, 'side' => 'home', 'actor' => 'protagonist', 'card' => 'second_yellow', 'is_foul' => true, 'on_field' => true],
        ['id' => 't1', 'occurrence_key' => 't1', 'minute' => 34, 'side' => 'home', 'actor' => 'teammate', 'athlete_id' => 'a1', 'athlete_name' => 'Diego Souza', 'card' => 'yellow', 'is_foul' => true, 'on_field' => true],
        ['id' => 'o1', 'occurrence_key' => 'o1', 'minute' => 71, 'side' => 'away', 'actor' => 'opponent', 'athlete_id' => 'a2', 'athlete_name' => 'Carlos Eduardo', 'card' => 'direct_red', 'is_foul' => true, 'on_field' => true],
    ],
    'log' => [],
];
$feedC2 = captureOut(static fn() => Presentation::matchDisciplineFeed($gC2, $mC2, true));
$homeDisp = ClubBadge::name('São Caetano-SP');
$awayDisp = ClubBadge::name('Santo André-SP');
r2Check(
    str_contains($feedC2, '<strong class="disc-actor--protagonist">Gabriel Rocha</strong> <span class="disc-you-badge">Você</span> · <strong>' . e($homeDisp) . '</strong>')
    && str_contains($feedC2, '<strong class="disc-actor--teammate">Diego Souza</strong> · <strong>' . e($homeDisp) . '</strong>')
    && str_contains($feedC2, '<span class="disc-actor--opponent">Carlos Eduardo · ' . e($awayDisp) . '</span>'),
    'C02: Hierarquia visual (protagonista negrito+Você, companheiro nome+equipe em negrito, adversário texto normal)'
);
r2Check(
    str_contains($feedC2, 'class="disc-foul-badge"')
    && str_contains($feedC2, 'class="disc-card disc-card--yellow"')
    && str_contains($feedC2, 'class="disc-card-pair"')
    && str_contains($feedC2, 'class="disc-card disc-card--red"'),
    'C03: Cartões CSS diferenciam falta, amarelo, segundo amarelo (par sobreposto) e vermelho direto'
);

// =========================================================================
// C05: Disciplina do protagonista (falta sem cartão, 1º amarelo, 2º amarelo, vermelho direto, impedimento pós-expulsão)
// =========================================================================
$gP = Game::legacyCreate('Felipe Martins', 'Porto Alegre', 'RS', 'zagueiro');
$gP['club'] = 'São Caetano-SP';
$mP1 = [
    'home' => 'São Caetano-SP', 'away' => 'Santo André-SP', 'hg' => 0, 'ag' => 0,
    'minute' => 15, 'status' => 'em_andamento', 'lineup' => 'titular', 'entry' => 0, 'exit' => 90,
    'participation_state' => MatchParticipation::STATE_ON_FIELD, 'stats' => Schedule::stats(), 'log' => [],
];
$resFoul = MatchDiscipline::recordFoul($gP, $mP1, 'minor', false, 'c05:foul');
r2Check(array_key_exists('card', $resFoul) && $resFoul['card'] === null && (int)$mP1['stats']['fouls'] === 1, 'C05: Falta sem cartão registrada corretamente');

$mP1['minute'] = 30;
$resY1 = MatchDiscipline::recordFoul($gP, $mP1, 'tactical_yellow', false, 'c05:y1');
r2Check(($resY1['card'] ?? null) === 'yellow' && (int)$mP1['stats']['yellow_cards'] === 1 && MatchParticipation::canActOnField($mP1), 'C05: Primeiro amarelo registrado e protagonista permanece em campo');

$mP1['minute'] = 55;
$resY2 = MatchDiscipline::recordFoul($gP, $mP1, 'tactical_yellow', false, 'c05:y2');
r2Check(
    ($resY2['card'] ?? null) === 'second_yellow'
    && (int)$mP1['stats']['yellow_cards'] === 2
    && (int)$mP1['stats']['red_cards'] === 1
    && ($mP1['participation_state'] ?? '') === MatchParticipation::STATE_SENT_OFF
    && !MatchParticipation::canActOnField($mP1),
    'C05: Segundo amarelo expulsa protagonista e impede participação restante'
);
$resAfterExp = MatchDiscipline::recordFoul($gP, $mP1, 'minor', false, 'c05:after');
r2Check(array_key_exists('card', $resAfterExp) && $resAfterExp['card'] === null && (int)$mP1['stats']['fouls'] === 3, 'C05: Protagonista expulso não sofre novas faltas em campo');

$mP2 = [
    'home' => 'São Caetano-SP', 'away' => 'Santo André-SP', 'hg' => 0, 'ag' => 0,
    'minute' => 40, 'status' => 'em_andamento', 'lineup' => 'titular', 'entry' => 0, 'exit' => 90,
    'participation_state' => MatchParticipation::STATE_ON_FIELD, 'stats' => Schedule::stats(), 'log' => [],
];
$resDR = MatchDiscipline::recordFoul($gP, $mP2, 'violent_conduct', true, 'c05:dr');
r2Check(
    ($resDR['card'] ?? null) === 'direct_red'
    && (int)$mP2['stats']['direct_red'] === 1
    && (int)$mP2['stats']['red_cards'] === 1
    && ($mP2['participation_state'] ?? '') === MatchParticipation::STATE_SENT_OFF
    && !MatchParticipation::canActOnField($mP2),
    'C05: Vermelho direto expulsa protagonista e impede participação restante'
);

// =========================================================================
// C06 & C07: Regulamento universal provisório (3 amarelos, 2º amarelo, vermelho direto) e cumprimento de suspensões
// =========================================================================
$rulesProv = MatchDiscipline::competitionRules('sp-a4');
r2Check(
    ($rulesProv['policy_origin'] ?? '') === 'provisional_universal_game_policy'
    && ($rulesProv['policy_version'] ?? '') === MatchDiscipline::PROVISIONAL_POLICY_VERSION
    && (int)($rulesProv['yellow_suspension_threshold'] ?? 0) === 3
    && (int)($rulesProv['second_yellow_suspension'] ?? 0) === 1
    && (int)($rulesProv['direct_red_suspension'] ?? 0) === 1,
    'C06: Política universal provisória versionada (3 amarelos / 2º amarelo / vermelho direto = 1 partida)'
);

// 3 amarelos acumulados em partidas distintas na mesma competição (sp-a4) -> suspensão de 1 partida; outra competição (br-d) intacta
$gSus = Game::legacyCreate('Lucas Ferreira', 'São Paulo', 'SP', 'meia');
$gSus['club'] = 'São Caetano-SP';
$gSus['competition_id'] = 'sp-a4';
for ($r = 1; $r <= 3; $r++) {
    $mY = ['competition' => 'sp-a4', 'home' => 'São Caetano-SP', 'away' => 'Santo André-SP', 'status' => 'finalizada', 'participation_state' => MatchParticipation::STATE_ON_FIELD, 'stats' => array_merge(Schedule::stats(), ['yellow_cards' => 1, 'cards' => 1])];
    MatchDiscipline::processMatchEnd($gSus, $mY);
}
r2Check(
    MatchDiscipline::isSuspended($gSus, 'sp-a4')
    && (int)$gSus['disciplinary']['sp-a4']['pending_suspension'] === 1
    && (int)$gSus['disciplinary']['sp-a4']['yellow_accumulated'] === 0
    && !MatchDiscipline::isSuspended($gSus, 'br-d'),
    'C06/C07: 3 amarelos acumulados suspendem 1 partida apenas na competição correspondente'
);

// Cumprimento em partida válida finalizada + idempotência em reprocessamento
$mServe = ['competition' => 'sp-a4', 'home' => 'São Caetano-SP', 'away' => 'Santo André-SP', 'status' => 'finalizada', 'participation_state' => MatchParticipation::STATE_SUSPENDED, 'stats' => Schedule::stats()];
MatchDiscipline::processMatchEnd($gSus, $mServe);
MatchDiscipline::processMatchEnd($gSus, $mServe); // reprocessamento idempotente
r2Check(
    !MatchDiscipline::isSuspended($gSus, 'sp-a4')
    && (int)$gSus['disciplinary']['sp-a4']['pending_suspension'] === 0
    && (int)$gSus['disciplinary']['sp-a4']['suspensions_served'] === 1
    && ($gSus['disciplinary']['sp-a4']['regulatory_status'] ?? '') === 'regular',
    'C07: Suspensão do protagonista descontada 1 vez em partida válida, idempotente e elegibilidade restaurada'
);

// Suspensão coletiva de companheiro/adversário por vermelho direto -> excluído na partida seguinte -> volta elegível após cumprir
$gCol = Game::legacyCreate('Lucas Ferreira', 'São Paulo', 'SP', 'meia');
$gCol['club'] = 'São Caetano-SP';
$gCol['competition_id'] = 'sp-a4';
$squadSC = ClubSquad::players('São Caetano-SP');
usort($squadSC, static fn(array $a, array $b): int => ((int)($b['overall'] ?? 0) <=> (int)($a['overall'] ?? 0)) ?: strcmp((string)($a['id'] ?? ''), (string)($b['id'] ?? '')));
$targetMate = $squadSC[0];
$mCol1 = [
    'competition' => 'sp-a4', 'home' => 'São Caetano-SP', 'away' => 'Santo André-SP',
    'status' => 'finalizada', 'participation_state' => MatchParticipation::STATE_ON_FIELD,
    'stats' => Schedule::stats(), 'log' => [],
    'disciplinary_events' => [[
        'id' => 'col-dr-1', 'occurrence_key' => 'col-dr-1', 'minute' => 41, 'side' => 'home',
        'actor' => 'teammate', 'actor_slot' => 'H1',
        'athlete_id' => $targetMate['id'], 'athlete_name' => $targetMate['name'],
        'card' => 'direct_red', 'on_field' => true, 'is_foul' => true,
    ]],
];
MatchDiscipline::processMatchEnd($gCol, $mCol1);
r2Check(
    MatchDiscipline::isCollectiveAthleteSuspended($gCol, 'sp-a4', 'São Caetano-SP', $targetMate['id']),
    'C07: Companheiro expulso com vermelho direto fica suspenso na competição'
);
$mCol2 = [
    'competition' => 'sp-a4', 'home' => 'São Caetano-SP', 'away' => 'Santo André-SP',
    'hg' => 0, 'ag' => 0, 'minute' => 0, 'status' => 'em_andamento',
    'lineup' => 'titular', 'entry' => 0, 'exit' => 90,
    'participation_state' => MatchParticipation::STATE_ON_FIELD, 'stats' => Schedule::stats(), 'log' => [],
];
MatchDiscipline::simulateSegmentCollectiveDiscipline($gCol, $mCol2, 0, 15);
$boundIdsM2 = array_column($mCol2['collective_discipline_state']['home']['roster'] ?? [], 'athlete_id');
r2Check(
    !in_array($targetMate['id'], $boundIdsM2, true)
    && !empty($mCol2['suspended_collective_athletes']['home']),
    'C07: Companheiro suspenso é excluído dos slots elegíveis da partida seguinte'
);
$mCol2['status'] = 'finalizada';
MatchDiscipline::processMatchEnd($gCol, $mCol2);
MatchDiscipline::processMatchEnd($gCol, $mCol2); // idempotente
r2Check(
    !MatchDiscipline::isCollectiveAthleteSuspended($gCol, 'sp-a4', 'São Caetano-SP', $targetMate['id'])
    && (int)$gCol['collective_disciplinary']['sp-a4']['São Caetano-SP'][$targetMate['id']]['suspensions_served'] === 1,
    'C07: Companheiro cumpre suspensão em partida válida (sem duplicidade) e volta a ficar elegível'
);

// =========================================================================
// C08: Compatibilidade com saves legados (sem athlete_name, partida encerrada não reprocessada)
// =========================================================================
$mLegacy = [
    'home' => 'São Caetano-SP', 'away' => 'Santo André-SP', 'hg' => 1, 'ag' => 0,
    'status' => 'finalizada', 'disciplinary_processed' => true,
    'home_yellow' => 1, 'away_yellow' => 0, 'home_red' => 0, 'away_red' => 0,
    'disciplinary_events' => [
        ['id' => 'leg1', 'occurrence_key' => 'leg1', 'minute' => 33, 'side' => 'home', 'actor' => 'teammate', 'card' => 'yellow', 'is_foul' => true, 'on_field' => true],
    ],
];
$legItems = Presentation::formatDisciplinaryEvents($gC2, $mLegacy);
r2Check(
    count($legItems) === 1 && $legItems[0]['actor_label'] === 'Companheiro' && $legItems[0]['athlete_id'] === null,
    'C08: Save legado sem athlete_name preserva identidade neutra sem fabricar nome histórico'
);

echo "\n=======================================================\n";
echo "RESULTADO R10-F05-HOM-001-R2: {$pass} PASS | {$fail} FAIL\n";
echo "=======================================================\n";
exit($fail === 0 ? 0 : 1);
