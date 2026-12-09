<script setup lang="ts">
/**
 * CollaboratorProfile — «Datos del colaborador» en la ficha: puesto, sucursal,
 * fecha de alta, antigüedad, teléfono y correo (de MR LANA PEOPLE). Cada dato
 * aparece solo si existe; si People no aporta ninguno (alta, antigüedad,
 * teléfono o correo) el bloque no se muestra, porque puesto y sucursal ya
 * están en el encabezado de la ficha.
 */
import {
    BriefcaseBusiness,
    Building2,
    CalendarDays,
    Hourglass,
    Mail,
    Phone,
} from 'lucide-vue-next';
import type { Component } from 'vue';
import { computed } from 'vue';
import { shortDate } from '@/lib/hardData';
import type { HardDataRow } from '@/types/hardData';

const props = defineProps<{ row: HardDataRow }>();

type Item = {
    key: string;
    label: string;
    value: string;
    icon: Component;
    href?: string;
};

const items = computed<Item[]>(() => {
    const r = props.row;
    const hired = shortDate(r.hire_date);
    const phone = r.phone?.trim();
    const email = r.email?.trim();
    const fromPeople: Item[] = [];

    if (hired) {
        fromPeople.push({
            key: 'alta',
            label: 'Fecha de alta',
            value: hired,
            icon: CalendarDays,
        });
    }

    if (r.seniority?.label) {
        fromPeople.push({
            key: 'antiguedad',
            label: 'Antigüedad',
            value: r.seniority.label,
            icon: Hourglass,
        });
    }

    if (phone) {
        fromPeople.push({
            key: 'telefono',
            label: 'Teléfono',
            value: phone,
            icon: Phone,
            href: `tel:${phone.replace(/[^\d+]/g, '')}`,
        });
    }

    if (email) {
        fromPeople.push({
            key: 'correo',
            label: 'Correo',
            value: email,
            icon: Mail,
            href: `mailto:${email}`,
        });
    }

    if (!fromPeople.length) {
        return [];
    }

    const base: Item[] = [];

    if (r.position) {
        base.push({
            key: 'puesto',
            label: 'Puesto',
            value: r.position,
            icon: BriefcaseBusiness,
        });
    }

    if (r.branch) {
        base.push({
            key: 'sucursal',
            label: 'Sucursal',
            value: r.branch,
            icon: Building2,
        });
    }

    return [...base, ...fromPeople];
});
</script>

<template>
    <section v-if="items.length" aria-labelledby="datos-colaborador">
        <h3
            id="datos-colaborador"
            class="mb-2 text-sm font-semibold text-foreground"
        >
            Datos del colaborador
        </h3>
        <dl
            class="grid grid-cols-1 gap-x-4 gap-y-3 rounded-xl border border-border p-3.5 sm:grid-cols-2 lg:grid-cols-3"
        >
            <div
                v-for="item in items"
                :key="item.key"
                class="flex min-w-0 items-start gap-2.5"
            >
                <component
                    :is="item.icon"
                    class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                    aria-hidden="true"
                />
                <div class="min-w-0">
                    <dt class="text-[11px] text-muted-foreground">
                        {{ item.label }}
                    </dt>
                    <dd class="text-sm font-medium break-words text-foreground">
                        <a
                            v-if="item.href"
                            :href="item.href"
                            class="rounded-sm underline decoration-border underline-offset-2 transition-colors hover:decoration-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >{{ item.value }}</a
                        >
                        <template v-else>{{ item.value }}</template>
                    </dd>
                </div>
            </div>
        </dl>
    </section>
</template>
