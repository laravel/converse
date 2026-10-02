/**
 * The resumable transport driven through this package's own event stream reader against a stubbed `fetch`,
 * since the other transport tests inject a reader double.
 */

import { afterEach, expect, it, vi } from 'vitest'
import { resumableConnection } from '../src/connection'
import type { AgUiEvent, ChatSession } from '../src/types'

function sessionResponse(): Response {
  return new Response(JSON.stringify({ threadId: 'conv-1', runId: 'run-1', cursor: -1 }), {
    status: 202,
    headers: { 'Content-Type': 'application/json' },
  })
}

function streamResponse(body: string, headers: Record<string, string> = {}): Response {
  return new Response(body, {
    headers: {
      'Content-Type': 'text/event-stream',
      'X-Converse-Follow-Window-Milliseconds': '1000',
      ...headers,
    },
  })
}

function stubFetch(stream: Response): ReturnType<typeof vi.fn> {
  const fetch = vi
    .fn()
    .mockImplementation((url: string) => Promise.resolve(String(url).includes('/stream') ? stream : sessionResponse()))

  vi.stubGlobal('fetch', fetch)

  return fetch
}

function turn(events: unknown[], sessions: ChatSession[]) {
  return {
    body: { threadId: 'conv-1' },
    signal: new AbortController().signal,
    onEvent: (event: AgUiEvent): void => {
      events.push(event)
    },
    onSessionChange: (session: ChatSession): void => {
      sessions.push(session)
    },
  }
}

const connection = resumableConnection({
  endpoint: '/chat/assistant',
  streamEndpoint: '/chat/assistant/:thread/stream',
})

afterEach(() => {
  vi.unstubAllGlobals()
})

it('follows a run through the default reader, taking its cursor from the SSE id', async () => {
  const fetch = stubFetch(
    streamResponse(
      [
        'id: 7\n',
        'data: {"type":"RUN_STARTED","threadId":"conv-1","runId":"run-1"}\n\n',
        'id: 8\n',
        'data: {"type":"TEXT_MESSAGE_CONTENT","messageId":"m-1","delta":"Hi"}\n\n',
        'event: converse-stream-end\n',
        'data: {"reason":"finished"}\n\n',
      ].join(''),
      {},
    ),
  )

  const events: unknown[] = []
  const sessions: ChatSession[] = []

  await connection(turn(events, sessions))

  const read = fetch.mock.calls.find((call) => String(call[0]).includes('/stream'))

  expect(read?.[0]).toBe('/chat/assistant/conv-1/stream?run=run-1&after=-1')
  expect(read?.[1]).toMatchObject({ method: 'GET' })
  expect(read?.[1]).not.toHaveProperty('body')
  expect(events).toEqual([
    { type: 'RUN_STARTED', threadId: 'conv-1', runId: 'run-1' },
    { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm-1', delta: 'Hi' },
  ])
  expect(sessions[sessions.length - 1]).toEqual({ threadId: 'conv-1', runId: 'run-1', cursor: 8 })
})
