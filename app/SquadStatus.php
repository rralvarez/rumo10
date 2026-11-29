<?php
declare(strict_types=1);

/**
 * Avaliação esportiva canônica e decisão persistente de escalação (R10-F04-R2-U1).
 *
 * Ordem de precedência:
 * 1. Suspensão aplicável à competição.
 * 2. Indisponibilidade física (energia < 15 ou risco_lesao > 85).
 * 3. Decisão esportiva de relacionamento (related_probability).
 * 4. Titularidade ou banco condicionada à seleção (starter_probability).
 */
final class SquadStatus {
    public const CONTRACT_VERSION = 1;

    public const DECISION_SUSPENDED = 'suspended';
    public const DECISION_NOT_SELECTED = 'not_selected';
    public const DECISION_BENCH = 'bench';
    public const DECISION_STARTER = 'starter';

    /**
     * Identidade canônica da partida utilizando apenas identificadores disponíveis.
     */
    public static function matchKey(array $g, array $m): string {
        $season = (int)($g['season'] ?? 1);
        $cid = (string)($m['competition'] ?? ($g['competition_id'] ?? 'legacy'));
        $phase = (string)($m['phase'] ?? ($m['stage'] ?? ($g['competition_phase'] ?? 'regular')));
        $round = (int)($m['round'] ?? ($g['round'] ?? 1));
        $home = (string)($m['home'] ?? '');
        $away = (string)($m['away'] ?? '');
        return 's' . $season . ':c' . $cid . ':p' . $phase . ':r' . $round . ':' . $home . '_vs_' . $away;
    }

