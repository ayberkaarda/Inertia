// Global arama kutusunun statik sayfa listesi ve sonuç filtreleme mantığı.
// Saf veri/JS yardımcıları — @inertiajs/react, axios veya window.Echo kullanmaz.
//
// The page names are what the user both reads and types against, so they are
// translated here rather than at render time: `filterSearchResults` matches on
// `name`, and matching an English label while the list shows Turkish would be
// a search box that ignores what is on screen. The i18next `t` function is
// passed in instead of imported so this module stays free of React hooks and
// of a hard dependency on the initialised singleton.
export function getSearchablePages(t) {
    return [
        { name: t('layout:pages.dashboard'), url: '/dashboard', icon: '🏠' },
        { name: t('layout:pages.activeSprints'), url: route('sprints.index'), icon: '🏃' },
        {
            name: t('layout:pages.workspaces'),
            url: route('workspaces.index'),
            icon: '🖥️',
        },
        { name: t('layout:pages.aiInsights'), url: route('ai.index'), icon: '🤖' },
        {
            name: t('layout:pages.talentMatrix'),
            url: route('talent-matrix.index'),
            icon: '🌐',
        },
        // 🌟 DROPBOX ARAMA MOTORUNA EKLENDİ
        { name: t('layout:pages.dropboxVault'), url: route('dropbox.index'), icon: '📦' },
        { name: t('layout:pages.profileSettings'), url: route('profile.edit'), icon: '👤' },
        { name: t('layout:pages.inbox'), url: '/inbox', icon: '💬' },
    ];
}

export function filterSearchResults(pages, searchData, searchTerm) {
    const query = searchTerm.toLowerCase();
    const filteredPages = pages.filter((p) => p.name.toLowerCase().includes(query));
    const filteredTasks = searchData.tasks.filter((t) =>
        (t.title || '').toLowerCase().includes(query),
    );
    const filteredUsers = searchData.users.filter(
        (u) =>
            (u.name || '').toLowerCase().includes(query) ||
            (u.email || '').toLowerCase().includes(query),
    );
    const filteredSprints = searchData.sprints.filter((s) =>
        (s.name || '').toLowerCase().includes(query),
    );

    const hasNoResults =
        filteredPages.length === 0 &&
        filteredTasks.length === 0 &&
        filteredUsers.length === 0 &&
        filteredSprints.length === 0;

    return { filteredPages, filteredTasks, filteredUsers, filteredSprints, hasNoResults };
}
