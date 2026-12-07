<?php
declare(strict_types=1);

/**
 * Gestão do Sistema Disciplinar (Faltas, Cartões e Suspensões)
 * Respeita estritamente o regulamento das competições e previne suspensões universais arbitrárias.
 * Diferencia expulsão em campo (partida atual) de suspensão disciplinar futura.
 */
final class MatchDiscipline {
    /**
     * Política disciplinar universal provisória do jogo (C06 / R10-F05-HOM-001-R2).
     * Centralizada, parametrizável e versionada, distinguida dos regulamentos oficiais das competições
     * e preparada para substituição futura por regras específicas provenientes do RumoHub.
     */
    public const PROVISIONAL_POLICY_VERSION = 'rumo10-discipline-universal-v1';
    public const PROVISIONAL_POLICY_ACTIVE = true;
    public const PROVISIONAL_UNIVERSAL_POLICY = [
        'policy_version' => self::PROVISIONAL_POLICY_VERSION,
        'policy_origin' => 'provisional_universal_game_policy',
        'yellow_suspension_threshold' => 3,
        'yellow_accumulation_suspension' => 1,
        'second_yellow_suspension' => 1,
        'direct_red_suspension' => 1,
    ];

    /**
     * Verifica se o atleta possui suspensão ativa para a partida da competição informada.
     */
    public static function isSuspended(array $g, string $competitionId): bool {
        return (int)($g['disciplinary'][$competitionId]['pending_suspension'] ?? 0) > 0;
    }

    /**
     * Verifica se um atleta coletivo específico (companheiro ou adversário) possui suspensão ativa na competição.
     */
    public static function isCollectiveAthleteSuspended(array $g, string $competitionId, string $club, string $athleteId): bool {
        return (int)($g['collective_disciplinary'][$competitionId][$club][$athleteId]['pending_suspension'] ?? 0) > 0;
    }

    /**
     * Retorna a motivação regulamentar da suspensão
     */
    public static function suspensionReason(array $g, string $competitionId): string {
        return (string)($g['disciplinary'][$competitionId]['suspension_reason'] ?? '');
    }

    /**
     * Consulta o regulamento específico cadastrado no catálogo da competição (preservado para uso futuro via RumoHub),
     * sem ativá-lo automaticamente enquanto a política universal provisória estiver vigente.
     */
    public static function specificCompetitionRules(string $competitionId): ?array {
        $catalog = class_exists('Competition') ? Competition::catalog() : [];
        $specific = $catalog[$competitionId]['disciplinary']
            ?? $catalog[$competitionId]['rules']['disciplinary']
            ?? null;
        if (!is_array($specific) || $specific === []) {
            return null;
        }
        return $specific + [
            'policy_origin' => 'competition_specific_official',
            'policy_version' => (string)($specific['policy_version'] ?? 'competition-catalog-v1'),
        ];
    }

    /**
     * Consulta os parâmetros regulamentares aplicáveis à competição.
     * Durante a vigência da política universal provisória (PROVISIONAL_POLICY_ACTIVE === true),
     * aplica uniformemente PROVISIONAL_UNIVERSAL_POLICY (3 amarelos / 2º amarelo / vermelho direto = 1 partida),
     * preservando eventuais regulamentos específicos existentes para ativação futura.
     */
    public static function competitionRules(string $competitionId, bool $useSpecificWhenAvailable = false): array {
        if ($useSpecificWhenAvailable || !self::PROVISIONAL_POLICY_ACTIVE) {
            $specific = self::specificCompetitionRules($competitionId);
            if ($specific !== null) {
                return $specific;
            }
        }
        return self::PROVISIONAL_UNIVERSAL_POLICY;
    }

    private const BEHAVIORAL_CONTEXTS = ['simulation', 'dissent', 'argument'];

    /**
     * Retorna o lado do protagonista na partida ('home' ou 'away').
     */
    public static function protagonistSide(array $g, array $m): string {
        return (($m['home'] ?? '') === ($g['club'] ?? '')) ? 'home' : 'away';
    }

    /**
     * Infere estritamente os cartões individuais comprovados do protagonista a partir de stats e classifyExpulsion(),
     * sem assumir que stats['cards'] equivale a amarelos em expulsões diretas ou de subtipo desconhecido.
     *
     * @return array{yellow:int,red:int,yellow_unknown:bool,conflict:bool}
     */
    public static function inferProvenProtagonistCards(array $m): array {
        $st = is_array($m['stats'] ?? null) ? $m['stats'] : [];
        $expClass = self::classifyExpulsion($m);
        $isConflict = ($expClass['outcome'] === 'conflict');
        $pRed = (!$isConflict && ($expClass['outcome'] !== 'none' || (int)($st['red_cards'] ?? 0) > 0)) ? 1 : 0;

        $pYellow = 0;
        $yellowUnknown = false;
        if (array_key_exists('yellow_cards', $st) && is_numeric($st['yellow_cards'])) {
            $pYellow = max(0, (int)$st['yellow_cards']);
        } elseif ((int)($st['second_yellow'] ?? 0) > 0 || $expClass['outcome'] === 'second_yellow') {
            $pYellow = 2;
        } elseif ($pRed === 0 && !$isConflict) {
            // Sem expulsão: cards representa advertências amarelas comprovadas (ex.: save legado com cards=1)
            $pYellow = max(0, (int)($st['cards'] ?? 0));
        } elseif ($expClass['outcome'] === 'direct_red' && isset($st['cards']) && is_numeric($st['cards'])) {
            // Vermelho direto em save legado: cards = yellow_cards + 1 -> amarelos prévios = max(0, cards - 1)
            $pYellow = max(0, (int)$st['cards'] - 1);
        } else {
            // Subtipo desconhecido ou conflito com apenas cards legado: preservar incerteza sem inventar amarelos
            $yellowUnknown = ((int)($st['cards'] ?? 0) > 0);
        }

        return [
            'yellow' => $pYellow,
            'red' => $pRed,
            'yellow_unknown' => $yellowUnknown,
            'conflict' => $isConflict,
        ];
    }

    /**
     * Reconcilia stats individuais do protagonista antes de aplicar nova sanção (F05-AUD-04-01),
     * garantindo que save legado com cards=1 (sem yellow_cards) reconheça a advertência prévia.
     *
     * @return array{yellow:int,red:int,yellow_unknown:bool,conflict:bool}
     */
    public static function reconcileIndividualStats(array &$m): array {
        $inferred = self::inferProvenProtagonistCards($m);
        if (!isset($m['stats']) || !is_array($m['stats'])) {
            $m['stats'] = Schedule::stats();
        }
        $st = &$m['stats'];
        if (!array_key_exists('yellow_cards', $st) && !$inferred['yellow_unknown'] && !$inferred['conflict']) {
            $st['yellow_cards'] = $inferred['yellow'];
        }
        if (!array_key_exists('red_cards', $st) && !$inferred['conflict']) {
            $st['red_cards'] = $inferred['red'];
        }
        unset($st);
        return $inferred;
    }

