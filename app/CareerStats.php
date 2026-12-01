<?php
declare(strict_types=1);

final class CareerStats {
    public const BASE_KEYS = ['games' => 0, 'goals' => 0, 'assists' => 0, 'minutes' => 0];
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
     * Chave estável para deduplicação de partidas em consolidações de competição, temporada e carreira.
     */
    public static function matchIdentityKey(array $m, string $fallbackComp = ''): string {
        $comp = (string)($m['competition'] ?? $m['competition_id'] ?? $fallbackComp);
        $phase = (string)($m['phase'] ?? '');
        $turn = isset($m['am_turn']) ? (string)$m['am_turn'] : '';
        $round = isset($m['round']) ? (string)$m['round'] : '';
        $tie = isset($m['tie']) ? (string)$m['tie'] : '';
        $leg = isset($m['leg']) ? (string)$m['leg'] : '';
        $home = (string)($m['home'] ?? '');
        $away = (string)($m['away'] ?? '');
        return "{$comp}|{$phase}|{$turn}|{$round}|{$tie}|{$leg}|{$home}|{$away}";
    }

    /**
     * Extrai estatísticas individuais canônicas do protagonista em uma única partida finalizada,
     * utilizando exclusivamente evidências de MatchParticipation e MatchDiscipline.
     */
    public static function matchSummary(array $m): array {
        $st = is_array($m['stats'] ?? null) ? $m['stats'] : [];
        $hasParticipationMeta = array_key_exists('participation_state', $m)
            || array_key_exists('lineup', $m)
            || array_key_exists('entry', $m)
            || array_key_exists('exit', $m);

        $minutes = $hasParticipationMeta
            ? MatchParticipation::playedMinutes($m)
            : max(0, (int)($st['minutes'] ?? 0));
        $played = ($minutes > 0);

        $state = (string)($m['participation_state'] ?? '');
        $lineup = (string)($m['lineup'] ?? '');
        $role = null;
        if ($state === MatchParticipation::STATE_SUSPENDED || $lineup === 'suspenso') {
            $role = 'suspended';
        } elseif ($state === MatchParticipation::STATE_NOT_SELECTED || in_array($lineup, ['não relacionado', 'nao_relacionado'], true)) {
            $role = 'not_selected';
        } elseif ($lineup === 'titular') {
            $role = $played ? 'starter' : null;
        } elseif (in_array($lineup, ['reserva', 'banco'], true)) {
            $role = $played ? 'sub_in' : 'unused_bench';
        } elseif ($state === MatchParticipation::STATE_ON_BENCH) {
            $role = $played ? 'sub_in' : 'unused_bench';
        }
        $hasParticipationDetail = ($role !== null);

        $entry = null;
        $exit = null;
        if ($played && isset($m['entry'], $m['exit']) && is_numeric($m['entry']) && is_numeric($m['exit'])) {
            $eVal = (int)$m['entry'];
            $xVal = (int)$m['exit'];
            if ($eVal >= 0 && $eVal < 90 && $xVal >= $eVal && $xVal <= MatchParticipation::MAX_VALID_MINUTE) {
                $entry = $eVal;
                $exit = $xVal;
            }
        }

        $exitInfo = MatchParticipation::resolveExit($m);
        $exitReason = null;
        if (!$exitInfo['cause_conflict']) {
            if ($exitInfo['status'] !== 'none' && in_array($exitInfo['kind'], ['tactical', 'fatigue', 'injury', 'sent_off'], true)) {
                $exitReason = $exitInfo['kind'];
            } elseif ($played && $state === MatchParticipation::STATE_FULL_TIME) {
                $exitReason = 'full_time';
            }
        }

        // Disciplina canônica sem dupla contagem de expulsão
        $exp = MatchDiscipline::classifyExpulsion($m);
        $yellowCards = null;
        $redCards = null;
        $secondYellow = null;
        $directRed = null;
        $hasDisciplineDetail = false;

        if ($exp['outcome'] !== 'conflict') {
            if ($exp['outcome'] === 'second_yellow') {
                $secondYellow = 1;
                $directRed = 0;
                $redCards = 1;
                $yellowCards = max(2, (int)($st['yellow_cards'] ?? 2));
                $hasDisciplineDetail = true;
            } elseif ($exp['outcome'] === 'direct_red') {
                $secondYellow = 0;
                $directRed = 1;
                $redCards = 1;
                $yellowCards = (int)($st['yellow_cards'] ?? 0);
                $hasDisciplineDetail = true;
            } elseif ($exp['outcome'] === 'sent_off_unspecified') {
                $secondYellow = 0;
                $directRed = 0;
                $redCards = 1;
                $yellowCards = array_key_exists('yellow_cards', $st) ? (int)$st['yellow_cards'] : 0;
                $hasDisciplineDetail = true;
            } elseif (array_key_exists('yellow_cards', $st) || array_key_exists('red_cards', $st) || array_key_exists('cards', $st)) {
                $secondYellow = 0;
                $directRed = 0;
                $redCards = 0;
                $yellowCards = array_key_exists('yellow_cards', $st)
                    ? (int)$st['yellow_cards']
                    : (int)($st['cards'] ?? 0);
                $hasDisciplineDetail = true;
            }
        }

        return [
            'match_key' => self::matchIdentityKey($m),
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
            'has_participation_detail' => $hasParticipationDetail,
            'has_discipline_detail' => $hasDisciplineDetail,
        ];
    }

