import { ChatRequestError, ChatThreadBusyError } from './errors'
import { createUserMessage, StreamedMessage } from './message'
import { runAgentInput, type TurnFields } from './runAgentInput'
import { SessionTracker } from './session'
import { pausedMessage, Transcript, type LiveTurn } from './transcript'
import type {
  AgUiEvent,
  ApprovalDecision,
  ChatAbilities,
  ChatAttachment,
  ChatConnection,
  ChatMessage,
  ChatQueue,
  ChatQueuedMessage,
  ChatRunRef,
  ChatSource,
  ChatSession,
  ChatStatus,
  ChatStreamFrame,
  InfiniteScrollProps,
  MessagesSnapshotEvent,
  PendingApproval,
  RunErrorEvent,
  RunFinishedEvent,
} from './types'

/**
 * The state a chat renders from.
 */
export type ChatState = {
  messages: ChatMessage[]
  threadId: string | null
  session: ChatSession | null
  status: ChatStatus
  streaming: boolean
  // Streaming or catching up, either of which queues the next message.
  busy: boolean
  error: string | null
  errorCode: string | null
  validationErrors: Record<string, string[]>
  pendingApprovals: PendingApproval[]
  queued: ChatQueuedMessage[]
  can: ChatAbilities
  infiniteScrollProps: InfiniteScrollProps | null
}

/**
 * The configuration a chat store is created with.
 */
export type ChatStoreConfig = {
  source: () => ChatSource
  connection: ChatConnection
  history?: () => ChatMessage[] | undefined
  attachments?: () => ChatAttachment[] | undefined
  queue?: ChatQueue
  scope?: string
  onEvent?: (event: AgUiEvent) => void
  onFinish?: (message: ChatMessage) => void
  onError?: (error: Error) => void
  onSessionChange?: (session: ChatSession | null) => void
}

/**
 * The chat store, as a framework adapter consumes it.
 */
export type ChatStore = {
  getState: () => ChatState
  subscribe: (listener: () => void) => () => void
  syncSource: () => void
  mount: () => () => void
  send: (message: string) => Promise<boolean>
  respond: (decisions: Record<string, ApprovalDecision>) => Promise<void>
  approve: (toolCallId: string) => Promise<void>
  reject: (toolCallId: string) => Promise<void>
  retry: () => Promise<void>
  attach: () => Promise<void>
  cancel: () => Promise<void>
  detach: () => void
  clearError: () => void
  reset: () => void
}

/**
 * A turn waiting for the run on the wire to finish.
 */
type QueuedMessage = {
  content: string
  turn: LiveTurn
  fields: Extract<TurnFields, { message: string }>
}

/**
 * A thread to catch up on, with no turn to send.
 */
type ThreadRead = {
  threadId: string
  attach: NonNullable<ChatConnection['attach']>
}

/**
 * The options one run is started with.
 */
type RunOptions = {
  respondingTo?: string
  resolving?: string[]
}

/**
 * The run a retry replays.
 */
type Run = {
  fields: TurnFields
  turn: LiveTurn
  options: RunOptions
}

/**
 * The run on the wire, as the event handler needs to see it.
 */
type ActiveRun = {
  turn: LiveTurn
  controller: AbortController
  answer: StreamedMessage
  resolving: Set<string>
  snapshot: boolean
  prompts: Map<string, ChatMessage | null>
  storedReplies: Set<string>
  session: ChatSession | null
  waiting: (() => void)[]
}

/**
 * The frames that arrive many times per answer, rather than once per run.
 */
const TOKEN_DELTAS = ['TEXT_MESSAGE_CONTENT', 'REASONING_MESSAGE_CONTENT', 'TOOL_CALL_ARGS']

/**
 * Determine if the event is one of the streamed token deltas.
 */
function isTokenDelta(event: AgUiEvent): boolean {
  return TOKEN_DELTAS.includes(event.type)
}

/**
 * How far above the transcript the next page of messages is fetched.
 */
const SCROLL_BUFFER = 250

/**
 * The chat state machine, with no framework in it.
 */
