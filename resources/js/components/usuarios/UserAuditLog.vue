<script setup lang="ts">
/**
 * UserAuditLog — historial de acciones sobre usuarios y roles, con buscador.
 * Una sola superficie (AppSectionCard) con la bitácora como lista de filas.
 *
 * Se usa en pages/usuarios/Index.
 *
 * Props:
 * - entries: registros de la bitácora a mostrar.
 */
import { History, Search, ShieldCheck, User } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import { formatDateTime } from './users';
import type { AuditEntry } from './users';

const props = defineProps<{ entries: AuditEntry[] }>();
/** Texto del buscador del historial. */
const query = ref('');

/** Registros cuyo actor, destino, acción o detalle contienen el texto buscado. */
const filtered = computed(() => {
    const q = query.value.trim().toLowerCase();

    return q === ''
        ? props.entries
        : props.entries.filter((e) =>
              `${e.actor} ${e.target} ${e.label} ${e.detail ?? ''}`
                  .toLowerCase()
                  .includes(q),
          );
});
</script>

<template>
    <AppSectionCard
        title="Historial de acciones"
        subtitle="Altas, cambios de rol, accesos e invitaciones, del más reciente al más antiguo."
        :padded="false"
    >
        <template #actions>
            <label class="relative w-full sm:w-64">
                <span class="sr-only">Buscar en el historial</span>
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                    aria-hidden="true"
                />
                <input
                    v-model="query"
                    type="search"
                    placeholder="Buscar en el historial…"
                    class="app-input h-9 pl-9"
                />
            </label>
        </template>

        <ol v-if="filtered.length" class="divide-y divide-border">
            <li
                v-for="e in filtered"
                :key="e.id"
                class="flex items-start gap-3 px-5 py-3"
            >
                <span
                    class="mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full bg-muted text-muted-foreground"
                    :title="e.type === 'role' ? 'Rol' : 'Usuario'"
                >
                    <ShieldCheck
                        v-if="e.type === 'role'"
                        class="size-3.5"
                        aria-hidden="true"
                    />
                    <User v-else class="size-3.5" aria-hidden="true" />
                </span>
                <div class="min-w-0 flex-1 text-sm">
                    <p class="text-foreground">
                        <span class="font-medium">{{ e.actor }}</span>
                        <span class="text-muted-foreground"> · </span>
                        {{ e.label }}
                        <span class="font-medium">{{ e.target }}</span>
                    </p>
                    <p
                        v-if="e.old_value || e.new_value"
                        class="mt-0.5 text-xs text-muted-foreground"
                    >
                        {{ e.old_value ?? '—' }} → {{ e.new_value ?? '—' }}
                    </p>
                    <p
                        v-if="e.detail"
                        class="mt-0.5 text-xs text-muted-foreground"
                    >
                        {{ e.detail }}
                    </p>
                    <time
                        class="mt-1 block text-xs text-muted-foreground tabular-nums sm:hidden"
                        >{{ formatDateTime(e.at) }}</time
                    >
                </div>
                <time
                    class="hidden shrink-0 text-xs whitespace-nowrap text-muted-foreground tabular-nums sm:block"
                    >{{ formatDateTime(e.at) }}</time
                >
            </li>
        </ol>
        <AppEmptyState
            v-else
            bare
            :title="query ? 'Sin coincidencias' : 'Sin movimientos'"
            :message="
                query
                    ? 'Ningún registro coincide con la búsqueda. Prueba con otro nombre o acción.'
                    : 'Aquí aparecerán altas, cambios de rol, accesos e invitaciones.'
            "
        >
            <template #icon><History /></template>
        </AppEmptyState>
    </AppSectionCard>
</template>
