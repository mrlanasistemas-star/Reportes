<?php

namespace App\Services\MesaControl;

use App\Services\Radiography\RadiographyStyleHelper as S;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Excel de Mesa de Control generado en Reportes con lo que entrega la API de
 * Chat Manager (no recalcula nada): resumen, comparativo entre analistas (panel
 * de Gerencia), detalle diario, Pareto, solicitudes procesadas y hallazgos.
 *
 * Mismo formato que los demás Excel del sistema (encabezado verde MR LANA,
 * moneda, porcentajes con 2 decimales). Un indicador sin valor se escribe
 * «No aplica» o «No disponible», nunca 0.
 */
class MesaControlExcelExporter
{
    private const CURRENCY = ['Monto autorizado', 'Ticket promedio', 'Monto'];

    private const PERCENT = ['Cumplimiento %', 'SLA de cierres %', 'FPY %', 'Participación %', 'Acumulado %'];

    private const DECIMAL = ['Productividad (sol/h)', 'Horas netas', 'Lead time (min)', 'Cola (min)', 'Atención activa (min)'];

    /**
     * @param  array<string, mixed>  $board  TeamBoard o AnalystBoard.
     * @param  list<array<string, mixed>>  $requests  DetailRow de las solicitudes procesadas.
     * @param  array<string, string>  $filters  Filtros aplicados, ya en texto («Sucursal» => «TULANCINGO»).
     */
    public function build(array $board, array $requests, array $filters, bool $requestsTruncated = false): Spreadsheet
    {
        $isTeam = ! isset($board['analyst']);
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('MR LANA · Reportes')
            ->setTitle('Mesa de Control · '.($isTeam ? 'Panel de Gerencia' : $board['analyst']['name']).' · '.($board['period']['label'] ?? ''));

        $this->summarySheet($book->getActiveSheet(), $board, $filters, $isTeam);
        if ($isTeam) {
            $this->comparisonSheet($book->createSheet(), $board);
        }
        $this->daysSheet($book->createSheet(), $board['days'] ?? []);
        if ($isTeam && ! empty($board['pareto']['items'])) {
            $this->paretoSheet($book->createSheet(), $board['pareto']);
        }
        $this->requestsSheet($book->createSheet(), $requests, $requestsTruncated);
        $this->findingsSheet($book->createSheet(), $board['findings'] ?? []);

        $book->setActiveSheetIndex(0);

        return $book;
    }

    /** Texto de un Metric nulo; valor numérico si existe. */
    public static function metric(?array $metric): float|string
    {
        if (! is_array($metric) || $metric['value'] === null) {
            return ($metric['reason'] ?? null) === 'not_applicable' ? 'No aplica' : 'No disponible';
        }

        return (float) $metric['value'];
    }

    private function summarySheet(Worksheet $sheet, array $board, array $filters, bool $isTeam): void
    {
        $sheet->setTitle('Resumen');
        $period = $board['period'] ?? [];
        $r = $board['results'] ?? [];
        $goal = $board['goal'] ?? [];
        $times = $board['times'] ?? [];
        $quality = $board['quality'] ?? [];
        $flow = $board['flow'] ?? [];

        $sheet->setCellValue('A1', 'Mesa de Control · '.($isTeam ? 'Panel de Gerencia' : 'Tablero de '.$board['analyst']['name']));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14)->getColor()->setARGB(S::BG_PRIMARY_DARK);
        $meta = [
            ['Periodo', ($period['label'] ?? '').(! empty($period['open']) ? ' (en curso)' : '')],
            ['Del', $period['from'] ?? ''], ['Al', $period['to'] ?? ''],
            ['Actualizado en Chat Manager', $period['generated_at'] ?? ''],
            ['Emitido en Reportes', now()->format('Y-m-d H:i')],
        ];
        foreach ($filters as $label => $value) {
            $meta[] = [$label, $value];
        }
        $sheet->fromArray($meta, null, 'A3');
        $sheet->getStyle('A3:A'.(2 + count($meta)))->getFont()->setBold(true);

