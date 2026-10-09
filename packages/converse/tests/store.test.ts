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
import { ChatRequestError, ChatStreamStalledError, ChatThreadBusyError } from '../src/errors'
import * as converse from '../src/index'
import type {
  AgUiEvent,
  AgUiInterrupt,
  AgUiMessage,
  ChatAcceptedTurn,
  ChatAttachRequest,
  ChatConnection,
  ChatConnectionRequest,
  ChatMessage,
  ChatPayload,
  ChatQueue,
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

/** Emit events as the thread's stream holds them: numbered from `first`, in order. */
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

  /*
   * A reloaded page builds its store under the same framework scope, and its sequence starts over. The server
   * refuses a message id the thread has already been sent, so the second page's first message was refused as a
   * duplicate of the first page's.
   */
  it('never sends a message id another store for the same thread already sent', async () => {
    const first = transport()
    const second = transport()

    await chatWith(sourceRef({ threadId: 'conv-1' }), { connection: first.connection, scope: 'v-0' }).send('Hello')
    await chatWith(sourceRef({ threadId: 'conv-1' }), { connection: second.connection, scope: 'v-0' }).send('Hello')

    const idOf = (request: ChatConnectionRequest) => (request.body.messages as { id: string }[])[0].id

    expect(idOf(second.requests[0])).not.toBe(idOf(first.requests[0]))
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
})

/* -------------------------------------------------------------------------- */
/* Replay                                                                      */
/* -------------------------------------------------------------------------- */

describe('resumable replay', () => {
  it('drops overlapping frame ids before the reducer mutates the message again', async () => {
    const events: AgUiEvent[] = [
      { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' },
      { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: 'Hi' },
      { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: 'Hi' },
      { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: ' there' },
      { type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-1' },
    ]

    const connection: ChatConnection = async (request) => {
      request.onEvent(events[0], streamFrame(0, events[0]))
      request.onEvent(events[1], streamFrame(1, events[1]))
      request.onEvent(events[2], streamFrame(1, events[2]))
      request.onEvent(events[3], streamFrame(2, events[3]))
      request.onEvent(events[4], streamFrame(3, events[4]))
    }

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Hello')

    expect(chat.messages[1].content).toBe('Hi there')
  })

  // A transport that streams each turn itself may number each turn's frames from the start again.
  it('reads the frame ids of a turn a transport streamed itself against that turn alone', async () => {
    let turns = 0

    const connection: ChatConnection = async (request) => {
      turns += 1

      const event: AgUiEvent = { type: 'TEXT_MESSAGE_CONTENT', messageId: `m-${turns}`, delta: `Answer ${turns}` }

      request.onEvent(event, streamFrame(0, event))
    }

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('First')
    await chat.send('Second')

    expect(chat.messages.map((message) => message.content)).toEqual(['First', 'Answer 1', 'Second', 'Answer 2'])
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
        capabilities: { approvals: true },
        threadId: 'conv-1',
        offset: 4,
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

      // A run's first frames are the prompt: the user row is written before the turn runs, so a read
      // from before it reconstructs the whole exchange.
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

    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 0 }), {
      connection,
    })

    await chat.store.attach()

    expect(seen).toEqual(['resuming', 'streaming'])
    expect(chat.status).toBe('ready')
    expect(chat.messages.map((message) => [message.role, message.content])).toEqual([
      ['user', 'Hello'],
      ['assistant', 'Hi there'],
    ])
    expect(chat.store.getState().session).toEqual({ threadId: 'conv-1', offset: 5 })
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
        offset: 0,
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
        offset: 0,
        capabilities: { approvals: true },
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
   * The reload that lands mid-answer. The run's frames are the only place its answer exists — nothing is
   * stored until the turn settles — so the page names an offset from before the run, and the read renders
   * everything after it.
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

    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        offset: 0,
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
    expect(chat.store.getState().session).toEqual({ threadId: 'conv-1', offset: 6 })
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
        offset: 0,
      }),
      { connection },
    )

    await chat.store.attach()

    expect(chat.messages.map((message) => message.id)).toEqual(['stored-user', 'stored-answer'])
    expect(chat.messages.map((message) => message.content)).toEqual(['Hello', 'The whole answer.'])
  })

  /*
   * Whether to follow is the server's question to answer: a payload with no offset gave the page nothing to
   * follow the thread from.
   */
  it('attaches to nothing when the payload names no offset', async () => {
    const attached: ChatAttachRequest[] = []

    const connection = attachable((request) => {
      attached.push(request)
    })

    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: null }), {
      connection,
    })

    // Not even `resuming` to begin with: the payload already said there is nothing to catch up on.
    expect(chat.status).toBe('ready')

    await chat.store.attach()

    expect(attached).toEqual([])
    expect(chat.status).toBe('ready')
    expect(chat.store.getState().session).toBeNull()
  })

  it('follows the thread from the offset the payload names', async () => {
    const attached: ChatAttachRequest[] = []

    const connection = attachable((request) => {
      attached.push(request)
    })

    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        offset: 7,
      }),
      { connection },
    )

    // An offset to catch up from is reason enough to hold the composer before a frame has arrived.
    expect(chat.status).toBe('resuming')

    await chat.store.attach()

    expect(attached.map((request) => request.threadId)).toEqual(['conv-1'])
    expect(attached[0].offset).toBe(7)
  })

  // A run nobody can follow must not leave the composer disabled forever.
  it('lets go of resuming when the transport cannot catch up', async () => {
    const { connection } = transport()

    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        offset: 0,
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
  it('lets a payload that names no offset be typed as one', () => {
    const legacy: ChatPayload = {
      threadId: null,
      endpoint: '/chat',
      messages: [],
      transcriptPath: null,
      capabilities: {},
    }

    expect(legacy.offset).toBeUndefined()
  })
})

describe('sync', () => {
  it('picks up a turn another tab sent and follows it while it is live, without holding the composer', async () => {
    const attached: ChatAttachRequest[] = []
    const seen: string[] = []

    const connection = attachable((request) => {
      attached.push(request)

      if (attached.length === 1) {
        request.onUpToDate?.({ offset: 2, live: false })

        return
      }

      seen.push(chat.status)

      emitFrames(
        request,
        [
          { type: 'TEXT_MESSAGE_START', messageId: 'user-row', role: 'user' },
          { type: 'TEXT_MESSAGE_CONTENT', messageId: 'user-row', delta: 'From the other tab' },
          { type: 'TEXT_MESSAGE_END', messageId: 'user-row' },
          { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-2' },
        ],
        3,
      )
      request.onUpToDate?.({ offset: 6, live: true })

      seen.push(chat.status)

      emitFrames(
        request,
        [
          { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-2', delta: 'Hi' },
          { type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-2' },
        ],
        7,
      )
      request.onUpToDate?.({ offset: 8, live: false })
    })

    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 2 }), { connection })

    await chat.store.attach()
    await settle()

    expect(chat.status).toBe('ready')

    await chat.store.sync()
    await settle()

    expect(attached.map((request) => request.offset)).toEqual([2, 2])
    expect(seen).toEqual(['ready', 'streaming'])
    expect(chat.status).toBe('ready')
    expect(chat.messages.map((message) => [message.role, message.content])).toEqual([
      ['user', 'From the other tab'],
      ['assistant', 'Hi'],
    ])
    expect(chat.store.getState().session).toEqual({ threadId: 'conv-1', offset: 8 })
  })

  it('does not open a second read while one is in flight', async () => {
    const reading = deferred()
    const attached: ChatAttachRequest[] = []

    const connection = attachable(async (request) => {
      attached.push(request)
      request.onUpToDate?.({ offset: 2, live: true })

      await reading.promise
    })

    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 2 }), { connection })

    await chat.store.sync()
    await chat.store.sync()

    expect(attached).toHaveLength(1)

    reading.resolve()
  })

  it('reads nothing without a thread to read', async () => {
    const attached: ChatAttachRequest[] = []

    const connection = attachable((request) => {
      attached.push(request)
    })

    const chat = chatWith(sourceRef(), { connection })

    await chat.store.sync()

    expect(attached).toEqual([])
    expect(chat.status).toBe('ready')
  })
})

