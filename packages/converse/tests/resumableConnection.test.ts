/**
 * The transport that follows a run's durable log: where it resumes from, what it does with the sentinel
 * the server closes a read with, and the request that stops the run for good.
 */

import { afterEach, describe, expect, it, vi } from 'vitest'
import { ChatRequestError, ChatStreamStalledError, ChatThreadBusyError } from '../src/errors'
import { StreamResponseError } from '../src/eventStream'
import { createResumableConnection, resumableConnectionConfig } from '../src/resumableConnection'
import { resumableReaderFor, type JsonEventStreamReader } from '../src/streamReader'
import type { AgUiEvent, ChatSession, ChatSource } from '../src/types'
import {
  csrf,
  FakeFailure,
  frame,
  isFailure,
  request,
  sessionResponse,
  silentRead,
  superseded,
  type FakeReader,
} from './streamDoubles'

afterEach(() => {
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
  vi.useRealTimers()
})

describe('the resumable connection', () => {
  it('reconnects from the current cursor after an idle converse-stream-end', async () => {
    vi.useFakeTimers()
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        sessionResponse({
          threadId: 'conv-1',
          runId: 'run-1',
          cursor: -1,
        }),
      ),
    )

    const events: AgUiEvent[] = []
    const sessions: ChatSession[] = []
    const read = vi
      .fn()
      .mockImplementationOnce(async ({ onEvent }) => {
        onEvent(
          { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' },
          frame(0, null, {
            type: 'RUN_STARTED',
            threadId: 'conv-1',
            runId: 'run-1',
          }),
        )
        onEvent(
          {
            type: 'TEXT_MESSAGE_CONTENT',
            messageId: 'm-1',
            delta: 'Hi',
          },
          frame(1, null, {
            type: 'TEXT_MESSAGE_CONTENT',
            messageId: 'm-1',
            delta: 'Hi',
          }),
        )
        onEvent(
          { reason: 'idle', lastSequence: 1 },
          frame(1, 'converse-stream-end', { reason: 'idle', lastSequence: 1 }),
        )
      })
      .mockImplementationOnce(async ({ onEvent }) => {
        onEvent(
          {
            type: 'TEXT_MESSAGE_CONTENT',
            messageId: 'm-1',
            delta: ' there',
          },
          frame(2, null, {
            type: 'TEXT_MESSAGE_CONTENT',
            messageId: 'm-1',
            delta: ' there',
          }),
        )
        onEvent({ reason: 'finished' }, frame(2, 'converse-stream-end', { reason: 'finished' }))
      })

    const running = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    })({
      ...request({ onEvent: (event) => events.push(event) }),
      onSessionChange: (session) => sessions.push(session),
    })

    await vi.advanceTimersByTimeAsync(1000)
    await running

    expect(read.mock.calls.map((call) => call[0].url)).toEqual([
      '/chat/agent/conv-1/stream?run=run-1&after=-1',
      '/chat/agent/conv-1/stream?run=run-1&after=1',
    ])
    expect(events.map((event) => event.type)).toEqual(['RUN_STARTED', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_CONTENT'])
    expect(sessions[sessions.length - 1]).toEqual({
      threadId: 'conv-1',
      runId: 'run-1',
      cursor: 2,
    })
  })

  /*
   * The body still carries a `runId`, because `RunAgentInput` has the field and a plain AG-UI backend echoes
   * it back on `RUN_STARTED`. The durable route does not: a run id is the primary key of the log, so the
   * server mints one and answers with it, and the read that follows names that one. What the request asked
   * for never reaches the stream URL.
   */
  it('follows the run the 202 names, not the one the request asked for', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        sessionResponse({
          threadId: 'conv-1',
          runId: 'run-minted',
          cursor: -1,
        }),
      ),
    )

    const sessions: ChatSession[] = []
    const read = vi.fn().mockImplementation(async ({ onEvent }) => {
      onEvent({ reason: 'finished' }, frame(0, 'converse-stream-end', { reason: 'finished' }))
    })

    await createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    })({
      ...request(),
      body: { threadId: 'conv-1', runId: 'chat-run-1' },
      onSessionChange: (session) => sessions.push(session),
    })

    expect(read.mock.calls.map((call) => call[0].url)).toEqual(['/chat/agent/conv-1/stream?run=run-minted&after=-1'])
    expect(sessions).toEqual([{ threadId: 'conv-1', runId: 'run-minted', cursor: -1 }])
  })

  it('stops when converse-stream-end says the run settled', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        sessionResponse({
          threadId: 'conv-1',
          runId: 'run-1',
          cursor: -1,
        }),
      ),
    )

    const read = vi.fn().mockImplementation(async ({ onEvent }) => {
      onEvent({ reason: 'finished' }, frame(null, 'converse-stream-end', { reason: 'finished' }))
    })

    await createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    })(request())

    expect(read).toHaveBeenCalledOnce()
  })

  it('keeps following after RUN_FINISHED until a settled converse-stream-end arrives', async () => {
    vi.useFakeTimers()
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        sessionResponse({
          threadId: 'conv-1',
          runId: 'run-1',
          cursor: -1,
        }),
      ),
    )

    const read = vi
      .fn()
      .mockImplementationOnce(async ({ onEvent }) => {
        onEvent(
          {
            type: 'RUN_FINISHED',
            threadId: 'conv-1',
            runId: 'run-1',
          },
          frame(0, null, {
            type: 'RUN_FINISHED',
            threadId: 'conv-1',
            runId: 'run-1',
          }),
        )
      })
      .mockImplementationOnce(async ({ onEvent }) => {
        onEvent({ reason: 'finished' }, frame(0, 'converse-stream-end', { reason: 'finished' }))
      })

    const running = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    })(request())

    await vi.advanceTimersByTimeAsync(1000)
    await running

    expect(read).toHaveBeenCalledTimes(2)
  })

  it('restarts the run named by a superseded sentinel from the beginning', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        sessionResponse({
          threadId: 'conv-1',
          runId: 'run-old',
          cursor: 5,
        }),
      ),
    )

    const sessions: ChatSession[] = []
    const read = vi
      .fn()
      .mockImplementationOnce(async ({ onEvent }) => {
        onEvent(superseded, frame(null, 'converse-stream-end', superseded))
      })
      .mockImplementationOnce(async ({ onEvent }) => {
        onEvent(
          {
            type: 'RUN_STARTED',
            threadId: 'conv-1',
            runId: 'run-live',
          },
          frame(0, null, {
            type: 'RUN_STARTED',
            threadId: 'conv-1',
            runId: 'run-live',
          }),
        )
        onEvent({ reason: 'finished' }, frame(0, 'converse-stream-end', { reason: 'finished' }))
      })

    await createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    })({
      ...request(),
      onSessionChange: (session) => sessions.push(session),
    })

    expect(read.mock.calls.map((call) => call[0].url)).toEqual([
      '/chat/agent/conv-1/stream?run=run-old&after=5',
      '/chat/agent/conv-1/stream?run=run-live&after=-1',
    ])
    expect(sessions).toContainEqual({
      threadId: 'conv-1',
      runId: 'run-live',
      cursor: -1,
    })
  })

  /*
   * `settled` is the only reason that ends the turn. `superseded` reports that the run we were reading has
   * been replaced, which is a reason to reconnect rather than to stop — the answer the user is waiting for
   * is being written to the run the sentinel names.
   */
  it('keeps reading after a superseded sentinel, where a settled one would have stopped', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        sessionResponse({
          threadId: 'conv-1',
          runId: 'run-old',
          cursor: 5,
        }),
      ),
    )

    const events: AgUiEvent[] = []
    const read = vi
      .fn()
      .mockImplementationOnce(async ({ onEvent }) => {
        onEvent(superseded, frame(null, 'converse-stream-end', superseded))
      })
      .mockImplementationOnce(async ({ onEvent }) => {
        onEvent(
          {
            type: 'TEXT_MESSAGE_CONTENT',
            messageId: 'm-1',
            delta: 'Fresh',
          },
          frame(0, null, {
            type: 'TEXT_MESSAGE_CONTENT',
            messageId: 'm-1',
            delta: 'Fresh',
          }),
        )
        onEvent({ reason: 'finished' }, frame(0, 'converse-stream-end', { reason: 'finished' }))
      })

    await createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    })(request({ onEvent: (event) => events.push(event) }))

    expect(read).toHaveBeenCalledTimes(2)
    expect(events).toEqual([{ type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: 'Fresh' }])
  })

  it('catches up on a thread without posting a turn, taking whatever run is live', async () => {
    const fetch = vi.fn()

    vi.stubGlobal('fetch', fetch)

    const sessions: ChatSession[] = []
    const read = vi.fn().mockImplementation(async ({ onEvent }) => {
      onEvent(
        { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-live' },
        frame(0, null, {
          type: 'RUN_STARTED',
          threadId: 'conv-1',
          runId: 'run-live',
        }),
      )
      onEvent({ reason: 'finished' }, frame(0, 'converse-stream-end', { reason: 'finished' }))
    })

    const connection = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    })

    await connection.attach?.({
      threadId: 'conv-1',
      session: null,
      signal: new AbortController().signal,
      onEvent: () => {},
      onSessionChange: (session) => sessions.push(session),
    })

    // No `POST`: attaching claims no run, and names none either — `run` is optional on the route, and
    // `RUN_STARTED` is where the client learns which one it is reading.
    expect(fetch).not.toHaveBeenCalled()
    expect(read.mock.calls[0][0].url).toBe('/chat/agent/conv-1/stream?after=-1&follow=0')
    expect(sessions).toEqual([{ threadId: 'conv-1', runId: 'run-live', cursor: 0 }])
  })

  it('resumes the run the persisted session names, from where it left off', async () => {
    const read = vi.fn().mockImplementation(async ({ onEvent }) => {
      onEvent({ reason: 'finished' }, frame(null, 'converse-stream-end', { reason: 'finished' }))
    })

    const connection = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    })

    await connection.attach?.({
      threadId: 'conv-1',
      session: { threadId: 'conv-1', runId: 'run-1', cursor: 17 },
      signal: new AbortController().signal,
      onEvent: () => {},
    })

    expect(read.mock.calls[0][0].url).toBe('/chat/agent/conv-1/stream?run=run-1&after=17&follow=0')
  })

  /*
   * Eve's rule, and the reason `?follow=0` was built: a settled tail reaches `ready` after a bounded
   * catch-up check rather than waiting out the live stream's idle timeout. The bound is what returns the
   * PHP worker — a following read of a thread nobody is talking in occupies one until the idle cap fires,
   * where this one answers at the tail the server measured and closes.
   */
  it('attaches with a bounded read and stops there when the tail has settled', async () => {
    vi.useFakeTimers()

    const read = vi.fn().mockImplementation(async ({ onEvent }) => {
      onEvent(
        { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' },
        frame(0, null, {
          type: 'RUN_STARTED',
          threadId: 'conv-1',
          runId: 'run-1',
        }),
      )
      onEvent({ reason: 'finished' }, frame(0, 'converse-stream-end', { reason: 'finished' }))
    })

    const connection = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    })

    const running = connection.attach?.({
      threadId: 'conv-1',
      session: { threadId: 'conv-1', runId: 'run-1', cursor: -1 },
      signal: new AbortController().signal,
      onEvent: () => {},
    })

    await vi.advanceTimersByTimeAsync(30_000)
    await running

    expect(read).toHaveBeenCalledOnce()
    expect(read.mock.calls[0][0].url).toBe('/chat/agent/conv-1/stream?run=run-1&after=-1&follow=0')
  })

  /*
   * The other half of the same rule: the bounded check found a turn still in flight, so eve keeps
   * following it. The second read drops the bound and starts at the cursor the first one reached — and it
   * happens with no timer advanced at all, because backing off here would mean waiting to be told about
   * frames the server has already said are coming.
   */
  it('follows on from the bounded catch-up when the run is still in flight', async () => {
    vi.useFakeTimers()

    const read = vi
      .fn()
      .mockImplementationOnce(async ({ onEvent }) => {
        onEvent(
          {
            type: 'TEXT_MESSAGE_CONTENT',
            messageId: 'm-1',
            delta: 'Half ',
          },
          frame(4, null, {
            type: 'TEXT_MESSAGE_CONTENT',
            messageId: 'm-1',
            delta: 'Half ',
          }),
        )
        onEvent(
          { reason: 'idle', lastSequence: 4 },
          frame(4, 'converse-stream-end', { reason: 'idle', lastSequence: 4 }),
        )
      })
      .mockImplementationOnce(async ({ onEvent }) => {
        onEvent(
          {
            type: 'TEXT_MESSAGE_CONTENT',
            messageId: 'm-1',
            delta: 'an answer.',
          },
          frame(5, null, {
            type: 'TEXT_MESSAGE_CONTENT',
            messageId: 'm-1',
            delta: 'an answer.',
          }),
        )
        onEvent({ reason: 'finished' }, frame(5, 'converse-stream-end', { reason: 'finished' }))
      })

    const events: AgUiEvent[] = []

    const connection = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    })

    await connection.attach?.({
      threadId: 'conv-1',
      session: { threadId: 'conv-1', runId: 'run-1', cursor: 3 },
      signal: new AbortController().signal,
      onEvent: (event) => events.push(event),
    })

    expect(read.mock.calls.map((call) => call[0].url)).toEqual([
      '/chat/agent/conv-1/stream?run=run-1&after=3&follow=0',
      '/chat/agent/conv-1/stream?run=run-1&after=4',
    ])
    expect(events.map((event) => (event.type === 'TEXT_MESSAGE_CONTENT' ? event.delta : event.type))).toEqual([
      'Half ',
      'an answer.',
    ])
  })

  /*
   * A read that never reached the server says nothing about whether the run is still in flight, so the
   * retry asks the same bounded question rather than holding a worker open on a settled tail.
   */
  it('stays bounded when a bounded read fails transiently', async () => {
    vi.useFakeTimers()

    const failure = new FakeFailure(503, 'Service unavailable')

    const read = vi
      .fn()
      .mockRejectedValueOnce(failure)
      .mockImplementationOnce(async ({ onEvent }: Parameters<FakeReader>[0]) => {
        onEvent({ reason: 'finished' }, frame(4, 'converse-stream-end', { reason: 'finished' }))
      })

    const connection = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
      isResponseFailure: isFailure,
    })

    const running = connection.attach?.({
      threadId: 'conv-1',
      session: { threadId: 'conv-1', runId: 'run-1', cursor: 3 },
      signal: new AbortController().signal,
      onEvent: () => {},
    })

    await vi.advanceTimersByTimeAsync(30_000)
    await running

    expect(read.mock.calls.map((call) => call[0].url)).toEqual([
      '/chat/agent/conv-1/stream?run=run-1&after=3&follow=0',
      '/chat/agent/conv-1/stream?run=run-1&after=3&follow=0',
    ])
  })

  it('stays bounded when a bounded read applies a frame and then fails transiently', async () => {
    vi.useFakeTimers()

    const failure = new FakeFailure(503, 'Service unavailable')

    const read = vi
      .fn()
      .mockImplementationOnce(async ({ onEvent }: Parameters<FakeReader>[0]) => {
        onEvent(
          {
            type: 'TEXT_MESSAGE_CONTENT',
            messageId: 'm-1',
            delta: 'Half ',
          },
          frame(4, null, {
            type: 'TEXT_MESSAGE_CONTENT',
            messageId: 'm-1',
            delta: 'Half ',
          }),
        )

        throw failure
      })
      .mockImplementationOnce(async ({ onEvent }: Parameters<FakeReader>[0]) => {
        onEvent({ reason: 'finished' }, frame(5, 'converse-stream-end', { reason: 'finished' }))
      })

    const events: AgUiEvent[] = []

    const connection = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
      isResponseFailure: isFailure,
    })

    const running = connection.attach?.({
      threadId: 'conv-1',
      session: { threadId: 'conv-1', runId: 'run-1', cursor: 3 },
      signal: new AbortController().signal,
      onEvent: (event) => events.push(event),
    })

    await vi.advanceTimersByTimeAsync(30_000)
    await running

    expect(read.mock.calls.map((call) => call[0].url)).toEqual([
      '/chat/agent/conv-1/stream?run=run-1&after=3&follow=0',
      '/chat/agent/conv-1/stream?run=run-1&after=4&follow=0',
    ])
    expect(events).toHaveLength(1)
  })

  /*
   * The transcript fallback is numbered from zero however far this reader had already read, so a cursor
   * of 17 would otherwise discard every frame of it. A `RUN_STARTED` at or below the cursor is the tell:
   * the server is narrating a log from the top rather than continuing ours.
   */
  it('rewinds the cursor when the server starts a log over, and publishes the rewind first', async () => {
    const events: AgUiEvent[] = []
    const sessions: ChatSession[] = []
    const snapshot = { type: 'MESSAGES_SNAPSHOT', messages: [] }

    const read = vi.fn().mockImplementation(async ({ onEvent }) => {
      onEvent(
        { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-2' },
        frame(0, null, {
          type: 'RUN_STARTED',
          threadId: 'conv-1',
          runId: 'run-2',
        }),
      )
      onEvent(snapshot, frame(1, null, snapshot))
      onEvent({ reason: 'finished' }, frame(1, 'converse-stream-end', { reason: 'finished' }))
    })

    const connection = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    })

    await connection.attach?.({
      threadId: 'conv-1',
      session: { threadId: 'conv-1', runId: 'run-1', cursor: 17 },
      signal: new AbortController().signal,
      onEvent: (event) => events.push(event),
      onSessionChange: (session) => sessions.push(session),
    })

    expect(events.map((event) => event.type)).toEqual(['RUN_STARTED', 'MESSAGES_SNAPSHOT'])

    // The rewind is announced before the frame it lets through, since the store holds a watermark of its
    // own and would otherwise drop the same frames for the same reason.
    expect(sessions).toEqual([
      { threadId: 'conv-1', runId: 'run-2', cursor: -1 },
      { threadId: 'conv-1', runId: 'run-2', cursor: 0 },
      { threadId: 'conv-1', runId: 'run-2', cursor: 1 },
    ])
  })

  it('refuses a superseded sentinel that does not name the run that replaced ours', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        sessionResponse({
          threadId: 'conv-1',
          runId: 'run-old',
          cursor: 5,
        }),
      ),
    )

    const read = vi.fn().mockImplementation(async ({ onEvent }) => {
      onEvent(
        { reason: 'superseded', lastSequence: 3 },
        frame(null, 'converse-stream-end', { reason: 'superseded', lastSequence: 3 }),
      )
    })

    await expect(
      createResumableConnection({
        url: '/chat/agent',
        streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
        csrf,
        read,
      })(request()),
    ).rejects.toThrow('The chat stream sent a superseded converse-stream-end sentinel without a run.')
  })

  it('gives up after the idle budget and surfaces the give-up as an error', async () => {
    vi.useFakeTimers()
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        sessionResponse({
          threadId: 'conv-1',
          runId: 'run-1',
          cursor: -1,
        }),
      ),
    )

    const read = vi.fn().mockImplementation(async ({ onEvent }) => {
      onEvent({ reason: 'idle', lastSequence: 0 }, frame(0, 'converse-stream-end', { reason: 'idle', lastSequence: 0 }))
    })

    const running = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
      idleAttempts: 2,
    })(request())

    const settled = expect(running).rejects.toThrow(ChatStreamStalledError)

    await vi.advanceTimersByTimeAsync(60_000)
    await settled

    // Two reads spend the budget and the third is the one that gives up, rather than a fourth, a fifth and a
    // tab that never recovers.
    expect(read).toHaveBeenCalledTimes(3)
  })

  it('never abandons a progressing turn: one applied frame resets the budget', async () => {
    vi.useFakeTimers()
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        sessionResponse({
          threadId: 'conv-1',
          runId: 'run-1',
          cursor: -1,
        }),
      ),
    )

    const idle: FakeReader = async ({ onEvent }) => {
      onEvent({ reason: 'idle', lastSequence: 1 }, frame(1, 'converse-stream-end', { reason: 'idle', lastSequence: 1 }))
    }

    const events: AgUiEvent[] = []
    const read = vi
      .fn()
      .mockImplementationOnce(idle)
      .mockImplementationOnce(idle)
      .mockImplementationOnce(async ({ onEvent }) => {
        onEvent(
          {
            type: 'TEXT_MESSAGE_CONTENT',
            messageId: 'm-1',
            delta: 'Still here',
          },
          frame(1, null, {
            type: 'TEXT_MESSAGE_CONTENT',
            messageId: 'm-1',
            delta: 'Still here',
          }),
        )
        onEvent(
          { reason: 'idle', lastSequence: 1 },
          frame(1, 'converse-stream-end', { reason: 'idle', lastSequence: 1 }),
        )
      })
      .mockImplementationOnce(idle)
      .mockImplementationOnce(idle)
      .mockImplementationOnce(async ({ onEvent }) => {
        onEvent({ reason: 'finished' }, frame(1, 'converse-stream-end', { reason: 'finished' }))
      })

    const running = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
      idleAttempts: 2,
    })(request({ onEvent: (event) => events.push(event) }))

    await vi.advanceTimersByTimeAsync(60_000)
    await running

    // The third read would otherwise have been the give-up: progress buys the patience back, so the run is
    // followed to its settled sentinel.
    expect(read).toHaveBeenCalledTimes(6)
    expect(events).toHaveLength(1)
  })

  /*
   * The server reads the run's lease before it writes an idle sentinel, so a queued run nobody has picked up
   * yet is still worth waiting for.
   */
  it('keeps reading while the idle sentinel says the run is still live', async () => {
    vi.useFakeTimers()
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        sessionResponse({
          threadId: 'conv-1',
          runId: 'run-1',
          cursor: -1,
        }),
      ),
    )

    const live = { reason: 'idle', lastSequence: 0, live: true }
    const read = vi.fn().mockImplementation(async ({ onEvent }) => {
      if (read.mock.calls.length > 8) {
        onEvent({ reason: 'finished' }, frame(0, 'converse-stream-end', { reason: 'finished' }))

        return
      }

      onEvent(live, frame(0, 'converse-stream-end', live))
    })

    const running = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
      idleAttempts: 2,
    })(request())

    await vi.advanceTimersByTimeAsync(120_000)
    await running

    // Eight empty reads on a budget of two, and the turn is still followed to the sentinel that ends it.
    expect(read).toHaveBeenCalledTimes(9)
  })

  it('spends the budget once the idle sentinel says the run is no longer live', async () => {
    vi.useFakeTimers()
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        sessionResponse({
          threadId: 'conv-1',
          runId: 'run-1',
          cursor: -1,
        }),
      ),
    )

    const expired = { reason: 'idle', lastSequence: 0, live: false }
    const read = vi.fn().mockImplementation(async ({ onEvent }) => {
      onEvent(expired, frame(0, 'converse-stream-end', expired))
    })

    const running = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
      idleAttempts: 2,
    })(request())

    const settled = expect(running).rejects.toThrow(ChatStreamStalledError)

    await vi.advanceTimersByTimeAsync(60_000)
    await settled

    expect(read).toHaveBeenCalledTimes(3)
  })

  it('gives the run a superseded sentinel names a budget of its own', async () => {
    vi.useFakeTimers()
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        sessionResponse({
          threadId: 'conv-1',
          runId: 'run-old',
          cursor: -1,
        }),
      ),
    )

    // The sentinel an older server writes, which says nothing about the run behind it.
    const idle: FakeReader = async ({ onEvent }) => {
      onEvent({ reason: 'idle', lastSequence: 0 }, frame(0, 'converse-stream-end', { reason: 'idle', lastSequence: 0 }))
    }

    const read = vi
      .fn()
      .mockImplementationOnce(idle)
      .mockImplementationOnce(idle)
      .mockImplementationOnce(async ({ onEvent }) => {
        onEvent(superseded, frame(null, 'converse-stream-end', superseded))
      })
      .mockImplementationOnce(idle)
      .mockImplementationOnce(idle)
      .mockImplementationOnce(async ({ onEvent }) => {
        onEvent({ reason: 'finished' }, frame(0, 'converse-stream-end', { reason: 'finished' }))
      })

    const running = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
      idleAttempts: 2,
    })(request())

    await vi.advanceTimersByTimeAsync(60_000)
    await running

    expect(read).toHaveBeenCalledTimes(6)
  })

  it('reconnects rather than hanging on a stream that opened and then went silent', async () => {
    vi.useFakeTimers()
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(sessionResponse({ threadId: 'conv-1', runId: 'run-1', cursor: -1 })),
    )

    const signals: AbortSignal[] = []

    const running = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read: resumableReaderFor(silentRead({ 'X-Converse-Follow-Window-Milliseconds': '1000' }, signals)),
      idleAttempts: 1,
    })(request())

    const settled = expect(running).rejects.toThrow(ChatStreamStalledError)

    await vi.advanceTimersByTimeAsync(60_000)
    await settled

    // A silent socket is a transient failure the budget may spend, rather than a read that never returns.
    expect(signals).toHaveLength(2)
  })

  it('spends the budget on a transport that keeps failing, and reports what it failed with', async () => {
    vi.useFakeTimers()
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        sessionResponse({
          threadId: 'conv-1',
          runId: 'run-1',
          cursor: -1,
        }),
      ),
    )

    const failure = new FakeFailure(503, 'Service unavailable')
    const read = vi.fn().mockRejectedValue(failure)

    const running = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
      idleAttempts: 2,
      isResponseFailure: isFailure,
    })(request())

    const settled = running.then(
      () => null,
      (error: unknown) => error,
    )

    await vi.advanceTimersByTimeAsync(60_000)

    const error = await settled

    expect(error).toBeInstanceOf(ChatStreamStalledError)
    expect((error as ChatStreamStalledError).reason).toBe(failure)
    expect(read).toHaveBeenCalledTimes(3)
  })

  // From the beginning, because this browser has never read that run.
  it('refuses a turn the thread is too busy for, naming the run that holds it and reading nothing', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        new Response(JSON.stringify({ message: 'This chat thread is already answering.', runId: 'run-live' }), {
          status: 409,
          headers: { 'Content-Type': 'application/json' },
        }),
      ),
    )

    const read = vi.fn()
    const sessions: ChatSession[] = []

    const running = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    })({ ...request(), onSessionChange: (session) => sessions.push(session) })

    // Not delivered: the store decides what becomes of the turn, and follows the named run itself.
    await expect(running).rejects.toMatchObject({ name: 'ChatThreadBusyError', threadId: 'conv-1', runId: 'run-live' })
    await expect(running).rejects.toBeInstanceOf(ChatThreadBusyError)
    expect(read).not.toHaveBeenCalled()
    expect(sessions).toEqual([])
  })

  it('keeps an approval-mismatch 409 a failure, since its body names no run', async () => {
    const approvals = [{ id: 'call-1', name: 'send_email', arguments: {} }]

    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        new Response(
          JSON.stringify({
            message: 'The approvals do not match.',
            approvals,
          }),
          {
            status: 409,
            headers: { 'Content-Type': 'application/json' },
          },
        ),
      ),
    )

    const read = vi.fn()

    const running = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    })(request())

    await expect(running).rejects.toThrow(ChatRequestError)
    expect(read).not.toHaveBeenCalled()
  })

  it('keeps a busy 409 a failure when the live run settled before the server could name it', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        new Response(
          JSON.stringify({
            message: 'This chat thread is already answering.',
            runId: null,
            lastSequence: -1,
          }),
          {
            status: 409,
            headers: { 'Content-Type': 'application/json' },
          },
        ),
      ),
    )

    const read = vi.fn()

    await expect(
      createResumableConnection({
        url: '/chat/agent',
        streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
        csrf,
        read,
      })(request()),
    ).rejects.toThrow(ChatRequestError)

    expect(read).not.toHaveBeenCalled()
  })

  it('retries a refusal the failure predicate recognises', async () => {
    vi.useFakeTimers()
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(sessionResponse({ threadId: 'conv-1', runId: 'run-1', cursor: -1 })),
    )

    const read = vi
      .fn()
      .mockRejectedValueOnce(new FakeFailure(503, 'Service unavailable'))
      .mockImplementationOnce(async ({ onEvent }) => {
        onEvent({ reason: 'finished' }, frame(0, 'converse-stream-end', { reason: 'finished' }))
      })

    const settled = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
      isResponseFailure: isFailure,
    })(request()).then(
      () => 'followed',
      (error: unknown) => error,
    )

    await vi.advanceTimersByTimeAsync(60_000)

    expect(await settled).toBe('followed')
    expect(read).toHaveBeenCalledTimes(2)
  })

  it('signs the turn it sends with the CSRF headers it was handed', async () => {
    const fetch = vi.fn().mockResolvedValue(sessionResponse({ threadId: 'conv-1', runId: 'run-1', cursor: -1 }))

    vi.stubGlobal('fetch', fetch)

    const headers = vi.fn().mockReturnValue({ 'X-CSRF-TOKEN': 'from-the-meta-tag' })
    const read = vi.fn().mockImplementation(async ({ onEvent }: Parameters<FakeReader>[0]) => {
      onEvent({ reason: 'finished' }, frame(0, 'converse-stream-end', { reason: 'finished' }))
    })

    await createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf: headers,
      read,
      csrfToken: 'token-1',
    })(request())

    expect(headers).toHaveBeenCalledWith({ csrfToken: 'token-1' })
    expect(fetch.mock.calls[0][1].headers).toMatchObject({ 'X-CSRF-TOKEN': 'from-the-meta-tag' })
  })

  // The raw body rides along, so a busy `409` still has the run and the tail to read out of it.
  it('reports a refused send as a request error carrying the body it was refused with', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        new Response(JSON.stringify({ message: 'That is too long.' }), {
          status: 422,
          headers: { 'Content-Type': 'application/json' },
        }),
      ),
    )

    await expect(
      createResumableConnection({
        url: '/chat/agent',
        streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
        csrf,
        read: vi.fn(),
      })(request()),
    ).rejects.toMatchObject({
      name: 'ChatRequestError',
      status: 422,
      message: 'That is too long.',
      body: '{"message":"That is too long."}',
    })
  })
})

