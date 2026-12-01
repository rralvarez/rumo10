<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

$passCount = 0;
$failCount = 0;

function paisCheck(bool $cond, string $label): void {
    global $passCount, $failCount;
    if ($cond) {
        $passCount++;
    } else {
        $failCount++;
        fwrite(STDERR, "  [FAIL] {$label}\n");
    }
}

echo "=== R10-UI-PAIS-001-R1: SUÍTE DE PADRONIZAÇÃO DE SIGLAS NACIONAIS (FIFA 3 LETRAS) ===\n\n";

// 1. Exemplos obrigatórios
echo "1. Validando exemplos obrigatórios...\n";
$mandatory = [
    'BR' => 'BRA', 'ES' => 'ESP', 'PT' => 'POR', 'AR' => 'ARG',
    'FR' => 'FRA', 'EN' => 'ENG', 'DE' => 'GER', 'IT' => 'ITA',
    'SC' => 'SCO', 'NL' => 'NED', 'CH' => 'SUI', 'HR' => 'CRO',
    'SA' => 'KSA', 'ZA' => 'RSA', 'UY' => 'URU', 'PY' => 'PAR',
    'CL' => 'CHI', 'US' => 'USA', 'JP' => 'JPN', 'KR' => 'KOR',
    'NI' => 'NCA',
];
foreach ($mandatory as $in => $exp) {
    paisCheck(ClubBadge::countryCode($in) === $exp, "countryCode({$in}) === {$exp}");
}

// 2. Cobertura integral do catálogo ativo (RumoHub + fallback local)
echo "2. Validando cobertura integral do catálogo ativo...\n";
$clubs = Competition::clubs();
$catalogCodes = array_unique(array_merge(
    array_keys(TransferMarket::COUNTRIES),
    array_keys(TransferMarket::EXTRA_COUNTRIES),
    array_values(array_filter(array_map(static fn($c) => (string)($c['country'] ?? ''), $clubs)))
));
sort($catalogCodes);
$unmapped = [];
foreach ($catalogCodes as $code) {
    $mapped = ClubBadge::countryCode($code);
    if (!preg_match('/^[A-Z]{3}$/', $mapped)) {
        $unmapped[] = $code;
    }
}
paisCheck(count($catalogCodes) >= 84, 'Catálogo ativo contempla >= 84 países/associações (' . count($catalogCodes) . ')');
paisCheck($unmapped === [], 'Zero códigos sem correspondência FIFA no catálogo ativo');

// 3. Todos os clubes internacionais do catálogo convertem -XX para -XXX sem duplicação e de forma idempotente
echo "3. Validando clubes internacionais, hífens internos e idempotência...\n";
$intlChecked = 0;
$intlBad = 0;
$idempBad = 0;
foreach ($clubs as $key => $meta) {
    $co = (string)($meta['country'] ?? 'BR');
    $formatted = ClubBadge::name($key);
    if ($co !== 'BR') {
        $intlChecked++;
        $fifa = ClubBadge::countryCode($co);
        if (!str_ends_with($formatted, '-' . $fifa) || str_ends_with($formatted, '-' . $fifa . '-' . $fifa)) {
            $intlBad++;
        }
    }
    if (ClubBadge::name($formatted, $co) !== $formatted) {
        $idempBad++;
    }
}
paisCheck($intlChecked > 0 && $intlBad === 0, "Todos os {$intlChecked} clubes internacionais recebem sufixo FIFA 3 letras sem duplicidade");
paisCheck($idempBad === 0, 'Formatação é estritamente idempotente para todos os clubes do catálogo');

// Hífens internos preservados
paisCheck(ClubBadge::name('Paris Saint-Germain-FR', 'FR') === 'Paris Saint-Germain-FRA', 'Clube com hífen interno: Paris Saint-Germain-FR -> Paris Saint-Germain-FRA');
paisCheck(ClubBadge::name('Al-Hilal-SA', 'SA') === 'Al-Hilal-KSA', 'Clube com hífen interno: Al-Hilal-SA -> Al-Hilal-KSA');
paisCheck(ClubBadge::name('1. FC Union Berlin-DE', 'DE') === '1. FC Union Berlin-GER', 'Clube com ponto/espaço: 1. FC Union Berlin-DE -> 1. FC Union Berlin-GER');

// 4. Separação estrita entre UFs brasileiras e associações internacionais colidentes (SC, ES, PE, PA, MA, RO, RS, SE)
echo "4. Validando ausência de colisão com UFs brasileiras...\n";
$brUfSamples = ['Flamengo-RJ', 'São Paulo-SP', 'Avaí-SC', 'Grêmio-RS', 'Sport-PE', 'Paysandu-PA', 'Sampaio Corrêa-MA', 'Confiança-SE', 'Rio Branco-ES'];
foreach ($brUfSamples as $brClub) {
    paisCheck(ClubBadge::name($brClub) === $brClub, "UF brasileira preservada: {$brClub}");
}
paisCheck(ClubBadge::name('Aberdeen-SC') === 'Aberdeen-SCO', 'Escócia diferenciada de Santa Catarina: Aberdeen-SC -> Aberdeen-SCO');
paisCheck(ClubBadge::name('Alavés-ES') === 'Alavés-ESP', 'Espanha diferenciada de Espírito Santo: Alavés-ES -> Alavés-ESP');
paisCheck(ClubBadge::name('Clube Exemplo-BR', 'BR') === 'Clube Exemplo-BRA', 'Sufixo explícito -BR converte para -BRA');

