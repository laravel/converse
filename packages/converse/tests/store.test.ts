/**
 * The store's rules, stated as tests.
 *
 * `message.test.ts` covers what a stream *means*; these cover what the store does around it —
 * the merge between a live turn and the server transcript, the queue, the abort path, and what
 * happens to an approval whose resume was refused. None of it needs a framework: an adapter
 * only has to re-render when `subscribe` fires.
 */

import { afterEach, describe, expect, it, vi } from 'vitest'
import { createChat } from '../src/chat'
import { ChatRequestError, ChatThreadBusyError } from '../src/errors'
import type {
  AgUiEvent,
  AgUiInterrupt,
  AgUiMessage,
  ChatAttachRequest,
  ChatConnection,
  ChatConnectionRequest,
  ChatMessage,
  ChatPayload,
  ChatRunRef,
  ChatSession,
  ChatSource,
  ChatStreamFrame,
} from '../src/types'

/* -------------------------------------------------------------------------- */
/* Harness                                                                     */
/* -------------------------------------------------------------------------- */

/** One run's script: emit what the server would have, then return. */
type Script = (emit: (event: AgUiEvent) => void, request: ChatConnectionRequest) => void | Promise<void>

type Transport = {
  connection: ChatConnection
  /** Every request the store made, in order. */
  requests: ChatConnectionRequest[]
  /** Queue a script for the next run. Falls back to answering with "Hi". */
  next: (script: Script) => void
}

function transport(): Transport {
  const requests: ChatConnectionRequest[] = []
  const scripts: Script[] = []

  const answer: Script = (emit) => {
    emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })
    emit({
      type: 'TEXT_MESSAGE_CONTENT',
      messageId: 'assistant-1',
      delta: 'Hi',
    })
    emit({ type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-1' })
  }

  return {
    requests,
    next: (script) => scripts.push(script),
    connection: async (request) => {
      requests.push(request)

      await (scripts.shift() ?? answer)(request.onEvent, request)
    },
  }
}

/** The prompt a `RunAgentInput` body carries, or undefined for a resume. */
function promptIn(request: ChatConnectionRequest): string | undefined {
  const messages = request.body.messages as { content?: string }[] | undefined

  return messages?.[0]?.content
}

/** A promise a test resolves by hand, to hold a run open. */
function deferred(): { promise: Promise<void>; resolve: () => void } {
  let resolve: () => void = () => {}
  const promise = new Promise<void>((done) => (resolve = done))

  return { promise, resolve }
}

/** A stored message, as a page prop would carry it. */
function storedMessage(overrides: Partial<ChatMessage> = {}): ChatMessage {
  return {
    id: 'stored-1',
    role: 'assistant',
    content: 'Stored.',
    reasoning: '',
    status: 'complete',
    toolCalls: [],
    approvals: [],
    citations: [],
    usage: null,
    error: null,
    provider: null,
    model: null,
    createdAt: '2026-01-01T00:00:00+00:00',
    parts: [{ type: 'text', text: 'Stored.' }],
    ...overrides,
  }
}

/** A stored message, as the server's payload carries it. */
function payloadMessage(overrides: Partial<AgUiMessage> = {}): AgUiMessage {
  return { id: 'stored-1', role: 'assistant', content: 'Stored.', ...overrides }
}

/** A stored answer that announced a call the run then paused on. */
function pausedPayloadMessage(): AgUiMessage {
  return payloadMessage({
    toolCalls: [{ id: 'call-1', type: 'function', function: { name: 'SaveNote', arguments: '{"id":7}' } }],
  })
}

/** The interrupt a payload carries for the paused call. */
const saveNoteInterrupt: AgUiInterrupt = {
  id: 'call-1',
  reason: 'tool_approval',
  toolCallId: 'call-1',
  message: 'Save this?',
}

function streamFrame(id: number, data: AgUiEvent): ChatStreamFrame {
  return { event: null, id: String(id), data: JSON.stringify(data) }
}

/** A connection that can also catch up on a thread, the way `createResumableConnection` does. */
function attachable(script: (request: ChatAttachRequest) => void | Promise<void>): ChatConnection {
  const connection: ChatConnection = async () => {}

  connection.attach = async (request) => {
    await script(request)
  }

  return connection
}

/** Emit events as the log holds them: numbered from `first`, in order. */
function emitFrames(request: { onEvent: ChatAttachRequest['onEvent'] }, events: AgUiEvent[], first = 0): void {
  events.forEach((event, index) => request.onEvent(event, streamFrame(first + index, event)))
}

/** A payload a test can replace, standing in for a prop the server re-renders. */
type Payload = { current: ChatSource }

function sourceRef(overrides: Partial<ChatSource> = {}): Payload {
  return { current: { endpoint: '/chat', ...overrides } }
}

type Options = Omit<Parameters<typeof createChat>[0], 'source'>

/**
 * The default transport for a test that never sends.
 *
 * `connection` is required, and the transcript tests have no use for one; a connection that refuses
 * says so, and turns a test that unexpectedly reaches the transport into a failure rather than a pass.
 */
const unreachable: ChatConnection = () => {
  throw new Error('This test was not meant to reach the transport.')
}

/**
 * The store, read through the same names an adapter exposes.
 *
 * Each getter reads `getState()` afresh, which is what a re-render does.
 */
function chatWith(source: Payload | ChatSource, options: Options = { connection: unreachable }) {
  const payload: Payload = 'current' in source ? (source as Payload) : { current: source as ChatSource }
  const store = createChat({ ...options, source: () => payload.current })

  return {
    store,
    get messages() {
      return store.getState().messages
    },
    get threadId() {
      return store.getState().threadId
    },
    get streaming() {
      return store.getState().streaming
    },
    get status() {
      return store.getState().status
    },
    get error() {
      return store.getState().error
    },
    get errorCode() {
      return store.getState().errorCode
    },
    get validationErrors() {
      return store.getState().validationErrors
    },
    get pendingApprovals() {
      return store.getState().pendingApprovals
    },
    get queued() {
      return store.getState().queued
    },
    get can() {
      return store.getState().can
    },
    get infiniteScrollProps() {
      return store.getState().infiniteScrollProps
    },
    send: store.send,
    respond: store.respond,
    approve: store.approve,
    reject: store.reject,
    retry: store.retry,
    cancel: store.cancel,
    clearError: store.clearError,
    reset: store.reset,
    syncSource: store.syncSource,
  }
}

/** A mutable cell, standing in for whatever reactive value an adapter would hold. */
function ref<T>(value: T): { value: T } {
  return { value }
}

/** Let queued listeners and pending promises run, as a render would. */
function settle(): Promise<void> {
  return Promise.resolve()
}

/** Counts how often the store announced a change from this point on. */
function changes(store: ReturnType<typeof createChat>): () => number {
  let calls = 0

  store.subscribe(() => {
    calls += 1
  })

  return () => calls
}

afterEach(() => {
  vi.restoreAllMocks()
})

/* -------------------------------------------------------------------------- */
/* Sending                                                                     */
/* -------------------------------------------------------------------------- */

describe('send', () => {
  it('renders the prompt before the answer arrives', async () => {
    const { connection, next } = transport()
    const held = deferred()

    next(async (emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })

      await held.promise
    })

    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('Hello')

    await settle()

    expect(chat.messages.map((message) => message.content)).toEqual(['Hello', ''])
    expect(chat.status).toBe('streaming')

    held.resolve()
    await running

    expect(chat.status).toBe('ready')
  })

  /*
   * Both rows, not just the answer's. The prompt is rendered under an id this
   * browser invented, and until the run reports what it stored, anything keyed
   * on message ids sees a turn that is only half persisted.
   */
  it('adopts the stored ids the run reports, for the prompt as well as the answer', async () => {
    const { connection, next } = transport()

    next((emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })
      emit({
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm-1',
        delta: 'Hi',
      })
      emit({
        type: 'RUN_FINISHED',
        threadId: 'conv-1',
        runId: 'run-1',
        messageId: 'stored-assistant',
        userMessageId: 'stored-user',
      })
    })

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Hello')

    expect(chat.messages.map((message) => message.id)).toEqual(['stored-user', 'stored-assistant'])
  })

  it('keeps the local prompt id when the run stored nothing', async () => {
    const { connection, next } = transport()

    next((emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })
      emit({
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm-1',
        delta: 'Hi',
      })
      emit({ type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-1' })
    })

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Hello')

    expect(chat.messages[0].id).toMatch(/user/)
  })

  it('is submitted until the first event', async () => {
    const { connection, next } = transport()
    const held = deferred()

    next(async () => {
      await held.promise
    })

    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('Hello')

    expect(chat.status).toBe('submitted')
    expect(chat.streaming).toBe(true)

    held.resolve()
    await running
  })

  it('ignores an empty message', async () => {
    const { connection, requests } = transport()
    const chat = chatWith(sourceRef(), { connection })

    await chat.send('   ')

    expect(requests).toHaveLength(0)
    expect(chat.messages).toEqual([])
  })

  it('posts the thread id the run reported', async () => {
    const { connection, requests } = transport()
    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Hello')

    expect(chat.threadId).toBe('conv-1')

    await chat.send('Again')

    expect(requests[1].body).toMatchObject({ threadId: 'conv-1' })
    expect(promptIn(requests[1])).toBe('Again')
  })

  it('posts a valid RunAgentInput envelope', async () => {
    const { connection, requests } = transport()
    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Hello')

    // Required by the schema even when empty, so any AG-UI backend accepts it.
    expect(requests[0].body).toMatchObject({
      threadId: null,
      tools: [],
      context: [],
      forwardedProps: {},
      messages: [{ role: 'user', content: 'Hello' }],
    })
    expect(requests[0].body.runId).toEqual(expect.any(String))
    expect(requests[0].body.resume).toBeUndefined()
  })

  it('sends only the newest message, leaving history to the server', async () => {
    const { connection, requests } = transport()
    const chat = chatWith(
      sourceRef({
        messages: [payloadMessage(), payloadMessage({ id: 'stored-2' })],
      }),
      {
        connection,
      },
    )

    await chat.send('Hello')

    expect(requests[0].body.messages).toHaveLength(1)
  })

  it('takes the thread id from RUN_STARTED, before any token', async () => {
    const { connection, next } = transport()
    const held = deferred()

    next(async (emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-9', runId: 'run-1' })

      await held.promise
    })

    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('Hello')

    await settle()

    expect(chat.threadId).toBe('conv-9')

    held.resolve()
    await running
  })

  it('sends attachment ids and renders the files immediately', async () => {
    const { connection, requests } = transport()
    const attachments = ref([
      {
        id: 'file-1',
        filename: 'notes.txt',
        mediaType: 'text/plain',
        url: null,
      },
    ])

    const chat = chatWith(sourceRef(), {
      connection,
      attachments: () => attachments.value,
    })

    await chat.send('Read this')

    expect(requests[0].body.attachments).toEqual(['file-1'])
    expect(chat.messages[0].parts[0]).toMatchObject({
      type: 'file',
      filename: 'notes.txt',
    })
  })
})

