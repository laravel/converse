/** Sending files with a turn. */

import { afterEach, describe, expect, it, vi } from 'vitest'
import { createChatComposer } from '../src/composer'
import { ChatRequestError, ChatThreadBusyError } from '../src/errors'
import type { ChatSource } from '../src/types'
import {
  chatWith,
  deferred,
  payloadMessage,
  promptIn,
  settle,
  sourceRef,
  threadServer,
  transport,
  transcriptOf,
  turnEvents,
} from './chatHarness'

afterEach(() => {
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

function heldFetch() {
  const held = deferred()
  const fetch = vi.fn(
    (_url: string, init: RequestInit) =>
      new Promise<Response>((resolve, reject) => {
        init.signal?.addEventListener('abort', () => reject(init.signal?.reason), { once: true })
        void held.promise.then(() => resolve(new Response(new Blob([new Uint8Array([137, 80, 78, 71])]))))
      }),
  )

  return { fetch, release: held.resolve }
}

function storedPrompt(overrides: Partial<ChatSource> = {}) {
  return sourceRef({
    ...overrides,
    threadId: 'conv-1',
    messages: [
      payloadMessage({
        id: 'stored-user',
        role: 'user',
        content: [
          {
            type: 'image',
            source: { type: 'url', value: '/converse/support/web/conv-1/files?signature=abc', mimeType: 'image/png' },
            metadata: { filename: 'receipt.png' },
          },
          { type: 'text', text: 'Look' },
        ],
      }),
    ],
  })
}

function png(name = 'receipt.png'): File {
  return new File([new Uint8Array([137, 80, 78, 71])], name, { type: 'image/png' })
}

describe('the request', () => {
  it('hands the files to the connection beside a plain text body', async () => {
    const { connection, requests } = transport()
    const chat = chatWith(sourceRef(), { connection })
    const files = [png(), new File(['a,b'], 'rows.csv', { type: 'text/csv' })]

    await chat.send('Look at this', { files })

    expect(promptIn(requests[0])).toBe('Look at this')
    expect(requests[0].files).toEqual(files)
  })

  it('sends files without any text', async () => {
    const { connection, requests } = transport()
    const chat = chatWith(sourceRef(), { connection })
    const file = png()

    expect(await chat.send('  ', { files: [file] })).toBe(true)

    expect(promptIn(requests[0])).toBe('')
    expect(requests[0].files).toEqual([file])
  })

  it('sends no files with a message that has none', async () => {
    const { connection, requests } = transport()
    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Hello')

    expect(requests[0].files).toEqual([])
  })

  it('sends nothing for a blank message without files', async () => {
    const { connection, requests } = transport()
    const chat = chatWith(sourceRef(), { connection })

    expect(await chat.send('  ', { files: [] })).toBe(false)
    expect(requests).toEqual([])
  })

  it('sends no files with the reply to a pause', async () => {
    const { connection, requests } = transport()
    const chat = chatWith(sourceRef({ threadId: 'conv-1' }), { connection })

    await chat.respond({ 'call-1': { action: 'approve' } })

    expect(requests[0].files).toEqual([])
  })
})

describe('the upload policy', () => {
  it('hands the page’s upload policy to the composer through the state', () => {
    const attachments = { maxFiles: 5, maxBytes: 10485760, mimeTypes: ['image/*'] }

    expect(chatWith(sourceRef({ attachments })).store.getState().attachments).toEqual(attachments)
    expect(chatWith(sourceRef()).store.getState().attachments).toBeNull()
  })
})

describe('the prompt', () => {
  it('renders the files on the prompt as soon as it is sent', async () => {
    const { connection, next } = transport()
    const held = deferred()

    next(async (emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })

      await held.promise
    })

    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('Look', { files: [png()] })

    expect(chat.messages[0].parts).toEqual([
      { type: 'file', filename: 'receipt.png', mediaType: 'image/png', url: expect.stringMatching(/^blob:/) },
      { type: 'text', text: 'Look' },
    ])

    held.resolve()
    await running
  })

  it('lists the files of a queued message', async () => {
    const { connection, next } = transport()
    const held = deferred()

    next(async (emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })

      await held.promise
    })

    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('First')

    await settle()
    void chat.send('Second', { files: [png()] })

    expect(chat.queued).toEqual([
      {
        id: expect.any(String),
        content: 'Second',
        files: [
          { type: 'file', filename: 'receipt.png', mediaType: 'image/png', url: expect.stringMatching(/^blob:/) },
        ],
      },
    ])

    held.resolve()
    await running
  })
})