/* -------------------------------------------------------------------------- */
/* The transcript                                                              */
/* -------------------------------------------------------------------------- */

describe('the transcript', () => {
  it('renders an older page Inertia merged into the paged transcript above the newest', () => {
    const source = sourceRef({
      transcriptPath: 'chat.messages',
      messages: { data: [payloadMessage({ id: 'newest' }), payloadMessage({ id: 'newer' })] },
    })
    const chat = chatWith(source)
    const newest = chat.messages[1]

    source.current = {
      ...source.current,
      messages: {
        data: [
          payloadMessage({ id: 'newest' }),
          payloadMessage({ id: 'newer' }),
          payloadMessage({ id: 'older' }),
          payloadMessage({ id: 'oldest' }),
        ],
      },
    }

    expect(chat.messages.map((message) => message.id)).toEqual(['oldest', 'older', 'newer', 'newest'])
    expect(chat.messages[3]).toEqual(newest)
  })

  it('renders a message a page merged in twice only once', () => {
    const chat = chatWith(
      sourceRef({
        messages: {
          data: [payloadMessage({ id: 'newest' }), payloadMessage({ id: 'older' }), payloadMessage({ id: 'newest' })],
        },
      }),
    )

    expect(chat.messages.map((message) => message.id)).toEqual(['older', 'newest'])
  })

  it('keeps the turn this browser streamed below an older page merged in', async () => {
    const { connection, next } = transport()

    next((emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })
      emit({ type: 'TEXT_MESSAGE_START', messageId: 'm-1', role: 'assistant' })
      emit({ type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: 'Live answer.' })
      emit({ type: 'TEXT_MESSAGE_END', messageId: 'm-1' })
      emit({
        type: 'RUN_FINISHED',
        threadId: 'conv-1',
        runId: 'run-1',
        messageId: 'stored-answer',
        userMessageId: 'stored-prompt',
      })
    })

    const source = sourceRef({
      threadId: 'conv-1',
      transcriptPath: 'chat.messages',
      messages: { data: [payloadMessage({ id: 'newest' })] },
    })
    const chat = chatWith(source, { connection })

    await chat.send('Live prompt')

    source.current = {
      ...source.current,
      messages: { data: [payloadMessage({ id: 'newest' }), payloadMessage({ id: 'older', role: 'user' })] },
    }

    expect(chat.messages.map((message) => message.id)).toEqual(['older', 'newest', 'stored-prompt', 'stored-answer'])
    expect(chat.messages[3].content).toBe('Live answer.')
  })

  it('keeps the answer on a paused message while an older page merges in', async () => {
    const { connection, next } = transport()

    next(resumes({ messageId: 'stored-1' }))

    const source = sourceRef({
      threadId: 'conv-1',
      transcriptPath: 'chat.messages',
      messages: { data: [{ ...pausedPayloadMessage(), content: '' }] },
      interrupts: [saveNoteInterrupt],
    })
    const chat = chatWith(source, { connection })

    await chat.approve('call-1')

    source.current = {
      ...source.current,
      messages: {
        data: [
          { ...pausedPayloadMessage(), content: '' },
          payloadMessage({ id: 'older', role: 'user', content: 'Hi' }),
        ],
      },
    }

    expect(transcriptOf(chat.messages)).toEqual([
      ['user', 'Hi'],
      ['assistant', 'Saved!'],
    ])
    expect(chat.messages[1].toolCalls).toEqual([
      expect.objectContaining({ id: 'call-1', result: 'Saved notes.txt.', state: 'complete' }),
    ])
  })

  it('keeps the older pages above a snapshot that replaces the newest', async () => {
    const connection = attachable((request) => {
      emitFrames(request, [
        { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-9' },
        {
          type: 'MESSAGES_SNAPSHOT',
          messages: [payloadMessage({ id: 'newer' }), payloadMessage({ id: 'newest' })],
        },
        { type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-9' },
      ])
    })

    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        offset: 0,
        transcriptPath: 'chat.messages',
        messages: { data: [payloadMessage({ id: 'newer' }), payloadMessage({ id: 'older' })] },
      }),
      { connection },
    )

    await chat.store.attach()

    expect(chat.messages.map((message) => message.id)).toEqual(['older', 'newer', 'newest'])
  })

  it('drops the older pages under a snapshot they never meet', async () => {
    const connection = attachable((request) => {
      emitFrames(request, [
        { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-9' },
        { type: 'MESSAGES_SNAPSHOT', messages: [payloadMessage({ id: 'much-newer' })] },
        { type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-9' },
      ])
    })

    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        offset: 0,
        transcriptPath: 'chat.messages',
        messages: { data: [payloadMessage({ id: 'older' })] },
      }),
      { connection },
    )

    await chat.store.attach()

    expect(chat.messages.map((message) => message.id)).toEqual(['much-newer'])
  })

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

  it('renders a stored answer’s web search, citations and usage the way they streamed', async () => {
    const search = {
      provider: 'anthropic',
      itemId: 'srvtoolu_1',
      type: 'server_tool_use',
      data: {},
      status: 'completed',
    }
    const results = { ...search, type: 'web_search_tool_result', status: 'result_received' }
    const docs = { url: 'https://laravel.com/docs/13.x', title: 'Laravel 13' }
    const news = { url: 'https://laravel-news.com' }
    const usage = {
      provider: 'anthropic',
      model: 'claude-opus-5-5',
      inputTokens: 120,
      outputTokens: 30,
      totalTokens: 150,
    }
    const { connection, next } = transport()

    next((emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })
      emit({ type: 'STEP_STARTED', stepName: '1' })
      emit({ type: 'CUSTOM', name: 'provider-tool', value: search })
      emit({ type: 'CUSTOM', name: 'provider-tool', value: results })
      emit({ type: 'TEXT_MESSAGE_CONTENT', messageId: 'text-1', delta: 'Laravel 13 is out.' })
      emit({ type: 'CUSTOM', name: 'citation', value: docs })
      emit({ type: 'CUSTOM', name: 'citation', value: news })
      emit({ type: 'CUSTOM', name: 'citation', value: docs })
      emit({ type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-1', usage: [usage] })
    })

    const live = chatWith(sourceRef(), { connection })

    await live.send('What is new?')

    const reloaded = chatWith(
      sourceRef({
        messages: [
          payloadMessage({
            content: 'Laravel 13 is out.',
            usage,
            parts: [
              { type: 'custom', name: 'provider-tool', value: search },
              { type: 'custom', name: 'provider-tool', value: results },
              { type: 'text', text: 'Laravel 13 is out.' },
              { type: 'custom', name: 'citation', value: docs },
              { type: 'custom', name: 'citation', value: news },
              { type: 'custom', name: 'citation', value: docs },
            ],
          }),
        ],
      }),
    )

    const pick = (message: ChatMessage) => ({
      parts: message.parts,
      citations: message.citations,
      usage: message.usage,
      provider: message.provider,
      model: message.model,
    })

    expect(pick(reloaded.messages[0])).toEqual(pick(live.messages[1]))
    expect(reloaded.messages[0].citations).toEqual([
      { title: 'Laravel 13', url: 'https://laravel.com/docs/13.x' },
      { title: null, url: 'https://laravel-news.com' },
    ])
    expect(reloaded.messages[0].parts.map((part) => part.type)).toEqual([
      'data-provider-tool',
      'data-provider-tool',
      'text',
      'source-url',
      'source-url',
      'source-url',
    ])
    expect(reloaded.messages[0]).toMatchObject({
      provider: 'anthropic',
      model: 'claude-opus-5-5',
      usage: { totalTokens: 150 },
    })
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

/** The run an approval resumes: the paused call's result, then the answer, stored under `messageId`. */
function resumes(finished: { messageId?: string } = {}): Script {
  return (emit) => {
    emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-2' })
    emit({ type: 'TOOL_CALL_RESULT', messageId: 'tool-1', toolCallId: 'call-1', content: 'Saved notes.txt.' })
    emit({ type: 'TEXT_MESSAGE_START', messageId: 'm-2', role: 'assistant' })
    emit({ type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-2', delta: 'Saved!' })
    emit({ type: 'TEXT_MESSAGE_END', messageId: 'm-2' })
    emit({ type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-2', ...finished })
  }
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

  /*
   * The resumed run updates the paused row in place and reports it as the answer's id. A page loaded during the
   * pause already renders that row, so the answer that adopted its id used to retire its own turn and vanish
   * behind the stored, paused copy until a reload.
   */
  it('shows the answer on the paused message a page was loaded with, once the resumed run stores it there', async () => {
    const { connection, next } = transport()

    next(resumes({ messageId: 'stored-1' }))

    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        messages: [
          payloadMessage({ id: 'stored-user', role: 'user', content: 'Save it.' }),
          { ...pausedPayloadMessage(), content: '' },
        ],
        interrupts: [saveNoteInterrupt],
      }),
      { connection },
    )

    await chat.approve('call-1')

    const assistants = chat.messages.filter((message) => message.role === 'assistant')

    expect(assistants).toHaveLength(1)
    expect(assistants[0]).toMatchObject({ id: 'stored-1', content: 'Saved!', status: 'complete' })
    expect(assistants[0].toolCalls).toEqual([
      expect.objectContaining({ id: 'call-1', result: 'Saved notes.txt.', state: 'complete' }),
    ])
    expect(assistants[0].parts.map((part) => part.type)).toEqual(['dynamic-tool', 'text'])
  })

  it('lets the transcript’s updated copy of the paused message replace the answer it was shown with', async () => {
    const { connection, next } = transport()

    next(resumes({ messageId: 'stored-1' }))

    const source = sourceRef({
      threadId: 'conv-1',
      messages: [{ ...pausedPayloadMessage(), content: '' }],
      interrupts: [saveNoteInterrupt],
    })
    const chat = chatWith(source, { connection })

    await chat.approve('call-1')

    source.current = {
      ...source.current,
      messages: [payloadMessage({ id: 'stored-1', content: 'Saved!' })],
      interrupts: [],
    }

    expect(transcriptOf(chat.messages)).toEqual([['assistant', 'Saved!']])
  })

  it('keeps the answer apart from a pause this page streamed itself', async () => {
    const { connection, next } = transport()

    next(pauses)
    next(resumes({ messageId: 'stored-1' }))

    const chat = chatWith(sourceRef(), { connection })

    await chat.send('Save a note')
    await chat.approve('call-1')

    const assistants = chat.messages.filter((message) => message.role === 'assistant')

    expect(assistants.map((message) => message.toolCalls.map((call) => call.state))).toEqual([['complete'], []])
    expect(assistants[1]).toMatchObject({ id: 'stored-1', content: 'Saved!' })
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

  it('offers no retry for decisions the thread has moved past', async () => {
    const { connection, next } = transport()

    next(pauses)
    next(() => {
      throw new ChatRequestError('Stale decision.', 409, {}, [], '', 'approval_mismatch')
    })

    const chat = chatWith(sourceRef({ capabilities: { retry: true } }), { connection })

    await chat.send('Save a note')
    await chat.approve('call-1')

    expect(chat.can.retry).toBe(false)

    chat.clearError()

    expect(chat.can.retry).toBe(false)
  })

  it('offers no retry once a mismatch puts the pending approvals back', async () => {
    const { connection, next } = transport()
    const approvals = [{ id: 'call-1', tool: 'SaveNote', arguments: {}, reason: 'Still waiting.' }]

    next(pauses)
    next(() => {
      throw new ChatRequestError('Stale decision.', 409, {}, approvals, '', 'approval_mismatch')
    })

    const chat = chatWith(sourceRef({ capabilities: { retry: true } }), { connection })

    await chat.send('Save a note')
    await chat.approve('call-1')

    expect(chat.pendingApprovals).toHaveLength(1)
    expect(chat.can.retry).toBe(false)
  })

  /*
   * Another tab answered first. The server has nothing pending, so the call is settled by reading how that tab's
   * run answered it rather than left resuming until a reload.
   */
  it('settles a call another tab already answered from the thread’s stream', async () => {
    const server = threadServer()
    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        offset: 10,
        messages: [{ ...pausedPayloadMessage(), content: '' }],
        interrupts: [saveNoteInterrupt],
      }),
      { connection: server.connection },
    )

    await settleAttach(chat.store, server)

    server.refuse(new ChatRequestError('Stale decision.', 409, {}, [], '', 'approval_mismatch'))
    await chat.reject('call-1')
    await settle()

    expect(server.follows.map((request) => request.offset)).toEqual([10, 10])

    const replayed: AgUiEvent[] = []

    resumes({ messageId: 'stored-1' })((event) => replayed.push(event), {} as ChatConnectionRequest)
    server.write(11, replayed)

    expect(chat.messages[0].toolCalls[0]).toMatchObject({ id: 'call-1', state: 'complete', result: 'Saved notes.txt.' })
    expect(chat.messages[0].content).toBe('Saved!')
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
      offset: 9,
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

      request.onEvent({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })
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
    // Still attached: the offset converges on the stream's own end rather than stopping wherever this read was.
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

  it('renders a stopped run as stopped when a later reader replays it', async () => {
    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        offset: 0,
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

  it('fails a turn the connection accepted without a way to read its answer', async () => {
    const errors: Error[] = []
    const onFinish = vi.fn()
    const connection: ChatConnection = async () => ({ threadId: 'conv-1', runId: 'run-1', offset: 0 })

    const chat = chatWith(sourceRef({ capabilities: { retry: true } }), {
      connection,
      onFinish,
      onError: (error) => errors.push(error),
    })

    await chat.send('Hello')

    const reason = 'The chat connection accepted the turn, but has no attach to read its answer with.'

    expect(chat.status).toBe('error')
    expect(chat.error).toBe(reason)
    expect(chat.messages[1]).toMatchObject({ status: 'error', error: reason })
    expect(errors.map((error) => error.message)).toEqual([reason])
    expect(onFinish).not.toHaveBeenCalled()
    expect(chat.store.getState().can.retry).toBe(true)
  })

  it('clears the field errors of an earlier refusal once the thread’s stream fails', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 3 }), { connection: server.connection })

    await settleAttach(chat.store, server)

    server.refuse(new ChatRequestError('Invalid.', 422, { message: ['The message field is required.'] }))
    await chat.send('Hello')

    expect(chat.validationErrors).toEqual({ message: ['The message field is required.'] })

    void chat.store.sync()
    server.fail(new Error('The chat stream broke.'))
    await settle()

    expect(chat.status).toBe('error')
    expect(chat.error).toBe('The chat stream broke.')
    expect(chat.validationErrors).toEqual({})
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
        capabilities: { retry: true },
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
    const chat = chatWith(
      sourceRef({ threadId: 'conv-1', capabilities: { retry: true }, messages: [payloadMessage()] }),
      { connection },
    )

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

    const chat = chatWith(sourceRef({ capabilities: { retry: true } }), { connection })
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

    const chat = chatWith(sourceRef({ capabilities: { retry: true } }), { connection })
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
   * was never history: only the prompt comes back. Replaying the stream puts the stopped answer back under it,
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
        capabilities: { retry: true },
        offset: 0,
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
      stream: false,
      retry: false,
    })
  })

  it('assumes streaming when the server said nothing at all', () => {
    const chat = chatWith(sourceRef())

    expect(chat.can.stream).toBe(true)
    expect(chat.can.approve).toBe(false)
  })

  /*
   * A handler or command bot stores the prompt before it answers, so a replay of it is refused as
   * a duplicate. The server only offers the capability where a retry can land.
   */
  it('offers a retry only where the server supports one', () => {
    const unanswered = [payloadMessage({ id: 'stored-user', role: 'user', content: 'Unanswered' })]

    expect(chatWith(sourceRef({ threadId: 'conv-1', messages: unanswered })).can.retry).toBe(false)
    expect(chatWith(sourceRef({ threadId: 'conv-1', messages: unanswered, capabilities: {} })).can.retry).toBe(false)
    expect(
      chatWith(sourceRef({ threadId: 'conv-1', messages: unanswered, capabilities: { retry: true } })).can.retry,
    ).toBe(true)
  })

  it('builds infinite scroll props only for a paged transcript', () => {
    expect(chatWith(sourceRef()).infiniteScrollProps).toBeNull()

    expect(chatWith(sourceRef({ transcriptPath: 'chat.messages' })).infiniteScrollProps).toEqual({
      data: 'chat.messages',
      reverse: true,
      buffer: 250,
      preserveUrl: true,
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
/* The thread follower                                                         */
/* -------------------------------------------------------------------------- */

/**
 * The thread-stream transport as the server drives it: a send is answered with the turn it was accepted as (or
 * refused), and a follow is open until the server says nothing on the thread is live, the follow fails, or the
 * store aborts it, after which the thread is idle until the store follows it again.
 */
function threadServer() {
  const sent: ChatConnectionRequest[] = []
  const follows: ChatAttachRequest[] = []
  const cancelled: ChatRunRef[] = []
  const replies: (() => Promise<ChatAcceptedTurn>)[] = []
  let follow: { state: 'idle' } | { state: 'open'; request: ChatAttachRequest; end: (error?: unknown) => void } = {
    state: 'idle',
  }
  let runs = 0

  const connection: ChatConnection = async (request) => {
    sent.push(request)

    const reply = replies.shift()

    if (reply === undefined) {
      runs += 1

      return { threadId: 'conv-1', runId: `run-${runs}`, offset: 0 }
    }

    // A send the store abandons is cut off, the way an aborted fetch is.
    return Promise.race([
      reply(),
      new Promise<never>((_resolve, reject) => {
        request.signal.addEventListener('abort', () => reject(request.signal.reason), { once: true })
      }),
    ])
  }

  connection.attach = (request) => {
    follows.push(request)

    return new Promise((resolve, reject) => {
      const end = (error?: unknown): void => {
        if (follow.state === 'open' && follow.request === request) {
          follow = { state: 'idle' }
        }

        if (error === undefined) {
          resolve()
        } else {
          reject(error)
        }
      }

      follow = { state: 'open', request, end }
      request.signal.addEventListener('abort', () => end(request.signal.reason), { once: true })
    })
  }

  connection.cancel = async (run) => {
    cancelled.push(run)
  }

  const open = () => {
    if (follow.state !== 'open') {
      throw new Error('Nothing is following the thread.')
    }

    return follow
  }

  return {
    connection,
    sent,
    follows,
    cancelled,
    /** Answer the next send with the turn it was accepted as. */
    accept: (turn: ChatAcceptedTurn) => replies.push(async () => turn),
    /** Answer the next send once the test lets it, with the turn it was accepted as. */
    acceptLater: (turn: ChatAcceptedTurn) => {
      const held = deferred()

      replies.push(async () => {
        await held.promise

        return turn
      })

      return held.resolve
    },
    /** Refuse the next send. */
    refuse: (error: Error) =>
      replies.push(async () => {
        throw error
      }),
    /** Write events to the thread, numbered from `first`. */
    write: (first: number, events: AgUiEvent[]) => emitFrames(open().request, events, first),
    /** Fail the follow, the way a read that keeps failing gives up. */
    fail: (error: Error) => open().end(error),
    /** Tell the follow where it caught up to, which ends it where nothing on the thread is live. */
    upToDate: (offset: number, live = false) => {
      const current = open()

      current.request.onUpToDate?.({ offset, live })

      if (!live) {
        current.end()
      }
    },
    /** Determine if a follow is open. */
    following: () => follow.state === 'open',
    follower: () => open().request,
  }
}

/** A run as the thread's stream carries it: the prompt it was sent with, its answer, and its end. */
function turnEvents(runId: string, prompt: { id: string; clientId?: string; text: string }, answer: string) {
  const start: AgUiEvent =
    prompt.clientId === undefined
      ? { type: 'TEXT_MESSAGE_START', messageId: prompt.id, role: 'user' }
      : { type: 'TEXT_MESSAGE_START', messageId: prompt.id, role: 'user', clientMessageId: prompt.clientId }

  return {
    prompt: [
      start,
      { type: 'TEXT_MESSAGE_CONTENT', messageId: prompt.id, delta: prompt.text },
      { type: 'TEXT_MESSAGE_END', messageId: prompt.id },
    ] as AgUiEvent[],
    answer: [
      { type: 'RUN_STARTED', threadId: 'conv-1', runId },
      { type: 'TEXT_MESSAGE_CONTENT', messageId: `${runId}-answer`, delta: answer },
    ] as AgUiEvent[],
    finished: { type: 'RUN_FINISHED', threadId: 'conv-1', runId } as AgUiEvent,
  }
}

/** The role and text of every message, which is what a reader sees. */
function transcriptOf(messages: ChatMessage[]): [string, string][] {
  return messages.map((message) => [message.role, message.content])
}

describe('the thread follower', () => {
  it('follows the thread from the offset the page names, catching up before it settles to ready', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 12 }), { connection: server.connection })

    const caughtUp = chat.store.attach()

    expect(server.follows.map((request) => [request.threadId, request.offset])).toEqual([['conv-1', 12]])
    expect(chat.status).toBe('resuming')

    // Past a gap the stream no longer holds, which moves the session all the same.
    server.upToDate(14)
    await caughtUp

    expect(chat.status).toBe('ready')
    expect(chat.store.getState().session).toEqual({ threadId: 'conv-1', offset: 14 })
  })

  it('stops following once nothing is live, and picks the thread up again from where it read to', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 3 }), { connection: server.connection })

    await settleAttach(chat.store, server, 6)

    expect(server.following()).toBe(false)
    expect(chat.status).toBe('ready')

    const caughtUp = chat.store.sync()

    expect(server.follows.map((request) => [request.threadId, request.offset])).toEqual([
      ['conv-1', 3],
      ['conv-1', 6],
    ])

    server.upToDate(6)
    await caughtUp

    expect(server.following()).toBe(false)
  })

  it('shows another tab’s turn live, without this browser sending anything', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 3 }), { connection: server.connection })
    const other = turnEvents(
      'run-other',
      { id: 'stored-prompt', clientId: 'other-tab-user-1', text: 'From the other tab' },
      'Live',
    )

    await settleAttach(chat.store, server)
    void chat.store.sync()

    server.write(4, [...other.prompt, ...other.answer])

    expect(chat.status).toBe('streaming')
    expect(chat.store.getState().busy).toBe(true)
    expect(transcriptOf(chat.messages)).toEqual([
      ['user', 'From the other tab'],
      ['assistant', 'Live'],
    ])

    server.write(9, [other.finished])

    expect(chat.status).toBe('ready')
    expect(chat.store.getState().session).toEqual({ threadId: 'conv-1', offset: 9 })
  })

  it('renders its own prompt once when the thread’s stream hands it back', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 3 }), { connection: server.connection })

    await settleAttach(chat.store, server)

    server.accept({ threadId: 'conv-1', runId: 'run-7', offset: 3 })

    const sending = chat.send('Hello')

    await vi.waitFor(() => expect(server.following()).toBe(true))

    const local = chat.messages[0].id
    const own = turnEvents('run-7', { id: 'stored-user', clientId: local, text: 'Hello' }, 'Hi')

    server.write(4, [...own.prompt, ...own.answer, { ...own.finished, userMessageId: 'stored-user' } as AgUiEvent])
    await sending

    expect(transcriptOf(chat.messages)).toEqual([
      ['user', 'Hello'],
      ['assistant', 'Hi'],
    ])
    expect(chat.messages[0].id).toBe('stored-user')
    expect(chat.status).toBe('ready')
    // The catch-up had ended, so the send followed the thread from where its run begins.
    expect(server.follows.map((request) => request.offset)).toEqual([3, 3])
  })

  it('keeps the run that follows its own finish out of its answer, even within the same tick', async () => {
    const server = threadServer()
    const onFinish = vi.fn()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 3 }), { connection: server.connection, onFinish })

    await settleAttach(chat.store, server)

    server.accept({ threadId: 'conv-1', runId: 'run-7', offset: 3 })

    const sending = chat.send('Hello')

    await vi.waitFor(() => expect(server.following()).toBe(true))

    const own = turnEvents('run-7', { id: 'stored-user', clientId: chat.messages[0].id, text: 'Hello' }, 'Hi')
    const next = turnEvents('run-8', { id: 'other-user', text: 'Queued elsewhere' }, 'Theirs')

    server.write(4, [...own.prompt, ...own.answer, own.finished, ...next.prompt, ...next.answer])
    await sending

    expect(transcriptOf(chat.messages)).toEqual([
      ['user', 'Hello'],
      ['assistant', 'Hi'],
      ['user', 'Queued elsewhere'],
      ['assistant', 'Theirs'],
    ])
    expect(onFinish).toHaveBeenCalledWith(expect.objectContaining({ content: 'Hi' }))
    expect(chat.status).toBe('streaming')

    await chat.cancel()

    expect(server.cancelled).toEqual([{ threadId: 'conv-1', runId: 'run-8' }])
  })

  it('holds what the stream delivers while its send waits to be accepted, then sorts it by run', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 0 }), { connection: server.connection })

    await settleAttach(chat.store, server)
    void chat.store.sync()

    const accept = server.acceptLater({ threadId: 'conv-1', runId: 'run-2', offset: 3 })
    const sending = chat.send('Mine')

    await settle()

    const local = chat.messages[0].id
    const before = turnEvents('run-1', { id: 'p-1', text: 'Earlier' }, 'Earlier answer')
    const own = turnEvents('run-2', { id: 'p-2', clientId: local, text: 'Mine' }, 'My answer')

    // The other run ends at 2 and this turn's prompt lands at 4, all before the send's answer arrives.
    server.write(1, [before.answer[1], before.finished])
    server.write(4, own.prompt)

    expect(transcriptOf(chat.messages)).toEqual([
      ['user', 'Mine'],
      ['assistant', ''],
    ])

    accept()
    await settle()
    await settle()

    server.write(7, [own.answer[1], own.finished])
    await sending

    expect(transcriptOf(chat.messages)).toEqual([
      ['assistant', 'Earlier answer'],
      ['user', 'Mine'],
      ['assistant', 'My answer'],
    ])
  })

  it('applies what it held in the order it arrived, even from a read that ended while it waited', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 0 }), { connection: server.connection })

    await settleAttach(chat.store, server)
    void chat.store.sync()

    const accept = server.acceptLater({ threadId: 'conv-1', runId: 'run-mine', offset: 3 })
    const sending = chat.send('Mine')

    await settle()

    // Another tab's run, which the server then calls over without a frame of its own, all before the send's answer.
    server.write(1, [
      { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-other' },
      { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-other', delta: 'Theirs' },
    ])
    server.upToDate(2)

    accept()
    await vi.waitFor(() => expect(server.following()).toBe(true))

    expect(server.follows.map((request) => request.offset)).toEqual([0, 0, 2])

    server.write(4, [
      { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-mine', delta: 'Ours' },
      { type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-mine' },
    ])
    await sending

    expect(transcriptOf(chat.messages)).toEqual([
      ['assistant', 'Theirs'],
      ['user', 'Mine'],
      ['assistant', 'Ours'],
    ])

    // The other run settled where the stream said it had, so nothing of it is left to stop.
    await chat.cancel()

    expect(server.cancelled).toEqual([])
  })

  it('never renders what it held for a thread the page has switched away from', async () => {
    vi.stubGlobal('window', {})

    const server = threadServer()
    const source = sourceRef({ threadId: 'conv-1', offset: 0 })
    const chat = chatWith(source, { connection: server.connection })

    chat.store.mount()
    server.upToDate(0)
    await settle()
    void chat.store.sync()

    server.acceptLater({ threadId: 'conv-1', runId: 'run-mine', offset: 3 })

    const sending = chat.send('Mine')

    await settle()

    server.write(1, [
      { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-other' },
      { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-other', delta: 'Held' },
    ])

    source.current = { endpoint: '/chat', threadId: 'conv-2', offset: 8 }
    chat.syncSource()
    await sending

    server.write(9, [
      { type: 'RUN_STARTED', threadId: 'conv-2', runId: 'run-two' },
      { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-two', delta: 'Fresh' },
      { type: 'RUN_FINISHED', threadId: 'conv-2', runId: 'run-two' },
    ])

    expect(server.follows.at(-1)).toMatchObject({ threadId: 'conv-2', offset: 8 })
    expect(transcriptOf(chat.messages)).toEqual([['assistant', 'Fresh']])
    expect(chat.status).toBe('ready')

    vi.unstubAllGlobals()
  })

  it('starts following a new thread from where the turn that created it begins', async () => {
    const server = threadServer()
    const sessions: (ChatSession | null)[] = []
    const chat = chatWith(sourceRef(), {
      connection: server.connection,
      onSessionChange: (session) => sessions.push(session),
    })

    server.accept({ threadId: 'conv-new', runId: 'run-1', offset: 0 })

    const sending = chat.send('Hello')

    await vi.waitFor(() => expect(server.follows).toHaveLength(1))

    expect(server.follows[0]).toMatchObject({ threadId: 'conv-new', offset: 0 })
    expect(chat.threadId).toBe('conv-new')

    server.write(1, [{ type: 'RUN_FINISHED', threadId: 'conv-new', runId: 'run-1' }])
    await sending

    expect(sessions).toEqual([
      { threadId: 'conv-new', offset: 0 },
      { threadId: 'conv-new', offset: 1 },
    ])
  })

  it('stops its own run by the id the server accepted it as, before the stream has said anything', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 0 }), { connection: server.connection })

    await settleAttach(chat.store, server)

    server.accept({ threadId: 'conv-1', runId: 'run-7', offset: 0 })

    const sending = chat.send('Hello')

    await settle()
    await chat.cancel()

    expect(server.cancelled).toEqual([{ threadId: 'conv-1', runId: 'run-7' }])
    expect(chat.status).toBe('submitted')

    // The stop converges when the stream says so, not when the request returned.
    server.write(1, [
      { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: 'Half' },
      { type: 'RUN_CANCELLED', threadId: 'conv-1', runId: 'run-7' },
    ])
    await sending

    expect(chat.status).toBe('ready')
    expect(chat.messages[1]).toMatchObject({ content: 'Half', status: 'cancelled' })
  })

  it('stops a send it waited on by the id the server accepted it as, and settles once the stream says so', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 0 }), { connection: server.connection })

    await settleAttach(chat.store, server)

    const accept = server.acceptLater({ threadId: 'conv-1', runId: 'run-7', offset: 0 })
    const sending = chat.send('Hello')
    const stopping = chat.cancel()

    await settle()

    expect(server.cancelled).toEqual([])

    accept()
    await stopping

    // Accepted, stopped, and still waiting on a stream that has not said a word about the run.
    expect(server.cancelled).toEqual([{ threadId: 'conv-1', runId: 'run-7' }])
    expect(chat.status).toBe('submitted')

    await vi.waitFor(() => expect(server.following()).toBe(true))

    server.write(1, [{ type: 'RUN_CANCELLED', threadId: 'conv-1', runId: 'run-7' }])
    await sending

    expect(chat.status).toBe('ready')
    expect(chat.messages[1]).toMatchObject({ status: 'cancelled' })
  })

  it('stops another tab’s run by the id its stream named', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 0 }), { connection: server.connection })

    await settleAttach(chat.store, server)
    void chat.store.sync()

    server.write(1, [{ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-other' }])
    await chat.cancel()

    expect(server.cancelled).toEqual([{ threadId: 'conv-1', runId: 'run-other' }])
  })

  it('sends a message typed during another tab’s turn once that turn ends', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 0 }), { connection: server.connection })
    const other = turnEvents('run-other', { id: 'p-1', text: 'Theirs' }, 'Their answer')

    await settleAttach(chat.store, server)
    void chat.store.sync()

    server.write(1, [...other.prompt, ...other.answer])

    expect(await chat.send('Mine')).toBe(true)
    expect(server.sent).toEqual([])
    expect(chat.queued.map((entry) => entry.content)).toEqual(['Mine'])

    server.accept({ threadId: 'conv-1', runId: 'run-2', offset: 6 })
    server.write(6, [other.finished])

    await vi.waitFor(() => expect(server.sent).toHaveLength(1))

    expect(promptIn(server.sent[0])).toBe('Mine')
    expect(transcriptOf(chat.messages)).toEqual([
      ['user', 'Theirs'],
      ['assistant', 'Their answer'],
      ['user', 'Mine'],
      ['assistant', ''],
    ])
  })

  it('waits on a run the server calls live before it has written anything, and sends once it is not', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 5 }), { connection: server.connection })

    void chat.store.attach()
    server.upToDate(5, true)

    expect(chat.status).toBe('streaming')

    await chat.send('Mine')

    expect(server.sent).toEqual([])

    server.upToDate(5, false)

    await vi.waitFor(() => expect(server.sent).toHaveLength(1))
  })

  it('reports a follow that fails with nothing of its own on the wire as the store’s error', async () => {
    const errors: Error[] = []
    const failure = new ChatRequestError('This action is unauthorized.', 403)
    const connection: ChatConnection = async () => {}

    connection.attach = async () => {
      throw failure
    }

    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 0 }), {
      connection,
      onError: (error) => errors.push(error),
    })

    await chat.store.attach()

    expect(chat.status).toBe('error')
    expect(chat.error).toBe('This action is unauthorized.')
    expect(errors).toEqual([failure])
  })

  it('fails the answer of another tab’s run on screen when the follow gives up on it', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 0 }), { connection: server.connection })

    await settleAttach(chat.store, server)
    void chat.store.sync()

    server.write(1, [
      { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-other' },
      { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: 'Half' },
    ])
    server.fail(new ChatStreamStalledError(6))

    await vi.waitFor(() => expect(chat.status).toBe('error'))

    expect(chat.messages[0]).toMatchObject({
      content: 'Half',
      status: 'error',
      error: 'The chat stream stopped responding.',
    })
    expect(chat.errorCode).toBeNull()
  })

  it('settles its turn when a follow ends with nothing more to read', async () => {
    const connection: ChatConnection = async () => ({ threadId: 'conv-1', runId: 'run-1', offset: 0 })

    connection.attach = async (request) => {
      emitFrames(request, [{ type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: 'All of it' }], 1)
    }

    const chat = chatWith(sourceRef({ threadId: 'conv-1' }), { connection })

    await chat.send('Hello')

    expect(chat.status).toBe('ready')
    expect(chat.messages.map((message) => message.content)).toEqual(['Hello', 'All of it'])
  })

  it('fails the turn waiting on the thread’s stream when the follow fails', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 0 }), { connection: server.connection })

    await settleAttach(chat.store, server)

    const sending = chat.send('Hello')

    await vi.waitFor(() => expect(chat.store.getState().session).toEqual({ threadId: 'conv-1', offset: 0 }))

    server.fail(new ChatStreamStalledError(6))
    await sending

    expect(chat.status).toBe('error')
    expect(chat.error).toBe('The chat stream stopped responding.')
    expect(chat.messages[1]).toMatchObject({ status: 'error', error: 'The chat stream stopped responding.' })
  })

  it('stops reading the thread on teardown, leaving the run on it alone', async () => {
    vi.stubGlobal('window', {})

    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 0 }), { connection: server.connection })
    const unmount = chat.store.mount()

    server.write(1, [{ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-other' }])

    expect(chat.status).toBe('streaming')

    unmount()

    expect(server.follows[0].signal.aborted).toBe(true)
    expect(server.cancelled).toEqual([])
    expect(chat.status).toBe('ready')

    vi.unstubAllGlobals()
  })

  it('follows the thread a re-rendered payload switches to, while mounted', async () => {
    vi.stubGlobal('window', {})

    const server = threadServer()
    const source = sourceRef({ threadId: 'conv-1', offset: 0 })
    const chat = chatWith(source, { connection: server.connection })

    chat.store.mount()

    source.current = { endpoint: '/chat', threadId: 'conv-2', offset: 8 }
    chat.syncSource()

    expect(server.follows.map((request) => [request.threadId, request.offset, request.signal.aborted])).toEqual([
      ['conv-1', 0, true],
      ['conv-2', 8, false],
    ])

    vi.unstubAllGlobals()
  })

  it('renders a pruned thread from the snapshot its stream answers with, the pause included', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 2, capabilities: { approvals: true } }), {
      connection: server.connection,
    })

    void chat.store.attach()

    server.write(9, [{ type: 'MESSAGES_SNAPSHOT', messages: [pausedPayloadMessage()] }])
    server.write(9, [
      {
        type: 'RUN_FINISHED',
        threadId: 'conv-1',
        runId: 'snapshot',
        outcome: { type: 'interrupt', interrupts: [saveNoteInterrupt] },
      },
    ])
    server.upToDate(9)

    expect(chat.status).toBe('ready')
    expect(chat.messages.map((message) => [message.id, message.status])).toEqual([['stored-1', 'awaiting_approval']])
    expect(chat.pendingApprovals.map((approval) => approval.id)).toEqual(['call-1'])
    expect(chat.store.getState().session).toEqual({ threadId: 'conv-1', offset: 9 })
  })

  it('moves the session back to a snapshot behind it, so the next read starts from the restarted thread', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 12 }), { connection: server.connection })

    const caughtUp = chat.store.attach()

    server.write(3, [{ type: 'MESSAGES_SNAPSHOT', messages: [] }])

    expect(chat.store.getState().session).toEqual({ threadId: 'conv-1', offset: 3 })

    server.upToDate(3, false)
    await caughtUp

    void chat.store.sync()

    expect(server.follows.map((request) => request.offset)).toEqual([12, 3])
  })

  it('resolves another tab’s replayed approval on the message that paused, in this tab too', async () => {
    const server = threadServer()
    const chat = chatWith(
      sourceRef({
        threadId: 'conv-1',
        offset: 4,
        messages: [pausedPayloadMessage()],
        interrupts: [saveNoteInterrupt],
        capabilities: { approvals: true },
      }),
      { connection: server.connection },
    )

    await settleAttach(chat.store, server, 4)

    expect(chat.pendingApprovals.map((approval) => approval.id)).toEqual(['call-1'])

    void chat.store.sync()
    server.write(5, [
      { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-resume' },
      { type: 'TOOL_CALL_RESULT', messageId: 'tool-1', toolCallId: 'call-1', content: 'Saved.' },
      { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-2', delta: 'Done.' },
      { type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-resume' },
    ])

    expect(chat.pendingApprovals).toEqual([])
    expect(chat.messages[0].toolCalls[0]).toMatchObject({ state: 'complete', result: 'Saved.' })
    expect(chat.messages.map((message) => message.content)).toEqual(['Stored.', 'Done.'])
  })
})

/** Attach and let the catch-up end where the page's offset left it. */
async function settleAttach(
  store: ReturnType<typeof createChat>,
  server: ReturnType<typeof threadServer>,
  offset?: number,
) {
  const caughtUp = store.attach()

  server.upToDate(offset ?? server.follower().offset)

  await caughtUp
}

/* -------------------------------------------------------------------------- */
/* A busy thread                                                               */
/* -------------------------------------------------------------------------- */

describe('a thread another run is answering', () => {
  const busy = new ChatThreadBusyError('conv-1', 'run-other', 3)
  const other = turnEvents('run-other', { id: 'stored-prompt', text: 'Other question' }, 'Other answer')

  it('waits for that run on the thread’s stream, then sends the turn it refused, after that answer', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1' }), { connection: server.connection })

    server.refuse(busy)

    const kept = await chat.send('Mine')

    expect(kept).toBe(true)
    expect(server.follows.map((request) => [request.threadId, request.offset])).toEqual([['conv-1', 3]])
    expect(chat.queued.map((entry) => entry.content)).toEqual(['Mine'])
    expect(chat.status).toBe('streaming')

    server.accept({ threadId: 'conv-1', runId: 'run-mine', offset: 9 })
    server.write(4, [...other.prompt, ...other.answer, other.finished])

    await vi.waitFor(() => expect(server.sent).toHaveLength(2))

    expect(promptIn(server.sent[1])).toBe('Mine')
    expect(transcriptOf(chat.messages)).toEqual([
      ['user', 'Other question'],
      ['assistant', 'Other answer'],
      ['user', 'Mine'],
      ['assistant', ''],
    ])
    expect(chat.error).toBeNull()
  })

  it('prefers the offset it already read the thread to over the one the refusal names', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 1 }), { connection: server.connection })

    await settleAttach(chat.store, server)

    server.refuse(busy)
    await chat.send('Mine')

    expect(server.follows.map((request) => request.offset)).toEqual([1, 1])
  })

  it('sends right away where the run settled before the refusal arrived', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 3 }), { connection: server.connection })

    await settleAttach(chat.store, server)
    void chat.store.sync()

    server.write(4, [...other.prompt, ...other.answer, other.finished])
    server.refuse(busy)
    await chat.send('Mine')

    await vi.waitFor(() => expect(server.sent).toHaveLength(2))

    expect(promptIn(server.sent[1])).toBe('Mine')
  })

  it('drops the refused turn under drop, and says so', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1', capabilities: { retry: true } }), {
      connection: server.connection,
      queue: 'drop',
    })

    server.refuse(busy)

    expect(await chat.send('Mine')).toBe(false)

    server.write(4, [...other.prompt, ...other.answer, other.finished])

    expect(chat.status).toBe('ready')
    expect(server.sent).toHaveLength(1)
    expect(chat.messages.map((message) => message.content)).toEqual(['Other question', 'Other answer'])
    expect(chat.can.retry).toBe(false)
  })

  it('stops that run first under interrupt, then sends the turn', async () => {
    const server = threadServer()
    const chat = chatWith(sourceRef({ threadId: 'conv-1' }), { connection: server.connection, queue: 'interrupt' })

    server.refuse(busy)
    await chat.send('Mine')

    expect(server.cancelled).toEqual([{ threadId: 'conv-1', runId: 'run-other' }])

    server.write(4, [{ type: 'RUN_CANCELLED', threadId: 'conv-1', runId: 'run-other' }])

    await vi.waitFor(() => expect(server.sent).toHaveLength(2))

    expect(promptIn(server.sent[1])).toBe('Mine')
  })

  /*
   * A connection written by hand refuses a turn the same way the shipped one does, which takes
   * the error classes the package exports rather than ones it keeps to itself.
   */
  it('rejoins the thread for a custom connection that refuses with the exported error', async () => {
    const followed: ChatAttachRequest[] = []

    const connection: ChatConnection = async () => {
      throw new converse.ChatThreadBusyError('conv-1', 'run-other', 3)
    }

    connection.attach = (request) => {
      followed.push(request)

      return new Promise((resolve) => request.signal.addEventListener('abort', () => resolve(), { once: true }))
    }

    const chat = chatWith(sourceRef({ threadId: 'conv-1' }), { connection })

    expect(await chat.send('Mine')).toBe(true)
    expect(chat.status).toBe('streaming')
    expect(chat.error).toBeNull()
    expect(chat.queued.map((entry) => entry.content)).toEqual(['Mine'])
    expect(followed.map((request) => [request.threadId, request.offset])).toEqual([['conv-1', 3]])
    expect(new converse.ChatStreamStalledError(3)).toBeInstanceOf(ChatStreamStalledError)

    chat.store.detach()
  })

  it('fails the turn where the transport cannot follow the thread', async () => {
    const connection: ChatConnection = async () => {
      throw busy
    }

    const chat = chatWith(sourceRef({ threadId: 'conv-1' }), { connection })

    expect(await chat.send('Mine')).toBe(true)
    expect(chat.status).toBe('error')
    expect(chat.error).toBe('The chat thread is already answering another turn.')
  })
})

