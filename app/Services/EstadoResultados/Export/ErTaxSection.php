<?php

namespace App\Services\EstadoResultados\Export;

use App\Services\EstadoResultados\Taxes\TaxService;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Sección «Impuestos» de las exportaciones del Estado de Resultados (resumen fiscal en PDF y hoja
 * de detalle en Excel). FUENTE ÚNICA: el bloque `taxes` del dataset (TaxService::summary), el
 * mismo que ve la web; aquí no se calcula ninguna cifra, sólo se ordena y se rotula.
 *
 * Sólo consolidado. Una versión aprobada antes del importador no trae el bloque: se indica.
 * El TOTAL pagado nunca se presenta como gasto; sólo el ISR propio reconocido afecta la utilidad.
 */
final class ErTaxSection
{
    /** Título de la hoja / sección. */
    public const TITLE = 'Impuestos';

    /** Descripción para índices. */
    public const DESCRIPTION = 'Pagos fiscales: ISR propio, retenciones, IVA, actualizaciones y recargos';

    /** Aviso para versiones sin bloque fiscal. */
    public const LEGACY_NOTE = 'Esta versión se generó antes del importador de impuestos: no trae detalle fiscal.';

    private const MONEY = '$#,##0.00;[Red]-$#,##0.00;$0.00';

    /**
     * Payload de la sección, o null si no aplica (alcance de sucursal).
     *
     * @param  array  $dataset  dataset resuelto (web/snapshot)
     * @return array<string,mixed>|null
     */
    public function build(array $dataset): ?array
    {
        if (! ($dataset['meta']['scope']['consolidated'] ?? false)) {
            return null;
        }
        if (! array_key_exists('taxes', $dataset) || ! is_array($dataset['taxes'])) {
            return ['legacy' => true, 'note' => self::LEGACY_NOTE];
        }
        $t = $dataset['taxes'];
        $k = $t['kpis'] ?? [];
        $isr = $t['isr'] ?? [];

        return $t + [
            'legacy' => false,
            'summary_rows' => [
                ['key' => 'total_paid', 'label' => 'Total de pagos fiscales', 'amount' => $k['total_paid'] ?? '0.00', 'note' => 'No es gasto del ER'],
                ['key' => 'isr_propio', 'label' => 'ISR propio reconocido', 'amount' => $isr['recognized'] ?? null, 'note' => $isr['label'] ?? 'Pendiente'],
                ['key' => 'retenciones', 'label' => 'Retenciones enteradas (ISR + IVA)', 'amount' => $k['retenciones'] ?? '0.00', 'note' => 'Dinero de terceros: no es gasto ni ISR propio'],
                ['key' => 'iva_propio', 'label' => 'IVA propio por enterar', 'amount' => $k['iva_propio'] ?? '0.00', 'note' => 'Flujo de IVA'],
                ['key' => 'actualizaciones', 'label' => 'Actualizaciones', 'amount' => $k['actualizaciones'] ?? '0.00', 'note' => $t['criterion']['accessories_label'] ?? ''],
                ['key' => 'recargos', 'label' => 'Recargos', 'amount' => $k['recargos'] ?? '0.00', 'note' => $t['criterion']['accessories_label'] ?? ''],
                ['key' => 'doble', 'label' => 'Ya registrado como gasto (no se reconoce otra vez)', 'amount' => $t['double_recognition']['amount'] ?? '0.00', 'note' => ($t['double_recognition']['count'] ?? 0).' renglón(es)'],
            ],
        ];
    }