export class ChatEngine implements ChatStore {
  protected listeners = new Set<() => void>()

  protected status: ChatStatus = 'ready'

  protected error: string | null = null

  protected errorCode: string | null = null

  protected validationErrors: Record<string, string[]> = {}

  protected revision = 0

  protected active: ActiveRun | null = null

  protected notifying = false

  protected snapshot: ChatState | null = null

  protected snapshotKey: unknown[] = []

  protected serverThreadId: string | null

  protected session: SessionTracker

  protected threadId: string | null

  protected transcript: Transcript

  protected pending: QueuedMessage[] = []

  protected lastRun: Run | null = null

  protected sequence = 0

  protected cancelling: { runId: string; request: Promise<void> } | null = null

  /**
   * Create a new chat store.
   */
  constructor(protected config: ChatStoreConfig) {
    this.transcript = new Transcript(config)
    this.serverThreadId = config.source().threadId ?? null

    this.session = new SessionTracker(config.source().resume, (session) => config.onSessionChange?.(session))

    const session = this.session.current()

    this.threadId = session?.threadId ?? this.serverThreadId
    this.status = session === null ? 'ready' : 'resuming'

    // An adapter is free to pull a single callable out of the store, so the methods keep their receiver.
    this.getState = this.getState.bind(this)
    this.subscribe = this.subscribe.bind(this)
    this.syncSource = this.syncSource.bind(this)
    this.mount = this.mount.bind(this)
    this.send = this.send.bind(this)
    this.respond = this.respond.bind(this)
    this.approve = this.approve.bind(this)
    this.reject = this.reject.bind(this)
    this.retry = this.retry.bind(this)
    this.attach = this.attach.bind(this)
    this.cancel = this.cancel.bind(this)
    this.detach = this.detach.bind(this)
    this.clearError = this.clearError.bind(this)
    this.reset = this.reset.bind(this)
  }

  /**
   * Get the current state, reusing the last snapshot while nothing it was built from has moved.
   */
  public getState(): ChatState {
    // The payload is read on every call, so that a reactive adapter still tracks it.
    const source = this.config.source()
    const history = this.config.history?.()
    const key = [
      this.revision,
      source.threadId,
      source.messages,
      source.interrupts,
      source.transcriptPath,
      source.capabilities,
      history,
    ]

    if (this.snapshot !== null && key.every((value, index) => Object.is(value, this.snapshotKey[index]))) {
      return this.snapshot
    }

    const messages = this.messages(history)
    const path = source.transcriptPath ?? null

    this.snapshotKey = key

    this.snapshot = {
      messages,
      threadId: this.threadId,
      session: this.session.current(),
      status: this.status,
      streaming: this.isStreaming(),
      busy: this.isBusy(),
      error: this.error,
      errorCode: this.errorCode,
      validationErrors: this.validationErrors,
      pendingApprovals: this.status === 'resuming' ? [] : (pausedMessage(messages)?.approvals ?? []),
      queued: this.pending.map((entry) => ({ id: entry.fields.messageId, content: entry.content })),
      can: this.abilities(messages),
      infiniteScrollProps: path === null ? null : { data: path, reverse: true, buffer: SCROLL_BUFFER },
    }

    return this.snapshot
  }

  /**
   * Register a listener for state changes.
   */
  public subscribe(listener: () => void): () => void {
    this.listeners.add(listener)

    return () => {
      this.listeners.delete(listener)
    }
  }

  /**
   * Drop the local state when the payload names a different thread.
   */
  public syncSource(): void {
    const id = this.config.source().threadId ?? null

    if (id === this.serverThreadId) {
      return
    }

    this.serverThreadId = id

    if (id === this.threadId) {
      return
    }

    this.detach()
    this.forgetLocalState()
    this.transcript.keepHistory()
    this.threadId = id
    this.notify()
  }

  /**
   * Catch up on the run the page named, and get the teardown that stops reading it.
   */
  public mount(): () => void {
    // Guarded on `window`, since a component's setup also runs on the server, where nothing can read the run.
    if (typeof window !== 'undefined' && this.session.current() !== null) {
      void this.attach()
    }

    // A component going away stops reading the run, it does not stop the run.
    return () => this.detach()
  }

