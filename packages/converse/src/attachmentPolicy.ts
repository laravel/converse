import type { ChatAttachmentPolicy } from './types'

/**
 * Get why the policy rejects a file the browser can judge, or null where it allows it or only the server can tell.
 */
export function rejectionOf(file: File, attached: number, policy: ChatAttachmentPolicy): string | null {
  if (attached >= policy.maxFiles) {
    return `The turn may carry at most ${policy.maxFiles} ${policy.maxFiles === 1 ? 'attachment' : 'attachments'}.`
  }

  if (file.size > policy.maxBytes) {
    return `The attachment may not be larger than ${fileSize(policy.maxBytes)}.`
  }

  // The browser guesses a type from the name, and the server reads text files from their contents instead.
  if (file.type === '' || isTextual(file.type)) {
    return null
  }

  return policy.mimeTypes.some((pattern) => matches(pattern, file.type)) ? null : 'The attachment type is not allowed.'
}

/**
 * Get the media types the policy allows, as a file input's `accept` attribute lists them.
 */
export function acceptedTypes(policy: ChatAttachmentPolicy | null): string {
  return policy === null ? '' : policy.mimeTypes.join(',')
}

/**
 * Determine if a media type is text the server may read as plain text, such as Markdown or JSON.
 */
function isTextual(mimeType: string): boolean {
  return mimeType.startsWith('text/') || /[/+](json|xml)$/i.test(mimeType)
}

/**
 * Determine if a media type matches a pattern of the policy, case-insensitively and ignoring parameters.
 */
function matches(pattern: string, mimeType: string): boolean {
  const expression = pattern
    .split('*')
    .map((part) => part.replace(/[.+?^${}()|[\]\\/]/g, '\\$&'))
    .join('.*')

  return new RegExp(`^${expression}$`, 'i').test(mimeType.split(';')[0].trim())
}

/**
 * Format a byte count the way the server's validation messages do.
 */
function fileSize(bytes: number): string {
  const units = ['B', 'KB', 'MB', 'GB', 'TB']
  let size = bytes
  let unit = 0

  while (size / 1024 > 0.9 && unit < units.length - 1) {
    size /= 1024
    unit += 1
  }

  return `${Math.round(size)} ${units[unit]}`
}
