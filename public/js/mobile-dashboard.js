(function () {
    'use strict';

    function initMobileDashboardDrawer() {
        var sidebar = document.querySelector('aside.sidebar, aside.sipreska-sidebar');
        if (!sidebar || document.getElementById('spMobileTopbar')) {
            return;
        }

        // Ambil label menu & logo dari sidebar yang sudah ada agar seragam di semua role
        var captionEl = sidebar.querySelector('.menu-label, .sipreska-menu-caption, .sidebar-section-label');
        var subtitleText = captionEl ? captionEl.textContent.trim() : 'Portal Prestasi';
        var logoImg = sidebar.querySelector('img');
        var logoSrc = logoImg ? logoImg.getAttribute('src') : '/images/logo.png';
        var brandLink = sidebar.querySelector('a.brand, a.sipreska-brand');
        var brandHref = brandLink ? brandLink.getAttribute('href') : '/dashboard';

        // Cek apakah ada badge antrean verifikasi (khusus Admin / Super Admin)
        var pendingBadge = sidebar.querySelector('.sidebar-counter-badge, .sipreska-counter-badge');
        var pendingText = pendingBadge ? pendingBadge.textContent.trim() : '';

        // 1. Buat Mobile Sticky Topbar
        var topbar = document.createElement('header');
        topbar.id = 'spMobileTopbar';
        topbar.className = 'sp-mobile-topbar';
        topbar.innerHTML =
            '<a href="' + brandHref + '" class="sp-mobile-brand" aria-label="SIPRESKA">' +
                '<img src="' + logoSrc + '" alt="Logo SIPRESKA">' +
                '<span class="sp-mobile-brand-copy">' +
                    '<strong>SIPRESKA</strong>' +
                    '<small></small>' +
                '</span>' +
            '</a>' +
            '<button type="button" id="spMobileMenuBtn" class="sp-mobile-menu-btn" aria-label="Buka menu navigasi" aria-expanded="false">' +
                '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">' +
                    '<line x1="3" y1="6" x2="21" y2="6"></line>' +
                    '<line x1="3" y1="12" x2="21" y2="12"></line>' +
                    '<line x1="3" y1="18" x2="21" y2="18"></line>' +
                '</svg>' +
            '</button>';

        topbar.querySelector('small').textContent = subtitleText;

        var menuBtn = topbar.querySelector('#spMobileMenuBtn');
        if (pendingText && parseInt(pendingText, 10) > 0) {
            var badge = document.createElement('span');
            badge.className = 'sp-mobile-menu-badge';
            badge.textContent = pendingText;
            menuBtn.appendChild(badge);
        }

        // 2. Buat Backdrop
        var backdrop = document.createElement('div');
        backdrop.id = 'spMobileBackdrop';
        backdrop.className = 'sp-mobile-backdrop';
        backdrop.setAttribute('aria-hidden', 'true');

        // 3. Tambah Tombol Tutup (X) di dalam Drawer Sidebar
        var closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'sp-drawer-close';
        closeBtn.setAttribute('aria-label', 'Tutup menu navigasi');
        closeBtn.innerHTML =
            '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">' +
                '<line x1="18" y1="6" x2="6" y2="18"></line>' +
                '<line x1="6" y1="6" x2="18" y2="18"></line>' +
            '</svg>';
        sidebar.insertBefore(closeBtn, sidebar.firstChild);

        // Sisipkan topbar di paling atas body (tepat di bawah banner impersonate jika ada)
        document.body.insertBefore(topbar, document.body.firstChild);
        document.body.appendChild(backdrop);

        function openDrawer() {
            sidebar.classList.add('is-mobile-open');
            backdrop.classList.add('is-open');
            document.body.classList.add('sp-drawer-open');
            menuBtn.setAttribute('aria-expanded', 'true');
        }

        function closeDrawer() {
            sidebar.classList.remove('is-mobile-open');
            backdrop.classList.remove('is-open');
            document.body.classList.remove('sp-drawer-open');
            menuBtn.setAttribute('aria-expanded', 'false');
        }

        menuBtn.addEventListener('click', function () {
            if (sidebar.classList.contains('is-mobile-open')) {
                closeDrawer();
            } else {
                openDrawer();
            }
        });

        closeBtn.addEventListener('click', closeDrawer);
        backdrop.addEventListener('click', closeDrawer);

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && sidebar.classList.contains('is-mobile-open')) {
                closeDrawer();
            }
        });

        window.addEventListener('resize', function () {
            if (window.innerWidth > 768 && sidebar.classList.contains('is-mobile-open')) {
                closeDrawer();
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initMobileDashboardDrawer);
    } else {
        initMobileDashboardDrawer();
    }
})();