    /**
     * Captura baseline disciplinar pré-existente de saves legados em andamento antes de criar disciplinary_events,
     * preservando cartões/expulsões/agregados anteriores sem fabricar eventos históricos.
     * R4 / F05-AUD-04-01 / F05-AUD-05-01: reconcilia cartões comprovados do protagonista e grava protagonist_side
     * para permitir reconciliação bidirecional com writers anteriores sem duplicação.
     */
    public static function ensureLedgerInitialized(array &$m, ?array $g = null): void {
        if ($g !== null && !empty($g['club']) && empty($m['protagonist_side'])) {
            $m['protagonist_side'] = self::protagonistSide($g, $m);
        }
        if (isset($m['disciplinary_events']) && is_array($m['disciplinary_events'])) {
            return;
        }
        $baseline = [];
        foreach (['home_yellow', 'away_yellow', 'home_red', 'away_red'] as $k) {
            if (array_key_exists($k, $m) && is_numeric($m[$k])) {
                $baseline[$k] = max(0, (int)$m[$k]);
            }
        }
        $ownSide = (string)($m['protagonist_side'] ?? (($g !== null && !empty($g['club'])) ? self::protagonistSide($g, $m) : ''));
        if ($ownSide !== '') {
            $inferred = self::inferProvenProtagonistCards($m);
            $pYellow = $inferred['yellow'];
            $pRed = $inferred['red'];

            if ($inferred['conflict']) {
                $baseline['legacy_conflict'] = true;
            }
            if ($inferred['yellow_unknown']) {
                $baseline['legacy_yellow_unknown'] = true;
            }
            if ($pYellow > 0) {
                $baseline['protagonist_yellow'] = $pYellow;
                if (array_key_exists($ownSide . '_yellow', $baseline) && $baseline[$ownSide . '_yellow'] < $pYellow) {
                    $baseline['inconsistent_legacy_aggregate'] = true;
                    $baseline[$ownSide . '_yellow'] = $pYellow;
                } elseif (!array_key_exists($ownSide . '_yellow', $baseline)) {
                    $baseline[$ownSide . '_yellow'] = $pYellow;
                }
            }
            if ($pRed > 0) {
                $baseline['protagonist_red'] = $pRed;
                if (array_key_exists($ownSide . '_red', $baseline) && $baseline[$ownSide . '_red'] < $pRed) {
                    $baseline['inconsistent_legacy_aggregate'] = true;
                    $baseline[$ownSide . '_red'] = $pRed;
                } elseif (!array_key_exists($ownSide . '_red', $baseline)) {
                    $baseline[$ownSide . '_red'] = $pRed;
                }
            }
            if (!empty($m['team_reduced']) && ($m['expulsion_on_field'] ?? null) !== false && !$inferred['conflict']) {
                $baseline['legacy_on_field_red'] = [
                    'side' => $ownSide,
                    'minute' => max(0, (int)($m['red_card_minute'] ?? 0)),
                ];
            }
        }
        if ($baseline !== []) {
            $m['legacy_discipline_baseline'] = $baseline;
        }
        $m['disciplinary_events'] = [];
    }

    /**
     * Registra evento disciplinar canônico na lista da partida de forma idempotente.
     *
     * @param array<string,mixed> $event
     * @return array{recorded:bool,event:array<string,mixed>}
     */
    public static function appendEvent(array &$m, array $event, ?array $g = null): array {
        self::ensureLedgerInitialized($m, $g);
        $id = (string)($event['id'] ?? '');
        $occ = (string)($event['occurrence_key'] ?? '');
        foreach ($m['disciplinary_events'] as $existing) {
            if (!is_array($existing)) {
                continue;
            }
            if (($id !== '' && ($existing['id'] ?? '') === $id)
                || ($occ !== '' && ($existing['occurrence_key'] ?? '') === $occ)
            ) {
                return ['recorded' => false, 'event' => $existing];
            }
        }
        $m['disciplinary_events'][] = $event;
        self::syncCollectiveCounters($m, $g);
        return ['recorded' => true, 'event' => $event];
    }

    /**
     * Recalcula os contadores coletivos canônicos (home_yellow, away_yellow, home_red, away_red)
     * e minutos de expulsão em campo a partir de legacy_discipline_baseline + disciplinary_events
     * + eventuais mutações legítimas realizadas por um writer anterior em stats/team_reduced (F05-AUD-05-01),
     * sem duplicação e sem fabricar eventos históricos.
     */
    public static function syncCollectiveCounters(array &$m, ?array $g = null): void {
        if (!isset($m['disciplinary_events']) || !is_array($m['disciplinary_events'])) {
            return;
        }
        if ($g !== null && !empty($g['club']) && empty($m['protagonist_side'])) {
            $m['protagonist_side'] = self::protagonistSide($g, $m);
        }
        $base = is_array($m['legacy_discipline_baseline'] ?? null) ? $m['legacy_discipline_baseline'] : [];
        $counts = [
            'home_yellow' => (int)($base['home_yellow'] ?? 0),
            'away_yellow' => (int)($base['away_yellow'] ?? 0),
            'home_red' => (int)($base['home_red'] ?? 0),
            'away_red' => (int)($base['away_red'] ?? 0),
        ];
        $onFieldRedMinutes = ['home' => [], 'away' => []];
        $hasProtagLegacyOnFieldRed = false;
        if (isset($base['legacy_on_field_red']) && is_array($base['legacy_on_field_red'])) {
            $lSide = (($base['legacy_on_field_red']['side'] ?? 'home') === 'away') ? 'away' : 'home';
            $onFieldRedMinutes[$lSide][] = max(0, (int)($base['legacy_on_field_red']['minute'] ?? 0));
            $hasProtagLegacyOnFieldRed = true;
        }
        $accountedProtagY = (int)($base['protagonist_yellow'] ?? 0);
        $accountedProtagR = (int)($base['protagonist_red'] ?? 0);
        $hasProtagStructuredOnFieldRed = false;
        $hasProtagStructuredOffFieldRed = false;

        $seenEventIds = [];
        $seenOccKeys = [];
        foreach ($m['disciplinary_events'] as $ev) {
            if (!is_array($ev)) {
                continue;
            }
            $eid = (string)($ev['id'] ?? '');
            $occ = (string)($ev['occurrence_key'] ?? '');
            if (($eid !== '' && isset($seenEventIds[$eid])) || ($occ !== '' && isset($seenOccKeys[$occ]))) {
                continue;
            }
            if ($eid !== '') {
                $seenEventIds[$eid] = true;
            }
            if ($occ !== '') {
                $seenOccKeys[$occ] = true;
            }
            $side = ($ev['side'] ?? 'home') === 'away' ? 'away' : 'home';
            $actor = (string)($ev['actor'] ?? '');
            $card = $ev['card'] ?? null;
            if ($card === 'yellow') {
                $counts[$side . '_yellow']++;
                if ($actor === 'protagonist') $accountedProtagY++;
            } elseif ($card === 'second_yellow') {
                $counts[$side . '_yellow']++;
                $counts[$side . '_red']++;
                if ($actor === 'protagonist') { $accountedProtagY++; $accountedProtagR++; }
                if (!empty($ev['on_field'])) {
                    $onFieldRedMinutes[$side][] = max(0, (int)($ev['minute'] ?? 0));
                    if ($actor === 'protagonist') $hasProtagStructuredOnFieldRed = true;
                } elseif ($actor === 'protagonist') {
                    $hasProtagStructuredOffFieldRed = true;
                }
            } elseif ($card === 'direct_red') {
                $counts[$side . '_red']++;
                if ($actor === 'protagonist') $accountedProtagR++;
                if (!empty($ev['on_field'])) {
                    $onFieldRedMinutes[$side][] = max(0, (int)($ev['minute'] ?? 0));
                    if ($actor === 'protagonist') $hasProtagStructuredOnFieldRed = true;
                } elseif ($actor === 'protagonist') {
                    $hasProtagStructuredOffFieldRed = true;
                }
            }
        }

        // F05-AUD-05-02: deduplicação estrita por identidade e proveniência (nunca pelo minuto).
        // Evidência individual externa do protagonista entra somente se ainda não representada
        // em evento estruturado do protagonista nem na baseline legada, e sem conflito contraditório.
        $ownSide = (string)($m['protagonist_side'] ?? (($g !== null && !empty($g['club'])) ? self::protagonistSide($g, $m) : ''));
        if ($ownSide !== '') {
            $proven = self::inferProvenProtagonistCards($m);
            $extDeltaY = max(0, $proven['yellow'] - $accountedProtagY);
            $extDeltaR = max(0, $proven['red'] - $accountedProtagR);
            if ($extDeltaY > 0) {
                $counts[$ownSide . '_yellow'] += $extDeltaY;
            }
            if ($extDeltaR > 0) {
                $counts[$ownSide . '_red'] += $extDeltaR;
            }
            $hasExternalProtagOnFieldRed = !$hasProtagStructuredOnFieldRed
                && !$hasProtagStructuredOffFieldRed
                && !$hasProtagLegacyOnFieldRed
                && !$proven['conflict']
                && !empty($m['team_reduced'])
                && ($m['expulsion_on_field'] ?? null) !== false;
            if ($hasExternalProtagOnFieldRed) {
                $onFieldRedMinutes[$ownSide][] = max(0, (int)($m['red_card_minute'] ?? 0));
            }
        }

        sort($onFieldRedMinutes['home']);
        sort($onFieldRedMinutes['away']);
        $m['home_yellow'] = $counts['home_yellow'];
        $m['away_yellow'] = $counts['away_yellow'];
        $m['home_red'] = $counts['home_red'];
        $m['away_red'] = $counts['away_red'];
        $m['home_on_field_red_minutes'] = $onFieldRedMinutes['home'];
        $m['away_on_field_red_minutes'] = $onFieldRedMinutes['away'];
    }

