import CreateTaskForm from './CreateTaskForm';
import EditSprintForm from './EditSprintForm';
import SprintCardHeader from './SprintCardHeader';
import TaskBoard from './TaskBoard';
import { groupTasksByStatus } from './boardHelpers';

export default function SprintCard({
    sprint,
    availableBadges,
    availableSkills,
    realIsAdmin,
    currentUserId,
    sprintEditor,
    sprintActions,
    taskEditor,
    taskActions,
    newTaskForm,
}) {
    const isSprintOver = sprint.status === 'completed' || sprint.status === 'expired';
    const hasAccess = sprint.tasks?.some((task) => task.users?.some((u) => u.id === currentUserId));
    const tasksByStatus = groupTasksByStatus(sprint.tasks);

    return (
        <div
            className={`bg-[#0f0822] border rounded-2xl p-4 sm:p-6 shadow-lg flex flex-col transition-all relative h-full min-h-[420px] ${isSprintOver ? 'border-slate-700/50 bg-[#0a0516]' : 'border-purple-500/20 hover:border-purple-500/40'}`}
        >
            {/* 🌟 DÜZENLEME MODU (SPRINT) */}
            {sprintEditor.editingSprintId === sprint.id ? (
                <EditSprintForm
                    data={sprintEditor.data}
                    onChange={sprintEditor.onDataChange}
                    onCancel={sprintEditor.onCancel}
                    onSave={() => sprintEditor.onSave(sprint.id)}
                    availableBadges={availableBadges}
                    availableSkills={availableSkills}
                />
            ) : (
                /* 🌟 STANDART SPRINT BAŞLIK ALANI (MOBİLDE SIKIŞMAYI ENGELLEYEN FLEX YAPISI) */
                <SprintCardHeader
                    sprint={sprint}
                    isSprintOver={isSprintOver}
                    hasAccess={hasAccess}
                    realIsAdmin={realIsAdmin}
                    availableBadges={availableBadges}
                    sprintActions={sprintActions}
                />
            )}

            {/* GOREV PANOSU — uc kolon, surukle-birak YOK.
                Gecis tiklamayla yapilir; gerekce
                docs/ROADMAP.md "Degerlendirildi,
                yapilmayacak" bolumunde. */}
            <TaskBoard
                tasksByStatus={tasksByStatus}
                sprintHasNoTasks={sprint.tasks?.length === 0}
                sprintStatus={sprint.status}
                isSprintOver={isSprintOver}
                realIsAdmin={realIsAdmin}
                currentUserId={currentUserId}
                taskEditor={taskEditor}
                taskActions={taskActions}
            />

            {/* YENİ TASK EKLEME ALANI */}
            {!isSprintOver && (
                <CreateTaskForm
                    draft={newTaskForm.draft}
                    onChange={newTaskForm.onChange}
                    onSubmit={newTaskForm.onSubmit}
                />
            )}
        </div>
    );
}
