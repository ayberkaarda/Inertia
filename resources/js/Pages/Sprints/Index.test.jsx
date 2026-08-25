import { describe, test, expect, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import SprintsIndex from './Index';

// The sidebar/header layout pulls in usePage(), axios, window.Echo and
// route() helpers unrelated to the permission logic under test here.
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

// Build a single active sprint with one task, so we can vary only `auth.user`
// across tests and observe how the completion checkbox's disabled state
// reacts. This mirrors the backend 'complete-task' gate documented in
// Sprints/Index.jsx: admin ALWAYS, otherwise only when assigned to (joined)
// or the creator of, the task.
function buildSprint() {
    return {
        id: 1,
        name: 'Sprint Alpha',
        status: 'active',
        end_date: '2026-09-01',
        required_skill: '',
        tasks: [
            {
                id: 10,
                title: 'Ship the feature',
                is_completed: false,
                complexity_level: 3,
                user_id: 99, // created by user 99
                users: [{ id: 5, name: 'Assigned User' }], // joined by user 5
            },
        ],
    };
}

function renderSprints(user) {
    return render(
        <SprintsIndex
            auth={{ user }}
            initialSprints={[buildSprint()]}
            availableBadges={[]}
            availableSkills={[]}
        />,
    );
}

const enabledTitle = 'Mark this mission as completed';
const disabledTitle = 'Only assigned members can complete this task';

describe('Sprints/Index task completion permission (canComplete)', () => {
    test('a bystander who is neither the creator nor joined cannot complete the task', () => {
        renderSprints({ id: 1, role: 'member' });

        expect(screen.getByTitle(disabledTitle)).toBeDisabled();
        expect(screen.queryByTitle(enabledTitle)).not.toBeInTheDocument();
    });

    test('a member who has joined the task can complete it', () => {
        renderSprints({ id: 5, role: 'member' });

        expect(screen.getByTitle(enabledTitle)).not.toBeDisabled();
    });

    test('the member who created the task can complete it even without joining', () => {
        renderSprints({ id: 99, role: 'member' });

        expect(screen.getByTitle(enabledTitle)).not.toBeDisabled();
    });

    test('an admin can always complete the task, joined or not', () => {
        renderSprints({ id: 1, role: 'admin' });

        expect(screen.getByTitle(enabledTitle)).not.toBeDisabled();
    });
});
