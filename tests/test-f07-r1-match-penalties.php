<?php
declare(strict_types=1);
ini_set('memory_limit', '512M');

putenv('RUMOHUB_ENABLED=0');
putenv('RUMOHUB_BENEFITS=0');

require dirname(__DIR__) . '/app/bootstrap.php';

set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, "\n[EXCEPTION] " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
});

$checks = 0;
function okF07(bool $cond, string $msg): void
{
    global $checks;
    $checks++;
    if (!$cond) {
        throw new RuntimeException("FALHA R10-F07-R1: {$msg}");
    }
    echo "  [PASS] {$msg}\n";
}

function makeMatchCareerF07(string $pos, int $skillVal, int $conf, int $ene, int $rhythm, float $ownOvr, float $oppOvr): array
{
    $g = Game::create('Atleta F07', 'São Paulo', 'SP', $pos, 'Santos-SP');
    foreach ($g['skills'] as &$sk) {
        $sk['value'] = $skillVal;
    }
    unset($sk);
    $g['states']['confianca'] = $conf;
    $g['states']['energia'] = $ene;
    $g['states']['ritmo_jogo'] = $rhythm;
    $g['stage'] = 'partida';
    $i = Game::currentIndex($g);
    $g['matches'][$i]['status'] = 'em_andamento';
    $g['matches'][$i]['participation_state'] = MatchParticipation::STATE_ON_FIELD;
    $g['matches'][$i]['lineup'] = 'titular';
    $g['matches'][$i]['entry'] = 0;
    $g['matches'][$i]['exit'] = 90;
    $g['matches'][$i]['minute'] = 15;
    $g['matches'][$i]['home_overall'] = $g['matches'][$i]['home'] === $g['club'] ? $ownOvr : $oppOvr;
    $g['matches'][$i]['away_overall'] = $g['matches'][$i]['home'] === $g['club'] ? $oppOvr : $ownOvr;
    return $g;
}

echo "=== R10-F07-R1: SUÍTE DE HOMOLOGAÇÃO DOS PÊNALTIS EM PARTIDA ===\n";

// 1. Conversão, preservação de shot_kind, faixas e diferenciação
echo "\n1. Validando shot_kind, Faixas de Probabilidade e Jogo Aberto...\n";

$gOpen = makeMatchCareerF07('centroavante', 70, 60, 75, 60, 74.0, 74.0);
$openChoices = Game::choices($gOpen);
$openNormalTrace = ActionResolution::trace($gOpen, $openChoices[0]);
$openLongTrace = ActionResolution::trace($gOpen, $openChoices[3]);
okF07(
    ($openChoices[0]['shot_kind'] ?? '') === 'normal'
    && ($openChoices[3]['shot_kind'] ?? '') === 'long'
    && $openNormalTrace['kind'] === 'normal'
    && $openLongTrace['kind'] === 'long'
    && $openNormalTrace['chance'] < 45.0
    && $openLongTrace['chance'] < 15.0,
    "Chutes em jogo aberto (id=0) preservam shot_kind e probabilidades originais (normal={$openNormalTrace['chance']}%, long={$openLongTrace['chance']}%)"
);

$gInit = makeMatchCareerF07('centroavante', 45, 45, 65, 50, 65.0, 72.0);
$idxInit = Game::currentIndex($gInit);
$gInit['matches'][$idxInit]['active_match_penalty'] = ['status' => 'taking_kick', 'window' => '15-35'];
$chInit = Game::choices($gInit);
$pInit = array_map(static fn($o) => Game::chance($gInit, $o), $chInit);
okF07(
    $chInit[0]['shot_kind'] === 'penalty_power'
    && $chInit[1]['shot_kind'] === 'penalty_placement'
    && $chInit[2]['shot_kind'] === 'penalty_wait_keeper'
    && $chInit[3]['shot_kind'] === 'penalty_risk',
    'Situação 1401 preserva as 4 modalidades distintas de shot_kind'
);
okF07(
    $pInit[1] >= 60.0 && $pInit[1] <= 71.0 && $pInit[3] >= 58.0 && $pInit[3] < $pInit[1],
    'Iniciante (skills=45) permanece na faixa ~60%–70% (' . implode('%, ', $pInit) . '%)'
);

$gMid = makeMatchCareerF07('centroavante', 65, 60, 75, 60, 72.0, 72.0);
$gMid['matches'][Game::currentIndex($gMid)]['active_match_penalty'] = ['status' => 'taking_kick', 'window' => '15-35'];
$pMid = array_map(static fn($o) => Game::chance($gMid, $o), Game::choices($gMid));
okF07(
    $pMid[1] >= 75.0 && $pMid[1] <= 81.0 && $pMid[0] >= 75.0 && $pMid[2] >= 75.0,
    'Cobrador mediano (skills=65) permanece na faixa ~75%–80% (' . implode('%, ', $pMid) . '%)'
);

