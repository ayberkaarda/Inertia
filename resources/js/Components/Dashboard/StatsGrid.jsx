import { useTranslation } from 'react-i18next';

export default function StatsGrid({
    matchRate,
    activeSprints,
    bottleneckAlerts,
    skillBalance,
    onActiveSprintsClick,
}) {
    const { t } = useTranslation();
    return (
        <div className="grid grid-cols-2 md:grid-cols-4 gap-3 sm:gap-6">
            {[
                { title: t('dashboard:stats.matchRate'), value: `${matchRate}%`, icon: '⭐' },
                {
                    title: t('dashboard:stats.activeSprints'),
                    value: activeSprints,
                    icon: '🏃',
                    onClick: onActiveSprintsClick,
                    isInteractive: true,
                },
                {
                    title: t('dashboard:stats.bottleneckAlerts'),
                    value: bottleneckAlerts,
                    icon: '⚠️',
                },
                { title: t('dashboard:stats.skillBalance'), value: skillBalance, icon: '📊' },
            ].map((card, idx) => (
                <div
                    key={idx}
                    onClick={card.onClick}
                    className={`bg-[#160d33]/80 backdrop-blur-xl p-4 sm:p-6 rounded-2xl border border-purple-500/20 flex flex-col sm:flex-row justify-between items-start sm:items-center relative overflow-hidden transition-all ${card.isInteractive ? 'cursor-pointer hover:border-purple-400 hover:scale-105 shadow-[0_0_15px_rgba(168,85,247,0.2)]' : ''}`}
                >
                    <div className="z-10 relative">
                        <h3 className="text-slate-500 text-[9px] sm:text-[10px] font-black uppercase tracking-widest mb-1">
                            {card.title}
                        </h3>
                        <p className="text-xl sm:text-3xl font-black text-white">{card.value}</p>
                    </div>
                    <div className="text-2xl sm:text-3xl opacity-20 absolute sm:relative right-2 top-2 sm:right-auto sm:top-auto z-0">
                        {card.icon}
                    </div>
                </div>
            ))}
        </div>
    );
}
