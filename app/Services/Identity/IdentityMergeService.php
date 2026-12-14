<?php

namespace App\Services\Identity;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeAlias;
use App\Models\EmployeeBranchAssignment;
use App\Models\EmployeeMatchRejection;
use App\Models\PeriodSummary;
use App\Models\User;
use App\Services\EmployeeNameCanonicalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Decisiones MANUALES de identidad de colaboradores (14-dic-2026).
 *
 * Problema que resuelve: la fusión automática por variante de escritura
 * (EmployeeNameCanonicalizer::buildCanonicalMap) exige ≥3 palabras idénticas,
 * así que un nombre de 3 palabras con UNA letra distinta («ROBERTO MEZAS
 * RIOS» en NOI / People vs «ROBERTO MEZAZ RIOS» en Lendus) nunca se
 * junta: la nómina queda en una fila sin ingresos y la cobranza/colocación/
 * cartera en otra sin nómina (oculta en Rentabilidad individual).
 *
 * Aquí el usuario decide en Colaboradores:
 *  - «Es la misma persona»: alias `employee_aliases` con source `manual_merge`
 *    (nombre de la otra persona → colaborador que conserva la identidad). Vale
 *    para TODOS los periodos.
 *  - «Son personas distintas»: rechazo en `employee_match_rejections`; la fusión
 *    automática ya no los junta aunque los nombres sean casi iguales.
 *
 * decisions() expone esas decisiones como mapa nombre→nombre canónico y pares
 * rechazados; buildCanonicalMap() las aplica, así que la radiografía, el Excel
 * de colaboradores, la API, Rentabilidad individual, Pareto y Colaboradores
 * usan la MISMA identidad sin cambiar cada consumidor.
 *
 * También respeta los alias `confirmed_match` (confirmación de coincidencia al
 * cargar archivos): son la misma decisión explícita del usuario, que antes solo
 * servía para la sucursal y no juntaba las cifras.
 */
class IdentityMergeService
{
    /** Fuentes de alias que significan «el usuario confirmó que es la misma persona». */
    public const MERGE_SOURCES = ['manual_merge', 'manual_rename', 'confirmed_match'];

    public const SOURCE_MANUAL_MERGE = 'manual_merge';

    /** Alias del nombre ANTERIOR de un registro renombrado al nombre correcto (deshacer lo restaura). */
    public const SOURCE_MANUAL_RENAME = 'manual_rename';

    /** Vigencia del memo estático (procesos largos: colas, octane). */
    private const MEMO_TTL_SECONDS = 30;

    /** @var array{forced: array<string,string>, rejected: array<string,true>}|null */
    private static ?array $memo = null;

    private static float $memoAt = 0.0;

    public function __construct(private readonly EmployeeNameCanonicalizer $names) {}

    /**
     * Decisiones vigentes, con memo corto. Nunca lanza: sin BD o sin tablas
     * (pruebas unitarias puras, migración pendiente) devuelve decisiones vacías.
     *
     * @return array{forced: array<string,string>, rejected: array<string,true>}
     */
    public static function cachedDecisions(): array
    {
        if (self::$memo !== null && (microtime(true) - self::$memoAt) < self::MEMO_TTL_SECONDS) {
            return self::$memo;
        }

        try {
            if (! app()->bound('db')) {
                return ['forced' => [], 'rejected' => []];
            }
            $decisions = app(self::class)->decisions();
        } catch (\Throwable) {
            return ['forced' => [], 'rejected' => []];
        }

        self::$memoAt = microtime(true);

        return self::$memo = $decisions;
    }

    /** Olvida el memo (tras guardar una decisión, o en pruebas). */
    public static function flush(): void
    {
        self::$memo = null;
        self::$memoAt = 0.0;
    }

