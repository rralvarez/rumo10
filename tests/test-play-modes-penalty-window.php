<?php
declare(strict_types=1);

/**
 * Suíte determinística R10-F05-QA-PLAYMODES-001:
 * Valida a separação metodológica entre ações de jogo aberto (máximo 3 por posse/janela)
 * e sequências penais (MatchPenalty::SITUATION_REQUEST = 1400, MatchPenalty::SITUATION_KICK = 1401),
 * cobrindo os 8 controles determinísticos obrigatórios e os invariantes do motor real.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

$pass = 0;
$fail = 0;

function okPm(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
    } else {
        $fail++;
        echo "FAIL: {$label}\n";
    }
}

/**
 * Replica exatamente a regra metodológica vigente em tests/play-modes.php.
 *
 * @param list<array<string,mixed>> $attempts
 * @return array{ok:bool,open_play_ok:bool,penalty_ok:bool,open_windows:array<string,int>,penalty_windows:array<string,list<int>>}
 */
function validatePlayModeAttemptWindows(array $attempts): array {
    $windows = [];
    $penaltyWindows = [];
    foreach ($attempts as $attempt) {
        if (($attempt['stage'] ?? '') !== 'partida') {
            continue;
        }
        $window = ($attempt['competition'] ?? 'legacy') . '|' . ($attempt['round'] ?? 1) . '|' . ($attempt['minute'] ?? 0);
        $sid = (int)($attempt['situation'] ?? 0);
        if (in_array($sid, [MatchPenalty::SITUATION_REQUEST, MatchPenalty::SITUATION_KICK], true)) {
            $penaltyWindows[$window][] = $sid;
        } else {
            $windows[$window] = ($windows[$window] ?? 0) + 1;
        }
    }
    $openPlayOk = true;
    foreach ($windows as $count) {
        if ($count > 3) {
            $openPlayOk = false;
            break;
        }
    }
    $validPenaltySequences = [
        [MatchPenalty::SITUATION_REQUEST],
        [MatchPenalty::SITUATION_KICK],
        [MatchPenalty::SITUATION_REQUEST, MatchPenalty::SITUATION_KICK],
    ];
    $penaltyOk = true;
    foreach ($penaltyWindows as $seq) {
        if (!in_array($seq, $validPenaltySequences, true)) {
            $penaltyOk = false;
            break;
        }
    }
    return [
        'ok' => $openPlayOk && $penaltyOk,
        'open_play_ok' => $openPlayOk,
        'penalty_ok' => $penaltyOk,
        'open_windows' => $windows,
        'penalty_windows' => $penaltyWindows,
    ];
}

/**
 * Regra legada (anterior à correção) para comprovar reprodução do falso positivo.
 *
 * @param list<array<string,mixed>> $attempts
 */
function legacyValidatePlayModeAttemptWindows(array $attempts): bool {
    $windows = [];
    foreach ($attempts as $attempt) {
        if (($attempt['stage'] ?? '') === 'partida') {
            $window = ($attempt['competition'] ?? 'legacy') . '|' . ($attempt['round'] ?? 1) . '|' . ($attempt['minute'] ?? 0);
            $windows[$window] = ($windows[$window] ?? 0) + 1;
        }
    }
    foreach ($windows as $count) {
        if ($count > 3) {
            return false;
        }
    }
    return true;
}

function mkAttempt(int $minute, int $sid): array {
    return [
        'stage' => 'partida',
        'competition' => 'legacy',
        'round' => 1,
        'minute' => $minute,
        'situation' => $sid,
    ];
}

function reachMatchOnField(string $position = 'zagueiro'): array {
    $g = Game::command(Game::legacyCreate('QA PlayModes', 'São Paulo', 'SP', $position), 'handicap');
    $g['states']['energia'] = 100;
    $g['states']['confianca_treinador'] = 90;
    for ($i = 0; $i < 20; $i++) {
        if ($g['stage'] === 'partida') {
            $m = $g['matches'][Game::currentIndex($g)];
            if (MatchParticipation::canActOnField($m)) {
                break;
            }
            $g = Game::command($g, 'advance');
        } else {
            $g = Game::command($g, 'choice', ['option' => 0]);
        }
    }
    return $g;
}

echo "=== SUÍTE R10-F05-QA-PLAYMODES-001: CONTROLES DETERMINÍSTICOS DE JANELA E PÊNALTI ===\n";

// -------------------------------------------------------------------------
// CONTROLE 1: Três ações de jogo aberto são aceitas
// -------------------------------------------------------------------------
$c1 = validatePlayModeAttemptWindows([
    mkAttempt(15, 2001),
    mkAttempt(15, 2002),
    mkAttempt(15, 2003),
]);
okPm($c1['ok'] === true && $c1['open_play_ok'] === true && $c1['open_windows']['legacy|1|15'] === 3,
    'C1: Três ações de jogo aberto no mesmo minuto são aceitas');