/* -------------------------------------------------------------------------- */
/* Replay                                                                      */
/* -------------------------------------------------------------------------- */

describe('resumable replay', () => {
  it('drops overlapping frame ids before the reducer mutates the message again', async () => {
    const sessions: (ChatSession | null)[] = []
    const events: AgUiEvent[] = [
      { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' },
      { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: 'Hi' },
      { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: 'Hi' },
      { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: ' there' },
      { type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-1' },
    ]

    const connection: ChatConnection = async (request) => {
      request.onSessionChange?.({
        threadId: 'conv-1',
        runId: 'run-1',
        cursor: -1,
      })
      request.onEvent(events[0], streamFrame(0, events[0]))
      request.onEvent(events[1], streamFrame(1, events[1]))
      request.onEvent(events[2], streamFrame(1, events[2]))
      request.onEvent(events[3], streamFrame(2, events[3]))
      request.onEvent(events[4], streamFrame(3, events[4]))
    }

    const chat = chatWith(sourceRef(), {
      connection,
      onSessionChange: (session) => sessions.push(session),
    })

    await chat.send('Hello')

    expect(chat.messages[1].content).toBe('Hi there')
    expect(chat.store.getState().session).toEqual({
      threadId: 'conv-1',
      runId: 'run-1',
      cursor: 3,
    })
    expect(sessions[sessions.length - 1]).toEqual({
      threadId: 'conv-1',
      runId: 'run-1',
      cursor: 3,
    })
  })

  /*
   * The frame watermark is per-run state: run B's log starts at its own seq 0, so holding run A's
   * watermark across a `superseded` restart would discard exactly the frames the restart went back for.
   */
  it('resets the frame watermark when the run changes, so the new run is not read as stale', async () => {
    const sessions: (ChatSession | null)[] = []
    const events: AgUiEvent[] = [
      { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' },
      { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: 'Stale' },
      { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-2' },
      { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-2', delta: 'Fresh' },
      { type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-2' },
    ]

    const connection: ChatConnection = async (request) => {
      request.onSessionChange?.({
        threadId: 'conv-1',
        runId: 'run-1',
        cursor: -1,
      })
      request.onEvent(events[0], streamFrame(4, events[0]))
      request.onEvent(events[1], streamFrame(5, events[1]))

      // What a `superseded` sentinel does to the session: a different run, read from the beginning.
      request.onSessionChange?.({
        threadId: 'conv-1',
        runId: 'run-2',
        cursor: -1,
      })
      request.onEvent(events[2], streamFrame(0, events[2]))
      request.onEvent(events[3], streamFrame(1, events[3]))
      request.onEvent(events[4], streamFrame(2, events[4]))
    }

    const chat = chatWith(sourceRef(), {
      connection,
      onSessionChange: (session) => sessions.push(session),
    })

    await chat.send('Hello')

    expect(chat.messages[1].content).toBe('StaleFresh')
    expect(chat.store.getState().session).toEqual({
      threadId: 'conv-1',
      runId: 'run-2',
      cursor: 2,
    })
    expect(sessions[sessions.length - 1]).toEqual({
      threadId: 'conv-1',
      runId: 'run-2',
      cursor: 2,
    })
  })

  /*
   * The two halves of the same problem, together: the watermark drops the frames a reconnect
   * re-delivers, and the reducer treats a completed message as authoritative for anything that
   * gets past it. A reader that re-read the whole run renders one answer, not two.
   */
  it('renders one clean message when a reconnect replays the frames it already applied', async () => {
    const events: AgUiEvent[] = [
      { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' },
      { type: 'STEP_STARTED', stepName: '1' },
      { type: 'TEXT_MESSAGE_START', messageId: 'm-1', role: 'assistant' },
      { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: 'Hi' },
      { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: ' there' },
      { type: 'TEXT_MESSAGE_END', messageId: 'm-1' },
      { type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-1' },
    ]

    const connection: ChatConnection = async (request) => {
      request.onSessionChange?.({
        threadId: 'conv-1',
        runId: 'run-1',
        cursor: -1,
      })
      events.forEach((event, seq) => request.onEvent(event, streamFrame(seq, event)))

      // The reconnect that re-reads the run. Same frames, same ids.
      events.forEach((event, seq) => request.onEvent(event, streamFrame(seq, event)))
    }

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Hello')

    expect(chat.messages[1].content).toBe('Hi there')
    expect(chat.messages[1].parts).toEqual([{ type: 'text', text: 'Hi there' }])
  })

  /*
   * A `superseded` restart reads a different run from the beginning, so §12.3's watermark reset
   * lets its frames through — and its message is a different message, which the completed one it
   * follows must not swallow.
   */
  it('renders both messages when a superseded restart answers under a new id', async () => {
    const events: AgUiEvent[] = [
      { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' },
      { type: 'STEP_STARTED', stepName: '1' },
      {
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm-1',
        delta: 'First answer.',
      },
      { type: 'TEXT_MESSAGE_END', messageId: 'm-1' },
    ]

    const restarted: AgUiEvent[] = [
      { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-2' },
      { type: 'STEP_STARTED', stepName: '1' },
      {
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm-2',
        delta: 'Second answer.',
      },
      { type: 'TEXT_MESSAGE_END', messageId: 'm-2' },
      { type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-2' },
    ]

    const connection: ChatConnection = async (request) => {
      request.onSessionChange?.({
        threadId: 'conv-1',
        runId: 'run-1',
        cursor: -1,
      })
      events.forEach((event, seq) => request.onEvent(event, streamFrame(seq, event)))

      // What the `superseded` sentinel does: a different run, read from `after=-1`.
      request.onSessionChange?.({
        threadId: 'conv-1',
        runId: 'run-2',
        cursor: -1,
      })
      restarted.forEach((event, seq) => request.onEvent(event, streamFrame(seq, event)))
    }

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Hello')

    expect(chat.messages[1].content).toBe('First answer.\n\nSecond answer.')
    expect(chat.messages[1].parts).toEqual([
      { type: 'text', text: 'First answer.' },
      { type: 'text', text: 'Second answer.' },
    ])
  })

  /*
   * The one case where replace beats append. A snapshot is the server's own transcript of the thread, so
   * the half answer the deltas had accumulated and the page the payload was rendered with are both in it
   * already — folding it in would render the turn twice.
   */
  it('replaces the rendered transcript with a messages snapshot rather than appending to it', async () => {
    const { connection, next } = transport()

    next((emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })
      emit({
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm-1',
        delta: 'Half an ans',
      })
      emit({
        type: 'MESSAGES_SNAPSHOT',
        messages: [
          { id: 'stored-user', role: 'user', content: 'Hello' },
          {
            id: 'stored-answer',
            role: 'assistant',
            content: 'The whole answer.',
          },
        ],
      })
      emit({ type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-1' })
    })

    const chat = chatWith(sourceRef({ messages: [payloadMessage({ id: 'stale' })] }), { connection })

    await chat.send('Hello')

    expect(chat.messages.map((message) => message.id)).toEqual(['stored-user', 'stored-answer'])
    expect(chat.messages.map((message) => message.content)).toEqual(['Hello', 'The whole answer.'])
  })

  it('renders hydrated data without interactive controls while resuming', () => {
    const { connection } = transport()
    const chat = chatWith(
      sourceRef({
        messages: [pausedPayloadMessage()],
        interrupts: [saveNoteInterrupt],
        capabilities: { approvals: true, attachments: true },
        resume: { threadId: 'conv-1', runId: 'run-1' },
      }),
      { connection },
    )

    expect(chat.status).toBe('resuming')
    expect(chat.streaming).toBe(false)
    expect(chat.messages).toHaveLength(1)
    expect(chat.messages[0].status).toBe('awaiting_approval')
    expect(chat.pendingApprovals).toEqual([])
    expect(chat.can).toEqual({
      approve: false,
      attach: false,
      stream: false,
      retry: false,
    })
  })
})

/* -------------------------------------------------------------------------- */
/* Catching up                                                                 */
/* -------------------------------------------------------------------------- */

describe('attach', () => {
  it('catches up on a live run, reporting resuming until its first frame', async () => {
    const seen: string[] = []

    const connection = attachable((request) => {
      seen.push(chat.status)

      request.onSessionChange?.({
        threadId: 'conv-1',
        runId: 'run-1',
        cursor: -1,
      })

      // The log's first frames are the prompt: the user row is written before the turn runs, so a read
      // from the beginning reconstructs the whole exchange.
      emitFrames(request, [
        { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' },
        {
          type: 'TEXT_MESSAGE_START',
          messageId: 'user-row',
          role: 'user',
        },
        {
          type: 'TEXT_MESSAGE_CONTENT',
          messageId: 'user-row',
          delta: 'Hello',
        },
        { type: 'TEXT_MESSAGE_END', messageId: 'user-row' },
        {
          type: 'TEXT_MESSAGE_CONTENT',
          messageId: 'm-1',
          delta: 'Hi there',
        },
      ])

      seen.push(chat.status)

      emitFrames(request, [{ type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-1' }], 5)
    })

    const chat = chatWith(sourceRef({ threadId: 'conv-1' }), {
      connection,
    })

    await chat.store.attach()

    expect(seen).toEqual(['resuming', 'streaming'])
    expect(chat.status).toBe('ready')
    expect(chat.messages.map((message) => [message.role, message.content])).toEqual([
      ['user', 'Hello'],
      ['assistant', 'Hi there'],
    ])
    expect(chat.store.getState().session).toEqual({
      threadId: 'conv-1',
      runId: 'run-1',
      cursor: 5,
    })
  })

  /*
   * A settled or pruned run has no frames left to replay, so the route answers with the thread itself.
   * Both paths have to land in the same rendered transcript — and the snapshot is the whole of it, which
   * is why it replaces rather than appends.
   */
  it('renders the snapshot and ends when the thread has already settled', async () => {
    const connection = attachable((request) => {
      emitFrames(request, [
        { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-9' },
        {
          type: 'MESSAGES_SNAPSHOT',
          messages: [
            { id: 'stored-user', role: 'user', content: 'Hello' },
            {
              id: 'stored-answer',
              role: 'assistant',
              content: 'The whole answer.',
            },
          ],
        },
        { type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-9' },
      ])
    })

    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        messages: [payloadMessage({ id: 'stale' })],
      }),
      {
        connection,
      },
    )

    await chat.store.attach()

    // No empty answer under it: the catch-up opened a turn it never had anything to put in.
    expect(chat.messages.map((message) => message.id)).toEqual(['stored-user', 'stored-answer'])
    expect(chat.messages[1].content).toBe('The whole answer.')
    expect(chat.status).toBe('ready')
  })

  /*
   * A settled thread can still be paused: a turn that stopped on an approval is stored with the pause
   * unanswered, and the snapshot's `RUN_FINISHED` carries the interrupt. It arrives after the snapshot
   * replaced what was rendered, so the answer this run holds is empty — decorating that with the approval
   * puts approve/deny under a bubble with nothing in it, while the call that is waiting reads as complete
   * in the transcript above. The pause belongs to the stored message.
   */
  it('renders a paused turn from a snapshot, on the message that announced the call', async () => {
    const connection = attachable((request) => {
      emitFrames(request, [
        { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-9' },
        {
          type: 'MESSAGES_SNAPSHOT',
          messages: [
            {
              id: 'stored-user',
              role: 'user',
              content: 'Delete it.',
            },
            {
              id: 'stored-answer',
              role: 'assistant',
              content: 'I need a decision first.',
              toolCalls: [
                {
                  id: 'call-1',
                  type: 'function',
                  function: {
                    name: 'DeleteNote',
                    arguments: '{"id":7}',
                  },
                },
              ],
            },
          ],
        },
        {
          type: 'RUN_FINISHED',
          threadId: 'conv-1',
          runId: 'run-9',
          outcome: {
            type: 'interrupt',
            interrupts: [
              {
                id: 'call-1',
                reason: 'approval_required',
                message: 'Delete note 7?',
                toolCallId: 'call-1',
                metadata: {
                  kind: 'approval',
                  toolName: 'DeleteNote',
                  input: { id: 7 },
                },
              },
            ],
          },
        },
      ])
    })

    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        capabilities: { approvals: true, attachments: false },
      }),
      {
        connection,
      },
    )

    await chat.store.attach()

    expect(chat.messages.map((message) => message.id)).toEqual(['stored-user', 'stored-answer'])
    expect(chat.messages[1]).toMatchObject({
      status: 'awaiting_approval',
      approvals: [
        {
          id: 'call-1',
          tool: 'DeleteNote',
          arguments: { id: 7 },
          reason: 'Delete note 7?',
        },
      ],
    })
    expect(chat.messages[1].toolCalls[0].state).toBe('awaiting_approval')
    expect(chat.pendingApprovals).toEqual([
      {
        id: 'call-1',
        tool: 'DeleteNote',
        arguments: { id: 7 },
        reason: 'Delete note 7?',
      },
    ])
    expect(chat.can.approve).toBe(true)
  })

  /*
   * The thread and the run come from the persisted session; the position in it does not. A stored cursor
   * says how far an earlier page had read, and this one has none of those frames — so the read starts at
   * the beginning of the run the session names.
   */
  it('takes the thread and run from the run the page names, and reads that run from the beginning', async () => {
    const attached: { threadId: string; session: ChatSession | null }[] = []

    const connection = attachable((request) => {
      attached.push({
        threadId: request.threadId,
        session: request.session,
      })
    })

    const chat = chatWith(
      sourceRef({
        threadId: 'conv-other',
        resume: { threadId: 'conv-1', runId: 'run-1' },
      }),
      {
        connection,
      },
    )

    await chat.store.attach()

    expect(attached).toEqual([
      {
        threadId: 'conv-1',
        session: { threadId: 'conv-1', runId: 'run-1', cursor: -1 },
      },
    ])
  })

  /*
   * The reload that lands mid-answer, which is the whole point of naming a run in the page. The run's
   * frames are the only place its answer exists — nothing is stored until the turn settles — so a page
   * that started reading at the run's tail would render the end of the answer and lose everything before
   * it. The read starts at frame one, and the watermark this page carries starts with it.
   */
  it('renders the whole answer when a page mounts mid-run', async () => {
    const connection = attachable((request) => {
      emitFrames(request, [
        { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' },
        {
          type: 'TEXT_MESSAGE_START',
          messageId: 'user-row',
          role: 'user',
        },
        {
          type: 'TEXT_MESSAGE_CONTENT',
          messageId: 'user-row',
          delta: 'Tell me everything.',
        },
        { type: 'TEXT_MESSAGE_END', messageId: 'user-row' },
        {
          type: 'TEXT_MESSAGE_CONTENT',
          messageId: 'm-1',
          delta: 'The beginning, ',
        },
        {
          type: 'TEXT_MESSAGE_CONTENT',
          messageId: 'm-1',
          delta: 'the middle, ',
        },
        {
          type: 'TEXT_MESSAGE_CONTENT',
          messageId: 'm-1',
          delta: 'and the end.',
        },
      ])
    })

    // How far the log had been written when the page rendered. Five frames are already behind it, and
    // none of them is on this screen.
    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        resume: { threadId: 'conv-1', runId: 'run-1' },
      }),
      {
        connection,
      },
    )

    expect(chat.status).toBe('resuming')

    await chat.store.attach()

    expect(chat.messages.map((message) => [message.role, message.content])).toEqual([
      ['user', 'Tell me everything.'],
      ['assistant', 'The beginning, the middle, and the end.'],
    ])
    expect(chat.store.getState().session).toEqual({
      threadId: 'conv-1',
      runId: 'run-1',
      cursor: 6,
    })
  })

  /*
   * The same replay against a run that has already settled, whose rows the page payload carries. Reading
   * from frame one hands the store the prompt and the answer a second time: the prompt is recognised by
   * the stored id it was written with, and the answer adopts its row when the run finishes, which retires
   * the live turn instead of rendering the exchange twice.
   */
  it('does not double-apply a replayed run the page payload already holds', async () => {
    const connection = attachable((request) => {
      emitFrames(request, [
        { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' },
        {
          type: 'TEXT_MESSAGE_START',
          messageId: 'stored-user',
          role: 'user',
        },
        {
          type: 'TEXT_MESSAGE_CONTENT',
          messageId: 'stored-user',
          delta: 'Hello',
        },
        { type: 'TEXT_MESSAGE_END', messageId: 'stored-user' },
        {
          type: 'TEXT_MESSAGE_CONTENT',
          messageId: 'm-1',
          delta: 'The whole answer.',
        },
        {
          type: 'RUN_FINISHED',
          threadId: 'conv-1',
          runId: 'run-1',
          messageId: 'stored-answer',
          userMessageId: 'stored-user',
        },
      ])
    })

    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        messages: [
          payloadMessage({
            id: 'stored-user',
            role: 'user',
            content: 'Hello',
          }),
          payloadMessage({
            id: 'stored-answer',
            content: 'The whole answer.',
          }),
        ],
        resume: { threadId: 'conv-1', runId: 'run-1' },
      }),
      { connection },
    )

    await chat.store.attach()

    expect(chat.messages.map((message) => message.id)).toEqual(['stored-user', 'stored-answer'])
    expect(chat.messages.map((message) => message.content)).toEqual(['Hello', 'The whole answer.'])
  })

  /*
   * Whether to attach is the server's question to answer: it is the side that knows whether the run is
   * still live, whether its log was pruned, and whether it belongs to whoever is reading the page.
   */
  it('attaches to nothing when the server says there is nothing to rejoin', async () => {
    const attached: ChatAttachRequest[] = []

    const connection = attachable((request) => {
      attached.push(request)
    })

    const chat = chatWith(sourceRef({ threadId: 'conv-1', resume: null }), {
      connection,
    })

    // Not even `resuming` to begin with: the payload already said there is nothing to catch up on.
    expect(chat.status).toBe('ready')

    await chat.store.attach()

    expect(attached).toEqual([])
    expect(chat.status).toBe('ready')
    expect(chat.store.getState().session).toBeNull()
  })

  it('attaches to the run the payload names', async () => {
    const attached: ChatAttachRequest[] = []

    const connection = attachable((request) => {
      attached.push(request)
    })

    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        resume: { threadId: 'conv-1', runId: 'run-live' },
      }),
      { connection },
    )

    // A live run the server named is reason enough to hold the composer before a frame has arrived.
    expect(chat.status).toBe('resuming')

    await chat.store.attach()

    expect(attached.map((request) => request.threadId)).toEqual(['conv-1'])
    expect(attached[0].session).toEqual({
      threadId: 'conv-1',
      runId: 'run-live',
      cursor: -1,
    })
  })

  /*
   * The rule, stated: a run is read from a cursor only where the events already rendered are an ordered
   * prefix of the log it names, and a page that has just mounted has rendered none of them. The block
   * reports a tail of 12 and the read still starts at the beginning.
   */
  it('starts the read at the beginning of the run, whatever tail the page reports', async () => {
    const attached: ChatAttachRequest[] = []

    const connection = attachable((request) => {
      attached.push(request)

      emitFrames(
        request,
        [
          { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' },
          {
            type: 'TEXT_MESSAGE_CONTENT',
            messageId: 'm-1',
            delta: 'The beginning, ',
          },
          {
            type: 'TEXT_MESSAGE_CONTENT',
            messageId: 'm-1',
            delta: 'the middle, ',
          },
          {
            type: 'TEXT_MESSAGE_CONTENT',
            messageId: 'm-1',
            delta: 'and the end.',
          },
        ],
        1,
      )
    })

    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        resume: { threadId: 'conv-1', runId: 'run-1' },
        messages: [
          payloadMessage({
            id: 'stored-prompt',
            role: 'user',
            content: 'Tell me everything.',
          }),
        ],
      }),
      { connection },
    )

    await chat.store.attach()

    expect(attached[0].session?.cursor).toBe(-1)

    // Nothing of the run was on screen, so nothing of it is dropped as already applied.
    expect(chat.messages.map((message) => message.content)).toEqual([
      'Tell me everything.',
      'The beginning, the middle, and the end.',
    ])
  })

  it('falls back to the thread the page names when it names no run', async () => {
    const attached: string[] = []
    const connection = attachable((request) => {
      attached.push(request.threadId)
    })

    const chat = chatWith(sourceRef({ threadId: 'conv-2' }), {
      connection,
    })

    await chat.store.attach()

    expect(attached).toEqual(['conv-2'])
  })

  // A run nobody can follow must not leave the composer disabled forever.
  it('lets go of resuming when the transport cannot catch up', async () => {
    const { connection } = transport()

    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        resume: { threadId: 'conv-1', runId: 'run-1' },
      }),
      {
        connection,
      },
    )

    expect(chat.status).toBe('resuming')

    await chat.store.attach()

    expect(chat.status).toBe('ready')
  })

  // A compile-time assertion: `tsc --noEmit` reads `tests/`, so the annotation is the test.
  it('lets a payload that speaks no resume contract be typed as one', () => {
    const legacy: ChatPayload = {
      threadId: null,
      endpoint: '/chat',
      messages: [],
      transcriptPath: null,
      capabilities: {},
    }

    expect(legacy.resume).toBeUndefined()
  })
})