describe('previews', () => {
  const busy = new ChatThreadBusyError('conv-1', 'run-other', 3)

  it('keeps the preview of a message still on screen', async () => {
    const { connection } = transport()
    const revoke = vi.spyOn(URL, 'revokeObjectURL')
    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Look', { files: [png()] })

    expect(revoke).not.toHaveBeenCalled()
  })

  it('releases the preview of a message a busy thread dropped', async () => {
    const { connection, next } = transport()
    const held = deferred()
    const revoke = vi.spyOn(URL, 'revokeObjectURL')

    next(async (emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })

      await held.promise
    })

    const chat = chatWith(sourceRef(), { connection, queue: 'drop' })
    const running = chat.send('First')

    await settle()

    expect(await chat.send('Second', { files: [png()] })).toBe(false)
    expect(revoke).toHaveBeenCalledWith(expect.stringMatching(/^blob:/))

    held.resolve()
    await running
  })

  it('releases the previews of a thread the chat moved away from', async () => {
    const { connection } = transport()
    const revoke = vi.spyOn(URL, 'revokeObjectURL')
    const payload = sourceRef({ threadId: 'conv-1' })
    const chat = chatWith(payload, { connection })

    await chat.send('Look', { files: [png()] })

    const [file] = chat.messages[0].parts

    payload.current = { ...payload.current, threadId: 'conv-2' }
    chat.store.syncSource()

    expect(revoke).toHaveBeenCalledTimes(1)
    expect(revoke).toHaveBeenCalledWith(file.type === 'file' ? file.url : null)
  })

  it('releases the preview of a message a busy thread refused under drop', async () => {
    const server = threadServer()
    const revoke = vi.spyOn(URL, 'revokeObjectURL')
    const chat = chatWith(sourceRef({ threadId: 'conv-1' }), { connection: server.connection, queue: 'drop' })

    server.refuse(busy)

    expect(await chat.send('Mine', { files: [png()] })).toBe(false)
    expect(revoke).toHaveBeenCalledTimes(1)
    expect(revoke).toHaveBeenCalledWith(expect.stringMatching(/^blob:/))
  })

  it('keeps the preview of a refused message that waits for the other run', async () => {
    const server = threadServer()
    const revoke = vi.spyOn(URL, 'revokeObjectURL')
    const chat = chatWith(sourceRef({ threadId: 'conv-1' }), { connection: server.connection })

    server.refuse(busy)

    expect(await chat.send('Mine', { files: [png()] })).toBe(true)
    expect(revoke).not.toHaveBeenCalled()
  })

  it('releases the preview as soon as a snapshot replaces the prompt that showed it', async () => {
    const { connection, next } = transport()
    const revoke = vi.spyOn(URL, 'revokeObjectURL')

    next((emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })
      emit({
        type: 'MESSAGES_SNAPSHOT',
        messages: [payloadMessage({ id: 'stored-user', role: 'user', content: 'Look' })],
      })
      emit({ type: 'TEXT_MESSAGE_CONTENT', messageId: 'assistant-1', delta: 'Nice.' })
      emit({ type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-1' })
    })

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Look', { files: [png()] })

    expect(revoke).toHaveBeenCalledTimes(1)
    expect(chat.messages.map((message) => message.content)).toEqual(['Look', 'Nice.'])
  })

  it('releases the preview once the stored transcript carries the turn', async () => {
    const { connection, next } = transport()
    const revoke = vi.spyOn(URL, 'revokeObjectURL')
    const payload = sourceRef({ threadId: 'conv-1' })
    const chat = chatWith(payload, { connection })

    next((emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })
      emit({ type: 'TEXT_MESSAGE_CONTENT', messageId: 'assistant-1', delta: 'Hi' })
      emit({
        type: 'RUN_FINISHED',
        threadId: 'conv-1',
        runId: 'run-1',
        messageId: 'stored-answer',
        userMessageId: 'stored-user',
      })
    })

    await chat.send('Look', { files: [png()] })

    const [file] = chat.messages[0].parts

    expect(revoke).not.toHaveBeenCalled()

    payload.current = {
      ...payload.current,
      messages: [
        payloadMessage({ id: 'stored-user', role: 'user', content: 'Look' }),
        payloadMessage({ id: 'stored-answer', role: 'assistant', content: 'Hi' }),
      ],
    }
    chat.store.syncSource()

    expect(chat.messages.map((message) => message.content)).toEqual(['Look', 'Hi'])
    expect(revoke).toHaveBeenCalledTimes(1)
    expect(revoke).toHaveBeenCalledWith(file.type === 'file' ? file.url : null)
  })

  it('keeps the preview of a failed message while it is retried', async () => {
    const { connection, next } = transport()
    const revoke = vi.spyOn(URL, 'revokeObjectURL')

    next(() => {
      throw new Error('The provider fell over.')
    })

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Look', { files: [png()] })
    await chat.retry()

    expect(revoke).not.toHaveBeenCalled()
    expect(chat.messages[0].parts[0]).toMatchObject({ type: 'file', url: expect.stringMatching(/^blob:/) })
  })
})

