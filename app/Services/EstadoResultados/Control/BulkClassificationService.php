<?php

namespace App\Services\EstadoResultados\Control;

use App\Models\EstadoResultados\EstadoResultadosConceptRule;
use App\Models\EstadoResultados\EstadoResultadosMovement;
use App\Models\Period;
use App\Services\EstadoResultados\Classification\ClassificationService;
use App\Services\EstadoResultados\Classification\ConceptCatalogService;
use App\Services\EstadoResultados\Classification\ErpOutsideClassifier;
use App\Services\EstadoResultados\Classification\MovementClassifier;
use App\Services\EstadoResultados\PeriodDataIds;
use App\Services\EstadoResultados\Reconciliation\ErpExpenseRepository;
use App\Services\EstadoResultados\Reconciliation\EstadoResultadosExpenseReconciler as R;
use App\Services\EstadoResultados\Reporting\PeriodLockGuard;
use App\Services\EstadoResultados\Support\FolioNormalizer;
use App\Services\EstadoResultados\Support\Treatment as T;
use Illuminate\Support\Facades\DB;

/**
 * Clasificación por LOTE de TODOS los meses a la vez, desde consola (22-dic-2026).
 *
 * Complementa a PendingGroupService (un periodo, desde la pantalla): aquí se leen los movimientos
 * de banco y las requisiciones ERP fuera de Radiografía de todos los periodos NO aprobados, sin
 * armar el dataset completo (que recalcula Radiografía y tarda por mes).
 *
 * Una línea del lote crea una regla del catálogo (banco: este y los que vengan). Con ámbito
 * (corporativo, sucursal, sin_sucursal) o para el ERP —donde el catálogo no llega— clasifica a
 * mano sólo lo PENDIENTE, con bitácora. Nunca toca lo clasificado a mano, lo conciliado, los
 * folios con diferencias, traspasos, reversos, duplicados ni periodos aprobados.
 */
class BulkClassificationService
{
    /** Ámbitos de una línea del lote. «todos» crea regla; los demás clasifican sólo lo pendiente. */
    public const SCOPES = ['todos', 'corporativo', 'sucursal', 'sin_sucursal'];

    public function __construct(
        private readonly ConceptCatalogService $catalog,
        private readonly ClassificationService $classifications,
        private readonly ErpExpenseRepository $erp,
        private readonly ErpOutsideClassifier $erpClassifier,
        private readonly PeriodDataIds $dataIds,
        private readonly PeriodLockGuard $lock,
    ) {}

    /**
     * Movimientos vigentes de banco y ERP con su tratamiento EFECTIVO (manual > regla).
     *
     * @param  list<int>  $periodIds  vacío = todos los que tienen movimientos
     * @return array{rows:list<array<string,mixed>>, periods:array<int,Period>, locked:list<string>}
     */
    public function load(array $periodIds = []): array
    {
        $ids = EstadoResultadosMovement::query()->when($periodIds !== [], fn ($q) => $q->whereIn('period_id', $periodIds))->distinct()->pluck('period_id')->all();
        $periods = [];
        $locked = [];
        foreach (Period::query()->whereIn('id', $ids ?: [0])->orderBy('start_date')->get() as $p) {
            if ($this->lock->isLocked($p)) {
                $locked[] = (string) $p->name;
            } else {
                $periods[(int) $p->id] = $p;
            }
        }

        $manual = [];
        foreach (DB::table('estado_resultados_classifications')->whereIn('period_id', array_keys($periods) ?: [0])->orderBy('id')
            ->get(['period_id', 'item_fingerprint', 'treatment']) as $c) {
            $manual[$c->period_id.'|'.$c->item_fingerprint] = (string) $c->treatment;
        }

        $rows = [];
        $columns = ['period_id', 'fingerprint', 'account_slot', 'movement_date', 'cargo', 'abono', 'folio_raw', 'concept', 'observations', 'beneficiary',
            'concept_gasto', 'bank_reference', 'sucursal_raw', 'branch_name', 'branch_kind', 'reconciliation_status', 'rule_code', 'auto_treatment', 'suggested_treatment'];
        foreach (DB::table('estado_resultados_movements')->whereIn('period_id', array_keys($periods) ?: [0])->where('in_period', true)
            ->whereNotNull('processed_at')->orderBy('movement_date')->orderBy('id')->get($columns) as $m) {
            $rows[] = $this->row((array) $m, 'banco', $manual);
        }
        foreach ($periods as $id => $p) {
            foreach ($this->erp->forDataIds($this->dataIds->for($p)) as $e) {
                if ($e['universe'] === 'radiografia') {
                    continue;
                }
                $c = $this->erpClassifier->classify($e);
                $rows[] = $this->row([
                    'period_id' => $id, 'fingerprint' => $e['fingerprint'], 'account_slot' => 'erp', 'movement_date' => $e['date'],
                    'cargo' => $e['amount'], 'abono' => '0.00', 'folio_raw' => $e['folio'], 'concept' => $e['concept'], 'observations' => $e['observations'],
                    'beneficiary' => null, 'concept_gasto' => $e['category'], 'bank_reference' => null, 'sucursal_raw' => $e['sucursal_raw'],
                    'branch_name' => $e['branch_name'], 'branch_kind' => $e['universe'] === 'corporativo' ? 'corporativo' : 'desconocida',
                    'reconciliation_status' => 'erp', 'rule_code' => $c['rule'], 'auto_treatment' => $c['treatment'], 'suggested_treatment' => $c['suggested'],
                ], 'erp', $manual);
            }
        }

        return ['rows' => $rows, 'periods' => $periods, 'locked' => $locked];
    }

