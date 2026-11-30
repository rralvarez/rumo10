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
    $mSub = $gSub['matches'][0];
    $mSub['squad_status'] = ['starter_probability' => 0.65];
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

// -------------------------------------------------------------------------
// 6. C1-P01 / C1-P02 / C1-P04: Snapshot canônico U1, preservação e recarga
// -------------------------------------------------------------------------
echo "6. Validando snapshot canônico da U1, preservação de evidências e recarga (C1)...\n";

// C1-P01a: Consumo real de SquadStatus::materializeForMatch() ($m['squad_status'])
$gSnap = makeU2Career('Flamengo-RJ', 'meia', 86, 801);
$gSnap['stage'] = 'pre_jogo';
$mSnap = &$gSnap['matches'][0];
$snapRes = SquadStatus::materializeForMatch($mSnap, $gSnap);
u2Check(
    isset($mSnap['squad_status']['starter_probability'], $mSnap['squad_status']['sub_probability']),
    'C1-P01: SquadStatus::materializeForMatch() persiste probabilidades canônicas em $m[squad_status]'
);
unset($mSnap);

// C1-P01b: Probabilidades distintas em $m['squad_status'] influenciam efetivamente substituição e entrada
// (mesmo com $g['squad_status'] invertido, prevalece exclusivamente $m['squad_status'])
$subOutHighStart = 0;
$subOutLowStart = 0;
$benchSparkHighSub = 0;
$benchSparkLowSub = 0;
for ($i = 0; $i < 200; $i++) {
    $gA = makeU2Career('Flamengo-RJ', 'atacante', 80, $i + 2000);
    $gA['squad_status'] = ['starter_probability' => 0.10, 'sub_probability' => 0.10];
    $mA = $gA['matches'][0];
    $mA['status'] = 'em_andamento';
    $mA['lineup'] = 'titular';
    $mA['participation_state'] = MatchParticipation::STATE_ON_FIELD;
    $mA['entered_on_field'] = true;
    $mA['entry'] = 0;
    $mA['exit'] = 90;
    $mA['squad_status'] = ['starter_probability' => 0.95];
    MatchParticipation::evaluateStarterSubstitution($mA, $gA, 70);
    if (($mA['participation_state'] ?? '') === MatchParticipation::STATE_SUBSTITUTED_OUT) {
        $subOutHighStart++;
    }

    $gB = makeU2Career('Flamengo-RJ', 'atacante', 80, $i + 3000);
    $gB['squad_status'] = ['starter_probability' => 0.95, 'sub_probability' => 0.95];
    $mB = $gB['matches'][0];
    $mB['status'] = 'em_andamento';
    $mB['lineup'] = 'titular';
    $mB['participation_state'] = MatchParticipation::STATE_ON_FIELD;
    $mB['entered_on_field'] = true;
    $mB['entry'] = 0;
    $mB['exit'] = 90;
    $mB['squad_status'] = ['starter_probability' => 0.30];
    MatchParticipation::evaluateStarterSubstitution($mB, $gB, 70);
    if (($mB['participation_state'] ?? '') === MatchParticipation::STATE_SUBSTITUTED_OUT) {
        $subOutLowStart++;
    }

    // Bench spark losing 0-1 at 70'
    $gBH = makeU2Career('Flamengo-RJ', 'atacante', 70, $i + 4000);
    $gBH['squad_status'] = ['sub_probability' => 0.05];
    $mBH = $gBH['matches'][0];
    $mBH['home'] = 'Flamengo-RJ';
    $mBH['away'] = 'Palmeiras-SP';
    $mBH['hg'] = 0;
    $mBH['ag'] = 1;
    $mBH['status'] = 'em_andamento';
    $mBH['lineup'] = 'reserva';
    $mBH['participation_state'] = MatchParticipation::STATE_ON_BENCH;
    $mBH['entry'] = 90;
    $mBH['exit'] = 90;
    $mBH['squad_status'] = ['sub_probability' => 0.95];
    MatchParticipation::evaluateBenchEntry($mBH, $gBH, 70);
    if ((int)$mBH['entry'] === 70) {
        $benchSparkHighSub++;
    }

    $gBL = makeU2Career('Flamengo-RJ', 'atacante', 70, $i + 5000);
    $gBL['squad_status'] = ['sub_probability' => 0.95];
    $mBL = $gBL['matches'][0];
    $mBL['home'] = 'Flamengo-RJ';
    $mBL['away'] = 'Palmeiras-SP';
    $mBL['hg'] = 0;
    $mBL['ag'] = 1;
    $mBL['status'] = 'em_andamento';
    $mBL['lineup'] = 'reserva';
    $mBL['participation_state'] = MatchParticipation::STATE_ON_BENCH;
    $mBL['entry'] = 90;
    $mBL['exit'] = 90;
    $mBL['squad_status'] = ['sub_probability' => 0.15];
    MatchParticipation::evaluateBenchEntry($mBL, $gBL, 70);
    if ((int)$mBL['entry'] === 70) {
        $benchSparkLowSub++;
    }
}
u2Check($subOutLowStart > $subOutHighStart, "C1-P01: starter_probability menor em \$m[squad_status] aumenta taxa de substituição ({$subOutLowStart} > {$subOutHighStart})");
u2Check($benchSparkHighSub > $benchSparkLowSub, "C1-P01: sub_probability maior em \$m[squad_status] aumenta entrada do banco ({$benchSparkHighSub} > {$benchSparkLowSub})");

