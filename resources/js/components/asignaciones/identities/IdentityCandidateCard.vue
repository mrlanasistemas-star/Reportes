<script setup lang="ts">
/**
 * IdentityCandidateCard — un registro con ingresos y sin nómina en el periodo
 * (casi siempre el mismo gestor escrito distinto en Lendus y en NOI), con las
 * personas de nómina que se le parecen y por qué, más un selector para elegir
 * a cualquier otra persona de nómina a mano.
 *
 * Props:
 * - item: registro con ingresos.
 * - payrollPeople: personas con nómina del periodo (selección manual).
 * - canEdit: el usuario puede unir/separar (colaboradores.editar).
 * - sending: hay una decisión enviándose.
 *
 * Emits: merge(target), separate(target).
 */
import { Link2, Unlink } from 'lucide-vue-next';
import { computed, ref, useId } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { money } from '@/lib/format';
import type {
    IdentityPerson,
    IdentitySuggestion,
    PayrollPerson,
} from './types';

const props = defineProps<{
    item: IdentityPerson;
    payrollPeople: PayrollPerson[];
    canEdit: boolean;
    sending: boolean;
}>();

const emit = defineEmits<{
    merge: [target: IdentitySuggestion | PayrollPerson];
    separate: [target: IdentitySuggestion];
}>();

const uid = useId();
const manualId = ref('');

/** Personas de nómina para la selección manual (sin las ya sugeridas). */
const manualOptions = computed(() => {
    const suggested = new Set(
        (props.item.suggestions ?? []).map((s) => s.employee_id),
    );

    return props.payrollPeople.filter((p) => !suggested.has(p.employee_id));
});

/** Une con la persona elegida a mano. */
function mergeManual() {
    const target = props.payrollPeople.find(
        (p) => String(p.employee_id) === manualId.value,
    );

    if (target) {
        emit('merge', target);
    }
}

/** Nivel de parecido para el color de la etiqueta. */
const scoreTone = (score: number) =>
    score >= 85
        ? 'bg-success-soft text-success'
        : score >= 65
          ? 'bg-warning-soft text-warning'
          : 'bg-muted text-muted-foreground';
</script>

<template>
    <article class="space-y-3 rounded-lg border border-border bg-card p-4">
        <header class="flex flex-wrap items-start justify-between gap-2">
            <div class="min-w-0">
                <h3 class="font-semibold">{{ item.name }}</h3>
                <p class="text-xs text-muted-foreground">
                    {{ item.branch || 'Sin sucursal' }}
                    <template v-if="item.position">
                        · {{ item.position }}</template
                    >
                </p>
            </div>
            <Badge v-if="item.without_record" variant="outline">
                Solo en Lendus (sin registro)
            </Badge>
            <Badge v-else variant="outline">Sin nómina en el periodo</Badge>
        </header>

        <dl class="grid grid-cols-3 gap-2 text-sm">
            <div>
                <dt class="text-xs text-muted-foreground">Recuperación</dt>
                <dd class="font-medium tabular-nums">
                    {{ money(item.recovery) }}
                </dd>
            </div>
            <div>
                <dt class="text-xs text-muted-foreground">Colocación</dt>
                <dd class="font-medium tabular-nums">
                    {{ money(item.placement) }}
                </dd>
            </div>
            <div>
                <dt class="text-xs text-muted-foreground">Cartera</dt>
                <dd class="font-medium tabular-nums">
                    {{ money(item.portfolio) }}
                </dd>
            </div>
        </dl>

        <div v-if="item.suggestions?.length" class="space-y-2">
            <p class="text-xs font-medium text-muted-foreground">
                Se parece a (tiene nómina):
            </p>
            <div
                v-for="s in item.suggestions"
                :key="s.employee_id"
                class="flex flex-col gap-2 rounded-md bg-muted/40 p-3 sm:flex-row sm:items-center sm:justify-between"
            >
                <div class="min-w-0">
                    <p class="font-medium">{{ s.name }}</p>
                    <p class="text-xs text-muted-foreground">
                        {{ s.branch || 'Sin sucursal' }}
                        <template v-if="s.position">
                            · {{ s.position }}</template
                        >
                    </p>
                    <span
                        class="mt-1 inline-block rounded-sm px-1.5 text-xs font-medium"
                        :class="scoreTone(s.score)"
                        >{{ s.reason }}</span
                    >
                </div>
                <div v-if="canEdit" class="flex shrink-0 gap-2">
                    <Button
                        size="sm"
                        :disabled="sending"
                        @click="emit('merge', s)"
                    >
                        <Link2 aria-hidden="true" />
                        Es la misma persona
                    </Button>
                    <Button
                        v-if="item.employee_id"
                        size="sm"
                        variant="outline"
                        :disabled="sending"
                        @click="emit('separate', s)"
                    >
                        <Unlink aria-hidden="true" />
                        Son distintas
                    </Button>
                </div>
            </div>
        </div>
        <p v-else class="text-xs text-muted-foreground">
            No encontramos a nadie con nómina con un nombre parecido. Si sabes
            quién es, elígelo abajo.
        </p>

        <div
            v-if="canEdit && manualOptions.length"
            class="flex flex-col gap-2 sm:flex-row sm:items-end"
        >
            <div class="min-w-0 flex-1">
                <label
                    :for="`manual-${uid}`"
                    class="mb-1 block text-xs font-medium text-muted-foreground"
                    >Es otra persona de nómina</label
                >
                <select
                    :id="`manual-${uid}`"
                    v-model="manualId"
                    class="app-select w-full"
                >
                    <option value="">Elige a la persona…</option>
                    <option
                        v-for="p in manualOptions"
                        :key="p.employee_id"
                        :value="String(p.employee_id)"
                    >
                        {{ p.name }} — {{ p.branch || 'Sin sucursal' }}
                    </option>
                </select>
            </div>
            <Button
                size="sm"
                variant="outline"
                :disabled="sending || !manualId"
                @click="mergeManual"
            >
                <Link2 aria-hidden="true" />
                Unir
            </Button>
        </div>
    </article>
</template>
