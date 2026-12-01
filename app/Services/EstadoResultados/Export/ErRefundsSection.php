<?php

namespace App\Services\EstadoResultados\Export;

use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Sección «Conciliación de devoluciones» de las exportaciones (Excel y PDF) del ER (01-dic-2026).
 * FUENTE ÚNICA: `conciliation.devoluciones` del dataset (RefundConciliation, el mismo que la web);
 * aquí NO se calcula ninguna cifra, sólo se ordena y se rotula. Las cuentas van enmascaradas.
 * Un dataset sin la clave (aprobado antes del 01-dic-2026) no trae la sección: build() = null.
 */
final class ErRefundsSection
{
    public const TITLE = 'Devoluciones';

    public const HEADING = 'Conciliación de devoluciones';

    public const DESCRIPTION = 'Devoluciones de requisiciones: aplicadas, ya en ERP y en revisión';

    public const RULE = 'Una devolución de requisición nunca es ingreso: si el ERP ya la descontó queda conciliada e informativa (ajuste $0); si el ERP registró el gasto bruto, lo reduce UNA sola vez en el ER (sin tocar Radiografía). Lo ambiguo queda en revisión y no suma.';

    /**
     * Payload de la sección o null si el dataset no la trae o no hay devoluciones.
     *
     * @param  array  $dataset  dataset resuelto (ya redactado)
     * @return array<string,mixed>|null
     */
    public static function build(array $dataset): ?array
    {
        $dev = $dataset['conciliation']['devoluciones'] ?? null;
        if (! is_array($dev) || (int) ($dev['totals']['identificadas']['count'] ?? 0) === 0) {
            return null;
        }

        return [
            'title' => self::HEADING,
            'rule' => self::RULE,
            'totals' => [
                ['label' => 'Identificadas', 'count' => $dev['totals']['identificadas']['count'], 'amount' => $dev['totals']['identificadas']['amount']],
                ['label' => 'Aplicadas (reducen gasto)', 'count' => $dev['totals']['aplicadas']['count'], 'amount' => $dev['totals']['aplicadas']['amount']],
                ['label' => 'Ya consideradas en ERP (informativas)', 'count' => $dev['totals']['en_erp']['count'], 'amount' => $dev['totals']['en_erp']['amount']],
                ['label' => 'En revisión (no suman)', 'count' => $dev['totals']['ambiguas']['count'], 'amount' => $dev['totals']['ambiguas']['amount']],
                ['label' => 'Fuera del ER', 'count' => $dev['totals']['fuera']['count'], 'amount' => $dev['totals']['fuera']['amount']],
            ],
            'reduccion' => $dev['reduccion'],
            'cuadre' => $dev['cuadre'],
            'rows' => array_map(fn ($r) => $r + ['account_masked' => ErFormat::mask((string) ($r['account'] ?? ''))], $dev['rows']),
        ];
    }

