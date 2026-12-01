<?php
declare(strict_types=1);

final class CareerStats {
    public const BASE_KEYS = ['games' => 0, 'goals' => 0, 'assists' => 0, 'minutes' => 0];
    public const PARTICIPATION_KEYS = [
        'team_matches' => 0,
        'starts' => 0,
        'sub_in' => 0,
        'unused_bench' => 0,
        'not_selected' => 0,
        'suspended' => 0,
    ];
    public const DISCIPLINE_KEYS = [
        'yellow_cards' => 0,
        'red_cards' => 0,
        'second_yellow' => 0,
        'direct_red' => 0,
    ];
    public const DETAIL_KEYS = [
        'team_matches' => 0,
        'starts' => 0,
        'sub_in' => 0,
        'unused_bench' => 0,
        'not_selected' => 0,
        'suspended' => 0,
        'yellow_cards' => 0,
        'red_cards' => 0,
        'second_yellow' => 0,
        'direct_red' => 0,
    ];
    public const EXIT_KEYS = [
        'tactical' => 0,
        'fatigue' => 0,
        'injury' => 0,
        'sent_off' => 0,
        'full_time' => 0,
    ];

    /**
     * Chave estável de identidade de partida com todas as dimensões disponíveis nos calendários oficiais.
     */
    public static function matchIdentityKey(array $m, string $fallbackComp = '', ?int $season = null): string {
        $sVal = $season ?? (isset($m['season']) && is_numeric($m['season']) ? (int)$m['season'] : null);
        $sStr = $sVal !== null ? (string)$sVal : '';
        $comp = (string)($m['competition'] ?? $m['competition_id'] ?? $fallbackComp);
        $phase = (string)($m['phase'] ?? '');
        $turn = isset($m['am_turn']) ? (string)$m['am_turn'] : '';
        $group = isset($m['group']) ? (string)$m['group'] : '';
        $round = isset($m['round']) ? (string)$m['round'] : '';
        $tie = isset($m['tie']) ? (string)$m['tie'] : '';
        $leg = isset($m['leg']) ? (string)$m['leg'] : '';
        $mid = isset($m['match_id']) ? (string)$m['match_id'] : (isset($m['id']) ? (string)$m['id'] : '');
        $home = (string)($m['home'] ?? '');
        $away = (string)($m['away'] ?? '');
        return "{$sStr}|{$comp}|{$phase}|{$turn}|{$group}|{$round}|{$tie}|{$leg}|{$mid}|{$home}|{$away}";
    }

    /**
     * Assinatura abrangente de conteúdo para distinguir duplicata idêntica de versão divergente.
     */
    private static function matchPayloadFingerprint(array $m): string {
        $st = is_array($m['stats'] ?? null) ? $m['stats'] : [];
        $logEvidence = [];
        foreach (($m['log'] ?? []) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $txt = (string)($entry['text'] ?? '');
            if (
                str_contains($txt, 'Você entra em campo')
                || str_contains($txt, 'Você é substituído')
                || str_contains($txt, 'Substituído por desgaste')
                || str_contains($txt, 'Lesão: você deixa o campo')
                || str_contains($txt, 'expulso')
                || str_contains($txt, 'Cartão')
            ) {
                $logEvidence[] = [
                    'minute' => $entry['minute'] ?? null,
                    'text' => $txt,
                    'source' => $entry['source'] ?? null,
                ];
            }
        }
        return (string)json_encode([
            'hg' => $m['hg'] ?? null,
            'ag' => $m['ag'] ?? null,
            'minute' => $m['minute'] ?? null,
            'lineup' => $m['lineup'] ?? null,
            'participation_state' => $m['participation_state'] ?? null,
            'entry' => $m['entry'] ?? null,
            'exit' => $m['exit'] ?? null,
            'entered_on_field' => !empty($m['entered_on_field']),
            'participated_on_field' => !empty($m['participated_on_field']),
            'sub_in_recorded' => !empty($m['sub_in_recorded']),
            'sub_out_recorded' => !empty($m['sub_out_recorded']),
            'exit_reason' => $m['exit_reason'] ?? null,
            'red_card_minute' => $m['red_card_minute'] ?? null,
            'stats' => [
                'goals' => $st['goals'] ?? null,
                'assists' => $st['assists'] ?? null,
                'shots' => $st['shots'] ?? null,
                'completed' => $st['completed'] ?? null,
                'tackles' => $st['tackles'] ?? null,
                'fouls' => $st['fouls'] ?? null,
                'cards' => $st['cards'] ?? null,
                'yellow_cards' => $st['yellow_cards'] ?? null,
                'red_cards' => $st['red_cards'] ?? null,
                'second_yellow' => $st['second_yellow'] ?? null,
                'direct_red' => $st['direct_red'] ?? null,
                'minutes' => $st['minutes'] ?? null,
                'rating' => $st['rating'] ?? null,
            ],
            'log_evidence' => $logEvidence,
        ], JSON_UNESCAPED_UNICODE);
    }

