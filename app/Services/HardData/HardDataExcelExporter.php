<?php

namespace App\Services\HardData;

use App\Services\Radiography\RadiographyStyleHelper as S;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Excel del módulo «Rentabilidad individual». Reutiliza el formato del «Excel de
 * colaboradores» del reporte mensual (EmployeesHistoricoExportService: mismos
 * encabezados en mayúsculas, verde MR LANA, moneda y ACTIVO/BAJA coloreado),
 * pero con EXACTAMENTE las filas que se ven en pantalla: mismo periodo, mismas
 * sucursales oficiales y sin quienes no trabajaron el periodo.
 *
 * No recalcula nada: recibe las filas ligeras de HardDataService::dataset().
 */
class HardDataExcelExporter
{
    /** Con más filas que esto no se incrustan fotos (el archivo se volvería muy pesado). */
    private const MAX_PHOTOS = 300;

    public function __construct(private readonly HardDataService $service) {}

    private const CURRENCY_HEADERS = [
        'COLOCACIÓN', 'RECUPERACIÓN', 'VALOR CARTERA', 'CARTERA VENCIDA', 'NÓMINA / CAPITAL HUMANO',
        'OPEX', 'UTILIDAD BRUTA', 'GASTO TOTAL', 'EBITDA', 'MONTO',
    ];

    private const PERCENT_HEADERS = ['MORA %', 'MARGEN EBITDA %'];

    /**
     * @param  array  $dataset  HardDataService::dataset() (ya filtrado a las filas a exportar)
     */
    public function build(array $dataset): Spreadsheet
    {
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('MR LANA · Reportes')->setTitle('Rentabilidad individual · '.$dataset['period']['name']);

        $this->mainSheet($book->getActiveSheet(), $dataset);
        $this->groupSheet($book->createSheet(), 'Por sucursal', 'SUCURSAL', $dataset, fn ($r) => $r['branch'] ?? 'Sin sucursal');
        $this->groupSheet($book->createSheet(), 'Por puesto', 'PUESTO', $dataset, fn ($r) => $r['position'] ?? 'Sin puesto');
        $this->detailSheet($book->createSheet(), 'Detalle de Gastos', ['COLABORADOR', 'SUCURSAL', 'CATEGORÍA', 'CONCEPTO', 'MONTO'], $dataset['rows'],
            fn (array $r) => array_map(fn ($i) => [$r['name'], $r['branch'], $i['category'], $i['concept'], (float) $i['amount']], $r['opex_items'] ?? []));
        $this->detailSheet($book->createSheet(), 'Colocación por producto', ['COLABORADOR', 'SUCURSAL', 'PRODUCTO', 'OPERACIONES', 'MONTO'], $dataset['rows'],
            fn (array $r) => array_map(fn ($i) => [$r['name'], $r['branch'], $i['product'] ?? 'Sin producto', (int) $i['operations'], (float) $i['amount']], $r['placement_by_product'] ?? []));
        $this->detailSheet($book->createSheet(), 'Nómina por concepto', ['COLABORADOR', 'SUCURSAL', 'CONCEPTO', 'MONTO'], $dataset['rows'],
            fn (array $r) => collect($r['payroll_concepts'] ?? [])->filter(fn ($v) => (float) $v != 0.0)
                ->map(fn ($v, $k) => [$r['name'], $r['branch'], HardDataLabels::payroll($k), (float) $v])->values()->all());

        $book->setActiveSheetIndex(0);

        return $book;
    }

