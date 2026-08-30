import { useTranslation } from 'react-i18next';

export default function CreateSprintForm({
    newSprint,
    onChange,
    onSubmit,
    availableBadges,
    availableSkills,
}) {
    const { t } = useTranslation();
    const toggleItem = (item, type) => {
        const list = newSprint[type].includes(item)
            ? newSprint[type].filter((i) => i !== item)
            : [...newSprint[type], item];
        onChange({ ...newSprint, [type]: list });
    };

    return (
        <form
            onSubmit={onSubmit}
            className="bg-[#0f0822] p-4 sm:p-6 rounded-2xl border border-emerald-500/30 mb-8 flex flex-col gap-4 sm:gap-6 animate-in fade-in slide-in-from-top-4 shadow-xl shrink-0"
        >
            <div className="flex flex-col md:flex-row gap-4 sm:gap-6">
                <div className="flex-1">
                    <label className="text-[9px] sm:text-[10px] text-slate-500 uppercase font-black tracking-widest mb-1.5 block">
                        {t('sprints:createForm.nameLabel')}
                    </label>
                    <input
                        type="text"
                        required
                        value={newSprint.name}
                        onChange={(e) => onChange({ ...newSprint, name: e.target.value })}
                        className="w-full bg-[#1a0b2e] border border-purple-500/30 rounded-xl px-4 py-2.5 text-sm text-white outline-hidden focus:border-emerald-500/50 transition-all"
                        placeholder={t('sprints:createForm.namePlaceholder')}
                    />
                </div>
                <div className="w-full md:w-48">
                    <label className="text-[9px] sm:text-[10px] text-slate-500 uppercase font-black tracking-widest mb-1.5 block">
                        {t('sprints:createForm.deadlineLabel')}
                    </label>
                    <input
                        type="date"
                        required
                        value={newSprint.end_date}
                        onChange={(e) => onChange({ ...newSprint, end_date: e.target.value })}
                        className="w-full bg-[#1a0b2e] border border-purple-500/30 rounded-xl px-4 py-2.5 text-sm text-white outline-hidden focus:border-emerald-500/50 transition-all scheme-dark"
                    />
                </div>
                <div className="w-full md:w-48">
                    <label className="text-[9px] sm:text-[10px] text-slate-500 uppercase font-black tracking-widest mb-1.5 block">
                        {t('sprints:createForm.startDateLabel')}
                    </label>
                    <input
                        type="date"
                        value={newSprint.start_date}
                        onChange={(e) => onChange({ ...newSprint, start_date: e.target.value })}
                        className="w-full bg-[#1a0b2e] border border-purple-500/30 rounded-xl px-4 py-2.5 text-sm text-white outline-hidden focus:border-emerald-500/50 transition-all scheme-dark"
                    />
                    <p className="text-[9px] text-slate-500 mt-1">
                        {t('sprints:createForm.startDateHint')}
                    </p>
                </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4 sm:gap-8 bg-[#160d33] p-4 sm:p-5 rounded-xl border border-purple-500/10">
                <div className="flex flex-col gap-3">
                    <label className="text-[9px] font-black text-purple-400 tracking-widest uppercase border-b border-purple-500/20 pb-2">
                        {t('sprints:createForm.techStackLabel')}
                    </label>
                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 max-h-[160px] overflow-y-auto pr-1 scrollbar-thin scrollbar-thumb-purple-500/30">
                        {availableBadges.map((badge) => {
                            const hasBadge = newSprint.badges.includes(badge);
                            return (
                                <div
                                    key={badge}
                                    onClick={() => toggleItem(badge, 'badges')}
                                    className={`cursor-pointer p-2 rounded-xl border flex flex-col items-center justify-center gap-1 transition-all ${hasBadge ? 'bg-amber-500/10 border-amber-500/50 shadow-[0_0_10px_rgba(245,158,11,0.2)]' : 'bg-[#0f0822] border-purple-500/20 hover:border-purple-500/40 opacity-60 hover:opacity-100'}`}
                                >
                                    <span
                                        className={`text-[8px] sm:text-[9px] font-black uppercase tracking-widest text-center ${hasBadge ? 'text-amber-400' : 'text-slate-400'}`}
                                    >
                                        {badge}
                                    </span>
                                </div>
                            );
                        })}
                    </div>
                </div>
                <div className="flex flex-col gap-3">
                    <label className="text-[9px] font-black text-blue-400 tracking-widest uppercase border-b border-blue-500/20 pb-2">
                        {t('sprints:createForm.coreSkillsLabel')}
                    </label>
                    <div className="grid grid-cols-2 sm:grid-cols-3 gap-2 max-h-[160px] overflow-y-auto pr-1 scrollbar-thin scrollbar-thumb-blue-500/30">
                        {availableSkills.map((skill) => {
                            const hasSkill = newSprint.skills.includes(skill);
                            return (
                                <div
                                    key={skill}
                                    onClick={() => toggleItem(skill, 'skills')}
                                    className={`cursor-pointer p-2 rounded-xl border flex items-center gap-2 transition-all ${hasSkill ? 'bg-blue-500/10 border-blue-500/50 shadow-[0_0_10px_rgba(59,130,246,0.2)]' : 'bg-[#0f0822] border-purple-500/20 hover:border-purple-500/40 opacity-60 hover:opacity-100'}`}
                                >
                                    <input
                                        type="checkbox"
                                        checked={hasSkill}
                                        readOnly
                                        className="rounded-sm border-purple-500/30 bg-[#0d0722] text-blue-500 focus:ring-blue-500/50 w-3 h-3 pointer-events-none"
                                    />
                                    <span
                                        className={`text-[8px] sm:text-[9px] font-black uppercase tracking-widest truncate ${hasSkill ? 'text-blue-300' : 'text-slate-400'}`}
                                    >
                                        {skill}
                                    </span>
                                </div>
                            );
                        })}
                    </div>
                </div>
            </div>

            <div className="flex justify-end">
                <button
                    type="submit"
                    className="w-full sm:w-auto bg-emerald-600 hover:bg-emerald-500 px-8 py-3 rounded-xl font-black text-xs uppercase tracking-widest text-white shadow-lg transition-all"
                >
                    {t('sprints:createForm.submit')}
                </button>
            </div>
        </form>
    );
}