describe('a throw from the handler', () => {
  function started(runId: string) {
    return { type: 'RUN_STARTED', threadId: 'conv-1', runId }
  }

  it('fails the turn rather than retrying the read', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(sessionResponse({ threadId: 'conv-1', runId: 'run-1', cursor: -1 })),
    )

    const failure = new TypeError("Cannot read properties of undefined (reading 'length')")
    const read = vi.fn().mockImplementation(async ({ onEvent }: Parameters<FakeReader>[0]) => {
      onEvent(started('run-1'), frame(0, null, started('run-1')))
    })

    const running = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    })(
      request({
        onEvent: () => {
          throw failure
        },
      }),
    )

    await expect(running).rejects.toBe(failure)
    expect(read).toHaveBeenCalledOnce()
  })

  it('leaves the cursor on the last frame the handler took', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(sessionResponse({ threadId: 'conv-1', runId: 'run-1', cursor: -1 })),
    )

    const sessions: ChatSession[] = []
    const content = { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: 'Hi' }
    const read = vi.fn().mockImplementation(async ({ onEvent }: Parameters<FakeReader>[0]) => {
      onEvent(started('run-1'), frame(0, null, started('run-1')))
      onEvent(content, frame(1, null, content))
    })

    const running = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    })({
      ...request({
        onEvent: (event) => {
          if (event.type === 'TEXT_MESSAGE_CONTENT') {
            throw new Error('The handler failed.')
          }
        },
      }),
      onSessionChange: (session: ChatSession) => sessions.push(session),
    })

    await expect(running).rejects.toThrow('The handler failed.')
    expect(sessions[sessions.length - 1]).toEqual({ threadId: 'conv-1', runId: 'run-1', cursor: 0 })
  })
})

