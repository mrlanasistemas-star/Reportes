<script setup lang="ts">
/**
 * BranchLifecycleCard — una sucursal: si es oficial (tiene hoja en el reporte
 * financiero), desde qué periodo opera y cuál fue su último periodo. Muestra
 * su último cobro y última colocación en Lendus para decidir el cierre.
 * Emite `save` con los cambios; los botones solo aparecen si algo cambió.
 */
import { Building2, CircleDollarSign, HandCoins } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/switch';
import PeriodBoundPicker from './PeriodBoundPicker.vue';
import type { BranchPeriod, BranchSetting } from './types';

const props = defineProps<{
    branch: BranchSetting;
    periods: BranchPeriod[];
    canEdit: boolean;
    saving: boolean;
}>();

const emit = defineEmits<{
    save: [
        payload: {
            is_official: boolean;
            operates_from: string | null;
            operates_until: string | null;
        },
    ];
}>();

const official = ref(props.branch.is_official);
const from = ref(props.branch.operates_from);
const until = ref(props.branch.operates_until);

/** Vuelve a los valores guardados. */
function reset() {
    official.value = props.branch.is_official;
    from.value = props.branch.operates_from;
    until.value = props.branch.operates_until;
}

watch(() => props.branch, reset);

const dirty = computed(
    () =>
        official.value !== props.branch.is_official ||
        from.value !== props.branch.operates_from ||
        until.value !== props.branch.operates_until,
);

const today = new Date().toISOString().slice(0, 10);

/** Estado legible de la sucursal. */
const status = computed(() => {
    if (!props.branch.is_official) {
        return { label: 'No oficial', tone: 'bg-muted text-muted-foreground' };
    }

    if (props.branch.operates_until && props.branch.operates_until < today) {
        return { label: 'Cerrada', tone: 'bg-danger/10 text-danger' };
    }

    if (props.branch.operates_from && props.branch.operates_from > today) {
        return { label: 'Por abrir', tone: 'bg-warning-soft text-warning' };
    }

    return { label: 'Activa', tone: 'bg-success-soft text-success' };
});

const pretty = (d: string | null) =>
    d
        ? new Date(`${d}T00:00:00`).toLocaleDateString('es-MX', {
              day: 'numeric',
              month: 'short',
              year: 'numeric',
          })
        : 'Sin registro';

/** Hay cobros después del cierre elegido (cartera residual que dejará de contar). */
const residual = computed(
    () =>
        !!until.value &&
        !!props.branch.last_payment &&
        props.branch.last_payment > until.value,
);
</script>

<template>
    <article
        :class="[
            'flex flex-col gap-4 rounded-xl border bg-card p-4 transition',
            official
                ? 'border-border'
                : 'border-dashed border-muted-foreground/30 opacity-80',
        ]"
    >
        <header class="flex items-start justify-between gap-3">
            <div class="flex min-w-0 items-center gap-3">
                <span
                    class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary"
                >
                    <Building2 class="size-5" aria-hidden="true" />
                </span>
                <div class="min-w-0">
                    <h3 class="truncate font-semibold">{{ branch.name }}</h3>
                    <span
                        :class="[
                            'mt-0.5 inline-block rounded-full px-2 py-0.5 text-[11px] font-semibold',
                            status.tone,
                        ]"
                    >
                        {{ status.label }}
                    </span>
                </div>
            </div>
            <label
                class="flex shrink-0 items-center gap-2 text-xs font-medium text-muted-foreground"
            >
                Oficial
                <Switch
                    v-model="official"
                    :disabled="!canEdit || saving"
                    :aria-label="`${branch.name} es oficial`"
                />
            </label>
        </header>

        <dl class="grid grid-cols-2 gap-2 text-xs">
            <div
                class="flex items-center gap-2 rounded-lg bg-muted/40 px-3 py-2"
            >
                <HandCoins
                    class="size-4 text-muted-foreground"
                    aria-hidden="true"
                />
                <div>
                    <dt class="text-muted-foreground">Último cobro</dt>
                    <dd class="font-medium">
                        {{ pretty(branch.last_payment) }}
                    </dd>
                </div>
            </div>
            <div
                class="flex items-center gap-2 rounded-lg bg-muted/40 px-3 py-2"
            >
                <CircleDollarSign
                    class="size-4 text-muted-foreground"
                    aria-hidden="true"
                />
                <div>
                    <dt class="text-muted-foreground">Última colocación</dt>
                    <dd class="font-medium">
                        {{ pretty(branch.last_placement) }}
                    </dd>
                </div>
            </div>
        </dl>

        <div v-if="official" class="grid gap-2 sm:grid-cols-2">
            <div>
                <p class="mb-1 text-xs font-medium text-muted-foreground">
                    Apertura
                </p>
                <PeriodBoundPicker
                    v-model="from"
                    kind="from"
                    :periods="periods"
                    :disabled="!canEdit || saving"
                />
            </div>
            <div>
                <p class="mb-1 text-xs font-medium text-muted-foreground">
                    Cierre
                </p>
                <PeriodBoundPicker
                    v-model="until"
                    kind="until"
                    :periods="periods"
                    :disabled="!canEdit || saving"
                />
            </div>
        </div>
        <p v-else class="text-xs text-muted-foreground">
            No tiene hoja en el reporte financiero: su cartera, colocación y
            recuperación no suman.
        </p>

        <p
            v-if="residual && official"
            class="rounded-lg bg-warning-soft px-3 py-2 text-xs text-warning"
        >
            Hay cobros después del cierre: esa cartera residual dejará de contar
            en los periodos siguientes.
        </p>

        <div v-if="canEdit && dirty" class="mt-auto flex justify-end gap-2">
            <Button size="sm" variant="ghost" :disabled="saving" @click="reset"
                >Descartar</Button
            >
            <Button
                size="sm"
                :disabled="saving"
                @click="
                    emit('save', {
                        is_official: official,
                        operates_from: official ? from : null,
                        operates_until: official ? until : null,
                    })
                "
            >
                {{ saving ? 'Guardando…' : 'Guardar cambios' }}
            </Button>
        </div>
    </article>
</template>
