<script setup lang="ts">
/**
 * IdentityCandidateCard — un registro con ingresos y sin nómina en el periodo
 * (casi siempre el mismo gestor escrito distinto en Lendus y en NOI, o un
 * usuario vacante). Muestra con quién se parece y por qué, un buscador para
 * elegir a cualquier otra persona (con o sin nómina, p. ej. OLVERA = OLMOS) y
 * el botón «Fue vacante».
 *
 * Emits: merge(target), separate(target), vacancy().
 */
import { Link2, Unlink, UserX } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { money } from '@/lib/format';
import PersonSearch from './PersonSearch.vue';
import type { IdentityPerson, IdentitySuggestion, PersonOption } from './types';
import type { MergeTarget } from './useIdentityReview';

const props = defineProps<{
    item: IdentityPerson;
    /** Todas las personas del periodo (con y sin nómina). */
    people: PersonOption[];
    canEdit: boolean;
    sending: boolean;
}>();

const emit = defineEmits<{
    merge: [target: MergeTarget];
    separate: [target: IdentitySuggestion];
    vacancy: [];
}>();

const chosen = ref<PersonOption | null>(null);

/** Opciones del buscador sin el propio registro. */
const options = computed(() =>
    props.people.filter((p) =>
        props.item.employee_id !== null
            ? p.employee_id !== props.item.employee_id
            : p.name !== props.item.name,
    ),
);

const scoreTone = (score: number) =>
    score >= 85
        ? 'bg-success-soft text-success'
        : score >= 65
          ? 'bg-warning-soft text-warning'
          : 'bg-muted text-muted-foreground';
</script>

<template>
    <article
        :class="[
            'space-y-3 rounded-xl border bg-card p-4 transition',
            item.looks_vacancy
                ? 'border-dashed border-muted-foreground/40'
                : 'border-border',
        ]"
    >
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
            <div class="flex flex-wrap gap-1.5">
                <Badge v-if="item.looks_vacancy" variant="outline"
                    >Parece vacante</Badge
                >
                <Badge v-if="item.without_record" variant="outline"
                    >Solo en Lendus</Badge
                >
                <Badge v-else variant="outline">Sin nómina en el periodo</Badge>
            </div>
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
                class="flex flex-col gap-2 rounded-lg bg-muted/40 p-3 sm:flex-row sm:items-center sm:justify-between"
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

        <template v-if="canEdit">
            <div class="flex flex-col gap-2 sm:flex-row sm:items-end">
                <div class="min-w-0 flex-1">
                    <PersonSearch
                        :options="options"
                        label="¿Es otra persona? Búscala (con o sin nómina)"
                        @select="(p) => (chosen = p)"
                    />
                </div>
                <Button
                    size="sm"
                    class="h-10"
                    :disabled="sending || !chosen"
                    @click="chosen && emit('merge', chosen)"
                >
                    <Link2 aria-hidden="true" />
                    Es la misma persona
                </Button>
            </div>

            <div class="flex justify-end border-t border-border pt-3">
                <Button
                    size="sm"
                    :variant="item.looks_vacancy ? 'default' : 'ghost'"
                    :disabled="sending"
                    @click="emit('vacancy')"
                >
                    <UserX aria-hidden="true" />
                    Fue vacante
                </Button>
            </div>
        </template>
    </article>
</template>
