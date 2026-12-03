<?php

namespace App\Services\EstadoResultados\Classification;

use App\Models\EstadoResultados\EstadoResultadosClassification;
use App\Models\EstadoResultados\EstadoResultadosConceptRule;
use App\Models\EstadoResultados\EstadoResultadosConceptRuleLog;
use App\Models\EstadoResultados\EstadoResultadosConceptType;
use App\Models\EstadoResultados\EstadoResultadosConceptTypeLog;
use App\Services\EstadoResultados\Reporting\PeriodLockGuard;
use App\Services\EstadoResultados\Support\Treatment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tipos de gasto e ingreso del Estado de Resultados (02-dic-2026): catálogo GLOBAL administrable
 * («Software y suscripciones», «Publicidad», «Intereses bancarios cobrados»…). Cada tipo dice a qué
 * tratamiento/sección del ER va.
 *
 * - Las reglas del catálogo de conceptos y las clasificaciones manuales pueden apuntar a un tipo
 *   (concept_type_id): el tratamiento sale del tipo y la línea del ER lleva el nombre del tipo.
 * - Cambiar el tratamiento de un tipo:
 *     · reglas: su tratamiento cambia ⇒ cambia la firma del catálogo (ConceptCatalogService::signature)
 *       ⇒ RulesRefreshService reprocesa SÓLO los periodos abiertos;
 *     · clasificaciones manuales vigentes con ese tipo: se agrega una fila nueva a la bitácora
 *       append-only en los periodos NO aprobados (nunca se pisan periodos aprobados).
 * - Desactivar un tipo sólo deja de ofrecerlo al clasificar: lo ya clasificado con él sigue igual.
 * - Sin tipo, todo funciona exactamente como antes.
 */
class ConceptTypeService
{
    /** Naturaleza del tipo (sólo para agrupar en pantalla). */
    public const KINDS = [
        'gasto' => 'Gastos',
        'ingreso' => 'Ingresos',
        'otro' => 'Otros (fuera del Estado de Resultados)',
    ];

    /** Tonos visuales permitidos para el color opcional. */
    public const COLORS = ['success', 'info', 'warning', 'danger', 'muted'];

    /**
     * ¿Existe la tabla de tipos? (memorizado por proceso; sin migración no hay tipos).
     */
    public static function available(): bool
    {
        static $ok = null;

        return $ok ??= Schema::hasTable('estado_resultados_concept_types');
    }

    /** Tratamientos que un tipo puede tener (asignables, menos «Requiere revisión»). */
    public static function treatments(): array
    {
        return array_values(array_filter(Treatment::ASSIGNABLE, fn ($t) => $t !== Treatment::PENDIENTE));
    }

    /**
     * Qué afecta un tratamiento en la cascada del ER (EBITDA → EBIT → EBT → utilidad → retiros),
     * derivado de Treatment (misma fuente que web, Excel y PDF).
     *
     * @param  string  $treatment  clave del tratamiento
     * @return array{key:string, label:string, section:string}
     */
    public static function impact(string $treatment): array
    {
        $section = ($c = Treatment::category($treatment)) !== null ? Treatment::CATEGORIES[$c] : 'Fuera del Estado de Resultados';

        return match (true) {
            $treatment === Treatment::PENDIENTE => ['key' => 'pendiente', 'label' => 'Queda pendiente de revisión: no suma a ninguna línea', 'section' => 'Pendiente'],
            in_array(Treatment::line($treatment), ['opex_sucursales', 'nomina_sucursales', 'opex_corporativo', 'nomina_corporativa'], true) => ['key' => 'ebitda', 'label' => 'Reduce el EBITDA (y con él EBIT, EBT y utilidad)', 'section' => $section],
            $treatment === Treatment::INGRESO_NO_OPERATIVO => ['key' => 'ebt', 'label' => 'Aumenta el EBT (no toca EBITDA ni EBIT)', 'section' => $section],
            Treatment::line($treatment) === 'financiero' => ['key' => 'ebt', 'label' => 'Reduce el EBT (no toca EBITDA ni EBIT)', 'section' => $section],
            Treatment::line($treatment) === 'retiros' => ['key' => 'despues_utilidad', 'label' => 'Se resta después de la utilidad neta (no toca EBITDA, EBIT ni EBT)', 'section' => $section],
            default => ['key' => 'fuera', 'label' => 'Fuera del Estado de Resultados: no es ingreso ni gasto', 'section' => $section],
        };
    }

