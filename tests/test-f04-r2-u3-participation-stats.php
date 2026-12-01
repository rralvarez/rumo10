<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

$passCount = 0;
$failCount = 0;

function u3Check(bool $cond, string $label): void {
    global $passCount, $failCount;
    if ($cond) {
        $passCount++;
    } else {
        $failCount++;
        fwrite(STDERR, "  [FAIL] {$label}\n");
    }
}

function makeU3Match(array $overrides = []): array {
    return array_merge([
        'competition' => 'br-a',
        'phase' => 'liga',
        'round' => 1,
        'home' => 'Flamengo-RJ',
        'away' => 'Palmeiras-SP',
        'hg' => 2,
        'ag' => 1,
        'status' => 'finalizada',
        'minute' => 90,
        'lineup' => 'titular',
        'participation_state' => MatchParticipation::STATE_FULL_TIME,
        'entry' => 0,
        'exit' => 90,
        'entered_on_field' => true,
        'stats' => [
            'goals' => 0,
            'assists' => 0,
            'shots' => 2,
            'completed' => 18,
            'tackles' => 1,
            'fouls' => 1,
            'cards' => 0,
            'yellow_cards' => 0,
            'red_cards' => 0,
            'second_yellow' => 0,
            'direct_red' => 0,
            'minutes' => 90,
            'rating' => 7.4,
        ],
        'log' => [],
    ], $overrides);
}

echo "=== R10-F04-R2-U3: SUÍTE DE ESTATÍSTICAS DE PARTICIPAÇÃO, MINUTAGEM E DISCIPLINA ===\n\n";

// -------------------------------------------------------------------------
// 1. U3-P02 & U3-P04: Estatísticas individuais por partida e disciplina
// -------------------------------------------------------------------------
echo "1. Validando estatísticas individuais por partida e disciplina (U3-P02/U3-P04)...\n";

$mFull = makeU3Match(['round' => 1, 'stats' => ['goals' => 1, 'assists' => 1, 'shots' => 3, 'completed' => 20, 'tackles' => 0, 'fouls' => 1, 'yellow_cards' => 1, 'red_cards' => 0, 'minutes' => 90, 'rating' => 8.2]]);
$sFull = CareerStats::matchSummary($mFull);
u3Check($sFull['played'] === true && $sFull['role'] === 'starter' && $sFull['minutes'] === 90 && $sFull['exit_reason'] === 'full_time' && $sFull['yellow_cards'] === 1 && $sFull['red_cards'] === 0, 'U3-P02: titular completo (90\', 1 CA, 0 CV, full_time)');

$mSubOut = makeU3Match(['round' => 2, 'participation_state' => MatchParticipation::STATE_SUBSTITUTED_OUT, 'exit' => 70, 'exit_reason' => 'tactical', 'sub_out_recorded' => true]);
$sSubOut = CareerStats::matchSummary($mSubOut);
u3Check($sSubOut['played'] === true && $sSubOut['role'] === 'starter' && $sSubOut['minutes'] === 70 && $sSubOut['exit_reason'] === 'tactical', 'U3-P02: titular substituído (70\', tactical)');

$mSubIn = makeU3Match(['round' => 3, 'lineup' => 'reserva', 'participation_state' => MatchParticipation::STATE_FULL_TIME, 'entry' => 70, 'exit' => 90, 'sub_in_recorded' => true]);
$sSubIn = CareerStats::matchSummary($mSubIn);
u3Check($sSubIn['played'] === true && $sSubIn['role'] === 'sub_in' && $sSubIn['minutes'] === 20 && $sSubIn['entry'] === 70 && $sSubIn['exit'] === 90, 'U3-P02: reserva utilizado (70\'-90\', 20\')');

$mUnused = makeU3Match(['round' => 4, 'lineup' => 'reserva', 'participation_state' => MatchParticipation::STATE_ON_BENCH, 'entry' => 90, 'exit' => 90, 'entered_on_field' => false]);
$sUnused = CareerStats::matchSummary($mUnused);
u3Check($sUnused['played'] === false && $sUnused['role'] === 'unused_bench' && $sUnused['minutes'] === 0, 'U3-P02: reserva não utilizado não conta como jogo disputado (0\')');

$mNotSel = makeU3Match(['round' => 5, 'lineup' => 'não relacionado', 'participation_state' => MatchParticipation::STATE_NOT_SELECTED, 'entry' => 90, 'exit' => 90, 'entered_on_field' => false]);
$sNotSel = CareerStats::matchSummary($mNotSel);
u3Check($sNotSel['played'] === false && $sNotSel['role'] === 'not_selected' && $sNotSel['minutes'] === 0, 'U3-P02: não relacionado (0\', not_selected)');

$mSusp = makeU3Match(['round' => 6, 'lineup' => 'suspenso', 'participation_state' => MatchParticipation::STATE_SUSPENDED, 'entry' => 90, 'exit' => 90, 'entered_on_field' => false]);
$sSusp = CareerStats::matchSummary($mSusp);
u3Check($sSusp['played'] === false && $sSusp['role'] === 'suspended' && $sSusp['minutes'] === 0, 'U3-P02: suspenso (0\', suspended)');

