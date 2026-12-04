<?php
declare(strict_types=1);

/**
 * R10-F05-HOM-001 | Teste focal de exposição dos eventos disciplinares.
 * Valida: log de amarelos coletivos, exposição durante a partida e pós-jogo,
 * identidade real do protagonista (sem fabricar nomes coletivos), coerência
 * Normal / Rápido / Expresso, ausência de duplicidade e recarregamento.
 */

require dirname(__DIR__) . '/app/bootstrap.php';

$pass = 0;
$fail = 0;

function homCheck(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "PASS: {$label}\n";
    } else {
        $fail++;
        echo "FAIL: {$label}\n";
    }
}

function captureHtml(callable $fn): string {
    ob_start();
    $fn();
    return (string)ob_get_clean();
}

// 1. Amarelos coletivos passam a ser registrados em $m['log'] de forma idempotente (sem duplicidade)
$yellowLogged = false;
$yellowIdempotent = true;
for ($attempt = 0; $attempt < 10; $attempt++) {
    $g = Game::legacyCreate('Lucas Mendes', 'São Paulo', 'SP', 'meia');
    $g['club'] = 'São Caetano-SP';
    $m = [
        'home' => 'São Caetano-SP',
        'away' => 'Santo André-SP',
        'hg' => 1,
        'ag' => 0,
        'minute' => 0,
        'status' => 'em_andamento',
        'lineup' => 'titular',
        'entry' => 0,
        'exit' => 90,
        'participation_state' => MatchParticipation::STATE_ON_FIELD,
        'stats' => Schedule::stats(),
        'log' => [],
    ];
    MatchDiscipline::simulateSegmentCollectiveDiscipline($g, $m, 0, 90);
    $logBefore = count($m['log']);
    // Reexecução idempotente da mesma janela não pode duplicar log nem eventos
    MatchDiscipline::simulateSegmentCollectiveDiscipline($g, $m, 0, 90);
    if (count($m['log']) !== $logBefore) {
        $yellowIdempotent = false;
    }
    $yellowEvents = array_values(array_filter(
        $m['disciplinary_events'] ?? [],
        static fn(array $e): bool => ($e['card'] ?? null) === 'yellow' && ($e['actor'] ?? '') !== 'protagonist'
    ));
    $yellowLogs = array_values(array_filter(
        $m['log'],
        static fn(array $l): bool => ($l['source'] ?? '') === 'collective_discipline' && str_contains((string)($l['text'] ?? ''), 'Cartão amarelo!')
    ));
    if (count($yellowEvents) > 0) {
        $yellowLogged = (count($yellowLogs) === count($yellowEvents));
        break;
    }
}
homCheck($yellowLogged, 'Amarelos coletivos são registrados em $m[\'log\'] na exata cardinalidade de disciplinary_events');
homCheck($yellowIdempotent, 'Reavaliação idempotente do segmento não duplica logs nem eventos disciplinares');

// 2. Formatação e feed disciplinar: protagonista (nome real), companheiro, adversário, falta e fora de campo
$gDisp = Game::legacyCreate('Rafael Costa', 'Curitiba', 'PR', 'volante');
$gDisp['club'] = 'São Caetano-SP';
$gDisp['stage'] = 'partida';
$mDisp = [
    'round' => 1,
    'home' => 'São Caetano-SP',
    'away' => 'Santo André-SP',
    'hg' => 2,
    'ag' => 1,
    'minute' => 60,
    'status' => 'em_andamento',
    'lineup' => 'titular',
    'entry' => 0,
    'exit' => 90,
    'participation_state' => MatchParticipation::STATE_ON_FIELD,
    'stats' => array_merge(Schedule::stats(), ['fouls' => 2, 'yellow_cards' => 1, 'cards' => 1]),
    'home_yellow' => 2,
    'away_yellow' => 1,
    'home_red' => 0,
    'away_red' => 1,
    'disciplinary_events' => [
        ['id' => 'e1', 'occurrence_key' => 'k1', 'minute' => 18, 'side' => 'home', 'actor' => 'protagonist', 'card' => null, 'is_foul' => true, 'on_field' => true],
        ['id' => 'e2', 'occurrence_key' => 'k2', 'minute' => 27, 'side' => 'home', 'actor' => 'protagonist', 'card' => 'yellow', 'is_foul' => true, 'on_field' => true],
        ['id' => 'e2', 'occurrence_key' => 'k2', 'minute' => 27, 'side' => 'home', 'actor' => 'protagonist', 'card' => 'yellow', 'is_foul' => true, 'on_field' => true], // duplicata proposital
        ['id' => 'e3', 'occurrence_key' => 'k3', 'minute' => 35, 'side' => 'home', 'actor' => 'teammate', 'card' => 'yellow', 'is_foul' => true, 'on_field' => true],
        ['id' => 'e4', 'occurrence_key' => 'k4', 'minute' => 44, 'side' => 'away', 'actor' => 'opponent', 'card' => 'yellow', 'is_foul' => true, 'on_field' => true],
        ['id' => 'e5', 'occurrence_key' => 'k5', 'minute' => 52, 'side' => 'away', 'actor' => 'opponent', 'card' => 'direct_red', 'is_foul' => true, 'on_field' => true],
        ['id' => 'e6', 'occurrence_key' => 'k6', 'minute' => 58, 'side' => 'home', 'actor' => 'protagonist', 'card' => 'yellow', 'is_foul' => false, 'on_field' => false],
    ],
    'log' => [
        ['minute' => 35, 'text' => 'Cartão amarelo! Um jogador de São Caetano-SP comete falta e é advertido pela arbitragem.', 'source' => 'collective_discipline'],
        ['minute' => 52, 'text' => 'Cartão vermelho direto! Um jogador de Santo André-SP é expulso da partida.', 'source' => 'collective_discipline'],
    ],
];