    /**
     * Extrai estatísticas individuais canônicas do protagonista em uma única partida finalizada,
     * reconciliada com MatchParticipation e MatchDiscipline sem fabricar zeros ou papéis.
     */
    public static function matchSummary(array $m, string $fallbackComp = '', ?int $season = null): array {
        $st = is_array($m['stats'] ?? null) ? $m['stats'] : [];
        $hasParticipationMeta = array_key_exists('participation_state', $m)
            || array_key_exists('lineup', $m)
            || array_key_exists('entry', $m)
            || array_key_exists('exit', $m);

        $state = (string)($m['participation_state'] ?? '');
        $lineup = (string)($m['lineup'] ?? '');

        $entryInfo = MatchParticipation::resolveEntry($m);
        $unreconciledEntryEvidence = false;
        if ($state === MatchParticipation::STATE_ON_BENCH) {
            $mProbe = $m;
            unset($mProbe['participation_state']);
            $probeInfo = MatchParticipation::resolveEntry($mProbe);
            if ($probeInfo['status'] === 'conflict' || $probeInfo['pending_future'] > 0) {
                $entryInfo = $probeInfo;
            } elseif ($probeInfo['status'] === 'valid') {
                // Evidência formal de entrada ainda não reconciliada com STATE_ON_BENCH
                $unreconciledEntryEvidence = true;
            }
        }
        $exitInfo = MatchParticipation::resolveExit($m);
        $hasParticipationConflict = ($entryInfo['status'] === 'conflict')
            || !empty($exitInfo['cause_conflict'])
            || !empty($exitInfo['time_conflict']);

        $usedLegacyMinutesFallback = false;
        if ($hasParticipationConflict) {
            $minutes = 0;
        } elseif ($hasParticipationMeta) {
            $mpMinutes = MatchParticipation::playedMinutes($m);
            if ($mpMinutes > 0) {
                $minutes = $mpMinutes;
            } elseif (
                !array_key_exists('participation_state', $m)
                && !in_array($lineup, ['suspenso', 'não relacionado', 'nao_relacionado'], true)
                && isset($st['minutes']) && is_numeric($st['minutes'])
                && (int)$st['minutes'] > 0
                && (int)$st['minutes'] <= MatchParticipation::MAX_VALID_MINUTE
                && !(
                    isset($m['entry'], $m['exit'])
                    && is_numeric($m['entry'])
                    && is_numeric($m['exit'])
                    && ((int)$m['entry'] >= 90 || (int)$m['exit'] < (int)$m['entry'] || (int)$m['entry'] < 0 || (int)$m['exit'] > MatchParticipation::MAX_VALID_MINUTE)
                )
            ) {
                // Save legado pré-F04 com minutagem histórica válida e metadados insuficientes (sem conflito)
                $minutes = (int)$st['minutes'];
                $usedLegacyMinutesFallback = true;
            } else {
                $minutes = 0;
            }
        } else {
            // Partida legada sem metadados de participação: preserva minutagem histórica consolidada
            $minutes = max(0, (int)($st['minutes'] ?? 0));
            $usedLegacyMinutesFallback = ($minutes > 0);
        }
        $played = ($minutes > 0);

        // Papel esportivo estrito: conflito ou evidência insuficiente/não reconciliada nunca vira unused_bench
        $role = null;
        if (!$hasParticipationConflict && !$usedLegacyMinutesFallback) {
            if ($state === MatchParticipation::STATE_SUSPENDED || $lineup === 'suspenso') {
                $role = 'suspended';
            } elseif ($state === MatchParticipation::STATE_NOT_SELECTED || in_array($lineup, ['não relacionado', 'nao_relacionado'], true)) {
                $role = 'not_selected';
            } elseif ($lineup === 'titular') {
                $role = $played ? 'starter' : null;
            } elseif (in_array($lineup, ['reserva', 'banco'], true) || $state === MatchParticipation::STATE_ON_BENCH) {
                if ($played) {
                    $role = 'sub_in';
                } elseif (
                    !$unreconciledEntryEvidence
                    && $entryInfo['pending_future'] === 0
                    && empty($m['entered_on_field'])
                    && empty($m['participated_on_field'])
                    && empty($m['sub_in_recorded'])
                    && ($state === MatchParticipation::STATE_ON_BENCH
                        || (isset($m['entry'], $m['exit']) && is_numeric($m['entry']) && is_numeric($m['exit']) && (int)$m['entry'] >= 90 && (int)$m['exit'] >= 90))
                ) {
                    $role = 'unused_bench';
                }
            }
        }
        $hasParticipationDetail = ($role !== null);

        // Janela efetiva [entry, exit] coerente com resolveEntry() e resolveExit()
        $entry = null;
        $exit = null;
        if ($played && !$hasParticipationConflict && !$usedLegacyMinutesFallback) {
            if ($entryInfo['status'] === 'valid' && $entryInfo['minute'] !== null) {
                $entry = (int)$entryInfo['minute'];
            } elseif (isset($m['entry']) && is_numeric($m['entry'])) {
                $eVal = (int)$m['entry'];
                if ($eVal >= 0 && $eVal < 90) {
                    $entry = $eVal;
                }
            }

            if ($exitInfo['status'] !== 'none' && $exitInfo['minute'] !== null) {
                $exit = (int)$exitInfo['minute'];
            } elseif (isset($m['exit']) && is_numeric($m['exit'])) {
                $xVal = (int)$m['exit'];
                if ($xVal >= 0 && $xVal <= MatchParticipation::MAX_VALID_MINUTE) {
                    $exit = $xVal;
                }
            }

            if ($entry !== null && $exit !== null && $exit < $entry) {
                $entry = null;
                $exit = null;
            }
        }

        // Motivo de saída comprovado (nunca fabricado)
        $exitReason = null;
        if (!$hasParticipationConflict && !$usedLegacyMinutesFallback && $played) {
            if ($exitInfo['status'] !== 'none' && in_array($exitInfo['kind'], ['tactical', 'fatigue', 'injury', 'sent_off'], true)) {
                $exitReason = $exitInfo['kind'];
            } elseif ($state === MatchParticipation::STATE_FULL_TIME) {
                $exitReason = 'full_time';
            }
        }
        $hasExitDetail = !$hasParticipationConflict && !$usedLegacyMinutesFallback && ($played ? ($exitReason !== null) : $hasParticipationDetail);

        // Disciplina independente por indicador: nunca converte desconhecido em 0
        $exp = MatchDiscipline::classifyExpulsion($m);
        $yellowCards = null;
        $redCards = null;
        $secondYellow = null;
        $directRed = null;

        $hasYellowKey = array_key_exists('yellow_cards', $st) && $st['yellow_cards'] !== null && is_numeric($st['yellow_cards']);
        $hasRedKey = array_key_exists('red_cards', $st) && $st['red_cards'] !== null && is_numeric($st['red_cards']);
        $hasCardsKey = array_key_exists('cards', $st) && $st['cards'] !== null && is_numeric($st['cards']);
        $has2YKey = array_key_exists('second_yellow', $st) && $st['second_yellow'] !== null && is_numeric($st['second_yellow']);
        $hasDRKey = array_key_exists('direct_red', $st) && $st['direct_red'] !== null && is_numeric($st['direct_red']);

        if ($exp['outcome'] !== 'conflict') {
            if ($exp['outcome'] === 'second_yellow') {
                $secondYellow = 1;
                $directRed = 0;
                $redCards = 1;
                $yellowCards = max(2, $hasYellowKey ? (int)$st['yellow_cards'] : 2);
            } elseif ($exp['outcome'] === 'direct_red') {
                $secondYellow = 0;
                $directRed = 1;
                $redCards = 1;
                if ($hasYellowKey) {
                    $yellowCards = (int)$st['yellow_cards'];
                } elseif ($hasCardsKey && (int)$st['cards'] === 1) {
                    // Total de cartões == 1 sendo o próprio vermelho direto -> 0 amarelos comprovado
                    $yellowCards = 0;
                } else {
                    // Sem yellow_cards explícito nem prova de total == 1: amarelos desconhecidos
                    $yellowCards = null;
                }
            } elseif ($exp['outcome'] === 'sent_off_unspecified') {
                $redCards = 1;
                $secondYellow = null;
                $directRed = null;
                $yellowCards = $hasYellowKey ? (int)$st['yellow_cards'] : null;
            } else {
                // Sem expulsão classificada: avalia red_cards e yellow_cards de forma independente
                if ($hasRedKey) {
                    $redCards = ((int)$st['red_cards'] > 0) ? 1 : 0;
                } elseif ($hasCardsKey && (int)$st['cards'] === 0) {
                    $redCards = 0;
                } elseif ($hasYellowKey && $hasCardsKey && (int)$st['cards'] === (int)$st['yellow_cards']) {
                    $redCards = 0;
                } elseif ($has2YKey && $hasDRKey) {
                    $redCards = ((int)$st['second_yellow'] > 0 || (int)$st['direct_red'] > 0) ? 1 : 0;
                }

                if ($hasYellowKey) {
                    $yellowCards = (int)$st['yellow_cards'];
                } elseif ($hasCardsKey && $redCards === 0) {
                    $yellowCards = (int)$st['cards'];
                }

                if ($redCards === 0) {
                    $secondYellow = 0;
                    $directRed = 0;
                } else {
                    $secondYellow = $has2YKey ? ((int)$st['second_yellow'] > 0 ? 1 : 0) : null;
                    $directRed = $hasDRKey ? ((int)$st['direct_red'] > 0 ? 1 : 0) : null;
                }
            }
        }

        $hasYellowDetail = ($yellowCards !== null);
        $hasRedDetail = ($redCards !== null);
        $hasRedSubtypeDetail = ($secondYellow !== null && $directRed !== null);
        $hasDisciplineDetail = ($hasYellowDetail || $hasRedDetail);

        return [
            'match_key' => self::matchIdentityKey($m, $fallbackComp, $season),
            'played' => $played,
            'role' => $role,
            'lineup' => $lineup !== '' ? $lineup : null,
            'participation_state' => $state !== '' ? $state : null,
            'entry' => $entry,
            'exit' => $exit,
            'minutes' => $minutes,
            'goals' => (int)($st['goals'] ?? 0),
            'assists' => (int)($st['assists'] ?? 0),
            'shots' => (int)($st['shots'] ?? 0),
            'completed' => (int)($st['completed'] ?? 0),
            'tackles' => (int)($st['tackles'] ?? 0),
            'fouls' => (int)($st['fouls'] ?? 0),
            'rating' => $played ? (float)($st['rating'] ?? 0.0) : 0.0,
            'yellow_cards' => $yellowCards,
            'red_cards' => $redCards,
            'second_yellow' => $secondYellow,
            'direct_red' => $directRed,
            'exit_reason' => $exitReason,
            'conflict' => $hasParticipationConflict,
            'has_participation_detail' => $hasParticipationDetail,
            'has_discipline_detail' => $hasDisciplineDetail,
            'has_yellow_detail' => $hasYellowDetail,
            'has_red_detail' => $hasRedDetail,
            'has_red_subtype_detail' => $hasRedSubtypeDetail,
            'has_exit_detail' => $hasExitDetail,
        ];
    }

