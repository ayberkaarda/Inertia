import { useTranslation } from 'react-i18next';

export default function SynergyGauge({ value }) {
    const { t } = useTranslation();
    return (
        /* 📊 Global Synergy Gauge */
        <div className="bg-[#160d33]/80 backdrop-blur-xl p-6 sm:p-8 rounded-2xl sm:rounded-3xl border border-purple-500/20 flex flex-col items-center justify-center text-center relative overflow-hidden">
            <div className="absolute top-0 left-0 w-full h-full bg-linear-to-br from-purple-500/5 to-transparent pointer-events-none"></div>
            <h3 className="text-white font-black text-base sm:text-lg mb-1 uppercase tracking-tight">
                {t('dashboard:synergyGauge.title')}
            </h3>
            <p className="text-slate-500 text-[9px] sm:text-[10px] font-black uppercase mb-6 sm:mb-8 tracking-[0.2em]">
                {t('dashboard:synergyGauge.subtitle')}{' '}
            </p>

            <div className="relative w-40 h-40 sm:w-48 sm:h-48">
                <svg className="w-full h-full transform -rotate-90" viewBox="0 0 100 100">
                    <circle cx="50" cy="50" r="40" stroke="#1f1244" strokeWidth="8" fill="none" />
                    <circle
                        cx="50"
                        cy="50"
                        r="40"
                        stroke="url(#synergyMoodGrad)"
                        strokeWidth="8"
                        fill="none"
                        strokeDasharray="251.2"
                        strokeDashoffset={251.2 - (251.2 * (value || 0)) / 100}
                        strokeLinecap="round"
                        className="transition-all duration-1000 ease-in-out"
                    />
                    <defs>
                        <linearGradient id="synergyMoodGrad" x1="0%" y1="0%" x2="100%" y2="0%">
                            <stop offset="0%" stopColor="#8b5cf6" />
                            <stop offset="100%" stopColor="#d946ef" />
                        </linearGradient>
                    </defs>
                </svg>
                <div className="absolute inset-0 flex flex-col items-center justify-center">
                    <div className="text-3xl sm:text-4xl mb-1 animate-bounce duration-2000">
                        {value >= 80 ? '🤩' : value >= 50 ? '😊' : '😟'}
                    </div>
                    <span className="text-4xl sm:text-5xl font-black text-white leading-none">
                        {value}%
                    </span>
                    <span
                        className={`text-[8px] sm:text-[9px] font-black mt-2 sm:mt-3 tracking-widest sm:tracking-[0.15em] uppercase transition-colors duration-500 ${value >= 80 ? 'text-emerald-400' : value >= 50 ? 'text-amber-400' : 'text-red-500'}`}
                    >
                        {value >= 80
                            ? t('dashboard:synergyGauge.status.optimal')
                            : value >= 50
                              ? t('dashboard:synergyGauge.status.average')
                              : t('dashboard:synergyGauge.status.critical')}
                    </span>
                </div>
            </div>
        </div>
    );
}