$gSpec = makeMatchCareerF07('centroavante', 88, 85, 85, 75, 82.0, 74.0);
$idxSpec = Game::currentIndex($gSpec);
$gSpec['matches'][$idxSpec]['active_match_penalty'] = ['status' => 'taking_kick', 'window' => '15-35'];
// Simula sequência ofensiva prévia para provar que NÃO contamina pênalti
$gSpec['matches'][$idxSpec]['momentum_actions'] = 2;
$chSpec = Game::choices($gSpec);
$trSpec = array_map(static fn($o) => ActionResolution::trace($gSpec, $o), $chSpec);
$pSpec = array_map(static fn($t) => $t['chance'], $trSpec);
okF07(
    $pSpec[1] >= 85.0 && $pSpec[1] <= 90.0
    && count(array_unique(array_map('strval', $pSpec))) === 4,
    'Especialista (skills=88) permanece em ~85%–90% sem saturação simultânea das 4 opções (' . implode('%, ', $pSpec) . '%)'
);
okF07(
    $trSpec[1]['extra_sequence_bonus'] === 0
    && $trSpec[1]['opponent_unit_source'] === 'collective_fallback',
    'Pênalti não recebe bônus de sequência ofensiva e identifica fallback coletivo do adversário'
);

$gExtreme = makeMatchCareerF07('meia', 40, 15, 20, 40, 62.0, 90.0);
$gExtreme['matches'][Game::currentIndex($gExtreme)]['active_match_penalty'] = ['status' => 'taking_kick', 'window' => '60-70'];
$pExt = array_map(static fn($o) => Game::chance($gExtreme, $o), Game::choices($gExtreme));
okF07(
    $pExt[1] < 60.0 && $pExt[3] < $pExt[1],
    'Condições extremas reduzem naturalmente abaixo de 60% sem piso artificial (' . implode('%, ', $pExt) . '%)'
);

// 2. Modos automatizados (1400 e 1401)
echo "\n2. Validando Estratégias nos Modos Automatizados (1400 e 1401)...\n";
$pmOpt = new ReflectionMethod(PlayMode::class, 'option');

$gReqAuto = makeMatchCareerF07('centroavante', 58, 65, 80, 60, 74.0, 74.0);
$gReqAuto['play_mode'] = 'rapido';
$gReqAuto['matches'][Game::currentIndex($gReqAuto)]['active_match_penalty'] = ['status' => 'pending_request', 'victim' => 'companheiro'];
okF07(
    $pmOpt->invoke(null, $gReqAuto, 'protagonismo') === 0,
    'Situação 1400: estratégia Protagonismo prioriza solicitar a cobrança (opção 0)'
);
okF07(
    $pmOpt->invoke(null, $gReqAuto, 'coletivo') === 2,
    'Situação 1400: estratégia Coletivo preserva identidade incentivando o companheiro (opção 2)'
);

$gKickAuto = makeMatchCareerF07('centroavante', 70, 65, 80, 65, 74.0, 74.0);
$gKickAuto['play_mode'] = 'expresso';
$gKickAuto['matches'][Game::currentIndex($gKickAuto)]['active_match_penalty'] = ['status' => 'taking_kick', 'window' => '15-35'];
$kickPickedEquil = $pmOpt->invoke(null, $gKickAuto, 'equilibrio');
$kickPickedProt = $pmOpt->invoke(null, $gKickAuto, 'protagonismo');
okF07(
    $kickPickedEquil === 1 && in_array($kickPickedProt, [0, 1], true),
    "Situação 1401: modos automatizados usam probabilidade efetiva + estratégia (equilibrio={$kickPickedEquil}, protagonismo={$kickPickedProt})"
);