  /**
   * Send a message, and determine if the store kept it, which a busy thread under `drop` does not.
   */
  public async send(message: string): Promise<boolean> {
    const content = message.trim()

    if (content === '') {
      return false
    }

    // Read once, since a page clears its pending uploads as soon as `send` returns.
    const attachments = this.config.attachments?.() ?? []
    const messageId = this.localId('user')
    const turn = this.transcript.openTurn()

    turn.messages = [createUserMessage(messageId, content, attachments)]

    const fields: QueuedMessage['fields'] = {
      message: content,
      messageId,
      ...(attachments.length === 0 ? {} : { attachments: attachments.map((file) => file.id) }),
    }

    if (!this.isBusy()) {
      this.notify()

      return this.run(fields, turn)
    }

    const whenBusy = this.queueBehavior()

    if (whenBusy === 'drop') {
      this.transcript.discardTurn(turn)
      this.notify()

      return false
    }

    this.pending = [...this.pending, { content, turn, fields }]
    this.notify()

    if (whenBusy === 'interrupt') {
      await this.cancel()
    }

    return true
  }

  /**
   * Answer the approvals the paused turn is waiting on.
   */
  public async respond(decisions: Record<string, ApprovalDecision>): Promise<void> {
    if (this.isBusy() || Object.keys(decisions).length === 0) {
      return
    }

    const paused = pausedMessage(this.messages())

    // Read before `answered` hides them, since the resumed run reports results for these calls.
    const resolving = paused?.approvals ?? []

    if (paused !== null) {
      this.transcript.markAnswered(paused.id)
    }

    await this.run({ decisions }, this.transcript.openTurn(), {
      respondingTo: paused?.id,
      resolving: resolving.map((approval) => approval.id),
    })
  }

  /**
   * Approve a paused tool call.
   */
  public approve(toolCallId: string): Promise<void> {
    return this.respond({ [toolCallId]: { action: 'approve' } })
  }

  /**
   * Reject a paused tool call.
   */
  public reject(toolCallId: string): Promise<void> {
    return this.respond({ [toolCallId]: { action: 'reject' } })
  }

  /**
   * Replay the turn that never came back with an answer.
   */
  public async retry(): Promise<void> {
    if (this.isBusy()) {
      return
    }

    const run = this.retryableRun()

    if (run !== null) {
      run.turn.messages = run.turn.messages.filter((message) => message.role !== 'assistant')

      await this.run(run.fields, run.turn, run.options)

      return
    }

    const prompt = unansweredPrompt(this.messages())

    if (prompt === null) {
      return
    }

    this.transcript.discardStoppedAnswers()

    // The prompt is stored and already on screen, so the turn this opens carries the answer alone.
    await this.run({ message: prompt.content, messageId: prompt.id }, this.transcript.openTurn())
  }

  /**
   * Catch up on a thread with no message to send, then follow a run that is still live.
   */
  public async attach(): Promise<void> {
    if (this.active !== null) {
      return
    }

    const source = this.config.source()
    const resume = source.resume

    if (resume === null) {
      this.session.clear()
      this.settleResuming()
      this.notify()

      return
    }

    if (resume !== undefined) {
      this.session.adoptResume(resume)
    }

    const threadId = this.session.current()?.threadId ?? source.threadId ?? null
    const attach = this.config.connection.attach

    // A page that named a run mounted the store in `resuming`, so the status is let go of even with nothing to read.
    if (attach === undefined || threadId === null) {
      this.settleResuming()

      return
    }

    this.threadId = threadId

    await this.run({ threadId, attach }, this.transcript.openTurn())
  }

  /**
   * Stop the run, on the server as well as on the wire.
   */
  public async cancel(): Promise<void> {
    const active = this.active
    const cancel = this.config.connection.cancel

    if (active === null) {
      return
    }

    // A transport with nowhere to send a durable stop can only drop the read.
    if (cancel === undefined) {
      this.detach()

      return
    }

    const session = await this.acceptedSession(active)

    // The send was refused, or the run ended while the cancel waited to learn which run to name.
    if (session === null || !this.isLive(active)) {
      return
    }

    await this.requestCancel(cancel, session)
  }

