/**
 * The renderless component's contract, where Vue's prop resolution can differ from the composable's.
 */

import { describe, expect, it } from 'vitest'
import Chat from '../src/Chat.vue'

type PropOptions = { type?: unknown; default?: unknown }

const props = (Chat as unknown as { props: Record<string, PropOptions> }).props

describe('the anchorPrompts prop', () => {
  // Boolean-typed, so an absent prop would cast to false without the default.
  it('defaults to true rather than casting to false', () => {
    expect(props.anchorPrompts.default).toBe(true)
  })
})

describe('the queue prop', () => {
  // An absent prop must leave the store's own default in charge, not a value Vue filled in.
  it('stays undefined when a page does not pass it', () => {
    expect(props.queue).toBeDefined()
    expect('default' in props.queue).toBe(true)
    expect(props.queue.default).toBeUndefined()
  })
})

describe('the options it forwards to useChat', () => {
  // A prop Vue does not know about is dropped silently, which is the failure this guards.
  it('declares the options it forwards', () => {
    const forwarded = [
      'attachments',
      'queue',
      'history',
      'connection',
      'headers',
      'csrfToken',
      'credentials',
      'onEvent',
      'onFinish',
      'onError',
    ]

    expect(Object.keys(props)).toEqual(expect.arrayContaining(forwarded))
  })

  // The server drops anything outside the turn, so the component offers nothing to send there.
  it('takes no per-turn data', () => {
    expect(Object.keys(props)).not.toContain('data')
  })
})