$mInj = makeU3Match(['round' => 7, 'lineup' => 'reserva', 'participation_state' => MatchParticipation::STATE_SUBSTITUTED_OUT, 'entry' => 60, 'exit' => 60, 'exit_reason' => 'injury', 'sub_in_recorded' => true, 'sub_out_recorded' => true, 'participated_on_field' => true]);
$sInj = CareerStats::matchSummary($mInj);
u3Check($sInj['played'] === true && $sInj['minutes'] === 1 && $sInj['exit_reason'] === 'injury', 'U3-P02: preservação de D2 (lesão no mesmo minuto da entrada = 1\')');

$mFat = makeU3Match(['round' => 8, 'participation_state' => MatchParticipation::STATE_SUBSTITUTED_OUT, 'exit' => 80, 'exit_reason' => 'fatigue', 'sub_out_recorded' => true]);
$sFat = CareerStats::matchSummary($mFat);
u3Check($sFat['played'] === true && $sFat['minutes'] === 80 && $sFat['exit_reason'] === 'fatigue', 'U3-P02: saída por desgaste (80\', fatigue)');

$m2Y = makeU3Match([
    'round' => 9,
    'participation_state' => MatchParticipation::STATE_SENT_OFF,
    'exit' => 65,
    'exit_reason' => 'sent_off',
    'red_card_minute' => 65,
    'stats' => ['goals' => 0, 'assists' => 0, 'yellow_cards' => 2, 'second_yellow' => 1, 'direct_red' => 0, 'red_cards' => 1, 'cards' => 2, 'minutes' => 65, 'rating' => 5.1],
]);
$s2Y = CareerStats::matchSummary($m2Y);
u3Check($s2Y['yellow_cards'] === 2 && $s2Y['second_yellow'] === 1 && $s2Y['direct_red'] === 0 && $s2Y['red_cards'] === 1 && $s2Y['exit_reason'] === 'sent_off', 'U3-P04: segundo amarelo conta exatamente 1 expulsão (nunca 2)');

$mDR = makeU3Match([
    'round' => 10,
    'competition' => 'copa-br',
    'participation_state' => MatchParticipation::STATE_SENT_OFF,
    'exit' => 50,
    'exit_reason' => 'sent_off',
    'red_card_minute' => 50,
    'stats' => ['goals' => 0, 'assists' => 0, 'yellow_cards' => 0, 'second_yellow' => 0, 'direct_red' => 1, 'red_cards' => 1, 'cards' => 1, 'minutes' => 50, 'rating' => 4.8],
]);
$sDR = CareerStats::matchSummary($mDR);
u3Check($sDR['yellow_cards'] === 0 && $sDR['direct_red'] === 1 && $sDR['second_yellow'] === 0 && $sDR['red_cards'] === 1, 'U3-P04: vermelho direto contabiliza 1 expulsão e 0 amarelos');

// -------------------------------------------------------------------------
// 2. U3-P03: Consolidação por competição, temporada, clube, carreira e deduplicação
// -------------------------------------------------------------------------
echo "2. Validando consolidação e deduplicação (U3-P03)...\n";

$allMatches = [$mFull, $mSubOut, $mSubIn, $mUnused, $mNotSel, $mSusp, $mInj, $mFat, $m2Y, $mDR, $mFull, $mDR]; // inclui duplicatas intencionais!
$agg = CareerStats::aggregateMatches($allMatches, 'Flamengo-RJ');
u3Check($agg['team_matches'] === 10, 'U3-P03: deduplicação preserva exatamente 10 partidas da equipe');
u3Check($agg['games'] === 7, 'U3-P03: distingue 10 partidas da equipe de 7 partidas jogadas pelo protagonista');
u3Check($agg['starts'] === 5 && $agg['sub_in'] === 2 && $agg['unused_bench'] === 1 && $agg['not_selected'] === 1 && $agg['suspended'] === 1, 'U3-P03: decomposição exata (5 tit, 2 res usados, 1 banco, 1 n/rel, 1 susp)');
u3Check($agg['minutes'] === (90 + 70 + 20 + 1 + 80 + 65 + 50), 'U3-P03: soma exata de minutagem efetiva (376\')');
u3Check($agg['yellow_cards'] === 3 && $agg['red_cards'] === 2 && $agg['second_yellow'] === 1 && $agg['direct_red'] === 1, 'U3-P04: disciplina consolidada (3 CA, 2 CV = 1 2Y + 1 VD)');
u3Check(isset($agg['by_competition']['br-a'], $agg['by_competition']['copa-br']) && $agg['by_competition']['br-a']['team_matches'] === 9 && $agg['by_competition']['copa-br']['team_matches'] === 1, 'U3-P03: consolidação por competição preserva contagens individuais');

// Transferência entre clubes + carreira completa + aposentadoria + recarga
$gCareer = Game::legacyCreate('Teste U3 Carreira', 'Rio de Janeiro', 'RJ', 'centroavante');
$gCareer['club'] = 'Palmeiras-SP';
$gCareer['season'] = 2;
$gCareer['age'] = 35;
$gCareer['disciplinary'] = ['br-a' => ['pending_suspension' => 0]];
$gCareer['history'] = [
    $agg + ['season' => 1, 'club' => 'Flamengo-RJ'],
];
$mClub2 = makeU3Match(['home' => 'Palmeiras-SP', 'away' => 'Santos-SP', 'round' => 1, 'stats' => ['goals' => 2, 'assists' => 0, 'yellow_cards' => 1, 'red_cards' => 0, 'minutes' => 90, 'rating' => 8.5]]);
$gCareer['matches'] = [$mClub2];

