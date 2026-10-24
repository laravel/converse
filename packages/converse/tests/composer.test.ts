/**
 * The composer's rules, stated as tests.
 */

import { describe, expect, it, vi } from 'vitest'
import type { ChatState, ChatStore } from '../src/chat'
import { createChatComposer } from '../src/composer'

function chatStore(overrides: Partial<ChatState> = {}, { kept = true } = {}) {
  const sent: string[] = []
  const sentFiles: (readonly File[])[] = []
  const state = { streaming: false, busy: false, ...overrides } as ChatState
  const chat = {
    getState: () => state,
    send: async (message: string, options: { files?: readonly File[] } = {}) => {
      sent.push(message)
      sentFiles.push(options.files ?? [])

      if (kept) {
        state.streaming = true
        state.busy = true
      }

      return kept
    },
  } as unknown as ChatStore

  return { chat, sent, sentFiles, state }
}

describe('submit', () => {
  it('sends the draft and empties it', () => {
    const { chat, sent } = chatStore()
    const composer = createChatComposer({ chat })

    composer.setDraft('Hello')
    composer.submit()

    expect(sent).toEqual(['Hello'])
    expect(composer.getDraft()).toBe('')
  })

  it('sends an explicit message without touching the draft', () => {
    const { chat, sent } = chatStore()
    const composer = createChatComposer({ chat })

    composer.setDraft('Typed but not sent')
    composer.submit('A button’s prompt')

    expect(sent).toEqual(['A button’s prompt'])
    expect(composer.getDraft()).toBe('Typed but not sent')
  })

  /*
   * The boundary the test above does not reach: with a different string, "not the draft" and "handed to us"
   * are the same answer. A suggestion chip offering what the reader has already typed tells them apart, and
   * only one of the two leaves the draft alone.
   */
  it('sends an explicit message matching the draft without emptying it', () => {
    const { chat, sent } = chatStore()
    const composer = createChatComposer({ chat })

    composer.setDraft('Same')
    composer.submit('Same')

    expect(sent).toEqual(['Same'])
    expect(composer.getDraft()).toBe('Same')
  })

  it('ignores a blank draft', () => {
    const { chat, sent } = chatStore()
    const composer = createChatComposer({ chat })

    composer.setDraft('   ')
    composer.submit()

    expect(sent).toEqual([])
    expect(composer.getDraft()).toBe('   ')
  })

  it('anchors the prompt it starts a run with', () => {
    const beginTurn = vi.fn()
    const { chat } = chatStore()

    createChatComposer({ chat, beginTurn }).submit('First')

    expect(beginTurn).toHaveBeenCalledOnce()
  })

  /*
   * `beginTurn()` reserves a viewport of room under the newest prompt. For a
   * turn that is only waiting, that scrolls away from the answer still
   * streaming and leaves the new prompt against an empty screen.
   */
  it('does not anchor a turn that is only queued', () => {
    const beginTurn = vi.fn()
    const { chat } = chatStore({ streaming: true, busy: true })

    createChatComposer({ chat, beginTurn }).submit('Second')

    expect(beginTurn).not.toHaveBeenCalled()
  })

  it('does not anchor a turn queued behind a catch-up', () => {
    const beginTurn = vi.fn()
    const { chat } = chatStore({ status: 'resuming', streaming: false, busy: true })

    createChatComposer({ chat, beginTurn }).submit('Second')

    expect(beginTurn).not.toHaveBeenCalled()
  })

  /*
   * `send()` starts the run, so a composer that asked afterwards would decide
   * every turn was queued and never anchor at all.
   */
  it('decides on the state before the send, not after', () => {
    const beginTurn = vi.fn()
    const { chat, state } = chatStore()

    const composer = createChatComposer({ chat, beginTurn })

    composer.submit('First')
    expect(beginTurn).toHaveBeenCalledOnce()
    expect(state.streaming).toBe(true)

    composer.submit('Second')
    expect(beginTurn).toHaveBeenCalledOnce()
  })
})

describe('the draft', () => {
  it('notifies subscribers when it changes', () => {
    const { chat } = chatStore()
    const composer = createChatComposer({ chat })
    const listener = vi.fn()

    composer.subscribe(listener)

    composer.setDraft('Typing')
    expect(listener).toHaveBeenCalledOnce()

    // Unchanged: a keystroke that changes nothing should not re-render.
    composer.setDraft('Typing')
    expect(listener).toHaveBeenCalledOnce()
  })
})

describe('a draft the store did not keep', () => {
  it('hands a draft the store did not keep back to the reader', async () => {
    const chat = {
      getState: () => ({ busy: true }) as ChatState,
      send: async () => false,
    } as unknown as ChatStore

    const composer = createChatComposer({ chat })

    composer.setDraft('Dropped')
    composer.submit()

    expect(composer.getDraft()).toBe('')

    await Promise.resolve()

    expect(composer.getDraft()).toBe('Dropped')
  })

  it('leaves a draft the reader started meanwhile alone', async () => {
    const chat = {
      getState: () => ({ busy: true }) as ChatState,
      send: async () => false,
    } as unknown as ChatStore

    const composer = createChatComposer({ chat })

    composer.setDraft('Dropped')
    composer.submit()
    composer.setDraft('Newer')

    await Promise.resolve()

    expect(composer.getDraft()).toBe('Newer')
  })

  it('never restores a message it was handed rather than typed', async () => {
    const chat = {
      getState: () => ({ busy: true }) as ChatState,
      send: async () => false,
    } as unknown as ChatStore

    const composer = createChatComposer({ chat })

    composer.submit('Explicit')

    await Promise.resolve()

    expect(composer.getDraft()).toBe('')
  })
})

