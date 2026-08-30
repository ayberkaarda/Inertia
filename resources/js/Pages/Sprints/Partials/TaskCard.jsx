import EditTaskForm from './EditTaskForm';
import { moveTitle, taskStatus } from './boardHelpers';
import { useTranslation } from 'react-i18next';

export default function TaskCard({
    task,
    sprintStatus,
    isSprintOver,
    realIsAdmin,
    currentUserId,
    taskEditor,
    taskActions,
}) {
    const { t } = useTranslation();
    const status = taskStatus(task);
    const isDone = status === 'done';
    const isJoined = task.users?.some((u) => u.id === currentUserId);
    const isLocked = isDone || isSprintOver;
    // Backend 'complete-task' gate'i ile birebir ayni kural:
    // admin HER ZAMAN, digerleri sadece karta ATANMISSA veya kartin OLUSTURANIYSA.
    const canComplete = realIsAdmin || isJoined || task.user_id === currentUserId;

    return (
        <div className="w-full">
            {/* GÖREV SATIRI İÇİ DÜZENLEME FORMU (Mobil Uyumlu) */}
            {taskEditor.editingTaskId === task.id ? (
                <EditTaskForm
                    data={taskEditor.data}
                    onDataChange={taskEditor.onDataChange}
                    skillRows={taskEditor.skillRows}
                    onSkillRowsChange={taskEditor.onSkillRowsChange}
                    skillOptions={taskEditor.skillOptions}
                    onCancel={taskEditor.onCancel}
                    onSave={() => taskEditor.onSave(task.id)}
                />
            ) : (
                /* STANDART GÖREV SATIRI - dar kolona
                   uygun dikey duzen */
                <div
                    className={`group flex flex-col gap-2 bg-[#1a0b2e] border p-2 rounded-xl transition-all w-full ${isLocked ? 'opacity-40 grayscale border-slate-800' : 'border-purple-500/10 hover:border-purple-500/30'}`}
                >
                    <div className="flex items-start gap-2 min-w-0 w-full">
                        <button
                            onClick={() => taskActions.onMove(task, 'done', sprintStatus)}
                            disabled={isLocked || !canComplete}
                            title={
                                canComplete
                                    ? t('sprints:task.completeEnabledTitle')
                                    : t('sprints:task.completeDisabledTitle')
                            }
                            className={`w-4 h-4 sm:w-5 sm:h-5 mt-0.5 rounded-md border flex items-center justify-center transition-colors shrink-0 ${isDone ? 'bg-emerald-500 border-emerald-500 text-[#0f0822]' : 'border-slate-600 hover:border-emerald-500 text-transparent'} ${!canComplete && !isLocked ? 'cursor-not-allowed opacity-50' : ''}`}
                        >
                            {isDone ? '✓' : ''}
                        </button>
                        <div className="flex flex-col min-w-0 flex-1">
                            <span
                                className={`text-[11px] sm:text-xs font-medium block w-full break-words ${isDone ? 'line-through text-slate-500' : 'text-slate-200'}`}
                                title={task.title}
                            >
                                {task.title}
                            </span>
                            <span className="text-[7px] sm:text-[8px] text-slate-500 font-black uppercase shrink-0 mt-0.5">
                                {isDone
                                    ? t('sprints:task.completed')
                                    : isSprintOver
                                      ? t('sprints:task.sprintLocked')
                                      : t('sprints:task.complexity', {
                                            level: task.complexity_level,
                                        })}
                            </span>
                        </div>
                    </div>

                    {/* DURUM GECISI - done TERMINAL oldugu icin
                        o kolonda hicbir gecis dugmesi yok. */}
                    {!isLocked && (
                        <button
                            type="button"
                            onClick={() =>
                                taskActions.onMove(
                                    task,
                                    status === 'todo' ? 'in_progress' : 'todo',
                                    sprintStatus,
                                )
                            }
                            disabled={!canComplete}
                            title={moveTitle(t, canComplete, status)}
                            className={`w-full text-[8px] sm:text-[9px] font-black uppercase tracking-tighter px-1.5 py-1 rounded-sm border transition-colors ${status === 'todo' ? 'text-blue-400 border-blue-500/30 hover:bg-blue-500/20' : 'text-slate-400 border-slate-500/30 hover:bg-slate-500/20'} ${!canComplete ? 'cursor-not-allowed opacity-50' : ''}`}
                        >
                            {status === 'todo'
                                ? t('sprints:task.start')
                                : t('sprints:task.backToDo')}
                        </button>
                    )}

                    <div className="flex items-center justify-between gap-2 w-full">
                        <div className="flex -space-x-1.5 shrink-0">
                            {task.users?.slice(0, 3).map((u, i) => (
                                <img
                                    key={i}
                                    src={
                                        u.avatar
                                            ? `/storage/${u.avatar}`
                                            : `https://ui-avatars.com/api/?name=${u.name}&background=random&color=fff&bold=true`
                                    }
                                    className="w-5 h-5 rounded-full border border-[#1a0b2e] object-cover shadow-lg"
                                    title={u.name}
                                />
                            ))}
                        </div>

                        <div className="flex items-center gap-1.5 shrink-0">
                            {!isLocked && !isJoined && (
                                <button
                                    onClick={() => taskActions.onJoin(task.id)}
                                    className="text-[8px] sm:text-[9px] text-emerald-400 border border-emerald-500/30 px-1.5 py-1 rounded-sm hover:bg-emerald-500/20 font-black uppercase tracking-tighter transition-colors shrink-0"
                                >
                                    {t('sprints:task.join')}
                                </button>
                            )}
                            {(realIsAdmin || task.user_id === currentUserId) && !isLocked && (
                                <div className="flex sm:hidden group-hover:flex items-center gap-1.5 shrink-0">
                                    <button
                                        type="button"
                                        onClick={() => taskActions.onStartEdit(task)}
                                        className="text-blue-400 hover:text-blue-300 text-xs hover:scale-110 transition-transform"
                                    >
                                        ✏️
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => taskActions.onDelete(task.id)}
                                        className="text-red-400 hover:text-red-300 text-xs hover:scale-110 transition-transform"
                                    >
                                        🗑️
                                    </button>
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
