import {
  ChatRequestError,
  ChatStreamStalledError,
  ChatThreadBusyError,
  SseStreamIdleError,
  toRequestError,
  type StreamResponseFailure,
} from './errors'
import { isStreamResponseError, requestInit } from './eventStream'
import { frameSequence, numericCursor } from './session'
import type { ConnectionOptions, CsrfHeaders, JsonEventStreamReader } from './streamReader'
import type {
  ChatAttachRequest,
  ChatConnection,
  ChatConnectionRequest,
  ChatRunRef,
  ChatSession,
  ChatSource,
  ChatStreamFrame,
} from './types'

/**
 * The configuration a resumable connection is created with.
 */
export type ResumableConnectionConfig = ResumableConnectionOptions & {
  url: string | (() => string)
  streamUrl: (threadId: string) => string
  read: JsonEventStreamReader
  csrf: CsrfHeaders
  /**
   * How the reader reports a response the server refused, which defaults to this package's own reader.
   */
  isResponseFailure?: (error: unknown) => error is StreamResponseFailure
}

/**
 * The options a resumable connection takes beside its two routes.
 */
export type ResumableConnectionOptions = ConnectionOptions & {
  /**
   * The route a run is stopped on, which defaults to the one this package registers beside its stream route.
   */
  cancelUrl?: (threadId: string, runId: string) => string
  onCursor?: (session: ChatSession) => void
  idleAttempts?: number
  /**
   * How long, in milliseconds, a read waits for the next frame. Defaults to the follow window the stream route
   * advertises plus five seconds, or 45 seconds where it advertises none.
   */
  readIdleTimeout?: number
}

/**
 * What a resumable connection may be pointed at, being the payload the server rendered or the send route itself.
 */
export type ResumableConnectionSource = ChatSource | (() => ChatSource) | string | (() => string)

/**
 * Where a read starts, with a null run for a thread this browser has never read.
 */
type FollowStart = { threadId: string; runId: string | null; cursor: number }

/**
 * What a following read needs from the request it is serving.
 */
type FollowRequest = Pick<ChatConnectionRequest, 'signal' | 'onEvent' | 'onSessionChange'>

/**
 * Why the server stopped writing the stream.
 */
type StreamEndReason = 'idle' | 'finished' | 'superseded'

/**
 * The sentinel that closes a read, and what the server says about the run behind it.
 */
type StreamEnd = { reason: StreamEndReason; runId: string | null; live: boolean | null }

/**
 * How many reads in a row may apply no frame before the read gives up.
 */
const DEFAULT_IDLE_ATTEMPTS = 5

/**
 * What a stream endpoint carries where the thread id belongs.
 */
const THREAD_PLACEHOLDER = ':thread'

/**
 * The suffix the package's stream route ends on, which the cancel route beside it replaces.
 */
const STREAM_SUFFIX = '/stream'

/**
 * Build the configuration for a resumable connection, from either a payload or the two routes.
 */
export function resumableConnectionConfig(
  source: ResumableConnectionSource,
  streamUrl?: ((threadId: string) => string) | ResumableConnectionOptions,
  options: ResumableConnectionOptions = {},
): Omit<ResumableConnectionConfig, 'read' | 'csrf' | 'isResponseFailure'> {
  const read = (): ChatSource => {
    const resolved = typeof source === 'function' ? source() : source

    return typeof resolved === 'string' ? { endpoint: resolved } : resolved
  }

  if (typeof streamUrl === 'function') {
    return { ...options, url: () => read().endpoint, streamUrl }
  }

  return {
    ...streamUrl,
    url: () => read().endpoint,
    streamUrl: (threadId) => streamEndpointFor(read(), threadId),
  }
}

/**
 * Create a connection that follows a run's durable log, reconnecting where it is cut off.
 */
