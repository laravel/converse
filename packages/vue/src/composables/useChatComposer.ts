import { createChatComposer, type ChatComposer, type ChatRejectedFile, type ChatStore } from '@laravel/converse'
import { computed, customRef, onScopeDispose, shallowRef, type ComputedRef, type Ref } from 'vue'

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
  /**
   * Two-way bindable: `v-model="draft"`.
   */
  draft: Ref<string>
  files: ComputedRef<readonly File[]>
  rejectedFiles: ComputedRef<readonly ChatRejectedFile[]>
  /**
   * Bind to the file input: `:accept="accept"`.
   */
  accept: ComputedRef<string>
}

/**
 * Hold the input area's draft for a chat store.
 */
export function useChatComposer(chat: ChatStore, { beginTurn }: UseChatComposerOptions = {}): UseChatComposer {
  const composer = createChatComposer({ chat, beginTurn })

  // A `customRef`, since the draft lives in the core composer and a mirrored `ref` would drift from it.
  const draft = customRef<string>((track, trigger) => {
    const stop = composer.subscribe(trigger)

    onScopeDispose(stop)

    return {
      get: () => {
        track()

        return composer.getDraft()
      },
      set: (value) => composer.setDraft(value),
    }
  })

  // A counter, since the composer's files are not reactive and only its notifications say they moved.
  const revision = shallowRef(0)

  onScopeDispose(
    composer.subscribe(() => {
      revision.value += 1
    }),
  )

  const files = computed(() => {
    void revision.value

    return composer.getFiles()
  })

  const rejectedFiles = computed(() => {
    void revision.value

    return composer.getRejectedFiles()
  })

  // The store reads the page's payload on every call, so the computed follows it.
  const accept = computed(() => composer.getAccept())

  return {
    draft,
    files,
    rejectedFiles,
    accept,
    addFiles: composer.addFiles,
    removeFile: composer.removeFile,
    submit: composer.submit,
    clear: composer.clear,
  }
}
