import { createChat, type ChatState, type ChatStore } from '@laravel/converse'
import type {
  ApprovalDecision,
  ChatAbilities,
  ChatMessage,
  ChatSession,
  ChatSource,
  ChatStatus,
  InfiniteScrollProps,
  PendingApproval,
} from '@laravel/converse'
import { assertTransportOptions, connectionFor } from '@laravel/converse'
import {
  computed,
  getCurrentInstance,
  onScopeDispose,
  shallowRef,
  toValue,
  useId,
  watch,
  type ComputedRef,
  type MaybeRefOrGetter,
} from 'vue'
import type { UseChatOptions } from '../types'

/**
 * The thread a `useChat` call holds.
 */
export type UseChatReturn = {
  messages: ComputedRef<ChatMessage[]>
  threadId: ComputedRef<string | null>
  /**
   * The run this browser is following, and where in its log it is.
   */
  session: ComputedRef<ChatSession | null>
  streaming: ComputedRef<boolean>
  status: ComputedRef<ChatStatus>
  error: ComputedRef<string | null>
  errorCode: ComputedRef<string | null>
  validationErrors: ComputedRef<Record<string, string[]>>
  pendingApprovals: ComputedRef<PendingApproval[]>
  queued: ComputedRef<string[]>
  can: ComputedRef<ChatAbilities>
  infiniteScrollProps: ComputedRef<InfiniteScrollProps | null>
  send: (message: string, data?: Record<string, unknown>) => Promise<void>
  respond: (decisions: Record<string, ApprovalDecision>) => Promise<void>
  approve: (toolCallId: string) => Promise<void>
  reject: (toolCallId: string, reason?: string) => Promise<void>
  retry: () => Promise<void>
  attach: () => Promise<void>
  cancel: () => Promise<void>
  clearError: () => void
  reset: () => void
  /**
   * The framework-free store underneath, for anything this does not surface.
   */
  store: ChatStore
}

/**
 * Determine if the application was built for development, which the application's bundler decides.
 */
function isDevelopment(): boolean {
  // A browser without a bundler has no `process` at all, and that is a production page.
  try {
    return process.env.NODE_ENV !== 'production'
  } catch {
    return false
  }
}

/**
 * Hold the thread for a chat payload.
 */
export function useChat(source: MaybeRefOrGetter<ChatSource>, options: UseChatOptions = {}): UseChatReturn {
  // `useId` is only callable inside a component, and this need not be one.
  const scope = getCurrentInstance() === null ? 'chat' : useId()

  const payload = (): ChatSource => toValue(source)

  assertTransportOptions(options)

  const connection =
    options.connection ??
    connectionFor(payload, {
      headers: options.headers,
      credentials: options.credentials,
      csrfToken: options.csrfToken,
    })

  // Left undefined rather than wrapped, so the store falls back to the transcript on the payload.
  const history = options.history === undefined ? undefined : () => toValue(options.history)

  const store: ChatStore = createChat({
    source: payload,
    connection,
    history,
    attachments: () => toValue(options.attachments),
    data: () => toValue(options.data),
    queue: options.queue,
    scope,
    dev: isDevelopment(),
    onEvent: options.onEvent,
    onFinish: options.onFinish,
    onError: options.onError,
    onSessionChange: options.onSessionChange,
  })

  // A counter, since the store mutates a streaming message in place and a snapshot's identity proves nothing.
  const revision = shallowRef(0)

  const unsubscribe = store.subscribe(() => {
    revision.value += 1
  })

  // `getState()` calls the source getter from inside the computed, so Vue tracks the payload it reads.
  const state = computed<ChatState>(() => {
    void revision.value

    return store.getState()
  })

  watch(() => payload().threadId ?? null, store.syncSource)

  // Guarded on `window`, since `setup()` also runs on the server, where nothing can read the run.
  if (typeof window !== 'undefined' && store.getState().session !== null) {
    void store.attach()
  }

  onScopeDispose(() => {
    unsubscribe()

    // The local path: a scope going away stops reading the run, it does not stop the run.
    store.detach()
  })

  return {
    messages: computed(() => state.value.messages),
    threadId: computed(() => state.value.threadId),
    session: computed(() => state.value.session),
    streaming: computed(() => state.value.streaming),
    status: computed(() => state.value.status),
    error: computed(() => state.value.error),
    errorCode: computed(() => state.value.errorCode),
    validationErrors: computed(() => state.value.validationErrors),
    pendingApprovals: computed(() => state.value.pendingApprovals),
    queued: computed(() => state.value.queued),
    can: computed(() => state.value.can),
    infiniteScrollProps: computed(() => state.value.infiniteScrollProps),
    store,
    send: store.send,
    respond: store.respond,
    approve: store.approve,
    reject: store.reject,
    retry: store.retry,
    attach: store.attach,
    cancel: store.cancel,
    clearError: store.clearError,
    reset: store.reset,
  }
}