    /**
     * Retorna os minutos ordenados de expulsões em campo por equipe (home/away),
     * preservando multiplicidade de expulsões distintas no mesmo minuto (F05-AUD-05-02)
     * e retrocompatibilidade com partidas legadas.
     *
     * @return array{home:list<int>,away:list<int>}
     */
    public static function onFieldRedMinutes(array $m, ?string $protagonistClub = null): array {
        $out = ['home' => [], 'away' => []];
        $hasLedger = isset($m['disciplinary_events']) && is_array($m['disciplinary_events']);
        if ($hasLedger) {
            // Fonte única de verdade: projeta por identidade e proveniência a partir de baseline + ledger + evidência externa
            $copy = $m;
            $gHint = ($protagonistClub !== null && $protagonistClub !== '') ? ['club' => $protagonistClub] : null;
            self::syncCollectiveCounters($copy, $gHint);
            $out['home'] = array_values(array_map('intval', $copy['home_on_field_red_minutes'] ?? []));
            $out['away'] = array_values(array_map('intval', $copy['away_on_field_red_minutes'] ?? []));
            return $out;
        }

        $hasExplicitArrays = array_key_exists('home_on_field_red_minutes', $m)
            || array_key_exists('away_on_field_red_minutes', $m);
        if ($hasExplicitArrays) {
            $out['home'] = array_values(array_map('intval', $m['home_on_field_red_minutes'] ?? []));
            $out['away'] = array_values(array_map('intval', $m['away_on_field_red_minutes'] ?? []));
            sort($out['home']);
            sort($out['away']);
            return $out;
        }

        // Fallback legado puro (sem ledger nem arrays estruturados)
        $ownSide = (string)($m['protagonist_side'] ?? '');
        if ($ownSide === '' && $protagonistClub !== null && $protagonistClub !== '') {
            $ownSide = (($m['home'] ?? '') === $protagonistClub) ? 'home' : 'away';
        }
        if ($ownSide !== ''
            && !empty($m['team_reduced'])
            && ($m['expulsion_on_field'] ?? null) !== false
            && self::classifyExpulsion($m)['outcome'] !== 'conflict'
        ) {
            $out[$ownSide][] = max(0, (int)($m['red_card_minute'] ?? 0));
            sort($out[$ownSide]);
        }
        return $out;
    }

    /**
     * Consolida os contadores coletivos no encerramento da partida sem sobrescrever eventos já registrados.
     * Idempotente via collective_cards_finalized.
     */
    public static function finalizeOfficialCounters(array $g, array &$m): void {
        if (!empty($m['collective_cards_finalized'])) {
            return;
        }
        if (isset($m['disciplinary_events']) && is_array($m['disciplinary_events'])) {
            self::syncCollectiveCounters($m, $g);
            $m['collective_cards_finalized'] = true;
            return;
        }
        // Fallback para partidas sem disciplinary_events (ex.: encerramento sintético/legado)
        if (!empty($g['official'])) {
            $side = self::protagonistSide($g, $m);
            $inferred = self::inferProvenProtagonistCards($m);
            $playerYellows = $inferred['yellow'];
            $playerRed = $inferred['red'];
            $m['home_yellow'] = (int)($m['home_yellow'] ?? 0);
            $m['away_yellow'] = (int)($m['away_yellow'] ?? 0);
            $m['home_red'] = (int)($m['home_red'] ?? 0);
            $m['away_red'] = (int)($m['away_red'] ?? 0);
            $m[$side . '_yellow'] = max($m[$side . '_yellow'], $playerYellows);
            $m[$side . '_red'] = max($m[$side . '_red'], $playerRed);
            $m['collective_cards_finalized'] = true;
        }
    }

    /**
     * Ponto central de avaliação disciplinar de uma decisão do protagonista em campo.
     * Garante no máximo uma consequência disciplinar por decisão (elimina sobreposição de gatilhos).
     * Não converte falhas técnicas puras (passe/chute/drible) em cartões.
     *
     * @param array<string,mixed> $ctx
     * @return array{card:?string,text:string,late_tackle_note:bool,sound_event_id?:string,event_id?:string}
     */
    public static function evaluateDecision(array &$g, array &$m, array $ctx): array {
        $empty = ['card' => null, 'text' => '', 'late_tackle_note' => false];
        if (MatchParticipation::resolveExit($m)['status'] !== 'none') {
            return $empty;
        }

        $sid = (int)($ctx['sid'] ?? 0);
        $choice = (int)($ctx['choice'] ?? -1);
        $option = is_array($ctx['option'] ?? null) ? $ctx['option'] : [];
        $type = (string)($ctx['type'] ?? 'social');
        $onBall = !empty($ctx['on_ball']);
        $roll = is_array($ctx['roll'] ?? null) ? $ctx['roll'] : ['success' => true, 'class' => 'normal', 'roll' => 50];
        $minute = (int)($m['minute'] ?? 0);
        $season = (int)($g['season'] ?? 1);
        $round = (int)($g['round'] ?? ($m['round'] ?? 1));
        $version = (int)($ctx['version'] ?? ($g['version'] ?? 0));
        $occKey = (string)($ctx['occurrence_key'] ?? "cmd:s{$season}:r{$round}:v{$version}:m{$minute}:sid{$sid}:c{$choice}");
        $riscoCartao = (int)($g['states']['risco_cartao'] ?? 0);
        $energia = (int)($g['states']['energia'] ?? 80);
        $foco = (int)($g['states']['foco'] ?? 50);

        // 1. Disputa de bola em desarme malsucedido -> avalia falta, amarelo ou vermelho direto (jogo brusco grave)
        // Aplica-se a todas as 6 posições jogáveis conforme o contexto da jogada, gravidade e estados existentes.
        if (!$roll['success'] && $onBall && $type === 'desarme') {
            $rawRoll = (int)($roll['roll'] ?? 85);
            $rollPct = ($rawRoll > 100) ? ($rawRoll / 100.0) : (float)$rawRoll;
            if (($roll['class'] ?? '') === 'falha_grave') {
                $severeThreshold = 96.0;
                if ($riscoCartao >= 55 || ($energia < 30 && $foco < 30)) {
                    $severeThreshold = 92.0;
                }
                $redProb = ($rollPct >= $severeThreshold) ? ($riscoCartao >= 55 ? 25 : 18) : 0;
                if ($redProb > 0 && random_int(1, 100) <= $redProb) {
                    $res = self::recordFoul($g, $m, 'serious_foul_play', true, $occKey);
                    return $res + ['late_tackle_note' => true];
                }
                $yellowChance = min(55, 38 + intdiv($riscoCartao, 8));
                if (random_int(1, 100) <= $yellowChance) {
                    $res = self::recordFoul($g, $m, 'late_tackle', false, $occKey);
                    return $res + ['late_tackle_note' => true];
                }
                $res = self::recordFoul($g, $m, 'tactical', false, $occKey);
                return $res + ['late_tackle_note' => true];
            }

            // Falha comum em desarme: parte das vezes o marcador é superado limpamente; parte gera falta tática ou amarelo
            $foulChance = min(60, 32 + intdiv($riscoCartao, 4) + ($energia < 40 ? 10 : 0) + ($foco < 35 ? 6 : 0));
            if (random_int(1, 100) <= $foulChance) {
                $yellowChance = min(45, 22 + intdiv($riscoCartao, 4) + ($energia < 35 ? 8 : 0));
                if (random_int(1, 100) <= $yellowChance) {
                    $res = self::recordFoul($g, $m, 'late_tackle', false, $occKey);
                    return $res + ['late_tackle_note' => true];
                }
                $res = self::recordFoul($g, $m, 'tactical', false, $occKey);
                return $res + ['late_tackle_note' => true];
            }
            return $empty;
        }

        // 2. Simulação malsucedida (situação 7, alternativa 3)
        if ($sid === 7 && $choice === 3 && !$roll['success']) {
            if (($roll['class'] ?? '') === 'falha_grave' || random_int(1, 100) <= 25) {
                $res = self::recordFoul($g, $m, 'simulation', false, $occKey);
                return $res + ['late_tackle_note' => false];
            }
            return $empty;
        }

        // 3. Confronto / reclamação em situação específica (situação 8, alternativas 0 e 2)
        if ($sid === 8 && in_array($choice, [0, 2], true)) {
            if ($choice === 0) {
                $redChance = $riscoCartao >= 40 ? 20 : 12;
                $r = random_int(1, 100);
                if ($r <= $redChance) {
                    $res = self::recordFoul($g, $m, 'violent_conduct', true, $occKey);
                    return $res + ['late_tackle_note' => false];
                }
                if ($r <= 65) {
                    $res = self::recordFoul($g, $m, 'dissent', false, $occKey);
                    return $res + ['late_tackle_note' => false];
                }
                $res = self::recordFoul($g, $m, 'minor', false, $occKey);
                return ['card' => null, 'text' => '', 'late_tackle_note' => false, 'event_id' => $res['event_id'] ?? ''];
            }
            if (random_int(1, 100) <= 65) {
                $res = self::recordFoul($g, $m, 'dissent', false, $occKey);
                return $res + ['late_tackle_note' => false];
            }
            $res = self::recordFoul($g, $m, 'minor', false, $occKey);
            return ['card' => null, 'text' => '', 'late_tackle_note' => false, 'event_id' => $res['event_id'] ?? ''];
        }

        // 4. Alternativa explicitamente marcada com card_risk ou código comportamental 'reclamar' (advertência, nunca agressão direta)
        if (!empty($option['card_risk'])) {
            $cardRisk = (int)$option['card_risk'];
            $chance = min(50, $cardRisk + intdiv($riscoCartao, 5));
            if (random_int(1, 100) <= $chance) {
                $res = self::recordFoul($g, $m, 'argument', false, $occKey);
                return $res + ['late_tackle_note' => false];
            }
        } elseif (($option['code'] ?? '') === 'reclamar') {
            $chance = min(35, 15 + intdiv($riscoCartao, 5));
            if (random_int(1, 100) <= $chance) {
                $res = self::recordFoul($g, $m, 'dissent', false, $occKey);
                return $res + ['late_tackle_note' => false];
            }
        }

        return $empty;
    }

