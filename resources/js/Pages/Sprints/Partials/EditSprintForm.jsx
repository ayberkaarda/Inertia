import { useTranslation } from 'react-i18next';

export default function EditSprintForm({
    data,
    onChange,
    onCancel,
    onSave,
    availableBadges,
    availableSkills,
}) {
    const { t } = useTranslation();
    const toggleEditItem = (item, type) => {
        const list = data[type].includes(item)
            ? data[type].filter((i) => i !== item)
            : [...data[type], item];
        onChange({ ...data, [type]: list });
    };

    return (
        <div className="w-full flex flex-col gap-4 mb-4 border-b border-blue-500/30 pb-4 shrink-0 animate-fadeIn relative z-20 bg-[#160d33]/90 p-4 sm:p-5 rounded-xl">
            <div className="text-[10px] font-black text-blue-400 uppercase tracking-wider">
                {t('sprints:editForm.title')}
            </div>

            <div className="flex flex-col sm:flex-row gap-3 w-full">
                <div className="flex-1">
                    <label className="text-[8px] font-bold text-slate-500 uppercase block mb-1">
                        {t('sprints:editForm.nameLabel')}
                    </label>
                    <input
                        type="text"
                        value={data.name}
                        onChange={(e) => onChange({ ...data, name: e.target.value })}
                        className="w-full bg-[#1a0b2e] border border-blue-500/40 rounded-lg text-xs text-white px-3 py-2 outline-hidden focus:ring-1 focus:ring-blue-500"
                    />
                </div>
                <div className="w-full sm:w-40 shrink-0">
                    <label className="text-[8px] font-bold text-slate-500 uppercase block mb-1">
                        {t('sprints:editForm.deadlineLabel')}
                    </label>
                    <input
                        type="date"
                        value={data.end_date}
                        onChange={(e) => onChange({ ...data, end_date: e.target.value })}
                        className="w-full bg-[#1a0b2e] border border-blue-500/40 rounded-lg text-xs text-white px-3 py-2 outline-hidden scheme-dark"
                    />
                </div>
            </div>

            {/* TEKNOLOJİ VE SKİLL DÜZENLEME PANELİ (MOBİL UYUMLU) */}
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 bg-[#0f0822] p-4 rounded-xl border border-purple-500/10">
                <div className="flex flex-col gap-2">
                    <label className="text-[9px] font-black text-purple-400 tracking-widest uppercase border-b border-purple-500/10 pb-1.5">
                        {t('sprints:editForm.techStackLabel')}
                    </label>
                    <div className="grid grid-cols-2 sm:grid-cols-3 gap-2 max-h-[120px] overflow-y-auto pr-1 scrollbar-thin scrollbar-thumb-purple-500/30">
                        {availableBadges.map((badge) => {
                            const hasBadge = data.badges.includes(badge);
                            return (
                                <div
                                    key={`edit-badge-${badge}`}
                                    onClick={() => toggleEditItem(badge, 'badges')}
                                    className={`cursor-pointer p-2 rounded-lg border flex items-center justify-center transition-all ${hasBadge ? 'bg-amber-500/10 border-amber-500/50 shadow-[0_0_10px_rgba(245,158,11,0.2)]' : 'bg-[#0a0516] border-purple-500/20 hover:border-purple-500/40 opacity-60 hover:opacity-100'}`}
                                >
                                    <span
                                        className={`text-[8px] font-black uppercase tracking-widest text-center ${hasBadge ? 'text-amber-400' : 'text-slate-500'}`}
                                    >
                                        {badge}
                                    </span>
                                </div>
                            );
                        })}
                    </div>
                </div>
                <div className="flex flex-col gap-2">
                    <label className="text-[9px] font-black text-blue-400 tracking-widest uppercase border-b border-blue-500/10 pb-1.5">
                        {t('sprints:editForm.coreSkillsLabel')}
                    </label>
                    <div className="grid grid-cols-2 gap-2 max-h-[120px] overflow-y-auto pr-1 scrollbar-thin scrollbar-thumb-blue-500/30">
                        {availableSkills.map((skill) => {
                            const hasSkill = data.skills.includes(skill);
                            return (
                                <div
                                    key={`edit-skill-${skill}`}
                                    onClick={() => toggleEditItem(skill, 'skills')}
                                    className={`cursor-pointer p-2 rounded-lg border flex items-center gap-1.5 transition-all ${hasSkill ? 'bg-blue-500/10 border-blue-500/50 shadow-[0_0_10px_rgba(59,130,246,0.2)]' : 'bg-[#0a0516] border-purple-500/20 hover:border-purple-500/40 opacity-60 hover:opacity-100'}`}
                                >
                                    <input
                                        type="checkbox"
                                        checked={hasSkill}
                                        readOnly
                                        className="rounded-sm border-purple-500/30 bg-[#0d0722] text-blue-500 focus:ring-blue-500/50 w-2.5 h-2.5 pointer-events-none"
                                    />
                                    <span
                                        className={`text-[8px] font-black uppercase tracking-widest truncate ${hasSkill ? 'text-blue-300' : 'text-slate-500'}`}
                                    >
                                        {skill}
                                    </span>
                                </div>
                            );
                        })}
                    </div>
                </div>
            </div>

            <div className="flex flex-col sm:flex-row justify-end gap-2 mt-2">
                <button
                    type="button"
                    onClick={onCancel}
                    className="w-full sm:w-auto bg-red-500/20 text-red-400 hover:bg-red-500/30 px-4 py-2 rounded-lg text-xs font-bold transition-all"
                >
                    {t('sprints:editForm.cancel')}
                </button>
                <button
                    type="button"
                    onClick={onSave}
                    className="w-full sm:w-auto bg-emerald-500/20 text-emerald-400 hover:bg-emerald-500/30 px-6 py-2 rounded-lg text-xs font-bold transition-all"
                >
                    {t('sprints:editForm.save')}
                </button>
            </div>
        </div>
    );
}
