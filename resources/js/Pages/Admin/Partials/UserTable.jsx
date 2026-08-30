import { useTranslation } from 'react-i18next';

export default function UserTable({
    users,
    authUser,
    isObserver,
    onRoleChange,
    onOpenBadgeEditor,
    onOpenSkillEditor,
    onResetPassword,
    onDelete,
}) {
    const { t } = useTranslation();
    return (
        <div className="bg-[#160d33]/90 backdrop-blur-xl border border-purple-500/20 rounded-3xl p-5 sm:p-8 shadow-2xl overflow-hidden">
            <h2 className="text-base sm:text-xl font-black text-white tracking-wide mb-6 uppercase">
                {t('admin:userTable.title')}
            </h2>
            <div className="overflow-x-auto -mx-5 sm:mx-0">
                <table className="w-full text-left min-w-[700px]">
                    <thead className="bg-white/5 text-slate-400 text-[10px] uppercase tracking-widest font-black">
                        <tr>
                            <th className="py-4 px-6">{t('admin:userTable.columnUser')}</th>
                            <th className="py-4 px-6">{t('admin:userTable.columnRole')}</th>
                            <th className="py-4 px-6 text-right">
                                {t('admin:userTable.columnActions')}
                            </th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-white/5">
                        {users.map((user) => (
                            <tr key={user.id} className="hover:bg-white/5 transition-colors group">
                                <td className="py-5 px-6">
                                    <div className="font-black text-white text-sm">{user.name}</div>
                                    <div className="text-[10px] text-slate-500 font-bold">
                                        {user.email}
                                    </div>
                                </td>
                                <td className="py-5 px-6">
                                    <select
                                        value={user.role}
                                        onChange={(e) => onRoleChange(user.id, e.target.value)}
                                        disabled={
                                            isObserver ||
                                            user.id === authUser.id ||
                                            user.email === 'inertia@test.com'
                                        }
                                        className="bg-[#0f0822] border border-purple-500/30 text-slate-200 text-xs rounded-xl p-2 focus:ring-purple-500"
                                    >
                                        <option value="user">
                                            {t('admin:userTable.roleUser')}
                                        </option>
                                        <option value="admin">
                                            {t('admin:userTable.roleAdmin')}
                                        </option>
                                        <option value="observer">
                                            {t('admin:userTable.roleObserver')}
                                        </option>
                                    </select>
                                </td>
                                <td className="py-5 px-6">
                                    <div className="flex justify-end gap-2">
                                        <button
                                            onClick={() => onOpenBadgeEditor(user)}
                                            className="bg-purple-500/10 text-purple-400 px-3 py-2 rounded-xl text-[10px] font-black hover:bg-purple-500/20 transition"
                                        >
                                            {t('admin:userTable.badges')}
                                        </button>
                                        <button
                                            onClick={() => onOpenSkillEditor(user)}
                                            className="bg-blue-500/10 text-blue-400 px-3 py-2 rounded-xl text-[10px] font-black hover:bg-blue-500/20 transition border border-blue-500/20"
                                        >
                                            {t('admin:userTable.skills')}
                                        </button>
                                        {user.id !== authUser.id && (
                                            <button
                                                onClick={() => onResetPassword(user)}
                                                className="bg-amber-500/10 text-amber-400 px-3 py-2 rounded-xl text-[10px] font-black hover:bg-amber-500/20 transition border border-amber-500/20"
                                            >
                                                {t('admin:userTable.resetPassword')}
                                            </button>
                                        )}
                                        {user.email !== 'inertia@test.com' &&
                                            user.id !== authUser.id && (
                                                <button
                                                    onClick={() => onDelete(user.id)}
                                                    className="bg-red-500/10 text-red-400 px-3 py-2 rounded-xl text-[10px] font-black hover:bg-red-500/20 transition"
                                                >
                                                    {t('common:actions.delete')}
                                                </button>
                                            )}
                                    </div>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}
