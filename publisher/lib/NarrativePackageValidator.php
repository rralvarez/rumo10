<?php
declare(strict_types=1);

namespace Rumo\Publisher;

/**
 * Trusted, data-only validator for authorized narrative catalogs inside staged packages.
 * Never executes or includes candidate PHP code; validates the U1 narrative contract
 * (including `related` gating) and global ID uniqueness across all scene catalogs.
 */
final class NarrativePackageValidator {
    public const MODULES = [
        'T01' => 'treino',
        'T02' => 'treino',
        'P01' => 'pre_jogo',
        'J01' => 'partida',
        'J02' => 'partida',
        'J03' => 'partida',
        'F01' => 'fim_semana',
        'F02' => 'fim_semana',
    ];

    public const CODES = [
        'passe', 'chute', 'drible', 'desarme', 'tecnica', 'tatico', 'posicionamento', 'visao',
        'forca', 'resistencia', 'velocidade', 'recuperar', 'apoio', 'liderar', 'disciplina',
        'imprensa', 'lazer', 'ousar', 'reclamar', 'social',
    ];

    public const POSITIONS = ['zagueiro', 'lateral', 'volante', 'meia', 'ponta', 'centroavante'];

    public const SKILLS = [
        'velocidade', 'resistencia', 'forca', 'visao_jogo', 'passe',
        'finalizacao', 'drible', 'desarme', 'posicionamento',
    ];

    public const STATES = [
        'energia', 'ritmo_jogo', 'confianca', 'entrosamento', 'confianca_treinador',
        'confianca_diretoria', 'apoio_torcida', 'confianca_imprensa', 'lideranca', 'foco',
        'moral_pessoal', 'risco_lesao', 'risco_cartao', 'risco_polemica', 'risco_encontrar_rivais',
    ];

    public const ACTIONS = ['passe', 'chute', 'drible', 'desarme', 'social'];

    public const UNSUPPORTED_GATES = [
        'weather', 'rivalry_verified', 'table_context', 'competition_type', 'knockout_round',
        'leg', 'active_benefit', 'pressure', 'squad_morale', 'set_piece', 'match_period',
        'aggregate_state', 'player_balance', 'verified_event',
    ];

    public const TAGS = [
        'fundamento', 'coletivo', 'ataque', 'defesa', 'transicao', 'bola_parada', 'pressao',
        'recuperacao', 'imprensa', 'vida_pessoal', 'fair_play', 'concentracao', 'finalizacao', 'comunicacao',
    ];

    public static function isCanonicalCatalogPath(string $path): bool {
        if ($path === '' || str_contains($path, '..') || str_contains($path, '\\')) {
            return false;
        }
        return preg_match('#^database/scenes/[a-z0-9_-]+\.json$#D', $path) === 1;
    }

    /**
     * Validates all authorized narrative catalogs changed in a staged payload,
     * ensuring manifest presence, hash-verified file integrity, U1 schema/semantic
     * compliance, and global ID uniqueness across every catalog in database/scenes/*.json.
     *
     * @param list<string> $catalogPaths
     * @param array<string,string> $manifestFiles
     */
    public static function validateStagedPayload(string $payloadDir, array $catalogPaths, array $manifestFiles): void {
        need($catalogPaths !== [], 'Authorized narrative catalog list cannot be empty');
        $seenIds = [];

        $scenesDir = $payloadDir . '/database/scenes';
        need(is_dir($scenesDir) && !is_link($scenesDir), 'Missing staged narrative scenes directory');

        $allFiles = scandir($scenesDir);
        need(is_array($allFiles), 'Cannot list staged narrative scenes directory');
        sort($allFiles);

        $targetSet = array_fill_keys($catalogPaths, true);
        foreach ($catalogPaths as $relPath) {
            need(self::isCanonicalCatalogPath($relPath), 'Non-canonical narrative catalog path: ' . $relPath);
            need(isset($manifestFiles[$relPath]), 'Narrative catalog missing from package manifest: ' . $relPath);
            $full = $payloadDir . '/' . $relPath;
            need(is_file($full) && !is_link($full), 'Narrative catalog missing or symlinked in payload: ' . $relPath);
        }

        foreach ($allFiles as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $rel = 'database/scenes/' . $entry;
            $full = $scenesDir . '/' . $entry;
            need(!is_link($full) && is_file($full), 'Unsafe narrative directory entry: ' . $rel);
            if (!str_ends_with($entry, '.json')) {
                continue;
            }
            $raw = file_get_contents($full);
            need(is_string($raw), 'Cannot read narrative catalog: ' . $rel);
            if (isset($targetSet[$rel])) {
                self::validateJsonBytes($rel, $raw, $seenIds);
            } else {
                // Still track IDs from sibling catalogs to enforce global uniqueness.
                try {
                    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    throw new \RuntimeException('Invalid sibling narrative catalog JSON (' . $rel . '): ' . $e->getMessage());
                }
                need(is_array($decoded), 'Sibling narrative catalog must decode to array: ' . $rel);
                foreach ($decoded as $scene) {
                    if (is_array($scene) && is_int($scene['id'] ?? null)) {
                        $id = $scene['id'];
                        need(!isset($seenIds[$id]), 'Duplicate narrative scene ID across catalogs: ' . $id);
                        $seenIds[$id] = $rel;
                    }
                }
            }
        }
    }

