<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

$pass = 0;
$fail = 0;

function r3Check(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "PASS: {$label}\n";
    } else {
        $fail++;
        echo "FAIL: {$label}\n";
    }
}

echo "=== SUÍTE FOCAL R10-F05-HOM-001-R3 (IDEMPOTÊNCIA, NPC SIMULATE E POLÍTICA PROVISÓRIA) ===\n";

// =========================================================================
// 1. Partida NÃO finalizada não consome suspensões nem marca processada
// =========================================================================
$gUnf = Game::legacyCreate('Rafael Lima', 'São Paulo', 'SP', 'volante');
$gUnf['club'] = 'São Caetano-SP';
$gUnf['competition_id'] = 'sp-a4';
$gUnf['disciplinary']['sp-a4'] = [
    'yellow_accumulated' => 0,
    'pending_suspension' => 1,
    'suspension_reason' => 'Cartão vermelho direto (1 partida)',
    'suspensions_served' => 0,
    'regulatory_status' => 'suspended',
];
$gUnf['collective_disciplinary']['sp-a4']['São Caetano-SP']['mate-1'] = [
    'athlete_name' => 'Diego Souza',
    'yellow_accumulated' => 0,
    'pending_suspension' => 1,
    'suspension_reason' => 'Cartão vermelho direto (1 partida)',
    'suspensions_served' => 0,
    'regulatory_status' => 'suspended',
];

$mUnf = [
    'competition' => 'sp-a4',
    'home' => 'São Caetano-SP',
    'away' => 'Santo André-SP',
    'status' => 'em_andamento',
    'participation_state' => MatchParticipation::STATE_SUSPENDED,
    'stats' => Schedule::stats(),
    'suspended_collective_athletes' => [
        'home' => [['athlete_id' => 'mate-1', 'athlete_name' => 'Diego Souza']],
        'away' => [],
    ],
    'disciplinary_events' => [[
        'id' => 'unf-ev-1', 'occurrence_key' => 'unf-ev-1', 'minute' => 22,
        'side' => 'away', 'actor' => 'opponent', 'actor_slot' => 'A1',
        'athlete_id' => 'opp-1', 'athlete_name' => 'Carlos Eduardo',
        'card' => 'direct_red', 'on_field' => true, 'is_foul' => true,
    ]],
];

MatchDiscipline::processMatchEnd($gUnf, $mUnf);
r3Check(
    (int)$gUnf['disciplinary']['sp-a4']['pending_suspension'] === 1
    && (int)$gUnf['collective_disciplinary']['sp-a4']['São Caetano-SP']['mate-1']['pending_suspension'] === 1
    && empty($gUnf['collective_disciplinary']['sp-a4']['Santo André-SP']['opp-1'])
    && empty($mUnf['disciplinary_processed'])
    && empty($mUnf['collective_disciplinary_processed']),
    'R3-2.1: Partida não finalizada não consome suspensões, não aplica punições e não marca processada'
);

// Ao finalizar validamente, cumpre exatamente 1 vez e permanece idempotente em reprocessamento
$mUnf['status'] = 'finalizada';
MatchDiscipline::processMatchEnd($gUnf, $mUnf);
MatchDiscipline::processMatchEnd($gUnf, $mUnf);
r3Check(
    (int)$gUnf['disciplinary']['sp-a4']['pending_suspension'] === 0
    && (int)$gUnf['disciplinary']['sp-a4']['suspensions_served'] === 1
    && (int)$gUnf['collective_disciplinary']['sp-a4']['São Caetano-SP']['mate-1']['pending_suspension'] === 0
    && (int)$gUnf['collective_disciplinary']['sp-a4']['São Caetano-SP']['mate-1']['suspensions_served'] === 1
    && (int)($gUnf['collective_disciplinary']['sp-a4']['Santo André-SP']['opp-1']['pending_suspension'] ?? 0) === 1
    && !empty($mUnf['disciplinary_processed'])
    && !empty($mUnf['collective_disciplinary_processed']),
    'R3-2.2: Finalização válida cumpre suspensão exatamente 1 vez e aplica punição coletiva sem duplicidade'
);

