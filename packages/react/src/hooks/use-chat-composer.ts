import { createChatComposer, type ChatComposer, type ChatRejectedFile, type ChatStore } from '@laravel/converse'
import { useInsertionEffect, useMemo, useRef, useSyncExternalStore } from 'react'

/**
 * The options a composer may be created with.
 */
export type UseChatComposerOptions = {
  beginTurn?: () => void
}

/**
 * The draft a `useChatComposer` call holds.
 */
export type UseChatComposer = Pick<ChatComposer, 'submit' | 'clear' | 'addFiles' | 'removeFile'> & {
  draft: string
  setDraft: (value: string) => void
  files: readonly File[]
  rejectedFiles: readonly ChatRejectedFile[]
  accept: string
  composer: ChatComposer
}

/**
 * Hold the input area's draft for a chat store.
 */
export function useChatComposer(chat: ChatStore, { beginTurn }: UseChatComposerOptions = {}): UseChatComposer {
  const latest = useRef({ beginTurn })

  useInsertionEffect(() => {
    latest.current = { beginTurn }
  })

  const composer = useMemo(
    () =>
      createChatComposer({
        chat,
        beginTurn: () => latest.current.beginTurn?.(),
      }),
    [chat],
  )

  const draft = useSyncExternalStore(composer.subscribe, composer.getDraft, composer.getDraft)
  const files = useSyncExternalStore(composer.subscribe, composer.getFiles, composer.getFiles)
  const rejectedFiles = useSyncExternalStore(composer.subscribe, composer.getRejectedFiles, composer.getRejectedFiles)

  // Read on each render: it follows the page's payload, which re-renders the chat when it changes.
  const accept = composer.getAccept()

  return useMemo(
    () => ({
      draft,
      setDraft: composer.setDraft,
      files,
      rejectedFiles,
      accept,
      addFiles: composer.addFiles,
      removeFile: composer.removeFile,
      submit: composer.submit,
      clear: composer.clear,
      composer,
    }),
    [composer, draft, files, rejectedFiles, accept],
  )
}