    /**
     * Inicializa slots de atletas da equipe vinculando-os de maneira persistente aos elencos existentes
     * (ClubSquad::players), respeitando atletas coletivos suspensos na competição (C01 / C07).
     * Garante que 1º e 2º amarelo do mesmo slot pertençam sempre ao mesmo atleta e que atleta expulso não receba novos cartões.
     */
    private static function ensureCollectiveState(array &$m, string $ownSide, ?array $g = null): void {
        if (!isset($m['collective_discipline_state']) || !is_array($m['collective_discipline_state'])) {
            $m['collective_discipline_state'] = [];
        }
        $cid = (string)($m['competition'] ?? ($g['competition_id'] ?? 'legacy'));
        $protagNameLower = mb_strtolower(trim((string)($g['name'] ?? '')));

        foreach (['home', 'away'] as $side) {
            if (!isset($m['collective_discipline_state'][$side]['slots'])) {
                $prefix = ($side === 'home') ? 'H' : 'A';
                // 10 companheiros no lado do protagonista; 11 adversários no lado oposto
                $count = ($side === $ownSide) ? 10 : 11;
                $slots = [];
                $rosterBind = [];
                $suspendedList = [];
                $club = (string)($m[$side] ?? '');

                $eligiblePlayers = [];
                if ($club !== '' && class_exists('ClubSquad')) {
                    try {
                        $squad = ClubSquad::players($club);
                        usort($squad, static fn(array $a, array $b): int => ((int)($b['overall'] ?? 0) <=> (int)($a['overall'] ?? 0)) ?: strcmp((string)($a['id'] ?? ''), (string)($b['id'] ?? '')));
                        foreach ($squad as $pl) {
                            $aid = (string)($pl['id'] ?? '');
                            $aname = trim((string)($pl['name'] ?? ''));
                            if ($aid === '' || $aname === '') {
                                continue;
                            }
                            if ($side === $ownSide && $protagNameLower !== '' && mb_strtolower($aname) === $protagNameLower) {
                                continue;
                            }
                            if ($g !== null && self::isCollectiveAthleteSuspended($g, $cid, $club, $aid)) {
                                $suspendedList[] = ['athlete_id' => $aid, 'athlete_name' => $aname];
                                continue;
                            }
                            $eligiblePlayers[] = ['athlete_id' => $aid, 'athlete_name' => $aname];
                        }
                    } catch (Throwable) {
                        $eligiblePlayers = [];
                    }
                }

                for ($i = 1; $i <= $count; $i++) {
                    $sid = $prefix . $i;
                    $slots[$sid] = 0;
                    if (isset($eligiblePlayers[$i - 1])) {
                        $rosterBind[$sid] = $eligiblePlayers[$i - 1];
                    }
                }
                $m['collective_discipline_state'][$side] = [
                    'slots' => $slots,
                    'expelled' => [],
                    'roster' => $rosterBind,
                ];
                if ($suspendedList !== []) {
                    $m['suspended_collective_athletes'] = is_array($m['suspended_collective_athletes'] ?? null)
                        ? $m['suspended_collective_athletes']
                        : [];
                    $m['suspended_collective_athletes'][$side] = $suspendedList;
                }
            }
        }
    }

