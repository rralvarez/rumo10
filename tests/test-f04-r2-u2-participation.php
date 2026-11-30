<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

$passCount = 0;
$failCount = 0;

function u2Check(bool $cond, string $label): void {
    global $passCount, $failCount;
    if ($cond) {
        $passCount++;
    } else {
        $failCount++;
        fwrite(STDERR, "  [FAIL] {$label}\n");
    }
}

function makeU2Career(string $club, string $pos, int $ovr, int $seed = 1, string $mode = 'normal'): array {
    $basePos = in_array($pos, Rules::POSITIONS, true) ? $pos : 'meia';
    $g = Game::legacyCreate('Teste U2 ' . $seed, 'Rio de Janeiro', 'RJ', $basePos);
    $g['position'] = $pos;
    $g['club'] = $club;
    $g['play_mode'] = $mode;
    $teams = Rules::TEAMS;
    if (!in_array($club, $teams, true)) {
        $teams[0] = $club;
    }
    $g['teams'] = $teams;
    $g['matches'] = Schedule::generate($teams);
    $g['story_seed'] = hash('sha256', "u2-seed-{$club}-{$pos}-{$seed}");
    $g['states']['energia'] = 85;
    $g['states']['risco_lesao'] = 10;
    $g['states']['confianca_treinador'] = 55;
    $g['states']['ritmo_jogo'] = 55;
    foreach ($g['skills'] as $k => &$sk) {
        $sk['value'] = $ovr;
    }
    unset($sk);
    return $g;
}

echo "=== R10-F04-R2-U2: SUÍTE DE MINUTAGEM, PARTICIPAÇÃO E SUBSTITUIÇÕES ===\n\n";

// -------------------------------------------------------------------------
// 1. U2-P01: Minutagem efetiva por estado e limites temporais
// -------------------------------------------------------------------------
echo "1. Validando minutagem efetiva e limites temporais (U2-P01)...\n";

$baseMatch = [
    'home' => 'Flamengo-RJ',
    'away' => 'Palmeiras-SP',
    'hg' => 1,
    'ag' => 1,
    'status' => 'finalizada',
    'minute' => 90,
    'entered_on_field' => true,
];

u2Check(MatchParticipation::playedMinutes(array_merge($baseMatch, [
    'lineup' => 'titular', 'participation_state' => MatchParticipation::STATE_FULL_TIME, 'entry' => 0, 'exit' => 90,
])) === 90, 'U2-P01: titular completo contabiliza 90 minutos');

foreach ([60, 70, 80] as $exitMin) {
    u2Check(MatchParticipation::playedMinutes(array_merge($baseMatch, [
        'lineup' => 'titular', 'participation_state' => MatchParticipation::STATE_SUBSTITUTED_OUT,
        'entry' => 0, 'exit' => $exitMin, 'exit_reason' => 'tactical', 'sub_out_recorded' => true,
    ])) === $exitMin, "U2-P01: titular substituído aos {$exitMin}' contabiliza {$exitMin} minutos");
}

foreach ([60 => 30, 70 => 20, 80 => 10] as $entryMin => $expMin) {
    u2Check(MatchParticipation::playedMinutes(array_merge($baseMatch, [
        'lineup' => 'reserva', 'participation_state' => MatchParticipation::STATE_FULL_TIME,
        'entry' => $entryMin, 'exit' => 90, 'sub_in_recorded' => true,
    ])) === $expMin, "U2-P01: reserva entrando aos {$entryMin}' até o fim contabiliza {$expMin} minutos");
}

u2Check(MatchParticipation::playedMinutes(array_merge($baseMatch, [
    'lineup' => 'reserva', 'participation_state' => MatchParticipation::STATE_SUBSTITUTED_OUT,
    'entry' => 60, 'exit' => 75, 'exit_reason' => 'injury', 'sub_in_recorded' => true, 'sub_out_recorded' => true,
])) === 15, 'U2-P01: reserva que entra aos 60\' e sai lesionado aos 75\' contabiliza 15 minutos');

u2Check(MatchParticipation::playedMinutes(array_merge($baseMatch, [
    'lineup' => 'reserva', 'participation_state' => MatchParticipation::STATE_ON_BENCH,
    'entry' => 90, 'exit' => 90, 'entered_on_field' => false,
])) === 0, 'U2-P01: reserva não utilizado contabiliza 0 minutos');

u2Check(MatchParticipation::playedMinutes(array_merge($baseMatch, [
    'lineup' => 'nao_relacionado', 'participation_state' => MatchParticipation::STATE_NOT_SELECTED,
    'entry' => 90, 'exit' => 90, 'entered_on_field' => false,
])) === 0, 'U2-P01: não relacionado contabiliza 0 minutos');