    /**
     * Hoja «Devoluciones»: totales, cuadre por requisición (bruto − no consideradas = neto) y detalle.
     *
     * @param  Worksheet  $ws  hoja vacía
     * @param  array  $s  payload de build()
     */
    public static function writeSheet(Worksheet $ws, array $s): void
    {
        foreach (['A' => 2, 'B' => 11, 'C' => 16, 'D' => 14, 'E' => 18, 'F' => 14, 'G' => 18, 'H' => 26, 'I' => 14, 'J' => 14, 'K' => 14, 'L' => 60] as $col => $w) {
            $ws->getColumnDimension($col)->setWidth($w);
        }
        $ws->setShowGridlines(false);
        $ws->setCellValue('L1', '←  Índice');
        $ws->getCell('L1')->getHyperlink()->setUrl("sheet://'Índice'!A1")->setTooltip('Volver al índice');
        $ws->getStyle('L1')->getFont()->setBold(true)->setSize(9)->getColor()->setRGB('0F766E');
        $ws->getStyle('L1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $ws->setCellValue('B2', self::HEADING);
        $ws->getStyle('B2')->getFont()->setBold(true)->setSize(16)->getColor()->setRGB('0F766E');
        $ws->setCellValue('B3', self::RULE);
        $ws->mergeCells('B3:L3');
        $ws->getStyle('B3')->getAlignment()->setWrapText(true);
        $ws->getRowDimension(3)->setRowHeight(30);
        $ws->getStyle('B3')->getFont()->setSize(9)->getColor()->setRGB('64748B');

        $r = self::header($ws, 5, ['B' => 'Devoluciones', 'E' => 'Movimientos', 'F' => 'Importe']);
        foreach ($s['totals'] as $t) {
            $ws->setCellValue('B'.$r, $t['label']);
            $ws->mergeCells("B{$r}:D{$r}");
            $ws->setCellValue('E'.$r, (int) $t['count']);
            self::amount($ws, 'F'.$r, $t['amount']);
            $r++;
        }

        $c = $s['cuadre'];
        $r = self::header($ws, $r + 1, ['B' => 'Folio', 'C' => 'Sucursal', 'D' => 'Devoluciones', 'E' => 'Gasto ERP bruto', 'F' => 'Aplicado antes', 'G' => 'Aplicadas aquí', 'H' => 'Ya en ERP', 'I' => 'Gasto neto', 'J' => 'Cuadra']);
        foreach ($c['rows'] as $row) {
            $ws->setCellValue('B'.$r, $row['folio']);
            $ws->setCellValue('C'.$r, $row['branch']);
            $ws->setCellValue('D'.$r, (int) $row['devoluciones']);
            foreach (['E' => 'gasto_bruto', 'F' => 'aplicado_otros_periodos', 'G' => 'aplicadas', 'H' => 'ya_en_erp', 'I' => 'gasto_neto'] as $col => $f) {
                self::amount($ws, $col.$r, $row[$f]);
            }
            $ws->setCellValue('J'.$r, $row['ok'] ? 'Sí' : 'No');
            $r++;
        }
        $ws->setCellValue('B'.$r, 'Cuadre: gasto bruto − devoluciones no consideradas = neto');
        $ws->mergeCells("B{$r}:D{$r}");
        self::amount($ws, 'E'.$r, $c['gasto_bruto']);
        self::amount($ws, 'G'.$r, $c['devoluciones_no_consideradas']);
        self::amount($ws, 'I'.$r, $c['gasto_neto']);
        $ws->setCellValue('J'.$r, $c['ok'] ? 'Sí' : 'No');
        $ws->getStyle("B{$r}:J{$r}")->getFont()->setBold(true);
        $r += 2;

        $r = self::header($ws, $r, ['B' => 'Fecha', 'C' => 'Cuenta', 'D' => 'Folio', 'E' => 'Sucursal', 'F' => 'Importe', 'G' => 'Estado', 'H' => 'Escenario', 'I' => 'Reduce', 'J' => 'Gasto ERP', 'K' => 'Ajuste ERP', 'L' => 'Dato que falta / motivo']);
        foreach ($s['rows'] as $row) {
            $ws->setCellValue('B'.$r, $row['date']);
            $ws->setCellValue('C'.$r, trim($row['account_masked'].' · fila '.$row['source_row']));
            $ws->setCellValue('D'.$r, $row['folio']);
            $ws->setCellValue('E'.$r, $row['branch']);
            self::amount($ws, 'F'.$r, $row['amount']);
            $ws->setCellValue('G'.$r, $row['state_label']);
            $ws->setCellValue('H'.$r, $row['scenario_label']);
            self::amount($ws, 'I'.$r, $row['reduces']);
            self::amount($ws, 'J'.$r, $row['gasto_erp']);
            self::amount($ws, 'K'.$r, $row['ajuste_neto']);
            $ws->setCellValue('L'.$r, $row['missing'] ?? '');
            $ws->getStyle('L'.$r)->getAlignment()->setWrapText(true);
            $r++;
        }
    }

    /** Fila de encabezado con relleno; devuelve la fila siguiente. */
    private static function header(Worksheet $ws, int $r, array $cols): int
    {
        foreach ($cols as $col => $label) {
            $ws->setCellValue($col.$r, $label);
        }
        $last = array_key_last($cols);
        $ws->getStyle("B{$r}:{$last}{$r}")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $ws->getStyle("B{$r}:{$last}{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('0F766E');

        return $r + 1;
    }

    /** Importe numérico con formato de moneda (vacío si no hay dato). */
    private static function amount(Worksheet $ws, string $cell, mixed $value): void
    {
        if ($value === null || $value === '') {
            return;
        }
        $ws->setCellValue($cell, (float) $value);
        $ws->getStyle($cell)->getNumberFormat()->setFormatCode('"$"#,##0.00;-"$"#,##0.00');
    }
}