    /**
     * Lee las decisiones de BD.
     *
     * forced: nombre normalizado → nombre normalizado canónico. Los alias forman
     * grupos (unión de nombres); la raíz es el colaborador elegido en una fusión
     * manual (el más antiguo si hay varios) y, sin fusión manual, el dueño del
     * alias con menor id.
     * rejected: pares de nombres distintos marcados como «personas distintas»
     * (llave "a|b" ordenada).
     *
     * @return array{forced: array<string,string>, rejected: array<string,true>}
     */
    public function decisions(): array
    {
        $rejected = $this->rejectedNamePairs();

        if (! Schema::hasTable('employee_aliases')) {
            return ['forced' => [], 'rejected' => $rejected];
        }

        $rows = DB::table('employee_aliases as ea')
            ->join('employees as e', 'e.id', '=', 'ea.employee_id')
            ->whereIn('ea.source', self::MERGE_SOURCES)
            ->orderBy('ea.id')
            ->get(['ea.alias_name', 'ea.source', 'e.id as owner_id', 'e.full_name as owner_name']);

        $parent = [];
        $find = function (string $x) use (&$parent, &$find): string {
            while (($parent[$x] ?? $x) !== $x) {
                $parent[$x] = $parent[$parent[$x]] ?? $parent[$x];
                $x = $parent[$x];
            }

            return $x;
        };

        // Prioridad de raíz: dueño de fusión manual (0) antes que confirmación (1); luego id menor.
        $priority = [];
        foreach ($rows as $r) {
            $alias = $this->names->normalize((string) $r->alias_name);
            $owner = $this->names->normalize((string) $r->owner_name);
            if ($alias === '' || $owner === '' || $alias === $owner || isset($rejected[self::pairKey($alias, $owner)])) {
                continue;
            }

            $rank = [in_array($r->source, [self::SOURCE_MANUAL_MERGE, self::SOURCE_MANUAL_RENAME], true) ? 0 : 1, (int) $r->owner_id];
            if (! isset($priority[$owner]) || $rank < $priority[$owner]) {
                $priority[$owner] = $rank;
            }
            $priority[$alias] ??= [2, PHP_INT_MAX];

            $parent[$alias] ??= $alias;
            $parent[$owner] ??= $owner;
            $ra = $find($alias);
            $ro = $find($owner);
            if ($ra !== $ro) {
                $parent[$ra] = $ro;
            }
        }

        $groups = [];
        foreach (array_keys($parent) as $name) {
            $groups[$find($name)][] = $name;
        }

        $forced = [];
        foreach ($groups as $members) {
            usort($members, fn ($a, $b) => $priority[$a] <=> $priority[$b] ?: strcmp($a, $b));
            $root = $members[0];
            foreach ($members as $m) {
                if ($m !== $root) {
                    $forced[$m] = $root;
                }
            }
        }

        return ['forced' => $forced, 'rejected' => $rejected];
    }

    /** Llave ordenada de un par de nombres normalizados. */
    public static function pairKey(string $a, string $b): string
    {
        return strcmp($a, $b) <= 0 ? "{$a}|{$b}" : "{$b}|{$a}";
    }

    /**
     * «Es la misma persona»: `$other` (o el nombre suelto `$aliasName`, p. ej. un
     * gestor de Lendus sin registro) y `$canonical` quedan como UNA persona en
     * todos los periodos, con el nombre que el usuario eligió como correcto
     * (`$correctName`; por defecto el de `$canonical`).
     *
     * Cada registro con otro nombre se renombra al correcto y su nombre anterior
     * queda como alias `manual_rename` (los datos ya cargados con ese nombre
     * siguen llegando a la persona; deshacer restaura el nombre). Un nombre sin
     * registro queda como alias `manual_merge` del colaborador.
     *
     * Efectos: escribe employees (nombre), employee_aliases, borra el rechazo
     * del par si existía, actualiza employee_branch_assignments (si hay
     * $branchId) y marca para recálculo las radiografías vigentes.
     *
     * @return array{aliases:int, assignments:int, renamed:int, name:string}
     */
    public function merge(Employee $canonical, ?Employee $other, ?string $aliasName, ?int $branchId, ?User $user, ?string $correctName = null): array
    {
        if ($other !== null && $other->id === $canonical->id) {
            throw new \InvalidArgumentException('Elige dos registros distintos.');
        }

        $aliasName = $aliasName !== null && trim($aliasName) !== '' ? mb_strtoupper(trim($aliasName), 'UTF-8') : null;
        if ($other === null && $aliasName === null) {
            throw new \InvalidArgumentException('Indica el registro que es la misma persona.');
        }

        $candidates = array_values(array_filter([$canonical->full_name, $other?->full_name, $aliasName]));
        $correct = mb_strtoupper(trim((string) ($correctName ?? $canonical->full_name)), 'UTF-8');
        $correctNorm = $this->names->normalize($correct);
        $allowed = array_map(fn ($n) => $this->names->normalize((string) $n), $candidates);
        if (! in_array($correctNorm, $allowed, true)) {
            throw new \InvalidArgumentException('El nombre correcto debe ser uno de los dos registros.');
        }
        if (count(array_unique($allowed)) < 2) {
            throw new \InvalidArgumentException('Los dos registros ya tienen el mismo nombre: ya cuentan como la misma persona.');
        }

        return DB::transaction(function () use ($canonical, $other, $aliasName, $branchId, $user, $correct, $correctNorm) {
            if ($other !== null) {
                EmployeeMatchRejection::query()
                    ->where('pair_key', EmployeeMatchRejection::pairKey($canonical->id, $other->id))
                    ->delete();
            }

            $aliases = 0;
            $renamed = 0;
            foreach (array_filter([$canonical, $other]) as $record) {
                $old = (string) $record->full_name;
                if ($this->names->normalize($old) === $correctNorm) {
                    continue;
                }
                $this->saveAlias($record->id, $old, self::SOURCE_MANUAL_RENAME, $user);
                $record->forceFill(['full_name' => $correct, 'normalized_name' => $correctNorm])->save();
                $aliases++;
                $renamed++;
            }

            if ($aliasName !== null && $this->names->normalize($aliasName) !== $correctNorm) {
                $this->saveAlias($canonical->id, $aliasName, self::SOURCE_MANUAL_MERGE, $user);
                $aliases++;
            }

            $assignments = 0;
            if ($branchId !== null) {
                $assignments = $this->alignBranch($canonical, $other, $branchId, $user);
            }

            $this->afterChange(array_filter([$canonical->id, $other?->id]));

            return ['aliases' => $aliases, 'assignments' => $assignments, 'renamed' => $renamed, 'name' => $correct];
        });
    }

