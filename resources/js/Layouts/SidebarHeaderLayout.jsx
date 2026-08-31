import { router, Head, usePage } from '@inertiajs/react';
import { useState, useEffect, useRef } from 'react';
import axios from 'axios';
import { useTranslation } from 'react-i18next';

// 🌟 HIZ TAVSİYESİ 1: Resmin formatını .webp olarak değiştirdik!
// (Lütfen png dosyanı internetten webp'ye çevirip klasöre atmayı unutma)
import backgroundImageSrc from '@/assets/images/backgroundbg.webp';

import SidebarNav from './Partials/SidebarNav';
import HeaderBar from './Partials/HeaderBar';
import FlashMessages from './Partials/FlashMessages';
import { getSearchablePages, filterSearchResults } from './Partials/searchFilters';

export default function SidebarHeaderLayout({ children, pageTitle }) {
    const { auth } = usePage().props;
    const { t } = useTranslation();

    // Callers that render a page without a title of their own fall back to the
    // translated generic one, so the browser tab is localised too.
    const resolvedPageTitle = pageTitle ?? t('layout:page.defaultTitle');

    const [searchTerm, setSearchTerm] = useState('');
    const [isSearchOpen, setIsSearchOpen] = useState(false);
    const [isNotifOpen, setIsNotifOpen] = useState(false);

    const [isMobileMenuOpen, setIsMobileMenuOpen] = useState(false);

    const searchRef = useRef(null);
    const notifRef = useRef(null);

    const [searchData, setSearchData] = useState({
        tasks: [],
        users: [],
        sprints: [],
    });

    useEffect(() => {
        axios
            // Sürümlenmiş JSON API. Yanıt gövdesi API Resource zarfı
            // kullanır: yük `data` anahtarının altındadır.
            .get('/api/v1/dashboard')
            .then((response) => {
                const data = response.data.data;
                setSearchData({
                    tasks: data.search_tasks || [],
                    users: data.search_users || [],
                    sprints: data.search_sprints || [],
                });
            })
            .catch((error) => console.log('Search data could not be loaded:', error));
    }, []);

    const [notificationsList, setNotificationsList] = useState(auth.user?.notifications || []);

    useEffect(() => {
        setNotificationsList(auth.user?.notifications || []);
    }, [auth.user?.notifications]);

    useEffect(() => {
        if (auth.user?.id && window.Echo) {
            window.Echo.private(`user.${auth.user.id}`).listen('.NewNotification', (e) => {
                console.log('new notification :', e.notification);
                setNotificationsList((prev) => [e.notification, ...prev]);
            });

            return () => {
                window.Echo.leave(`user.${auth.user.id}`);
            };
        }
    }, [auth.user?.id]);

    const unreadCount = notificationsList.filter((n) => n.read_at === null).length;

    useEffect(() => {
        function handleClickOutside(event) {
            if (searchRef.current && !searchRef.current.contains(event.target))
                setIsSearchOpen(false);
            if (notifRef.current && !notifRef.current.contains(event.target)) setIsNotifOpen(false);
        }
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    const pages = getSearchablePages(t);
    const { filteredPages, filteredTasks, filteredUsers, filteredSprints, hasNoResults } =
        filterSearchResults(pages, searchData, searchTerm);

    const handleNotificationClick = (n) => {
        if (!n.read_at) {
            axios.post(`/notifications/${n.id}/read`).then(() => {
                setNotificationsList((prev) =>
                    prev.map((item) =>
                        item.id === n.id ? { ...item, read_at: new Date().toISOString() } : item,
                    ),
                );
            });
        }

        try {
            const parsedData = JSON.parse(n.message);
            if (parsedData.link) {
                setIsNotifOpen(false);
                router.visit(parsedData.link);
            }
        } catch (e) {}
    };

    const getNotifText = (msg) => {
        try {
            const parsed = JSON.parse(msg);
            return parsed.text || msg;
        } catch (e) {
            return msg;
        }
    };

    const clearAll = () => {
        router.post('/notifications/mark-all-read', {}, { preserveScroll: true });
    };

    return (
        // 🌟 HIZ TAVSİYESİ 2: Sınıflara bg-[#0f0822] ekledik. Resim yüklenene kadar koyu siberpunk renk bekleyecek!
        <div
            className="min-h-screen font-sans text-slate-200 bg-cover bg-center bg-fixed bg-[#0f0822]"
            style={{ backgroundImage: `url(${backgroundImageSrc})` }}
        >
            {/* 🌟 HIZ TAVSİYESİ 3: Tarayıcıya bu resmi en yüksek öncelikle indirmesini söylüyoruz! */}
            <Head title={resolvedPageTitle}>
                <link rel="preload" as="image" href={backgroundImageSrc} />
            </Head>

            {isMobileMenuOpen && (
                <div
                    className="fixed inset-0 bg-[#0f0822]/80 backdrop-blur-xs z-60 lg:hidden"
                    onClick={() => setIsMobileMenuOpen(false)}
                ></div>
            )}

            <div className="max-w-[1600px] mx-auto flex lg:gap-6 p-2 sm:p-4 lg:p-6 relative">
                <SidebarNav
                    isMobileMenuOpen={isMobileMenuOpen}
                    onCloseMobileMenu={() => setIsMobileMenuOpen(false)}
                />

                <div className="flex-1 flex flex-col gap-4 lg:gap-6 w-full max-w-full">
                    <HeaderBar
                        pageTitle={resolvedPageTitle}
                        onOpenMobileMenu={() => setIsMobileMenuOpen(true)}
                        auth={auth}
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
                        notifRef={notifRef}
                        isNotifOpen={isNotifOpen}
                        setIsNotifOpen={setIsNotifOpen}
                        unreadCount={unreadCount}
                        notificationsList={notificationsList}
                        onNotificationClick={handleNotificationClick}
                        getNotifText={getNotifText}
                        onClearAll={clearAll}
                    />

                    <main className="flex-1 max-w-full overflow-x-hidden">
                        <FlashMessages />
                        {children}
                    </main>
                </div>
            </div>
        </div>
    );
}
