<?php
declare(strict_types=1);

/**
 * Gestão de Participação do Protagonista na Partida
 * Estados canônicos: STARTING, ON_BENCH, ON_FIELD, SUBSTITUTED_OUT, SENT_OFF, FULL_TIME, NOT_SELECTED, SUSPENDED.
 */
final class MatchParticipation {
    public const STATE_STARTING = 'STARTING';
    public const STATE_ON_BENCH = 'ON_BENCH';
    public const STATE_ON_FIELD = 'ON_FIELD';
    public const STATE_SUBSTITUTED_OUT = 'SUBSTITUTED_OUT';
    public const STATE_SENT_OFF = 'SENT_OFF';
    public const STATE_FULL_TIME = 'FULL_TIME';
    public const STATE_NOT_SELECTED = 'NOT_SELECTED';
    public const STATE_SUSPENDED = 'SUSPENDED';
    public const MAX_VALID_MINUTE = 105;

    /**
     * Determina a condição inicial no pré-jogo
     */
    public static function prepare(array &$m, array &$g, array $s): void {
        $cid = $m['competition'] ?? ($g['competition_id'] ?? 'legacy');
        $status = class_exists('SquadStatus') ? SquadStatus::revalidateBeforeMatch($m, $g) : null;
        $suspended = ($status !== null)
            ? ($status['decision'] === SquadStatus::DECISION_SUSPENDED)
            : (class_exists('MatchDiscipline') && MatchDiscipline::isSuspended($g, $cid));

        if ($suspended) {
            $m['lineup'] = 'suspenso';
            $m['participation_state'] = self::STATE_SUSPENDED;
            $m['entry'] = 90;
            $m['exit'] = 90;
            $m['suspension_reason'] = MatchDiscipline::suspensionReason($g, $cid);
            $m['log'][] = ['minute' => 0, 'text' => 'Você está suspenso nesta competição e não poderá atuar nesta partida.'];
            return;
        }

        $absent = ($status !== null)
            ? ($status['decision'] === SquadStatus::DECISION_NOT_SELECTED)
            : ($g['states']['energia'] < 15 || $g['states']['risco_lesao'] > 85);
        if ($absent) {
            $m['lineup'] = 'não relacionado';
            $m['participation_state'] = self::STATE_NOT_SELECTED;
            $m['entry'] = 90;
            $m['exit'] = 90;
            $m['log'][] = ['minute' => 0, 'text' => 'Você não foi relacionado para esta partida.'];
            return;
        }

        $bench = ($status !== null)
            ? ($status['decision'] === SquadStatus::DECISION_BENCH)
            : ($s['bench'] ?? ($s['id'] === 6));
        if ($bench) {
            $m['lineup'] = 'reserva';
            $m['participation_state'] = self::STATE_ON_BENCH;
            $plan = self::planBenchParticipation($g, $status);
            if ($plan['enters']) {
                // Entrada orgânica no 2º tempo (60', 70' ou 80')
                $m['entry'] = $plan['entry'];
                $m['exit'] = 90;
            } else {
                // Permanece no banco o jogo todo (unused sub)
                $m['entry'] = 90;
                $m['exit'] = 90;
            }
        } else {
            $m['lineup'] = 'titular';
            $m['participation_state'] = self::STATE_STARTING;
            $m['entry'] = 0;
            $m['exit'] = 90;
        }
    }

    /**
     * Planeja entrada e minuto-alvo de reserva conforme SquadStatus, condição física e posição.
     *
     * @return array{enters:bool,entry:int}
     */
    private static function planBenchParticipation(array $g, ?array $status): array {
        $subProb = ($status !== null && isset($status['sub_probability']))
            ? (float)$status['sub_probability']
            : 0.80;
        $states = is_array($g['states'] ?? null) ? $g['states'] : [];
        $energia = (int)($states['energia'] ?? $g['energia'] ?? 80);
        $riscoLesao = (int)($states['risco_lesao'] ?? $g['risco_lesao'] ?? 0);
        $pos = (string)($g['pos'] ?? $g['position'] ?? 'MEI');

        if ($energia < 35) {
            $subProb -= 0.22;
        } elseif ($energia < 55) {
            $subProb -= 0.10;
        } elseif ($energia >= 85) {
            $subProb += 0.04;
        }

        if ($riscoLesao >= 75) {
            $subProb -= 0.25;
        } elseif ($riscoLesao >= 55) {
            $subProb -= 0.10;
        }

        if ($pos === 'GOL' || strtolower($pos) === 'goleiro') {
            $subProb -= 0.45;
            $subProb = max(0.05, min(0.35, $subProb));
        } else {
            if (in_array(strtolower($pos), ['ata', 'pon', 'mei', 'atacante', 'ponta', 'meia', 'meia-atacante'], true)) {
                $subProb += 0.03;
            }
            $subProb = max(0.15, min(0.92, $subProb));
        }

        $enters = (random_int(1, 1000) <= (int)round($subProb * 1000));
        if (!$enters) {
            return ['enters' => false, 'entry' => 90];
        }

        // Distribuição calibrada para média ~23' (60'=30', 70'=20', 80'=10')
        if ($energia < 55 || $riscoLesao >= 55) {
            $w60 = 20;
            $w70 = 45;
        } elseif ($subProb >= 0.82 && $energia >= 80 && $riscoLesao < 30) {
            $w60 = 52;
            $w70 = 36;
        } else {
            $w60 = 45;
            $w70 = 40;
        }

        $roll = random_int(1, 100);
        if ($roll <= $w60) {
            $entry = 60;
        } elseif ($roll <= ($w60 + $w70)) {
            $entry = 70;
        } else {
            $entry = 80;
        }

        return ['enters' => true, 'entry' => $entry];
    }

    /**
     * Ajusta entrada do banco durante a partida conforme placar, momento e condição física (idempotente).
     */
    public static function evaluateBenchEntry(array &$m, array $g, int $minute): void {
        if (($m['status'] ?? '') === 'finalizada'
            || ($m['participation_state'] ?? null) !== self::STATE_ON_BENCH
            || !in_array($minute, [60, 70, 80], true)
        ) {
            return;
        }

        $m['evaluated_bench_entries'] = $m['evaluated_bench_entries'] ?? [];
        if (in_array($minute, $m['evaluated_bench_entries'], true)) {
            return;
        }
        $m['evaluated_bench_entries'][] = $minute;

        // C1-P02: preserva entradas previamente comprovadas, evidências formais futuras, conflitos e saídas já registradas
        if (!empty($m['entered_on_field'])
            || !empty($m['participated_on_field'])
            || !empty($m['sub_in_recorded'])
            || self::isSentOff($m)
            || self::hasExitMarker($m)
        ) {
            return;
        }
        $mAtMinute = $m;
        $mAtMinute['minute'] = $minute;
        unset($mAtMinute['participation_state']);
        $entryInfo = self::resolveEntry($mAtMinute);
        if ($entryInfo['status'] !== 'none' || $entryInfo['pending_future'] > 0) {
            return;
        }

        $pos = (string)($g['pos'] ?? $g['position'] ?? 'MEI');
        $posLow = strtolower($pos);
        if ($posLow === 'gol' || $posLow === 'goleiro') {
            return;
        }

        $ownKey = (($m['home'] ?? '') === ($g['club'] ?? '')) ? 'hg' : 'ag';
        $oppKey = ($ownKey === 'hg') ? 'ag' : 'hg';
        $diff = (int)($m[$ownKey] ?? 0) - (int)($m[$oppKey] ?? 0);
        $states = is_array($g['states'] ?? null) ? $g['states'] : [];
        $energia = (int)($states['energia'] ?? $g['energia'] ?? 80);
        $riscoLesao = (int)($states['risco_lesao'] ?? $g['risco_lesao'] ?? 0);
        $plannedEntry = (int)($m['entry'] ?? 90);
        $matchStatus = is_array($m['squad_status'] ?? null) ? $m['squad_status'] : [];
        $subProb = array_key_exists('sub_probability', $matchStatus) && is_numeric($matchStatus['sub_probability'])
            ? (float)$matchStatus['sub_probability']
            : 0.80;
        $subScale = max(0.35, min(1.0, $subProb));

        // Reserva inicialmente não utilizado pode ser acionado em placar desfavorável ou empate tardio
        if ($plannedEntry >= 90 && $energia >= 50 && $riscoLesao < 65 && $minute >= 70) {
            $sparkProb = 0.0;
            if ($diff < 0) {
                $sparkProb = (in_array($posLow, ['ata', 'pon', 'mei', 'atacante', 'ponta', 'meia', 'meia-atacante'], true) ? 0.10 : 0.05) * $subScale;
            } elseif ($diff === 0) {
                $sparkProb = 0.04 * $subScale;
            }
            if ($sparkProb > 0.0 && random_int(1, 1000) <= (int)round($sparkProb * 1000)) {
                $m['entry'] = $minute;
                $m['exit'] = 90;
            }
            return;
        }

        // Reserva com entrada planejada agora pode ser poupado se o time vence com folga e há risco físico
        if ($plannedEntry === $minute && $diff >= 3 && ($riscoLesao >= 65 || $energia < 35)) {
            if (random_int(1, 100) <= 55) {
                $m['entry'] = ($minute < 80) ? ($minute + 10) : 90;
            }
        }
    }