    /**
     * Reconcilia múltiplas versões divergentes da mesma identidade de partida de forma simétrica
     * (independente da ordem dos registros): preserva apenas indicadores em consenso unânime.
     */
    private static function reconcileConflictingVersions(array $versions, string $compId, ?int $season): array {
        $summaries = array_map(
            static fn(array $v): array => self::matchSummary($v, $compId, $season),
            $versions
        );
        $consensus = static function (string $field) use ($summaries): array {
            $first = $summaries[0][$field] ?? null;
            foreach ($summaries as $s) {
                if (($s[$field] ?? null) !== $first) {
                    return ['agreed' => false, 'value' => null];
                }
            }
            return ['agreed' => true, 'value' => $first];
        };

        $playedC = $consensus('played');
        $goalsC = $consensus('goals');
        $assistsC = $consensus('assists');
        $minutesC = $consensus('minutes');
        $ratingC = $consensus('rating');
        $roleC = $consensus('role');
        $yellowC = $consensus('yellow_cards');
        $redC = $consensus('red_cards');
        $secYC = $consensus('second_yellow');
        $dirRC = $consensus('direct_red');
        $exitRC = $consensus('exit_reason');

        $roleVal = ($roleC['agreed'] && $roleC['value'] !== null) ? $roleC['value'] : null;
        $yellowVal = ($yellowC['agreed'] && $yellowC['value'] !== null) ? $yellowC['value'] : null;
        $redVal = ($redC['agreed'] && $redC['value'] !== null) ? $redC['value'] : null;
        $secYVal = ($secYC['agreed'] && $secYC['value'] !== null) ? $secYC['value'] : null;
        $dirRVal = ($dirRC['agreed'] && $dirRC['value'] !== null) ? $dirRC['value'] : null;
        $exitVal = ($exitRC['agreed'] && $exitRC['value'] !== null) ? $exitRC['value'] : null;

        return [
            'played' => $playedC['agreed'] ? (bool)$playedC['value'] : false,
            'goals' => $goalsC['agreed'] ? (int)$goalsC['value'] : 0,
            'assists' => $assistsC['agreed'] ? (int)$assistsC['value'] : 0,
            'minutes' => $minutesC['agreed'] ? (int)$minutesC['value'] : 0,
            'rating' => $ratingC['agreed'] ? (float)$ratingC['value'] : 0.0,
            'role' => $roleVal,
            'yellow_cards' => $yellowVal,
            'red_cards' => $redVal,
            'second_yellow' => $secYVal,
            'direct_red' => $dirRVal,
            'exit_reason' => $exitVal,
            'has_participation_detail' => ($roleVal !== null),
            'has_yellow_detail' => ($yellowVal !== null),
            'has_red_detail' => ($redVal !== null),
            'has_red_subtype_detail' => ($secYVal !== null && $dirRVal !== null),
            'has_exit_detail' => ($exitVal !== null || ($playedC['agreed'] && !$playedC['value'] && $roleVal !== null)),
            'identity_conflict' => true,
        ];
    }

