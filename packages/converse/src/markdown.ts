/**
 * The link schemes that may be rendered as an anchor.
 */
const SAFE_LINK = /^(https?:|mailto:)/i

/**
 * The private-use character that brackets a stashed piece of markup.
 */
const STASH_MARKER = '\uE000'

/**
 * A stashed piece of markup, by its index.
 */
const STASHED = /\uE000(\d+)\uE000/g

/**
 * Render markdown that is still arriving, escaped first and emitting fixed tags.
 */
export function renderStreamingMarkdown(markdown: string): string {
  const escaped = escapeHtml(markdown)
  const lines = escaped.split('\n')

  const html: string[] = []
  let paragraph: string[] = []
  let list: 'ul' | 'ol' | null = null
  let quote = false
  let fence: string | null = null
  let code: string[] = []

  const closeParagraph = (): void => {
    if (paragraph.length > 0) {
      html.push(`<p>${inline(paragraph.join(' '))}</p>`)
      paragraph = []
    }
  }

  const closeList = (): void => {
    if (list) {
      html.push(`</${list}>`)
      list = null
    }
  }

  const closeQuote = (): void => {
    if (quote) {
      html.push('</blockquote>')
      quote = false
    }
  }

  const closeBlocks = (): void => {
    closeParagraph()
    closeList()
    closeQuote()
  }

  for (const line of lines) {
    // A fence may never close, so everything after an opening one stays code.
    const fenceMatch = /^\s*(```+|~~~+)\s*(\S*)\s*$/.exec(line)

    const closesFence = fence !== null && fenceMatch !== null && fenceMatch[1].startsWith(fence[0])

    if (closesFence) {
      html.push(`<pre><code>${code.join('\n')}</code></pre>`)
      fence = null
      code = []

      continue
    }

    if (fence !== null) {
      code.push(line)

      continue
    }

    if (fenceMatch) {
      closeBlocks()
      fence = fenceMatch[1]

      continue
    }

    if (line.trim() === '') {
      closeBlocks()

      continue
    }

    const heading = /^(#{1,6})\s+(.*)$/.exec(line)

    if (heading) {
      closeBlocks()
      const level = heading[1].length
      html.push(`<h${level}>${inline(heading[2])}</h${level}>`)

      continue
    }

    if (/^\s*(---+|\*\*\*+|___+)\s*$/.test(line)) {
      closeBlocks()
      html.push('<hr>')

      continue
    }

    const quoted = /^\s*&gt;\s?(.*)$/.exec(line)

    if (quoted) {
      closeParagraph()
      closeList()

      if (!quote) {
        html.push('<blockquote>')
        quote = true
      }

      html.push(`<p>${inline(quoted[1])}</p>`)

      continue
    }

    const item = /^\s*([-*+]|\d+[.)])\s+(.*)$/.exec(line)

    if (item) {
      closeParagraph()
      const kind = /^\d/.test(item[1]) ? 'ol' : 'ul'

      if (list !== kind) {
        closeList()
        html.push(`<${kind}>`)
        list = kind
      }

      html.push(`<li>${inline(item[2])}</li>`)

      continue
    }

    if (list && html[html.length - 1]?.startsWith('<li>')) {
      const previous = html.pop() as string
      html.push(`${previous.slice(0, -'</li>'.length)} ${inline(line.trim())}</li>`)

      continue
    }

    closeList()
    paragraph.push(line.trim())
  }

  if (fence !== null) {
    html.push(`<pre><code>${code.join('\n')}</code></pre>`)
  }

  closeBlocks()

  return html.join('')
}

/**
 * Render the inline markup within a block.
 */
function inline(text: string): string {
  // Code spans and link targets are stashed, so the emphasis passes cannot rewrite an underscore inside them.
  const stashed: string[] = []

  const stash = (markup: string): string => {
    stashed.push(markup)

    return `${STASH_MARKER}${stashed.length - 1}${STASH_MARKER}`
  }

  let html = text.replaceAll(STASH_MARKER, '')

  html = html.replace(/`([^`]+)`/g, (_, code: string) => stash(`<code>${code}</code>`))

  html = html.replace(/\[([^\]]+)\]\(([^\s)]+)\)/g, (whole: string, label: string, href: string) => {
    if (!SAFE_LINK.test(href.replace(/&amp;/g, '&'))) {
      return whole
    }

    return stash(`<a href="${href}" target="_blank" rel="noopener noreferrer">`) + label + stash('</a>')
  })

  html = html.replace(/(\*\*|__)(?=\S)([\s\S]*?\S)\1/g, (_, __, body: string) => `<strong>${body}</strong>`)

  html = html.replace(/(?<![\w*])\*(?=\S)([^*]*?\S)\*(?![\w*])/g, (_, body: string) => `<em>${body}</em>`)

  html = html.replace(/(?<![\w_])_(?=\S)([^_]*?\S)_(?![\w_])/g, (_, body: string) => `<em>${body}</em>`)

  html = html.replace(/~~(?=\S)([\s\S]*?\S)~~/g, (_, body: string) => `<del>${body}</del>`)

  return html.replace(STASHED, (_, index: string) => stashed[Number(index)])
}

/**
 * Escape the characters that would otherwise be read as markup.
 */
function escapeHtml(text: string): string {
  return text
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;')
}