// =========================================================================
// 2. Conflito disciplinar do protagonista + reprocessamento + resolução posterior
// =========================================================================
$gConf = Game::legacyCreate('Gabriel Rocha', 'Belo Horizonte', 'MG', 'zagueiro');
$gConf['club'] = 'São Caetano-SP';
$gConf['competition_id'] = 'sp-a4';
$gConf['collective_disciplinary']['sp-a4']['São Caetano-SP']['mate-sus'] = [
    'athlete_name' => 'Bruno Henrique',
    'yellow_accumulated' => 0,
    'pending_suspension' => 2,
    'suspension_reason' => 'Punição prévia (2 partidas)',
    'suspensions_served' => 0,
    'regulatory_status' => 'suspended',
];

// Conflito de subtipo no protagonista: direct_red=1 e second_yellow=1 simultaneamente -> classifyExpulsion() === 'conflict'
$mConf = [
    'competition' => 'sp-a4',
    'home' => 'São Caetano-SP',
    'away' => 'Santo André-SP',
    'status' => 'finalizada',
    'participation_state' => MatchParticipation::STATE_SENT_OFF,
    'red_card_minute' => 60,
    'stats' => array_merge(Schedule::stats(), [
        'yellow_cards' => 2,
        'second_yellow' => 1,
        'direct_red' => 1,
        'red_cards' => 1,
        'cards' => 2,
    ]),
    'suspended_collective_athletes' => [
        'home' => [['athlete_id' => 'mate-sus', 'athlete_name' => 'Bruno Henrique']],
        'away' => [],
    ],
    'disciplinary_events' => [
        [
            'id' => 'c-y1', 'occurrence_key' => 'c-y1', 'minute' => 18,
            'side' => 'home', 'actor' => 'teammate', 'actor_slot' => 'H2',
            'athlete_id' => 'mate-y', 'athlete_name' => 'Lucas Silva',
            'card' => 'yellow', 'on_field' => true, 'is_foul' => true,
        ],
        [
            'id' => 'c-dr1', 'occurrence_key' => 'c-dr1', 'minute' => 54,
            'side' => 'away', 'actor' => 'opponent', 'actor_slot' => 'A3',
            'athlete_id' => 'opp-dr', 'athlete_name' => 'Matheus Costa',
            'card' => 'direct_red', 'on_field' => true, 'is_foul' => true,
        ],
    ],
    'log' => [],
];

// 1ª execução com conflito
MatchDiscipline::processMatchEnd($gConf, $mConf);
// 2ª e 3ª execuções ainda com conflito (reprocessamento)
MatchDiscipline::processMatchEnd($gConf, $mConf);
MatchDiscipline::processMatchEnd($gConf, $mConf);

r3Check(
    empty($mConf['disciplinary_processed'])
    && !empty($mConf['collective_disciplinary_processed'])
    && (int)$gConf['disciplinary']['sp-a4']['pending_suspension'] === 0
    && (int)$gConf['collective_disciplinary']['sp-a4']['São Caetano-SP']['mate-sus']['pending_suspension'] === 1
    && (int)$gConf['collective_disciplinary']['sp-a4']['São Caetano-SP']['mate-sus']['suspensions_served'] === 1
    && (int)$gConf['collective_disciplinary']['sp-a4']['São Caetano-SP']['mate-y']['yellow_accumulated'] === 1
    && (int)$gConf['collective_disciplinary']['sp-a4']['Santo André-SP']['opp-dr']['pending_suspension'] === 1,
    'R3-2.3: Reprocessamento com conflito do protagonista não duplica cartões, suspensões nem descontos coletivos'
);

// Resolução posterior do conflito do protagonista (era segundo amarelo, não vermelho direto)
$mConf['stats']['direct_red'] = 0;
MatchDiscipline::processMatchEnd($gConf, $mConf);
MatchDiscipline::processMatchEnd($gConf, $mConf); // reload pós-resolução

r3Check(
    !empty($mConf['disciplinary_processed'])
    && (int)$gConf['disciplinary']['sp-a4']['pending_suspension'] === 1
    && ($gConf['disciplinary']['sp-a4']['regulatory_status'] ?? '') === 'suspended'
    && (int)$gConf['collective_disciplinary']['sp-a4']['São Caetano-SP']['mate-sus']['pending_suspension'] === 1
    && (int)$gConf['collective_disciplinary']['sp-a4']['São Caetano-SP']['mate-sus']['suspensions_served'] === 1
    && (int)$gConf['collective_disciplinary']['sp-a4']['São Caetano-SP']['mate-y']['yellow_accumulated'] === 1
    && (int)$gConf['collective_disciplinary']['sp-a4']['Santo André-SP']['opp-dr']['pending_suspension'] === 1,
    'R3-2.4: Resolução posterior do conflito reconcilia protagonista sem duplicar punições coletivas'
);

