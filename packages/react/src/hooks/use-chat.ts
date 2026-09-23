import { createChat, type ChatStore } from '@laravel/converse'
import type {
  ApprovalDecision,
  ChatAbilities,
  ChatConnection,
  ChatMessage,
  ChatSession,
  ChatSource,
  ChatStatus,
  InfiniteScrollProps,
  PendingApproval,
} from '@laravel/converse'
import { assertTransportOptions, connectionFor } from '@laravel/converse'
import { useEffect, useId, useLayoutEffect, useMemo, useRef, useState, useSyncExternalStore } from 'react'
import type { UseChatOptions, ValueOrGetter } from '../types'

/**
 * The chat payload, or a function returning the current one.
 */
type ChatSourceInput = ValueOrGetter<ChatSource>

/**
 * The payload and options of the render in progress.
 */
type LatestConfig = {
  source: ChatSource
  options: UseChatOptions
}

/**
 * The thread a `useChat` call holds.
 */
export type UseChatReturn = {
  messages: ChatMessage[]
  threadId: string | null
  /**
   * The run this browser is following, and where in its log it is.
   */
  session: ChatSession | null
  streaming: boolean
  status: ChatStatus
  error: string | null
  errorCode: string | null
  validationErrors: Record<string, string[]>
  pendingApprovals: PendingApproval[]
  queued: string[]
  can: ChatAbilities
  infiniteScrollProps: InfiniteScrollProps | null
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
 * The layout effect, falling back to a plain effect on the server.
 */
const useIsoLayoutEffect = typeof window === 'undefined' ? useEffect : useLayoutEffect

/**
 * Hold the thread for a chat payload.
 */
export function useChat(source: ChatSourceInput, options: UseChatOptions = {}): UseChatReturn {
  const scope = `chat-${normalizeScope(useId())}`
  const resolvedSource = valueOf(source)
  const latest = useRef<LatestConfig | null>(null)

  if (latest.current === null) {
    latest.current = { source: resolvedSource, options }
  }

  // Assigned during render, since `getState()` reads here and an effect would leave it a render behind.
  latest.current.source = resolvedSource
  latest.current.options = options

  const current = (): LatestConfig => latest.current as LatestConfig

  const customHistory = useRef(options.history !== undefined)

  const [store] = useState<ChatStore>(() => {
    // Resolved per turn, so a transport passed as a prop can be replaced without remounting.
    const transport = (): ChatConnection => {
      const latestOptions = current().options

      assertTransportOptions(latestOptions)

      return (
        latestOptions.connection ??
        connectionFor(() => current().source, {
          headers: latestOptions.headers,
          credentials: latestOptions.credentials,
          csrfToken: latestOptions.csrfToken,
        })
      )
    }

    const connection: ChatConnection = (request) => transport()(request)

    // A getter, not an assignment: the store probes `attach` by presence, and the transport is resolved per turn.
    Object.defineProperty(connection, 'attach', {
      get: (): ChatConnection['attach'] =>
        transport().attach === undefined ? undefined : (request) => transport().attach?.(request) ?? Promise.resolve(),
    })

    Object.defineProperty(connection, 'cancel', {
      get: (): ChatConnection['cancel'] => {
        const cancel = transport().cancel

        return cancel === undefined ? undefined : (request) => cancel(request)
      },
    })

    return createChat({
      source: () => current().source,
      connection,
      history: customHistory.current ? () => valueOf(current().options.history) : undefined,
      attachments: () => valueOf(current().options.attachments),
      data: () => valueOf(current().options.data),
      queue: options.queue,
      scope,
      onEvent: (event) => current().options.onEvent?.(event),
      onFinish: (message) => current().options.onFinish?.(message),
      onError: (error) => current().options.onError?.(error),
      onSessionChange: (session) => current().options.onSessionChange?.(session),
    })
  })

  const state = useSyncExternalStore(store.subscribe, store.getState, store.getState)
  const sourceThreadId = current().source.threadId ?? null

  useIsoLayoutEffect(() => {
    store.syncSource()
  }, [store, sourceThreadId])

  useEffect(() => {
    if (store.getState().session !== null) {
      void store.attach()
    }
  }, [store])

  // The local path: a component going away stops reading the run, it does not stop the run.
  useEffect(() => () => store.detach(), [store])

  return useMemo(
    () => ({
      messages: state.messages,
      threadId: state.threadId,
      session: state.session,
      streaming: state.streaming,
      status: state.status,
      error: state.error,
      errorCode: state.errorCode,
      validationErrors: state.validationErrors,
      pendingApprovals: state.pendingApprovals,
      queued: state.queued,
      can: state.can,
      infiniteScrollProps: state.infiniteScrollProps,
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
    }),
    [state, store],
  )
}

/**
 * Resolve a value that may be given as a getter.
 */
function valueOf<T>(value: ValueOrGetter<T>): T
function valueOf<T>(value: ValueOrGetter<T> | undefined): T | undefined
function valueOf<T>(value: ValueOrGetter<T> | undefined): T | undefined {
  return typeof value === 'function' ? (value as () => T)() : value
}

/**
 * Strip a generated id down to the characters an event scope may contain.
 */
function normalizeScope(scope: string): string {
  return scope.replace(/[^A-Za-z0-9_-]/g, '') || 'react'
}