describe('an approval answered while another run holds the thread', () => {
  const busy = new ChatThreadBusyError('conv-1', 'run-other', 3)
  const other = turnEvents('run-other', { id: 'stored-prompt', text: 'Other question' }, 'Other answer')

  function pausedSource(): Payload {
    return sourceRef({
      threadId: 'conv-1',
      messages: [pausedPayloadMessage()],
      interrupts: [saveNoteInterrupt],
      capabilities: { approvals: true },
    })
  }

  it('waits for that run, then sends the reply it refused', async () => {
    const server = threadServer()
    const chat = chatWith(pausedSource(), { connection: server.connection })

    server.refuse(busy)
    await chat.approve('call-1')

    expect(chat.status).toBe('streaming')
    expect(chat.pendingApprovals).toEqual([])
    expect(chat.queued).toEqual([])

    server.accept({ threadId: 'conv-1', runId: 'run-mine', offset: 9 })
    server.write(4, [...other.prompt, ...other.answer, other.finished])

    await vi.waitFor(() => expect(server.sent).toHaveLength(2))

    expect(server.sent[1].body.resume).toEqual([
      { interruptId: 'call-1', status: 'resolved', payload: { approved: true } },
    ])
    expect(chat.error).toBeNull()
  })

  it('puts the approvals back under drop, so they can be answered again', async () => {
    const server = threadServer()
    const chat = chatWith(pausedSource(), { connection: server.connection, queue: 'drop' })

    server.refuse(busy)
    await chat.approve('call-1')

    server.write(4, [...other.prompt, ...other.answer, other.finished])

    expect(chat.status).toBe('ready')
    expect(server.sent).toHaveLength(1)
    expect(chat.pendingApprovals.map((approval) => approval.id)).toEqual(['call-1'])
    expect(chat.messages[0].status).toBe('awaiting_approval')
  })

  it('lets the run that held the thread resolve the approvals it put back', async () => {
    const server = threadServer()
    const chat = chatWith(pausedSource(), { connection: server.connection, queue: 'drop' })

    server.refuse(busy)
    await chat.approve('call-1')

    server.write(4, [
      { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-other' },
      { type: 'TOOL_CALL_RESULT', messageId: 'tool-1', toolCallId: 'call-1', content: 'Saved.' },
      { type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-other' },
    ])

    expect(chat.pendingApprovals).toEqual([])
    expect(chat.messages[0].toolCalls[0]).toMatchObject({ state: 'complete', result: 'Saved.' })
  })

  it('puts the approvals back where the transport cannot follow the thread', async () => {
    const connection: ChatConnection = async () => {
      throw busy
    }

    const chat = chatWith(pausedSource(), { connection })

    await chat.approve('call-1')

    expect(chat.status).toBe('error')
    expect(chat.pendingApprovals.map((approval) => approval.id)).toEqual(['call-1'])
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

  it('reads the behavior afresh each time a message arrives busy', async () => {
    const { connection, next, requests } = transport()
    const held = deferred()
    let queue: ChatQueue = 'drop'

    next(async () => {
      await held.promise
    })

    const chat = chatWith(sourceRef(), { connection, queue: () => queue })
    const running = chat.send('First')

    await settle()

    expect(await chat.send('Second')).toBe(false)

    queue = 'queue'

    expect(await chat.send('Third')).toBe(true)
    expect(chat.queued.map((entry) => entry.content)).toEqual(['Third'])

    held.resolve()
    await running
    await vi.waitFor(() => expect(requests.map(promptIn)).toEqual(['First', 'Third']))
  })

  it('stops the live run on the server under interrupt, then sends', async () => {
    const { connection, next, requests } = transport()
    const cancelled: ChatRunRef[] = []
    const stopped = deferred()

    connection.cancel = async (run) => {
      cancelled.push(run)
      stopped.resolve()
    }

    next(async (emit) => {
      emit({ type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' })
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
  it('follows the thread from the offset the page named, and stops reading it on teardown', async () => {
    vi.stubGlobal('window', {})

    const held = deferred()
    const attached: ChatAttachRequest[] = []
    const connection = attachable(async (request) => {
      attached.push(request)

      await held.promise
    })

    const chat = chatWith(sourceRef({ threadId: 'conv-1', offset: 3 }), {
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

  it('reads nothing where the page named no offset, or on the server', async () => {
    const connection = attachable(() => {
      throw new Error('Nothing should have been read.')
    })

    const named = chatWith(sourceRef({ threadId: 'conv-1', offset: 3 }), {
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

  it('replays a handler run once, leaving out the sends the page already carries', async () => {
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
        offset: 0,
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