    /**
     * Avalia substituição tática ou por desgaste de titulares entre 60' e 80' (idempotente).
     */
    public static function evaluateStarterSubstitution(array &$m, array &$g, int $minute): void {
        if (($m['status'] ?? '') === 'finalizada'
            || !empty($m['active_match_penalty'])
            || !in_array($minute, [60, 70, 80], true)
            || !self::canActOnField($m)
            || (int)($m['entry'] ?? 0) !== 0
        ) {
            return;
        }

        $m['evaluated_subs'] = $m['evaluated_subs'] ?? [];
        if (in_array($minute, $m['evaluated_subs'], true)) {
            return;
        }
        $m['evaluated_subs'][] = $minute;

        $states = is_array($g['states'] ?? null) ? $g['states'] : [];
        $energia = (int)($states['energia'] ?? $g['energia'] ?? 80);
        $riscoLesao = (int)($states['risco_lesao'] ?? $g['risco_lesao'] ?? 0);
        $pos = (string)($g['pos'] ?? $g['position'] ?? 'MEI');

        if ($pos === 'GOL' || strtolower($pos) === 'goleiro') {
            if ($riscoLesao < 80 || $energia >= 30 || random_int(1, 100) > 4) {
                return;
            }
            $m['log'][] = ['minute' => $minute, 'text' => "{$minute}' | Substituído por desgaste.", 'source' => 'engine'];
            self::recordExit($m, $g, $minute, 'fatigue');
            return;
        }

        $prob = match ($minute) {
            60 => 0.11,
            70 => 0.18,
            default => 0.26,
        };

        $matchStatus = is_array($m['squad_status'] ?? null) ? $m['squad_status'] : [];
        $starterProb = array_key_exists('starter_probability', $matchStatus) && is_numeric($matchStatus['starter_probability'])
            ? (float)$matchStatus['starter_probability']
            : 0.65;
        if ($starterProb >= 0.85) {
            $prob *= 0.65;
        } elseif ($starterProb >= 0.50) {
            $prob *= 1.10;
        } else {
            $prob *= 1.35;
        }

        if ($energia < 35) {
            $prob += 0.28;
        } elseif ($energia < 50) {
            $prob += 0.16;
        } elseif ($energia < 65) {
            $prob += 0.07;
        } elseif ($energia >= 85) {
            $prob -= 0.04;
        }

        if ($riscoLesao >= 75) {
            $prob += 0.22;
        } elseif ($riscoLesao >= 55) {
            $prob += 0.10;
        }

        $st = is_array($m['stats'] ?? null) ? $m['stats'] : [];
        if ((int)($st['yellow_cards'] ?? 0) >= 1) {
            $prob += 0.12;
        }
        if ((int)($st['goals'] ?? 0) >= 1 || (int)($st['assists'] ?? 0) >= 1) {
            $prob -= 0.07;
        } elseif ((int)($st['fouls'] ?? 0) >= 2) {
            $prob += 0.06;
        }

        $ownKey = (($m['home'] ?? '') === ($g['club'] ?? '')) ? 'hg' : 'ag';
        $oppKey = ($ownKey === 'hg') ? 'ag' : 'hg';
        $diff = (int)($m[$ownKey] ?? 0) - (int)($m[$oppKey] ?? 0);
        if ($diff >= 2) {
            $prob += 0.12;
        } elseif ($diff === -1) {
            $prob -= 0.05;
        } elseif ($diff <= -2) {
            $prob += 0.05;
        }

        $prob = max(0.02, min(0.72, $prob));
        if (random_int(1, 1000) > (int)round($prob * 1000)) {
            return;
        }

        $isFatigue = ($energia < 55 || $riscoLesao >= 60);
        $reason = $isFatigue ? 'fatigue' : 'tactical';
        $logText = $isFatigue
            ? "{$minute}' | Substituído por desgaste."
            : "{$minute}' | Você é substituído após participar da partida.";
        $m['log'][] = ['minute' => $minute, 'text' => $logText, 'source' => 'engine'];
        self::recordExit($m, $g, $minute, $reason);
    }

    /**
     * Carrega e mantém em cache estático o mapa positivo de PARES com descritores reais de ramo
     * (rótulo => desfecho => lista de ramos válidos) derivados diretamente de Game::fieldDecision(),
     * Scenes, NarrativeCatalog, SceneConsequences, MatchMomentum e formatos legados reconhecíveis.
     *
     * @return array<string,array<string,list<array{allow_assist:bool,allow_goal:bool,allow_no_goal:bool,allow_late_tackle:bool,allow_disciplinary:bool,requires_late_tackle_for_disciplinary:bool,can_emit_second_yellow:bool,can_emit_direct_red:bool,is_legacy_short:bool}>>>
     */
    private static function knownPlayPrefixCatalog(): array {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $pairs = [];
        $addBranch = static function (
            string $label,
            string $outcome,
            string $action,
            bool $success,
            bool $onBall,
            bool $clearChance = false,
            bool $endSequence = false,
            bool $allowDisciplinaryExtra = false,
            bool $canEmitDirectRed = false,
            bool $isLegacyShort = false
        ) use (&$pairs): void {
            $l = trim($label);
            $o = trim($outcome);
            if ($l === '' || $o === '') {
                return;
            }
            $isLateTackleBranch = ($onBall && $action === 'desarme' && !$success);
            $allowDisciplinary = $allowDisciplinaryExtra || $isLateTackleBranch;
            $branch = [
                'allow_assist' => $onBall && $action === 'passe' && $success && !$endSequence,
                'allow_goal' => $onBall && (($action === 'chute' && $success) || ($clearChance && $action === 'drible' && $success)),
                'allow_no_goal' => $onBall && $action === 'chute' && !$success,
                'allow_late_tackle' => $isLateTackleBranch,
                'allow_disciplinary' => $allowDisciplinary,
                // Em Game::fieldDecision() linha 398-402, late_tackle sempre emite Slot 2 ("Você chega atrasado e comete falta.")
                // antes de invocar recordFoul('late_tackle'). Caminhos simulation/dissent/card_risk e o formato legado curto não exigem Slot 2.
                'requires_late_tackle_for_disciplinary' => !$isLegacyShort && $isLateTackleBranch && !$allowDisciplinaryExtra,
                'can_emit_second_yellow' => $allowDisciplinary,
                'can_emit_direct_red' => $canEmitDirectRed,
                'is_legacy_short' => $isLegacyShort,
            ];
            $pairs[$l][$o][] = $branch;
        };

        // 1. Formatos legados curtos de ação (somente falha de Desarme legado admite vermelho direto e 2º amarelo sem Slot 2)
        foreach (['Passe' => 'passe', 'Chute' => 'chute', 'Drible' => 'drible', 'Desarme' => 'desarme'] as $shortLabel => $shortAction) {
            $legacyRed = ($shortAction === 'desarme');
            $addBranch($shortLabel, 'a intenção deu certo.', $shortAction, true, true, false, false, false, false, true);
            $addBranch($shortLabel, 'a intenção não teve o efeito esperado.', $shortAction, false, true, false, false, false, $legacyRed, true);
            $addBranch($shortLabel, 'falhou.', $shortAction, false, true, false, false, false, $legacyRed, true);
        }

        // 2. Fallback de Game::choices() (sid = 0 -> onBall = true)
        $fallbackActions = [
            'Antecipar e desarmar' => 'desarme',
            'Finalizar no canto' => 'chute',
            'Passar para o companheiro' => 'passe',
            'Avançar no drible' => 'drible',
            'Chutar de longe' => 'chute',
        ];
        foreach ($fallbackActions as $fbLabel => $fbAction) {
            $addBranch($fbLabel, 'a intenção deu certo.', $fbAction, true, true);
            $addBranch($fbLabel, 'a intenção não teve o efeito esperado.', $fbAction, false, true);
        }

        // 3. Pares e ramos exatos de MatchMomentum::situation()
        $momentumDefs = [
            ['Combinar um passe curto', 'passe', true, false, false, 'A combinação mantém a bola e abre espaço à frente.', 'O passe é interceptado e encerra a posse.'],
            ['Avançar com a bola', 'drible', true, false, false, 'Você supera a aproximação e ganha espaço para concluir.', 'O marcador tira a bola e encerra a jogada.'],
            ['Finalizar agora', 'chute', true, false, false, 'Você aproveita o espaço e marca.', 'A finalização não entra.'],
            ['Recuar e reorganizar', 'passe', true, false, true, 'Você encontra o apoio atrás e encerra esta tentativa de avanço.', 'A devolução é cortada e a bola fica com o adversário.'],
            ['Finalizar no canto', 'chute', true, true, false, 'Você coloca a bola no canto, fora do alcance do goleiro.', 'O goleiro fecha o canto e impede sua finalização.'],
            ['Bater de primeira', 'chute', true, true, false, 'Você acerta o chute de primeira e vence o goleiro.', 'Você pega mal na bola e o chute de primeira sai para fora.'],
            ['Tocar para o companheiro livre', 'passe', true, true, false, 'Seu passe encontra o companheiro livre, que finaliza para o gol.', 'O defensor chega antes do companheiro e corta seu passe.'],
            ['Driblar o goleiro', 'drible', true, true, false, 'Você passa pelo goleiro e toca para o gol vazio.', 'O goleiro acompanha seu movimento e tira a bola antes do drible.'],
        ];
        foreach ($momentumDefs as [$lbl, $act, $onBall, $clearChance, $endSeq, $succText, $failText]) {
            $addBranch($lbl, $succText, $act, true, $onBall, $clearChance, $endSeq);
            $addBranch($lbl, $failText, $act, false, $onBall, $clearChance, $endSeq);
        }

        // 4. Catálogo real de Scenes (situations.php, scenes.json e NarrativeCatalog) com ramos exatos
        $failures = [];
        $failuresPath = dirname(__DIR__) . '/database/scene-failures.php';
        if (is_file($failuresPath)) {
            $loaded = require $failuresPath;
            if (is_array($loaded)) {
                $failures = $loaded;
            }
        }

        $defaultSuccessByCode = static function (string $code, string $label): ?string {
            return match ($code) {
                'passe' => $label === 'Pedir a tabela'
                    ? 'Você toca para o companheiro, recebe a devolução e ganha espaço à frente.'
                    : 'Seu passe chega ao companheiro e mantém a jogada em movimento.',
                'chute' => 'Seu chute vence o goleiro.',
                'drible' => 'Você passa pelo marcador e ganha espaço para continuar a jogada.',
                'desarme' => 'Você acerta o tempo do bote e recupera a bola.',
                'tecnica' => 'Você ajusta o toque e mantém o controle da bola durante o exercício.',
                'tatico' => 'Você identifica o ajuste tático e entende como aplicá-lo na movimentação.',
                'posicionamento' => 'Você ocupa o espaço a tempo e mantém a distância necessária.',
                'visao' => 'Você percebe o movimento e identifica a melhor opção antes de decidir.',
                'forca' => 'Você mantém a postura e completa a série de força prevista.',
                'resistencia' => 'Você mantém a intensidade até o fim da atividade.',
                'velocidade' => 'Você coordena as arrancadas e sustenta o ritmo do exercício.',
                'recuperar' => 'Você cuida da recuperação sem forçar o corpo.',
                'apoio' => 'Sua disposição para ajudar é acolhida.',
                'liderar' => 'Você organiza a proposta e deixa claro como pretende ajudar.',
                'disciplina' => 'Você mantém o foco e faz o que combinou.',
                'reclamar' => 'Você é ouvido, mas a reclamação desgasta sua relação com o treinador.',
                'ousar' => 'Tomar a iniciativa aumenta sua confiança.',
                'imprensa' => 'Sua mensagem esclarece sua posição sem ampliar a discussão.',
                'lazer' => 'Você consegue relaxar durante a pausa.',
                'social' => 'Você comunica sua decisão e evita um mal-entendido.',
                default => null,
            };
        };

        $defaultFailureByCode = static function (string $code): ?string {
            return match ($code) {
                'passe' => 'Você erra a direção do passe e a bola não chega ao companheiro.',
                'chute' => 'Você pega mal na bola e o chute sai sem a precisão que precisava.',
                'drible' => 'O marcador acompanha seu movimento e fecha o caminho do drible.',
                'desarme' => 'Você chega atrasado no bote e não consegue tirar a bola do adversário.',
                'tecnica' => 'Você não ajusta o toque na bola e continua errando o movimento.',
                'tatico' => 'Você termina a análise sem entender como aplicar o ajuste na próxima jogada.',
                'posicionamento' => 'Você erra a distância que precisava manter e não consegue ocupar o espaço a tempo.',
                'visao' => 'Você não identifica o detalhe que precisava observar para decidir melhor.',
                'forca' => 'Você perde a postura durante o exercício e não consegue trabalhar a força como planejou.',
                'resistencia' => 'Você se cansa antes de manter a intensidade prevista para a atividade.',
                'velocidade' => 'Você perde o ritmo nas arrancadas e não consegue sustentar a velocidade.',
                'recuperar' => 'Você termina a pausa ainda cansado, sem a sensação de recuperação que buscava.',
                'apoio' => 'Sua tentativa de ajudar não esclarece o que a outra pessoa precisava, e a conversa termina sem resolver isso.',
                'liderar' => 'Você não consegue explicar sua orientação com clareza, e o grupo fica sem saber como seguir.',
                'disciplina' => 'Você se distrai e termina sem organizar o que precisava fazer. Isso abala sua confiança.',
                'imprensa' => 'Sua mensagem dá margem a outra interpretação e não esclarece o que você queria dizer.',
                'lazer' => 'Você continua pensando nos compromissos e não consegue relaxar durante a folga.',
                'ousar' => 'Você se precipita e não consegue executar o que tinha em mente. A tentativa abala sua confiança.',
                'reclamar' => 'A reclamação não muda a situação e a conversa termina mais tensa.',
                'social' => 'Você hesita ao ajustar a movimentação e a marcação fecha o espaço que pretendia usar.',
                default => null,
            };
        };

        if (class_exists('Scenes')) {
            foreach (Scenes::catalog() as $id => $s) {
                if (($s['stage'] ?? '') !== 'partida') {
                    continue;
                }
                $sid = (int)$id;
                if (isset($s['legacy'][2]) && is_array($s['legacy'][2])) {
                    foreach ($s['legacy'][2] as $idx => $o) {
                        $lbl = trim((string)($o[0] ?? ''));
                        if ($lbl === '') {
                            continue;
                        }
                        $action = match ($sid) {
                            7 => ['chute', 'passe', 'drible', 'social'][$idx] ?? 'social',
                            9 => ['drible', 'social', 'social', 'desarme'][$idx] ?? 'social',
                            default => 'social',
                        };
                        $onBall = ($sid === 7);
                        $discSucc = ($sid === 8 && in_array((int)$idx, [0, 2], true));
                        $discFail = $discSucc || ($sid === 7 && (int)$idx === 3);

                        $addBranch($lbl, 'a intenção deu certo.', $action, true, $onBall, false, false, $discSucc);
                        $fail = $failures[$id][$idx] ?? 'a intenção não teve o efeito esperado.';
                        $addBranch($lbl, (string)$fail, $action, false, $onBall, false, false, $discFail);

                        if (class_exists('SceneConsequences')) {
                            $enriched = SceneConsequences::option([
                                'text' => $lbl,
                                'effects' => $o[1] ?? [],
                                'failure_text' => $failures[$id][$idx] ?? null,
                                'action' => $action,
                            ], 'partida', $sid, (int)$idx);
                            $hasCardRisk = !empty($enriched['card_risk']);
                            foreach (['success_text', 'exceptional_text'] as $k) {
                                if (!empty($enriched[$k])) {
                                    $addBranch($lbl, (string)$enriched[$k], $action, true, $onBall, false, false, $discSucc || $hasCardRisk);
                                }
                            }
                            foreach (['failure_text', 'severe_failure_text'] as $k) {
                                if (!empty($enriched[$k])) {
                                    $addBranch($lbl, (string)$enriched[$k], $action, false, $onBall, false, false, $discFail || $hasCardRisk);
                                }
                            }
                        }
                    }
                } elseif (isset($s['options']) && is_array($s['options'])) {
                    foreach ($s['options'] as $idx => $o) {
                        $lbl = trim((string)($o['text'] ?? ''));
                        if ($lbl === '') {
                            continue;
                        }
                        $code = (string)($o['code'] ?? '');
                        $action = (string)($o['action'] ?? (in_array($code, ['passe', 'chute', 'drible', 'desarme'], true) ? $code : 'social'));
                        $onBall = ($sid >= 1100 && $sid <= 1139) || !empty($o['match_event']);
                        $endSeq = !empty($o['end_sequence']);
                        $hasCardRisk = !empty($o['card_risk']);

                        $succ = isset($o['success_text']) ? (string)$o['success_text'] : $defaultSuccessByCode($code, $lbl);
                        $fail = $o['failure_text'] ?? ($failures[$id][$idx] ?? $defaultFailureByCode($code));

                        $enriched = null;
                        $effCardRisk = $hasCardRisk;
                        if ($sid < 2000 && class_exists('SceneConsequences')) {
                            $enriched = SceneConsequences::option([
                                'text' => $lbl,
                                'code' => $code,
                                'action' => $action,
                                'effects' => [],
                                'success_text' => $succ,
                                'failure_text' => $fail,
                            ], 'partida', $sid, (int)$idx);
                            $effCardRisk = $hasCardRisk || !empty($enriched['card_risk']);
                        }

                        if ($succ !== null) {
                            $addBranch($lbl, $succ, $action, true, $onBall, false, $endSeq, $effCardRisk);
                        }
                        if ($fail !== null) {
                            $addBranch($lbl, (string)$fail, $action, false, $onBall, false, $endSeq, $effCardRisk);
                        }
                        if (!empty($o['exceptional_text'])) {
                            $addBranch($lbl, (string)$o['exceptional_text'], $action, true, $onBall, false, $endSeq, $effCardRisk);
                        }
                        if (!empty($o['severe_failure_text'])) {
                            $addBranch($lbl, (string)$o['severe_failure_text'], $action, false, $onBall, false, $endSeq, $effCardRisk);
                        }

                        if ($enriched !== null) {
                            foreach (['success_text', 'exceptional_text'] as $k) {
                                if (!empty($enriched[$k])) {
                                    $addBranch($lbl, (string)$enriched[$k], $action, true, $onBall, false, $endSeq, $effCardRisk);
                                }
                            }
                            foreach (['failure_text', 'severe_failure_text'] as $k) {
                                if (!empty($enriched[$k])) {
                                    $addBranch($lbl, (string)$enriched[$k], $action, false, $onBall, false, $endSeq, $effCardRisk);
                                }
                            }
                        }
                    }
                }
            }
        }

        $cache = $pairs;
        return $cache;
    }

