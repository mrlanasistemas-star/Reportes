<?php

namespace App\Services\Pareto;

use App\Services\Radiography\RadiographyStyleHelper as S;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Excel del «Análisis de Pareto»: la MISMA tabla de la pantalla con los filtros,
 * el periodo, el universo, la lectura, el Pareto de pérdidas y la conciliación.
 * Formato de la casa (encabezado verde MR LANA, moneda y porcentajes como en
 * HardDataExcelExporter). Los porcentajes se guardan con precisión completa y
 * solo se MUESTRAN con dos decimales.
 *
 * No recalcula nada: recibe el payload de ParetoService::company()/branch().
 */
class ParetoExcelExporter
{
    private const LAST_COL = 'F';

    public function build(array $payload, ?string $userName = null): Spreadsheet
    {
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('MR LANA · Reportes')
            ->setTitle('Análisis de Pareto · '.$payload['indicator']['label'].' · '.$payload['period']['name']);

        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Pareto');
        $this->fill($sheet, $payload, $userName);

        return $book;
    }

    private function fill(Worksheet $sheet, array $payload, ?string $userName): void
    {
        $pareto = $payload['pareto'];
        $isBranch = $payload['level'] === 'sucursal';
        $unitLabel = $isBranch ? 'COLABORADOR' : 'SUCURSAL';
        $valueFormat = $payload['indicator']['unit'] === 'money' ? S::CURRENCY : S::INTEGER;
        $period = $payload['period']['name'].($payload['period']['range'] ? ' ('.$payload['period']['range'].')' : '');

        $sheet->setCellValue('A1', 'Análisis de Pareto · '.$payload['indicator']['label']);
        $sheet->mergeCells('A1:'.self::LAST_COL.'1');
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 14, 'color' => ['argb' => S::FG_WHITE]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => S::BG_PRIMARY_DARK]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(26);

        // ── Filtros y contexto ─────────────────────────────────────────────
        $meta = array_filter([
            ['Nivel', $isBranch ? 'Sucursal (por colaborador)' : 'Empresa (por sucursal)'],
            $isBranch ? ['Sucursal', $payload['branch']['label'] ?? ''] : null,
            ['Indicador', $payload['indicator']['label'].($payload['note'] ? ' — '.$payload['note'] : '')],
            ['Unidad', $payload['indicator']['unit_label']],
            ['Periodo', $period],
            ['Universo', $payload['universe']['label'] ?? ''],
            ['Alcance', $payload['scope']['label'] ?? ''],
            ['Fuente', $payload['source'] ?? ''],
            ['Cifras calculadas', $this->date($payload['calculated_at'] ?? null)],
            ['Generado', $this->date($payload['generated_at'] ?? null).($userName ? " por {$userName}" : '')],
            ['Lectura', $pareto['reading']],
            ['Nota', 'Los porcentajes de concentración son descriptivos: no son una evaluación de desempeño, una meta comercial ni un esquema de comisiones.'],
        ]);

        $row = 3;
        foreach ($meta as [$label, $value]) {
            $sheet->setCellValue("A{$row}", $label);
            $sheet->setCellValue("B{$row}", (string) $value);
            $sheet->mergeCells("B{$row}:".self::LAST_COL."{$row}");
            $sheet->getStyle("A{$row}")->getFont()->setBold(true);
            $sheet->getStyle("B{$row}")->getAlignment()->setWrapText(true);
            $row++;
        }

        // ── Resumen ejecutivo ──────────────────────────────────────────────
        $row++;
        if ($pareto['no_base']) {
            $sheet->setCellValue("A{$row}", 'Sin base para calcular la concentración');
            $sheet->getStyle("A{$row}")->getFont()->setBold(true)->getColor()->setARGB(S::FG_RED);
            $row += 2;
        } else {
            $summary = [
                ['Total (base positiva)', $pareto['total'], $valueFormat],
                ['Categorías', count($pareto['items']), S::INTEGER],
                ['Grupo que alcanza el 80 %', $pareto['group']['count'], S::INTEGER],
                ['% de las categorías en el grupo', $pareto['group']['categories_pct'], S::PERCENT],
                ['Valor del grupo', $pareto['group']['value'], $valueFormat],
                ['% acumulado real del grupo', $pareto['group']['value_pct'], S::PERCENT],
                ['Resto: categorías', $pareto['rest']['count'], S::INTEGER],
                ['Resto: valor', $pareto['rest']['value'], $valueFormat],
                ['Resto: % del total', $pareto['rest']['value_pct'], S::PERCENT],
            ];
            foreach ($summary as [$label, $value, $format]) {
                $sheet->setCellValue("A{$row}", $label);
                $sheet->setCellValue("C{$row}", $value);
                $sheet->getStyle("C{$row}")->getNumberFormat()->setFormatCode($format);
                $sheet->getStyle("A{$row}")->getFont()->setBold(true);
                $row++;
            }
            $row++;
        }

        // ── Tabla de Pareto ────────────────────────────────────────────────
        $row = $this->table($sheet, $row, $unitLabel, $pareto['items'], $pareto['cut_position'], $valueFormat, 'Corte del 80 %');