    /**
     * Grupos de pendientes por concepto normalizado + sentido + fuente, más repetidos primero.
     *
     * @param  list<array<string,mixed>>  $rows  filas de load() ya filtradas
     * @return list<array<string,mixed>>
     */
    public function groups(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $label = PendingGroupService::normalizeConcept($r['concept']);
            $key = $r['source'].'|'.$r['direction'].'|'.$label;
            $out[$key] ??= ['label' => $label, 'direction' => $r['direction'], 'source' => $r['source'], 'count' => 0, 'cents' => 0,
                'kinds' => [], 'periods' => [], 'suggested' => [], 'observations' => [], 'blocked' => 0];
            $g = &$out[$key];
            $g['count']++;
            $g['cents'] += $r['cents'];
            $g['blocked'] += $r['blocked'] ? 1 : 0;
            $g['periods'][$r['period_id']] = true;
            $g['kinds'][$r['kind']] = ($g['kinds'][$r['kind']] ?? 0) + 1;
            $s = (string) $r['suggested_treatment'];
            $g['suggested'][$s] = ($g['suggested'][$s] ?? 0) + 1;
            $o = PendingGroupService::normalizeConcept($r['observations']);
            if ($o !== '(SIN CONCEPTO)' && $o !== $label) {
                $g['observations'][$o] = ($g['observations'][$o] ?? 0) + 1;
            }
            unset($g);
        }
        foreach ($out as &$g) {
            arsort($g['kinds']);
            arsort($g['suggested']);
            arsort($g['observations']);
        }
        unset($g);
        usort($out, fn ($a, $b) => [$b['count'], $b['cents']] <=> [$a['count'], $a['cents']]);