    private function saveAlias(int $employeeId, string $name, string $source, ?User $user): void
    {
        EmployeeAlias::query()->updateOrCreate(
            ['employee_id' => $employeeId, 'normalized_alias' => mb_substr($this->names->normalize($name), 0, 191)],
            [
                'alias_name' => mb_strtoupper(trim($name), 'UTF-8'),
                'source' => $source,
                'confidence' => 1.00,
                'created_by' => $user?->id,
            ]
        );
    }

    /**
     * «Son personas distintas»: quita las fusiones entre ambos nombres y registra
     * el rechazo (la fusión automática ya no los junta).
     */
    public function separate(Employee $a, Employee $b, string $reason, ?User $user): void
    {
        if ($a->id === $b->id) {
            throw new \InvalidArgumentException('Elige dos registros distintos.');
        }

        DB::transaction(function () use ($a, $b, $reason, $user) {
            // Si al unirlos se corrigió el nombre de alguno, recupera su nombre anterior.
            foreach (EmployeeAlias::query()->whereIn('employee_id', [$a->id, $b->id])->where('source', self::SOURCE_MANUAL_RENAME)->get() as $renamed) {
                Employee::query()->whereKey($renamed->employee_id)->update([
                    'full_name' => $renamed->alias_name,
                    'normalized_name' => $this->names->normalize((string) $renamed->alias_name),
                ]);
                $renamed->delete();
            }
            $a->refresh();
            $b->refresh();

            $normA = $this->names->normalize((string) $a->full_name);
            $normB = $this->names->normalize((string) $b->full_name);

            EmployeeAlias::query()
                ->whereIn('source', self::MERGE_SOURCES)
                ->where(fn ($q) => $q
                    ->where(fn ($q) => $q->where('employee_id', $a->id)->where('normalized_alias', $normB))
                    ->orWhere(fn ($q) => $q->where('employee_id', $b->id)->where('normalized_alias', $normA)))
                ->delete();

            EmployeeMatchRejection::query()->updateOrCreate(
                ['pair_key' => EmployeeMatchRejection::pairKey($a->id, $b->id)],
                [
                    'employee_id_a' => min($a->id, $b->id),
                    'employee_id_b' => max($a->id, $b->id),
                    'reason' => mb_substr('Colaboradores: personas distintas. '.$reason, 0, 500),
                    'created_by' => $user?->id,
                ]
            );

            $this->afterChange([$a->id, $b->id]);
        });
    }

    /**
     * Deshace una unión: borra el alias y, si el registro se había renombrado,
     * le devuelve su nombre anterior. Las sucursales fijadas no se revierten.
     */
    public function undo(EmployeeAlias $alias): void
    {
        if (! in_array($alias->source, self::MERGE_SOURCES, true)) {
            throw new \InvalidArgumentException('Ese vínculo no es una fusión de identidad.');
        }

        DB::transaction(function () use ($alias) {
            $ownerId = (int) $alias->employee_id;
            if ($alias->source === self::SOURCE_MANUAL_RENAME) {
                Employee::query()->whereKey($ownerId)->update([
                    'full_name' => $alias->alias_name,
                    'normalized_name' => $this->names->normalize((string) $alias->alias_name),
                ]);
            }
            $alias->delete();
            $this->afterChange([$ownerId]);
        });
    }