        // ── Pareto de pérdidas / valores negativos ─────────────────────────
        if ($pareto['losses'] !== []) {
            $row++;
            $sheet->setCellValue("A{$row}", $payload['indicator']['negative_label'].' (participación sobre el total negativo)');
            $sheet->getStyle("A{$row}")->getFont()->setBold(true);
            $row++;
            $lossCut = null;
            foreach ($pareto['losses'] as $loss) {
                if (! $loss['in_group']) {
                    break;
                }
                $lossCut = $loss['position'];
            }
            $row = $this->table($sheet, $row, $unitLabel, $pareto['losses'], $lossCut, $valueFormat, 'Corte del 80 %');
        }

        // ── Conciliación ───────────────────────────────────────────────────
        $row++;
        $sheet->setCellValue("A{$row}", 'Conciliación');
        $sheet->getStyle("A{$row}")->getFont()->setBold(true);
        $row++;
        $rec = $pareto['reconciliation'];
        $lines = [
            ['Σ valores positivos', $rec['positive'], $valueFormat],
            ['Σ valores negativos', $rec['negative'], $valueFormat],
            ['Neto', $rec['net'], $valueFormat],
            ['Categorías con valor cero', $rec['zero_count'], S::INTEGER],
        ];
        if ($payload['unassigned']) {
            $u = $payload['unassigned'];
            $lines[] = [$u['label'].($u['count'] ? " ({$u['count']} registros)" : ''), $u['value'], $valueFormat, $u['note']];
        }
        if ($payload['official_total'] !== null) {
            $lines[] = [$isBranch ? 'Cifra oficial de la sucursal' : 'Total oficial del reporte', $payload['official_total'], $valueFormat];
        }
        foreach ($lines as $line) {
            [$label, $value, $format] = $line;
            $sheet->setCellValue("A{$row}", $label);
            $sheet->setCellValue("C{$row}", $value);
            $sheet->getStyle("C{$row}")->getNumberFormat()->setFormatCode($format);
            if (isset($line[3])) {
                $sheet->setCellValue("D{$row}", $line[3]);
                $sheet->mergeCells("D{$row}:".self::LAST_COL."{$row}");
                $sheet->getStyle("D{$row}")->getAlignment()->setWrapText(true);
            }
            $row++;
        }

        $sheet->getColumnDimension('A')->setWidth(30);
        $sheet->getColumnDimension('B')->setWidth(40);
        foreach (['C', 'D', 'E', 'F'] as $col) {
            $sheet->getColumnDimension($col)->setWidth(18);
        }
    }

    /**
     * Encabezado verde + filas; el grupo hasta el corte en verde claro y la fila
     * del corte marcada. Devuelve la siguiente fila libre.
     *
     * @param  list<array>  $items
     */
    private function table(Worksheet $sheet, int $row, string $unitLabel, array $items, ?int $cut, string $valueFormat, string $cutLabel): int
    {
        $headers = ['POSICIÓN', $unitLabel, 'VALOR', 'PARTICIPACIÓN %', 'ACUMULADO %', 'MARCA DE CORTE'];
        $sheet->fromArray($headers, null, "A{$row}");
        $sheet->getStyle("A{$row}:".self::LAST_COL."{$row}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['argb' => S::FG_WHITE]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => S::BG_PRIMARY_DARK]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $first = $row;
        $row++;

        if ($items === []) {
            $sheet->setCellValue("A{$row}", 'Sin categorías con valor en este universo.');

            return $row + 1;
        }

        foreach ($items as $item) {
            $sheet->fromArray([
                $item['position'],
                $item['label'],
                $item['value'],
                $item['share'],
                $item['cumulative'],
                $item['position'] === $cut ? $cutLabel : ($item['in_group'] ? 'Grupo 80 %' : ''),
            ], null, "A{$row}", true);
            $sheet->getStyle("C{$row}")->getNumberFormat()->setFormatCode($valueFormat);
            $sheet->getStyle("D{$row}:E{$row}")->getNumberFormat()->setFormatCode(S::PERCENT);
            if ($item['in_group']) {
                $sheet->getStyle("A{$row}:".self::LAST_COL."{$row}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(S::BG_POSITIVE);
            }
            if ($item['position'] === $cut) {
                $sheet->getStyle("A{$row}:".self::LAST_COL."{$row}")->applyFromArray([
                    'font' => ['bold' => true],
                    'borders' => ['bottom' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['argb' => S::BG_PRIMARY_DARK]]],
                ]);
            }
            if ($item['value'] < 0) {
                $sheet->getStyle("C{$row}")->getFont()->getColor()->setARGB(S::FG_RED);
            }
            $row++;
        }

        $sheet->getStyle("A{$first}:".self::LAST_COL.($row - 1))->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB(S::BORDER_LT);

        return $row;
    }

    private function date(?string $iso): string
    {
        if (! $iso) {
            return '—';
        }

        try {
            return Carbon::parse($iso)->timezone(config('app.timezone'))->format('d/m/Y H:i');
        } catch (\Throwable) {
            return $iso;
        }
    }
}
