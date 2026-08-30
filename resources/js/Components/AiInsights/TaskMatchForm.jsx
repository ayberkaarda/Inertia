import { useTranslation } from 'react-i18next';
import CardSelector from '@/Components/AiInsights/CardSelector';

export default function TaskMatchForm({
    assignableCards,
    selectedCardId,
    selectedCard,
    onCardChange,
    taskDescription,
    onDescriptionChange,
    onSubmit,
    loading,
    error,
}) {
    const { t } = useTranslation();
    return (
        <>
            <form onSubmit={onSubmit} className="space-y-4 relative z-10">
                <CardSelector
                    assignableCards={assignableCards}
                    selectedCardId={selectedCardId}
                    selectedCard={selectedCard}
                    onChange={onCardChange}
                />

                <textarea
                    value={taskDescription}
                    onChange={onDescriptionChange}
                    placeholder={t('aiInsights:form.descriptionPlaceholder')}
                    className="w-full p-3 sm:p-4 rounded-xl border border-purple-500/30 bg-[#0d0722]/60 text-white placeholder-slate-500 text-xs sm:text-sm focus:ring-2 focus:ring-purple-500 focus:border-transparent outline-hidden transition-all resize-none"
                    rows="3"
                    required
                />
                <button
                    type="submit"
                    disabled={loading}
                    className="w-full sm:w-auto px-6 py-3 bg-linear-to-r from-purple-600 to-indigo-600 hover:from-purple-700 hover:to-indigo-700 text-white font-black text-xs sm:text-sm uppercase tracking-wider rounded-xl transition duration-300 disabled:opacity-50 flex items-center justify-center gap-2 shadow-[0_0_15px_rgba(168,85,247,0.3)]"
                >
                    {loading ? t('aiInsights:form.submitLoading') : t('aiInsights:form.submitIdle')}
                </button>
            </form>

            {/* Hata Mesajı Alanı */}
            {error && (
                <div className="mt-4 p-3 bg-pink-500/10 border border-pink-500/20 text-pink-400 rounded-xl text-xs relative z-10 animate-pulse">
                    {error}
                </div>
            )}
        </>
    );
}