    /**
     * Fusiones vigentes (más recientes primero) para mostrarlas y poder deshacerlas.
     *
     * @return list<array<string,mixed>>
     */
    public function merges(): array
    {
        if (! Schema::hasTable('employee_aliases')) {
            return [];
        }

        return DB::table('employee_aliases as ea')
            ->join('employees as e', 'e.id', '=', 'ea.employee_id')
            ->leftJoin('users as u', 'u.id', '=', 'ea.created_by')
            ->whereIn('ea.source', self::MERGE_SOURCES)
            ->orderByDesc('ea.updated_at')
            ->limit(300)
            ->get(['ea.id', 'ea.alias_name', 'ea.source', 'ea.updated_at', 'e.id as employee_id', 'e.full_name', 'u.name as user_name'])
            ->filter(fn ($r) => $this->names->normalize((string) $r->alias_name) !== $this->names->normalize((string) $r->full_name))
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'employee_id' => (int) $r->employee_id,
                'employee_name' => $r->full_name,
                'alias_name' => $r->alias_name,
                'source' => $r->source,
                'source_label' => match ($r->source) {
                    self::SOURCE_MANUAL_RENAME => 'Unido en Colaboradores (nombre corregido)',
                    self::SOURCE_MANUAL_MERGE => 'Unido en Colaboradores',
                    default => 'Confirmado al cargar archivos',
                },
                'user_name' => $r->user_name,
                'updated_at' => $r->updated_at,
            ])
            ->values()
            ->all();
    }

    /**
     * Pares «personas distintas» por llave de ids (para no volver a sugerirlos).
     *
     * @return array<string,true>
     */
    public function rejectedIdPairs(): array
    {
        if (! Schema::hasTable('employee_match_rejections')) {
            return [];
        }

        return DB::table('employee_match_rejections')->pluck('pair_key')
            ->mapWithKeys(fn ($k) => [(string) $k => true])->all();
    }

    /**
     * Pares de NOMBRES distintos con rechazo registrado.
     *
     * @return array<string,true>
     */
    private function rejectedNamePairs(): array
    {
        if (! Schema::hasTable('employee_match_rejections')) {
            return [];
        }

        $out = [];
        DB::table('employee_match_rejections as r')
            ->join('employees as a', 'a.id', '=', 'r.employee_id_a')
            ->join('employees as b', 'b.id', '=', 'r.employee_id_b')
            ->get(['a.full_name as a', 'b.full_name as b'])
            ->each(function ($r) use (&$out) {
                $a = $this->names->normalize((string) $r->a);
                $b = $this->names->normalize((string) $r->b);
                if ($a !== '' && $b !== '' && $a !== $b) {
                    $out[self::pairKey($a, $b)] = true;
                }
            });

        return $out;
    }

    /**
     * Fija la sucursal elegida en cada periodo donde alguno de los dos registros
     * tenga asignación (ambos registros quedan con la misma sucursal, manual).
     */
    private function alignBranch(Employee $canonical, ?Employee $other, int $branchId, ?User $user): int
    {
        $branch = Branch::query()->findOrFail($branchId);
        $ids = array_values(array_filter([$canonical->id, $other?->id]));
        $periodIds = EmployeeBranchAssignment::query()->whereIn('employee_id', $ids)->distinct()->pluck('period_id');
        $label = $other?->full_name ?? 'otro nombre';
        $count = 0;

        foreach ($periodIds as $periodId) {
            foreach ($ids as $employeeId) {
                EmployeeBranchAssignment::query()->updateOrCreate(
                    ['period_id' => $periodId, 'employee_id' => $employeeId],
                    [
                        'branch_id' => $branch->id,
                        'source_type' => 'manual',
                        'source_reference' => 'Colaboradores: misma persona',
                        'match_type' => 'manual',
                        'confidence' => 1.00,
                        'was_manual_reviewed' => true,
                        'notes' => mb_substr("Misma persona: {$canonical->full_name} = {$label}. Sucursal {$branch->name}".($user ? " (por {$user->name})" : '').'.', 0, 1000),
                    ]
                );
                $count++;
            }
        }

        return $count;
    }

    /**
     * Tras una decisión: olvida el memo, toca los empleados (caché del
     * directorio) y las radiografías vigentes (las cachés de KPIs por
     * colaborador, reporte, Pareto y tendencias usan summary.updated_at en la
     * llave, así que se recalculan con la nueva identidad).
     *
     * @param  list<int>  $employeeIds
     */
    private function afterChange(array $employeeIds): void
    {
        self::flush();

        if ($employeeIds !== []) {
            Employee::query()->whereIn('id', $employeeIds)->update(['updated_at' => now()]);
        }

        PeriodSummary::query()
            ->where('status', 'generated')
            ->whereNull('invalidated_at')
            ->update(['updated_at' => now()]);
    }
}
