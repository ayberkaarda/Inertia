import { useTranslation } from 'react-i18next';

export default function ManageBadgesCard({
    isObserver,
    badgeData,
    onBadgeDataChange,
    onCreateBadge,
    allBadges,
    onDeleteBadge,
}) {
    const { t } = useTranslation();
    return (
        <div
            className={`bg-[#160d33]/90 backdrop-blur-xl border border-purple-500/20 rounded-3xl p-5 sm:p-8 shadow-2xl ${isObserver ? 'opacity-60' : ''}`}
        >
            <h2 className="text-base sm:text-xl font-black text-white tracking-wide mb-6 uppercase">
                {t('admin:badgesCard.title')}
            </h2>
            <form
                onSubmit={onCreateBadge}
                className="grid grid-cols-1 md:grid-cols-4 gap-4 items-end mb-8 border-b border-white/5 pb-8"
            >
                <div className="md:col-span-1">
                    <label className="block text-[10px] font-bold text-slate-400 uppercase mb-2">
                        {t('admin:badgesCard.nameLabel')}
                    </label>
                    <input
                        disabled={isObserver}
                        type="text"
                        value={badgeData.name}
                        onChange={(e) => onBadgeDataChange('name', e.target.value)}
                        className="bg-[#0f0822] border border-purple-500/30 text-white text-sm rounded-xl w-full p-3"
                        placeholder={t('admin:badgesCard.namePlaceholder')}
                    />
                </div>
                <div>
                    <label className="block text-[10px] font-bold text-slate-400 uppercase mb-2">
                        {t('admin:badgesCard.categoryLabel')}
                    </label>
                    <select
                        disabled={isObserver}
                        value={badgeData.category}
                        onChange={(e) => onBadgeDataChange('category', e.target.value)}
                        className="bg-[#0f0822] border border-purple-500/30 text-white text-sm rounded-xl w-full p-3"
                    >
                        <option value="frontend">{t('admin:badgesCard.categoryFrontend')}</option>
                        <option value="backend">{t('admin:badgesCard.categoryBackend')}</option>
                    </select>
                </div>
                <div>
                    <label className="block text-[10px] font-bold text-slate-400 uppercase mb-2">
                        {t('admin:badgesCard.iconLabel')}
                    </label>
                    <input
                        disabled={isObserver}
                        type="file"
                        onChange={(e) => onBadgeDataChange('icon', e.target.files[0])}
                        className="text-[10px] text-slate-400 file:bg-purple-500/20 file:text-purple-400 file:px-3 file:py-2 file:rounded-xl file:border-0"
                    />
                </div>
                <button
                    type="submit"
                    className="bg-purple-600 hover:bg-purple-500 text-white py-3 rounded-xl text-xs font-black transition"
                >
                    {t('admin:badgesCard.submit')}
                </button>
            </form>
            <div className="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-6 gap-4">
                {allBadges.map((badge) => (
                    <div
                        key={badge.id}
                        className="relative bg-[#0f0822] border border-white/5 p-4 rounded-2xl flex flex-col items-center gap-2 group"
                    >
                        <button
                            onClick={() => onDeleteBadge(badge.id)}
                            className="absolute -top-2 -right-2 bg-red-500 text-white w-6 h-6 rounded-full text-[10px] flex items-center justify-center opacity-0 group-hover:opacity-100 transition shadow-xl z-10"
                        >
                            ✕
                        </button>
                        <img
                            src={`/storage/${badge.icon}`}
                            className="w-10 h-10 object-contain"
                            alt=""
                        />
                        <span className="text-white text-[10px] font-bold text-center">
                            {badge.name}
                        </span>
                    </div>
                ))}
            </div>
        </div>
    );
}
