/**
 * The draft lives in the core composer, not in the adapter.
 *
 * `composer.test.ts` in core covers what a draft does; this covers the one thing React adds:
 * subscribing to the composer so typing re-renders, rather than mirroring the draft in state.
 */

import { createChat, type ChatConnection, type ChatStore } from '@laravel/converse'
import { act, cleanup, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it } from 'vitest'
import { useChatComposer } from '../src/hooks/use-chat-composer'

const neverResolves: ChatConnection = () => new Promise(() => {})

let latest: ReturnType<typeof useChatComposer>

function Harness({ chat }: { chat: ChatStore }) {
  const composer = useChatComposer(chat)

  latest = composer

  return <span data-testid="draft">{composer.draft}</span>
}

function renderComposer() {
  const chat = createChat({
    source: () => ({ endpoint: '/chat' }),
    connection: neverResolves,
  })

  render(<Harness chat={chat} />)

  return chat
}

afterEach(cleanup)

describe('the draft', () => {
  it('re-renders as it is typed', () => {
    renderComposer()

    act(() => latest.setDraft('Half a thought'))

    expect(screen.getByTestId('draft').textContent).toBe('Half a thought')
  })

  it('reads the composer rather than a mirror of it, so clearing is visible', () => {
    renderComposer()

    act(() => latest.setDraft('Sent'))
    act(() => latest.clear())

    expect(screen.getByTestId('draft').textContent).toBe('')
  })

  it('keeps one composer across re-renders', () => {
    renderComposer()

    const first = latest.composer

    act(() => latest.setDraft('Typed'))

    expect(latest.composer).toBe(first)
  })
})
