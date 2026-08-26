import { describe, test, expect, vi, beforeEach } from 'vitest';
import { render, screen, within, fireEvent } from '@testing-library/react';
import { router } from '@inertiajs/react';
import SprintsIndex from './Index';

// Aynı gerekçe Index.test.jsx'te: layout usePage()/axios/Echo çekiyor.
vi.mock('@/Layouts/SidebarHeaderLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: {
        post: vi.fn(),
        put: vi.fn(),
        delete: vi.fn(),
        patch: vi.fn(),
        reload: vi.fn(),
        visit: vi.fn(),
    },
}));

const COLUMN_LABELS = ['To Do', 'In Progress', 'Done'];

function task(overrides) {
    return {
        id: 1,
        title: 'A mission',
        status: 'todo',
        is_completed: false,
        complexity_level: 3,
        position: 0,
        user_id: 99,
        users: [],
        ...overrides,
    };
}

function renderBoard(tasks, user = { id: 1, role: 'admin' }) {
    return render(
        <SprintsIndex
            auth={{ user }}
            initialSprints={[
                {
                    id: 1,
                    name: 'Sprint Alpha',
                    status: 'active',
                    end_date: '2026-09-01',
                    required_skill: '',
                    tasks,
                },
            ]}
            availableBadges={[]}
            availableSkills={[]}
        />,
    );
}

// Bir görevin HANGİ kolonda durduğunu, başlık öğesinden yukarı yürüyerek
// bulur: yalnızca TEK bir kolon etiketi içeren ilk ata, o görevin kolonudur.
// (Sprint kartının kendisi üçünü birden içerir, o yüzden "tek eşleşme" şartı.)
function columnElementOf(taskTitle) {
    let node = screen.getByTitle(taskTitle);

    while (node) {
        const matches = COLUMN_LABELS.filter((label) => within(node).queryByText(label));
        if (matches.length === 1) {
            return { label: matches[0], element: node };
        }
        node = node.parentElement;
    }

    throw new Error(`"${taskTitle}" hiçbir kolonun içinde bulunamadı`);
}