        return $out;
    }

    /**
     * Lee el lote: «TEXTO ; sentido ; modo ; tratamiento ; Nombre del concepto ; ámbito».
     * TEXTO se busca en el concepto; con «beneficiario=TEXTO» u «observaciones=TEXTO», en ese campo.
     * Líneas vacías o con # se ignoran. Sentido: cargo|abono|cualquiera. Modo: contiene|empieza|exacto.
     *
     * @return array{lines:list<array<string,mixed>>, errors:list<string>}
     */
    public function parse(string $content): array
    {
        $lines = [];
        $errors = [];
        foreach (preg_split('/\R/u', $content) ?: [] as $n => $raw) {
            $raw = trim(preg_replace('/^\x{FEFF}/u', '', $raw) ?? $raw);
            if ($raw === '' || str_starts_with($raw, '#')) {
                continue;
            }
            $p = array_map('trim', explode(';', $raw));
            [$text, $direction, $mode, $treatment, $name] = array_pad($p, 5, '');
            $scope = ($p[5] ?? '') ?: 'todos';
            $field = 'concept';
            if (preg_match('/^(beneficiario|observaciones)\s*=\s*(.*)$/iu', $text, $f)) {
                $field = mb_strtolower($f[1]) === 'beneficiario' ? 'beneficiary' : 'observations';
                $text = $f[2];
            }
            $error = match (true) {
                count($p) < 5 || count($p) > 6 => 'faltan o sobran columnas',
                mb_strlen(ConceptCatalogService::normalize($text)) < ConceptCatalogService::MIN_TEXT => 'el texto necesita al menos 3 caracteres',
                ! isset(ConceptCatalogService::DIRECTIONS[$direction]) => "sentido «{$direction}» no válido",
                ! isset(ConceptCatalogService::MODES[$mode]) => "modo «{$mode}» no válido",
                ! T::isAssignable($treatment) || $treatment === T::PENDIENTE => "tratamiento «{$treatment}» no válido",
                mb_strlen($name) < 3 => 'falta el nombre del concepto',
                ! in_array($scope, self::SCOPES, true) => "ámbito «{$scope}» no válido",
                default => null,
            };
            if ($error !== null) {
                $errors[] = 'Línea '.($n + 1).": {$error} → {$raw}";

                continue;
            }
            $lines[] = ['text' => $text, 'field' => $field, 'direction' => $direction, 'mode' => $mode, 'treatment' => $treatment, 'name' => $name, 'scope' => $scope];
        }

        return ['lines' => $lines, 'errors' => $errors];
    }

    /**
     * Qué haría cada línea, sin escribir nada. Cada movimiento cuenta en UNA sola línea: la que
     * gana con la misma precedencia del catálogo (texto más largo; luego el orden del lote).
     *
     * @param  list<array<string,mixed>>  $lines  líneas de parse()
     * @param  list<array<string,mixed>>  $rows  filas de load()
     * @return list<array<string,mixed>> línea + pending, cents, reclassified (tratamiento actual ⇒ n), blocked, manual (filas), exists
     */
    public function plan(array $lines, array $rows): array
    {
        $candidates = [];
        foreach ($lines as $i => $l) {
            $norm = ConceptCatalogService::normalize($l['text']);
            $candidates[] = ['id' => PHP_INT_MAX - count($lines) + $i, 'line' => $i, 'name' => $l['name'], 'text' => $l['text'], 'norm' => $norm, 'mode' => $l['mode'],
                'fields' => [$l['field']], 'account_slot' => null, 'direction' => $l['direction'], 'treatment' => $l['treatment'], 'priority' => 100];
            $lines[$i] += ['pending' => 0, 'cents' => 0, 'reclassified' => [], 'blocked' => 0, 'manual' => [], 'exists' => $l['scope'] === 'todos' ? $this->existing($l) : null];
        }
        $rules = array_values(array_filter($candidates, fn ($c) => $lines[$c['line']]['scope'] === 'todos'));
        $scoped = array_values(array_filter($candidates, fn ($c) => $lines[$c['line']]['scope'] !== 'todos'));
        // Una regla existente que el lote reemplaza no compite contra su propia línea.
        $replaced = array_filter(array_map(fn ($l) => $l['exists']['id'] ?? null, $lines));
        $current = array_values(array_filter($this->catalog->activeRules(), fn ($r) => ! in_array($r['id'], $replaced, true)));

        foreach ($rows as $r) {
            $isPending = $r['treatment'] === T::PENDIENTE;
            // 1) Líneas con ámbito: sólo pendientes, clasificación manual (gana sobre las reglas).
            $hit = $isPending ? ConceptCatalogService::match($r, array_values(array_filter($scoped, fn ($c) => $lines[$c['line']]['scope'] === $r['kind'])))['rule'] : null;
            // 2) ERP: el catálogo no lo alcanza, así que una línea «todos» también lo clasifica a mano.
            if ($hit === null && $r['source'] === 'erp') {
                $hit = $isPending ? ConceptCatalogService::match($r, $rules)['rule'] : null;
            }
            if ($hit !== null) {
                $l = &$lines[$hit['line']];
                if ($r['blocked'] || $r['manual']) {
                    $l['blocked']++;
                } else {
                    $l['pending']++;
                    $l['cents'] += $r['cents'];
                    $l['manual'][] = $r;
                }
                unset($l);

                continue;
            }
            if ($r['source'] === 'erp') {
                continue;
            }
            // 3) Banco: regla del catálogo, compitiendo con las que ya existen.
            $hit = ConceptCatalogService::match($r, [...$current, ...$rules])['rule'];
            if ($hit === null || ! isset($hit['line'])) {
                continue;
            }
            $l = &$lines[$hit['line']];
            $isDg = in_array($r['rule_code'], MovementClassifier::DG_RULES, true) && ! preg_match('/\bDG\b|DIRECCION GENERAL/', $hit['norm']);
            if ($r['blocked'] || $r['manual'] || $isDg) {
                $l['blocked'] += $isPending ? 1 : 0;
            } elseif ($isPending) {
                $l['pending']++;
                $l['cents'] += $r['cents'];
            } elseif ($r['treatment'] !== $hit['treatment']) {
                $l['reclassified'][$r['treatment']] = ($l['reclassified'][$r['treatment']] ?? 0) + 1;
            }
            unset($l);
        }

        return $lines;
    }

    /**
     * Aplica el plan en UNA transacción: crea/actualiza reglas y clasifica a mano lo que toca.
     *
     * @param  list<array<string,mixed>>  $plan  salida de plan()
     * @param  array<int,Period>  $periods  periodos abiertos de load()
     * @return array{rules:int, manual:int}
     */
    public function apply(array $plan, array $periods, ?int $userId): array
    {
        return DB::transaction(function () use ($plan, $periods, $userId) {
            $rules = 0;
            $manual = 0;
            foreach ($plan as $l) {
                if ($l['scope'] === 'todos' && ($l['exists']['same'] ?? false) !== true) {
                    $input = ['name' => $l['name'], 'match_text' => $l['text'], 'match_mode' => $l['mode'], 'fields' => [$l['field']],
                        'direction' => $l['direction'], 'treatment' => $l['treatment'], 'priority' => 100, 'active' => true, 'notes' => 'Clasificación por lote (er:clasificar-lote).'];
                    if ($l['exists'] !== null) {
                        $this->catalog->update(EstadoResultadosConceptRule::query()->findOrFail($l['exists']['id']), $input, $userId);
                    } else {
                        $this->catalog->create($input, $userId);
                    }
                    $rules++;
                }
                foreach (collect($l['manual'])->groupBy('period_id') as $periodId => $rows) {
                    $items = $rows->map(fn ($r) => ['fingerprint' => $r['fingerprint'], 'source' => $r['source'], 'current' => $r['treatment']])->values()->all();
                    $manual += $this->classifications->classify($periods[$periodId], $items, $l['treatment'], 'Lote: '.$l['name'].' («'.$l['text'].'»)', $userId);
                }
            }

            return ['rules' => $rules, 'manual' => $manual];
        });
    }

    /**
     * Folio normalizado de una fila; las devoluciones suelen traerlo dentro del concepto.
     *
     * @param  array<string,mixed>  $r  fila de load()
     */
    public static function folioOf(array $r): ?string
    {
        return FolioNormalizer::normalize($r['folio_raw'] ?: (preg_match('/REQ-[A-Z0-9]{4,}/i', (string) $r['concept'], $m) ? $m[0] : null));
    }

    /**
     * Fila común: tratamiento efectivo, sentido, ámbito de sucursal y si está protegida.
     *
     * @param  array<string,mixed>  $m  columnas del movimiento
     * @param  array<string,string>  $manual  «periodo|huella» ⇒ tratamiento manual vigente
     * @return array<string,mixed>
     */
    private function row(array $m, string $source, array $manual): array
    {
        $override = $manual[$m['period_id'].'|'.$m['fingerprint']] ?? null;
        $status = (string) $m['reconciliation_status'];

        return [
            'source' => $source,
            'direction' => (float) $m['cargo'] > 0 ? 'cargo' : 'abono',
            'cents' => (int) round(((float) $m['cargo'] + (float) $m['abono']) * 100),
            'kind' => match ($m['branch_kind']) {
                'corporativo' => 'corporativo',
                'operativa', 'agrupado' => 'sucursal',
                default => 'sin_sucursal',
            },
            'treatment' => $override ?? (string) $m['auto_treatment'],
            'manual' => $override !== null,
            'blocked' => in_array($status, [...R::CONCILIADOS, ...R::REVISION, R::DUPLICADO_UUID, 'transferencia', 'reverso'], true)
                || $m['rule_code'] === 'fondeo_intersucursal',
        ] + $m;
    }

    /**
     * Regla activa o inactiva con el mismo texto, modo y sentido (null = no existe).
     *
     * @param  array<string,mixed>  $l  línea del lote
     * @return array{id:int, same:bool, treatment:string}|null
     */
    private function existing(array $l): ?array
    {
        $rule = EstadoResultadosConceptRule::query()->where('match_normalized', ConceptCatalogService::normalize($l['text']))
            ->where('match_mode', $l['mode'])->where('direction', $l['direction'])->whereNull('account_slot')->orderBy('id')->first();

        return $rule === null ? null : [
            'id' => (int) $rule->id,
            'same' => $rule->active && in_array($l['field'], (array) $rule->fields, true) && $rule->treatment === $l['treatment'] && $rule->name === $l['name'],
            'treatment' => (string) $rule->treatment,
        ];
    }
}