    private function mainSheet(Worksheet $sheet, array $dataset): void
    {
        $sheet->setTitle('Rentabilidad individual');
        $headers = [
            'PERIODO', 'SUCURSAL', 'RUTAS', 'NOMBRE COLABORADOR', 'PUESTO', 'CATEGORÍA', 'ESTADO ACTIVO/BAJA',
            'COLOCACIÓN', 'OPERACIONES', 'RECUPERACIÓN', 'VALOR CARTERA', 'CARTERA VENCIDA', 'MORA %',
            'NÓMINA / CAPITAL HUMANO', 'OPEX', 'UTILIDAD BRUTA', 'GASTO TOTAL', 'EBITDA', 'MARGEN EBITDA %',
            'PUESTO Y SUCURSAL SEGÚN',
            // 09-dic-2026 — datos de People; al final para no mover las columnas de siempre.
            'FECHA DE ALTA', 'ANTIGÜEDAD', 'TELÉFONO', 'CORREO', 'FOTO',
        ];
        $period = $dataset['period']['name'].($dataset['period']['range'] ? ' ('.$dataset['period']['range'].')' : '');

        $rows = array_map(fn (array $r) => [
            $period, $r['branch'] ?? 'Sin sucursal', implode(', ', $r['routes'] ?? []), $r['name'], $r['position'] ?? 'Sin puesto', mb_strtoupper((string) ($r['category_label'] ?? $r['category'])),
            mb_strtoupper((string) ($r['status'] ?? 'ACTIVO')) === 'BAJA' ? 'BAJA' : 'ACTIVO',
            (float) $r['placement'], (int) $r['operations'], (float) $r['recovery'], (float) $r['portfolio'], (float) $r['overdue'],
            $r['mora_pct'] === null ? null : (float) $r['mora_pct'],
            (float) $r['payroll'], (float) $r['opex'], (float) $r['income_base'], (float) $r['total_expenses'], (float) $r['ebitda'],
            $r['margin_pct'] === null ? null : (float) $r['margin_pct'],
            empty($r['people']) ? 'REPORTERÍA' : 'PEOPLE',
            $r['hire_date'] ?? null, $r['seniority']['label'] ?? null, $r['phone'] ?? null, $r['email'] ?? null, null,
        ], $dataset['rows']);

        $last = $this->table($sheet, $headers, $rows);
        if ($rows === []) {
            return;
        }

        // Fila de totales (fórmulas: siguen al usuario si filtra/edita en Excel).
        $t = $last + 1;
        $sheet->setCellValue("A{$t}", 'TOTAL');
        foreach (['H', 'I', 'J', 'K', 'L', 'N', 'O', 'P', 'Q', 'R'] as $col) {
            $sheet->setCellValue("{$col}{$t}", "=SUM({$col}2:{$col}{$last})");
        }
        $sheet->setCellValue("M{$t}", "=IF(K{$t}=0,0,L{$t}/K{$t}*100)");
        $sheet->setCellValue("S{$t}", "=IF(P{$t}=0,0,R{$t}/P{$t}*100)");
        $this->formatRow($sheet, $headers, $t);
        $sheet->getStyle("A{$t}:Y{$t}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => S::BG_LIGHT_BLUE]],
            'borders' => ['top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['argb' => S::BG_PRIMARY_DARK]]],
        ]);

        // ACTIVO/BAJA coloreado como en el Excel de colaboradores.
        for ($i = 2; $i <= $last; $i++) {
            $isActive = $sheet->getCell("G{$i}")->getValue() === 'ACTIVO';
            $sheet->getStyle("G{$i}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $isActive ? S::BG_POSITIVE : S::BG_ALERT_RED]],
                'font' => ['bold' => true],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ]);
            if ((float) $sheet->getCell("R{$i}")->getValue() < 0) {
                $sheet->getStyle("R{$i}")->getFont()->getColor()->setARGB(S::FG_RED);
            }
        }
        // El teléfono es texto (conserva ceros y no se muestra en notación científica).
        for ($i = 2; $i <= $last; $i++) {
            if (($phone = $sheet->getCell("W{$i}")->getValue()) !== null) {
                $sheet->setCellValueExplicit("W{$i}", (string) $phone, DataType::TYPE_STRING);
            }
        }
        $sheet->setAutoFilter("A1:X{$last}");
        $this->photos($sheet, $dataset['rows']);
    }

    /** Foto de cada colaborador (si People la tiene) en la columna Y, dentro de su fila. */
    private function photos(Worksheet $sheet, array $rows): void
    {
        if (count($rows) > self::MAX_PHOTOS) {
            return;
        }

        $any = false;
        foreach (array_values($rows) as $i => $row) {
            try {
                $file = $this->service->photoFile($row);
                if ($file === null || @getimagesize($file['path']) === false) {
                    continue;
                }

                $drawing = new Drawing;
                $drawing->setName('Foto '.$row['name']);
                $drawing->setPath($file['path'], false);
                $drawing->setResizeProportional(true);
                $drawing->setHeight(56);
                $drawing->setCoordinates('Y'.($i + 2));
                $drawing->setOffsetX(4);
                $drawing->setOffsetY(3);
                $drawing->setWorksheet($sheet);
                $sheet->getRowDimension($i + 2)->setRowHeight(48);
                $any = true;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        if ($any) {
            $sheet->getColumnDimension('Y')->setAutoSize(false)->setWidth(11);
        }
    }

    /** Resumen agrupado (por sucursal o por puesto), ordenado por EBITDA. */
    private function groupSheet(Worksheet $sheet, string $title, string $label, array $dataset, callable $key): void
    {
        $sheet->setTitle($title);
        $headers = [$label, 'COLABORADORES', 'COLOCACIÓN', 'RECUPERACIÓN', 'VALOR CARTERA', 'CARTERA VENCIDA', 'MORA %', 'NÓMINA / CAPITAL HUMANO', 'OPEX', 'EBITDA', 'MARGEN EBITDA %'];
        $rows = collect($dataset['rows'])->groupBy($key)->map(function ($g, $branch) {
            $portfolio = $g->sum('portfolio');
            $income = $g->sum('income_base');

            return [
                $branch, $g->count(), $g->sum('placement'), $g->sum('recovery'), $portfolio, $g->sum('overdue'),
                $portfolio > 0 ? round($g->sum('overdue') / $portfolio * 100, 2) : 0.0,
                $g->sum('payroll'), $g->sum('opex'), $g->sum('ebitda'),
                $income > 0 ? round($g->sum('ebitda') / $income * 100, 2) : 0.0,
            ];
        })->sortByDesc(fn ($r) => $r[9])->values()->all();

        $this->table($sheet, $headers, $rows);
    }

    /**
     * @param  callable(array): list<list<mixed>>  $map
     */
    private function detailSheet(Worksheet $sheet, string $title, array $headers, array $source, callable $map): void
    {
        $sheet->setTitle($title);
        $rows = [];
        foreach ($source as $r) {
            array_push($rows, ...$map($r));
        }
        $this->table($sheet, $headers, $rows);
    }

    /** Encabezado verde + filas con formato; devuelve la última fila con datos. */
    private function table(Worksheet $sheet, array $headers, array $rows): int
    {
        $lastCol = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->fromArray($headers, null, 'A1');
        $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['argb' => S::FG_WHITE]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => S::BG_PRIMARY_DARK]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(30);
        $sheet->freezePane('A2');

        if ($rows === []) {
            $sheet->setCellValue('A2', 'Sin registros para esta selección.');

            return 2;
        }

        $sheet->fromArray($rows, null, 'A2', true);
        $last = count($rows) + 1;
        foreach (range(2, $last) as $i) {
            $this->formatRow($sheet, $headers, $i);
            if ($i % 2 === 1) {
                $sheet->getStyle("A{$i}:{$lastCol}{$i}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(S::BG_GRAY);
            }
        }
        $sheet->getStyle("A1:{$lastCol}{$last}")->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB(S::BORDER_LT);

        foreach (range(1, count($headers)) as $c) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setAutoSize(true);
        }

        return $last;
    }

    private function formatRow(Worksheet $sheet, array $headers, int $row): void
    {
        foreach ($headers as $i => $header) {
            $col = Coordinate::stringFromColumnIndex($i + 1);
            $format = match (true) {
                in_array($header, self::CURRENCY_HEADERS, true) => S::CURRENCY,
                in_array($header, self::PERCENT_HEADERS, true) => S::PERCENT,
                in_array($header, ['OPERACIONES', 'COLABORADORES'], true) => S::INTEGER,
                default => null,
            };
            if ($format) {
                $sheet->getStyle("{$col}{$row}")->getNumberFormat()->setFormatCode($format);
            }
        }
    }
}
