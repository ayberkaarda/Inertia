import TaskMatchForm from '@/Components/AiInsights/TaskMatchForm';
import MatchResultsPanel from '@/Components/AiInsights/MatchResultsPanel';

export default function PredictiveMatcherPanel({
    assignableCards,
    selectedCardId,
    selectedCard,
    onCardChange,
    taskDescription,
    onDescriptionChange,
    onSubmit,
    loading,
    error,
    aiResults,
    currentResults,
    currentPage,
    itemsPerPage,
    canAssign,
    assignState,
    isAssigned,
    onAssign,
    totalPages,
    onNextPage,
    onPrevPage,
}) {
    return (
        // 🧠 GÖREV EŞLEŞTİRME MOTORU BİLEŞENİ
        <div className="bg-[#160d33]/80 backdrop-blur-xl p-4 sm:p-6 rounded-2xl sm:rounded-3xl border border-purple-500/20 shadow-2xl flex flex-col relative overflow-hidden">
            <h3 className="text-white font-black text-base sm:text-lg tracking-tight mb-2 uppercase relative z-10 flex items-center gap-2">
                🧠 Predictive Matcher
            </h3>
            <p className="text-slate-400 text-xs sm:text-sm mb-4 relative z-10">
                Choose a project task and let our AI analyze the required skills to recommend the
                best-suited team members from your talent pool. Just describe the task, and watch
                the magic happen!
            </p>

            <TaskMatchForm
                assignableCards={assignableCards}
                selectedCardId={selectedCardId}
                selectedCard={selectedCard}
                onCardChange={onCardChange}
                taskDescription={taskDescription}
                onDescriptionChange={onDescriptionChange}
                onSubmit={onSubmit}
                loading={loading}
                error={error}
            />

            {/* 🚀 AI SONUÇLARI PANELİ */}
            {aiResults && (
                <MatchResultsPanel
                    aiResults={aiResults}
                    currentResults={currentResults}
                    currentPage={currentPage}
                    itemsPerPage={itemsPerPage}
                    canAssign={canAssign}
                    selectedCard={selectedCard}
                    assignState={assignState}
                    isAssigned={isAssigned}
                    onAssign={onAssign}
                    totalPages={totalPages}
                    onNextPage={onNextPage}
                    onPrevPage={onPrevPage}
                />
            )}
        </div>
    );
}
