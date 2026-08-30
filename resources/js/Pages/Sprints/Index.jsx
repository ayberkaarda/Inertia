import SidebarHeader from '@/Layouts/SidebarHeaderLayout';
import CreateSprintForm from './Partials/CreateSprintForm';
import SprintCard from './Partials/SprintCard';
import SprintsPageHeader from './Partials/SprintsPageHeader';
import { skillRowsOf, taskStatus } from './Partials/boardHelpers';
import { Head, router } from '@inertiajs/react';
import { useState, useEffect } from 'react';

export default function SprintsIndex({
    auth,
    initialSprints = [],
    availableBadges = [],
    availableSkills = [],
    skillOptions = [],
}) {
    const isAdmin = auth.user?.role === 'admin' || auth.user?.role === 'observer';
    const realIsAdmin = auth.user?.role === 'admin';

    const [isCreating, setIsCreating] = useState(false);
    const [newSprint, setNewSprint] = useState({
        name: '',
        end_date: '',
        start_date: '',
        badges: [],
        skills: [],
    });
    const [newTaskData, setNewTaskData] = useState({});

    // 🌟 DÜZENLEME (EDIT) STATELERİ
    const [editingSprintId, setEditingSprintId] = useState(null);
    const [editSprintData, setEditSprintData] = useState({
        name: '',
        end_date: '',
        badges: [],
        skills: [],
    });

    const [editingTaskId, setEditingTaskId] = useState(null);
    const [editTaskData, setEditTaskData] = useState({ title: '', complexity_level: 5 });

    // Faz 9 madde 4 — kart basina yetenek/seviye kuratorlugu.
    //
    // Kart kolonlarindan AYRI tutuluyor cunku ayri bir uca gidiyorlar:
    // PUT /tasks/{id} yalnizca dogrulanmis kart kolonlarini yaziyor
    // (mass-assignment kalkani), yetenekler ise bir pivot.
    // `editTaskSkillsInitial`, kaydederken gereksiz istek atmamak icin
    // saklanan baslangic hali.
    const [editTaskSkills, setEditTaskSkills] = useState([]);
    const [editTaskSkillsInitial, setEditTaskSkillsInitial] = useState([]);

    useEffect(() => {
        if (window.Echo) {
            const channel = window.Echo.channel('sprints').listen('SprintUpdated', () => {
                router.reload({
                    only: ['initialSprints'],
                    preserveState: true,
                    preserveScroll: true,
                });
            });
            return () => window.Echo.leaveChannel('sprints');
        }
    }, []);

    // --- SPRINT FONKSİYONLARI ---
    const submitSprint = (e) => {
        e.preventDefault();
        const payload = {
            name: newSprint.name,
            end_date: newSprint.end_date,
            start_date: newSprint.start_date,
            badges: newSprint.badges.join(', '),
            core_skills: newSprint.skills.join(', '),
            required_skill: [...newSprint.badges, ...newSprint.skills].join(', '),
        };

        router.post('/sprints', payload, {
            preserveScroll: true,
            onSuccess: () => {
                setIsCreating(false);
                setNewSprint({ name: '', end_date: '', start_date: '', badges: [], skills: [] });
            },
        });
    };

    const startEditSprint = (sprint) => {
        const currentSkillsAndBadges = sprint.required_skill
            ? sprint.required_skill.split(',').map((s) => s.trim())
            : [];
        const currentBadges = currentSkillsAndBadges.filter((s) => availableBadges.includes(s));
        const currentSkills = currentSkillsAndBadges.filter((s) => availableSkills.includes(s));

        setEditingSprintId(sprint.id);
        setEditSprintData({
            name: sprint.name,
            end_date: sprint.end_date,
            badges: currentBadges,
            skills: currentSkills,
        });
    };

    const saveSprintEdit = (id) => {
        const payload = {
            name: editSprintData.name,
            end_date: editSprintData.end_date,
            badges: editSprintData.badges.join(', '),
            core_skills: editSprintData.skills.join(', '),
            required_skill: [...editSprintData.badges, ...editSprintData.skills].join(', '),
        };

        router.put(`/sprints/${id}`, payload, {
            preserveScroll: true,
            onSuccess: () => setEditingSprintId(null),
        });
    };

    const deleteSprint = (id) => {
        if (
            window.confirm(
                "Bu Sprint'i İÇİNDEKİ GÖREVLERLE BİRLİKTE silmek istediğinize emin misiniz?",
            )
        ) {
            router.delete(`/sprints/${id}`, { preserveScroll: true });
        }
    };

    const toggleStatus = (id, currentStatus) => {
        if (!realIsAdmin) return;

        let nextStatus = 'active';
        if (currentStatus === 'planned') nextStatus = 'active';
        if (currentStatus === 'active') nextStatus = 'completed';
        if (currentStatus === 'completed') nextStatus = 'expired';
        if (currentStatus === 'expired') nextStatus = 'active';

        let confirmMsg = `Sprint durumunu '${nextStatus}' olarak değiştirmek istiyor musunuz?`;
        if (nextStatus === 'completed')
            confirmMsg = "Sprint'i tamamlamak içindeki tüm görevleri kilitler. Devam edilsin mi?";
        if (currentStatus === 'expired' && nextStatus === 'active')
            confirmMsg =
                'Bu süresi dolmuş sprinti tekrar AKTİF (Active) hale getirmek istediğinize emin misiniz?';

        if (window.confirm(confirmMsg)) {
            router.put(`/sprints/${id}/status`, { status: nextStatus }, { preserveScroll: true });
        }
    };

    const openVault = () => router.visit(route('dropbox.index'));

    // --- TASK FONKSİYONLARI ---
    const handleCreateTask = (sprintId) => {
        const data = newTaskData[sprintId];
        if (!data?.title?.trim()) return;
        router.post(
            `/sprints/${sprintId}/tasks`,
            { title: data.title, complexity_level: data.complexity || 5 },
            {
                preserveScroll: true,
                onSuccess: () =>
                    setNewTaskData({ ...newTaskData, [sprintId]: { title: '', complexity: 5 } }),
            },
        );
    };

    // Durum gecisi TIKLAMAYLA yapilir; surukle-birak bilerek yok.
    //
    // `done` TERMINAL: backend done -> in_progress / todo istegini 403 ile
    // reddediyor (App\Models\Card::ALLOWED_TRANSITIONS). Gerekce odul
    // enflasyonu: XP monoton, rozetin expires_at'i her done girisinde
    // tazeleniyor. Buradaki erken donus o kuralin UI tarafindaki aynasi —
    // kullaniciyi reddedilecek bir istege hic gondermiyoruz.
    //
    // Rota adi `toggle-completion` olarak KALDI (rota tanimi degistirilmedi);
    // uc artik hedef durumu govdeden aliyor, govde bossa `done` varsayiyor.
    const moveTask = (task, target, sprintStatus) => {
        const current = taskStatus(task);
        if (current === target || current === 'done') return;
        if (sprintStatus === 'completed' || sprintStatus === 'expired') return;
        if (
            target === 'done' &&
            !window.confirm(`Görev "${task.title}" tamamlandı olarak işaretlensin mi?`)
        ) {
            return;
        }
        router.patch(
            `/tasks/${task.id}/toggle-completion`,
            { status: target },
            { preserveScroll: true },
        );
    };

    const handleJoinTask = (id) => router.post(`/tasks/${id}/join`, {}, { preserveScroll: true });

    const startEditTask = (task) => {
        setEditingTaskId(task.id);
        setEditTaskData({ title: task.title, complexity_level: task.complexity_level });

        const rows = skillRowsOf(task);
        setEditTaskSkills(rows);
        setEditTaskSkillsInitial(rows);
    };

    const skillsAreDirty = () =>
        JSON.stringify(editTaskSkills) !== JSON.stringify(editTaskSkillsInitial);

    // Iki ayri uc, tek "Save" dugmesi. Yetenek istegi YALNIZCA liste
    // degistiyse atiliyor: uc `sync` semantigi tasidigi icin zararsiz ama
    // her gorev duzenlemesinde ikinci bir yazma yapmanin karsiligi yok.
    const saveTaskEdit = (id) => {
        const dirty = skillsAreDirty();

        router.put(`/tasks/${id}`, editTaskData, {
            preserveScroll: true,
            onSuccess: () => {
                if (!dirty) {
                    setEditingTaskId(null);
                    return;
                }

                router.put(
                    `/tasks/${id}/skills`,
                    { skills: editTaskSkills },
                    {
                        preserveScroll: true,
                        onSuccess: () => setEditingTaskId(null),
                    },
                );
            },
        });
    };

    const deleteTask = (id) => {
        if (window.confirm('Bu görevi silmek istediğinize emin misiniz?')) {
            router.delete(`/tasks/${id}`, { preserveScroll: true });
        }
    };

    // Prop bags: the sprint card fans these out to four children, so related
    // state and handlers travel together instead of as one flat prop list.
    const sprintEditor = {
        editingSprintId,
        data: editSprintData,
        onDataChange: setEditSprintData,
        onCancel: () => setEditingSprintId(null),
        onSave: saveSprintEdit,
    };

    const sprintActions = {
        onEdit: startEditSprint,
        onDelete: deleteSprint,
        onToggleStatus: toggleStatus,
        onOpenVault: openVault,
    };

    const taskEditor = {
        editingTaskId,
        data: editTaskData,
        onDataChange: setEditTaskData,
        skillRows: editTaskSkills,
        onSkillRowsChange: setEditTaskSkills,
        skillOptions,
        onCancel: () => setEditingTaskId(null),
        onSave: saveTaskEdit,
    };

    const taskActions = {
        onMove: moveTask,
        onJoin: handleJoinTask,
        onStartEdit: startEditTask,
        onDelete: deleteTask,
    };

    return (
        <SidebarHeader auth={auth} pageTitle="Sprints">
            <Head title="Active Sprints" />

            <div className="bg-[#160d33]/80 backdrop-blur-xl border border-purple-500/30 rounded-2xl sm:rounded-3xl shadow-2xl p-4 sm:p-8 flex flex-col h-full min-h-[calc(100vh-100px)]">
                <SprintsPageHeader
                    realIsAdmin={realIsAdmin}
                    isCreating={isCreating}
                    onToggleCreating={() => setIsCreating(!isCreating)}
                />

                {isCreating && realIsAdmin && (
                    <CreateSprintForm
                        newSprint={newSprint}
                        onChange={setNewSprint}
                        onSubmit={submitSprint}
                        availableBadges={availableBadges}
                        availableSkills={availableSkills}
                    />
                )}

                <div className="grid grid-cols-1 xl:grid-cols-2 gap-4 sm:gap-6 flex-1 auto-rows-max">
                    {initialSprints.map((sprint) => (
                        <SprintCard
                            key={sprint.id}
                            sprint={sprint}
                            availableBadges={availableBadges}
                            availableSkills={availableSkills}
                            realIsAdmin={realIsAdmin}
                            currentUserId={auth.user.id}
                            sprintEditor={sprintEditor}
                            sprintActions={sprintActions}
                            taskEditor={taskEditor}
                            taskActions={taskActions}
                            newTaskForm={{
                                draft: newTaskData[sprint.id],
                                onChange: (draft) =>
                                    setNewTaskData({ ...newTaskData, [sprint.id]: draft }),
                                onSubmit: () => handleCreateTask(sprint.id),
                            }}
                        />
                    ))}
                </div>
            </div>
        </SidebarHeader>
    );
}
