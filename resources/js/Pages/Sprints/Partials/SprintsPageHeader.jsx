import { useTranslation } from 'react-i18next';

export default function SprintsPageHeader({ realIsAdmin, isCreating, onToggleCreating }) {
    const { t } = useTranslation();

    return (
        <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center mb-6 sm:mb-8 border-b border-purple-500/20 pb-4 gap-4 shrink-0">
            <div>
                <h2 className="text-xl sm:text-3xl font-bold text-white uppercase tracking-tight">
                    {t('sprints:header.title')}{' '}
                </h2>
                <p className="text-emerald-400 text-[10px] sm:text-xs mt-1 animate-pulse font-black uppercase tracking-widest">
                    {t('sprints:header.statusActive')}
                </p>
            </div>
            {realIsAdmin && (
                <button
                    onClick={onToggleCreating}
                    className="w-full sm:w-auto bg-purple-600 hover:bg-purple-500 text-white px-6 py-2.5 rounded-xl font-black text-xs uppercase tracking-widest shadow-lg transition-all active:scale-95"
                >
                    {isCreating
                        ? t('sprints:header.cancelCreate')
                        : t('sprints:header.createSprint')}
                </button>
            )}
        </div>
    );
}
