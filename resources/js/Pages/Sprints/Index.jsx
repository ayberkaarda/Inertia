import SidebarHeader from '@/Layouts/SidebarHeaderLayout';
import { Head, router } from '@inertiajs/react';
import { useState, useEffect } from 'react';

// Panonun uc kolonu. Sira backend'deki durum makinesinin sirasi:
// todo -> in_progress -> done (bkz. App\Models\Card::ALLOWED_TRANSITIONS).
const TASK_COLUMNS = [
    { key: 'todo', label: 'To Do', accent: 'text-slate-400', dot: 'bg-slate-500' },
    { key: 'in_progress', label: 'In Progress', accent: 'text-blue-400', dot: 'bg-blue-500' },
    { key: 'done', label: 'Done', accent: 'text-emerald-400', dot: 'bg-emerald-500' },
];

// Backend gecis doneminde `status` ile `is_completed`'i iki yonlu senkron
// tutuyor, ama modeli atlayan ham SQL ile yazilmis satirlarda `status` DB
// varsayilaninda kalabiliyor. Bu yuzden okuma tarafinda eski bayrak hala
// belirleyici: `status` yoksa ya da satir "bitti" damgaliysa done kabul edilir.
const taskStatus = (task) => {
    if (task.is_completed) return 'done';
    return TASK_COLUMNS.some((c) => c.key === task.status) ? task.status : 'todo';
};

// `cards.position` bugune kadar YAZILIYOR ama hicbir yerde OKUNMUYORDU.
// Kolon ici siralamanin dayanagi artik o; esitlikte id ile kararli kiliniyor
// ki her render ayni sirayi uretsin.
const groupTasksByStatus = (tasks = []) => {
    const grouped = { todo: [], in_progress: [], done: [] };
    tasks.forEach((task) => grouped[taskStatus(task)].push(task));
    Object.values(grouped).forEach((list) =>
        list.sort((a, b) => (a.position ?? 0) - (b.position ?? 0) || a.id - b.id),
    );
    return grouped;
};

// Gecis dugmesinin baslik metni. Tamamlama dugmesinin basliklariyla
// KARISMAMALI: Sprints/Index.test.jsx 'Mark this mission as completed' ve
// 'Only assigned members can complete this task' basliklarini TEK bir ogede
// bulmayi bekliyor, yani gecis dugmesi kendi metnini kullanmak zorunda.
const moveTitle = (canComplete, status) => {
    if (!canComplete) return 'Only assigned members can move this task';
    return status === 'todo'
        ? 'Move this mission to in progress'
        : 'Move this mission back to to do';
};