describe('waiting between reads', () => {
  it('lets go of the abort signal once the backoff has been waited out', async () => {
    vi.useFakeTimers()
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(sessionResponse({ threadId: 'conv-1', runId: 'run-1', cursor: -1 })),
    )

    const controller = new AbortController()
    const added = vi.spyOn(controller.signal, 'addEventListener')
    const removed = vi.spyOn(controller.signal, 'removeEventListener')

    const read = vi
      .fn()
      .mockImplementationOnce(async ({ onEvent }: Parameters<FakeReader>[0]) => {
        onEvent({ reason: 'idle' }, frame(-1, 'converse-stream-end', { reason: 'idle' }))
      })
      .mockImplementationOnce(async ({ onEvent }: Parameters<FakeReader>[0]) => {
        onEvent({ reason: 'finished' }, frame(-1, 'converse-stream-end', { reason: 'finished' }))
      })

    const running = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    })({ ...request(), signal: controller.signal })

    await vi.advanceTimersByTimeAsync(1000)
    await running

    expect(read).toHaveBeenCalledTimes(2)
    expect(added).toHaveBeenCalledOnce()
    expect(removed).toHaveBeenCalledWith('abort', added.mock.calls[0][1])
  })
})

/*
 * Stopping a run for good is a request of its own, to the route the package registers beside the stream route.
 */