$formatted = Presentation::formatDisciplinaryEvents($gDisp, $mDisp);
homCheck(count($formatted) === 6, 'Deduplicação por id/occurrence_key preserva exatamente 6 eventos reais');
homCheck(
    str_contains($formatted[0]['text'], 'Falta cometida') && str_contains($formatted[0]['text'], 'Rafael Costa'),
    'Falta do protagonista exibe identidade real do jogador e equipe'
);
homCheck(
    str_contains($formatted[1]['text'], 'Cartão amarelo') && str_contains($formatted[1]['text'], 'Rafael Costa'),
    'Amarelo do protagonista exibe nome real do jogador'
);
homCheck(
    str_contains($formatted[2]['text'], 'Cartão amarelo') && str_contains($formatted[2]['text'], 'Companheiro') && str_contains($formatted[2]['text'], 'São Caetano'),
    'Amarelo de companheiro exibe equipe e papel sem fabricar nome fictício'
);
homCheck(
    str_contains($formatted[4]['text'], 'Cartão vermelho direto') && str_contains($formatted[4]['text'], 'Adversário') && str_contains($formatted[4]['text'], 'Santo André'),
    'Vermelho de adversário exibe equipe, minuto e papel sem fabricar nome fictício'
);
homCheck(
    str_contains($formatted[5]['text'], '(fora de campo)'),
    'Sanção fora de campo preserva distinção explícita'
);

$liveScoreHtml = captureHtml(static fn() => Presentation::score($gDisp, $mDisp));
$liveFeedHtml = captureHtml(static fn() => Presentation::matchDisciplineFeed($gDisp, $mDisp, true));
homCheck(
    str_contains($liveScoreHtml, 'data-stat="fouls"') && str_contains($liveScoreHtml, 'data-stat="yellow_cards"'),
    'Placar ao vivo exibe indicadores de faltas e cartões do protagonista quando ocorridos'
);
homCheck(
    str_contains($liveFeedHtml, 'data-discipline-feed="true"') && str_contains($liveFeedHtml, '35′') && str_contains($liveFeedHtml, '52′') && str_contains($liveFeedHtml, 'Rafael Costa'),
    'Feed disciplinar durante a partida exibe faltas e cartões com minuto, equipe e atleta'
);

// 3. Persistência JSON e recarregamento idêntico sem duplicidade
$serialized = json_encode(['g' => $gDisp, 'm' => $mDisp], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
$reloaded = json_decode($serialized, true, 512, JSON_THROW_ON_ERROR);
$reloadedFeedHtml = captureHtml(static fn() => Presentation::matchDisciplineFeed($reloaded['g'], $reloaded['m'], true));
homCheck($reloadedFeedHtml === $liveFeedHtml, 'Persistência e recarregamento preservam feed disciplinar idêntico sem duplicidade');

// 4. Coerência nos modos Rápido e Expresso (PlayMode::simulate + PlayMode::report)
foreach (['rapido', 'expresso'] as $mode) {
    $gm = Game::legacyCreate('Bruno Alves', 'Santos', 'SP', 'meia');
    $gm = Competition::attach($gm, 'São Caetano-SP');
    $gm['play_mode'] = $mode;
    $gm['stage'] = 'treino';
    $gm = PlayMode::simulate($gm, 'equilibrio');
    $matches = $gm['pace_report']['matches'] ?? [];
    $hasDiscInPace = false;
    foreach ($matches as $pm) {
        if (!empty($pm['disciplinary_events']) && (int)($pm['home_yellow'] ?? 0) + (int)($pm['away_yellow'] ?? 0) > 0) {
            $hasDiscInPace = true;
            break;
        }
    }
    $reportHtml = captureHtml(static fn() => PlayMode::report($gm));
    homCheck(
        $matches !== [] && $hasDiscInPace,
        "Modo {$mode}: pace_report preserva disciplinary_events e contadores coletivos reais"
    );
    homCheck(
        str_contains($reportHtml, 'data-discipline-highlight=') && str_contains($reportHtml, 'Cartão amarelo'),
        "Modo {$mode}: PlayMode::report expõe os cartões efetivamente ocorridos nos destaques"
    );
}

echo "\n=======================================================\n";
echo "RESULTADO R10-F05-HOM-001: {$pass} PASS | {$fail} FAIL\n";
echo "=======================================================\n";
exit($fail === 0 ? 0 : 1);