    /**
     * Validação estrutural completa do prefixo composto sem descartar complementos antes da verificação.
     * Ordem estrita:
     * 1. Preserva o texto integral.
     * 2. Identifica rótulo da opção e desfecho-base conhecido para aquele rótulo.
     * 3. Analisa complementos em ordem exata de Game::fieldDecision() (Slot 1: resultado em bola;
     *    Slot 2: falta tardia em desarme; Slot 3: falta/amarelo com preservação do minuto explícito).
     * 4. Valida compatibilidade de todos os complementos contra pelo menos um ramo concreto do par.
     * 5. Retorna os minutos disciplinares embutidos para validação cronológica no chamador.
     *
     * @return array{embedded_minutes:list<int>,has_disciplinary_complement:bool,can_emit_second_yellow:bool,can_emit_direct_red:bool}|null
     */
    private static function parseCompoundPlayPrefix(string $prefixBody, bool $hasLeadMinute): ?array {
        $p = trim($prefixBody);
        if ($p === '' || str_contains($p, '?')) {
            return null;
        }
        $lastChar = substr($p, -1);
        if ($lastChar !== '.' && $lastChar !== '!') {
            return null;
        }

        // Formato histórico legado curto com minuto inicial explícito (ex.: "75' | Disputa dura. Lesão: você deixa o campo.")
        // Restrito a saídas não disciplinares (lesão/desgaste); não autoriza expulsões disciplinares.
        if ($hasLeadMinute && $p === 'Disputa dura.') {
            return [
                'embedded_minutes' => [],
                'has_disciplinary_complement' => false,
                'can_emit_second_yellow' => false,
                'can_emit_direct_red' => false,
            ];
        }

        $pos = strpos($p, ': ');
        if ($pos === false) {
            return null;
        }
        $label = trim(substr($p, 0, $pos));
        $rest = trim(substr($p, $pos + 2));
        if ($label === '' || $rest === '') {
            return null;
        }

        $pairs = self::knownPlayPrefixCatalog();
        if (!isset($pairs[$label])) {
            return null;
        }

        // Identifica desfecho-base exato associado a este rótulo e isola a cauda de complementos sem removê-los antes da validação
        $matchedBranches = null;
        $tail = '';
        $bestLen = -1;
        foreach ($pairs[$label] as $baseOutcome => $branches) {
            $len = strlen($baseOutcome);
            if ($rest === $baseOutcome && $len > $bestLen) {
                $matchedBranches = $branches;
                $tail = '';
                $bestLen = $len;
            } elseif (str_starts_with($rest, $baseOutcome . ' ') && $len > $bestLen) {
                $matchedBranches = $branches;
                $tail = trim(substr($rest, $len));
                $bestLen = $len;
            }
        }

        if ($matchedBranches === null) {
            return null;
        }

        // Analisa complementos da cauda estritamente na ordem real emitida por Game::fieldDecision()
        $hasAssist = false;
        $hasGoal = false;
        $hasNoGoal = false;
        $hasLateTackle = false;
        $hasDisciplinary = false;
        $embeddedMinutes = [];
        $cursor = $tail;

        // Slot 1: no máximo um complemento de conclusão em bola (mutuamente exclusivos)
        if ($cursor !== '') {
            if ($cursor === 'O companheiro marca: assistência!' || str_starts_with($cursor, 'O companheiro marca: assistência! ')) {
                $hasAssist = true;
                $cursor = trim(substr($cursor, strlen('O companheiro marca: assistência!')));
            } elseif ($cursor === 'Gol do seu jogador!' || str_starts_with($cursor, 'Gol do seu jogador! ')) {
                $hasGoal = true;
                $cursor = trim(substr($cursor, strlen('Gol do seu jogador!')));
            } elseif ($cursor === 'A bola não entrou.' || str_starts_with($cursor, 'A bola não entrou. ')) {
                $hasNoGoal = true;
                $cursor = trim(substr($cursor, strlen('A bola não entrou.')));
            }
        }

        // Slot 2: falta tardia em desarme (estritamente após Slot 1, no máximo uma ocorrência)
        if ($cursor !== '') {
            if ($cursor === 'Você chega atrasado e comete falta.' || str_starts_with($cursor, 'Você chega atrasado e comete falta. ')) {
                $hasLateTackle = true;
                $cursor = trim(substr($cursor, strlen('Você chega atrasado e comete falta.')));
            }
        }

        // Slot 3: complemento disciplinar não expulsivo com minuto preservado (estritamente no fim do prefixo)
        if ($cursor !== '') {
            if (preg_match('/^(\d{1,3})\s*[\'\x{2032}]\s*\|\s*(?:Falta marcada contra você\.|Cartão amarelo! Você foi advertido pela arbitragem\.)$/u', $cursor, $dm) === 1) {
                $hasDisciplinary = true;
                $embeddedMinutes[] = (int)$dm[1];
                $cursor = '';
            }
        }

        // Qualquer sobra (complemento duplicado, fora de ordem ou texto arbitrário adicional) invalida a linha
        if ($cursor !== '') {
            return null;
        }

        // Valida a combinação completa contra pelo menos um ramo concreto deste par (rótulo, desfecho)
        $branchValid = false;
        $canEmitSecondYellow = false;
        $canEmitDirectRed = false;
        foreach ($matchedBranches as $b) {
            if ($hasAssist && !$b['allow_assist']) {
                continue;
            }
            if ($hasGoal && !$b['allow_goal']) {
                continue;
            }
            if ($hasNoGoal && !$b['allow_no_goal']) {
                continue;
            }
            if ($hasLateTackle && !$b['allow_late_tackle']) {
                continue;
            }
            if ($hasDisciplinary && (!$b['allow_disciplinary'] || (!empty($b['requires_late_tackle_for_disciplinary']) && !$hasLateTackle))) {
                continue;
            }
            $branchValid = true;
            if (!empty($b['can_emit_second_yellow']) && (empty($b['requires_late_tackle_for_disciplinary']) || $hasLateTackle)) {
                $canEmitSecondYellow = true;
            }
            // R14: a exceção histórica de vermelho direto em formato legado curto (Desarme: falhou. /
            // Desarme: a intenção não teve o efeito esperado.) aplica-se exclusivamente à forma curta integral
            // ($tail === ''), sem herança para relatos enriquecidos com complementos modernos (ex.: Slot 2).
            if (!empty($b['can_emit_direct_red']) && (empty($b['is_legacy_short']) || $tail === '')) {
                $canEmitDirectRed = true;
            }
        }

        if (!$branchValid) {
            return null;
        }

        return [
            'embedded_minutes' => $embeddedMinutes,
            'has_disciplinary_complement' => $hasDisciplinary,
            'can_emit_second_yellow' => $canEmitSecondYellow,
            'can_emit_direct_red' => $canEmitDirectRed,
        ];
    }

