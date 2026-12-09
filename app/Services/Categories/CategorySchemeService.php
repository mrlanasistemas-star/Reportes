<?php

namespace App\Services\Categories;

use App\Models\CategoryScheme;
use App\Models\Employee;
use App\Models\Period;
use App\Models\User;
use App\Services\HardData\HardDataService;
use App\Services\People\PeopleMatcher;
use App\Services\People\PeopleRosterClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Altas, cambios y validación de los esquemas del módulo «Categorías», más lo
 * que la pantalla necesita (catálogo de puestos e indicadores y la vista previa
 * de cómo quedaría repartido el personal con un esquema antes de guardarlo).
 */
class CategorySchemeService
{
    private const MAX_LEVELS = 8;

    private const MAX_CONDITIONS = 4;

    public function __construct(
        private readonly EmployeeCategoryService $categories,
        private readonly HardDataService $hardData,
        private readonly PeopleRosterClient $people,
    ) {}

    /** Todo lo que pinta la página. */
    public function payload(): array
    {
        $current = BranchCategoryThresholds::current();

        return [
            'branch' => [
                'levels' => collect(BranchCategoryThresholds::LABELS)->map(fn (string $label, string $key) => [
                    'key' => $key, 'label' => $label, 'color' => BranchCategoryThresholds::COLORS[$key],
                    'min' => $current[$key] ?? null, 'default_min' => BranchCategoryThresholds::DEFAULTS[$key] ?? null,
                ])->values()->all(),
                'customized' => BranchCategoryThresholds::isCustomized(),
            ],
            'employee' => CategoryScheme::query()->where('target', CategoryScheme::TARGET_EMPLOYEE)
                ->orderByDesc('is_default')->orderBy('sort_order')->orderBy('id')->get()
                ->map(fn (CategoryScheme $s) => $this->present($s))->all(),
            'metrics' => CategoryMetricCatalog::forUi(),
            'operators' => collect(CategoryMetricCatalog::OPERATORS)->map(fn ($symbol, $key) => ['key' => $key, 'symbol' => $symbol])->values()->all(),
            'positions' => $this->positions(),
            'periods' => collect($this->hardData->periods())->where('type', 'monthly')->take(12)->values()->all(),
        ];
    }

    /** @param  array<string, mixed>  $input  DIAMANTE, MASTER, SENIOR y JUNIOR → mínimo. */
    public function updateBranch(array $input, ?User $user): void
    {
        $thresholds = [];

        foreach (array_keys(BranchCategoryThresholds::DEFAULTS) as $key) {
            if (! is_numeric($input[$key] ?? null)) {
                throw ValidationException::withMessages([$key => 'Escribe el EBITDA mínimo de '.BranchCategoryThresholds::LABELS[$key].'.']);
            }

            $thresholds[$key] = round((float) $input[$key], 2);
        }

        if (! BranchCategoryThresholds::valid($thresholds)) {
            throw ValidationException::withMessages(['levels' => 'Los mínimos deben ir de mayor a menor: Diamante > Master > Senior > Junior.']);
        }

        $scheme = CategoryScheme::query()->firstOrNew(['target' => CategoryScheme::TARGET_BRANCH]);
        $scheme->fill([
            'name' => $scheme->name ?: 'Sucursales',
            'description' => $scheme->description ?: 'Categoría de la sucursal según su EBITDA del periodo.',
            'is_default' => true, 'is_active' => true,
            'levels' => BranchCategoryThresholds::toLevels($thresholds),
            'updated_by' => $user?->id,
        ])->save();

        BranchCategoryThresholds::flush();
    }

    public function restoreBranchDefaults(?User $user): void
    {
        $this->updateBranch(BranchCategoryThresholds::DEFAULTS, $user);
    }

    /** Crea o actualiza un esquema de colaboradores. */
    public function saveEmployee(array $input, ?CategoryScheme $scheme, ?User $user): CategoryScheme
    {
        $data = $this->validateEmployee($input, $scheme);

        $saved = DB::transaction(function () use ($data, $scheme, $user) {
            $scheme ??= new CategoryScheme(['target' => CategoryScheme::TARGET_EMPLOYEE, 'is_default' => false]);
            $scheme->fill($data + ['updated_by' => $user?->id]);

            if (! $scheme->exists) {
                $scheme->sort_order = (int) CategoryScheme::query()->where('target', CategoryScheme::TARGET_EMPLOYEE)->max('sort_order') + 1;
            }

            $scheme->save();

            return $scheme;
        });

        $this->categories->flush();

        return $saved;
    }

