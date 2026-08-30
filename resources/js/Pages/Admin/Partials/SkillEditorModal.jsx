import { useTranslation } from 'react-i18next';

export default function SkillEditorModal({
    editingUserSkills,
    allSkills,
    selectedSkills,
    onToggleSkill,
    onUpdateSkillLevel,
    onCancel,
    onSave,
}) {
    const { t } = useTranslation();
    return (
        <div className="fixed inset-0 z-100 flex items-center justify-center p-4 bg-black/80 backdrop-blur-md">
            <div className="bg-[#0f0822] border border-blue-500/40 rounded-3xl p-6 sm:p-10 shadow-2xl w-full max-w-xl max-h-[90vh] overflow-y-auto">
                <div className="flex justify-between items-center mb-8">
                    <h3 className="text-lg font-black text-white uppercase italic">
                        {t('admin:skillEditorModal.title')}{' '}
                        <span className="text-blue-400">{editingUserSkills.name}</span>
                    </h3>
                    <button onClick={onCancel} className="text-slate-400 hover:text-white text-2xl">
                        ✕
                    </button>
                </div>
                <div className="flex flex-col gap-3 mb-10">
                    {allSkills.map((skill) => {
                        const active = selectedSkills.hasOwnProperty(skill.id);
                        return (
                            <div
                                key={skill.id}
                                className={`flex flex-col gap-3 p-4 bg-[#160d33] border rounded-2xl transition ${active ? 'border-blue-500 bg-blue-500/10' : 'border-white/5'}`}
                            >
                                <div className="flex items-center justify-between">
                                    <label className="flex items-center gap-3 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={active}
                                            onChange={() => onToggleSkill(skill.id)}
                                            className="rounded-sm text-blue-600 bg-black/50 border-white/20 focus:ring-0 w-5 h-5"
                                        />
                                        <span className="text-xs font-black text-white uppercase tracking-widest">
                                            {skill.name}
                                        </span>
                                    </label>
                                    {active && (
                                        <div className="flex items-center gap-2">
                                            <span className="text-[10px] font-black text-blue-400 uppercase">
                                                {t('admin:skillEditorModal.level')}
                                            </span>
                                            <input
                                                type="number"
                                                min="1"
                                                max="10"
                                                value={selectedSkills[skill.id] || 1}
                                                onChange={(e) =>
                                                    onUpdateSkillLevel(skill.id, e.target.value)
                                                }
                                                className="w-16 bg-[#0f0822] border border-blue-500/30 text-blue-300 text-xs font-black rounded-lg p-2 text-center focus:ring-0"
                                            />
                                        </div>
                                    )}
                                </div>
                            </div>
                        );
                    })}
                </div>
                <div className="flex flex-col sm:flex-row justify-end gap-4">
                    <button
                        onClick={onCancel}
                        className="px-8 py-3 rounded-xl text-xs font-black text-slate-400 hover:text-white transition uppercase"
                    >
                        {t('admin:skillEditorModal.abort')}
                    </button>
                    <button
                        onClick={onSave}
                        className="bg-blue-600 text-white px-10 py-3 rounded-xl text-xs font-black hover:bg-blue-500 transition shadow-2xl uppercase"
                    >
                        {t('admin:skillEditorModal.save')}
                    </button>
                </div>
            </div>
        </div>
    );
}
