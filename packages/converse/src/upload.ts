import type { ChatFilePart, ChatMessagePart } from './types'

/**
 * A file a turn sends, and the part its message renders it as.
 */
export type ChatUpload = {
  part: ChatFilePart
  // A file the browser holds resolves at once, while one rebuilt from the transcript is fetched when the turn is sent.
  file: (signal: AbortSignal) => Promise<File>
}

/**
 * Get the uploads for the files a message is sent with.
 */
export function createUploads(files: File[]): ChatUpload[] {
  return files.map((file) => ({
    part: { type: 'file', filename: file.name, mediaType: file.type || null, url: URL.createObjectURL(file) },
    file: () => Promise.resolve(file),
  }))
}

/**
 * Release the previews this browser made for files it sent.
 */
export function releaseUploads(uploads: ChatUpload[]): void {
  for (const upload of uploads) {
    if (upload.part.url !== null) {
      URL.revokeObjectURL(upload.part.url)
    }
  }
}

/**
 * Get the uploads a rendered message carried, so a turn rebuilt from the transcript sends its files again.
 */
export function uploadsFromParts(parts: ChatMessagePart[]): ChatUpload[] {
  return parts.flatMap((part) =>
    part.type === 'file' && part.url !== null ? [{ part, file: fetchedFile({ ...part, url: part.url }) }] : [],
  )
}

/**
 * Fetch a stored file once, letting a later send try again after a fetch that failed.
 */
function fetchedFile(part: ChatFilePart & { url: string }): ChatUpload['file'] {
  let fetching: Promise<File> | null = null

  return (signal) => {
    fetching ??= fetchFile(part, signal).catch((error: unknown) => {
      fetching = null

      throw error
    })

    return fetching
  }
}

/**
 * Fetch a stored file from the URL its part renders it from.
 */
async function fetchFile(part: ChatFilePart & { url: string }, signal: AbortSignal): Promise<File> {
  const response = await fetch(part.url, { credentials: 'same-origin', signal })

  if (!response.ok) {
    throw new Error(`The file [${part.filename}] could not be fetched again.`)
  }

  const blob = await response.blob()

  return new File([blob], part.filename, { type: part.mediaType ?? blob.type })
}
