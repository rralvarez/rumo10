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

foreach (['normal', 'rapido', 'expresso'] as $mode) {
    $gm = makeCareer('Flamengo-RJ', 'meia', 64, 99);
    $gm['stage'] = 'treino';
    $gm['play_mode'] = $mode;
    if ($mode === 'normal') {
        $gm = Game::command($gm, 'choice', ['option' => 0], true); // treino -> pre_jogo
        $stMode = $gm['matches'][Game::currentIndex($gm)]['squad_status'] ?? null;
        $gm = Game::command($gm, 'choice', ['option' => 0], true); // pre_jogo -> partida
        $mLineup = $gm['matches'][Game::currentIndex($gm)]['lineup'] ?? '';
        u1Check($stMode !== null && $stMode['lineup'] === $mLineup, "12.5: Modo normal materializa e aplica squad_status ('{$mLineup}')");
    } else {
        $gm = Game::command($gm, 'simulate', ['plan' => 'equilibrio'], true);
        $playedMatches = $gm['pace_report']['matches'] ?? [];
        u1Check(count($playedMatches) >= 1, "12.5: Modo {$mode} conclui simulação com SquadStatus");
    }
}

echo "\n=======================================================\n";
echo "RESULTADO R10-F04-R2-U1: {$passCount} PASS | {$failCount} FAIL\n";
echo "=======================================================\n";
exit($failCount > 0 ? 1 : 0);
