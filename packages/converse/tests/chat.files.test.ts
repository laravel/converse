/** Sending files with a turn. */

import { afterEach, describe, expect, it, vi } from 'vitest'
import { ChatRequestError } from '../src/errors'
import { chatWith, deferred, payloadMessage, promptIn, settle, sourceRef, transport } from './chatHarness'

afterEach(() => {
  vi.unstubAllGlobals()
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
