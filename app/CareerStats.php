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
     * Chave estável para identificação de partidas com contexto de temporada e competição.
     */
    public static function matchIdentityKey(array $m, string $fallbackComp = '', ?int $season = null): string {
        $sVal = $season ?? (isset($m['season']) && is_numeric($m['season']) ? (int)$m['season'] : null);
        $sStr = $sVal !== null ? (string)$sVal : '';
        $comp = (string)($m['competition'] ?? $m['competition_id'] ?? $fallbackComp);
        $phase = (string)($m['phase'] ?? '');
        $turn = isset($m['am_turn']) ? (string)$m['am_turn'] : '';
        $round = isset($m['round']) ? (string)$m['round'] : '';
        $tie = isset($m['tie']) ? (string)$m['tie'] : '';
        $leg = isset($m['leg']) ? (string)$m['leg'] : '';
        $home = (string)($m['home'] ?? '');
        $away = (string)($m['away'] ?? '');
        return "{$sStr}|{$comp}|{$phase}|{$turn}|{$round}|{$tie}|{$leg}|{$home}|{$away}";
    }

    /**
     * Assinatura de conteúdo da partida para distinguir duplicatas idênticas de registros divergentes.
     */
    private static function matchPayloadFingerprint(array $m): string {
        $st = is_array($m['stats'] ?? null) ? $m['stats'] : [];
        return json_encode([
            'hg' => $m['hg'] ?? null,
            'ag' => $m['ag'] ?? null,
            'minute' => $m['minute'] ?? null,
            'lineup' => $m['lineup'] ?? null,
            'participation_state' => $m['participation_state'] ?? null,
            'entry' => $m['entry'] ?? null,
            'exit' => $m['exit'] ?? null,
            'exit_reason' => $m['exit_reason'] ?? null,
            'goals' => $st['goals'] ?? null,
            'assists' => $st['assists'] ?? null,
            'minutes' => $st['minutes'] ?? null,
            'yellow_cards' => $st['yellow_cards'] ?? null,
            'red_cards' => $st['red_cards'] ?? null,
        ], JSON_UNESCAPED_UNICODE);
    }

    /**
     * Extrai estatísticas individuais canônicas do protagonista em uma única partida finalizada,
     * reconciliada com MatchParticipation::resolveEntry(), resolveExit(), playedMinutes()
     * e MatchDiscipline::classifyExpulsion().
     */
    public static function matchSummary(array $m, string $fallbackComp = '', ?int $season = null): array {
        $st = is_array($m['stats'] ?? null) ? $m['stats'] : [];
        $hasParticipationMeta = array_key_exists('participation_state', $m)
            || array_key_exists('lineup', $m)
            || array_key_exists('entry', $m)
            || array_key_exists('exit', $m);

        $entryInfo = MatchParticipation::resolveEntry($m);
        if (($m['participation_state'] ?? null) === MatchParticipation::STATE_ON_BENCH) {
            $mProbe = $m;
            unset($mProbe['participation_state']);
            $probeInfo = MatchParticipation::resolveEntry($mProbe);
            if ($probeInfo['status'] === 'conflict' || $probeInfo['pending_future'] > 0) {
                $entryInfo = $probeInfo;
            }
        }
        $exitInfo = MatchParticipation::resolveExit($m);
        $hasParticipationConflict = ($entryInfo['status'] === 'conflict')
            || !empty($exitInfo['cause_conflict'])
            || !empty($exitInfo['time_conflict']);

        if ($hasParticipationConflict) {
            $minutes = 0;
        } elseif ($hasParticipationMeta) {
            $minutes = MatchParticipation::playedMinutes($m);
        } else {
            // Partida legada sem metadados de participação: preserva minutagem histórica consolidada
            $minutes = max(0, (int)($st['minutes'] ?? 0));
        }
        $played = ($minutes > 0);

        $state = (string)($m['participation_state'] ?? '');
        $lineup = (string)($m['lineup'] ?? '');

        // Papel esportivo estrito: conflito ou evidência insuficiente nunca viram 'unused_bench'
        $role = null;
        if (!$hasParticipationConflict) {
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
                    $entryInfo['pending_future'] === 0
                    && empty($m['entered_on_field'])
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
        if ($played && !$hasParticipationConflict) {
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
        if (!$hasParticipationConflict && $played) {
            if ($exitInfo['status'] !== 'none' && in_array($exitInfo['kind'], ['tactical', 'fatigue', 'injury', 'sent_off'], true)) {
                $exitReason = $exitInfo['kind'];
            } elseif ($state === MatchParticipation::STATE_FULL_TIME) {
                $exitReason = 'full_time';
            }
        }
        $hasExitDetail = !$hasParticipationConflict && ($played ? ($exitReason !== null) : $hasParticipationDetail);

        // Disciplina canônica com distinção entre zero comprovado e desconhecido (null)
        $exp = MatchDiscipline::classifyExpulsion($m);
        $yellowCards = null;
        $redCards = null;
        $secondYellow = null;
        $directRed = null;

        if ($exp['outcome'] !== 'conflict') {
            if ($exp['outcome'] === 'second_yellow') {
                $secondYellow = 1;
                $directRed = 0;
                $redCards = 1;
                $yellowCards = max(2, (int)($st['yellow_cards'] ?? 2));
            } elseif ($exp['outcome'] === 'direct_red') {
                $secondYellow = 0;
                $directRed = 1;
                $redCards = 1;
                $yellowCards = array_key_exists('yellow_cards', $st) && $st['yellow_cards'] !== null
                    ? (int)$st['yellow_cards']
                    : 0;
            } elseif ($exp['outcome'] === 'sent_off_unspecified') {
                // Expulsão comprovada, mas subtipo desconhecido: nunca fabrica 0 para 2Y/VD/amarelos
                $redCards = 1;
                $secondYellow = null;
                $directRed = null;
                $yellowCards = array_key_exists('yellow_cards', $st) && $st['yellow_cards'] !== null
                    ? (int)$st['yellow_cards']
                    : null;
            } elseif (
                (array_key_exists('yellow_cards', $st) && $st['yellow_cards'] !== null)
                || (array_key_exists('red_cards', $st) && $st['red_cards'] !== null)
                || (array_key_exists('cards', $st) && $st['cards'] !== null)
            ) {
                $secondYellow = 0;
                $directRed = 0;
                $redCards = 0;
                $yellowCards = (array_key_exists('yellow_cards', $st) && $st['yellow_cards'] !== null)
                    ? (int)$st['yellow_cards']
                    : (int)($st['cards'] ?? 0);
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
     * Inicializa acumulador de competição/temporada preservando cobertura por domínio.
     */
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
        ];
        if ($compId !== null) {
            $b = ['competition' => $compId] + $b;
        }
        return $b;
    }

    /**
     * Finaliza acumulador preservando denominador de nota média da baseline ($games) e nulos quando cobertura = 0.
     */
    private static function finalizeBucket(array $b): array {
        $tm = (int)$b['team_matches'];
        $games = (int)$b['games'];
        $b['average'] = $games > 0 ? round($b['_rating_sum'] / $games, 2) : 0.0;

        $covPart = (int)$b['_cov_part'];
        $covYellow = (int)$b['_cov_yellow'];
        $covRed = (int)$b['_cov_red'];
        $covRedSub = (int)$b['_cov_red_sub'];
        $covExit = (int)$b['_cov_exit'];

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
            'complete' => ($tm === 0) || (
                $covPart === $tm
                && $covYellow === $tm
                && $covRed === $tm
                && $covRedSub === $tm
                && $covExit === $tm
            ),
        ];

        unset($b['_rating_sum'], $b['_cov_part'], $b['_cov_yellow'], $b['_cov_red'], $b['_cov_red_sub'], $b['_cov_exit']);
        return $b;
    }

    /**
     * Agrega estatísticas individuais canônicas a partir de uma lista de partidas.
     * Deduplica duplicatas idênticas sem descartar registros divergentes em conflito de identidade.
     */
    public static function aggregateMatches(array $matches, string $club, ?int $season = null): array {
        $root = self::emptyBucket();
        $byComp = [];
        $seen = [];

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
            if (isset($seen[$key])) {
                if (in_array($fp, $seen[$key], true)) {
                    continue; // Duplicata exata: ignora
                }
                // Registro divergente com mesma chave base: preserva sem descarte arbitrário
                $seen[$key][] = $fp;
            } else {
                $seen[$key] = [$fp];
            }

            $ms = self::matchSummary($m, $compId, $season);
            if (!isset($byComp[$compId])) {
                $byComp[$compId] = self::emptyBucket($compId);
            }

            foreach ([&$root, &$byComp[$compId]] as &$bucket) {
                $bucket['team_matches']++;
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
     * Avalia se uma linha de histórico/resumo possui cobertura completa ou parcial por domínio.
     */
    private static function rowCoverage(array $row): array {
        if (isset($row['coverage']) && is_array($row['coverage']) && array_key_exists('complete', $row['coverage'])) {
            return $row['coverage'];
        }
        $hasPart = array_key_exists('starts', $row) && $row['starts'] !== null;
        $hasYellow = array_key_exists('yellow_cards', $row) && $row['yellow_cards'] !== null;
        $hasRed = array_key_exists('red_cards', $row) && $row['red_cards'] !== null;
        $hasRedSub = array_key_exists('second_yellow', $row) && $row['second_yellow'] !== null
            && array_key_exists('direct_red', $row) && $row['direct_red'] !== null;
        $hasExit = isset($row['exits']) && is_array($row['exits']) && array_filter($row['exits'], static fn($v) => $v !== null) !== [];
        $tm = isset($row['team_matches']) && is_numeric($row['team_matches']) ? (int)$row['team_matches'] : (int)($row['games'] ?? 0);
        return [
            'team_matches' => $tm,
            'participation' => $hasPart ? $tm : 0,
            'yellow_cards' => $hasYellow ? $tm : 0,
            'red_cards' => $hasRed ? $tm : 0,
            'red_subtype' => $hasRedSub ? $tm : 0,
            'exits' => $hasExit ? $tm : 0,
            'complete' => ($hasPart && $hasYellow && $hasRed && $hasRedSub),
        ];
    }

    /**
     * Preserva valor inteiro ou null sem coerção indevida de null para 0.
     */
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

    /** Históricos concluídos + temporada atual exatamente uma vez, preservando nulos e cobertura parcial. */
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
                $row['has_detail'] = ($row['starts'] !== null || $row['yellow_cards'] !== null || $row['red_cards'] !== null);
                $row['partial_detail'] = !empty($r['partial_detail']);
                return $row;
            }, $data['clubs'] ?? []);

            $seasons = array_map(static function (array $r): array {
                $row = ['club' => $r['club'], 'season' => $r['season'], 'current' => false]
                    + array_replace(self::BASE_KEYS, array_intersect_key($r, self::BASE_KEYS));
                foreach (self::DETAIL_KEYS as $k => $_) {
                    $row[$k] = self::nullableInt($r, $k);
                }
                $row['exits'] = self::normalizeExits($r);
                $cov = self::rowCoverage($r);
                $row['coverage'] = $cov;
                $row['has_detail'] = ($row['starts'] !== null || $row['yellow_cards'] !== null || $row['red_cards'] !== null);
                return $row;
            }, $data['seasons'] ?? []);

            $detailedCount = count(array_filter($seasons, static fn($s) => !empty($s['coverage']['complete'])));
            $coverage = $data['coverage'] ?? [
                'total_seasons' => count($seasons),
                'detailed_seasons' => $detailedCount,
                'complete' => count($seasons) > 0 && $detailedCount === count($seasons),
            ];
            return [
                'totals' => $totals,
                'clubs' => $clubs,
                'seasons' => $seasons,
                'competitions' => $data['competitions'] ?? [],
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
        foreach ($g['history'] ?? [] as $h) {
            $sNum = (int)($h['season'] ?? 0);
            $sClub = (string)($h['club'] ?? '');
            $sKey = "{$sNum}|{$sClub}";
            if (isset($seenSeasons[$sKey])) {
                continue;
            }
            $seenSeasons[$sKey] = true;
            $rows[] = $extractRow($h, $sClub, $sNum, false);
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
                    'exits' => self::EXIT_KEYS,
                ] + self::BASE_KEYS + self::DETAIL_KEYS;
            }
            $clubs[$club]['_total_seasons']++;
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
                            '_complete' => true,
                            'exits' => self::EXIT_KEYS,
                        ] + self::BASE_KEYS + self::DETAIL_KEYS;
                    }
                    $cCov = self::rowCoverage($cData);
                    if (empty($cCov['complete'])) {
                        $competitions[$compId]['_complete'] = false;
                    }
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
            $clubRow['partial_detail'] = ($anyKnown && $clubRow['_complete_seasons'] < $clubRow['_total_seasons']);
            unset($clubRow['_known'], $clubRow['_exit_known'], $clubRow['_total_seasons'], $clubRow['_complete_seasons']);
        }
        unset($clubRow);

        foreach ($competitions as &$compRow) {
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
            $compRow['complete'] = $compRow['_complete'];
            unset($compRow['_known'], $compRow['_exit_known'], $compRow['_complete']);
        }
        unset($compRow);

        $totalSeasons = count($rows);
        return [
            'totals' => $total,
            'clubs' => array_values($clubs),
            'seasons' => $rows,
            'competitions' => array_values($competitions),
            'coverage' => [
                'total_seasons' => $totalSeasons,
                'detailed_seasons' => $completeSeasons,
                'complete' => ($totalSeasons > 0 && $completeSeasons === $totalSeasons),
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
            if ($cov['total_seasons'] > 0 && !$cov['complete']) {
                echo '<p class="profile-footnote">Cobertura parcial: indicadores completos de participação e disciplina disponíveis em '
                    . e($cov['detailed_seasons']) . ' de ' . e($cov['total_seasons']) . ' temporada(s); dados indisponíveis exibem —.</p>';
            }
            echo '<p class="profile-footnote">Totais das temporadas salvas e da temporada atual. Carreiras arquivadas são personagens separados.</p>';
        }
        echo '</details></section>';
    }
}