  /**
   * Stop reading the run on the wire, leaving the server to finish it.
   */
  public detach(): void {
    this.active?.controller.abort()
  }

  /**
   * Clear the error the last run reported.
   */
  public clearError(): void {
    this.error = null
    this.errorCode = null
    this.validationErrors = {}

    if (this.status === 'error') {
      this.status = 'ready'
    }

    this.notify()
  }

  /**
   * Drop the thread, along with everything rendered from it.
   */
  public reset(): void {
    this.detach()
    this.forgetLocalState()
    this.transcript.dropHistory()
    this.threadId = null
    this.notify()
  }

  /**
   * Open a run for the turn, or catch up on a thread when there is nothing to send, and determine if the store kept the turn.
   */
  protected async run(input: TurnFields | ThreadRead, turn: LiveTurn, options: RunOptions = {}): Promise<boolean> {
    const active: ActiveRun = {
      turn,
      controller: new AbortController(),
      answer: new StreamedMessage(this.localId('assistant')),
      resolving: new Set(options.resolving ?? []),
      snapshot: false,
      prompts: new Map(),
      storedReplies: new Set(),
      session: null,
      waiting: [],
    }

    this.error = null
    this.errorCode = null
    this.validationErrors = {}
    this.status = 'attach' in input ? 'resuming' : 'submitted'
    this.active = active

    if (!('attach' in input)) {
      this.lastRun = { fields: input, turn, options }

      turn.messages = [...turn.messages, active.answer.message]
    }

    this.notify()

    try {
      await this.transport(input, active, active.controller.signal)
      await this.finishRun(active)
    } catch (thrown) {
      if (thrown instanceof ChatThreadBusyError && this.isLive(active) && !('attach' in input)) {
        return this.rejoin(thrown, input, active)
      }

      this.handleFailure(thrown, active, options.respondingTo)
    } finally {
      // A send that never reported a run leaves a cancel waiting for one, so the unwind lets it go.
      this.releaseWaiting(active)

      // By identity, since an interrupt puts its replacement on the wire before this run unwinds.
      if (this.isLive(active)) {
        this.active = null
      }

      if (turn.messages.length === 0) {
        this.transcript.discardTurn(turn)
      }
    }

    return true
  }

  /**
   * Follow the run that holds the thread instead, keeping the undelivered turn the way `queue` says a busy thread does.
   */
  protected rejoin(busy: ChatThreadBusyError, fields: TurnFields, active: ActiveRun): boolean {
    const attach = this.config.connection.attach

    if (attach === undefined) {
      this.handleFailure(busy, active)

      return true
    }

    const whenBusy = this.queueBehavior()
    const turn = active.turn
    const kept = 'message' in fields && whenBusy !== 'drop'

    turn.messages = kept ? turn.messages.filter((message) => message !== active.answer.message) : []
    this.lastRun = null

    if (kept) {
      this.pending = [{ content: fields.message, turn, fields }, ...this.pending]
    }

    this.session.adoptSession({ threadId: busy.threadId, runId: busy.runId, cursor: -1 })
    this.threadId = busy.threadId

    const read = this.transcript.openTurn()

    // Behind the run it waits for, so the prompt renders after that run's answer.
    if (kept) {
      this.transcript.moveToEnd(turn)
    }

    void this.run({ threadId: busy.threadId, attach }, read)

    const cancel = this.config.connection.cancel

    if (kept && whenBusy === 'interrupt' && cancel !== undefined) {
      void this.requestCancel(cancel, busy)
    }

    return kept
  }

  /**
   * Report a run that ended cleanly, then send the next queued turn.
   */
  protected async finishRun(active: ActiveRun): Promise<void> {
    // Only the live run may report `ready`, or the store looks idle while a replacement is streaming.
    if (!this.isLive(active) || this.status === 'error') {
      return
    }

    this.status = 'ready'
    this.notify()

    if (active.turn.messages.includes(active.answer.message)) {
      this.config.onFinish?.(active.answer.message)
    }

    await this.drain()
  }