    /**
     * Agrega estatísticas individuais canônicas a partir de uma lista de partidas (deduplicadas).
     */
    public static function aggregateMatches(array $matches, string $club): array {
        $out = [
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
            'detail_matches' => 0,
            'discipline_matches' => 0,
            'by_competition' => [],
            'stats_schema' => 2,
        ];
        $ratingSum = 0.0;
        $ratingCount = 0;
        $seen = [];

        foreach ($matches as $m) {
            if (($m['status'] ?? '') !== 'finalizada') {
                continue;
            }
            if ($club !== '' && !in_array($club, [(string)($m['home'] ?? ''), (string)($m['away'] ?? '')], true)) {
                continue;
            }
            $key = self::matchIdentityKey($m);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $ms = self::matchSummary($m);
            $compId = (string)($m['competition'] ?? $m['competition_id'] ?? 'legacy');
            if (!isset($out['by_competition'][$compId])) {
                $out['by_competition'][$compId] = [
                    'competition' => $compId,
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
                    '_rating_count' => 0,
                ];
            }
            $c = &$out['by_competition'][$compId];

            $out['team_matches']++;
            $c['team_matches']++;
            $out['goals'] += $ms['goals'];
            $c['goals'] += $ms['goals'];
            $out['assists'] += $ms['assists'];
            $c['assists'] += $ms['assists'];
            $out['minutes'] += $ms['minutes'];
            $c['minutes'] += $ms['minutes'];

            if ($ms['played']) {
                $out['games']++;
                $c['games']++;
                if ($ms['rating'] > 0) {
                    $ratingSum += $ms['rating'];
                    $ratingCount++;
                    $c['_rating_sum'] += $ms['rating'];
                    $c['_rating_count']++;
                }
            }

            if ($ms['has_participation_detail']) {
                $out['detail_matches']++;
                match ($ms['role']) {
                    'starter' => ($out['starts']++ | $c['starts']++),
                    'sub_in' => ($out['sub_in']++ | $c['sub_in']++),
                    'unused_bench' => ($out['unused_bench']++ | $c['unused_bench']++),
                    'not_selected' => ($out['not_selected']++ | $c['not_selected']++),
                    'suspended' => ($out['suspended']++ | $c['suspended']++),
                    default => null,
                };
            }

            if ($ms['has_discipline_detail']) {
                $out['discipline_matches']++;
                $out['yellow_cards'] += (int)$ms['yellow_cards'];
                $c['yellow_cards'] += (int)$ms['yellow_cards'];
                $out['red_cards'] += (int)$ms['red_cards'];
                $c['red_cards'] += (int)$ms['red_cards'];
                $out['second_yellow'] += (int)$ms['second_yellow'];
                $c['second_yellow'] += (int)$ms['second_yellow'];
                $out['direct_red'] += (int)$ms['direct_red'];
                $c['direct_red'] += (int)$ms['direct_red'];
            }

            if ($ms['exit_reason'] !== null && isset($out['exits'][$ms['exit_reason']])) {
                $out['exits'][$ms['exit_reason']]++;
                $c['exits'][$ms['exit_reason']]++;
            }
            unset($c);
        }

        $out['average'] = $ratingCount > 0 ? round($ratingSum / $ratingCount, 2) : 0.0;
        foreach ($out['by_competition'] as &$compRow) {
            $compRow['average'] = $compRow['_rating_count'] > 0
                ? round($compRow['_rating_sum'] / $compRow['_rating_count'], 2)
                : 0.0;
            unset($compRow['_rating_sum'], $compRow['_rating_count']);
        }
        unset($compRow);

        return $out;
    }

