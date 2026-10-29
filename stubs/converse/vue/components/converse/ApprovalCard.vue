<script setup lang="ts">
import {
    toolTitle,
    type ApprovalDecision,
    type PendingApproval,
} from '@laravel/converse-vue';

defineProps<{
    approval: PendingApproval;
    decision?: ApprovalDecision;
    disabled: boolean;
}>();

defineEmits<{ approve: []; reject: [] }>();

function display(value: unknown): string {
    return typeof value === 'string' ? value : JSON.stringify(value);
}
</script>

<template>
    <div class="space-y-3">
        <div class="space-y-1">
            <p class="font-medium text-neutral-900 dark:text-neutral-100">
                {{ toolTitle(approval.tool) }} needs approval
            </p>
            <p
                v-if="approval.reason"
                class="text-neutral-600 dark:text-neutral-400"
            >
                {{ approval.reason }}
            </p>
        </div>

        <dl
            v-if="Object.keys(approval.arguments).length"
            class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 font-mono text-xs"
        >
            <template v-for="(value, name) in approval.arguments" :key="name">
                <dt class="text-neutral-500">{{ name }}</dt>
                <dd class="break-all text-neutral-900 dark:text-neutral-100">
                    {{ display(value) }}
                </dd>
            </template>
        </dl>

        <p v-if="decision" class="text-xs text-neutral-500">
            {{ decision.action === 'approve' ? 'Approved' : 'Rejected' }}.
            Waiting for the other answers.
        </p>

        <div v-else class="flex gap-2">
            <button
                type="button"
                class="inline-flex h-8 items-center rounded-md bg-neutral-900 px-3 text-xs font-medium text-white outline-none hover:bg-neutral-700 focus-visible:ring-[3px] focus-visible:ring-neutral-950/50 disabled:pointer-events-none disabled:opacity-50 dark:bg-neutral-100 dark:text-neutral-900 dark:hover:bg-neutral-300 dark:focus-visible:ring-neutral-300/50"
                :disabled
                @click="$emit('approve')"
            >
                Approve
            </button>
            <button
                type="button"
                class="inline-flex h-8 items-center rounded-md border border-neutral-300 bg-white px-3 text-xs font-medium text-neutral-900 outline-none hover:bg-neutral-100 focus-visible:ring-[3px] focus-visible:ring-neutral-950/50 disabled:pointer-events-none disabled:opacity-50 dark:border-neutral-700 dark:bg-transparent dark:text-neutral-100 dark:hover:bg-neutral-800 dark:focus-visible:ring-neutral-300/50"
                :disabled
                @click="$emit('reject')"
            >
                Reject
            </button>
        </div>
    </div>
</template>