// C1-P02a: Preservação de entrada previamente documentada (não sobrescreve)
$gPrevDoc = makeU2Career('Flamengo-RJ', 'meia', 70, 810);
$mPrevDoc = $gPrevDoc['matches'][0];
$mPrevDoc['home'] = 'Flamengo-RJ';
$mPrevDoc['away'] = 'Palmeiras-SP';
$mPrevDoc['hg'] = 4;
$mPrevDoc['ag'] = 0;
$gPrevDoc['states']['risco_lesao'] = 80;
$mPrevDoc['status'] = 'em_andamento';
$mPrevDoc['minute'] = 70;
$mPrevDoc['lineup'] = 'reserva';
$mPrevDoc['participation_state'] = MatchParticipation::STATE_ON_BENCH;
$mPrevDoc['entry'] = 70;
$mPrevDoc['exit'] = 90;
$mPrevDoc['log'] = [['minute' => 70, 'text' => "70' | Você entra em campo no lugar de um companheiro.", 'source' => 'engine']];
MatchParticipation::evaluateBenchEntry($mPrevDoc, $gPrevDoc, 70);
u2Check($mPrevDoc['entry'] === 70, 'C1-P02: evaluateBenchEntry preserva entrada previamente documentada em log formal');
MatchParticipation::sync($mPrevDoc, $gPrevDoc, 70);
u2Check($mPrevDoc['participation_state'] === MatchParticipation::STATE_ON_FIELD && !empty($mPrevDoc['entered_on_field']), 'C1-P02: sync promove entrada documentada sem duplicação');

// C1-P02b: Preservação de evidência formal futura (pending_future > 0)
$gFut = makeU2Career('Flamengo-RJ', 'meia', 70, 811);
$mFut = $gFut['matches'][0];
$mFut['home'] = 'Flamengo-RJ';
$mFut['away'] = 'Palmeiras-SP';
$mFut['hg'] = 0;
$mFut['ag'] = 2;
$mFut['status'] = 'em_andamento';
$mFut['minute'] = 70;
$mFut['lineup'] = 'reserva';
$mFut['participation_state'] = MatchParticipation::STATE_ON_BENCH;
$mFut['entry'] = 90;
$mFut['exit'] = 90;
$mFut['log'] = [['minute' => 80, 'text' => "80' | Você entra em campo no lugar de um companheiro.", 'source' => 'engine']];
MatchParticipation::evaluateBenchEntry($mFut, $gFut, 70);
u2Check($mFut['entry'] === 90, 'C1-P02: evaluateBenchEntry não sobrescreve janela quando há evidência formal futura');
MatchParticipation::sync($mFut, $gFut, 70);
u2Check($mFut['participation_state'] === MatchParticipation::STATE_ON_BENCH && !MatchParticipation::canActOnField($mFut), 'C1-P02: evidência futura mantém jogador no banco e bloqueado fora da janela');