$discBefore = $gCareer['disciplinary'];
$col = CareerStats::collect($gCareer);
u3Check($gCareer['disciplinary'] === $discBefore, 'U3-P04: consulta estatística não reaplica nem altera sanções disciplinares');
u3Check($col['totals']['games'] === 8 && $col['totals']['starts'] === 6 && $col['totals']['minutes'] === 466 && $col['totals']['yellow_cards'] === 4 && $col['totals']['red_cards'] === 2, 'U3-P03: consolidação multi-temporada e multi-clube correta');
u3Check(count($col['clubs']) === 2 && $col['coverage']['complete'] === true, 'U3-P03: transferência entre clubes separa Flamengo-RJ e Palmeiras-SP com cobertura completa');

// Aposentadoria e recarga
$gRet = $gCareer;
$gRet['stage'] = 'aposentado';
$retSummary = RetiredCareer::build($gRet);
$reloadedRet = json_decode((string)json_encode($retSummary), true);
$gRetState = RetiredCareer::state($reloadedRet);
$colRet = CareerStats::collect($gRetState);
u3Check(
    $colRet['totals']['games'] === 8
    && $colRet['totals']['starts'] === 6
    && $colRet['totals']['yellow_cards'] === 4
    && $colRet['totals']['red_cards'] === 2
    && count($colRet['clubs']) === 2,
    'U3-P03/U3-P07: carreira aposentada serializada e recarregada preserva totais U3 sem duplicação'
);

// -------------------------------------------------------------------------
// 3. U3-P07: Compatibilidade histórica (saves legados sem fabricação)
// -------------------------------------------------------------------------
echo "3. Validando compatibilidade histórica e cobertura parcial (U3-P07)...\n";

$gLegacy = Game::legacyCreate('Teste U3 Legado', 'São Paulo', 'SP', 'meia');
$gLegacy['club'] = 'Corinthians-SP';
$gLegacy['season'] = 2;
$gLegacy['history'] = [
    ['season' => 1, 'club' => 'Santos-SP', 'games' => 25, 'goals' => 5, 'assists' => 3, 'minutes' => 1900, 'average' => 6.9],
];
$gLegacy['matches'] = []; // temporada 2 sem jogos ainda -> mas history tem 1 temporada legada
$colLegOnly = CareerStats::collect($gLegacy + ['starting' => true]);
u3Check(
    $colLegOnly['totals']['games'] === 25
    && $colLegOnly['totals']['starts'] === null
    && $colLegOnly['totals']['yellow_cards'] === null
    && $colLegOnly['coverage']['detailed_seasons'] === 0
    && $colLegOnly['coverage']['complete'] === false,
    'U3-P07: histórico 100% legado não fabrica zeros para titularidade/disciplina (retorna null)'
);

$gLegacy['matches'] = [makeU3Match(['home' => 'Corinthians-SP', 'away' => 'Santos-SP', 'round' => 1])];
$colMixed = CareerStats::collect($gLegacy);
u3Check(
    $colMixed['totals']['games'] === 26
    && $colMixed['totals']['starts'] === 1
    && $colMixed['coverage']['total_seasons'] === 2
    && $colMixed['coverage']['detailed_seasons'] === 1
    && $colMixed['coverage']['complete'] === false,
    'U3-P07: carreira mista (legado + U3) sinaliza cobertura parcial (1 de 2 temporadas)'
);

// -------------------------------------------------------------------------
// 4. U3-P05: Consistência entre Normal, Rápido e Expresso + pace_report + F07
// -------------------------------------------------------------------------
echo "4. Validando modos Normal, Rápido e Expresso e pace_report (U3-P05)...\n";

foreach (['rapido', 'expresso'] as $mode) {
    $gPm = Game::legacyCreate('Teste U3 ' . $mode, 'Rio de Janeiro', 'RJ', 'meia');
    $gPm['play_mode'] = $mode;
    $gPm['stage'] = 'treino';
    $gPm = PlayMode::simulate($gPm, 'equilibrio');
    $rep = $gPm['pace_report'] ?? null;
    u3Check(is_array($rep) && !empty($rep['matches']), "U3-P05: modo {$mode} popula pace_report com partidas");
    $firstM = $rep['matches'][0] ?? [];
    u3Check(
        isset($firstM['match_key'], $firstM['competition_id'], $firstM['participation'])
        && array_key_exists('participation_state', $firstM)
        && array_key_exists('exit_reason', $firstM),
        "U3-P05: modo {$mode} preserva metadados canônicos de participação no pace_report"
    );
}

// Disputa de pênaltis (F07) não integra gols nem minutagem regulamentar
$mPen = makeU3Match([
    'round' => 11,
    'hg' => 1,
    'ag' => 1,
    'penalties' => [5, 4],
    'stats' => ['goals' => 0, 'assists' => 0, 'yellow_cards' => 0, 'red_cards' => 0, 'minutes' => 90, 'rating' => 7.0],
]);
$sPen = CareerStats::matchSummary($mPen);
u3Check($sPen['goals'] === 0 && $sPen['minutes'] === 90, 'U3-P05: disputa de pênaltis (F07) não altera gols nem minutagem regulamentar');

