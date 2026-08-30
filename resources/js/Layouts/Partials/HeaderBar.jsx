import { Link } from '@inertiajs/react';
import LanguageSwitcher from '@/Components/LanguageSwitcher';
import SearchBar from './SearchBar';
import NotificationsDropdown from './NotificationsDropdown';

// Üst başlık çubuğu: mobil menü açma düğmesi, sayfa başlığı, arama kutusu,
// profil/admin kısayolları ve bildirim zili.
export default function HeaderBar({
    pageTitle,
    onOpenMobileMenu,
    auth,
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
    notifRef,
    isNotifOpen,
    setIsNotifOpen,
    unreadCount,
    notificationsList,
    onNotificationClick,
    getNotifText,
    onClearAll,
}) {
    return (
        <header className="flex justify-between items-center bg-[#160d33]/50 backdrop-blur-md p-3 sm:p-4 rounded-2xl border border-purple-500/10 relative z-50">
            <div className="flex items-center gap-3 lg:gap-0">
                <button
                    onClick={onOpenMobileMenu}
                    className="lg:hidden p-2 rounded-lg bg-white/5 text-purple-400 border border-white/10 hover:bg-purple-500/20 transition-colors"
                >
                    <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path
                            strokeLinecap="round"
                            strokeLinejoin="round"
                            strokeWidth="2"
                            d="M4 6h16M4 12h16M4 18h16"
                        ></path>
                    </svg>
                </button>

                <div className="text-xs sm:text-sm font-medium text-slate-300 hidden sm:block">
                    <span className="opacity-50">🏠 /</span>{' '}
                    <span className="text-white ml-1">{pageTitle}</span>
                </div>
            </div>

            <div className="flex items-center gap-2 sm:gap-4">
                <SearchBar
                    searchRef={searchRef}
                    searchTerm={searchTerm}
                    setSearchTerm={setSearchTerm}
                    isSearchOpen={isSearchOpen}
                    setIsSearchOpen={setIsSearchOpen}
                    filteredPages={filteredPages}
                    filteredUsers={filteredUsers}
                    filteredTasks={filteredTasks}
                    filteredSprints={filteredSprints}
                    hasNoResults={hasNoResults}
                />

                <div className="flex gap-2 sm:gap-4 text-sm sm:text-lg items-center sm:ml-2 border-l border-white/10 pl-2 sm:pl-6">
                    <LanguageSwitcher />

                    <Link
                        href={route('profile.edit')}
                        className="hover:scale-110 transition-transform text-white hidden sm:block"
                    >
                        👤
                    </Link>

                    {(auth.user?.role === 'admin' || auth.user?.role === 'observer') && (
                        <Link
                            href={route('admin.users')}
                            className="flex items-center justify-center w-8 h-8 sm:w-10 sm:h-10 rounded-full bg-purple-600/20 border border-purple-500/30 transition-all shadow-lg shadow-purple-500/10 text-sm sm:text-base"
                        >
                            ⚙️
                        </Link>
                    )}

                    <NotificationsDropdown
                        notifRef={notifRef}
                        isNotifOpen={isNotifOpen}
                        setIsNotifOpen={setIsNotifOpen}
                        unreadCount={unreadCount}
                        notificationsList={notificationsList}
                        onNotificationClick={onNotificationClick}
                        getNotifText={getNotifText}
                        onClearAll={onClearAll}
                    />
                </div>
            </div>
        </header>
    );
}
