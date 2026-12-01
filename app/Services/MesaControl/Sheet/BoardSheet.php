<?php

namespace App\Services\MesaControl\Sheet;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * «Tablero» de una hoja de Mesa de Control (individual, gerencial y Pareto),
 * réplica del que imprime Chat Manager (app/Reports/ControlDesk/BoardSheet):
 * HTML autocontenido (CSS y SVG en línea, logo y Montserrat en base64, sin
 * recursos remotos) que se imprime a PDF carta horizontal de UNA página y se
 * captura a PNG con Browsershot (MesaControlSheetRenderer).
 *
 * Lienzo fijo de 1600 × 1236 px (la proporción de carta horizontal). Las cifras
 * llegan YA calculadas por la API v1 de Chat Manager (teamBoard / analystBoard);
 * aquí solo se preparan textos, agrupaciones y geometría de gráficas. Una
 * métrica nula se imprime «No aplica» / «No disponible», nunca 0.
 *
 * @phpstan-type SheetMeta array{folio?: string|null, issued_at?: CarbonImmutable|null}
 */
class BoardSheet
{
    /** Logo oficial de Reportes (el mismo de los demás PDF). */
    public const LOGO = 'logo-mr-lana.png';

    public const WIDTH = 1600;

    public const HEIGHT = 1236;

    /** Carta horizontal mide 1056 px CSS de ancho: 1056 / 1600. */
    public const PDF_SCALE = 0.66;

    private const MONTHS = ['ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO', 'JULIO', 'AGOSTO', 'SEPTIEMBRE', 'OCTUBRE', 'NOVIEMBRE', 'DICIEMBRE'];

    private const SHORT_MONTHS = ['ENE', 'FEB', 'MAR', 'ABR', 'MAY', 'JUN', 'JUL', 'AGO', 'SEP', 'OCT', 'NOV', 'DIC'];

    private const WEEKDAYS = ['LUNES', 'MARTES', 'MIÉRCOLES', 'JUEVES', 'VIERNES', 'SÁBADO', 'DOMINGO'];

