<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Impuestos de los pedidos de la tienda (bases con LABTIE, desde la 3.2): qué se cobra según quién
 * compra. Un análisis es un servicio (Ley 37/1992, art. 69 y 70): a una empresa se le factura donde
 * está ella; a un particular, donde está el laboratorio.
 *
 *  - N: con el impuesto del laboratorio (el del cliente de la tienda). Todos los particulares y las
 *    empresas de su mismo territorio.
 *  - I: empresa de otro país de la UE con NIF-IVA válido en VIES: sin IVA (inversión del sujeto
 *    pasivo). Se guarda la comprobación.
 *  - R: empresa de fuera de la UE, de Canarias, Ceuta o Melilla, o de la UE sin acreditar que lo
 *    pide: el laboratorio lo revisa antes de cobrar.
 *
 * El territorio del laboratorio lo da su impuesto (IGIC: Canarias) y el país de su delegación.
 * Requiere 'dynamic' en la BD del laboratorio.
 */
class VeolabTiendaImpuestos
{
    public const NORMAL = 'N';

    public const INTRACOMUNITARIA = 'I';

    public const REVISAR = 'R';

    /** Países de la UE (códigos ISO). Grecia es EL en VIES. Irlanda del Norte solo cuenta para bienes. */
    private const UE = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU',
        'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'];

    /** Código de país de Veolab (ISO de tres letras, GEN_C3toC2) por el de dos. */
    private const PAISES = [
        'AD' => 'AND', 'AE' => 'ARE', 'AF' => 'AFG', 'AG' => 'ATG', 'AI' => 'AIA', 'AL' => 'ALB', 'AM' => 'ARM', 'AO' => 'AGO',
        'AQ' => 'ATA', 'AR' => 'ARG', 'AS' => 'ASM', 'AT' => 'AUT', 'AU' => 'AUS', 'AW' => 'ABW', 'AX' => 'ALA', 'AZ' => 'AZE',
        'BA' => 'BIH', 'BB' => 'BRB', 'BD' => 'BGD', 'BE' => 'BEL', 'BF' => 'BFA', 'BG' => 'BGR', 'BH' => 'BHR', 'BI' => 'BDI',
        'BJ' => 'BEN', 'BL' => 'BLM', 'BM' => 'BMU', 'BN' => 'BRN', 'BO' => 'BOL', 'BQ' => 'BES', 'BR' => 'BRA', 'BS' => 'BHS',
        'BT' => 'BTN', 'BV' => 'BVT', 'BW' => 'BWA', 'BY' => 'BLR', 'BZ' => 'BLZ', 'CA' => 'CAN', 'CC' => 'CCK', 'CD' => 'COD',
        'CF' => 'CAF', 'CG' => 'COG', 'CH' => 'CHE', 'CI' => 'CIV', 'CK' => 'COK', 'CL' => 'CHL', 'CM' => 'CMR', 'CN' => 'CHN',
        'CO' => 'COL', 'CR' => 'CRI', 'CU' => 'CUB', 'CV' => 'CPV', 'CW' => 'CUW', 'CX' => 'CXR', 'CY' => 'CYP', 'CZ' => 'CZE',
        'DE' => 'DEU', 'DJ' => 'DJI', 'DK' => 'DNK', 'DM' => 'DMA', 'DO' => 'DOM', 'DZ' => 'DZA', 'EC' => 'ECU', 'EE' => 'EST',
        'EG' => 'EGY', 'EH' => 'ESH', 'ER' => 'ERI', 'ES' => 'ESP', 'ET' => 'ETH', 'FI' => 'FIN', 'FJ' => 'FJI', 'FK' => 'FLK',
        'FM' => 'FSM', 'FO' => 'FRO', 'FR' => 'FRA', 'GA' => 'GAB', 'GB' => 'GBR', 'GD' => 'GRD', 'GE' => 'GEO', 'GF' => 'GUF',
        'GG' => 'GGY', 'GH' => 'GHA', 'GI' => 'GIB', 'GL' => 'GRL', 'GM' => 'GMB', 'GN' => 'GIN', 'GP' => 'GLP', 'GQ' => 'GNQ',
        'GR' => 'GRC', 'GS' => 'SGS', 'GT' => 'GTM', 'GU' => 'GUM', 'GW' => 'GNB', 'GY' => 'GUY', 'HK' => 'HKG', 'HM' => 'HMD',
        'HN' => 'HND', 'HR' => 'HRV', 'HT' => 'HTI', 'HU' => 'HUN', 'ID' => 'IDN', 'IE' => 'IRL', 'IL' => 'ISR', 'IM' => 'IMN',
        'IN' => 'IND', 'IO' => 'IOT', 'IQ' => 'IRQ', 'IR' => 'IRN', 'IS' => 'ISL', 'IT' => 'ITA', 'JE' => 'JEY', 'JM' => 'JAM',
        'JO' => 'JOR', 'JP' => 'JPN', 'KE' => 'KEN', 'KG' => 'KGZ', 'KH' => 'KHM', 'KI' => 'KIR', 'KM' => 'COM', 'KP' => 'PRK',
        'KR' => 'KOR', 'KW' => 'KWT', 'KY' => 'CYM', 'KZ' => 'KAZ', 'LA' => 'LAO', 'LB' => 'LBN', 'LI' => 'LIE', 'LK' => 'LKA',
        'LR' => 'LBR', 'LS' => 'LSO', 'LT' => 'LTU', 'LU' => 'LUX', 'LV' => 'LVA', 'LY' => 'LBY', 'MA' => 'MAR', 'MC' => 'MCO',
        'MD' => 'MDA', 'ME' => 'MNE', 'MF' => 'MAF', 'MG' => 'MDG', 'MH' => 'MHL', 'MK' => 'MKD', 'ML' => 'MLI', 'MM' => 'MMR',
        'MN' => 'MNG', 'MO' => 'MAC', 'MP' => 'MNP', 'MQ' => 'MTQ', 'MR' => 'MRT', 'MS' => 'MSR', 'MT' => 'MLT', 'MU' => 'MUS',
        'MV' => 'MDV', 'MW' => 'MWI', 'MX' => 'MEX', 'MY' => 'MYS', 'MZ' => 'MOZ', 'NA' => 'NAM', 'NC' => 'NCL', 'NE' => 'NER',
        'NF' => 'NFK', 'NG' => 'NGA', 'NI' => 'NIC', 'NL' => 'NLD', 'NO' => 'NOR', 'NP' => 'NPL', 'NR' => 'NRU', 'NU' => 'NIU',
        'NZ' => 'NZL', 'OM' => 'OMN', 'PA' => 'PAN', 'PE' => 'PER', 'PF' => 'PYF', 'PG' => 'PNG', 'PH' => 'PHL', 'PK' => 'PAK',
        'PL' => 'POL', 'PM' => 'SPM', 'PN' => 'PCN', 'PR' => 'PRI', 'PS' => 'PSE', 'PT' => 'PRT', 'PW' => 'PLW', 'PY' => 'PRY',
        'QA' => 'QAT', 'RE' => 'REU', 'RO' => 'ROU', 'RS' => 'SRB', 'RU' => 'RUS', 'RW' => 'RWA', 'SA' => 'SAU', 'SB' => 'SLB',
        'SC' => 'SYC', 'SD' => 'SDN', 'SE' => 'SWE', 'SG' => 'SGP', 'SI' => 'SVN', 'SJ' => 'SJM', 'SK' => 'SVK', 'SL' => 'SLE',
        'SM' => 'SMR', 'SN' => 'SEN', 'SO' => 'SOM', 'SR' => 'SUR', 'SS' => 'SSD', 'ST' => 'STP', 'SV' => 'SLV', 'SX' => 'SXM',
        'SY' => 'SYR', 'SZ' => 'SWZ', 'TC' => 'TCA', 'TD' => 'TCD', 'TF' => 'ATF', 'TG' => 'TGO', 'TH' => 'THA', 'TJ' => 'TJK',
        'TK' => 'TKL', 'TL' => 'TLS', 'TM' => 'TKM', 'TN' => 'TUN', 'TO' => 'TON', 'TR' => 'TUR', 'TT' => 'TTO', 'TV' => 'TUV',
        'TW' => 'TWN', 'TZ' => 'TZA', 'UA' => 'UKR', 'UG' => 'UGA', 'UM' => 'UMI', 'US' => 'USA', 'UY' => 'URY', 'UZ' => 'UZB',
        'VA' => 'VAT', 'VE' => 'VEN', 'VG' => 'VGB', 'VI' => 'VIR', 'VN' => 'VNM', 'VU' => 'VUT', 'WF' => 'WLF', 'WS' => 'WSM',
        'YE' => 'YEM', 'YT' => 'MYT', 'ZA' => 'ZAF', 'ZM' => 'ZMB', 'ZW' => 'ZWE',
    ];

    /**
     * Impuesto de la tienda: el primero del cliente de la tienda (SINCLI.CLICTI1 y CLICII1, «21%»).
     * Null si la base no tiene LABTIE o el cliente no lo tiene: los precios se enseñan sin impuestos.
     *
     * @return array{nombre: string, porcentaje: float}|null
     */
    public static function impuesto(User $laboratorio): ?array
    {
        if (! VeolabTienda::conModulo()) {
            return null;
        }
        [$delegacion, $codigo] = VeolabTienda::clienteTienda($laboratorio);
        $c = DB::connection('dynamic')->table('SINCLI')->where('DEL3COD', $delegacion)->where('CLI1COD', $codigo)->first(['CLICTI1', 'CLICII1']);
        $nombre = trim((string) ($c->CLICTI1 ?? ''));
        if ($nombre === '') {
            return null;
        }

        return ['nombre' => $nombre, 'porcentaje' => max(0.0, (float) str_replace(['%', ',', ' '], ['', '.', ''], (string) $c->CLICII1))];
    }

    /** Importe con el impuesto, redondeado como la factura: la cuota se calcula sobre la base total. */
    public static function total(float $base, float $porcentaje): float
    {
        return round(round($base, 2) + round(round($base, 2) * $porcentaje / 100, 2), 2);
    }

    /**
     * Cómo tributa el pedido de ese comprador. Si es de la UE y su NIF-IVA no se puede dar por bueno,
     * hace falta que elija ($comprador['sin_vies']: N, pagar con IVA; R, que lo revise el laboratorio).
     *
     * @return array{tratamiento: string, porcentaje: float, vies: string, nota: string}|null null: sin impuesto configurado
     */
    public static function delComprador(User $laboratorio, array $comprador): ?array
    {
        $impuesto = self::impuesto($laboratorio);
        if ($impuesto === null) {
            return null;
        }
        $normal = ['tratamiento' => self::NORMAL, 'porcentaje' => $impuesto['porcentaje'], 'nombre' => $impuesto['nombre'], 'vies' => '', 'nota' => ''];
        $revisar = fn (string $motivo) => ['tratamiento' => self::REVISAR, 'porcentaje' => 0.0, 'vies' => '',
            'nota' => 'Impuestos por revisar antes de cobrar: '.$motivo.'.'];
        if (! $comprador['es_empresa'] || self::mismoTerritorio($laboratorio, $impuesto['nombre'], $comprador)) {
            return $normal;
        }
        $pais = $comprador['pais'];
        if ($pais === 'ES') {
            return $revisar('empresa de otro territorio fiscal (código postal '.$comprador['codigo_postal'].')');
        }
        // La inversión del sujeto pasivo de la UE es del IVA: con IGIC lo mira el laboratorio
        if (! in_array($pais, self::UE, true) || mb_strtoupper($impuesto['nombre']) !== 'IVA') {
            return $revisar('empresa de fuera de la Unión Europea ('.$pais.')');
        }

        $vies = self::vies($pais, $comprador['nif'], self::nifLaboratorio($laboratorio));
        if ($vies['valido'] === true && ! self::mismaEmpresa($comprador['empresa'], $vies['nombre'])) {
            // Los NIF-IVA son públicos: con el de otra empresa no se vende sin IVA
            return $revisar('su NIF-IVA consta en VIES a nombre de «'.$vies['nombre'].'», no de «'.$comprador['empresa'].'»');
        }
        if ($vies['valido'] === true) {
            return ['tratamiento' => self::INTRACOMUNITARIA, 'porcentaje' => 0.0, 'vies' => mb_substr(trim(now()->format('d/m/Y H:i').' '.$vies['consulta']), 0, 50),
                'nota' => 'Empresa de la Unión Europea con NIF-IVA válido en VIES'.($vies['nombre'] === '' ? '' : ' a nombre de «'.$vies['nombre'].'»')
                    .': sin IVA, con inversión del sujeto pasivo.'];
        }

        return match ($comprador['sin_vies']) {
            self::NORMAL  => ['nota' => 'Empresa de la Unión Europea sin NIF-IVA comprobado en VIES: con IVA, como ha elegido.'] + $normal,
            self::REVISAR => $revisar($vies['valido'] === null ? 'VIES no respondió al comprobar su NIF-IVA' : 'su NIF-IVA no consta en VIES'),
            default       => throw $vies['valido'] === null
                ? new \App\Exceptions\BusinessRuleException('No se ha podido comprobar el NIF-IVA', 'viesNoResponde')
                : new \App\Exceptions\BusinessRuleException('El NIF-IVA no consta en VIES', 'nifIvaNoValido'),
        };
    }

    /** Código de país como lo guarda Veolab (tres letras), o null si no se conoce. */
    public static function paisVeolab(string $pais): ?string
    {
        return self::PAISES[$pais] ?? null;
    }

    /** Código de dos letras de un país de Veolab (vacío o desconocido: España). */
    public static function paisIso2(string $pais): string
    {
        return array_search(mb_strtoupper(trim($pais)), self::PAISES, true) ?: 'ES';
    }

    public static function paisValido(string $pais): bool
    {
        return isset(self::PAISES[$pais]);
    }

    /** Residencia del cliente en Veolab (CLICRES): R residente, U de la Unión Europea, E extranjero. */
    public static function residencia(string $pais): string
    {
        return $pais === 'ES' ? 'R' : (in_array($pais, self::UE, true) ? 'U' : 'E');
    }

    private static function mismoTerritorio(User $laboratorio, string $impuesto, array $comprador): bool
    {
        $suyo = trim((string) (DB::connection('dynamic')->table('ACCDEL')->where('DEL1COD', VeolabTienda::delegacionDatos($laboratorio))->value('DELCPAI') ?? '')) ?: 'ESP';
        if ($suyo !== 'ESP') {
            return self::paisVeolab($comprador['pais']) === $suyo;
        }
        if ($comprador['pais'] !== 'ES') {
            return false;
        }
        $provincia = substr($comprador['codigo_postal'], 0, 2);
        if (mb_strtoupper($impuesto) === 'IPSI') {
            // Ceuta y Melilla: cada ciudad tiene el suyo
            $fila = DB::connection('dynamic')->table('ACCDEL')->where('DEL1COD', VeolabTienda::delegacionDatos($laboratorio))->first();
            $ciudad = substr(trim((string) ($fila->DELCCOP ?? '')), 0, 2);

            return in_array($ciudad, ['51', '52'], true) ? $provincia === $ciudad : in_array($provincia, ['51', '52'], true);
        }

        return mb_strtoupper($impuesto) === 'IGIC'
            ? in_array($provincia, ['35', '38'], true)
            : ! in_array($provincia, ['35', '38', '51', '52'], true);
    }

    /**
     * ¿Puede ser la misma empresa? Basta una palabra propia en común (sin la forma jurídica ni las muy cortas) o que
     * se parezcan mucho. Sin nombre en VIES (hay países que no lo dan) o en otro alfabeto no se puede saber: sí.
     */
    private static function mismaEmpresa(string $escrita, string $vies): bool
    {
        $palabras = function (string $nombre): array {
            $limpio = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', ' ', str_replace(['.', "'"], '', \Illuminate\Support\Str::ascii($nombre))));

            return array_values(array_diff(array_filter(explode(' ', $limpio), fn ($p) => $p !== ''),
                ['sl', 'slu', 'sa', 'sau', 'srl', 'srls', 'spa', 'sas', 'sarl', 'sasu', 'eurl', 'sc', 'gmbh', 'ag', 'kg', 'ohg', 'ug', 'bv', 'nv', 'ltd',
                    'limited', 'lda', 'unipessoal', 'oy', 'ab', 'aps', 'as', 'doo', 'sro', 'kft', 'sp', 'zoo', 'the', 'and', 'und', 'et', 'de', 'da', 'do', 'di',
                    'del', 'la', 'le', 'les', 'el', 'societe', 'societa', 'sociedade', 'sociedad', 'company', 'co', 'cie']));
        };
        [$a, $b] = [$palabras($escrita), $palabras($vies)];
        if ($a === [] || $b === []) {
            return true;
        }
        foreach ($a as $palabra) {
            if (strlen($palabra) >= 3 && in_array($palabra, $b, true)) {
                return true;
            }
        }
        similar_text(implode('', $a), implode('', $b), $parecido);

        return $parecido >= 70;
    }

    private static function nifLaboratorio(User $laboratorio): string
    {
        $nif = (string) (DB::connection('dynamic')->table('ACCDEL')->where('DEL1COD', VeolabTienda::delegacionDatos($laboratorio))->value('DELCNIF') ?? '');

        return preg_replace('/^ES/', '', mb_strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $nif)));
    }

    /**
     * Comprueba un NIF-IVA en VIES (Comisión Europea). Con el NIF del laboratorio como solicitante
     * devuelve un número de consulta, que sirve de prueba; si él no está dado de alta en VIES, sin él.
     *
     * @return array{valido: ?bool, consulta: string, nombre: string} valido null: no se ha podido saber
     */
    public static function vies(string $pais, string $nif, string $solicitante): array
    {
        $prefijo = $pais === 'GR' ? 'EL' : $pais;
        $numero = preg_replace('/^'.$prefijo.'/', '', mb_strtoupper(preg_replace('/[^A-Za-z0-9+*]/', '', $nif)));
        $sinDato = ['valido' => null, 'consulta' => '', 'nombre' => ''];
        if ($numero === '') {
            return ['valido' => false] + $sinDato;
        }
        $consulta = ['countryCode' => $prefijo, 'vatNumber' => $numero];
        $intentos = $solicitante === '' ? [$consulta]
            : [$consulta + ['requesterMemberStateCode' => 'ES', 'requesterNumber' => $solicitante], $consulta];
        foreach ($intentos as $datos) {
            try {
                $r = Http::timeout(6)->acceptJson()->post((string) config('veolab.web.vies_url'), $datos);
                if (! $r->successful()) {
                    continue;
                }
                $error = (string) ($r->json('userError') ?? '');
                if ($r->json('valid') === true) {
                    $nombre = trim((string) ($r->json('name') ?? ''), " \t\n\r-");

                    return ['valido' => true, 'consulta' => (string) ($r->json('requestIdentifier') ?? ''), 'nombre' => mb_substr($nombre, 0, 150)];
                }
                // «No válido» solo si lo dice: sin servicio en ese país también responde valid=false
                if ($r->json('valid') === false && in_array($error, ['', 'INVALID', 'INVALID_INPUT'], true)) {
                    return ['valido' => false] + $sinDato;
                }
            } catch (\Throwable $e) {
                ServerError::log('tienda vies', $e);

                return $sinDato;
            }
        }

        return $sinDato;
    }
}
