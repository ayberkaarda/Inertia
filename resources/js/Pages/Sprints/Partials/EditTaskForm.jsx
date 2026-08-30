import { useTranslation } from 'react-i18next';

export default function EditTaskForm({
    data,
    onDataChange,
    skillRows,
    onSkillRowsChange,
    skillOptions,
    onCancel,
    onSave,
}) {
    const { t } = useTranslation();
    // Yetenek satiri islemleri. Ayni yetenek iki kez secilemesin diye
    // asagidaki <select> zaten baskalarinca kullanilan secenekleri
    // gizliyor; sunucu tarafinda ayni kural `distinct` ile duruyor.
    const addSkillRow = () => {
        const used = skillRows.map((row) => row.skill_id);
        const next = skillOptions.find((option) => !used.includes(option.id));
        if (!next) return;
        onSkillRowsChange([...skillRows, { skill_id: next.id, min_required_level: 1 }]);
    };

    const updateSkillRow = (index, patch) =>
        onSkillRowsChange(skillRows.map((row, i) => (i === index ? { ...row, ...patch } : row)));

    const removeSkillRow = (index) => onSkillRowsChange(skillRows.filter((_, i) => i !== index));

    return (
        <div className="w-full bg-[#1a0b2e] border border-blue-500/40 p-3 rounded-xl shadow-xl flex flex-col gap-3 animate-fadeIn">
            <div className="text-[9px] font-black text-blue-400 uppercase tracking-wider">
                {t('sprints:editTaskForm.title')}
            </div>
            <input
                type="text"
                value={data.title}
                onChange={(e) => onDataChange({ ...data, title: e.target.value })}
                className="w-full bg-[#0f0822] border border-purple-500/30 rounded-lg text-xs text-white px-3 py-2 outline-hidden focus:border-blue-500 transition-all"
            />

            {/* GEREKEN YETENEKLER + ASGARI SEVIYE.
                `card_skill.min_required_level` bugune kadar
                HER kartta 1'di; onu yazan tek yol kart
                olusturulurken calisan sabitti. Sonucu
                skorlamada gorunuyordu: motorun dort
                bileseninden biri (`proficiency_fit`) sabit
                bir paydayla hesaplandigi icin hicbir adayi
                digerinden ayiramiyordu. Bu form o kolonun
                ilk gercek yazma yolu. */}
            <div className="flex flex-col gap-2 border-t border-white/5 pt-2">
                <div className="flex items-center justify-between">
                    <span className="text-[9px] font-black text-purple-400 uppercase tracking-wider">
                        {t('sprints:editTaskForm.requiredSkillsLabel')}
                    </span>
                    <button
                        type="button"
                        onClick={addSkillRow}
                        disabled={skillRows.length >= skillOptions.length}
                        title={t('sprints:editTaskForm.addSkillTitle')}
                        className="px-2 h-6 rounded-sm bg-purple-500/15 text-purple-300 hover:bg-purple-500/25 text-[10px] font-black disabled:opacity-30 disabled:cursor-not-allowed transition-all"
                    >
                        {t('sprints:editTaskForm.addSkill')}
                    </button>
                </div>

                {skillOptions.length === 0 && (
                    <span className="text-[9px] text-slate-500">
                        {t('sprints:editTaskForm.noSkillsDefined')}
                    </span>
                )}

                {skillRows.length === 0 && skillOptions.length > 0 && (
                    <span className="text-[9px] text-slate-500">
                        {t('sprints:editTaskForm.noSkillRequirements')}
                    </span>
                )}

                {skillRows.map((row, index) => (
                    <div key={`skill-row-${row.skill_id}`} className="flex items-center gap-1.5">
                        <select
                            aria-label={t('sprints:editTaskForm.requiredSkillAria')}
                            value={row.skill_id}
                            onChange={(e) =>
                                updateSkillRow(index, {
                                    skill_id: parseInt(e.target.value, 10),
                                })
                            }
                            className="flex-1 min-w-0 bg-[#0f0822] border border-purple-500/30 text-slate-300 text-[11px] outline-hidden rounded-sm p-1"
                        >
                            {skillOptions
                                .filter(
                                    (option) =>
                                        option.id === row.skill_id ||
                                        !skillRows.some((other) => other.skill_id === option.id),
                                )
                                .map((option) => (
                                    <option key={option.id} value={option.id}>
                                        {option.name}
                                    </option>
                                ))}
                        </select>

                        <select
                            aria-label={t('sprints:editTaskForm.minLevelAria')}
                            value={row.min_required_level}
                            onChange={(e) =>
                                updateSkillRow(index, {
                                    min_required_level: parseInt(e.target.value, 10),
                                })
                            }
                            title={t('sprints:editTaskForm.minLevelTitle')}
                            className="shrink-0 bg-[#0f0822] border border-blue-500/30 text-slate-300 text-[11px] outline-hidden rounded-sm p-1 font-bold"
                        >
                            {[...Array(10)].map((_, i) => (
                                <option key={i + 1} value={i + 1}>
                                    Lv {i + 1}
                                </option>
                            ))}
                        </select>

                        <button
                            type="button"
                            onClick={() => removeSkillRow(index)}
                            title={t('sprints:editTaskForm.removeSkillTitle')}
                            className="shrink-0 px-2 h-6 bg-red-500/10 text-red-400 hover:bg-red-500/20 rounded-sm text-[10px] font-bold transition-all"
                        >
                            ✖
                        </button>
                    </div>
                ))}
            </div>

            <div className="flex justify-between items-center w-full mt-1 shrink-0">
                <div className="flex items-center gap-1.5 shrink-0">
                    <span className="text-[10px] text-slate-500 font-bold uppercase">
                        {t('sprints:editTaskForm.levelLabel')}
                    </span>
                    <select
                        value={data.complexity_level}
                        onChange={(e) =>
                            onDataChange({
                                ...data,
                                complexity_level: parseInt(e.target.value),
                            })
                        }
                        className="bg-[#0f0822] border border-blue-500/30 text-slate-300 text-xs outline-hidden rounded-sm p-1 font-bold"
                    >
                        {[...Array(10)].map((_, i) => (
                            <option key={i + 1} value={i + 1}>
                                {i + 1}★
                            </option>
                        ))}
                    </select>
                </div>
                <div className="flex items-center gap-1.5 shrink-0">
                    <button
                        type="button"
                        onClick={onCancel}
                        className="flex items-center justify-center px-3 h-7 bg-red-500/10 text-red-400 hover:bg-red-500/20 rounded-sm font-bold transition-all text-xs"
                    >
                        ✖
                    </button>
                    <button
                        type="button"
                        onClick={onSave}
                        className="flex items-center justify-center px-3 h-7 bg-emerald-500/20 text-emerald-400 hover:bg-emerald-500/30 rounded-sm text-xs font-bold transition-all"
                    >
                        {t('sprints:editTaskForm.save')}
                    </button>
                </div>
            </div>
        </div>
    );
}
