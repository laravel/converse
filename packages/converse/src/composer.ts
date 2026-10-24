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
  getFiles: () => File[]
  addFiles: (files: Iterable<File> | ArrayLike<File>) => void
  removeFile: (file: File) => void
  submit: (message?: string, options?: ChatSendOptions) => void
  clear: () => void
  subscribe: (listener: () => void) => () => void
}

/**
 * The input area's state and rules, with no framework and no DOM.
 */
export class Composer implements ChatComposer {
  /**
   * The listeners to notify when the draft or its files change.
   */
  protected listeners = new Set<() => void>()

  /**
   * What the reader has typed.
   */
  protected draft = ''

  /**
   * The files the draft carries, replaced rather than mutated so a reader can compare them by reference.
   */
  protected files: File[] = []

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
    return this.draft
  }

  /**
   * Set the draft, notifying the listeners when it changed.
   */
  public setDraft(value: string): void {
    if (value === this.draft) {
      return
    }

    this.draft = value
    this.notify()
  }

  /**
   * Get the files the draft carries.
   */
  public getFiles(): File[] {
    return this.files
  }

  /**
   * Attach files to the draft, skipping any it already carries.
   */
  public addFiles(files: Iterable<File> | ArrayLike<File>): void {
    const added = Array.from(files).filter(
      (file, index, all) => !this.files.includes(file) && all.indexOf(file) === index,
    )

    if (added.length > 0) {
      this.setFiles([...this.files, ...added])
    }
  }

  /**
   * Take a file off the draft.
   */
  public removeFile(file: File): void {
    if (this.files.includes(file)) {
      this.setFiles(this.files.filter((candidate) => candidate !== file))
    }
  }

  /**
   * Replace the draft's files, notifying the listeners.
   */
  protected setFiles(files: File[]): void {
    this.files = files
    this.notify()
  }

  /**
   * Send the draft and its files, or the given message, handing a draft the store did not keep back to the reader.
   */
  public submit(message?: string, options: ChatSendOptions = {}): void {
    const fromDraft = message === undefined
    const content = fromDraft ? this.draft : message
    const files = this.filesToSend(fromDraft, options.files)

    if (content.trim() === '' && files.length === 0) {
      return
    }

    // An explicit message was never typed here, so only a sent draft is emptied.
    if (fromDraft) {
      this.clear()
    }

    // Read before sending: `send()` starts the run, so asking afterwards always says yes.
    const queueing = this.config.chat.getState().busy

    void this.config.chat.send(content, { files }).then((kept) => this.restoreDraft(kept, fromDraft, content, files))

    if (!queueing) {
      this.config.beginTurn?.()
    }
  }

  /**
   * Get the files a submit sends: those it was handed, after the draft's own when it sends the draft.
   */
  protected filesToSend(fromDraft: boolean, files: File[] = []): File[] {
    if (!fromDraft) {
      return files
    }

    return [...this.files, ...files.filter((file) => !this.files.includes(file))]
  }

  /**
   * Put a sent draft the store did not keep back, without replacing a new one or dropping files attached since.
   */
  protected restoreDraft(kept: boolean, fromDraft: boolean, content: string, files: File[]): void {
    if (kept || !fromDraft) {
      return
    }

    if (this.draft === '') {
      this.setDraft(content)
    }

    const missing = files.filter((file) => !this.files.includes(file))

    if (missing.length > 0) {
      this.setFiles([...missing, ...this.files])
    }
  }

  /**
   * Empty the draft and its files.
   */
  public clear(): void {
    this.setDraft('')

    if (this.files.length > 0) {
      this.setFiles([])
    }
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
 * Create a new composer.
 */
export function createChatComposer(config: ChatComposerConfig): ChatComposer {
  return new Composer(config)
}