    /**
     * Calcula a hierarquia esportiva, probabilidades contextuais e decisão para uma partida sem mutar estado.
     *
     * @param array $options Opcional: 'roll_related' (float 0..1), 'roll_starter' (float 0..1) para testes determinísticos.
     */
    public static function evaluate(array $g, ?array $m = null, array $options = []): array {
        $match = $m ?? self::currentMatch($g) ?? [];
        $matchKey = self::matchKey($g, $match);
        $p = class_exists('BalanceService') ? BalanceService::params('match.squad.status.v1') : [];

        $club = (string)($g['club'] ?? '');
        $ref = OpportunityForecast::positionalReference($g, $club);
        $technical = (float)$ref['technical'];
        $reference = (float)$ref['reference'];
        $baseUtil = OpportunityForecast::utilization($technical, $reference);
        $share = (float)$baseUtil['share'];
        $hierarchy = self::hierarchyLabel($share);

        $states = is_array($g['states'] ?? null) ? $g['states'] : [];
        $energia = is_numeric($states['energia'] ?? null) ? (float)$states['energia'] : 80.0;
        $confTreinador = is_numeric($states['confianca_treinador'] ?? null) ? (float)$states['confianca_treinador'] : 50.0;
        $ritmo = is_numeric($states['ritmo_jogo'] ?? null) ? (float)$states['ritmo_jogo'] : 50.0;
        $riscoLesao = is_numeric($states['risco_lesao'] ?? null) ? (float)$states['risco_lesao'] : 0.0;
        $recentRating = self::recentAverageRating($g);

        $cid = (string)($match['competition'] ?? ($g['competition_id'] ?? 'legacy'));
        $suspended = class_exists('MatchDiscipline') && MatchDiscipline::isSuspended($g, $cid);

        $signals = [
            'technical' => round($technical, 2),
            'reference' => round($reference, 2),
            'reference_source' => $ref['source'],
            'energia' => $energia,
            'confianca_treinador' => $confTreinador,
            'ritmo_jogo' => $ritmo,
            'risco_lesao' => $riscoLesao,
            'recent_rating' => $recentRating,
            'suspended' => $suspended,
        ];

        // 1. Precedência máxima: suspensão na competição
        if ($suspended) {
            return self::buildResult(
                $matchKey,
                $hierarchy,
                0.0,
                0.0,
                0.0,
                self::DECISION_SUSPENDED,
                ['suspended_competition'],
                $signals
            );
        }

        // 2. Indisponibilidade física conforme contrato vigente
        $minEnergy = (float)($p['min_energy'] ?? 15.0);
        $maxInjuryRisk = (float)($p['max_injury_risk'] ?? 85.0);
        $unavailReasons = [];
        if ($energia < $minEnergy) {
            $unavailReasons[] = 'low_energy';
        }
        if ($riscoLesao > $maxInjuryRisk) {
            $unavailReasons[] = 'high_injury_risk';
        }
        if ($unavailReasons !== []) {
            return self::buildResult(
                $matchKey,
                $hierarchy,
                0.0,
                0.0,
                0.0,
                self::DECISION_NOT_SELECTED,
                $unavailReasons,
                $signals
            );
        }

        // 3. Modificadores contextuais sobre a curva compartilhada de OpportunityForecast
        $reasons = ['sporting_hierarchy:' . $hierarchy];
        $contextDelta = 0.0;

        $trustNeutral = (float)($p['coach_trust_neutral'] ?? 50.0);
        $trustSlope = (float)($p['coach_trust_slope'] ?? 0.14);
        $trustDelta = ($confTreinador - $trustNeutral) * $trustSlope;
        $trustLowThresh = (float)($p['coach_trust_low_threshold'] ?? 35.0);
        if ($confTreinador < $trustLowThresh) {
            $trustDelta -= (float)($p['coach_trust_low_penalty'] ?? 3.0);
            $reasons[] = 'low_coach_trust';
        } elseif ($confTreinador >= 70.0) {
            $reasons[] = 'high_coach_trust';
        }
        $contextDelta += $trustDelta;

        $rhythmNeutral = (float)($p['rhythm_neutral'] ?? 50.0);
        $rhythmSlope = (float)($p['rhythm_slope'] ?? 0.08);
        $contextDelta += ($ritmo - $rhythmNeutral) * $rhythmSlope;

        $fatigueThresh = (float)($p['energy_fatigue_threshold'] ?? 40.0);
        if ($energia < $fatigueThresh) {
            $contextDelta -= ($fatigueThresh - $energia) * (float)($p['energy_fatigue_slope'] ?? 0.35);
            $reasons[] = 'low_energy_caution';
        } elseif ($energia >= (float)($p['energy_fresh_threshold'] ?? 85.0)) {
            $contextDelta += (float)($p['energy_fresh_bonus'] ?? 1.0);
        }

        $injuryThresh = (float)($p['injury_caution_threshold'] ?? 60.0);
        if ($riscoLesao >= $injuryThresh) {
            $contextDelta -= ($riscoLesao - $injuryThresh) * (float)($p['injury_caution_slope'] ?? 0.15);
            $reasons[] = 'injury_risk_caution';
        }

        if ($recentRating !== null) {
            $ratingNeutral = (float)($p['recent_rating_neutral'] ?? 6.3);
            $ratingSlope = (float)($p['recent_rating_slope'] ?? 2.5);
            $ratingCap = (float)($p['recent_rating_cap'] ?? 4.0);
            $ratingDelta = max(-$ratingCap, min($ratingCap, ($recentRating - $ratingNeutral) * $ratingSlope));
            $contextDelta += $ratingDelta;
            if ($recentRating >= 7.0) {
                $reasons[] = 'good_recent_form';
            } elseif ($recentRating < 6.0) {
                $reasons[] = 'poor_recent_form';
            }
        }

        $effectiveUtil = OpportunityForecast::utilization($technical + $contextDelta, $reference);
        $relatedProb = self::clampProb(
            (float)$effectiveUtil['related'],
            (float)($p['related_min'] ?? 0.05),
            (float)($p['related_max'] ?? 0.99)
        );
        $starterProb = self::clampProb(
            (float)$effectiveUtil['starter'],
            (float)($p['starter_min'] ?? 0.02),
            (float)($p['starter_max'] ?? 0.98)
        );
        $subProb = (float)$effectiveUtil['sub'];

        $signals['context_delta'] = round($contextDelta, 3);

        // 4. Sorteio determinístico isolado por identidade da partida (nunca consome random_int)
        $rollRelated = isset($options['roll_related'])
            ? (float)$options['roll_related']
            : self::deterministicRoll($g, $matchKey, 'related');
        $rollStarter = isset($options['roll_starter'])
            ? (float)$options['roll_starter']
            : self::deterministicRoll($g, $matchKey, 'starter');

        if ($rollRelated >= $relatedProb) {
            $reasons[] = 'selection_roll_not_selected';
            $decision = self::DECISION_NOT_SELECTED;
        } elseif ($rollStarter < $starterProb) {
            $reasons[] = 'selection_roll_starter';
            $decision = self::DECISION_STARTER;
        } else {
            $reasons[] = 'selection_roll_bench';
            $decision = self::DECISION_BENCH;
        }

        return self::buildResult(
            $matchKey,
            $hierarchy,
            $relatedProb,
            $starterProb,
            $subProb,
            $decision,
            $reasons,
            $signals
        );
    }