// -------------------------------------------------------------------------
// 5. U3-P06: Renderização de todas as superfícies estatísticas sem erro
// -------------------------------------------------------------------------
echo "5. Validando renderização das interfaces estatísticas (U3-P06)...\n";

ob_start();
Presentation::matchStats($gCareer, $mClub2);
$htmlMatch = ob_get_clean();
u3Check(str_contains($htmlMatch, 'data-stat="yellow_cards"') && str_contains($htmlMatch, 'Titular'), 'U3-P06: Presentation::matchStats exibe participação e disciplina para atacante');

ob_start();
CareerStats::render($gCareer);
$htmlCareer = ob_get_clean();
u3Check(str_contains($htmlCareer, 'data-career-stat="starts"') && str_contains($htmlCareer, 'data-career-stat="yellow_cards"') && str_contains($htmlCareer, 'data-career-stat="red_cards"'), 'U3-P06: CareerStats::render exibe titularidade, minutos e disciplina');

ob_start();
CareerStats::render($gLegacy);
$htmlLegacy = ob_get_clean();
u3Check(str_contains($htmlLegacy, 'Cobertura parcial'), 'U3-P06/U3-P07: CareerStats::render sinaliza cobertura parcial em save misto');

ob_start();
Presentation::annualRecap($gCareer);
$htmlAnnual = ob_get_clean();
u3Check(str_contains($htmlAnnual, 'data-stat="recap-starts"') && str_contains($htmlAnnual, 'data-stat="recap-yellow"') && str_contains($htmlAnnual, 'data-stat="recap-unused-bench"'), 'U3-P06: Presentation::annualRecap exibe titularidade, banco e disciplina');

// -------------------------------------------------------------------------
// 6. C1-P01 a C1-P05: Reconciliação de janela, cobertura granular e paridade
// -------------------------------------------------------------------------
echo "6. Validando correções focais C1 (C1-P01 a C1-P05)...\n";

// C1-P01a: Entrada formal divergente da janela planejada (log 70' vs entry planejado 60')
$mDivEntry = makeU3Match([
    'round' => 21,
    'lineup' => 'reserva',
    'participation_state' => MatchParticipation::STATE_FULL_TIME,
    'entry' => 60,
    'exit' => 90,
    'entered_on_field' => true,
    'log' => [['minute' => 70, 'text' => "70' | Você entra em campo no lugar de um companheiro.", 'source' => 'engine']],
]);
$sDivEntry = CareerStats::matchSummary($mDivEntry);
u3Check($sDivEntry['entry'] === 70 && $sDivEntry['exit'] === 90 && $sDivEntry['minutes'] === 20 && $sDivEntry['role'] === 'sub_in', 'C1-P01: entrada formal divergente (70\') prevalece sobre janela planejada (60\')');

// C1-P01b: Saída formal divergente da janela planejada (log 75' desgaste vs exit 90')
$mDivExit = makeU3Match([
    'round' => 22,
    'lineup' => 'titular',
    'participation_state' => MatchParticipation::STATE_ON_FIELD,
    'entry' => 0,
    'exit' => 90,
    'entered_on_field' => true,
    'log' => [['minute' => 75, 'text' => "75' | Substituído por desgaste.", 'source' => 'engine']],
]);
$sDivExit = CareerStats::matchSummary($mDivExit);
u3Check($sDivExit['entry'] === 0 && $sDivExit['exit'] === 75 && $sDivExit['minutes'] === 75 && $sDivExit['exit_reason'] === 'fatigue', 'C1-P01: saída formal divergente (75\' fatigue) prevalece sobre exit planejado (90\')');

// C1-P01c: Conflito de participação não é classificado como unused_bench
$mConflict = makeU3Match([
    'round' => 23,
    'lineup' => 'reserva',
    'participation_state' => MatchParticipation::STATE_ON_BENCH,
    'entry' => 60,
    'exit' => 90,
    'entered_on_field' => false,
    'log' => [
        ['minute' => 60, 'text' => "60' | Você entra em campo no lugar de um companheiro.", 'source' => 'engine'],
        ['minute' => 70, 'text' => "70' | Você entra em campo no lugar de um companheiro.", 'source' => 'engine'],
    ],
]);
$sConflict = CareerStats::matchSummary($mConflict);
u3Check($sConflict['conflict'] === true && $sConflict['role'] === null && $sConflict['minutes'] === 0 && $sConflict['has_participation_detail'] === false, 'C1-P01: conflito de participação preserva role=null (nunca unused_bench)');