u2Check(MatchParticipation::playedMinutes(array_merge($baseMatch, [
    'lineup' => 'suspenso', 'participation_state' => MatchParticipation::STATE_SUSPENDED,
    'entry' => 90, 'exit' => 90, 'entered_on_field' => false,
])) === 0, 'U2-P01: suspenso contabiliza 0 minutos');

u2Check(MatchParticipation::playedMinutes(array_merge($baseMatch, [
    'lineup' => 'titular', 'participation_state' => MatchParticipation::STATE_FULL_TIME,
    'entry' => -5, 'exit' => 90,
])) === 0, 'U2-P01: entrada negativa inválida contabiliza 0 minutos');

u2Check(MatchParticipation::playedMinutes(array_merge($baseMatch, [
    'lineup' => 'titular', 'participation_state' => MatchParticipation::STATE_FULL_TIME,
    'entry' => 70, 'exit' => 60,
])) === 0, 'U2-P01: janela invertida contabiliza 0 minutos');

// -------------------------------------------------------------------------
// 2. U2-P02: Entrada de reservas (60', 70', 80', unused, físico e contexto)
// -------------------------------------------------------------------------
echo "2. Validando entradas orgânicas do banco (U2-P02)...\n";

$healthyEntries = [];
$fatiguedUsed = 0;
$healthyUsed = 0;
for ($i = 0; $i < 120; $i++) {
    $gH = makeU2Career('Flamengo-RJ', 'meia', 64, $i + 1);
    $gH['states']['energia'] = 88;
    $gH['states']['risco_lesao'] = 5;
    $mH = $gH['matches'][0];
    MatchParticipation::prepare($mH, $gH, []);
    if (($mH['lineup'] ?? '') === 'reserva') {
        $e = (int)$mH['entry'];
        $healthyEntries[$e] = ($healthyEntries[$e] ?? 0) + 1;
        if ($e < 90) {
            $healthyUsed++;
        }
    }

    $gF = makeU2Career('Flamengo-RJ', 'meia', 64, $i + 500);
    $gF['states']['energia'] = 28;
    $gF['states']['risco_lesao'] = 80;
    $mF = $gF['matches'][0];
    MatchParticipation::prepare($mF, $gF, []);
    if (($mF['lineup'] ?? '') === 'reserva' && (int)$mF['entry'] < 90) {
        $fatiguedUsed++;
    }
}
u2Check(
    ($healthyEntries[60] ?? 0) > 0 && ($healthyEntries[70] ?? 0) > 0 && ($healthyEntries[80] ?? 0) > 0 && ($healthyEntries[90] ?? 0) > 0,
    'U2-P02: reservas distribuem-se organicamente entre entradas aos 60\', 70\', 80\' e permanência no banco'
);
u2Check(($healthyEntries[0] ?? 0) === 0, 'U2-P02: reserva nunca inicia com entry=0');
u2Check($healthyUsed > $fatiguedUsed, 'U2-P02: condição física degradada reduz frequência de entrada do banco');

// Idempotência de evaluateBenchEntry
$gBenchIdem = makeU2Career('Flamengo-RJ', 'atacante', 68, 999);
$mBenchIdem = $gBenchIdem['matches'][0];
$mBenchIdem['lineup'] = 'reserva';
$mBenchIdem['participation_state'] = MatchParticipation::STATE_ON_BENCH;
$mBenchIdem['entry'] = 90;
$mBenchIdem['exit'] = 90;
$mBenchIdem['minute'] = 70;
$mBenchIdem['evaluated_bench_entries'] = [70];
MatchParticipation::evaluateBenchEntry($mBenchIdem, $gBenchIdem, 70);
u2Check($mBenchIdem['entry'] === 90, 'U2-P02: evaluateBenchEntry é idempotente para o mesmo minuto');

// -------------------------------------------------------------------------
// 3. U2-P03 & U2-P04: Substituição orgânica de titulares e motivos de saída
// -------------------------------------------------------------------------
echo "3. Validando substituições de titulares e motivos de saída (U2-P03/U2-P04)...\n";

