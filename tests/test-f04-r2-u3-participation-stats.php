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
u3Check(str_contains($htmlAnnual, 'data-stat="recap-starts"') && str_contains($htmlAnnual, 'data-stat="recap-yellow"'), 'U3-P06: Presentation::annualRecap exibe titularidade e disciplina');

echo "\n=======================================================\n";
echo "RESULTADO R10-F04-R2-U3: {$passCount} PASS | {$failCount} FAIL\n";
echo "=======================================================\n";

exit($failCount > 0 ? 1 : 0);
