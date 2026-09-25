import type { ChatResume, ChatSession, ChatStreamFrame } from './types'

/**
 * The run a browser is following, and how far through its log it has read.
 */
export class SessionTracker {
  protected session: ChatSession | null

  // A store that has just mounted has rendered no frame of the run it names, so it reads from the start.
  protected highestAppliedFrameIndex = -1

  constructor(
    resume: ChatResume | null | undefined,
    protected onChange: (session: ChatSession | null) => void,
  ) {
    // Absent and null say the same thing: the page named no run, so there is nothing to rejoin.
    this.session =
      resume === undefined || resume === null
        ? null
        : {
            threadId: resume.threadId,
            runId: resume.runId,
            cursor: -1,
          }
  }

  /**
   * Get the run being followed, or null where this browser is following none.
   */
  public current(): ChatSession | null {
    return this.session
  }

  /**
   * Take the run the server named, over whatever this browser had kept.
   */
  public adoptResume(resume: ChatResume): void {
    if (this.session?.threadId === resume.threadId && this.session.runId === resume.runId) {
      return
    }

    this.session = {
      threadId: resume.threadId,
      runId: resume.runId,
      cursor: -1,
    }
    this.highestAppliedFrameIndex = -1

    this.onChange(this.session)
  }

  /**
   * Adopt the session the transport reported, and determine if it moved.
   */
  public adoptSession(session: ChatSession): boolean {
    if (sameSession(this.session, session)) {
      return false
    }

    const rewound =
      this.session === null || this.session.runId !== session.runId || session.cursor < this.session.cursor

    this.session = { ...session }
    this.highestAppliedFrameIndex = rewound ? session.cursor : Math.max(this.highestAppliedFrameIndex, session.cursor)

    this.onChange(this.session)

    return true
  }

  /**
   * Determine if the frame is newer than the last one applied, recording it where it is.
   */
  public shouldApplyFrame(frame: ChatStreamFrame | undefined): boolean {
    const sequence = frameSequence(frame)

    if (sequence === null) {
      return true
    }

    if (sequence <= this.highestAppliedFrameIndex) {
      return false
    }

    this.highestAppliedFrameIndex = sequence

    if (this.session !== null && this.session.cursor !== sequence) {
      this.session = { ...this.session, cursor: sequence }
      this.onChange(this.session)
    }

    return true
  }

  /**
   * Forget the run this browser was following.
   */
  public clear(): void {
    if (this.session === null && this.highestAppliedFrameIndex === -1) {
      return
    }

    this.session = null
    this.highestAppliedFrameIndex = -1

    this.onChange(null)
  }
}

/**
 * Get the frame's place in the log it was read from, or null where it has none.
 */
export function frameSequence(frame: ChatStreamFrame | undefined): number | null {
  return numericCursor(frame?.id)
}

/**
 * Read a cursor that may have arrived as a number or a string.
 */
export function numericCursor(value: unknown): number | null {
  const cursor = typeof value === 'string' && value !== '' ? Number(value) : value

  if (typeof cursor !== 'number' || !Number.isInteger(cursor)) {
    return null
  }

  return cursor
}

/**
 * Determine if the two sessions name the same place in the same run.
 */
function sameSession(current: ChatSession | null, incoming: ChatSession | null): boolean {
  return (
    current?.threadId === incoming?.threadId &&
    current?.runId === incoming?.runId &&
    current?.cursor === incoming?.cursor
  )
}