// -------------------------------------------------------------------------
// CONTROLE 2: Quatro ações de jogo aberto continuam rejeitadas
// -------------------------------------------------------------------------
$c2 = validatePlayModeAttemptWindows([
    mkAttempt(15, 2001),
    mkAttempt(15, 2002),
    mkAttempt(15, 2003),
    mkAttempt(15, 2004),
]);
okPm($c2['ok'] === false && $c2['open_play_ok'] === false && $c2['open_windows']['legacy|1|15'] === 4,
    'C2: Quatro ações de jogo aberto no mesmo minuto continuam rejeitadas');

// -------------------------------------------------------------------------
// CONTROLE 3: Três ações abertas + uma solicitação de pênalti (1400) no mesmo minuto são aceitas
// (e comprova que a regra legada falhava com falso positivo count=4)
// -------------------------------------------------------------------------
$attemptsC3 = [
    mkAttempt(35, 2676),
    mkAttempt(35, 2677),
    mkAttempt(35, 2678),
    mkAttempt(35, MatchPenalty::SITUATION_REQUEST),
];
$c3 = validatePlayModeAttemptWindows($attemptsC3);
okPm(
    legacyValidatePlayModeAttemptWindows($attemptsC3) === false
    && $c3['ok'] === true
    && $c3['open_windows']['legacy|1|35'] === 3
    && $c3['penalty_windows']['legacy|1|35'] === [MatchPenalty::SITUATION_REQUEST],
    'C3: 3 ações abertas + 1 solicitação penal (1400) no mesmo minuto: regra legada falhava (falso positivo); regra corrigida aceita'
);

// -------------------------------------------------------------------------
// CONTROLE 4: Três ações abertas + uma cobrança direta (1401) no mesmo minuto são aceitas
// -------------------------------------------------------------------------
$attemptsC4 = [
    mkAttempt(35, 2676),
    mkAttempt(35, 2677),
    mkAttempt(35, 2678),
    mkAttempt(35, MatchPenalty::SITUATION_KICK),
];
$c4 = validatePlayModeAttemptWindows($attemptsC4);
okPm(
    legacyValidatePlayModeAttemptWindows($attemptsC4) === false
    && $c4['ok'] === true
    && $c4['open_windows']['legacy|1|35'] === 3
    && $c4['penalty_windows']['legacy|1|35'] === [MatchPenalty::SITUATION_KICK],
    'C4: 3 ações abertas + 1 cobrança direta (1401) no mesmo minuto são aceitas'
);

// -------------------------------------------------------------------------
// CONTROLE 5: Solicitação (1400) seguida de cobrança válida (1401) é aceita
// (validado na matriz e no motor real Game::command)
// -------------------------------------------------------------------------
$c5 = validatePlayModeAttemptWindows([
    mkAttempt(35, 2676),
    mkAttempt(35, 2677),
    mkAttempt(35, 2678),
    mkAttempt(35, MatchPenalty::SITUATION_REQUEST),
    mkAttempt(35, MatchPenalty::SITUATION_KICK),
]);
okPm(
    $c5['ok'] === true
    && $c5['open_windows']['legacy|1|35'] === 3
    && $c5['penalty_windows']['legacy|1|35'] === [MatchPenalty::SITUATION_REQUEST, MatchPenalty::SITUATION_KICK],
    'C5A: 3 ações abertas + solicitação (1400) seguida de cobrança (1401) no mesmo minuto são aceitas'
);

// Motor real: 1400 (taking_kick após aceitação) -> 1401 -> resolve ocorrência e avança minuto > M
$g5 = reachMatchOnField('meia');
$idx5 = Game::currentIndex($g5);
$min5 = (int)$g5['matches'][$idx5]['minute'];
$win5 = $min5 . '-' . ($min5 + 15);
$g5['matches'][$idx5]['active_match_penalty'] = [
    'status' => 'taking_kick',
    'victim' => 'companheiro',
    'window' => $win5,
    'context_message' => 'Cobrança autorizada.',
];
$sitKick = Game::situation($g5);
$g5 = Game::command($g5, 'choice', ['option' => 0]);
$m5After = $g5['matches'][$idx5];
okPm(
    ($sitKick['id'] ?? 0) === MatchPenalty::SITUATION_KICK
    && (int)($g5['feedback']['situation'] ?? 0) === MatchPenalty::SITUATION_KICK
    && empty($m5After['active_match_penalty'])
    && in_array($win5, $m5After['resolved_penalties'] ?? [], true)
    && (int)$m5After['minute'] > $min5,
    'C5B (Motor real): Cobrança 1401 resolve ocorrência em resolved_penalties, limpa active_match_penalty e avança minuto > M'
);