  /**
   * Hand the run to the connection, as a turn to send or a thread to read.
   */
  protected transport(input: TurnFields | ThreadRead, active: ActiveRun, signal: AbortSignal): Promise<void> {
    const onEvent = (event: AgUiEvent, frame?: ChatStreamFrame): void => this.handleEvent(event, active, frame)
    const onSessionChange = (session: ChatSession): void => this.recordSession(session, active)

    if ('attach' in input) {
      return input.attach({
        threadId: input.threadId,
        session: this.session.current(),
        signal,
        onEvent,
        onSessionChange,
      })
    }

    return this.config.connection({
      signal,
      body: runAgentInput(input, { threadId: this.threadId, runId: this.localId('run') }),
      onEvent,
      onSessionChange,
    })
  }

  /**
   * Apply one event from the run to what is on screen.
   */
  protected handleEvent(event: AgUiEvent, active: ActiveRun, frame?: ChatStreamFrame): void {
    if (!this.session.shouldApplyFrame(frame)) {
      return
    }

    if (this.status === 'submitted' || this.status === 'resuming') {
      this.status = 'streaming'
    }

    if (event.type === 'MESSAGES_SNAPSHOT') {
      this.applySnapshot(event, active)

      return
    }

    if (this.handlePromptFrame(event, active) || this.isStoredReply(event, active)) {
      return
    }

    if (event.type === 'RUN_FINISHED') {
      this.adoptStoredIds(event.messageId, event.userMessageId, active)

      if (this.finishSnapshot(event, active)) {
        return
      }
    }

    if (event.type === 'RUN_STARTED') {
      this.threadId = event.threadId
      this.notify()

      return
    }

    if (event.type === 'RUN_ERROR') {
      this.recordRunError(event, active)

      return
    }

    if (active.answer.startsAnotherMessage(event)) {
      this.startAnotherAnswer(active)
    }

    if (this.resolvesPausedCall(event, active.resolving)) {
      this.recordResolvedCall(event)
    } else {
      active.answer.apply(event)
      this.revealAnswer(active)
    }

    this.config.onEvent?.(event)

    if (isTokenDelta(event)) {
      this.notifyStreamed()

      return
    }

    this.notify()
  }

  /**
   * Fail the answer the way a refused request does, so the queue stops behind it.
   */
  protected recordRunError(event: RunErrorEvent, active: ActiveRun): void {
    active.answer.apply(event)
    this.revealAnswer(active)
    this.config.onEvent?.(event)

    if (!this.isLive(active)) {
      return
    }

    this.error = event.message
    this.errorCode = event.code ?? null
    this.status = 'error'

    this.notify()
    this.config.onError?.(new Error(event.message))
  }

  /**
   * Replace what is rendered with the server's own transcript of the thread.
   */
  protected applySnapshot(event: MessagesSnapshotEvent, active: ActiveRun): void {
    active.snapshot = true

    this.transcript.adoptSnapshot(event.messages, [active.turn, ...this.pending.map((entry) => entry.turn)])

    active.turn.messages = []
    active.prompts.clear()
    active.storedReplies.clear()
    active.answer = new StreamedMessage(this.localId('assistant'))

    this.notify()
  }

  /**
   * Fold the outcome that closes a snapshot into the stored message that announced the call.
   */
  protected finishSnapshot(event: RunFinishedEvent, active: ActiveRun): boolean {
    if (!active.snapshot || !this.transcript.hasSnapshot() || rendersSomething(active.answer.message)) {
      return false
    }

    this.transcript.closeSnapshot(event.outcome?.interrupts ?? [])

    this.config.onEvent?.(event)
    this.notify()

    return true
  }

