import { isAwaitingContent } from '@laravel/converse'
import { type ReactNode, useMemo } from 'react'
import { useChat } from './hooks/use-chat'
import { useChatComposer } from './hooks/use-chat-composer'
import { useTranscriptScroll } from './hooks/use-transcript-scroll'
import type { ChatComposerBindings, ChatProps } from './types'

/**
 * Render a chat for a chat payload.
 */
export function Chat({
  chat,
  data,
  attachments,
  queue,
  history,
  connection,
  headers,
  csrfToken,
  credentials,
  onEvent,
  onFinish,
  onError,
  hasPrevious = false,
  loadPrevious = () => {},
  anchorPrompts = true,
  children,
}: ChatProps): ReactNode {
  const thread = useChat(() => chat, {
    data: () => data ?? {},
    attachments: () => attachments ?? [],
    queue,
    history,
    connection,
    headers,
    csrfToken,
    credentials,
    onEvent,
    onFinish,
    onError,
  })

  const scroll = useTranscriptScroll()
  const composer = useChatComposer(thread.store, {
    beginTurn: anchorPrompts
      ? () => {
          void scroll.beginTurn()
        }
      : undefined,
  })

  const composerBindings = useMemo<ChatComposerBindings>(
    () => ({
      draft: composer.draft,
      setDraft: composer.setDraft,
      spacerStyle: scroll.spacerStyle,
      container: scroll.container,
      submit: composer.submit,
      clear: composer.clear,
    }),
    [composer, scroll],
  )

  return children({
    messages: thread.messages,
    threadId: thread.threadId,
    session: thread.session,
    streaming: thread.streaming,
    status: thread.status,
    error: thread.error,
    errorCode: thread.errorCode,
    validationErrors: thread.validationErrors,
    pendingApprovals: thread.pendingApprovals,
    queued: thread.queued,
    can: thread.can,
    infiniteScrollProps: thread.infiniteScrollProps,
    hasPrevious,
    loadPrevious,
    send: thread.send,
    respond: thread.respond,
    approve: thread.approve,
    reject: thread.reject,
    retry: thread.retry,
    attach: thread.attach,
    cancel: thread.cancel,
    clearError: thread.clearError,
    composer: composerBindings,
    reset: composer.reset,
    isAwaitingContent,
  })
}