    /**
     * Lê a decisão persistida ou reconcilia save legado sem mutar estado.
     */
    public static function read(array $g, ?array $m = null): array {
        $match = $m ?? self::currentMatch($g);
        if ($match !== null) {
            $matchKey = self::matchKey($g, $match);
            $stored = $match['squad_status'] ?? null;
            if (is_array($stored) && ($stored['match_key'] ?? '') === $matchKey && !empty($stored['decision'])) {
                return $stored;
            }
            $legacy = self::reconcileExistingMatch($g, $match, $matchKey);
            if ($legacy !== null) {
                return $legacy;
            }
            $legacyScene = self::reconcileActivePreMatchScene($g, $match, $matchKey);
            if ($legacyScene !== null) {
                return $legacyScene;
            }
        }
        return self::evaluate($g, $match);
    }

    /**
     * Materializa e persiste a decisão na partida atual de $g (idempotente).
     */
    public static function materialize(array &$g, array $options = []): ?array {
        if (empty($g['matches'])) {
            return null;
        }
        $i = Game::currentIndex($g);
        if (!isset($g['matches'][$i])) {
            return null;
        }
        $m = &$g['matches'][$i];
        return self::materializeForMatch($m, $g, $options);
    }

    /**
     * Materializa e persiste a decisão diretamente sobre &$m (idempotente).
     */
    public static function materializeForMatch(array &$m, array &$g, array $options = []): array {
        $matchKey = self::matchKey($g, $m);
        $stored = $m['squad_status'] ?? null;
        if (is_array($stored) && ($stored['match_key'] ?? '') === $matchKey && !empty($stored['decision'])) {
            return $stored;
        }

        $legacy = self::reconcileExistingMatch($g, $m, $matchKey);
        if ($legacy !== null) {
            $m['squad_status'] = $legacy;
            return $legacy;
        }

        $legacyScene = self::reconcileActivePreMatchScene($g, $m, $matchKey);
        if ($legacyScene !== null) {
            $m['squad_status'] = $legacyScene;
            return $legacyScene;
        }

        $result = self::evaluate($g, $m, $options);
        $m['squad_status'] = $result;
        return $result;
    }

    private static function reconcileExistingMatch(array $g, array $m, string $matchKey): ?array {
        $status = (string)($m['status'] ?? '');
        $partState = (string)($m['participation_state'] ?? '');
        $lineup = (string)($m['lineup'] ?? '');
        $hasParticipation = $partState !== '' || $lineup !== '' || in_array($status, ['em_andamento', 'intervalo', 'finalizada'], true);
        if (!$hasParticipation) {
            return null;
        }

        $decision = match (true) {
            $partState === 'SUSPENDED' || $lineup === 'suspenso' => self::DECISION_SUSPENDED,
            $partState === 'NOT_SELECTED' || in_array($lineup, ['não relacionado', 'nao_relacionado'], true) => self::DECISION_NOT_SELECTED,
            $partState === 'ON_BENCH' || in_array($lineup, ['reserva', 'banco'], true) => self::DECISION_BENCH,
            default => self::DECISION_STARTER,
        };

        $ref = OpportunityForecast::positionalReference($g, (string)($g['club'] ?? ''));
        $util = OpportunityForecast::utilization((float)$ref['technical'], (float)$ref['reference']);

        return self::buildResult(
            $matchKey,
            self::hierarchyLabel((float)$util['share']),
            (float)$util['related'],
            (float)$util['starter'],
            (float)$util['sub'],
            $decision,
            ['legacy_participation_preserved'],
            ['legacy_state' => $partState, 'legacy_lineup' => $lineup]
        );
    }