// 3. Estatísticas, +2 XP finalização, nota, identidade 1400->1401 e idempotência
echo "\n3. Validando XP (+2 finalização), Confiança, Nota, Identidade e Elegibilidade...\n";
$gScore = makeMatchCareerF07('centroavante', 75, 65, 80, 70, 75.0, 72.0);
$gScore['age'] = 24;
$gScore['progression_version'] = 2;
$idxS = Game::currentIndex($gScore);
$gScore['matches'][$idxS]['active_match_penalty'] = ['status' => 'pending_request', 'victim' => 'companheiro', 'window' => '15-35'];
// Transição 1400 -> 1401 usa random_int (75%): executada em tentativas estocásticas limitadas e contabilizadas
$gAfterReq = null;
$reqAttempts = 0;
$maxReqAttempts = 16;
for ($tryReq = 1; $tryReq <= $maxReqAttempts; $tryReq++) {
    $reqAttempts = $tryReq;
    $candReq = Game::command($gScore, 'choice', ['option' => 0], false, static fn(int $min, int $max): int => $min);
    if (($candReq['matches'][$idxS]['active_match_penalty']['status'] ?? '') === 'taking_kick') {
        $gAfterReq = $candReq;
        break;
    }
}
okF07(
    $gAfterReq !== null
    && ($gAfterReq['matches'][$idxS]['active_match_penalty']['status'] ?? '') === 'taking_kick'
    && ($gAfterReq['matches'][$idxS]['active_match_penalty']['window'] ?? '') === '15-35',
    "Transição estocástica controlada 1400 -> 1401 preserva janela '15-35' (tentativas={$reqAttempts}/{$maxReqAttempts})"
);

$xpBefore = (int) $gAfterReq['skills']['finalizacao']['xp'];
$confBefore = (int) $gAfterReq['states']['confianca'];
$gAfterKick = Game::command($gAfterReq, 'choice', ['option' => 1], false, static fn(int $min, int $max): int => $min);
$xpAfter = (int) $gAfterKick['skills']['finalizacao']['xp'];
$stKick = $gAfterKick['matches'][$idxS]['stats'];
okF07(
    $xpAfter > $xpBefore
    && ($gAfterKick['feedback']['effects']['XP finalizacao'] ?? 0) > 0
    && (int)$stKick['goals'] === 1
    && (int)$stKick['shots'] === 1
    && (int)$stKick['penalties_taken'] === 1
    && (int)$stKick['penalties_scored'] === 1
    && in_array('15-35', $gAfterKick['matches'][$idxS]['resolved_penalties'] ?? [], true)
    && (int)$gAfterKick['states']['confianca'] >= $confBefore,
    "Pênalti convertido concede +2 XP em finalização ({$xpBefore} -> {$xpAfter}), 1 gol, 1 cobrança, chave canônica '15-35' e preserva confiança"
);

// Idempotência e neutralidade pré-sorteio: matriz completa das 6 representações x (com/sem window)
$gMissKick = Game::command($gAfterReq, 'choice', ['option' => 1], false, static fn(int $min, int $max): int => $max);
$crossCases = [
    'miss_canonica_com_window' => [$gMissKick, '15-35', ['status' => 'taking_kick', 'window' => '15-35'], false],
];
foreach (['15-35', 'protagonist:15-35', 'protagonist:15', 'protagonist:pen:15', 'teammate:15', 'pen:15'] as $repKey) {
    $crossCases["{$repKey}|com_window"] = [$gAfterKick, $repKey, ['status' => 'taking_kick', 'window' => '15-35'], true];
    $crossCases["{$repKey}|sem_window"] = [$gAfterKick, $repKey, ['status' => 'taking_kick'], false];
}
foreach ($crossCases as $caseName => [$baseState, $resolvedKey, $activePatch, $forceSuccess]) {
    $gReplay = $baseState;
    $gReplay['matches'][$idxS]['minute'] = 15;
    $gReplay['matches'][$idxS]['resolved_penalties'] = [$resolvedKey];
    $gReplay['matches'][$idxS]['active_match_penalty'] = $activePatch;
    $achBefore = $gReplay['achievement_events'] ?? [];
    $rngCalls = 0;
    $spyRng = static function (int $min, int $max) use (&$rngCalls, $forceSuccess): int {
        $rngCalls++;
        return $forceSuccess ? $min : $max;
    };
    $gAfterReplay = Game::command($gReplay, 'choice', ['option' => 1], false, $spyRng);
    $stReplay = $gAfterReplay['matches'][$idxS]['stats'];
    $stBase = $baseState['matches'][$idxS]['stats'];
    okF07(
        $rngCalls === 0
        && empty($gAfterReplay['matches'][$idxS]['active_match_penalty'])
        && empty($gAfterReplay['feedback']['sound_event_id'])
        && ($gAfterReplay['achievement_events'] ?? []) === $achBefore
        && (int)$gAfterReplay['matches'][$idxS]['minute'] === 15
        && (int)$stReplay['goals'] === (int)$stBase['goals']
        && (int)$stReplay['shots'] === (int)$stBase['shots']
        && (int)$stReplay['penalties_taken'] === (int)$stBase['penalties_taken']
        && (int)($stReplay['penalties_scored'] ?? 0) === (int)($stBase['penalties_scored'] ?? 0)
        && (int)($stReplay['penalties_missed'] ?? 0) === (int)($stBase['penalties_missed'] ?? 0)
        && (int)$gAfterReplay['skills']['finalizacao']['xp'] === (int)$baseState['skills']['finalizacao']['xp']
        && (int)$gAfterReplay['states']['confianca'] === (int)$baseState['states']['confianca']
        && (int)$gAfterReplay['matches'][$idxS]['hg'] === (int)$baseState['matches'][$idxS]['hg']
        && (int)$gAfterReplay['matches'][$idxS]['ag'] === (int)$baseState['matches'][$idxS]['ag'],
        "Idempotência e neutralidade ({$caseName}): 0 RNG, sem conquistas/som/avanço e estado intacto"
    );
}

