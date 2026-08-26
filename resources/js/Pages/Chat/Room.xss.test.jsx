import { describe, test, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen } from '@testing-library/react';
import { readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import Room from './Room';

/**
 * XSS regression net.
 *
 * Message bodies are stored RAW on the server on purpose - sanitising them
 * there would silently mangle whatever the user actually typed (a developer
 * pasting `<div>` into a chat should see `<div>`). That makes escaping the
 * render layer's job, and today it happens for free because JSX interpolation
 * escapes text nodes.
 *
 * "For free" is exactly the problem: nothing in the codebase states that
 * invariant, so a future `dangerouslySetInnerHTML` (for markdown, link
 * previews, emoji rendering...) would turn every chat message into a script
 * injection vector without a single test going red. These tests make the
 * invariant explicit.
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

const SCRIPT_PAYLOAD = '<script>window.__xssExecuted = true;</script>';
const IMG_PAYLOAD = '<img src=x onerror="window.__xssExecuted = true">';
const SVG_PAYLOAD = '<svg/onload=window.__xssExecuted=true>';

function renderRoomWith(bodies) {
    const auth = { user: { id: 1, name: 'Me' } };
    const conversation = { id: 5 };
    const receiver = { id: 2, name: 'Bob', avatar: null };
    const messages = bodies.map((body, index) => ({
        id: 200 + index,
        sender_id: 2,
        body,
        read_at: null,
        created_at: '2026-08-25T10:00:00.000000Z',
    }));

    return render(
        <Room auth={auth} conversation={conversation} messages={messages} receiver={receiver} />,
    );
}

describe('Chat/Room XSS handling', () => {
    beforeEach(() => {
        const channelMock = { listen: vi.fn(() => channelMock) };
        window.Echo = {
            private: vi.fn(() => channelMock),
            leave: vi.fn(),
        };
        delete window.__xssExecuted;
    });

    afterEach(() => {
        delete window.__xssExecuted;
    });

    test('renders a <script> payload as literal text instead of executing it', () => {
        const { container } = renderRoomWith([SCRIPT_PAYLOAD]);

        // The exact source the user typed must survive, character for character.
        expect(screen.getByText(SCRIPT_PAYLOAD)).toBeInTheDocument();

        // ...but only as a text node. No script element may exist in the tree,
        // and the payload's own side effect must never have run.
        expect(container.querySelectorAll('script')).toHaveLength(0);
        expect(window.__xssExecuted).toBeUndefined();
    });

    test('renders event-handler payloads as text without creating the elements', () => {
        const { container } = renderRoomWith([IMG_PAYLOAD, SVG_PAYLOAD]);

        expect(screen.getByText(IMG_PAYLOAD)).toBeInTheDocument();
        expect(screen.getByText(SVG_PAYLOAD)).toBeInTheDocument();

        // The only <img> on the page is the receiver's avatar; neither payload
        // may have produced an element - and therefore no inline event handler
        // ever became a real attribute.
        expect(container.querySelector('img[onerror]')).toBeNull();
        expect(container.querySelector('svg[onload]')).toBeNull();
        expect(container.querySelectorAll('img')).toHaveLength(1); // the avatar
        expect(container.querySelectorAll('svg')).toHaveLength(2); // back arrow + send icon

        // Proof the markup was escaped rather than parsed: the angle brackets
        // survive as entities, so `onerror=` only ever appears inside a text
        // node, never as an attribute.
        expect(container.innerHTML).toContain('&lt;img src=x onerror=');
        expect(container.innerHTML).toContain('&lt;svg/onload=');

        expect(window.__xssExecuted).toBeUndefined();
    });

    test('the chat components never use dangerouslySetInnerHTML', () => {
        // The behavioural tests above only prove today's rendering path is safe.
        // This one guards the mechanism itself: raw-HTML injection is what would
        // break the escaping guarantee, so its absence is asserted directly on
        // the source of every chat component.
        const chatDir = path.dirname(fileURLToPath(import.meta.url));
        const sources = readdirSync(chatDir).filter(
            (file) => file.endsWith('.jsx') && !file.endsWith('.test.jsx'),
        );

        expect(sources).toContain('Room.jsx');
        expect(sources).toContain('Inbox.jsx');

        for (const file of sources) {
            const contents = readFileSync(path.join(chatDir, file), 'utf8');
            expect(contents, `${file} must not inject raw HTML`).not.toContain(
                'dangerouslySetInnerHTML',
            );
        }
    });
});
