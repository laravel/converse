import type {
  AgUiEvent,
  ChatAttachment,
  ChatConnection,
  ChatMessage,
  ChatQueue,
  ChatSession,
  ChatSource,
} from '@laravel/converse'
import type { CSSProperties, ReactNode, RefCallback } from 'react'
import type { UseChatReturn } from './hooks/use-chat'

/**
 * A value, or a function returning the current one.
 */
export type ValueOrGetter<T> = T | (() => T)

/**
 * The options a chat may be created with.
 */
export type UseChatOptions = {
  connection?: ChatConnection
  /**
   * Extra input to send with each turn.
   */
  data?: ValueOrGetter<Record<string, unknown> | undefined>
  /**
   * The transcript, when it does not come from the payload.
   */
  history?: ValueOrGetter<ChatMessage[] | undefined>
  /**
   * Files to send with the next turn, already uploaded.
   */
  attachments?: ValueOrGetter<ChatAttachment[] | undefined>
  /**
   * What to do with a message typed while an answer is streaming.
   */
  queue?: ChatQueue
  /**
   * Extra headers to send with every request.
   */
  headers?: Record<string, string>
  /**
   * Overrides the CSRF token discovery.
   */
  csrfToken?: string
  credentials?: RequestCredentials
  onEvent?: (event: AgUiEvent) => void
  onFinish?: (message: ChatMessage) => void
  onError?: (error: Error) => void
  /**
   * Called with where the cursor moved to.
   */
  onSessionChange?: (session: ChatSession | null) => void
}

/**
 * The input area's bindings.
 */
export type ChatComposerBindings = {
  draft: string
  setDraft: (value: string) => void
  /**
   * Attach to the scrollable element: `<div ref={composer.container}>`.
   */
  container: RefCallback<HTMLElement>
  /**
   * Render on an empty element placed last inside the container.
   */
  spacerStyle: CSSProperties
  submit: (message?: string, data?: Record<string, unknown>) => void
  clear: () => void
}

/**
 * The properties the render function of `<Chat>` receives.
 */
export type ChatRenderProps = Omit<UseChatReturn, 'store'> & {
  hasPrevious: boolean
  loadPrevious: () => void
  composer: ChatComposerBindings
  /**
   * Determine if a message is waiting on its first content.
   */
  isAwaitingContent: (message: ChatMessage) => boolean
}

/**
 * The properties of the `<Chat>` component.
 */
export type ChatProps = {
  chat: ChatSource
  /**
   * Extra input to send with each turn.
   */
  data?: Record<string, unknown>
  /**
   * Files to send with the next turn, already uploaded.
   */
  attachments?: ChatAttachment[]
  /**
   * What to do with a message typed while an answer is streaming.
   */
  queue?: UseChatOptions['queue']
  /**
   * The transcript, when it does not come from the payload.
   */
  history?: ChatMessage[]
  /**
   * Replaces the transport, while the endpoint still comes from the payload.
   */
  connection?: ChatConnection
  headers?: Record<string, string>
  /**
   * Overrides the CSRF token discovery.
   */
  csrfToken?: string
  credentials?: RequestCredentials
  onEvent?: (event: AgUiEvent) => void
  onFinish?: (message: ChatMessage) => void
  onError?: (error: Error) => void
  /**
   * Determine if there is an older page of messages to load.
   */
  hasPrevious?: boolean
  /**
   * Load the previous page of messages.
   */
  loadPrevious?: () => void
  /**
   * Anchor each new prompt near the top of the transcript, on by default.
   */
  anchorPrompts?: boolean
  children: (props: ChatRenderProps) => ReactNode
}
