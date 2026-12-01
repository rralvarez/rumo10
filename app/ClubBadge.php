<?php
declare(strict_types=1);

final class ClubBadge {
    /**
     * Mapeamento oficial FIFA (3 letras) das 84 associações/países do catálogo ativo
     * (RumoHub + fallback local) e associações britânicas estabelecidas.
     * Uso estritamente visual; nunca altera identificadores internos ou persistidos.
     */
    public const FIFA_COUNTRY_CODES = [
        'AE' => 'UAE',
        'AO' => 'ANG',
        'AR' => 'ARG',
        'AT' => 'AUT',
        'AU' => 'AUS',
        'AZ' => 'AZE',
        'BE' => 'BEL',
        'BG' => 'BUL',
        'BO' => 'BOL',
        'BR' => 'BRA',
        'CA' => 'CAN',
        'CD' => 'COD',
        'CH' => 'SUI',
        'CI' => 'CIV',
        'CL' => 'CHI',
        'CM' => 'CMR',
        'CN' => 'CHN',
        'CO' => 'COL',
        'CR' => 'CRC',
        'CY' => 'CYP',
        'CZ' => 'CZE',
        'DE' => 'GER',
        'DK' => 'DEN',
        'DO' => 'DOM',
        'DZ' => 'ALG',
        'EC' => 'ECU',
        'EG' => 'EGY',
        'EN' => 'ENG',
        'ES' => 'ESP',
        'ET' => 'ETH',
        'FI' => 'FIN',
        'FR' => 'FRA',
        'GH' => 'GHA',
        'GR' => 'GRE',
        'GT' => 'GUA',
        'GY' => 'GUY',
        'HN' => 'HON',
        'HR' => 'CRO',
        'HT' => 'HAI',
        'HU' => 'HUN',
        'IE' => 'IRL',
        'IL' => 'ISR',
        'IN' => 'IND',
        'IT' => 'ITA',
        'JM' => 'JAM',
        'JP' => 'JPN',
        'KE' => 'KEN',
        'KR' => 'KOR',
        'LI' => 'LIE',
        'LY' => 'LBY',
        'MA' => 'MAR',
        'ML' => 'MLI',
        'MX' => 'MEX',
        'NG' => 'NGA',
        'NI' => 'NCA',
        'NL' => 'NED',
        'NO' => 'NOR',
        'NZ' => 'NZL',
        'PA' => 'PAN',
        'PE' => 'PER',
        'PL' => 'POL',
        'PT' => 'POR',
        'PY' => 'PAR',
        'RO' => 'ROU',
        'RS' => 'SRB',
        'RU' => 'RUS',
        'RW' => 'RWA',
        'SA' => 'KSA',
        'SC' => 'SCO',
        'SE' => 'SWE',
        'SN' => 'SEN',
        'SR' => 'SUR',
        'SV' => 'SLV',
        'TH' => 'THA',
        'TN' => 'TUN',
        'TR' => 'TUR',
        'TZ' => 'TAN',
        'UA' => 'UKR',
        'UG' => 'UGA',
        'US' => 'USA',
        'UY' => 'URU',
        'VE' => 'VEN',
        'WA' => 'WAL',
        'ZA' => 'RSA',
        'ZM' => 'ZAM',
    ];

    /** Unidades federativas do Brasil (evita colisão com siglas internacionais como ES, MA, PA, PE, RO, RS, SC, SE). */
    private const BR_UFS = [
        'AC', 'AL', 'AM', 'AP', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MG', 'MS', 'MT',
        'PA', 'PB', 'PE', 'PI', 'PR', 'RJ', 'RN', 'RO', 'RR', 'RS', 'SC', 'SE', 'SP', 'TO',
    ];

    /**
     * Converte sigla interna de país/associação para convenção futebolística de 3 letras (FIFA).
     * Idempotente para siglas já formatadas e conservador para códigos desconhecidos.
     */
    public static function countryCode(string $code): string {
        $upper = strtoupper(trim($code));
        if ($upper === '') {
            return '';
        }
        if (isset(self::FIFA_COUNTRY_CODES[$upper])) {
            return self::FIFA_COUNTRY_CODES[$upper];
        }
        if (in_array($upper, self::FIFA_COUNTRY_CODES, true)) {
            return $upper;
        }
        return $upper;
    }

    /**
     * Formata nome de exibição do clube padronizando exclusivamente o sufixo nacional (FIFA 3 letras)
     * com base nos metadados do catálogo, sem alterar chaves internas nem UFs brasileiras.
     */
    public static function name(string $club, ?string $countryHint = null): string {
        $meta = Competition::clubs()[$club] ?? null;
        $base = (is_array($meta) && !empty($meta['display_name']))
            ? (string)$meta['display_name']
            : $club;

        $country = null;
        if ($countryHint !== null && trim($countryHint) !== '') {
            $country = strtoupper(trim($countryHint));
        } elseif (is_array($meta)) {
            $country = strtoupper((string)($meta['country'] ?? 'BR'));
        }

        if ($country !== null) {
            $fifa = self::countryCode($country);
            if ($fifa === '' || $fifa === $country) {
                return $base;
            }
            if ($country === 'BR') {
                // Clubes brasileiros usam UF (-RJ, -SP, -SC, -RS, -ES, -PE etc.): nunca confundir UF com país
                if (str_ends_with($base, '-BR')) {
                    return substr($base, 0, -3) . '-BRA';
                }
                return $base;
            }
            if (str_ends_with($base, '-' . $fifa)) {
                return $base;
            }
            $suffix = '-' . $country;
            if (str_ends_with($base, $suffix)) {
                return substr($base, 0, -strlen($suffix)) . '-' . $fifa;
            }
            return $base;
        }

        // Fallback conservador para clube sem metadado no catálogo (ex.: histórico/sintético):
        // só converte sufixo -XX quando XX é associação FIFA conhecida e NÃO colide com UF brasileira.
        if (preg_match('/-([A-Z]{2})$/', $base, $m) === 1) {
            $suf = $m[1];
            if (isset(self::FIFA_COUNTRY_CODES[$suf]) && !in_array($suf, self::BR_UFS, true)) {
                return substr($base, 0, -3) . '-' . self::FIFA_COUNTRY_CODES[$suf];
            }
        }

        return $base;
    }

    public static function render(string $club): void {
        $alt = 'Escudo de ' . self::name($club);
        if (RumoHub::enabled() && !empty(RumoHub::catalog()['clubs'][$club]['badge_path'])) {
            echo '<img class="club-badge" src="/escudo?club=' . e(rawurlencode($club)) . '&amp;v=' . e(substr(RumoHub::catalog()['version'], 0, 12)) . '" alt="' . e($alt) . '" width="48" height="48" loading="lazy">';
            return;
        }
        static $logos;
        $logos ??= is_file(dirname(__DIR__) . '/database/club-badges.json')
            ? json_decode((string)file_get_contents(dirname(__DIR__) . '/database/club-badges.json'), true, 512, JSON_THROW_ON_ERROR)
            : [];
        if (isset($logos[$club]) && is_file(dirname(__DIR__) . '/public' . $logos[$club]['path'])) {
            echo '<img class="club-badge" src="' . e($logos[$club]['path']) . '" alt="' . e($alt) . '" width="48" height="48" loading="lazy">';
        } else {
            echo '<span class="club-badge badge-pending" aria-hidden="true">' . e(mb_substr($club, 0, 2)) . '</span>';
        }
    }
}
