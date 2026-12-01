<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$passed = 0;
$failed = 0;

function okU2(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        echo "  [FAIL] {$label}\n";
    }
}

function makePlayingU2(string $pos, int $minute = 35): array {
    $g = Game::legacyCreate('U2 ' . $pos, 'São Paulo', 'SP', $pos);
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
    $m['expected_goals'] = ['hg' => 1.40, 'ag' => 1.10];
    $m['player_attack_share'] = 0.22;
    $m['stats'] = Schedule::stats();
    $m['log'] = [];
    unset($m);
    return $g;
}

echo "=== SUÍTE R10-F05-U2: EXPOSIÇÃO DISCIPLINAR TRANSVERSAL (6 POSIÇÕES x 3 MODOS) ===\n";

$catalog = Scenes::catalog();
$rngFailExtreme = static fn(int $min, int $max): int => ($max === 10000) ? 9950 : $min; // roll=9950 (99.5%) + intensity_roll=1 -> falha_grave extrema
$rngFailRegular = static fn(int $min, int $max): int => ($max === 10000) ? 8500 : $max; // roll=8500 + intensity_roll=100 -> falha comum

// 1. Provas determinísticas de elegibilidade e alcançabilidade real via Game::command() para TODAS as 6 posições
foreach (Rules::POSITIONS as $pos) {
    $gElig = makePlayingU2($pos, 35);
    $elig = Scenes::eligible($gElig);
    $desarmeSceneId = null;
    $desarmeOptIdx = null;
    $desarmeSceneCount = 0;
    foreach ($elig as $sid) {
        $s = $catalog[$sid] ?? null;
        if (!$s || $sid < 2000) continue;
        $opts = ActionResolution::options($s['options'], $sid);
        foreach ($opts as $oi => $o) {
            if (($o['action'] ?? '') === 'desarme') {
                $desarmeSceneCount++;
                if ($desarmeSceneId === null) {
                    $desarmeSceneId = $sid;
                    $desarmeOptIdx = $oi;
                }
                break;
            }
        }
    }
    okU2($desarmeSceneCount >= 85 && $desarmeSceneId !== null, "[{$pos}] Possui >= 85 cenas reais desbloqueadas com desarme no min 35 (encontradas={$desarmeSceneCount})");

    // 1a. Alcançabilidade de 1º amarelo + 2º amarelo (expulsão) via Game::command() em cena real desbloqueada
    $gotYellow = false;
    $gotSecondYellow = false;
    for ($try = 0; $try < 250 && !$gotSecondYellow; $try++) {
        $gp = makePlayingU2($pos, 15);
        $ip = Game::currentIndex($gp);
        $gp['states']['risco_cartao'] = 40;
        $gp['active_situation'] = ['id' => $desarmeSceneId, 'key' => Scenes::key($gp), 'snapshot' => $catalog[$desarmeSceneId]];
        $gp = Game::command($gp, 'choice', ['option' => $desarmeOptIdx], false, $rngFailRegular);
        if ((int)($gp['matches'][$ip]['stats']['yellow_cards'] ?? 0) === 1) {
            $gotYellow = true;
            // Tenta 2º amarelo no minuto seguinte da mesma partida
            if ($gp['stage'] === 'partida' && MatchParticipation::canActOnField($gp['matches'][$ip])) {
                $gp['active_situation'] = ['id' => $desarmeSceneId, 'key' => Scenes::key($gp), 'snapshot' => $catalog[$desarmeSceneId]];
                $gp = Game::command($gp, 'choice', ['option' => $desarmeOptIdx], false, $rngFailRegular);
                if ((int)($gp['matches'][$ip]['stats']['second_yellow'] ?? 0) === 1
                    && $gp['matches'][$ip]['participation_state'] === MatchParticipation::STATE_SENT_OFF
                    && (int)($gp['matches'][$ip]['home_red'] ?? 0) >= 1
                ) {
                    $gotSecondYellow = true;
                }
            }
        }
    }
    okU2($gotYellow && $gotSecondYellow, "[{$pos}] Alcança 1º amarelo e expulsão por 2º amarelo via Game::command() em cena real #{$desarmeSceneId}");

    // 1b. Alcançabilidade de vermelho direto (jogo brusco grave) via Game::command() em cena real desbloqueada
    $gotDirectRed = false;
    for ($try = 0; $try < 120; $try++) {
        $gr = makePlayingU2($pos, 35);
        $ir = Game::currentIndex($gr);
        $gr['states']['risco_cartao'] = 60;
        $gr['active_situation'] = ['id' => $desarmeSceneId, 'key' => Scenes::key($gr), 'snapshot' => $catalog[$desarmeSceneId]];
        $gr = Game::command($gr, 'choice', ['option' => $desarmeOptIdx], false, $rngFailExtreme);
        if ((int)($gr['matches'][$ir]['stats']['direct_red'] ?? 0) === 1
            && $gr['matches'][$ir]['participation_state'] === MatchParticipation::STATE_SENT_OFF
            && (int)($gr['matches'][$ir]['home_red'] ?? 0) >= 1
        ) {
            $gotDirectRed = true;
            break;
        }
    }
    okU2($gotDirectRed, "[{$pos}] Alcança vermelho direto (serious_foul_play) via Game::command() em cena real #{$desarmeSceneId}");
}

