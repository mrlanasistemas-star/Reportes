<?php

namespace App\Console\Commands;

use App\Models\EstadoResultados\EstadoResultadosConceptType;
use App\Services\EstadoResultados\Classification\ClassificationService;
use App\Services\EstadoResultados\Classification\ConceptCatalogService;
use App\Services\EstadoResultados\Classification\ConceptTypeService;
use App\Services\EstadoResultados\Control\BulkClassificationService;
use App\Services\EstadoResultados\Support\Treatment as T;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Los pagos a una persona de Dirección General son «Gastos DG · <nombre>», no nómina (22-dic-2026).
 * Cambia lo ya clasificado como nómina corporativa y deja una regla para los que vengan.
 *
 *   php artisan er:persona-dg "Nombre visible" --beneficiario="NOMBRE EN EL BANCO" --importe=2333 --aplicar
 *
 * --importe cubre los pagos de nómina que el banco trae SIN beneficiario.
 */
class ErPersonaDgCommand extends Command
{
    protected $signature = 'er:persona-dg
        {nombre : Nombre que se verá en Gastos DG}
        {--beneficiario= : Texto del beneficiario en el banco}
        {--importe=* : Importes de «PAGO NOM» sin beneficiario que también son de esta persona}
        {--aplicar : Guarda (sin esto sólo es vista previa)}
        {--usuario= : ID del usuario que queda en la bitácora}';

    protected $description = 'Pasa los pagos de una persona de nómina corporativa a Gastos DG con su nombre.';

    public function handle(BulkClassificationService $bulk, ConceptTypeService $types, ClassificationService $classifications): int
    {
        $name = trim((string) $this->argument('nombre'));
        $payee = ConceptCatalogService::normalize((string) $this->option('beneficiario'));
        $amounts = array_map(fn ($a) => (int) round((float) $a * 100), (array) $this->option('importe'));
        if (mb_strlen($name) < 3 || mb_strlen($payee) < 5) {
            $this->error('Escribe el nombre y el --beneficiario.');

            return self::FAILURE;
        }

        $data = $bulk->load();
        $rows = array_values(array_filter($data['rows'], function ($r) use ($payee, $amounts) {
            if ($r['source'] !== 'banco' || $r['direction'] !== 'cargo' || ! in_array($r['treatment'], [T::NOMINA_CORPORATIVA, T::PENDIENTE], true)) {
                return false;
            }
            $who = ConceptCatalogService::normalize((string) $r['beneficiary']);

            return $who !== '' ? str_contains($who, $payee)
                : in_array($r['cents'], $amounts, true) && ConceptCatalogService::normalize((string) $r['concept']) === 'PAGO NOM';
        }));
        $this->table(['Mes', 'Fecha', 'Concepto', 'Beneficiario', 'Importe'], array_map(fn ($r) => [$data['periods'][$r['period_id']]->name, substr((string) $r['movement_date'], 0, 10),
            $r['concept'], $r['beneficiary'] ?: '(sin nombre)', number_format($r['cents'] / 100, 2)], $rows));
        $this->info(count($rows).' pago(s) por $'.number_format(array_sum(array_column($rows, 'cents')) / 100, 2)." → Gastos DG · {$name}");
        if (! $this->option('aplicar')) {
            $this->warn('Vista previa: no se guardó nada. Agrega --aplicar para guardar.');

            return self::SUCCESS;
        }

        $user = $this->option('usuario') !== null ? (int) $this->option('usuario') : null;
        DB::transaction(function () use ($bulk, $types, $classifications, $data, $rows, $name, $payee, $user) {
            $type = EstadoResultadosConceptType::query()->where('name', $name)->first()
                ?? $types->create(['name' => $name, 'kind' => 'gasto', 'treatment' => T::PERSONAL_SOCIOS], $user);
            foreach (collect($rows)->groupBy('period_id') as $periodId => $list) {
                $classifications->classify($data['periods'][$periodId], $list->map(fn ($r) => ['fingerprint' => $r['fingerprint'], 'source' => 'banco', 'current' => $r['treatment']])->all(),
                    T::PERSONAL_SOCIOS, 'Pago a '.$name.': es Gasto DG, no nómina.', $user, null, (int) $type->id);
            }
            // Regla para los que vengan (lo ya clasificado a mano no cambia).
            $bulk->apply($bulk->plan($bulk->parse("beneficiario={$payee} ; cargo ; contiene ; ".T::PERSONAL_SOCIOS." ; {$name}")['lines'], []), $data['periods'], $user);
        });
        $this->info('✓ Guardado. Falta: php artisan er:procesar');

        return self::SUCCESS;
    }
}