    public function deleteEmployee(CategoryScheme $scheme): void
    {
        if ($scheme->target !== CategoryScheme::TARGET_EMPLOYEE || $scheme->is_default) {
            throw ValidationException::withMessages(['scheme' => 'El esquema General no se puede eliminar: es el que aplica cuando un puesto no tiene uno propio.']);
        }

        $scheme->delete();
        $this->categories->flush();
    }

    /**
     * Cómo quedaría repartido el personal de un periodo con un esquema (guardado
     * o en edición). No guarda nada.
     */
    public function preview(array $input, ?CategoryScheme $scheme, Period $period): array
    {
        $data = $this->validateEmployee($input, $scheme);
        $isDefault = (bool) ($scheme?->is_default);
        $positions = $data['positions'] ?? [];
        $taken = CategoryScheme::query()->where('target', CategoryScheme::TARGET_EMPLOYEE)->where('is_active', true)
            ->where('is_default', false)->when($scheme, fn ($q) => $q->where('id', '!=', $scheme->id))
            ->pluck('positions')->flatten()->map(fn ($p) => EmployeeCategoryService::normalizePosition($p))->all();

        $rows = collect($this->hardData->rowsFor($period, null)['rows'])->filter(function (array $row) use ($isDefault, $positions, $taken) {
            $position = EmployeeCategoryService::normalizePosition($row['position'] ?? null);

            return $isDefault
                ? ! ($row['support'] ?? false) && ! in_array($position, $taken, true)
                : in_array($position, $positions, true);
        });

        $buckets = [];
        foreach ($data['levels'] as $level) {
            $buckets[$level['key']] = ['key' => $level['key'], 'label' => $level['label'], 'color' => $level['color'], 'count' => 0, 'people' => []];
        }

        foreach ($rows as $row) {
            $level = $this->categories->evaluate($data['levels'], $this->categories->metricsFor($row, $period, $data['levels']));
            $buckets[$level['key']]['count']++;

            if (count($buckets[$level['key']]['people']) < 6) {
                $buckets[$level['key']]['people'][] = ['name' => $row['name'], 'branch' => $row['branch']];
            }
        }

        return [
            'period' => $this->hardData->describePeriod($period),
            'total' => $rows->count(),
            'levels' => array_values($buckets),
        ];
    }

    /**
     * Puestos conocidos (People si hay conexión; si no, los de Reportería) con
     * cuántas personas activas tienen y qué esquema los usa ya.
     *
     * @return list<array{key:string,label:string,count:int,scheme_id:?int,scheme:?string}>
     */
    public function positions(): array
    {
        $counts = [];
        $roster = $this->people->roster();

        if ($roster['people'] !== []) {
            foreach ($roster['people'] as $person) {
                if (! $person['is_baja'] && ($label = PeopleMatcher::position($person['position'])) !== null) {
                    $counts[$label] = ($counts[$label] ?? 0) + 1;
                }
            }
        } else {
            foreach (Employee::query()->whereNotNull('position')->where('position', '!=', '')->pluck('position') as $position) {
                if (($label = PeopleMatcher::position($position)) !== null) {
                    $counts[$label] = ($counts[$label] ?? 0) + 1;
                }
            }
        }

        $owners = [];
        foreach (CategoryScheme::query()->where('target', CategoryScheme::TARGET_EMPLOYEE)->where('is_default', false)->get() as $scheme) {
            foreach ((array) $scheme->positions as $position) {
                $key = EmployeeCategoryService::normalizePosition($position);
                $owners[$key] = ['scheme_id' => $scheme->id, 'scheme' => $scheme->name];
                // Un puesto guardado que hoy nadie tiene sigue apareciendo en la lista.
                $known = array_map(EmployeeCategoryService::normalizePosition(...), array_keys($counts));
                if (! in_array($key, $known, true)) {
                    $counts[$position] = 0;
                }
            }
        }

        $out = [];
        foreach ($counts as $label => $count) {
            $key = EmployeeCategoryService::normalizePosition($label);
            $out[$key] ??= ['key' => $key, 'label' => $label, 'count' => 0] + ($owners[$key] ?? ['scheme_id' => null, 'scheme' => null]);
            $out[$key]['count'] += $count;
        }

        usort($out, fn ($a, $b) => $b['count'] <=> $a['count'] ?: strcmp($a['label'], $b['label']));

        return array_values($out);
    }