// 2. Cenas comportamentais desbloqueadas (1140 e 1142) alcançáveis por todas as posições sem jamais gerar vermelho direto
foreach (Rules::POSITIONS as $pos) {
    $gb = makePlayingU2($pos, 35);
    $eligB = Scenes::eligible($gb);
    okU2(in_array(1140, $eligB, true) && in_array(1142, $eligB, true), "[{$pos}] Cenas comportamentais desbloqueadas 1140 e 1142 elegíveis");
}
$reclamarYellow = false;
$reclamarDirectRed = false;
for ($t = 0; $t < 50; $t++) {
    $grc = makePlayingU2('centroavante', 35);
    $irc = Game::currentIndex($grc);
    $grc['states']['risco_cartao'] = 50;
    $resRc = MatchDiscipline::evaluateDecision($grc, $grc['matches'][$irc], [
        'sid' => 1142,
        'choice' => 3,
        'option' => ['code' => 'reclamar', 'action' => 'social'],
        'type' => 'social',
        'on_ball' => false,
        'roll' => ['success' => false, 'class' => 'falha_grave', 'roll' => 98],
        'occurrence_key' => 'u2:rec:' . $t,
    ]);
    if (($resRc['card'] ?? null) === 'yellow') $reclamarYellow = true;
    if (($resRc['card'] ?? null) === 'direct_red') $reclamarDirectRed = true;
}
okU2($reclamarYellow && !$reclamarDirectRed, 'Alternativa comportamental code=reclamar (1142) gera advertência amarela e nunca vermelho direto');

// 3. Falhas técnicas puras (passe, chute, drible) e opções disciplinadas (disciplina, apoio) nunca geram falta ou cartão
$gClean = makePlayingU2('ponta', 35);
$iClean = Game::currentIndex($gClean);
foreach (['passe', 'chute', 'drible', 'social'] as $act) {
    $rCl = MatchDiscipline::evaluateDecision($gClean, $gClean['matches'][$iClean], [
        'sid' => 2100,
        'choice' => 0,
        'option' => ['code' => $act === 'social' ? 'disciplina' : $act, 'action' => $act],
        'type' => $act,
        'on_ball' => true,
        'roll' => ['success' => false, 'class' => 'falha_grave', 'roll' => 100],
    ]);
    okU2($rCl['card'] === null, "Falha pura em {$act} (ou opção disciplinada) não gera cartão");
}
okU2((int)$gClean['matches'][$iClean]['stats']['fouls'] === 0, 'Nenhuma falta gerada por falhas técnicas puras ou opções disciplinadas');

// 4. PlayMode::option(): elimina imunidade artificial em cenas defensivas sem destruir identidade das 4 estratégias
$defSceneId = null;
foreach ($catalog as $sid => $s) {
    if ($sid >= 2000 && ($s['stage'] ?? '') === 'partida' && in_array('defesa', $s['tags'] ?? [], true)) {
        $opts = ActionResolution::options($s['options'], $sid);
        foreach ($opts as $o) {
            if (($o['action'] ?? '') === 'desarme') { $defSceneId = $sid; break 2; }
        }
    }
}
okU2($defSceneId !== null, "Cena defensiva real identificada no catálogo (#{$defSceneId})");

$refOpt = new ReflectionMethod(PlayMode::class, 'option');
$refOpt->setAccessible(true);
$plansAll = ['protagonismo', 'coletivo', 'evolucao', 'equilibrio'];
foreach (['zagueiro', 'centroavante'] as $testPos) {
    foreach ($plansAll as $plan) {
        $gPm = makePlayingU2($testPos, 35);
        $gPm['active_situation'] = ['id' => $defSceneId, 'key' => Scenes::key($gPm), 'snapshot' => $catalog[$defSceneId]];
        $choices = Game::choices($gPm);
        $picked = $refOpt->invoke(null, $gPm, $plan);
        okU2(isset($choices[$picked]), "[PlayMode {$testPos}/{$plan}] Escolhe alternativa válida em cena defensiva #{$defSceneId}");
    }
}

// Verifica que em cena comportamental 1140, estratégias prudentes (equilibrio/coletivo) NÃO são forçadas a reclamar
foreach (['equilibrio', 'coletivo'] as $plan) {
    $gBeh = makePlayingU2('meia', 35);
    $gBeh['active_situation'] = ['id' => 1140, 'key' => Scenes::key($gBeh)];
    $picked = $refOpt->invoke(null, $gBeh, $plan);
    okU2($picked !== 3, "[PlayMode {$plan}] Não força alternativa de reclamação (1140[3])");
}

echo "\n=======================================================\n";
echo "RESULTADO R10-F05-U2: {$passed} PASS | {$failed} FAIL\n";
echo "=======================================================\n";
exit($failed > 0 ? 1 : 0);
