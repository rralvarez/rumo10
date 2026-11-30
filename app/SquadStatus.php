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

    private const VALID_DECISIONS = [
        self::DECISION_SUSPENDED,
        self::DECISION_NOT_SELECTED,
        self::DECISION_BENCH,
        self::DECISION_STARTER,
    ];

    /**
     * Identidade canônica da partida utilizando apenas identificadores efetivamente disponíveis.
     */
    public static function matchKey(array $g, array $m): string {
        $season = (int)($g['season'] ?? 1);
        $edition = (string)($m['edition'] ?? ($g['competition_edition'] ?? ($g['edition'] ?? '')));
        $cid = (string)($m['competition'] ?? ($g['competition_id'] ?? 'legacy'));
        $phase = (string)($m['phase'] ?? ($m['stage'] ?? ($g['competition_phase'] ?? 'regular')));
        $group = (string)($m['group'] ?? '');
        $tie = (string)($m['tie_id'] ?? ($m['tie'] ?? ($m['aggregate_id'] ?? ($m['leg'] ?? ''))));
        $round = (int)($m['round'] ?? ($g['round'] ?? 1));
        $home = (string)($m['home'] ?? '');
        $away = (string)($m['away'] ?? '');
        return 's' . $season
            . ':e' . $edition
            . ':c' . $cid
            . ':p' . $phase
            . ':g' . $group
            . ':t' . $tie
            . ':r' . $round
            . ':' . $home . '_vs_' . $away;
    }

    /**
     * Lista a chave canônica atual e as chaves legadas equivalentes da mesma partida (U1 -> R1 -> R2 -> R3).
     * Não aceita chaves de outra competição, temporada, fase, rodada ou confronto, nem edição explícita divergente.
     *
     * @return list<string>
     */
    public static function compatibleMatchKeys(array $g, array $m): array {
        $canonical = self::matchKey($g, $m);
        $keys = [$canonical];

        $season = (int)($g['season'] ?? 1);
        $cid = (string)($m['competition'] ?? ($g['competition_id'] ?? 'legacy'));
        $phase = (string)($m['phase'] ?? ($m['stage'] ?? ($g['competition_phase'] ?? 'regular')));
        $group = (string)($m['group'] ?? '');
        $tie = (string)($m['tie_id'] ?? ($m['tie'] ?? ($m['aggregate_id'] ?? ($m['leg'] ?? ''))));
        $round = (int)($m['round'] ?? ($g['round'] ?? 1));
        $home = (string)($m['home'] ?? '');
        $away = (string)($m['away'] ?? '');
        $legacyEdition = (string)($m['edition'] ?? ($g['competition_edition'] ?? ''));

        // R2: chave com :g:t: mas sem $g['edition']
        if ($legacyEdition === '') {
            $keys[] = 's' . $season . ':e:c' . $cid . ':p' . $phase . ':g' . $group . ':t' . $tie . ':r' . $round . ':' . $home . '_vs_' . $away;
        }
        // R1: chave com :e{legacyEdition}: e :t{r1Tie}:, sem :g: (e sem $m['tie'])
        $r1Tie = (string)($m['tie_id'] ?? ($m['aggregate_id'] ?? ($m['leg'] ?? '')));
        $keys[] = 's' . $season . ':e' . $legacyEdition . ':c' . $cid . ':p' . $phase . ':t' . $r1Tie . ':r' . $round . ':' . $home . '_vs_' . $away;

        // U1 inicial: sem :e:g:t:
        $keys[] = 's' . $season . ':c' . $cid . ':p' . $phase . ':r' . $round . ':' . $home . '_vs_' . $away;

        return array_values(array_unique($keys));
    }

    /**
     * Verifica impedimentos absolutos vigentes (suspensão ou indisponibilidade física).
     *
     * @return array{blocked:bool,decision:string,reasons:list<string>,suspended:bool,energia:float,risco_lesao:float}
     */
    public static function checkAbsoluteImpediment(array $g, ?array $m = null): array {
        $match = $m ?? self::currentMatch($g) ?? [];
        $p = class_exists('BalanceService') ? BalanceService::params('match.squad.status.v1') : [];
        $states = is_array($g['states'] ?? null) ? $g['states'] : [];
        $energia = is_numeric($states['energia'] ?? null) ? (float)$states['energia'] : 80.0;
        $riscoLesao = is_numeric($states['risco_lesao'] ?? null) ? (float)$states['risco_lesao'] : 0.0;

        $cid = (string)($match['competition'] ?? ($g['competition_id'] ?? 'legacy'));
        $suspended = class_exists('MatchDiscipline') && MatchDiscipline::isSuspended($g, $cid);
        if ($suspended) {
            return [
                'blocked' => true,
                'decision' => self::DECISION_SUSPENDED,
                'reasons' => ['suspended_competition'],
                'suspended' => true,
                'energia' => $energia,
                'risco_lesao' => $riscoLesao,
            ];
        }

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
            return [
                'blocked' => true,
                'decision' => self::DECISION_NOT_SELECTED,
                'reasons' => $unavailReasons,
                'suspended' => false,
                'energia' => $energia,
                'risco_lesao' => $riscoLesao,
            ];
        }

        return [
            'blocked' => false,
            'decision' => '',
            'reasons' => [],
            'suspended' => false,
            'energia' => $energia,
            'risco_lesao' => $riscoLesao,
        ];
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

        // 1 & 2. Precedência absoluta antes de carregar elenco de referência
        $impediment = self::checkAbsoluteImpediment($g, $match);
        $states = is_array($g['states'] ?? null) ? $g['states'] : [];
        $confTreinador = is_numeric($states['confianca_treinador'] ?? null) ? (float)$states['confianca_treinador'] : 50.0;
        $ritmo = is_numeric($states['ritmo_jogo'] ?? null) ? (float)$states['ritmo_jogo'] : 50.0;

        if ($impediment['blocked']) {
            return self::buildResult(
                $matchKey,
                'Indisponível',
                0.0,
                0.0,
                0.0,
                $impediment['decision'],
                $impediment['reasons'],
                [
                    'energia' => $impediment['energia'],
                    'confianca_treinador' => $confTreinador,
                    'ritmo_jogo' => $ritmo,
                    'risco_lesao' => $impediment['risco_lesao'],
                    'suspended' => $impediment['suspended'],
                    'reference_source' => 'skipped_impediment',
                ]
            );
        }

        $club = (string)($g['club'] ?? '');
        $ref = OpportunityForecast::positionalReference($g, $club);
        $technical = (float)$ref['technical'];
        $reference = (float)$ref['reference'];
        $baseUtil = OpportunityForecast::utilization($technical, $reference);
        $share = (float)$baseUtil['share'];
        $hierarchy = self::hierarchyLabel($share);
        $recentRating = self::recentAverageRating($g);

        $signals = [
            'technical' => round($technical, 2),
            'reference' => round($reference, 2),
            'reference_source' => $ref['source'],
            'energia' => $impediment['energia'],
            'confianca_treinador' => $confTreinador,
            'ritmo_jogo' => $ritmo,
            'risco_lesao' => $impediment['risco_lesao'],
            'recent_rating' => $recentRating,
            'suspended' => false,
        ];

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
        if ($impediment['energia'] < $fatigueThresh) {
            $contextDelta -= ($fatigueThresh - $impediment['energia']) * (float)($p['energy_fatigue_slope'] ?? 0.35);
            $reasons[] = 'low_energy_caution';
        } elseif ($impediment['energia'] >= (float)($p['energy_fresh_threshold'] ?? 85.0)) {
            $contextDelta += (float)($p['energy_fresh_bonus'] ?? 1.0);
        }

        $injuryThresh = (float)($p['injury_caution_threshold'] ?? 60.0);
        if ($impediment['risco_lesao'] >= $injuryThresh) {
            $contextDelta -= ($impediment['risco_lesao'] - $injuryThresh) * (float)($p['injury_caution_slope'] ?? 0.15);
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
     * Valida se um snapshot armazenado atende integralmente ao contrato vigente.
     *
     * @param string|list<string> $expectedMatchKeyOrList
     */
    public static function isValidSnapshot(mixed $stored, string|array $expectedMatchKeyOrList): bool {
        if (!is_array($stored)) {
            return false;
        }
        if (!is_int($stored['contract_version'] ?? null) || $stored['contract_version'] !== self::CONTRACT_VERSION) {
            return false;
        }
        $allowedKeys = is_array($expectedMatchKeyOrList) ? $expectedMatchKeyOrList : [$expectedMatchKeyOrList];
        $storedKey = $stored['match_key'] ?? '';
        if (!is_string($storedKey) || $storedKey === '' || !in_array($storedKey, $allowedKeys, true)) {
            return false;
        }
        if (!is_string($stored['hierarchy'] ?? null) || $stored['hierarchy'] === '') {
            return false;
        }
        $decision = $stored['decision'] ?? '';
        if (!is_string($decision) || !in_array($decision, self::VALID_DECISIONS, true)) {
            return false;
        }
        foreach (['available', 'related', 'starter', 'bench'] as $boolKey) {
            if (!array_key_exists($boolKey, $stored) || !is_bool($stored[$boolKey])) {
                return false;
            }
        }
        foreach (['related_probability', 'starter_probability', 'sub_probability'] as $probKey) {
            $raw = $stored[$probKey] ?? null;
            if ((!is_int($raw) && !is_float($raw)) || !is_finite((float)$raw)) {
                return false;
            }
            $pv = (float)$raw;
            if ($pv < 0.0 || $pv > 1.0) {
                return false;
            }
        }
        if (!is_array($stored['reasons'] ?? null) || !is_array($stored['signals'] ?? null)) {
            return false;
        }
        $signals = $stored['signals'];
        foreach (['energia', 'risco_lesao'] as $boundedKey) {
            if (array_key_exists($boundedKey, $signals)) {
                $sv = $signals[$boundedKey];
                if ((!is_int($sv) && !is_float($sv)) || !is_finite((float)$sv) || (float)$sv < 0.0 || (float)$sv > 100.0) {
                    return false;
                }
            }
        }

        $lineup = $stored['lineup'] ?? '';
        $reasons = $stored['reasons'];
        $isLegacyAmbiguous = in_array('legacy_ambiguous_participation_preserved', $reasons, true);
        if ($isLegacyAmbiguous) {
            if (
                $stored['available'] !== false
                || $stored['related'] !== false
                || $stored['starter'] !== false
                || $stored['bench'] !== false
            ) {
                return false;
            }
            $hasRevalMarker = in_array('post_scene_impediment_revalidated', $reasons, true);
            $hasOverrideMeta = ($stored['override_reason'] ?? '') === 'post_scene_impediment_revalidated'
                && is_string($stored['original_decision'] ?? null)
                && in_array($stored['original_decision'], self::VALID_DECISIONS, true);
            $zeroProbs = (float)$stored['related_probability'] === 0.0
                && (float)$stored['starter_probability'] === 0.0
                && (float)$stored['sub_probability'] === 0.0;

            if ($decision === self::DECISION_NOT_SELECTED) {
                if (!$hasRevalMarker) {
                    return in_array($lineup, ['indefinido', 'titular', 'reserva', 'banco', 'suspenso', 'não relacionado', 'nao_relacionado'], true);
                }
                $hasPhysicalCause = in_array('low_energy', $reasons, true) || in_array('high_injury_risk', $reasons, true);
                return $hasOverrideMeta
                    && $hasPhysicalCause
                    && $zeroProbs
                    && $lineup === 'não relacionado';
            }

            if ($decision === self::DECISION_SUSPENDED) {
                $hasDiscCause = in_array('suspended_competition', $reasons, true);
                $hasSuspSignal = self::hasCoherentLegacySuspensionSignal($signals);
                return $hasRevalMarker
                    && $hasOverrideMeta
                    && $hasDiscCause
                    && $hasSuspSignal
                    && $zeroProbs
                    && $lineup === 'suspenso';
            }

            // Nunca aceitar starter ou bench em contrato marcado como legado ambíguo
            return false;
        }

        $hasImpedimentReason = in_array('suspended_competition', $reasons, true)
            || in_array('low_energy', $reasons, true)
            || in_array('high_injury_risk', $reasons, true);
        if ($stored['available'] === true && $hasImpedimentReason) {
            return false;
        }

        return match ($decision) {
            self::DECISION_STARTER => $stored['starter'] === true
                && $stored['bench'] === false
                && $stored['related'] === true
                && $stored['available'] === true
                && $lineup === 'titular'
                && (float)$stored['related_probability'] > 0.0
                && (float)$stored['starter_probability'] > 0.0,
            self::DECISION_BENCH => $stored['bench'] === true
                && $stored['starter'] === false
                && $stored['related'] === true
                && $stored['available'] === true
                && $lineup === 'reserva'
                && (float)$stored['related_probability'] > 0.0,
            self::DECISION_SUSPENDED => $stored['starter'] === false
                && $stored['bench'] === false
                && $stored['related'] === false
                && $stored['available'] === false
                && $lineup === 'suspenso',
            self::DECISION_NOT_SELECTED => $stored['starter'] === false
                && $stored['bench'] === false
                && $stored['related'] === false
                && $lineup === 'não relacionado',
            default => false,
        };
    }

    /**
     * Valida estritamente a coerência booleana dos sinais de suspensão em legado ambíguo.
     */
    private static function hasCoherentLegacySuspensionSignal(array $signals): bool {
        $hasReval = array_key_exists('revalidated_suspended', $signals);
        $hasSusp = array_key_exists('suspended', $signals);
        if (!$hasReval && !$hasSusp) {
            return false;
        }
        $revalVal = $signals['revalidated_suspended'] ?? null;
        $suspVal = $signals['suspended'] ?? null;
        if (($hasReval && !is_bool($revalVal)) || ($hasSusp && !is_bool($suspVal))) {
            return false;
        }
        if ($hasReval && $hasSusp) {
            return $revalVal === true && $suspVal === true;
        }
        return $hasReval ? ($revalVal === true) : ($suspVal === true);
    }

    /**
     * Lê a decisão persistida ou reconcilia save legado sem mutar estado.
     */
    public static function read(array $g, ?array $m = null): array {
        $match = $m ?? self::currentMatch($g);
        if ($match !== null) {
            $matchKey = self::matchKey($g, $match);
            $allowedKeys = self::compatibleMatchKeys($g, $match);
            $stored = $match['squad_status'] ?? null;
            if (self::isValidSnapshot($stored, $allowedKeys)) {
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
        try {
            $i = Game::currentIndex($g);
        } catch (LogicException) {
            return null;
        }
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
        $allowedKeys = self::compatibleMatchKeys($g, $m);
        $stored = $m['squad_status'] ?? null;
        if (self::isValidSnapshot($stored, $allowedKeys)) {
            if ($stored['match_key'] !== $matchKey) {
                $stored['upgraded_from_key'] = $stored['match_key'];
                $stored['match_key'] = $matchKey;
                $m['squad_status'] = $stored;
            }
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

    /**
     * Revalida impedimentos absolutos imediatamente antes de MatchParticipation::prepare().
     * Preserva decisão esportiva original quando não surge novo impedimento e impede
     * promoção automática de atleta anteriormente indisponível/suspenso.
     */
    public static function revalidateBeforeMatch(array &$m, array &$g): array {
        $current = self::materializeForMatch($m, $g);
        $impediment = self::checkAbsoluteImpediment($g, $m);

        // Nunca promover automaticamente atleta já marcado como suspenso ou não relacionado
        if (!$impediment['blocked']) {
            return $current;
        }

        $alreadyBlockedSame = ($current['available'] === false)
            && ($current['decision'] === $impediment['decision'])
            && !array_diff($impediment['reasons'], $current['reasons'] ?? [])
            && (($current['signals']['revalidated_suspended'] ?? ($current['signals']['suspended'] ?? null)) === $impediment['suspended']);
        if ($alreadyBlockedSame) {
            return $current;
        }

        $originalDecision = $current['original_decision'] ?? $current['decision'];
        $reasons = array_values(array_unique(array_merge(
            $current['reasons'] ?? [],
            ['post_scene_impediment_revalidated'],
            $impediment['reasons']
        )));
        $signals = is_array($current['signals'] ?? null) ? $current['signals'] : [];
        $signals['energia'] = $impediment['energia'];
        $signals['risco_lesao'] = $impediment['risco_lesao'];
        $signals['suspended'] = $impediment['suspended'];
        $signals['revalidated_energia'] = $impediment['energia'];
        $signals['revalidated_risco_lesao'] = $impediment['risco_lesao'];
        $signals['revalidated_suspended'] = $impediment['suspended'];

        $updated = self::buildResult(
            $current['match_key'],
            $current['hierarchy'],
            0.0,
            0.0,
            0.0,
            $impediment['decision'],
            $reasons,
            $signals
        );
        $updated['original_decision'] = $originalDecision;
        $updated['override_reason'] = 'post_scene_impediment_revalidated';
        $m['squad_status'] = $updated;
        return $updated;
    }

    private static function reconcileExistingMatch(array $g, array $m, string $matchKey): ?array {
        $status = (string)($m['status'] ?? '');
        $partState = (string)($m['participation_state'] ?? '');
        $lineup = (string)($m['lineup'] ?? '');
        $hasParticipation = $partState !== '' || $lineup !== '' || in_array($status, ['em_andamento', 'intervalo', 'finalizada'], true);
        if (!$hasParticipation) {
            return null;
        }

        $isSuspended = ($partState === 'SUSPENDED' || $lineup === 'suspenso');
        $isNotSelected = ($partState === 'NOT_SELECTED' || in_array($lineup, ['não relacionado', 'nao_relacionado'], true));
        $isBenchLineup = in_array($lineup, ['reserva', 'banco'], true);
        $rawEntry = $m['entry'] ?? null;
        $hasValidIntEntry = is_int($rawEntry) || (is_string($rawEntry) && ctype_digit($rawEntry));
        $entryVal = $hasValidIntEntry ? (int)$rawEntry : null;
        if ($entryVal !== null && ($entryVal < 0 || $entryVal >= 90)) {
            $entryVal = null;
        }
        $hasExplicitSubIn = !empty($m['sub_in_recorded'])
            || (class_exists('MatchParticipation') && MatchParticipation::hasEntryEvidence($m) && $entryVal !== null && $entryVal > 0);
        $hasAnySubMarker = !empty($m['sub_in_recorded']) || ($entryVal !== null && $entryVal > 0);

        $isBench = ($partState === 'ON_BENCH' || $isBenchLineup || ($lineup === '' && $hasExplicitSubIn));
        $isStarter = ($lineup === 'titular' && !$hasAnySubMarker && $partState !== 'ON_BENCH')
            || ($partState === 'STARTING' && !$isBenchLineup && !$hasAnySubMarker);

        $realConflict = ($lineup === 'titular' && ($partState === 'ON_BENCH' || $hasAnySubMarker))
            || ($isBenchLineup && $partState === 'STARTING')
            || ($isSuspended && ($isBench || $isStarter || $isNotSelected))
            || ($isNotSelected && ($isBench || $isStarter));
        if ($realConflict || (!$isSuspended && !$isNotSelected && !$isBench && !$isStarter)) {
            $knownLineups = ['titular', 'reserva', 'banco', 'suspenso', 'não relacionado', 'nao_relacionado'];
            $canonicalLineup = ($lineup !== '' && in_array($lineup, $knownLineups, true)) ? $lineup : 'indefinido';
            $res = self::buildResult(
                $matchKey,
                'Legado preservado',
                0.0,
                0.0,
                0.0,
                self::DECISION_NOT_SELECTED,
                ['legacy_ambiguous_participation_preserved'],
                [
                    'legacy_state' => $partState,
                    'legacy_lineup' => $lineup,
                    'unknown_legacy_lineup' => ($lineup !== '' && !in_array($lineup, $knownLineups, true)),
                    'ambiguous_initial_lineup' => true,
                    'historical_minutes_preserved' => (int)($m['stats']['minutes'] ?? 0),
                ]
            );
            $res['available'] = false;
            $res['lineup'] = $canonicalLineup;
            return $res;
        }

        $decision = match (true) {
            $isSuspended => self::DECISION_SUSPENDED,
            $isNotSelected => self::DECISION_NOT_SELECTED,
            $isBench => self::DECISION_BENCH,
            default => self::DECISION_STARTER,
        };

        return self::buildResult(
            $matchKey,
            'Legado preservado',
            $decision === self::DECISION_SUSPENDED || $decision === self::DECISION_NOT_SELECTED ? 0.0 : 1.0,
            $decision === self::DECISION_STARTER ? 1.0 : 0.0,
            0.80,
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
        if (!is_array($active)) {
            return null;
        }
        $expectedKey = Scenes::key($g);
        $activeKey = (string)($active['key'] ?? '');
        $legacyNoCompKey = $g['season'] . ':' . $g['round'] . ':' . $g['stage'] . ':0';
        if ($activeKey !== $expectedKey && $activeKey !== $legacyNoCompKey) {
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

        $impediment = self::checkAbsoluteImpediment($g, $m);
        if ($impediment['blocked']) {
            $res = self::buildResult(
                $matchKey,
                'Indisponível',
                0.0,
                0.0,
                0.0,
                $impediment['decision'],
                array_merge(['legacy_scene_overridden_by_impediment'], $impediment['reasons']),
                [
                    'legacy_scene_id' => $id,
                    'legacy_scene_role' => $isBench ? 'bench' : 'starter',
                    'energia' => $impediment['energia'],
                    'risco_lesao' => $impediment['risco_lesao'],
                    'suspended' => $impediment['suspended'],
                ]
            );
            $res['original_decision'] = $isBench ? self::DECISION_BENCH : self::DECISION_STARTER;
            $res['override_reason'] = 'legacy_scene_overridden_by_impediment';
            return $res;
        }

        $decision = $isBench ? self::DECISION_BENCH : self::DECISION_STARTER;
        return self::buildResult(
            $matchKey,
            'Legado preservado',
            1.0,
            $isStarter ? 1.0 : 0.0,
            0.80,
            $decision,
            ['legacy_active_scene_reconciled'],
            ['legacy_scene_id' => $id]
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
        $available = ($decision !== self::DECISION_SUSPENDED)
            && !in_array('low_energy', $reasons, true)
            && !in_array('high_injury_risk', $reasons, true);
        $related = ($decision === self::DECISION_STARTER || $decision === self::DECISION_BENCH);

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
            'related' => $related,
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
        $compOrder = [];
        foreach (($g['season_competitions'] ?? []) as $pos => $cid) {
            $compOrder[(string)$cid] = (int)$pos;
        }
        $played = [];
        $idx = 0;
        foreach (Competition::playerMatches($g) as $m) {
            if (($m['status'] ?? '') === 'finalizada'
                && in_array($g['club'] ?? '', [$m['home'] ?? '', $m['away'] ?? ''], true)
                && (($m['stats']['minutes'] ?? 0) > 0)
                && is_numeric($m['stats']['rating'] ?? null)
                && (float)$m['stats']['rating'] > 0
            ) {
                $cid = (string)($m['competition'] ?? ($g['competition_id'] ?? 'legacy'));
                $played[] = [
                    'comp_order' => $compOrder[$cid] ?? 999,
                    'round' => (int)($m['round'] ?? 0),
                    'order' => $idx,
                    'rating' => (float)$m['stats']['rating'],
                ];
            }
            $idx++;
        }
        if (!$played) {
            return null;
        }
        usort($played, static fn(array $a, array $b): int => ($a['comp_order'] <=> $b['comp_order']) ?: ($a['round'] <=> $b['round']) ?: ($a['order'] <=> $b['order']));
        $last = array_slice($played, -3);
        $sum = array_sum(array_column($last, 'rating'));
        return round($sum / count($last), 2);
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
