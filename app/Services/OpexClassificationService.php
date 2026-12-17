<?php

namespace App\Services;

use App\Support\LendusCajaClassifier;

/**
 * Auditoría 07-sep-2026 (frentes 3/4, cierre) — FUENTE ÚNICA de clasificación
 * financiera de un fact_expenses (categoría+concepto+fuente) → ¿es OPEX?,
 * ¿qué tipo?, ¿es elegible para atribuirse a un colaborador?
 *
 * Extraída LITERALMENTE de la regla que ya vivía duplicada en dos lugares:
 *   - BranchRadiographyCalculator::accumulateGastos() (la clasificación
 *     financiera REAL — branch/global gastos_operativos, gastos_empleados_
 *     nomina, excedentes, prestamos_fondea, seguros_lendus_puente).
 *   - ExpenseObservationAttributionService::isEligibleForAttribution() (una
 *     lista manual paralela, con el comentario explícito "espejo deliberado,
 *     no reutilizable" — ya no hace falta que lo sea).
 *
 * NO cambia ninguna regla financiera vigente — es una extracción, no una
 * reescritura. accumulateGastos() sigue haciendo exactamente la misma
 * acumulación (gastos_operativos/gastos_empleados_nomina/excedentes/etc.),
 * solo delega en este servicio la DECISIÓN de a qué grupo pertenece cada fila.
 *
 * Consumido por:
 *   - BranchRadiographyCalculator::accumulateGastos() (branch/global OPEX real)
 *   - ExpenseObservationAttributionService (elegibilidad de atribución a persona)
 *   - RadiographySnapshotBuilder::buildEmployeeExpenseDetail() (OPEX de colaborador)
 *   - Radiography\EmployeesHistoricoExportService (Excel masivo)
 *   - Console\Commands\ReportsAuditExpenseAttributionCommand (auditoría)
 */
class OpexClassificationService
{
    public const TYPE_OPEX = 'opex';

    public const TYPE_NOMINA_EMPLEADO = 'nomina_empleado';

    public const TYPE_NOMINA_COVERED_BY_NOI = 'nomina_covered_by_noi';

    public const TYPE_EXCEDENTE = 'excedente';

    public const TYPE_FONDEO = 'fondeo';

    public const TYPE_POLIZAS = 'polizas';

    /** Pago de créditos LEROM/BBVA (17-dic-2026): servicio de deuda — va al Estado de Resultados, no a OPEX. */
    public const TYPE_CREDITO = 'credito';

    public const TYPE_OTHER_EXCLUDED = 'other_excluded';

    public const SOURCE_LENDUS = 'lendus';

    public const SOURCE_ERP = 'erp';

    private const EXCEDENTES_CAT = 'Envío de utilidad a corporativo';

    private const FONDEO_CAT = 'Préstamos Intersucursales';

    private const NOMINA_CAT = 'Nómina y Capital Humano';

    /**
     * Conceptos dentro de 'Nómina y Capital Humano' (Lendus) que NUNCA cuentan
     * como OPEX NI se atribuyen a un colaborador: NOMINA, PAGO DE IMSS,
     * DEDUCCIONES (generales), PAGO PRESTAMO Z, ANTICIPO DE NOMINA — ya
     * cubiertos por NOI y por el archivo IMSS oficial (sumarlos aquí, a
     * cualquier nivel, duplicaría el gasto). PAGO FINANCIAMIENTO MOTO y COMPRA
     * DE CASCOS NO están aquí — ver TYPE_NOMINA_EMPLEADO abajo: a nivel
     * branch/global siguen sin ser OPEX (se cuentan vía el bloque dedicado de
     * Motos, gastos_empleados_nomina — BranchRadiographyCalculator::
     * accumulateGastos()/accumulateNomina()), pero SÍ son gasto real y
     * atribuible al colaborador (auditoría 07-sep-2026, cierre — caso real
     * MARLEN RAZO SALDAÑA: 4 pagos de PAGO FINANCIAMIENTO MOTO no deben
     * desaparecer del costo total de ESE colaborador solo por tener una
     * subcategoría financiera distinta a OPEX puro — mismo trato que ya
     * recibía la etiqueta genérica truncada "PAGO" bajo categoría "Gastos
     * Operativos", ver el branch de arriba en classify()).
     */
    private const LENDUS_NOMINA_SKIP_CONCEPTS = [
        'NOMINA', 'PAGO DE IMSS', 'DEDUCCIONES', 'DEDUCCIONES GENERALES', 'PAGO PRESTAMO Z',
        'ANTICIPO DE NOMINA',
    ];