/* -------------------------------------------------------------------------- */
/* The transcript                                                              */
/* -------------------------------------------------------------------------- */

describe('the transcript', () => {
  it('flattens and reverses a paged transcript', () => {
    const chat = chatWith(
      sourceRef({
        messages: {
          data: [payloadMessage({ id: 'newest' }), payloadMessage({ id: 'oldest' })],
        },
      }),
    )

    expect(chat.messages.map((message) => message.id)).toEqual(['oldest', 'newest'])
  })

  it('renders the approvals the payload says the last run paused on', () => {
    const chat = chatWith(
      sourceRef({
        messages: [payloadMessage({ id: 'stored-user', role: 'user', content: 'Save it.' }), pausedPayloadMessage()],
        interrupts: [saveNoteInterrupt],
        capabilities: { approvals: true },
      }),
    )

    expect(chat.messages[1].status).toBe('awaiting_approval')
    expect(chat.messages[1].toolCalls[0]).toMatchObject({ id: 'call-1', state: 'awaiting_approval' })
    expect(chat.pendingApprovals).toEqual([
      { id: 'call-1', tool: 'SaveNote', arguments: { id: 7 }, reason: 'Save this?' },
    ])
    expect(chat.can.approve).toBe(true)
  })

  it('renders a stored tool result on the call that asked for it', () => {
    const chat = chatWith(
      sourceRef({
        messages: [pausedPayloadMessage(), { id: 'result-1', role: 'tool', toolCallId: 'call-1', content: 'Saved.' }],
      }),
    )

    expect(chat.messages).toHaveLength(1)
    expect(chat.messages[0].toolCalls[0]).toMatchObject({ result: 'Saved.', state: 'complete', error: null })
  })

  it('keeps the rendered messages while the payload has not moved', () => {
    const chat = chatWith(sourceRef({ messages: [payloadMessage()] }))

    const first = chat.store.getState().messages[0]

    chat.clearError()

    expect(chat.store.getState().messages[0]).toBe(first)
  })

  it('reads history through, so a prepended page moves the screen', () => {
    const source = sourceRef({ messages: [payloadMessage({ id: 'b' })] })
    const chat = chatWith(source)

    source.current = {
      ...source.current,
      messages: [payloadMessage({ id: 'a' }), payloadMessage({ id: 'b' })],
    }

    expect(chat.messages.map((message) => message.id)).toEqual(['a', 'b'])
  })

  it('retires a live turn once the server transcript carries its id', async () => {
    const { connection, next } = transport()

    next((emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })
      emit({
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm1',
        delta: 'Hi',
      })
      emit({
        type: 'RUN_FINISHED',
        threadId: 'conv-1',
        runId: 'run-1',
        messageId: 'stored-answer',
      })
    })

    const source = sourceRef()
    const chat = chatWith(source, { connection })

    await chat.send('Hello')

    // Still live: the server transcript has not caught up yet.
    expect(chat.messages).toHaveLength(2)
    expect(chat.messages[1].content).toBe('Hi')

    source.current = {
      ...source.current,
      messages: [payloadMessage({ id: 'stored-prompt', role: 'user' }), payloadMessage({ id: 'stored-answer' })],
    }

    expect(chat.messages.map((message) => message.id)).toEqual(['stored-prompt', 'stored-answer'])
  })

  it('drops every local trace when the server switches thread', async () => {
    const { connection } = transport()
    const source = sourceRef({ threadId: 'conv-1' })
    const chat = chatWith(source, { connection })

    await chat.send('Hello')

    source.current = { ...source.current, threadId: 'conv-2' }
    chat.syncSource()
    await settle()

    expect(chat.messages).toEqual([])
    expect(chat.threadId).toBe('conv-2')
  })

  it('stops reading server history after a reset', async () => {
    const { connection } = transport()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', messages: [payloadMessage()] }), { connection })

    expect(chat.messages).toHaveLength(1)

    chat.reset()

    expect(chat.messages).toEqual([])
    expect(chat.threadId).toBeNull()
  })
})

