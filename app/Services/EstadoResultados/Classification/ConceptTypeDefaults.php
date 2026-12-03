<?php

namespace App\Services\EstadoResultados\Classification;

use App\Services\EstadoResultados\Support\Treatment as T;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tipos INICIALES de gasto e ingreso (02-dic-2026). Derivados de lo que ya existe: las secciones
 * del ER (Treatment), las reglas iniciales del catálogo (ConceptCatalogDefaults: comisiones
 * bancarias, dispersión de créditos, errores bancarios) y los conceptos recurrentes de
 * Corporativo, Dirección General y créditos. NO llevan cifras: sólo nombre y sección del ER.
 *
 * Se insertan una sola vez (migración 2026_12_02_000301) y quedan editables en «Tipos de gasto e
 * ingreso». Idempotente por nombre (aunque esté desactivado o borrado): se respeta lo que el
 * usuario haya decidido. No ligan reglas existentes (sus firmas no cambian).
 */
final class ConceptTypeDefaults
{
    /** Nota que acompaña a cada tipo inicial. */
    public const NOTE = 'Tipo inicial del sistema (02-dic-2026). Puedes editarlo o desactivarlo.';

    /**
     * name, kind, treatment, description.
     *
     * @var list<array{name:string, kind:string, treatment:string, description:string}>
     */
    public const TYPES = [
        // ── Gastos ────────────────────────────────────────────────────────
        ['name' => 'Renta de oficinas', 'kind' => 'gasto', 'treatment' => T::OPEX_CORPORATIVO, 'description' => 'Arrendamiento de oficinas o locales de Corporativo.'],
        ['name' => 'Software y suscripciones', 'kind' => 'gasto', 'treatment' => T::OPEX_CORPORATIVO, 'description' => 'Licencias, sistemas, nube y suscripciones mensuales.'],
        ['name' => 'Publicidad y marketing', 'kind' => 'gasto', 'treatment' => T::OPEX_CORPORATIVO, 'description' => 'Anuncios, redes sociales, impresos y promoción.'],
        ['name' => 'Servicios (luz, agua, internet y teléfono)', 'kind' => 'gasto', 'treatment' => T::OPEX_CORPORATIVO, 'description' => 'Servicios básicos de Corporativo.'],
        ['name' => 'Honorarios y servicios profesionales', 'kind' => 'gasto', 'treatment' => T::OPEX_CORPORATIVO, 'description' => 'Contadores, abogados, consultores y asesores externos.'],
        ['name' => 'Papelería y gastos de oficina', 'kind' => 'gasto', 'treatment' => T::OPEX_CORPORATIVO, 'description' => 'Consumibles y gastos menores de oficina.'],
        ['name' => 'Mantenimiento y reparaciones', 'kind' => 'gasto', 'treatment' => T::OPEX_CORPORATIVO, 'description' => 'Mantenimiento de oficinas, equipo y vehículos de Corporativo.'],
        ['name' => 'Viáticos y gasolina', 'kind' => 'gasto', 'treatment' => T::OPEX_CORPORATIVO, 'description' => 'Traslados, hospedaje, alimentos y combustible de Corporativo.'],
        ['name' => 'Nómina y prestaciones de Corporativo', 'kind' => 'gasto', 'treatment' => T::NOMINA_CORPORATIVA, 'description' => 'Sueldos, finiquitos y prestaciones del personal de Corporativo que no vienen del NOI.'],
        ['name' => 'Comisiones bancarias', 'kind' => 'gasto', 'treatment' => T::GASTO_FINANCIERO, 'description' => 'Comisiones y cargos del banco (otros gastos financieros).'],
        ['name' => 'Intereses y comisiones de créditos', 'kind' => 'gasto', 'treatment' => T::GASTO_FINANCIERO, 'description' => 'Interés o comisión pagada a acreedores. Nunca el capital del préstamo.'],
        ['name' => 'Gastos de Dirección General', 'kind' => 'gasto', 'treatment' => T::DG_OPERATIVO, 'description' => 'Gastos de Dirección General (se restan después de la utilidad neta).'],
        ['name' => 'Remuneración de Dirección General', 'kind' => 'gasto', 'treatment' => T::DG_REMUNERACION, 'description' => 'Pago a Dirección General (se resta después de la utilidad neta).'],
        ['name' => 'Retiros de socios', 'kind' => 'gasto', 'treatment' => T::PERSONAL_SOCIOS, 'description' => 'Dinero que toman los socios (después de la utilidad neta).'],
        // ── Ingresos ──────────────────────────────────────────────────────
        ['name' => 'Intereses bancarios cobrados', 'kind' => 'ingreso', 'treatment' => T::INGRESO_NO_OPERATIVO, 'description' => 'Rendimientos e intereses que paga el banco.'],
        ['name' => 'Otros ingresos no operativos', 'kind' => 'ingreso', 'treatment' => T::INGRESO_NO_OPERATIVO, 'description' => 'Ingresos fuera de la operación de crédito (venta de activo, recuperaciones extraordinarias…).'],
        // ── Otros (fuera del ER) ──────────────────────────────────────────
        ['name' => 'Compra de activo (CAPEX)', 'kind' => 'otro', 'treatment' => T::CAPEX, 'description' => 'Equipo, vehículos, mobiliario o mejoras: es inversión, no gasto del periodo.'],
        ['name' => 'Pago de crédito (capital)', 'kind' => 'otro', 'treatment' => T::CAPITAL_DEUDA, 'description' => 'Pago a acreedores: el capital reduce la deuda. Puedes repartir una parte como interés.'],
        ['name' => 'Traspaso entre cuentas propias', 'kind' => 'otro', 'treatment' => T::TRANSFERENCIA_INTERNA, 'description' => 'Movimiento entre cuentas o sucursales de la misma organización.'],
        ['name' => 'Retenciones e impuestos de terceros', 'kind' => 'otro', 'treatment' => T::BALANCE, 'description' => 'SAT, FONACOT, pensión alimenticia y otras retenciones.'],
        ['name' => 'Dispersión de créditos (colocación)', 'kind' => 'otro', 'treatment' => T::BALANCE, 'description' => 'Entrega de créditos a clientes: no es gasto.'],
        ['name' => 'Préstamos a empleados y reintegros', 'kind' => 'otro', 'treatment' => T::RECUPERABLE, 'description' => 'Cuenta por cobrar: se recupera después.'],
        ['name' => 'Seguros por cuenta de terceros', 'kind' => 'otro', 'treatment' => T::PUENTE_TERCEROS, 'description' => 'Pólizas cobradas o pagadas por cuenta de la aseguradora.'],
    ];

