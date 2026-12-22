<?php

namespace App\Services\EstadoResultados\Classification;

use App\Services\EstadoResultados\Support\Treatment as T;
use Illuminate\Support\Str;

/**
 * Clasificación automática de filas del ERP que Radiografía EXCLUYE por diseño
 * (sucursal CORPORATIVO, sin sucursal o sucursal no operativa). Estas filas son
 * candidatas a OPEX Corporativo en el Estado de Resultados — Radiografía no se toca.
 *
 * Una requisición ERP de CORPORATIVO con estatus contable válido es evidencia
 * formal de gasto, por eso su regla por defecto es OPEX Corporativo; las
 * excepciones (nómina, pólizas, mobiliario/equipo, Dirección General) se
 * tratan aparte y las ambiguas quedan en revisión.
 */
class ErpOutsideClassifier
{
    public const RULE_MEDICAL = 'erp_corporativo_gastos_medicos';

    private const MEDICAL_PATTERN = '/^GASTOS? MEDICOS?\b/';

    /**
     * Clasifica una fila ERP excluida por Radiografía. Orden: Dirección General o gasto personal de
     * socios (retiro, aun sin sucursal) → sin sucursal operativa (pendiente) → nómina (nómina corporativa) → software (OPEX) → pólizas (pendiente) →
     * mobiliario/equipo (posible CAPEX, pendiente) → OPEX Corporativo por defecto.
     *
     * @param  array  $erp  fila ERP (category, concept, observations, universe, sucursal_raw)
     * @return array{treatment:string, suggested:?string, rule:string, reason:string, review:bool}
     */
    public function classify(array $erp): array
    {
        $category = mb_strtoupper(Str::ascii((string) $erp['category']));
        $concept = mb_strtoupper(Str::ascii((string) $erp['concept'].' '.(string) $erp['observations']));

        if (($erp['marca'] ?? null) !== null) {
            return $this->out(T::PRESTAMO_MARCAS, null, 'erp_otras_marcas',
                'Requisición ERP de '.$erp['marca'].' (otra marca): préstamo a otras marcas, no es gasto de Mr. Lana.');
        }
        if (preg_match('/\bDG\b|DIRECCION GENERAL/', $concept) || preg_match(MovementClassifier::PERSONAL_PATTERN, $concept)) {
            // 25-nov-2026: lo que toman DG o los socios es un retiro (debajo de la Utilidad neta), no OPEX.
            return $this->out(T::PERSONAL_SOCIOS, null, 'erp_dg',
                'Requisición ERP de Dirección General / socios: retiro (no es OPEX; se resta después de la Utilidad neta).');
        }
        if ($erp['universe'] !== 'corporativo') {
            return $this->out(T::PENDIENTE, T::OPEX_CORPORATIVO, 'erp_sin_sucursal_operativa',
                'Registro ERP sin sucursal operativa ('.($erp['sucursal_raw'] ?: 'vacía').'). Radiografía lo excluye; confirme a qué nivel pertenece.', true);
        }
        // 22-dic-2026: citas y medicamentos de un colaborador son gasto operativo de su área, no sueldo: no vienen en el NOI.
        if (preg_match(self::MEDICAL_PATTERN, $concept)) {
            return $this->out(T::OPEX_CORPORATIVO, null, self::RULE_MEDICAL,
                'Gasto médico (cita o medicamentos) de un colaborador de Corporativo: OPEX corporativo. No es sueldo, así que no está en el NOI.');
        }
        if (str_contains($category, 'NOMINA')) {
            return $this->out(T::NOMINA_CORPORATIVA, null, 'erp_corporativo_nomina',
                'Requisición ERP de Corporativo en categoría Nómina y Capital Humano. Reduce el EBITDA corporativo.');
        }
        // 22-dic-2026: licencias, dominios, servidores y marca NO son pólizas (el ERP las agrupa como «Software Póliza Anual»).
        if (($kind = self::softwareKind($erp['category'], $erp['concept'], $erp['observations'])) !== null) {
            return $this->out(T::OPEX_CORPORATIVO, null, 'erp_corporativo_software', $kind.' de Corporativo: OPEX corporativo.');
        }
        if (str_contains($category, 'POLIZA')) {
            return $this->out(T::PENDIENTE, T::OPEX_CORPORATIVO, 'erp_corporativo_polizas',
                'Póliza registrada en ERP para Corporativo. Radiografía excluye pólizas ERP de OPEX; confirme si es un seguro operativo de Corporativo.', true);
        }
        if (str_starts_with($concept, 'EQUIPO DE COMPUTO')) {
            return $this->out(T::CAPEX, null, 'erp_corporativo_computo',
                'Equipo de cómputo de Corporativo: es inversión. Se registra en «Activos (D&A)» y se deprecia por mes según su vida útil.');
        }
        if (str_contains($category, 'MOBILIARIO') || preg_match('/EQUIPO DE COMPUTO|COMPUTADORA|LAPTOP|VEHICULO/', $concept)) {
            return $this->out(T::PENDIENTE, T::CAPEX, 'erp_corporativo_posible_capex',
                'Compra de mobiliario/equipo en Corporativo: puede ser CAPEX (no reduce EBITDA). Confirme el tratamiento.', true);
        }

        return $this->out(T::OPEX_CORPORATIVO, null, 'erp_corporativo_opex',
            'Requisición ERP de Corporativo (estatus contable válido). Radiografía la excluye por diseño; en el ER suma a OPEX Corporativo.');
    }

    /** Categorías reales de lo que el ERP junta en «Software Póliza Anual». */
    public const SOFTWARE_KINDS = ['Licencias y suscripciones', 'Dominios y hosting', 'Servidores', 'Registro de marca'];

    /**
     * Qué es en realidad una requisición de software: licencia, dominio, servidor o registro de
     * marca, según sus observaciones. null = no es software.
     */
    public static function softwareKind(?string $category, ?string $concept, ?string $observations): ?string
    {
        if (in_array($category, self::SOFTWARE_KINDS, true)) {
            return $category; // ya venía separada
        }
        $norm = fn (?string $v) => mb_strtoupper(Str::ascii((string) $v));
        if (! str_contains($norm($category), 'SOFTWARE') && ! str_starts_with($norm($concept), 'LICENCIAS, MEMBRESIAS')) {
            return null;
        }
        $text = $norm($concept.' '.$observations);

        return match (true) {
            (bool) preg_match('/\bDOMINIOS?\b|\bHOSTING\b/', $text) => 'Dominios y hosting',
            (bool) preg_match('/\bSERVIDOR(ES)?\b|SERVICIO FISCAL NOI/', $text) => 'Servidores',
            (bool) preg_match('/\bIMPI\b|REGISTRO DE MARCA/', $text) => 'Registro de marca',
            default => 'Licencias y suscripciones',
        };
    }

    /**
     * Resultado de clasificación con la forma estándar.
     *
     * @param  string  $treatment  tratamiento asignado
     * @param  string|null  $suggested  sugerencia para revisión
     * @param  string  $rule  código de regla
     * @param  string  $reason  explicación en español
     * @param  bool  $review  requiere revisión
     * @return array{treatment:string, suggested:?string, rule:string, reason:string, review:bool}
     */
    private function out(string $treatment, ?string $suggested, string $rule, string $reason, bool $review = false): array
    {
        return ['treatment' => $treatment, 'suggested' => $suggested, 'rule' => $rule, 'reason' => $reason, 'review' => $review];
    }
}
