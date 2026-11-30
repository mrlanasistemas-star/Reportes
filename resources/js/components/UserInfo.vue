<script setup lang="ts">
/**
 * UserInfo — avatar e información básica de un usuario.
 *
 * Lo usan NavUser y UserMenuContent. Muestra la foto (o las iniciales si no
 * hay foto), el nombre y, opcionalmente, el correo.
 *
 * Props:
 * - user: usuario a mostrar.
 * - showEmail: si es true muestra el correo bajo el nombre.
 */
import { computed } from 'vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { useInitials } from '@/composables/useInitials';
import type { User } from '@/types';

type Props = {
    user: User;
    showEmail?: boolean;
};

const props = withDefaults(defineProps<Props>(), {
    showEmail: false,
});

const { getInitials } = useInitials();

/** Indica si el usuario tiene foto de avatar para mostrar la imagen en vez de las iniciales. */
const showAvatar = computed(
    () => props.user.avatar && props.user.avatar !== '',
);
</script>

<template>
    <!-- Avatar circular; sin foto, iniciales sobre superficie con borde fino
         (se lee igual sobre el menú lateral gris y sobre el popover blanco). -->
    <Avatar class="size-8 shrink-0 overflow-hidden rounded-full">
        <AvatarImage v-if="showAvatar" :src="user.avatar!" :alt="user.name" />
        <AvatarFallback
            class="bg-card text-xs font-semibold text-foreground ring-1 ring-border ring-inset"
        >
            {{ getInitials(user.name) }}
        </AvatarFallback>
    </Avatar>

    <div class="grid min-w-0 flex-1 gap-0.5 text-left text-sm leading-tight">
        <span class="truncate font-medium text-foreground" :title="user.name">{{
            user.name
        }}</span>
        <span
            v-if="showEmail"
            class="truncate text-xs text-muted-foreground"
            :title="user.email"
            >{{ user.email }}</span
        >
    </div>
</template>
