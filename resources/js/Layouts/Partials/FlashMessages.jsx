import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';

// One toast per flash key, stacked above the page content. Mounted once in
// SidebarHeaderLayout so every authenticated page gets it for free.
//
// The message TEXT comes straight from the controller (`->with('message', ...)`
// etc.) and is rendered verbatim — it is already worded server-side and must
// NOT be run through i18next. Only our own chrome (the dismiss button) is
// translated.
const TONES = {
    error: {
        wrapper: 'border-red-500/30 bg-red-500/10',
        dot: 'bg-red-500 shadow-[0_0_8px_rgba(239,68,68,0.6)]',
        text: 'text-red-200',
    },
    success: {
        wrapper: 'border-emerald-500/30 bg-emerald-500/10',
        dot: 'bg-emerald-500 shadow-[0_0_8px_rgba(16,185,129,0.6)]',
        text: 'text-emerald-200',
    },
    message: {
        wrapper: 'border-purple-500/30 bg-purple-500/10',
        dot: 'bg-purple-500 shadow-[0_0_8px_rgba(168,85,247,0.6)]',
        text: 'text-slate-200',
    },
};

function FlashToast({ toneKey, text, onDismiss }) {
    const { t } = useTranslation();
    const tone = TONES[toneKey];

    return (
        <div
            role={toneKey === 'error' ? 'alert' : 'status'}
            className={`flex items-start gap-3 rounded-2xl border px-4 py-3 shadow-[0_20px_50px_rgba(0,0,0,0.5)] backdrop-blur-md animate-in fade-in slide-in-from-top-2 ${tone.wrapper}`}
        >
            <div className={`mt-1.5 h-2 w-2 shrink-0 rounded-full ${tone.dot}`}></div>
            <p className={`flex-1 text-sm leading-snug ${tone.text}`}>{text}</p>
            <button
                type="button"
                onClick={onDismiss}
                aria-label={t('layout:flash.dismiss')}
                className="shrink-0 rounded-full p-1 text-slate-400 hover:text-slate-200 hover:bg-white/10 transition-colors"
            >
                ✕
            </button>
        </div>
    );
}

export default function FlashMessages() {
    const { flash } = usePage().props;
    const [dismissed, setDismissed] = useState({});

    // A fresh navigation can deliver a new message under the same key; reset
    // the per-key dismissal whenever the flash bag itself changes identity.
    useEffect(() => {
        setDismissed({});
    }, [flash]);

    if (!flash) {
        return null;
    }

    const entries = Object.entries(flash).filter(([key, text]) => text && !dismissed[key]);

    if (entries.length === 0) {
        return null;
    }

    return (
        <div className="flex flex-col gap-2 mb-4">
            {entries.map(([key, text]) => (
                <FlashToast
                    key={key}
                    toneKey={key}
                    text={text}
                    onDismiss={() => setDismissed((prev) => ({ ...prev, [key]: true }))}
                />
            ))}
        </div>
    );
}
