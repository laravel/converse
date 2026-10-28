import { acceptedTypes, rejectionOf } from './attachmentPolicy'
import type { ChatStore } from './chat'
import type { ChatRejectedFile, ChatSendOptions } from './types'

/**
 * The store the composer sends to, and what it does once a turn is on its way.
 */
export type ChatComposerConfig = {
  chat: ChatStore
  beginTurn?: () => void
}

/**
 * The input area's state and rules.
 */
export type ChatComposer = {
  getDraft: () => string
  setDraft: (value: string) => void
  getFiles: () => readonly File[]
  getRejectedFiles: () => readonly ChatRejectedFile[]
  getAccept: () => string
  addFiles: (files: Iterable<File> | ArrayLike<File>) => void
  removeFile: (file: File) => void
  submit: (message?: string, options?: ChatSendOptions) => void
  clear: () => void
  subscribe: (listener: () => void) => () => void
}

/**
 * What the reader has typed, and the files it carries.
 */
type Draft = {
  text: string
  files: readonly File[]
}

/**
 * The input area's state and rules, with no framework and no DOM.
 */
export class Composer implements ChatComposer {
  /**
   * The listeners to notify when the draft changes.
   */
  protected listeners = new Set<() => void>()

  /**
   * The draft, replaced as a whole so a change to its text and files notifies once.
   */
  protected draft: Draft = { text: '', files: [] }

  /**
   * The files the last attach rejected, kept apart from the draft since they are never sent.
   */
  protected rejected: readonly ChatRejectedFile[] = []

  /**
   * Create a new composer.
   */
  constructor(protected config: ChatComposerConfig) {
    // `ChatComposer` is a bag of callables, so the public methods keep their receiver.
    this.getDraft = this.getDraft.bind(this)
    this.setDraft = this.setDraft.bind(this)
    this.getFiles = this.getFiles.bind(this)
    this.getRejectedFiles = this.getRejectedFiles.bind(this)
    this.getAccept = this.getAccept.bind(this)
    this.addFiles = this.addFiles.bind(this)
    this.removeFile = this.removeFile.bind(this)
    this.submit = this.submit.bind(this)
    this.clear = this.clear.bind(this)
    this.subscribe = this.subscribe.bind(this)
  }

  /**
   * Get the current draft.
   */
  public getDraft(): string {
    return this.draft.text
  }

  /**
   * Set the draft.
   */
  public setDraft(value: string): void {
    this.update({ text: value })
  }

  /**
   * Get the files the draft carries, the same list until they change, so a reader can compare them by reference.
   */
  public getFiles(): readonly File[] {
    return this.draft.files
  }

  /**
   * Get the files the last attach rejected, each with the reason the upload policy gave.
   */
  public getRejectedFiles(): readonly ChatRejectedFile[] {
    return this.rejected
  }

  /**
   * Get the media types a file input may offer, as its `accept` attribute lists them.
   */
  public getAccept(): string {
    return acceptedTypes(this.config.chat.getState().attachments)
  }

  /**
   * Attach files to the draft, skipping any it already carries and rejecting any the upload policy does not allow.
   */
  public addFiles(files: Iterable<File> | ArrayLike<File>): void {
    const policy = this.config.chat.getState().attachments
    const kept = [...this.draft.files]
    const rejected: ChatRejectedFile[] = []

    for (const file of Array.from(files)) {
      if (kept.includes(file)) {
        continue
      }

      const reason = policy === null ? null : rejectionOf(file, kept.length, policy)

      if (reason === null) {
        kept.push(file)
      } else {
        rejected.push({ file, reason })
      }
    }

    this.update({ files: kept }, rejected)
  }

  /**
   * Take a file off the draft.
   */
  public removeFile(file: File): void {
    this.update({ files: this.draft.files.filter((candidate) => candidate !== file) })
  }

  /**
   * Send the draft and its files, or the given message, handing a draft the store did not keep back to the reader.
   */
  public submit(message?: string, options: ChatSendOptions = {}): void {
    const sending = this.outgoing(message, options.files ?? [])

    if (sending.text.trim() === '' && sending.files.length === 0) {
      return
    }

    // A message handed in was never typed here, so it neither empties the draft nor comes back to it.
    const drafted = message === undefined ? this.draft : null

    if (drafted !== null) {
      this.clear()
    }

    // Read before sending: `send()` starts the run, so asking afterwards always says yes.
    const { busy, waitingUntil } = this.config.chat.getState()
    const queueing = busy || waitingUntil !== null

    void this.deliver(sending, drafted)

    if (!queueing) {
      this.config.beginTurn?.()
    }
  }

  /**
   * Send a submit, handing a typed draft the store did not keep back to the reader.
   */
  protected async deliver(sending: Draft, drafted: Draft | null): Promise<void> {
    const kept = await this.config.chat.send(sending.text, { files: sending.files })

    if (!kept && drafted !== null) {
      this.restore(drafted)
    }
  }

  /**
   * Get what a submit sends: the given message with the given files, or the draft with them added.
   */
  protected outgoing(message: string | undefined, files: readonly File[]): Draft {
    if (message !== undefined) {
      return { text: message, files }
    }

    return { text: this.draft.text, files: withoutDuplicates([...this.draft.files, ...files]) }
  }

  /**
   * Put a sent draft the store did not keep back, without replacing a new one or dropping files attached since.
   */
  protected restore(sent: Draft): void {
    this.update({
      text: this.draft.text === '' ? sent.text : this.draft.text,
      files: withoutDuplicates([...sent.files, ...this.draft.files]),
    })
  }

  /**
   * Empty the draft, its files, and the rejected files.
   */
  public clear(): void {
    this.update({ text: '', files: [] }, [])
  }

  /**
   * Replace the draft and the rejected files, notifying the listeners once and only when either changed.
   */
  protected update(next: Partial<Draft>, rejected: readonly ChatRejectedFile[] = this.rejected): void {
    const text = next.text ?? this.draft.text
    const files = next.files ?? this.draft.files
    const filesChanged = !sameFiles(files, this.draft.files)
    const rejectedChanged = !sameRejections(rejected, this.rejected)

    if (text === this.draft.text && !filesChanged && !rejectedChanged) {
      return
    }

    // Unchanged lists keep their identity, so a reader comparing them by reference sees no change.
    this.draft = { text, files: filesChanged ? files : this.draft.files }
    this.rejected = rejectedChanged ? rejected : this.rejected
    this.notify()
  }

  /**
   * Listen for changes to the draft or its files.
   */
  public subscribe(listener: () => void): () => void {
    this.listeners.add(listener)

    return () => {
      this.listeners.delete(listener)
    }
  }

  /**
   * Notify the listeners.
   */
  protected notify(): void {
    for (const listener of this.listeners) {
      listener()
    }
  }
}

/**
 * Keep the first of each file, in order.
 */
function withoutDuplicates(files: readonly File[]): File[] {
  return files.filter((file, index) => files.indexOf(file) === index)
}

/**
 * Determine if two lists hold the same files in the same order.
 */
function sameFiles(files: readonly File[], others: readonly File[]): boolean {
  return files.length === others.length && files.every((file, index) => file === others[index])
}

/**
 * Determine if two lists reject the same files for the same reasons.
 */
function sameRejections(rejected: readonly ChatRejectedFile[], others: readonly ChatRejectedFile[]): boolean {
  return (
    rejected.length === others.length &&
    rejected.every((entry, index) => entry.file === others[index].file && entry.reason === others[index].reason)
  )
}

/**
 * Create a new composer.
 */
export function createChatComposer(config: ChatComposerConfig): ChatComposer {
  return new Composer(config)
}
