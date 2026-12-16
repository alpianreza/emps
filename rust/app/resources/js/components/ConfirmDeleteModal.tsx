import { router } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useState } from 'react';
import Modal from './Modal';

export interface DeleteTarget {
    url: string;
    title?: string;
    description: string;
}

export default function ConfirmDeleteModal({
    target,
    onClose,
}: {
    target: DeleteTarget | null;
    onClose: () => void;
}) {
    const [deleting, setDeleting] = useState(false);

    function handleConfirm() {
        if (!target || deleting) return;
        setDeleting(true);
        router.post(
            target.url,
            {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    onClose();
                },
                onFinish: () => {
                    setDeleting(false);
                },
            },
        );
    }

    return (
        <Modal
            open={target !== null}
            onClose={() => {
                if (!deleting) onClose();
            }}
            title={target?.title ?? 'Konfirmasi Hapus Data'}
            subtitle="Tindakan ini akan menghapus entri secara permanen dan dicatat ke Audit Trail."
            size="sm"
            tone="danger"
            preventClose={deleting}
            footer={
                <>
                    <button
                        type="button"
                        disabled={deleting}
                        onClick={onClose}
                        className="px-3.5 py-2 rounded-lg border border-slate-300 bg-white text-xs font-semibold text-slate-700 hover:bg-slate-50 cursor-pointer disabled:opacity-50"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        disabled={deleting}
                        onClick={handleConfirm}
                        className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-red-600 text-xs font-semibold text-white hover:bg-red-700 cursor-pointer disabled:opacity-60"
                    >
                        <Trash2 className="h-3.5 w-3.5" aria-hidden="true" />
                        {deleting ? 'Menghapus...' : 'Ya, Hapus'}
                    </button>
                </>
            }
        >
            <p className="text-xs leading-relaxed text-slate-700">{target?.description}</p>
        </Modal>
    );
}
