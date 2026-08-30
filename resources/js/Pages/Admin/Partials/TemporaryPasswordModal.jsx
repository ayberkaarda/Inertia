import { useTranslation } from 'react-i18next';

export default function TemporaryPasswordModal({ issuedPassword, copied, onCopy, onClose }) {
    const { t } = useTranslation();
    return (
        <div className="fixed inset-0 z-100 flex items-center justify-center p-4 bg-black/80 backdrop-blur-md">
            <div className="bg-[#1a0b2e] border border-amber-500/40 rounded-3xl p-6 sm:p-10 shadow-2xl w-full max-w-lg">
                <div className="flex justify-between items-center mb-6">
                    <h3 className="text-lg font-black text-white uppercase italic">
                        {t('admin:temporaryPasswordModal.title')}{' '}
                        <span className="text-amber-400">{issuedPassword.name}</span>
                    </h3>
                    <button onClick={onClose} className="text-slate-400 hover:text-white text-2xl">
                        ✕
                    </button>
                </div>

                <div className="bg-amber-500/10 border border-amber-500/30 p-4 rounded-2xl mb-6">
                    <span className="block text-[10px] font-black uppercase tracking-widest text-amber-400">
                        {t('admin:temporaryPasswordModal.warning')}
                    </span>
                </div>

                <label className="block text-[10px] font-bold text-slate-400 uppercase mb-2">
                    {issuedPassword.email}
                </label>
                <div className="flex gap-2 mb-8">
                    <input
                        readOnly
                        value={issuedPassword.password}
                        onFocus={(e) => e.target.select()}
                        className="bg-[#0f0822] border border-amber-500/30 text-amber-200 text-sm font-mono tracking-widest rounded-xl flex-1 p-3 focus:ring-amber-500"
                    />
                    <button
                        onClick={onCopy}
                        className="bg-amber-600 hover:bg-amber-500 text-white px-5 rounded-xl text-xs font-black transition uppercase"
                    >
                        {copied
                            ? t('admin:temporaryPasswordModal.copied')
                            : t('admin:temporaryPasswordModal.copy')}
                    </button>
                </div>

                <p className="text-[10px] text-slate-500 font-bold uppercase tracking-wide mb-8">
                    {t('admin:temporaryPasswordModal.sessionsTerminated')}
                </p>

                <div className="flex justify-end">
                    <button
                        onClick={onClose}
                        className="bg-amber-600 text-white px-10 py-3 rounded-xl text-xs font-black hover:bg-amber-500 transition shadow-2xl uppercase"
                    >
                        {t('admin:temporaryPasswordModal.done')}
                    </button>
                </div>
            </div>
        </div>
    );
}