    /**
     * Produtor mínimo e idempotente de acontecimentos disciplinares coletivos (companheiros e adversários)
     * avaliado estritamente por minuto canônico (1..90) via evaluated_collective_minutes.
     * R1: garante cronologia estrita (1º amarelo sempre em minuto anterior ao 2º amarelo do mesmo slot).
     * R2: mesma política probabilística e distribuição esperada independentemente da divisão dos segmentos (90', 15', 1').
     */
    public static function simulateSegmentCollectiveDiscipline(array &$g, array &$m, int $from, int $to): void {
        if ($to <= $from || ($m['status'] ?? '') === 'finalizada') {
            return;
        }
        $m['evaluated_collective_minutes'] = is_array($m['evaluated_collective_minutes'] ?? null)
            ? $m['evaluated_collective_minutes']
            : [];
        $uncovered = [];
        for ($min = $from + 1; $min <= $to; $min++) {
            if (!in_array($min, $m['evaluated_collective_minutes'], true)) {
                $uncovered[] = $min;
                $m['evaluated_collective_minutes'][] = $min;
            }
        }
        $effectiveSpan = count($uncovered);
        if ($effectiveSpan <= 0) {
            return;
        }
        $windowKey = $uncovered[0] . '-' . $uncovered[$effectiveSpan - 1];
        $m['evaluated_collective_discipline'] = is_array($m['evaluated_collective_discipline'] ?? null)
            ? $m['evaluated_collective_discipline']
            : [];
        if (!in_array($windowKey, $m['evaluated_collective_discipline'], true)) {
            $m['evaluated_collective_discipline'][] = $windowKey;
        }

        // B01/R4: captura baseline legada antes de inicializar ledger sem descartar dados anteriores
        self::ensureLedgerInitialized($m, $g);
        $ownSide = self::protagonistSide($g, $m);
        self::ensureCollectiveState($m, $ownSide, $g);

        // Referência documental Competition::simulate(): ~2,2/2,5 amarelos e 1/11 (~9,09%) vermelhos por equipe em 90'
        $pRedPerMin = (int)round((1.0 - exp(-(-log(1.0 - (1.0 / 11.0))) / 90.0)) * 100000.0);
        $pYellowTeammatePerMin = (int)round((1.0 - exp(-2.2 / 90.0)) * 100000.0);
        $pYellowOpponentPerMin = (int)round((1.0 - exp(-2.5 / 90.0)) * 100000.0);

        // Avaliação estritamente por minuto canônico em ordem crescente -> invariância exata de granularidade e cronologia
        foreach ($uncovered as $evMinute) {
            foreach (['home', 'away'] as $side) {
                $actor = ($side === $ownSide) ? 'teammate' : 'opponent';
                $teamName = (string)($m[$side] ?? ($side === 'home' ? 'Mandante' : 'Visitante'));
                $stateRef = &$m['collective_discipline_state'][$side];

                $activeClean = [];
                $activeBookedPrior = []; // R1: somente slots advertidos em minutos ANTERIORES a $evMinute
                foreach ($stateRef['slots'] as $slotId => $yCount) {
                    if (in_array($slotId, $stateRef['expelled'], true)) {
                        continue;
                    }
                    if ($yCount === 0) $activeClean[] = $slotId;
                    elseif ($yCount === 1) $activeBookedPrior[] = $slotId;
                }
                $allActive = array_merge($activeClean, $activeBookedPrior);
                if ($allActive === []) {
                    unset($stateRef);
                    continue;
                }

                // 1. Amarelo coletivo neste minuto canônico (escala 1..100000 para precisão por minuto)
                $pY = ($actor === 'teammate') ? $pYellowTeammatePerMin : $pYellowOpponentPerMin;
                $bookedThisMin = null;
                if ($activeClean !== [] && random_int(1, 100000) <= $pY) {
                    $slotId = $activeClean[random_int(0, count($activeClean) - 1)];
                    $bound = $stateRef['roster'][$slotId] ?? null;
                    $aId = is_array($bound) ? (string)($bound['athlete_id'] ?? '') : null;
                    $aName = is_array($bound) ? (string)($bound['athlete_name'] ?? '') : null;
                    $recorded = self::recordTeamEvent($m, $side, $actor, $evMinute, 'yellow', 'team_foul', "min:{$evMinute}:{$side}:y:{$slotId}", true, $slotId, $aId ?: null, $aName ?: null);
                    if ($recorded['recorded']) {
                        $stateRef['slots'][$slotId] = 1;
                        $bookedThisMin = $slotId;
                        $actorDesc = ($aName !== null && $aName !== '') ? "{$aName} ({$teamName})" : "Um jogador de {$teamName}";
                        $descY = "Cartão amarelo! {$actorDesc} comete falta e é advertido pela arbitragem.";
                        $m['log'][] = ['minute' => $evMinute, 'text' => $descY, 'source' => 'collective_discipline'];
                    }
                }

                // 2. Vermelho coletivo neste minuto canônico (2º amarelo SOMENTE de $activeBookedPrior, nunca do mesmo minuto)
                if (random_int(1, 100000) <= $pRedPerMin) {
                    if ($activeBookedPrior !== [] && random_int(1, 100) <= 60) {
                        $slotId = $activeBookedPrior[random_int(0, count($activeBookedPrior) - 1)];
                        $cardType = 'second_yellow';
                    } else {
                        $pool = array_values(array_diff($allActive, $stateRef['expelled']));
                        if ($bookedThisMin !== null) {
                            $pool = array_values(array_diff($pool, [$bookedThisMin]));
                        }
                        if ($pool === []) {
                            unset($stateRef);
                            continue;
                        }
                        $slotId = $pool[random_int(0, count($pool) - 1)];
                        $cardType = 'direct_red';
                    }
                    $bound = $stateRef['roster'][$slotId] ?? null;
                    $aId = is_array($bound) ? (string)($bound['athlete_id'] ?? '') : null;
                    $aName = is_array($bound) ? (string)($bound['athlete_name'] ?? '') : null;
                    $recorded = self::recordTeamEvent($m, $side, $actor, $evMinute, $cardType, 'team_expulsion', "min:{$evMinute}:{$side}:r:{$slotId}", true, $slotId, $aId ?: null, $aName ?: null);
                    if ($recorded['recorded']) {
                        if ($cardType === 'second_yellow') {
                            $stateRef['slots'][$slotId] = 2;
                        }
                        $stateRef['expelled'][] = $slotId;
                        $actorDesc = ($aName !== null && $aName !== '') ? "{$aName} ({$teamName})" : "Um jogador de {$teamName}";
                        $desc = $cardType === 'second_yellow'
                            ? "Expulsão! {$actorDesc} recebe o segundo cartão amarelo e vai para o chuveiro."
                            : "Cartão vermelho direto! {$actorDesc} é expulso da partida.";
                        $m['log'][] = ['minute' => $evMinute, 'text' => $desc, 'source' => 'collective_discipline'];
                    }
                }
                unset($stateRef);
            }
        }
        self::syncCollectiveCounters($m, $g);
    }

    /**
     * Registra um evento disciplinar coletivo (companheiro ou adversário) sem atribuir ao protagonista.
     *
     * @return array{recorded:bool,event:array<string,mixed>}
     */
    public static function recordTeamEvent(
        array &$m,
        string $side,
        string $actor,
        int $minute,
        string $card,
        string $infractionType = 'team_foul',
        ?string $occurrenceKey = null,
        bool $onField = true,
        ?string $actorSlot = null,
        ?string $athleteId = null,
        ?string $athleteName = null
    ): array {
        $side = ($side === 'away') ? 'away' : 'home';
        $actor = in_array($actor, ['teammate', 'opponent'], true) ? $actor : 'opponent';
        $seq = count($m['disciplinary_events'] ?? []) + 1;
        $occ = $occurrenceKey ?? "team:{$side}:{$minute}:{$card}:{$seq}";
        $event = [
            'id' => "ev:{$side}:{$actor}:{$minute}:{$occ}",
            'occurrence_key' => $occ,
            'minute' => max(0, $minute),
            'side' => $side,
            'actor' => $actor,
            'actor_slot' => $actorSlot,
            'source' => 'collective_segment',
            'infraction_type' => $infractionType,
            'card' => $card,
            'expulsion_subtype' => in_array($card, ['second_yellow', 'direct_red'], true) ? $card : null,
            'participation_state' => null,
            'on_field' => $onField,
            'is_foul' => true,
        ];
        if ($athleteId !== null && $athleteId !== '') {
            $event['athlete_id'] = $athleteId;
        }
        if ($athleteName !== null && $athleteName !== '') {
            $event['athlete_name'] = $athleteName;
        }
        return self::appendEvent($m, $event);
    }

    /**
     * Registra sanção disciplinar do protagonista quando está fora de campo (banco ou já substituído).
     * Não gera minutos fictícios, não sobrescreve substituição anterior e não reduz a equipe em campo.
     */
    public static function recordOffFieldSanction(
        array &$g,
        array &$m,
        string $context,
        bool $severe = false,
        ?string $occurrenceKey = null
    ): array {
        $state = (string)($m['participation_state'] ?? '');
        if (!in_array($state, [MatchParticipation::STATE_ON_BENCH, MatchParticipation::STATE_SUBSTITUTED_OUT], true)) {
            return ['card' => null, 'text' => ''];
        }
        // B01 / F05-AUD-04-01: captura baseline legada e reconcilia stats individuais comprovadas antes de mutar
        self::ensureLedgerInitialized($m, $g);
        self::reconcileIndividualStats($m);

        $st = &$m['stats'];
        $st['yellow_cards'] = (int)($st['yellow_cards'] ?? 0);
        $st['red_cards'] = (int)($st['red_cards'] ?? 0);
        $st['direct_red'] = (int)($st['direct_red'] ?? 0);
        $st['second_yellow'] = (int)($st['second_yellow'] ?? 0);
        if ($st['red_cards'] >= 1) {
            return ['card' => null, 'text' => ''];
        }

        $minute = (int)($m['minute'] ?? 0);
        $side = self::protagonistSide($g, $m);
        $seq = count($m['disciplinary_events'] ?? []) + 1;
        $occ = $occurrenceKey ?? "off_field:{$minute}:{$context}:{$seq}";
        $eventId = "ev:{$side}:protagonist:{$minute}:{$occ}";

        // Verifica idempotência antes de mutar contadores
        foreach (($m['disciplinary_events'] ?? []) as $existing) {
            if (is_array($existing) && (($existing['id'] ?? '') === $eventId || ($existing['occurrence_key'] ?? '') === $occ)) {
                return ['card' => $existing['card'] ?? null, 'text' => '', 'event_id' => $eventId, 'duplicate' => true];
            }
        }

        $card = null;
        $expulsionSubtype = null;
        $text = '';
        $soundEventId = null;

        if ($severe && $context === 'violent_conduct') {
            $st['direct_red'] = 1;
            $st['red_cards'] = 1;
            $st['cards'] = $st['yellow_cards'] + 1;
            $card = 'direct_red';
            $expulsionSubtype = 'direct_red';
            $text = "{$minute}' | Cartão vermelho direto fora de campo! Você foi expulso pela arbitragem.";
            $soundEventId = Game::emitSoundEvent($m, $g, 'CARD_RED', $minute);
        } elseif ($st['yellow_cards'] === 0) {
            $st['yellow_cards'] = 1;
            $st['cards'] = 1;
            $card = 'yellow';
            $text = "{$minute}' | Cartão amarelo fora de campo! Você foi advertido pela arbitragem.";
            $soundEventId = Game::emitSoundEvent($m, $g, 'CARD_YELLOW', $minute);
        } elseif ($st['yellow_cards'] === 1) {
            $st['yellow_cards'] = 2;
            $st['second_yellow'] = 1;
            $st['red_cards'] = 1;
            $st['cards'] = 2;
            $card = 'second_yellow';
            $expulsionSubtype = 'second_yellow';
            $text = "{$minute}' | Segundo cartão amarelo fora de campo! Você foi expulso pela arbitragem.";
            $soundEventId = Game::emitSoundEvent($m, $g, 'CARD_RED', $minute);
        }

        if ($expulsionSubtype !== null) {
            if ($state === MatchParticipation::STATE_ON_BENCH) {
                MatchParticipation::recordExit($m, $g, $minute, 'sent_off');
            } else {
                // Após substituição: preserva saída e minuto originais; registra sanção disciplinar separadamente
                $m['off_field_expulsion'] = [
                    'minute' => $minute,
                    'subtype' => $expulsionSubtype,
                    'from_state' => $state,
                    'context' => $context,
                ];
                $m['expulsion_on_field'] = false;
                if (!isset($m['team_reduced'])) {
                    $m['team_reduced'] = false;
                }
            }
        }

        self::appendEvent($m, [
            'id' => $eventId,
            'occurrence_key' => $occ,
            'minute' => $minute,
            'side' => $side,
            'actor' => 'protagonist',
            'source' => 'engine',
            'infraction_type' => $context,
            'card' => $card,
            'expulsion_subtype' => $expulsionSubtype,
            'participation_state' => $state,
            'on_field' => false,
            'is_foul' => false,
        ]);

        $res = ['card' => $card, 'text' => $text, 'event_id' => $eventId];
        if ($soundEventId !== null) {
            $res['sound_event_id'] = $soundEventId;
        }
        return $res;
    }