/* -------------------------------------------------------------------------- */
/* Approvals                                                                   */
/* -------------------------------------------------------------------------- */

/** A run that stops to ask, pausing on one tool call. */
const pauses: Script = (emit) => {
  emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })
  emit({
    type: 'TOOL_CALL_START',
    toolCallId: 'call-1',
    toolCallName: 'SaveNote',
  })
  emit({
    type: 'RUN_FINISHED',
    threadId: 'conv-1',
    runId: 'run-1',
    outcome: {
      type: 'interrupt',
      interrupts: [
        {
          id: 'int-1',
          reason: 'approval',
          toolCallId: 'call-1',
          message: 'Save notes.txt?',
        },
      ],
    },
  })
}

describe('approvals', () => {
  it('offers the approvals a paused run reported', async () => {
    const { connection, next } = transport()

    next(pauses)

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Save a note')

    expect(chat.pendingApprovals).toEqual([expect.objectContaining({ id: 'call-1', tool: 'SaveNote' })])
  })

  /*
   * The regression that made `pendingApprovals` scan instead of reading the
   * tail. A message typed while a run streams is rendered at once and drains
   * the moment the run ends — so a run that ends *by pausing* leaves the
   * paused message second from last, and reading only the tail lost it.
   */
  it('still finds the pause when a queued turn was drained behind it', async () => {
    const { connection, next } = transport()
    const held = deferred()

    next(async (emit) => {
      await held.promise

      pauses(emit, {} as ChatConnectionRequest)
    })

    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('Save a note')

    await settle()
    void chat.send('And another thing')

    held.resolve()
    await running

    const statuses = chat.messages.map((message) => message.status)

    expect(statuses.indexOf('awaiting_approval')).toBeLessThan(statuses.length - 1)
    expect(chat.pendingApprovals).toHaveLength(1)
  })

  it('marks the paused message answered and sends only decisions', async () => {
    const { connection, next, requests } = transport()

    next(pauses)

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Save a note')
    await chat.approve('call-1')

    expect(requests[1].body).toMatchObject({
      threadId: 'conv-1',
      resume: [
        {
          interruptId: 'call-1',
          status: 'resolved',
          payload: { approved: true },
        },
      ],
    })
    expect(promptIn(requests[1])).toBeUndefined()

    const paused = chat.messages.find((message) => message.id === chat.messages[1].id)

    expect(paused?.status).toBe('approval_responded')
    expect(chat.pendingApprovals).toEqual([])
  })

  /*
   * The resumed run replays the call it was paused on, and the paused message is
   * still on screen showing that same call. Folding the result back into the
   * message that asked is what keeps one approval from rendering as two cards:
   * the first shipped exactly that, an "awaiting approval" bubble stacked on an
   * identical "complete" one.
   */
  it('resolves an approved call on the message that asked, not on the resumed one', async () => {
    const { connection, next } = transport()

    next(pauses)
    next((emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-2' })
      emit({
        type: 'TOOL_CALL_RESULT',
        messageId: 'm-2',
        toolCallId: 'call-1',
        content: 'Saved notes.txt.',
      })
      emit({
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm-2',
        delta: 'Saved!',
      })
      emit({ type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-2' })
    })

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Save a note')
    await chat.approve('call-1')

    const assistants = chat.messages.filter((message) => message.role === 'assistant')

    expect(assistants.flatMap((message) => message.toolCalls).map((call) => call.id)).toEqual(['call-1'])

    expect(assistants[0].toolCalls[0]).toMatchObject({
      id: 'call-1',
      name: 'SaveNote',
      result: 'Saved notes.txt.',
      state: 'complete',
    })

    // Rendered from the parts, so the pill has to have moved too.
    expect(assistants[0].parts).toContainEqual(
      expect.objectContaining({
        type: 'dynamic-tool',
        toolCallId: 'call-1',
        state: 'complete',
      }),
    )

    expect(assistants[1].content).toBe('Saved!')
    expect(assistants[1].parts.filter((part) => part.type === 'dynamic-tool')).toEqual([])
  })

  it('encodes a rejection as an unapproved resume entry', async () => {
    const { connection, next, requests } = transport()

    next(pauses)

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Save a note')
    await chat.reject('call-1')

    expect(requests[1].body.resume).toEqual([
      {
        interruptId: 'call-1',
        status: 'resolved',
        payload: { approved: false },
      },
    ])
  })

  it('refuses to resume with no decisions', async () => {
    const { connection, next, requests } = transport()

    next(pauses)

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Save a note')
    await chat.respond({})

    expect(requests).toHaveLength(1)
  })

  it('puts the decision back when the resume returns an approval mismatch', async () => {
    const { connection, next } = transport()
    const approvals = [{ id: 'call-1', tool: 'SaveNote', arguments: {}, reason: 'Still waiting.' }]

    next(pauses)
    next(() => {
      throw new ChatRequestError('Stale decision.', 409, {}, approvals, '', 'approval_mismatch')
    })

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Save a note')
    await chat.reject('call-1')

    expect(chat.pendingApprovals).toEqual([expect.objectContaining({ id: 'call-1', reason: 'Still waiting.' })])
    expect(chat.error).toBe('Stale decision.')
    expect(chat.errorCode).toBe('approval_mismatch')
  })

  it('keeps the paused call answered when a mismatch names no approvals', async () => {
    const { connection, next } = transport()

    next(pauses)
    next(() => {
      throw new ChatRequestError('Stale decision.', 409, {}, [], '', 'approval_mismatch')
    })

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Save a note')
    await chat.reject('call-1')

    expect(chat.messages.at(-2)?.status).not.toBe('complete')
    expect(chat.errorCode).toBe('approval_mismatch')
  })

  it('never reads a 409 without the mismatch code as a mismatch', async () => {
    const { connection, next } = transport()
    const approvals = [{ id: 'call-9', tool: 'Other', arguments: {}, reason: null }]

    next(pauses)
    next(() => {
      throw new ChatRequestError('Busy.', 409, {}, approvals)
    })

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Save a note')
    await chat.reject('call-1')

    expect(chat.pendingApprovals).toEqual([])
    expect(chat.errorCode).toBeNull()
  })

  it('reports the code when the run rejects a resume mid-stream', async () => {
    const { connection, next } = transport()

    next(pauses)
    next((emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-2' })
      emit({
        type: 'RUN_ERROR',
        message: 'That call is not pending.',
        code: 'approval_mismatch',
      })
    })

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Save a note')
    await chat.approve('call-1')

    expect(chat.error).toBe('That call is not pending.')
    expect(chat.errorCode).toBe('approval_mismatch')
  })

  it('leaves the code null for a failure the server did not name', async () => {
    const { connection, next } = transport()

    next((emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })
      emit({ type: 'RUN_ERROR', message: 'An error occurred.' })
    })

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Hello')

    expect(chat.error).toBe('An error occurred.')
    expect(chat.errorCode).toBeNull()
  })
})

/* -------------------------------------------------------------------------- */
/* The queue                                                                   */
/* -------------------------------------------------------------------------- */

