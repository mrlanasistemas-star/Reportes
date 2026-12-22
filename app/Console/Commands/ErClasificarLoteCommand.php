<?php

namespace App\Console\Commands;

use App\Services\EstadoResultados\Control\BulkClassificationService;
use App\Services\EstadoResultados\Support\Treatment;
use Illuminate\Console\Command;

/**
 * Clasifica muchos conceptos de un golpe en todos los meses. Sin --aplicar sólo muestra qué haría.
 *
 *   php artisan er:clasificar-lote lote.txt
 *   php artisan er:clasificar-lote lote.txt --aplicar
 *
 * Cada línea: TEXTO ; cargo|abono|cualquiera ; contiene|empieza|exacto ; tratamiento ; Nombre ; ámbito
 * TEXTO se busca en el concepto; también beneficiario=TEXTO u observaciones=TEXTO.
 * Ámbito opcional: todos (regla para lo actual y lo que venga) | corporativo | sucursal | sin_sucursal (sólo lo pendiente hoy).
 */
class ErClasificarLoteCommand extends Command
{
    protected $signature = 'er:clasificar-lote
        {archivo : Archivo de texto con el lote (o - para leer de la entrada estándar)}
        {--period=* : ID(s) de periodo para la vista previa y lo manual; sin esto, todos los no aprobados}
        {--aplicar : Guarda las reglas y clasificaciones (sin esto sólo es vista previa)}
        {--usuario= : ID del usuario que queda en la bitácora}';

    protected $description = 'Clasifica por lote los pendientes del Estado de Resultados (vista previa; --aplicar para guardar).';

    public function handle(BulkClassificationService $bulk): int
    {
        $file = (string) $this->argument('archivo');
        $content = $file === '-' ? stream_get_contents(STDIN) : (is_file($file) ? file_get_contents($file) : false);
        if ($content === false) {
            $this->error('No se pudo leer el archivo: '.$file);

            return self::FAILURE;
        }
        $parsed = $bulk->parse($content);
        foreach ($parsed['errors'] as $e) {
            $this->error($e);
        }
        if ($parsed['errors'] !== [] || $parsed['lines'] === []) {
            $this->error('No se guardó nada: corrige el lote.');

            return self::FAILURE;
        }

        $data = $bulk->load(array_map('intval', (array) $this->option('period')));
        $before = count(array_filter($data['rows'], fn ($r) => $r['treatment'] === Treatment::PENDIENTE));
        $plan = $bulk->plan($parsed['lines'], $data['rows']);

        $this->table(['Texto', 'Ámbito', 'Va a', 'Pendientes', 'Importe', 'Cambia ya clasificados', 'No se tocan', 'Regla'], array_map(fn ($l) => [
            ($l['field'] === 'concept' ? '' : ($l['field'] === 'beneficiary' ? 'beneficiario=' : 'observaciones=')).$l['text'].' ('.$l['direction'].', '.$l['mode'].')', $l['scope'], Treatment::label($l['treatment']), $l['pending'], number_format($l['cents'] / 100, 2),
            implode(', ', array_map(fn ($t, $n) => $n.' de '.Treatment::label((string) $t), array_keys($l['reclassified']), $l['reclassified'])) ?: '—',
            $l['blocked'] ?: '—',
            $l['scope'] !== 'todos' ? 'manual' : ($l['exists'] === null ? 'nueva' : ($l['exists']['same'] ? 'ya existe' : 'se actualiza (era '.Treatment::label($l['exists']['treatment']).')')),
        ], $plan));
        $solved = array_sum(array_column($plan, 'pending'));
        $this->info("Pendientes: {$before} → ".($before - $solved)." (se resuelven {$solved}).");

        if (! $this->option('aplicar')) {
            $this->warn('Vista previa: no se guardó nada. Agrega --aplicar para guardar.');

            return self::SUCCESS;
        }
        $done = $bulk->apply($plan, $data['periods'], $this->option('usuario') !== null ? (int) $this->option('usuario') : null);
        $this->info("✓ {$done['rules']} regla(s) guardadas y {$done['manual']} movimiento(s) clasificados a mano.");
        $this->line('Falta aplicarlas a los movimientos: php artisan er:procesar');

        return self::SUCCESS;
    }
}
