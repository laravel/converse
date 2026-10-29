<script setup lang="ts">
import {
    foldToolCalls,
    isAwaitingNextPart,
    promptAttribute,
    type ApprovalDecision,
    type ChatMessage,
} from '@laravel/converse-vue';
import { computed } from 'vue';
import ApprovalCard from './ApprovalCard.vue';
import MessagePart from './MessagePart.vue';

const props = defineProps<{
    message: ChatMessage;
    isQueued: boolean;
    canApprove: boolean;
    decisions: Record<string, ApprovalDecision>;
    streaming: boolean;
    canRetry: boolean;
}>();

defineEmits<{ approve: [id: string]; reject: [id: string]; retry: [] }>();

const groups = computed(() => foldToolCalls(props.message.parts));
</script>

<template>
    <article v-if="message.role === 'user'" class="flex justify-end">
        <div
            v-bind="{ [promptAttribute]: '' }"
            class="flex max-w-[85%] flex-col items-end gap-1"
        >
            <div
                class="flex flex-col items-end gap-2"
                :class="{ 'opacity-60': isQueued }"
            >
                <template v-for="(part, index) in message.parts" :key="index">
                    <div
                        v-if="part.type === 'text'"
                        class="rounded-2xl bg-neutral-100 px-4 py-2.5 text-sm break-words whitespace-pre-wrap text-neutral-900 dark:bg-neutral-800 dark:text-neutral-100"
                    >
                        {{ part.text }}
                    </div>
                    <MessagePart
                        v-else
                        :part
                        :calls="[part]"
                        :streaming="false"
                    />
                </template>
            </div>
            <span v-if="isQueued" class="px-1 text-xs text-neutral-500">
                Queued
            </span>
            <button
                v-if="canRetry"
                type="button"
                class="rounded-sm px-1 text-xs font-medium text-neutral-500 underline underline-offset-2 outline-none hover:text-neutral-900 focus-visible:ring-[3px] focus-visible:ring-neutral-950/50 dark:hover:text-neutral-100 dark:focus-visible:ring-neutral-300/50"
                @click="$emit('retry')"
            >
                Retry
            </button>
        </div>
    </article>

    <article v-else class="flex min-w-0 flex-col gap-3 text-sm">
        <MessagePart
            v-for="(group, index) in groups"
            :key="index"
            :part="group.part"
            :calls="group.parts"
            :streaming="
                message.status === 'streaming' && index === groups.length - 1
            "
        />

        <div v-if="message.citations.length" class="flex flex-wrap gap-1.5">
            <a
                v-for="(citation, index) in message.citations"
                :key="citation.url"
                :href="citation.url"
                :title="citation.title ?? citation.url"
                target="_blank"
                rel="noreferrer"
                class="inline-flex max-w-56 items-center gap-1.5 rounded-full border border-neutral-200 px-2.5 py-1 text-xs text-neutral-600 outline-none hover:bg-neutral-50 hover:text-neutral-900 focus-visible:ring-[3px] focus-visible:ring-neutral-950/50 dark:border-neutral-800 dark:text-neutral-400 dark:hover:bg-neutral-900 dark:hover:text-neutral-100 dark:focus-visible:ring-neutral-300/50"
            >
                <span class="text-neutral-400">{{ index + 1 }}</span>
                <span class="truncate">{{ citation.host }}</span>
            </a>
        </div>

        <p
            v-if="isAwaitingNextPart(message)"
            class="text-neutral-500 motion-safe:animate-pulse"
        >
            Thinking…
        </p>

        <div
            v-if="canApprove && message.approvals.length"
            class="space-y-4 rounded-lg border border-amber-200 bg-amber-50 p-4 dark:border-amber-900/60 dark:bg-amber-950/40"
        >
            <ApprovalCard
                v-for="approval in message.approvals"
                :key="approval.id"
                :approval
                :decision="decisions[approval.id]"
                :disabled="streaming"
                @approve="$emit('approve', approval.id)"
                @reject="$emit('reject', approval.id)"
            />
        </div>

        <div
            v-if="message.error || message.status === 'cancelled' || canRetry"
            class="flex items-center gap-3 text-xs text-neutral-500"
        >
            <span v-if="message.error" class="text-red-600 dark:text-red-400">
                {{ message.error }}
            </span>
            <span v-else-if="message.status === 'cancelled'">Stopped</span>
            <button
                v-if="canRetry"
                type="button"
                class="rounded-sm font-medium underline underline-offset-2 outline-none hover:text-neutral-900 focus-visible:ring-[3px] focus-visible:ring-neutral-950/50 dark:hover:text-neutral-100 dark:focus-visible:ring-neutral-300/50"
                @click="$emit('retry')"
            >
                Retry
            </button>
        </div>
    </article>
</template>