    /**
     * Inserta los tipos que falten y registra «creado» en la bitácora (usuario: sistema).
     *
     * @return int tipos creados
     */
    public static function install(): int
    {
        if (! Schema::hasTable('estado_resultados_concept_types')) {
            return 0;
        }
        $created = 0;
        foreach (self::TYPES as $sort => $t) {
            // Incluye desactivados y borrados: se respeta la decisión del usuario.
            if (DB::table('estado_resultados_concept_types')->where('name', $t['name'])->exists()) {
                continue;
            }
            $now = now();
            $row = [
                'name' => $t['name'], 'kind' => $t['kind'], 'treatment' => $t['treatment'], 'description' => $t['description'],
                'color' => null, 'icon' => null, 'sort' => ($sort + 1) * 10, 'active' => true,
                'created_by' => null, 'updated_by' => null, 'created_at' => $now, 'updated_at' => $now,
            ];
            $id = DB::table('estado_resultados_concept_types')->insertGetId($row);
            if (Schema::hasTable('estado_resultados_concept_type_logs')) {
                DB::table('estado_resultados_concept_type_logs')->insert([
                    'type_id' => $id, 'action' => 'creado', 'before' => null,
                    'after' => json_encode(['id' => $id, 'nota' => self::NOTE] + array_diff_key($row, array_flip(['created_at', 'updated_at'])), JSON_UNESCAPED_UNICODE),
                    'user_id' => null, 'created_at' => $now,
                ]);
            }
            $created++;
        }

        return $created;
    }
}
