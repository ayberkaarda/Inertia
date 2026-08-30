// Panonun uc kolonu. Sira backend'deki durum makinesinin sirasi:
// todo -> in_progress -> done (bkz. App\Models\Card::ALLOWED_TRANSITIONS).
//
// This module is a plain data/JS helper (no React, no hooks — see the note on
// `Layouts/Partials/searchFilters.js`, which established the pattern), so the
// column labels cannot call `useTranslation()` themselves. Keys and styling
// are static; `getTaskColumns(t)` takes the translation function as a
// parameter and builds the label per call.
const TASK_COLUMN_STYLE = {
    todo: { i18nKey: 'todo', accent: 'text-slate-400', dot: 'bg-slate-500' },
    in_progress: { i18nKey: 'inProgress', accent: 'text-blue-400', dot: 'bg-blue-500' },
    done: { i18nKey: 'done', accent: 'text-emerald-400', dot: 'bg-emerald-500' },
};

const TASK_COLUMN_KEYS = Object.keys(TASK_COLUMN_STYLE);

export const getTaskColumns = (t) =>
    TASK_COLUMN_KEYS.map((key) => {
        const { i18nKey, accent, dot } = TASK_COLUMN_STYLE[key];
        return { key, label: t(`sprints:board.columns.${i18nKey}`), accent, dot };
    });

// Backend gecis doneminde `status` ile `is_completed`'i iki yonlu senkron
// tutuyor, ama modeli atlayan ham SQL ile yazilmis satirlarda `status` DB
// varsayilaninda kalabiliyor. Bu yuzden okuma tarafinda eski bayrak hala
// belirleyici: `status` yoksa ya da satir "bitti" damgaliysa done kabul edilir.
export const taskStatus = (task) => {
    if (task.is_completed) return 'done';
    return TASK_COLUMN_KEYS.includes(task.status) ? task.status : 'todo';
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
//
// `t` parametre olarak geciliyor (bkz. dosya basindaki not) — bu fonksiyon
// da saf JS, React hook'u yok.
export const moveTitle = (t, canComplete, status) => {
    if (!canComplete) return t('sprints:task.moveDisabledTitle');
    return status === 'todo'
        ? t('sprints:task.moveToInProgressTitle')
        : t('sprints:task.moveBackToTodoTitle');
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