// Cobrança adversária ou de outra janela NÃO bloqueia nova cobrança legítima da equipe
$gNextLegit = $gAfterKick;
$gNextLegit['matches'][$idxS]['minute'] = 35;
$gNextLegit['matches'][$idxS]['resolved_penalties'] = ['15-35', 'opponent:35', 'opponent:35-45'];
$gNextLegit['matches'][$idxS]['active_match_penalty'] = ['status' => 'taking_kick', 'window' => '35-45'];
$gNextRes = Game::command($gNextLegit, 'choice', ['option' => 1], false, static fn(int $min, int $max): int => $min);
okF07(
    (int)$gNextRes['matches'][$idxS]['stats']['penalties_taken'] === 2
    && (int)$gNextRes['matches'][$idxS]['stats']['penalties_scored'] === 2
    && in_array('35-45', $gNextRes['matches'][$idxS]['resolved_penalties'] ?? [], true),
    'Cobrança adversária e janela anterior (15-35) não bloqueiam nova cobrança legítima (35-45)'
);

// Cobrança de companheiro já resolvida pela janela '15-35' impede nova resolução de 1400/1401
$gMate = makeMatchCareerF07('centroavante', 75, 65, 80, 70, 75.0, 72.0);
$idxM = Game::currentIndex($gMate);
$gMate['matches'][$idxM]['active_match_penalty'] = ['status' => 'pending_request', 'victim' => 'companheiro', 'window' => '15-35'];
MatchPenalty::resolveTeammatePenalty($gMate, $gMate['matches'][$idxM], false);
$goalsAfterMate = (int)$gMate['matches'][$idxM][$gMate['matches'][$idxM]['home'] === $gMate['club'] ? 'hg' : 'ag'];
$gMate['matches'][$idxM]['active_match_penalty'] = ['status' => 'pending_request', 'victim' => 'companheiro', 'window' => '15-35'];
$rngMateCalls = 0;
$gMateReplay = Game::command($gMate, 'choice', ['option' => 0], false, static function (int $min, int $max) use (&$rngMateCalls): int {
    $rngMateCalls++;
    return $min;
});
okF07(
    $rngMateCalls === 0
    && (int)$gMateReplay['matches'][$idxM][$gMateReplay['matches'][$idxM]['home'] === $gMateReplay['club'] ? 'hg' : 'ag'] === $goalsAfterMate
    && empty($gMateReplay['matches'][$idxM]['active_match_penalty']),
    'Idempotência: cobrança de companheiro já resolvida na janela 15-35 bloqueia reabertura de 1400 sem sorteio'
);

// Elegibilidade: substituído, expulso, suspenso e não relacionado não cobram 1401
foreach ([
    'substituido' => ['participation_state' => MatchParticipation::STATE_SUBSTITUTED_OUT, 'lineup' => 'titular', 'exit' => 35],
    'expulso' => ['participation_state' => MatchParticipation::STATE_SENT_OFF, 'lineup' => 'titular', 'exit' => 35, 'red_card_minute' => 35],
    'suspenso' => ['participation_state' => MatchParticipation::STATE_SUSPENDED, 'lineup' => 'suspenso', 'entry' => 90, 'exit' => 90],
    'nao_relacionado' => ['participation_state' => MatchParticipation::STATE_NOT_SELECTED, 'lineup' => 'não relacionado', 'entry' => 90, 'exit' => 90],
] as $ineligLabel => $patch) {
    $gInel = makeMatchCareerF07('centroavante', 75, 70, 80, 70, 75.0, 72.0);
    $idxI = Game::currentIndex($gInel);
    $gInel['matches'][$idxI] = array_replace($gInel['matches'][$idxI], $patch);
    $gInel['matches'][$idxI]['active_match_penalty'] = ['status' => 'taking_kick', 'window' => '15-35'];
    okF07(
        Game::choices($gInel) === [] && !MatchPenalty::isProtagonistOfficialTaker($gInel, $gInel['matches'][$idxI]),
        "Elegibilidade bloqueia cobrança para atleta {$ineligLabel}"
    );
}

