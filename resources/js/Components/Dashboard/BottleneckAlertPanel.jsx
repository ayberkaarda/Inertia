import { useTranslation } from 'react-i18next';

export default function BottleneckAlertPanel({ bottleneckAlerts }) {
    const { t } = useTranslation();
    return (
        /* Bottleneck Alert */
        <div
            className={`bg-[#160d33]/80 backdrop-blur-xl p-4 sm:p-6 rounded-2xl sm:rounded-3xl border shadow-2xl transition-all duration-500 ${
                bottleneckAlerts === 0
                    ? 'border-emerald-500/20'
                    : bottleneckAlerts <= 2
                      ? 'border-amber-500/20'
                      : 'border-red-500/20'
            }`}
        >
            <div
                className={`flex items-center gap-2 sm:gap-3 mb-3 sm:mb-4 font-black text-[10px] sm:text-xs uppercase tracking-widest ${
                    bottleneckAlerts === 0
                        ? 'text-emerald-500'
                        : bottleneckAlerts <= 2
                          ? 'text-amber-500'
                          : 'text-red-500'
                }`}
            >
                <span
                    className={`w-1.5 h-1.5 sm:w-2 sm:h-2 rounded-full ${bottleneckAlerts === 0 ? 'bg-emerald-500' : 'bg-current animate-ping'}`}
                ></span>{' '}
                {bottleneckAlerts === 0
                    ? t('dashboard:bottleneckAlertPanel.header.systemStatus')
                    : t('dashboard:bottleneckAlertPanel.header.resourceAlerts')}
            </div>
            <p className="text-xs sm:text-sm text-slate-400 leading-relaxed font-medium">
                {bottleneckAlerts === 0 ? (
                    <>
                        {t('dashboard:bottleneckAlertPanel.messages.clearPrefix')}{' '}
                        <span className="text-emerald-400 font-bold">
                            {t('dashboard:bottleneckAlertPanel.status.clear')}
                        </span>
                        {t('dashboard:bottleneckAlertPanel.messages.clearSuffix')}
                    </>
                ) : bottleneckAlerts <= 2 ? (
                    <>
                        {t('dashboard:bottleneckAlertPanel.messages.detectedPrefix')}{' '}
                        <span className="text-white font-bold">{bottleneckAlerts}</span>{' '}
                        {t('dashboard:bottleneckAlertPanel.messages.minorSuffix')}{' '}
                        <span className="text-amber-400 font-bold">
                            {t('dashboard:bottleneckAlertPanel.status.stable')}
                        </span>
                        .
                    </>
                ) : (
                    <>
                        {t('dashboard:bottleneckAlertPanel.messages.detectedPrefix')}{' '}
                        <span className="text-white font-bold">{bottleneckAlerts}</span>{' '}
                        {t('dashboard:bottleneckAlertPanel.messages.complexSuffix')}{' '}
                        <span className="text-red-400 font-bold">
                            {t('dashboard:bottleneckAlertPanel.status.critical')}
                        </span>
                        .
                    </>
                )}
            </p>
        </div>
    );
}