    private const SHORT_WEEKDAYS = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];

    /**
     * @param  array<string, mixed>  $board  Tablero individual de la API.
     * @param  SheetMeta  $meta
     */
    public function analyst(array $board, array $meta = []): string
    {
        $period = (array) $board['period'];
        $grouping = $this->grouping($period, array_values(array_filter((array) ($board['days'] ?? []), is_array(...))));

        return view('mesa-control.sheet.analyst', [
            ...$this->common($board, $meta, 'TABLERO INDIVIDUAL', 'INDIVIDUAL', mb_strtoupper((string) $board['analyst']['name'])),
            'rows' => $grouping['rows'],
            'rowsTitle' => $grouping['title'],
            'rowsNote' => $grouping['note'],
            'rowsUnit' => $grouping['unit'],
            'goalChart' => SheetCharts::goalBars($grouping['rows'], 663, 248),
            'progressTitle' => match ($period['type']) {
                'week' => 'AVANCE SEMANAL',
                'day' => 'AVANCE DEL DÍA',
                'month' => 'AVANCE MENSUAL',
                default => 'AVANCE DEL PERIODO',
            },
            'signatures' => [
                ['role' => 'Analista de Mesa de Control', 'name' => (string) $board['analyst']['name']],
                ['role' => 'Gerente de Mesa de Control', 'name' => null],
            ],
        ])->render();
    }

    /**
     * @param  array<string, mixed>  $board  Tablero del equipo de la API.
     * @param  SheetMeta  $meta
     */
    public function team(array $board, array $meta = []): string
    {
        $analysts = array_values((array) ($board['analysts'] ?? []));
        usort($analysts, fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']));
        $count = count($analysts);

        return view('mesa-control.sheet.team', [
            ...$this->common($board, $meta, 'TABLERO GERENCIAL', 'GERENCIA', 'CONSOLIDADO DE '.$count.' '.($count === 1 ? 'ANALISTA' : 'ANALISTAS')),
            'analysts' => $analysts,
            'pareto' => (array) $board['pareto'],
            'paretoChart' => SheetCharts::pareto((array) $board['pareto'], 663, 196),
            'barScale' => max(120.0, ...array_map(fn (array $row): float => (float) (SheetFormat::value($row['compliance']) ?? 0), $analysts ?: [['compliance' => null]])),
            'progressTitle' => 'AVANCE DEL EQUIPO',
            'signatures' => [
                ['role' => 'Gerente de Mesa de Control', 'name' => null],
                ['role' => 'Dirección Comercial / General', 'name' => null],
            ],
        ])->render();
    }

    /**
     * Solo el Pareto del equipo, a lo ancho, con su tabla.
     *
     * @param  array<string, mixed>  $board  Tablero del equipo (usa periodo, analistas y Pareto).
     * @param  SheetMeta  $meta
     */
    public function pareto(array $board, array $meta = []): string
    {
        $pareto = (array) $board['pareto'];
        $items = count((array) ($pareto['items'] ?? []));
        $count = count((array) ($board['analysts'] ?? []));

        return view('mesa-control.sheet.pareto', [
            ...$this->common($board, $meta, 'DIAGRAMA DE PARETO', 'GERENCIA', 'SOLICITUDES PROCESADAS · '.$count.' '.($count === 1 ? 'ANALISTA' : 'ANALISTAS')),
            'pareto' => $pareto,
            'paretoChart' => SheetCharts::pareto($pareto, 1456, 420),
            'tableColumns' => $items > 12 ? array_chunk((array) $pareto['items'], max(1, (int) ceil($items / 2))) : [(array) ($pareto['items'] ?? [])],
            'tableRow' => $items === 0 ? 24.0 : max(9.0, min(25.0, 280 / ($items > 12 ? ceil($items / 2) : $items))),
            'bodyStyle' => 'grid-template-rows: 610px 380px; gap: 20px',
        ])->render();
    }

    /**
     * Folio determinista del documento: mismo tablero, mismo periodo → mismo
     * folio («MC-A12-20261123-20261129», «MC-EQ-…», «MC-PARETO-…»). La fecha y
     * hora de emisión se imprimen a un lado.
     *
     * @param  'team'|'analyst'|'pareto'  $kind
     * @param  array<string, mixed>  $period
     */
    public static function folio(string $kind, array $period, ?int $analystId = null): string
    {
        $who = match ($kind) {
            'analyst' => 'A'.$analystId,
            'pareto' => 'PARETO',
            default => 'EQ',
        };

        return 'MC-'.$who.'-'.str_replace('-', '', (string) $period['from']).'-'.str_replace('-', '', (string) $period['to']);
    }

    /**
     * «tablero-individual-beatriz-lopez-semana-48-2026.pdf».
     *
     * @param  array<string, mixed>  $period
     */
    public static function filename(string $kind, array $period, ?string $analyst, string $extension): string
    {
        $from = CarbonImmutable::parse((string) $period['from']);
        $to = CarbonImmutable::parse((string) $period['to']);

        $suffix = match ($period['type']) {
            'week' => 'semana-'.$from->isoWeek.'-'.$from->isoWeekYear,
            'month' => Str::lower(self::MONTHS[$from->month - 1]).'-'.$from->year,
            'day' => $from->format('Y-m-d'),
            default => $from->format('Y-m-d').'-a-'.$to->format('Y-m-d'),
        };

        $name = match ($kind) {
            'analyst' => 'tablero-individual-'.Str::slug((string) $analyst),
            'pareto' => 'pareto-solicitudes',
            default => 'tablero-gerencial',
        };

        return Str::slug($name.'-'.$suffix).'.'.$extension;
    }

    /**
     * «SEMANA 48 · 23-27 NOV 2026», «NOVIEMBRE 2026», «LUNES 30 NOV 2026»,
     * «02 NOV – 18 NOV 2026». La semana muestra sus días con jornada (o de
     * lunes a viernes si el tablero no trae ninguno).
     *
     * @param  array<string, mixed>  $period
     * @param  list<array<string, mixed>>  $days
     */
    public function heading(array $period, array $days = []): string
    {
        $from = CarbonImmutable::parse((string) $period['from']);
        $to = CarbonImmutable::parse((string) $period['to']);

        return match ($period['type']) {
            'week' => 'SEMANA '.$from->isoWeek.' · '.$this->span(...$this->openingSpan($from, $to, $days)),
            'month' => self::MONTHS[$from->month - 1].' '.$from->year,
            'day' => self::WEEKDAYS[$from->dayOfWeekIso - 1].' '.self::day($from),
            default => $from->year === $to->year
                ? self::dayMonth($from).' – '.self::day($to)
                : self::day($from).' – '.self::day($to),
        };
    }

    /**
     * Encabezado, KPI, hallazgos y pie comunes a todas las hojas.
     *
     * @param  array<string, mixed>  $board
     * @param  SheetMeta  $meta
     * @return array<string, mixed>
     */
    private function common(array $board, array $meta, string $title, string $badge, string $subject): array
    {
        $period = (array) $board['period'];
        $timezone = (string) ($period['timezone'] ?? config('app.timezone'));
        $issuedAt = ($meta['issued_at'] ?? null) ?? CarbonImmutable::now($timezone);
        $findings = array_values(array_filter((array) ($board['findings'] ?? []), is_array(...)));
        usort($findings, fn (array $a, array $b): int => [(string) ($b['updated_at'] ?? ''), (int) $b['id']] <=> [(string) ($a['updated_at'] ?? ''), (int) $a['id']]);
        $latest = array_slice($findings, 0, 2);

        return [
            'title' => $title,
            'badge' => $badge,
            'subject' => $subject,
            'heading' => $this->heading($period, array_values(array_filter((array) ($board['days'] ?? []), is_array(...)))),
            'periodType' => (string) $period['type'],
            'periodOpen' => (bool) ($period['open'] ?? false),
            'board' => $board,
            'kpis' => $this->kpis((array) $board['results']),
            'ring' => SheetCharts::ring($board['goal']['compliance'] ?? null),
            'findingTexts' => array_map(fn (array $finding): string => (string) $finding['finding'], $latest),
            'actionTexts' => array_values(array_filter(array_map(fn (array $finding): string => (string) ($finding['action'] ?? ''), $latest))),
            'commitments' => array_values(array_filter(array_map(fn (array $finding): ?string => self::commitment($finding), $latest))),
            'folio' => $meta['folio'] ?? null,
            'issuedAt' => $issuedAt->setTimezone($timezone)->format('d/m/Y H:i'),
            'logo' => self::logo(),
            'fmt' => SheetFormat::class,
            'bodyStyle' => null,
            'width' => self::WIDTH,
            'height' => self::HEIGHT,
        ];
    }

    /**
     * Las siete tarjetas KPI de la primera fila.
     *
     * @param  array<string, mixed>  $results
     * @return list<array{key: string, label: string, value: string, sub: string, tone: string, icon: string, muted: bool}>
     */
    private function kpis(array $results): array
    {
        $productivity = SheetFormat::value($results['productivity'] ?? null);
        $ticket = SheetFormat::value($results['average_ticket'] ?? null);
        $minutes = SheetFormat::value($results['minutes_per_request'] ?? null);
        $pctOf = fn (string $key): string => SheetFormat::has($results[$key] ?? null) ? SheetFormat::pct($results[$key]).' del total' : SheetFormat::reason($results[$key] ?? null);

        return [
            ['key' => 'processed', 'label' => 'PROCESADAS', 'value' => SheetFormat::count($results['processed']), 'sub' => SheetFormat::count($results['approved']).' + '.SheetFormat::count($results['rejected']).' + '.SheetFormat::count($results['cancelled']), 'tone' => 'green', 'icon' => 'list', 'muted' => false],
            ['key' => 'approved', 'label' => 'AUTORIZADAS', 'value' => SheetFormat::count($results['approved']), 'sub' => $pctOf('approved_pct'), 'tone' => 'green', 'icon' => 'check', 'muted' => false],
            ['key' => 'rejected', 'label' => 'RECHAZADAS', 'value' => SheetFormat::count($results['rejected']), 'sub' => $pctOf('rejected_pct'), 'tone' => 'red', 'icon' => 'x', 'muted' => false],
            ['key' => 'cancelled', 'label' => 'CANCELADAS', 'value' => SheetFormat::count($results['cancelled']), 'sub' => $pctOf('cancelled_pct'), 'tone' => 'grey', 'icon' => 'ban', 'muted' => false],
            ['key' => 'amount', 'label' => 'MONTO AUT.', 'value' => SheetFormat::currency((float) $results['authorized_amount']), 'sub' => 'Capital autorizado', 'tone' => 'cyan', 'icon' => 'dollar', 'muted' => false],
            ['key' => 'ticket', 'label' => 'TICKET PROM.', 'value' => $ticket === null ? SheetFormat::reason($results['average_ticket'] ?? null) : SheetFormat::currency($ticket), 'sub' => 'Por autorización', 'tone' => 'cyan', 'icon' => 'dollar', 'muted' => $ticket === null],
            ['key' => 'productivity', 'label' => 'PRODUCTIVIDAD', 'value' => $productivity === null ? SheetFormat::reason($results['productivity'] ?? null) : SheetFormat::fixed($productivity, 2).' sol/h', 'sub' => $minutes === null ? 'Min/sol. '.mb_strtolower(SheetFormat::reason($results['minutes_per_request'] ?? null)) : SheetFormat::fixed($minutes, 2).' min/sol.', 'tone' => 'amber', 'icon' => 'pulse', 'muted' => $productivity === null],
        ];
    }

    /**
     * Filas de la gráfica y la tabla: los días de un día o semana (los
     * trabajados, o todos si ninguno tuvo jornada); semanas para un mes o un
     * rango de hasta diez semanas; meses más allá, para que quepan.
     *
     * @param  array<string, mixed>  $period
     * @param  list<array<string, mixed>>  $days
     * @return array{title: string, note: string|null, unit: string, rows: list<array{label: string, short: string, processed: int, goal: int, compliance: array<string, mixed>, approved: int, rejected: int, cancelled: int}>}
     */
    private function grouping(array $period, array $days): array
    {
        $from = CarbonImmutable::parse((string) $period['from']);
        $type = (string) $period['type'];
        $spanDays = $from->diffInDays(CarbonImmutable::parse((string) $period['to'])) + 1;
        $unit = match (true) {
            $type === 'day', $type === 'week' => 'day',
            $type === 'range' && $spanDays <= 10 => 'day',
            $type === 'range' && $spanDays > 70 => 'month',
            default => 'week',
        };

        $groups = [];

        foreach ($days as $day) {
            $date = CarbonImmutable::parse((string) $day['date']);

            if ($unit === 'day' && ! ($day['worked'] ?? false) && (int) $day['processed'] === 0 && (int) $day['goal'] === 0) {
                continue;
            }

            [$key, $label, $short] = match ($unit) {
                'day' => [$date->toDateString(), self::SHORT_WEEKDAYS[$date->dayOfWeekIso - 1].' '.$date->format('d'), self::SHORT_WEEKDAYS[$date->dayOfWeekIso - 1]],
                'month' => [$date->format('Y-m'), Str::ucfirst(Str::lower(self::SHORT_MONTHS[$date->month - 1])).' '.$date->year, Str::ucfirst(Str::lower(self::SHORT_MONTHS[$date->month - 1]))],
                default => [$date->isoWeekYear.'-'.$date->isoWeek, 'Sem '.$date->isoWeek, 'Sem '.$date->isoWeek],
            };

            $groups[$key] ??= ['label' => $label, 'short' => $short, 'first' => $date, 'last' => $date, 'processed' => 0, 'goal' => 0, 'approved' => 0, 'rejected' => 0, 'cancelled' => 0];
            $groups[$key]['last'] = $date;

            foreach (['processed', 'goal', 'approved', 'rejected', 'cancelled'] as $field) {
                $groups[$key][$field] += (int) ($day[$field] ?? 0);
            }
        }

        // Sin plan ni producción: se muestran los días del periodo de todos modos.
        if ($groups === [] && $unit === 'day') {
            foreach ($days as $day) {
                $date = CarbonImmutable::parse((string) $day['date']);
                $groups[$date->toDateString()] = ['label' => self::SHORT_WEEKDAYS[$date->dayOfWeekIso - 1].' '.$date->format('d'), 'short' => self::SHORT_WEEKDAYS[$date->dayOfWeekIso - 1], 'first' => $date, 'last' => $date,
                    'processed' => (int) $day['processed'], 'goal' => (int) $day['goal'], 'approved' => (int) $day['approved'], 'rejected' => (int) $day['rejected'], 'cancelled' => (int) $day['cancelled']];
            }
        }

        // Semanas o meses sin plan ni producción no aportan nada.
        if ($unit !== 'day') {
            $groups = array_filter($groups, fn (array $group): bool => $group['goal'] > 0 || $group['processed'] > 0);
        }

        $rows = [];

        foreach ($groups as $group) {
            $span = $group['first']->isSameDay($group['last']) ? $group['first']->format('d') : $group['first']->format('d').'–'.$group['last']->format('d');
            $label = $unit === 'week'
                ? $group['label'].' · '.$span.' '.Str::lower(self::SHORT_MONTHS[$group['last']->month - 1])
                : ($unit === 'day' && $type === 'week' ? $group['short'] : $group['label']);

            $rows[] = [
                'label' => $label,
                'short' => $unit === 'day' && $type === 'range' ? $group['label'] : $group['short'],
                'processed' => $group['processed'],
                'goal' => $group['goal'],
                'compliance' => self::ratio($group['processed'], $group['goal']),
                'approved' => $group['approved'],
                'rejected' => $group['rejected'],
                'cancelled' => $group['cancelled'],
            ];
        }

        $title = match (true) {
            $type === 'week' => 'DETALLE DIARIO · SEMANA '.$from->isoWeek,
            $type === 'day' => 'DETALLE DEL DÍA · '.self::day($from),
            $unit === 'day' => 'DETALLE DIARIO',
            $unit === 'week' => 'DETALLE SEMANAL · '.($type === 'month' ? self::MONTHS[$from->month - 1].' '.$from->year : 'POR SEMANA'),
            default => 'DETALLE MENSUAL',
        };

        $note = match ($unit) {
            'week' => 'Agrupado por semana ISO para caber en una página.',
            'month' => 'Agrupado por mes para caber en una página.',
            default => null,
        };

        return ['title' => $title, 'note' => $note, 'unit' => $unit, 'rows' => $rows];
    }

    /**
     * @return array{value: float|null, reason: string|null}
     */
    private static function ratio(int $numerator, int $denominator): array
    {
        return $denominator > 0
            ? ['value' => $numerator / $denominator * 100, 'reason' => null]
            : ['value' => null, 'reason' => 'not_applicable'];
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    private static function commitment(array $finding): ?string
    {
        $parts = array_values(array_filter([
            is_string($finding['responsible'] ?? null) && $finding['responsible'] !== '' ? $finding['responsible'] : null,
            is_string($finding['due_date'] ?? null) && $finding['due_date'] !== '' ? CarbonImmutable::parse($finding['due_date'])->format('d/m/Y') : null,
        ]));

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * Primer y último día con jornada de la semana (según los días del
     * tablero); sin ninguno, de lunes a viernes.
     *
     * @param  list<array<string, mixed>>  $days
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function openingSpan(CarbonImmutable $from, CarbonImmutable $to, array $days): array
    {
        $worked = array_values(array_filter($days, fn (array $day): bool => (bool) ($day['worked'] ?? false) || (int) ($day['goal'] ?? 0) > 0));
        $dates = array_map(fn (array $day): CarbonImmutable => CarbonImmutable::parse((string) $day['date']), $worked);

        if ($dates === []) {
            for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
                if ($day->dayOfWeekIso <= 5) {
                    $dates[] = $day;
                }
            }
        }

        usort($dates, fn (CarbonImmutable $a, CarbonImmutable $b): int => $a <=> $b);

        return $dates === [] ? [$from, $to] : [$dates[0], $dates[count($dates) - 1]];
    }

    private function span(CarbonImmutable $from, CarbonImmutable $to): string
    {
        return match (true) {
            $from->isSameDay($to) => self::day($from),
            $from->isSameMonth($to) => $from->format('d').'-'.self::day($to),
            $from->year === $to->year => self::dayMonth($from).' – '.self::day($to),
            default => self::day($from).' – '.self::day($to),
        };
    }

    private static function day(CarbonImmutable $day): string
    {
        return self::dayMonth($day).' '.$day->year;
    }

    private static function dayMonth(CarbonImmutable $day): string
    {
        return $day->format('d').' '.self::SHORT_MONTHS[$day->month - 1];
    }

    /** El logo como data: URI (Chrome lo carga sin red). */
    public static function logo(): ?string
    {
        $path = public_path(self::LOGO);

        return is_file($path) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($path)) : null;
    }
}