    private static function emptyBucket(?string $compId = null): array {
        $b = [
            'goals' => 0,
            'assists' => 0,
            'minutes' => 0,
            'games' => 0,
            'average' => 0.0,
            'team_matches' => 0,
            'starts' => 0,
            'sub_in' => 0,
            'unused_bench' => 0,
            'not_selected' => 0,
            'suspended' => 0,
            'yellow_cards' => 0,
            'red_cards' => 0,
            'second_yellow' => 0,
            'direct_red' => 0,
            'exits' => self::EXIT_KEYS,
            '_rating_sum' => 0.0,
            '_cov_part' => 0,
            '_cov_yellow' => 0,
            '_cov_red' => 0,
            '_cov_red_sub' => 0,
            '_cov_exit' => 0,
            '_id_conflicts' => 0,
        ];
        if ($compId !== null) {
            $b = ['competition' => $compId] + $b;
        }
        return $b;
    }

    private static function finalizeBucket(array $b): array {
        $tm = (int)$b['team_matches'];
        $games = (int)$b['games'];
        $b['average'] = $games > 0 ? round($b['_rating_sum'] / $games, 2) : 0.0;

        $covPart = (int)$b['_cov_part'];
        $covYellow = (int)$b['_cov_yellow'];
        $covRed = (int)$b['_cov_red'];
        $covRedSub = (int)$b['_cov_red_sub'];
        $covExit = (int)$b['_cov_exit'];
        $idConflicts = (int)$b['_id_conflicts'];

        if ($tm > 0) {
            if ($covPart === 0) {
                $b['starts'] = null;
                $b['sub_in'] = null;
                $b['unused_bench'] = null;
                $b['not_selected'] = null;
                $b['suspended'] = null;
            }
            if ($covYellow === 0) {
                $b['yellow_cards'] = null;
            }
            if ($covRed === 0) {
                $b['red_cards'] = null;
            }
            if ($covRedSub === 0) {
                $b['second_yellow'] = null;
                $b['direct_red'] = null;
            }
            if ($covExit === 0) {
                $b['exits'] = array_fill_keys(array_keys(self::EXIT_KEYS), null);
            }
        }

        $b['coverage'] = [
            'team_matches' => $tm,
            'participation' => $covPart,
            'yellow_cards' => $covYellow,
            'red_cards' => $covRed,
            'red_subtype' => $covRedSub,
            'exits' => $covExit,
            'identity_conflicts' => $idConflicts,
            'complete' => ($tm === 0) || (
                $idConflicts === 0
                && $covPart === $tm
                && $covYellow === $tm
                && $covRed === $tm
                && $covRedSub === $tm
                && $covExit === $tm
            ),
        ];

        unset($b['_rating_sum'], $b['_cov_part'], $b['_cov_yellow'], $b['_cov_red'], $b['_cov_red_sub'], $b['_cov_exit'], $b['_id_conflicts']);
        return $b;
    }

    /**
     * Agrega estatísticas individuais canônicas a partir de uma lista de partidas.
     * - Duplicatas idênticas: contabilizadas uma única vez.
     * - Versões divergentes da mesma identidade: contabilizadas como 1 partida em conflito
     *   (sem dupla contagem e independente da ordem dos registros).
     */
    public static function aggregateMatches(array $matches, string $club, ?int $season = null): array {
        $groups = [];
        foreach ($matches as $m) {
            if (($m['status'] ?? '') !== 'finalizada') {
                continue;
            }
            if ($club !== '' && !in_array($club, [(string)($m['home'] ?? ''), (string)($m['away'] ?? '')], true)) {
                continue;
            }
            $compId = (string)($m['competition'] ?? $m['competition_id'] ?? 'legacy');
            $key = self::matchIdentityKey($m, $compId, $season);
            $fp = self::matchPayloadFingerprint($m);
            if (!isset($groups[$key])) {
                $groups[$key] = ['comp' => $compId, 'versions' => [$fp => $m]];
            } elseif (!isset($groups[$key]['versions'][$fp])) {
                $groups[$key]['versions'][$fp] = $m;
            }
        }

        $root = self::emptyBucket();
        $byComp = [];

        foreach ($groups as $grp) {
            $compId = $grp['comp'];
            $versions = array_values($grp['versions']);
            if (count($versions) === 1) {
                $ms = self::matchSummary($versions[0], $compId, $season);
                $isIdConflict = false;
            } else {
                $ms = self::reconcileConflictingVersions($versions, $compId, $season);
                $isIdConflict = true;
            }

            if (!isset($byComp[$compId])) {
                $byComp[$compId] = self::emptyBucket($compId);
            }

            foreach ([&$root, &$byComp[$compId]] as &$bucket) {
                $bucket['team_matches']++;
                if ($isIdConflict) {
                    $bucket['_id_conflicts']++;
                }
                $bucket['goals'] += $ms['goals'];
                $bucket['assists'] += $ms['assists'];
                $bucket['minutes'] += $ms['minutes'];

                if ($ms['played']) {
                    $bucket['games']++;
                    $bucket['_rating_sum'] += $ms['rating'];
                }

                if ($ms['has_participation_detail']) {
                    $bucket['_cov_part']++;
                    match ($ms['role']) {
                        'starter' => $bucket['starts']++,
                        'sub_in' => $bucket['sub_in']++,
                        'unused_bench' => $bucket['unused_bench']++,
                        'not_selected' => $bucket['not_selected']++,
                        'suspended' => $bucket['suspended']++,
                        default => null,
                    };
                }

                if ($ms['has_yellow_detail']) {
                    $bucket['_cov_yellow']++;
                    $bucket['yellow_cards'] += (int)$ms['yellow_cards'];
                }
                if ($ms['has_red_detail']) {
                    $bucket['_cov_red']++;
                    $bucket['red_cards'] += (int)$ms['red_cards'];
                }
                if ($ms['has_red_subtype_detail']) {
                    $bucket['_cov_red_sub']++;
                    $bucket['second_yellow'] += (int)$ms['second_yellow'];
                    $bucket['direct_red'] += (int)$ms['direct_red'];
                }
                if ($ms['has_exit_detail']) {
                    $bucket['_cov_exit']++;
                    if ($ms['exit_reason'] !== null && isset($bucket['exits'][$ms['exit_reason']])) {
                        $bucket['exits'][$ms['exit_reason']]++;
                    }
                }
            }
            unset($bucket);
        }

        $out = self::finalizeBucket($root);
        $out['by_competition'] = [];
        foreach ($byComp as $cid => $cb) {
            $out['by_competition'][$cid] = self::finalizeBucket($cb);
        }
        $out['stats_schema'] = 2;
        return $out;
    }

