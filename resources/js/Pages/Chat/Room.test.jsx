import { describe, test, expect, vi, beforeEach } from 'vitest';
import { render, screen } from '@testing-library/react';
import Room from './Room';

// Room.jsx is wrapped in the sidebar/header layout, which pulls in usePage(),
// axios dashboard calls, window.Echo notifications, and route() helpers that
// are irrelevant to what this test verifies. Replace it with a passthrough so
// the test stays focused on Room's own rendering logic.
vi.mock('@/Layouts/SidebarHeaderLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children, ...props }) => (
        <a href={href} {...props}>
            {children}
        </a>
    ),
}));

vi.mock('axios', () => ({
    default: {
        post: vi.fn(() => Promise.resolve({ data: {} })),
        get: vi.fn(() => Promise.resolve({ data: {} })),
    },
}));

function renderRoom(overrides = {}) {
    const auth = { user: { id: 1, name: 'Me' } };
    const conversation = { id: 5 };
    const receiver = { id: 2, name: 'Bob', avatar: null };
    const messages = [
        {
            id: 100,
            sender_id: 1,
            body: 'Read message from me',
            read_at: '2026-08-25T10:00:00Z',
            time: '10:00',
        },
        { id: 101, sender_id: 1, body: 'Unread message from me', read_at: null, time: '10:01' },
        { id: 102, sender_id: 2, body: 'Reply from Bob', read_at: null, time: '10:02' },
    ];

    return render(
        <Room
            auth={auth}
            conversation={conversation}
            messages={messages}
            receiver={receiver}
            {...overrides}
        />,
    );
}

describe('Chat/Room', () => {
    let channelMock;

    beforeEach(() => {
        // Room.jsx subscribes to a private Echo channel on mount and leaves it
        // on unmount; jsdom has no Echo, so stub it out with a chainable mock.
        channelMock = { listen: vi.fn(() => channelMock) };
        window.Echo = {
            private: vi.fn(() => channelMock),
            leave: vi.fn(),
        };
    });

    test('renders every message body in the conversation', () => {
        renderRoom();

        expect(screen.getByText('Read message from me')).toBeInTheDocument();
        expect(screen.getByText('Unread message from me')).toBeInTheDocument();
        expect(screen.getByText('Reply from Bob')).toBeInTheDocument();
    });

    test("shows a double purple tick only for the sender's own read messages, a single tick for unread, and no tick for the other party", () => {
        renderRoom();

        // One message of mine has been read -> double-tick receipt.
        expect(screen.getAllByText('✓✓')).toHaveLength(1);
        // One message of mine has not been read yet -> single tick.
        expect(screen.getAllByText('✓', { exact: true })).toHaveLength(1);
    });

    // ---------------------------------------------------------------------
    // Taşıma rozeti.
    //
    // Faz 0.5 bu rozeti "Encrypted" -> "TLS Secured" diye daraltmıştı: uçtan
    // uca şifreleme yoktu, dolayısıyla o iddia yanlıştı. Buradaki tur aynı
    // hatanın bir kademe incesini kapatıyor — rozet TLS'i de kanıtlamadan
    // iddia ediyordu. Aşağıdaki iki test eski testin İKİ iddiasını da aynen
    // koruyor (TLS gerçekten varken "TLS Secured" yazar; hiçbir durumda
    // "Encrypted" yazmaz) ve üzerine eksik olan yarısını ekliyor: TLS yokken
    // rozet TLS iddia ETMEZ.
    // ---------------------------------------------------------------------

    test('displays the "TLS Secured" badge when the realtime transport really is TLS', () => {
        // bootstrap.js forceTLS'i sayfanın kendi protokolünden türetir; https
        // ile sunulan bir dağıtımın Echo'su budur.
        window.Echo.options = { forceTLS: true };

        renderRoom();

        expect(screen.getByText('TLS Secured')).toBeInTheDocument();
        expect(screen.queryByText('Encrypted')).not.toBeInTheDocument();
    });

    test('does not claim TLS when the realtime transport is plaintext ws', () => {
        // Echo stub'ında forceTLS yok = http origin, ws:// soket. Yerel
        // geliştirmenin gerçek hali.
        renderRoom();

        expect(screen.queryByText('TLS Secured')).not.toBeInTheDocument();
        expect(screen.getByText('No TLS')).toBeInTheDocument();
        expect(screen.queryByText('Encrypted')).not.toBeInTheDocument();
    });

    test("prefers pusher's own view of the live socket over the configured intent", () => {
        // Yapılandırma "TLS olacak" diyor ama KURULMUŞ soket düz ws. Rozet
        // niyeti değil, ölçümü göstermeli.
        window.Echo.options = { forceTLS: true };
        window.Echo.connector = {
            pusher: {
                connection: {
                    isUsingTLS: () => false,
                    bind: vi.fn(),
                    unbind: vi.fn(),
                },
            },
        };

        renderRoom();

        expect(screen.getByText('No TLS')).toBeInTheDocument();
        expect(screen.queryByText('TLS Secured')).not.toBeInTheDocument();
    });
});
