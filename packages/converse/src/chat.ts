import { ChatRequestError, ChatThreadBusyError } from './errors'
import { createUserMessage, StreamedMessage } from './message'
import { runAgentInput, type TurnFields } from './runAgentInput'
import { frameSequence, SessionTracker } from './session'
import { pausedMessage, Transcript, type LiveTurn } from './transcript'
import type {
  AgUiEvent,
  ApprovalDecision,
  ChatAbilities,
  ChatAcceptedTurn,
  ChatConnection,
  ChatMessage,
  ChatQueue,
  ChatQueuedMessage,
  ChatRunRef,
  ChatSource,
  ChatSession,
  ChatStatus,
  ChatStreamFrame,
  ChatStreamPosition,
  InfiniteScrollProps,
  MessagesSnapshotEvent,
  PendingApproval,
  RunErrorEvent,
  RunFinishedEvent,
  TextMessageStartEvent,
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
  sync: () => Promise<void>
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
 * A run being rendered, which is either this browser's own turn or one the thread's stream is showing it.
 */
type ActiveRun = {
  turn: LiveTurn
  controller: AbortController
  answer: StreamedMessage
  resolving: Set<string>
  snapshot: boolean
  prompts: Map<string, ChatMessage | null>
  storedReplies: Set<string>
  run: ChatRunRef | null
  waiting: (() => void)[]
  // The highest frame applied, for a transport that streams the turn itself.
  lastSequence: number
  // Where the run's events begin in the thread's stream, once the server accepted the turn.
  offset: number | null
  // Ends the wait for the run to settle on the thread's stream, with the failure that ended it where one did.
  settle: ((failure?: unknown) => void) | null
}

/**
 * The read of the thread's stream that stays open while the thread is.
 */
type Follower = {
  threadId: string
  controller: AbortController
  caughtUp: Promise<void>
  markCaughtUp: () => void
}

/**
 * The events a run ends on.
 */
const TERMINAL_EVENTS = ['RUN_FINISHED', 'RUN_ERROR', 'RUN_CANCELLED']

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

  // This browser's own turn.
  protected active: ActiveRun | null = null

  // A run the thread's stream is showing that this browser did not send, as another tab's is.
  protected observed: ActiveRun | null = null

  protected follower: Follower | null = null

  // What the thread's stream delivered while a send waited to learn where its own run begins.
  protected held: (() => void)[] = []

  protected lastSettledRunId: string | null = null

  protected mounted = false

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

    // A moved session is a moved state, which the next snapshot is built afresh for.
    this.session = new SessionTracker(this.serverThreadId, config.source().offset, (session) => {
      this.revision += 1
      config.onSessionChange?.(session)
    })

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
    this.sync = this.sync.bind(this)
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
   * Drop the local state when the payload names a different thread, following the new one where it can.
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

    if (this.mounted) {
      void this.attach()
    }
  }

  /**
   * Follow the thread the page named, and get the teardown that stops reading it.
   */
  public mount(): () => void {
    // Guarded on `window`, since a component's setup also runs on the server, where nothing can read the thread.
    if (typeof window !== 'undefined') {
      this.mounted = true

      void this.attach()
    }

    // A component going away stops reading the thread, it does not stop the run on it.
    return () => {
      this.mounted = false
      this.detach()
    }
  }

  /**
   * Send a message, and determine if the store kept it, which a busy thread under `drop` does not.
   */
  public async send(message: string): Promise<boolean> {
    const content = message.trim()

    if (content === '') {
      return false
    }

    const messageId = this.localId('user')
    const turn = this.transcript.openTurn()

    turn.messages = [createUserMessage(messageId, content)]

    const fields: QueuedMessage['fields'] = { message: content, messageId }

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

    // The prompt is on screen already, stored or off the thread's stream, so the turn carries the answer alone.
    await this.run({ message: prompt.content, messageId: prompt.id }, this.transcript.openTurn())
  }

  /**
   * Follow the thread's stream, and wait until the read has caught up with it.
   */
  public attach(): Promise<void> {
    // A turn this browser is streaming itself reads the thread as it goes, unless it is being abandoned.
    if (this.active !== null && !this.active.controller.signal.aborted) {
      return Promise.resolve()
    }

    const source = this.config.source()

    if (typeof source.threadId === 'string' && typeof source.offset === 'number') {
      this.session.begin(source.threadId, source.offset)
    }

    const session = this.session.current()
    const attach = this.config.connection.attach

    // A page that named an offset mounted the store in `resuming`, so the status is let go of even with nothing to read.
    if (attach === undefined || session === null) {
      this.settleResuming()

      return Promise.resolve()
    }

    // Catching up holds approvals and sends back until the read says whether a run is live.
    if (this.follower?.threadId !== session.threadId && this.status === 'ready' && this.active === null) {
      this.status = 'resuming'
      this.notify()
    }

    return this.follow(attach, session.threadId)
  }

  /**
   * Catch up on the thread from where this browser read to, following it for as long as a run on it is live.
   */
  public sync(): Promise<void> {
    const session = this.session.current()
    const attach = this.config.connection.attach

    if (attach === undefined || session === null) {
      return Promise.resolve()
    }

    // A read already in flight, this browser's own turn's included, is catching up on the thread already.
    if (this.follower !== null) {
      return this.follower.caughtUp
    }

    // A send not yet accepted follows the thread itself once it is.
    if (this.active !== null) {
      return Promise.resolve()
    }

    return this.follow(attach, session.threadId)
  }

  /**
   * Stop the run, on the server as well as on the wire.
   */
  public async cancel(): Promise<void> {
    const active = this.active
    const cancel = this.config.connection.cancel

    // Another tab's run is stopped the same way, where its stream has named it.
    if (active === null) {
      const observed = this.observed?.run ?? null

      if (cancel !== undefined && observed !== null) {
        await this.requestCancel(cancel, observed)
      }

      return
    }

    // A transport with nowhere to send a durable stop can only drop the read.
    if (cancel === undefined) {
      active.controller.abort()

      return
    }

    const run = await this.acceptedRun(active)

    // The send was refused, or the run ended while the cancel waited to learn which run to name.
    if (run === null || !this.isLive(active)) {
      return
    }

    await this.requestCancel(cancel, run)
  }

  /**
   * Stop reading the thread and the turn on the wire, leaving the server to finish the run.
   */
  public detach(): void {
    this.active?.controller.abort()
    this.stopFollowing()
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
   * Open a run for the turn, and determine if the store kept the turn.
   */
  protected async run(input: TurnFields, turn: LiveTurn, options: RunOptions = {}): Promise<boolean> {
    const active = this.renderRun(turn, options.resolving)

    this.error = null
    this.errorCode = null
    this.validationErrors = {}
    this.status = 'submitted'
    this.active = active
    this.lastRun = { fields: input, turn, options }

    turn.messages = [...turn.messages, active.answer.message]

    this.notify()

    try {
      await this.transport(input, active)
      await this.finishRun(active)
    } catch (thrown) {
      if (thrown instanceof ChatThreadBusyError && this.isLive(active)) {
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

      this.releaseHeld()
    }

    return true
  }

  /**
   * Wait for the run that holds the thread instead, keeping the undelivered turn the way `queue` says a busy thread does.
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

    this.session.begin(busy.threadId, busy.offset)
    this.threadId = busy.threadId

    // The run may have settled on the stream before the refusal arrived, which leaves nothing to wait for.
    const settled = this.lastSettledRunId === busy.runId
    const observed = settled ? null : (this.observed ?? this.observe())

    if (observed !== null && observed.run === null) {
      observed.run = { threadId: busy.threadId, runId: busy.runId }
    }

    // Behind the run it waits for, so the prompt renders after that run's answer.
    if (kept) {
      this.transcript.moveToEnd(turn)
    }

    this.status = settled ? 'ready' : 'streaming'
    this.notify()

    void this.follow(attach, busy.threadId)

    const cancel = this.config.connection.cancel

    if (kept && whenBusy === 'interrupt' && cancel !== undefined) {
      void this.requestCancel(cancel, busy)
    }

    // Once this run has unwound, which is what lets the next one on the wire.
    if (settled) {
      queueMicrotask(() => void this.drain())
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
   * Send the turn, and wait for its run to settle on the thread's stream where the transport did not stream it.
   */
  protected async transport(input: TurnFields, active: ActiveRun): Promise<void> {
    const accepted = await this.config.connection({
      signal: active.controller.signal,
      body: runAgentInput(input, { threadId: this.threadId }),
      onEvent: (event, frame) => {
        if (this.isFresh(frame, active)) {
          this.handleEvent(event, active)
        }
      },
    })

    const attach = this.config.connection.attach

    // A transport that streamed the turn itself has nothing left to wait for.
    if (accepted === undefined || attach === undefined) {
      return
    }

    this.recordAccepted(accepted, active)

    const settled = this.waitForRun(active)

    void this.follow(attach, accepted.threadId)
    this.releaseHeld()

    await settled
  }

  /**
   * Record the run the server accepted the turn as, and where in the thread's stream its events begin.
   */
  protected recordAccepted(accepted: ChatAcceptedTurn, active: ActiveRun): void {
    active.offset = accepted.offset

    this.recordRun({ threadId: accepted.threadId, runId: accepted.runId }, active)
    this.session.begin(accepted.threadId, accepted.offset)
    this.threadId = accepted.threadId
    this.notify()
  }

  /**
   * Wait for the run to settle on the thread's stream, or for the turn to be abandoned.
   */
  protected waitForRun(active: ActiveRun): Promise<void> {
    return new Promise((resolve, reject) => {
      const signal = active.controller.signal

      active.settle = (failure) => {
        active.settle = null

        if (failure === undefined) {
          resolve()
        } else {
          reject(failure)
        }
      }

      if (signal.aborted) {
        active.settle(signal.reason)

        return
      }

      signal.addEventListener('abort', () => active.settle?.(signal.reason), { once: true })
    })
  }

  /**
   * Follow the thread's stream, unless it is being followed already, and wait until the read has caught up.
   */
  protected follow(attach: NonNullable<ChatConnection['attach']>, threadId: string): Promise<void> {
    if (this.follower?.threadId === threadId) {
      return this.follower.caughtUp
    }

    this.stopFollowing()

    let markCaughtUp: (() => void) | null = null

    const follower: Follower = {
      threadId,
      controller: new AbortController(),
      caughtUp: new Promise((resolve) => (markCaughtUp = resolve)),
      markCaughtUp: () => markCaughtUp?.(),
    }

    this.follower = follower
    this.threadId = threadId

    attach({
      threadId,
      offset: this.session.current()?.offset ?? -1,
      signal: follower.controller.signal,
      onEvent: (event, frame) => this.handleFollowedEvent(event, follower, frame),
      onUpToDate: (position) => this.handleUpToDate(position, follower),
    }).then(
      () => this.endFollowing(follower, null),
      (thrown: unknown) => this.endFollowing(follower, thrown),
    )

    return follower.caughtUp
  }

  /**
   * Stop reading the thread's stream, leaving whatever run it was showing where it got to.
   */
  protected stopFollowing(): void {
    const follower = this.follower

    if (follower === null) {
      return
    }

    this.follower = null
    this.held = []

    follower.controller.abort()
    follower.markCaughtUp()

    this.dropObserved()
  }

  /**
   * Handle the follow ending on its own, which a failure does and a transport with no stream to keep open may.
   */
  protected endFollowing(follower: Follower, thrown: unknown): void {
    if (this.follower !== follower) {
      return
    }

    this.follower = null
    follower.markCaughtUp()

    if (thrown !== null) {
      this.failFollowing(thrown)

      return
    }

    // A stream that ended has nothing further to say about any run on it.
    this.active?.settle?.()

    if (this.observed !== null) {
      this.settleObserved(this.observed)

      return
    }

    this.settleResuming()
  }

  /**
   * Fail whatever was waiting on the thread's stream, reporting it to the store where no turn of this browser's was.
   */
  protected failFollowing(thrown: unknown): void {
    const failure = thrown instanceof Error ? thrown : new Error('The chat stream failed.')

    if (this.active !== null) {
      this.active.settle?.(failure)

      return
    }

    this.observed?.answer.apply({ type: 'RUN_ERROR', message: failure.message })
    this.observed = null

    this.error = failure.message
    this.errorCode = failure instanceof ChatRequestError ? failure.code : null
    this.status = 'error'

    this.notify()
    this.config.onError?.(failure)
  }

  /**
   * Apply an event from the thread's stream to the run it belongs to, which the transport hands over once each.
   */
  protected handleFollowedEvent(event: AgUiEvent, follower: Follower, frame?: ChatStreamFrame): void {
    if (this.follower !== follower) {
      return
    }

    this.session.advance(frame)
    this.whenRouted(() => this.routeEvent(event, frame))
  }

  /**
   * Move the session to where the read caught up, settling a run the server says is no longer live.
   */
  protected handleUpToDate(position: ChatStreamPosition, follower: Follower): void {
    if (this.follower !== follower) {
      return
    }

    this.session.catchUp(position.offset)
    follower.markCaughtUp()

    this.whenRouted(() => this.applyPosition(position))
  }

  /**
   * Do something with the thread's stream once it is clear which run its events belong to.
   */
  protected whenRouted(callback: () => void): void {
    // A send not yet accepted cannot tell its own run's events from another's, so they wait for it.
    if (this.active !== null && this.active.offset === null) {
      this.held = [...this.held, callback]

      return
    }

    callback()
  }

  /**
   * Route what the thread's stream delivered while a send waited to be accepted.
   */
  protected releaseHeld(): void {
    const held = this.held

    this.held = []

    for (const callback of held) {
      this.whenRouted(callback)
    }
  }

  /**
   * Apply an event to the run it belongs to: this browser's own past where its events begin, any other otherwise.
   */
  protected routeEvent(event: AgUiEvent, frame?: ChatStreamFrame): void {
    const active = this.active
    const sequence = frameSequence(frame)
    const ours = active !== null && active.offset !== null && (sequence === null || sequence > active.offset)
    const run = ours ? active : (this.observed ?? this.observe())

    this.handleEvent(event, run)

    if (!TERMINAL_EVENTS.includes(event.type)) {
      return
    }

    if (run === this.active) {
      run.settle?.()

      return
    }

    this.settleObserved(run)
  }

  /**
   * Apply where a read caught up to: a live run is waited for, and none being live settles the one on screen.
   */
  protected applyPosition(position: ChatStreamPosition): void {
    if (!position.live) {
      if (this.observed !== null) {
        this.settleObserved(this.observed)

        return
      }

      this.settleResuming()

      return
    }

    // A run another tab queued may not have written anything yet, but it holds the thread all the same.
    if (this.active === null && this.observed === null) {
      this.observe()
    }

    if (this.status === 'resuming' || (this.status === 'ready' && this.active === null)) {
      this.status = 'streaming'
      this.notify()
    }
  }

  /**
   * Start rendering a run this browser did not send.
   */
  protected observe(): ActiveRun {
    const observed = this.renderRun(this.transcript.openTurn())

    this.observed = observed

    // Its events came before this browser's own turn and whatever is queued, so those render after it.
    for (const turn of [this.active?.turn, ...this.pending.map((entry) => entry.turn)]) {
      if (turn !== undefined) {
        this.transcript.moveToEnd(turn)
      }
    }

    return observed
  }

  /**
   * Let go of a run this browser did not send once it has settled, then send whatever was waiting for it.
   */
  protected settleObserved(observed: ActiveRun): void {
    if (this.observed !== observed) {
      return
    }

    this.observed = null
    this.lastSettledRunId = observed.run?.runId ?? null

    if (observed.turn.messages.length === 0) {
      this.transcript.discardTurn(observed.turn)
    }

    if (this.active !== null || this.status === 'error') {
      this.notify()

      return
    }

    this.status = 'ready'
    this.notify()

    if (observed.turn.messages.includes(observed.answer.message)) {
      this.config.onFinish?.(observed.answer.message)
    }

    void this.drain()
  }

  /**
   * Forget the run this browser did not send, as one that stops reading the thread does.
   */
  protected dropObserved(): void {
    const observed = this.observed

    if (observed === null) {
      return
    }

    this.observed = null

    if (observed.turn.messages.length === 0) {
      this.transcript.discardTurn(observed.turn)
    }

    if (this.active === null && this.isBusy()) {
      this.status = 'ready'
    }

    this.notify()
  }

  /**
   * Create the state a run is rendered with.
   */
  protected renderRun(turn: LiveTurn, resolving: string[] = []): ActiveRun {
    return {
      turn,
      controller: new AbortController(),
      answer: new StreamedMessage(this.localId('assistant')),
      resolving: new Set(resolving),
      snapshot: false,
      prompts: new Map(),
      storedReplies: new Set(),
      run: null,
      waiting: [],
      lastSequence: -1,
      offset: null,
      settle: null,
    }
  }

  /**
   * Apply one event from the run to what is on screen.
   */
  protected handleEvent(event: AgUiEvent, active: ActiveRun): void {
    if (
      this.status === 'submitted' ||
      this.status === 'resuming' ||
      (this.status === 'ready' && active === this.observed)
    ) {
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
      this.recordRun({ threadId: event.threadId, runId: event.runId }, active)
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

    if (this.resolvesPausedCall(event, active)) {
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

    // Another tab's run speaks for the store only while this browser has no turn of its own on the wire.
    if (!this.isLive(active) && (active !== this.observed || this.active !== null)) {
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

    const kept = [active.turn, this.active?.turn, ...this.pending.map((entry) => entry.turn)]

    this.transcript.adoptSnapshot(
      event.messages,
      kept.filter((turn) => turn !== undefined),
    )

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
   * Render the prompt frames the stream carries, keeping them out of the answer.
   */
  protected handlePromptFrame(event: AgUiEvent, active: ActiveRun): boolean {
    if (event.type === 'TEXT_MESSAGE_START' && event.role === 'user') {
      this.recordPrompt(event, active)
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
   * Record a prompt the stream named, rendering it where neither the transcript nor this browser's own turn has it.
   */
  protected recordPrompt(event: TextMessageStartEvent, active: ActiveRun): void {
    if (active.prompts.has(event.messageId)) {
      return
    }

    // The sender's own prompt comes back under the stored id, naming the one this browser rendered it as.
    const ids = event.clientMessageId === undefined ? [event.messageId] : [event.messageId, event.clientMessageId]
    const message = this.transcript.carries(ids) ? null : createUserMessage(event.messageId, '')

    active.prompts.set(event.messageId, message)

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
   * Let go of the resuming status once there is nothing to catch up on, sending whatever was typed meanwhile.
   */
  protected settleResuming(): void {
    if (this.status !== 'resuming') {
      return
    }

    this.status = 'ready'
    this.notify()

    void this.drain()
  }

  /**
   * Determine if a frame of a turn the transport streamed itself is newer than the last one applied.
   */
  protected isFresh(frame: ChatStreamFrame | undefined, active: ActiveRun): boolean {
    const sequence = frameSequence(frame)

    if (sequence === null) {
      return true
    }

    if (sequence <= active.lastSequence) {
      return false
    }

    active.lastSequence = sequence

    return true
  }

  /**
   * Record the run the turn is answered by, which is what a cancel names.
   */
  protected recordRun(run: ChatRunRef, active: ActiveRun): void {
    active.run = run

    this.releaseWaiting(active)
  }

  /**
   * Get the run the turn is answered by, waiting for the send to be accepted where it has not been.
   */
  protected acceptedRun(active: ActiveRun): Promise<ChatRunRef | null> {
    if (active.run !== null) {
      return Promise.resolve(active.run)
    }

    return new Promise((resolve) => {
      active.waiting = [...active.waiting, () => resolve(active.run)]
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
   * Determine if the event belongs to a call a resumed run is replaying, which another tab knows by the call
   * already being on screen.
   */
  protected resolvesPausedCall(event: AgUiEvent, active: ActiveRun): boolean {
    switch (event.type) {
      case 'TOOL_CALL_START':
      case 'TOOL_CALL_ARGS':
      case 'TOOL_CALL_END':
      case 'TOOL_CALL_RESULT':
        return (
          active.resolving.has(event.toolCallId) ||
          (active === this.observed && this.transcript.carriesToolCall(event.toolCallId, active.turn))
        )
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
    const streaming = [this.active?.answer.message, this.observed?.answer.message]

    return this.transcript.messages(
      history,
      streaming.filter((message) => message !== undefined),
    )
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
   * Determine if the run is this browser's turn on the wire.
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
    this.observed = null
    this.held = []
    this.lastSettledRunId = null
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