        $rows = [
            ['Resultados', null],
            ['Procesadas', (int) ($r['processed'] ?? 0)],
            ['Autorizadas', (int) ($r['approved'] ?? 0)],
            ['Rechazadas', (int) ($r['rejected'] ?? 0)],
            ['Canceladas', (int) ($r['cancelled'] ?? 0)],
            ['% autorizadas', self::metric($r['approved_pct'] ?? null)],
            ['% rechazadas', self::metric($r['rejected_pct'] ?? null)],
            ['% canceladas', self::metric($r['cancelled_pct'] ?? null)],
            ['Sin resultado (por clasificar)', (int) ($r['without_outcome'] ?? 0)],
            ['Administrativas sin trabajo', (int) ($r['administrative'] ?? 0)],
            ['Monto autorizado', (float) ($r['authorized_amount'] ?? 0)],
            ['Ticket promedio', self::metric($r['average_ticket'] ?? null)],
            ['Horas netas', self::metric($r['net_hours'] ?? null)],
            ['Productividad (sol/h)', self::metric($r['productivity'] ?? null)],
            ['Minutos por solicitud', self::metric($r['minutes_per_request'] ?? null)],
            ['Meta', null],
            ['Meta del periodo', (int) ($goal['goal'] ?? 0)],
            ['Cumplimiento %', self::metric($goal['compliance'] ?? null)],
            ['Brecha (solicitudes)', $goal['gap'] ?? 'No aplica'],
        ];
        if ($isTeam) {
            $c = $board['capacity'] ?? [];
            array_push($rows,
                ['Capacidad', null],
                ['Analistas en meta', ($c['analysts_in_goal'] ?? 0).' de '.($c['analysts_evaluable'] ?? 0)],
                ['Demanda (recibidas)', (int) ($c['demand'] ?? 0)],
                ['Horas disponibles', self::metric($c['available_hours'] ?? null)],
                ['Takt time (min)', self::metric($c['takt_minutes'] ?? null)],
            );
        }
        array_push($rows,
            ['Tiempos', null],
            ['Lead time medio (min)', self::metric($times['lead_time'] ?? null)],
            ['Desviación estándar del lead time (min)', self::metric($times['lead_time_stddev'] ?? null)],
            ['Lead time P90 (min)', self::metric($times['lead_time_p90'] ?? null)],
            ['Atención activa media (min)', self::metric($times['active_attention'] ?? null)],
            ['Tiempo en cola medio (min)', self::metric($times['queue_time'] ?? null)],
            ['SLA de cierres %', self::metric($times['sla_closures'] ?? null)],
            ['SLA (min)', (int) ($times['sla_minutes'] ?? 0)],
            ['Solicitudes evaluables', (int) ($times['evaluable'] ?? 0)],
            ['Calidad', null],
            ['FPY %', self::metric($quality['fpy'] ?? null)],
            ['Reprocesos %', self::metric($quality['reprocess_pct'] ?? null)],
        );
        foreach ($quality['reprocess_by_cause'] ?? [] as $cause) {
            $rows[] = ['Reprocesos · '.$cause['label'], (int) $cause['count']];
        }
        array_push($rows,
            ['Flujo', null],
            ['Iniciales', (int) ($flow['initial'] ?? 0)],
            ['Recibidas', (int) ($flow['received'] ?? 0)],
            ['Procesadas', (int) ($flow['processed'] ?? 0)],
            ['Sin resultado', (int) ($flow['without_outcome'] ?? 0)],
            ['Administrativas', (int) ($flow['administrative'] ?? 0)],
            ['Pendientes finales', (int) ($flow['final_pending'] ?? 0)],
            ['Diferencia por conciliar', (int) ($flow['unreconciled'] ?? 0)],
            ['Pendientes fuera de SLA', (int) ($flow['out_of_sla_pending'] ?? 0)],
        );

        $start = 4 + count($meta);
        $sheet->fromArray([['Indicador', 'Valor']], null, "A{$start}");
        $this->header($sheet, "A{$start}:B{$start}");
        $sheet->fromArray($rows, null, 'A'.($start + 1), true);

        foreach ($rows as $i => [$label, $value]) {
            $row = $start + 1 + $i;
            if ($value === null) {
                $sheet->getStyle("A{$row}:B{$row}")->applyFromArray([
                    'font' => ['bold' => true],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => S::BG_LIGHT_BLUE]],
                ]);