// 5. Códigos desconhecidos, siglas já formatadas e nomes sem sufixo
echo "5. Validando fallback conservador e preservação de nomes sem sufixo...\n";
paisCheck(ClubBadge::countryCode('ZZ') === 'ZZ', 'Código desconhecido ZZ preservado conservadoramente');
paisCheck(ClubBadge::countryCode('BRA') === 'BRA', 'Sigla já formatada BRA permanece idempotente');
paisCheck(ClubBadge::name('Unknown FC-ZZ') === 'Unknown FC-ZZ', 'Clube com código desconhecido -ZZ preservado');
paisCheck(ClubBadge::name('Real Madrid-ESP', 'ES') === 'Real Madrid-ESP', 'Clube já formatado -ESP não duplica sufixo');
paisCheck(ClubBadge::name('Sem clube') === 'Sem clube', 'Nome sem sufixo preservado');

// 6. Preservação de chaves originais, URLs de escudo, roleta e persistência após recarga
echo "6. Validando chaves originais, escudos, roleta e superfícies visuais...\n";
ob_start();
ClubBadge::render('Boca Juniors-AR');
$badgeHtml = ob_get_clean();
paisCheck(
    str_contains($badgeHtml, 'Boca Juniors-ARG') && !str_contains($badgeHtml, 'club=Boca%20Juniors-ARG'),
    'ClubBadge::render preserva chave original na URL de escudo e usa sigla FIFA no alt'
);

$wheelItems = [
    ['club' => 'Boca Juniors-AR', 'peso' => 50, 'tier' => 2],
    ['club' => 'Alavés-ES', 'peso' => 50, 'tier' => 2],
];
$segs = Wheel::segments($wheelItems, 'Boca Juniors-AR');
paisCheck($segs[0]['name'] === 'Boca Juniors-AR' && $segs[0]['label'] === 'Boca Juniors-ARG' && $segs[0]['selected'] === true, 'Wheel preserva chave interna name para seleção e formata label para exibição');
ob_start();
Wheel::render($wheelItems, 'Boca Juniors-AR', 'test-wheel');
$wheelHtml = ob_get_clean();
paisCheck(str_contains($wheelHtml, 'Boca Juniors-ARG') && str_contains($wheelHtml, 'Alavés-ESP'), 'Wheel::render exibe siglas FIFA na roleta e na legenda');

// Carreira existente, histórico, aposentadoria e recarga JSON
$g = Game::legacyCreate('Teste Pais', 'Rio de Janeiro', 'RJ', 'meia');
$g['club'] = 'Boca Juniors-AR';
$g['history'] = [['season' => 1, 'club' => 'Alavés-ES', 'games' => 20, 'goals' => 5, 'assists' => 3, 'minutes' => 1600, 'average' => 7.2]];
$g['matches'][0]['home'] = 'Boca Juniors-AR';
$g['matches'][0]['away'] = 'Aberdeen-SC';
$g['matches'][0]['status'] = 'finalizada';
$g['matches'][0]['hg'] = 2;
$g['matches'][0]['ag'] = 1;
$reloaded = json_decode((string)json_encode($g), true);
paisCheck($reloaded['club'] === 'Boca Juniors-AR' && $reloaded['history'][0]['club'] === 'Alavés-ES', 'Persistência/recarga preserva integralmente as chaves internas originais');

ob_start();
CareerStats::render($reloaded);
$careerHtml = ob_get_clean();
paisCheck(str_contains($careerHtml, 'Boca Juniors-ARG') && str_contains($careerHtml, 'Alavés-ESP'), 'CareerStats::render exibe siglas FIFA para clube atual e histórico');

$gRet = $reloaded;
$gRet['stage'] = 'aposentado';
$retData = RetiredCareer::build($gRet);
ob_start();
RetiredCareer::render($retData);
$retHtml = ob_get_clean();
paisCheck(str_contains($retHtml, 'Boca Juniors-ARG'), 'RetiredCareer::render exibe sigla FIFA na carreira aposentada');

// Modos Normal, Rápido e Expresso preservam chaves internas e formatam apresentação
$gRap = Game::legacyCreate('Teste Pais Rap', 'Rio de Janeiro', 'RJ', 'meia');
$gRap['play_mode'] = 'rapido';
$gRap['stage'] = 'treino';
$gRap = PlayMode::simulate($gRap, 'equilibrio');
$gRap['pace_report']['matches'][0]['home'] = 'Boca Juniors-AR';
$gRap['pace_report']['matches'][0]['away'] = 'Aberdeen-SC';
ob_start();
PlayMode::report($gRap);
$pmHtml = ob_get_clean();
paisCheck(str_contains($pmHtml, 'Boca Juniors-ARG') && str_contains($pmHtml, 'Aberdeen-SCO'), 'PlayMode::report exibe siglas FIFA sem alterar chaves internas');

echo "\n=======================================================\n";
echo "RESULTADO R10-UI-PAIS-001-R1: {$passCount} PASS | {$failCount} FAIL\n";
echo "=======================================================\n";

exit($failCount > 0 ? 1 : 0);