// C1-P02c: Preservação de conflito de entrada
$gConf = makeU2Career('Flamengo-RJ', 'meia', 70, 812);
$mConf = $gConf['matches'][0];
$mConf['status'] = 'em_andamento';
$mConf['minute'] = 70;
$mConf['lineup'] = 'reserva';
$mConf['participation_state'] = MatchParticipation::STATE_ON_BENCH;
$mConf['entry'] = 70;
$mConf['exit'] = 90;
$mConf['log'] = [
    ['minute' => 60, 'text' => "60' | Você entra em campo no lugar de um companheiro.", 'source' => 'engine'],
    ['minute' => 70, 'text' => "70' | Você entra em campo no lugar de um companheiro.", 'source' => 'engine'],
];
MatchParticipation::evaluateBenchEntry($mConf, $gConf, 70);
MatchParticipation::sync($mConf, $gConf, 70);
u2Check($mConf['participation_state'] === MatchParticipation::STATE_ON_BENCH && empty($mConf['entered_on_field']), 'C1-P02: conflito de entrada mantém preservação conservadora no banco');

// C1-P02d / C1-P04: Serialização, recarga e ausência de duplicação de entradas, saídas e eventos
$gSer = makeU2Career('Flamengo-RJ', 'meia', 80, 813);
$mSer = &$gSer['matches'][0];
$mSer['status'] = 'em_andamento';
$mSer['minute'] = 60;
$mSer['lineup'] = 'titular';
$mSer['participation_state'] = MatchParticipation::STATE_ON_FIELD;
$mSer['entered_on_field'] = true;
$mSer['entry'] = 0;
$mSer['exit'] = 90;
$mSer['evaluated_subs'] = [60];
$mSer['evaluated_bench_entries'] = [60];
$mSer['log'][] = ['minute' => 60, 'text' => "60' | Você é substituído após participar da partida.", 'source' => 'engine'];
MatchParticipation::recordExit($mSer, $gSer, 60, 'tactical');
unset($mSer);

$reloaded = json_decode((string)json_encode($gSer), true);
$mRel = &$reloaded['matches'][0];
$logCountBefore = count($mRel['log']);
$soundCountBefore = count($mRel['sound_events'] ?? []);
MatchParticipation::evaluateBenchEntry($mRel, $reloaded, 60);
MatchParticipation::evaluateStarterSubstitution($mRel, $reloaded, 60);
MatchParticipation::sync($mRel, $reloaded, 60);
$mRel['status'] = 'finalizada';
$mRel['minute'] = 90;
MatchParticipation::sync($mRel, $reloaded, 90);
$subOutLogs = array_filter($mRel['log'], static fn($l) => str_contains((string)($l['text'] ?? ''), 'Você é substituído'));
u2Check(
    $mRel['evaluated_subs'] === [60]
    && $mRel['evaluated_bench_entries'] === [60]
    && count($subOutLogs) === 1
    && count($mRel['sound_events'] ?? []) === $soundCountBefore
    && $mRel['exit_reason'] === 'tactical'
    && MatchParticipation::playedMinutes($mRel) === 60,
    'C1-P04: serialização/recarga preserva marcadores, minutagem, motivo único e zero duplicação de eventos'
);
unset($mRel);

// C1-P04: Encerramento normal por FULL_TIME, D1/D2 e preservação de F07
$gFt = makeU2Career('Flamengo-RJ', 'meia', 85, 814);
$mFt = $gFt['matches'][0];
$mFt['status'] = 'finalizada';
$mFt['minute'] = 90;
$mFt['lineup'] = 'titular';
$mFt['participation_state'] = MatchParticipation::STATE_ON_FIELD;
$mFt['entered_on_field'] = true;
$mFt['entry'] = 0;
$mFt['exit'] = 90;
MatchParticipation::sync($mFt, $gFt, 90);
$penFt = PenaltyShootout::start($gFt, $mFt);
u2Check(
    $mFt['participation_state'] === MatchParticipation::STATE_FULL_TIME
    && MatchParticipation::playedMinutes($mFt) === 90
    && $penFt['protagonist_eligible'] === true,
    'C1-P04: encerramento normal consolida FULL_TIME, 90 minutos e elegibilidade F07'
);

echo "\n=======================================================\n";
echo "RESULTADO R10-F04-R2-U2: {$passCount} PASS | {$failCount} FAIL\n";
echo "=======================================================\n";

exit($failCount > 0 ? 1 : 0);
