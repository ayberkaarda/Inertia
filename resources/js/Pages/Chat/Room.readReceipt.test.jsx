import { describe, test, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, act } from '@testing-library/react';
import axios from 'axios';
import Room from './Room';

/**
 * Read-receipt race regression net (Phase 4).
 *
 * Before: the room fired `POST /chat/{id}/read` on mount *and* once per
 * incoming `MessageSent`, on top of the server marking everything read inside
 * `ChatController::show()`. Two messages arriving back to back therefore cost
 * three HTTP requests and four `MessagesRead` broadcasts for a single logical
 * "the user is looking at this room" fact.
 *
 * After: the client is the single trigger, and it is debounced - so a burst
 * collapses into one request - and it never invents a `read_at` value of its
 * own.
 */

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

const ME = 1;
const PEER = 2;
const CONVERSATION_ID = 5;

let listeners;

function peerMessage(id, overrides = {}) {
    return {
        id,
        sender_id: PEER,
        body: `from peer ${id}`,
        read_at: null,
        created_at: '2026-08-25T10:00:00.000000Z',
        ...overrides,
    };
}

function myMessage(id, overrides = {}) {
    return {
        id,
        sender_id: ME,
        body: `from me ${id}`,
        read_at: null,
        created_at: '2026-08-25T10:00:00.000000Z',
        ...overrides,
    };
}

function renderRoom(messages) {
    return render(
        <Room
            auth={{ user: { id: ME, name: 'Me' } }}
            conversation={{ id: CONVERSATION_ID }}
            messages={messages}
            receiver={{ id: PEER, name: 'Bob', avatar: null }}
        />,
    );
}

/** Number of `POST /chat/{id}/read` calls made so far. */
function readCallCount() {
    return axios.post.mock.calls.filter(([url]) => url === `/chat/${CONVERSATION_ID}/read`).length;
}

/** Drives the debounce timer forward inside act() so React state settles. */
function advance(ms) {
    act(() => {
        vi.advanceTimersByTime(ms);
    });
}

/** Delivers an Echo event to the component's registered listener. */
function emit(event, payload) {
    act(() => {
        listeners[event](payload);
    });
}

describe('Chat/Room read receipts', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        axios.post.mockClear();

        listeners = {};
        const channelMock = {
            listen: vi.fn((event, callback) => {
                listeners[event] = callback;
                return channelMock;
            }),
        };
        window.Echo = {
            private: vi.fn(() => channelMock),
            leave: vi.fn(),
        };
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    test('entering a room with unread peer messages sends exactly one read request', () => {
        renderRoom([peerMessage(101)]);

        // Debounced: nothing goes out on the same tick as the mount.
        expect(readCallCount()).toBe(0);

        advance(300);

        expect(readCallCount()).toBe(1);
        expect(axios.post).toHaveBeenCalledWith(`/chat/${CONVERSATION_ID}/read`);
    });

    test('entering a room with nothing unread sends no read request at all', () => {
        renderRoom([
            peerMessage(101, { read_at: '2026-08-25T10:00:00.000000Z' }),
            myMessage(102, { read_at: null }),
        ]);

        advance(1000);

        // My own unsent-receipt message is irrelevant: only the peer's unread
        // messages are mine to mark. Nothing to mark => no write, no broadcast.
        expect(readCallCount()).toBe(0);
    });

    test('two messages arriving back to back collapse into a single read request', () => {
        renderRoom([peerMessage(101, { read_at: '2026-08-25T10:00:00.000000Z' })]);
        advance(1000);
        expect(readCallCount()).toBe(0);

        // The race: both events land well inside the debounce window.
        emit('MessageSent', { message: peerMessage(201) });
        advance(20);
        emit('MessageSent', { message: peerMessage(202) });

        advance(300);

        expect(readCallCount()).toBe(1);
        expect(screen.getByText('from peer 201')).toBeInTheDocument();
        expect(screen.getByText('from peer 202')).toBeInTheDocument();
    });

    test('my own echoed message never triggers a read request', () => {
        renderRoom([peerMessage(101, { read_at: '2026-08-25T10:00:00.000000Z' })]);
        advance(1000);

        emit('MessageSent', { message: myMessage(201) });
        advance(1000);

        expect(readCallCount()).toBe(0);
    });

    test('leaving the room before the debounce fires still flushes the receipt', () => {
        const { unmount } = renderRoom([peerMessage(101)]);

        expect(readCallCount()).toBe(0);
        unmount();

        // Cancelling the pending timer must not swallow the receipt - the user
        // did see the messages.
        expect(readCallCount()).toBe(1);
        expect(window.Echo.leave).toHaveBeenCalledWith(`chat.${CONVERSATION_ID}`);
    });

    test('MessagesRead marks my messages read using the timestamp the server sent', () => {
        renderRoom([myMessage(301)]);
        advance(1000);

        expect(screen.getAllByText('✓', { exact: true })).toHaveLength(1);
        expect(screen.queryAllByText('✓✓')).toHaveLength(0);

        emit('.MessagesRead', {
            conversationId: CONVERSATION_ID,
            userId: PEER,
            readAt: '2026-08-25T10:05:00.000000Z',
        });

        expect(screen.getAllByText('✓✓')).toHaveLength(1);
    });

    test('MessagesRead without a server timestamp does not fabricate one', () => {
        renderRoom([myMessage(301)]);
        advance(1000);

        // A payload with no `readAt` must leave the tick alone rather than
        // stamping the message with the client's own clock.
        emit('.MessagesRead', { conversationId: CONVERSATION_ID, userId: PEER });

        expect(screen.queryAllByText('✓✓')).toHaveLength(0);
        expect(screen.getAllByText('✓', { exact: true })).toHaveLength(1);
    });

    test('my own MessagesRead echo is ignored', () => {
        renderRoom([myMessage(301)]);
        advance(1000);

        emit('.MessagesRead', {
            conversationId: CONVERSATION_ID,
            userId: ME,
            readAt: '2026-08-25T10:05:00.000000Z',
        });

        expect(screen.queryAllByText('✓✓')).toHaveLength(0);
    });
});
