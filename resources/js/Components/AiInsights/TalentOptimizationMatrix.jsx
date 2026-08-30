import { Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

export default function TalentOptimizationMatrix({ dbTalent }) {
    const { t } = useTranslation();
    return (
        // 📌 Talent Optimization Matrix (Gerçek Veri)
        <div className="bg-[#160d33]/80 backdrop-blur-xl p-4 sm:p-6 rounded-2xl sm:rounded-3xl border border-purple-500/20 shadow-2xl flex flex-col relative overflow-hidden">
            <h3 className="text-white font-black text-base sm:text-lg tracking-tight mb-4 sm:mb-6 uppercase relative z-10">
                {t('aiInsights:optimizationMatrix.heading')}
            </h3>

            <div className="overflow-x-auto scrollbar-thin scrollbar-thumb-purple-500/20 relative z-10 pb-2">
                <table className="w-full text-left border-collapse min-w-[600px] sm:min-w-full">
                    <thead>
                        <tr className="text-slate-500 text-[9px] sm:text-[10px] font-black uppercase tracking-widest border-b border-white/10">
                            <th className="pb-2 sm:pb-3 pl-2 w-1/3">
                                {t('aiInsights:optimizationMatrix.columns.employee')}
                            </th>
                            <th className="pb-2 sm:pb-3 w-1/4">
                                {t('aiInsights:optimizationMatrix.columns.skillSet')}
                            </th>
                            <th className="pb-2 sm:pb-3 w-1/6">
                                {t('aiInsights:optimizationMatrix.columns.performanceIndex')}
                            </th>
                            <th className="pb-2 sm:pb-3 w-1/4">
                                {t('aiInsights:optimizationMatrix.columns.growthPotential')}
                            </th>
                            <th className="pb-2 sm:pb-3 text-right pr-4"></th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-white/5">
                        {dbTalent.map((employee, idx) => (
                            <tr key={idx} className="group hover:bg-white/5 transition-colors">
                                <td className="py-3 sm:py-4 pl-2">
                                    <Link
                                        href={
                                            employee.id ? route('user.profile', employee.id) : '#'
                                        }
                                        className="flex items-center gap-3 sm:gap-4 group/profile w-fit"
                                    >
                                        <div className="relative transform transition-transform duration-300 group-hover/profile:scale-105 shrink-0">
                                            <img
                                                src={
                                                    employee.avatar
                                                        ? `/storage/${employee.avatar}`
                                                        : `https://ui-avatars.com/api/?name=${employee.name}&background=1a0b2e&color=8b5cf6&bold=true`
                                                }
                                                className="w-8 h-8 sm:w-10 sm:h-10 rounded-lg sm:rounded-xl border border-purple-500/30 object-cover shadow-[0_0_10px_rgba(168,85,247,0)] group-hover/profile:shadow-[0_0_15px_rgba(168,85,247,0.4)] transition-shadow"
                                            />
                                            <div className="absolute -bottom-1 -right-1 w-2.5 h-2.5 sm:w-3.5 sm:h-3.5 bg-[#160d33] rounded-full flex items-center justify-center">
                                                <div className="w-1.5 h-1.5 sm:w-2 sm:h-2 bg-emerald-500 rounded-full animate-pulse"></div>
                                            </div>
                                        </div>
                                        <div className="flex flex-col overflow-hidden min-w-0">
                                            <span className="text-xs sm:text-sm font-bold text-slate-200 truncate group-hover/profile:text-purple-400 transition-colors">
                                                {employee.name}
                                            </span>
                                            <span className="text-[9px] sm:text-[10px] text-slate-500 truncate">
                                                {employee.email}
                                            </span>
                                        </div>
                                    </Link>
                                </td>
                                <td className="py-3 sm:py-4">
                                    <div className="flex flex-wrap gap-1">
                                        {employee.skills.map((skill, i) => (
                                            <span
                                                key={i}
                                                className="text-[9px] sm:text-[10px] bg-purple-500/10 text-purple-300 px-1.5 py-0.5 rounded-sm border border-purple-500/20 font-bold uppercase whitespace-nowrap"
                                            >
                                                {skill}
                                            </span>
                                        ))}
                                    </div>
                                </td>
                                <td className="py-3 sm:py-4">
                                    <span
                                        className={`text-xs font-black ${employee.performance > 70 ? 'text-emerald-400' : 'text-amber-400'}`}
                                    >
                                        %{employee.performance}
                                    </span>
                                </td>
                                <td className="py-3 sm:py-4">
                                    <span
                                        className={`text-xs font-bold whitespace-nowrap ${employee.growth_raw > 0 ? 'text-emerald-400' : employee.growth_raw < 0 ? 'text-pink-500' : 'text-slate-400'}`}
                                    >
                                        {t('aiInsights:optimizationMatrix.skillGain', {
                                            value: employee.growth,
                                        })}
                                    </span>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}
