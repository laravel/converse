import {
    toolTitle,
    type ApprovalDecision,
    type PendingApproval,
} from '@laravel/converse-react';
import { Fragment } from 'react';

type ApprovalCardProps = {
    approval: PendingApproval;
    decision?: ApprovalDecision;
    disabled: boolean;
    onApprove: () => void;
    onReject: () => void;
};

function display(value: unknown): string {
    return typeof value === 'string' ? value : JSON.stringify(value);
}

export function ApprovalCard({
    approval,
    decision,
    disabled,
    onApprove,
    onReject,
}: ApprovalCardProps) {
    const entries = Object.entries(approval.arguments);

    return (
        <div className="space-y-3">
            <div className="space-y-1">
                <p className="font-medium text-neutral-900 dark:text-neutral-100">
                    {toolTitle(approval.tool)} needs approval
                </p>
                {approval.reason && (
                    <p className="text-neutral-600 dark:text-neutral-400">
                        {approval.reason}
                    </p>
                )}
            </div>

            {entries.length > 0 && (
                <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 font-mono text-xs">
                    {entries.map(([name, value]) => (
                        <Fragment key={name}>
                            <dt className="text-neutral-500">{name}</dt>
                            <dd className="break-all text-neutral-900 dark:text-neutral-100">
                                {display(value)}
                            </dd>
                        </Fragment>
                    ))}
                </dl>
            )}

            {decision ? (
                <p className="text-xs text-neutral-500">
                    {decision.action === 'approve' ? 'Approved' : 'Rejected'}.
                    Waiting for the other answers.
                </p>
            ) : (
                <div className="flex gap-2">
                    <button
                        type="button"
                        className="inline-flex h-8 items-center rounded-md bg-neutral-900 px-3 text-xs font-medium text-white outline-none hover:bg-neutral-700 focus-visible:ring-[3px] focus-visible:ring-neutral-950/50 disabled:pointer-events-none disabled:opacity-50 dark:bg-neutral-100 dark:text-neutral-900 dark:hover:bg-neutral-300 dark:focus-visible:ring-neutral-300/50"
                        disabled={disabled}
                        onClick={onApprove}
                    >
                        Approve
                    </button>
                    <button
                        type="button"
                        className="inline-flex h-8 items-center rounded-md border border-neutral-300 bg-white px-3 text-xs font-medium text-neutral-900 outline-none hover:bg-neutral-100 focus-visible:ring-[3px] focus-visible:ring-neutral-950/50 disabled:pointer-events-none disabled:opacity-50 dark:border-neutral-700 dark:bg-transparent dark:text-neutral-100 dark:hover:bg-neutral-800 dark:focus-visible:ring-neutral-300/50"
                        disabled={disabled}
                        onClick={onReject}
                    >
                        Reject
                    </button>
                </div>
            )}
        </div>
    );
}