  /**
   * Render the prompt frames the log replays, keeping them out of the answer.
   */
  protected handlePromptFrame(event: AgUiEvent, active: ActiveRun): boolean {
    if (event.type === 'TEXT_MESSAGE_START' && event.role === 'user') {
      this.recordPrompt(event.messageId, active)
      this.notify()

      return true
    }

    if (event.type !== 'TEXT_MESSAGE_CONTENT' && event.type !== 'TEXT_MESSAGE_END') {
      return false
    }

    if (!active.prompts.has(event.messageId)) {
      return false
    }

    if (event.type === 'TEXT_MESSAGE_CONTENT') {
      this.appendPrompt(event.messageId, event.delta, active)
      this.notifyStreamed()
    }

    return true
  }

  /**
   * Determine if the frame replays a reply the transcript already carries, as a handler stores each send as it goes.
   */
  protected isStoredReply(event: AgUiEvent, active: ActiveRun): boolean {
    if (
      event.type !== 'TEXT_MESSAGE_START' &&
      event.type !== 'TEXT_MESSAGE_CONTENT' &&
      event.type !== 'TEXT_MESSAGE_END'
    ) {
      return false
    }

    if (
      event.type === 'TEXT_MESSAGE_START' &&
      this.transcript.stored().some((message) => message.id === event.messageId)
    ) {
      active.storedReplies.add(event.messageId)
    }

    return active.storedReplies.has(event.messageId)
  }

  /**
   * Record a prompt the log named, rendering it where the transcript does not carry it already.
   */
  protected recordPrompt(messageId: string, active: ActiveRun): void {
    if (active.prompts.has(messageId)) {
      return
    }

    const stored = this.transcript.stored().some((message) => message.id === messageId)
    const message = stored ? null : createUserMessage(messageId, '')

    active.prompts.set(messageId, message)

    if (message !== null) {
      active.turn.messages = [...active.turn.messages, message]
    }
  }

  /**
   * Append a delta to a prompt this run is rendering.
   */
  protected appendPrompt(messageId: string, delta: string, active: ActiveRun): void {
    const message = active.prompts.get(messageId) ?? null

    if (message === null) {
      return
    }

    // Replaced rather than mutated, so a memoized message component sees the change.
    const updated = createUserMessage(messageId, message.content + delta)

    active.prompts.set(messageId, updated)
    active.turn.messages = active.turn.messages.map((candidate) => (candidate === message ? updated : candidate))
  }

  /**
   * Close the answer on the wire and follow the next one, as a handler sending again stored another message.
   */
  protected startAnotherAnswer(active: ActiveRun): void {
    active.answer.message.status = 'complete'
    active.answer = new StreamedMessage(this.localId('assistant'))
  }

  /**
   * Add the answer to its turn once it has something to show.
   */
  protected revealAnswer(active: ActiveRun): void {
    if (active.turn.messages.includes(active.answer.message) || !rendersSomething(active.answer.message)) {
      return
    }

    active.turn.messages = [...active.turn.messages, active.answer.message]
  }

  /**
   * Let go of the resuming status once there is nothing to catch up on.
   */
  protected settleResuming(): void {
    if (this.status !== 'resuming') {
      return
    }

    this.status = 'ready'
    this.notify()
  }

  /**
   * Record the run this transport is following, and adopt it as the store's own.
   */
  protected recordSession(session: ChatSession, active: ActiveRun): void {
    active.session = session

    this.releaseWaiting(active)
    this.setSession(session)
  }

  /**
   * Get the run the transport is following, waiting for the send to be accepted where it has not been.
   */
  protected acceptedSession(active: ActiveRun): Promise<ChatSession | null> {
    if (active.session !== null) {
      return Promise.resolve(active.session)
    }

    return new Promise((resolve) => {
      active.waiting = [...active.waiting, () => resolve(active.session)]
    })
  }

  /**
   * Let go of everything waiting on the run's id, whether the send named one or failed.
   */
  protected releaseWaiting(active: ActiveRun): void {
    const waiting = active.waiting

    active.waiting = []

    for (const resolve of waiting) {
      resolve()
    }
  }