describe('the queue', () => {
  it('sends a message typed mid-run once the run finishes', async () => {
    const { connection, next, requests } = transport()
    const held = deferred()

    next(async (emit) => {
      await held.promise

      emit({
        type: 'RUN_FINISHED',
        threadId: 'conv-1',
        runId: 'run-1',
      })
    })

    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('First')

    await settle()
    void chat.send('Second')

    expect(chat.queued.map((entry) => entry.content)).toEqual(['Second'])

    // On screen while it waits: a prompt that vanishes on submit reads as a
    // failed send, whatever the queue is doing behind it.
    expect(chat.messages.filter((message) => message.role === 'user').map((message) => message.content)).toEqual([
      'First',
      'Second',
    ])

    held.resolve()
    await running

    expect(requests.map(promptIn)).toEqual(['First', 'Second'])
    expect(chat.queued.map((entry) => entry.content)).toEqual([])
  })

  it('names each queued message by the user message it rendered as', async () => {
    const { connection, next } = transport()
    const held = deferred()

    next(async () => {
      await held.promise
    })

    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('First')

    await settle()
    void chat.send('Again')
    void chat.send('Again')

    const waiting = chat.messages.filter((message) => message.role === 'user').slice(1)

    expect(chat.queued).toEqual(waiting.map((message) => ({ id: message.id, content: 'Again' })))
    expect(new Set(chat.queued.map((entry) => entry.id)).size).toBe(2)

    held.resolve()
    await running
  })

  it('keeps the files a queued message was sent with', async () => {
    const { connection, next, requests } = transport()
    const held = deferred()
    const attachments = ref([{ id: 'file-1', filename: 'a.txt', mediaType: null, url: null }])

    next(async () => {
      await held.promise
    })

    const chat = chatWith(sourceRef(), {
      connection,
      attachments: () => attachments.value,
    })

    const running = chat.send('First')

    await settle()
    void chat.send('Second')

    // The composer clears its pending uploads as soon as `send` returns.
    attachments.value = []

    held.resolve()
    await running

    expect(requests[1].body.attachments).toEqual(['file-1'])
  })

  it('drops on the floor when asked to', async () => {
    const { connection, next, requests } = transport()
    const held = deferred()

    next(async () => {
      await held.promise
    })

    const chat = chatWith(sourceRef(), { connection, queue: 'drop' })
    const running = chat.send('First')

    await settle()
    void chat.send('Second')

    held.resolve()
    await running

    expect(requests).toHaveLength(1)
    expect(chat.messages.map((m) => m.content)).toEqual(['First', ''])
  })

  it('abandons the answer on screen when asked to interrupt', async () => {
    const { connection, next, requests } = transport()
    const held = deferred()

    next(async (emit, request) => {
      emit({
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm1',
        delta: 'Half',
      })

      await held.promise

      request.signal.throwIfAborted()
    })

    const chat = chatWith(sourceRef(), {
      connection,
      queue: 'interrupt',
    })

    const running = chat.send('First')

    await settle()
    void chat.send('Second')

    held.resolve()
    await running
    await settle()

    expect(requests.map(promptIn)).toEqual(['First', 'Second'])
    // The abandoned answer keeps the text that had already arrived.
    expect(chat.messages[1].content).toBe('Half')
    expect(chat.messages[1].status).toBe('complete')
  })

  /*
   * The run an interrupt starts is drained from inside the aborted run's failure path, so the two overlap:
   * the replacement is on the wire before the run it replaced has finished unwinding. Everything the store
   * knows about "the run on the wire" has to survive that, or the second interrupt aborts nothing, the
   * answer stops being copied out, and `attach()` believes the line is free.
   */
  it('still owns the run an interrupt started once the interrupted one unwinds', async () => {
    const { connection, next, requests } = transport()
    const first = deferred()
    const second = deferred()

    next(async (emit, request) => {
      emit({
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm1',
        delta: 'Half',
      })

      await first.promise

      request.signal.throwIfAborted()
    })

    next(async (emit, request) => {
      emit({
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm2',
        delta: 'Also half',
      })

      await second.promise

      request.signal.throwIfAborted()
    })

    const chat = chatWith(sourceRef(), { connection, queue: 'interrupt' })
    const running = chat.send('First')

    await settle()
    void chat.send('Second')

    first.resolve()
    await running
    await settle()

    // The replacement is on the wire, and the interrupted run has finished unwinding.
    expect(requests).toHaveLength(2)

    void chat.send('Third')

    expect(requests[1].signal.aborted).toBe(true)

    second.resolve()
    await settle()
    await settle()
    await settle()

    expect(requests.map(promptIn)).toEqual(['First', 'Second', 'Third'])
  })

  it('keeps copying the live answer of a run an interrupt started', async () => {
    const { connection, next } = transport()
    const first = deferred()
    const second = deferred()
    let stream: (event: AgUiEvent) => void = () => {}

    next(async (emit, request) => {
      emit({
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm1',
        delta: 'Half',
      })

      await first.promise

      request.signal.throwIfAborted()
    })

    next(async (emit) => {
      stream = emit

      emit({
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm2',
        delta: 'One',
      })

      await second.promise
    })

    const chat = chatWith(sourceRef(), { connection, queue: 'interrupt' })
    const running = chat.send('First')

    await settle()
    void chat.send('Second')

    first.resolve()
    await running
    await settle()

    const before = chat.messages[chat.messages.length - 1]

    stream({
      type: 'TEXT_MESSAGE_CONTENT',
      messageId: 'm2',
      delta: ' two',
    })

    const after = chat.messages[chat.messages.length - 1]

    // The answer is mutated in place, so a memoized message component only hears the rest of it if the
    // store hands out a fresh object each time it changes.
    expect(after.content).toBe('One two')
    expect(after).not.toBe(before)

    second.resolve()
    await settle()
  })

  it('refuses to attach while the run an interrupt started is live', async () => {
    const { connection, next } = transport()
    const attached: ChatAttachRequest[] = []
    const first = deferred()
    const second = deferred()

    connection.attach = async (request) => {
      attached.push(request)
    }

    next(async (emit, request) => {
      emit({
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm1',
        delta: 'Half',
      })

      await first.promise

      request.signal.throwIfAborted()
    })

    next(async () => {
      await second.promise
    })

    const source = sourceRef()
    const chat = chatWith(source, { connection, queue: 'interrupt' })
    const running = chat.send('First')

    await settle()
    void chat.send('Second')

    first.resolve()
    await running
    await settle()

    // A re-render lands mid-turn naming the run the server is still writing, which is what the other tab
    // and the reload both look like.
    source.current = {
      endpoint: '/chat',
      threadId: 'conv-1',
      resume: { threadId: 'conv-1', runId: 'run-live' },
    }

    await chat.store.attach()

    expect(attached).toEqual([])

    second.resolve()
    await settle()
  })

  it('holds the queue back after a failed run', async () => {
    const { connection, next, requests } = transport()
    const held = deferred()

    next(async () => {
      await held.promise

      throw new Error('The provider fell over.')
    })

    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('First')

    await settle()
    void chat.send('Second')

    held.resolve()
    await running

    expect(requests).toHaveLength(1)
    expect(chat.queued.map((entry) => entry.content)).toEqual(['Second'])
    expect(chat.status).toBe('error')
  })

  /*
   * `reset()` aborts the run and hands the store back in the same breath, so the next send takes the wire
   * while the run it replaced is still unwinding — an abort is not delivered until the read resumes. The
   * abandoned run still owns the answer it was writing, but the status is the live run's: a run reporting
   * `ready` from there leaves the store looking idle while a stream is arriving, and the next send walks
   * straight past `isBusy()` and opens a request over a run nothing ever aborted.
   */
  it('lets a run abandoned by reset() speak for its own message and not for the store', async () => {
    const { connection, next, requests } = transport()
    const abandoned = deferred()
    const live = deferred()

    next(async (emit, request) => {
      emit({
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm1',
        delta: 'Half',
      })

      await abandoned.promise

      request.signal.throwIfAborted()
    })

    next(async (emit, request) => {
      emit({
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm2',
        delta: 'Second',
      })

      await live.promise

      request.signal.throwIfAborted()
    })

    const chat = chatWith(sourceRef(), { connection })

    void chat.send('First')
    await settle()

    chat.reset()
    void chat.send('Second')
    await settle()

    expect(requests).toHaveLength(2)
    expect(chat.status).toBe('streaming')

    // The abandoned run's read finally notices the abort, two sends later.
    abandoned.resolve()
    await settle()
    await settle()
    await settle()
    await settle()

    expect(chat.messages[chat.messages.length - 1].content).toBe('Second')
    expect(chat.status).toBe('streaming')

    void chat.send('Third')
    await settle()

    // Queued behind the live run rather than sent over the top of it, and the live run is still on the wire.
    expect(requests).toHaveLength(2)
    expect(chat.queued.map((entry) => entry.content)).toEqual(['Third'])
    expect(requests[1].signal.aborted).toBe(false)

    live.resolve()
    await settle()
  })

  /*
   * And the third exit: a run that fails outright rather than being aborted. The error is the message's to
   * carry and the store's to show, and an abandoned run showing it there both blocks the composer over a
   * thread nobody is looking at and holds the queue back — `drain()` refuses to run while the store
   * says `error`.
   */
  it('keeps the error of a run abandoned by reset() off the store', async () => {
    const { connection, next, requests } = transport()
    const abandoned = deferred()
    const live = deferred()

    next(async () => {
      await abandoned.promise

      throw new Error('The provider fell over.')
    })

    next(async (emit, request) => {
      emit({
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm2',
        delta: 'Second',
      })

      await live.promise

      request.signal.throwIfAborted()
    })

    const chat = chatWith(sourceRef(), { connection })

    void chat.send('First')
    await settle()

    chat.reset()
    void chat.send('Second')
    await settle()

    expect(requests).toHaveLength(2)

    abandoned.resolve()
    await settle()
    await settle()
    await settle()
    await settle()

    expect(chat.status).toBe('streaming')
    expect(chat.error).toBeNull()

    void chat.send('Third')
    await settle()

    expect(chat.queued.map((entry) => entry.content)).toEqual(['Third'])

    live.resolve()
    await settle()
  })

  /*
   * The same window, reached by the other exit: a run whose answer had already arrived when `reset()` aborted
   * it resolves rather than throwing, so it walks the success path instead of the failure one. `ready`,
   * `onFinish` and the drain all belong to whoever holds the wire now.
   */
  it('lets a run that finished after reset() speak for its own message and not for the store', async () => {
    const { connection, next, requests } = transport()
    const finished: ChatMessage[] = []
    const abandoned = deferred()
    const live = deferred()

    next(async (emit) => {
      emit({
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm1',
        delta: 'Half',
      })

      await abandoned.promise
    })

    next(async (emit, request) => {
      emit({
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm2',
        delta: 'Second',
      })

      await live.promise

      request.signal.throwIfAborted()
    })

    const chat = chatWith(sourceRef(), {
      connection,
      onFinish: (message) => finished.push(message),
    })

    void chat.send('First')
    await settle()

    chat.reset()
    void chat.send('Second')
    await settle()

    expect(requests).toHaveLength(2)

    // The abandoned run's request had already answered, so it returns instead of throwing.
    abandoned.resolve()
    await settle()
    await settle()
    await settle()
    await settle()

    expect(chat.status).toBe('streaming')
    expect(finished).toEqual([])

    void chat.send('Third')
    await settle()

    expect(requests).toHaveLength(2)
    expect(chat.queued.map((entry) => entry.content)).toEqual(['Third'])
    expect(requests[1].signal.aborted).toBe(false)

    live.resolve()
    await settle()
  })
})

/* -------------------------------------------------------------------------- */
/* Stopping a run                                                              */
/* -------------------------------------------------------------------------- */

/*
 * `cancel()` used to abort the browser's fetch and nothing else, so the run kept answering, kept the
 * thread's claim, and refused the next send. It is a request of its own now, and only the local path
 * still merely drops the read.
 */