export function createResumableConnection({
  url,
  streamUrl,
  cancelUrl = (threadId, runId) => cancelEndpointFor(streamUrl(threadId), runId),
  read,
  csrf,
  isResponseFailure = isStreamResponseError,
  onCursor,
  headers,
  credentials,
  csrfToken,
  idleAttempts = DEFAULT_IDLE_ATTEMPTS,
  readIdleTimeout,
}: ResumableConnectionConfig): ChatConnection {
  /**
   * Determine if the error is a response the server refused.
   */
  const refused = (error: unknown): error is StreamResponseFailure => isResponseFailure(error)

  /**
   * Read the run's log from the cursor, catching up first where the caller asks for it.
   */
  const follow = async (start: FollowStart, request: FollowRequest, catchUp = false): Promise<void> => {
    let runId = start.runId
    let after = start.cursor
    let attempt = 0
    // The budget rather than the backoff: `attempt` shapes how long to wait, this whether to wait at all.
    let stalled = 0
    let bounded = catchUp
    // A read that named no run may be answered by a snapshot, whose `RUN_STARTED` names a run the log does not hold.
    let provisional = false

    const publish = (): void => {
      if (runId !== null && !provisional) {
        publishSession({ threadId: start.threadId, runId, cursor: after }, request, onCursor)
      }
    }

    /**
     * Pay for a read that showed nothing, or give up on the run.
     */
    const spendBudget = async (applied: boolean, reason: unknown, live = false): Promise<void> => {
      if (applied) {
        stalled = 0
      } else if (!live) {
        stalled += 1
      }

      if (stalled > idleAttempts) {
        throw new ChatStreamStalledError(stalled, reason)
      }

      await waitForBackoff(applied ? 0 : attempt, request.signal)
      attempt = applied ? 1 : attempt + 1
    }

    for (;;) {
      const readState: {
        endReason: StreamEndReason | 'none'
        supersededBy: string | null
        live: boolean | null
        applied: boolean
        delivering: boolean
      } = {
        endReason: 'none',
        supersededBy: null,
        live: null,
        applied: false,
        delivering: false,
      }

      try {
        await read({
          url: withStreamCursor(streamUrl(start.threadId), runId, after, bounded),
          method: 'GET',
          signal: request.signal,
          headers,
          credentials,
          csrfToken,
          csrf,
          readIdleTimeout,
          onEvent: (event, frame) => {
            const sentinel = streamEnd(event, frame)

            if (sentinel !== null) {
              readState.endReason = sentinel.reason
              readState.supersededBy = sentinel.runId
              readState.live = sentinel.live

              return
            }

            const sequence = frameSequence(frame)

            if (sequence === null) {
              throw new Error('A resumable chat stream frame is missing its SSE id.')
            }

            const started = runStartedIn(event)

            // A `RUN_STARTED` at or below the cursor is a log narrated from the top, so the cursor rewinds
            // with it, and the rewind is published before the frame is applied.
            if (started !== null && sequence <= after) {
              runId = started
              after = sequence - 1
              publish()
            } else if (started !== null && runId === null) {
              runId = started
              provisional = true
            } else if (provisional) {
              runId = isSnapshot(event) ? null : runId
              provisional = false
            }

            // A reconnect may overlap the frame the last read already applied.
            if (sequence <= after) {
              return
            }

            readState.delivering = true
            request.onEvent(event, frame)
            readState.delivering = false

            after = sequence
            readState.applied = true
            publish()
          },
        })
      } catch (error) {
        // A throw from the caller's handler is the app's own failure, not a dropped connection.
        if (request.signal.aborted || readState.delivering) {
          throw error
        }

        if (!isTransientStreamError(error, refused)) {
          throw refused(error) ? toRequestError(error) : error
        }

        // A read that never reached the server leaves the bounded question unanswered, so the retry asks it again.
        await spendBudget(readState.applied, error)

        continue
      }

      // The read ended with no snapshot behind the `RUN_STARTED`, so the run it named is the one the log holds.
      if (provisional) {
        provisional = false
        publish()
      }

      if (readState.endReason === 'finished') {
        return
      }

      // The cursor is a sequence in a log nobody is writing any more, so the named run starts from the top.
      if (readState.endReason === 'superseded') {
        runId = readState.supersededBy
        after = -1
        attempt = 0
        // The reads spent on the run this one replaces were not spent on this one.
        stalled = 0
        publish()

        continue
      }

      // The catch-up reached the end of a run that had not finished, so there is a turn in flight to follow right away.
      if (bounded) {
        bounded = false
        attempt = 0

        continue
      }

      // The server reads the run's lease before it writes this sentinel, so waiting on a run it calls live is
      // not a stall. A server old enough to say nothing leaves the budget as the only way out.
      await spendBudget(readState.applied, null, readState.live === true)
    }
  }

  const connection: ChatConnection = async (request: ChatConnectionRequest) => {
    let session: ChatSession

    try {
      session = await openSession({
        url: typeof url === 'function' ? url() : url,
        body: request.body,
        signal: request.signal,
        headers,
        credentials,
        csrfToken,
        csrf,
      })
    } catch (error) {
      throw busyRun(error, request.body) ?? error
    }

    publishSession(session, request, onCursor)

    await follow(
      {
        threadId: session.threadId,
        runId: session.runId,
        cursor: session.cursor,
      },
      request,
    )
  }

  /**
   * Stop the run for good, which settles its log and releases its claim on the thread.
   */
  connection.cancel = async ({ threadId, runId }: ChatRunRef): Promise<void> => {
    // No signal: a page that is going away still wants the run it started to stop.
    const response = await fetch(
      cancelUrl(threadId, runId),
      requestInit({ method: 'POST', accept: 'application/json', headers, credentials, csrfToken, csrf }),
    )

    if (!response.ok) {
      throw toRequestError({ status: response.status, body: await response.text() })
    }
  }

  /**
   * Catch up on a thread with nothing to send, claiming no run of its own.
   */
  connection.attach = async (request: ChatAttachRequest): Promise<void> => {
    const session = request.session?.threadId === request.threadId ? request.session : null

    await follow(
      {
        threadId: request.threadId,
        runId: session?.runId ?? null,
        cursor: session?.cursor ?? -1,
      },
      request,
      true,
    )
  }

  return connection
}

