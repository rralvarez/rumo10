<?php
declare(strict_types=1);
ini_set('memory_limit', '512M');

/**
 * R10-F04-R2-U1 — Suíte obrigatória de testes para SquadStatus, idempotência,
 * coerência narrativa, avaliação estatística e compatibilidade com saves legados.
 */

require dirname(__DIR__) . '/app/bootstrap.php';

$passCount = 0;
$failCount = 0;

function u1Check(bool $cond, string $label): void {
    global $passCount, $failCount;
    if ($cond) {
        $passCount++;
    } else {
        $failCount++;
        fwrite(STDERR, "  [FAIL] {$label}\n");
    }
}

function makeCareer(string $club, string $pos, float $skillOvr, int $seedIdx = 1): array {
    $basePos = in_array($pos, Rules::POSITIONS, true) ? $pos : 'zagueiro';
    $g = Game::legacyCreate('Teste U1 ' . $seedIdx, 'Rio de Janeiro', 'RJ', $basePos);
    $g['position'] = $pos;
    $g['club'] = $club;
    $teams = Rules::TEAMS;
    if (!in_array($club, $teams, true)) {
        $teams[0] = $club;
    }
    $g['teams'] = $teams;
    $g['matches'] = Schedule::generate($teams);
    $g['story_seed'] = hash('sha256', "u1-seed-{$club}-{$pos}-{$seedIdx}");
    $g['states']['energia'] = 80;
    $g['states']['confianca_treinador'] = 55;
    $g['states']['ritmo_jogo'] = 55;
    $g['states']['risco_lesao'] = 10;
    foreach ($g['skills'] as $k => &$sk) {
        $sk['value'] = (int)round($skillOvr);
    }
    unset($sk);
    return $g;
}

echo "=== R10-F04-R2-U1: SUÍTE DE ESCALAÇÃO ESPORTIVA CANÔNICA ===\n\n";

// =========================================================================
// 12.1. Núcleo de escalação (hierarquias, posições, precedência e fallbacks)
// =========================================================================
echo "1. Validando núcleo de escalação (12.1)...\n";

// Perfis técnicos distintos no Flamengo-RJ (elenco real)
$gTop = makeCareer('Flamengo-RJ', 'meia', 92, 1);
$sTop = SquadStatus::evaluate($gTop);
u1Check($sTop['hierarchy'] === 'Titular provável', '12.1: Atleta 92 OVR no Flamengo-RJ classificado como Titular provável');
u1Check($sTop['starter_probability'] > 0.70 && $sTop['related_probability'] > 0.85, '12.1: Titular provável com altas probabilidades');

$gMid = makeCareer('Flamengo-RJ', 'meia', 76, 2);
$sMid = SquadStatus::evaluate($gMid);
u1Check(in_array($sMid['hierarchy'], ['Disputa por titularidade', 'Reserva utilizado', 'Titular provável'], true), '12.1: Atleta intermediário classificado dentro das categorias públicas');

$gRes = makeCareer('Flamengo-RJ', 'meia', 64, 3);
$sRes = SquadStatus::evaluate($gRes);
u1Check(in_array($sRes['hierarchy'], ['Reserva utilizado', 'Reserva eventual'], true), '12.1: Atleta 64 OVR no Flamengo-RJ classificado como reserva');
u1Check($sRes['starter_probability'] < $sTop['starter_probability'], '12.1: Probabilidade de titularidade monotônica (64 < 92)');

$gLow = makeCareer('Flamengo-RJ', 'meia', 45, 4);
$sLow = SquadStatus::evaluate($gLow);
u1Check($sLow['hierarchy'] === 'Reserva eventual', '12.1: Atleta 45 OVR no Flamengo-RJ classificado como Reserva eventual');
u1Check($sLow['starter_probability'] < $sRes['starter_probability'], '12.1: Probabilidade de titularidade monotônica (45 < 64)');

// Precedência: Suspenso mesmo com OVR 99
$gSusp = makeCareer('Flamengo', 'meia', 99, 5);
$gSusp['disciplinary']['legacy'] = ['pending_suspension' => 1, 'suspension_reason' => 'Vermelho direto'];
$sSusp = SquadStatus::evaluate($gSusp);
u1Check($sSusp['decision'] === SquadStatus::DECISION_SUSPENDED && $sSusp['lineup'] === 'suspenso', '12.1: Suspenso tem precedência absoluta sobre OVR 99');
u1Check($sSusp['available'] === false && $sSusp['related'] === false && $sSusp['starter_probability'] === 0.0, '12.1: Suspenso zera disponibilidade e probabilidades');

// Precedência: Indisponível físico (energia < 15 e risco_lesao > 85) mesmo com OVR 99
$gTired = makeCareer('Flamengo', 'meia', 99, 6);
$gTired['states']['energia'] = 14;
$sTired = SquadStatus::evaluate($gTired);
u1Check($sTired['decision'] === SquadStatus::DECISION_NOT_SELECTED && $sTired['lineup'] === 'não relacionado', '12.1: Energia < 15 resulta em não relacionado');

$gInj = makeCareer('Flamengo', 'meia', 99, 7);
$gInj['states']['risco_lesao'] = 86;
$sInj = SquadStatus::evaluate($gInj);
u1Check($sInj['decision'] === SquadStatus::DECISION_NOT_SELECTED && in_array('high_injury_risk', $sInj['reasons'], true), '12.1: Risco de lesão > 85 resulta em não relacionado');

// Clube sintético / fictício
$gFic = makeCareer('Clube Fictício G1', 'centroavante', 60, 8);
$sFic = SquadStatus::evaluate($gFic);
u1Check($sFic['signals']['reference_source'] === 'fictional_roster', '12.1: Clube sem catálogo real usa elenco fictício determinístico');

// Dados legados incompletos (sem clube e sem skills)
$gIncomplete = ['name' => 'Legado Incompleto', 'position' => 'meia', 'season' => 1, 'round' => 1];
$sIncomplete = SquadStatus::evaluate($gIncomplete, ['round' => 1, 'home' => 'A', 'away' => 'B']);
u1Check($sIncomplete['signals']['reference_source'] === 'fallback_no_club', '12.1: Dados incompletos ativam fallback explícito e conservador');
u1Check(in_array($sIncomplete['decision'], [SquadStatus::DECISION_STARTER, SquadStatus::DECISION_BENCH, SquadStatus::DECISION_NOT_SELECTED], true), '12.1: Fallback produz decisão válida sem erro');

// Todas as 7 posições suportadas
foreach (['goleiro', 'zagueiro', 'lateral', 'volante', 'meia', 'ponta', 'centroavante'] as $pos) {
    $gp = makeCareer('Flamengo', $pos, 72, 10);
    $sp = SquadStatus::evaluate($gp);
    u1Check($sp['contract_version'] === SquadStatus::CONTRACT_VERSION && $sp['hierarchy'] !== '', "12.1: Posição '{$pos}' avaliada sem erro");
}

// Preservação do contrato OpportunityForecast::estimate
$fc = OpportunityForecast::estimate($gRes, 'Flamengo');
u1Check(isset($fc['role'], $fc['related_probability'], $fc['starter_probability'], $fc['sub_probability']), '12.1: Contrato público de OpportunityForecast preservado');

// =========================================================================
// 12.2. Idempotência, Persistência e Saves Legados
// =========================================================================
echo "2. Validando idempotência, persistência e saves legados (12.2)...\n";

$gIdem = makeCareer('Flamengo', 'meia', 64, 20);
$gIdem['stage'] = 'treino';
// Avança treino -> pre_jogo via Game::command
$gIdem = Game::command($gIdem, 'choice', ['option' => 0], true);
u1Check($gIdem['stage'] === 'pre_jogo', '12.2: Transição treino -> pre_jogo concluída');
$idx = Game::currentIndex($gIdem);
$stored1 = $gIdem['matches'][$idx]['squad_status'] ?? null;
u1Check(is_array($stored1) && !empty($stored1['decision']), '12.2: Decisão materializada automaticamente ao entrar em pre_jogo');

// Múltiplas leituras + mutação de estado após materialização não altera decisão já persistida
$gIdem['states']['energia'] = 20;
$gIdem['states']['confianca_treinador'] = 10;
$read2 = SquadStatus::read($gIdem);
u1Check($read2['decision'] === $stored1['decision'] && $read2['match_key'] === $stored1['match_key'], '12.2: Decisão materializada permanece imutável em leituras subsequentes');