// C1-P02a: Expulsão comprovada com subtipo desconhecido (sent_off_unspecified)
$mUnspecRed = [
    'competition' => 'br-a',
    'phase' => 'liga',
    'round' => 24,
    'home' => 'Flamengo-RJ',
    'away' => 'Palmeiras-SP',
    'hg' => 0,
    'ag' => 1,
    'status' => 'finalizada',
    'minute' => 90,
    'lineup' => 'titular',
    'participation_state' => MatchParticipation::STATE_SENT_OFF,
    'entry' => 0,
    'exit' => 55,
    'red_card_minute' => 55,
    'entered_on_field' => true,
    'stats' => ['goals' => 0, 'assists' => 0, 'minutes' => 55, 'rating' => 5.0],
    'log' => [],
];
$sUnspec = CareerStats::matchSummary($mUnspecRed);
u3Check(
    $sUnspec['red_cards'] === 1
    && $sUnspec['second_yellow'] === null
    && $sUnspec['direct_red'] === null
    && $sUnspec['yellow_cards'] === null
    && $sUnspec['has_red_detail'] === true
    && $sUnspec['has_red_subtype_detail'] === false,
    'C1-P02: expulsão de subtipo desconhecido contabiliza red_cards=1 sem fabricar 0 para 2Y/VD/amarelos'
);

// C1-P02b & C1-P03: Temporada integralmente legada (preserva totais válidos e denominador de nota média)
$mBareLeg1 = ['home' => 'Flamengo-RJ', 'away' => 'Santos-SP', 'hg' => 2, 'ag' => 0, 'round' => 1, 'status' => 'finalizada', 'stats' => ['goals' => 1, 'assists' => 0, 'minutes' => 90, 'rating' => 8.0]];
$mBareLeg2 = ['home' => 'Flamengo-RJ', 'away' => 'Grêmio-RS', 'hg' => 0, 'ag' => 0, 'round' => 2, 'status' => 'finalizada', 'stats' => ['goals' => 0, 'assists' => 0, 'minutes' => 90, 'rating' => 0.0]];
$aggBareLeg = CareerStats::aggregateMatches([$mBareLeg1, $mBareLeg2], 'Flamengo-RJ', 1);
u3Check(
    $aggBareLeg['games'] === 2
    && $aggBareLeg['goals'] === 1
    && $aggBareLeg['minutes'] === 180
    && $aggBareLeg['average'] === 4.0
    && $aggBareLeg['starts'] === null
    && $aggBareLeg['yellow_cards'] === null
    && $aggBareLeg['red_cards'] === null
    && $aggBareLeg['coverage']['complete'] === false,
    'C1-P02/C1-P03: temporada legada preserva totais e denominador de nota média da baseline com nulos em detalhes'
);

// C1-P02c: Temporada com partidas detalhadas e não detalhadas (cobertura parcial)
$aggMixedSeason = CareerStats::aggregateMatches([$mFull, $mBareLeg2], 'Flamengo-RJ', 1);
u3Check(
    $aggMixedSeason['team_matches'] === 2
    && $aggMixedSeason['starts'] === 1
    && $aggMixedSeason['coverage']['participation'] === 1
    && $aggMixedSeason['coverage']['yellow_cards'] === 1
    && $aggMixedSeason['coverage']['complete'] === false,
    'C1-P02: temporada mista expõe cobertura parcial real (1 de 2 partidas)'
);

// C1-P02d: Preservação de null após aposentadoria e recarga (nunca vira 0)
$gRetLeg = Game::legacyCreate('Teste U3 Ret Null', 'São Paulo', 'SP', 'meia');
$gRetLeg['club'] = 'Santos-SP';
$gRetLeg['season'] = 1;
$gRetLeg['stage'] = 'aposentado';
$gRetLeg['history'] = [['season' => 1, 'club' => 'Santos-SP', 'games' => 12, 'goals' => 2, 'assists' => 1, 'minutes' => 900]];
$gRetLeg['matches'] = [];
$retNullBuild = RetiredCareer::build($gRetLeg);
$retNullReloaded = json_decode((string)json_encode($retNullBuild), true);
$colRetNull = CareerStats::collect(RetiredCareer::state($retNullReloaded));
u3Check(
    $colRetNull['totals']['games'] === 12
    && $colRetNull['totals']['starts'] === null
    && $colRetNull['totals']['yellow_cards'] === null
    && $colRetNull['totals']['red_cards'] === null
    && $colRetNull['totals']['exits']['tactical'] === null,
    'C1-P02: aposentadoria + recarga JSON preserva estritamente null (nunca converte para 0)'
);

// C1-P04a / C2-P01: Competições e fases distintas sem colisão; versão divergente da mesma identidade não duplica partida
$mPhaseLiga = makeU3Match(['competition' => 'br-a', 'phase' => 'liga', 'round' => 1, 'home' => 'Flamengo-RJ', 'away' => 'Palmeiras-SP', 'hg' => 1, 'ag' => 0]);
$mPhaseSemi = makeU3Match(['competition' => 'br-a', 'phase' => 'semifinal', 'round' => 1, 'home' => 'Flamengo-RJ', 'away' => 'Palmeiras-SP', 'hg' => 2, 'ag' => 1]);
$mDivergentSameKey = makeU3Match(['competition' => 'br-a', 'phase' => 'liga', 'round' => 1, 'home' => 'Flamengo-RJ', 'away' => 'Palmeiras-SP', 'hg' => 3, 'ag' => 3]);
$aggPhases = CareerStats::aggregateMatches([$mPhaseLiga, $mPhaseSemi, $mPhaseLiga, $mDivergentSameKey], 'Flamengo-RJ', 1);
u3Check(
    $aggPhases['team_matches'] === 2
    && $aggPhases['coverage']['identity_conflicts'] === 1
    && $aggPhases['coverage']['complete'] === false,
    'C2-P01: 2 identidades distintas geram team_matches=2 com 1 conflito de identidade (sem dupla contagem)'
);