describe('stopping a run', () => {
  function accepted(): Response {
    return new Response(JSON.stringify({ status: 'accepted' }), {
      status: 202,
      headers: { 'Content-Type': 'application/json' },
    })
  }

  function cancellable(overrides: Partial<Parameters<typeof createResumableConnection>[0]> = {}) {
    return createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read: vi.fn(),
      ...overrides,
    })
  }

  it('posts to the cancel route beside the stream route it reads', async () => {
    const fetch = vi.fn().mockResolvedValue(accepted())

    vi.stubGlobal('fetch', fetch)

    await cancellable({ csrfToken: 'token-1', credentials: 'include', headers: { 'X-Persona': 'terse' } }).cancel?.({
      threadId: 'conv 1',
      runId: 'run-1',
    })

    expect(fetch.mock.calls[0][0]).toBe('/chat/agent/conv%201/runs/run-1/cancel')
    expect(fetch.mock.calls[0][1]).toMatchObject({
      method: 'POST',
      credentials: 'include',
      headers: { 'X-CSRF-TOKEN': 'token-1', 'X-Persona': 'terse' },
    })
    // No signal: a page that is going away still wants the run it started to stop.
    expect(fetch.mock.calls[0][1].signal).toBeUndefined()
  })

  it('keeps an absolute stream route absolute, and drops the cursor off it', async () => {
    const fetch = vi.fn().mockResolvedValue(accepted())

    vi.stubGlobal('fetch', fetch)

    await cancellable({
      streamUrl: () => 'https://chat.test/chat/agent/conv-1/stream?run=run-1&after=4',
    }).cancel?.({ threadId: 'conv-1', runId: 'run 1' })

    expect(fetch.mock.calls[0][0]).toBe('https://chat.test/chat/agent/conv-1/runs/run%201/cancel')
  })

  it('takes a cancel route it was given over the one beside the stream route', async () => {
    const fetch = vi.fn().mockResolvedValue(accepted())

    vi.stubGlobal('fetch', fetch)

    await cancellable({
      cancelUrl: (threadId, runId) => `/stop/${threadId}/${runId}`,
    }).cancel?.({ threadId: 'conv-1', runId: 'run-1' })

    expect(fetch.mock.calls[0][0]).toBe('/stop/conv-1/run-1')
  })

  it('refuses to guess a cancel route for a stream route that is not this package’s', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(accepted()))

    await expect(
      cancellable({ streamUrl: (threadId) => `/stream/${threadId}` }).cancel?.({
        threadId: 'conv-1',
        runId: 'run-1',
      }),
    ).rejects.toThrow('The chat stream route is not one a cancel route can be derived from. Pass [cancelUrl].')
  })

  it('reports a refused cancel as a request error, so the read is not told the run stopped', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        new Response(JSON.stringify({ message: 'Chat thread [conv-1] was not found.' }), {
          status: 404,
          headers: { 'Content-Type': 'application/json' },
        }),
      ),
    )

    await expect(cancellable().cancel?.({ threadId: 'conv-1', runId: 'run-1' })).rejects.toThrow(
      'Chat thread [conv-1] was not found.',
    )
  })

  // Against a server that holds a thread while a run is live: a durable stop releases the claim.
  it('delivers the next prompt rather than attaching to the run that was stopped', async () => {
    let live: string | null = null
    let minted = 0

    const posted: string[] = []

    vi.stubGlobal(
      'fetch',
      vi.fn().mockImplementation(async (url: string, init: { body?: string }) => {
        if (url.endsWith('/cancel')) {
          live = null

          return new Response(JSON.stringify({ status: 'accepted' }), {
            status: 202,
            headers: { 'Content-Type': 'application/json' },
          })
        }

        if (live !== null) {
          return new Response(
            JSON.stringify({ message: 'This chat thread is already answering.', runId: live, lastSequence: 3 }),
            {
              status: 409,
              headers: { 'Content-Type': 'application/json' },
            },
          )
        }

        posted.push(String(JSON.parse(init.body ?? '{}').message))
        minted += 1
        live = `run-${minted}`

        return sessionResponse({ threadId: 'conv-1', runId: live, cursor: -1 })
      }),
    )

    // Settled for this reader while the run keeps the thread, which is what an abandoned run looks like.
    const read = vi.fn().mockImplementation(async ({ onEvent }) => {
      onEvent({ reason: 'finished' }, frame(0, 'converse-stream-end', { reason: 'finished' }))
    })

    const connection = cancellable({ read })

    await connection({ ...request(), body: { threadId: 'conv-1', message: 'First' } })
    await expect(connection({ ...request(), body: { threadId: 'conv-1', message: 'Second' } })).rejects.toBeInstanceOf(
      ChatThreadBusyError,
    )

    expect(posted).toEqual(['First'])

    await connection.cancel?.({ threadId: 'conv-1', runId: 'run-1' })
    await connection({ ...request(), body: { threadId: 'conv-1', message: 'Second' } })

    expect(posted).toEqual(['First', 'Second'])
    expect(read.mock.calls[1][0].url).toBe('/chat/agent/conv-1/stream?run=run-2&after=-1')
  })
})

