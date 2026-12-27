import { useEffect, useRef } from 'react';
import { Loader2, Trash2 } from 'lucide-react';

export default function DeleteStaffDialog({ staff, final, pending, onCancel, onConfirm }) {
    const dialogRef = useRef(null);
    const cancelRef = useRef(null);

    useEffect(() => {
        const dialog = dialogRef.current;
        dialog.showModal();
        cancelRef.current.focus();

        return () => dialog.close();
    }, []);

    return (
        <dialog
            ref={dialogRef}
            aria-labelledby="delete-staff-title"
            aria-describedby="delete-staff-description"
            aria-busy={pending}
            onCancel={(event) => {
                event.preventDefault();
                if (!pending) onCancel();
            }}
            className="fixed inset-0 m-auto h-fit max-h-[calc(100%_-_2rem)] w-[calc(100%_-_2rem)] max-w-md overflow-y-auto rounded-2xl border border-slate-200 bg-white p-5 text-slate-900 shadow-2xl backdrop:bg-black/50 md:p-6"
        >
            <div className="flex items-start gap-3">
                <div className="rounded-xl bg-rose-50 p-2.5 text-rose-700">
                    <Trash2 size={20} aria-hidden="true" />
                </div>
                <div className="min-w-0">
                    <h3 id="delete-staff-title" className="text-lg font-bold">
                        {final ? 'Confirm staff deletion' : 'Delete staff member?'}
                    </h3>
                    <p id="delete-staff-description" className="mt-1 break-words text-sm text-slate-600">
                        {final ? (
                            <><strong>{staff.name}</strong> will lose account access. Existing petty cash records will stay available in reports.</>
                        ) : (
                            <>Remove <strong>{staff.name}</strong> from the active staff list?</>
                        )}
                    </p>
                </div>
            </div>
            <div className="mt-6 flex justify-end gap-2">
                <button
                    type="button"
                    ref={cancelRef}
                    onClick={onCancel}
                    disabled={pending}
                    className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-bold text-slate-700 hover:bg-slate-50 disabled:opacity-50"
                >
                    Cancel
                </button>
                <button
                    type="button"
                    onClick={(event) => {
                        if (event.detail <= 1) onConfirm();
                    }}
                    disabled={pending}
                    className="inline-flex items-center gap-2 rounded-xl bg-rose-700 px-4 py-2.5 text-sm font-bold text-white hover:bg-rose-800 disabled:opacity-50"
                >
                    {pending && <Loader2 size={16} className="animate-spin" aria-hidden="true" />}
                    {pending ? 'Deleting…' : final ? 'Delete Staff' : 'Continue'}
                </button>
            </div>
        </dialog>
    );
}
