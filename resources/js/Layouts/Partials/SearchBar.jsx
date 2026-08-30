import { Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

// Üst çubuktaki global arama kutusu ve sonuç dropdown'ı.
export default function SearchBar({
    searchRef,
    searchTerm,
    setSearchTerm,
    isSearchOpen,
    setIsSearchOpen,
    filteredPages,
    filteredUsers,
    filteredTasks,
    filteredSprints,
    hasNoResults,
}) {
    const { t } = useTranslation();

    return (
        <div className="relative" ref={searchRef}>
            <div className="bg-[#0f0822] border border-purple-500/20 px-3 py-1.5 sm:px-4 sm:py-2 rounded-full flex items-center gap-2 transition-all duration-300 focus-within:border-purple-500/60 w-32 sm:w-48 lg:w-64 focus-within:w-48 sm:focus-within:w-64 lg:focus-within:w-96 shadow-inner">
                <span className="text-slate-400 text-xs sm:text-sm">🔍</span>
                <input
                    type="text"
                    placeholder={t('layout:search.placeholder')}
                    value={searchTerm}
                    onChange={(e) => {
                        setSearchTerm(e.target.value);
                        setIsSearchOpen(true);
                    }}
                    onFocus={() => setIsSearchOpen(true)}
                    className="bg-transparent border-none text-xs sm:text-sm text-white focus:ring-0 w-full outline-hidden placeholder-slate-600 px-0 py-0"
                />
            </div>

            {isSearchOpen && searchTerm && (
                <div className="absolute top-12 right-0 w-[85vw] max-w-[340px] bg-[#1a0b2e] border border-purple-500/30 rounded-2xl shadow-2xl overflow-hidden z-50 animate-in fade-in slide-in-from-top-2">
                    <div className="max-h-[60vh] overflow-y-auto p-3 scrollbar-thin scrollbar-thumb-purple-500/30">
                        {hasNoResults && (
                            <div className="p-4 text-center text-sm text-slate-500 italic">
                                {t('layout:search.noResults', { query: searchTerm })}
                            </div>
                        )}

                        {filteredPages.length > 0 && (
                            <div className="mb-3">
                                <div className="text-[10px] font-black tracking-widest text-slate-500 uppercase px-3 mb-1">
                                    {t('layout:search.groups.pages')}
                                </div>
                                {filteredPages.map((page, idx) => (
                                    <Link
                                        key={`page-${idx}`}
                                        href={page.url}
                                        className="flex items-center gap-3 p-2 hover:bg-white/5 rounded-xl transition text-sm"
                                    >
                                        <span>{page.icon}</span> {page.name}
                                    </Link>
                                ))}
                            </div>
                        )}

                        {filteredUsers.length > 0 && (
                            <div className="mb-3">
                                <div className="text-[10px] font-black tracking-widest text-slate-500 uppercase px-3 mb-1">
                                    {t('layout:search.groups.users')}
                                </div>
                                {filteredUsers.map((user) => (
                                    <Link
                                        key={`user-${user.id}`}
                                        href={`/user-profile/${user.id}`}
                                        className="flex items-center gap-3 p-2 hover:bg-white/5 rounded-xl transition text-sm"
                                    >
                                        <div className="w-6 h-6 rounded-full bg-purple-500/20 text-purple-400 flex items-center justify-center text-xs font-bold overflow-hidden border border-purple-500/30">
                                            {user.avatar ? (
                                                <img
                                                    src={`/storage/${user.avatar}`}
                                                    alt={user.name}
                                                    className="w-full h-full object-cover"
                                                />
                                            ) : (
                                                user.name.charAt(0)
                                            )}
                                        </div>
                                        <div className="flex flex-col">
                                            <span className="leading-tight">{user.name}</span>
                                            <span className="text-[10px] text-slate-500">
                                                {user.email}
                                            </span>
                                        </div>
                                    </Link>
                                ))}
                            </div>
                        )}

                        {filteredTasks.length > 0 && (
                            <div className="mb-3">
                                <div className="text-[10px] font-black tracking-widest text-slate-500 uppercase px-3 mb-1">
                                    {t('layout:search.groups.tasks')}
                                </div>
                                {filteredTasks.map((task) => (
                                    <Link
                                        key={`task-${task.id}`}
                                        href="/sprints"
                                        className="flex items-center gap-3 p-2 hover:bg-white/5 rounded-xl transition text-sm"
                                    >
                                        <span className="text-blue-400">📋</span>
                                        <span className="truncate">{task.title}</span>
                                        <span className="ml-auto text-[10px] bg-white/5 px-2 py-0.5 rounded-full text-slate-400">
                                            {t('layout:search.taskLevel', {
                                                level: task.complexity_level,
                                            })}
                                        </span>
                                    </Link>
                                ))}
                            </div>
                        )}

                        {filteredSprints.length > 0 && (
                            <div className="mb-1">
                                <div className="text-[10px] font-black tracking-widest text-slate-500 uppercase px-3 mb-1">
                                    {t('layout:search.groups.sprints')}
                                </div>
                                {filteredSprints.map((sprint) => (
                                    <Link
                                        key={`sprint-${sprint.id}`}
                                        href="/sprints"
                                        className="flex items-center gap-3 p-2 hover:bg-white/5 rounded-xl transition text-sm"
                                    >
                                        <span className="text-orange-400">🏃</span> {sprint.name}
                                        <span className="ml-auto text-[9px] uppercase font-bold text-slate-500">
                                            {sprint.status}
                                        </span>
                                    </Link>
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}
