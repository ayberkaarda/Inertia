// Global arama kutusunun statik sayfa listesi ve sonuç filtreleme mantığı.
// Saf veri/JS yardımcıları — @inertiajs/react, axios veya window.Echo kullanmaz.
export function getSearchablePages() {
    return [
        { name: 'Dashboard', url: '/dashboard', icon: '🏠' },
        { name: 'Active Sprints', url: route('sprints.index'), icon: '🏃' },
        { name: 'Workspaces', url: route('workspaces.index'), icon: '🖥️' },
        { name: 'Ai Insights', url: route('ai.index'), icon: '🤖' },
        { name: 'Talent Matrix', url: route('talent-matrix.index'), icon: '🌐' },
        // 🌟 DROPBOX ARAMA MOTORUNA EKLENDİ
        { name: 'Dropbox Vault', url: route('dropbox.index'), icon: '📦' },
        { name: 'Profile Settings', url: route('profile.edit'), icon: '👤' },
        { name: 'Inbox', url: '/inbox', icon: '💬' },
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