describe('a thread another run is answering', () => {
  it('sends the refused turn with the same files once that run settles', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1' }), { connection: server.connection })
    const other = turnEvents('run-other', { id: 'stored-prompt', text: 'Other question' }, 'Other answer')
    const file = png()

    server.refuse(new ChatThreadBusyError('conv-1', 'run-other', 3))

    expect(await chat.send('Mine', { files: [file] })).toBe(true)
    expect(chat.queued.map((entry) => entry.files.map((part) => part.filename))).toEqual([['receipt.png']])

    server.accept({ threadId: 'conv-1', runId: 'run-mine', offset: 9 })
    server.write(4, [...other.prompt, ...other.answer, other.finished])

    await vi.waitFor(() => expect(server.sent).toHaveLength(2))

    expect(server.sent[0].files).toEqual([file])
    expect(server.sent[1].files).toEqual([file])
  })

  it('hands the files of a draft a busy thread dropped back to the composer', async () => {
    const { connection, next } = transport()
    const held = deferred()

    next(async (emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })

      await held.promise
    })

    const chat = chatWith(sourceRef(), { connection, queue: 'drop' })
    const composer = createChatComposer({ chat: chat.store })
    const file = png()
    const running = chat.send('First')

    await settle()

    composer.setDraft('Second')
    composer.addFiles([file])
    composer.submit()

    expect(composer.getFiles()).toEqual([])

    await vi.waitFor(() => expect(composer.getFiles()).toEqual([file]))

    expect(composer.getDraft()).toBe('Second')

    held.resolve()
    await running
  })
})

describe('validation errors', () => {
  it('reports a refused file under the key the server names it by', async () => {
    const { connection, next } = transport()

    next(() => {
      throw new ChatRequestError('Invalid.', 422, { 'files.1': ['The attachment type is not allowed.'] })
    })

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Look', { files: [png(), png('second.png')] })

    expect(chat.validationErrors).toEqual({ 'files.1': ['The attachment type is not allowed.'] })
  })
})

