<?php

namespace App\Support;

/**
 * Clasifica un gasto de la caja de Lendus (Excel de gastos) a partir de sus columnas.
 *
 * Regla (17-dic-2026):
 * 1. Manda lo que se capturó en Lendus: Concepto (y Categoría de Lendus). La observación
 *    NUNCA cambia la categoría de un concepto específico (antes «hawaianas… SUC TLAXCALA»
 *    se volvía préstamo intersucursal y «formato pagaré y póliza» se volvía Pólizas).
 * 2. Sólo los conceptos genéricos (GASTOS EMERGENTES, PAGO DE, OTROS, VARIOS…) se detallan
 *    leyendo Observación y luego Justificación: gana lo que se compró (pegotes, impresora,
 *    pintura…) y LEROM/BBVA/préstamo es pago de crédito. Si no se reconoce nada, sigue
 *    siendo emergente (OPEX) — nunca se pierde.
 * 3. Préstamo entre sucursales / excedente sólo cuando el concepto lo dice (FONDEO A
 *    SUCURSAL, EXCEDENTES) o, en un genérico, la observación dice FONDEO / INTERSUCURSAL /
 *    PRÉSTAMO A SUCURSAL. Mencionar una sucursal sólo indica a dónde va el gasto.
 * 4. PAGO DE PRÉSTAMOS (LEROM/BBVA) → «Pago de créditos (LEROM/BBVA)»: no es OPEX; el
 *    Estado de Resultados ya lo trae como servicio de deuda + interés de la amortización.
 * Función pura.
 */
class LendusCajaClassifier
{
    public const CREDITO_CAT = 'Pago de créditos (LEROM/BBVA)';

    private const FONDEO_CAT = 'Préstamos Intersucursales';

    private const NOMINA_CAT = 'Nómina y Capital Humano';

    /** Conceptos de Lendus que no dicen qué se compró: su detalle sale de la observación. */
    private const GENERIC_CONCEPTS = ['GASTOS EMERGENTES', 'EMERGENTES', 'GASTOS', 'PAGO DE', 'OTROS', 'OTROS GASTOS', 'VARIOS', 'GASTOS VARIOS', 'SIN CONCEPTO', ''];

    /** Conceptos que permiten detectar sucursal destino (préstamo / excedente entre sucursales). */
    private const BRANCH_TRANSFER_CONCEPTS = ['FONDEO A SUCURSAL', 'FONDEO', 'EXCEDENTES', 'PRESTAMO INTERSUCURSAL', 'PRESTAMO A SUCURSAL'];

