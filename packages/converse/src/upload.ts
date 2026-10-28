import type { ChatConnection, ChatFilePart, ChatFileRequest, ChatMessagePart } from './types'

/**
 * Fetches a file the transcript links to, ready to be read.
 */
type FileFetcher = NonNullable<ChatConnection['fetchFile']>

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
export function createUploads(files: readonly File[]): ChatUpload[] {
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
export function uploadsFromParts(parts: ChatMessagePart[], fetcher: FileFetcher = fetchSameOrigin): ChatUpload[] {
  return parts.flatMap((part) =>
    part.type === 'file' && part.url !== null ? [{ part, file: fetchOnce({ ...part, url: part.url }, fetcher) }] : [],
  )
}

/**
 * Fetch a file with the session cookie, for a transport that does not fetch files itself.
 */
function fetchSameOrigin({ url, signal }: ChatFileRequest): Promise<Response> {
  return fetch(url, { credentials: 'same-origin', signal })
}

/**
 * Fetch a stored file once, letting a later send try again after a fetch that failed.
 */
function fetchOnce(part: ChatFilePart & { url: string }, fetcher: FileFetcher): ChatUpload['file'] {
  let fetching: Promise<File> | null = null

  return (signal) => {
    if (fetching === null) {
      fetching = fetchFile(part, fetcher, signal)
      fetching.catch(() => {
        fetching = null
      })
    }

    return fetching
  }
}

/**
 * Fetch a stored file from the URL its part renders it from.
 */
async function fetchFile(
  part: ChatFilePart & { url: string },
  fetcher: FileFetcher,
  signal: AbortSignal,
): Promise<File> {
  const response = await fetcher({ url: part.url, signal })

  if (!response.ok) {
    throw new Error(`The chat could not fetch "${part.filename}" again.`)
  }

  const blob = await response.blob()

  return new File([blob], part.filename, { type: part.mediaType ?? blob.type })
}