describe('cancel', () => {
  /** A run held open, reporting the run it is following and recording the stops the store sends it. */
  function stoppable(options: { fail?: Error; accept?: Promise<void> } = {}) {
    const requests: ChatConnectionRequest[] = []
    const stopped: ChatRunRef[] = []
    const held = deferred()

    const connection: ChatConnection = async (request) => {
      requests.push(request)

      await options.accept

      request.onSessionChange?.({ threadId: 'conv-1', runId: 'run-1', cursor: -1 })
      request.onEvent({ type: 'TEXT_MESSAGE_CONTENT', messageId: 'm1', delta: 'Half' })

      await held.promise
    }

    connection.cancel = async (run) => {
      stopped.push(run)

      if (options.fail !== undefined) {
        throw options.fail
      }
    }

    return { connection, requests, stopped, held }
  }

  it('names the run the server minted, and keeps reading until the server ends it', async () => {
    const { connection, requests, stopped, held } = stoppable()
    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('Hello')

    await settle()
    await chat.cancel()

    expect(stopped).toEqual([{ threadId: 'conv-1', runId: 'run-1' }])
    // Still attached: the cursor converges on the log's own end rather than stopping wherever this read was.
    expect(requests[0].signal.aborted).toBe(false)

    held.resolve()
    await running

    expect(chat.status).toBe('ready')
  })

  it('shares one request between concurrent stops of the same run', async () => {
    const { connection, stopped, held } = stoppable()
    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('Hello')

    await settle()
    await Promise.all([chat.cancel(), chat.cancel(), chat.cancel()])

    expect(stopped).toHaveLength(1)

    held.resolve()
    await running
  })

  it('waits for the send to be accepted before it names a run', async () => {
    const accepted = deferred()
    const { connection, stopped, held } = stoppable({ accept: accepted.promise })
    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('Hello')
    const stopping = chat.cancel()

    await settle()

    expect(stopped).toEqual([])

    accepted.resolve()
    await stopping

    expect(stopped).toEqual([{ threadId: 'conv-1', runId: 'run-1' }])

    held.resolve()
    await running
  })

  it('stops nothing when the send it was waiting on was refused', async () => {
    const { connection, next } = transport()
    const stopped: ChatRunRef[] = []

    connection.cancel = async (run) => {
      stopped.push(run)
    }

    next(() => {
      throw new ChatRequestError('Chat thread [conv-1] was not found.', 404)
    })

    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('Hello')
    const stopping = chat.cancel()

    await running
    await stopping

    expect(stopped).toEqual([])
    expect(chat.status).toBe('error')
  })

  it('reports a stop the server refused, rather than pretending the run ended', async () => {
    const errors: Error[] = []
    const failure = new ChatRequestError('Chat thread [conv-1] was not found.', 404)
    const { connection, requests, held } = stoppable({ fail: failure })

    const chat = chatWith(sourceRef(), { connection, onError: (error) => errors.push(error) })
    const running = chat.send('Hello')

    await settle()
    await chat.cancel()

    expect(chat.error).toBe('Chat thread [conv-1] was not found.')
    expect(errors).toEqual([failure])
    expect(requests[0].signal.aborted).toBe(false)

    held.resolve()
    await running
  })

  it('drops the read without stopping the run when it is only detaching', async () => {
    const { connection, requests, stopped, held } = stoppable()
    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('Hello')

    await settle()
    chat.store.detach()

    expect(stopped).toEqual([])
    expect(requests[0].signal.aborted).toBe(true)

    held.resolve()
    await running
  })

  it('keeps reset on the local path, since dropping a thread is not stopping its run', async () => {
    const { connection, requests, stopped, held } = stoppable()
    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('Hello')

    await settle()
    chat.reset()

    expect(stopped).toEqual([])
    expect(requests[0].signal.aborted).toBe(true)
    expect(chat.messages).toEqual([])

    held.resolve()
    await running
  })

  it('renders a stopped run as stopped when a later reader replays its log', async () => {
    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        resume: { threadId: 'conv-1', runId: 'run-1' },
      }),
      {
        connection: attachable((request) =>
          emitFrames(request, [
            { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm1', delta: 'Half an ans' },
            { type: 'RUN_CANCELLED', threadId: 'conv-1', runId: 'run-1' },
          ]),
        ),
      },
    )

    await chat.store.attach()

    expect(chat.messages.map((message) => message.status)).toEqual(['cancelled'])
    expect(chat.messages.map((message) => message.content)).toEqual(['Half an ans'])
  })
})

/* -------------------------------------------------------------------------- */
/* Failure                                                                     */
/* -------------------------------------------------------------------------- */

describe('failure', () => {
  it('records a failed turn on the message and on the store', async () => {
    const { connection, next } = transport()
    const errors: Error[] = []

    next(() => {
      throw new Error('The provider fell over.')
    })

    const chat = chatWith(sourceRef(), {
      connection,
      onError: (error) => errors.push(error),
    })

    await chat.send('Hello')

    expect(chat.status).toBe('error')
    expect(chat.error).toBe('The provider fell over.')
    expect(chat.messages[1].status).toBe('error')
    expect(errors).toHaveLength(1)
  })

  it('exposes validation errors from a 422', async () => {
    const { connection, next } = transport()

    next(() => {
      throw new ChatRequestError('Invalid.', 422, {
        message: ['The message field is required.'],
      })
    })

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Hello')

    expect(chat.validationErrors).toEqual({
      message: ['The message field is required.'],
    })

    chat.clearError()

    expect(chat.validationErrors).toEqual({})
    expect(chat.status).toBe('ready')
  })

  it('replays the failed turn without duplicating the prompt', async () => {
    const { connection, next, requests } = transport()

    next(() => {
      throw new Error('The provider fell over.')
    })

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Hello')
    await chat.retry()

    expect(requests.map(promptIn)).toEqual(['Hello', 'Hello'])
    expect(chat.messages.map((message) => message.content)).toEqual(['Hello', 'Hi'])
    expect(chat.status).toBe('ready')
  })

  it('does nothing on retry when nothing has run', async () => {
    const { connection, requests } = transport()
    const chat = chatWith(sourceRef(), { connection })

    await chat.retry()

    expect(requests).toHaveLength(0)
  })

  it('keeps a partial answer when the run is canceled', async () => {
    const { connection, next } = transport()
    const held = deferred()

    next(async (emit, request) => {
      emit({
        type: 'TEXT_MESSAGE_CONTENT',
        messageId: 'm1',
        delta: 'Half',
      })

      await held.promise

      request.signal.throwIfAborted()
    })

    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('Hello')

    await settle()
    chat.cancel()
    held.resolve()
    await running

    expect(chat.messages[1].content).toBe('Half')
    expect(chat.messages[1].status).toBe('complete')
    expect(chat.status).toBe('ready')
  })

  it('marks an answer that never started as canceled', async () => {
    const { connection, next } = transport()
    const held = deferred()

    next(async (_emit, request) => {
      await held.promise

      request.signal.throwIfAborted()
    })

    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('Hello')

    chat.cancel()
    held.resolve()
    await running

    expect(chat.messages[1].status).toBe('error')
    expect(chat.messages[1].error).toBe('Canceled.')
  })
})

/* -------------------------------------------------------------------------- */
/* Retry                                                                       */
/* -------------------------------------------------------------------------- */

/*
 * `lastRun` lives in memory, so after a reload it is gone and the store has only the transcript to go on.
 * The prompt is stored before the turn runs and a stopped or failed turn never writes an answer, so a
 * conversation that ends on a user message is one nobody answered, whatever went wrong.
 */
describe('retry', () => {
  it('offers a retry for a transcript that ends on a prompt nobody answered', async () => {
    const { connection, requests } = transport()
    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        messages: [
          payloadMessage({
            id: 'stored-user',
            role: 'user',
            content: 'Unanswered',
          }),
        ],
      }),
      { connection },
    )

    expect(chat.can.retry).toBe(true)

    await chat.retry()

    // Sent under the id the row already has, which is what lets the server reuse it rather than store it twice.
    expect(requests[0].body.messages).toEqual([{ id: 'stored-user', role: 'user', content: 'Unanswered' }])
    expect(chat.messages.map((message) => message.content)).toEqual(['Unanswered', 'Hi'])
  })

  it('offers none for a transcript that ends on an answer', async () => {
    const { connection, requests } = transport()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', messages: [payloadMessage()] }), { connection })

    expect(chat.can.retry).toBe(false)

    await chat.retry()

    expect(requests).toHaveLength(0)
  })

  it('offers none while the answer is still arriving', async () => {
    const { connection, next } = transport()
    const held = deferred()

    next(async (emit) => {
      emit({ type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: 'Half' })

      await held.promise
    })

    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('Hello')

    await settle()

    expect(chat.can.retry).toBe(false)

    held.resolve()
    await running

    expect(chat.can.retry).toBe(false)
  })

  it('offers none while a queued prompt waits behind the answer that is arriving', async () => {
    const { connection, next } = transport()
    const held = deferred()

    next(async (emit) => {
      emit({ type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: 'Half' })

      await held.promise
    })

    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('First')

    await settle()
    void chat.send('Second')

    expect(chat.streaming).toBe(true)
    expect(chat.queued.map((entry) => entry.content)).toEqual(['Second'])
    expect(chat.can.retry).toBe(false)

    held.resolve()
    await running

    expect(chat.can.retry).toBe(false)
  })

  /*
   * What the maintainer hit. The run was stopped, the page was reloaded, and the answer that was on screen
   * was never history: only the prompt comes back. Replaying the log puts the stopped answer back under it,
   * and the retry replaces that rather than stacking a second one beneath it.
   */
  it('replays a run the user stopped, once the page has forgotten it', async () => {
    const { connection, requests } = transport()

    connection.attach = async (request) => {
      emitFrames(request, [
        { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' },
        { type: 'TEXT_MESSAGE_START', messageId: 'stored-user', role: 'user' },
        { type: 'TEXT_MESSAGE_CONTENT', messageId: 'stored-user', delta: 'Tell me' },
        { type: 'TEXT_MESSAGE_END', messageId: 'stored-user' },
        { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: 'Half an ans' },
        { type: 'RUN_CANCELLED', threadId: 'conv-1', runId: 'run-1' },
      ])
    }

    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        resume: { threadId: 'conv-1', runId: 'run-1' },
        messages: [
          payloadMessage({
            id: 'stored-user',
            role: 'user',
            content: 'Tell me',
          }),
        ],
      }),
      { connection },
    )

    await chat.store.attach()

    expect(chat.messages.map((message) => [message.content, message.status])).toEqual([
      ['Tell me', 'complete'],
      ['Half an ans', 'cancelled'],
    ])
    expect(chat.can.retry).toBe(true)

    await chat.retry()

    expect(requests[0].body.messages).toEqual([{ id: 'stored-user', role: 'user', content: 'Tell me' }])
    expect(chat.messages.map((message) => [message.content, message.status])).toEqual([
      ['Tell me', 'complete'],
      ['Hi', 'complete'],
    ])
  })
})

/* -------------------------------------------------------------------------- */
/* What the markup is told                                                     */
/* -------------------------------------------------------------------------- */