// =========================================================================
// 3. Cumprimento de suspensões dos adversários via Competition::simulate() (NPC vs NPC)
// =========================================================================
$gNpc = Game::legacyCreate('Pedro Alves', 'Campinas', 'SP', 'meia');
$gNpc['club'] = 'São Caetano-SP';
$gNpc['competition_id'] = 'sp-a4';
$gNpc['collective_disciplinary']['sp-a4']['Santo André-SP']['opp-a1'] = [
    'athlete_name' => 'Carlos Eduardo',
    'yellow_accumulated' => 0,
    'pending_suspension' => 1,
    'suspension_reason' => 'Cartão vermelho direto (1 partida)',
    'suspensions_served' => 0,
    'regulatory_status' => 'suspended',
];
$gNpc['collective_disciplinary']['sp-a4']['Santo André-SP']['opp-a2'] = [
    'athlete_name' => 'João Victor',
    'yellow_accumulated' => 0,
    'pending_suspension' => 2,
    'suspension_reason' => 'Punição prévia (2 partidas)',
    'suspensions_served' => 0,
    'regulatory_status' => 'suspended',
];

// Partida NPC vs NPC em OUTRA competição NÃO desconta suspensão de sp-a4
$mOtherComp = Schedule::match(2, 'Santo André-SP', 'Água Santa-SP') + ['competition' => 'br-d'];
Competition::simulate($mOtherComp, $gNpc);
r3Check(
    (int)$gNpc['collective_disciplinary']['sp-a4']['Santo André-SP']['opp-a1']['pending_suspension'] === 1
    && (int)$gNpc['collective_disciplinary']['sp-a4']['Santo André-SP']['opp-a2']['pending_suspension'] === 2,
    'R3-3.1: Partida NPC vs NPC de outra competição não desconta suspensão de sp-a4'
);

// Próxima partida válida de Santo André-SP na mesma competição (NPC vs NPC) desconta 1 partida sem gerar eventos individuais
$mNpc1 = Schedule::match(2, 'Santo André-SP', 'Água Santa-SP');
Competition::simulate($mNpc1, $gNpc);
Competition::simulate($mNpc1, $gNpc); // idempotência na própria simulate()
MatchDiscipline::serveSuspensionsForSimulatedMatch($gNpc, $mNpc1); // idempotência em chamada direta
r3Check(
    $mNpc1['status'] === 'finalizada'
    && empty($mNpc1['disciplinary_events'])
    && !MatchDiscipline::isCollectiveAthleteSuspended($gNpc, 'sp-a4', 'Santo André-SP', 'opp-a1')
    && (int)$gNpc['collective_disciplinary']['sp-a4']['Santo André-SP']['opp-a1']['pending_suspension'] === 0
    && (int)$gNpc['collective_disciplinary']['sp-a4']['Santo André-SP']['opp-a1']['suspensions_served'] === 1
    && ($gNpc['collective_disciplinary']['sp-a4']['Santo André-SP']['opp-a1']['regulatory_status'] ?? '') === 'regular'
    && (int)$gNpc['collective_disciplinary']['sp-a4']['Santo André-SP']['opp-a2']['pending_suspension'] === 1
    && (int)$gNpc['collective_disciplinary']['sp-a4']['Santo André-SP']['opp-a2']['suspensions_served'] === 1
    && ($gNpc['collective_disciplinary']['sp-a4']['Santo André-SP']['opp-a2']['regulatory_status'] ?? '') === 'suspended',
    'R3-3.2: Partida NPC vs NPC via Competition::simulate() desconta 1 partida de suspensão sem novos eventos individuais e com idempotência'
);

// Partida NPC não finalizada não desconta suspensão
$mNpcPending = Schedule::match(3, 'Água Santa-SP', 'Santo André-SP');
MatchDiscipline::serveSuspensionsForSimulatedMatch($gNpc, $mNpcPending);
r3Check(
    (int)$gNpc['collective_disciplinary']['sp-a4']['Santo André-SP']['opp-a2']['pending_suspension'] === 1
    && empty($mNpcPending['collective_suspensions_served_processed']),
    'R3-3.3: Partida NPC não finalizada não desconta suspensão nem marca processada'
);

