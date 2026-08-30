import { useTranslation } from 'react-i18next';
import { SUPPORTED_LANGUAGES } from '@/i18n';

// Compact EN/TR segmented toggle. The button labels are ISO language codes,
// not prose, so they are deliberately not translated; the accessible name and
// the tooltip are.
export default function LanguageSwitcher({ className = '' }) {
    const { t, i18n } = useTranslation();
    const active = i18n.resolvedLanguage;

    return (
        <div
            role="group"
            aria-label={t('common:language.label')}
            className={`flex items-center gap-0.5 rounded-full bg-white/5 border border-white/10 p-0.5 ${className}`}
        >
            {SUPPORTED_LANGUAGES.map((language) => {
                const isActive = language === active;

                return (
                    <button
                        key={language}
                        type="button"
                        lang={language}
                        title={t(`common:language.${language}`)}
                        aria-pressed={isActive}
                        onClick={() => i18n.changeLanguage(language)}
                        className={`px-2 py-0.5 sm:px-2.5 sm:py-1 rounded-full text-[10px] sm:text-[11px] font-black uppercase tracking-widest transition-all ${
                            isActive
                                ? 'bg-purple-600/30 text-white border border-purple-500/30 shadow-[0_0_10px_rgba(168,85,247,0.25)]'
                                : 'border border-transparent text-slate-400 hover:text-white hover:bg-white/5'
                        }`}
                    >
                        {language}
                    </button>
                );
            })}
        </div>
    );
}