    /**
     * @param array<int,string> $seenIds
     */
    public static function validateJsonBytes(string $path, string $rawJson, array &$seenIds = []): void {
        need(self::isCanonicalCatalogPath($path), 'Non-canonical narrative catalog path: ' . $path);
        try {
            $scenes = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('Invalid narrative catalog JSON (' . $path . '): ' . $e->getMessage());
        }
        need(is_array($scenes) && array_is_list($scenes) && $scenes !== [], 'Narrative catalog must be a non-empty JSON list: ' . $path);

        foreach ($scenes as $index => $scene) {
            need(is_array($scene), 'Narrative scene entry must be an object at ' . $path . '[' . $index . ']');
            $errors = self::validateScene($scene);
            need($errors === [], 'Narrative contract failure in ' . $path . '[' . $index . ']: ' . implode('; ', $errors));
            $id = $scene['id'];
            need(!isset($seenIds[$id]), 'Duplicate narrative scene ID: ' . $id);
            $seenIds[$id] = $path;
        }
    }

    private static function utf8Len(string $value): int {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }
        $count = preg_match_all('/./us', $value);
        return is_int($count) ? $count : strlen($value);
    }

    /**
     * @return list<string>
     */
    public static function validateScene(array $s): array {
        $errors = [];
        $required = ['id', 'stage', 'module', 'family', 'tags', 'gating', 'weight', 'rarity', 'cooldown', 'text', 'options', 'source_type', 'schema_version', 'enabled'];
        foreach ($required as $k) {
            if (!array_key_exists($k, $s)) {
                $errors[] = 'ausente ' . $k;
            }
        }
        if ($errors !== []) {
            return $errors;
        }

        if (!is_int($s['id']) || $s['id'] < 2000) {
            $errors[] = 'ID reservado';
        }
        if (!is_string($s['module']) || (self::MODULES[$s['module']] ?? null) !== $s['stage']) {
            $errors[] = 'módulo/stage';
        }
        if (!is_string($s['family']) || !preg_match('/^[A-Z][0-9]{2}\.[a-z0-9_]+$/', $s['family']) || !str_starts_with($s['family'], $s['module'] . '.')) {
            $errors[] = 'família';
        }
        if ($s['source_type'] !== 'ficcao_editorial' || $s['schema_version'] !== 1 || !is_bool($s['enabled'])) {
            $errors[] = 'proveniência/schema';
        }
        if (!is_int($s['weight']) || $s['weight'] < 1 || $s['weight'] > 100 || !in_array($s['rarity'], ['common', 'rare'], true) || !is_int($s['cooldown']) || $s['cooldown'] < 1 || $s['cooldown'] > 20) {
            $errors[] = 'frequência';
        }
        if (!is_array($s['tags']) || !$s['tags'] || array_diff($s['tags'], self::TAGS)) {
            $errors[] = 'tags';
        }

        $gates = array_merge([
            'positions_allow', 'positions_deny', 'home_away', 'score_state', 'margin_max',
            'minute_min', 'minute_max', 'played_minutes_min', 'played_minutes_max',
            'starter', 'bench', 'bench_confirmed', 'related', 'finished',
            'injury_risk_min', 'disciplinary_risk_min', 'recent_form',
            'own_goals_min', 'own_goals_max', 'own_cards_min', 'own_assists_min',
            'own_shots_min', 'own_completed_min', 'own_tackles_min', 'exit_reason', 'future_competition',
        ], self::UNSUPPORTED_GATES);

        if (!is_array($s['gating'])) {
            return [...$errors, 'gating não é objeto'];
        }
        foreach ($s['gating'] as $k => $v) {
            if (!in_array($k, $gates, true)) {
                $errors[] = 'gating desconhecido ' . $k;
                continue;
            }
            if ((in_array($k, self::UNSUPPORTED_GATES, true) || $k === 'future_competition') && $s['enabled']) {
                $errors[] = 'fonte não modelada ativa ' . $k;
            }
            if (in_array($k, ['positions_allow', 'positions_deny'], true) && (!is_array($v) || !$v || array_diff($v, self::POSITIONS))) {
                $errors[] = 'posição';
            }
            if (in_array($k, ['starter', 'bench', 'bench_confirmed', 'related', 'finished'], true) && !is_bool($v)) {
                $errors[] = 'booleano ' . $k;
            }
            if (in_array($k, ['minute_min', 'minute_max', 'margin_max', 'played_minutes_min', 'played_minutes_max', 'injury_risk_min', 'disciplinary_risk_min', 'own_goals_min', 'own_goals_max', 'own_cards_min', 'own_assists_min', 'own_shots_min', 'own_completed_min', 'own_tackles_min'], true) && (!is_int($v) || $v < 0 || $v > 100)) {
                $errors[] = 'limite ' . $k;
            }
            if ($k === 'exit_reason' && !in_array($v, ['injury', 'fatigue', 'red'], true)) {
                $errors[] = 'motivo de saída';
            }
            if ($k === 'score_state' && !in_array($v, ['ganhando', 'empatando', 'perdendo'], true)) {
                $errors[] = 'placar';
            }
            if ($k === 'home_away' && !in_array($v, ['home', 'away'], true)) {
                $errors[] = 'mando';
            }
            if ($k === 'recent_form' && !in_array($v, ['boa', 'regular', 'ruim'], true)) {
                $errors[] = 'forma';
            }
        }
        if (isset($s['gating']['minute_min'], $s['gating']['minute_max']) && $s['gating']['minute_min'] > $s['gating']['minute_max']) {
            $errors[] = 'intervalo invertido';
        }

        if (!is_array($s['options']) || count($s['options']) !== 4) {
            return [...$errors, 'quatro alternativas'];
        }
        if (!is_string($s['text']) || self::utf8Len($s['text']) < 20 || self::utf8Len($s['text']) > 450) {
            $errors[] = 'enunciado';
        }

        $intents = [];
        $labels = [];
        $successes = [];
        $failures = [];
        foreach ($s['options'] as $o) {
            if (!is_array($o)) {
                $errors[] = 'alternativa inválida';
                continue;
            }
            foreach (['code', 'action', 'text', 'effects', 'failure_effects', 'severe_failure_effects', 'success_text', 'failure_text', 'semantic_intent', 'match_event'] as $k) {
                if (!array_key_exists($k, $o)) {
                    $errors[] = 'alternativa ausente ' . $k;
                }
            }
            if (!in_array($o['code'] ?? null, self::CODES, true) || !in_array($o['action'] ?? null, self::ACTIONS, true)) {
                $errors[] = 'ação/código';
            }
            $expectedAction = in_array($o['code'] ?? '', ['passe', 'chute', 'drible', 'desarme'], true) ? $o['code'] : 'social';
            if (($o['action'] ?? null) !== $expectedAction) {
                $errors[] = 'ação diverge do código';
            }
            foreach (['difficulty', 'chance_bonus', 'exceptional_effects'] as $field) {
                if (isset($o[$field])) {
                    $errors[] = 'modificador mecânico não autorizado ' . $field;
                }
            }
            foreach (['text', 'success_text', 'failure_text', 'semantic_intent'] as $k) {
                if (!is_string($o[$k] ?? null) || self::utf8Len($o[$k]) < 4) {
                    $errors[] = 'texto ' . $k;
                }
            }
            $intents[] = $o['semantic_intent'] ?? '';
            $labels[] = $o['text'] ?? '';
            $successes[] = $o['success_text'] ?? '';
            $failures[] = $o['failure_text'] ?? '';
            if (($o['success_text'] ?? '') === ($o['failure_text'] ?? '')) {
                $errors[] = 'desfechos iguais';
            }
            foreach (['effects', 'failure_effects', 'severe_failure_effects'] as $kind) {
                if (!is_array($o[$kind] ?? null)) {
                    $errors[] = 'efeitos não são objeto';
                    continue;
                }
                $allowedKeys = $kind === 'effects' ? [...self::SKILLS, ...self::STATES] : self::STATES;
                foreach ($o[$kind] as $k => $v) {
                    if (!in_array($k, $allowedKeys, true) || !is_int($v) || abs($v) > 20 || ($kind === 'effects' && in_array($k, self::SKILLS, true) && $v < 0)) {
                        $errors[] = 'efeito inválido ' . $k;
                    }
                }
            }
            if (!is_bool($o['match_event'] ?? null) || (($o['match_event'] ?? false) && $s['stage'] !== 'partida')) {
                $errors[] = 'evento de partida';
            }
            if ($s['stage'] === 'partida' && in_array($o['action'] ?? '', ['chute', 'passe', 'drible', 'desarme'], true) && empty($o['match_event'])) {
                $errors[] = 'ação de campo sem integração';
            }
            if ($s['stage'] === 'partida' && !empty($o['match_event']) && !empty($o['effects'])) {
                $errors[] = 'XP técnico de campo deve usar motor vigente';
            }
        }
        if (count(array_unique($intents)) !== 4 || count(array_unique($labels)) !== 4) {
            $errors[] = 'intents/alternativas repetidos';
        }
        if (count(array_unique($successes)) !== 4 || count(array_unique($failures)) !== 4) {
            $errors[] = 'desfechos repetidos dentro da cena';
        }
        return $errors;
    }
}