    /**
     * Financiamiento de Motos/Cascos — gasto real de empleado, atribuible a la
     * persona (eligible_for_attribution=true) pero NUNCA sumado a OPEX
     * (is_opex=false, mismo bucket que Finiquito/Médicos). DEBE mantenerse en
     * sincronía con FinanciamientoMotosAssignmentService::CONCEPTS (identidad
     * de employee_id/branch_id de estas filas — un concern distinto y
     * deliberadamente separado del de este servicio, que solo clasifica).
     */
    private const LENDUS_MOTOS_CASCOS_CONCEPTS = ['PAGO FINANCIAMIENTO MOTO', 'COMPRA DE CASCOS'];

    /** Pólizas/seguros — excluidas de OPEX para ambas fuentes (Lendus y ERP). */
    private const SEGUROS_LENDUS_CATS = ['Pólizas'];

    /**
     * Etiquetas genéricas que el PDF de Gastos Lendus usa para Financiamiento de
     * Motos/Cascos/Enganche/Anticipo cuando no trae el concepto completo (solo
     * aparece bajo categoría "Gastos Operativos"). Ver accumulateGastos().
     */
    private const GENERIC_NOMINA_LABELS = ['PAGO', 'COMPRA DE', 'ENGANCHE DE', 'ANTICIPO DE'];

