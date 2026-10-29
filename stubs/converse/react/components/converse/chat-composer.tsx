import type { ChatComposerBindings } from '@laravel/converse-react';
import {
    useRef,
    type ChangeEvent,
    type ClipboardEvent,
    type KeyboardEvent,
} from 'react';

type ChatComposerProps = {
    composer: ChatComposerBindings;
    streaming: boolean;
    onCancel: () => void;
};

export function ChatComposer({
    composer,
    streaming,
    onCancel,
}: ChatComposerProps) {
    const textarea = useRef<HTMLTextAreaElement>(null);

    function submitOnEnter(event: KeyboardEvent<HTMLTextAreaElement>): void {
        if (
            event.key !== 'Enter' ||
            event.shiftKey ||
            event.nativeEvent.isComposing
        ) {
            return;
        }

        event.preventDefault();
        composer.submit();
    }

    function attachPicked(event: ChangeEvent<HTMLInputElement>): void {
        composer.addFiles(Array.from(event.target.files ?? []));

        event.target.value = '';
        textarea.current?.focus();
    }

    function attachPasted(event: ClipboardEvent<HTMLTextAreaElement>): void {
        const { files } = event.clipboardData;

        // A copied file also carries its name as text.
        if (files.length > 0) {
            event.preventDefault();
            composer.addFiles(files);
        }
    }

    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                composer.submit();
            }}
        >
            {composer.rejectedFiles.length > 0 && (
                <ul className="mb-2 space-y-1 px-1 text-xs text-red-600 dark:text-red-400">
                    {composer.rejectedFiles.map(({ file, reason }, index) => (
                        <li key={`${file.name}-${index}`}>
                            {file.name}: {reason}
                        </li>
                    ))}
                </ul>
            )}

            <div className="rounded-xl border border-neutral-200 bg-white shadow-xs focus-within:border-neutral-400 dark:border-neutral-800 dark:bg-neutral-900 dark:focus-within:border-neutral-600">
                {composer.files.length > 0 && (
                    <ul className="flex flex-wrap gap-2 px-3 pt-3">
                        {composer.files.map((file, index) => (
                            <li
                                key={`${file.name}-${index}`}
                                className="flex items-center gap-1 rounded-md border border-neutral-200 bg-neutral-50 py-1 pr-1 pl-2.5 text-xs dark:border-neutral-800 dark:bg-neutral-800/50"
                            >
                                <span className="max-w-48 truncate">
                                    {file.name}
                                </span>
                                <button
                                    type="button"
                                    aria-label={`Remove ${file.name}`}
                                    className="rounded p-0.5 text-neutral-500 outline-none hover:bg-neutral-200 hover:text-neutral-900 focus-visible:ring-[3px] focus-visible:ring-neutral-950/50 dark:hover:bg-neutral-700 dark:hover:text-neutral-100 dark:focus-visible:ring-neutral-300/50"
                                    onClick={() => composer.removeFile(file)}
                                >
                                    <svg
                                        xmlns="http://www.w3.org/2000/svg"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        strokeWidth="2"
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                        className="size-3.5"
                                        aria-hidden="true"
                                    >
                                        <path d="M18 6 6 18" />
                                        <path d="m6 6 12 12" />
                                    </svg>
                                </button>
                            </li>
                        ))}
                    </ul>
                )}

                <div className="flex items-end gap-2 p-1.5">
                    <label
                        title="Attach files"
                        className="flex size-9 shrink-0 cursor-pointer items-center justify-center rounded-lg text-neutral-500 focus-within:bg-neutral-100 hover:bg-neutral-100 hover:text-neutral-900 has-[:focus-visible]:ring-[3px] has-[:focus-visible]:ring-neutral-950/50 dark:focus-within:bg-neutral-800 dark:hover:bg-neutral-800 dark:hover:text-neutral-100 dark:has-[:focus-visible]:ring-neutral-300/50"
                    >
                        <svg
                            xmlns="http://www.w3.org/2000/svg"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            strokeWidth="2"
                            strokeLinecap="round"
                            strokeLinejoin="round"
                            className="size-4"
                            aria-hidden="true"
                        >
                            <path d="m16 6-8.414 8.586a2 2 0 0 0 2.829 2.829l8.414-8.586a4 4 0 1 0-5.657-5.657l-8.379 8.551a6 6 0 1 0 8.485 8.485l8.379-8.551" />
                        </svg>
                        <span className="sr-only">Attach files</span>
                        <input
                            type="file"
                            multiple
                            accept={composer.accept}
                            className="sr-only"
                            onChange={attachPicked}
                        />
                    </label>

                    <textarea
                        ref={textarea}
                        value={composer.draft}
                        onChange={(event) =>
                            composer.setDraft(event.target.value)
                        }
                        onKeyDown={submitOnEnter}
                        onPaste={attachPasted}
                        rows={1}
                        aria-label="Message"
                        placeholder="Message"
                        className="[field-sizing:content] max-h-40 min-h-9 min-w-0 flex-1 resize-none bg-transparent py-1.5 text-base outline-none placeholder:text-neutral-400 sm:text-sm"
                    />

                    {streaming ? (
                        <button
                            type="button"
                            aria-label="Stop"
                            className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-neutral-900 text-white outline-none hover:bg-neutral-700 focus-visible:ring-[3px] focus-visible:ring-neutral-950/50 dark:bg-neutral-100 dark:text-neutral-900 dark:hover:bg-neutral-300 dark:focus-visible:ring-neutral-300/50"
                            onClick={onCancel}
                        >
                            <svg
                                xmlns="http://www.w3.org/2000/svg"
                                viewBox="0 0 24 24"
                                fill="currentColor"
                                className="size-3.5"
                                aria-hidden="true"
                            >
                                <rect
                                    x="4"
                                    y="4"
                                    width="16"
                                    height="16"
                                    rx="3"
                                />
                            </svg>
                        </button>
                    ) : (
                        <button
                            type="submit"
                            aria-label="Send"
                            className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-neutral-900 text-white outline-none hover:bg-neutral-700 focus-visible:ring-[3px] focus-visible:ring-neutral-950/50 dark:bg-neutral-100 dark:text-neutral-900 dark:hover:bg-neutral-300 dark:focus-visible:ring-neutral-300/50"
                        >
                            <svg
                                xmlns="http://www.w3.org/2000/svg"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                strokeWidth="2"
                                strokeLinecap="round"
                                strokeLinejoin="round"
                                className="size-4"
                                aria-hidden="true"
                            >
                                <path d="m5 12 7-7 7 7" />
                                <path d="M12 19V5" />
                            </svg>
                        </button>
                    )}
                </div>
            </div>
        </form>
    );
}