    /**
     * Avalia cobertura real por domínio sem substituir team_matches desconhecido por games.
     */
    private static function rowCoverage(array $row): array {
        if (isset($row['coverage']) && is_array($row['coverage']) && array_key_exists('complete', $row['coverage'])) {
            return [
                'team_matches' => array_key_exists('team_matches', $row['coverage']) && $row['coverage']['team_matches'] !== null
                    ? (int)$row['coverage']['team_matches']
                    : null,
                'participation' => (int)($row['coverage']['participation'] ?? 0),
                'yellow_cards' => (int)($row['coverage']['yellow_cards'] ?? 0),
                'red_cards' => (int)($row['coverage']['red_cards'] ?? 0),
                'red_subtype' => (int)($row['coverage']['red_subtype'] ?? 0),
                'exits' => (int)($row['coverage']['exits'] ?? 0),
                'identity_conflicts' => (int)($row['coverage']['identity_conflicts'] ?? 0),
                'complete' => (bool)$row['coverage']['complete'],
            ];
        }
        $tm = (array_key_exists('team_matches', $row) && $row['team_matches'] !== null && is_numeric($row['team_matches']))
            ? (int)$row['team_matches']
            : null;
        $hasPart = array_key_exists('starts', $row) && $row['starts'] !== null;
        $hasYellow = array_key_exists('yellow_cards', $row) && $row['yellow_cards'] !== null;
        $hasRed = array_key_exists('red_cards', $row) && $row['red_cards'] !== null;
        $hasRedSub = array_key_exists('second_yellow', $row) && $row['second_yellow'] !== null
            && array_key_exists('direct_red', $row) && $row['direct_red'] !== null;
        $hasExit = isset($row['exits']) && is_array($row['exits']) && array_filter($row['exits'], static fn($v) => $v !== null) !== [];
        return [
            'team_matches' => $tm,
            'participation' => ($tm !== null && $hasPart) ? $tm : 0,
            'yellow_cards' => ($tm !== null && $hasYellow) ? $tm : 0,
            'red_cards' => ($tm !== null && $hasRed) ? $tm : 0,
            'red_subtype' => ($tm !== null && $hasRedSub) ? $tm : 0,
            'exits' => ($tm !== null && $hasExit) ? $tm : 0,
            'identity_conflicts' => 0,
            'complete' => ($tm !== null && $hasPart && $hasYellow && $hasRed && $hasRedSub),
        ];
    }

    private static function mergeDomainCoverage(array $acc, array $cov): array {
        if ($acc['team_matches'] === null || $cov['team_matches'] === null) {
            $acc['team_matches'] = null;
        } else {
            $acc['team_matches'] += (int)$cov['team_matches'];
        }
        foreach (['participation', 'yellow_cards', 'red_cards', 'red_subtype', 'exits', 'identity_conflicts'] as $dk) {
            $acc[$dk] += (int)($cov[$dk] ?? 0);
        }
        $acc['complete'] = $acc['complete'] && !empty($cov['complete']);
        return $acc;
    }

    private static function emptyDomainCoverage(): array {
        return [
            'team_matches' => 0,
            'participation' => 0,
            'yellow_cards' => 0,
            'red_cards' => 0,
            'red_subtype' => 0,
            'exits' => 0,
            'identity_conflicts' => 0,
            'complete' => true,
        ];
    }

    private static function nullableInt(array $row, string $key): ?int {
        return (array_key_exists($key, $row) && $row[$key] !== null && is_numeric($row[$key]))
            ? (int)$row[$key]
            : null;
    }

    private static function normalizeExits(array $row): array {
        $out = [];
        $src = (isset($row['exits']) && is_array($row['exits'])) ? $row['exits'] : [];
        foreach (self::EXIT_KEYS as $ek => $_) {
            $out[$ek] = (array_key_exists($ek, $src) && $src[$ek] !== null && is_numeric($src[$ek]))
                ? (int)$src[$ek]
                : null;
        }
        return $out;
    }