describe('a resumable connection built directly', () => {
  it("retries a read the package's own reader was refused with a 503, with no failure test passed", async () => {
    vi.useFakeTimers()

    const read = vi
      .fn()
      .mockRejectedValueOnce(new StreamResponseError(503, 'Service unavailable'))
      .mockImplementationOnce(async ({ onEvent }: Parameters<FakeReader>[0]) => {
        onEvent({ reason: 'finished' }, frame(0, 'converse-stream-end', { reason: 'finished' }))
      })

    const running = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    }).attach?.({ threadId: 'conv-1', session: null, signal: new AbortController().signal, onEvent: () => {} })

    await vi.advanceTimersByTimeAsync(30_000)
    await running

    expect(read).toHaveBeenCalledTimes(2)
  })

  it('signs its reads with the csrf headers it was given', async () => {
    const read = vi.fn().mockImplementation(async ({ onEvent }: Parameters<FakeReader>[0]) => {
      onEvent({ reason: 'finished' }, frame(0, 'converse-stream-end', { reason: 'finished' }))
    })
    const signed = (): Record<string, string> => ({ 'X-Signed': 'yes' })

    await createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf: signed,
      read,
    }).attach?.({ threadId: 'conv-1', session: null, signal: new AbortController().signal, onEvent: () => {} })

    expect(read.mock.calls[0][0].csrf).toBe(signed)
  })
})