    /**
     * Escribe la hoja «Impuestos» (Excel).
     *
     * @param  Worksheet  $ws  hoja vacía
     * @param  array  $s  build()
     */
    public static function writeSheet(Worksheet $ws, array $s): void
    {
        foreach (['A' => 2, 'B' => 11, 'C' => 44, 'D' => 26, 'E' => 16, 'F' => 13, 'G' => 16, 'H' => 15, 'I' => 13, 'J' => 13, 'K' => 15, 'L' => 34] as $col => $w) {
            $ws->getColumnDimension($col)->setWidth($w);
        }
        $ws->setShowGridlines(false);
        $ws->setCellValue('B2', 'Impuestos pagados');
        $ws->getStyle('B2')->getFont()->setBold(true)->setSize(16)->getColor()->setRGB('0F766E');
        // Regreso al índice (mismo patrón de navegación que las demás hojas).
        $ws->setCellValue('L2', '‹ Índice');
        $ws->getCell('L2')->getHyperlink()->setUrl("sheet://'Índice'!A1")->setTooltip('Ir al índice');
        $ws->getStyle('L2')->getFont()->setBold(true)->setSize(9)->getColor()->setRGB('0F766E');
        if ($s['legacy'] ?? false) {
            $ws->setCellValue('B4', $s['note']);

            return;
        }
        $crit = $s['criterion'] ?? [];
        $ws->setCellValue('B3', 'Periodo '.($s['period']['start'] ?? '').' a '.($s['period']['end'] ?? '').' (fecha real de pago) · Criterio ISR: '.($crit['isr_label'] ?? '').($crit['approved'] ?? false ? '' : ' · PENDIENTE DE APROBAR'));
        $ws->getStyle('B3')->getFont()->setSize(9)->getColor()->setRGB('64748B');
        $r = 5;
        if (! ($s['has_file'] ?? false)) {
            $ws->setCellValue('B'.$r, 'Sin archivo de impuestos: el ISR queda pendiente (nunca $0.00).');
            $ws->getStyle('B'.$r)->getFont()->setBold(true)->getColor()->setRGB('B45309');

            return;
        }

        // Resumen fiscal.
        $r = self::header($ws, $r, ['B' => 'Resumen fiscal', 'E' => 'Importe', 'F' => 'Nota']);
        foreach ($s['summary_rows'] as $row) {
            $ws->setCellValue('B'.$r, $row['label']);
            $ws->mergeCells("B{$r}:D{$r}");
            self::amount($ws, 'E'.$r, $row['amount']);
            $ws->setCellValue('F'.$r, $row['note']);
            $r++;
        }

        // Por categoría.
        $r = self::header($ws, $r + 1, ['B' => 'Categoría', 'D' => 'Naturaleza', 'E' => 'Renglones', 'F' => 'Impuesto', 'G' => 'Actualización', 'H' => 'Recargos', 'I' => 'Total']);
        foreach ($s['by_category'] as $c) {
            $ws->setCellValue('B'.$r, $c['label']);
            $ws->mergeCells("B{$r}:C{$r}");
            $ws->setCellValue('D'.$r, self::nature($c['nature']));
            $ws->setCellValue('E'.$r, (int) $c['count']);
            foreach (['F' => 'principal', 'G' => 'update', 'H' => 'surcharge', 'I' => 'total'] as $col => $f) {
                self::amount($ws, $col.$r, $c[$f]);
            }
            $r++;
        }
        $ws->setCellValue('B'.$r, 'Total del periodo');
        $ws->setCellValue('E'.$r, (int) $s['totals']['count']);
        foreach (['F' => 'principal', 'G' => 'update', 'H' => 'surcharge', 'I' => 'total'] as $col => $f) {
            self::amount($ws, $col.$r, $s['totals'][$f]);
        }
        $ws->getStyle("B{$r}:I{$r}")->getFont()->setBold(true);
        $r += 2;

        // Detalle.
        $r = self::header($ws, $r, ['B' => 'Fila', 'C' => 'Impuesto', 'D' => 'Categoría', 'E' => 'Fecha de pago', 'F' => 'Mes fiscal', 'G' => 'Impuesto', 'H' => 'Actualización', 'I' => 'Recargos', 'J' => 'Total', 'K' => 'Clasificación', 'L' => 'Bancos / ERP']);
        foreach ($s['rows'] as $row) {
            $ws->setCellValue('B'.$r, $row['source_row']);
            $ws->setCellValue('C'.$r, $row['concept']);
            $ws->setCellValue('D'.$r, $row['category_label']);
            $ws->setCellValue('E'.$r, $row['payment_date']);
            $ws->setCellValue('F'.$r, $row['fiscal_period'] ? $row['fiscal_period'].' ('.$row['fiscal_status'].')' : 'Desconocido');
            foreach (['G' => 'principal', 'H' => 'update', 'I' => 'surcharge', 'J' => 'total'] as $col => $f) {
                self::amount($ws, $col.$r, $row[$f]);
            }
            $ws->setCellValue('K'.$r, match ($row['category_source']) {
                'regla' => 'Regla', 'manual' => 'Manual', default => 'Pendiente'
            });
            $ws->setCellValue('L'.$r, $row['evidence_label'].(isset($row['evidence']['treatment_label']) ? ' · '.$row['evidence']['treatment_label'] : ''));
            $r++;
        }
        if ($s['rows'] === []) {
            $ws->setCellValue('B'.$r++, 'Sin pagos de impuestos con fecha en este periodo.');
        }
        $r++;

        // Diferencias y controles.
        $r = self::header($ws, $r, ['B' => 'Controles y diferencias', 'E' => 'Diferencia', 'F' => 'Estado']);
        foreach ($s['checks'] ?? [] as $c) {
            $ws->setCellValue('B'.$r, $c['label']);
            $ws->mergeCells("B{$r}:D{$r}");
            self::amount($ws, 'E'.$r, $c['difference']);
            $ws->setCellValue('F'.$r, $c['ok'] ? 'Cuadra' : 'Revisar');
            $r++;
        }
        foreach ($s['differences'] ?? [] as $d) {
            $ws->setCellValue('B'.$r, $d['label']);
            $ws->mergeCells("B{$r}:D{$r}");
            self::amount($ws, 'E'.$r, $d['amount']);
            $ws->setCellValue('F'.$r, 'Diferencia');
            $r++;
        }
        $r++;
        foreach (array_filter([TaxService::NOT_EXPENSE_NOTE, $crit['note'] ?? null, 'Actualizaciones y recargos: '.($crit['accessories_label'] ?? '').'. Tolerancia de cuadre por renglón: $'.($crit['tolerance'] ?? '').'.']) as $note) {
            $ws->setCellValue('B'.$r, $note);
            $ws->mergeCells("B{$r}:L{$r}");
            $ws->getStyle('B'.$r)->getFont()->setSize(8)->getColor()->setRGB('64748B');
            $ws->getStyle('B'.$r)->getAlignment()->setWrapText(true);
            $ws->getRowDimension($r)->setRowHeight(24);
            $r++;
        }
        $ws->freezePane('A5');
    }

