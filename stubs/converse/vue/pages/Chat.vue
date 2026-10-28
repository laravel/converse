<script setup lang="ts">
import { Form, InfiniteScroll } from '@inertiajs/vue3';
import { Chat, type ChatPayload } from '@laravel/converse-vue';
import ChatComposer from '../components/converse/ChatComposer.vue';
import ChatMessage from '../components/converse/ChatMessage.vue';

defineProps<{ chat: ChatPayload }>();
</script>

<template>
    <Chat
        :chat
        v-slot="{
            messages,
            queued,
            streaming,
            error,
            can,
            approve,
            reject,
            decisions,
            cancel,
            retry,
            clearError,
            composer,
            infiniteScrollProps,
            waitingSeconds,
            errorCode,
        }"
    >
        <div class="flex min-h-0 grow basis-0 flex-col">
            <header
                class="mx-auto flex h-12 w-full max-w-3xl shrink-0 items-center justify-end px-4 text-sm text-neutral-500"
            >
                <Form
                    v-if="messages.length"
                    action="/chat/new"
                    method="post"
                    :options="{ only: ['chat'], reset: ['chat.messages'] }"
                >
                    <button
                        type="submit"
                        class="inline-flex items-center gap-1.5 rounded-md px-2 py-1 font-medium hover:bg-neutral-100 hover:text-neutral-900 dark:hover:bg-neutral-800 dark:hover:text-neutral-100"
                    >
                        <svg
                            xmlns="http://www.w3.org/2000/svg"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            class="size-4"
                            aria-hidden="true"
                        >
                            <path
                                d="M12 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"
                            />
                            <path
                                d="M18.375 2.625a1 1 0 0 1 3 3l-9.013 9.014a2 2 0 0 1-.853.505l-2.873.84a.5.5 0 0 1-.62-.62l.84-2.873a2 2 0 0 1 .506-.852z"
                            />
                        </svg>
                        New chat
                    </button>
                </Form>
            </header>

            <div
                :ref="composer.container"
                class="min-h-0 flex-1 scroll-pt-6 [scrollbar-gutter:stable_both-edges] overflow-y-auto"
            >
                <div
                    class="mx-auto flex min-h-full w-full max-w-3xl flex-col gap-6 px-4 pt-2 pb-6"
                >
                    <div
                        v-if="!messages.length"
                        class="my-auto flex flex-col items-center gap-1 text-center"
                    >
                        <h2
                            class="text-lg font-medium text-neutral-900 dark:text-neutral-100"
                        >
                            How can I help?
                        </h2>
                        <p class="text-sm text-neutral-500">
                            Send a message to start a conversation.
                        </p>
                    </div>

                    <div>
                        <InfiniteScroll
                            v-bind="infiniteScrollProps!"
                            class="flex flex-col gap-6"
                        >
                            <template #loading>
                                <div
                                    class="pointer-events-none sticky top-0 flex h-0 justify-center"
                                >
                                    <p
                                        class="mt-1 h-fit rounded-full border border-neutral-200 bg-white px-3 py-1 text-xs text-neutral-500 shadow-xs dark:border-neutral-800 dark:bg-neutral-900"
                                    >
                                        Loading older messages…
                                    </p>
                                </div>
                            </template>

                            <ChatMessage
                                v-for="(message, index) in messages"
                                :key="message.key"
                                :message
                                :is-queued="
                                    queued.some(({ id }) => id === message.id)
                                "
                                :can-approve="can.approve"
                                :decisions
                                :streaming
                                :can-retry="
                                    can.retry &&
                                    !error &&
                                    waitingSeconds === null &&
                                    index === messages.length - 1
                                "
                                @approve="approve"
                                @reject="reject"
                                @retry="retry()"
                            />
                        </InfiniteScroll>
                    </div>

                    <div :style="composer.spacerStyle" />
                </div>
            </div>

            <footer class="mx-auto w-full max-w-3xl shrink-0 px-4 pb-4">
                <div
                    v-if="error"
                    role="alert"
                    class="mb-2 flex items-center gap-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-900/60 dark:bg-red-950/40 dark:text-red-300"
                >
                    <p
                        v-if="
                            errorCode === 'rate_limited' &&
                            waitingSeconds !== null
                        "
                        class="flex-1"
                    >
                        Too many messages. Sending again in
                        {{ waitingSeconds }}s.
                    </p>
                    <p v-else class="flex-1">{{ error }}</p>
                    <button
                        v-if="can.retry"
                        type="button"
                        class="font-medium underline underline-offset-2"
                        @click="retry()"
                    >
                        Retry
                    </button>
                    <button
                        type="button"
                        class="font-medium underline underline-offset-2"
                        @click="clearError()"
                    >
                        Dismiss
                    </button>
                </div>

                <p
                    v-else-if="waitingSeconds !== null"
                    class="mb-2 px-1 text-xs text-neutral-500"
                >
                    Sending again in {{ waitingSeconds }}s. Messages you send
                    now are queued until then.
                </p>

                <ChatComposer
                    v-model="composer.draft"
                    :files="composer.files"
                    :rejected-files="composer.rejectedFiles"
                    :accept="composer.accept"
                    :streaming
                    @add-files="composer.addFiles($event)"
                    @remove-file="composer.removeFile($event)"
                    @submit="composer.submit()"
                    @cancel="cancel()"
                />
            </footer>
        </div>
    </Chat>
</template>
