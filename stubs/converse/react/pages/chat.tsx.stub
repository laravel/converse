import { Form, InfiniteScroll } from '@inertiajs/react';
import { Chat, type ChatPayload } from '@laravel/converse-react';
import { ChatComposer } from '../components/converse/chat-composer';
import { ChatMessage } from '../components/converse/chat-message';

export default function ChatPage({ chat }: { chat: ChatPayload }) {
    return (
        <Chat chat={chat}>
            {({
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
            }) => (
                <div className="flex min-h-0 grow basis-0 flex-col">
                    <header className="mx-auto flex h-12 w-full max-w-3xl shrink-0 items-center justify-end px-4 text-sm text-neutral-500">
                        {messages.length > 0 && (
                            <Form
                                action="/chat/new"
                                method="post"
                                options={{
                                    only: ['chat'],
                                    reset: ['chat.messages'],
                                }}
                            >
                                <button
                                    type="submit"
                                    className="inline-flex items-center gap-1.5 rounded-md px-2 py-1 font-medium hover:bg-neutral-100 hover:text-neutral-900 dark:hover:bg-neutral-800 dark:hover:text-neutral-100"
                                >
                                    <svg
                                        xmlns="http://www.w3.org/2000/svg"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        strokeWidth="2"
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                        className="size-4"
                                        aria-hidden="true"
                                    >
                                        <path d="M12 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7" />
                                        <path d="M18.375 2.625a1 1 0 0 1 3 3l-9.013 9.014a2 2 0 0 1-.853.505l-2.873.84a.5.5 0 0 1-.62-.62l.84-2.873a2 2 0 0 1 .506-.852z" />
                                    </svg>
                                    New chat
                                </button>
                            </Form>
                        )}
                    </header>

                    <div
                        ref={composer.container}
                        className="min-h-0 flex-1 scroll-pt-6 [scrollbar-gutter:stable_both-edges] overflow-y-auto"
                    >
                        <div className="mx-auto flex min-h-full w-full max-w-3xl flex-col gap-6 px-4 pt-2 pb-6">
                            {messages.length === 0 && (
                                <div className="my-auto flex flex-col items-center gap-1 text-center">
                                    <h2 className="text-lg font-medium text-neutral-900 dark:text-neutral-100">
                                        How can I help?
                                    </h2>
                                    <p className="text-sm text-neutral-500">
                                        Send a message to start a conversation.
                                    </p>
                                </div>
                            )}

                            <div>
                                <InfiniteScroll
                                    {...infiniteScrollProps!}
                                    className="flex flex-col gap-6"
                                    loading={
                                        <div className="pointer-events-none sticky top-0 flex h-0 justify-center">
                                            <p className="mt-1 h-fit rounded-full border border-neutral-200 bg-white px-3 py-1 text-xs text-neutral-500 shadow-xs dark:border-neutral-800 dark:bg-neutral-900">
                                                Loading older messages…
                                            </p>
                                        </div>
                                    }
                                >
                                    {messages.map((message, index) => (
                                        <ChatMessage
                                            key={message.key}
                                            message={message}
                                            isQueued={queued.some(
                                                ({ id }) => id === message.id,
                                            )}
                                            canApprove={can.approve}
                                            decisions={decisions}
                                            streaming={streaming}
                                            canRetry={
                                                can.retry &&
                                                !error &&
                                                waitingSeconds === null &&
                                                index === messages.length - 1
                                            }
                                            onApprove={approve}
                                            onReject={reject}
                                            onRetry={() => retry()}
                                        />
                                    ))}
                                </InfiniteScroll>
                            </div>

                            <div style={composer.spacerStyle} />
                        </div>
                    </div>

                    <footer className="mx-auto w-full max-w-3xl shrink-0 px-4 pb-4">
                        {error && (
                            <div
                                role="alert"
                                className="mb-2 flex items-center gap-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-900/60 dark:bg-red-950/40 dark:text-red-300"
                            >
                                <p className="flex-1">
                                    {errorCode === 'rate_limited' &&
                                    waitingSeconds !== null
                                        ? `Too many messages. Sending again in ${waitingSeconds}s.`
                                        : error}
                                </p>
                                {can.retry && (
                                    <button
                                        type="button"
                                        className="font-medium underline underline-offset-2"
                                        onClick={() => retry()}
                                    >
                                        Retry
                                    </button>
                                )}
                                <button
                                    type="button"
                                    className="font-medium underline underline-offset-2"
                                    onClick={() => clearError()}
                                >
                                    Dismiss
                                </button>
                            </div>
                        )}

                        {!error && waitingSeconds !== null && (
                            <p className="mb-2 px-1 text-xs text-neutral-500">
                                Sending again in {waitingSeconds}s. Messages you
                                send now are queued until then.
                            </p>
                        )}

                        <ChatComposer
                            composer={composer}
                            streaming={streaming}
                            onCancel={() => cancel()}
                        />
                    </footer>
                </div>
            )}
        </Chat>
    );
}