describe('retry', () => {
  it('sends the same files again', async () => {
    const { connection, next, requests } = transport()
    const file = png()

    next(() => {
      throw new Error('The provider fell over.')
    })

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Look', { files: [file] })
    await chat.retry()

    expect(requests[1].files).toEqual([file])
  })

  it('fetches the files of a stored prompt that was never answered and sends them again', async () => {
    const { connection, requests } = transport()
    const fetch = vi.fn().mockResolvedValue(new Response(new Blob([new Uint8Array([137, 80, 78, 71])])))

    vi.stubGlobal('fetch', fetch)

    const chat = chatWith(storedPrompt(), { connection })

    await chat.retry()

    const [file] = requests[0].files ?? []

    expect(fetch).toHaveBeenCalledWith('/converse/support/web/conv-1/files?signature=abc', {
      credentials: 'same-origin',
      signal: expect.any(AbortSignal),
    })
    expect(promptIn(requests[0])).toBe('Look')
    expect(file.name).toBe('receipt.png')
    expect(file.type).toBe('image/png')
    expect(new Uint8Array(await file.arrayBuffer())).toEqual(new Uint8Array([137, 80, 78, 71]))
  })

  it('fetches the files again through the connection that sends the turn', async () => {
    const { connection, requests } = transport()
    const fetchFile = vi.fn(async () => new Response(new Blob([new Uint8Array([137, 80, 78, 71])])))

    connection.fetchFile = fetchFile

    vi.stubGlobal('fetch', vi.fn())

    const chat = chatWith(storedPrompt(), { connection })

    await chat.retry()

    expect(fetchFile).toHaveBeenCalledWith({
      url: '/converse/support/web/conv-1/files?signature=abc',
      signal: expect.any(AbortSignal),
    })
    expect(fetch).not.toHaveBeenCalled()
    expect(requests[0].files.map((file) => file.name)).toEqual(['receipt.png'])
  })

  it('reports a stored file it could not fetch again without sending the prompt', async () => {
    const { connection, requests } = transport()

    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(null, { status: 403 })))

    const chat = chatWith(storedPrompt(), { connection })

    await chat.retry()

    expect(requests).toEqual([])
    expect(chat.status).toBe('error')
    expect(chat.error).toBe('The chat could not fetch "receipt.png" again.')
    expect(chat.messages.at(-1)).toMatchObject({ role: 'assistant', status: 'error' })
  })

  it('sends nothing to a thread the chat moved to while it fetched the files', async () => {
    const { connection, requests } = transport()
    const { fetch, release } = heldFetch()
    const payload = storedPrompt()

    vi.stubGlobal('fetch', fetch)

    const chat = chatWith(payload, { connection })
    const running = chat.retry()

    await settle()

    payload.current = { ...payload.current, threadId: 'conv-2', messages: [] }
    chat.store.syncSource()
    release()

    await running

    expect(requests).toEqual([])
    expect(chat.threadId).toBe('conv-2')
  })

  it('is busy, and cannot be retried again, while it fetches the files', async () => {
    const { connection } = transport()
    const { fetch, release } = heldFetch()

    vi.stubGlobal('fetch', fetch)

    const chat = chatWith(storedPrompt({ capabilities: { retry: true } }), { connection })
    const running = chat.retry()

    await settle()

    expect(chat.store.getState().busy).toBe(true)
    expect(chat.can.retry).toBe(false)

    release()
    await running
  })

  it('stops fetching the files when cancelled, even on a connection that can stop runs on the server', async () => {
    const server = threadServer()
    const { fetch } = heldFetch()

    vi.stubGlobal('fetch', fetch)

    const chat = chatWith(storedPrompt(), { connection: server.connection })
    const running = chat.retry()

    await settle()
    await chat.cancel()
    await running

    const [, init] = fetch.mock.calls[0]

    expect((init as RequestInit).signal?.aborted).toBe(true)
    expect(server.sent).toEqual([])
    expect(server.cancelled).toEqual([])
    expect(chat.status).toBe('ready')
  })

  it('fetches the files once when a busy thread makes it send them again', async () => {
    const server = threadServer()
    const fetch = vi.fn().mockImplementation(async () => new Response(new Blob([new Uint8Array([137, 80, 78, 71])])))
    const other = turnEvents('run-other', { id: 'other-prompt', text: 'Other question' }, 'Other answer')

    vi.stubGlobal('fetch', fetch)

    const chat = chatWith(storedPrompt(), { connection: server.connection })

    server.refuse(new ChatThreadBusyError('conv-1', 'run-other', 3))

    await chat.retry()

    server.accept({ threadId: 'conv-1', runId: 'run-mine', offset: 9 })
    server.write(4, [...other.prompt, ...other.answer, other.finished])

    await vi.waitFor(() => expect(server.sent).toHaveLength(2))

    expect(fetch).toHaveBeenCalledTimes(1)
    expect(server.sent[1].files?.map((file) => file.name)).toEqual(['receipt.png'])
    expect(transcriptOf(chat.messages)).toEqual([
      ['user', 'Look'],
      ['user', 'Other question'],
      ['assistant', 'Other answer'],
      ['assistant', ''],
    ])
  })

  it('renders the answer when a busy thread it interrupts makes it send them again', async () => {
    const server = threadServer()
    const other = turnEvents('run-other', { id: 'other-prompt', text: 'Other question' }, 'Other answer')

    vi.stubGlobal(
      'fetch',
      vi.fn().mockImplementation(async () => new Response(new Blob([new Uint8Array([137, 80, 78, 71])]))),
    )

    const chat = chatWith(storedPrompt(), { connection: server.connection, queue: 'interrupt' })

    server.refuse(new ChatThreadBusyError('conv-1', 'run-other', 3))

    await chat.retry()

    expect(server.cancelled).toEqual([{ threadId: 'conv-1', runId: 'run-other' }])

    server.accept({ threadId: 'conv-1', runId: 'run-mine', offset: 9 })
    server.write(4, [...other.prompt, ...other.answer, other.finished])

    await vi.waitFor(() => expect(server.sent).toHaveLength(2))

    expect(chat.messages.at(-1)).toMatchObject({ role: 'assistant', content: '' })
  })
})