// Separação estrita de janelas completas com mesmo minuto inicial (0-15 vs 0-90) e precedência da janela sobre o minuto
$gWinSep = makeMatchCareerF07('centroavante', 75, 65, 80, 70, 75.0, 72.0);
$idxW = Game::currentIndex($gWinSep);
$gWinSep['matches'][$idxW]['minute'] = 0;
$gWinSep['matches'][$idxW]['resolved_penalties'] = ['0-90'];
$gWinSep['matches'][$idxW]['active_match_penalty'] = ['status' => 'taking_kick', 'window' => '0-15'];
okF07(
    !MatchPenalty::isTeamOccurrenceResolved($gWinSep['matches'][$idxW]),
    "Janela completa '0-90' não bloqueia ocorrência distinta '0-15' com mesmo minuto inicial"
);
$gWinSep['matches'][$idxW]['minute'] = 15; // divergência intencional entre minuto corrente e janela '0-15'
$gWinSep['matches'][$idxW]['resolved_penalties'] = ['teammate:15'];
okF07(
    !MatchPenalty::isTeamOccurrenceResolved($gWinSep['matches'][$idxW]),
    "Precedência da janela válida ('0-15'): chave 'teammate:15' do minuto 15 não bloqueia janela '0-15'"
);

// Matriz completa de retomada: 4 estados (com/sem window x com/sem marcador) x 2 segmentos (0-15, 45-60) x 5 desfechos
$resumeStates = [
    'com_window_com_marcador' => [true, true],
    'sem_window_com_marcador' => [false, true],
    'com_window_sem_marcador' => [true, false],
    'sem_window_sem_marcador' => [false, false],
];
$resumeOutcomes = [
    'convertido' => ['taking_kick', 1, true],
    'desperdicado' => ['taking_kick', 1, false],
    'pedido_recusado' => ['pending_request', 0, false],
    'respeitar' => ['pending_request', 1, true],
    'incentivar' => ['pending_request', 2, true],
];
foreach ([['0-15', 0, 15, '15-35'], ['45-60', 45, 60, '60-70']] as [$winName, $startMin, $expectedMin, $nextWin]) {
    foreach ($resumeStates as $stateLabel => [$withWindow, $withMarker]) {
        foreach ($resumeOutcomes as $outLabel => [$statusInit, $opt, $succ]) {
            $gSeg = makeMatchCareerF07('centroavante', 75, 40, 80, 70, 75.0, 72.0);
            $gSeg['states']['confianca_treinador'] = 40;
            $gSeg['states']['lideranca'] = 40; // garante recusa em pedido_recusado (option 0)
            $idxSeg = Game::currentIndex($gSeg);
            $gSeg['matches'][$idxSeg]['minute'] = $startMin;
            $gSeg['matches'][$idxSeg]['evaluated_penalties'] = $withMarker ? [$winName] : [];
            $activePen = ['status' => $statusInit, 'victim' => 'companheiro'];
            if ($withWindow) {
                $activePen['window'] = $winName;
            }
            $gSeg['matches'][$idxSeg]['active_match_penalty'] = $activePen;

            $gSegAfter = Game::command($gSeg, 'choice', ['option' => $opt], false, static fn(int $min, int $max): int => $succ ? $min : $max);
            $mAfter = $gSegAfter['matches'][$idxSeg];
            $evals = $mAfter['evaluated_penalties'] ?? [];
            okF07(
                (int)$mAfter['minute'] === $expectedMin
                && $mAfter['status'] === 'em_andamento'
                && empty($mAfter['active_match_penalty'])
                && $evals === [$winName]
                && !in_array($nextWin, $evals, true),
                "Retomada ({$winName} | {$stateLabel} | {$outLabel}): minuto {$startMin}->{$expectedMin}, marcador único ['{$winName}']"
            );
        }
    }
}