    /**
     * Compatibilidade para inspeção direta de prefixo composto.
     */
    private static function isValidCompoundPlayPrefix(string $prefixBody, bool $hasLeadMinute): bool {
        return self::parseCompoundPlayPrefix($prefixBody, $hasLeadMinute) !== null;
    }

    /**
     * Examina uma linha de log completa e identifica TODAS as ocorrências formais candidatas
     * de saída/expulsão do protagonista, distinguindo procedência do motor de relatos arbitrários.
     *
     * @return array{kinds:array<string,bool>,subtypes:array<string,bool>,text_minutes:array<int,bool>,text_minute_conflict:bool,cause_conflict:bool,subtype_conflict:bool}|null
     */
    private static function parseFormalExitLogEntry(array $entry): ?array {
        $t = trim((string)($entry['text'] ?? ''));
        if ($t === '') {
            return null;
        }
        $trustedEngine = (($entry['source'] ?? null) === 'engine');

        $pattern = '/(?:(\d{1,3})\s*[\'\x{2032}]\s*\|\s*)?(?:'
            . '(Você é substituído após participar da partida\.)'
            . '|(Cartão vermelho direto! Você foi expulso da partida\.)'
            . '|(Segundo cartão amarelo! Você está expulso da partida\.)'
            . '|(Expulso: segundo cartão\.)'
            . '|(Lesão: você deixa o campo\.)'
            . '|(Substituído por desgaste\.)'
            . ')/u';

        $count = preg_match_all($pattern, $t, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        if ($count === false || $count === 0) {
            return null;
        }

        // Texto adicional após o último evento formal nunca é emitido pelo motor
        $lastMatch = $matches[$count - 1][0];
        $lastEnd = $lastMatch[1] + strlen($lastMatch[0]);
        if (trim(substr($t, $lastEnd)) !== '') {
            return null;
        }

        // Entre múltiplas ocorrências formais na mesma linha só pode haver separação em branco
        for ($i = 1; $i < $count; $i++) {
            $prevEnd = $matches[$i - 1][0][1] + strlen($matches[$i - 1][0][0]);
            $gap = substr($t, $prevEnd, $matches[$i][0][1] - $prevEnd);
            if (trim($gap) !== '') {
                return null;
            }
        }

        $firstOffset = $matches[0][0][1];
        $prefix = trim(substr($t, 0, $firstOffset));
        $leadMin = null;
        $embeddedMinutes = [];
        $hasDisciplinaryComplement = false;
        $canEmitSecondYellow = true;
        $canEmitDirectRed = true;

        if ($prefix !== '') {
            $prefixBody = $prefix;
            if (preg_match('/^(\d{1,3})\s*[\'\x{2032}]\s*\|\s*(.+)$/u', $prefix, $pm) === 1) {
                $leadMin = (int)$pm[1];
                $prefixBody = trim($pm[2]);
            }
            $prefixInfo = self::parseCompoundPlayPrefix($prefixBody, $leadMin !== null);
            if ($prefixInfo === null) {
                return null;
            }
            $embeddedMinutes = $prefixInfo['embedded_minutes'];
            $hasDisciplinaryComplement = $prefixInfo['has_disciplinary_complement'];
            $canEmitSecondYellow = $prefixInfo['can_emit_second_yellow'];
            $canEmitDirectRed = $prefixInfo['can_emit_direct_red'];
        }

        $kinds = [];
        $subtypes = [];
        $textMinutes = [];
        if ($leadMin !== null) {
            $textMinutes[$leadMin] = true;
        }

        $entryMinCheck = (array_key_exists('minute', $entry) && $entry['minute'] !== null && is_numeric($entry['minute']))
            ? (int)$entry['minute']
            : null;

        foreach ($matches as $m) {
            $evMinRaw = $m[1][0] ?? '';
            if ($evMinRaw !== '') {
                $textMinutes[(int)$evMinRaw] = true;
            }
            if (($m[2][0] ?? '') !== '') {
                // Substituição tática (MatchParticipation::sync) nunca é concatenada a relato de jogada
                if ($prefix !== '' && !$trustedEngine) {
                    return null;
                }
                $kinds['tactical'] = true;
            } elseif (($m[3][0] ?? '') !== '') {
                $kinds['sent_off'] = true;
                $subtypes['direct_red'] = true;
            } elseif (($m[4][0] ?? '') !== '' || ($m[5][0] ?? '') !== '') {
                $kinds['sent_off'] = true;
                $subtypes['second_yellow'] = true;
            } elseif (($m[6][0] ?? '') !== '') {
                $kinds['injury'] = true;
            } elseif (($m[7][0] ?? '') !== '') {
                $kinds['fatigue'] = true;
            }
        }

        // Verifica cronologia dos minutos disciplinares embutidos no prefixo (nunca descartados!)
        foreach ($embeddedMinutes as $embMin) {
            if ($embMin <= 0 || $embMin > self::MAX_VALID_MINUTE) {
                return null;
            }
            if ($entryMinCheck !== null && $embMin !== $entryMinCheck) {
                return null;
            }
            foreach (array_keys($textMinutes) as $tm) {
                if ($embMin !== $tm) {
                    return null;
                }
            }
            $textMinutes[$embMin] = true;
        }

        // Exclusividade disciplinar na mesma jogada: Game::fieldDecision() invoca
        // MatchDiscipline::recordFoul() no máximo uma vez por lance (verificado em todo o catálogo).
        // Um complemento disciplinar não expulsivo no Slot 3 ("Falta marcada" / "Cartão amarelo!")
        // é mutuamente exclusivo com uma expulsão disciplinar na mesma jogada ("Segundo cartão amarelo!",
        // "Cartão vermelho direto!" ou "Expulso: segundo cartão."), enquanto saídas não disciplinares
        // posteriores (lesão / desgaste) permanecem válidas (Game::fieldDecision() linhas 422-431).
        if ($hasDisciplinaryComplement && isset($kinds['sent_off'])) {
            return null;
        }

        // Validação do subtipo disciplinar pelo ramo produtor identificado ANTES da consolidação de conflitos (R13):
        // Para qualquer relato composto com prefixo (moderno ou legado), cada componente disciplinar candidato
        // deve ser individualmente admissível pelo ramo identificado — independentemente de haver outra causa
        // na mesma linha (sem condicionar a count($kinds) === 1 e sem ser dispensado por source=engine).
        if ($prefix !== '' && isset($kinds['sent_off'])) {
            if (isset($subtypes['direct_red']) && !$canEmitDirectRed) {
                return null;
            }
            if (isset($subtypes['second_yellow']) && !$canEmitSecondYellow) {
                return null;
            }
        }

        return [
            'kinds' => $kinds,
            'subtypes' => $subtypes,
            'text_minutes' => $textMinutes,
            'text_minute_conflict' => count($textMinutes) > 1,
            'cause_conflict' => count($kinds) > 1,
            'subtype_conflict' => count($subtypes) > 1,
        ];
    }

    /**
     * Extrai evidência formal de entrada do banco em logs históricos, respeitando cronologia
     * (entradas com minuto posterior ao relógio em partida em andamento ficam pendentes).
     *
     * @return array{found:bool,minute:?int,conflict:bool,pending_future:int}
     */
    private static function extractLogEntryEvent(array $m): array {
        $result = ['found' => false, 'minute' => null, 'conflict' => false, 'pending_future' => 0];
        if (!isset($m['log']) || !is_array($m['log'])) {
            return $result;
        }

        $isFinished = (($m['status'] ?? '') === 'finalizada');
        $matchMinute = isset($m['minute']) && is_numeric($m['minute']) ? (int)$m['minute'] : null;
        $minutesSeen = [];

        foreach ($m['log'] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $t = trim((string)($entry['text'] ?? ''));
            if (preg_match('/^(?:(\d{1,3})\s*[\'\x{2032}]\s*\|\s*)?Você entra em campo no lugar de um companheiro\.$/u', $t, $matches) !== 1) {
                continue;
            }
            $hasEntryMinKey = array_key_exists('minute', $entry) && $entry['minute'] !== null;
            $entryMin = null;
            if ($hasEntryMinKey) {
                if (!is_numeric($entry['minute'])) {
                    $result['found'] = true;
                    $result['conflict'] = true;
                    continue;
                }
                $entryMin = (int)$entry['minute'];
            }
            $textMin = ($matches[1] ?? '') !== '' ? (int)$matches[1] : null;
            if ($entryMin !== null && $textMin !== null && $entryMin !== $textMin) {
                $result['found'] = true;
                $result['conflict'] = true;
                continue;
            }
            $resolvedMin = $entryMin ?? $textMin;
            if ($resolvedMin !== null && ($resolvedMin < 0 || $resolvedMin > self::MAX_VALID_MINUTE)) {
                $result['found'] = true;
                $result['conflict'] = true;
                continue;
            }
            if ($resolvedMin !== null && $matchMinute !== null && $resolvedMin > $matchMinute) {
                if (!$isFinished) {
                    $result['pending_future']++;
                    continue;
                }
                $result['found'] = true;
                $result['conflict'] = true;
                continue;
            }

            $result['found'] = true;
            if ($resolvedMin !== null) {
                $minutesSeen[$resolvedMin] = true;
            }
        }

        if (count($minutesSeen) > 1) {
            $result['conflict'] = true;
        } elseif (count($minutesSeen) === 1 && !$result['conflict']) {
            $result['minute'] = (int)array_key_first($minutesSeen);
        }

        return $result;
    }

    /**
     * Evidência formal ativa em log de entrada em campo vinda do banco (MatchParticipation::sync).
     */
    private static function hasSubInLog(array $m): bool {
        $ev = self::extractLogEntryEvent($m);
        return $ev['found'] && !$ev['conflict'];
    }

    /**
     * Reconciliação canônica do minuto efetivo de entrada em campo, separando explicitamente
     * janela planejada (entry) de entrada comprovada (transição canônica ou log histórico).
     *
     * @return array{status:string,minute:?int,source:string,pending_future:int}
     */
    public static function resolveEntry(array $m): array {
        $state = (string)($m['participation_state'] ?? '');
        $lineup = (string)($m['lineup'] ?? '');
        $isFinished = (($m['status'] ?? '') === 'finalizada');
        $matchMinute = isset($m['minute']) && is_numeric($m['minute']) ? (int)$m['minute'] : null;
        $entry = isset($m['entry']) && is_numeric($m['entry']) ? (int)$m['entry'] : null;

        $logEntry = self::extractLogEntryEvent($m);

        if (in_array($state, [self::STATE_SUSPENDED, self::STATE_NOT_SELECTED, self::STATE_ON_BENCH, self::STATE_STARTING], true)
            || in_array($lineup, ['suspenso', 'não relacionado', 'nao_relacionado'], true)
        ) {
            return ['status' => 'none', 'minute' => null, 'source' => 'none', 'pending_future' => $logEntry['pending_future']];
        }

        if ($state === '' && !in_array($lineup, ['titular', 'reserva', 'banco'], true)) {
            return ['status' => 'none', 'minute' => null, 'source' => 'none', 'pending_future' => $logEntry['pending_future']];
        }

        if ($logEntry['conflict']) {
            return ['status' => 'conflict', 'minute' => null, 'source' => 'conflict', 'pending_future' => $logEntry['pending_future']];
        }

        $hasSubInRecorded = !empty($m['sub_in_recorded']);
        $hasParticipationFlag = !empty($m['entered_on_field']) || !empty($m['participated_on_field']);

        // Titular com entrada 0
        if ($lineup === 'titular' && $entry === 0) {
            if ($logEntry['found'] && $logEntry['minute'] !== null && $logEntry['minute'] !== 0) {
                return ['status' => 'conflict', 'minute' => null, 'source' => 'conflict', 'pending_future' => $logEntry['pending_future']];
            }
            return ['status' => 'valid', 'minute' => 0, 'source' => 'starter', 'pending_future' => $logEntry['pending_future']];
        }

        // Reserva (ou estado canônico com entry > 0): distingue janela planejada (entry) de entrada efetiva.
        // sub_in_recorded comprova transição estruturada no minuto entry; entered_on_field/participated_on_field
        // comprovam atuação em campo sem substituir o minuto de entrada registrado em log formal.
        if ($hasSubInRecorded && $logEntry['found']) {
            if ($entry !== null && $logEntry['minute'] !== null && $entry !== $logEntry['minute']) {
                return ['status' => 'conflict', 'minute' => null, 'source' => 'conflict', 'pending_future' => $logEntry['pending_future']];
            }
            $min = $logEntry['minute'] ?? $entry;
            if ($min === null || $min < 0 || $min >= 90) {
                return ['status' => 'conflict', 'minute' => null, 'source' => 'conflict', 'pending_future' => $logEntry['pending_future']];
            }
            if (!$isFinished && $matchMinute !== null && $min > $matchMinute) {
                return ['status' => 'none', 'minute' => null, 'source' => 'none', 'pending_future' => $logEntry['pending_future'] + 1];
            }
            return ['status' => 'valid', 'minute' => $min, 'source' => 'both', 'pending_future' => $logEntry['pending_future']];
        }

        if ($logEntry['found']) {
            $min = $logEntry['minute'] ?? $entry;
            if ($min === null || $min < 0 || $min >= 90) {
                return ['status' => 'conflict', 'minute' => null, 'source' => 'conflict', 'pending_future' => $logEntry['pending_future']];
            }
            return ['status' => 'valid', 'minute' => $min, 'source' => 'log', 'pending_future' => $logEntry['pending_future']];
        }

        if ($hasSubInRecorded || $hasParticipationFlag) {
            if ($entry === null || $entry < 0 || $entry >= 90) {
                return ['status' => 'conflict', 'minute' => null, 'source' => 'conflict', 'pending_future' => $logEntry['pending_future']];
            }
            if (!$isFinished && $matchMinute !== null && $entry > $matchMinute) {
                return ['status' => 'none', 'minute' => null, 'source' => 'none', 'pending_future' => $logEntry['pending_future'] + 1];
            }
            return ['status' => 'valid', 'minute' => $entry, 'source' => 'structured', 'pending_future' => $logEntry['pending_future']];
        }

        return ['status' => 'none', 'minute' => null, 'source' => 'none', 'pending_future' => $logEntry['pending_future']];
    }

    /**
     * Extrai evento formal e verificável de saída/expulsão do protagonista a partir dos logs históricos.
     * Aplica validação cronológica para todos os minutos (eventos futuros em partida em andamento
     * ficam pendentes sem produzir efeito antecipado) e detecta conflitos de causa, subtipo e horário.
     */
    private static function extractLogExitEvent(array $m): array {
        $result = [
            'found' => false,
            'kind' => null,
            'subtype' => null,
            'minute' => null,
            'conflict' => false,
            'cause_conflict' => false,
            'subtype_conflict' => false,
            'time_conflict' => false,
            'pending_future' => 0,
        ];
        if (!isset($m['log']) || !is_array($m['log'])) {
            return $result;
        }

        $isFinished = (($m['status'] ?? '') === 'finalizada');
        $matchMinute = isset($m['minute']) && is_numeric($m['minute']) ? (int)$m['minute'] : null;
        $kindsSeen = [];
        $subtypesSeen = [];
        $minutesSeen = [];

        foreach ($m['log'] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $parsed = self::parseFormalExitLogEntry($entry);
            if ($parsed === null) {
                continue;
            }

            $hasEntryMinKey = array_key_exists('minute', $entry) && $entry['minute'] !== null;
            $entryMin = null;
            $invalidMin = false;
            if ($hasEntryMinKey) {
                if (!is_numeric($entry['minute'])) {
                    $invalidMin = true;
                } else {
                    $entryMin = (int)$entry['minute'];
                    if ($entryMin <= 0 || $entryMin > self::MAX_VALID_MINUTE) {
                        $invalidMin = true;
                    }
                }
            }

            $textMin = null;
            if (!$parsed['text_minute_conflict'] && count($parsed['text_minutes']) === 1) {
                $textMin = (int)array_key_first($parsed['text_minutes']);
                if ($textMin <= 0 || $textMin > self::MAX_VALID_MINUTE) {
                    $invalidMin = true;
                }
            } elseif (count($parsed['text_minutes']) > 1) {
                foreach (array_keys($parsed['text_minutes']) as $tm) {
                    if ($tm <= 0 || $tm > self::MAX_VALID_MINUTE) {
                        $invalidMin = true;
                    }
                }
            }

            $entryTextMismatch = ($entryMin !== null && $textMin !== null && $entryMin !== $textMin);
            $resolvedMin = (!$invalidMin && !$parsed['text_minute_conflict'] && !$entryTextMismatch)
                ? ($entryMin ?? $textMin)
                : null;

            // Validação cronológica geral: evento futuro com partida em andamento não produz efeito antecipado
            if ($resolvedMin !== null && $matchMinute !== null && $resolvedMin > $matchMinute && !$isFinished) {
                $result['pending_future']++;
                continue;
            }

            $result['found'] = true;
            foreach ($parsed['kinds'] as $k => $_) {
                $kindsSeen[$k] = true;
            }
            foreach ($parsed['subtypes'] as $st => $_) {
                $subtypesSeen[$st] = true;
            }
            if ($parsed['cause_conflict']) {
                $result['cause_conflict'] = true;
            }
            if ($parsed['subtype_conflict']) {
                $result['subtype_conflict'] = true;
            }
            if ($invalidMin || $parsed['text_minute_conflict'] || $entryTextMismatch) {
                $result['time_conflict'] = true;
                continue;
            }

            if ($resolvedMin !== null) {
                if ($isFinished && $matchMinute !== null && $resolvedMin > $matchMinute) {
                    $result['time_conflict'] = true;
                    continue;
                }
                $minutesSeen[$resolvedMin] = true;
            }
        }

        if (count($kindsSeen) > 1) {
            $result['cause_conflict'] = true;
        } elseif (count($kindsSeen) === 1 && !$result['cause_conflict']) {
            $result['kind'] = (string)array_key_first($kindsSeen);
        }

        if (count($subtypesSeen) > 1) {
            $result['subtype_conflict'] = true;
        } elseif (count($subtypesSeen) === 1 && !$result['subtype_conflict']) {
            $result['subtype'] = (string)array_key_first($subtypesSeen);
        }

        if (count($minutesSeen) > 1) {
            $result['time_conflict'] = true;
        } elseif (count($minutesSeen) === 1 && !$result['time_conflict']) {
            $result['minute'] = (int)array_key_first($minutesSeen);
        }

        $result['conflict'] = $result['cause_conflict'] || $result['time_conflict'];
        return $result;
    }

    /**
     * Reconciliação canônica única de saída de campo, subtipo disciplinar e conflitos
     * entre dados estruturados e logs formais. Fonte única consumida por motor, disciplina,
     * narrativa e interface (sem recursão).
     *
     * @return array{status:string,cause_conflict:bool,time_conflict:bool,subtype_conflict:bool,kind:?string,subtype:?string,minute:?int,pending_future:int}
     */
    public static function resolveExit(array $m): array {
        $state = (string)($m['participation_state'] ?? '');
        $exitReason = (string)($m['exit_reason'] ?? '');
        $lineup = (string)($m['lineup'] ?? '');
        $st = is_array($m['stats'] ?? null) ? $m['stats'] : [];

        $hasDirectRedStruct = (int)($st['direct_red'] ?? 0) > 0;
        $hasSecondYellowStruct = (int)($st['second_yellow'] ?? 0) > 0
            || (int)($st['yellow_cards'] ?? 0) >= 2
            || (!array_key_exists('red_cards', $st) && (int)($st['cards'] ?? 0) >= 2);

        $offFieldExp = (isset($m['off_field_expulsion']) && is_array($m['off_field_expulsion']) && ($m['expulsion_on_field'] ?? null) === false)
            ? $m['off_field_expulsion']
            : null;
        $isBenchExpulsion = (($m['expulsion_on_field'] ?? null) === false && empty($m['entered_on_field']));

        $structuredSubKind = in_array($exitReason, ['injury', 'fatigue', 'tactical'], true) ? $exitReason : null;
        $hasStructuredSub = $state === self::STATE_SUBSTITUTED_OUT
            || $structuredSubKind !== null
            || !empty($m['substituido'])
            || !empty($m['sub_out_recorded'])
            || $lineup === 'substituído';

        $hasStructuredExpulsion = $state === self::STATE_SENT_OFF
            || $exitReason === 'sent_off'
            || !empty($m['red_card_minute'])
            || (int)($st['red_cards'] ?? 0) > 0
            || $hasDirectRedStruct
            || $hasSecondYellowStruct
            || (int)($st['cards_red'] ?? 0) > 0;

        // Sanção disciplinar fora de campo após substituição legítima não constitui conflito causal de saída de campo
        $hasFieldExpulsion = ($offFieldExp !== null && $hasStructuredSub) ? false : $hasStructuredExpulsion;

        $logExit = self::extractLogExitEvent($m);

        if (!$hasFieldExpulsion && !$hasStructuredSub && !$logExit['found']) {
            return [
                'status' => 'none',
                'cause_conflict' => false,
                'time_conflict' => false,
                'subtype_conflict' => false,
                'kind' => null,
                'subtype' => null,
                'minute' => null,
                'pending_future' => $logExit['pending_future'],
                'has_structured_expulsion' => false,
                'structured_subtype' => null,
                'off_field_expulsion' => $offFieldExp,
            ];
        }

        $causeConflict = $logExit['cause_conflict']
            || ($hasFieldExpulsion && $hasStructuredSub)
            || ($hasFieldExpulsion && $logExit['found'] && $logExit['kind'] !== 'sent_off')
            || ($hasStructuredSub && $logExit['found'] && $logExit['kind'] === 'sent_off' && $offFieldExp === null)
            || ($structuredSubKind !== null && $logExit['found'] && $logExit['kind'] !== null && $logExit['kind'] !== $structuredSubKind && $offFieldExp === null);

        $kind = null;
        if (!$causeConflict) {
            if ($hasFieldExpulsion || ($logExit['kind'] === 'sent_off' && $offFieldExp === null)) {
                $kind = 'sent_off';
            } elseif ($structuredSubKind !== null) {
                $kind = $structuredSubKind;
            } elseif ($logExit['kind'] !== null) {
                $kind = $logExit['kind'];
            }
        }

        // Reconciliação de subtipo disciplinar (vermelho direto vs segundo amarelo)
        $subtypeConflict = $logExit['subtype_conflict'];
        $subtype = null;
        if (!$causeConflict && $kind === 'sent_off') {
            $subtypes = [];
            if ($hasDirectRedStruct) {
                $subtypes['direct_red'] = true;
            }
            if ($hasSecondYellowStruct) {
                $subtypes['second_yellow'] = true;
            }
            if ($logExit['subtype'] !== null) {
                $subtypes[$logExit['subtype']] = true;
            }
            if (count($subtypes) > 1) {
                $subtypeConflict = true;
            } elseif (count($subtypes) === 1 && !$subtypeConflict) {
                $subtype = (string)array_key_first($subtypes);
            }
        }

        $timeConflict = $logExit['time_conflict'];
        $entryInfo = self::resolveEntry($m);
        $entry = ($entryInfo['status'] === 'valid' && $entryInfo['minute'] !== null)
            ? $entryInfo['minute']
            : (isset($m['entry']) && is_numeric($m['entry']) ? (int)$m['entry'] : null);
        $exit = isset($m['exit']) && is_numeric($m['exit']) ? (int)$m['exit'] : null;
        $matchMinute = isset($m['minute']) && is_numeric($m['minute']) ? (int)$m['minute'] : null;
        $logMin = $logExit['minute'];

        if ($logMin !== null) {
            if ($entry !== null && $logMin < $entry) {
                $timeConflict = true;
            } elseif ($logMin > 90 && ($matchMinute === null || $matchMinute < $logMin)) {
                $timeConflict = true;
            }
        }

        $structuredExit = null;
        if (!$causeConflict) {
            if ($kind === 'sent_off') {
                $hasRedMinuteKey = array_key_exists('red_card_minute', $m) && $m['red_card_minute'] !== null;
                if ($hasRedMinuteKey) {
                    if (!is_numeric($m['red_card_minute'])) {
                        $timeConflict = true;
                    } else {
                        $redMin = (int)$m['red_card_minute'];
                        if ($redMin <= 0 || $redMin > self::MAX_VALID_MINUTE || (!$isBenchExpulsion && $entry !== null && $redMin < $entry)) {
                            $timeConflict = true;
                        } elseif ($redMin > 90 && ($matchMinute === null || $matchMinute < $redMin)) {
                            $timeConflict = true;
                        } elseif (!$isBenchExpulsion && $exit !== null && $exit > 0 && $exit < 90 && $exit !== $redMin) {
                            $timeConflict = true;
                        } else {
                            $structuredExit = $redMin;
                        }
                    }
                } elseif ($exit !== null) {
                    if ($exit < 0 || $exit > self::MAX_VALID_MINUTE || ($entry !== null && $exit < $entry)) {
                        $timeConflict = true;
                    } elseif ($exit > 0 && $exit < 90) {
                        $structuredExit = $exit;
                    }
                }
            } else {
                if ($exit !== null) {
                    if ($exit < 0 || $exit > self::MAX_VALID_MINUTE || ($entry !== null && $exit < $entry)) {
                        $timeConflict = true;
                    } elseif ($exit > 0 && $exit < 90) {
                        $structuredExit = $exit;
                    } elseif ($logMin === null
                        && !$timeConflict
                        && $state === self::STATE_SUBSTITUTED_OUT
                        && !empty($m['sub_out_recorded'])
                        && self::hasEntryEvidence($m)
                        && $matchMinute !== null
                        && $matchMinute >= $exit
                    ) {
                        $structuredExit = $exit;
                    }
                }
            }
        }

        $resolvedMin = null;
        if (!$causeConflict && !$timeConflict) {
            if ($structuredExit !== null && $logMin !== null) {
                if ($structuredExit !== $logMin) {
                    $timeConflict = true;
                } else {
                    $resolvedMin = $structuredExit;
                }
            } elseif ($structuredExit !== null) {
                $resolvedMin = $structuredExit;
            } elseif ($logMin !== null) {
                $resolvedMin = $logMin;
            }
        }

        $structuredSubtype = null;
        if ($hasDirectRedStruct && !$hasSecondYellowStruct) {
            $structuredSubtype = 'direct_red';
        } elseif ($hasSecondYellowStruct && !$hasDirectRedStruct) {
            $structuredSubtype = 'second_yellow';
        }

        return [
            'status' => ($causeConflict || $timeConflict) ? 'conflict' : 'valid',
            'cause_conflict' => $causeConflict,
            'time_conflict' => $timeConflict,
            'subtype_conflict' => $subtypeConflict,
            'kind' => $causeConflict ? null : $kind,
            'subtype' => ($causeConflict || $subtypeConflict) ? null : $subtype,
            'minute' => ($causeConflict || $timeConflict) ? null : $resolvedMin,
            'pending_future' => $logExit['pending_future'],
            'has_structured_expulsion' => $hasStructuredExpulsion,
            'structured_subtype' => $structuredSubtype,
            'off_field_expulsion' => $offFieldExp,
        ];
    }

    /**
     * Verifica marcadores canônicos e legados de expulsão do protagonista de forma consistente
     * com a reconciliação canônica (retorna false em conflito de causa irreconciliável).
     */
    public static function isSentOff(array $m): bool {
        $resolved = self::resolveExit($m);
        if ($resolved['cause_conflict']) {
            return false;
        }
        if ($resolved['kind'] === 'sent_off') {
            return true;
        }
        return !empty($resolved['off_field_expulsion']);
    }

    /**
     * Evidência formal em log de saída/expulsão do protagonista.
     */
    private static function hasExitLog(array $m): bool {
        return self::extractLogExitEvent($m)['found'];
    }

    /**
     * Evidência explícita de entrada efetiva em campo produzida por transição legítima
     * ou por ação já autorizada (nunca por estatística isolada ou janela planejada).
     */
    public static function hasEntryEvidence(array $m): bool {
        return !empty($m['entered_on_field'])
            || !empty($m['sub_in_recorded'])
            || !empty($m['participated_on_field'])
            || self::hasSubInLog($m);
    }

    /**
     * Verifica marcadores estruturados ou legados de saída de campo (substituição, lesão, desgaste, expulsão ou conflito de saída).
     */
    public static function hasExitMarker(array $m): bool {
        return self::resolveExit($m)['status'] !== 'none';
    }

    /**
     * Determina, por evidências canônicas de participação, se o atleta estava efetivamente em campo.
     * STATE_STARTING isoladamente não é considerado prova suficiente quando não há evidência de entrada em campo.
     */
    public static function isEffectivelyOnField(array $m): bool {
        $state = $m['participation_state'] ?? null;
        if ($state === self::STATE_ON_FIELD) {
            return true;
        }
        if ($state === self::STATE_STARTING) {
            if (!empty($m['entered_on_field'])) {
                return true;
            }
            $minute = (int)($m['minute'] ?? 0);
            $entry = (int)($m['entry'] ?? 0);
            $status = (string)($m['status'] ?? '');
            return ($status === 'em_andamento' || $status === 'intervalo') && $minute > 0 && $entry <= $minute;
        }
        if (in_array($state, [self::STATE_ON_BENCH, self::STATE_SUBSTITUTED_OUT, self::STATE_NOT_SELECTED, self::STATE_SUSPENDED, self::STATE_FULL_TIME], true)) {
            return false;
        }
        // Fallback conservador para saves legados sem participation_state
        $lineup = (string)($m['lineup'] ?? '');
        if ($lineup === 'titular') {
            $minute = (int)($m['minute'] ?? 0);
            $entry = (int)($m['entry'] ?? 0);
            return !empty($m['entered_on_field']) || ($minute > 0 && $entry <= $minute);
        }
        if ($lineup === 'reserva') {
            return !empty($m['entered_on_field']) && (int)($m['minute'] ?? 0) >= (int)($m['entry'] ?? 90);
        }
        return false;
    }

    /**
     * Registra imediatamente uma saída de campo (expulsão, lesão, desgaste ou tática)
     * de forma estritamente idempotente, preservando a primeira saída/expulsão confirmada
     * (inclusive red_card_minute = 0 explicitamente persistido, sem inferir a partir de exit).
     * Distingue expulsão em campo (reduz equipe) de expulsão no banco ou após substituição (não reduz equipe).
     */
    public static function recordExit(array &$m, array &$g, int $minute, string $reason): void {
        $state = $m['participation_state'] ?? null;
        $hasRedMinuteKey = array_key_exists('red_card_minute', $m) && $m['red_card_minute'] !== null;
        $hasPositiveRedMinute = $hasRedMinuteKey && is_numeric($m['red_card_minute']) && (int)$m['red_card_minute'] > 0;

        // Expulsão já registrada é imutável: preserva minuto (inclusive 0), motivo, estado e condição em campo originais
        if ($state === self::STATE_SENT_OFF || ($m['exit_reason'] ?? '') === 'sent_off' || $hasPositiveRedMinute) {
            $m['participation_state'] = self::STATE_SENT_OFF;
            $m['exit_reason'] = 'sent_off';
            if (array_key_exists('expulsion_on_field', $m)) {
                $m['team_reduced'] = (bool)$m['expulsion_on_field'];
            } elseif (!array_key_exists('team_reduced', $m)) {
                // Preserva compatibilidade com saves legados de expulsão em campo sem expulsion_on_field explícito
                $m['team_reduced'] = true;
            }
            return;
        }

        // Não sobrescrever partida encerrada ou outro estado terminal já consolidado
        if (($m['status'] ?? '') === 'finalizada'
            || in_array($state, [self::STATE_SUBSTITUTED_OUT, self::STATE_FULL_TIME, self::STATE_NOT_SELECTED, self::STATE_SUSPENDED], true)
        ) {
            return;
        }

        if ($reason === 'sent_off') {
            $onField = self::isEffectivelyOnField($m);
            if ($onField) {
                $m['exit'] = $minute;
                $m['entered_on_field'] = true;
                $m['participation_state'] = self::STATE_SENT_OFF;
                $m['exit_reason'] = 'sent_off';
                $m['expulsion_on_field'] = true;
                $m['team_reduced'] = true;
            } else {
                // Expulsão no banco (ou antes da entrada efetiva em campo): impede entrada posterior sem criar minutos nem reduzir equipe
                $m['entry'] = 90;
                $m['exit'] = 90;
                $m['entered_on_field'] = false;
                $m['participation_state'] = self::STATE_SENT_OFF;
                $m['exit_reason'] = 'sent_off';
                $m['expulsion_on_field'] = false;
                $m['team_reduced'] = false;
            }
            if (!$hasRedMinuteKey) {
                $m['red_card_minute'] = $minute;
            }
            return;
        }

        $m['exit'] = $minute;
        $m['participation_state'] = self::STATE_SUBSTITUTED_OUT;
        $m['exit_reason'] = $reason;
        if (empty($m['sub_out_recorded'])) {
            $m['sub_out_recorded'] = true;
            Game::emitSoundEvent($m, $g, 'PLAYER_SUBSTITUTION_OUT', $minute);
        }
    }

    /**
     * Atualiza o estado de participação ao transitar minutos/segmentos (idempotente).
     * Não utiliza fallback permissivo para escalações desconhecidas e nunca fabrica
     * entered_on_field=true durante o encerramento a partir de janela temporal.
     */
    public static function sync(array &$m, array &$g, int $minute): void {
        $state = $m['participation_state'] ?? null;
        $hadCanonicalState = is_string($state) && $state !== '';
        $isFinished = (($m['status'] ?? '') === 'finalizada');
        $lineup = (string)($m['lineup'] ?? '');
        $entry = isset($m['entry']) && is_numeric($m['entry']) ? (int)$m['entry'] : null;
        $exit = isset($m['exit']) && is_numeric($m['exit']) ? (int)$m['exit'] : null;
        $validWindow = ($entry !== null && $exit !== null && $entry >= 0 && $entry < 90 && $exit > $entry && $exit <= self::MAX_VALID_MINUTE);

        $exitInfo = self::resolveExit($m);
        // Conflito de causa irreconciliável: preserva dados originais sem inventar estado nem sobrescrever causa
        if ($exitInfo['cause_conflict']) {
            return;
        }

        if (!$hadCanonicalState) {
            // Reconciliação legada estrita: exige marcadores explícitos ou escalação reconhecida.
            // Evidências de entrada comprovada são avaliadas antes de classificar reserva como não utilizado.
            if ($exitInfo['kind'] === 'sent_off') {
                $state = self::STATE_SENT_OFF;
            } elseif (in_array($lineup, ['não relacionado', 'nao_relacionado'], true)) {
                $state = self::STATE_NOT_SELECTED;
            } elseif ($lineup === 'suspenso') {
                $state = self::STATE_SUSPENDED;
            } elseif ($exitInfo['status'] !== 'none' || ($exit !== null && $exit > 0 && $exit < 90 && $minute >= $exit && in_array($lineup, ['titular', 'reserva', 'banco'], true))) {
                $state = self::STATE_SUBSTITUTED_OUT;
            } elseif (in_array($lineup, ['reserva', 'banco'], true)) {
                if (self::hasEntryEvidence($m) && $validWindow) {
                    $state = ($minute >= $entry && ($minute < $exit || ($isFinished && $exit >= 90)))
                        ? self::STATE_ON_FIELD
                        : self::STATE_ON_BENCH;
                } else {
                    $state = self::STATE_ON_BENCH;
                }
            } elseif ($lineup === 'titular') {
                if ($validWindow && $minute >= $entry && $minute < $exit) {
                    $state = self::STATE_ON_FIELD;
                } elseif (self::hasEntryEvidence($m) && $validWindow && $isFinished && $exit >= 90) {
                    $state = self::STATE_ON_FIELD;
                } else {
                    $state = self::STATE_STARTING;
                }
            } else {
                // Escalação desconhecida/ausente sem estado canônico: preserva dados sem fabricar participação
                return;
            }
        } elseif ($exitInfo['status'] !== 'none' && in_array($state, [self::STATE_ON_FIELD, self::STATE_STARTING, self::STATE_ON_BENCH], true)) {
            $state = ($exitInfo['kind'] === 'sent_off') ? self::STATE_SENT_OFF : self::STATE_SUBSTITUTED_OUT;
        }

        // Estados terminais imutáveis: expulsos, substituídos, ausentes e encerrados não retornam a campo
        if (in_array($state, [self::STATE_NOT_SELECTED, self::STATE_SUSPENDED, self::STATE_SENT_OFF, self::STATE_SUBSTITUTED_OUT, self::STATE_FULL_TIME], true)) {
            $m['participation_state'] = $state;
            return;
        }

        // Checagem de entrada em campo do banco (consulta resolveEntry antes de promover ON_BENCH -> ON_FIELD)
        if (!$isFinished && $state === self::STATE_ON_BENCH && $validWindow) {
            $mAtMinute = $m;
            $mAtMinute['minute'] = $minute;
            unset($mAtMinute['participation_state']);
            $entryInfo = self::resolveEntry($mAtMinute);

            // Caso C: conflito real entre entradas comprovadas — bloqueio conservador sem promover nem fabricar log
            if ($entryInfo['status'] === 'conflict') {
                $m['participation_state'] = self::STATE_ON_BENCH;
                return;
            }

            // Caso A (antes do minuto efetivo): entrada formal futura pendente — mantém no banco sem novo log nem sub_in_recorded
            if ($entryInfo['pending_future'] > 0 && $entryInfo['status'] !== 'valid') {
                $m['participation_state'] = self::STATE_ON_BENCH;
                return;
            }

            // Caso A (alcançou ou atravessou o minuto efetivo documentado em log formal): promove uma única vez preservando o log original
            if ($entryInfo['status'] === 'valid' && $entryInfo['source'] === 'log' && $entryInfo['minute'] !== null) {
                $effEntry = $entryInfo['minute'];
                if ($minute >= $effEntry && $effEntry < $exit) {
                    $m['participation_state'] = self::STATE_ON_FIELD;
                    $m['entered_on_field'] = true;
                    if ($effEntry === $entry && empty($m['sub_in_recorded'])) {
                        $m['sub_in_recorded'] = true;
                    }
                    $hasSubInSound = false;
                    foreach (($m['sound_events'] ?? []) as $sev) {
                        if (($sev['type'] ?? '') === 'PLAYER_SUBSTITUTION_IN') {
                            $hasSubInSound = true;
                            break;
                        }
                    }
                    if (!$hasSubInSound) {
                        Game::emitSoundEvent($m, $g, 'PLAYER_SUBSTITUTION_IN', $effEntry);
                    }
                } else {
                    $m['participation_state'] = self::STATE_ON_BENCH;
                }
                return;
            }

            // Caso B: reserva novo programado pelo motor (sem entrada futura nem conflito histórico)
            if ($minute >= $entry && $minute < $exit) {
                $m['participation_state'] = self::STATE_ON_FIELD;
                $m['entered_on_field'] = true;
                if (empty($m['sub_in_recorded'])) {
                    $m['sub_in_recorded'] = true;
                    $m['log'][] = ['minute' => $entry, 'text' => "{$entry}' | Você entra em campo no lugar de um companheiro.", 'source' => 'engine'];
                    Game::emitSoundEvent($m, $g, 'PLAYER_SUBSTITUTION_IN', $entry);
                }
                return;
            }
        }

        // Checagem de saída por substituição (idempotente)
        if ($state === self::STATE_ON_FIELD && $exit !== null && $exit > 0 && $exit < 90 && $minute >= $exit) {
            $m['participation_state'] = self::STATE_SUBSTITUTED_OUT;
            if (empty($m['exit_reason'])) {
                $m['exit_reason'] = 'tactical';
            }
            if (empty($m['sub_out_recorded'])) {
                $m['sub_out_recorded'] = true;
                $m['log'][] = ['minute' => $exit, 'text' => "{$exit}' | Você é substituído após participar da partida.", 'source' => 'engine'];
                Game::emitSoundEvent($m, $g, 'PLAYER_SUBSTITUTION_OUT', $exit);
            }
            return;
        }

        // Encerramento efetivo da partida: FULL_TIME vinculado ao status 'finalizada' apenas para quem já estava ON_FIELD
        // (nunca fabrica entered_on_field=true retroativamente no encerramento)
        if ($isFinished) {
            if ($state === self::STATE_ON_FIELD) {
                $m['participation_state'] = self::STATE_FULL_TIME;
            } elseif ($state === self::STATE_ON_BENCH) {
                $m['participation_state'] = self::STATE_ON_BENCH;
                if (empty($m['unused_bench_logged'])) {
                    $m['unused_bench_logged'] = true;
                    $m['log'][] = ['minute' => max(90, $minute), 'text' => 'Você permaneceu no banco e não entrou em campo.'];
                }
            }
            return;
        }

        if ($state === self::STATE_STARTING && $validWindow && $minute >= $entry && $minute < $exit) {
            $m['participation_state'] = self::STATE_ON_FIELD;
            $m['entered_on_field'] = true;
        }
    }

    /**
     * Calcula minutos estatísticos efetivamente disputados sem adulterar entry/exit.
     * Distingue escalação planejada, entrada efetiva, tempo disputado e encerramento.
     * Rejeita escalações desconhecidas sem estado canônico e intervalos inválidos.
     */
    public static function playedMinutes(array $m): int {
        if (in_array($m['status'] ?? '', ['agendada', 'pre_jogo'], true)) {
            return 0;
        }

        $state = $m['participation_state'] ?? null;
        $lineup = (string)($m['lineup'] ?? '');

        // Estados e escalações sem entrada efetiva em campo nunca geram minutagem
        if (in_array($state, [self::STATE_SUSPENDED, self::STATE_NOT_SELECTED, self::STATE_ON_BENCH, self::STATE_STARTING], true)
            || in_array($lineup, ['suspenso', 'não relacionado', 'nao_relacionado'], true)
        ) {
            return 0;
        }

        $hasCanonicalState = is_string($state) && $state !== '';
        if ($hasCanonicalState
            && !in_array($state, [self::STATE_ON_FIELD, self::STATE_FULL_TIME, self::STATE_SUBSTITUTED_OUT, self::STATE_SENT_OFF], true)
        ) {
            return 0;
        }

        if (!isset($m['entry'], $m['exit']) || !is_numeric($m['entry']) || !is_numeric($m['exit'])) {
            return 0;
        }

        $entry = (int)$m['entry'];
        $exit = (int)$m['exit'];
        $matchMinute = isset($m['minute']) && is_numeric($m['minute']) ? (int)$m['minute'] : null;

        // Validação estrita de limites temporais: não fabrica minutos em intervalos inválidos
        if ($entry < 0 || $entry >= 90 || $exit < $entry || $exit > self::MAX_VALID_MINUTE) {
            return 0;
        }
        if ($exit > 90 && ($matchMinute === null || $matchMinute < $exit)) {
            return 0;
        }

        // Save legado sem estado canônico: rejeita escalação desconhecida e exige entrada efetiva para reserva
        if (!$hasCanonicalState) {
            if (!in_array($lineup, ['titular', 'reserva', 'banco'], true)) {
                return 0;
            }
            if (in_array($lineup, ['reserva', 'banco'], true) && !self::hasEntryEvidence($m)) {
                return 0;
            }
        }

        $entryInfo = self::resolveEntry($m);
        if ($entryInfo['status'] === 'conflict') {
            return 0;
        }
        $effectiveEntry = ($entryInfo['status'] === 'valid' && $entryInfo['minute'] !== null) ? $entryInfo['minute'] : $entry;
        if ($effectiveEntry < 0 || $effectiveEntry >= 90 || $exit < $effectiveEntry) {
            return 0;
        }

        $exitInfo = self::resolveExit($m);

        // Saída confirmada ou conflito de saída impede presumir o horário planejado (90') como horário real.
        // Utiliza exclusivamente a reconciliação canônica (resolveExit): conflito de causa/horário ou minuto ausente retorna 0.
        if ($exitInfo['status'] !== 'none') {
            $entryDemonstrated = ($lineup === 'titular' && $effectiveEntry === 0) || self::hasEntryEvidence($m);
            if (!$entryDemonstrated) {
                return 0;
            }

            if ($exitInfo['status'] !== 'valid' || $exitInfo['minute'] === null) {
                return 0;
            }

            $effectiveExit = $exitInfo['minute'];
            $raw = $effectiveExit - $effectiveEntry;
            if ($raw > 0) {
                return $raw;
            }
            if ($raw < 0) {
                return 0;
            }
            return self::hasEntryEvidence($m) ? 1 : 0;
        }

        $raw = $exit - $effectiveEntry;
        if ($raw > 0) {
            return $raw;
        }

        // Piso estatístico de 1 minuto exclusivamente quando há evidência explícita de entrada/atuação real
        // no mesmo minuto da entrada (estados terminais isolados sem evidência retornam 0).
        return self::hasEntryEvidence($m) ? 1 : 0;
    }

    /**
     * Verifica se o atleta efetivamente permaneceu em campo até o término da partida
     * (elegibilidade para cobrança em disputa de pênaltis).
     * Exige entrada comprovada e permanência até o encerramento; nunca aceita estatística isolada
     * ou apenas stats.minutes > 0 como prova de permanência final.
     */
    public static function finishedOnField(array $m): bool {
        if (($m['status'] ?? '') !== 'finalizada') {
            return false;
        }

        if (self::isSentOff($m) || self::hasExitMarker($m)) {
            return false;
        }

        $entryInfo = self::resolveEntry($m);
        if ($entryInfo['status'] === 'conflict' || $entryInfo['pending_future'] > 0) {
            return false;
        }

        $lineup = (string)($m['lineup'] ?? '');
        if (in_array($lineup, ['suspenso', 'não relacionado', 'nao_relacionado', 'substituído'], true)) {
            return false;
        }

        if (!isset($m['entry'], $m['exit']) || !is_numeric($m['entry']) || !is_numeric($m['exit'])) {
            return false;
        }

        $entry = ($entryInfo['status'] === 'valid' && $entryInfo['minute'] !== null) ? $entryInfo['minute'] : (int)$m['entry'];
        $exit = (int)$m['exit'];
        $matchMinute = isset($m['minute']) && is_numeric($m['minute']) ? (int)$m['minute'] : null;

        if ($entry < 0 || $entry >= 90 || $exit < 90 || $exit > self::MAX_VALID_MINUTE) {
            return false;
        }
        if ($exit > 90 && ($matchMinute === null || $matchMinute < $exit)) {
            return false;
        }

        $st = is_array($m['stats'] ?? null) ? $m['stats'] : [];
        $recordedMinutes = (int)($st['minutes'] ?? 0);
        $expectedMinutes = $exit - $entry;
        $state = $m['participation_state'] ?? null;

        if (is_string($state) && $state !== '') {
            // Em partida finalizada com estado canônico, apenas FULL_TIME comprova permanência no apito final
            if ($state !== self::STATE_FULL_TIME) {
                return false;
            }
            if (self::hasEntryEvidence($m)) {
                return true;
            }
            // Compatibilidade conservadora com registros FULL_TIME sem flag de entrada, exigindo escalação e minutagem + nota coerentes
            return in_array($lineup, ['titular', 'reserva'], true)
                && ($lineup === 'titular' ? $entry === 0 : $entry > 0)
                && $recordedMinutes === $expectedMinutes
                && (float)($st['rating'] ?? 0) > 0;
        }

        // Save legado sem participation_state: comportamento conservador, nunca aceita escalação desconhecida
        // nem estatística isolada (ex.: fouls=1) ou stats.minutes > 0 isolado.
        if ($lineup === 'reserva') {
            return self::hasEntryEvidence($m)
                && $entry > 0
                && $recordedMinutes === $expectedMinutes;
        }

        if ($lineup === 'titular') {
            return $entry === 0
                && $recordedMinutes === $expectedMinutes
                && (self::hasEntryEvidence($m) || (float)($st['rating'] ?? 0) > 0);
        }

        return false;
    }

    /**
     * Decisão canônica única que autoriza atuação esportiva do protagonista em campo.
     * Considera conjuntamente status, estado canônico, escalação reconhecida, evidência de entrada,
     * ausência de saída/expulsão e compatibilidade temporal (incluindo acréscimos em STATE_ON_FIELD).
     * Nunca utiliza fallback permissivo para escalações desconhecidas nem promove ON_BENCH para ON_FIELD.
     */
    public static function canActOnField(array $m): bool {
        if (($m['status'] ?? '') !== 'em_andamento') {
            return false;
        }

        if (self::isSentOff($m) || self::hasExitMarker($m)) {
            return false;
        }

        $entryInfo = self::resolveEntry($m);
        if ($entryInfo['status'] === 'conflict' || $entryInfo['pending_future'] > 0) {
            return false;
        }

        $lineup = (string)($m['lineup'] ?? '');
        if (in_array($lineup, ['suspenso', 'não relacionado', 'nao_relacionado', 'substituído'], true)) {
            return false;
        }

        if (!isset($m['minute'], $m['entry'], $m['exit'])
            || !is_numeric($m['minute'])
            || !is_numeric($m['entry'])
            || !is_numeric($m['exit'])
        ) {
            return false;
        }

        $minute = (int)$m['minute'];
        $entry = ($entryInfo['status'] === 'valid' && $entryInfo['minute'] !== null) ? $entryInfo['minute'] : (int)$m['entry'];
        $exit = (int)$m['exit'];

        if ($entry < 0 || $entry >= 90 || $exit <= $entry || $exit > self::MAX_VALID_MINUTE) {
            return false;
        }

        // Elegibilidade esportiva estrita: nunca autoriza decisão quando minute < entry efetivo ou minute >= exit
        if ($minute < $entry || $minute >= $exit) {
            return false;
        }

        $state = $m['participation_state'] ?? null;
        $hasCanonicalState = is_string($state) && $state !== '';

        if ($hasCanonicalState) {
            return $state === self::STATE_ON_FIELD;
        }

        // Reconciliação explícita para saves legados sem participation_state:
        // exige escalação explicitamente reconhecida (titular ou reserva com entrada comprovada e já ocorrida).
        if ($lineup === 'titular') {
            return true;
        }
        if (in_array($lineup, ['reserva', 'banco'], true)) {
            return $entryInfo['status'] === 'valid';
        }

        return false;
    }

    public static function isOnField(array $m): bool {
        return self::canActOnField($m);
    }
}

