import { useTranslation } from 'react-i18next';

export default function SmartSuggestionPanel({ suggestion, onSuggestionClick }) {
    const { t } = useTranslation();
    return (
        /* Neural Suggestion */
        <div className="bg-linear-to-br from-purple-900/20 to-transparent backdrop-blur-xl p-4 sm:p-6 rounded-2xl sm:rounded-3xl border border-purple-500/30 shadow-2xl">
            <h3 className="text-purple-400 font-black text-[10px] sm:text-xs uppercase tracking-[0.2em] mb-4 sm:mb-6">
                {t('dashboard:suggestion.title')}
            </h3>
            {suggestion ? (
                <div
                    onClick={onSuggestionClick}
                    className="p-3 sm:p-4 bg-emerald-500/10 border border-emerald-500/20 rounded-xl sm:rounded-2xl cursor-pointer hover:bg-emerald-500/20 transition-all group"
                >
                    <div className="text-xl sm:text-2xl mb-2 sm:mb-3 group-hover:animate-bounce w-fit">
                        🎯
                    </div>
                    <p className="text-xs sm:text-sm text-emerald-100 font-medium leading-relaxed">
                        {suggestion.message}
                    </p>
                </div>
            ) : (
                <div className="text-center py-6 sm:py-10 opacity-30 text-[10px] sm:text-xs italic">
                    {t('dashboard:suggestion.scanning')}
                </div>
            )}
        </div>
    );
}