    private function present(CategoryScheme $s): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'description' => $s->description,
            'positions' => array_values((array) $s->positions),
            'is_default' => $s->is_default,
            'is_active' => $s->is_active,
            'levels' => array_values((array) $s->levels),
            'updated_at' => $s->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{name:string, description:?string, positions:?list<string>, is_active:bool, levels:list<array>}
     */
    private function validateEmployee(array $input, ?CategoryScheme $scheme): array
    {
        $errors = [];
        $isDefault = (bool) ($scheme?->is_default);
        $name = trim((string) ($input['name'] ?? ''));

        if ($name === '' || mb_strlen($name) > 120) {
            $errors['name'] = 'Ponle un nombre al esquema (máximo 120 caracteres).';
        }

        // Puestos: solo para esquemas por puesto; el General aplica a «los demás».
        $positions = [];
        if (! $isDefault) {
            foreach ((array) ($input['positions'] ?? []) as $position) {
                $label = PeopleMatcher::position(is_string($position) ? $position : null);
                if ($label !== null) {
                    $positions[EmployeeCategoryService::normalizePosition($label)] = $label;
                }
            }

            if ($positions === []) {
                $errors['positions'] = 'Elige al menos un puesto al que aplica este esquema.';
            } else {
                $others = CategoryScheme::query()->where('target', CategoryScheme::TARGET_EMPLOYEE)->where('is_default', false)
                    ->when($scheme, fn ($q) => $q->where('id', '!=', $scheme->id))->get();

                foreach ($others as $other) {
                    $clash = array_intersect(array_keys($positions), array_map(EmployeeCategoryService::normalizePosition(...), (array) $other->positions));
                    if ($clash !== []) {
                        $errors['positions'] = sprintf('El puesto «%s» ya está en el esquema «%s». Un puesto solo puede tener un esquema.', $positions[reset($clash)], $other->name);
                        break;
                    }
                }
            }
        }

        $rawLevels = array_values(array_filter((array) ($input['levels'] ?? []), 'is_array'));
        $levels = [];

        if (count($rawLevels) < 2 || count($rawLevels) > self::MAX_LEVELS) {
            $errors['levels'] = 'Define entre 2 y '.self::MAX_LEVELS.' niveles (el último es «el resto»).';
        }

        $last = count($rawLevels) - 1;
        foreach ($rawLevels as $i => $raw) {
            $label = trim((string) ($raw['label'] ?? ''));
            $key = EmployeeCategoryService::levelKey($label);
            $color = (string) ($raw['color'] ?? '');

            if ($label === '' || mb_strlen($label) > 40 || $key === '') {
                $errors["levels.$i.label"] = 'Ponle nombre al nivel '.($i + 1).' (máximo 40 caracteres).';

                continue;
            }

            if (isset($levels[$key])) {
                $errors["levels.$i.label"] = "Hay dos niveles llamados «{$label}».";

                continue;
            }

            if ($key === EmployeeCategoryService::SUPPORT['key']) {
                $errors["levels.$i.label"] = '«Sin cartera» está reservado para quien no tiene esquema; usa otro nombre.';

                continue;
            }

            if (preg_match('/^#[0-9a-fA-F]{6}$/', $color) !== 1) {
                $color = '#64748b';
            }

            $conditions = [];
            if ($i !== $last) {
                foreach (array_values(array_filter((array) ($raw['conditions'] ?? []), 'is_array')) as $c) {
                    $metric = (string) ($c['metric'] ?? '');
                    $op = (string) ($c['op'] ?? '');

                    if (! CategoryMetricCatalog::exists($metric) || ! isset(CategoryMetricCatalog::OPERATORS[$op]) || ! is_numeric($c['value'] ?? null)) {
                        $errors["levels.$i.conditions"] = "Revisa las condiciones de «{$label}»: cada una necesita indicador, comparación y un número.";

                        continue 2;
                    }

                    $conditions[] = ['metric' => $metric, 'op' => $op, 'value' => round((float) $c['value'], 4)];
                }

                if ($conditions === [] || count($conditions) > self::MAX_CONDITIONS) {
                    $errors["levels.$i.conditions"] = $conditions === []
                        ? "«{$label}» necesita al menos una condición. Solo el último nivel va sin condiciones."
                        : "«{$label}» admite máximo ".self::MAX_CONDITIONS.' condiciones.';
                }
            }

            $levels[$key] = ['key' => $key, 'label' => $label, 'color' => strtolower($color), 'conditions' => $conditions];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $description = trim((string) ($input['description'] ?? ''));

        return [
            'name' => $name,
            'description' => $description === '' ? null : mb_substr($description, 0, 500),
            'positions' => $isDefault ? null : array_values($positions),
            'is_active' => $isDefault ? true : (bool) ($input['is_active'] ?? true),
            'levels' => array_values($levels),
        ];
    }
}
