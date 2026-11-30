<script setup lang="ts">
/**
 * UserInvitationStatus — estado de la invitación por correo como ícono con
 * tooltip (estado, aclaración y fecha de envío o error), más el botón de
 * reenviar cuando el actor puede invitar.
 *
 * Se usa en UsersTable (escritorio y móvil).
 *
 * Props:
 * - user: usuario de la fila.
 * - resending: se está reenviando su invitación (spinner).
 *
 * Emits:
 * - resend(user): reenviar la invitación.
 */
import {
    Loader2,
    MailCheck,
    Mail,
    MailWarning,
    RotateCw,
} from 'lucide-vue-next';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { INVITATION_META, formatDateTime } from './users';
import type { UserRow } from './users';

const props = defineProps<{ user: UserRow; resending: boolean }>();
const emit = defineEmits<{ resend: [UserRow] }>();

const meta = computed(() => INVITATION_META[props.user.invitation.status]);
const icon = computed(
    () =>
        ({ pending: Mail, accepted: MailCheck, failed: MailWarning })[
            props.user.invitation.status
        ],
);
const tone = computed(
    () =>
        ({
            pending: 'bg-muted text-muted-foreground',
            accepted: 'bg-info-soft text-info',
            failed: 'bg-danger-soft text-danger',
        })[props.user.invitation.status],
);
</script>

<template>
    <span class="inline-flex items-center gap-0.5">
        <Tooltip>
            <TooltipTrigger as-child>
                <span
                    class="inline-flex size-7 items-center justify-center rounded-full"
                    :class="tone"
                    tabindex="0"
                    role="img"
                    :aria-label="meta.label"
                >
                    <component :is="icon" class="size-3.5" aria-hidden="true" />
                </span>
            </TooltipTrigger>
            <TooltipContent class="z-(--z-popover) max-w-72 text-left">
                <span class="block font-medium">{{ meta.label }}</span>
                <span
                    v-if="
                        user.invitation.status === 'failed' &&
                        user.invitation.error
                    "
                    class="mt-0.5 block"
                    >{{ user.invitation.error }}</span
                >
                <span v-else class="mt-0.5 block opacity-80">{{
                    meta.hint
                }}</span>
                <span
                    v-if="user.invitation.sent_at"
                    class="mt-1 block opacity-80"
                    >Enviada {{ formatDateTime(user.invitation.sent_at) }}</span
                >
            </TooltipContent>
        </Tooltip>
        <Button
            v-if="user.can.invite"
            type="button"
            variant="ghost"
            size="icon-sm"
            class="size-7 text-muted-foreground"
            :disabled="resending"
            :title="
                user.invitation.status === 'failed'
                    ? 'Reintentar envío'
                    : 'Reenviar invitación'
            "
            :aria-label="`Reenviar invitación a ${user.name}`"
            @click="emit('resend', user)"
        >
            <Loader2 v-if="resending" class="size-3.5 animate-spin" />
            <RotateCw v-else class="size-3.5" />
        </Button>
    </span>
</template>