    /**
     * Aplica falta/infração e avalia cartão no protagonista com distinção entre falta física e infração comportamental.
     * Suporta chave de ocorrência opcional para idempotência estrita.
     */
    public static function recordFoul(array &$g, array &$m, string $context, bool $severe = false, ?string $occurrenceKey = null): array {
        if (MatchParticipation::resolveExit($m)['status'] !== 'none') {
            return ['card' => null, 'text' => ''];
        }

        $minute = (int)($m['minute'] ?? 0);
        $side = self::protagonistSide($g, $m);
        $seq = count($m['disciplinary_events'] ?? []) + 1;
        $occ = $occurrenceKey ?? "direct:{$minute}:{$context}:{$seq}";
        $eventId = "ev:{$side}:protagonist:{$minute}:{$occ}";

        // Idempotência por chave de ocorrência explícita
        if ($occurrenceKey !== null && $occurrenceKey !== '') {
            foreach (($m['disciplinary_events'] ?? []) as $existing) {
                if (is_array($existing) && (($existing['id'] ?? '') === $eventId || ($existing['occurrence_key'] ?? '') === $occ)) {
                    return ['card' => $existing['card'] ?? null, 'text' => '', 'event_id' => $eventId, 'duplicate' => true];
                }
            }
        }

        // B01 / F05-AUD-04-01: captura baseline legada e reconcilia stats individuais comprovadas antes de mutar
        self::ensureLedgerInitialized($m, $g);
        self::reconcileIndividualStats($m);

        $st = &$m['stats'];
        $st['yellow_cards'] = (int)($st['yellow_cards'] ?? 0);
        $st['red_cards'] = (int)($st['red_cards'] ?? 0);
        $st['direct_red'] = (int)($st['direct_red'] ?? 0);
        $st['second_yellow'] = (int)($st['second_yellow'] ?? 0);

        $isFoul = !in_array($context, self::BEHAVIORAL_CONTEXTS, true);
        // Preserva contrato homologado F04-R1 (D3): recordFoul contabiliza exatamente 1 ocorrência em stats['fouls'],
        // enquanto disciplinary_events distingue explicitamente falta física (is_foul=true) de infração comportamental (is_foul=false).
        $st['fouls'] = ($st['fouls'] ?? 0) + 1;

        $partState = (string)($m['participation_state'] ?? '');
        $onField = MatchParticipation::isEffectivelyOnField($m);
        $result = ['card' => null, 'text' => '', 'event_id' => $eventId];

        // Falta tática simples ou desarme sem cartão
        if ($context === 'tactical' || $context === 'minor') {
            $result['text'] = "{$minute}' | Falta marcada contra você.";
            self::appendEvent($m, [
                'id' => $eventId,
                'occurrence_key' => $occ,
                'minute' => $minute,
                'side' => $side,
                'actor' => 'protagonist',
                'source' => 'engine',
                'infraction_type' => $context,
                'card' => null,
                'expulsion_subtype' => null,
                'participation_state' => $partState,
                'on_field' => $onField,
                'is_foul' => true,
            ]);
            return $result;
        }

        if ($severe && in_array($context, ['violent_conduct', 'serious_foul_play'], true)) {
            // Cartão vermelho direto (jogo brusco grave ou conduta violenta; preserva advertências anteriores sem contar como 2º amarelo)
            $st['direct_red'] = 1;
            $st['red_cards'] = 1;
            $st['cards'] = $st['yellow_cards'] + 1;
            MatchParticipation::recordExit($m, $g, $minute, 'sent_off');
            $result['card'] = 'direct_red';
            $result['text'] = $context === 'serious_foul_play'
                ? "{$minute}' | Cartão vermelho direto por jogo brusco grave! Você foi expulso da partida."
                : "{$minute}' | Cartão vermelho direto! Você foi expulso da partida.";
            $result['sound_event_id'] = Game::emitSoundEvent($m, $g, 'CARD_RED', $minute);
            self::appendEvent($m, [
                'id' => $eventId,
                'occurrence_key' => $occ,
                'minute' => $minute,
                'side' => $side,
                'actor' => 'protagonist',
                'source' => 'engine',
                'infraction_type' => $context,
                'card' => 'direct_red',
                'expulsion_subtype' => 'direct_red',
                'participation_state' => $partState,
                'on_field' => $onField,
                'is_foul' => $isFoul,
            ], $g);
            return $result;
        }

        // Primeiro amarelo
        if ($st['yellow_cards'] === 0) {
            $st['yellow_cards'] = 1;
            $st['cards'] = 1;
            $result['card'] = 'yellow';
            $result['text'] = "{$minute}' | Cartão amarelo! Você foi advertido pela arbitragem.";
            $result['sound_event_id'] = Game::emitSoundEvent($m, $g, 'CARD_YELLOW', $minute);
            self::appendEvent($m, [
                'id' => $eventId,
                'occurrence_key' => $occ,
                'minute' => $minute,
                'side' => $side,
                'actor' => 'protagonist',
                'source' => 'engine',
                'infraction_type' => $context,
                'card' => 'yellow',
                'expulsion_subtype' => null,
                'participation_state' => $partState,
                'on_field' => $onField,
                'is_foul' => $isFoul,
            ]);
            return $result;
        }

        // Segundo amarelo -> Expulsão
        if ($st['yellow_cards'] === 1) {
            $st['yellow_cards'] = 2;
            $st['second_yellow'] = 1;
            $st['red_cards'] = 1;
            $st['cards'] = 2;
            MatchParticipation::recordExit($m, $g, $minute, 'sent_off');
            $result['card'] = 'second_yellow';
            $result['text'] = "{$minute}' | Segundo cartão amarelo! Você está expulso da partida.";
            $result['sound_event_id'] = Game::emitSoundEvent($m, $g, 'CARD_RED', $minute);
            self::appendEvent($m, [
                'id' => $eventId,
                'occurrence_key' => $occ,
                'minute' => $minute,
                'side' => $side,
                'actor' => 'protagonist',
                'source' => 'engine',
                'infraction_type' => $context,
                'card' => 'second_yellow',
                'expulsion_subtype' => 'second_yellow',
                'participation_state' => $partState,
                'on_field' => $onField,
                'is_foul' => $isFoul,
            ]);
            return $result;
        }

        return $result;
    }

