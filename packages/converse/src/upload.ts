import type { ChatFilePart, ChatMessagePart } from './types'

/**
 * A file a turn sends, and the part its message renders it as.
 */
export type ChatUpload = {
  file: File
  part: ChatFilePart
}

/**
 * Get the uploads for the files a message is sent with.
 */
export function createUploads(files: File[]): ChatUpload[] {
  return files.map((file) => ({
    file,
    part: { type: 'file', filename: file.name, mediaType: file.type || null, url: URL.createObjectURL(file) },
  }))
}

/**
 * Fetch the files a rendered message carried, so a turn rebuilt from the transcript sends them again.
 */
export function uploadsFromParts(parts: ChatMessagePart[]): Promise<ChatUpload[]> {
  const files = parts.filter(
    (part): part is ChatFilePart & { url: string } => part.type === 'file' && part.url !== null,
  )

  return Promise.all(
    files.map(async (part) => {
      const response = await fetch(part.url, { credentials: 'same-origin' })

      if (!response.ok) {
        throw new Error(`The file [${part.filename}] could not be fetched again.`)
      }

      const blob = await response.blob()

      return { file: new File([blob], part.filename, { type: part.mediaType ?? blob.type }), part }
    }),
  )
}
