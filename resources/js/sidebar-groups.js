/**
 * Sidebar groups (Contractor, Labour…) remember being closed, on this device. Opening or closing one updates the
 * cookie; the server reads it and renders those groups closed (layouts/app), so a reload or another page keeps them
 * as they were, with no flash of an open group. Groups are marked data-menu-group with their key in App\Support\Menu.
 * Back and Forward show a page as it was first loaded (Livewire's copy, or the browser's), so the groups are put
 * right from the cookie then.
 */
const COOKIE = 'skim_sidebar_closed';

const closedGroups = () => {
    const saved = document.cookie.split('; ').find((part) => part.startsWith(`${COOKIE}=`));

    return new Set(saved ? decodeURIComponent(saved.slice(COOKIE.length + 1)).split(',').filter(Boolean) : []);
};

// A group's value opens or closes it (Flux's disclosure), without a click, so the cookie is left as it is.
const matchCookie = () => {
    const closed = closedGroups();

    document.querySelectorAll('[data-menu-group]').forEach((group) => {
        const open = !closed.has(group.dataset.menuGroup);
        if (group.hasAttribute('data-open') !== open) group.value = open;
    });
};

// Right after the swap to the page, before it is painted.
document.addEventListener('livewire:navigating', (event) => event.detail.onSwap(matchCookie));
window.addEventListener('pageshow', (event) => event.persisted && matchCookie());

// Runs after the group's own click handler, so data-open already says whether it is open now.
document.addEventListener('click', (event) => {
    const toggle = event.target.closest('button');
    const group = toggle?.parentElement;
    if (!group?.matches('[data-menu-group]')) return;

    const closed = closedGroups();
    group.hasAttribute('data-open') ? closed.delete(group.dataset.menuGroup) : closed.add(group.dataset.menuGroup);

    const secure = location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = `${COOKIE}=${encodeURIComponent([...closed].join(','))}; path=/; max-age=31536000; SameSite=Lax${secure}`;
});