// C1-P04b: Confronto direto de valores externos do pace_report com objeto participation canônico
$gRap = Game::legacyCreate('Teste U3 Paridade', 'Rio de Janeiro', 'RJ', 'meia');
$gRap['play_mode'] = 'rapido';
$gRap['stage'] = 'treino';
$gRap = PlayMode::simulate($gRap, 'equilibrio');
$pmEntry = $gRap['pace_report']['matches'][0] ?? [];
$pmPart = $pmEntry['participation'] ?? [];
u3Check(
    ($pmEntry['entry'] ?? null) === ($pmPart['entry'] ?? null)
    && ($pmEntry['exit'] ?? null) === ($pmPart['exit'] ?? null)
    && ($pmEntry['minutes'] ?? null) === ($pmPart['minutes'] ?? null)
    && ($pmEntry['role'] ?? null) === ($pmPart['role'] ?? null)
    && ($pmEntry['exit_reason'] ?? null) === ($pmPart['exit_reason'] ?? null)
    && ($pmEntry['yellow_cards'] ?? null) === ($pmPart['yellow_cards'] ?? null)
    && ($pmEntry['red_cards'] ?? null) === ($pmPart['red_cards'] ?? null),
    'C1-P04/C1-P05: campos externos do pace_report mantêm paridade exata com participation canônico'
);

// C1-P04c: Renderização efetiva de PlayMode::report, Presentation::goalHistory e CompetitionView::recap
ob_start();
PlayMode::report($gRap);
$htmlPace = ob_get_clean();
u3Check(str_contains($htmlPace, 'pace-report'), 'C1-P05: PlayMode::report renderiza relatório sem erros');

ob_start();
Presentation::goalHistory($gCareer);
$htmlGoals = ob_get_clean();
u3Check(str_contains($htmlGoals, 'data-stat="competition-sub-in"') && str_contains($htmlGoals, 'data-stat="season-unused-bench"'), 'C1-P05: Presentation::goalHistory exibe reservas utilizados e banco sem entrar');

ob_start();
CompetitionView::recap($gCareer);
$htmlComp = ob_get_clean();
u3Check(str_contains($htmlComp, 'data-stat="comp-recap-sub-in"') && str_contains($htmlComp, 'data-stat="comp-recap-unused-bench"'), 'C1-P05: CompetitionView::recap exibe reservas utilizados e banco sem entrar');

// -------------------------------------------------------------------------
// 7. C2-P01 a C2-P03: Integridade conclusiva (ordem, parciais e cobertura)
// -------------------------------------------------------------------------
echo "7. Validando integridade conclusiva C2 (C2-P01 a C2-P03)...\n";

// C2-P01: Independência da ordem dos registros em conflito de identidade
$v1 = makeU3Match(['competition' => 'br-a', 'phase' => 'liga', 'round' => 30, 'hg' => 2, 'ag' => 0, 'stats' => ['goals' => 1, 'assists' => 0, 'yellow_cards' => 1, 'red_cards' => 0, 'minutes' => 90, 'rating' => 8.0]]);
$v2 = makeU3Match(['competition' => 'br-a', 'phase' => 'liga', 'round' => 30, 'hg' => 2, 'ag' => 1, 'stats' => ['goals' => 0, 'assists' => 0, 'yellow_cards' => 1, 'red_cards' => 0, 'minutes' => 70, 'rating' => 7.0], 'exit' => 70, 'participation_state' => MatchParticipation::STATE_SUBSTITUTED_OUT, 'exit_reason' => 'tactical', 'sub_out_recorded' => true]);
$ordAB = CareerStats::aggregateMatches([$v1, $v2], 'Flamengo-RJ', 1);
$ordBA = CareerStats::aggregateMatches([$v2, $v1], 'Flamengo-RJ', 1);
u3Check(
    $ordAB === $ordBA
    && $ordAB['team_matches'] === 1
    && $ordAB['coverage']['identity_conflicts'] === 1
    && $ordAB['yellow_cards'] === 1
    && $ordAB['goals'] === 0
    && $ordAB['minutes'] === 0,
    'C2-P01: conflito de identidade é independente da ordem, preserva consenso (CA=1) e não soma versões divergentes'
);

// C2-P01: Partidas distintas por grupo não colidem
$mGrp1 = makeU3Match(['competition' => 'sp-a1', 'phase' => 'liga', 'group' => 1, 'round' => 1]);
$mGrp2 = makeU3Match(['competition' => 'sp-a1', 'phase' => 'liga', 'group' => 2, 'round' => 1]);
$aggGrps = CareerStats::aggregateMatches([$mGrp1, $mGrp2], 'Flamengo-RJ', 1);
u3Check($aggGrps['team_matches'] === 2 && $aggGrps['coverage']['identity_conflicts'] === 0, 'C2-P01: partidas em grupos distintos são preservadas sem conflito');