    /**
     * Classificação disciplinar canônica da partida, unificada com MatchParticipation::resolveExit().
     * Distingue: none, direct_red, second_yellow, sent_off_unspecified e conflict.
     * Em conflito temporal sem prova estruturada independente (ou conflito causal/subtipo),
     * sinaliza pending_reconciliation=true para impedir punição definitiva precipitada.
     *
     * @return array{outcome:string,minute:?int,pending_reconciliation:bool}
     */
    public static function classifyExpulsion(array $m): array {
        $exitInfo = MatchParticipation::resolveExit($m);
        if ($exitInfo['cause_conflict'] || !empty($exitInfo['subtype_conflict'])) {
            return ['outcome' => 'conflict', 'minute' => null, 'pending_reconciliation' => true];
        }
        if ($exitInfo['kind'] !== 'sent_off') {
            // B02: sanção disciplinar fora de campo após substituição legítima (sem conflito causal)
            $offExp = $exitInfo['off_field_expulsion'] ?? null;
            if (is_array($offExp) && in_array($offExp['subtype'] ?? '', ['direct_red', 'second_yellow'], true)) {
                return [
                    'outcome' => (string)$offExp['subtype'],
                    'minute' => isset($offExp['minute']) && is_numeric($offExp['minute']) ? (int)$offExp['minute'] : null,
                    'pending_reconciliation' => false,
                ];
            }
            return ['outcome' => 'none', 'minute' => null, 'pending_reconciliation' => false];
        }
        if (!empty($exitInfo['time_conflict'])) {
            // Caso B: prova estruturada independente confirma infração e subtipo (regra não depende do minuto)
            if (!empty($exitInfo['has_structured_expulsion']) && !empty($exitInfo['structured_subtype'])) {
                return ['outcome' => $exitInfo['structured_subtype'], 'minute' => null, 'pending_reconciliation' => false];
            }
            // Caso A: registro internamente contraditório sem prova estruturada independente -> pendente de reconciliação
            return ['outcome' => 'conflict', 'minute' => null, 'pending_reconciliation' => true];
        }
        if ($exitInfo['subtype'] === 'direct_red') {
            return ['outcome' => 'direct_red', 'minute' => $exitInfo['minute'], 'pending_reconciliation' => false];
        }
        if ($exitInfo['subtype'] === 'second_yellow') {
            return ['outcome' => 'second_yellow', 'minute' => $exitInfo['minute'], 'pending_reconciliation' => false];
        }
        return ['outcome' => 'sent_off_unspecified', 'minute' => $exitInfo['minute'], 'pending_reconciliation' => false];
    }

    /**
     * Reconcilia disciplina ao fim da partida na competição correspondente.
     * Consome exclusivamente a classificação canônica de expulsão (MatchDiscipline::classifyExpulsion /
     * MatchParticipation::resolveExit), garantindo paridade entre log formal e campos estruturados
     * e impedindo punição silenciosa em conflitos causais ou disciplinares irreconciliáveis.
     */
    public static function processMatchEnd(array &$g, array &$m): void {
        if (!empty($m['disciplinary_processed'])) {
            return;
        }
        // Partidas não finalizadas não consomem suspensões nem são marcadas como processadas (R10-F05-HOM-001-R3).
        if (array_key_exists('status', $m) && $m['status'] !== 'finalizada') {
            return;
        }

        $cid = $m['competition'] ?? ($g['competition_id'] ?? 'legacy');
        $g['disciplinary'] = $g['disciplinary'] ?? [];
        $g['disciplinary'][$cid] = $g['disciplinary'][$cid] ?? [
            'yellow_accumulated' => 0,
            'pending_suspension' => 0,
            'suspension_reason' => '',
            'suspensions_served' => 0,
            'regulatory_status' => 'regular' // regular | suspended | pending_tribunal | no_rule_recorded
        ];
        $disp = &$g['disciplinary'][$cid];

        $rules = self::competitionRules($cid);
        $disp['policy_origin'] = (string)($rules['policy_origin'] ?? 'provisional_universal_game_policy');
        $disp['policy_version'] = (string)($rules['policy_version'] ?? self::PROVISIONAL_POLICY_VERSION);

        // Controle idempotente independente para disciplina coletiva: impede duplicação caso o protagonista
        // saia por conflito disciplinar / reconciliação pendente (sem disciplinary_processed=true).
        if (empty($m['collective_disciplinary_processed'])) {
            self::processCollectiveMatchEnd($g, $m, $cid, $rules);
            $m['collective_disciplinary_processed'] = true;
        }

        // Se estava cumprindo suspensão nesta competição (partida válida finalizada), decrementa
        if (($m['participation_state'] ?? '') === MatchParticipation::STATE_SUSPENDED) {
            if (($m['status'] ?? 'finalizada') === 'finalizada' && $disp['pending_suspension'] > 0) {
                $disp['pending_suspension']--;
                $disp['suspensions_served']++;
                if ($disp['pending_suspension'] === 0) {
                    $disp['suspension_reason'] = '';
                    $disp['regulatory_status'] = 'regular';
                }
            }
            $m['disciplinary_processed'] = true;
            return;
        }

        $st = $m['stats'] ?? [];
        $yellows = (int)($st['yellow_cards'] ?? 0);
        $classification = self::classifyExpulsion($m);

        // Evidência pendente (conflito causal, de subtipo ou temporal sem prova estruturada independente):
        // preserva ledger sem punição e NÃO grava disciplinary_processed=true para permitir reconciliação posterior.
        if ($classification['outcome'] === 'conflict' || !empty($classification['pending_reconciliation'])) {
            return;
        }

        // 1. Vermelho direto comprovado (estrutura, log formal ou ambos concordantes)
        if ($classification['outcome'] === 'direct_red') {
            if (isset($rules['direct_red_suspension'])) {
                $games = (int)$rules['direct_red_suspension'];
                if ($games > 0) {
                    $disp['pending_suspension'] = max($disp['pending_suspension'], $games);
                    $disp['suspension_reason'] = 'Cartão vermelho direto (' . $games . ' partida' . ($games > 1 ? 's' : '') . ')';
                    $disp['regulatory_status'] = 'suspended';
                } else {
                    $disp['regulatory_status'] = 'regular';
                }
            } elseif (!empty($rules['has_disciplinary_code'])) {
                // Competição possui tribunal desportivo, aguarda julgamento
                $disp['regulatory_status'] = 'pending_tribunal';
                $disp['suspension_reason'] = 'Aguardando julgamento desportivo';
            } else {
                // Ausência de regra documentada: não inventar suspensão automática cega
                $disp['regulatory_status'] = 'no_rule_recorded';
                $disp['suspension_reason'] = 'Sem regra disciplinar específica documentada';
            }
            $m['disciplinary_processed'] = true;
            return;
        }

        // 2. Segundo amarelo comprovado (estrutura, log formal ou ambos concordantes)
        if ($classification['outcome'] === 'second_yellow') {
            if (isset($rules['second_yellow_suspension'])) {
                $games = (int)$rules['second_yellow_suspension'];
                if ($games > 0) {
                    $disp['pending_suspension'] = max($disp['pending_suspension'], $games);
                    $disp['suspension_reason'] = 'Expulsão por segundo cartão amarelo (' . $games . ' partida' . ($games > 1 ? 's' : '') . ')';
                    $disp['regulatory_status'] = 'suspended';
                } else {
                    $disp['regulatory_status'] = 'regular';
                }
            } else {
                // Sem regra de suspensão por segundo amarelo para esta competição
                $disp['regulatory_status'] = 'no_rule_recorded';
                $disp['suspension_reason'] = 'Sem regra de suspensão por segundo amarelo';
            }
            $m['disciplinary_processed'] = true;
            return;
        }

        // 3. Expulsão comprovada sem subtipo confiável: não atribui subtipo nem infere pena pelo mínimo de regras
        if ($classification['outcome'] === 'sent_off_unspecified') {
            if (!empty($rules['has_disciplinary_code'])) {
                $disp['regulatory_status'] = 'pending_tribunal';
                $disp['suspension_reason'] = 'Expulsão sem subtipo especificado — aguardando julgamento desportivo';
            } else {
                $disp['regulatory_status'] = 'no_rule_recorded';
                $disp['suspension_reason'] = 'Expulsão sem subtipo disciplinar especificado e sem regra documentada';
            }
            $m['disciplinary_processed'] = true;
            return;
        }

        // 4. Acúmulo de cartões amarelos (sem expulsão)
        if ($yellows === 1) {
            $threshold = $rules['yellow_suspension_threshold'] ?? null;
            if ($threshold !== null && $threshold > 0) {
                $disp['yellow_accumulated']++;
                if ($disp['yellow_accumulated'] >= $threshold) {
                    $games = (int)($rules['yellow_accumulation_suspension'] ?? 1);
                    $disp['pending_suspension'] = max($disp['pending_suspension'], $games);
                    $disp['suspension_reason'] = 'Acúmulo de cartões amarelos (' . $threshold . ' amarelos)';
                    $disp['regulatory_status'] = 'suspended';
                    $disp['yellow_accumulated'] = 0; // zera ciclo
                }
            } else {
                // Competição sem acúmulo de amarelos
                $disp['yellow_accumulated']++;
            }
        }
        $m['disciplinary_processed'] = true;
    }

