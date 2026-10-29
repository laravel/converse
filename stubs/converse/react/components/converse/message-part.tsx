import {
    renderStreamingMarkdown,
    toolTitle,
    type ChatMessagePart,
    type ChatToolCallState,
} from '@laravel/converse-react';

const toolDots: Record<ChatToolCallState, string> = {
    running: 'motion-safe:animate-pulse bg-neutral-400',
    awaiting_approval: 'bg-amber-500',
    approval_responded: 'motion-safe:animate-pulse bg-amber-500',
    complete: 'bg-emerald-500',
    error: 'bg-red-500',
    denied: 'border border-neutral-400',
};

const toolNotes: Partial<Record<ChatToolCallState, string>> = {
    error: 'failed',
    denied: 'declined',
};

type MessagePartProps = {
    part: ChatMessagePart;
    calls: ChatMessagePart[];
    streaming: boolean;
};

export function MessagePart({ part, calls, streaming }: MessagePartProps) {
    if (part.type === 'text' && part.text) {
        return (
            <div
                className="space-y-3 leading-relaxed [&_:not(pre)>code]:rounded [&_:not(pre)>code]:bg-neutral-100 [&_:not(pre)>code]:px-1 [&_:not(pre)>code]:py-0.5 [&_:not(pre)>code]:text-[0.9em] dark:[&_:not(pre)>code]:bg-neutral-800 [&_a]:underline [&_a]:underline-offset-2 [&_blockquote]:border-l-2 [&_blockquote]:border-neutral-200 [&_blockquote]:pl-3 [&_blockquote]:text-neutral-500 dark:[&_blockquote]:border-neutral-700 [&_h1]:text-lg [&_h1]:font-semibold [&_h2]:text-base [&_h2]:font-semibold [&_h3]:font-semibold [&_ol]:list-decimal [&_ol]:space-y-1 [&_ol]:pl-5 [&_pre]:overflow-x-auto [&_pre]:rounded-lg [&_pre]:border [&_pre]:border-neutral-200 [&_pre]:bg-neutral-50 [&_pre]:p-3 [&_pre]:text-xs dark:[&_pre]:border-neutral-800 dark:[&_pre]:bg-neutral-900 [&_table]:block [&_table]:max-w-full [&_table]:border-collapse [&_table]:overflow-x-auto [&_td]:border [&_td]:border-neutral-200 [&_td]:px-2 [&_td]:py-1 dark:[&_td]:border-neutral-800 [&_th]:border [&_th]:border-neutral-200 [&_th]:bg-neutral-50 [&_th]:px-2 [&_th]:py-1 [&_th]:text-left [&_th]:font-semibold dark:[&_th]:border-neutral-800 dark:[&_th]:bg-neutral-900 [&_ul]:list-disc [&_ul]:space-y-1 [&_ul]:pl-5"
                dangerouslySetInnerHTML={{
                    __html: renderStreamingMarkdown(part.text),
                }}
            />
        );
    }

    if (part.type === 'reasoning' && part.text) {
        return (
            <details open={streaming} className="text-neutral-500">
                <summary
                    className={`w-fit cursor-pointer list-none rounded-sm text-xs font-medium outline-none hover:text-neutral-900 focus-visible:ring-[3px] focus-visible:ring-neutral-950/50 dark:hover:text-neutral-100 dark:focus-visible:ring-neutral-300/50 [&::-webkit-details-marker]:hidden ${streaming ? 'motion-safe:animate-pulse' : ''}`}
                >
                    {streaming ? 'Thinking…' : 'Thought process'}
                </summary>
                <div
                    className="mt-2 space-y-2 border-l-2 border-neutral-200 pl-3 leading-relaxed dark:border-neutral-700 [&_a]:underline [&_a]:underline-offset-2 [&_ol]:list-decimal [&_ol]:pl-5 [&_strong]:font-semibold [&_ul]:list-disc [&_ul]:pl-5"
                    dangerouslySetInnerHTML={{
                        __html: renderStreamingMarkdown(part.text),
                    }}
                />
            </details>
        );
    }

    if (part.type === 'dynamic-tool') {
        return (
            <details className="max-w-full">
                <summary className="inline-flex w-fit cursor-pointer list-none items-center gap-2 rounded-full border border-neutral-200 bg-neutral-50 px-2.5 py-1 text-xs text-neutral-600 outline-none hover:text-neutral-900 focus-visible:ring-[3px] focus-visible:ring-neutral-950/50 dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100 dark:focus-visible:ring-neutral-300/50 [&::-webkit-details-marker]:hidden">
                    <span
                        className={`size-1.5 shrink-0 rounded-full ${toolDots[part.state]}`}
                        aria-hidden="true"
                    />
                    {toolTitle(part.toolName)}
                    {calls.length > 1 && (
                        <span className="text-neutral-500">
                            ×{calls.length}
                        </span>
                    )}
                    {toolNotes[part.state] && (
                        <span className="text-neutral-500">
                            {toolNotes[part.state]}
                        </span>
                    )}
                </summary>
                <div className="mt-2 space-y-3 border-l-2 border-neutral-200 pl-3 font-mono text-xs dark:border-neutral-700">
                    {calls.map(
                        (call, index) =>
                            call.type === 'dynamic-tool' && (
                                <div key={index} className="space-y-2">
                                    <pre className="max-h-48 overflow-auto whitespace-pre-wrap text-neutral-500">
                                        {JSON.stringify(call.input, null, 2)}
                                    </pre>
                                    {call.errorText && (
                                        <p className="whitespace-pre-wrap text-red-600 dark:text-red-400">
                                            {call.errorText}
                                        </p>
                                    )}
                                    {!call.errorText &&
                                        call.output !== null && (
                                            <pre className="max-h-64 overflow-auto whitespace-pre-wrap">
                                                {call.output}
                                            </pre>
                                        )}
                                </div>
                            ),
                    )}
                </div>
            </details>
        );
    }

    if (part.type === 'provider-tool') {
        return (
            <div className="inline-flex w-fit items-center gap-2 rounded-full border border-neutral-200 bg-neutral-50 px-2.5 py-1 text-xs text-neutral-600 dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-400">
                <span
                    className={`size-1.5 shrink-0 rounded-full ${toolDots[part.state]}`}
                    aria-hidden="true"
                />
                {toolTitle(part.toolName)}
                {calls.length > 1 && (
                    <span className="text-neutral-500">×{calls.length}</span>
                )}
                {toolNotes[part.state] && (
                    <span className="text-neutral-500">
                        {toolNotes[part.state]}
                    </span>
                )}
            </div>
        );
    }

    if (part.type === 'file' && part.url) {
        return part.mediaType?.startsWith('image/') ? (
            <img
                src={part.url}
                alt={part.filename}
                className="max-h-64 w-fit rounded-lg"
            />
        ) : (
            <a
                href={part.url}
                target="_blank"
                rel="noreferrer"
                className="w-fit rounded-md border border-neutral-200 px-2.5 py-1 text-xs outline-none hover:bg-neutral-100 focus-visible:ring-[3px] focus-visible:ring-neutral-950/50 dark:border-neutral-800 dark:hover:bg-neutral-800 dark:focus-visible:ring-neutral-300/50"
            >
                {part.filename}
            </a>
        );
    }

    return null;
}