describe('Sprints/Index üç kolonlu görev panosu', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    test('görevler status alanlarına göre üç kolona dağılır', () => {
        renderBoard([
            task({ id: 1, title: 'Bekleyen', status: 'todo' }),
            task({ id: 2, title: 'Devam eden', status: 'in_progress' }),
            task({ id: 3, title: 'Biten', status: 'done', is_completed: true }),
        ]);

        expect(columnElementOf('Bekleyen').label).toBe('To Do');
        expect(columnElementOf('Devam eden').label).toBe('In Progress');
        expect(columnElementOf('Biten').label).toBe('Done');
    });

    test('yalnızca is_completed taşıyan eski yanıt yine de Done kolonuna düşer', () => {
        // Geçiş dönemi: modeli atlayan ham SQL ile yazılmış satırlarda `status`
        // DB varsayılanında (todo) kalabiliyor. Okuma tarafı bu yüzden eski
        // bayrağa öncelik veriyor — aksi halde bitmiş iş To Do'da görünürdü.
        renderBoard([task({ id: 1, title: 'Eski kayıt', status: undefined, is_completed: true })]);

        expect(columnElementOf('Eski kayıt').label).toBe('Done');
    });

    test('kolon içi sıralama cards.position ile yapılır', () => {
        // `position` bugüne kadar yazılıyor ama hiç okunmuyordu; kolon içi
        // sıranın dayanağı artık o.
        renderBoard([
            task({ id: 1, title: 'Ikinci', status: 'todo', position: 5 }),
            task({ id: 2, title: 'Birinci', status: 'todo', position: 1 }),
        ]);

        const { element } = columnElementOf('Birinci');
        const text = element.textContent;

        expect(text.indexOf('Birinci')).toBeLessThan(text.indexOf('Ikinci'));
    });

    test('todo görevi tek tıkla in_progress hedefine gönderilir', () => {
        renderBoard([task({ id: 7, title: 'Bekleyen', status: 'todo' })]);

        fireEvent.click(screen.getByTitle('Move this mission to in progress'));

        expect(router.patch).toHaveBeenCalledWith(
            '/tasks/7/toggle-completion',
            { status: 'in_progress' },
            { preserveScroll: true },
        );
    });

    test('in_progress görevi todo durumuna geri alınabilir', () => {
        renderBoard([task({ id: 8, title: 'Devam eden', status: 'in_progress' })]);

        fireEvent.click(screen.getByTitle('Move this mission back to to do'));

        expect(router.patch).toHaveBeenCalledWith(
            '/tasks/8/toggle-completion',
            { status: 'todo' },
            { preserveScroll: true },
        );
    });

    test('tamamlama onay ister ve hedef olarak done gönderir', () => {
        const confirmSpy = vi.spyOn(window, 'confirm').mockReturnValue(true);
        renderBoard([task({ id: 9, title: 'Bekleyen', status: 'todo' })]);

        fireEvent.click(screen.getByTitle('Mark this mission as completed'));

        expect(confirmSpy).toHaveBeenCalled();
        expect(router.patch).toHaveBeenCalledWith(
            '/tasks/9/toggle-completion',
            { status: 'done' },
            { preserveScroll: true },
        );
        confirmSpy.mockRestore();
    });

    test('onay reddedilirse hiçbir istek gitmez', () => {
        const confirmSpy = vi.spyOn(window, 'confirm').mockReturnValue(false);
        renderBoard([task({ id: 10, title: 'Bekleyen', status: 'todo' })]);

        fireEvent.click(screen.getByTitle('Mark this mission as completed'));

        expect(router.patch).not.toHaveBeenCalled();
        confirmSpy.mockRestore();
    });

    test('done TERMİNAL: biten görevde geri alma düğmesi hiç yok', () => {
        // Backend done -> in_progress isteğini 403 ile reddediyor; UI o isteği
        // hiç üretmemeli. Bu iddia bozulursa kullanıcı reddedilecek bir düğmeye
        // bakıyor demektir.
        renderBoard([task({ id: 11, title: 'Biten', status: 'done', is_completed: true })]);

        expect(screen.queryByTitle('Move this mission to in progress')).not.toBeInTheDocument();
        expect(screen.queryByTitle('Move this mission back to to do')).not.toBeInTheDocument();
        expect(screen.getByTitle('Mark this mission as completed')).toBeDisabled();
    });

    test('yetkisi olmayan kullanıcı görevi başlatamaz da', () => {
        // canComplete kuralı DEĞİŞMEDİ: aynı kural tamamlamayı da, durum
        // geçişini de kapatır (backend'de ikisi de 'complete-task' gate'i).
        renderBoard([task({ id: 12, title: 'Bekleyen', status: 'todo', user_id: 99, users: [] })], {
            id: 1,
            role: 'member',
        });

        expect(screen.getByTitle('Only assigned members can move this task')).toBeDisabled();
        expect(screen.getByTitle('Only assigned members can complete this task')).toBeDisabled();
    });

    test('kilitli sprintte hiçbir geçiş düğmesi çıkmaz', () => {
        render(
            <SprintsIndex
                auth={{ user: { id: 1, role: 'admin' } }}
                initialSprints={[
                    {
                        id: 1,
                        name: 'Sprint Omega',
                        status: 'completed',
                        end_date: '2026-09-01',
                        required_skill: '',
                        tasks: [task({ id: 13, title: 'Bekleyen', status: 'todo' })],
                    },
                ]}
                availableBadges={[]}
                availableSkills={[]}
            />,
        );

        expect(screen.queryByTitle('Move this mission to in progress')).not.toBeInTheDocument();
        expect(screen.getByTitle('Mark this mission as completed')).toBeDisabled();
    });
});