    /**
     * Reconcilia suspensões e acúmulo de amarelos por atleta coletivo (companheiros e adversários)
     * e por competição, garantindo cumprimento de 1 partida e elegibilidade posterior sem duplicidade (C06 / C07).
     */
    private static function processCollectiveMatchEnd(array &$g, array $m, string $cid, array $rules): void {
        $g['collective_disciplinary'] = is_array($g['collective_disciplinary'] ?? null) ? $g['collective_disciplinary'] : [];
        $g['collective_disciplinary'][$cid] = is_array($g['collective_disciplinary'][$cid] ?? null) ? $g['collective_disciplinary'][$cid] : [];

        // 1. Desconta 1 partida de suspensão dos atletas coletivos que cumpriram suspensão nesta partida válida
        if (($m['status'] ?? 'finalizada') === 'finalizada' && !empty($m['suspended_collective_athletes']) && is_array($m['suspended_collective_athletes'])) {
            foreach (['home', 'away'] as $side) {
                $club = (string)($m[$side] ?? '');
                if ($club === '' || empty($m['suspended_collective_athletes'][$side])) {
                    continue;
                }
                foreach ($m['suspended_collective_athletes'][$side] as $sa) {
                    $aid = (string)($sa['athlete_id'] ?? '');
                    if ($aid === '') {
                        continue;
                    }
                    $rec = &$g['collective_disciplinary'][$cid][$club][$aid];
                    if (is_array($rec) && (int)($rec['pending_suspension'] ?? 0) > 0) {
                        $rec['pending_suspension']--;
                        $rec['suspensions_served'] = (int)($rec['suspensions_served'] ?? 0) + 1;
                        if ($rec['pending_suspension'] === 0) {
                            $rec['suspension_reason'] = '';
                            $rec['regulatory_status'] = 'regular';
                        }
                    }
                    unset($rec);
                }
            }
        }

        // 2. Acumula cartões e aplica suspensões aos atletas coletivos punidos nesta partida
        $events = is_array($m['disciplinary_events'] ?? null) ? $m['disciplinary_events'] : [];
        if ($events === []) {
            return;
        }
        $byAthlete = [];
        foreach ($events as $ev) {
            if (!is_array($ev) || ($ev['actor'] ?? '') === 'protagonist') {
                continue;
            }
            $aid = (string)($ev['athlete_id'] ?? '');
            $card = $ev['card'] ?? null;
            if ($aid === '' || !is_string($card)) {
                continue;
            }
            $side = (($ev['side'] ?? 'home') === 'away') ? 'away' : 'home';
            $club = (string)($m[$side] ?? '');
            if ($club === '') {
                continue;
            }
            $key = $club . '|' . $aid;
            $byAthlete[$key] ??= ['club' => $club, 'athlete_id' => $aid, 'athlete_name' => (string)($ev['athlete_name'] ?? ''), 'yellow' => 0, 'second_yellow' => 0, 'direct_red' => 0];
            if ($card === 'yellow') $byAthlete[$key]['yellow']++;
            elseif ($card === 'second_yellow') $byAthlete[$key]['second_yellow']++;
            elseif ($card === 'direct_red') $byAthlete[$key]['direct_red']++;
        }

        foreach ($byAthlete as $info) {
            $club = $info['club'];
            $aid = $info['athlete_id'];
            $g['collective_disciplinary'][$cid][$club] = is_array($g['collective_disciplinary'][$cid][$club] ?? null) ? $g['collective_disciplinary'][$cid][$club] : [];
            $g['collective_disciplinary'][$cid][$club][$aid] = is_array($g['collective_disciplinary'][$cid][$club][$aid] ?? null)
                ? $g['collective_disciplinary'][$cid][$club][$aid]
                : [
                    'athlete_name' => $info['athlete_name'],
                    'yellow_accumulated' => 0,
                    'pending_suspension' => 0,
                    'suspension_reason' => '',
                    'suspensions_served' => 0,
                    'regulatory_status' => 'regular',
                    'policy_origin' => (string)($rules['policy_origin'] ?? 'provisional_universal_game_policy'),
                    'policy_version' => (string)($rules['policy_version'] ?? self::PROVISIONAL_POLICY_VERSION),
                ];
            $rec = &$g['collective_disciplinary'][$cid][$club][$aid];

            if ($info['direct_red'] > 0 && isset($rules['direct_red_suspension']) && (int)$rules['direct_red_suspension'] > 0) {
                $games = (int)$rules['direct_red_suspension'];
                $rec['pending_suspension'] += $games;
                $rec['suspension_reason'] = 'Cartão vermelho direto (' . $games . ' partida' . ($games > 1 ? 's' : '') . ')';
                $rec['regulatory_status'] = 'suspended';
            } elseif ($info['second_yellow'] > 0 && isset($rules['second_yellow_suspension']) && (int)$rules['second_yellow_suspension'] > 0) {
                $games = (int)$rules['second_yellow_suspension'];
                $rec['pending_suspension'] += $games;
                $rec['suspension_reason'] = 'Expulsão por segundo cartão amarelo (' . $games . ' partida' . ($games > 1 ? 's' : '') . ')';
                $rec['regulatory_status'] = 'suspended';
            } elseif ($info['yellow'] === 1) {
                $threshold = $rules['yellow_suspension_threshold'] ?? null;
                $rec['yellow_accumulated']++;
                if ($threshold !== null && $threshold > 0 && $rec['yellow_accumulated'] >= $threshold) {
                    $games = (int)($rules['yellow_accumulation_suspension'] ?? 1);
                    $rec['pending_suspension'] += $games;
                    $rec['suspension_reason'] = 'Acúmulo de cartões amarelos (' . $threshold . ' amarelos)';
                    $rec['regulatory_status'] = 'suspended';
                    $rec['yellow_accumulated'] = 0;
                }
            }
            unset($rec);
        }
    }

    /**
     * Desconta 1 partida de suspensão individual previamente registrada em $g['collective_disciplinary']
     * ao encerrar uma partida válida já simulada por Competition::simulate() (NPC vs NPC),
     * sem gerar novos eventos disciplinares individuais e com idempotência estrita (R10-F05-HOM-001-R3).
     */
    public static function serveSuspensionsForSimulatedMatch(array &$g, array &$m, ?string $competitionId = null): void {
        if (($m['status'] ?? '') !== 'finalizada') {
            return;
        }
        if (!empty($m['collective_disciplinary_processed']) || !empty($m['collective_suspensions_served_processed'])) {
            return;
        }
        if (($m['phase'] ?? '') === 'barrage' && empty($m['competition'])) {
            return;
        }
        $cid = $competitionId ?? (string)($m['competition'] ?? ($g['competition_id'] ?? ''));
        if ($cid === '' || empty($g['collective_disciplinary'][$cid]) || !is_array($g['collective_disciplinary'][$cid])) {
            return;
        }

        $servedAny = false;
        foreach (['home', 'away'] as $side) {
            $club = (string)($m[$side] ?? '');
            if ($club === '' || empty($g['collective_disciplinary'][$cid][$club]) || !is_array($g['collective_disciplinary'][$cid][$club])) {
                continue;
            }
            foreach ($g['collective_disciplinary'][$cid][$club] as $aid => &$rec) {
                if (!is_array($rec) || (int)($rec['pending_suspension'] ?? 0) <= 0) {
                    continue;
                }
                $rec['pending_suspension']--;
                $rec['suspensions_served'] = (int)($rec['suspensions_served'] ?? 0) + 1;
                if ($rec['pending_suspension'] === 0) {
                    $rec['suspension_reason'] = '';
                    $rec['regulatory_status'] = 'regular';
                }
                $servedAny = true;
            }
            unset($rec);
        }

        if ($servedAny) {
            $m['collective_suspensions_served_processed'] = true;
        }
    }
}
