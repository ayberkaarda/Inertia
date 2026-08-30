import { useTranslation } from 'react-i18next';

export default function CreateTaskForm({ draft, onChange, onSubmit }) {
    const { t } = useTranslation();

    return (
        <div className="flex flex-col sm:flex-row gap-1.5 mt-auto pt-3 border-t border-purple-500/10 shrink-0">
            <input
                type="text"
                value={draft?.title || ''}
                placeholder={t('sprints:taskForm.titlePlaceholder')}
                className="flex-1 w-full bg-[#1a0b2e] border border-purple-500/20 rounded-lg px-3 py-1.5 sm:py-2 text-xs text-white outline-hidden focus:border-purple-500/50 transition-colors"
                onChange={(e) => onChange({ ...draft, title: e.target.value })}
                onKeyDown={(e) => e.key === 'Enter' && onSubmit()}
            />
            <div className="flex gap-1.5 w-full sm:w-auto">
                <select
                    value={draft?.complexity || 5}
                    onChange={(e) => onChange({ ...draft, complexity: parseInt(e.target.value) })}
                    className="w-1/2 sm:w-[60px] bg-[#1a0b2e] text-slate-400 border border-purple-500/20 rounded-lg text-[9px] sm:text-xs font-bold outline-hidden text-center appearance-none shrink-0"
                >
                    {[...Array(10)].map((_, i) => (
                        <option key={i + 1} value={i + 1}>
                            {i + 1}★
                        </option>
                    ))}
                </select>
                <button
                    onClick={() => onSubmit()}
                    className="w-1/2 sm:w-auto bg-purple-600/20 hover:bg-purple-600 text-white px-3 py-1.5 sm:py-2 rounded-lg text-[9px] sm:text-xs font-black uppercase transition-all shadow-lg active:scale-95 shrink-0"
                >
                    {t('sprints:taskForm.add')}
                </button>
            </div>
        </div>
    );
}
