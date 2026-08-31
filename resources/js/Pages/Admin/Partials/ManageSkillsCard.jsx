import { useTranslation } from 'react-i18next';

export default function ManageSkillsCard({
    isObserver,
    skillData,
    onSkillDataChange,
    onCreateSkill,
    allSkills,
    onDeleteSkill,
}) {
    const { t } = useTranslation();
    return (
        <div
            className={`bg-[#160d33]/90 backdrop-blur-xl border border-emerald-500/20 rounded-3xl p-5 sm:p-8 shadow-2xl ${isObserver ? 'opacity-60' : ''}`}
        >
            <h2 className="text-base sm:text-xl font-black text-white tracking-wide mb-6 uppercase">
                {t('admin:skillsCard.title')}
            </h2>
            <form
                onSubmit={onCreateSkill}
                className="grid grid-cols-1 md:grid-cols-3 gap-4 items-end mb-6"
            >
                <div>
                    <label className="block text-[10px] font-bold text-slate-400 uppercase mb-2">
                        {t('admin:skillsCard.nameLabel')}
                    </label>
                    <input
                        disabled={isObserver}
                        type="text"
                        value={skillData.name}
                        onChange={(e) => onSkillDataChange('name', e.target.value)}
                        className="bg-[#0f0822] border border-emerald-500/30 text-white text-sm rounded-xl w-full p-3 focus:ring-emerald-500"
                        placeholder={t('admin:skillsCard.namePlaceholder')}
                    />
                </div>
                <div>
                    <label className="block text-[10px] font-bold text-slate-400 uppercase mb-2">
                        {t('admin:skillsCard.categoryLabel')}
                    </label>
                    {/* `skills.category` is a NOT NULL enum('hard','soft'): the
                        two options here are the whole domain of the column. */}
                    <select
                        disabled={isObserver}
                        value={skillData.category}
                        onChange={(e) => onSkillDataChange('category', e.target.value)}
                        className="bg-[#0f0822] border border-emerald-500/30 text-white text-sm rounded-xl w-full p-3 focus:ring-emerald-500"
                    >
                        <option value="hard">{t('admin:skillsCard.categoryHard')}</option>
                        <option value="soft">{t('admin:skillsCard.categorySoft')}</option>
                    </select>
                </div>
                <button
                    type="submit"
                    className="bg-emerald-600 hover:bg-emerald-500 text-white py-3 rounded-xl text-xs font-black transition"
                >
                    {t('admin:skillsCard.add')}
                </button>
            </form>
            <div className="flex flex-wrap gap-2 max-h-40 overflow-y-auto pr-2 scrollbar-thin scrollbar-thumb-emerald-500/20">
                {allSkills.map((skill) => (
                    <div
                        key={skill.id}
                        className="bg-emerald-500/10 border border-emerald-500/30 px-3 py-1.5 rounded-lg flex items-center gap-2 group"
                    >
                        <span className="text-emerald-300 text-[10px] font-bold uppercase tracking-tighter">
                            {skill.name}
                        </span>
                        <button
                            onClick={() => onDeleteSkill(skill.id)}
                            className="text-red-400 hover:text-red-300 transition font-black"
                        >
                            ✕
                        </button>
                    </div>
                ))}
            </div>
        </div>
    );
}