// -------------------------------------------------------------------------
// CONTROLE 6: Solicitação (1400) recusada ou respeitada sem cobrança do protagonista é aceita
// (validado na matriz e no motor real Game::command)
// -------------------------------------------------------------------------
$g6 = reachMatchOnField('zagueiro');
$idx6 = Game::currentIndex($g6);
$min6 = (int)$g6['matches'][$idx6]['minute'];
$win6 = $min6 . '-' . ($min6 + 15);
$g6['matches'][$idx6]['active_match_penalty'] = [
    'status' => 'pending_request',
    'victim' => 'companheiro',
    'window' => $win6,
];
$sitReq = Game::situation($g6);
$g6 = Game::command($g6, 'choice', ['option' => 1]); // Respeitar cobrador designado
$m6After = $g6['matches'][$idx6];
$c6 = validatePlayModeAttemptWindows([
    mkAttempt($min6, 2676),
    mkAttempt($min6, 2677),
    mkAttempt($min6, 2678),
    mkAttempt($min6, (int)($g6['feedback']['situation'] ?? 0)),
]);
okPm(
    ($sitReq['id'] ?? 0) === MatchPenalty::SITUATION_REQUEST
    && (int)($g6['feedback']['situation'] ?? 0) === MatchPenalty::SITUATION_REQUEST
    && empty($m6After['active_match_penalty'])
    && in_array($win6, $m6After['resolved_penalties'] ?? [], true)
    && (int)$m6After['minute'] > $min6
    && $c6['ok'] === true,
    'C6 (Motor real): Solicitação 1400 respeitada resolve sem cobrança do protagonista, grava resolved_penalties, avança minuto > M e é aceita'
);

// -------------------------------------------------------------------------
// CONTROLE 7: Interações penais duplicadas indevidamente continuam detectáveis e rejeitadas
// -------------------------------------------------------------------------
$c7a = validatePlayModeAttemptWindows([
    mkAttempt(35, MatchPenalty::SITUATION_REQUEST),
    mkAttempt(35, MatchPenalty::SITUATION_REQUEST),
]);
$c7b = validatePlayModeAttemptWindows([
    mkAttempt(35, MatchPenalty::SITUATION_KICK),
    mkAttempt(35, MatchPenalty::SITUATION_KICK),
]);
$c7c = validatePlayModeAttemptWindows([
    mkAttempt(35, MatchPenalty::SITUATION_KICK),
    mkAttempt(35, MatchPenalty::SITUATION_REQUEST),
]);
$c7d = validatePlayModeAttemptWindows([
    mkAttempt(35, MatchPenalty::SITUATION_REQUEST),
    mkAttempt(35, MatchPenalty::SITUATION_KICK),
    mkAttempt(35, MatchPenalty::SITUATION_KICK),
]);
okPm(
    $c7a['ok'] === false && $c7a['penalty_ok'] === false
    && $c7b['ok'] === false && $c7b['penalty_ok'] === false
    && $c7c['ok'] === false && $c7c['penalty_ok'] === false
    && $c7d['ok'] === false && $c7d['penalty_ok'] === false,
    'C7: Duplicações ou sequências penais inválidas ([1400,1400], [1401,1401], [1401,1400], [1400,1401,1401]) são detectadas e rejeitadas'
);

// -------------------------------------------------------------------------
// CONTROLE 8: A separação não mascara excessos de ações de jogo aberto
// -------------------------------------------------------------------------
$c8a = validatePlayModeAttemptWindows([
    mkAttempt(35, 2676),
    mkAttempt(35, 2677),
    mkAttempt(35, 2678),
    mkAttempt(35, 2679),
    mkAttempt(35, MatchPenalty::SITUATION_REQUEST),
]);
$c8b = validatePlayModeAttemptWindows([
    mkAttempt(35, 2676),
    mkAttempt(35, 2677),
    mkAttempt(35, 2678),
    mkAttempt(35, 2679),
    mkAttempt(35, MatchPenalty::SITUATION_REQUEST),
    mkAttempt(35, MatchPenalty::SITUATION_KICK),
]);
okPm(
    $c8a['ok'] === false && $c8a['open_play_ok'] === false && $c8a['penalty_ok'] === true
    && $c8b['ok'] === false && $c8b['open_play_ok'] === false && $c8b['penalty_ok'] === true,
    'C8: Excesso de 4 ações de jogo aberto continua rejeitado mesmo quando acompanhado de sequência penal válida (1400 ou 1400->1401)'
);

echo "\n=======================================================\n";
echo "RESULTADO R10-F05-QA-PLAYMODES-001: {$pass} PASS | {$fail} FAIL\n";
echo "=======================================================\n";
exit($fail > 0 ? 1 : 0);