    /** Históricos concluídos + temporada atual exatamente uma vez, preservando nulos e cobertura granular. */
    public static function collect(array $g): array {
        if (isset($g['retired_summary'])) {
            $data = $g['retired_summary']['statistics'] ?? [];
            $rawTotals = is_array($data['totals'] ?? null) ? $data['totals'] : [];
            $totals = array_replace(self::BASE_KEYS, array_intersect_key($rawTotals, self::BASE_KEYS));
            foreach (self::DETAIL_KEYS as $k => $_) {
                $totals[$k] = self::nullableInt($rawTotals, $k);
            }
            $totals['exits'] = self::normalizeExits($rawTotals);

            $clubs = array_map(static function (array $r): array {
                $row = ['club' => $r['club']] + array_replace(self::BASE_KEYS, array_intersect_key($r, self::BASE_KEYS));
                foreach (self::DETAIL_KEYS as $k => $_) {
                    $row[$k] = self::nullableInt($r, $k);
                }
                $row['exits'] = self::normalizeExits($r);
                $row['coverage'] = self::rowCoverage($r);
                $row['has_detail'] = ($row['starts'] !== null || $row['yellow_cards'] !== null || $row['red_cards'] !== null);
                $row['partial_detail'] = !empty($r['partial_detail']) || ($row['has_detail'] && empty($row['coverage']['complete']));
                return $row;
            }, $data['clubs'] ?? []);

            $seasons = array_map(static function (array $r): array {
                $row = ['club' => $r['club'], 'season' => $r['season'], 'current' => false]
                    + array_replace(self::BASE_KEYS, array_intersect_key($r, self::BASE_KEYS));
                foreach (self::DETAIL_KEYS as $k => $_) {
                    $row[$k] = self::nullableInt($r, $k);
                }
                $row['exits'] = self::normalizeExits($r);
                $row['coverage'] = self::rowCoverage($r);
                $row['has_detail'] = ($row['starts'] !== null || $row['yellow_cards'] !== null || $row['red_cards'] !== null);
                if (!empty($r['by_competition']) && is_array($r['by_competition'])) {
                    $row['by_competition'] = $r['by_competition'];
                }
                return $row;
            }, $data['seasons'] ?? []);

            $competitions = array_map(static function (array $r): array {
                $row = ['competition' => $r['competition'] ?? 'legacy'] + array_replace(self::BASE_KEYS, array_intersect_key($r, self::BASE_KEYS));
                foreach (self::DETAIL_KEYS as $k => $_) {
                    $row[$k] = self::nullableInt($r, $k);
                }
                $row['exits'] = self::normalizeExits($r);
                $row['coverage'] = self::rowCoverage($r);
                $row['complete'] = array_key_exists('complete', $r) ? ((bool)$r['complete'] && (bool)$row['coverage']['complete']) : (bool)$row['coverage']['complete'];
                if (!empty($r['documented_seasons_only'])) {
                    $row['documented_seasons_only'] = true;
                    $row['complete'] = false;
                    $row['coverage']['complete'] = false;
                }
                if (isset($r['documented_seasons']) && is_numeric($r['documented_seasons'])) {
                    $row['documented_seasons'] = (int)$r['documented_seasons'];
                }
                return $row;
            }, $data['competitions'] ?? []);

            $detailedCount = count(array_filter($seasons, static fn($s) => !empty($s['coverage']['complete'])));
            $domainCov = self::emptyDomainCoverage();
            foreach ($seasons as $s) {
                $domainCov = self::mergeDomainCoverage($domainCov, $s['coverage']);
            }
            $coverage = is_array($data['coverage'] ?? null)
                ? array_merge($domainCov, $data['coverage'])
                : ($domainCov + [
                    'total_seasons' => count($seasons),
                    'detailed_seasons' => $detailedCount,
                    'complete' => count($seasons) > 0 && $detailedCount === count($seasons) && $domainCov['complete'],
                ]);

            return [
                'totals' => $totals,
                'clubs' => $clubs,
                'seasons' => $seasons,
                'competitions' => $competitions,
                'coverage' => $coverage,
            ];
        }

        $rows = [];
        $clubs = [];
        $competitions = [];

        $extractRow = static function (array $src, string $club, int $season, bool $current): array {
            $cov = self::rowCoverage($src);
            $row = ['club' => $club, 'season' => $season, 'current' => $current]
                + array_replace(self::BASE_KEYS, array_intersect_key($src, self::BASE_KEYS));
            foreach (self::DETAIL_KEYS as $k => $_) {
                $row[$k] = self::nullableInt($src, $k);
            }
            $row['exits'] = self::normalizeExits($src);
            $row['coverage'] = $cov;
            $row['has_detail'] = ($row['starts'] !== null || $row['yellow_cards'] !== null || $row['red_cards'] !== null);
            if (!empty($src['by_competition']) && is_array($src['by_competition'])) {
                $row['by_competition'] = $src['by_competition'];
            }
            return $row;
        };

        $seenSeasons = [];
        $compHistoryBySeason = [];
        foreach ($g['competition_history'] ?? [] as $ch) {
            if (!is_array($ch) || !isset($ch['season'])) {
                continue;
            }
            $chSeason = (int)$ch['season'];
            if (!empty($ch['results']) && is_array($ch['results'])) {
                $compHistoryBySeason[$chSeason] = array_keys($ch['results']);
            }
        }
        $undocumentedCompSeasons = [];
        $opaqueLegacySeasons = 0;

        foreach ($g['history'] ?? [] as $h) {
            $sNum = (int)($h['season'] ?? 0);
            $sClub = (string)($h['club'] ?? '');
            $sKey = "{$sNum}|{$sClub}";
            if (isset($seenSeasons[$sKey])) {
                continue;
            }
            $seenSeasons[$sKey] = true;
            $row = $extractRow($h, $sClub, $sNum, false);
            if (empty($row['by_competition'])) {
                $knownComps = [];
                if (!empty($h['competitions']) && is_array($h['competitions'])) {
                    $knownComps = array_merge($knownComps, array_keys($h['competitions']));
                }
                if (isset($compHistoryBySeason[$sNum])) {
                    $knownComps = array_merge($knownComps, $compHistoryBySeason[$sNum]);
                }
                $knownComps = array_values(array_unique($knownComps));
                if ($knownComps) {
                    foreach ($knownComps as $kc) {
                        $undocumentedCompSeasons[(string)$kc] = ($undocumentedCompSeasons[(string)$kc] ?? 0) + 1;
                    }
                } else {
                    $opaqueLegacySeasons++;
                }
            }
            $rows[] = $row;
        }

        if (empty($g['starting'])) {
            $curSeason = (int)($g['season'] ?? 1);
            $curClub = (string)($g['club'] ?? '');
            $curKey = "{$curSeason}|{$curClub}";
            if (!isset($seenSeasons[$curKey])) {
                $curSummary = Game::summary($g);
                $rows[] = $extractRow($curSummary, $curClub, $curSeason, ($g['stage'] ?? '') !== 'aposentado');
            }
        }

        $total = self::BASE_KEYS;
        $detailSums = array_fill_keys(array_keys(self::DETAIL_KEYS), 0);
        $detailKnownCount = array_fill_keys(array_keys(self::DETAIL_KEYS), 0);
        $exitSums = array_fill_keys(array_keys(self::EXIT_KEYS), 0);
        $exitKnownCount = array_fill_keys(array_keys(self::EXIT_KEYS), 0);
        $careerDomainCov = self::emptyDomainCoverage();
        $completeSeasons = 0;

        foreach ($rows as $row) {
            $club = $row['club'];
            if (!isset($clubs[$club])) {
                $clubs[$club] = [
                    'club' => $club,
                    '_total_seasons' => 0,
                    '_complete_seasons' => 0,
                    '_known' => array_fill_keys(array_keys(self::DETAIL_KEYS), 0),
                    '_exit_known' => array_fill_keys(array_keys(self::EXIT_KEYS), 0),
                    'coverage' => self::emptyDomainCoverage(),
                    'exits' => self::EXIT_KEYS,
                ] + self::BASE_KEYS + self::DETAIL_KEYS;
            }
            $clubs[$club]['_total_seasons']++;
            $clubs[$club]['coverage'] = self::mergeDomainCoverage($clubs[$club]['coverage'], $row['coverage']);
            $careerDomainCov = self::mergeDomainCoverage($careerDomainCov, $row['coverage']);

            if (!empty($row['coverage']['complete'])) {
                $completeSeasons++;
                $clubs[$club]['_complete_seasons']++;
            }

            foreach (self::BASE_KEYS as $bk => $_) {
                $val = (int)($row[$bk] ?? 0);
                $total[$bk] += $val;
                $clubs[$club][$bk] += $val;
            }

            foreach (self::DETAIL_KEYS as $dk => $_) {
                if ($row[$dk] !== null) {
                    $detailSums[$dk] += (int)$row[$dk];
                    $detailKnownCount[$dk]++;
                    $clubs[$club][$dk] += (int)$row[$dk];
                    $clubs[$club]['_known'][$dk]++;
                }
            }

            foreach (self::EXIT_KEYS as $ek => $_) {
                if (($row['exits'][$ek] ?? null) !== null) {
                    $exitSums[$ek] += (int)$row['exits'][$ek];
                    $exitKnownCount[$ek]++;
                    $clubs[$club]['exits'][$ek] += (int)$row['exits'][$ek];
                    $clubs[$club]['_exit_known'][$ek]++;
                }
            }

            if (!empty($row['by_competition']) && is_array($row['by_competition'])) {
                foreach ($row['by_competition'] as $compId => $cData) {
                    if (!isset($competitions[$compId])) {
                        $competitions[$compId] = [
                            'competition' => $compId,
                            '_known' => array_fill_keys(array_keys(self::DETAIL_KEYS), 0),
                            '_exit_known' => array_fill_keys(array_keys(self::EXIT_KEYS), 0),
                            '_doc_seasons' => 0,
                            'coverage' => self::emptyDomainCoverage(),
                            'exits' => self::EXIT_KEYS,
                        ] + self::BASE_KEYS + self::DETAIL_KEYS;
                    }
                    $competitions[$compId]['_doc_seasons']++;
                    $cCov = self::rowCoverage($cData);
                    $competitions[$compId]['coverage'] = self::mergeDomainCoverage($competitions[$compId]['coverage'], $cCov);
                    foreach (self::BASE_KEYS as $bk => $_) {
                        $competitions[$compId][$bk] += (int)($cData[$bk] ?? 0);
                    }
                    foreach (self::DETAIL_KEYS as $dk => $_) {
                        $v = self::nullableInt($cData, $dk);
                        if ($v !== null) {
                            $competitions[$compId][$dk] += $v;
                            $competitions[$compId]['_known'][$dk]++;
                        }
                    }
                    $cExits = self::normalizeExits($cData);
                    foreach (self::EXIT_KEYS as $ek => $_) {
                        if ($cExits[$ek] !== null) {
                            $competitions[$compId]['exits'][$ek] += $cExits[$ek];
                            $competitions[$compId]['_exit_known'][$ek]++;
                        }
                    }
                }
            }
        }

        foreach (self::DETAIL_KEYS as $dk => $_) {
            $total[$dk] = ($detailKnownCount[$dk] > 0) ? $detailSums[$dk] : null;
        }
        $total['exits'] = [];
        foreach (self::EXIT_KEYS as $ek => $_) {
            $total['exits'][$ek] = ($exitKnownCount[$ek] > 0) ? $exitSums[$ek] : null;
        }

        foreach ($clubs as &$clubRow) {
            $anyKnown = false;
            foreach (self::DETAIL_KEYS as $dk => $_) {
                if ($clubRow['_known'][$dk] > 0) {
                    $anyKnown = true;
                } else {
                    $clubRow[$dk] = null;
                }
            }
            foreach (self::EXIT_KEYS as $ek => $_) {
                if ($clubRow['_exit_known'][$ek] === 0) {
                    $clubRow['exits'][$ek] = null;
                }
            }
            $clubRow['has_detail'] = $anyKnown;
            $clubRow['partial_detail'] = ($anyKnown && empty($clubRow['coverage']['complete']));
            unset($clubRow['_known'], $clubRow['_exit_known'], $clubRow['_total_seasons'], $clubRow['_complete_seasons']);
        }
        unset($clubRow);

        foreach ($competitions as $cid => &$compRow) {
            foreach (self::DETAIL_KEYS as $dk => $_) {
                if ($compRow['_known'][$dk] === 0) {
                    $compRow[$dk] = null;
                }
            }
            foreach (self::EXIT_KEYS as $ek => $_) {
                if ($compRow['_exit_known'][$ek] === 0) {
                    $compRow['exits'][$ek] = null;
                }
            }
            $hasUndocForComp = (($undocumentedCompSeasons[(string)$cid] ?? 0) > 0) || ($opaqueLegacySeasons > 0);
            $compRow['documented_seasons'] = (int)$compRow['_doc_seasons'];
            $compRow['documented_seasons_only'] = $hasUndocForComp;
            if ($hasUndocForComp) {
                $compRow['coverage']['team_matches'] = null;
                $compRow['coverage']['complete'] = false;
            }
            $compRow['complete'] = (bool)$compRow['coverage']['complete'];
            unset($compRow['_known'], $compRow['_exit_known'], $compRow['_doc_seasons']);
        }
        unset($compRow);

        $totalSeasons = count($rows);
        return [
            'totals' => $total,
            'clubs' => array_values($clubs),
            'seasons' => $rows,
            'competitions' => array_values($competitions),
            'coverage' => $careerDomainCov + [
                'total_seasons' => $totalSeasons,
                'detailed_seasons' => $completeSeasons,
                'complete' => ($totalSeasons > 0 && $completeSeasons === $totalSeasons && $careerDomainCov['complete']),
            ],
        ];
    }