describe('abilities', () => {
  it('reads a capability as present, never as false', () => {
    const chat = chatWith(sourceRef({ capabilities: { approvals: true, streaming: false } }))

    expect(chat.can).toEqual({
      approve: true,
      attach: false,
      stream: false,
      retry: false,
    })
  })

  it('assumes streaming when the server said nothing at all', () => {
    const chat = chatWith(sourceRef())

    expect(chat.can.stream).toBe(true)
    expect(chat.can.approve).toBe(false)
  })

  it('builds infinite scroll props only for a paged transcript', () => {
    expect(chatWith(sourceRef()).infiniteScrollProps).toBeNull()

    expect(chatWith(sourceRef({ transcriptPath: 'chat.messages' })).infiniteScrollProps).toEqual({
      data: 'chat.messages',
      reverse: true,
      buffer: 250,
    })
  })
})

/* -------------------------------------------------------------------------- */
/* Callbacks                                                                   */
/* -------------------------------------------------------------------------- */

describe('callbacks', () => {
  it('reports every event and the finished message', async () => {
    const { connection } = transport()
    const seen: string[] = []
    const finished: ChatMessage[] = []

    const chat = chatWith(sourceRef(), {
      connection,
      onEvent: (event) => seen.push(event.type),
      onFinish: (message) => finished.push(message),
    })

    await chat.send('Hello')

    expect(seen).toEqual(['TEXT_MESSAGE_CONTENT', 'RUN_FINISHED'])
    expect(finished).toHaveLength(1)
    expect(finished[0].content).toBe('Hi')
  })
})

/* -------------------------------------------------------------------------- */
/* Following the payload                                                       */
/* -------------------------------------------------------------------------- */

describe('syncSource', () => {
  /** A run held open, so the thread can be switched out from under it. */
  function running(overrides: Parameters<typeof sourceRef>[0] = {}, reports?: string) {
    const { connection, next, requests } = transport()
    const held = deferred()

    next(async (emit, request) => {
      emit({
        type: 'RUN_STARTED',
        threadId: reports ?? (request.body.threadId as string),
        runId: 'run-1',
      })

      await held.promise
    })

    const payload = sourceRef(overrides)
    const chat = chatWith(payload, { connection })

    return { chat, payload, requests, held }
  }

  function name(payload: Payload, threadId: string | null): void {
    payload.current = { ...payload.current, threadId }
  }

  it('does nothing when the payload names the same thread', async () => {
    const { chat, payload } = running({ threadId: 'conv-1' })

    void chat.send('Hello')
    await settle()

    const heard = changes(chat.store)

    chat.syncSource()

    expect(heard()).toBe(0)
    expect(chat.threadId).toBe('conv-1')
    expect(chat.messages).toHaveLength(2)

    name(payload, 'conv-1')
    chat.syncSource()

    expect(heard()).toBe(0)
  })

  it('cancels a run that is still in flight', async () => {
    const { chat, payload, requests } = running({ threadId: 'conv-1' })

    void chat.send('Hello')
    await settle()

    expect(requests[0].signal.aborted).toBe(false)

    name(payload, 'conv-2')
    chat.syncSource()

    expect(requests[0].signal.aborted).toBe(true)
  })

  it('drops the transcript and the queue the old thread owned', async () => {
    const { chat, payload } = running({ threadId: 'conv-1' })

    void chat.send('Hello')
    await settle()
    await chat.send('And this')

    expect(chat.messages).not.toHaveLength(0)
    expect(chat.queued.map((entry) => entry.content)).toEqual(['And this'])

    name(payload, 'conv-2')
    chat.syncSource()

    expect(chat.messages).toEqual([])
    expect(chat.queued.map((entry) => entry.content)).toEqual([])
    expect(chat.status).toBe('ready')
    expect(chat.threadId).toBe('conv-2')
  })

  it('treats a payload that names no thread as a switch', async () => {
    const { chat, payload } = running({ threadId: 'conv-1' })

    void chat.send('Hello')
    await settle()

    const heard = changes(chat.store)

    name(payload, null)
    chat.syncSource()

    expect(heard()).toBe(1)
    expect(chat.threadId).toBeNull()
    expect(chat.messages).toEqual([])
  })

  /*
   * The client learns the id from `RUN_STARTED` before the payload catches up,
   * so the payload arriving with that same id is not a switch. It is recorded
   * and nothing else, or the turn just streamed would be wiped.
   */
  it('adopts an id the run already reported without dropping the turn', async () => {
    const { chat, payload } = running({}, 'conv-9')

    void chat.send('Hello')
    await settle()

    expect(chat.threadId).toBe('conv-9')

    name(payload, 'conv-9')
    const heard = changes(chat.store)

    chat.syncSource()

    expect(heard()).toBe(0)
    expect(chat.threadId).toBe('conv-9')
    expect(chat.messages).toHaveLength(2)
  })

  /*
   * Called again with an unchanged payload, which is what an adapter watching a
   * prop by identity rather than by value does. Nothing has moved, so the run
   * in flight is left alone.
   */
  it('leaves a live run alone when the payload has not moved', async () => {
    const { chat } = running({}, 'conv-9')

    void chat.send('Hello')
    await settle()

    expect(chat.threadId).toBe('conv-9')

    const heard = changes(chat.store)

    chat.syncSource()

    expect(heard()).toBe(0)
    expect(chat.threadId).toBe('conv-9')
    expect(chat.messages).toHaveLength(2)
  })

  // `reset` cannot delete server rows, so it stops reading them. A real switch
  // is a different transcript, which is worth reading again.
  it('reads server history again after a reset', () => {
    const { connection } = transport()
    const payload = sourceRef({
      threadId: 'conv-1',
      messages: [payloadMessage()],
    })
    const chat = chatWith(payload, { connection })

    expect(chat.messages).toHaveLength(1)

    chat.reset()

    expect(chat.messages).toEqual([])

    name(payload, 'conv-2')
    chat.syncSource()

    expect(chat.messages).toHaveLength(1)
  })
})

describe('the snapshot', () => {
  /*
   * `getState` hands back the same object while nothing it was built from has
   * moved, so a `useSyncExternalStore` adapter can trust its identity. History
   * is supplied by a getter of its own, so replacing it has to invalidate as
   * surely as a new payload does.
   */
  it('changes identity when a history getter hands back a different transcript', () => {
    const { connection } = transport()
    let history: ChatMessage[] = [storedMessage({ id: 'stored-1' })]

    const chat = chatWith(sourceRef({ threadId: 'conv-1' }), {
      connection,
      history: () => history,
    })
    const before = chat.store.getState()

    expect(chat.store.getState()).toBe(before)
    expect(before.messages).toHaveLength(1)

    history = [storedMessage({ id: 'stored-1' }), storedMessage({ id: 'stored-2' })]

    expect(chat.store.getState()).not.toBe(before)
    expect(chat.store.getState().messages).toHaveLength(2)
  })
})

describe('subscribers', () => {
  it('stop hearing about changes once they unsubscribe', async () => {
    const { connection } = transport()
    const chat = chatWith(sourceRef(), { connection })

    let calls = 0
    const unsubscribe = chat.store.subscribe(() => {
      calls += 1
    })

    await chat.send('Hello')

    const heard = calls

    unsubscribe()
    await chat.send('And this')

    expect(heard).toBeGreaterThan(0)
    expect(calls).toBe(heard)
  })
})

/* -------------------------------------------------------------------------- */
/* A failed run                                                                */
/* -------------------------------------------------------------------------- */

describe('a run that reports an error', () => {
  it('fails the answer, reports the error once and holds the queue back', async () => {
    const { connection, next, requests } = transport()
    const held = deferred()
    const errors: Error[] = []

    next(async (emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })
      emit({ type: 'TOOL_CALL_START', toolCallId: 'call-1', toolCallName: 'Search' })

      await held.promise

      emit({ type: 'RUN_ERROR', message: 'The provider fell over.', code: 'provider_failed' })
    })

    const chat = chatWith(sourceRef(), { connection, onError: (error) => errors.push(error) })
    const running = chat.send('First')

    await settle()
    void chat.send('Second')

    held.resolve()
    await running

    expect(requests).toHaveLength(1)
    expect(chat.status).toBe('error')
    expect(chat.error).toBe('The provider fell over.')
    expect(chat.errorCode).toBe('provider_failed')
    expect(chat.queued.map((entry) => entry.content)).toEqual(['Second'])
    expect(errors.map((error) => error.message)).toEqual(['The provider fell over.'])
    expect(chat.messages[1]).toMatchObject({ status: 'error', error: 'The provider fell over.' })
    expect(chat.messages[1].toolCalls[0].state).toBe('error')
  })

  it('never reports a finish for the answer it failed', async () => {
    const { connection, next } = transport()
    const finished: ChatMessage[] = []

    next((emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })
      emit({ type: 'RUN_ERROR', message: 'An error occurred.' })
    })

    const chat = chatWith(sourceRef(), { connection, onFinish: (message) => finished.push(message) })

    await chat.send('Hello')

    expect(finished).toEqual([])
  })
})

/* -------------------------------------------------------------------------- */
/* A busy thread                                                               */
/* -------------------------------------------------------------------------- */

