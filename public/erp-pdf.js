// Draws PDF designs on the order page as pictures, so production sees them on a phone without a PDF app or a download.
// Kept to older syntax on purpose: some phones open the ERP in outdated browsers.
(function () {
    'use strict';

    var roots = document.querySelectorAll('[data-pdf-preview]');
    var assets = document.querySelector('[data-pdf-assets]');
    if (!roots.length || !assets) return;

    var MAX_PAGES = 6;
    var LOW_MEMORY = navigator.deviceMemory && navigator.deviceMemory <= 2;
    var PAGE_SIDE = LOW_MEMORY ? 1400 : 2000;

    function render(page) {
        var size = page.getViewport({scale: 1});
        var viewport = page.getViewport({scale: PAGE_SIDE / Math.max(size.width, size.height)});
        var canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(viewport.width));
        canvas.height = Math.max(1, Math.round(viewport.height));
        return page.render({canvasContext: canvas.getContext('2d'), viewport: viewport, background: '#ffffff'}).promise.then(function () {
            var source = canvas.toDataURL('image/jpeg', 0.92);
            // Phones keep canvas memory until it is emptied.
            canvas.width = canvas.height = 0;
            return source;
        });
    }

    function show(root) {
        var status = root.querySelector('[data-pdf-status]');
        var pages = root.querySelector('[data-pdf-pages]');
        var fallback = root.querySelector('[data-pdf-fallback]');
        var shown = 0;

        function say(text) {
            status.textContent = text;
            status.hidden = text === '';
        }

        function fail(error) {
            if (window.console) console.error(error);
            say('');
            root.querySelector('[data-pdf-message]').textContent = shown
                ? 'Sebagian halaman tidak bisa ditampilkan.'
                : 'Desain belum bisa ditampilkan di sini.';
            fallback.hidden = false;
        }

        function add(source, number, total) {
            var link = document.createElement('a');
            var image = document.createElement('img');
            var suffix = total > 1 ? ', halaman ' + number + ' dari ' + total : '';
            link.href = root.getAttribute('data-src');
            link.target = '_blank';
            link.rel = 'noopener';
            link.setAttribute('aria-label', 'Buka ' + root.getAttribute('data-label') + suffix);
            image.alt = root.getAttribute('data-label') + suffix;
            image.src = source;
            link.appendChild(image);
            pages.appendChild(link);
            shown++;
        }

        if (!window.pdfjsLib) {
            fail(new Error('PDF viewer did not load'));
            return Promise.resolve();
        }

        return window.pdfjsLib.getDocument({
            url: root.getAttribute('data-src'),
            standardFontDataUrl: assets.getAttribute('data-fonts'),
            // Never compile code found inside an uploaded PDF (CVE-2024-4367).
            isEvalSupported: false,
        }).promise.then(function (pdf) {
            var total = Math.min(pdf.numPages, MAX_PAGES);
            var queue = Promise.resolve();
            for (var number = 1; number <= total; number++) {
                queue = queue.then(function (current) {
                    say(total > 1 ? 'Memuat halaman ' + current + ' dari ' + total + '…' : 'Memuat desain…');
                    return pdf.getPage(current).then(render).then(function (source) {
                        add(source, current, pdf.numPages);
                    });
                }.bind(null, number));
            }
            return queue.then(function () {
                say(pdf.numPages > total ? 'Halaman berikutnya ada di file aslinya. Ketuk desain untuk membukanya.' : '');
            });
        }).catch(fail);
    }

    if (window.pdfjsLib) {
        window.pdfjsLib.GlobalWorkerOptions.workerSrc = assets.getAttribute('data-worker');
    }
    // One PDF at a time keeps phone memory low.
    var queue = Promise.resolve();
    Array.prototype.forEach.call(roots, function (root) {
        queue = queue.then(function () { return show(root); });
    });
})();
