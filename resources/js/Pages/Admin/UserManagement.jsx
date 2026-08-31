import React, { useEffect, useState } from 'react';
import { Head, router, useForm } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import SidebarHeader from '@/Layouts/SidebarHeaderLayout';
import RegisterUserForm from './Partials/RegisterUserForm';
import ManageSkillsCard from './Partials/ManageSkillsCard';
import ManageBadgesCard from './Partials/ManageBadgesCard';
import UserTable from './Partials/UserTable';
import TemporaryPasswordModal from './Partials/TemporaryPasswordModal';
import BadgeEditorModal from './Partials/BadgeEditorModal';
import SkillEditorModal from './Partials/SkillEditorModal';

export default function UserManagement({
    auth,
    users,
    allBadges,
    allSkills = [],
    passwordReset = null,
}) {
    const { t } = useTranslation();
    const [editingUser, setEditingUser] = useState(null);
    const [selectedBadges, setSelectedBadges] = useState([]);
    const [editingUserSkills, setEditingUserSkills] = useState(null);
    const [selectedSkills, setSelectedSkills] = useState({});
    // The temporary password is flashed for exactly one render (the redirect
    // back from the reset POST). Copying it into local state is what lets the
    // admin close the dialog and keeps a later, unrelated visit from silently
    // re-opening it.
    const [issuedPassword, setIssuedPassword] = useState(null);
    const [copied, setCopied] = useState(false);

    useEffect(() => {
        if (passwordReset) {
            setIssuedPassword(passwordReset);
            setCopied(false);
        }
    }, [passwordReset]);

    const isObserver = auth.user.role === 'observer';

    const {
        data: userData,
        setData: setUserData,
        post: postUser,
        reset: resetUser,
    } = useForm({
        name: '',
        email: '',
        password: '',
        role: 'user',
    });

    const {
        data: badgeData,
        setData: setBadgeData,
        post: postBadge,
        reset: resetBadge,
    } = useForm({
        name: '',
        icon: null,
        category: 'frontend',
    });

    const {
        data: skillData,
        setData: setSkillData,
        post: postSkill,
        reset: resetSkill,
    } = useForm({
        name: '',
        // `skills.category` is a NOT NULL enum('hard','soft') with no default,
        // so the form always carries one. 'hard' matches the selector's first
        // option, which is what an admin sees before touching it.
        category: 'hard',
    });

    const handleAction = (callback) => {
        if (isObserver) {
            alert(t('admin:observer.denied'));
            return;
        }
        callback();
    };

    const handleCreateUser = (e) => {
        e.preventDefault();
        handleAction(() => {
            postUser(route('admin.users.store'), {
                onSuccess: () => {
                    resetUser();
                    alert(t('admin:notices.userCreated'));
                },
            });
        });
    };

    const handleCreateBadge = (e) => {
        e.preventDefault();
        handleAction(() => {
            postBadge(route('admin.badges.store'), {
                onSuccess: () => {
                    resetBadge();
                    alert(t('admin:notices.badgeCreated'));
                },
            });
        });
    };

    const handleCreateSkill = (e) => {
        e.preventDefault();
        handleAction(() => {
            postSkill(route('admin.skills.store'), {
                onSuccess: () => {
                    resetSkill();
                    alert(t('admin:notices.skillCreated'));
                },
            });
        });
    };

    const handleDeleteBadge = (badgeId) => {
        handleAction(() => {
            if (confirm(t('admin:confirm.deleteBadge')))
                router.delete(route('admin.badges.destroy', badgeId));
        });
    };

    const handleDeleteSkill = (skillId) => {
        handleAction(() => {
            if (confirm(t('admin:confirm.deleteSkill')))
                router.delete(route('admin.skills.destroy', skillId));
        });
    };

    const handleRoleChange = (userId, newRole) => {
        handleAction(() => {
            router.put(route('admin.users.role', userId), { role: newRole });
        });
    };

    const handleDelete = (userId) => {
        handleAction(() => {
            if (confirm(t('admin:confirm.deleteUser')))
                router.delete(route('admin.users.destroy', userId));
        });
    };

    const handleResetPassword = (user) => {
        handleAction(() => {
            // The old password stops working the moment this request lands, so
            // the confirmation names the consequence rather than asking "are
            // you sure?" about an unnamed action.
            if (confirm(t('admin:confirm.resetPassword', { name: user.name }))) {
                router.post(route('admin.users.password', user.id), {}, { preserveScroll: true });
            }
        });
    };

    const copyIssuedPassword = async () => {
        if (!issuedPassword) return;
        try {
            await navigator.clipboard.writeText(issuedPassword.password);
            setCopied(true);
        } catch {
            // Clipboard access is denied outside secure contexts and in some
            // browser configurations. The password is on screen and selectable
            // either way, so this is a convenience failing, not the feature.
            setCopied(false);
        }
    };

    const openBadgeEditor = (user) => {
        setEditingUser(user);
        setSelectedBadges(user.badges.map((b) => b.id));
    };

    const saveBadges = () => {
        handleAction(() => {
            router.post(
                route('admin.users.badges', editingUser.id),
                { badge_ids: selectedBadges },
                { onSuccess: () => setEditingUser(null) },
            );
        });
    };

    const toggleBadge = (badgeId) => {
        if (isObserver) return;
        setSelectedBadges((prev) =>
            prev.includes(badgeId) ? prev.filter((id) => id !== badgeId) : [...prev, badgeId],
        );
    };

    const openSkillEditor = (user) => {
        const initialSkills = {};
        if (user.skills) {
            user.skills.forEach((skill) => {
                initialSkills[skill.id] = skill.pivot?.proficiency_level || 1;
            });
        }
        setSelectedSkills(initialSkills);
        setEditingUserSkills(user);
    };

    const toggleSkill = (skillId) => {
        if (isObserver) return;
        const updated = { ...selectedSkills };
        if (updated.hasOwnProperty(skillId)) delete updated[skillId];
        else updated[skillId] = 1;
        setSelectedSkills(updated);
    };

    const updateSkillLevel = (skillId, level) => {
        if (isObserver) return;
        let val = Math.min(Math.max(parseInt(level) || 1, 1), 10);
        setSelectedSkills({ ...selectedSkills, [skillId]: val });
    };

    const saveSkills = () => {
        handleAction(() => {
            const formatted = Object.entries(selectedSkills).map(([id, level]) => ({
                id: parseInt(id),
                level,
            }));
            router.post(
                route('admin.users.skills', editingUserSkills.id),
                { skills: formatted },
                { onSuccess: () => setEditingUserSkills(null) },
            );
        });
    };

    return (
        <SidebarHeader auth={auth} pageTitle={t('admin:page.title')}>
            <Head title={t('admin:page.headTitle')} />

            <div className="flex flex-col gap-6 pb-20 px-2 sm:px-0">
                {/* 🛡️ OBSERVER ALERT */}
                {isObserver && (
                    <div className="bg-blue-500/10 border border-blue-500/30 p-4 rounded-2xl flex items-center gap-3 text-blue-400">
                        <span className="text-xl">🛡️</span>
                        <span className="text-[10px] sm:text-xs font-black uppercase tracking-widest">
                            {t('admin:observer.banner')}
                        </span>
                    </div>
                )}

                <div className="grid grid-cols-1 xl:grid-cols-2 gap-6">
                    <RegisterUserForm
                        isObserver={isObserver}
                        data={userData}
                        onChange={setUserData}
                        onSubmit={handleCreateUser}
                    />

                    <ManageSkillsCard
                        isObserver={isObserver}
                        skillData={skillData}
                        onSkillDataChange={setSkillData}
                        onCreateSkill={handleCreateSkill}
                        allSkills={allSkills}
                        onDeleteSkill={handleDeleteSkill}
                    />
                </div>

                <ManageBadgesCard
                    isObserver={isObserver}
                    badgeData={badgeData}
                    onBadgeDataChange={setBadgeData}
                    onCreateBadge={handleCreateBadge}
                    allBadges={allBadges}
                    onDeleteBadge={handleDeleteBadge}
                />

                <UserTable
                    users={users}
                    authUser={auth.user}
                    isObserver={isObserver}
                    onRoleChange={handleRoleChange}
                    onOpenBadgeEditor={openBadgeEditor}
                    onOpenSkillEditor={openSkillEditor}
                    onResetPassword={handleResetPassword}
                    onDelete={handleDelete}
                />

                {/* MODAL: TEMPORARY PASSWORD (shown once, never stored) */}
                {issuedPassword && (
                    <TemporaryPasswordModal
                        issuedPassword={issuedPassword}
                        copied={copied}
                        onCopy={copyIssuedPassword}
                        onClose={() => setIssuedPassword(null)}
                    />
                )}

                {/* MODAL: BADGES */}
                {editingUser && (
                    <BadgeEditorModal
                        editingUser={editingUser}
                        allBadges={allBadges}
                        selectedBadges={selectedBadges}
                        onToggleBadge={toggleBadge}
                        onCancel={() => setEditingUser(null)}
                        onSave={saveBadges}
                    />
                )}

                {/* MODAL: SKILLS */}
                {editingUserSkills && (
                    <SkillEditorModal
                        editingUserSkills={editingUserSkills}
                        allSkills={allSkills}
                        selectedSkills={selectedSkills}
                        onToggleSkill={toggleSkill}
                        onUpdateSkillLevel={updateSkillLevel}
                        onCancel={() => setEditingUserSkills(null)}
                        onSave={saveSkills}
                    />
                )}
            </div>
        </SidebarHeader>
    );
}