$subCounts = [60 => 0, 70 => 0, 80 => 0, 90 => 0];
$tacticalCount = 0;
$fatigueCount = 0;
for ($i = 0; $i < 120; $i++) {
    $gSub = makeU2Career('Flamengo-RJ', 'atacante', 78, $i + 200);
    $gSub['states']['energia'] = ($i % 2 === 0) ? 85 : 38;
    $gSub['states']['risco_lesao'] = ($i % 2 === 0) ? 10 : 65;
    $gSub['squad_status'] = ['starter_probability' => 0.65];
    $mSub = $gSub['matches'][0];
    $mSub['status'] = 'em_andamento';
    $mSub['lineup'] = 'titular';
    $mSub['participation_state'] = MatchParticipation::STATE_ON_FIELD;
    $mSub['entered_on_field'] = true;
    $mSub['entry'] = 0;
    $mSub['exit'] = 90;
    foreach ([60, 70, 80] as $min) {
        $mSub['minute'] = $min;
        MatchParticipation::evaluateStarterSubstitution($mSub, $gSub, $min);
        MatchParticipation::sync($mSub, $gSub, $min);
    }
    $ex = (int)$mSub['exit'];
    $subCounts[$ex] = ($subCounts[$ex] ?? 0) + 1;
    if (($mSub['exit_reason'] ?? '') === 'tactical') {
        $tacticalCount++;
    } elseif (($mSub['exit_reason'] ?? '') === 'fatigue') {
        $fatigueCount++;
    }
}
u2Check(
    $subCounts[60] > 0 && $subCounts[70] > 0 && $subCounts[80] > 0 && $subCounts[90] > 0,
    'U2-P03: titulares podem sair aos 60\', 70\', 80\' ou completar 90\' sem minuto fixo obrigatório'
);
u2Check($tacticalCount > 0 && $fatigueCount > 0, 'U2-P04: substituições registram motivos persistentes tactical e fatigue');

// Goleiro protegido contra substituição tática rotineira e reserva protegido
$gGk = makeU2Career('Flamengo-RJ', 'goleiro', 80, 301);
$mGk = $gGk['matches'][0];
$mGk['lineup'] = 'titular';
$mGk['participation_state'] = MatchParticipation::STATE_ON_FIELD;
$mGk['entry'] = 0;
$mGk['exit'] = 90;
foreach ([60, 70, 80] as $min) {
    MatchParticipation::evaluateStarterSubstitution($mGk, $gGk, $min);
}
u2Check($mGk['exit'] === 90 && empty($mGk['exit_reason']), 'U2-P03: goleiro saudável não sofre substituição tática rotineira');

// Pós-saída bloqueia ação em campo e pênaltis
$gPostExit = makeU2Career('Flamengo-RJ', 'meia', 82, 302);
$mPost = $gPostExit['matches'][0];
$mPost['status'] = 'em_andamento';
$mPost['lineup'] = 'titular';
$mPost['participation_state'] = MatchParticipation::STATE_ON_FIELD;
$mPost['entered_on_field'] = true;
$mPost['entry'] = 0;
$mPost['exit'] = 90;
$mPost['minute'] = 70;
MatchParticipation::recordExit($mPost, $gPostExit, 70, 'tactical');
$mPost['log'][] = ['minute' => 70, 'text' => "70' | Você é substituído após participar da partida.", 'source' => 'engine'];
u2Check(!MatchParticipation::canActOnField($mPost), 'U2-P03/U2-P06: titular substituído aos 70\' perde canActOnField imediatamente');
$mPost['status'] = 'finalizada';
$mPost['minute'] = 90;
MatchParticipation::sync($mPost, $gPostExit, 90);
$penPost = PenaltyShootout::start($gPostExit, $mPost);
u2Check($penPost['protagonist_eligible'] === false, 'U2-P06: titular substituído não é elegível para disputa de pênaltis');

// Save legado sem evidência de saída não fabrica exit_reason
$mLegacy = [
    'home' => 'Flamengo-RJ',
    'away' => 'Palmeiras-SP',
    'status' => 'finalizada',
    'minute' => 90,
    'lineup' => 'titular',
    'entry' => 0,
    'exit' => 90,
    'entered_on_field' => true,
    'participation_state' => MatchParticipation::STATE_FULL_TIME,
];
$legacyRes = MatchParticipation::resolveExit($mLegacy);
u2Check($legacyRes['status'] === 'none' && $legacyRes['kind'] === null, 'U2-P04: partida encerrada sem evidência de saída não fabrica exit_reason retrospectivo');

// -------------------------------------------------------------------------
// 4. U2-P05: Calibração esportiva e aderência ao OpportunityForecast
// -------------------------------------------------------------------------
echo "4. Validando calibração estatística com OpportunityForecast (U2-P05)...\n";

$calProfiles = [
    'Titular provável (92)' => 92,
    'Disputa (77)'          => 77,
    'Reserva utilizado (64)'=> 64,
    'Reserva eventual (46)' => 46,
];
$avgCareerMins = [];
$allStarterMins = [];
$allUsedSubMins = [];