describe('the files', () => {
  const receipt = new File(['1'], 'receipt.png', { type: 'image/png' })
  const invoice = new File(['2'], 'invoice.pdf', { type: 'application/pdf' })

  it('holds the files attached to the draft, once each', () => {
    const { chat } = chatStore()
    const composer = createChatComposer({ chat })
    const listener = vi.fn()

    composer.subscribe(listener)
    composer.addFiles([receipt, receipt])
    composer.addFiles([receipt, invoice])

    expect(composer.getFiles()).toEqual([receipt, invoice])
    expect(listener).toHaveBeenCalledTimes(2)
  })

  it('takes a file off the draft', () => {
    const { chat } = chatStore()
    const composer = createChatComposer({ chat })

    composer.addFiles([receipt, invoice])
    composer.removeFile(receipt)

    expect(composer.getFiles()).toEqual([invoice])
  })

  it('replaces the list rather than mutating it, so a reader can compare it by reference', () => {
    const { chat } = chatStore()
    const composer = createChatComposer({ chat })

    composer.addFiles([receipt])

    const before = composer.getFiles()

    composer.addFiles([invoice])

    expect(before).toEqual([receipt])
    expect(composer.getFiles()).not.toBe(before)
  })

  it('sends the draft’s files with it and empties both', () => {
    const { chat, sent, sentFiles } = chatStore()
    const composer = createChatComposer({ chat })

    composer.setDraft('Look')
    composer.addFiles([receipt])
    composer.submit()

    expect(sent).toEqual(['Look'])
    expect(sentFiles).toEqual([[receipt]])
    expect(composer.getDraft()).toBe('')
    expect(composer.getFiles()).toEqual([])
  })

  it('sends files without any text', () => {
    const { chat, sent, sentFiles } = chatStore()
    const composer = createChatComposer({ chat })

    composer.addFiles([receipt])
    composer.submit()

    expect(sent).toEqual([''])
    expect(sentFiles).toEqual([[receipt]])
  })

  it('sends an explicit message with only the files it was handed', () => {
    const { chat, sent, sentFiles } = chatStore()
    const composer = createChatComposer({ chat })

    composer.addFiles([receipt])
    composer.submit('A button’s prompt')
    composer.submit('With a file', { files: [invoice] })

    expect(sent).toEqual(['A button’s prompt', 'With a file'])
    expect(sentFiles).toEqual([[], [invoice]])
    expect(composer.getFiles()).toEqual([receipt])
  })

  it('sends the files a draft submit is handed along with the draft’s own, losing none', () => {
    const { chat, sent, sentFiles } = chatStore()
    const composer = createChatComposer({ chat })

    composer.addFiles([receipt])
    composer.submit(undefined, { files: [invoice, receipt] })

    expect(sent).toEqual([''])
    expect(sentFiles).toEqual([[receipt, invoice]])
    expect(composer.getFiles()).toEqual([])
  })

  it('puts back only the draft’s own files when the store does not keep a draft submit it handed others', async () => {
    const { chat } = chatStore({}, { kept: false })
    const composer = createChatComposer({ chat })

    composer.addFiles([receipt])
    composer.submit(undefined, { files: [invoice] })

    await Promise.resolve()

    expect(composer.getFiles()).toEqual([receipt])
  })

  it('notifies once when a change touches both the text and the files', async () => {
    const { chat } = chatStore({}, { kept: false })
    const composer = createChatComposer({ chat })
    const listener = vi.fn()

    composer.setDraft('Look')
    composer.addFiles([receipt])
    composer.subscribe(listener)

    composer.clear()
    expect(listener).toHaveBeenCalledTimes(1)

    composer.setDraft('Dropped')
    composer.addFiles([invoice])
    listener.mockClear()

    composer.submit()
    expect(listener).toHaveBeenCalledTimes(1)

    await Promise.resolve()
    expect(listener).toHaveBeenCalledTimes(2)
    expect(composer.getDraft()).toBe('Dropped')
    expect(composer.getFiles()).toEqual([invoice])
  })

  it('notifies nothing for a change that changes nothing', () => {
    const { chat } = chatStore()
    const composer = createChatComposer({ chat })
    const listener = vi.fn()

    composer.subscribe(listener)
    composer.clear()
    composer.removeFile(receipt)
    composer.addFiles([])

    expect(listener).not.toHaveBeenCalled()
  })

  it('keeps the same file list while only the text changes', () => {
    const { chat } = chatStore()
    const composer = createChatComposer({ chat })

    composer.addFiles([receipt])

    const files = composer.getFiles()

    composer.setDraft('Typing')
    composer.removeFile(invoice)

    expect(composer.getFiles()).toBe(files)
  })

  it('empties the files with the draft', () => {
    const { chat } = chatStore()
    const composer = createChatComposer({ chat })

    composer.addFiles([receipt])
    composer.clear()

    expect(composer.getFiles()).toEqual([])
  })

  it('puts the files of a draft the store did not keep back, after any attached meanwhile', async () => {
    const { chat } = chatStore({}, { kept: false })
    const composer = createChatComposer({ chat })

    composer.setDraft('Dropped')
    composer.addFiles([receipt])
    composer.submit()
    composer.addFiles([invoice])

    await Promise.resolve()

    expect(composer.getDraft()).toBe('Dropped')
    expect(composer.getFiles()).toEqual([receipt, invoice])
  })
})
