/** Sending files with a turn. */

import { afterEach, describe, expect, it, vi } from 'vitest'
import { createChatComposer } from '../src/composer'
import { ChatRequestError, ChatThreadBusyError } from '../src/errors'
import {
  chatWith,
  deferred,
  payloadMessage,
  promptIn,
  settle,
  sourceRef,
  threadServer,
  transport,
  turnEvents,
} from './chatHarness'

afterEach(() => {
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

function storedPrompt() {
  return sourceRef({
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

    expect(revoke).toHaveBeenCalledWith(file.type === 'file' ? file.url : null)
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
    })
    expect(promptIn(requests[0])).toBe('Look')
    expect(file.name).toBe('receipt.png')
    expect(file.type).toBe('image/png')
    expect(new Uint8Array(await file.arrayBuffer())).toEqual(new Uint8Array([137, 80, 78, 71]))
  })

  it('reports a stored file it could not fetch again without sending the prompt', async () => {
    const { connection, requests } = transport()

    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(null, { status: 403 })))

    const chat = chatWith(storedPrompt(), { connection })

    await chat.retry()

    expect(requests).toEqual([])
    expect(chat.status).toBe('error')
    expect(chat.error).toBe('The file [receipt.png] could not be fetched again.')
  })
})
