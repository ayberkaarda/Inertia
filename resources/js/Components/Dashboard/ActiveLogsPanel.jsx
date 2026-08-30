export default function ActiveLogsPanel({ activeTab, onTabChange, sprints, tasks }) {
    return (
        /* Tabs ve Tablolar */
        <div className="lg:col-span-2 bg-[#160d33]/80 backdrop-blur-xl p-4 sm:p-6 rounded-2xl sm:rounded-3xl border border-purple-500/20 shadow-2xl flex flex-col min-h-[350px] sm:min-h-[450px]">
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center mb-4 sm:mb-8 border-b border-white/5 pb-4 gap-4 sm:gap-0">
                <h3 className="text-white font-black text-base sm:text-xl tracking-tight uppercase">
                    Active Logs
                </h3>
                <div className="flex bg-black/40 p-1 rounded-lg sm:rounded-xl border border-purple-500/20 w-full sm:w-auto">
                    <button
                        onClick={() => onTabChange('sprints')}
                        className={`flex-1 sm:flex-none px-4 sm:px-5 py-1.5 sm:py-2 rounded-md sm:rounded-lg text-[10px] sm:text-xs font-black transition-all ${activeTab === 'sprints' ? 'bg-purple-600 text-white shadow-lg' : 'text-slate-500 hover:text-slate-300'}`}
                    >
                        SPRINTS
                    </button>
                    <button
                        onClick={() => onTabChange('tasks')}
                        className={`flex-1 sm:flex-none px-4 sm:px-5 py-1.5 sm:py-2 rounded-md sm:rounded-lg text-[10px] sm:text-xs font-black transition-all ${activeTab === 'tasks' ? 'bg-purple-600 text-white shadow-lg' : 'text-slate-500 hover:text-slate-300'}`}
                    >
                        TASKS
                    </button>
                </div>
            </div>

            <div className="overflow-x-auto scrollbar-thin scrollbar-thumb-purple-500/20 relative">
                <table className="w-full text-left min-w-[500px] sm:min-w-full">
                    <thead>
                        <tr className="text-slate-500 text-[9px] sm:text-[10px] font-black uppercase tracking-widest sm:tracking-[0.2em] border-b border-white/5">
                            {activeTab === 'sprints' ? (
                                <>
                                    <th className="pb-3 sm:pb-4 pl-2">Active Sprint</th>
                                    <th className="pb-3 sm:pb-4 text-center">Status</th>
                                    <th className="pb-3 sm:pb-4 text-center">Deadline</th>
                                    <th className="pb-3 sm:pb-4 text-right pr-4">Tasks</th>
                                </>
                            ) : (
                                <>
                                    <th className="pb-3 sm:pb-4 pl-2">Tasks</th>
                                    <th className="pb-3 sm:pb-4 text-center">Assigned</th>
                                    <th className="pb-3 sm:pb-4 text-center">Match</th>
                                    <th className="pb-3 sm:pb-4 text-right pr-4">Complexity</th>
                                </>
                            )}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-white/5">
                        {activeTab === 'sprints' ? (
                            sprints?.length > 0 ? (
                                sprints.map((s, i) => (
                                    <tr key={i} className="group hover:bg-white/5 transition-all">
                                        <td className="py-3 sm:py-5 pl-2">
                                            <div className="flex flex-col">
                                                <span className="text-xs sm:text-sm font-bold text-white group-hover:text-purple-400 transition-colors truncate max-w-[120px] sm:max-w-[200px]">
                                                    {s.name}
                                                </span>
                                                <div className="flex flex-wrap gap-1 mt-1">
                                                    {s.required_skill
                                                        ?.split(',')
                                                        .slice(0, 2)
                                                        .map((sk, si) => (
                                                            <span
                                                                key={si}
                                                                className="text-[7px] sm:text-[8px] bg-purple-500/10 text-purple-400 border border-purple-500/20 px-1.5 py-0.5 rounded-sm uppercase font-black"
                                                            >
                                                                {sk.trim()}
                                                            </span>
                                                        ))}
                                                </div>
                                            </div>
                                        </td>
                                        <td className="py-3 sm:py-5 text-center">
                                            <span className="text-[9px] sm:text-[10px] bg-emerald-500/10 text-emerald-400 border border-emerald-500/20 px-2 py-1 rounded-full font-black uppercase">
                                                Active
                                            </span>
                                        </td>
                                        <td className="py-3 sm:py-5 text-center">
                                            <span className="text-[10px] sm:text-xs font-bold text-slate-300">
                                                {s.end_date}
                                            </span>
                                        </td>
                                        <td className="py-3 sm:py-5 text-right pr-4">
                                            <span className="text-xs sm:text-sm font-black text-white">
                                                {s.tasks?.length || 0}
                                            </span>
                                        </td>
                                    </tr>
                                ))
                            ) : (
                                <tr>
                                    <td
                                        colSpan="4"
                                        className="py-10 sm:py-20 text-center text-slate-600 italic text-xs"
                                    >
                                        No active deployments.
                                    </td>
                                </tr>
                            )
                        ) : tasks?.filter((t) => !t.is_completed).length > 0 ? (
                            tasks
                                .filter((t) => !t.is_completed)
                                .map((t, i) => {
                                    const match = Math.max(10, 100 - t.complexity_level * 5);
                                    return (
                                        <tr
                                            key={i}
                                            className="group hover:bg-white/5 transition-all"
                                        >
                                            <td className="py-3 sm:py-5 pl-2">
                                                <div className="flex flex-col max-w-[120px] sm:max-w-[200px]">
                                                    <span
                                                        className="text-xs sm:text-sm font-bold truncate text-slate-200 group-hover:text-purple-400"
                                                        title={t.title}
                                                    >
                                                        {t.title}
                                                    </span>

                                                    {/* 🌟 DETERMİNİSTİK SEÇİM VE MOR TAG TASARIMI BURASI */}
                                                    <div className="flex flex-wrap gap-1 mt-1">
                                                        {(() => {
                                                            const skills =
                                                                t.required_skills ||
                                                                t.requiredSkills ||
                                                                [];
                                                            const badges = t.badges || [];
                                                            let pool = [];

                                                            if (skills.length > 0) {
                                                                pool = [...skills];
                                                            } else if (badges.length > 0) {
                                                                pool = [...badges];
                                                            }

                                                            if (pool.length === 0) {
                                                                return (
                                                                    <span className="text-[8px] sm:text-[9px] text-slate-500 font-bold uppercase truncate">
                                                                        GENERAL PROTOCOL
                                                                    </span>
                                                                );
                                                            }

                                                            // Sunucudan gelen sırayla ilk 2
                                                            // etiketi al. Eskiden havuz
                                                            // Math.random() ile karıştırılıyordu:
                                                            // aynı görev her render'da BAŞKA
                                                            // yetenekleri gösteriyordu (yani
                                                            // gösterilen etiket bir veri değil,
                                                            // zar atışıydı) ve index key'li
                                                            // liste her seferinde farklı içerikle
                                                            // eşleşip React reconciliation'ını
                                                            // boşa çalıştırıyordu. Seçim artık
                                                            // deterministik; key de index değil
                                                            // öğe kimliği.
                                                            const selected = pool.slice(0, 2);

                                                            return selected.map((item, idx) => (
                                                                <span
                                                                    key={item.id ?? idx}
                                                                    className="text-[7px] sm:text-[8px] bg-purple-500/10 text-purple-400 border border-purple-500/20 px-1.5 py-0.5 rounded-sm uppercase font-black shadow-xs"
                                                                >
                                                                    {item.name}
                                                                </span>
                                                            ));
                                                        })()}
                                                    </div>
                                                </div>
                                            </td>
                                            <td className="py-3 sm:py-5 text-center">
                                                <div className="flex justify-center -space-x-1.5 sm:-space-x-2">
                                                    {t.users?.slice(0, 3).map((u, ui) => (
                                                        <img
                                                            key={ui}
                                                            src={
                                                                u.avatar
                                                                    ? `/storage/${u.avatar}`
                                                                    : `https://ui-avatars.com/api/?name=${u.name}&background=random&color=fff&bold=true`
                                                            }
                                                            className="w-6 h-6 sm:w-8 sm:h-8 rounded-full border-2 border-[#160d33] shadow-lg object-cover"
                                                            title={u.name}
                                                        />
                                                    ))}
                                                </div>
                                            </td>
                                            <td className="py-3 sm:py-5 text-center">
                                                <span
                                                    className={`text-[10px] sm:text-xs font-black ${match > 80 ? 'text-emerald-400' : 'text-amber-400'}`}
                                                >
                                                    %{match}
                                                </span>
                                            </td>
                                            <td className="py-3 sm:py-5 text-right pr-4">
                                                <div className="flex items-center justify-end gap-2 sm:gap-3">
                                                    <span className="text-white text-[10px] sm:text-xs font-black font-mono">
                                                        {t.complexity_level}
                                                    </span>
                                                    <div className="w-12 sm:w-20 h-1 sm:h-1.5 bg-white/5 rounded-full overflow-hidden shadow-inner">
                                                        <div
                                                            className={`h-full transition-all duration-1000 ${t.complexity_level > 7 ? 'bg-red-500' : 'bg-purple-500'}`}
                                                            style={{
                                                                width: `${t.complexity_level * 10}%`,
                                                            }}
                                                        ></div>
                                                    </div>
                                                </div>
                                            </td>
                                        </tr>
                                    );
                                })
                        ) : (
                            <tr>
                                <td
                                    colSpan="4"
                                    className="py-10 sm:py-20 text-center text-slate-600 italic text-xs"
                                >
                                    No active tasks.
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
        </div>
    );
}