// Verificação controlada: retomada sem marcador prévio em 0-15 processa segmento uma única vez e mantém sorteio normal no seguinte (15-35)
$gNextSeg = makeMatchCareerF07('centroavante', 75, 65, 80, 70, 75.0, 72.0);
$idxNs = Game::currentIndex($gNextSeg);
$gNextSeg['matches'][$idxNs]['minute'] = 0;
$gNextSeg['matches'][$idxNs]['evaluated_penalties'] = [];
$gNextSeg['matches'][$idxNs]['active_match_penalty'] = ['status' => 'taking_kick']; // sem window e sem marcador
$gNextSeg = Game::command($gNextSeg, 'choice', ['option' => 1], false, static fn(int $min, int $max): int => $min);
okF07(
    (int)$gNextSeg['matches'][$idxNs]['minute'] === 15
    && ($gNextSeg['matches'][$idxNs]['evaluated_penalties'] ?? []) === ['0-15'],
    'Retomada sem window/marcador em 0-15 grava marcador único 0-15 sem marcar segmento futuro'
);
$gAfterNs = $gNextSeg;
$nsGuard = 0;
while ((int)$gAfterNs['matches'][$idxNs]['minute'] === 15 && $gAfterNs['stage'] === 'partida' && $nsGuard++ < 6) {
    $chNs = Game::choices($gAfterNs);
    $gAfterNs = $chNs ? Game::command($gAfterNs, 'choice', ['option' => 0]) : Game::command($gAfterNs, 'advance');
}
okF07(
    in_array('15-35', $gAfterNs['matches'][$idxNs]['evaluated_penalties'] ?? [], true),
    'Segmento seguinte (15-35) mantém sua avaliação normal após retomada controlada de 0-15'
);

// Divergência entre janela original (15-35) e relógio aos 20': registra '20-35' em evaluated_penalties e preserva '15-35' em resolved_penalties
foreach ([
    'com_window_sem_marcador' => [20, '15-35', [], 35, '20-35', '15-35'],
    'com_window_outro_marcador' => [20, '15-35', ['0-15'], 35, '20-35', '15-35'],
    'sem_window_outro_marcador' => [15, null, ['0-15'], 35, '15-35', 'pen:15'],
] as $divCase => [$curMin, $divWin, $initEvals, $expMin, $expEvalKey, $expectedResolved]) {
    $gDiv = makeMatchCareerF07('centroavante', 75, 65, 80, 70, 75.0, 72.0);
    $idxD = Game::currentIndex($gDiv);
    $gDiv['matches'][$idxD]['minute'] = $curMin;
    $gDiv['matches'][$idxD]['evaluated_penalties'] = $initEvals;
    $activeDiv = ['status' => 'taking_kick'];
    if ($divWin !== null) {
        $activeDiv['window'] = $divWin;
    }
    $gDiv['matches'][$idxD]['active_match_penalty'] = $activeDiv;
    $gDivAfter = Game::command($gDiv, 'choice', ['option' => 1], false, static fn(int $min, int $max): int => $min);
    $mDiv = $gDivAfter['matches'][$idxD];
    okF07(
        (int)$mDiv['minute'] === $expMin
        && empty($mDiv['active_match_penalty'])
        && in_array($expEvalKey, $mDiv['evaluated_penalties'] ?? [], true)
        && in_array($expectedResolved, $mDiv['resolved_penalties'] ?? [], true),
        "Retomada ({$divCase}): relógio={$curMin}'->{$expMin}', evaluated_penalties contém '{$expEvalKey}', resolved_penalties preserva '{$expectedResolved}'"
    );
}