// C2-P02a: Vermelho direto sem campo yellow_cards (e sem cards=1) mantém yellow_cards=null
$mDirRedNoY = [
    'competition' => 'br-a', 'phase' => 'liga', 'round' => 31, 'home' => 'Flamengo-RJ', 'away' => 'Palmeiras-SP',
    'hg' => 0, 'ag' => 1, 'status' => 'finalizada', 'minute' => 90, 'lineup' => 'titular',
    'participation_state' => MatchParticipation::STATE_SENT_OFF, 'entry' => 0, 'exit' => 60, 'red_card_minute' => 60,
    'entered_on_field' => true,
    'stats' => ['goals' => 0, 'assists' => 0, 'direct_red' => 1, 'red_cards' => 1, 'minutes' => 60, 'rating' => 4.5],
    'log' => [],
];
$sDirNoY = CareerStats::matchSummary($mDirRedNoY);
u3Check(
    $sDirNoY['red_cards'] === 1 && $sDirNoY['direct_red'] === 1 && $sDirNoY['second_yellow'] === 0 && $sDirNoY['yellow_cards'] === null,
    'C2-P02: vermelho direto sem campo yellow_cards mantém yellow_cards=null (nunca fabrica 0)'
);

// C2-P02b: Registros disciplinares parcialmente preenchidos mantêm independência
$mOnlyRed0 = makeU3Match(['round' => 32, 'stats' => ['goals' => 0, 'assists' => 0, 'red_cards' => 0, 'minutes' => 90, 'rating' => 7.0]]);
$sOnlyRed0 = CareerStats::matchSummary($mOnlyRed0);
u3Check($sOnlyRed0['red_cards'] === 0 && $sOnlyRed0['yellow_cards'] === null, 'C2-P02: red_cards=0 sem yellow_cards/cards preserva yellow_cards=null');

$mOnlyYel1 = makeU3Match(['round' => 33, 'stats' => ['goals' => 0, 'assists' => 0, 'yellow_cards' => 1, 'minutes' => 90, 'rating' => 7.0]]);
$sOnlyYel1 = CareerStats::matchSummary($mOnlyYel1);
u3Check($sOnlyYel1['yellow_cards'] === 1 && $sOnlyYel1['red_cards'] === null, 'C2-P02: yellow_cards=1 sem red_cards/cards preserva red_cards=null');

// C2-P02c: Preservação de minutagem histórica válida em save legado pré-F04 com metadados insuficientes
$mLegPreF04 = [
    'home' => 'Flamengo-RJ', 'away' => 'Santos-SP', 'hg' => 1, 'ag' => 1, 'round' => 34, 'status' => 'finalizada',
    'lineup' => 'reserva', 'entry' => 65, 'exit' => 90,
    'stats' => ['goals' => 0, 'assists' => 1, 'minutes' => 25, 'rating' => 7.1],
    'log' => [],
];
$sLegPre = CareerStats::matchSummary($mLegPreF04);
u3Check($sLegPre['minutes'] === 25 && $sLegPre['played'] === true && $sLegPre['role'] === null, 'C2-P02: save legado pré-F04 preserva minutagem histórica (25\') sem fabricar role');

// C2-P02d: Ausência de classificação indevida de unused_bench com evidência formal não reconciliada ou participated_on_field
$mUnrecBench = makeU3Match([
    'round' => 35, 'lineup' => 'reserva', 'participation_state' => MatchParticipation::STATE_ON_BENCH,
    'entry' => 70, 'exit' => 90, 'entered_on_field' => false,
    'log' => [['minute' => 70, 'text' => "70' | Você entra em campo no lugar de um companheiro.", 'source' => 'engine']],
]);
$sUnrecBench = CareerStats::matchSummary($mUnrecBench);
u3Check($sUnrecBench['role'] === null, 'C2-P02: evidência formal de entrada não reconciliada com ON_BENCH não vira unused_bench');

$mPartFlagBench = makeU3Match([
    'round' => 36, 'lineup' => 'reserva', 'participation_state' => MatchParticipation::STATE_ON_BENCH,
    'entry' => 90, 'exit' => 90, 'entered_on_field' => false, 'participated_on_field' => true,
]);
$sPartFlagBench = CareerStats::matchSummary($mPartFlagBench);
u3Check($sPartFlagBench['role'] === null, 'C2-P02: marcador participated_on_field impede classificação como unused_bench');

// C2-P03: Cobertura granular preservada antes e depois da aposentadoria (sem substituir team_matches por games)
$gCovRet = Game::legacyCreate('Teste U3 Cov Ret', 'Rio de Janeiro', 'RJ', 'meia');
$gCovRet['club'] = 'Flamengo-RJ';
$gCovRet['season'] = 2;
$gCovRet['stage'] = 'aposentado';
$gCovRet['history'] = [
    ['season' => 1, 'club' => 'Flamengo-RJ', 'games' => 15, 'goals' => 3, 'assists' => 2, 'minutes' => 1200],
];
$gCovRet['matches'] = [$mFull, $mBareLeg2 + ['competition' => 'br-a']];
$colBeforeRet = CareerStats::collect($gCovRet);
$retCovBuild = RetiredCareer::build($gCovRet);
$retCovReloaded = json_decode((string)json_encode($retCovBuild), true);
$colAfterRet = CareerStats::collect(RetiredCareer::state($retCovReloaded));
u3Check(
    $colBeforeRet['seasons'][0]['coverage']['team_matches'] === null
    && $colAfterRet['seasons'][0]['coverage']['team_matches'] === null
    && $colBeforeRet['coverage']['team_matches'] === null
    && $colAfterRet['coverage']['team_matches'] === null
    && $colAfterRet['coverage']['complete'] === false
    && $colAfterRet['competitions'][0]['complete'] === false,
    'C2-P03: team_matches desconhecido permanece null (nunca substituído por games) antes e depois da aposentadoria'
);