/**
 * Get the stream route for a thread, filling the payload's template in with it.
 */
function streamEndpointFor(source: ChatSource, threadId: string): string {
  const template = source.streamEndpoint

  if (typeof template !== 'string' || template === '') {
    throw new Error('The chat payload does not carry a stream endpoint to resume from.')
  }

  return template.replace(THREAD_PLACEHOLDER, encodeURIComponent(threadId))
}

/**
 * Get the cancel route for a run, which this package registers beside the stream route it is named next to.
 */
function cancelEndpointFor(streamEndpoint: string, runId: string): string {
  return rewriteUrl(streamEndpoint, (parsed) => {
    if (!parsed.pathname.endsWith(STREAM_SUFFIX)) {
      throw new Error('The chat stream route is not one a cancel route can be derived from. Pass [cancelUrl].')
    }

    parsed.pathname = `${parsed.pathname.slice(0, -STREAM_SUFFIX.length)}/runs/${encodeURIComponent(runId)}/cancel`
    parsed.search = ''
  })
}

/**
 * Get the refusal for a thread another run is answering, or null where the refusal is something else.
 */
function busyRun(error: unknown, body: Record<string, unknown>): ChatThreadBusyError | null {
  if (!(error instanceof ChatRequestError) || error.status !== 409) {
    return null
  }

  const threadId = body.threadId

  if (typeof threadId !== 'string' || threadId === '') {
    return null
  }

  let payload: unknown

  try {
    payload = JSON.parse(error.body)
  } catch {
    return null
  }

  if (!isRecord(payload) || typeof payload.runId !== 'string') {
    return null
  }

  return new ChatThreadBusyError(threadId, payload.runId)
}

/**
 * Claim a run for the turn, and get the session it answers with.
 */
async function openSession({
  url,
  body,
  signal,
  headers,
  credentials,
  csrfToken,
  csrf,
}: {
  url: string
  body: Record<string, unknown>
  signal: AbortSignal
  headers?: Record<string, string>
  credentials?: RequestCredentials
  csrfToken?: string
  csrf: CsrfHeaders
}): Promise<ChatSession> {
  const response = await fetch(
    url,
    requestInit({ method: 'POST', accept: 'application/json', body, signal, headers, credentials, csrfToken, csrf }),
  )

  if (!response.ok) {
    throw toRequestError({ status: response.status, body: await response.text() })
  }

  return parseSession(await response.json())
}

/**
 * Parse the session the send route answered with.
 */
function parseSession(value: unknown): ChatSession {
  if (!isRecord(value) || typeof value.threadId !== 'string' || typeof value.runId !== 'string') {
    throw new Error('The chat endpoint did not return a resumable session.')
  }

  const cursor = numericCursor(value.cursor)

  if (cursor === null) {
    throw new Error('The chat endpoint returned a resumable session without a cursor.')
  }

  return { threadId: value.threadId, runId: value.runId, cursor }
}