// Reprodução do cenário do Codex: save legado sintético, titular, SEM participation_state, pênalti concedido pelo próprio motor em 0-15 e 45-60
$legacyEngine015 = null;
$leg015Attempts = 0;
$maxLegAttempts = 120;
for ($att = 1; $att <= $maxLegAttempts; $att++) {
    $leg015Attempts = $att;
    $gLeg = Game::create('Legado F07', 'São Paulo', 'SP', 'centroavante', 'Santos-SP');
    foreach ($gLeg['skills'] as &$sk) {
        $sk['value'] = 74;
    }
    unset($sk);
    $gLeg['stage'] = 'partida';
    $idxL = Game::currentIndex($gLeg);
    $gLeg['matches'][$idxL]['status'] = 'pre_jogo';
    $gLeg['matches'][$idxL]['lineup'] = 'titular';
    $gLeg['matches'][$idxL]['entry'] = 0;
    $gLeg['matches'][$idxL]['exit'] = 90;
    $gLeg['matches'][$idxL]['minute'] = 0;
    unset($gLeg['matches'][$idxL]['participation_state']);
    TeamStrength::snapshot($gLeg['matches'][$idxL], $gLeg);
    MatchBalance::prepare($gLeg['matches'][$idxL], $gLeg);

    $gStep = Game::command($gLeg, 'advance');
    if (!empty($gStep['matches'][$idxL]['active_match_penalty']) && ($gStep['matches'][$idxL]['active_match_penalty']['window'] ?? '') === '0-15') {
        $legacyEngine015 = $gStep;
        break;
    }
}
okF07(
    $legacyEngine015 !== null,
    "Save legado sem participation_state: motor concedeu pênalti em 0-15 naturalmente (tentativas={$leg015Attempts}/{$maxLegAttempts})"
);
$idxL = Game::currentIndex($legacyEngine015);
$optToResolve = ($legacyEngine015['matches'][$idxL]['active_match_penalty']['status'] ?? '') === 'pending_request' ? 1 : 1;
$gLegResumed = Game::command($legacyEngine015, 'choice', ['option' => $optToResolve]);
okF07(
    (int)$gLegResumed['matches'][$idxL]['minute'] === 15
    && $gLegResumed['matches'][$idxL]['status'] === 'em_andamento'
    && in_array('0-15', $gLegResumed['matches'][$idxL]['evaluated_penalties'] ?? [], true)
    && count($gLegResumed['matches'][$idxL]['evaluated_penalties'] ?? []) === 1,
    'Save legado 0-15 retomado exatamente no minuto 15 sem segundo sorteio na mesma janela'
);
$guardLeg = 0;
while ($gLegResumed['stage'] === 'partida' && $guardLeg++ < 30) {
    $chLeg = Game::choices($gLegResumed);
    $gLegResumed = $chLeg ? Game::command($gLegResumed, 'choice', ['option' => 0]) : Game::command($gLegResumed, 'advance');
}
$mLegFinal = $gLegResumed['matches'][$idxL];
$expectedLegMinutes = MatchParticipation::playedMinutes($mLegFinal);
$legState = (string)($mLegFinal['participation_state'] ?? '');
$legExitReason = (string)($mLegFinal['exit_reason'] ?? '');
$legMinutesValid = ((int)$mLegFinal['stats']['minutes'] === $expectedLegMinutes)
    && (
        ($legState === MatchParticipation::STATE_FULL_TIME && $expectedLegMinutes === 90)
        || (
            in_array($legState, [MatchParticipation::STATE_SUBSTITUTED_OUT, MatchParticipation::STATE_SENT_OFF], true)
            && in_array($legExitReason, ['tactical', 'fatigue', 'injury', 'sent_off'], true)
            && $expectedLegMinutes >= 15
            && $expectedLegMinutes < 90
            && (int)$mLegFinal['exit'] === $expectedLegMinutes
        )
    );
okF07(
    $mLegFinal['status'] === 'finalizada'
    && (int)$mLegFinal['minute'] === 90
    && $legMinutesValid,
    "Save legado conclui partida normalmente aos 90 minutos após pênalti em 0-15 (minutagem={$mLegFinal['stats']['minutes']}, estado={$legState}, motivo=" . ($legExitReason !== '' ? $legExitReason : 'full_time') . ')'
);

// Temporada oficial com múltiplas competições (F07-T05: pace_report preserva resolved_penalties sem associação posicional)
$gMulti = Game::create('Multi Comp F07', 'São Paulo', 'SP', 'centroavante', 'Palmeiras-SP');
$gMulti['play_mode'] = 'expresso';
$gMulti = Game::command($gMulti, 'handicap');
$gMulti = Game::command($gMulti, 'simulate', ['plan' => 'protagonismo']);
$reportMatches = $gMulti['pace_report']['matches'] ?? [];
$calendarClubCount = count(array_filter(
    $gMulti['matches'] ?? [],
    static fn(array $m): bool => in_array($gMulti['club'], [$m['home'], $m['away']], true)
));
$allHaveResolvedKey = $reportMatches !== [] && count(array_filter($reportMatches, static fn($pm): bool => array_key_exists('resolved_penalties', $pm) && is_array($pm['resolved_penalties']))) === count($reportMatches);
okF07(
    count($reportMatches) > $calendarClubCount && $calendarClubCount === 38 && $allHaveResolvedKey,
    "Temporada oficial multicompetição (F07-T05): pace_report (" . count($reportMatches) . " jogos) > jogos do clube no calendário corrente ({$calendarClubCount}) e todos preservam resolved_penalties próprios"
);

// 4. Simulações estocásticas (random_int) com N=400 partidas por modo (Normal, Rápido e Expresso)
echo "\n4. Executando Simulações Estocásticas (N=400 partidas/modo: Normal, Rápido, Expresso)...\n";

