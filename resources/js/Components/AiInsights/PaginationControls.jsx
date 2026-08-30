import { useTranslation } from 'react-i18next';

export default function PaginationControls({ currentPage, totalPages, onPrevPage, onNextPage }) {
    const { t } = useTranslation();
    return (
        // 🌟 SAYFALAMA OKLARI
        <div className="flex items-center justify-center gap-4 mt-6 pt-4 border-t border-white/5">
            <button
                onClick={onPrevPage}
                disabled={currentPage === 1}
                className="p-2 sm:p-2.5 rounded-full bg-[#160d33] hover:bg-purple-500/20 border border-purple-500/30 disabled:opacity-30 disabled:cursor-not-allowed transition-all duration-300"
            >
                <svg
                    className="w-4 h-4 sm:w-5 sm:h-5 text-purple-400"
                    fill="none"
                    stroke="currentColor"
                    viewBox="0 0 24 24"
                >
                    <path
                        strokeLinecap="round"
                        strokeLinejoin="round"
                        strokeWidth="3"
                        d="M15 19l-7-7 7-7"
                    />
                </svg>
            </button>

            <span className="text-[10px] sm:text-xs text-purple-300 font-black uppercase tracking-widest bg-[#0d0722]/80 px-4 py-1.5 rounded-xl border border-purple-500/20 shadow-[0_0_10px_rgba(168,85,247,0.1)]">
                {t('aiInsights:results.pagination.page', {
                    current: currentPage,
                    total: totalPages,
                })}
            </span>

            <button
                onClick={onNextPage}
                disabled={currentPage === totalPages}
                className="p-2 sm:p-2.5 rounded-full bg-[#160d33] hover:bg-purple-500/20 border border-purple-500/30 disabled:opacity-30 disabled:cursor-not-allowed transition-all duration-300"
            >
                <svg
                    className="w-4 h-4 sm:w-5 sm:h-5 text-purple-400"
                    fill="none"
                    stroke="currentColor"
                    viewBox="0 0 24 24"
                >
                    <path
                        strokeLinecap="round"
                        strokeLinejoin="round"
                        strokeWidth="3"
                        d="M9 5l7 7-7 7"
                    />
                </svg>
            </button>
        </div>
    );
}