    /**
     * Detalle de un concepto genérico, en orden: lo primero que coincide gana. Va de lo más
     * específico (préstamos, nómina) a lo que se compró; «póliza» sólo cuenta como seguro
     * cuando dice «póliza de seguro», porque aparece en formatos («pagaré y póliza»).
     *
     * @var array<int, array{0: string, 1: string}> [regex sobre texto sin acentos, categoría]
     */
    private const DETAIL_RULES = [
        ['/\bPRESTAMO\s+Z\b|\bZEPTIMO\b/', self::NOMINA_CAT],
        ['/\bFONDE[OA]\b|INTERSUCURSAL|PRESTAMO\s+(A|PARA)\s+(LA\s+)?SUC/', self::FONDEO_CAT],
        ['/\bLEROM\b|\bBBVA\b|\bPRESTAMOS?\b|\bCREDITO\b/', self::CREDITO_CAT],
        // Nómina pagada en efectivo = la misma que ya trae el NOI: no se suma otra vez.
        ['/\bNOMINA\b|\bAGUINALDO\b|\bIMSS\b/', self::NOMINA_CAT],
        ['/HAWAIAN|FL[AY]+ERS?\b|PEGOTE|VINIL|\bLONAS?\b|PUBLICIDAD|VOLANTE/', 'Pegotes'],
        ['/FORMATO|FORMATERIA|PAGARE|CONTRATOS?\b|EXPEDIENTE/', 'Formatería'],
        ['/IMPRESORA|PANTALLA|MONITOR|MOUSE|TECLADO|SILLAS?\b|MUEBLE|ESCRITORIO|COMPUTADORA|LAPTOP|EQUIPOS?\s+(DE|PARA)|NO\s*BREAK|CAMARAS?\b|TELEFONO\s+INALAMBRICO/', 'Mobiliario y Equipo'],
        ['/\bMOTO(CICLETA)?S?\b/', 'Servicios de Motocicletas'],
        ['/BATERIA|VEHICULO|\bBEAT\b|LLANTA|AFINACION|\bAUTO\b|CAMIONETA/', 'Mecánicos'],
        ['/LICENCIA\s+DE\s+FUNCIONAMIENTO|AYUNTAMIENTO|PROTECCION\s+CIVIL|LIMPIEZA\s+PUBLICA|TRAMITE|PERMISO|REFRENDO|REFLENDO|PREDIAL/', 'Trámites Gubernamentales'],
        ['/PINTURA|CHAPAS?\b|HERRERIA|VENTANA|AIRES?\s+ACONDICIONADO|FUMIGA|MANTENIMIENTO|REPARACION|PLOMER|ELECTRICISTA|ARBOL|IMPERMEABILIZ|CERRAJ|MATERIALES/', 'Mantenimiento'],
        ['/\bRENTA\b|ARRENDAMIENTO/', 'Renta Oficina'],
        ['/\bLUZ\b|\bCFE\b/', 'Luz'],
        ['/\bAGUA\b|GARRAFON/', 'Agua'],
        ['/INTERNET|TELEFONO|TELMEX/', 'Teléfono e Internet'],
        ['/RECARGA/', 'Recargas Telefónicas'],
        ['/PAPELERIA|CAJAS?\s+(PARA|DE)\s+ARCHIVO|CAJAS\b|TRIPLAY|EMPLAYE|HOJAS|TONER/', 'Insumos de Papelería'],
        ['/LIMPIEZA/', 'Insumos de Limpieza'],
        ['/CAFE|CAFETERIA|DESAYUNO|COMIDA|ALIMENTO/', 'Insumos de Cafetería'],
        ['/GASOLINA|COMBUSTIBLE/', 'Gasolina'],
        ['/DHL|FEDEX|ESTAFETA|PAQUETERIA|GUIAS?\b|ENVIO/', 'Paquetería'],
        ['/TAXI|TRANSPORTE|PASAJE|CASETA|UBER/', 'Transportes'],
        ['/MULTA|INFRACCION/', 'Multas e Infracciones'],
        ['/ASALTO|ROBO/', 'Asaltos y robos'],
        ['/SOFTWARE|LICENCIA|CHAT\s*GPT|ASPEL/', 'Software Póliza Anual'],
        ['/POLIZA\s+DE\s+SEGURO|\bSEGURO\b/', 'Pólizas'],
        ['/LEGAL|NOTARI|ABOGAD|HONORARIO/', 'Gastos legales'],
    ];

    /**
     * @param  string|null  $categoriaLendus  Columna «Categoría» del Excel (PROTOCOLARES, EMERGENTES…).
     * @param  string|null  $concepto  Columna «Concepto».
     * @param  string|null  $observacion  Columna «Observación».
     * @param  string|null  $justificacion  Columna «Justificación».
     * @return array{category: string, detail_from: ?string, allows_branch_transfer: bool}
     *                                                                                     detail_from: 'observacion' | 'justificacion' cuando el detalle salió de ahí.
     */
    public static function classify(?string $categoriaLendus, ?string $concepto, ?string $observacion = null, ?string $justificacion = null): array
    {
        $con = self::norm($concepto);

        if (preg_match('/^PAGO\s+DE\s+PRESTAMOS?\b|^PAGO\s+(DE\s+)?CREDITO/', $con)) {
            return self::out(self::CREDITO_CAT, null, false);
        }

        if (in_array($con, self::BRANCH_TRANSFER_CONCEPTS, true)) {
            return self::out(ExpenseCategoryMapper::fromFields($concepto, $categoriaLendus), null, true);
        }

        if (in_array($con, self::GENERIC_CONCEPTS, true)) {
            foreach (['observacion' => $observacion, 'justificacion' => $justificacion] as $field => $text) {
                $detail = self::detail($text);
                if ($detail !== null) {
                    return self::out($detail, $field, $detail === self::FONDEO_CAT);
                }
            }

            return self::out('Gastos Operativos', null, false);
        }

        // Concepto específico: sólo Concepto + Categoría de Lendus, nunca la observación.
        return self::out(ExpenseCategoryMapper::fromFields($concepto, $categoriaLendus), null, false);
    }

    /** Categoría del detalle de un texto libre, o null si no reconoce nada. */
    private static function detail(?string $text): ?string
    {
        $t = self::norm($text);
        if ($t === '') {
            return null;
        }
        foreach (self::DETAIL_RULES as [$regex, $category]) {
            if (preg_match($regex, $t)) {
                return $category;
            }
        }

        return null;
    }

    private static function norm(?string $text): string
    {
        $t = strtr(mb_strtoupper(trim((string) $text)), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);

        return preg_replace('/\s+/u', ' ', $t) ?? $t;
    }

    /** @return array{category: string, detail_from: ?string, allows_branch_transfer: bool} */
    private static function out(string $category, ?string $from, bool $transfer): array
    {
        return ['category' => $category, 'detail_from' => $from, 'allows_branch_transfer' => $transfer];
    }
}
