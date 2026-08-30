// Panonun uc kolonu. Sira backend'deki durum makinesinin sirasi:
// todo -> in_progress -> done (bkz. App\Models\Card::ALLOWED_TRANSITIONS).
export const TASK_COLUMNS = [
    { key: 'todo', label: 'To Do', accent: 'text-slate-400', dot: 'bg-slate-500' },
    { key: 'in_progress', label: 'In Progress', accent: 'text-blue-400', dot: 'bg-blue-500' },
    { key: 'done', label: 'Done', accent: 'text-emerald-400', dot: 'bg-emerald-500' },
];

// Backend gecis doneminde `status` ile `is_completed`'i iki yonlu senkron
// tutuyor, ama modeli atlayan ham SQL ile yazilmis satirlarda `status` DB
// varsayilaninda kalabiliyor. Bu yuzden okuma tarafinda eski bayrak hala
// belirleyici: `status` yoksa ya da satir "bitti" damgaliysa done kabul edilir.
export const taskStatus = (task) => {
    if (task.is_completed) return 'done';
    return TASK_COLUMNS.some((c) => c.key === task.status) ? task.status : 'todo';
};

// `cards.position` bugune kadar YAZILIYOR ama hicbir yerde OKUNMUYORDU.
// Kolon ici siralamanin dayanagi artik o; esitlikte id ile kararli kiliniyor
// ki her render ayni sirayi uretsin.
export const groupTasksByStatus = (tasks = []) => {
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
export const moveTitle = (canComplete, status) => {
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
export const skillRowsOf = (task) =>
    (task?.required_skills ?? []).map((skill) => ({
        skill_id: skill.id,
        min_required_level: skill.pivot?.min_required_level ?? 1,
    }));
