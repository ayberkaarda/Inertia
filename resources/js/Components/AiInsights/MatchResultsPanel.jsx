import { useTranslation } from 'react-i18next';
import MatchResultCard from '@/Components/AiInsights/MatchResultCard';
import PaginationControls from '@/Components/AiInsights/PaginationControls';

export default function MatchResultsPanel({
    aiResults,
    currentResults,
    currentPage,
    itemsPerPage,
    canAssign,
    selectedCard,
    assignState,
    isAssigned,
    onAssign,
    totalPages,
    onNextPage,
    onPrevPage,
}) {
    const { t } = useTranslation();
    return (
        <div className="mt-6 space-y-4 relative z-10 border-t border-white/10 pt-4 animate-fadeIn">
            <div className="flex justify-between items-center mb-2">
                <h4 className="text-xs sm:text-sm font-black text-purple-400 uppercase tracking-wider">
                    {t('aiInsights:results.heading')}
                </h4>
                <span className="text-[10px] sm:text-xs text-slate-500 font-bold uppercase tracking-wider bg-[#0d0722]/50 px-3 py-1 rounded-lg border border-purple-500/10">
                    {t('aiInsights:results.totalCandidates', { count: aiResults.length })}
                </span>
            </div>

            {/* Skorun ne OLMADIGI, skorun yaninda yaziyor. Motor bir
                uyum endeksi uretiyor; hicbir yerde bir basari
                olasiligina kalibre edilmis degil (docs/MATCHING.md,
                "Calibration"). Arayuzun bunu ima etmemesi gerekir. */}
            <p className="text-[10px] sm:text-xs text-slate-500 mb-2">
                {t('aiInsights:results.fitIndexNote')}
            </p>

            {/* Dugmenin NEDEN olmadigini soyleyen tek satir.
                Sessizce eksik bir aksiyon, kullaniciya
                "burada yapilacak bir sey yok" der; oysa
                yapilacak sey var, sadece bir kart secmek
                gerekiyor. */}
            {canAssign && !selectedCard && (
                <p className="text-[10px] sm:text-xs text-amber-400/80 mb-2">
                    {t('aiInsights:results.pickTaskHint')}
                </p>
            )}

            <div className="grid grid-cols-1 md:grid-cols-2 gap-3 sm:gap-4">
                {currentResults.map((result, idx) => {
                    // 🌟 MUTLAK İNDEKS HESAPLAMASI (Taç Koruması İçin)
                    const absoluteIdx = (currentPage - 1) * itemsPerPage + idx;
                    const isTopMatch = absoluteIdx === 0;

                    return (
                        <MatchResultCard
                            key={result.user_id}
                            result={result}
                            isTopMatch={isTopMatch}
                            canAssign={canAssign}
                            selectedCard={selectedCard}
                            assignStatus={assignState[result.user_id]}
                            assigned={isAssigned(result.user_id)}
                            onAssign={() => onAssign(result.user_id)}
                        />
                    );
                })}
            </div>

            {/* 🌟 SAYFALAMA OKLARI (Sadece 1 Sayfadan Fazla Veri Varsa Göster) */}
            {totalPages > 1 && (
                <PaginationControls
                    currentPage={currentPage}
                    totalPages={totalPages}
                    onPrevPage={onPrevPage}
                    onNextPage={onNextPage}
                />
            )}
        </div>
    );
}
