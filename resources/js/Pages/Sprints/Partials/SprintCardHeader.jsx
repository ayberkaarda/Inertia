import { useTranslation } from 'react-i18next';

const getStatusStyle = (status) => {
    const styles = {
        active: 'bg-emerald-500/20 text-emerald-400 border-emerald-500/50 hover:bg-emerald-500/30',
        planned: 'bg-blue-500/20 text-blue-400 border-blue-500/50 hover:bg-blue-500/30',
        completed: 'bg-purple-500/20 text-purple-400 border-purple-500/50 hover:bg-purple-500/30',
        expired: 'bg-red-500/20 text-red-400 border-red-500/50 hover:bg-red-500/30 line-through',
    };
    return styles[status] || 'bg-slate-500/20 text-slate-400';
};

export default function SprintCardHeader({
    sprint,
    isSprintOver,
    hasAccess,
    realIsAdmin,
    availableBadges,
    sprintActions,
}) {
    const { t } = useTranslation();
    const sprintSkills = sprint.required_skill
        ? sprint.required_skill.split(',').map((s) => s.trim())
        : [];

    return (
        <div className="flex flex-col sm:flex-row justify-between items-start mb-4 border-b border-purple-500/10 pb-4 mt-2 sm:mt-0 gap-3 shrink-0">
            <div className="flex-1 min-w-0 overflow-hidden w-full">
                <div className="flex items-center gap-3">
                    <h3
                        className={`text-base sm:text-xl font-bold truncate ${isSprintOver ? 'text-slate-500' : 'text-white'}`}
                    >
                        {sprint.name}
                    </h3>
                    {realIsAdmin && !isSprintOver && (
                        <div className="flex gap-1.5 shrink-0">
                            <button
                                type="button"
                                onClick={() => sprintActions.onEdit(sprint)}
                                className="text-blue-400 hover:text-blue-300 text-sm hover:scale-110 transition-transform"
                            >
                                ✏️
                            </button>
                            <button
                                type="button"
                                onClick={() => sprintActions.onDelete(sprint.id)}
                                className="text-red-400 hover:text-red-300 text-sm hover:scale-110 transition-transform"
                            >
                                🗑️
                            </button>
                        </div>
                    )}
                    {/* Zombi modda edit butonu */}
                    {realIsAdmin && isSprintOver && (
                        <div className="flex gap-1.5 shrink-0">
                            <button
                                type="button"
                                onClick={() => sprintActions.onEdit(sprint)}
                                className="text-blue-400 hover:text-blue-300 text-sm hover:scale-110 transition-transform"
                            >
                                ✏️
                            </button>
                            <button
                                type="button"
                                onClick={() => sprintActions.onDelete(sprint.id)}
                                className="text-red-400 hover:text-red-300 text-sm hover:scale-110 transition-transform"
                            >
                                🗑️
                            </button>
                        </div>
                    )}
                </div>

                <div className="flex flex-wrap gap-1 mt-2">
                    {sprintSkills.map((s, i) => (
                        <span
                            key={i}
                            className={`text-[8px] sm:text-[9px] px-1.5 py-0.5 rounded-sm border uppercase font-bold tracking-tight ${isSprintOver ? 'bg-slate-900 text-slate-600 border-slate-800' : availableBadges.includes(s) ? 'bg-purple-500/10 text-purple-300 border-purple-500/30' : 'bg-blue-500/10 text-blue-300 border-blue-500/30'}`}
                        >
                            {s}
                        </span>
                    ))}
                </div>
                <p className="text-[8px] sm:text-[10px] text-slate-500 mt-2 font-black uppercase tracking-widest">
                    {sprint.status === 'expired'
                        ? t('sprints:card.expiredLabel')
                        : t('sprints:card.deadlineLabel')}
                    : {sprint.end_date}
                </p>
            </div>

            {/* KASA (VAULT) VE DURUM (STATUS) BUTONLARI */}
            <div className="flex flex-row items-center justify-between sm:justify-end w-full sm:w-auto gap-2 shrink-0">
                {sprint.status === 'active' ? (
                    hasAccess ? (
                        <button
                            onClick={() => sprintActions.onOpenVault()}
                            className="bg-emerald-500/10 border border-emerald-500/30 text-emerald-400 hover:bg-emerald-500/20 px-3 py-1.5 rounded-lg flex items-center gap-1.5 transition-all font-bold text-[9px] uppercase tracking-widest"
                            title={t('sprints:card.vaultOpenTitle')}
                        >
                            <svg
                                className="w-3.5 h-3.5"
                                fill="none"
                                stroke="currentColor"
                                viewBox="0 0 24 24"
                            >
                                <path
                                    strokeLinecap="round"
                                    strokeLinejoin="round"
                                    strokeWidth="2"
                                    d="M5 8h14M5 8a2 2 0 110-4h14a2 2 0 110 4M5 8v10a2 2 0 002 2h10a2 2 0 002-2V8m-9 4h4"
                                ></path>
                            </svg>
                            {t('sprints:card.vault')}
                        </button>
                    ) : (
                        <div
                            className="bg-slate-800/30 border border-slate-700/30 text-slate-500 px-3 py-1.5 rounded-lg flex items-center gap-1.5 cursor-not-allowed font-bold text-[9px] uppercase tracking-widest"
                            title={t('sprints:card.vaultLockedTitle')}
                        >
                            <svg
                                className="w-3.5 h-3.5"
                                fill="none"
                                stroke="currentColor"
                                viewBox="0 0 24 24"
                            >
                                <path
                                    strokeLinecap="round"
                                    strokeLinejoin="round"
                                    strokeWidth="2"
                                    d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"
                                ></path>
                            </svg>
                            {t('sprints:card.locked')}
                        </div>
                    )
                ) : (
                    <button
                        onClick={() => (hasAccess ? sprintActions.onOpenVault() : null)}
                        disabled={!hasAccess}
                        className={`px-3 py-1.5 rounded-lg flex items-center gap-1.5 transition-all font-bold text-[9px] uppercase tracking-widest ${
                            hasAccess
                                ? 'bg-red-500/10 border border-red-500/30 text-red-400 hover:bg-red-500/20 cursor-pointer'
                                : 'bg-slate-800/30 border border-slate-700/30 text-slate-500 cursor-not-allowed'
                        }`}
                        title={
                            hasAccess
                                ? t('sprints:card.archiveAvailableTitle')
                                : t('sprints:card.archiveMemberOnlyTitle')
                        }
                    >
                        <svg
                            className="w-3.5 h-3.5"
                            fill="none"
                            stroke="currentColor"
                            viewBox="0 0 24 24"
                        >
                            <path
                                strokeLinecap="round"
                                strokeLinejoin="round"
                                strokeWidth="2"
                                d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"
                            ></path>
                        </svg>
                        {t('sprints:card.locked')}
                    </button>
                )}

                <button
                    onClick={() => sprintActions.onToggleStatus(sprint.id, sprint.status)}
                    disabled={!realIsAdmin}
                    className={`px-3 py-1.5 text-[9px] sm:text-[10px] rounded-lg uppercase font-black border transition-all ${getStatusStyle(sprint.status)} ${!realIsAdmin ? 'cursor-not-allowed opacity-50' : 'cursor-pointer active:scale-95'}`}
                    title={
                        realIsAdmin
                            ? t('sprints:card.statusToggleTitle')
                            : t('sprints:card.statusToggleDisabledTitle')
                    }
                >
                    {sprint.status}
                </button>
            </div>
        </div>
    );
}
