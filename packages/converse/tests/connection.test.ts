/**
 * The transport a payload's chat runs on, and the part of it that is Laravel's: turning a refused turn
 * into a `ChatRequestError` a form can read.
 */

import { afterEach, describe, expect, it, vi } from 'vitest'
import { connectionsFor } from '../src/connection'
import { ChatRequestError, toRequestError } from '../src/errors'
import type { ChatSource } from '../src/types'
import { FakeFailure, csrf, frame, isFailure, request, sessionResponse, type FakeReader } from './streamDoubles'

function payload(overrides: Partial<ChatSource> = {}): ChatSource {
  return {
    endpoint: '/chat/assistant',
    streamEndpoint: '/chat/assistant/:thread/stream',
    ...overrides,
  }
}

function finishedRead() {
  return vi.fn().mockImplementation(async ({ onEvent }: Parameters<FakeReader>[0]) => {
    onEvent({ reason: 'finished' }, frame(0, 'converse-stream-end', { reason: 'finished' }))
  })
}

afterEach(() => {
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
})

describe('the default connection', () => {
  it('can rejoin a run on reload and stop one', () => {
    const { connectionFor } = connectionsFor({ read: vi.fn(), csrf, isResponseFailure: isFailure })

    const connection = connectionFor(() => payload())

    expect(connection.attach).toBeInstanceOf(Function)
    expect(connection.cancel).toBeInstanceOf(Function)
  })

  it('reads the payload per turn, so a replaced one is followed', async () => {
    const fetch = vi
      .fn()
      .mockImplementation(async () => sessionResponse({ threadId: 'conv-1', runId: 'run-1', cursor: -1 }))

    vi.stubGlobal('fetch', fetch)

    const read = finishedRead()
    const { connectionFor } = connectionsFor({ read, csrf, isResponseFailure: isFailure })

    let source = payload()
    const connection = connectionFor(() => source)

    await connection(request())
    source = payload({ endpoint: '/chat/other', streamEndpoint: '/chat/other/:thread/stream' })
    await connection(request())

    expect(fetch.mock.calls.map((call) => call[0])).toEqual(['/chat/assistant', '/chat/other'])
    expect(read.mock.calls.map((call) => call[0].url)).toEqual([
      '/chat/assistant/conv-1/stream?run=run-1&after=-1',
      '/chat/other/conv-1/stream?run=run-1&after=-1',
    ])
  })

  it('forwards the headers, credentials and CSRF token it was built with', async () => {
    const fetch = vi.fn().mockResolvedValue(sessionResponse({ threadId: 'conv-1', runId: 'run-1', cursor: -1 }))

    vi.stubGlobal('fetch', fetch)

    const read = finishedRead()
    const { connectionFor } = connectionsFor({ read, csrf, isResponseFailure: isFailure })

    await connectionFor(() => payload(), {
      headers: { 'X-Persona': 'terse' },
      credentials: 'include',
      csrfToken: 'token-1',
    })(request())

    expect(fetch.mock.calls[0][1]).toMatchObject({
      credentials: 'include',
      headers: { 'X-CSRF-TOKEN': 'token-1', 'X-Persona': 'terse' },
    })
    expect(read.mock.calls[0][0]).toMatchObject({
      headers: { 'X-Persona': 'terse' },
      credentials: 'include',
      csrfToken: 'token-1',
    })
  })

  it("reports a refused read through the adapter's own failure predicate", async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(sessionResponse({ threadId: 'conv-1', runId: 'run-1', cursor: -1 })),
    )

    const read = vi.fn().mockRejectedValue(new FakeFailure(422, JSON.stringify({ message: 'That is too long.' })))
    const { connectionFor } = connectionsFor({ read, csrf, isResponseFailure: isFailure })

    await expect(connectionFor(() => payload())(request())).rejects.toMatchObject({
      name: 'ChatRequestError',
      status: 422,
      message: 'That is too long.',
    })
  })
})

describe('a refused turn', () => {
  it('becomes a ChatRequestError carrying the validation errors of a 422', () => {
    const error = toRequestError({
      status: 422,
      body: JSON.stringify({
        message: 'The message field is required.',
        errors: { message: ['Required.'] },
      }),
    })

    expect(error).toMatchObject({
      name: 'ChatRequestError',
      status: 422,
      message: 'The message field is required.',
      errors: { message: ['Required.'] },
    })
  })

  it('carries the approvals a 409 says are still pending', () => {
    const approvals = [{ id: 'call-1', tool: 'send_email', arguments: { to: 'a@b.com' } }]

    const error = toRequestError({ status: 409, body: JSON.stringify({ message: 'Stale.', approvals }) })

    expect(error).toBeInstanceOf(ChatRequestError)
    expect(error.isApprovalMismatch).toBe(true)
    expect(error.approvals).toEqual(approvals)
  })

  it('is not an approval mismatch for any other status', () => {
    const error = toRequestError({ status: 500, body: JSON.stringify({ message: 'Boom.' }) })

    expect(error.isApprovalMismatch).toBe(false)
  })

  it('falls back to a message naming the status when the body is not JSON', () => {
    expect(toRequestError({ status: 500, body: '<html>Server Error</html>' })).toMatchObject({
      status: 500,
      message: 'The chat endpoint failed with status 500.',
      errors: {},
      approvals: [],
    })
  })

  it('falls back to that message when the body is JSON without one', () => {
    expect(toRequestError({ status: 503, body: JSON.stringify({ errors: {} }) })).toMatchObject({
      message: 'The chat endpoint failed with status 503.',
    })
  })
})
