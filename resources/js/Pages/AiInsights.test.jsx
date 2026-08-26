import { describe, test, expect, vi, beforeEach } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axios from 'axios';
import AiInsights from './AiInsights';

// The sidebar/header layout pulls in usePage(), window.Echo and other
// globals unrelated to the recommendation loop under test here.
vi.mock('@/Layouts/SidebarHeaderLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));

const routerPost = vi.fn();

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, ...props }) => <a {...props}>{children}</a>,
    router: {
        post: (...args) => routerPost(...args),
    },
}));

vi.mock('axios', () => ({
    default: { post: vi.fn() },
}));

const CARD = {
    id: 42,
    title: 'Ship the matcher',
    complexity_level: 7,
    sprint_name: 'Sprint Alpha',
    required_skills: [{ id: 1, name: 'Rust', min_required_level: 4 }],
    assigned_user_ids: [],
};

const RESULT = {
    user_id: 9,
    name: 'Ada',
    match_score: 82,
    matched_skills: ['Rust'],
    badges: [],
    explanation: { components: {}, missing_skills: [] },
};

function respondWith(recommendationId = 'ffffffff-ffff-4fff-8fff-ffffffffffff') {
    axios.post.mockResolvedValue({
        data: { data: { recommendations: [RESULT], recommendation_id: recommendationId } },
    });
}

function renderPage(props = {}) {
    return render(
        <AiInsights
            auth={{ user: { id: 1, role: 'admin' } }}
            dbTalent={[]}
            dbProjects={[]}
            assignableCards={[CARD]}
            canAssign
            {...props}
        />,
    );
}

beforeEach(() => {
    vi.clearAllMocks();
    // Ziggy's route() helper is a global in the real app.
    global.route = (name, param) => `/${name}/${param}`;
});

describe('AiInsights recommendation loop', () => {
    // The whole point of Faz 9 item 1: the backend has accepted `card_id`
    // all along, but the UI only ever sent free text, so the rich half of
    // the contract was never exercised in production.
    test('selecting a card sends card_id with the recommendation request', async () => {
        const user = userEvent.setup();
        respondWith();
        renderPage();

        await user.selectOptions(screen.getByLabelText('Task'), '42');
        await user.click(screen.getByRole('button', { name: /Find Best Match/i }));

        await waitFor(() => expect(axios.post).toHaveBeenCalled());

        const [url, payload] = axios.post.mock.calls[0];
        expect(url).toBe('/api/v1/ai/recommendations');
        expect(payload.card_id).toBe(42);
    });

    // Backwards compatibility: the free-text path is the default and its
    // request body must stay exactly what it was - `card_id` is an addition,
    // not a new required field. Sending `card_id: null` would already be a
    // change in the body's shape.
    test('the free text path sends only task_description', async () => {
        const user = userEvent.setup();
        respondWith();
        renderPage();

        await user.type(screen.getByRole('textbox'), 'Something unstructured');
        await user.click(screen.getByRole('button', { name: /Find Best Match/i }));

        await waitFor(() => expect(axios.post).toHaveBeenCalled());

        expect(axios.post.mock.calls[0][1]).toEqual({
            task_description: 'Something unstructured',
        });
    });

    test('the assign button posts to the task assign endpoint with the correlation id', async () => {
        const user = userEvent.setup();
        respondWith('abcdefab-cdef-4bcd-8bcd-efabcdefabcd');
        renderPage();

        await user.selectOptions(screen.getByLabelText('Task'), '42');
        await user.click(screen.getByRole('button', { name: /Find Best Match/i }));

        const assign = await screen.findByRole('button', { name: 'Assign' });
        await user.click(assign);

        expect(routerPost).toHaveBeenCalledTimes(1);
        const [url, body] = routerPost.mock.calls[0];
        expect(url).toBe('/tasks.assign/42');
        expect(body).toEqual({
            user_id: 9,
            recommendation_id: 'abcdefab-cdef-4bcd-8bcd-efabcdefabcd',
        });
    });

    // The server records such an assignment as "did not come from a
    // recommendation"; sending a correlation id that has no impression row
    // behind it would write a fabricated correlation.
    test('no correlation id is sent when the server did not record an impression', async () => {
        const user = userEvent.setup();
        respondWith(null);
        renderPage();

        await user.selectOptions(screen.getByLabelText('Task'), '42');
        await user.click(screen.getByRole('button', { name: /Find Best Match/i }));

        await user.click(await screen.findByRole('button', { name: 'Assign' }));

        expect(routerPost.mock.calls[0][1]).toEqual({ user_id: 9 });
    });

    // The visible button is a mirror of the server-side 'assign-tasks' gate,
    // never a replacement for it.
    test('a user without the assign permission gets no assign button', async () => {
        const user = userEvent.setup();
        respondWith();
        renderPage({ canAssign: false });

        await user.selectOptions(screen.getByLabelText('Task'), '42');
        await user.click(screen.getByRole('button', { name: /Find Best Match/i }));

        await screen.findByText(/Ada/);
        expect(screen.queryByRole('button', { name: 'Assign' })).not.toBeInTheDocument();
    });

    test('free text results offer no assign button because there is no task to assign to', async () => {
        const user = userEvent.setup();
        respondWith();
        renderPage();

        await user.type(screen.getByRole('textbox'), 'Something unstructured');
        await user.click(screen.getByRole('button', { name: /Find Best Match/i }));

        await screen.findByText(/Ada/);
        expect(screen.queryByRole('button', { name: 'Assign' })).not.toBeInTheDocument();
        expect(screen.getByText(/Pick a task above/i)).toBeInTheDocument();
    });

    test('the selected card shows what actually goes to the engine', async () => {
        const user = userEvent.setup();
        respondWith();
        renderPage();

        await user.selectOptions(screen.getByLabelText('Task'), '42');

        expect(screen.getByText('complexity 7')).toBeInTheDocument();
        expect(screen.getByText('Rust ≥ 4')).toBeInTheDocument();
    });
});