    /** Naturaleza legible. */
    public static function nature(string $n): string
    {
        return match ($n) {
            'resultado' => 'Afecta utilidad neta',
            'retencion' => 'Retención (no gasto)',
            'iva' => 'Flujo de IVA',
            'accesorio' => 'Accesorio fiscal',
            'otro' => 'Informativo',
            default => 'Por clasificar',
        };
    }

    /** Encabezado de tabla; devuelve la siguiente fila. */
    private static function header(Worksheet $ws, int $r, array $cols): int
    {
        foreach ($cols as $col => $text) {
            $ws->setCellValue($col.$r, $text);
        }
        $last = array_key_last($cols);
        $range = 'B'.$r.':'.$last.$r;
        $ws->getStyle($range)->getFont()->setBold(true)->setSize(9)->getColor()->setRGB('FFFFFF');
        $ws->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('0F766E');
        $ws->getStyle($range)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $ws->getRowDimension($r)->setRowHeight(20);

        return $r + 1;
    }

    /** Importe numérico (o «Pendiente» si es null). */
    private static function amount(Worksheet $ws, string $cell, ?string $v): void
    {
        if ($v === null) {
            $ws->setCellValue($cell, 'Pendiente');
            $ws->getStyle($cell)->getFont()->setBold(true)->getColor()->setRGB('B45309');

            return;
        }
        $ws->setCellValue($cell, (float) $v);
        $ws->getStyle($cell)->getNumberFormat()->setFormatCode(self::MONEY);
    }
}