    public static function exitReasonLabel(?string $reason): string {
        return match ($reason) {
            'tactical' => 'Substituído (opção tática)',
            'fatigue' => 'Substituído (desgaste)',
            'injury' => 'Substituído (lesão)',
            'sent_off' => 'Expulso',
            'full_time' => 'Partida completa',
            default => '',
        };
    }

    public static function roleLabel(?string $role, ?int $entry = null): string {
        return match ($role) {
            'starter' => 'Titular',
            'sub_in' => $entry !== null ? "Reserva (entrou aos {$entry}′)" : 'Reserva utilizado',
            'unused_bench' => 'Reserva não utilizado',
            'not_selected' => 'Não relacionado',
            'suspended' => 'Suspenso',
            default => '',
        };
    }

    public static function partialCoverageNote(array $coverage): string {
        if (!empty($coverage['complete'])) {
            return '';
        }
        $tm = $coverage['team_matches'] ?? null;
        $conflicts = (int)($coverage['identity_conflicts'] ?? 0);
        if ($conflicts > 0) {
            return 'Cobertura parcial: há conflito de identidade em ' . $conflicts . ' partida(s); dados indisponíveis exibem —.';
        }
        if ($tm !== null && $tm > 0) {
            $p = (int)($coverage['participation'] ?? 0);
            $y = (int)($coverage['yellow_cards'] ?? 0);
            $r = (int)($coverage['red_cards'] ?? 0);
            return 'Cobertura parcial por domínio (participação: ' . $p . '/' . $tm
                . ', amarelos: ' . $y . '/' . $tm
                . ', expulsões: ' . $r . '/' . $tm
                . '); dados indisponíveis exibem —.';
        }
        return 'Cobertura parcial: totais abrangem apenas períodos documentados; dados indisponíveis exibem —.';
    }

