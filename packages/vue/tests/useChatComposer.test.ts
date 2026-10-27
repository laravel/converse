/**
 * The draft lives in the core composer, not in the adapter.
 *
 * `composer.test.ts` in core covers what a draft does; this covers the one thing Vue adds — a
 * `customRef` so `v-model` reads and writes the composer itself rather than a mirror of it.
 */

import { createChat, type ChatConnection, type ChatSource } from '@laravel/converse'
import { describe, expect, it } from 'vitest'
import { effectScope, shallowRef, watch } from 'vue'
import { useChatComposer } from '../src/composables/useChatComposer'

const neverResolves: ChatConnection = () => new Promise(() => {})

function composerIn(scope = effectScope()) {
  const chat = createChat({
    source: () => ({ endpoint: '/chat' }),
    connection: neverResolves,
  })
  const composer = scope.run(() => useChatComposer(chat))!

  return { chat, composer, scope }
}

describe('the draft', () => {
  it('is two-way bindable', () => {
    const { composer } = composerIn()

    composer.draft.value = 'Half a thought'

    expect(composer.draft.value).toBe('Half a thought')
  })

  it('tracks, so a template re-renders when the draft changes', async () => {
    const scope = effectScope()
    const { composer } = composerIn(scope)
    const seen: string[] = []

    scope.run(() =>
      watch(composer.draft, (value) => seen.push(value), {
        flush: 'sync',
      }),
    )

    composer.draft.value = 'Typed'
    composer.clear()

    expect(seen).toEqual(['Typed', ''])
  })

  it('reads the composer rather than a mirror of it, so clearing is visible', () => {
    const { composer } = composerIn()

    composer.draft.value = 'Sent'
    composer.clear()

    expect(composer.draft.value).toBe('')
  })

  it('stops listening once the scope is disposed', () => {
    const scope = effectScope()
    const { composer } = composerIn(scope)

    composer.draft.value = 'Typed'
    scope.stop()

    // The ref keeps reading the composer; it just no longer triggers anything.
    expect(composer.draft.value).toBe('Typed')
  })
})

describe('the files', () => {
  it('tracks, keeping the instances it was handed', () => {
    const scope = effectScope()
    const { composer } = composerIn(scope)
    const receipt = new File(['1'], 'receipt.png', { type: 'image/png' })
    const seen: (readonly File[])[] = []

    scope.run(() => watch(composer.files, (files) => seen.push(files), { flush: 'sync' }))

    composer.addFiles([receipt])

    expect(composer.files.value[0]).toBe(receipt)

    composer.removeFile(receipt)

    expect(seen).toEqual([[receipt], []])
  })

  it('tracks the files the upload policy set aside, and the types a file input may offer as the page changes', () => {
    const payload = shallowRef<ChatSource>({
      endpoint: '/chat',
      attachments: { maxFiles: 5, maxBytes: 1024, mimeTypes: ['image/*'] },
    })
    const chat = createChat({ source: () => payload.value, connection: neverResolves })
    const composer = effectScope().run(() => useChatComposer(chat))!
    const archive = new File(['PK'], 'archive.zip', { type: 'application/zip' })

    expect(composer.accept.value).toBe('image/*')

    composer.addFiles([archive])

    expect(composer.files.value).toEqual([])
    expect(composer.rejectedFiles.value).toEqual([{ file: archive, reason: 'The attachment type is not allowed.' }])

    payload.value = {
      ...payload.value,
      attachments: { maxFiles: 5, maxBytes: 1024, mimeTypes: ['image/*', 'application/zip'] },
    }

    expect(composer.accept.value).toBe('image/*,application/zip')
  })
})
