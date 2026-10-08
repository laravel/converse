import {
  ChatRequestError,
  ChatStreamStalledError,
  ChatThreadBusyError,
  SseStreamIdleError,
  toRequestError,
  type StreamResponseFailure,
} from './errors'
import { isStreamResponseError, requestInit } from './eventStream'
import { frameSequence, numericOffset } from './session'
import type { ConnectionOptions, CsrfHeaders, JsonEventStreamReader } from './streamReader'
import type {
  ChatAcceptedTurn,
  ChatAttachRequest,
  ChatConnection,
  ChatConnectionRequest,
  ChatRunRef,
  ChatSession,
  ChatSource,
  ChatStreamFrame,
  ChatStreamPosition,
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
 * The options a resumable connection takes beside its payload.
 */
export type ResumableConnectionOptions = ConnectionOptions & {
  onOffset?: (session: ChatSession) => void
  /**
   * How many reads in a row may fail before the connection stops following the thread.
   */
  idleAttempts?: number
  /**
   * How long, in milliseconds, a read waits for the next frame. Defaults to the follow window the stream route
   * advertises plus five seconds, or 45 seconds where it advertises none.
   */
  readIdleTimeout?: number
}

/**
 * What a following read needs from the request it is serving.
 */
type FollowRequest = Pick<ChatAttachRequest, 'signal' | 'onEvent' | 'onUpToDate'>

/**
 * What one read of the stream ended with.
 */
type ReadState = {
  end: ChatStreamPosition | null
  failure: unknown
  applied: boolean
  delivering: boolean
}

/**
 * How many reads in a row may fail before the connection gives up.
 */
const DEFAULT_IDLE_ATTEMPTS = 5

/**
 * The most, in milliseconds, a follower waits before reconnecting, so tabs whose reads ended together spread out.
 */
const RECONNECT_JITTER = 250

/**
 * What a stream endpoint carries where the thread id belongs.
 */
const THREAD_PLACEHOLDER = ':thread'

/**
 * The suffix the package's stream route ends on, which the cancel route beside it replaces.
 */
const STREAM_SUFFIX = '/stream'

/**
 * Build the configuration for a resumable connection from the payload the server rendered.
 */
export function resumableConnectionConfig(
  source: ChatSource | (() => ChatSource),
  options: ResumableConnectionOptions = {},
): Omit<ResumableConnectionConfig, 'read' | 'csrf' | 'isResponseFailure'> {
  const read = (): ChatSource => (typeof source === 'function' ? source() : source)

  return {
    ...options,
    url: () => read().endpoint,
    streamUrl: (threadId) => streamEndpointFor(read(), threadId),
  }
}

/**
 * Create a connection that sends turns and follows a thread's durable stream, reconnecting where it is cut off.
 */
export function createResumableConnection({
  url,
  streamUrl,
  read,
  csrf,
  isResponseFailure = isStreamResponseError,
  onOffset,
  headers,
  credentials,
  csrfToken,
  idleAttempts = DEFAULT_IDLE_ATTEMPTS,
  readIdleTimeout,
}: ResumableConnectionConfig): ChatConnection {
  // Counted so a read that found nothing live while a send claimed the thread is followed by another.
  let sends = 0

  /**
   * Determine if the error is a response the server refused.
   */
  const refused = (error: unknown): error is StreamResponseFailure => isResponseFailure(error)

  /**
   * Read the thread's stream once from the offset, handing each new frame over and moving the offset past it.
   */
  const readOnce = async (
    threadId: string,
    position: { offset: number; bounded: boolean },
    request: FollowRequest,
  ): Promise<ReadState> => {
    const readState: ReadState = { end: null, failure: null, applied: false, delivering: false }
    // The interrupts that close a snapshot travel under the snapshot's own position.
    let snapshotAt: number | null = null

    try {
      await read({
        url: withStreamOffset(streamUrl(threadId), position.offset, position.bounded),
        method: 'GET',
        signal: request.signal,
        headers,
        credentials,
        csrfToken,
        csrf,
        readIdleTimeout,
        onEvent: (event, frame) => {
          const end = streamEnd(event, frame)

          if (end !== null) {
            readState.end = end

            return
          }

          const sequence = frameSequence(frame)

          if (sequence === null) {
            throw new Error('A resumable chat stream frame is missing its SSE id.')
          }

          // A reconnect may overlap the frame the last read already applied.
          if (sequence <= position.offset && sequence !== snapshotAt) {
            return
          }

          snapshotAt = isSnapshot(event) ? sequence : null

          readState.delivering = true
          request.onEvent(event, frame)
          readState.delivering = false

          position.offset = sequence
          readState.applied = true
          onOffset?.({ threadId, offset: sequence })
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

      readState.failure = error
    }

    return readState
  }

  /**
   * Follow the thread's stream from the offset until the signal is aborted, catching up with a bounded read first.
   */
  const follow = async (threadId: string, offset: number, request: FollowRequest): Promise<void> => {
    const position = { offset, bounded: true }
    let attempt = 0
    // The budget rather than the backoff: `attempt` shapes how long to wait, this whether to wait at all.
    let failures = 0

    for (;;) {
      request.signal.throwIfAborted()

      const sendsBefore = sends
      const readState = await readOnce(threadId, position, request)

      // A read that failed or was cut off before its sentinel left the bounded question unanswered, so the
      // retry asks it again. One that applied a frame was progress, which the budget starts over from.
      if (readState.end === null) {
        failures = readState.applied ? 0 : failures + 1

        if (failures > idleAttempts) {
          throw new ChatStreamStalledError(failures, readState.failure)
        }

        await waitForBackoff(readState.applied ? 0 : attempt, request.signal)
        attempt = readState.applied ? 1 : attempt + 1

        continue
      }

      failures = 0
      attempt = 0

      if (readState.end.offset > position.offset) {
        position.offset = readState.end.offset
        onOffset?.({ threadId, offset: position.offset })
      }

      request.onUpToDate?.({ offset: position.offset, live: readState.end.live })

      // Nothing live is the end of the follow, unless a send claimed the thread after the server last looked.
      if (!readState.end.live && sends === sendsBefore) {
        return
      }

      // The catch-up goes straight on to following; a follow that ran out its window waits a little first.
      if (!position.bounded) {
        await sleep(Math.floor(Math.random() * RECONNECT_JITTER), request.signal)
      }

      position.bounded = false
    }
  }

  const connection: ChatConnection = async (request: ChatConnectionRequest) => {
    try {
      return await openTurn({
        url: typeof url === 'function' ? url() : url,
        body: request.body,
        signal: request.signal,
        headers,
        credentials,
        csrfToken,
        csrf,
      })
    } catch (error) {
      throw busyThread(error) ?? error
    } finally {
      sends += 1
    }
  }

  /**
   * Stop the run for good, which settles it on the thread's stream and releases its claim on the thread.
   */
  connection.cancel = async ({ threadId, runId }: ChatRunRef): Promise<void> => {
    // No signal: a page that is going away still wants the run it started to stop.
    const response = await fetch(
      cancelEndpointFor(streamUrl(threadId), runId),
      requestInit({ method: 'POST', accept: 'application/json', headers, credentials, csrfToken, csrf }),
    )

    if (!response.ok) {
      throw toRequestError({ status: response.status, body: await response.text() })
    }
  }

  /**
   * Follow a thread's stream from the offset, every run on it included.
   */
  connection.attach = (request: ChatAttachRequest): Promise<void> => follow(request.threadId, request.offset, request)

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
      throw new Error('The chat stream route is not one a cancel route can be derived from.')
    }

    parsed.pathname = `${parsed.pathname.slice(0, -STREAM_SUFFIX.length)}/runs/${encodeURIComponent(runId)}/cancel`
    parsed.search = ''
  })
}

/**
 * Get the refusal for a thread another run is answering, or null where the refusal is something else.
 */
function busyThread(error: unknown): ChatThreadBusyError | null {
  if (!(error instanceof ChatRequestError) || error.status !== 409) {
    return null
  }

  let payload: unknown

  try {
    payload = JSON.parse(error.body)
  } catch {
    return null
  }

  // A duplicate or a run that settled before the server could name it names no run to wait for.
  if (!isRecord(payload) || typeof payload.threadId !== 'string' || typeof payload.runId !== 'string') {
    return null
  }

  const offset = numericOffset(payload.offset)

  return offset === null ? null : new ChatThreadBusyError(payload.threadId, payload.runId, offset)
}

/**
 * Send the turn, and get the run the server accepted it as.
 */
async function openTurn({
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
}): Promise<ChatAcceptedTurn> {
  const response = await fetch(
    url,
    requestInit({ method: 'POST', accept: 'application/json', body, signal, headers, credentials, csrfToken, csrf }),
  )

  if (!response.ok) {
    throw toRequestError({ status: response.status, body: await response.text() })
  }

  return parseAcceptedTurn(await response.json())
}

/**
 * Parse the turn the send route accepted.
 */
function parseAcceptedTurn(value: unknown): ChatAcceptedTurn {
  if (!isRecord(value) || typeof value.threadId !== 'string' || typeof value.runId !== 'string') {
    throw new Error('The chat endpoint did not return an accepted turn.')
  }

  const offset = numericOffset(value.offset)

  if (offset === null) {
    throw new Error('The chat endpoint returned an accepted turn without an offset.')
  }

  return { threadId: value.threadId, runId: value.runId, offset }
}

/**
 * Read the sentinel that says the read caught up, or null for any other frame.
 */
function streamEnd(event: unknown, frame: ChatStreamFrame): ChatStreamPosition | null {
  if (frame.event !== 'converse-stream-end') {
    return null
  }

  const offset = isRecord(event) ? numericOffset(event.offset) : null

  if (!isRecord(event) || event.reason !== 'up-to-date' || offset === null || typeof event.live !== 'boolean') {
    throw new Error('The chat stream sent an invalid converse-stream-end sentinel.')
  }

  return { offset, live: event.live }
}

/**
 * Determine if the event replaces the transcript rather than adding to it.
 */
function isSnapshot(event: unknown): boolean {
  return isRecord(event) && event.type === 'MESSAGES_SNAPSHOT'
}

/**
 * Add the offset to the stream URL, asking for a bounded read where the caller is catching up.
 */
function withStreamOffset(url: string, offset: number, bounded: boolean): string {
  return rewriteUrl(url, (parsed) => {
    parsed.searchParams.set('offset', String(offset))
    parsed.searchParams.set('follow', bounded ? '0' : '1')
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