                continue;
            }
            if (is_string($value)) {
                $sheet->getStyle("B{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

                continue;
            }
            $format = match (true) {
                in_array($label, self::CURRENCY, true) => S::CURRENCY,
                str_contains($label, '%') => S::PERCENT,
                is_float($value) => '#,##0.00',
                default => S::INTEGER,
            };
            $sheet->getStyle("B{$row}")->getNumberFormat()->setFormatCode($format);
        }
        $last = $start + count($rows);
        $sheet->getStyle("A{$start}:B{$last}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB(S::BORDER_LT);
        $sheet->getColumnDimension('A')->setWidth(42);
        $sheet->getColumnDimension('B')->setWidth(48);
    }

    private function comparisonSheet(Worksheet $sheet, array $board): void
    {
        $sheet->setTitle('Comparativo analistas');
        $headers = ['Analista', 'Procesadas', 'Meta', 'Cumplimiento %', 'Brecha', 'Productividad (sol/h)', 'SLA de cierres %', 'FPY %', 'Horas netas', 'En meta'];
        $map = fn (array $a) => [
            $a['name'], (int) $a['processed'], (int) $a['goal'], self::metric($a['compliance'] ?? null), $a['gap'] ?? 'No aplica',
            self::metric($a['productivity'] ?? null), self::metric($a['sla_closures'] ?? null), self::metric($a['fpy'] ?? null),
            self::metric($a['net_hours'] ?? null), match ($a['meets_goal'] ?? null) {
                true => 'Sí', false => 'No', default => 'Sin meta',
            },
        ];
        $rows = array_map($map, $board['analysts'] ?? []);
        $last = $this->table($sheet, $headers, $rows);

        if (! empty($board['team_row']) && $rows !== []) {
            $team = $map($board['team_row'] + ['name' => 'Equipo']);
            $team[0] = 'EQUIPO';
            $t = $last + 1;
            $sheet->fromArray([$team], null, "A{$t}", true);
            $this->formatRow($sheet, $headers, $t);
            $sheet->getStyle("A{$t}:J{$t}")->applyFromArray([
                'font' => ['bold' => true],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => S::BG_LIGHT_BLUE]],
                'borders' => ['top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['argb' => S::BG_PRIMARY_DARK]]],
            ]);
        }

        for ($i = 2; $i <= $last; $i++) {
            $meets = $sheet->getCell("J{$i}")->getValue();
            if ($meets === 'Sí' || $meets === 'No') {
                $sheet->getStyle("J{$i}")->applyFromArray([
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $meets === 'Sí' ? S::BG_POSITIVE : S::BG_ALERT_RED]],
                    'font' => ['bold' => true],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                ]);
            }
        }
        if ($rows !== []) {
            $sheet->setAutoFilter("A1:J{$last}");
        }
    }

    private function daysSheet(Worksheet $sheet, array $days): void
    {
        $sheet->setTitle('Detalle diario');
        $headers = ['Día', 'Fecha', 'Procesadas', 'Meta', 'Cumplimiento %', 'Autorizadas', 'Rechazadas', 'Canceladas'];
        $rows = array_map(fn (array $d) => [
            $d['label'], $d['date'], (int) $d['processed'], (int) $d['goal'], self::metric($d['compliance'] ?? null),
            (int) $d['approved'], (int) $d['rejected'], (int) $d['cancelled'],
        ], $days);
        $last = $this->table($sheet, $headers, $rows);
        if ($rows === []) {
            return;
        }

        $t = $last + 1;
        $sheet->setCellValue("A{$t}", 'TOTAL');
        foreach (['C', 'D', 'F', 'G', 'H'] as $col) {
            $sheet->setCellValue("{$col}{$t}", "=SUM({$col}2:{$col}{$last})");
        }
        $sheet->setCellValue("E{$t}", "=IF(D{$t}=0,\"No aplica\",C{$t}/D{$t}*100)");
        $this->formatRow($sheet, $headers, $t);
        $sheet->getStyle("A{$t}:H{$t}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => S::BG_LIGHT_BLUE]],
            'borders' => ['top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['argb' => S::BG_PRIMARY_DARK]]],
        ]);
    }

    private function paretoSheet(Worksheet $sheet, array $pareto): void
    {
        $sheet->setTitle('Pareto');
        $headers = ['Posición', 'Analista', 'Procesadas', 'Participación %', 'Acumulado %', 'Grupo 80 %'];
        $rows = array_map(fn (array $i) => [
            (int) $i['position'], $i['label'], (float) $i['value'], (float) $i['share'], (float) $i['cumulative'], $i['in_group'] ? 'Sí' : 'No',
        ], $pareto['items']);
        $last = $this->table($sheet, $headers, $rows);
        $sheet->setCellValue('A'.($last + 2), (string) ($pareto['reading'] ?? ''));
        $sheet->getStyle('A'.($last + 2))->getFont()->setItalic(true);
    }

    private function requestsSheet(Worksheet $sheet, array $requests, bool $truncated): void
    {
        $sheet->setTitle('Solicitudes procesadas');
        $headers = ['Folio', 'Cliente', 'Sucursal', 'Producto', 'Tipo', 'Analista', 'Estatus', 'Resultado', 'Monto',
            'Recibida', 'Tomada', 'Resuelta', 'Lead time (min)', 'Cola (min)', 'Atención activa (min)', 'Reprocesos', 'Enlace'];
        $rows = array_map(fn (array $r) => [
            (string) $r['folio'], $r['client'], $r['branch'], $r['product'], $r['type'], $r['analyst'], $r['status'],
            $r['outcome_label'] ?? 'Sin resultado', $r['amount'] === null ? null : (float) $r['amount'],
            $this->dateTime($r['received_at'] ?? null), $this->dateTime($r['taken_at'] ?? null), $this->dateTime($r['resolved_at'] ?? null),
            $r['lead_minutes'] === null ? 'No disponible' : (float) $r['lead_minutes'],
            $r['queue_minutes'] === null ? 'No disponible' : (float) $r['queue_minutes'],
            $r['active_minutes'] === null ? 'No disponible' : (float) $r['active_minutes'],
            (int) $r['reprocesses'], (string) $r['url'],
        ], $requests);
        $last = $this->table($sheet, $headers, $rows);

        foreach ($requests as $i => $r) {
            $row = $i + 2;
            if (is_string($r['url'] ?? null) && str_starts_with($r['url'], 'http')) {
                $sheet->getCell("Q{$row}")->getHyperlink()->setUrl($r['url']);
                $sheet->getStyle("Q{$row}")->getFont()->setUnderline(true)->getColor()->setARGB(S::HYPERLINK_BLUE);
            }
        }
        if ($truncated) {
            $sheet->setCellValue('A'.($last + 2), 'Se exportaron las primeras '.count($requests).' solicitudes. Acota el periodo o los filtros para ver el resto.');
            $sheet->getStyle('A'.($last + 2))->getFont()->setItalic(true)->getColor()->setARGB(S::FG_AMBER);
        }
        if ($rows !== []) {
            $sheet->setAutoFilter("A1:Q{$last}");
        }
    }

    private function findingsSheet(Worksheet $sheet, array $findings): void
    {
        $sheet->setTitle('Hallazgos');
        $headers = ['Hallazgo', 'Acción', 'Responsable', 'Fecha compromiso', 'Registró', 'Actualizado'];
        $rows = array_map(fn (array $f) => [
            $f['finding'], $f['action'], $f['responsible'], $f['due_date'], $f['author'], $this->dateTime($f['updated_at'] ?? null),
        ], $findings);
        $this->table($sheet, $headers, $rows);
        $sheet->getColumnDimension('A')->setAutoSize(false)->setWidth(60);
        $sheet->getColumnDimension('B')->setAutoSize(false)->setWidth(60);
        $sheet->getStyle('A:B')->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
    }

    private function dateTime(?string $iso): ?string
    {
        if (! $iso) {
            return null;
        }
        try {
            return \Carbon\CarbonImmutable::parse($iso)->format('Y-m-d H:i');
        } catch (\Throwable) {
            return $iso;
        }
    }

    private function header(Worksheet $sheet, string $range): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['argb' => S::FG_WHITE]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => S::BG_PRIMARY_DARK]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
    }

    /** Encabezado verde + filas con formato; devuelve la última fila con datos. */
    private function table(Worksheet $sheet, array $headers, array $rows): int
    {
        $lastCol = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->fromArray($headers, null, 'A1');
        $this->header($sheet, "A1:{$lastCol}1");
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
                in_array($header, self::CURRENCY, true) => S::CURRENCY,
                in_array($header, self::PERCENT, true) => S::PERCENT,
                in_array($header, self::DECIMAL, true) => '#,##0.00',
                in_array($header, ['Procesadas', 'Meta', 'Brecha', 'Autorizadas', 'Rechazadas', 'Canceladas', 'Reprocesos', 'Posición'], true) => S::INTEGER,
                default => null,
            };
            if ($format) {
                $sheet->getStyle("{$col}{$row}")->getNumberFormat()->setFormatCode($format);
                if (is_string($sheet->getCell("{$col}{$row}")->getValue()) && ! str_starts_with((string) $sheet->getCell("{$col}{$row}")->getValue(), '=')) {
                    $sheet->getStyle("{$col}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                }
            }
        }
    }
}