describe('a read that named no run', () => {
  function attachTo(read: JsonEventStreamReader) {
    const sessions: ChatSession[] = []

    const running = createResumableConnection({
      url: '/chat/agent',
      streamUrl: (threadId) => `/chat/agent/${threadId}/stream`,
      csrf,
      read,
    }).attach?.({
      threadId: 'conv-1',
      session: null,
      signal: new AbortController().signal,
      onEvent: () => {},
      onSessionChange: (session) => sessions.push(session),
    })

    return { running, sessions }
  }

  it('never keeps the run a snapshot made up for its RUN_STARTED', async () => {
    const read = vi.fn().mockImplementation(async ({ onEvent }: Parameters<FakeReader>[0]) => {
      const events = [
        { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'made-up' },
        { type: 'MESSAGES_SNAPSHOT', messages: [] },
        { type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'made-up' },
      ]

      events.forEach((event, index) => onEvent(event, frame(index + 1, null, event)))
      onEvent({ reason: 'finished' }, frame(null, 'converse-stream-end', { reason: 'finished' }))
    })

    const { running, sessions } = attachTo(read)

    await running

    expect(sessions).toEqual([])
  })

  it('keeps the run a live log names as soon as its next frame arrives', async () => {
    const read = vi.fn().mockImplementation(async ({ onEvent }: Parameters<FakeReader>[0]) => {
      const events = [
        { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-live' },
        { type: 'TEXT_MESSAGE_START', messageId: 'p-1', role: 'user' },
      ]

      events.forEach((event, index) => onEvent(event, frame(index, null, event)))
      onEvent({ reason: 'finished' }, frame(null, 'converse-stream-end', { reason: 'finished' }))
    })

    const { running, sessions } = attachTo(read)

    await running

    expect(sessions).toEqual([{ threadId: 'conv-1', runId: 'run-live', cursor: 1 }])
  })
})

describe('the routes a resumable connection is built from', () => {
  function payload(overrides: Partial<ChatSource> = {}): ChatSource {
    return {
      endpoint: '/chat/assistant',
      streamEndpoint: '/chat/assistant/:thread/stream',
      ...overrides,
    }
  }

  it('reads both routes out of the payload the server rendered', () => {
    const config = resumableConnectionConfig(payload())

    expect(typeof config.url === 'function' ? config.url() : config.url).toBe('/chat/assistant')
    expect(config.streamUrl('conv-1')).toBe('/chat/assistant/conv-1/stream')
  })

  it('encodes the thread id it puts in the stream route', () => {
    const config = resumableConnectionConfig(payload())

    expect(config.streamUrl('conv 1/2?x')).toBe('/chat/assistant/conv%201%2F2%3Fx/stream')
  })

  it('reads the payload per turn, so a replaced one is followed', () => {
    let source = payload()
    const config = resumableConnectionConfig(() => source)

    source = payload({
      endpoint: '/chat/other',
      streamEndpoint: '/chat/other/:thread/stream',
    })

    expect(typeof config.url === 'function' ? config.url() : config.url).toBe('/chat/other')
    expect(config.streamUrl('conv-1')).toBe('/chat/other/conv-1/stream')
  })

  it('takes the options beside the payload', () => {
    const config = resumableConnectionConfig(payload(), {
      csrfToken: 'token-1',
      idleAttempts: 2,
    })

    expect(config).toMatchObject({ csrfToken: 'token-1', idleAttempts: 2 })
  })

  it('refuses a payload carrying no stream endpoint', () => {
    expect(() =>
      resumableConnectionConfig({
        endpoint: '/chat/assistant',
      }).streamUrl('conv-1'),
    ).toThrow('The chat payload does not carry a stream endpoint to resume from.')
  })

  it('keeps the two routes a non-Laravel server is driven with', () => {
    const config = resumableConnectionConfig(
      () => '/chat/assistant',
      (threadId) => `/stream/${threadId}`,
      { csrfToken: 'token-1' },
    )

    expect(typeof config.url === 'function' ? config.url() : config.url).toBe('/chat/assistant')
    expect(config.streamUrl('conv-1')).toBe('/stream/conv-1')
    expect(config).toMatchObject({ csrfToken: 'token-1' })
  })

  it('drives a turn from the payload, posting to one route and reading the other', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        sessionResponse({
          threadId: 'conv 1',
          runId: 'run-1',
          cursor: -1,
        }),
      ),
    )

    const read = vi.fn().mockImplementation(async ({ onEvent }) => {
      onEvent({ reason: 'finished' }, frame(0, 'converse-stream-end', { reason: 'finished' }))
    })

    await createResumableConnection({
      ...resumableConnectionConfig(payload()),
      read,
      csrf,
    })(request())

    expect(vi.mocked(fetch).mock.calls[0][0]).toBe('/chat/assistant')
    expect(read.mock.calls.map((call) => call[0].url)).toEqual(['/chat/assistant/conv%201/stream?run=run-1&after=-1'])
  })
})