foreach ($calProfiles as $label => $ovr) {
    $sumMins = 0;
    $nCal = 80;
    for ($i = 0; $i < $nCal; $i++) {
        $gCal = makeU2Career('Flamengo-RJ', 'meia', $ovr, $i + 1000);
        $gCal['stage'] = 'pre_jogo';
        $idxCal = Game::currentIndex($gCal);
        SquadStatus::materialize($gCal);
        MatchParticipation::prepare($gCal['matches'][$idxCal], $gCal, []);
        $gCal['stage'] = 'partida';
        for ($s = 0; $s < 25 && $gCal['stage'] === 'partida'; $s++) {
            $mc = $gCal['matches'][$idxCal];
            $gCal = MatchParticipation::canActOnField($mc)
                ? Game::command($gCal, 'choice', ['option' => 0])
                : Game::command($gCal, 'advance');
        }
        $mEnd = $gCal['matches'][$idxCal];
        $pm = MatchParticipation::playedMinutes($mEnd);
        $sumMins += $pm;
        if (($mEnd['lineup'] ?? '') === 'titular') {
            $allStarterMins[] = $pm;
        } elseif (($mEnd['lineup'] ?? '') === 'reserva' && !empty($mEnd['entered_on_field'])) {
            $allUsedSubMins[] = $pm;
        }
    }
    $avgCareerMins[$label] = $sumMins / $nCal;
    echo sprintf("  [%s] avgCareerMin=%.1f'\n", $label, $avgCareerMins[$label]);
}

$meanStarter = array_sum($allStarterMins) / max(1, count($allStarterMins));
$meanUsedSub = array_sum($allUsedSubMins) / max(1, count($allUsedSubMins));
echo sprintf("  [Médias globais] titular=%.1f' (ref 78') | reserva utilizado=%.1f' (ref 23')\n", $meanStarter, $meanUsedSub);

u2Check($meanStarter >= 70.0 && $meanStarter <= 86.0, 'U2-P05: média de minutos de titulares aderente à referência OpportunityForecast (~78\')');
u2Check($meanUsedSub >= 17.0 && $meanUsedSub <= 28.0, 'U2-P05: média de minutos de reservas utilizados aderente à referência OpportunityForecast (~23\')');
u2Check(
    $avgCareerMins['Titular provável (92)'] > $avgCareerMins['Disputa (77)']
    && $avgCareerMins['Disputa (77)'] > $avgCareerMins['Reserva utilizado (64)']
    && $avgCareerMins['Reserva utilizado (64)'] > $avgCareerMins['Reserva eventual (46)'],
    'U2-P05: minutagem realizada preserva hierarquia esportiva monotônica entre perfis'
);

// -------------------------------------------------------------------------
// 5. U2-P06: Consistência entre Normal, Rápido e Expresso + reload/idempotência
// -------------------------------------------------------------------------
echo "5. Validando modos Normal, Rápido e Expresso e idempotência (U2-P06)...\n";

foreach (['normal', 'rapido', 'expresso'] as $mode) {
    $gMode = makeU2Career('Flamengo-RJ', 'meia', 78, 777, $mode);
    $idxM = Game::currentIndex($gMode);
    if ($mode === 'normal') {
        $gMode['stage'] = 'pre_jogo';
        SquadStatus::materialize($gMode);
        MatchParticipation::prepare($gMode['matches'][$idxM], $gMode, []);
        $gMode['stage'] = 'partida';
        for ($s = 0; $s < 25 && $gMode['stage'] === 'partida'; $s++) {
            $mc = $gMode['matches'][$idxM];
            $gMode = MatchParticipation::canActOnField($mc)
                ? Game::command($gMode, 'choice', ['option' => 0])
                : Game::command($gMode, 'advance');
        }
    } else {
        $gMode['stage'] = 'treino';
        $gMode = PlayMode::simulate($gMode, 'equilibrio');
    }
    $mDone = $gMode['matches'][$idxM];
    $validStates = [
        MatchParticipation::STATE_FULL_TIME,
        MatchParticipation::STATE_SUBSTITUTED_OUT,
        MatchParticipation::STATE_SENT_OFF,
        MatchParticipation::STATE_ON_BENCH,
        MatchParticipation::STATE_NOT_SELECTED,
        MatchParticipation::STATE_SUSPENDED,
    ];
    u2Check(
        $mDone['status'] === 'finalizada' && in_array($mDone['participation_state'], $validStates, true),
        "U2-P06: modo {$mode} conclui partida com estado de participação canônico válido"
    );
    $minsBefore = $mDone['stats']['minutes'] ?? MatchParticipation::playedMinutes($mDone);
    MatchParticipation::sync($mDone, $gMode, 90);
    $minsAfter = MatchParticipation::playedMinutes($mDone);
    u2Check($minsBefore === $minsAfter, "U2-P06: modo {$mode} preserva minutagem idempotente após sync adicional");
}

echo "\n=======================================================\n";
echo "RESULTADO R10-F04-R2-U2: {$passCount} PASS | {$failCount} FAIL\n";
echo "=======================================================\n";

exit($failCount > 0 ? 1 : 0);