    // ───────────────────────────────────────────────────────────────────
    // Lectura
    // ───────────────────────────────────────────────────────────────────

    /** @return list<array<string,mixed>> todos los tipos (activos e inactivos) para la pantalla. */
    public function list(): array
    {
        if (! self::available()) {
            return [];
        }
        $rules = Schema::hasColumn('estado_resultados_concept_rules', 'concept_type_id')
            ? EstadoResultadosConceptRule::query()->whereNotNull('concept_type_id')->selectRaw('concept_type_id, count(*) as n')->groupBy('concept_type_id')->pluck('n', 'concept_type_id')->all()
            : [];

        return EstadoResultadosConceptType::query()->with(['creator:id,name', 'editor:id,name'])
            ->orderByDesc('active')->orderBy('sort')->orderBy('name')->orderBy('id')
            ->get()->map(fn ($t) => $this->present($t, (int) ($rules[$t->id] ?? 0)))->all();
    }

    /**
     * Tipos vigentes (no borrados, activos o no) por id: lo que necesitan el catálogo y el ER.
     *
     * @return array<int, array{id:int, name:string, kind:string, treatment:string, active:bool}>
     */
    public function lookup(): array
    {
        if (! self::available()) {
            return [];
        }
        $out = [];
        foreach (EstadoResultadosConceptType::query()->orderBy('id')->get(['id', 'name', 'kind', 'treatment', 'active']) as $t) {
            $out[(int) $t->id] = ['id' => (int) $t->id, 'name' => (string) $t->name, 'kind' => (string) $t->kind, 'treatment' => (string) $t->treatment, 'active' => (bool) $t->active];
        }

        return $out;
    }

    /**
     * Tipo usable para clasificar: existe (no borrado) y está activo, o es el que ya tenía
     * el registro que se edita ($current).
     *
     * @param  int  $id  tipo pedido
     * @param  int|null  $current  tipo que ya tenía la regla/clasificación
     *
     * @throws \InvalidArgumentException tipo inexistente o desactivado
     */
    public function usable(int $id, ?int $current = null): EstadoResultadosConceptType
    {
        $type = self::available() ? EstadoResultadosConceptType::query()->find($id) : null;
        if ($type === null) {
            throw new \InvalidArgumentException('Ese tipo de gasto/ingreso ya no existe. Elige otro de la lista.');
        }
        if (! $type->active && $current !== $type->id) {
            throw new \InvalidArgumentException('El tipo «'.$type->name.'» está desactivado: actívalo en «Tipos de gasto e ingreso» o elige otro.');
        }
        if (! Treatment::isAssignable($type->treatment)) {
            throw new \InvalidArgumentException('El tipo «'.$type->name.'» no tiene un destino válido en el Estado de Resultados.');
        }

        return $type;
    }

    /**
     * Bitácora de cambios de un tipo (más reciente primero).
     *
     * @param  EstadoResultadosConceptType  $type  tipo
     * @return list<array<string,mixed>>
     */
    public function logs(EstadoResultadosConceptType $type): array
    {
        return EstadoResultadosConceptTypeLog::query()->with('user:id,name')->where('type_id', $type->id)->orderByDesc('id')->get()
            ->map(fn ($l) => [
                'action' => $l->action, 'user' => $l->user?->name,
                'at' => $l->created_at?->timezone('America/Mexico_City')->format('d/m/Y H:i'),
                'before' => $l->before, 'after' => $l->after,
            ])->all();
    }

    /**
     * Opciones del formulario: naturalezas, tratamientos permitidos (con su efecto) y colores.
     *
     * @return array<string, mixed>
     */
    public static function options(): array
    {
        return [
            'kinds' => array_map(fn ($k, $v) => ['key' => $k, 'label' => $v], array_keys(self::KINDS), self::KINDS),
            'treatments' => array_map(fn ($t) => ['key' => $t, 'label' => Treatment::label($t), 'impact' => self::impact($t)], self::treatments()),
            'colors' => self::COLORS,
        ];
    }