// =========================================================================
// 4. Política universal provisória uniforme + preservação de regulamentos específicos
// =========================================================================
$origCatalog = Competition::catalog();
$mockCatalog = $origCatalog;
$mockCatalog['sp-a4']['disciplinary'] = [
    'policy_version' => 'fpf-oficial-futuro-v1',
    'yellow_suspension_threshold' => 5,
    'yellow_accumulation_suspension' => 2,
    'second_yellow_suspension' => 2,
    'direct_red_suspension' => 3,
];
Competition::referenceScope($mockCatalog, static function (): void {
    $activeRules = MatchDiscipline::competitionRules('sp-a4');
    $preservedSpecific = MatchDiscipline::specificCompetitionRules('sp-a4');

    r3Check(
        MatchDiscipline::PROVISIONAL_POLICY_ACTIVE === true
        && ($activeRules['policy_origin'] ?? '') === 'provisional_universal_game_policy'
        && (int)($activeRules['yellow_suspension_threshold'] ?? 0) === 3
        && (int)($activeRules['second_yellow_suspension'] ?? 0) === 1
        && (int)($activeRules['direct_red_suspension'] ?? 0) === 1,
        'R3-4.1: Política universal provisória (3 amarelos / 2º amarelo / vermelho direto = 1 partida) aplicada uniformemente mesmo havendo regra específica cadastrada'
    );
    r3Check(
        is_array($preservedSpecific)
        && ($preservedSpecific['policy_origin'] ?? '') === 'competition_specific_official'
        && (int)($preservedSpecific['yellow_suspension_threshold'] ?? 0) === 5
        && (int)($preservedSpecific['direct_red_suspension'] ?? 0) === 3,
        'R3-4.2: Regulamento específico existente permanece preservado para futura utilização sem ser ativado indevidamente'
    );

    // Não reduzir nem apagar punições anteriormente registradas (ex.: pending_suspension=2 já existente)
    $gPrior = Game::legacyCreate('Lucas Ferreira', 'São Paulo', 'SP', 'ponta');
    $gPrior['club'] = 'São Caetano-SP';
    $gPrior['competition_id'] = 'sp-a4';
    $gPrior['disciplinary']['sp-a4'] = [
        'yellow_accumulated' => 0,
        'pending_suspension' => 2,
        'suspension_reason' => 'Punição anterior registrada (2 partidas)',
        'suspensions_served' => 0,
        'regulatory_status' => 'suspended',
    ];
    $mPrior = [
        'competition' => 'sp-a4',
        'home' => 'São Caetano-SP',
        'away' => 'Santo André-SP',
        'status' => 'finalizada',
        'participation_state' => MatchParticipation::STATE_SENT_OFF,
        'red_card_minute' => 70,
        'stats' => array_merge(Schedule::stats(), ['direct_red' => 1, 'red_cards' => 1, 'cards' => 1]),
    ];
    MatchDiscipline::processMatchEnd($gPrior, $mPrior);
    r3Check(
        (int)$gPrior['disciplinary']['sp-a4']['pending_suspension'] >= 2,
        'R3-4.3: Política provisória não reduz nem apaga punição anteriormente registrada'
    );
});

// =========================================================================
// 5. R3-PROP-001: Propagação completeWorld() -> finish() -> simulate()
//    com identificador efetivo da competição, cumprimento único e isolamento
// =========================================================================
$gProp = Game::legacyCreate('Matheus Braga', 'São Paulo', 'SP', 'volante');
$gProp['competition_id'] = 'br-d'; // competição ativa distinta da finalizada
$tSp = Competition::tournament('sp-a4');
$targetClub = (string)$tSp['teams'][0];
$clubMatchIdx = null;
foreach ($tSp['matches'] as $idx => &$tm) {
    if ($clubMatchIdx === null && ($tm['home'] === $targetClub || $tm['away'] === $targetClub)) {
        $clubMatchIdx = $idx;
        continue; // deixa exatamente 1 partida pendente para $targetClub na fase atual
    }
    $tm['hg'] = 1;
    $tm['ag'] = 0;
    $tm['status'] = 'finalizada';
    $tm['minute'] = 90;
}
unset($tm);

