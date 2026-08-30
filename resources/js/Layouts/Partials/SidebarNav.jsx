import { Link } from '@inertiajs/react';

// Sol taraftaki sabit navigasyon menüsü (masaüstünde sabit, mobilde açılır çekmece).
export default function SidebarNav({ isMobileMenuOpen, onCloseMobileMenu }) {
    return (
        <aside
            className={`fixed inset-y-0 left-0 z-70 w-64 bg-[#160d33]/95 lg:bg-[#160d33]/80 backdrop-blur-xl border-r border-purple-500/20 p-6 flex flex-col shadow-2xl transition-transform duration-300 lg:relative lg:translate-x-0 lg:rounded-3xl lg:border lg:h-[calc(100vh-48px)] lg:top-6 ${isMobileMenuOpen ? 'translate-x-0' : '-translate-x-full'}`}
        >
            <button
                onClick={onCloseMobileMenu}
                className="absolute top-6 right-6 lg:hidden w-8 h-8 flex items-center justify-center rounded-full bg-white/5 text-slate-400 hover:text-white hover:bg-red-500/20 border border-white/10 transition-colors"
            >
                ✕
            </button>

            <div className="flex items-center justify-center mb-10 mt-4 lg:mt-0">
                <Link href="/dashboard" onClick={onCloseMobileMenu}>
                    <img
                        src="/images/logo.png"
                        alt="Logo"
                        className="h-24 lg:h-28 w-auto brightness-[1.3] scale-125"
                    />
                </Link>
            </div>

            <nav className="flex flex-col gap-2 overflow-y-auto scrollbar-none pb-10">
                <Link
                    onClick={onCloseMobileMenu}
                    href="/dashboard"
                    className={`flex items-center gap-4 px-4 py-3 rounded-xl transition ${route().current('dashboard') ? 'bg-purple-600/20 text-white border border-purple-500/30' : 'text-slate-400 hover:text-white hover:bg-white/5'}`}
                >
                    <span>🏠</span> Dashboard
                </Link>
                <Link
                    onClick={onCloseMobileMenu}
                    href={route('ai.index')}
                    className={`flex items-center gap-4 px-4 py-3 rounded-xl transition ${route().current('ai.*') ? 'bg-purple-600/20 text-white border border-purple-500/30' : 'text-slate-400 hover:text-white hover:bg-white/5'}`}
                >
                    <span>🤖</span> Ai Insights
                </Link>
                <Link
                    onClick={onCloseMobileMenu}
                    href={route('workspaces.index')}
                    className={`flex items-center gap-4 px-4 py-3 rounded-xl transition ${route().current('workspaces.*') ? 'bg-purple-600/20 text-white border border-purple-500/30' : 'text-slate-400 hover:text-white hover:bg-white/5'}`}
                >
                    <span>🖥️</span> Workspaces
                </Link>
                <Link
                    onClick={onCloseMobileMenu}
                    href={route('talent-matrix.index')}
                    className={`flex items-center gap-4 px-4 py-3 rounded-xl transition ${route().current('talent-matrix.*') ? 'bg-purple-600/20 text-white border border-purple-500/30' : 'text-slate-400 hover:text-white hover:bg-white/5'}`}
                >
                    <span>🌐</span> Talent Matrix
                </Link>

                {/* 🌟 DROPBOX SOL MENÜYE EKLENDİ */}
                <Link
                    onClick={onCloseMobileMenu}
                    href={route('dropbox.index')}
                    className={`flex items-center gap-4 px-4 py-3 rounded-xl transition ${route().current('dropbox.*') ? 'bg-purple-600/20 text-white border border-purple-500/30' : 'text-slate-400 hover:text-white hover:bg-white/5'}`}
                >
                    <span>📦</span> Dropbox
                </Link>

                <div className="mt-6 mb-2 text-xs font-bold text-slate-500 tracking-widest uppercase pl-4">
                    Account
                </div>
                <Link
                    onClick={onCloseMobileMenu}
                    href={route('profile.edit')}
                    className="flex items-center gap-4 px-4 py-3 text-slate-400 hover:text-white hover:bg-white/5 rounded-xl transition"
                >
                    <span>👤</span> Profile
                </Link>
                <Link
                    onClick={onCloseMobileMenu}
                    href="/inbox"
                    className={`flex items-center gap-4 px-4 py-3 rounded-xl transition ${(typeof window !== 'undefined' && window.location.pathname.includes('/inbox')) || (typeof window !== 'undefined' && window.location.pathname.includes('/chat')) ? 'bg-purple-600/20 text-white border border-purple-500/30' : 'text-slate-400 hover:text-white hover:bg-white/5'}`}
                >
                    <span>💬</span> Inbox
                </Link>
                <Link
                    onClick={onCloseMobileMenu}
                    href={route('logout')}
                    method="post"
                    as="button"
                    className="w-full flex items-center gap-4 px-4 py-3 text-slate-400 hover:text-red-400 hover:bg-red-500/10 rounded-xl transition"
                >
                    <span>🚪</span> Sign Out
                </Link>
            </nav>
        </aside>
    );
}