/** The other tab's run, as a catch-up read replays it from the top of its log. */
function otherTabsRun(request: ChatAttachRequest): void {
  emitFrames(request, [
    { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-other' },
    { type: 'TEXT_MESSAGE_START', messageId: 'stored-prompt', role: 'user' },
    { type: 'TEXT_MESSAGE_CONTENT', messageId: 'stored-prompt', delta: 'Other question' },
    { type: 'TEXT_MESSAGE_END', messageId: 'stored-prompt' },
    { type: 'TEXT_MESSAGE_CONTENT', messageId: 'a-1', delta: 'Other answer' },
    {
      type: 'RUN_FINISHED',
      threadId: 'conv-1',
      runId: 'run-other',
      messageId: 'stored-answer',
      userMessageId: 'stored-prompt',
    },
  ])
}

/** A thread another tab is answering: the first send is refused, and a read replays the other run. */
function busyThread(read: (request: ChatAttachRequest) => void | Promise<void> = otherTabsRun) {
  const { connection: answer, requests } = transport()
  const attached: ChatAttachRequest[] = []
  const cancelled: ChatRunRef[] = []
  let refused = false

  const connection: ChatConnection = async (request) => {
    if (!refused) {
      refused = true

      throw new ChatThreadBusyError('conv-1', 'run-other')
    }

    await answer(request)
  }

  connection.attach = async (request) => {
    attached.push(request)

    await read(request)
  }

  connection.cancel = async (run) => {
    cancelled.push(run)
  }

  return { connection, requests, attached, cancelled }
}

describe('a thread another run is answering', () => {
  it('follows that run, then sends the turn it refused, under its own id and after that answer', async () => {
    const { connection, requests, attached } = busyThread()
    const chat = chatWith(sourceRef({ threadId: 'conv-1' }), { connection })

    const kept = await chat.send('Mine')

    await vi.waitFor(() => expect(requests).toHaveLength(1))
    await vi.waitFor(() => expect(chat.status).toBe('ready'))

    expect(kept).toBe(true)
    expect(attached[0].session).toEqual({ threadId: 'conv-1', runId: 'run-other', cursor: -1 })
    expect(promptIn(requests[0])).toBe('Mine')
    expect(chat.messages.map((message) => [message.role, message.content])).toEqual([
      ['user', 'Other question'],
      ['assistant', 'Other answer'],
      ['user', 'Mine'],
      ['assistant', 'Hi'],
    ])
    expect(new Set(chat.messages.map((message) => message.id)).size).toBe(4)
    expect(chat.error).toBeNull()
  })

  it('shows the refused turn as queued while it waits', async () => {
    const held = deferred()
    const { connection } = busyThread(async (request) => {
      emitFrames(request, [{ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-other' }])

      await held.promise
    })

    const chat = chatWith(sourceRef({ threadId: 'conv-1' }), { connection })

    await chat.send('Mine')

    expect(chat.queued.map((entry) => entry.content)).toEqual(['Mine'])
    expect(chat.status).not.toBe('ready')

    held.resolve()
    await vi.waitFor(() => expect(chat.queued.map((entry) => entry.content)).toEqual([]))
  })

  it('drops the refused turn under drop, and says so', async () => {
    const { connection, requests } = busyThread()
    const chat = chatWith(sourceRef({ threadId: 'conv-1' }), { connection, queue: 'drop' })

    const kept = await chat.send('Mine')

    await vi.waitFor(() => expect(chat.status).toBe('ready'))

    expect(kept).toBe(false)
    expect(requests).toEqual([])
    expect(chat.messages.map((message) => message.content)).toEqual(['Other question', 'Other answer'])
    expect(chat.can.retry).toBe(false)
  })

  it('stops that run first under interrupt, then sends the turn', async () => {
    const { connection, requests, cancelled } = busyThread()
    const chat = chatWith(sourceRef({ threadId: 'conv-1' }), { connection, queue: 'interrupt' })

    await chat.send('Mine')

    await vi.waitFor(() => expect(requests).toHaveLength(1))

    expect(cancelled).toEqual([{ threadId: 'conv-1', runId: 'run-other' }])
    expect(promptIn(requests[0])).toBe('Mine')
  })

  it('fails the turn where the transport cannot read the run that holds the thread', async () => {
    const connection: ChatConnection = async () => {
      throw new ChatThreadBusyError('conv-1', 'run-other')
    }

    const chat = chatWith(sourceRef({ threadId: 'conv-1' }), { connection })

    expect(await chat.send('Mine')).toBe(true)
    expect(chat.status).toBe('error')
    expect(chat.error).toBe('The chat thread is already answering another turn.')
  })
})

describe('a message sent while this browser is busy', () => {
  it('reports a message dropped under drop as not kept', async () => {
    const { connection, next } = transport()
    const held = deferred()

    next(async () => {
      await held.promise
    })

    const chat = chatWith(sourceRef(), { connection, queue: 'drop' })
    const running = chat.send('First')

    await settle()

    expect(await chat.send('Second')).toBe(false)

    held.resolve()
    await running
  })

  it('stops the live run on the server under interrupt, then sends', async () => {
    const { connection, next, requests } = transport()
    const cancelled: ChatRunRef[] = []
    const stopped = deferred()

    connection.cancel = async (run) => {
      cancelled.push(run)
      stopped.resolve()
    }

    next(async (emit, request) => {
      request.onSessionChange?.({ threadId: 'conv-1', runId: 'run-1', cursor: 0 })
      emit({ type: 'TEXT_MESSAGE_CONTENT', messageId: 'm1', delta: 'Half' })

      await stopped.promise

      emit({ type: 'RUN_CANCELLED', threadId: 'conv-1', runId: 'run-1' })
    })

    const chat = chatWith(sourceRef(), { connection, queue: 'interrupt' })
    const running = chat.send('First')

    await settle()
    await chat.send('Second')
    await running

    expect(cancelled).toEqual([{ threadId: 'conv-1', runId: 'run-1' }])
    expect(requests.map(promptIn)).toEqual(['First', 'Second'])
    expect(requests[0].signal.aborted).toBe(false)
    expect(chat.messages[1].status).toBe('cancelled')
  })
})

describe('mounting', () => {
  it('catches up on the run the page named, and stops reading it on teardown', async () => {
    vi.stubGlobal('window', {})

    const held = deferred()
    const attached: ChatAttachRequest[] = []
    const connection = attachable(async (request) => {
      attached.push(request)

      await held.promise
    })

    const chat = chatWith(sourceRef({ threadId: 'conv-1', resume: { threadId: 'conv-1', runId: 'run-1' } }), {
      connection,
    })

    const unmount = chat.store.mount()

    await settle()
    unmount()

    expect(attached).toHaveLength(1)
    expect(attached[0].signal.aborted).toBe(true)

    held.resolve()
    vi.unstubAllGlobals()
  })

  it('reads nothing where the page named no run, or on the server', async () => {
    const connection = attachable(() => {
      throw new Error('Nothing should have been read.')
    })

    const named = chatWith(sourceRef({ threadId: 'conv-1', resume: { threadId: 'conv-1', runId: 'run-1' } }), {
      connection,
    })

    named.store.mount()

    vi.stubGlobal('window', {})

    const unnamed = chatWith(sourceRef({ threadId: 'conv-1' }), { connection })

    unnamed.store.mount()()

    expect(named.status).toBe('resuming')
    expect(unnamed.status).toBe('ready')

    vi.unstubAllGlobals()
  })
})

describe('a history getter that answers nothing', () => {
  it("leaves the payload's transcript in charge", () => {
    const chat = chatWith(sourceRef({ messages: [payloadMessage()] }), {
      connection: unreachable,
      history: () => undefined,
    })

    expect(chat.messages.map((message) => message.id)).toEqual(['stored-1'])
  })
})

/*
 * A handler bot answers with `send()`, and every send is stored as its own row. The run has no steps, so a
 * new text message after one that closed is the next send, and the live turn renders it the way a reload will.
 */
describe('a handler that sends more than once', () => {
  function handlerSends(held: Promise<void> = Promise.resolve()): Script {
    return async (emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })
      emit({ type: 'TEXT_MESSAGE_START', messageId: 'sent-1', role: 'assistant' })
      emit({ type: 'TEXT_MESSAGE_CONTENT', messageId: 'sent-1', delta: 'One.' })
      emit({ type: 'TEXT_MESSAGE_END', messageId: 'sent-1' })
      emit({ type: 'TEXT_MESSAGE_START', messageId: 'sent-2', role: 'assistant' })
      emit({ type: 'TEXT_MESSAGE_CONTENT', messageId: 'sent-2', delta: 'Two.' })

      await held

      emit({ type: 'TEXT_MESSAGE_END', messageId: 'sent-2' })
      emit({ type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-1' })
    }
  }

  // By everything but the id, since a live turn keeps local ids until the page's transcript retires it.
  function shape(messages: ChatMessage[]) {
    return messages.map((message) => [message.role, message.content, message.status, message.parts])
  }

  it('renders each send as its own message, the way a reload does', async () => {
    const { connection, next } = transport()

    next(handlerSends())

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Hello')

    const reloaded = chatWith(
      sourceRef({
        threadId: 'conv-1',
        messages: [
          payloadMessage({ id: chat.messages[0].id, role: 'user', content: 'Hello' }),
          payloadMessage({ id: 'sent-1', content: 'One.' }),
          payloadMessage({ id: 'sent-2', content: 'Two.' }),
        ],
      }),
    )

    expect(chat.messages).toHaveLength(3)
    expect(shape(chat.messages)).toEqual(shape(reloaded.messages))
  })

  it('settles a send once the next one starts arriving', async () => {
    const { connection, next } = transport()
    const held = deferred()

    next(handlerSends(held.promise))

    const chat = chatWith(sourceRef(), { connection })
    const running = chat.send('Hello')

    await settle()

    expect(chat.messages.map((message) => [message.content, message.status])).toEqual([
      ['Hello', 'complete'],
      ['One.', 'complete'],
      ['Two.', 'streaming'],
    ])

    held.resolve()
    await running

    expect(chat.messages.map((message) => message.status)).toEqual(['complete', 'complete', 'complete'])
  })

  it('keeps an agent step that closes several text blocks in one message', async () => {
    const { connection, next } = transport()

    next((emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })
      emit({ type: 'STEP_STARTED', stepName: '1' })
      emit({ type: 'TEXT_MESSAGE_START', messageId: 'block-1', role: 'assistant' })
      emit({ type: 'TEXT_MESSAGE_CONTENT', messageId: 'block-1', delta: 'One.' })
      emit({ type: 'TEXT_MESSAGE_END', messageId: 'block-1' })
      emit({ type: 'TEXT_MESSAGE_START', messageId: 'block-2', role: 'assistant' })
      emit({ type: 'TEXT_MESSAGE_CONTENT', messageId: 'block-2', delta: ' Two.' })
      emit({ type: 'TEXT_MESSAGE_END', messageId: 'block-2' })
      emit({ type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-1', messageId: 'stored-answer' })
    })

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Hello')

    expect(chat.messages[1].id).toBe('stored-answer')
    expect(shape(chat.messages.slice(1))).toEqual([
      ['assistant', 'One. Two.', 'complete', [{ type: 'text', text: 'One. Two.' }]],
    ])
  })

  it('rejoins a handler run once, leaving out the sends the page already carries', async () => {
    const connection = attachable((request) => {
      emitFrames(request, [
        { type: 'TEXT_MESSAGE_START', messageId: 'stored-user', role: 'user' },
        { type: 'TEXT_MESSAGE_CONTENT', messageId: 'stored-user', delta: 'Hello' },
        { type: 'TEXT_MESSAGE_END', messageId: 'stored-user' },
        { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' },
        { type: 'TEXT_MESSAGE_START', messageId: 'sent-1', role: 'assistant' },
        { type: 'TEXT_MESSAGE_CONTENT', messageId: 'sent-1', delta: 'One.' },
        { type: 'TEXT_MESSAGE_END', messageId: 'sent-1' },
        { type: 'TEXT_MESSAGE_START', messageId: 'sent-2', role: 'assistant' },
        { type: 'TEXT_MESSAGE_CONTENT', messageId: 'sent-2', delta: 'Two.' },
        { type: 'TEXT_MESSAGE_END', messageId: 'sent-2' },
        { type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-1' },
      ])
    })

    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        resume: { threadId: 'conv-1', runId: 'run-1' },
        messages: [
          payloadMessage({ id: 'stored-user', role: 'user', content: 'Hello' }),
          payloadMessage({ id: 'sent-1', content: 'One.' }),
        ],
      }),
      { connection },
    )

    await chat.store.attach()

    expect(chat.messages.map((message) => [message.role, message.content, message.status])).toEqual([
      ['user', 'Hello', 'complete'],
      ['assistant', 'One.', 'complete'],
      ['assistant', 'Two.', 'complete'],
    ])
  })
})