  /**
   * Ask the server to stop the run, sharing one request between concurrent cancels of the same run.
   */
  protected requestCancel(cancel: NonNullable<ChatConnection['cancel']>, run: ChatRunRef): Promise<void> {
    if (this.cancelling?.runId === run.runId) {
      return this.cancelling.request
    }

    const request = cancel({ threadId: run.threadId, runId: run.runId })
      .catch((thrown: unknown) => this.handleCancelFailure(thrown))
      .finally(() => {
        if (this.cancelling?.runId === run.runId) {
          this.cancelling = null
        }
      })

    this.cancelling = { runId: run.runId, request }

    return request
  }

  /**
   * Report a cancel the server never accepted, leaving the read attached to a run that is still answering.
   */
  protected handleCancelFailure(thrown: unknown): void {
    const failure = thrown instanceof Error ? thrown : new Error('The chat run could not be stopped.')

    this.error = failure.message
    this.errorCode = null

    this.notify()
    this.config.onError?.(failure)
  }

  /**
   * Adopt the session the transport reported.
   */
  protected setSession(session: ChatSession): void {
    if (!this.session.adoptSession(session)) {
      return
    }

    this.threadId = session.threadId

    this.notify()
  }

  /**
   * Adopt the rows the run persisted, retiring this live turn.
   */
  protected adoptStoredIds(messageId: string | undefined, userMessageId: string | undefined, active: ActiveRun): void {
    if (typeof messageId === 'string') {
      active.answer.message.id = messageId
    }

    if (typeof userMessageId !== 'string') {
      return
    }

    const prompt = active.turn.messages.find((message) => message.role === 'user')

    if (prompt !== undefined) {
      prompt.id = userMessageId
    }
  }

  /**
   * Determine if the event belongs to a call the resumed run is replaying.
   */
  protected resolvesPausedCall(event: AgUiEvent, resolving: Set<string>): boolean {
    switch (event.type) {
      case 'TOOL_CALL_START':
      case 'TOOL_CALL_ARGS':
      case 'TOOL_CALL_END':
      case 'TOOL_CALL_RESULT':
        return resolving.has(event.toolCallId)
      default:
        return false
    }
  }

  /**
   * Record how a replayed call turned out.
   */
  protected recordResolvedCall(event: AgUiEvent): void {
    if (event.type === 'TOOL_CALL_RESULT') {
      this.transcript.recordResolvedCall(event)
    }
  }

  /**
   * Get the transcript, with the turns this browser streamed folded in.
   */
  protected messages(history?: ChatMessage[]): ChatMessage[] {
    return this.transcript.messages(history, this.active?.answer.message)
  }

  /**
   * Get the run a retry replays, or null where the last one this browser sent came back answered.
   */
  protected retryableRun(): Run | null {
    if (this.lastRun === null) {
      return null
    }

    const answered = this.lastRun.turn.messages.some((message) => message.role === 'assistant' && !isStopped(message))

    return answered ? null : this.lastRun
  }

  /**
   * Get what the page may do with the thread right now.
   */
  protected abilities(messages: ChatMessage[]): ChatAbilities {
    const capabilities = this.config.source().capabilities ?? {}
    const blocked = this.status === 'resuming'

    return {
      approve: !blocked && capabilities.approvals === true,
      attach: !blocked && capabilities.attachments === true,
      stream: !blocked && capabilities.streaming !== false,
      retry: !this.isBusy() && (this.retryableRun() !== null || unansweredPrompt(messages) !== null),
    }
  }

  /**
   * Send the next queued turn, unless the run before it failed.
   */
  protected async drain(): Promise<void> {
    if (this.status === 'error' || this.pending.length === 0) {
      return
    }

    const [next, ...rest] = this.pending

    this.pending = rest

    await this.run(next.fields, next.turn)
  }

  /**
   * Get the behavior for a message sent while a run is on the wire.
   */
  protected queueBehavior(): ChatQueue {
    return this.config.queue ?? 'queue'
  }

