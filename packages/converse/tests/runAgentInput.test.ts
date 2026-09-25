/**
 * What the store posts, checked against AG-UI's own schema.
 *
 * `@ag-ui/core` is a devDependency and never ships: it pulls in zod, which a
 * chat client has no business putting in an application's bundle. Borrowing its
 * schema in a test buys the guarantee without the weight — if the protocol
 * changes shape, this fails here rather than at a backend that is not ours.
 */

import { RunAgentInputSchema } from '@ag-ui/core'
import { describe, expect, it } from 'vitest'
import { createChat } from '../src/chat'
import type { ChatConnectionRequest, ChatSource } from '../src/types'

function capture(): {
  bodies: Record<string, unknown>[]
  connection: (r: ChatConnectionRequest) => Promise<void>
} {
  const bodies: Record<string, unknown>[] = []

  return {
    bodies,
    connection: async (request) => {
      bodies.push(request.body)

      request.onEvent({
        type: 'RUN_FINISHED',
        threadId: 'conv-1',
        runId: 'run-1',
      })
    },
  }
}

function chat(source: ChatSource = { endpoint: '/chat', threadId: 'conv-1' }) {
  const { bodies, connection } = capture()

  return { bodies, store: createChat({ source: () => source, connection }) }
}

describe('the request body', () => {
  it('is a valid RunAgentInput for a new turn', async () => {
    const { bodies, store } = chat()

    await store.send('Hello')

    expect(() => RunAgentInputSchema.parse(bodies[0])).not.toThrow()
  })

  // AG-UI requires a thread id, but Converse mints one for a first turn rather than trusting the browser's.
  it('sends a null thread id for a thread the server has not named yet', async () => {
    const { bodies, store } = chat({ endpoint: '/chat' })

    await store.send('Hello')

    expect(bodies[0].threadId).toBeNull()
  })

  it('is a valid RunAgentInput for a resume', async () => {
    const { bodies, store } = chat({
      endpoint: '/chat',
      threadId: 'conv-1',
    })

    await store.respond({ 'call-1': { action: 'approve' } })

    expect(() => RunAgentInputSchema.parse(bodies[0])).not.toThrow()
    expect(bodies[0]).toMatchObject({
      resume: [
        {
          interruptId: 'call-1',
          status: 'resolved',
          payload: { approved: true },
        },
      ],
    })
  })

  it('sends a rejection as a plain refusal, with nothing else for the server to drop', async () => {
    const { bodies, store } = chat()

    await store.reject('call-1')

    expect(() => RunAgentInputSchema.parse(bodies[0])).not.toThrow()
    expect(bodies[0].resume).toEqual([{ interruptId: 'call-1', status: 'resolved', payload: { approved: false } }])
  })

  it('keeps attachment ids as the one field outside the protocol', async () => {
    const { bodies, connection } = capture()
    const store = createChat({
      source: () => ({ endpoint: '/chat', threadId: 'conv-1' }),
      connection,
      attachments: () => [{ id: 'file-1', filename: 'a.txt', mediaType: null, url: null }],
    })

    await store.send('Hello')

    // `RunAgentInputSchema` strips unknown keys rather than throwing, so the claim is stated as the diff.
    const parsed = RunAgentInputSchema.parse(bodies[0]) as Record<string, unknown>
    const dropped = Object.keys(bodies[0]).filter((key) => !(key in parsed))

    expect(dropped).toEqual(['attachments'])
    expect(bodies[0].attachments).toEqual(['file-1'])
  })
})
