import TaskCard from './TaskCard';
import { getTaskColumns } from './boardHelpers';
import { useTranslation } from 'react-i18next';

export default function TaskBoard({
    tasksByStatus,
    sprintHasNoTasks,
    sprintStatus,
    isSprintOver,
    realIsAdmin,
    currentUserId,
    taskEditor,
    taskActions,
}) {
    const { t } = useTranslation();
    const taskColumns = getTaskColumns(t);

    return (
        <div className="grid grid-cols-1 sm:grid-cols-3 gap-2 mb-4 flex-1 min-h-0">
            {taskColumns.map((column) => {
                const columnTasks = tasksByStatus[column.key];

                return (
                    <div
                        key={column.key}
                        className="flex flex-col min-h-0 bg-[#140a2b] border border-purple-500/10 rounded-xl p-2"
                    >
                        <div className="flex items-center justify-between gap-1 pb-2 mb-2 border-b border-purple-500/10 shrink-0">
                            <span
                                className={`flex items-center gap-1.5 text-[8px] sm:text-[9px] font-black uppercase tracking-widest ${column.accent}`}
                            >
                                <span className={`w-1.5 h-1.5 rounded-full ${column.dot}`} />
                                {column.label}
                            </span>
                            <span className="text-[8px] font-black text-slate-500">
                                {columnTasks.length}
                            </span>
                        </div>

                        <div className="space-y-2 flex-1 overflow-y-auto pr-1 scrollbar-thin scrollbar-thumb-purple-500/20">
                            {columnTasks.map((task) => (
                                <TaskCard
                                    key={task.id}
                                    task={task}
                                    sprintStatus={sprintStatus}
                                    isSprintOver={isSprintOver}
                                    realIsAdmin={realIsAdmin}
                                    currentUserId={currentUserId}
                                    taskEditor={taskEditor}
                                    taskActions={taskActions}
                                />
                            ))}
                            {columnTasks.length === 0 && (
                                <div className="text-center py-6 opacity-20 text-[8px] uppercase font-black tracking-widest text-slate-400 border-2 border-dashed border-slate-800 rounded-lg">
                                    {sprintHasNoTasks && column.key === 'todo'
                                        ? t('sprints:board.noMissionsAssigned')
                                        : t('sprints:board.empty')}
                                </div>
                            )}
                        </div>
                    </div>
                );
            })}
        </div>
    );
}