    private static function reconcileActivePreMatchScene(array $g, array $m, string $matchKey): ?array {
        if (($g['stage'] ?? '') !== 'pre_jogo') {
            return null;
        }
        $active = $g['active_situation'] ?? null;
        if (!is_array($active) || ($active['key'] ?? '') !== Scenes::key($g)) {
            return null;
        }

        $snap = $active['snapshot'] ?? null;
        $id = (int)($active['id'] ?? 0);
        $isBench = ($id === 6 || $id === 1200 || $id === 1201)
            || (!empty($snap['gating']['bench']))
            || (!empty($snap['bench']));
        $isStarter = (!$isBench) && (!empty($snap['gating']['starter']) || in_array($id, [4, 5], true));

        if (!$isBench && !$isStarter) {
            return null;
        }

        $eval = self::evaluate($g, $m);
        if ($eval['decision'] === self::DECISION_SUSPENDED || $eval['decision'] === self::DECISION_NOT_SELECTED) {
            // Precedência de indisponibilidade/suspensão prevalece mesmo em cena legada
            return $eval;
        }

        $decision = $isBench ? self::DECISION_BENCH : self::DECISION_STARTER;
        return self::buildResult(
            $matchKey,
            $eval['hierarchy'],
            $eval['related_probability'],
            $eval['starter_probability'],
            $eval['sub_probability'],
            $decision,
            ['legacy_active_scene_reconciled'],
            $eval['signals']
        );
    }

    private static function buildResult(
        string $matchKey,
        string $hierarchy,
        float $relatedProb,
        float $starterProb,
        float $subProb,
        string $decision,
        array $reasons,
        array $signals
    ): array {
        $lineup = match ($decision) {
            self::DECISION_SUSPENDED => 'suspenso',
            self::DECISION_NOT_SELECTED => 'não relacionado',
            self::DECISION_BENCH => 'reserva',
            default => 'titular',
        };
        $available = ($decision !== self::DECISION_SUSPENDED && $decision !== self::DECISION_NOT_SELECTED);
        return [
            'contract_version' => self::CONTRACT_VERSION,
            'match_key' => $matchKey,
            'hierarchy' => $hierarchy,
            'related_probability' => round($relatedProb, 6),
            'starter_probability' => round($starterProb, 6),
            'sub_probability' => round($subProb, 6),
            'decision' => $decision,
            'lineup' => $lineup,
            'available' => $available,
            'related' => $available,
            'starter' => $decision === self::DECISION_STARTER,
            'bench' => $decision === self::DECISION_BENCH,
            'reasons' => $reasons,
            'signals' => $signals,
        ];
    }

    private static function hierarchyLabel(float $share): string {
        return $share < 0.25
            ? 'Reserva eventual'
            : ($share < 0.45
                ? 'Reserva utilizado'
                : ($share < 0.65 ? 'Disputa por titularidade' : 'Titular provável'));
    }

    private static function recentAverageRating(array $g): ?float {
        if (!class_exists('Competition') || empty($g['matches'])) {
            return null;
        }
        $played = array_values(array_filter(
            Competition::playerMatches($g),
            static fn($m) => ($m['status'] ?? '') === 'finalizada'
                && in_array($g['club'] ?? '', [$m['home'] ?? '', $m['away'] ?? ''], true)
                && (($m['stats']['minutes'] ?? 0) > 0)
        ));
        if (!$played) {
            return null;
        }
        $last = array_slice($played, -3);
        $sum = 0.0;
        $count = 0;
        foreach ($last as $m) {
            $r = $m['stats']['rating'] ?? null;
            if (is_numeric($r) && (float)$r > 0) {
                $sum += (float)$r;
                $count++;
            }
        }
        return $count > 0 ? round($sum / $count, 2) : null;
    }

    private static function deterministicRoll(array $g, string $matchKey, string $channel): float {
        $seed = (string)($g['story_seed'] ?? (($g['name'] ?? '') . '|' . ($g['club'] ?? '') . '|' . ($g['position'] ?? '')));
        $digest = hash('sha256', 'squad_status:v' . self::CONTRACT_VERSION . ':' . $seed . ':' . $matchKey . ':' . $channel);
        return (hexdec(substr($digest, 0, 7)) % 10000) / 10000.0;
    }

    private static function clampProb(float $val, float $min, float $max): float {
        return max($min, min($max, $val));
    }

    private static function currentMatch(array $g): ?array {
        if (empty($g['matches']) || !class_exists('Game')) {
            return null;
        }
        try {
            $i = Game::currentIndex($g);
            return $g['matches'][$i] ?? null;
        } catch (LogicException) {
            return null;
        }
    }
}