    /**
     * Clasifica un gasto (fila de fact_expenses) según su categoría, concepto y fuente.
     *
     * Reglas, en orden:
     * - ERP: todo es OPEX atribuible, salvo la categoría exacta "Pólizas".
     * - Lendus: etiquetas genéricas del PDF bajo "Gastos Operativos" (PAGO, COMPRA DE,
     *   ENGANCHE DE, ANTICIPO DE) → nómina de empleado, no OPEX (ANTICIPO DE no atribuible);
     *   Excedentes → excedente; Fondeo/Intersucursal → fondeo; Pólizas → pólizas;
     *   "Nómina y Capital Humano": Finiquito/Médicos y Motos/Cascos → nómina de empleado
     *   atribuible; el resto → cubierto por NOI; otra categoría con "NÓMINA" → cubierto
     *   por NOI; todo lo demás → OPEX atribuible.
     * Función pura: no toca BD.
     *
     * @param  string|null  $category  Categoría del gasto tal como viene de la fuente.
     * @param  string|null  $concept  Concepto del gasto (se compara en mayúsculas y con espacios colapsados).
     * @param  string  $sourceType  Fuente: self::SOURCE_LENDUS (default) o self::SOURCE_ERP.
     * @return array{is_opex:bool, type:string, eligible_for_attribution:bool, exclusion_reason:?string}
     *                                                                                                   type es una de las constantes TYPE_*; exclusion_reason explica por qué no es OPEX.
     */
    public function classify(?string $category, ?string $concept, string $sourceType = self::SOURCE_LENDUS): array
    {
        $catUpper = mb_strtoupper(trim((string) $category));
        $conceptUpper = preg_replace('/\s+/u', ' ', mb_strtoupper(trim((string) $concept))) ?? mb_strtoupper(trim((string) $concept));

        if ($sourceType === self::SOURCE_ERP) {
            // ERP: regla vigente — se suma COMPLETO a OPEX, sin reclasificar; única
            // excepción es Pólizas (seguros vehiculares/oficina), igual que Lendus.
            if (in_array((string) $category, self::SEGUROS_LENDUS_CATS, true)) {
                return $this->result(false, self::TYPE_POLIZAS, false, 'Pólizas/seguros (ERP) — excluidas de OPEX.');
            }
            if ($category === LendusCajaClassifier::CREDITO_CAT) {
                return $this->result(false, self::TYPE_CREDITO, false, 'Pago de crédito LEROM/BBVA — servicio de deuda, va al Estado de Resultados.');
            }

            return $this->result(true, self::TYPE_OPEX, true, null);
        }

        // ── Fuente Lendus (PDF gastos_lendus y su gemelo gastos_lendus_excel —
        // mismas transacciones, mismas categorías/conceptos) ──────────────────

        // Pago de créditos LEROM/BBVA (17-dic-2026): el Excel lo trae como «PAGO DE PRESTAMOS»
        // (o un emergente con observación LEROM/BBVA) y el PDF lo trunca a «PAGO DE». Es
        // servicio de deuda: el Estado de Resultados ya lo trae (depósito para el crédito +
        // interés de la tabla de amortización); sumarlo a OPEX lo contaba dos veces.
        if ($category === LendusCajaClassifier::CREDITO_CAT
            || ($catUpper === 'GASTOS OPERATIVOS' && ($conceptUpper === 'PAGO DE' || preg_match('/^PAGO DE PRESTAMO/u', $conceptUpper)))) {
            return $this->result(false, self::TYPE_CREDITO, false, 'Pago de crédito LEROM/BBVA — servicio de deuda, va al Estado de Resultados.');
        }

        if ($catUpper === 'GASTOS OPERATIVOS' && in_array($conceptUpper, self::GENERIC_NOMINA_LABELS, true)) {
            $eligible = $conceptUpper !== 'ANTICIPO DE'; // anticipo no se atribuye a nadie, no es gasto de empresa

            return $this->result(false, self::TYPE_NOMINA_EMPLEADO, $eligible, 'Etiqueta genérica PDF de Motos/Cascos/Enganche/Anticipo — no es OPEX.');
        }

        if ($catUpper === mb_strtoupper(self::EXCEDENTES_CAT) || str_contains($catUpper, 'EXCEDENTE')) {
            return $this->result(false, self::TYPE_EXCEDENTE, false, 'Excedente — envío de utilidad a corporativo.');
        }

        if ($catUpper === mb_strtoupper(self::FONDEO_CAT) || str_contains($catUpper, 'FONDEO') || str_contains($catUpper, 'INTERSUCURSAL')) {
            return $this->result(false, self::TYPE_FONDEO, false, 'Fondeo/préstamo intersucursal — no es gasto operativo.');
        }

        if (in_array((string) $category, self::SEGUROS_LENDUS_CATS, true)) {
            return $this->result(false, self::TYPE_POLIZAS, false, 'Pólizas/seguros — puente a aseguradora, no es OPEX.');
        }

        if ($catUpper === mb_strtoupper(self::NOMINA_CAT)) {
            $isFiniquitoMedico = str_contains($conceptUpper, 'FINIQUITO') || str_contains($conceptUpper, 'MEDICO') || str_contains($conceptUpper, 'MÉDICO');
            if ($isFiniquitoMedico) {
                return $this->result(false, self::TYPE_NOMINA_EMPLEADO, true, 'Finiquito/Gastos médicos — gasto real de nómina, no OPEX genérico.');
            }
            if (in_array($conceptUpper, self::LENDUS_MOTOS_CASCOS_CONCEPTS, true)) {
                return $this->result(false, self::TYPE_NOMINA_EMPLEADO, true, 'Financiamiento de Moto/Cascos — gasto real de empleado atribuible, no OPEX genérico.');
            }
            if (in_array($conceptUpper, self::LENDUS_NOMINA_SKIP_CONCEPTS, true)) {
                return $this->result(false, self::TYPE_NOMINA_COVERED_BY_NOI, false, 'Ya cubierto por NOI/IMSS — atribuirlo duplicaría el gasto.');
            }

            // Concepto de Nómina no listado explícitamente — mismo criterio conservador
            // que accumulateGastos(): cualquier cosa bajo esta categoría que no sea
            // Finiquito/Médico se trata como ya cubierta por NOI, nunca como OPEX.
            return $this->result(false, self::TYPE_NOMINA_COVERED_BY_NOI, false, 'Categoría Nómina y Capital Humano no reconocida como gasto puntual — se asume cubierta por NOI.');
        }

        if (str_contains($catUpper, 'NOMINA') || str_contains($catUpper, 'NÓMINA')) {
            return $this->result(false, self::TYPE_NOMINA_COVERED_BY_NOI, false, 'Categoría relacionada a nómina — ya cubierta por NOI/IMSS.');
        }

        return $this->result(true, self::TYPE_OPEX, true, null);
    }

    /**
     * Arma el arreglo de resultado estándar de classify().
     *
     * @param  bool  $isOpex  Si el gasto suma a OPEX.
     * @param  string  $type  Tipo de clasificación (constante TYPE_*).
     * @param  bool  $eligible  Si puede atribuirse a un colaborador.
     * @param  string|null  $reason  Motivo de exclusión de OPEX (null si es OPEX).
     * @return array{is_opex:bool, type:string, eligible_for_attribution:bool, exclusion_reason:?string}
     */
    private function result(bool $isOpex, string $type, bool $eligible, ?string $reason): array
    {
        return [
            'is_opex' => $isOpex,
            'type' => $type,
            'eligible_for_attribution' => $eligible,
            'exclusion_reason' => $reason,
        ];
    }
}