// Recarregamento JSON (simula persistência/reidratação)
$reloaded = json_decode(json_encode($gIdem, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
Scenes::prepare($reloaded);
u1Check(($reloaded['matches'][$idx]['squad_status']['decision'] ?? '') === $stored1['decision'], '12.2: Recarregamento JSON e novo Scenes::prepare preservam decisão');

// Persistência real PDO em banco descartável (SQLite em arquivo temporário)
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $tmpDb = tempnam(sys_get_temp_dir(), 'r10_u1_');
    $pdo = new PDO('sqlite:' . $tmpDb);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE careers (id INTEGER PRIMARY KEY, payload TEXT NOT NULL)');
    $stmt = $pdo->prepare('INSERT INTO careers (id, payload) VALUES (1, :p)');
    $stmt->execute([':p' => json_encode($gIdem, JSON_THROW_ON_ERROR)]);
    $pdo2 = new PDO('sqlite:' . $tmpDb);
    $loadedPayload = json_decode((string)$pdo2->query('SELECT payload FROM careers WHERE id = 1')->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
    u1Check(($loadedPayload['matches'][$idx]['squad_status']['decision'] ?? '') === $stored1['decision'], '12.2: Persistência e recarga via segunda conexão PDO preservam squad_status');
    unset($pdo, $pdo2);
    @unlink($tmpDb);
}

// Identidade distinta para competições diferentes na mesma rodada e temporadas distintas
$kCompA = SquadStatus::matchKey(['season' => 1, 'competition_id' => 'br-a', 'round' => 4], ['round' => 4, 'home' => 'Flamengo', 'away' => 'Palmeiras']);
$kCompB = SquadStatus::matchKey(['season' => 1, 'competition_id' => 'copa-br', 'round' => 4], ['round' => 4, 'home' => 'Flamengo', 'away' => 'Palmeiras']);
$kSeason2 = SquadStatus::matchKey(['season' => 2, 'competition_id' => 'br-a', 'round' => 4], ['round' => 4, 'home' => 'Flamengo', 'away' => 'Palmeiras']);
u1Check($kCompA !== $kCompB && $kCompA !== $kSeason2, '12.2: Identidade distingue competições diferentes na mesma rodada e temporadas distintas');

// Save legado em pre_jogo com cena de banco já ativa
$gLegacyPre = makeCareer('Flamengo', 'meia', 92, 21);
$gLegacyPre['stage'] = 'pre_jogo';
$gLegacyPre['active_situation'] = ['id' => 2350, 'key' => Scenes::key($gLegacyPre), 'snapshot' => Scenes::catalog()[2350]];
$recLegacy = SquadStatus::read($gLegacyPre);
u1Check($recLegacy['decision'] === SquadStatus::DECISION_BENCH && in_array('legacy_active_scene_reconciled', $recLegacy['reasons'], true), '12.2: Save legado com cena de banco ativa reconciliado sem substituir escolha');

// Save legado com partida já em andamento preservada
$gLegacyMatch = makeCareer('Flamengo', 'meia', 45, 22);
$mIdx = Game::currentIndex($gLegacyMatch);
$gLegacyMatch['matches'][$mIdx]['status'] = 'em_andamento';
$gLegacyMatch['matches'][$mIdx]['lineup'] = 'titular';
$gLegacyMatch['matches'][$mIdx]['participation_state'] = MatchParticipation::STATE_ON_FIELD;
$recInProg = SquadStatus::read($gLegacyMatch);
u1Check($recInProg['decision'] === SquadStatus::DECISION_STARTER && in_array('legacy_participation_preserved', $recInProg['reasons'], true), '12.2: Partida em andamento legada preservada sem recálculo');

// =========================================================================
// 12.3. Narrativa (P01 gating, suspenso, indisponível, raridade/cooldown)
// =========================================================================
echo "3. Validando coerência narrativa P01 (12.3)...\n";

$catalog = Scenes::catalog();

// Titular nunca recebe cena exclusiva de reserva
$gStarter = makeCareer('Flamengo', 'meia', 92, 30);
$gStarter['stage'] = 'pre_jogo';
$idxSt = Game::currentIndex($gStarter);
$gStarter['matches'][$idxSt]['squad_status'] = SquadStatus::evaluate($gStarter, null, ['roll_related' => 0.01, 'roll_starter' => 0.01]);
$poolStarter = Scenes::eligible($gStarter);
$badStarterScenes = array_filter($poolStarter, static fn($id) => !empty($catalog[$id]['gating']['bench']) || !empty($catalog[$id]['bench']) || $id === 6);
u1Check($badStarterScenes === [], '12.3: Titular nunca recebe cena exclusiva de reserva');

// Reserva nunca recebe cena exclusiva de titular
$gBench = makeCareer('Flamengo', 'meia', 60, 31);
$gBench['stage'] = 'pre_jogo';
$idxBn = Game::currentIndex($gBench);
$gBench['matches'][$idxBn]['squad_status'] = SquadStatus::evaluate($gBench, null, ['roll_related' => 0.01, 'roll_starter' => 0.99]);
$poolBench = Scenes::eligible($gBench);
$badBenchScenes = array_filter($poolBench, static fn($id) => !empty($catalog[$id]['gating']['starter']));
u1Check($badBenchScenes === [], '12.3: Reserva nunca recebe cena exclusiva de titular');

// Suspenso e indisponível não recebem cenas de titular, reserva ou entrada em campo (related)
foreach (['suspended' => $gSusp, 'not_selected' => $gTired] as $caseName => $gBlocked) {
    $gBlocked['stage'] = 'pre_jogo';
    Scenes::prepare($gBlocked);
    $poolBlocked = Scenes::eligible($gBlocked);
    $badBlocked = array_filter($poolBlocked, static fn($id) => !empty($catalog[$id]['gating']['starter']) || !empty($catalog[$id]['gating']['bench']) || !empty($catalog[$id]['gating']['related']));
    u1Check($badBlocked === [], "12.3: '{$caseName}' bloqueado de cenas de titular, reserva ou entrada");
    $curScene = Scenes::current($gBlocked);
    u1Check($curScene !== null && empty($curScene['bench']), "12.3: '{$caseName}' recebe cena neutra válida ou fallback");
}

// =========================================================================
// 12.4. Avaliação estatística (amostras amplas reproduzíveis)
// =========================================================================
echo "4. Executando avaliação estatística reproduzível (N=200 por perfil)...\n";

$profiles = [
    'Titular provável (92)' => 92,
    'Disputa (77)' => 77,
    'Reserva utilizado (64)' => 64,
    'Reserva eventual (46)' => 46,
];

$statsSummary = [];
foreach ($profiles as $label => $ovr) {
    $n = 200;
    $relatedCount = 0;
    $starterCount = 0;
    $benchCount = 0;
    $unusedBenchCount = 0;
    $minutesSum = 0;
    $predRelatedSum = 0.0;
    $predStarterSum = 0.0;

    for ($k = 1; $k <= $n; $k++) {
        $gStat = makeCareer('Flamengo-RJ', 'meia', $ovr, $k);
        $gStat['stage'] = 'pre_jogo';
        $mIdxStat = Game::currentIndex($gStat);
        $st = SquadStatus::materialize($gStat);
        $predRelatedSum += $st['related_probability'];
        $predStarterSum += $st['starter_probability'];

        $mStat = &$gStat['matches'][$mIdxStat];
        MatchParticipation::prepare($mStat, $gStat, []);
        if ($st['related']) {
            $relatedCount++;
            if ($st['decision'] === SquadStatus::DECISION_STARTER) {
                $starterCount++;
                $mStat['status'] = 'finalizada';
                $mStat['minute'] = 90;
                $mStat['participation_state'] = MatchParticipation::STATE_FULL_TIME;
                $minutesSum += MatchParticipation::playedMinutes($mStat);
            } else {
                $benchCount++;
                if ((int)$mStat['entry'] < 90) {
                    $mStat['status'] = 'finalizada';
                    $mStat['minute'] = 90;
                    $mStat['entered_on_field'] = true;
                    $mStat['participation_state'] = MatchParticipation::STATE_FULL_TIME;
                    $minutesSum += MatchParticipation::playedMinutes($mStat);
                } else {
                    $unusedBenchCount++;
                }
            }
        }
        unset($mStat);
    }

    $obsRel = $relatedCount / $n;
    $obsStartCond = $relatedCount > 0 ? ($starterCount / $relatedCount) : 0.0;
    $obsBench = $benchCount / $n;
    $obsUnused = $unusedBenchCount / $n;
    $avgMins = $minutesSum / $n;
    $predRel = $predRelatedSum / $n;
    $predStart = $predStarterSum / $n;

    $statsSummary[$label] = [
        'pred_rel' => round($predRel * 100, 1),
        'obs_rel' => round($obsRel * 100, 1),
        'pred_start' => round($predStart * 100, 1),
        'obs_start' => round($obsStartCond * 100, 1),
        'obs_bench' => round($obsBench * 100, 1),
        'obs_unused' => round($obsUnused * 100, 1),
        'avg_min' => round($avgMins, 1),
    ];

    echo sprintf(
        "  [%s] predRel=%.1f%% obsRel=%.1f%% | predStart=%.1f%% obsStart=%.1f%% | bench=%.1f%% unused=%.1f%% | avgMin=%.1f'\n",
        $label,
        $statsSummary[$label]['pred_rel'],
        $statsSummary[$label]['obs_rel'],
        $statsSummary[$label]['pred_start'],
        $statsSummary[$label]['obs_start'],
        $statsSummary[$label]['obs_bench'],
        $statsSummary[$label]['obs_unused'],
        $statsSummary[$label]['avg_min']
    );

    u1Check(abs($obsRel - $predRel) <= 0.12, "12.4 ({$label}): frequência observada de relacionamento aderente à prevista");
    u1Check(abs($obsStartCond - $predStart) <= 0.12, "12.4 ({$label}): frequência observada de titularidade condicional aderente à prevista");
}

u1Check(
    $statsSummary['Titular provável (92)']['obs_start'] > $statsSummary['Disputa (77)']['obs_start']
    && $statsSummary['Disputa (77)']['obs_start'] > $statsSummary['Reserva utilizado (64)']['obs_start']
    && $statsSummary['Reserva utilizado (64)']['obs_start'] > $statsSummary['Reserva eventual (46)']['obs_start'],
    '12.4: Diferenciação esportiva monotônica entre os 4 perfis'
);

// =========================================================================
// 12.5. Comparação dos três modos (Normal, Rápido, Expresso)
// =========================================================================
echo "5. Validando os três modos de jogo (Normal, Rápido, Expresso)...\n";

u1Check(PlayMode::canChange(makeCareer('Flamengo-RJ', 'meia', 64, 98)) === false, '12.5: PlayMode::canChange permanece false');
$threwModeChange = false;
try {
    PlayMode::change(makeCareer('Flamengo-RJ', 'meia', 64, 98), 'rapido');
} catch (InvalidArgumentException) {
    $threwModeChange = true;
}
u1Check($threwModeChange, '12.5: PlayMode::change rejeita mudança de modo');

foreach (['normal', 'rapido', 'expresso'] as $mode) {
    $gm = makeCareer('Flamengo-RJ', 'meia', 64, 99);
    $gm['stage'] = 'treino';
    $gm['play_mode'] = $mode;
    if ($mode === 'normal') {
        for ($r = 1; $r <= 3; $r++) {
            $gm = Game::command($gm, 'choice', ['option' => 0], true); // treino -> pre_jogo
            $curIdx = Game::currentIndex($gm);
            $stMode = $gm['matches'][$curIdx]['squad_status'] ?? null;
            $gm = Game::command($gm, 'choice', ['option' => 0], true); // pre_jogo -> partida
            while ($gm['stage'] === 'partida') {
                $act = MatchParticipation::canActOnField($gm['matches'][$curIdx]) ? 'choice' : 'advance';
                $gm = Game::command($gm, $act, $act === 'choice' ? ['option' => 0] : [], true);
            }
            $mDone = $gm['matches'][$curIdx];
            u1Check($stMode !== null && $stMode['lineup'] === ($mDone['lineup'] ?? ''), "12.5 (normal r{$r}): squad_status coerente com lineup");
            u1Check(($mDone['status'] ?? '') === 'finalizada', "12.5 (normal r{$r}): partida finalizada");
            if (in_array($stMode['decision'], [SquadStatus::DECISION_SUSPENDED, SquadStatus::DECISION_NOT_SELECTED], true)) {
                u1Check((int)$mDone['stats']['minutes'] === 0, "12.5 (normal r{$r}): suspenso/não relacionado com 0 minutos");
            }
            $gm = Game::command($gm, 'choice', ['option' => 0], true); // fim_semana -> treino r+1
        }
    } else {
        $gm = Game::command($gm, 'simulate', ['plan' => 'equilibrio'], true);
        $playedMatches = $gm['pace_report']['matches'] ?? [];
        u1Check(count($playedMatches) >= 1, "12.5 ({$mode}): simulação concluída");
        $checked = 0;
        foreach ($gm['matches'] as $mSim) {
            if (($mSim['status'] ?? '') !== 'finalizada') {
                continue;
            }
            if (!isset($mSim['squad_status'])) {
                continue;
            }
            $checked++;
            $dec = $mSim['squad_status']['decision'];
            u1Check(($mSim['lineup'] ?? '') === $mSim['squad_status']['lineup'], "12.5 ({$mode}): lineup === squad_status.lineup");
            if (in_array($dec, [SquadStatus::DECISION_SUSPENDED, SquadStatus::DECISION_NOT_SELECTED], true)) {
                u1Check((int)($mSim['stats']['minutes'] ?? -1) === 0, "12.5 ({$mode}): suspenso/não relacionado com 0 min");
            }
        }
        u1Check($checked >= 1, "12.5 ({$mode}): todas as partidas finalizadas validam squad_status x lineup");
    }
}

// =========================================================================
// 6. U1-R1: Precedência, Revalidação, Reconciliação, Narrativa P01/Legado e Cronologia
// =========================================================================
echo "6. Validando correções U1-R1 (U1-P01 a U1-P04 e Seção 8)...\n";

// U1-P01: Limites exatos de energia (14 vs 15) e risco_lesao (85 vs 86)
$gLim = makeCareer('Flamengo-RJ', 'meia', 92, 200);
$gLim['states']['energia'] = 15;
$gLim['states']['risco_lesao'] = 85;
u1Check(SquadStatus::evaluate($gLim)['available'] === true, 'U1-P01: energia=15 e risco_lesao=85 permanecem disponíveis');
$gLim['states']['energia'] = 14;
u1Check(SquadStatus::evaluate($gLim)['decision'] === SquadStatus::DECISION_NOT_SELECTED, 'U1-P01: energia=14 bloqueia disponibilidade');
$gLim['states']['energia'] = 80;
$gLim['states']['risco_lesao'] = 86;
u1Check(SquadStatus::evaluate($gLim)['decision'] === SquadStatus::DECISION_NOT_SELECTED, 'U1-P01: risco_lesao=86 bloqueia disponibilidade');

// U1-P01: Queda de energia / risco após materialização em pre_jogo revalida sem novo sorteio
$gPostScene = makeCareer('Flamengo-RJ', 'meia', 92, 201);
$gPostScene['stage'] = 'pre_jogo';
$pIdx = Game::currentIndex($gPostScene);
$gPostScene['matches'][$pIdx]['squad_status'] = SquadStatus::evaluate($gPostScene, null, ['roll_related' => 0.01, 'roll_starter' => 0.01]);
u1Check($gPostScene['matches'][$pIdx]['squad_status']['decision'] === SquadStatus::DECISION_STARTER, 'U1-P01: decisão inicial materializada como starter');
$gPostScene['states']['energia'] = 10; // Simula efeito negativo da escolha pré-jogo
MatchParticipation::prepare($gPostScene['matches'][$pIdx], $gPostScene, []);
u1Check($gPostScene['matches'][$pIdx]['lineup'] === 'não relacionado', 'U1-P01: revalidação converte lineup para não relacionado');
u1Check($gPostScene['matches'][$pIdx]['participation_state'] === MatchParticipation::STATE_NOT_SELECTED, 'U1-P01: revalidação aplica STATE_NOT_SELECTED');
u1Check(($gPostScene['matches'][$pIdx]['squad_status']['original_decision'] ?? '') === SquadStatus::DECISION_STARTER, 'U1-P01: original_decision rastreado');
u1Check(($gPostScene['matches'][$pIdx]['squad_status']['override_reason'] ?? '') === 'post_scene_impediment_revalidated', 'U1-P01: override_reason registrado');

// U1-P01: Suspensão superveniente após materialização em pre_jogo
$gPostSusp = makeCareer('Flamengo-RJ', 'meia', 92, 202);
$gPostSusp['stage'] = 'pre_jogo';
$psIdx = Game::currentIndex($gPostSusp);
$gPostSusp['matches'][$psIdx]['squad_status'] = SquadStatus::evaluate($gPostSusp, null, ['roll_related' => 0.01, 'roll_starter' => 0.01]);
$gPostSusp['disciplinary']['legacy'] = ['pending_suspension' => 1, 'suspension_reason' => 'Tribunal'];
MatchParticipation::prepare($gPostSusp['matches'][$psIdx], $gPostSusp, []);
u1Check($gPostSusp['matches'][$psIdx]['lineup'] === 'suspenso' && $gPostSusp['matches'][$psIdx]['participation_state'] === MatchParticipation::STATE_SUSPENDED, 'U1-P01: suspensão superveniente prevalece sobre decisão prévia');

// U1-P01: Nunca promover automaticamente atleta já marcado como indisponível por simples recarga
$gNoPromo = makeCareer('Flamengo-RJ', 'meia', 92, 203);
$gNoPromo['stage'] = 'pre_jogo';
$npIdx = Game::currentIndex($gNoPromo);
$gNoPromo['states']['energia'] = 10;
SquadStatus::materialize($gNoPromo);
$gNoPromo['states']['energia'] = 85; // Recupera energia antes de MatchParticipation::prepare
MatchParticipation::prepare($gNoPromo['matches'][$npIdx], $gNoPromo, []);
u1Check($gNoPromo['matches'][$npIdx]['lineup'] === 'não relacionado', 'U1-P01: atleta indisponível não é promovido por recarga posterior');

// U1-P02: Distinção available vs related (disponível mas não relacionado por decisão esportiva)
$gSportCut = makeCareer('Flamengo-RJ', 'meia', 46, 204);
$sSportCut = SquadStatus::evaluate($gSportCut, null, ['roll_related' => 0.99, 'roll_starter' => 0.99]);
u1Check($sSportCut['decision'] === SquadStatus::DECISION_NOT_SELECTED && $sSportCut['available'] === true && $sSportCut['related'] === false, 'U1-P02: atleta disponível pode não ser relacionado por decisão esportiva');

// U1-P02: reconcileActivePreMatchScene não derruba cena legada por não-seleção esportiva, mas derruba por impedimento absoluto
$gLegScene = makeCareer('Flamengo-RJ', 'meia', 46, 205);
$gLegScene['stage'] = 'pre_jogo';
$gLegScene['active_situation'] = ['id' => 2350, 'key' => Scenes::key($gLegScene), 'snapshot' => Scenes::catalog()[2350]];
$recLeg = SquadStatus::read($gLegScene);
u1Check($recLeg['decision'] === SquadStatus::DECISION_BENCH, 'U1-P02: cena pré-jogo legada de banco preservada mesmo com baixo OVR');
$gLegScene['states']['energia'] = 10;
$recLegBlocked = SquadStatus::read($gLegScene);
u1Check($recLegBlocked['decision'] === SquadStatus::DECISION_NOT_SELECTED && ($recLegBlocked['override_reason'] ?? '') === 'legacy_scene_overridden_by_impediment', 'U1-P02: impedimento absoluto sobrepõe cena legada com rastreabilidade');

// U1-P02: reconcileExistingMatch não presume titularidade em save ambíguo sem evidência
$gAmb = makeCareer('Flamengo-RJ', 'meia', 92, 206);
$ambIdx = Game::currentIndex($gAmb);
$gAmb['matches'][$ambIdx]['status'] = 'finalizada';
$gAmb['matches'][$ambIdx]['lineup'] = '';
$gAmb['matches'][$ambIdx]['participation_state'] = '';
$recAmb = SquadStatus::read($gAmb);
u1Check($recAmb['starter'] === false && in_array('legacy_ambiguous_participation_preserved', $recAmb['reasons'], true), 'U1-P02: save antigo sem evidência não presume titularidade');

// U1-P02: Rejeição de contrato inválido/desconhecido
$badSnap = ['contract_version' => 999, 'match_key' => 'x', 'decision' => 'starter'];
u1Check(SquadStatus::isValidSnapshot($badSnap, 'x') === false, 'U1-P02: versão de contrato desconhecida rejeitada');
$badSnap2 = ['contract_version' => 1, 'match_key' => 'x', 'decision' => 'inexistente', 'available' => true, 'related' => true, 'starter' => true, 'bench' => false, 'reasons' => [], 'signals' => []];
u1Check(SquadStatus::isValidSnapshot($badSnap2, 'x') === false, 'U1-P02: decisão inválida rejeitada');

// U1-P03: Cenas específicas 1057, 1068, 1069, 2301, 2324 bloqueadas para suspenso/não relacionado e fallback Game::situation seguro
$gUnrel = makeCareer('Flamengo-RJ', 'meia', 92, 207);
$gUnrel['stage'] = 'pre_jogo';
$gUnrel['states']['energia'] = 10;
$poolUnrel = Scenes::eligible($gUnrel);
foreach ([1057, 1068, 1069, 2301, 2324] as $blockedId) {
    u1Check(!in_array($blockedId, $poolUnrel, true), "U1-P03: cena {$blockedId} bloqueada para não relacionado");
}
$gUnrel['active_situation'] = null;
$fbSit = Game::situation($gUnrel);
u1Check(is_array($fbSit) && count($fbSit['options'] ?? []) === 4, 'U1-P03: fallback Game::situation em pre_jogo preserva 4 opções neutras');

// U1-P04: matchKey ida/volta e Scenes::key por competição
$kIda = SquadStatus::matchKey(['season' => 1, 'competition_id' => 'copa-br', 'competition_edition' => '2026'], ['round' => 2, 'phase' => 'semi', 'tie_id' => 'sf1', 'leg' => 1, 'home' => 'Flamengo-RJ', 'away' => 'Palmeiras-SP']);
$kVolta = SquadStatus::matchKey(['season' => 1, 'competition_id' => 'copa-br', 'competition_edition' => '2026'], ['round' => 2, 'phase' => 'semi', 'tie_id' => 'sf1', 'leg' => 2, 'home' => 'Palmeiras-SP', 'away' => 'Flamengo-RJ']);
u1Check($kIda !== $kVolta, 'U1-P04: matchKey distingue ida e volta em eliminatória');

$gSk1 = makeCareer('Flamengo-RJ', 'meia', 70, 208);
$gSk1['stage'] = 'pre_jogo';
$gSk1['competition_id'] = 'br-a';
$gSk2 = $gSk1;
$gSk2['competition_id'] = 'copa-br';
u1Check(Scenes::key($gSk1) !== Scenes::key($gSk2), 'U1-P04: Scenes::key distingue competições diferentes na mesma rodada');

// Seção 8 / R1-P03: Ordem cronológica entre competições sequenciais (season_competitions)
$gChrono = makeCareer('Flamengo-RJ', 'meia', 76, 209);
$gChrono['official'] = true;
$gChrono['season_competitions'] = ['comp-a', 'comp-b'];
$gChrono['competition_id'] = 'comp-b';
$gChrono['competitions'] = [
    'comp-a' => ['matches' => [
        ['round' => 1, 'home' => 'Flamengo-RJ', 'away' => 'A', 'status' => 'finalizada', 'stats' => ['minutes' => 90, 'rating' => 5.0]],
        ['round' => 2, 'home' => 'Flamengo-RJ', 'away' => 'B', 'status' => 'finalizada', 'stats' => ['minutes' => 90, 'rating' => 5.0]],
        ['round' => 3, 'home' => 'Flamengo-RJ', 'away' => 'C', 'status' => 'finalizada', 'stats' => ['minutes' => 90, 'rating' => 5.0]],
    ]],
];
$gChrono['matches'] = [
    ['round' => 1, 'home' => 'Flamengo-RJ', 'away' => 'D', 'status' => 'finalizada', 'stats' => ['minutes' => 90, 'rating' => 8.0]],
    ['round' => 2, 'home' => 'Flamengo-RJ', 'away' => 'E', 'status' => 'finalizada', 'stats' => ['minutes' => 90, 'rating' => 8.0]],
    ['round' => 3, 'home' => 'Flamengo-RJ', 'away' => 'F', 'status' => 'finalizada', 'stats' => ['minutes' => 90, 'rating' => 8.0]],
];
$sChrono = SquadStatus::evaluate($gChrono);
u1Check(($sChrono['signals']['recent_rating'] ?? 0) === 8.0, 'R1-P03: recentAverageRating respeita sequência cronológica entre competições (comp-b R1..R3 = 8.0)');

// R1-P03: matchKey real de mata-mata (Competition::knockout usa tie e group)
$kKo1 = SquadStatus::matchKey(['season' => 1, 'competition_id' => 'am-a1'], ['round' => 8, 'phase' => 'semi', 'group' => '1', 'tie' => 0, 'home' => 'A', 'away' => 'B']);
$kKo2 = SquadStatus::matchKey(['season' => 1, 'competition_id' => 'am-a1'], ['round' => 8, 'phase' => 'semi', 'group' => '2', 'tie' => 1, 'home' => 'A', 'away' => 'B']);
u1Check($kKo1 !== $kKo2, 'R1-P03: matchKey diferencia confrontos por tie e group de Competition::knockout');

// R1-P01: Preservação de cena legada sem sufixo :competition_id quando competition_id já está definido
$gLegKey = makeCareer('Flamengo-RJ', 'meia', 76, 210);
$gLegKey['stage'] = 'pre_jogo';
$gLegKey['competition_id'] = 'br-a';
$gLegKey['active_situation'] = ['id' => 2350, 'key' => '1:1:pre_jogo:0', 'snapshot' => Scenes::catalog()[2350]];
$curLegKey = Scenes::current($gLegKey);
u1Check(is_array($curLegKey) && (int)$curLegKey['id'] === 2350, 'R1-P01: Scenes::current preserva active_situation legada sem sufixo de competição');
Scenes::prepare($gLegKey);
u1Check((int)($gLegKey['active_situation']['id'] ?? 0) === 2350, 'R1-P01: Scenes::prepare não sobrescreve active_situation legada');

// R1-P02: Reconciliação de reserva utilizado (ON_FIELD/FULL_TIME/SUBSTITUTED_OUT/SENT_OFF com lineup=reserva)
foreach ([MatchParticipation::STATE_ON_FIELD, MatchParticipation::STATE_FULL_TIME, MatchParticipation::STATE_SUBSTITUTED_OUT, MatchParticipation::STATE_SENT_OFF] as $subState) {
    $gSubUsed = makeCareer('Flamengo-RJ', 'meia', 76, 211);
    $sIdx = Game::currentIndex($gSubUsed);
    $gSubUsed['matches'][$sIdx]['status'] = 'finalizada';
    $gSubUsed['matches'][$sIdx]['lineup'] = 'reserva';
    $gSubUsed['matches'][$sIdx]['participation_state'] = $subState;
    $gSubUsed['matches'][$sIdx]['entry'] = 60;
    $gSubUsed['matches'][$sIdx]['entered_on_field'] = true;
    $recSub = SquadStatus::read($gSubUsed);
    u1Check($recSub['decision'] === SquadStatus::DECISION_BENCH && $recSub['lineup'] === 'reserva' && $recSub['available'] === true && $recSub['related'] === true, "R1-P02: reserva utilizado ({$subState}) reconciliado como DECISION_BENCH sem ambiguidade");
}

// R1-P02: Validação semântica de snapshot (inconsistência decisão x flags/lineup/probabilidades)
$validSnap = SquadStatus::evaluate(makeCareer('Flamengo-RJ', 'meia', 92, 212), null, ['roll_related' => 0.01, 'roll_starter' => 0.01]);
$mkValid = $validSnap['match_key'];
u1Check(SquadStatus::isValidSnapshot($validSnap, $mkValid) === true, 'R1-P02: snapshot íntegro aceito');
$corrupt1 = $validSnap; $corrupt1['starter'] = false;
u1Check(SquadStatus::isValidSnapshot($corrupt1, $mkValid) === false, 'R1-P02: snapshot com decision=starter e starter=false rejeitado');
$corrupt2 = $validSnap; $corrupt2['lineup'] = 'reserva';
u1Check(SquadStatus::isValidSnapshot($corrupt2, $mkValid) === false, 'R1-P02: snapshot com decision=starter e lineup=reserva rejeitado');
$corrupt3 = $validSnap; $corrupt3['starter_probability'] = 1.5;
u1Check(SquadStatus::isValidSnapshot($corrupt3, $mkValid) === false, 'R1-P02: snapshot com probabilidade fora de [0,1] rejeitado');

// =========================================================================
// 7. R3: Correções dos Achados Codex (R3-P01 a R3-P06)
// =========================================================================
echo "7. Validando correções da auditoria Codex (R3-P01 a R3-P06)...\n";

// R3-P01 (A01): Corte esportivo (not_selected com available=true) seguido de impedimento físico/suspensão
$gA01 = makeCareer('Flamengo-RJ', 'meia', 46, 301);
$gA01['stage'] = 'pre_jogo';
$a01Idx = Game::currentIndex($gA01);
$gA01['matches'][$a01Idx]['squad_status'] = SquadStatus::evaluate($gA01, null, ['roll_related' => 0.99, 'roll_starter' => 0.99]);
u1Check($gA01['matches'][$a01Idx]['squad_status']['decision'] === SquadStatus::DECISION_NOT_SELECTED && $gA01['matches'][$a01Idx]['squad_status']['available'] === true, 'R3-P01: corte esportivo inicial com available=true');
$gA01['states']['energia'] = 14;
MatchParticipation::prepare($gA01['matches'][$a01Idx], $gA01, []);
$stA01 = $gA01['matches'][$a01Idx]['squad_status'];
u1Check($stA01['available'] === false && $stA01['related'] === false && $stA01['related_probability'] === 0.0 && in_array('low_energy', $stA01['reasons'], true), 'R3-P01: impedimento físico atualiza available/motivos/probabilidades mesmo quando decision já era not_selected');
$gA01['disciplinary']['legacy'] = ['pending_suspension' => 1, 'suspension_reason' => 'Vermelho'];
MatchParticipation::prepare($gA01['matches'][$a01Idx], $gA01, []);
u1Check($gA01['matches'][$a01Idx]['squad_status']['decision'] === SquadStatus::DECISION_SUSPENDED && $gA01['matches'][$a01Idx]['squad_status']['available'] === false, 'R3-P01: suspensão superveniente prevalece sobre indisponibilidade física prévia');

// R3-P02 (A04): Save em pre_jogo sem active_situation e sem squad_status congela decisão antes dos efeitos
$gA04 = Game::create('Auditoria A04', 'São Paulo', 'SP', 'meia', 'Santos-SP');
$gA04['stage'] = 'pre_jogo';
$gA04['story_seed'] = 'fallback-0';
$gA04['states']['energia'] = 39;
$gA04['states']['confianca_treinador'] = 34;
$gA04['states']['risco_lesao'] = 0;
unset($gA04['active_situation']);
$a04Idx = Game::currentIndex($gA04);
$sitA04 = Game::situation($gA04);
$afterA04 = Game::command($gA04, 'choice', ['option' => 0], false, fn($a, $b) => $a);
u1Check((int)($sitA04['id'] ?? 0) === 6 && ($afterA04['matches'][$a04Idx]['participation_state'] ?? '') === MatchParticipation::STATE_ON_BENCH, 'R3-P02 (A04): decisão congelada antes dos efeitos da escolha pré-jogo (cena 6 -> ON_BENCH)');

// R3-P03 (A05): Reconciliação histórica sem fabricar entry=0 e preservando conflitos
$gA05Full = makeCareer('Flamengo-RJ', 'meia', 80, 303);
$a05Idx = Game::currentIndex($gA05Full);
$gA05Full['matches'][$a05Idx]['status'] = 'finalizada';
$gA05Full['matches'][$a05Idx]['participation_state'] = MatchParticipation::STATE_FULL_TIME;
$gA05Full['matches'][$a05Idx]['lineup'] = '';
unset($gA05Full['matches'][$a05Idx]['entry']);
$recA05Full = SquadStatus::read($gA05Full);
u1Check($recA05Full['starter'] === false && in_array('legacy_ambiguous_participation_preserved', $recA05Full['reasons'], true), 'R3-P03: FULL_TIME sem lineup e sem entry não fabrica titularidade');

$gA05ResStart = makeCareer('Flamengo-RJ', 'meia', 80, 304);
$a05rsIdx = Game::currentIndex($gA05ResStart);
$gA05ResStart['matches'][$a05rsIdx]['status'] = 'finalizada';
$gA05ResStart['matches'][$a05rsIdx]['lineup'] = 'reserva';
$gA05ResStart['matches'][$a05rsIdx]['participation_state'] = MatchParticipation::STATE_STARTING;
$recA05ResStart = SquadStatus::read($gA05ResStart);
u1Check($recA05ResStart['starter'] === false && $recA05ResStart['bench'] === false && in_array('legacy_ambiguous_participation_preserved', $recA05ResStart['reasons'], true), 'R3-P03: conflito reserva+STARTING preservado como ambíguo');

$gA05SubNoLineup = makeCareer('Flamengo-RJ', 'meia', 80, 305);
$a05snIdx = Game::currentIndex($gA05SubNoLineup);
$gA05SubNoLineup['matches'][$a05snIdx]['status'] = 'finalizada';
$gA05SubNoLineup['matches'][$a05snIdx]['lineup'] = '';
$gA05SubNoLineup['matches'][$a05snIdx]['participation_state'] = MatchParticipation::STATE_FULL_TIME;
$gA05SubNoLineup['matches'][$a05snIdx]['entry'] = 65;
$gA05SubNoLineup['matches'][$a05snIdx]['sub_in_recorded'] = true;
$recA05SubNoLineup = SquadStatus::read($gA05SubNoLineup);
u1Check($recA05SubNoLineup['decision'] === SquadStatus::DECISION_BENCH, 'R3-P03: reserva com entrada explícita sem lineup reconciliado como DECISION_BENCH');

// R3-P04 (A06): Rejeição estrita de versões decimais, NaN, sinais inválidos e atalho ambíguo corrompido
$corruptFloatVer = $validSnap; $corruptFloatVer['contract_version'] = 1.7;
u1Check(SquadStatus::isValidSnapshot($corruptFloatVer, $mkValid) === false, 'R3-P04: versão float 1.7 rejeitada');
$corruptNan = $validSnap; $corruptNan['starter_probability'] = NAN;
u1Check(SquadStatus::isValidSnapshot($corruptNan, $mkValid) === false, 'R3-P04: probabilidade NAN rejeitada');
$corruptNegEn = $validSnap; $corruptNegEn['signals']['energia'] = -999;
u1Check(SquadStatus::isValidSnapshot($corruptNegEn, $mkValid) === false, 'R3-P04: energia fora de [0,100] rejeitada');
$corruptShortcut = array_replace($validSnap, ['available' => false, 'related' => false, 'starter' => false, 'bench' => false, 'lineup' => 'suspenso', 'reasons' => ['legacy_ambiguous_participation_preserved']]);
u1Check(SquadStatus::isValidSnapshot($corruptShortcut, $mkValid) === false, 'R3-P04: atalho ambíguo com decision=starter e lineup=suspenso rejeitado');

// R3-P05 (A03): Cena legada 4 ou 6 com impedimento é invalidada sem aplicar efeitos nem reinterpretar índice
$gA03 = Game::create('Editorial A03', 'São Paulo', 'SP', 'meia', 'Santos-SP');
$gA03['stage'] = 'pre_jogo';
$gA03['states']['energia'] = 1;
$gA03['active_situation'] = ['id' => 4, 'key' => Scenes::key($gA03)];
$focoBefore = $gA03['states']['foco'] ?? 50;
$afterA03 = Game::command($gA03, 'choice', ['option' => 1], false, fn($a, $b) => $a);
u1Check($afterA03['stage'] === 'pre_jogo' && ($afterA03['states']['foco'] ?? 50) === $focoBefore && (int)($afterA03['feedback']['invalidated_situation'] ?? 0) === 4, 'R3-P05 (A03): comando em cena legada incompatível invalida sem aplicar efeitos e permanece em pre_jogo com cena neutra');
u1Check((int)($afterA03['active_situation']['id'] ?? 0) !== 4, 'R3-P05 (A03): nova cena selecionada após invalidação é compatível');

// R3-P06 (U1-NAR-01): Cenas 2291, 2346 e 2370 bloqueadas para suspenso/não relacionado e elegíveis para relacionados
$gP01Blocked = makeCareer('Flamengo-RJ', 'meia', 80, 306);
$gP01Blocked['stage'] = 'pre_jogo';
$gP01Blocked['states']['energia'] = 1;
$poolP01Blocked = Scenes::eligible($gP01Blocked);
foreach ([2291, 2346, 2370] as $u1NarId) {
    u1Check(!in_array($u1NarId, $poolP01Blocked, true), "R3-P06: cena {$u1NarId} bloqueada para atleta indisponível");
}
$gP01Ok = makeCareer('Flamengo-RJ', 'meia', 80, 307);
$gP01Ok['stage'] = 'pre_jogo';
$gP01Ok['matches'][Game::currentIndex($gP01Ok)]['squad_status'] = SquadStatus::evaluate($gP01Ok, null, ['roll_related' => 0.01, 'roll_starter' => 0.01]);
$poolP01Ok = Scenes::eligible($gP01Ok);
foreach ([2291, 2346, 2370] as $u1NarId) {
    u1Check(in_array($u1NarId, $poolP01Ok, true), "R3-P06: cena {$u1NarId} permanece elegível para atleta relacionado");
}

// A07: matchKey inclui edition oficial de Competition
$kEd1 = SquadStatus::matchKey(['season' => 1, 'edition' => 2026, 'competition_id' => 'sp-a1'], ['round' => 1, 'home' => 'A', 'away' => 'B']);
$kEd2 = SquadStatus::matchKey(['season' => 1, 'edition' => 2027, 'competition_id' => 'sp-a1'], ['round' => 1, 'home' => 'A', 'away' => 'B']);
u1Check($kEd1 !== $kEd2, 'A07: matchKey diferencia edições canônicas (g.edition)');

// =========================================================================
// 8. R4: Consolidação do Ciclo de Vida e Invariantes INV-01..INV-10
// =========================================================================
echo "8. Validando consolidação R4 (C01, C02, A05, A07, 2296 e INV-01..INV-10)...\n";

// R4-P01 (C01 / INV-04, INV-07, INV-08): Materializado (titular ou reserva) + cena 4/6 + impedimento superveniente
foreach (['starter' => 4, 'bench' => 6] as $roleKey => $legSceneId) {
    foreach (['energy', 'risk', 'suspension'] as $impKind) {
        $gc1 = Game::create("C01_{$roleKey}_{$impKind}", 'São Paulo', 'SP', 'meia', 'Santos-SP');
        $gc1['stage'] = 'pre_jogo';
        $c1Idx = Game::currentIndex($gc1);
        SquadStatus::materialize($gc1, ['roll_related' => 0.0, 'roll_starter' => ($roleKey === 'starter' ? 0.0 : 0.99)]);
        $gc1['active_situation'] = ['id' => $legSceneId, 'key' => Scenes::key($gc1)];
        if ($impKind === 'energy') {
            $gc1['states']['energia'] = 1;
        } elseif ($impKind === 'risk') {
            $gc1['states']['risco_lesao'] = 95;
        } else {
            $gc1['disciplinary'][$gc1['competition_id']]['pending_suspension'] = 1;
        }
        $focoBeforeC1 = $gc1['states']['foco'] ?? 50;
        $sitShown = Game::situation($gc1);
        u1Check((int)($sitShown['id'] ?? 0) !== $legSceneId, "R4-P01 ({$roleKey}/{$impKind}): Game::situation bloqueia cena {$legSceneId}");
        $afterInv = Game::command($gc1, 'choice', ['option' => 1], false, fn($a, $b) => $a);
        u1Check(
            $afterInv['stage'] === 'pre_jogo'
            && ($afterInv['states']['foco'] ?? 50) === $focoBeforeC1
            && ($afterInv['feedback']['effects'] ?? null) === []
            && (int)($afterInv['feedback']['invalidated_situation'] ?? 0) === $legSceneId,
            "R4-P01 ({$roleKey}/{$impKind}): submissão contra cena {$legSceneId} invalida sem efeitos nem reinterpretação"
        );
        // Segunda escolha na cena substituta compatível avança normalmente
        $afterCont = Game::command($afterInv, 'choice', ['option' => 0], false, fn($a, $b) => $a);
        u1Check($afterCont['stage'] === 'partida' && in_array($afterCont['matches'][$c1Idx]['participation_state'], [MatchParticipation::STATE_NOT_SELECTED, MatchParticipation::STATE_SUSPENDED], true), "R4-P01 ({$roleKey}/{$impKind}): continuidade jogável após invalidação");
    }
}

// R4-P01 (INV-05, INV-06): Corte esportivo (available=true, related=false) bloqueia cena 4/6 e snapshot antigo 2291 com gating=[]
$gCut2291 = Game::create('C01_cut_2291', 'São Paulo', 'SP', 'meia', 'Santos-SP');
$gCut2291['stage'] = 'pre_jogo';
$cutIdx = Game::currentIndex($gCut2291);
$gCut2291['matches'][$cutIdx]['squad_status'] = SquadStatus::evaluate($gCut2291, null, ['roll_related' => 0.99, 'roll_starter' => 0.99]);
$old2291 = Scenes::catalog()[2291];
$old2291['gating'] = [];
$gCut2291['active_situation'] = ['id' => 2291, 'key' => Scenes::key($gCut2291), 'snapshot' => $old2291];
u1Check((int)(Game::situation($gCut2291)['id'] ?? 0) !== 2291, 'R4-P01 (INV-06): snapshot legado 2291 com gating=[] bloqueado para corte esportivo');
$resCut2291 = Game::command($gCut2291, 'choice', ['option' => 0], false, fn($a, $b) => $a);
u1Check($resCut2291['stage'] === 'pre_jogo' && (int)($resCut2291['feedback']['invalidated_situation'] ?? 0) === 2291, 'R4-P01 (INV-05/06): comando em snapshot legado 2291 incompatível invalidado sem efeitos');

// R4-P02 (C02 / A05 / INV-01, INV-09): Round-trip de reconciliação + preservação de 24 minutos + entrada fracionária/negativa/nula
$entryEdgeCases = [
    'absent' => ['unset' => true, 'expected' => SquadStatus::DECISION_NOT_SELECTED],
    'null' => ['entry' => null, 'expected' => SquadStatus::DECISION_NOT_SELECTED],
    'negative' => ['entry' => -0.3, 'expected' => SquadStatus::DECISION_NOT_SELECTED],
    'fractional' => ['entry' => 0.9, 'expected' => SquadStatus::DECISION_NOT_SELECTED],
    'out_of_range' => ['entry' => 95, 'expected' => SquadStatus::DECISION_NOT_SELECTED],
    'zero_isolated' => ['entry' => 0, 'expected' => SquadStatus::DECISION_NOT_SELECTED],
    'sixty_uncorroborated' => ['entry' => 60, 'expected' => SquadStatus::DECISION_NOT_SELECTED],
];
foreach ($entryEdgeCases as $caseName => $spec) {
    $ge = Game::create("C02_{$caseName}", 'São Paulo', 'SP', 'meia', 'Santos-SP');
    $eIdx = Game::currentIndex($ge);
    $ge['matches'][$eIdx]['status'] = 'finalizada';
    $ge['matches'][$eIdx]['lineup'] = '';
    $ge['matches'][$eIdx]['participation_state'] = MatchParticipation::STATE_FULL_TIME;
    $ge['matches'][$eIdx]['stats']['minutes'] = 24;
    if (!empty($spec['unset'])) {
        unset($ge['matches'][$eIdx]['entry']);
    } else {
        $ge['matches'][$eIdx]['entry'] = $spec['entry'];
    }
    $recE = SquadStatus::read($ge);
    u1Check($recE['decision'] === $spec['expected'] && $recE['available'] === false && SquadStatus::isValidSnapshot($recE, $recE['match_key']) === true, "R4-P02 ({$caseName}): snapshot produzido é válido em isValidSnapshot");
    SquadStatus::materialize($ge);
    $reloadedE = json_decode(json_encode($ge, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    $recE2 = SquadStatus::read($reloadedE);
    u1Check($recE2 === $reloadedE['matches'][$eIdx]['squad_status'] && (int)$reloadedE['matches'][$eIdx]['stats']['minutes'] === 24, "R4-P02 ({$caseName}): round-trip preserva contrato válido e exatamente 24 minutos");
}

// R4-P03 (A07 / INV-02, INV-03): 30 snapshots R2 válidos preservados sem recálculo nem novo sorteio
$r2ChangedDecisions = 0;
$r2Rejected = 0;
for ($k = 0; $k < 30; $k++) {
    $gR2 = Game::create("R2Compat_{$k}", 'São Paulo', 'SP', 'meia', 'Santos-SP');
    $gR2['story_seed'] = 'edition-' . $k;
    $gR2['stage'] = 'pre_jogo';
    $r2Idx = Game::currentIndex($gR2);
    $mR2 = $gR2['matches'][$r2Idx];
    $r2Snap = SquadStatus::evaluate($gR2, $mR2);
    $origDecision = $r2Snap['decision'];
    // Constrói chave exatamente no formato R2 (sem $g['edition'])
    $r2Key = 's' . $gR2['season'] . ':e:c' . $gR2['competition_id'] . ':p' . ($mR2['phase'] ?? 'liga') . ':g' . ($mR2['group'] ?? '1') . ':t:r' . $mR2['round'] . ':' . $mR2['home'] . '_vs_' . $mR2['away'];
    $r2Snap['match_key'] = $r2Key;
    $gR2['matches'][$r2Idx]['squad_status'] = $r2Snap;

    $readR3 = SquadStatus::read($gR2);
    if (!SquadStatus::isValidSnapshot($readR3, SquadStatus::compatibleMatchKeys($gR2, $mR2))) {
        $r2Rejected++;
    }
    $matR3 = SquadStatus::materialize($gR2);
    if (($matR3['decision'] ?? '') !== $origDecision) {
        $r2ChangedDecisions++;
    }
}
u1Check($r2Rejected === 0 && $r2ChangedDecisions === 0, 'R4-P03 (A07): 30/30 snapshots R2 preservados com 0 rejeições e 0 decisões alteradas');

// R4-P03: Testes negativos de identidade (8 dimensões distintas + conteúdo corrompido)
$gNegBase = Game::create('NegId', 'São Paulo', 'SP', 'meia', 'Santos-SP');
$nIdx = Game::currentIndex($gNegBase);
$mNegBase = $gNegBase['matches'][$nIdx];
$snapNeg = SquadStatus::evaluate($gNegBase, $mNegBase, ['roll_related' => 0, 'roll_starter' => 0]);
$negVariants = [
    'outra_competicao' => [array_replace($gNegBase, ['competition_id' => 'br-a']), $mNegBase],
    'outra_temporada' => [array_replace($gNegBase, ['season' => 2]), $mNegBase],
    'outra_edicao' => [array_replace($gNegBase, ['edition' => 2027]), $mNegBase],
    'outra_fase' => [$gNegBase, array_replace($mNegBase, ['phase' => 'semi'])],
    'outro_grupo' => [$gNegBase, array_replace($mNegBase, ['group' => '2'])],
    'outro_confronto' => [$gNegBase, array_replace($mNegBase, ['tie' => 3])],
    'outra_rodada' => [$gNegBase, array_replace($mNegBase, ['round' => 9])],
    'outro_adversario' => [$gNegBase, array_replace($mNegBase, ['away' => 'OutroAdversario-SP'])],
];
foreach ($negVariants as $vName => [$vg, $vm]) {
    u1Check(SquadStatus::isValidSnapshot($snapNeg, SquadStatus::compatibleMatchKeys($vg, $vm)) === false, "R4-P03 negativo: rejeita {$vName}");
}
$corruptWithOldKey = $snapNeg;
$corruptWithOldKey['match_key'] = 's1:e:csp-a1:pliga:g1:t:r1:' . $mNegBase['home'] . '_vs_' . $mNegBase['away'];
$corruptWithOldKey['starter'] = false;
u1Check(SquadStatus::isValidSnapshot($corruptWithOldKey, SquadStatus::compatibleMatchKeys($gNegBase, $mNegBase)) === false, 'R4-P03 negativo: snapshot corrompido com chave antiga continua rejeitado');

// R4-P04 (2296): Cena 2296 bloqueada para corte/suspensão/indisponibilidade e elegível para relacionados
$g2296Cut = makeCareer('Flamengo-RJ', 'meia', 80, 310);
$g2296Cut['stage'] = 'pre_jogo';
$g2296Cut['matches'][Game::currentIndex($g2296Cut)]['squad_status'] = SquadStatus::evaluate($g2296Cut, null, ['roll_related' => 0.99, 'roll_starter' => 0.99]);
u1Check(!in_array(2296, Scenes::eligible($g2296Cut), true), 'R4-P04: cena 2296 bloqueada para corte esportivo');
$g2296Rel = makeCareer('Flamengo-RJ', 'meia', 80, 311);
$g2296Rel['stage'] = 'pre_jogo';
$g2296Rel['matches'][Game::currentIndex($g2296Rel)]['squad_status'] = SquadStatus::evaluate($g2296Rel, null, ['roll_related' => 0.01, 'roll_starter' => 0.99]);
u1Check(in_array(2296, Scenes::eligible($g2296Rel), true), 'R4-P04: cena 2296 permanece elegível para reserva relacionado');

// =========================================================================
// 9. R5: Consolidação Final dos Contratos de Estado, Identidade e Elegibilidade
// =========================================================================
echo "9. Validando consolidação R5 (R5-P01 a R5-P04 e matriz de transições)...\n";

// R5-P01: Legado ambíguo seguido de suspensão mantém suspended válido e estável após serialização e nova materialização
$gR5Susp = Game::create('R5_Susp_Ambiguo', 'São Paulo', 'SP', 'meia', 'Santos-SP');
$r5sIdx = Game::currentIndex($gR5Susp);
$gR5Susp['matches'][$r5sIdx]['status'] = 'finalizada';
$gR5Susp['matches'][$r5sIdx]['lineup'] = '';
$gR5Susp['matches'][$r5sIdx]['participation_state'] = MatchParticipation::STATE_FULL_TIME;
$gR5Susp['matches'][$r5sIdx]['stats']['minutes'] = 24;
unset($gR5Susp['matches'][$r5sIdx]['entry']);
SquadStatus::materialize($gR5Susp);
$gR5Susp['disciplinary'][$gR5Susp['competition_id']]['pending_suspension'] = 1;
$revalR5 = SquadStatus::revalidateBeforeMatch($gR5Susp['matches'][$r5sIdx], $gR5Susp);
u1Check(
    $revalR5['decision'] === SquadStatus::DECISION_SUSPENDED
    && in_array('legacy_ambiguous_participation_preserved', $revalR5['reasons'], true)
    && SquadStatus::isValidSnapshot($revalR5, SquadStatus::compatibleMatchKeys($gR5Susp, $gR5Susp['matches'][$r5sIdx])) === true,
    'R5-P01: legado ambíguo seguido de suspensão gera snapshot suspended válido preservando rastreabilidade'
);
$reloadedR5Susp = json_decode(json_encode($gR5Susp, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
u1Check(SquadStatus::read($reloadedR5Susp)['decision'] === SquadStatus::DECISION_SUSPENDED, 'R5-P01: leitura após serialização preserva suspended');
$rematR5 = SquadStatus::materialize($reloadedR5Susp);
u1Check($rematR5['decision'] === SquadStatus::DECISION_SUSPENDED && (int)$reloadedR5Susp['matches'][$r5sIdx]['stats']['minutes'] === 24, 'R5-P01: nova materialização mantém suspended e 24 minutos');

// R5-P02: Lineup legado desconhecido ('ignorado', etc.) produz snapshot válido, preserva valor bruto e 24 minutos
foreach (['ignorado', 'desconhecido_v0', 'suplente_antigo'] as $unkLineup) {
    $gUnk = Game::create('R5_Unknown_' . $unkLineup, 'São Paulo', 'SP', 'meia', 'Santos-SP');
    $uIdx = Game::currentIndex($gUnk);
    $gUnk['matches'][$uIdx]['status'] = 'finalizada';
    $gUnk['matches'][$uIdx]['lineup'] = $unkLineup;
    $gUnk['matches'][$uIdx]['participation_state'] = MatchParticipation::STATE_FULL_TIME;
    $gUnk['matches'][$uIdx]['stats']['minutes'] = 24;
    $recUnk = SquadStatus::read($gUnk);
    u1Check(
        $recUnk['decision'] === SquadStatus::DECISION_NOT_SELECTED
        && $recUnk['lineup'] === 'indefinido'
        && ($recUnk['signals']['legacy_lineup'] ?? '') === $unkLineup
        && ($recUnk['signals']['unknown_legacy_lineup'] ?? false) === true
        && SquadStatus::isValidSnapshot($recUnk, $recUnk['match_key']) === true
        && $gUnk['matches'][$uIdx]['lineup'] === $unkLineup
        && (int)$gUnk['matches'][$uIdx]['stats']['minutes'] === 24,
        "R5-P02: lineup legado desconhecido '{$unkLineup}' validado de forma conservadora sem adulterar histórico"
    );
}
// Validador continua rejeitando lineup desconhecido colocado diretamente no snapshot
$badUnkSnap = $validSnap;
$badUnkSnap['lineup'] = 'ignorado';
u1Check(SquadStatus::isValidSnapshot($badUnkSnap, $mkValid) === false, 'R5-P02 negativo: validador não aceita lineup desconhecido no contrato');

// R5-P03: Compatibilidade U1 inicial e R1 em grupo 2 e mata-mata + rejeição de conflitos verificáveis
$gGrp2 = Game::create('R5_Grp2', 'São Paulo', 'SP', 'meia', 'Santos-SP');
$tGrp2 = Competition::tournament($gGrp2['competition_id'], $gGrp2['teams']);
$othersGrp2 = array_values(array_diff($gGrp2['teams'], [$gGrp2['club']]));
Competition::leaguePhase($tGrp2, [array_slice($othersGrp2, 0, 3), [$gGrp2['club'], $othersGrp2[3], $othersGrp2[4]]], 'audit_group', false);
$mGrp2 = array_values(array_filter($tGrp2['matches'], fn($v) => ($v['phase'] ?? null) === 'audit_group' && ($v['group'] ?? null) === '2' && in_array($gGrp2['club'], [$v['home'], $v['away']], true)))[0];
$snapU1Grp2 = SquadStatus::evaluate($gGrp2, $mGrp2, ['roll_related' => 0.01, 'roll_starter' => 0.01]);
$snapU1Grp2['match_key'] = 's1:c' . $gGrp2['competition_id'] . ':paudit_group:r' . $mGrp2['round'] . ':' . $mGrp2['home'] . '_vs_' . $mGrp2['away'];
$snapR1Grp2 = $snapU1Grp2;
$snapR1Grp2['match_key'] = 's1:e:c' . $gGrp2['competition_id'] . ':paudit_group:t:r' . $mGrp2['round'] . ':' . $mGrp2['home'] . '_vs_' . $mGrp2['away'];
u1Check(SquadStatus::isValidSnapshot($snapU1Grp2, SquadStatus::compatibleMatchKeys($gGrp2, $mGrp2)) === true, 'R5-P03: chave U1 inicial de grupo 2 reconhecida');
u1Check(SquadStatus::isValidSnapshot($snapR1Grp2, SquadStatus::compatibleMatchKeys($gGrp2, $mGrp2)) === true, 'R5-P03: chave R1 de grupo 2 reconhecida');
u1Check(SquadStatus::isValidSnapshot($snapR1Grp2, SquadStatus::compatibleMatchKeys($gGrp2, array_replace($mGrp2, ['round' => 99]))) === false, 'R5-P03 negativo: rodada divergente rejeitada para R1');

// R5-P04: Chamada direta a Scenes::prepare após impedimento seleciona apenas cena compatível no pool
foreach (['energy' => ['energia', 1], 'risk' => ['risco_lesao', 95], 'susp' => ['susp', 1]] as $p4Kind => [$p4Field, $p4Val]) {
    $gP4 = Game::create('R5_P04_' . $p4Kind, 'São Paulo', 'SP', 'meia', 'Santos-SP');
    $gP4['stage'] = 'pre_jogo';
    $gP4['story_seed'] = 'r4-prepare-0';
    SquadStatus::materialize($gP4, ['roll_related' => 0.0, 'roll_starter' => 0.0]);
    $gP4['active_situation'] = ['id' => 4, 'key' => Scenes::key($gP4)];
    if ($p4Field === 'susp') {
        $gP4['disciplinary'][$gP4['competition_id']]['pending_suspension'] = 1;
    } else {
        $gP4['states'][$p4Field] = $p4Val;
    }
    Scenes::prepare($gP4);
    $subId = (int)($gP4['active_situation']['id'] ?? 0);
    $curSub = Scenes::current($gP4);
    u1Check($subId !== 4 && $curSub !== null && (int)$curSub['id'] === $subId && Scenes::isActivePreMatchSceneCompatible($gP4, $gP4['active_situation']), "R5-P04 ({$p4Kind}): chamada direta a Scenes::prepare seleciona substituta compatível ({$subId})");
}

// =========================================================================
// 10. R6: Matriz de Validação do Achado R5-A06-01 (Legado Ambíguo)
// =========================================================================
echo "10. Validando matriz de validação R6 (R5-A06-01)...\n";

$mkR6Base = function (string $decision, array $overrides = []) use ($mkValid): array {
    $snap = [
        'contract_version' => SquadStatus::CONTRACT_VERSION,
        'match_key' => $mkValid,
        'hierarchy' => 'Reserva eventual',
        'decision' => $decision,
        'lineup' => 'não relacionado',
        'available' => false,
        'related' => false,
        'starter' => false,
        'bench' => false,
        'related_probability' => 0.0,
        'starter_probability' => 0.0,
        'sub_probability' => 0.0,
        'reasons' => ['legacy_ambiguous_participation_preserved'],
        'signals' => ['legacy_ambiguous' => true],
        'evaluated_at' => '2026-11-30T00:00:00Z',
    ];
    return array_replace($snap, $overrides);
};

// 1) Ambíguo + starter -> REJEITADO
u1Check(SquadStatus::isValidSnapshot($mkR6Base(SquadStatus::DECISION_STARTER), $mkValid) === false, 'R6 Matriz 1: legado ambíguo + starter rejeitado');
// 2) Ambíguo + bench -> REJEITADO
u1Check(SquadStatus::isValidSnapshot($mkR6Base(SquadStatus::DECISION_BENCH), $mkValid) === false, 'R6 Matriz 2: legado ambíguo + bench rejeitado');
// 3) Ambíguo + not_selected coerente -> ACEITO
u1Check(SquadStatus::isValidSnapshot($mkR6Base(SquadStatus::DECISION_NOT_SELECTED, ['lineup' => 'indefinido']), $mkValid) === true, 'R6 Matriz 3: legado ambíguo + not_selected coerente (indefinido) aceito');
u1Check(SquadStatus::isValidSnapshot($mkR6Base(SquadStatus::DECISION_NOT_SELECTED, ['lineup' => 'não relacionado']), $mkValid) === true, 'R6 Matriz 3b: legado ambíguo + not_selected coerente (não relacionado) aceito');
// 4) Ambíguo + impedimento físico legítimo -> ACEITO
u1Check(SquadStatus::isValidSnapshot($mkR6Base(SquadStatus::DECISION_NOT_SELECTED, [
    'override_reason' => 'post_scene_impediment_revalidated',
    'original_decision' => SquadStatus::DECISION_NOT_SELECTED,
    'reasons' => ['legacy_ambiguous_participation_preserved', 'low_energy', 'post_scene_impediment_revalidated'],
]), $mkValid) === true, 'R6 Matriz 4: legado ambíguo + impedimento físico legítimo aceito');
// 5) Ambíguo + suspended legítimo -> ACEITO
u1Check(SquadStatus::isValidSnapshot($mkR6Base(SquadStatus::DECISION_SUSPENDED, [
    'lineup' => 'suspenso',
    'override_reason' => 'post_scene_impediment_revalidated',
    'original_decision' => SquadStatus::DECISION_NOT_SELECTED,
    'reasons' => ['legacy_ambiguous_participation_preserved', 'suspended_competition', 'post_scene_impediment_revalidated'],
    'signals' => ['legacy_ambiguous' => true, 'revalidated_suspended' => true],
]), $mkValid) === true, 'R6 Matriz 5: legado ambíguo + suspended legítimo aceito');
// 6) Ambíguo + suspended contraditório (sem prova de suspensão/revalidação) -> REJEITADO
u1Check(SquadStatus::isValidSnapshot($mkR6Base(SquadStatus::DECISION_SUSPENDED, ['lineup' => 'suspenso']), $mkValid) === false, 'R6 Matriz 6: legado ambíguo + suspended sem prova rejeitado');
// 7) Ambíguo + flags positivas -> REJEITADO
foreach (['available', 'related', 'starter', 'bench'] as $posFlag) {
    u1Check(SquadStatus::isValidSnapshot($mkR6Base(SquadStatus::DECISION_NOT_SELECTED, [$posFlag => true]), $mkValid) === false, "R6 Matriz 7: legado ambíguo + flag positiva ({$posFlag}=true) rejeitado");
}
// 8) Ambíguo + tentativa de contorno por override_reason/post_scene_impediment_revalidated com starter/bench -> REJEITADO
foreach ([SquadStatus::DECISION_STARTER, SquadStatus::DECISION_BENCH] as $bypassDec) {
    u1Check(SquadStatus::isValidSnapshot($mkR6Base($bypassDec, [
        'override_reason' => 'post_scene_impediment_revalidated',
        'original_decision' => SquadStatus::DECISION_NOT_SELECTED,
        'reasons' => ['legacy_ambiguous_participation_preserved', 'post_scene_impediment_revalidated'],
    ]), $mkValid) === false, "R6 Matriz 8: tentativa de contorno com {$bypassDec} + post_scene_impediment_revalidated rejeitada");
}
// 9 e 10) Snapshots ordinários (sem marcador legado ambíguo) continuam ACEITOS
$gOrd = Game::create('R6_Ord', 'São Paulo', 'SP', 'meia', 'Santos-SP');
$mkOrd = SquadStatus::matchKey($gOrd, $gOrd['matches'][Game::currentIndex($gOrd)]);
$ordStarter = SquadStatus::evaluate($gOrd, null, ['roll_related' => 0.0, 'roll_starter' => 0.0]);
$ordBench = SquadStatus::evaluate($gOrd, null, ['roll_related' => 0.0, 'roll_starter' => 0.99]);
u1Check($ordStarter['decision'] === SquadStatus::DECISION_STARTER && SquadStatus::isValidSnapshot($ordStarter, $mkOrd) === true, 'R6 Matriz 9: snapshot ordinário starter aceito');
u1Check($ordBench['decision'] === SquadStatus::DECISION_BENCH && SquadStatus::isValidSnapshot($ordBench, $mkOrd) === true, 'R6 Matriz 10: snapshot ordinário bench aceito');

// Reprodução end-to-end r5-clean-cut-0 sem cena ativa: snapshot ambíguo contraditório não produz STARTING/ON_BENCH
foreach ([SquadStatus::DECISION_STARTER, SquadStatus::DECISION_BENCH] as $badDec) {
    $gCleanCut = Game::create('R6_CleanCut_' . $badDec, 'São Paulo', 'SP', 'meia', 'Santos-SP');
    $gCleanCut['story_seed'] = 'r5-clean-cut-0';
    $gCleanCut['stage'] = 'pre_jogo';
    $gCleanCut['active_situation'] = null;
    $ccIdx = Game::currentIndex($gCleanCut);
    $ccMk = SquadStatus::matchKey($gCleanCut, $gCleanCut['matches'][$ccIdx]);
    $gCleanCut['matches'][$ccIdx]['squad_status'] = [
        'contract_version' => SquadStatus::CONTRACT_VERSION,
        'match_key' => $ccMk,
        'hierarchy' => 'Reserva eventual',
        'decision' => $badDec,
        'lineup' => 'não relacionado',
        'available' => false,
        'related' => false,
        'starter' => false,
        'bench' => false,
        'reasons' => ['legacy_ambiguous_participation_preserved'],
        'related_probability' => 0.0,
        'starter_probability' => 0.0,
        'sub_probability' => 0.0,
        'signals' => ['legacy_ambiguous' => true],
        'evaluated_at' => '2026-11-30T00:00:00Z',
    ];
    u1Check(SquadStatus::isValidSnapshot($gCleanCut['matches'][$ccIdx]['squad_status'], SquadStatus::compatibleMatchKeys($gCleanCut, $gCleanCut['matches'][$ccIdx])) === false, "R6 r5-clean-cut-0 ({$badDec}): snapshot contraditório rejeitado");
    MatchParticipation::prepare($gCleanCut['matches'][$ccIdx], $gCleanCut, $gCleanCut['states']);
    u1Check(($gCleanCut['matches'][$ccIdx]['participation_state'] ?? '') === MatchParticipation::STATE_NOT_SELECTED, "R6 r5-clean-cut-0 ({$badDec}): MatchParticipation::prepare converge para NOT_SELECTED");
}

// =========================================================================
// 11. R7: Coerência Estrita de Sinais de Suspensão (R6-A06-01)
// =========================================================================
echo "11. Validando matriz de coerência disciplinar R7 (R6-A06-01)...\n";

// Base legítima produzida pelo motor (revalidateBeforeMatch sobre legado ambíguo com pending_suspension=1)
$gR7Base = Game::create('R7_Susp_Base', 'São Paulo', 'SP', 'meia', 'Santos-SP');
$r7Idx = Game::currentIndex($gR7Base);
$gR7Base['matches'][$r7Idx]['status'] = 'finalizada';
$gR7Base['matches'][$r7Idx]['lineup'] = '';
$gR7Base['matches'][$r7Idx]['participation_state'] = MatchParticipation::STATE_FULL_TIME;
$gR7Base['matches'][$r7Idx]['stats']['minutes'] = 24;
unset($gR7Base['matches'][$r7Idx]['entry']);
SquadStatus::materialize($gR7Base);
$gR7Base['disciplinary'][$gR7Base['competition_id']]['pending_suspension'] = 1;
$r7ValidSusp = SquadStatus::revalidateBeforeMatch($gR7Base['matches'][$r7Idx], $gR7Base);
$r7Keys = SquadStatus::compatibleMatchKeys($gR7Base, $gR7Base['matches'][$r7Idx]);
u1Check(SquadStatus::isValidSnapshot($r7ValidSusp, $r7Keys) === true, 'R7 Base: snapshot suspenso legítimo produzido pelo motor é aceito');

$r7Absent = '__ABSENT__';
$r7Matrix = [
    ['true_true', true, true, true],
    ['false_true', false, true, false],
    ['true_false', true, false, false],
    ['false_false', false, false, false],
    ['string_true', 'false', true, false],
    ['true_string', true, 'true', false],
    ['int_true', 1, true, false],
    ['true_int', true, 1, false],
    ['null_true', null, true, false],
    ['true_null', true, null, false],
    ['absent_absent', $r7Absent, $r7Absent, false],
    // Formatos históricos/unilaterais com apenas um campo ausente
    ['true_absent', true, $r7Absent, true],
    ['absent_true', $r7Absent, true, true],
    ['false_absent', false, $r7Absent, false],
    ['absent_false', $r7Absent, false, false],
];

foreach ($r7Matrix as [$caseLabel, $revalVal, $suspVal, $expectedValid]) {
    $cand = $r7ValidSusp;
    if ($revalVal === $r7Absent) {
        unset($cand['signals']['revalidated_suspended']);
    } else {
        $cand['signals']['revalidated_suspended'] = $revalVal;
    }
    if ($suspVal === $r7Absent) {
        unset($cand['signals']['suspended']);
    } else {
        $cand['signals']['suspended'] = $suspVal;
    }
    u1Check(
        SquadStatus::isValidSnapshot($cand, $r7Keys) === $expectedValid,
        "R7 Matriz ({$caseLabel}): esperado " . ($expectedValid ? 'ACEITO' : 'REJEITADO')
    );
}

echo "\n=======================================================\n";
echo "RESULTADO R10-F04-R2-U1: {$passCount} PASS | {$failCount} FAIL\n";
echo "=======================================================\n";
exit($failCount > 0 ? 1 : 0);