  /**
   * Record a failed run, reporting it to the store only while the run still speaks for it.
   */
  protected handleFailure(thrown: unknown, active: ActiveRun, respondingTo?: string): void {
    const message = active.answer.message
    const live = this.isLive(active)

    // A canceled fetch is a user action: keep whatever text had arrived.
    if (thrown instanceof DOMException && thrown.name === 'AbortError') {
      const answered = message.content !== ''

      message.status = answered ? 'complete' : 'error'

      if (!answered) {
        message.error = 'Canceled.'
      }

      if (!live) {
        return
      }

      this.status = 'ready'
      this.notify()

      // An interrupt queued its replacement before aborting.
      void this.drain()

      return
    }

    const failure = thrown instanceof Error ? thrown : new Error('The chat request failed.')

    message.status = 'error'
    message.error = failure.message

    if (!live) {
      return
    }

    this.error = failure.message
    this.errorCode = null
    this.status = 'error'

    if (failure instanceof ChatRequestError) {
      this.recordRequestError(failure, respondingTo)
    }

    this.notify()
    this.config.onError?.(failure)
  }

  /**
   * Record what a refused request said about the fields and the approvals it was answering.
   */
  protected recordRequestError(failure: ChatRequestError, respondingTo?: string): void {
    this.validationErrors = failure.errors
    this.errorCode = failure.code

    if (failure.isApprovalMismatch && failure.approvals.length > 0) {
      this.restoreApprovals(respondingTo, failure.approvals)
    }
  }

  /**
   * Determine if the run is still the one the store speaks for.
   */
  protected isLive(run: ActiveRun): boolean {
    return this.active === run
  }

  /**
   * Put the approvals the server still has pending back on the message.
   */
  protected restoreApprovals(messageId: string | undefined, approvals: PendingApproval[]): void {
    if (messageId !== undefined) {
      this.transcript.restoreApprovals(messageId, approvals)
    }
  }

  /**
   * Determine if a turn is being sent or answered.
   */
  protected isStreaming(): boolean {
    return this.status === 'submitted' || this.status === 'streaming'
  }

  /**
   * Determine if the store is streaming or catching up.
   */
  protected isBusy(): boolean {
    return this.isStreaming() || this.status === 'resuming'
  }

  /**
   * Forget everything this browser was holding for the thread.
   */
  protected forgetLocalState(): void {
    this.transcript.forget()
    this.pending = []
    this.lastRun = null
    this.error = null
    this.errorCode = null
    this.validationErrors = {}
    this.status = 'ready'
    this.session.clear()
  }

  /**
   * Mint an id for something this browser is rendering.
   */
  protected localId(prefix: string): string {
    this.sequence += 1

    return `${this.config.scope ?? 'chat'}-${prefix}-${this.sequence}`
  }

  /**
   * Announce a state change to every listener.
   */
  protected notify(): void {
    this.revision += 1
    this.notifying = false

    for (const listener of this.listeners) {
      listener()
    }
  }

  /**
   * Announce a token once per turn of the event loop, since deltas outrun a frame.
   */
  protected notifyStreamed(): void {
    this.revision += 1

    if (this.notifying) {
      return
    }

    this.notifying = true

    queueMicrotask(() => {
      if (!this.notifying) {
        return
      }

      this.notifying = false

      for (const listener of this.listeners) {
        listener()
      }
    })
  }
}

/**
 * Create a new chat store.
 */
export function createChat(config: ChatStoreConfig): ChatStore {
  return new ChatEngine(config)
}

/**
 * Get the prompt no answer ever came back for, which is the turn a retry replays.
 */
function unansweredPrompt(messages: ChatMessage[]): ChatMessage | null {
  for (let index = messages.length - 1; index >= 0; index--) {
    const message = messages[index]

    if (message.role === 'user') {
      return message
    }

    if (!isStopped(message)) {
      return null
    }
  }

  return null
}

/**
 * Determine if the answer stopped short of answering, which a stopped or failed one did.
 */
function isStopped(message: ChatMessage): boolean {
  return message.status === 'cancelled' || message.status === 'error'
}

/**
 * Determine if the message would put anything on screen.
 */
function rendersSomething(message: ChatMessage): boolean {
  return (
    message.parts.length > 0 ||
    message.content !== '' ||
    message.approvals.length > 0 ||
    message.toolCalls.length > 0 ||
    message.error !== null ||
    message.status === 'cancelled'
  )
}