/**
 * Announce the session to the store and to the caller.
 */
function publishSession(
  session: ChatSession,
  request: Pick<ChatConnectionRequest, 'onSessionChange'>,
  onCursor: ((session: ChatSession) => void) | undefined,
): void {
  request.onSessionChange?.(session)
  onCursor?.(session)
}

/**
 * Read the sentinel that says why the server stopped writing, or null for any other frame.
 */
function streamEnd(event: unknown, frame: ChatStreamFrame): StreamEnd | null {
  if (frame.event !== 'converse-stream-end') {
    return null
  }

  if (!isRecord(event) || !isStreamEndReason(event.reason)) {
    throw new Error('The chat stream sent an invalid converse-stream-end sentinel.')
  }

  // Only `superseded` carries a run, and it is the one fact the client cannot recover on its own.
  if (event.reason === 'superseded' && typeof event.runId !== 'string') {
    throw new Error('The chat stream sent a superseded converse-stream-end sentinel without a run.')
  }

  return {
    reason: event.reason,
    runId: typeof event.runId === 'string' ? event.runId : null,
    live: typeof event.live === 'boolean' ? event.live : null,
  }
}

/**
 * Determine if the value is a reason the stream may end with.
 */
function isStreamEndReason(value: unknown): value is StreamEndReason {
  return value === 'idle' || value === 'finished' || value === 'superseded'
}

/**
 * Determine if the event replaces the transcript rather than adding to it.
 */
function isSnapshot(event: unknown): boolean {
  return isRecord(event) && event.type === 'MESSAGES_SNAPSHOT'
}

/**
 * Get the run a `RUN_STARTED` names, which is the half of the cursor the client cannot invent.
 */
function runStartedIn(event: unknown): string | null {
  if (!isRecord(event) || event.type !== 'RUN_STARTED' || typeof event.runId !== 'string') {
    return null
  }

  return event.runId
}

/**
 * Add the cursor to the stream URL, asking for a bounded read where the caller is catching up.
 */
function withStreamCursor(url: string, runId: string | null, after: number, bounded: boolean): string {
  return rewriteUrl(url, (parsed) => {
    if (runId !== null) {
      parsed.searchParams.set('run', runId)
    }

    parsed.searchParams.set('after', String(after))

    if (bounded) {
      parsed.searchParams.set('follow', '0')
    }
  })
}

/**
 * Change a URL, keeping a relative one relative.
 */
function rewriteUrl(url: string, rewrite: (parsed: URL) => void): string {
  const absolute = /^[a-z][a-z0-9+.-]*:/i.test(url)
  const parsed = new URL(url, 'http://localhost')

  rewrite(parsed)

  return absolute ? parsed.toString() : `${parsed.pathname}${parsed.search}${parsed.hash}`
}

/**
 * Determine if the failure is one a reconnect may recover from.
 */
function isTransientStreamError(error: unknown, refused: (error: unknown) => error is StreamResponseFailure): boolean {
  if (error instanceof TypeError || error instanceof SseStreamIdleError) {
    return true
  }

  if (!refused(error)) {
    return false
  }

  return error.status === 408 || error.status === 425 || error.status === 429 || error.status >= 500
}

/**
 * Wait out the backoff for the attempt, with a little jitter on it.
 */
async function waitForBackoff(attempt: number, signal: AbortSignal): Promise<void> {
  const capped = Math.min(8000, 250 * 2 ** attempt)
  const delay = Math.min(8000, capped + Math.floor(Math.random() * capped * 0.25))

  await sleep(delay, signal)
}

/**
 * Sleep for the given delay, rejecting where the read is aborted.
 */
function sleep(delay: number, signal: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    signal.throwIfAborted()

    const abort = (): void => {
      clearTimeout(timeout)
      reject(signal.reason)
    }

    const timeout = setTimeout(() => {
      signal.removeEventListener('abort', abort)
      resolve()
    }, delay)

    signal.addEventListener('abort', abort, { once: true })
  })
}

/**
 * Determine if the value is an object this client may read fields from.
 */
function isRecord(value: unknown): value is Record<string, unknown> {
  return value !== null && typeof value === 'object'
}