    public static function render(array $g): void {
        $data = self::collect($g);
        $cov = $data['coverage'] ?? ['total_seasons' => 0, 'detailed_seasons' => 0, 'complete' => false];
        $fmt = static fn($v, string $suffix = ''): string => ($v === null ? '—' : ((string)$v . $suffix));

        echo '<section class="profile-performance career-statistics"><div class="profile-section-heading"><h2>Carreira inteira</h2><span>TODOS OS CLUBES</span></div><div class="profile-stat-grid">';
        foreach (['games' => 'Jogos', 'goals' => 'Gols', 'assists' => 'Assistências'] as $key => $label) {
            echo '<div><strong data-career-stat="' . e($key) . '">' . e($data['totals'][$key]) . '</strong><span>' . e($label) . '</span></div>';
        }
        echo '<div><strong data-career-stat="minutes">' . e($data['totals']['minutes']) . '′</strong><span>Minutos</span></div>';
        echo '<div><strong data-career-stat="starts">' . e($fmt($data['totals']['starts'])) . '</strong><span>Titular</span></div>';
        echo '<div><strong data-career-stat="sub_in">' . e($fmt($data['totals']['sub_in'])) . '</strong><span>Do banco</span></div>';
        echo '<div><strong data-career-stat="unused_bench">' . e($fmt($data['totals']['unused_bench'])) . '</strong><span>Banco s/ entrar</span></div>';
        echo '<div><strong data-career-stat="yellow_cards">' . e($fmt($data['totals']['yellow_cards'])) . '</strong><span>Amarelos</span></div>';
        echo '<div><strong data-career-stat="red_cards">' . e($fmt($data['totals']['red_cards'])) . '</strong><span>Expulsões</span></div>';
        echo '<div><strong>' . count($data['clubs']) . '</strong><span>Clubes</span></div></div>';
        echo '<details class="profile-career-history"><summary>Por clube e temporada</summary>';
        if (!$data['clubs']) {
            echo '<p>Seu histórico começa com o primeiro clube.</p>';
        } else {
            echo '<div class="table-responsive"><table class="table"><thead><tr>'
                . '<th>Clube</th>'
                . '<th><abbr title="Jogos em campo">J</abbr></th>'
                . '<th><abbr title="Jogos como titular">Tit</abbr></th>'
                . '<th><abbr title="Entradas do banco">Res</abbr></th>'
                . '<th><abbr title="Minutos jogados">Min</abbr></th>'
                . '<th><abbr title="Gols">G</abbr></th>'
                . '<th><abbr title="Assistências">A</abbr></th>'
                . '<th><abbr title="Cartões amarelos">CA</abbr></th>'
                . '<th><abbr title="Expulsões">CV</abbr></th>'
                . '</tr></thead><tbody>';
            foreach ($data['clubs'] as $row) {
                echo '<tr><td>';
                ClubBadge::render($row['club']);
                echo ' ' . e(ClubBadge::name($row['club'])) . '</td>';
                echo '<td>' . e($row['games']) . '</td>';
                echo '<td>' . e($fmt($row['starts'])) . '</td>';
                echo '<td>' . e($fmt($row['sub_in'])) . '</td>';
                echo '<td>' . e($row['minutes']) . '′</td>';
                echo '<td>' . e($row['goals']) . '</td>';
                echo '<td>' . e($row['assists']) . '</td>';
                echo '<td>' . e($fmt($row['yellow_cards'])) . '</td>';
                echo '<td>' . e($fmt($row['red_cards'])) . '</td></tr>';
            }
            echo '</tbody></table></div><ol class="profile-season-list">';
            foreach (array_reverse($data['seasons']) as $row) {
                $detailParts = [($row['minutes'] ?? 0) . '′'];
                if ($row['starts'] !== null) {
                    $detailParts[] = $row['starts'] . ' tit';
                }
                if ($row['sub_in'] !== null) {
                    $detailParts[] = $row['sub_in'] . ' res';
                }
                if ($row['yellow_cards'] !== null || $row['red_cards'] !== null) {
                    $detailParts[] = 'CA ' . $fmt($row['yellow_cards']) . ' · CV ' . $fmt($row['red_cards']);
                }
                if (empty($row['coverage']['complete'])) {
                    $detailParts[] = 'cobertura parcial';
                }
                echo '<li><b>Temporada ' . e($row['season']) . ' · ' . e(ClubBadge::name($row['club'])) . '</b>'
                    . ($row['current'] ? ' <small>em andamento</small>' : '')
                    . '<span>' . e($row['games'] ?? 0) . ' jogos · ' . e($row['goals'] ?? 0) . ' gols · ' . e($row['assists'] ?? 0) . ' assistências · ' . e(implode(' · ', $detailParts)) . '</span></li>';
            }
            echo '</ol>';
            if (($cov['total_seasons'] ?? 0) > 0 && empty($cov['complete'])) {
                echo '<p class="profile-footnote">Cobertura parcial: indicadores completos de participação e disciplina disponíveis em '
                    . e($cov['detailed_seasons'] ?? 0) . ' de ' . e($cov['total_seasons'] ?? 0) . ' temporada(s); dados indisponíveis exibem —.</p>';
            }
            echo '<p class="profile-footnote">Totais das temporadas salvas e da temporada atual. Carreiras arquivadas são personagens separados.</p>';
        }
        echo '</details></section>';
    }
}
