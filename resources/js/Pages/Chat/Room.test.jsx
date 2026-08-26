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

    test('displays the "TLS Secured" badge (Phase 0.5 renamed this from "Encrypted")', () => {
        renderRoom();

        expect(screen.getByText('TLS Secured')).toBeInTheDocument();
        expect(screen.queryByText('Encrypted')).not.toBeInTheDocument();
    });
});
