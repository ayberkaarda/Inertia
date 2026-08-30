import { useTranslation } from 'react-i18next';

export default function BadgeEditorModal({
    editingUser,
    allBadges,
    selectedBadges,
    onToggleBadge,
    onCancel,
    onSave,
}) {
    const { t } = useTranslation();
    return (
        <div className="fixed inset-0 z-100 flex items-center justify-center p-4 bg-black/80 backdrop-blur-md">
            <div className="bg-[#1a0b2e] border border-purple-500/40 rounded-3xl p-6 sm:p-10 shadow-2xl w-full max-w-2xl max-h-[90vh] overflow-y-auto">
                <div className="flex justify-between items-center mb-8">
                    <h3 className="text-lg font-black text-white uppercase italic">
                        {t('admin:badgeEditorModal.title')}{' '}
                        <span className="text-purple-400">{editingUser.name}</span>
                    </h3>
                    <button onClick={onCancel} className="text-slate-400 hover:text-white text-2xl">
                        ✕
                    </button>
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-10">
                    {allBadges.map((badge) => (
                        <label
                            key={badge.id}
                            className={`flex items-center gap-3 p-4 bg-[#0f0822] border rounded-2xl transition cursor-pointer ${selectedBadges.includes(badge.id) ? 'border-purple-500 bg-purple-500/10' : 'border-white/5'}`}
                        >
                            <input
                                type="checkbox"
                                checked={selectedBadges.includes(badge.id)}
                                onChange={() => onToggleBadge(badge.id)}
                                className="rounded-sm text-purple-600 bg-black/50 border-white/20 focus:ring-0 w-5 h-5"
                            />
                            <img
                                src={`/storage/${badge.icon}`}
                                className="w-8 h-8 object-contain"
                                alt=""
                            />
                            <span className="text-xs font-bold text-slate-200">{badge.name}</span>
                        </label>
                    ))}
                </div>
                <div className="flex flex-col sm:flex-row justify-end gap-4 mt-auto">
                    <button
                        onClick={onCancel}
                        className="px-8 py-3 rounded-xl text-xs font-black text-slate-400 hover:text-white transition uppercase"
                    >
                        {t('common:actions.cancel')}
                    </button>
                    <button
                        onClick={onSave}
                        className="bg-emerald-600 text-white px-10 py-3 rounded-xl text-xs font-black hover:bg-emerald-500 transition shadow-2xl"
                    >
                        {t('admin:badgeEditorModal.save')}
                    </button>
                </div>
            </div>
        </div>
    );
}