// C2-P03: Indicação de cobertura parcial nas interfaces (goalHistory, annualRecap, CompetitionView::recap)
$gPartialUi = Game::legacyCreate('Teste U3 Partial UI', 'Rio de Janeiro', 'RJ', 'meia');
$gPartialUi['club'] = 'Flamengo-RJ';
$gPartialUi['matches'] = [$mFull, $mBareLeg2];
ob_start();
Presentation::goalHistory($gPartialUi);
$htmlPartGoals = ob_get_clean();
ob_start();
Presentation::annualRecap($gPartialUi);
$htmlPartAnnual = ob_get_clean();
ob_start();
CompetitionView::recap($gPartialUi);
$htmlPartComp = ob_get_clean();
u3Check(
    str_contains($htmlPartGoals, 'Cobertura parcial')
    && str_contains($htmlPartAnnual, 'Cobertura parcial')
    && str_contains($htmlPartComp, 'Cobertura parcial'),
    'C2-P03: goalHistory, annualRecap e CompetitionView::recap exibem indicação explícita de cobertura parcial'
);

// -------------------------------------------------------------------------
// 8. C2A: Temporada legada sem by_competition + mesma competição em competition_history
// -------------------------------------------------------------------------
echo "8. Validando complemento pontual de cobertura histórica (C2A)...\n";

$gC2A = Game::legacyCreate('Teste U3 C2A', 'Rio de Janeiro', 'RJ', 'meia');
$gC2A['club'] = 'Flamengo-RJ';
$gC2A['season'] = 2;
$gC2A['stage'] = 'aposentado';
$gC2A['history'] = [
    ['season' => 1, 'club' => 'Flamengo-RJ', 'games' => 20, 'goals' => 4, 'assists' => 3, 'minutes' => 1500],
];
$gC2A['competition_history'] = [
    ['season' => 1, 'results' => ['br-a' => ['name' => 'Série A', 'champion' => 'Palmeiras-SP', 'position' => 3]]],
];
$gC2A['matches'] = [$mFull]; // Temporada 2 completa em 'br-a'

$colC2ABefore = CareerStats::collect($gC2A);
$compBefore = $colC2ABefore['competitions'][0] ?? [];
u3Check(
    ($compBefore['competition'] ?? '') === 'br-a'
    && ($compBefore['complete'] ?? true) === false
    && ($compBefore['coverage']['complete'] ?? true) === false
    && array_key_exists('team_matches', $compBefore['coverage'] ?? [])
    && $compBefore['coverage']['team_matches'] === null
    && !empty($compBefore['documented_seasons_only'])
    && ($compBefore['documented_seasons'] ?? 0) === 1
    && isset($colC2ABefore['seasons'][1]['by_competition']['br-a']),
    'C2A: temporada legada sem by_competition impede marcar br-a como cobertura completa na carreira'
);

$retC2A = RetiredCareer::build($gC2A);
$retC2AReloaded = json_decode((string)json_encode($retC2A), true);
$colC2AAfter = CareerStats::collect(RetiredCareer::state($retC2AReloaded));
$compAfter = $colC2AAfter['competitions'][0] ?? [];
u3Check(
    ($compAfter['competition'] ?? '') === 'br-a'
    && ($compAfter['complete'] ?? true) === false
    && ($compAfter['coverage']['complete'] ?? true) === false
    && array_key_exists('team_matches', $compAfter['coverage'] ?? [])
    && $compAfter['coverage']['team_matches'] === null
    && !empty($compAfter['documented_seasons_only'])
    && ($compAfter['documented_seasons'] ?? 0) === 1
    && isset($colC2AAfter['seasons'][1]['by_competition']['br-a']),
    'C2A: aposentadoria + recarga JSON preserva cobertura incompleta, documented_seasons_only e by_competition das temporadas'
);

// partialCoverageNote reporta cobertura por domínio sem usar min() como partidas integralmente documentadas
$noteDomain = CareerStats::partialCoverageNote([
    'team_matches' => 2,
    'participation' => 1,
    'yellow_cards' => 2,
    'red_cards' => 1,
    'complete' => false,
]);
u3Check(
    str_contains($noteDomain, 'participação: 1/2')
    && str_contains($noteDomain, 'amarelos: 2/2')
    && str_contains($noteDomain, 'expulsões: 1/2')
    && !str_contains($noteDomain, 'indicadores completos disponíveis em'),
    'C2A: partialCoverageNote informa cobertura por domínio em vez de afirmar interseção via min()'
);

echo "\n=======================================================\n";
echo "RESULTADO R10-F04-R2-U3: {$passCount} PASS | {$failCount} FAIL\n";
echo "=======================================================\n";

exit($failCount > 0 ? 1 : 0);