$gProp['collective_disciplinary']['sp-a4'][$targetClub]['prop-a1'] = [
    'athlete_name' => 'Eduardo Santos',
    'yellow_accumulated' => 0,
    'pending_suspension' => 1,
    'suspension_reason' => 'Cartão vermelho direto (1 partida)',
    'suspensions_served' => 0,
    'regulatory_status' => 'suspended',
];
$gProp['collective_disciplinary']['br-d'][$targetClub]['prop-a1'] = [
    'athlete_name' => 'Eduardo Santos',
    'yellow_accumulated' => 0,
    'pending_suspension' => 1,
    'suspension_reason' => 'Cartão vermelho direto (1 partida)',
    'suspensions_served' => 0,
    'regulatory_status' => 'suspended',
];

Competition::finish($tSp, $gProp);
Competition::finish($tSp, $gProp); // reexecução idempotente

r3Check(
    !empty($tSp['done'])
    && (int)$gProp['collective_disciplinary']['sp-a4'][$targetClub]['prop-a1']['pending_suspension'] === 0
    && (int)$gProp['collective_disciplinary']['sp-a4'][$targetClub]['prop-a1']['suspensions_served'] === 1
    && ($gProp['collective_disciplinary']['sp-a4'][$targetClub]['prop-a1']['regulatory_status'] ?? '') === 'regular'
    && (int)$gProp['collective_disciplinary']['br-d'][$targetClub]['prop-a1']['pending_suspension'] === 1
    && (int)$gProp['collective_disciplinary']['br-d'][$targetClub]['prop-a1']['suspensions_served'] === 0,
    'R3-PROP-001.1: Competition::finish($t, $g) propaga cumprimento único ao $g original usando $t[id] e isola competição ativa'
);

// Fluxo completo via Competition::completeWorld($g)
$tWorldSp = Competition::tournament('sp-a4');
$worldClub = (string)$tWorldSp['teams'][0];
$gWorld = Game::create('Lucas Moura', 'São Paulo', 'SP', 'meia', $worldClub, 'normal');
$gWorld['competition_id'] = 'br-d';
// Deixa 'br-d' já concluída e 'sp-a4' com partidas pendentes do clube $worldClub
$tWorldBrd = Competition::tournament('br-d', $gWorld['memberships']['br-d'] ?? null);
Competition::finish($tWorldBrd); // já concluída antes de completeWorld()
$gWorld['competitions']['sp-a4'] = $tWorldSp;
$gWorld['competitions']['br-d'] = $tWorldBrd;
$gWorld['collective_disciplinary']['sp-a4'][$worldClub]['world-sp-1'] = [
    'athlete_name' => 'Thiago Mendes',
    'yellow_accumulated' => 0,
    'pending_suspension' => 1,
    'suspension_reason' => 'Cartão vermelho direto (1 partida)',
    'suspensions_served' => 0,
    'regulatory_status' => 'suspended',
];
$gWorld['collective_disciplinary']['br-d'][$worldClub]['world-brd-1'] = [
    'athlete_name' => 'Thiago Mendes',
    'yellow_accumulated' => 0,
    'pending_suspension' => 1,
    'suspension_reason' => 'Cartão vermelho direto (1 partida)',
    'suspensions_served' => 0,
    'regulatory_status' => 'suspended',
];

Competition::completeWorld($gWorld);
Competition::finish($gWorld['competitions']['sp-a4'], $gWorld); // reexecução idempotente

r3Check(
    !empty($gWorld['competitions']['sp-a4']['done'])
    && (int)$gWorld['collective_disciplinary']['sp-a4'][$worldClub]['world-sp-1']['pending_suspension'] === 0
    && (int)$gWorld['collective_disciplinary']['sp-a4'][$worldClub]['world-sp-1']['suspensions_served'] === 1
    && ($gWorld['collective_disciplinary']['sp-a4'][$worldClub]['world-sp-1']['regulatory_status'] ?? '') === 'regular'
    && (int)$gWorld['collective_disciplinary']['br-d'][$worldClub]['world-brd-1']['pending_suspension'] === 1
    && (int)$gWorld['collective_disciplinary']['br-d'][$worldClub]['world-brd-1']['suspensions_served'] === 0,
    'R3-PROP-001.2: Competition::completeWorld($g) -> finish() -> simulate() persiste cumprimento único em sp-a4 sem afetar competição ativa br-d'
);

echo "\n=======================================================\n";
echo "RESULTADO R10-F05-HOM-001-R3: {$pass} PASS | {$fail} FAIL\n";
echo "=======================================================\n";
exit($fail > 0 ? 1 : 0);
