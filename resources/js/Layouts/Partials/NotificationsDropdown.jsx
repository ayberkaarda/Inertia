import { useTranslation } from 'react-i18next';

// Üst çubuktaki bildirim zili ve açılır bildirim listesi.
export default function NotificationsDropdown({
    notifRef,
    isNotifOpen,
    setIsNotifOpen,
    unreadCount,
    notificationsList,
    onNotificationClick,
    getNotifText,
    onClearAll,
}) {
    const { t } = useTranslation();

    return (
        <div className="relative" ref={notifRef}>
            <div
                onClick={() => setIsNotifOpen(!isNotifOpen)}
                className="hover:scale-110 transition-transform cursor-pointer relative text-white bg-white/5 p-1.5 sm:p-2 rounded-full border border-white/10 text-sm sm:text-base"
            >
                🔔
                {unreadCount > 0 && (
                    <span className="absolute -top-0.5 -right-0.5 w-2.5 h-2.5 sm:w-3 sm:h-3 bg-red-500 rounded-full border-2 border-[#160d33] animate-pulse"></span>
                )}
            </div>

            {isNotifOpen && (
                <div className="absolute top-12 sm:top-14 right-0 w-[85vw] max-w-[320px] bg-[#1a0b2e] border border-purple-500/30 rounded-2xl shadow-[0_20px_50px_rgba(0,0,0,0.7)] z-50 overflow-hidden animate-in fade-in slide-in-from-top-2">
                    <div className="px-4 py-3 border-b border-white/5 bg-[#160d33]/50 flex justify-between items-center">
                        <span className="text-[10px] font-black uppercase tracking-widest text-slate-300">
                            {t('layout:notifications.title')}
                        </span>
                        <button
                            onClick={onClearAll}
                            className="text-[9px] font-bold text-purple-400 hover:text-purple-300 uppercase"
                        >
                            {t('layout:notifications.markAllRead')}
                        </button>
                    </div>
                    <div className="max-h-[50vh] overflow-y-auto p-2 scrollbar-thin scrollbar-thumb-purple-500/30">
                        {notificationsList.length > 0 ? (
                            notificationsList.map((n) => (
                                <div
                                    key={n.id}
                                    onClick={() => onNotificationClick(n)}
                                    className={`flex gap-3 p-3 rounded-xl mb-1 cursor-pointer transition-all ${n.read_at ? 'opacity-40' : 'bg-white/5 hover:bg-white/10 border border-white/5'}`}
                                >
                                    <div
                                        className={`w-2 h-2 mt-1.5 rounded-full shrink-0 ${n.read_at ? 'bg-slate-600' : 'bg-purple-500 shadow-[0_0_8px_rgba(168,85,247,0.6)]'}`}
                                    ></div>
                                    <div className="flex flex-col gap-0.5 text-left overflow-hidden">
                                        <p className="text-xs text-slate-200 leading-snug">
                                            {getNotifText(n.message)}
                                        </p>
                                        <span className="text-[9px] font-bold text-slate-500 uppercase">
                                            {n.created_at_human ||
                                                t('layout:notifications.justNow')}
                                        </span>
                                    </div>
                                </div>
                            ))
                        ) : (
                            <div className="py-10 text-center text-slate-500 italic text-xs">
                                {t('layout:notifications.empty')}
                            </div>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}