    /**
     * Presentación para la pantalla (etiquetas y efecto en el ER incluidos).
     *
     * @param  EstadoResultadosConceptType  $t  tipo
     * @param  int  $rulesCount  reglas del catálogo que lo usan
     * @return array<string, mixed>
     */
    public function present(EstadoResultadosConceptType $t, int $rulesCount = 0): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'kind' => $t->kind,
            'kind_label' => self::KINDS[$t->kind] ?? $t->kind,
            'treatment' => $t->treatment,
            'treatment_label' => Treatment::label($t->treatment),
            'impact' => self::impact($t->treatment),
            'description' => $t->description,
            'color' => $t->color,
            'icon' => $t->icon,
            'sort' => (int) $t->sort,
            'active' => (bool) $t->active,
            'rules_count' => $rulesCount,
            'created_by' => $t->creator?->name,
            'updated_by' => $t->editor?->name,
            'updated_at' => $t->updated_at?->timezone('America/Mexico_City')->format('d/m/Y H:i'),
        ];
    }

    // ───────────────────────────────────────────────────────────────────
    // Escritura (con bitácora)
    // ───────────────────────────────────────────────────────────────────

    /**
     * Crea un tipo validado y registra «creado» en la bitácora.
     *
     * @param  array  $input  datos del formulario
     * @param  int|null  $userId  usuario
     *
     * @throws \InvalidArgumentException datos inválidos
     */
    public function create(array $input, ?int $userId): EstadoResultadosConceptType
    {
        $data = $this->validated($input, null);

        return DB::transaction(function () use ($data, $userId) {
            $type = EstadoResultadosConceptType::query()->create($data + ['created_by' => $userId, 'updated_by' => $userId]);
            $this->log($type, 'creado', null, $this->snapshot($type), $userId);

            return $type;
        });
    }

    /**
     * Edita un tipo. Si cambia el tratamiento, lo propaga a sus reglas (cambia la firma del
     * catálogo ⇒ se reprocesan sólo periodos abiertos) y a las clasificaciones manuales vigentes
     * de periodos NO aprobados (fila nueva en la bitácora append-only).
     *
     * @param  EstadoResultadosConceptType  $type  tipo
     * @param  array  $input  datos del formulario
     * @param  int|null  $userId  usuario
     * @return array{type:EstadoResultadosConceptType, rules:int, classifications:int, locked_periods:int}
     *
     * @throws \InvalidArgumentException datos inválidos
     */
    public function update(EstadoResultadosConceptType $type, array $input, ?int $userId): array
    {
        $data = $this->validated($input, $type);

        return DB::transaction(function () use ($type, $data, $userId) {
            $before = $this->snapshot($type);
            $oldTreatment = (string) $type->treatment;
            $type->fill($data + ['updated_by' => $userId]);
            if (! $type->isDirty(array_keys($data))) {
                return ['type' => $type, 'rules' => 0, 'classifications' => 0, 'locked_periods' => 0];
            }
            $type->save();
            $this->log($type, 'editado', $before, $this->snapshot($type), $userId);
            $out = ['type' => $type, 'rules' => 0, 'classifications' => 0, 'locked_periods' => 0];
            if ($oldTreatment !== $type->treatment) {
                $out['rules'] = $this->propagateToRules($type, $oldTreatment, $userId);
                [$out['classifications'], $out['locked_periods']] = $this->propagateToClassifications($type, $oldTreatment, $userId);
            }

            return $out;
        });
    }

    /**
     * Activa o desactiva un tipo (sin cambio ⇒ nada). Desactivar sólo deja de ofrecerlo: lo ya
     * clasificado con él sigue igual (no cambia ninguna firma).
     *
     * @param  EstadoResultadosConceptType  $type  tipo
     * @param  bool  $active  nuevo estado
     * @param  int|null  $userId  usuario
     */
    public function setActive(EstadoResultadosConceptType $type, bool $active, ?int $userId): EstadoResultadosConceptType
    {
        if ($type->active === $active) {
            return $type;
        }

        return DB::transaction(function () use ($type, $active, $userId) {
            $before = $this->snapshot($type);
            $type->forceFill(['active' => $active, 'updated_by' => $userId])->save();
            $this->log($type, $active ? 'activado' : 'desactivado', $before, $this->snapshot($type), $userId);

            return $type;
        });
    }

    /**
     * Borrado lógico; sólo si ninguna regla ni clasificación lo usa (si no, conviene desactivarlo).
     *
     * @param  EstadoResultadosConceptType  $type  tipo
     * @param  int|null  $userId  usuario
     *
     * @throws \InvalidArgumentException el tipo está en uso
     */
    public function delete(EstadoResultadosConceptType $type, ?int $userId): void
    {
        $inRules = EstadoResultadosConceptRule::query()->where('concept_type_id', $type->id)->exists();
        $inManual = EstadoResultadosClassification::query()->where('concept_type_id', $type->id)->exists();
        if ($inRules || $inManual) {
            throw new \InvalidArgumentException('El tipo «'.$type->name.'» ya se usa en '.($inRules ? 'reglas del catálogo' : 'clasificaciones manuales').': desactívalo en lugar de borrarlo para conservar el historial.');
        }
        DB::transaction(function () use ($type, $userId) {
            $before = $this->snapshot($type);
            $type->forceFill(['updated_by' => $userId])->save();
            $type->delete();
            $this->log($type, 'borrado', $before, null, $userId);
        });
    }

    // ───────────────────────────────────────────────────────────────────
    // Propagación del tratamiento
    // ───────────────────────────────────────────────────────────────────

    /**
     * Sincroniza la columna `treatment` de las reglas del tipo (el clasificador ya lee el del
     * tipo; la columna queda coherente para lecturas directas) y lo registra en su bitácora.
     *
     * @return int reglas actualizadas
     */
    private function propagateToRules(EstadoResultadosConceptType $type, string $old, ?int $userId): int
    {
        $count = 0;
        foreach (EstadoResultadosConceptRule::query()->where('concept_type_id', $type->id)->get() as $rule) {
            $before = $rule->only(['name', 'treatment', 'concept_type_id', 'split_mode', 'split_value']);
            $rule->forceFill(['treatment' => $type->treatment, 'updated_by' => $userId])->save();
            EstadoResultadosConceptRuleLog::query()->create([
                'rule_id' => $rule->id, 'action' => 'editada', 'before' => $before,
                'after' => $rule->only(['name', 'treatment', 'concept_type_id', 'split_mode', 'split_value'])
                    + ['motivo' => 'El tipo «'.$type->name.'» cambió de «'.Treatment::label($old).'» a «'.Treatment::label($type->treatment).'».'],
                'user_id' => $userId,
            ]);
            $count++;
        }

        return $count;
    }

    /**
     * Clasificaciones manuales VIGENTES con este tipo (última fila por huella) en periodos no
     * aprobados: agrega una fila nueva con el tratamiento nuevo (append-only). Los aprobados no se tocan.
     *
     * @return array{0:int, 1:int} [clasificaciones nuevas, periodos aprobados omitidos]
     */
    private function propagateToClassifications(EstadoResultadosConceptType $type, string $old, ?int $userId): array
    {
        if (! Schema::hasColumn('estado_resultados_classifications', 'concept_type_id')) {
            return [0, 0];
        }
        $periodIds = EstadoResultadosClassification::query()->where('concept_type_id', $type->id)->distinct()->pluck('period_id')->all();
        $lock = app(PeriodLockGuard::class);
        $count = 0;
        $locked = 0;
        foreach ($periodIds as $periodId) {
            if ($lock->isLocked((int) $periodId)) {
                $locked++;

                continue; // periodo aprobado: nunca se pisa
            }
            $latest = [];
            foreach (EstadoResultadosClassification::query()->where('period_id', $periodId)->orderBy('id')->get() as $row) {
                $latest[$row->item_fingerprint] = $row;
            }
            foreach ($latest as $row) {
                if ((int) $row->concept_type_id !== (int) $type->id || $row->treatment === $type->treatment) {
                    continue;
                }
                EstadoResultadosClassification::query()->create([
                    'period_id' => $row->period_id, 'item_fingerprint' => $row->item_fingerprint, 'item_source' => $row->item_source,
                    'treatment' => $type->treatment, 'concept_type_id' => $type->id, 'previous_treatment' => $row->treatment,
                    'considered_amount' => $row->considered_amount, 'considered_reason' => $row->considered_reason,
                    'notes' => 'El tipo «'.$type->name.'» cambió de «'.Treatment::label($old).'» a «'.Treatment::label($type->treatment).'».',
                    'user_id' => $userId,
                ]);
                $count++;
            }
        }

        return [$count, $locked];
    }

    // ───────────────────────────────────────────────────────────────────
    // Validación y bitácora
    // ───────────────────────────────────────────────────────────────────

    /**
     * Entrada completa y válida para guardar (mensajes en español).
     *
     * @param  array  $in  entrada cruda
     * @param  EstadoResultadosConceptType|null  $current  tipo que se edita (null = alta)
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException
     */
    private function validated(array $in, ?EstadoResultadosConceptType $current): array
    {
        $name = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($in['name'] ?? '')) ?? ''), 0, 120);
        $kind = (string) ($in['kind'] ?? '');
        $treatment = (string) ($in['treatment'] ?? '');
        $color = (string) ($in['color'] ?? '');
        $icon = trim((string) ($in['icon'] ?? ''));
        if (mb_strlen($name) < 3) {
            throw new \InvalidArgumentException('Escribe el nombre del tipo (al menos 3 caracteres; por ejemplo «Software y suscripciones»).');
        }
        if (! isset(self::KINDS[$kind])) {
            throw new \InvalidArgumentException('Elige si el tipo es gasto, ingreso u otro.');
        }
        if (! in_array($treatment, self::treatments(), true)) {
            throw new \InvalidArgumentException('Elige a qué sección del Estado de Resultados va el tipo.');
        }
        $norm = ConceptCatalogService::normalize($name);
        $dup = EstadoResultadosConceptType::query()->when($current, fn ($q) => $q->where('id', '!=', $current->id))->get(['id', 'name'])
            ->first(fn ($t) => ConceptCatalogService::normalize($t->name) === $norm);
        if ($dup !== null) {
            throw new \InvalidArgumentException('Ya existe el tipo «'.$dup->name.'». Usa otro nombre o edita el existente.');
        }

        return [
            'name' => $name,
            'kind' => $kind,
            'treatment' => $treatment,
            'description' => ($d = trim((string) ($in['description'] ?? ''))) !== '' ? mb_substr($d, 0, 1000) : null,
            'color' => in_array($color, self::COLORS, true) ? $color : null,
            'icon' => $icon !== '' && preg_match('/^[A-Za-z0-9\-]{1,40}$/', $icon) ? $icon : null,
            'sort' => max(0, min(10000, (int) ($in['sort'] ?? ($current?->sort ?? 100)))),
            'active' => array_key_exists('active', $in) && $in['active'] !== null ? (bool) $in['active'] : ($current?->active ?? true),
        ];
    }

    /**
     * Foto de los campos editables de un tipo para la bitácora.
     *
     * @return array<string, mixed>
     */
    private function snapshot(EstadoResultadosConceptType $t): array
    {
        return $t->only(['name', 'kind', 'treatment', 'description', 'color', 'icon', 'sort', 'active']);
    }

    /**
     * Inserta un evento en la bitácora append-only de tipos.
     *
     * @param  string  $action  creado | editado | activado | desactivado | borrado
     */
    private function log(EstadoResultadosConceptType $type, string $action, ?array $before, ?array $after, ?int $userId): void
    {
        EstadoResultadosConceptTypeLog::query()->create([
            'type_id' => $type->id, 'action' => $action, 'before' => $before, 'after' => $after, 'user_id' => $userId,
        ]);
    }
}
