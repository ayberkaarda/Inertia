import { useTranslation } from 'react-i18next';

export default function ProjectInsightsTable({ dbProjects }) {
    const { t } = useTranslation();
    return (
        // 📌 Projects Insights (Gerçek Veri)
        <div className="bg-[#160d33]/80 backdrop-blur-xl p-4 sm:p-6 rounded-2xl sm:rounded-3xl border border-purple-500/20 shadow-2xl flex flex-col relative overflow-hidden">
            <div className="flex justify-between items-center mb-4 sm:mb-6 relative z-10">
                <h3 className="text-white font-black text-base sm:text-lg tracking-tight uppercase">
                    {t('aiInsights:projectInsights.heading')}
                </h3>
                <span className="text-slate-500 cursor-pointer hover:text-white text-lg sm:text-xl">
                    ⋮
                </span>
            </div>

            <div className="overflow-x-auto scrollbar-thin scrollbar-thumb-purple-500/20 relative z-10 pb-2">
                <table className="w-full text-left border-collapse min-w-[500px] sm:min-w-full">
                    <thead>
                        <tr className="text-slate-500 text-[9px] sm:text-[10px] font-black uppercase tracking-widest border-b border-white/10">
                            <th className="pb-2 sm:pb-3 pl-2 w-1/4">
                                {t('aiInsights:projectInsights.columns.taskName')}
                            </th>
                            <th className="pb-2 sm:pb-3 w-1/4 text-center">
                                {t('aiInsights:projectInsights.columns.complexity')}
                            </th>
                            <th className="pb-2 sm:pb-3 w-1/4 text-center">
                                {t('aiInsights:projectInsights.columns.assignmentReason')}
                            </th>
                            <th className="pb-2 sm:pb-3 w-1/4">
                                {t('aiInsights:projectInsights.columns.successConfidence')}
                            </th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-white/5">
                        {dbProjects.map((task, idx) => (
                            <tr key={idx} className="group hover:bg-white/5 transition-colors">
                                <td className="py-3 sm:py-4 pl-2">
                                    <span className="text-xs font-bold text-slate-200 uppercase tracking-wider truncate block max-w-[140px] sm:max-w-[200px]">
                                        {task.name}
                                    </span>
                                </td>
                                <td className="py-3 sm:py-4 text-center">
                                    <span className="text-xs font-black text-white">
                                        {task.complexity}★
                                    </span>
                                </td>
                                <td className="py-3 sm:py-4 text-center">
                                    <span className="text-[9px] sm:text-[10px] font-black text-slate-400 uppercase tracking-tighter bg-white/5 px-2 py-1 rounded-md whitespace-nowrap">
                                        {task.reason}
                                    </span>
                                </td>
                                <td className="py-3 sm:py-4 pr-4">
                                    <div className="flex flex-col gap-1.5 w-full">
                                        <div className="flex justify-between">
                                            <span
                                                className={`text-[9px] sm:text-[10px] font-black ${task.confidence > 50 ? 'text-emerald-400' : 'text-pink-400'}`}
                                            >
                                                %{task.confidence}
                                            </span>
                                            <span className="text-[7px] sm:text-[8px] text-slate-500 font-bold uppercase tracking-widest">
                                                {t('aiInsights:projectInsights.calculatedRisk')}
                                            </span>
                                        </div>
                                        <div className="w-full h-1 bg-white/5 rounded-full overflow-hidden">
                                            <div
                                                className={`h-full transition-all duration-1000 ${task.confidence > 50 ? 'bg-emerald-500' : 'bg-pink-500'}`}
                                                style={{ width: `${task.confidence}%` }}
                                            ></div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}
