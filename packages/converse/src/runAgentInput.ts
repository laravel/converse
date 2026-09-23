import type { ApprovalDecision } from './types'

/**
 * A turn either says something or answers a pause, never both.
 */
export type TurnFields =
  | { message: string; messageId: string; attachments?: string[] }
  | { decisions: Record<string, ApprovalDecision> }

/**
 * What one turn is encoded against, beyond the turn itself.
 */
export type TurnContext = {
  threadId: string | null
  runId: string
  data?: Record<string, unknown>
  warn: (message: string) => void
}

/**
 * The fields the store sets itself, which a caller's `data` may not.
 */
const RESERVED_FIELDS = ['threadId', 'runId', 'messages', 'resume', 'attachments']

/**
 * Encode one turn as AG-UI's `RunAgentInput`.
 */
export function runAgentInput(
  fields: TurnFields,
  { threadId, runId, data, warn }: TurnContext,
): Record<string, unknown> {
  return {
    tools: [],
    context: [],
    forwardedProps: {},
    ...requestData(data, warn),
    ...turnInput(fields, warn),
    threadId,
    // A plain AG-UI backend echoes this back on `RUN_STARTED`; the durable route names the run itself.
    runId,
  }
}

/**
 * Encode what the turn carries, being a message to send or the decisions that answer a pause.
 */
function turnInput(fields: TurnFields, warn: (message: string) => void): Record<string, unknown> {
  if ('decisions' in fields) {
    return { messages: [], resume: resumeEntries(fields.decisions, warn) }
  }

  // Only the newest message travels, since the server loads the rest of the transcript itself.
  return {
    messages: [{ id: fields.messageId, role: 'user', content: fields.message }],
    // Not part of `RunAgentInput`, which inlines files as content parts rather than posting ids.
    ...(fields.attachments === undefined ? {} : { attachments: fields.attachments }),
  }
}

/**
 * Encode the decisions as AG-UI's resume entries.
 */
function resumeEntries(
  decisions: Record<string, ApprovalDecision>,
  warn: (message: string) => void,
): Record<string, unknown>[] {
  return Object.entries(decisions).map(([interruptId, decision]) => ({
    interruptId,
    status: 'resolved',
    payload: resumePayload(interruptId, decision, warn),
  }))
}

/**
 * Encode one decision as the payload of a resume entry.
 */
function resumePayload(
  interruptId: string,
  decision: ApprovalDecision,
  warn: (message: string) => void,
): Record<string, unknown> {
  if (decision.action === 'reject') {
    return {
      approved: false,
      ...(decision.result === undefined ? {} : { result: decision.result }),
    }
  }

  if (decision.action === 'modify') {
    warn(
      `AG-UI's resume cannot express a modified tool call, so "${interruptId}" ` +
        'was sent as an approval with its arguments alongside.',
    )

    return { approved: true, arguments: decision.arguments }
  }

  return { approved: true }
}

/**
 * Take the caller's data for one turn, dropping the fields the store owns.
 */
function requestData(
  data: Record<string, unknown> | undefined,
  warn: (message: string) => void,
): Record<string, unknown> {
  const merged = { ...data }
  const reserved = RESERVED_FIELDS.filter((field) => field in merged)

  if (reserved.length === 0) {
    return merged
  }

  warn(`\`data\` may not set ${reserved.join(', ')}, which the store sets itself, so they were ignored.`)

  for (const field of reserved) {
    delete merged[field]
  }

  return merged
}
