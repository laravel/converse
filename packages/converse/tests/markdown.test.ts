/**
 * The only code in this repository that writes HTML, and therefore the only
 * place a model could put markup on the page. The escaping cases are the point;
 * the block cases are here so a refactor cannot quietly trade them away.
 */

import { describe, expect, it } from 'vitest'
import { renderStreamingMarkdown } from '../src/markdown'

describe('escaping', () => {
  it('escapes a tag the model wrote rather than emitting it', () => {
    expect(renderStreamingMarkdown('<script>alert(1)</script>')).toBe('<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>')
  })

  it('escapes an image with an inline handler', () => {
    expect(renderStreamingMarkdown('<img src=x onerror=alert(1)>')).toBe('<p>&lt;img src=x onerror=alert(1)&gt;</p>')
  })

  it('escapes quotes and ampersands in prose', () => {
    expect(renderStreamingMarkdown('He said "hi" & left')).toBe('<p>He said &quot;hi&quot; &amp; left</p>')
  })

  it('escapes markup inside a code span rather than rendering it', () => {
    expect(renderStreamingMarkdown('`<b>not bold</b>`')).toBe('<p><code>&lt;b&gt;not bold&lt;/b&gt;</code></p>')
  })

  it('escapes markup inside a fenced block', () => {
    expect(renderStreamingMarkdown('```\n<script>x</script>\n```')).toBe(
      '<pre><code>&lt;script&gt;x&lt;/script&gt;</code></pre>',
    )
  })

  it('escapes a tag used as a link label', () => {
    expect(renderStreamingMarkdown('[<img src=x onerror=alert(1)>](https://a.com)')).toBe(
      '<p><a href="https://a.com" target="_blank" rel="noopener noreferrer">&lt;img src=x onerror=alert(1)&gt;</a></p>',
    )
  })
})

describe('link schemes', () => {
  it('links http and https', () => {
    expect(renderStreamingMarkdown('[Laravel](https://laravel.com)')).toBe(
      '<p><a href="https://laravel.com" target="_blank" rel="noopener noreferrer">Laravel</a></p>',
    )
  })

  it('links mailto', () => {
    expect(renderStreamingMarkdown('[mail](mailto:a@b.com)')).toBe(
      '<p><a href="mailto:a@b.com" target="_blank" rel="noopener noreferrer">mail</a></p>',
    )
  })

  it('refuses a javascript: url, leaving the source literal', () => {
    expect(renderStreamingMarkdown('[click](javascript:alert)')).toBe('<p>[click](javascript:alert)</p>')
  })

  it('refuses a data: url, leaving the source literal', () => {
    expect(renderStreamingMarkdown('[click](data:text/html,<b>x</b>)')).toBe(
      '<p>[click](data:text/html,&lt;b&gt;x&lt;/b&gt;)</p>',
    )
  })

  it('cannot be closed out of the href attribute', () => {
    expect(renderStreamingMarkdown('[x](https://a.com" onmouseover="alert(1))')).toBe(
      '<p>[x](https://a.com&quot; onmouseover=&quot;alert(1))</p>',
    )
  })

  it('keeps an escaped ampersand in a query string linkable', () => {
    expect(renderStreamingMarkdown('[q](https://a.com/?a=1&b=2)')).toBe(
      '<p><a href="https://a.com/?a=1&amp;b=2" target="_blank" rel="noopener noreferrer">q</a></p>',
    )
  })
})

describe('text that is still arriving', () => {
  it('closes a fence the stream never closed', () => {
    expect(renderStreamingMarkdown('```php\n$a = 1;')).toBe('<pre><code>$a = 1;</code></pre>')
  })

  it('leaves an unclosed bold delimiter literal', () => {
    expect(renderStreamingMarkdown('**half arrived')).toBe('<p>**half arrived</p>')
  })

  it('leaves an unclosed code delimiter literal', () => {
    expect(renderStreamingMarkdown('`half')).toBe('<p>`half</p>')
  })

  it('renders nothing for an empty answer', () => {
    expect(renderStreamingMarkdown('')).toBe('')
  })
})

describe('blocks', () => {
  it('renders a heading at its level', () => {
    expect(renderStreamingMarkdown('## Hello *world*')).toBe('<h2>Hello <em>world</em></h2>')
  })

  it('renders a bulleted list', () => {
    expect(renderStreamingMarkdown('- one\n- two')).toBe('<ul><li>one</li><li>two</li></ul>')
  })

  it('renders a numbered list', () => {
    expect(renderStreamingMarkdown('1. one\n2. two')).toBe('<ol><li>one</li><li>two</li></ol>')
  })

  it('continues a wrapped list item rather than starting another', () => {
    expect(renderStreamingMarkdown('- one\n  continued')).toBe('<ul><li>one continued</li></ul>')
  })

  it('renders a blockquote', () => {
    expect(renderStreamingMarkdown('> quoted *text*')).toBe('<blockquote><p>quoted <em>text</em></p></blockquote>')
  })

  it('renders a horizontal rule', () => {
    expect(renderStreamingMarkdown('---')).toBe('<hr>')
  })

  it('joins wrapped lines into one paragraph and splits on a blank line', () => {
    expect(renderStreamingMarkdown('one\ntwo\n\nthree')).toBe('<p>one two</p><p>three</p>')
  })

  it('closes a fenced block on its closing fence', () => {
    expect(renderStreamingMarkdown('```php\n$a = 1;\n```')).toBe('<pre><code>$a = 1;</code></pre>')
  })
})

describe('inline spans', () => {
  it('renders both bold delimiters', () => {
    expect(renderStreamingMarkdown('**bold** and __also__')).toBe(
      '<p><strong>bold</strong> and <strong>also</strong></p>',
    )
  })

  it('renders both emphasis delimiters', () => {
    expect(renderStreamingMarkdown('*em* and _em_')).toBe('<p><em>em</em> and <em>em</em></p>')
  })

  it('renders strikethrough', () => {
    expect(renderStreamingMarkdown('~~gone~~')).toBe('<p><del>gone</del></p>')
  })

  it('leaves underscores inside a word alone', () => {
    expect(renderStreamingMarkdown('some_var_name here')).toBe('<p>some_var_name here</p>')
  })

  it('leaves emphasis delimiters inside a code span alone', () => {
    expect(renderStreamingMarkdown('call `_private_` or `*star*`')).toBe(
      '<p>call <code>_private_</code> or <code>*star*</code></p>',
    )
  })

  it('leaves emphasis delimiters inside a link target alone', () => {
    expect(renderStreamingMarkdown('[docs](https://example.com/_a_/*b*)')).toBe(
      '<p><a href="https://example.com/_a_/*b*" target="_blank" rel="noopener noreferrer">docs</a></p>',
    )
  })

  it('still renders emphasis inside a link label', () => {
    expect(renderStreamingMarkdown('[_docs_](https://example.com)')).toBe(
      '<p><a href="https://example.com" target="_blank" rel="noopener noreferrer"><em>docs</em></a></p>',
    )
  })

  it('renders a code span inside bold without re-reading its contents', () => {
    expect(renderStreamingMarkdown('**bold with `code` in it**')).toBe(
      '<p><strong>bold with <code>code</code> in it</strong></p>',
    )
  })
})