$simNormal = ['team_pens' => 0, 'opp_pens' => 0, 'protag_kicks' => 0, 'protag_goals' => 0, 'total_goals' => 0];
for ($k = 0; $k < 400; $k++) {
    $gn = makeMatchCareerF07('centroavante', 68, 60, 80, 65, 74.0, 74.0);
    $gn['play_mode'] = 'normal';
    $idxN = Game::currentIndex($gn);
    $gn['matches'][$idxN]['status'] = 'pre_jogo';
    $gn['matches'][$idxN]['minute'] = 0;
    MatchBalance::prepare($gn['matches'][$idxN], $gn);
    $guard = 0;
    while ($gn['stage'] === 'partida' && $guard++ < 35) {
        $m = $gn['matches'][Game::currentIndex($gn)];
        if (!empty($m['active_match_penalty']) && ($m['active_match_penalty']['status'] ?? '') === 'taking_kick') {
            $simNormal['protag_kicks']++;
            $gn = Game::command($gn, 'choice', ['option' => 1]);
            if (($gn['feedback']['highlight'] ?? '') === 'goal') {
                $simNormal['protag_goals']++;
            }
            continue;
        }
        $ch = Game::choices($gn);
        $gn = $ch ? Game::command($gn, 'choice', ['option' => 0]) : Game::command($gn, 'advance', []);
    }
    $mEnd = $gn['matches'][$idxN];
    $simNormal['total_goals'] += (int) $mEnd['hg'] + (int) $mEnd['ag'];
    foreach ($mEnd['resolved_penalties'] ?? [] as $rk) {
        if (str_starts_with((string)$rk, 'opponent:')) {
            $simNormal['opp_pens']++;
        } else {
            $simNormal['team_pens']++;
        }
    }
}
$normalFreq = ($simNormal['team_pens'] + $simNormal['opp_pens']) / 400;
$normalConv = $simNormal['protag_kicks'] > 0 ? 100 * $simNormal['protag_goals'] / $simNormal['protag_kicks'] : 0;
okF07(
    $normalFreq >= 0.22 && $normalFreq <= 0.40 && $normalConv >= 70.0 && $normalConv <= 88.0,
    sprintf(
        'Normal (400 jogos): freq_penaltis=%.3f/jogo, conv_protag=%d/%d (%.1f%%), media_gols=%.2f/jogo',
        $normalFreq,
        $simNormal['protag_goals'],
        $simNormal['protag_kicks'],
        $normalConv,
        $simNormal['total_goals'] / 400
    )
);

foreach (['rapido', 'expresso'] as $mode) {
    $totMatches = 0;
    $totPens = 0;
    $pTaken = 0;
    $pScored = 0;
    $totGoals = 0;
    $targetMatches = 400;
    while ($totMatches < $targetMatches) {
        $gm = Game::create("Sim {$mode}", 'São Paulo', 'SP', 'centroavante', 'Santos-SP');
        $gm['play_mode'] = $mode;
        foreach ($gm['skills'] as &$sk) {
            $sk['value'] = 68;
        }
        unset($sk);
        $gm = Game::command($gm, 'handicap');
        $gm = Game::command($gm, 'simulate', ['plan' => 'protagonismo']);
        if ($mode === 'rapido') {
            $totMatches++;
            $last = end($gm['pace_report']['matches']);
            $totGoals += (int)$last['hg'] + (int)$last['ag'];
            $pTaken += (int)($last['stats']['penalties_taken'] ?? 0);
            $pScored += (int)($last['stats']['penalties_scored'] ?? 0);
            $totPens += count($last['resolved_penalties'] ?? []);
        } else {
            foreach ($gm['pace_report']['matches'] as $pm) {
                $totMatches++;
                $totGoals += (int)$pm['hg'] + (int)$pm['ag'];
                $pTaken += (int)($pm['stats']['penalties_taken'] ?? 0);
                $pScored += (int)($pm['stats']['penalties_scored'] ?? 0);
                $totPens += count($pm['resolved_penalties'] ?? []);
                if ($totMatches >= $targetMatches) {
                    break;
                }
            }
        }
    }
    $mFreq = $totPens / $totMatches;
    $mConv = $pTaken > 0 ? 100 * $pScored / $pTaken : 0;
    okF07(
        $mFreq >= 0.20 && $mFreq <= 0.42 && ($pTaken === 0 || ($mConv >= 65.0 && $mConv <= 92.0)),
        sprintf(
            "Modo %s (%d jogos): freq_penaltis=%.3f/jogo, conv_protag=%d/%d (%.1f%%), media_gols=%.2f/jogo",
            $mode,
            $totMatches,
            $mFreq,
            $pScored,
            $pTaken,
            $mConv,
            $totGoals / $totMatches
        )
    );
}

echo "\n====================================================================\n";
echo "SUCESSO: TODAS AS {$checks} VERIFICAÇÕES DA R10-F07-R1 FORAM APROVADAS!\n";
echo "====================================================================\n";