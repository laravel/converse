/**
 * What the store posts, checked against AG-UI's own schema.
 *
 * `@ag-ui/core` is a devDependency and never ships: it pulls in zod, which a
 * chat client has no business putting in an application's bundle. Borrowing its
 * schema in a test buys the guarantee without the weight — if the protocol
 * changes shape, this fails here rather than at a backend that is not ours.
 */

import { RunAgentInputSchema } from '@ag-ui/core'
import { describe, expect, it, vi } from 'vitest'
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

  it("keeps the application's own fields out of the way", async () => {
    const { bodies, connection } = capture()
    const store = createChat({
      source: () => ({ endpoint: '/chat', threadId: 'conv-1' }),
      connection,
      attachments: () => [{ id: 'file-1', filename: 'a.txt', mediaType: null, url: null }],
      data: () => ({ provider: 'openai' }),
    })

    await store.send('Hello')

    /*
     * Extra keys are ours, not the protocol's. `RunAgentInputSchema` is a zod object in `strip` mode, so it
     * cannot throw for an unknown key — asserting it does not is asserting nothing. What it does instead is
     * drop them, so the claim is stated as the diff: exactly our two keys are the ones the protocol does not
     * know, and everything else the store posted came back out of `parse` as the protocol's own.
     */
    const parsed = RunAgentInputSchema.parse(bodies[0]) as Record<string, unknown>
    // Sorted, since which of the two the body happens to spread first is not part of the claim.
    const dropped = Object.keys(bodies[0])
      .filter((key) => !(key in parsed))
      .toSorted()

    expect(dropped).toEqual(['attachments', 'provider'])
    expect(bodies[0]).toMatchObject({
      attachments: ['file-1'],
      provider: 'openai',
    })
  })

  it('drops the fields the store sets itself from the caller data, and warns', async () => {
    const { bodies, connection } = capture()
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
    const store = createChat({
      source: () => ({ endpoint: '/chat', threadId: 'conv-1' }),
      connection,
      dev: true,
      data: () => ({ resume: [{ interruptId: 'x' }], attachments: ['forged'], threadId: 'other', provider: 'openai' }),
    })

    await store.send('Hello')

    expect(bodies[0].resume).toBeUndefined()
    expect(bodies[0].attachments).toBeUndefined()
    expect(bodies[0].threadId).toBe('conv-1')
    expect(bodies[0].provider).toBe('openai')
    expect(warn).toHaveBeenCalledWith(
      expect.stringContaining('[Converse] `data` may not set threadId, resume, attachments'),
    )

    warn.mockRestore()
  })
})
