import type { ChatStore } from './chat'
import type { ChatSendOptions } from './types'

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
   * Create a new composer.
   */
  constructor(protected config: ChatComposerConfig) {
    // `ChatComposer` is a bag of callables, so the public methods keep their receiver.
    this.getDraft = this.getDraft.bind(this)
    this.setDraft = this.setDraft.bind(this)
    this.getFiles = this.getFiles.bind(this)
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
   * Attach files to the draft, skipping any it already carries.
   */
  public addFiles(files: Iterable<File> | ArrayLike<File>): void {
    this.update({ files: withoutDuplicates([...this.draft.files, ...Array.from(files)]) })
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
    const queueing = this.config.chat.getState().busy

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
   * Empty the draft and its files.
   */
  public clear(): void {
    this.update({ text: '', files: [] })
  }

  /**
   * Replace the draft, notifying the listeners once and only when it changed.
   */
  protected update(next: Partial<Draft>): void {
    const text = next.text ?? this.draft.text
    const files = next.files ?? this.draft.files
    const filesChanged = !sameFiles(files, this.draft.files)

    if (text === this.draft.text && !filesChanged) {
      return
    }

    // The same files keep the same list, so a reader comparing them by reference sees no change.
    this.draft = { text, files: filesChanged ? files : this.draft.files }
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
 * Create a new composer.
 */
export function createChatComposer(config: ChatComposerConfig): ChatComposer {
  return new Composer(config)
}