    /**
     * Verifica se uma linha de histórico de temporada possui indicadores detalhados U3 comprovados.
     */
    private static function rowHasDetail(array $row): bool {
        return array_key_exists('starts', $row) && $row['starts'] !== null
            && array_key_exists('yellow_cards', $row) && $row['yellow_cards'] !== null;
    }

    /** Históricos concluídos + temporada atual exatamente uma vez, preservando cobertura parcial legada. */
    public static function collect(array $g): array {
        if (isset($g['retired_summary'])) {
            $data = $g['retired_summary']['statistics'];
            $totals = array_replace(self::BASE_KEYS, array_intersect_key($data['totals'] ?? [], self::BASE_KEYS));
            $hasRetiredDetail = self::rowHasDetail($data['totals'] ?? []);
            foreach (self::DETAIL_KEYS as $k => $_) {
                $totals[$k] = ($hasRetiredDetail && array_key_exists($k, $data['totals']))
                    ? (int)$data['totals'][$k]
                    : null;
            }
            $clubs = array_map(static function (array $r) use ($hasRetiredDetail): array {
                $row = ['club' => $r['club']] + array_replace(self::BASE_KEYS, array_intersect_key($r, self::BASE_KEYS));
                $rowDetail = self::rowHasDetail($r);
                foreach (self::DETAIL_KEYS as $k => $_) {
                    $row[$k] = ($rowDetail && array_key_exists($k, $r)) ? (int)$r[$k] : null;
                }
                $row['has_detail'] = $rowDetail;
                return $row;
            }, $data['clubs'] ?? []);
            $seasons = array_map(static function (array $r): array {
                $row = ['club' => $r['club'], 'season' => $r['season'], 'current' => false]
                    + array_replace(self::BASE_KEYS, array_intersect_key($r, self::BASE_KEYS));
                $rowDetail = self::rowHasDetail($r);
                foreach (self::DETAIL_KEYS as $k => $_) {
                    $row[$k] = ($rowDetail && array_key_exists($k, $r)) ? (int)$r[$k] : null;
                }
                $row['has_detail'] = $rowDetail;
                return $row;
            }, $data['seasons'] ?? []);
            $detailedCount = count(array_filter($seasons, static fn($s) => !empty($s['has_detail'])));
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
        $total = self::BASE_KEYS;
        $detailSums = self::DETAIL_KEYS;
        $detailedSeasons = 0;

        $extractRow = static function (array $src, string $club, int $season, bool $current): array {
            $hasDetail = self::rowHasDetail($src);
            $row = ['club' => $club, 'season' => $season, 'current' => $current, 'has_detail' => $hasDetail]
                + array_replace(self::BASE_KEYS, array_intersect_key($src, self::BASE_KEYS));
            foreach (self::DETAIL_KEYS as $k => $_) {
                $row[$k] = ($hasDetail && array_key_exists($k, $src)) ? (int)$src[$k] : null;
            }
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

        foreach ($rows as $row) {
            $club = $row['club'];
            if (!isset($clubs[$club])) {
                $clubs[$club] = ['club' => $club, 'has_detail' => false, '_detailed_seasons' => 0, '_total_seasons' => 0]
                    + self::BASE_KEYS + array_fill_keys(array_keys(self::DETAIL_KEYS), 0);
            }
            $clubs[$club]['_total_seasons']++;
            foreach (self::BASE_KEYS as $key => $_) {
                $val = (int)($row[$key] ?? 0);
                $total[$key] += $val;
                $clubs[$club][$key] += $val;
            }
            if (!empty($row['has_detail'])) {
                $detailedSeasons++;
                $clubs[$club]['_detailed_seasons']++;
                foreach (self::DETAIL_KEYS as $dk => $_) {
                    $dVal = (int)($row[$dk] ?? 0);
                    $detailSums[$dk] += $dVal;
                    $clubs[$club][$dk] += $dVal;
                }
            }
            if (!empty($row['by_competition']) && is_array($row['by_competition'])) {
                foreach ($row['by_competition'] as $compId => $cData) {
                    if (!isset($competitions[$compId])) {
                        $competitions[$compId] = ['competition' => $compId] + self::BASE_KEYS + self::DETAIL_KEYS;
                    }
                    foreach (self::BASE_KEYS as $bk => $_) {
                        $competitions[$compId][$bk] += (int)($cData[$bk] ?? 0);
                    }
                    foreach (self::DETAIL_KEYS as $dk => $_) {
                        $competitions[$compId][$dk] += (int)($cData[$dk] ?? 0);
                    }
                }
            }
        }

        foreach (self::DETAIL_KEYS as $dk => $_) {
            $total[$dk] = ($detailedSeasons > 0) ? $detailSums[$dk] : null;
        }
        foreach ($clubs as &$clubRow) {
            $hasClubDetail = ($clubRow['_detailed_seasons'] > 0);
            $clubRow['has_detail'] = $hasClubDetail;
            $clubRow['partial_detail'] = ($hasClubDetail && $clubRow['_detailed_seasons'] < $clubRow['_total_seasons']);
            if (!$hasClubDetail) {
                foreach (self::DETAIL_KEYS as $dk => $_) {
                    $clubRow[$dk] = null;
                }
            }
            unset($clubRow['_detailed_seasons'], $clubRow['_total_seasons']);
        }
        unset($clubRow);

        $totalSeasons = count($rows);
        return [
            'totals' => $total,
            'clubs' => array_values($clubs),
            'seasons' => $rows,
            'competitions' => array_values($competitions),
            'coverage' => [
                'total_seasons' => $totalSeasons,
                'detailed_seasons' => $detailedSeasons,
                'complete' => ($totalSeasons > 0 && $detailedSeasons === $totalSeasons),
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
                echo '<td>' . e($row['minutes']) . '′</td>';
                echo '<td>' . e($row['goals']) . '</td>';
                echo '<td>' . e($row['assists']) . '</td>';
                echo '<td>' . e($fmt($row['yellow_cards'])) . '</td>';
                echo '<td>' . e($fmt($row['red_cards'])) . '</td></tr>';
            }
            echo '</tbody></table></div><ol class="profile-season-list">';
            foreach (array_reverse($data['seasons']) as $row) {
                $detailStr = !empty($row['has_detail'])
                    ? (' · ' . ($row['starts'] ?? 0) . ' tit · ' . ($row['minutes'] ?? 0) . '′ · CA ' . ($row['yellow_cards'] ?? 0) . ' · CV ' . ($row['red_cards'] ?? 0))
                    : (' · ' . ($row['minutes'] ?? 0) . '′');
                echo '<li><b>Temporada ' . e($row['season']) . ' · ' . e(ClubBadge::name($row['club'])) . '</b>'
                    . ($row['current'] ? ' <small>em andamento</small>' : '')
                    . '<span>' . e($row['games'] ?? 0) . ' jogos · ' . e($row['goals'] ?? 0) . ' gols · ' . e($row['assists'] ?? 0) . ' assistências' . e($detailStr) . '</span></li>';
            }
            echo '</ol>';
            if ($cov['total_seasons'] > 0 && !$cov['complete']) {
                echo '<p class="profile-footnote">Cobertura parcial: indicadores detalhados de titularidade e disciplina disponíveis em '
                    . e($cov['detailed_seasons']) . ' de ' . e($cov['total_seasons']) . ' temporada(s); temporadas legadas anteriores exibem —.</p>';
            }
            echo '<p class="profile-footnote">Totais das temporadas salvas e da temporada atual. Carreiras arquivadas são personagens separados.</p>';
        }
        echo '</details></section>';
    }
}