// Gorevin MEVCUT yetenek/seviye listesini duzenleme formunun bekledigi
// sekle cevirir. Iliski Inertia'ya `required_skills` olarak (snake_case)
// seriallesiyor ve asgari seviye pivotta duruyor.
//
// `min_required_level` icin varsayilan 1: kolon NOT NULL ve bugune kadar
// yazan tek yol CreateSprintTaskAction'daki sabitti, yani eldeki gercek
// kartlarin hepsinde deger zaten 1. Varsayilan, o degeri okuyamadigimiz
// durumda formu bos birakip kaydedildiginde sunucuya gecersiz veri
// gondermeyi engelliyor.
const skillRowsOf = (task) =>
    (task?.required_skills ?? []).map((skill) => ({
        skill_id: skill.id,
        min_required_level: skill.pivot?.min_required_level ?? 1,
    }));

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

    const getStatusStyle = (status) => {
        const styles = {
            active: 'bg-emerald-500/20 text-emerald-400 border-emerald-500/50 hover:bg-emerald-500/30',
            planned: 'bg-blue-500/20 text-blue-400 border-blue-500/50 hover:bg-blue-500/30',
            completed:
                'bg-purple-500/20 text-purple-400 border-purple-500/50 hover:bg-purple-500/30',
            expired:
                'bg-red-500/20 text-red-400 border-red-500/50 hover:bg-red-500/30 line-through',
        };
        return styles[status] || 'bg-slate-500/20 text-slate-400';
    };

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

    // Yetenek satiri islemleri. Ayni yetenek iki kez secilemesin diye
    // asagidaki <select> zaten baskalarinca kullanilan secenekleri
    // gizliyor; sunucu tarafinda ayni kural `distinct` ile duruyor.
    const addSkillRow = () => {
        const used = editTaskSkills.map((row) => row.skill_id);
        const next = skillOptions.find((option) => !used.includes(option.id));
        if (!next) return;
        setEditTaskSkills([...editTaskSkills, { skill_id: next.id, min_required_level: 1 }]);
    };

    const updateSkillRow = (index, patch) =>
        setEditTaskSkills(
            editTaskSkills.map((row, i) => (i === index ? { ...row, ...patch } : row)),
        );

    const removeSkillRow = (index) =>
        setEditTaskSkills(editTaskSkills.filter((_, i) => i !== index));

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

    const toggleItem = (item, type) => {
        const list = newSprint[type].includes(item)
            ? newSprint[type].filter((i) => i !== item)
            : [...newSprint[type], item];
        setNewSprint({ ...newSprint, [type]: list });
    };

    const toggleEditItem = (item, type) => {
        const list = editSprintData[type].includes(item)
            ? editSprintData[type].filter((i) => i !== item)
            : [...editSprintData[type], item];
        setEditSprintData({ ...editSprintData, [type]: list });
    };

    const checkUserAccess = (sprint) => {
        return sprint.tasks?.some((task) => task.users?.some((u) => u.id === auth.user.id));
    };

    return (
        <SidebarHeader auth={auth} pageTitle="Sprints">
            <Head title="Active Sprints" />

            <div className="bg-[#160d33]/80 backdrop-blur-xl border border-purple-500/30 rounded-2xl sm:rounded-3xl shadow-2xl p-4 sm:p-8 flex flex-col h-full min-h-[calc(100vh-100px)]">
                <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center mb-6 sm:mb-8 border-b border-purple-500/20 pb-4 gap-4 shrink-0">
                    <div>
                        <h2 className="text-xl sm:text-3xl font-bold text-white uppercase tracking-tight">
                            Sprint Task Board{' '}
                        </h2>
                        <p className="text-emerald-400 text-[10px] sm:text-xs mt-1 animate-pulse font-black uppercase tracking-widest">
                            🟢 Neural Link Active
                        </p>
                    </div>
                    {realIsAdmin && (
                        <button
                            onClick={() => setIsCreating(!isCreating)}
                            className="w-full sm:w-auto bg-purple-600 hover:bg-purple-500 text-white px-6 py-2.5 rounded-xl font-black text-xs uppercase tracking-widest shadow-lg transition-all active:scale-95"
                        >
                            {isCreating ? '✖ Cancel' : '➕ Create Sprint'}
                        </button>
                    )}
                </div>

                {isCreating && realIsAdmin && (
                    <form
                        onSubmit={submitSprint}
                        className="bg-[#0f0822] p-4 sm:p-6 rounded-2xl border border-emerald-500/30 mb-8 flex flex-col gap-4 sm:gap-6 animate-in fade-in slide-in-from-top-4 shadow-xl shrink-0"
                    >
                        <div className="flex flex-col md:flex-row gap-4 sm:gap-6">
                            <div className="flex-1">
                                <label className="text-[9px] sm:text-[10px] text-slate-500 uppercase font-black tracking-widest mb-1.5 block">
                                    Sprint name
                                </label>
                                <input
                                    type="text"
                                    required
                                    value={newSprint.name}
                                    onChange={(e) =>
                                        setNewSprint({ ...newSprint, name: e.target.value })
                                    }
                                    className="w-full bg-[#1a0b2e] border border-purple-500/30 rounded-xl px-4 py-2.5 text-sm text-white outline-hidden focus:border-emerald-500/50 transition-all"
                                    placeholder="Project X..."
                                />
                            </div>
                            <div className="w-full md:w-48">
                                <label className="text-[9px] sm:text-[10px] text-slate-500 uppercase font-black tracking-widest mb-1.5 block">
                                    Deadline
                                </label>
                                <input
                                    type="date"
                                    required
                                    value={newSprint.end_date}
                                    onChange={(e) =>
                                        setNewSprint({ ...newSprint, end_date: e.target.value })
                                    }
                                    className="w-full bg-[#1a0b2e] border border-purple-500/30 rounded-xl px-4 py-2.5 text-sm text-white outline-hidden focus:border-emerald-500/50 transition-all scheme-dark"
                                />
                            </div>
                            <div className="w-full md:w-48">
                                <label className="text-[9px] sm:text-[10px] text-slate-500 uppercase font-black tracking-widest mb-1.5 block">
                                    Başlangıç Tarihi
                                </label>
                                <input
                                    type="date"
                                    value={newSprint.start_date}
                                    onChange={(e) =>
                                        setNewSprint({ ...newSprint, start_date: e.target.value })
                                    }
                                    className="w-full bg-[#1a0b2e] border border-purple-500/30 rounded-xl px-4 py-2.5 text-sm text-white outline-hidden focus:border-emerald-500/50 transition-all scheme-dark"
                                />
                                <p className="text-[9px] text-slate-500 mt-1">
                                    Boş bırakılırsa bugünün tarihi kullanılır.
                                </p>
                            </div>
                        </div>

                        <div className="grid grid-cols-1 lg:grid-cols-2 gap-4 sm:gap-8 bg-[#160d33] p-4 sm:p-5 rounded-xl border border-purple-500/10">
                            <div className="flex flex-col gap-3">
                                <label className="text-[9px] font-black text-purple-400 tracking-widest uppercase border-b border-purple-500/20 pb-2">
                                    Tech Stack (Badges)
                                </label>
                                <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 max-h-[160px] overflow-y-auto pr-1 scrollbar-thin scrollbar-thumb-purple-500/30">
                                    {availableBadges.map((badge) => {
                                        const hasBadge = newSprint.badges.includes(badge);
                                        return (
                                            <div
                                                key={badge}
                                                onClick={() => toggleItem(badge, 'badges')}
                                                className={`cursor-pointer p-2 rounded-xl border flex flex-col items-center justify-center gap-1 transition-all ${hasBadge ? 'bg-amber-500/10 border-amber-500/50 shadow-[0_0_10px_rgba(245,158,11,0.2)]' : 'bg-[#0f0822] border-purple-500/20 hover:border-purple-500/40 opacity-60 hover:opacity-100'}`}
                                            >
                                                <span
                                                    className={`text-[8px] sm:text-[9px] font-black uppercase tracking-widest text-center ${hasBadge ? 'text-amber-400' : 'text-slate-400'}`}
                                                >
                                                    {badge}
                                                </span>
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>
                            <div className="flex flex-col gap-3">
                                <label className="text-[9px] font-black text-blue-400 tracking-widest uppercase border-b border-blue-500/20 pb-2">
                                    Core Skills
                                </label>
                                <div className="grid grid-cols-2 sm:grid-cols-3 gap-2 max-h-[160px] overflow-y-auto pr-1 scrollbar-thin scrollbar-thumb-blue-500/30">
                                    {availableSkills.map((skill) => {
                                        const hasSkill = newSprint.skills.includes(skill);
                                        return (
                                            <div
                                                key={skill}
                                                onClick={() => toggleItem(skill, 'skills')}
                                                className={`cursor-pointer p-2 rounded-xl border flex items-center gap-2 transition-all ${hasSkill ? 'bg-blue-500/10 border-blue-500/50 shadow-[0_0_10px_rgba(59,130,246,0.2)]' : 'bg-[#0f0822] border-purple-500/20 hover:border-purple-500/40 opacity-60 hover:opacity-100'}`}
                                            >
                                                <input
                                                    type="checkbox"
                                                    checked={hasSkill}
                                                    readOnly
                                                    className="rounded-sm border-purple-500/30 bg-[#0d0722] text-blue-500 focus:ring-blue-500/50 w-3 h-3 pointer-events-none"
                                                />
                                                <span
                                                    className={`text-[8px] sm:text-[9px] font-black uppercase tracking-widest truncate ${hasSkill ? 'text-blue-300' : 'text-slate-400'}`}
                                                >
                                                    {skill}
                                                </span>
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>
                        </div>

                        <div className="flex justify-end">
                            <button
                                type="submit"
                                className="w-full sm:w-auto bg-emerald-600 hover:bg-emerald-500 px-8 py-3 rounded-xl font-black text-xs uppercase tracking-widest text-white shadow-lg transition-all"
                            >
                                Launch Mission
                            </button>
                        </div>
                    </form>
                )}

                <div className="grid grid-cols-1 xl:grid-cols-2 gap-4 sm:gap-6 flex-1 auto-rows-max">
                    {initialSprints.map((sprint) => {
                        const sprintSkills = sprint.required_skill
                            ? sprint.required_skill.split(',').map((s) => s.trim())
                            : [];
                        const isSprintOver =
                            sprint.status === 'completed' || sprint.status === 'expired';
                        const hasAccess = checkUserAccess(sprint);
                        const tasksByStatus = groupTasksByStatus(sprint.tasks);

                        // Gorev satiri uc kolonda da AYNI: tek bir yerde
                        // uretilip her kolondan cagriliyor. JSX'i kolon basina
                        // kopyalamak yetki kurallarini (canComplete) uc ayri
                        // yerde tutmak demekti.
                        const renderTask = (task) => {
                            const status = taskStatus(task);
                            const isDone = status === 'done';
                            const isJoined = task.users?.some((u) => u.id === auth.user.id);
                            const isLocked = isDone || isSprintOver;
                            // Backend 'complete-task' gate'i ile birebir ayni kural:
                            // admin HER ZAMAN, digerleri sadece karta ATANMISSA veya kartin OLUSTURANIYSA.
                            const canComplete =
                                realIsAdmin || isJoined || task.user_id === auth.user.id;

                            return (
                                <div key={task.id} className="w-full">
                                    {/* GÖREV SATIRI İÇİ DÜZENLEME FORMU (Mobil Uyumlu) */}
                                    {editingTaskId === task.id ? (
                                        <div className="w-full bg-[#1a0b2e] border border-blue-500/40 p-3 rounded-xl shadow-xl flex flex-col gap-3 animate-fadeIn">
                                            <div className="text-[9px] font-black text-blue-400 uppercase tracking-wider">
                                                Edit Mission Core
                                            </div>
                                            <input
                                                type="text"
                                                value={editTaskData.title}
                                                onChange={(e) =>
                                                    setEditTaskData({
                                                        ...editTaskData,
                                                        title: e.target.value,
                                                    })
                                                }
                                                className="w-full bg-[#0f0822] border border-purple-500/30 rounded-lg text-xs text-white px-3 py-2 outline-hidden focus:border-blue-500 transition-all"
                                            />

                                            {/* GEREKEN YETENEKLER + ASGARI SEVIYE.
                                                `card_skill.min_required_level` bugune kadar
                                                HER kartta 1'di; onu yazan tek yol kart
                                                olusturulurken calisan sabitti. Sonucu
                                                skorlamada gorunuyordu: motorun dort
                                                bileseninden biri (`proficiency_fit`) sabit
                                                bir paydayla hesaplandigi icin hicbir adayi
                                                digerinden ayiramiyordu. Bu form o kolonun
                                                ilk gercek yazma yolu. */}
                                            <div className="flex flex-col gap-2 border-t border-white/5 pt-2">
                                                <div className="flex items-center justify-between">
                                                    <span className="text-[9px] font-black text-purple-400 uppercase tracking-wider">
                                                        Required Skills
                                                    </span>
                                                    <button
                                                        type="button"
                                                        onClick={addSkillRow}
                                                        disabled={
                                                            editTaskSkills.length >=
                                                            skillOptions.length
                                                        }
                                                        title="Add a required skill"
                                                        className="px-2 h-6 rounded-sm bg-purple-500/15 text-purple-300 hover:bg-purple-500/25 text-[10px] font-black disabled:opacity-30 disabled:cursor-not-allowed transition-all"
                                                    >
                                                        + Skill
                                                    </button>
                                                </div>

                                                {skillOptions.length === 0 && (
                                                    <span className="text-[9px] text-slate-500">
                                                        No skills defined yet.
                                                    </span>
                                                )}

                                                {editTaskSkills.length === 0 &&
                                                    skillOptions.length > 0 && (
                                                        <span className="text-[9px] text-slate-500">
                                                            No skill requirements — every candidate
                                                            scores the same on proficiency.
                                                        </span>
                                                    )}

                                                {editTaskSkills.map((row, index) => (
                                                    <div
                                                        key={`skill-row-${row.skill_id}`}
                                                        className="flex items-center gap-1.5"
                                                    >
                                                        <select
                                                            aria-label="Required skill"
                                                            value={row.skill_id}
                                                            onChange={(e) =>
                                                                updateSkillRow(index, {
                                                                    skill_id: parseInt(
                                                                        e.target.value,
                                                                        10,
                                                                    ),
                                                                })
                                                            }
                                                            className="flex-1 min-w-0 bg-[#0f0822] border border-purple-500/30 text-slate-300 text-[11px] outline-hidden rounded-sm p-1"
                                                        >
                                                            {skillOptions
                                                                .filter(
                                                                    (option) =>
                                                                        option.id ===
                                                                            row.skill_id ||
                                                                        !editTaskSkills.some(
                                                                            (other) =>
                                                                                other.skill_id ===
                                                                                option.id,
                                                                        ),
                                                                )
                                                                .map((option) => (
                                                                    <option
                                                                        key={option.id}
                                                                        value={option.id}
                                                                    >
                                                                        {option.name}
                                                                    </option>
                                                                ))}
                                                        </select>

                                                        <select
                                                            aria-label="Minimum required level"
                                                            value={row.min_required_level}
                                                            onChange={(e) =>
                                                                updateSkillRow(index, {
                                                                    min_required_level: parseInt(
                                                                        e.target.value,
                                                                        10,
                                                                    ),
                                                                })
                                                            }
                                                            title="Minimum proficiency level this task asks for"
                                                            className="shrink-0 bg-[#0f0822] border border-blue-500/30 text-slate-300 text-[11px] outline-hidden rounded-sm p-1 font-bold"
                                                        >
                                                            {[...Array(10)].map((_, i) => (
                                                                <option key={i + 1} value={i + 1}>
                                                                    Lv {i + 1}
                                                                </option>
                                                            ))}
                                                        </select>

                                                        <button
                                                            type="button"
                                                            onClick={() => removeSkillRow(index)}
                                                            title="Remove this skill requirement"
                                                            className="shrink-0 px-2 h-6 bg-red-500/10 text-red-400 hover:bg-red-500/20 rounded-sm text-[10px] font-bold transition-all"
                                                        >
                                                            ✖
                                                        </button>
                                                    </div>
                                                ))}
                                            </div>

                                            <div className="flex justify-between items-center w-full mt-1 shrink-0">
                                                <div className="flex items-center gap-1.5 shrink-0">
                                                    <span className="text-[10px] text-slate-500 font-bold uppercase">
                                                        Level:
                                                    </span>
                                                    <select
                                                        value={editTaskData.complexity_level}
                                                        onChange={(e) =>
                                                            setEditTaskData({
                                                                ...editTaskData,
                                                                complexity_level: parseInt(
                                                                    e.target.value,
                                                                ),
                                                            })
                                                        }
                                                        className="bg-[#0f0822] border border-blue-500/30 text-slate-300 text-xs outline-hidden rounded-sm p-1 font-bold"
                                                    >
                                                        {[...Array(10)].map((_, i) => (
                                                            <option key={i + 1} value={i + 1}>
                                                                {i + 1}★
                                                            </option>
                                                        ))}
                                                    </select>
                                                </div>
                                                <div className="flex items-center gap-1.5 shrink-0">
                                                    <button
                                                        type="button"
                                                        onClick={() => setEditingTaskId(null)}
                                                        className="flex items-center justify-center px-3 h-7 bg-red-500/10 text-red-400 hover:bg-red-500/20 rounded-sm font-bold transition-all text-xs"
                                                    >
                                                        ✖
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => saveTaskEdit(task.id)}
                                                        className="flex items-center justify-center px-3 h-7 bg-emerald-500/20 text-emerald-400 hover:bg-emerald-500/30 rounded-sm text-xs font-bold transition-all"
                                                    >
                                                        💾 Save
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    ) : (
                                        /* STANDART GÖREV SATIRI - dar kolona
                                           uygun dikey duzen */
                                        <div
                                            className={`group flex flex-col gap-2 bg-[#1a0b2e] border p-2 rounded-xl transition-all w-full ${isLocked ? 'opacity-40 grayscale border-slate-800' : 'border-purple-500/10 hover:border-purple-500/30'}`}
                                        >
                                            <div className="flex items-start gap-2 min-w-0 w-full">
                                                <button
                                                    onClick={() =>
                                                        moveTask(task, 'done', sprint.status)
                                                    }
                                                    disabled={isLocked || !canComplete}
                                                    title={
                                                        canComplete
                                                            ? 'Mark this mission as completed'
                                                            : 'Only assigned members can complete this task'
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
                                                            ? 'Completed'
                                                            : isSprintOver
                                                              ? 'Sprint Locked'
                                                              : `${task.complexity_level}★COMPLEXITY`}
                                                    </span>
                                                </div>
                                            </div>

                                            {/* DURUM GECISI - done TERMINAL oldugu icin
                                                o kolonda hicbir gecis dugmesi yok. */}
                                            {!isLocked && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        moveTask(
                                                            task,
                                                            status === 'todo'
                                                                ? 'in_progress'
                                                                : 'todo',
                                                            sprint.status,
                                                        )
                                                    }
                                                    disabled={!canComplete}
                                                    title={moveTitle(canComplete, status)}
                                                    className={`w-full text-[8px] sm:text-[9px] font-black uppercase tracking-tighter px-1.5 py-1 rounded-sm border transition-colors ${status === 'todo' ? 'text-blue-400 border-blue-500/30 hover:bg-blue-500/20' : 'text-slate-400 border-slate-500/30 hover:bg-slate-500/20'} ${!canComplete ? 'cursor-not-allowed opacity-50' : ''}`}
                                                >
                                                    {status === 'todo' ? 'START' : 'BACK TO DO'}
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
                                                            onClick={() => handleJoinTask(task.id)}
                                                            className="text-[8px] sm:text-[9px] text-emerald-400 border border-emerald-500/30 px-1.5 py-1 rounded-sm hover:bg-emerald-500/20 font-black uppercase tracking-tighter transition-colors shrink-0"
                                                        >
                                                            JOIN
                                                        </button>
                                                    )}
                                                    {(realIsAdmin ||
                                                        task.user_id === auth.user.id) &&
                                                        !isLocked && (
                                                            <div className="flex sm:hidden group-hover:flex items-center gap-1.5 shrink-0">
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        startEditTask(task)
                                                                    }
                                                                    className="text-blue-400 hover:text-blue-300 text-xs hover:scale-110 transition-transform"
                                                                >
                                                                    ✏️
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        deleteTask(task.id)
                                                                    }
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
                        };

                        return (
                            <div
                                key={sprint.id}
                                className={`bg-[#0f0822] border rounded-2xl p-4 sm:p-6 shadow-lg flex flex-col transition-all relative h-full min-h-[420px] ${isSprintOver ? 'border-slate-700/50 bg-[#0a0516]' : 'border-purple-500/20 hover:border-purple-500/40'}`}
                            >
                                {/* 🌟 DÜZENLEME MODU (SPRINT) */}
                                {editingSprintId === sprint.id ? (
                                    <div className="w-full flex flex-col gap-4 mb-4 border-b border-blue-500/30 pb-4 shrink-0 animate-fadeIn relative z-20 bg-[#160d33]/90 p-4 sm:p-5 rounded-xl">
                                        <div className="text-[10px] font-black text-blue-400 uppercase tracking-wider">
                                            Modify Sprint Blueprint
                                        </div>

                                        <div className="flex flex-col sm:flex-row gap-3 w-full">
                                            <div className="flex-1">
                                                <label className="text-[8px] font-bold text-slate-500 uppercase block mb-1">
                                                    Sprint Name
                                                </label>
                                                <input
                                                    type="text"
                                                    value={editSprintData.name}
                                                    onChange={(e) =>
                                                        setEditSprintData({
                                                            ...editSprintData,
                                                            name: e.target.value,
                                                        })
                                                    }
                                                    className="w-full bg-[#1a0b2e] border border-blue-500/40 rounded-lg text-xs text-white px-3 py-2 outline-hidden focus:ring-1 focus:ring-blue-500"
                                                />
                                            </div>
                                            <div className="w-full sm:w-40 shrink-0">
                                                <label className="text-[8px] font-bold text-slate-500 uppercase block mb-1">
                                                    Deadline Date
                                                </label>
                                                <input
                                                    type="date"
                                                    value={editSprintData.end_date}
                                                    onChange={(e) =>
                                                        setEditSprintData({
                                                            ...editSprintData,
                                                            end_date: e.target.value,
                                                        })
                                                    }
                                                    className="w-full bg-[#1a0b2e] border border-blue-500/40 rounded-lg text-xs text-white px-3 py-2 outline-hidden scheme-dark"
                                                />
                                            </div>
                                        </div>

                                        {/* TEKNOLOJİ VE SKİLL DÜZENLEME PANELİ (MOBİL UYUMLU) */}
                                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 bg-[#0f0822] p-4 rounded-xl border border-purple-500/10">
                                            <div className="flex flex-col gap-2">
                                                <label className="text-[9px] font-black text-purple-400 tracking-widest uppercase border-b border-purple-500/10 pb-1.5">
                                                    Tech Stack
                                                </label>
                                                <div className="grid grid-cols-2 sm:grid-cols-3 gap-2 max-h-[120px] overflow-y-auto pr-1 scrollbar-thin scrollbar-thumb-purple-500/30">
                                                    {availableBadges.map((badge) => {
                                                        const hasBadge =
                                                            editSprintData.badges.includes(badge);
                                                        return (
                                                            <div
                                                                key={`edit-badge-${badge}`}
                                                                onClick={() =>
                                                                    toggleEditItem(badge, 'badges')
                                                                }
                                                                className={`cursor-pointer p-2 rounded-lg border flex items-center justify-center transition-all ${hasBadge ? 'bg-amber-500/10 border-amber-500/50 shadow-[0_0_10px_rgba(245,158,11,0.2)]' : 'bg-[#0a0516] border-purple-500/20 hover:border-purple-500/40 opacity-60 hover:opacity-100'}`}
                                                            >
                                                                <span
                                                                    className={`text-[8px] font-black uppercase tracking-widest text-center ${hasBadge ? 'text-amber-400' : 'text-slate-500'}`}
                                                                >
                                                                    {badge}
                                                                </span>
                                                            </div>
                                                        );
                                                    })}
                                                </div>
                                            </div>
                                            <div className="flex flex-col gap-2">
                                                <label className="text-[9px] font-black text-blue-400 tracking-widest uppercase border-b border-blue-500/10 pb-1.5">
                                                    Core Skills
                                                </label>
                                                <div className="grid grid-cols-2 gap-2 max-h-[120px] overflow-y-auto pr-1 scrollbar-thin scrollbar-thumb-blue-500/30">
                                                    {availableSkills.map((skill) => {
                                                        const hasSkill =
                                                            editSprintData.skills.includes(skill);
                                                        return (
                                                            <div
                                                                key={`edit-skill-${skill}`}
                                                                onClick={() =>
                                                                    toggleEditItem(skill, 'skills')
                                                                }
                                                                className={`cursor-pointer p-2 rounded-lg border flex items-center gap-1.5 transition-all ${hasSkill ? 'bg-blue-500/10 border-blue-500/50 shadow-[0_0_10px_rgba(59,130,246,0.2)]' : 'bg-[#0a0516] border-purple-500/20 hover:border-purple-500/40 opacity-60 hover:opacity-100'}`}
                                                            >
                                                                <input
                                                                    type="checkbox"
                                                                    checked={hasSkill}
                                                                    readOnly
                                                                    className="rounded-sm border-purple-500/30 bg-[#0d0722] text-blue-500 focus:ring-blue-500/50 w-2.5 h-2.5 pointer-events-none"
                                                                />
                                                                <span
                                                                    className={`text-[8px] font-black uppercase tracking-widest truncate ${hasSkill ? 'text-blue-300' : 'text-slate-500'}`}
                                                                >
                                                                    {skill}
                                                                </span>
                                                            </div>
                                                        );
                                                    })}
                                                </div>
                                            </div>
                                        </div>

                                        <div className="flex flex-col sm:flex-row justify-end gap-2 mt-2">
                                            <button
                                                type="button"
                                                onClick={() => setEditingSprintId(null)}
                                                className="w-full sm:w-auto bg-red-500/20 text-red-400 hover:bg-red-500/30 px-4 py-2 rounded-lg text-xs font-bold transition-all"
                                            >
                                                ✖ Cancel
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => saveSprintEdit(sprint.id)}
                                                className="w-full sm:w-auto bg-emerald-500/20 text-emerald-400 hover:bg-emerald-500/30 px-6 py-2 rounded-lg text-xs font-bold transition-all"
                                            >
                                                💾 Save Blueprint
                                            </button>
                                        </div>
                                    </div>
                                ) : (
                                    /* 🌟 STANDART SPRINT BAŞLIK ALANI (MOBİLDE SIKIŞMAYI ENGELLEYEN FLEX YAPISI) */
                                    <div className="flex flex-col sm:flex-row justify-between items-start mb-4 border-b border-purple-500/10 pb-4 mt-2 sm:mt-0 gap-3 shrink-0">
                                        <div className="flex-1 min-w-0 overflow-hidden w-full">
                                            <div className="flex items-center gap-3">
                                                <h3
                                                    className={`text-base sm:text-xl font-bold truncate ${isSprintOver ? 'text-slate-500' : 'text-white'}`}
                                                >
                                                    {sprint.name}
                                                </h3>
                                                {realIsAdmin && !isSprintOver && (
                                                    <div className="flex gap-1.5 shrink-0">
                                                        <button
                                                            type="button"
                                                            onClick={() => startEditSprint(sprint)}
                                                            className="text-blue-400 hover:text-blue-300 text-sm hover:scale-110 transition-transform"
                                                        >
                                                            ✏️
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() => deleteSprint(sprint.id)}
                                                            className="text-red-400 hover:text-red-300 text-sm hover:scale-110 transition-transform"
                                                        >
                                                            🗑️
                                                        </button>
                                                    </div>
                                                )}
                                                {/* Zombi modda edit butonu */}
                                                {realIsAdmin && isSprintOver && (
                                                    <div className="flex gap-1.5 shrink-0">
                                                        <button
                                                            type="button"
                                                            onClick={() => startEditSprint(sprint)}
                                                            className="text-blue-400 hover:text-blue-300 text-sm hover:scale-110 transition-transform"
                                                        >
                                                            ✏️
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() => deleteSprint(sprint.id)}
                                                            className="text-red-400 hover:text-red-300 text-sm hover:scale-110 transition-transform"
                                                        >
                                                            🗑️
                                                        </button>
                                                    </div>
                                                )}
                                            </div>

                                            <div className="flex flex-wrap gap-1 mt-2">
                                                {sprintSkills.map((s, i) => (
                                                    <span
                                                        key={i}
                                                        className={`text-[8px] sm:text-[9px] px-1.5 py-0.5 rounded-sm border uppercase font-bold tracking-tight ${isSprintOver ? 'bg-slate-900 text-slate-600 border-slate-800' : availableBadges.includes(s) ? 'bg-purple-500/10 text-purple-300 border-purple-500/30' : 'bg-blue-500/10 text-blue-300 border-blue-500/30'}`}
                                                    >
                                                        {s}
                                                    </span>
                                                ))}
                                            </div>
                                            <p className="text-[8px] sm:text-[10px] text-slate-500 mt-2 font-black uppercase tracking-widest">
                                                {sprint.status === 'expired'
                                                    ? '⌛ EXPIRED'
                                                    : '📅 DEADLINE'}
                                                : {sprint.end_date}
                                            </p>
                                        </div>

                                        {/* KASA (VAULT) VE DURUM (STATUS) BUTONLARI */}
                                        <div className="flex flex-row items-center justify-between sm:justify-end w-full sm:w-auto gap-2 shrink-0">
                                            {sprint.status === 'active' ? (
                                                hasAccess ? (
                                                    <button
                                                        onClick={() =>
                                                            router.visit(route('dropbox.index'))
                                                        }
                                                        className="bg-emerald-500/10 border border-emerald-500/30 text-emerald-400 hover:bg-emerald-500/20 px-3 py-1.5 rounded-lg flex items-center gap-1.5 transition-all font-bold text-[9px] uppercase tracking-widest"
                                                        title="Open Active Vault"
                                                    >
                                                        <svg
                                                            className="w-3.5 h-3.5"
                                                            fill="none"
                                                            stroke="currentColor"
                                                            viewBox="0 0 24 24"
                                                        >
                                                            <path
                                                                strokeLinecap="round"
                                                                strokeLinejoin="round"
                                                                strokeWidth="2"
                                                                d="M5 8h14M5 8a2 2 0 110-4h14a2 2 0 110 4M5 8v10a2 2 0 002 2h10a2 2 0 002-2V8m-9 4h4"
                                                            ></path>
                                                        </svg>
                                                        Vault
                                                    </button>
                                                ) : (
                                                    <div
                                                        className="bg-slate-800/30 border border-slate-700/30 text-slate-500 px-3 py-1.5 rounded-lg flex items-center gap-1.5 cursor-not-allowed font-bold text-[9px] uppercase tracking-widest"
                                                        title="You must join a task to unlock this vault."
                                                    >
                                                        <svg
                                                            className="w-3.5 h-3.5"
                                                            fill="none"
                                                            stroke="currentColor"
                                                            viewBox="0 0 24 24"
                                                        >
                                                            <path
                                                                strokeLinecap="round"
                                                                strokeLinejoin="round"
                                                                strokeWidth="2"
                                                                d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"
                                                            ></path>
                                                        </svg>
                                                        Locked
                                                    </div>
                                                )
                                            ) : (
                                                <button
                                                    onClick={() =>
                                                        hasAccess
                                                            ? router.visit(route('dropbox.index'))
                                                            : null
                                                    }
                                                    disabled={!hasAccess}
                                                    className={`px-3 py-1.5 rounded-lg flex items-center gap-1.5 transition-all font-bold text-[9px] uppercase tracking-widest ${
                                                        hasAccess
                                                            ? 'bg-red-500/10 border border-red-500/30 text-red-400 hover:bg-red-500/20 cursor-pointer'
                                                            : 'bg-slate-800/30 border border-slate-700/30 text-slate-500 cursor-not-allowed'
                                                    }`}
                                                    title={
                                                        hasAccess
                                                            ? 'Archive view available. Vault is locked for new drops.'
                                                            : 'You must be a member to view this archive.'
                                                    }
                                                >
                                                    <svg
                                                        className="w-3.5 h-3.5"
                                                        fill="none"
                                                        stroke="currentColor"
                                                        viewBox="0 0 24 24"
                                                    >
                                                        <path
                                                            strokeLinecap="round"
                                                            strokeLinejoin="round"
                                                            strokeWidth="2"
                                                            d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"
                                                        ></path>
                                                    </svg>
                                                    Locked
                                                </button>
                                            )}

                                            <button
                                                onClick={() =>
                                                    toggleStatus(sprint.id, sprint.status)
                                                }
                                                disabled={!realIsAdmin}
                                                className={`px-3 py-1.5 text-[9px] sm:text-[10px] rounded-lg uppercase font-black border transition-all ${getStatusStyle(sprint.status)} ${!realIsAdmin ? 'cursor-not-allowed opacity-50' : 'cursor-pointer active:scale-95'}`}
                                                title={
                                                    realIsAdmin
                                                        ? 'Click to toggle or revive status'
                                                        : 'Only admins can change status'
                                                }
                                            >
                                                {sprint.status}
                                            </button>
                                        </div>
                                    </div>
                                )}

                                {/* GOREV PANOSU — uc kolon, surukle-birak YOK.
                                    Gecis tiklamayla yapilir; gerekce
                                    docs/ROADMAP.md "Degerlendirildi,
                                    yapilmayacak" bolumunde. */}
                                <div className="grid grid-cols-1 sm:grid-cols-3 gap-2 mb-4 flex-1 min-h-0">
                                    {TASK_COLUMNS.map((column) => {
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
                                                        <span
                                                            className={`w-1.5 h-1.5 rounded-full ${column.dot}`}
                                                        />
                                                        {column.label}
                                                    </span>
                                                    <span className="text-[8px] font-black text-slate-500">
                                                        {columnTasks.length}
                                                    </span>
                                                </div>

                                                <div className="space-y-2 flex-1 overflow-y-auto pr-1 scrollbar-thin scrollbar-thumb-purple-500/20">
                                                    {columnTasks.map((task) => renderTask(task))}
                                                    {columnTasks.length === 0 && (
                                                        <div className="text-center py-6 opacity-20 text-[8px] uppercase font-black tracking-widest text-slate-400 border-2 border-dashed border-slate-800 rounded-lg">
                                                            {sprint.tasks?.length === 0 &&
                                                            column.key === 'todo'
                                                                ? 'No missions assigned'
                                                                : 'Empty'}
                                                        </div>
                                                    )}
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>

                                {/* YENİ TASK EKLEME ALANI */}
                                {!isSprintOver && (
                                    <div className="flex flex-col sm:flex-row gap-1.5 mt-auto pt-3 border-t border-purple-500/10 shrink-0">
                                        <input
                                            type="text"
                                            value={newTaskData[sprint.id]?.title || ''}
                                            placeholder="Add mission..."
                                            className="flex-1 w-full bg-[#1a0b2e] border border-purple-500/20 rounded-lg px-3 py-1.5 sm:py-2 text-xs text-white outline-hidden focus:border-purple-500/50 transition-colors"
                                            onChange={(e) =>
                                                setNewTaskData({
                                                    ...newTaskData,
                                                    [sprint.id]: {
                                                        ...newTaskData[sprint.id],
                                                        title: e.target.value,
                                                    },
                                                })
                                            }
                                            onKeyDown={(e) =>
                                                e.key === 'Enter' && handleCreateTask(sprint.id)
                                            }
                                        />
                                        <div className="flex gap-1.5 w-full sm:w-auto">
                                            <select
                                                value={newTaskData[sprint.id]?.complexity || 5}
                                                onChange={(e) =>
                                                    setNewTaskData({
                                                        ...newTaskData,
                                                        [sprint.id]: {
                                                            ...newTaskData[sprint.id],
                                                            complexity: parseInt(e.target.value),
                                                        },
                                                    })
                                                }
                                                className="w-1/2 sm:w-[60px] bg-[#1a0b2e] text-slate-400 border border-purple-500/20 rounded-lg text-[9px] sm:text-xs font-bold outline-hidden text-center appearance-none shrink-0"
                                            >
                                                {[...Array(10)].map((_, i) => (
                                                    <option key={i + 1} value={i + 1}>
                                                        {i + 1}★
                                                    </option>
                                                ))}
                                            </select>
                                            <button
                                                onClick={() => handleCreateTask(sprint.id)}
                                                className="w-1/2 sm:w-auto bg-purple-600/20 hover:bg-purple-600 text-white px-3 py-1.5 sm:py-2 rounded-lg text-[9px] sm:text-xs font-black uppercase transition-all shadow-lg active:scale-95 shrink-0"
                                            >
                                                ADD
                                            </button>
                                        </div>
                                    </div>
                                )}
                            </div>
                        );
                    })}
                </div>
            </div>
        </SidebarHeader>
    );
}
