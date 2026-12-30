document.querySelectorAll('[data-full-invoice-form]').forEach((form) => {
    const checkbox = form.querySelector('[name="copy_order_items"]');
    const total = form.querySelector('[data-invoice-total]');
    const description = form.querySelector('[data-invoice-description]');
    const hint = form.querySelector('[data-full-invoice-hint]');

    const sync = () => {
        const fullInvoice = checkbox.checked;
        total.disabled = fullInvoice;
        total.required = !fullInvoice;
        description.required = !fullInvoice;
        hint.hidden = !fullInvoice;
        form.querySelectorAll('[data-partial-invoice]').forEach((field) => { field.hidden = fullInvoice; });
    };

    checkbox.addEventListener('change', sync);
    sync();
});

document.querySelectorAll('[data-items]').forEach((editor) => {
    const list = editor.querySelector('[data-lines]');
    const template = editor.querySelector('template');
    let nextIndex = Number(editor.dataset.nextIndex);

    const syncUnits = (line) => {
        const product = line.querySelector('[data-item-product]');
        const unit = line.querySelector('[data-item-unit]');
        if (!product || !unit) {
            return;
        }
        [...unit.options].filter((option) => option.dataset.product).forEach((option) => {
            const incompatible = option.dataset.product !== product.value;
            option.disabled = incompatible;
            option.hidden = incompatible;
        });
        if (unit.selectedOptions[0]?.disabled) {
            unit.selectedIndex = 0;
        }
    };

    const updateLines = () => {
        [...list.children].forEach((line, index, lines) => {
            line.querySelector('legend').textContent = `Item ${index + 1}`;
            line.querySelector('[data-remove]').disabled = lines.length === 1;
            syncUnits(line);
        });
    };

    editor.querySelector('[data-add]').addEventListener('click', () => {
        const line = template.content.cloneNode(true);
        line.querySelectorAll('[name]').forEach((input) => {
            input.name = input.name.replace('__index__', nextIndex);
        });
        nextIndex += 1;
        list.append(line);
        updateLines();
        list.lastElementChild.querySelector('select, input').focus();
    });

    list.addEventListener('change', (event) => {
        if (event.target.matches('[data-item-product]')) {
            const line = event.target.closest('fieldset');
            syncUnits(line);
            // Fill the product's price; the person can still change it for this order.
            const price = line.querySelector('[data-item-price]');
            const listed = event.target.selectedOptions[0]?.dataset.price;
            if (price && listed !== undefined) price.value = listed;
        }
    });

    list.addEventListener('click', (event) => {
        const button = event.target.closest('[data-remove]');
        if (button && list.children.length > 1) {
            button.closest('fieldset').remove();
            updateLines();
            editor.querySelector('[data-add]').focus();
        }
    });
    updateLines();
});

document.querySelectorAll('form[data-live-search]').forEach((form) => {
    const main = form.closest('main');
    const results = main?.querySelector('[data-live-search-results]');
    const count = main?.querySelector('[data-live-search-count]');
    if (!results) {
        return;
    }

    const announcement = document.createElement('p');
    announcement.className = 'sr-only';
    announcement.setAttribute('role', 'status');
    form.after(announcement);

    let pending;
    let timer;

    const search = async () => {
        clearTimeout(timer);
        pending?.abort();

        const request = new AbortController();
        pending = request;

        const url = new URL(form.action);
        const filters = new URLSearchParams();
        for (const [name, value] of new FormData(form)) {
            if (value !== '') {
                filters.append(name, value);
            }
        }
        url.search = filters.toString();
        announcement.className = 'sr-only';
        announcement.textContent = '';
        results.setAttribute('aria-busy', 'true');

        try {
            const response = await fetch(url, { signal: request.signal, headers: { Accept: 'text/html' }, cache: 'no-store' });
            if (!response.ok || response.redirected) {
                throw new Error('Search request failed');
            }

            const html = await response.text();
            if (request.signal.aborted) {
                return;
            }

            const page = new DOMParser().parseFromString(html, 'text/html');
            const nextResults = page.querySelector('main [data-live-search-results]');
            if (!nextResults) {
                throw new Error('Search results missing');
            }

            results.replaceChildren(...nextResults.childNodes);
            results.dataset.liveSearchResults = nextResults.dataset.liveSearchResults;
            const nextCount = page.querySelector('main [data-live-search-count]');
            if (count && nextCount) {
                count.textContent = nextCount.textContent;
            }
            history.replaceState(history.state, '', url);
            announcement.textContent = `Ditemukan ${nextResults.dataset.liveSearchResults} hasil.`;
        } catch {
            if (!request.signal.aborted) {
                announcement.className = 'notice error';
                announcement.textContent = 'Hasil pencarian gagal dimuat. Coba ulangi pencarian.';
            }
        } finally {
            if (pending === request) {
                pending = null;
                results.removeAttribute('aria-busy');
            }
        }
    };

    const scheduleSearch = () => {
        pending?.abort();
        clearTimeout(timer);
        timer = setTimeout(search, 250);
    };

    form.addEventListener('input', (event) => {
        if (event.target.matches('input[type="search"]') && !event.isComposing) {
            scheduleSearch();
        }
    });
    form.addEventListener('compositionend', (event) => {
        if (event.target.matches('input[type="search"]')) {
            scheduleSearch();
        }
    });
    form.addEventListener('change', (event) => {
        if (event.target.matches('select, input[type="date"]')) {
            search();
        }
    });
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        search();
    });
});

document.querySelectorAll('form[data-auto-submit]').forEach((form) => {
    let timer;
    const idleDelay = Number(form.dataset.autoSubmitDelay) || 350;
    const waitForIdle = form.hasAttribute('data-auto-submit-delay');
    const submit = () => {
        clearTimeout(timer);
        const focused = form.contains(document.activeElement) ? document.activeElement : null;
        if (focused?.matches('input[type="search"]')) {
            sessionStorage.setItem('erp-auto-search-focus', JSON.stringify({
                path: location.pathname,
                name: focused.name,
                position: focused.selectionStart,
            }));
        }
        form.requestSubmit();
    };
    const scheduleSubmit = () => {
        clearTimeout(timer);
        timer = setTimeout(submit, idleDelay);
    };

    form.addEventListener('input', (event) => {
        if ((waitForIdle || event.target.matches('input[type="search"]')) && !event.isComposing) {
            scheduleSubmit();
        }
    });
    form.addEventListener('compositionend', (event) => {
        if (waitForIdle || event.target.matches('input[type="search"]')) {
            scheduleSubmit();
        }
    });
    form.addEventListener('change', (event) => {
        if (event.target.matches('select, input[type="date"]')) {
            waitForIdle ? scheduleSubmit() : submit();
        }
    });
    form.addEventListener('submit', () => clearTimeout(timer));

    const savedFocus = sessionStorage.getItem('erp-auto-search-focus');
    if (savedFocus) {
        sessionStorage.removeItem('erp-auto-search-focus');
        const focus = JSON.parse(savedFocus);
        const field = [...form.elements].find((element) => element.name === focus.name);
        if (focus.path === location.pathname && field) {
            field.focus();
            field.setSelectionRange(focus.position, focus.position);
        }
    }
});

(() => {
    const dialog = document.querySelector('[data-confirm-dialog]');
    const destructive = /^(hapus|batalkan|arsipkan|kurangi|buat reversal|posting reversal)\b/i;
    let pending = null;

    const split = (message) => {
        const match = message.match(/^(.+?[?.!])\s+(.+)$/s);
        return match ? [match[1], match[2]] : [message, ''];
    };

    const open = (form, submitter) => {
        const message = form.dataset.confirm.trim();
        const [title, detail] = split(message);
        const actionLabel = (submitter?.textContent || '').trim();
        const danger = destructive.test(message) || submitter?.classList.contains('danger');

        dialog.querySelector('[data-confirm-title]').textContent = title;
        const detailNode = dialog.querySelector('[data-confirm-detail]');
        detailNode.textContent = detail;
        detailNode.hidden = !detail;
        dialog.querySelector('[data-confirm-icon="default"]').hidden = danger;
        dialog.querySelector('[data-confirm-icon="danger"]').hidden = !danger;
        dialog.classList.toggle('is-danger', danger);

        const accept = dialog.querySelector('[data-confirm-accept]');
        const verb = message.match(/^(hapus|batalkan|arsipkan)\b/i)?.[1].toLowerCase();
        const verbLabel = { hapus: 'Hapus', batalkan: 'Ya, batalkan', arsipkan: 'Arsipkan' }[verb];
        accept.textContent = actionLabel && actionLabel.length <= 40 ? actionLabel : (verbLabel || (danger ? 'Ya, lanjutkan' : 'Lanjutkan'));
        accept.classList.toggle('danger-solid', danger);

        pending = { form, submitter };
        dialog.returnValue = '';
        dialog.showModal();
        (danger ? dialog.querySelector('[data-confirm-cancel]') : accept).focus();
    };

    dialog?.addEventListener('close', () => {
        const current = pending;
        pending = null;
        if (!current || dialog.returnValue !== 'confirm') {
            current?.submitter?.focus();
            return;
        }
        current.form.dataset.confirmed = '1';
        if (current.submitter && current.submitter.form === current.form) {
            current.form.requestSubmit(current.submitter);
        } else {
            current.form.requestSubmit();
        }
    });

    dialog?.addEventListener('click', (event) => {
        if (event.target === dialog) {
            dialog.close('cancel');
        }
    });

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!form.matches('form[data-confirm]')) {
            return;
        }
        if (form.dataset.confirmed === '1') {
            delete form.dataset.confirmed;
            return;
        }
        event.preventDefault();
        if (!dialog || typeof dialog.showModal !== 'function') {
            if (window.confirm(form.dataset.confirm)) {
                form.dataset.confirmed = '1';
                form.requestSubmit(event.submitter || undefined);
            }
            return;
        }
        open(form, event.submitter);
    });
})();

document.querySelectorAll('[data-toast]').forEach((toast) => {
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    let timer;

    const dismiss = () => {
        clearTimeout(timer);
        if (reducedMotion) {
            toast.remove();
            return;
        }
        toast.classList.add('is-leaving');
        toast.addEventListener('transitionend', () => toast.remove(), { once: true });
    };
    const schedule = () => {
        clearTimeout(timer);
        timer = setTimeout(dismiss, 6000);
    };
    const hold = () => clearTimeout(timer);

    toast.querySelector('[data-dismiss]')?.addEventListener('click', dismiss);
    toast.addEventListener('mouseenter', hold);
    toast.addEventListener('mouseleave', schedule);
    toast.addEventListener('focusin', hold);
    toast.addEventListener('focusout', schedule);
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && toast.isConnected) {
            dismiss();
        }
    });
    schedule();
});

const activeNavLink = document.querySelector('.sidebar nav a[aria-current="page"]');
const sidebarNav = activeNavLink?.closest('nav');
if (activeNavLink && sidebarNav && sidebarNav.scrollWidth > sidebarNav.clientWidth) {
    sidebarNav.scrollLeft = activeNavLink.offsetLeft - (sidebarNav.clientWidth - activeNavLink.offsetWidth) / 2;
}

const globalSearch = document.querySelector('[data-global-search]');
if (globalSearch) {
    const shortcut = globalSearch.parentElement.querySelector('kbd');
    if (shortcut && /Mac|iPhone|iPad/.test(navigator.platform)) {
        shortcut.textContent = '⌘K';
    }
    document.addEventListener('keydown', (event) => {
        if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            globalSearch.focus();
            globalSearch.select();
        }
    });

    // Kotak cari topbar mengikuti halaman aktif: di halaman daftar ia mengisi form pencarian halaman itu,
    // di halaman lain ia membuka daftar yang sesuai (pembelian, produksi, persediaan, dan seterusnya).
    const pageSearch = document.querySelector('main form[data-live-search] input[name="q"]');
    const pageForm = pageSearch?.closest('form');
    const onSearchTarget = location.pathname.replace(/\/$/, '') === new URL(globalSearch.form.action).pathname.replace(/\/$/, '');
    let navigationTimer;
    const runSearch = () => {
        clearTimeout(navigationTimer);
        if (pageForm && onSearchTarget) {
            pageForm.querySelectorAll('[name]').forEach((field) => {
                if (field !== pageSearch && field.type !== 'hidden') {
                    field.value = '';
                }
            });
            pageSearch.value = globalSearch.value;
            pageSearch.dispatchEvent(new Event('input', { bubbles: true }));
            return;
        }

        sessionStorage.setItem('erp-focus-global-search', '1');
        const url = new URL(globalSearch.form.action);
        if (globalSearch.value.trim() !== '') {
            url.searchParams.set('q', globalSearch.value.trim());
        }
        location.assign(url);
    };

    globalSearch.addEventListener('input', (event) => {
        if (!event.isComposing) {
            clearTimeout(navigationTimer);
            navigationTimer = setTimeout(runSearch, pageForm && onSearchTarget ? 0 : 450);
        }
    });
    globalSearch.addEventListener('compositionend', () => {
        clearTimeout(navigationTimer);
        navigationTimer = setTimeout(runSearch, 350);
    });
    globalSearch.form.addEventListener('submit', (event) => {
        event.preventDefault();
        runSearch();
    });
    if (onSearchTarget) {
        pageSearch?.addEventListener('input', () => {
            globalSearch.value = pageSearch.value;
        });
    }
    if (sessionStorage.getItem('erp-focus-global-search') === '1') {
        sessionStorage.removeItem('erp-focus-global-search');
        globalSearch.focus();
        globalSearch.setSelectionRange(globalSearch.value.length, globalSearch.value.length);
    }
}

document.querySelectorAll('[data-reveal]').forEach((toggle) => {
    const field = document.getElementById(toggle.getAttribute('aria-controls'));
    toggle.addEventListener('click', () => {
        const revealed = field.type === 'password';
        field.type = revealed ? 'text' : 'password';
        toggle.setAttribute('aria-pressed', String(revealed));
        toggle.setAttribute('aria-label', revealed ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi');
        field.focus({ preventScroll: true });
    });
});

document.querySelectorAll('[data-login-form]').forEach((form) => {
    form.addEventListener('submit', () => {
        const submit = form.querySelector('[type="submit"]');
        submit.setAttribute('aria-busy', 'true');
        submit.querySelector('[data-submit-label]').textContent = 'Memproses…';
        window.setTimeout(() => { submit.disabled = true; }, 0);
    });
});

(() => {
    const groups = [...document.querySelectorAll('[data-nav-group]')];
    if (!groups.length) {
        return;
    }
    const storageKey = 'erp-nav-open';
    const compact = window.matchMedia('(max-width: 780px)');
    let remembered = [];
    try {
        remembered = JSON.parse(localStorage.getItem(storageKey) || '["penjualan"]');
    } catch {
        remembered = [];
    }

    const apply = () => {
        groups.forEach((group) => {
            group.open = compact.matches || group.hasAttribute('data-nav-current') || remembered.includes(group.dataset.navGroup);
        });
    };

    groups.forEach((group) => {
        group.querySelector('summary').addEventListener('click', () => {
            if (compact.matches) {
                return;
            }
            requestAnimationFrame(() => {
                remembered = groups.filter((item) => item.open).map((item) => item.dataset.navGroup);
                try {
                    localStorage.setItem(storageKey, JSON.stringify(remembered));
                } catch {
                    /* Storage can be unavailable in private windows; the menu still works. */
                }
            });
        });
    });
    compact.addEventListener('change', apply);
    apply();
})();

document.querySelectorAll('[data-payment-form]').forEach((form) => {
    const sync = () => {
        const direction = form.querySelector('input[name="direction"]:checked')?.value;
        form.querySelectorAll('[data-direction]').forEach((field) => {
            const active = field.dataset.direction === direction;
            field.disabled = !active;
            if (field.hasAttribute('data-direction-party')) {
                field.required = active;
            }
            if (!active) {
                field.value = '';
            }
        });
    };
    form.addEventListener('change', (event) => {
        if (event.target.name === 'direction') {
            sync();
        }
    });
    sync();
});

document.querySelectorAll('[data-expense-form]').forEach((form) => {
    const status = form.querySelector('[data-expense-status]');
    const paidFrom = form.querySelector('[data-expense-paid-from]');
    const account = paidFrom?.querySelector('select');
    if (!status || !paidFrom || !account) {
        return;
    }
    const sync = () => {
        const paid = status.value === 'paid';
        paidFrom.hidden = !paid;
        account.disabled = !paid;
        account.required = paid;
    };
    status.addEventListener('change', sync);
    sync();
});

document.querySelectorAll('main form').forEach((form) => {
    let marked = 0;
    form.querySelectorAll('label').forEach((label) => {
        const control = label.querySelector('input[required]:not([type=hidden]):not([type=checkbox]):not([type=radio]), select[required], textarea[required]');
        if (!control || label.querySelector('.req')) {
            return;
        }
        const textNode = [...label.childNodes].find((node) => node.nodeType === Node.TEXT_NODE && node.textContent.trim());
        if (!textNode) {
            return;
        }
        const text = document.createElement('span');
        text.className = 'label-text';
        text.textContent = textNode.textContent.trim();
        const marker = document.createElement('span');
        marker.className = 'req';
        marker.setAttribute('aria-hidden', 'true');
        marker.textContent = '*';
        text.append(marker);
        textNode.replaceWith(text);
        marked += 1;
    });
    const fields = form.querySelectorAll('input:not([type=hidden]):not([type=checkbox]):not([type=radio]), select, textarea').length;
    if (marked > 0 && fields >= 4 && form.classList.contains('form-grid') && !form.querySelector('.req-legend')) {
        const legend = document.createElement('p');
        legend.className = 'req-legend wide';
        legend.innerHTML = '<span class="req" aria-hidden="true">*</span> wajib diisi';
        form.prepend(legend);
    }
});

(() => {
    const accountId = document.body.dataset.accountId;
    if (!accountId) {
        return;
    }
    document.querySelectorAll('form').forEach((form) => {
        if ((form.getAttribute('method') || 'get').toLowerCase() === 'post' && !form.querySelector('input[name="_erp_account"]')) {
            const field = document.createElement('input');
            field.type = 'hidden';
            field.name = '_erp_account';
            field.value = accountId;
            form.prepend(field);
        }
    });
    const storageKey = 'erp-active-account';
    const read = () => {
        try {
            return JSON.parse(localStorage.getItem(storageKey) || 'null');
        } catch {
            return null;
        }
    };
    try {
        localStorage.setItem(storageKey, JSON.stringify({ id: accountId, name: document.body.dataset.accountName }));
    } catch {
        return;
    }

    let shown = false;
    const warn = (account) => {
        if (shown || !account || account.id === accountId) {
            return;
        }
        shown = true;
        const overlay = document.createElement('div');
        overlay.className = 'account-switch';
        overlay.innerHTML = '<div class="account-switch-card" role="alertdialog" aria-modal="true" aria-labelledby="account-switch-title" aria-describedby="account-switch-text">'
            + '<h2 id="account-switch-title">Akun di browser ini sudah berganti</h2>'
            + '<p id="account-switch-text"></p>'
            + '<p class="muted">Satu browser hanya bisa memakai satu akun dalam satu waktu. Untuk membuka owner dan admin bersamaan, buka akun kedua di jendela Incognito/Private atau di browser lain.</p>'
            + '<button type="button">Muat ulang dengan akun yang aktif</button></div>';
        overlay.querySelector('#account-switch-text').textContent = 'Tab ini dibuka sebagai ' + document.body.dataset.accountName
            + ', tetapi sekarang yang masuk adalah ' + (account.name || 'akun lain') + '. Data di tab ini sudah tidak sesuai dan tidak bisa disimpan.';
        overlay.querySelector('button').addEventListener('click', () => window.location.reload());
        document.body.append(overlay);
        document.querySelector('.shell')?.setAttribute('inert', '');
        overlay.querySelector('button').focus();
    };

    window.addEventListener('storage', (event) => {
        if (event.key === storageKey) {
            warn(read());
        }
    });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            warn(read());
        }
    });
})();

(() => {
    document.querySelectorAll('[data-trend-chart]').forEach((plot) => {
        let points;
        try {
            points = JSON.parse(plot.dataset.points || '[]');
        } catch {
            return;
        }
        if (!points.length) {
            return;
        }
        const guide = plot.querySelector('[data-trend-guide]');
        const dot = plot.querySelector('[data-trend-dot]');
        const tooltip = plot.querySelector('[data-trend-tooltip]');
        const parts = {
            value: tooltip.querySelector('[data-trend-value]'),
            date: tooltip.querySelector('[data-trend-date]'),
            orders: tooltip.querySelector('[data-trend-orders]'),
        };
        const resting = {
            dot: { hidden: dot.hidden, style: dot.getAttribute('style') },
            tooltip: { hidden: tooltip.hidden, style: tooltip.getAttribute('style'), flip: tooltip.classList.contains('flip'), below: tooltip.classList.contains('below') },
            text: { value: parts.value.textContent, date: parts.date.textContent, orders: parts.orders.textContent },
        };
        let current = -1;

        const show = (index) => {
            current = Math.max(0, Math.min(points.length - 1, index));
            const point = points[current];
            guide.hidden = false;
            guide.style.left = point.x + '%';
            dot.hidden = false;
            dot.style.left = point.x + '%';
            dot.style.top = point.y + '%';
            tooltip.hidden = false;
            tooltip.style.left = point.x + '%';
            tooltip.style.top = point.y + '%';
            tooltip.classList.toggle('flip', point.x > 50);
            tooltip.classList.toggle('below', point.y < 45);
            parts.value.textContent = point.value;
            parts.date.textContent = point.date;
            parts.orders.textContent = point.orders;
        };

        const rest = () => {
            current = -1;
            guide.hidden = true;
            dot.hidden = resting.dot.hidden;
            dot.setAttribute('style', resting.dot.style || '');
            tooltip.hidden = resting.tooltip.hidden;
            tooltip.setAttribute('style', resting.tooltip.style || '');
            tooltip.classList.toggle('flip', resting.tooltip.flip);
            tooltip.classList.toggle('below', resting.tooltip.below);
            parts.value.textContent = resting.text.value;
            parts.date.textContent = resting.text.date;
            parts.orders.textContent = resting.text.orders;
        };

        const nearest = (clientX) => {
            const box = plot.getBoundingClientRect();
            const percent = ((clientX - box.left) / box.width) * 100;
            let best = 0;
            points.forEach((point, index) => {
                if (Math.abs(point.x - percent) < Math.abs(points[best].x - percent)) {
                    best = index;
                }
            });
            return best;
        };

        plot.addEventListener('pointermove', (event) => show(nearest(event.clientX)));
        plot.addEventListener('pointerdown', (event) => show(nearest(event.clientX)));
        plot.addEventListener('pointerleave', () => {
            if (document.activeElement !== plot) {
                rest();
            }
        });
        plot.addEventListener('focus', () => show(current < 0 ? points.length - 1 : current));
        plot.addEventListener('blur', rest);
        plot.addEventListener('keydown', (event) => {
            const moves = { ArrowLeft: current - 1, ArrowRight: current + 1, Home: 0, End: points.length - 1 };
            if (event.key in moves) {
                event.preventDefault();
                show(moves[event.key]);
            } else if (event.key === 'Escape') {
                plot.blur();
            }
        });
    });
})();

// Isian form baru (order, penawaran, pelanggan, dll.) disimpan di perangkat ini selama diketik,
// sehingga form bisa ditinggal lalu dilanjutkan tanpa mengisi ulang. Draft dihapus saat form dikirim.
document.querySelectorAll('form[data-draft-key]').forEach((form) => {
    const storageKey = `erp-form-draft:${document.body.dataset.accountId || 'tamu'}:${form.dataset.draftKey}`;
    const maxAge = 14 * 24 * 60 * 60 * 1000;
    const skipped = new Set(['_token', '_method', 'version', 'request_key']);
    const fields = () => [...form.elements].filter((field) => field.name && !skipped.has(field.name)
        && !['hidden', 'file', 'password', 'submit', 'button', 'reset'].includes(field.type) && !field.closest('template'));
    const itemPattern = /^items\[([^\]]+)\](.*)$/;

    const read = () => {
        try {
            const draft = JSON.parse(localStorage.getItem(storageKey) || 'null');
            return draft && Date.now() - draft.savedAt < maxAge ? draft : null;
        } catch {
            return null;
        }
    };

    let timer;
    const save = () => {
        clearTimeout(timer);
        timer = setTimeout(() => {
            const values = {};
            fields().forEach((field) => {
                if (field.type === 'checkbox') {
                    values[field.name] = field.checked;
                } else if (field.type === 'radio') {
                    if (field.checked) {
                        values[field.name] = field.value;
                    }
                } else {
                    values[field.name] = field.value;
                }
            });
            try {
                localStorage.setItem(storageKey, JSON.stringify({ savedAt: Date.now(), values }));
            } catch {
                // Penyimpanan perangkat penuh atau dinonaktifkan; form tetap bisa dipakai.
            }
        }, 300);
    };

    const apply = (values) => {
        const editor = form.querySelector('[data-items]');
        const savedRows = [...new Set(Object.keys(values).map((name) => name.match(itemPattern)?.[1]).filter(Boolean))];
        const rowPosition = new Map(savedRows.map((index, position) => [index, position]));
        if (editor && savedRows.length) {
            const add = editor.querySelector('[data-add]');
            const { scrollX, scrollY } = window;
            while (editor.querySelector('[data-lines]').children.length < savedRows.length) {
                add.click();
            }
            document.activeElement?.blur();
            window.scrollTo(scrollX, scrollY);
        }
        const rows = editor ? [...editor.querySelector('[data-lines]').children] : [];
        const target = (name) => {
            const item = name.match(itemPattern);
            if (!item) {
                return fields().filter((field) => field.name === name);
            }
            const row = rows[rowPosition.get(item[1])];
            return row ? fields().filter((field) => row.contains(field) && field.name.match(itemPattern)?.[2] === item[2]) : [];
        };
        const units = [];
        Object.entries(values).forEach(([name, value]) => {
            target(name).forEach((field) => {
                if (field.type === 'checkbox') {
                    field.checked = value === true;
                } else if (field.type === 'radio') {
                    field.checked = field.value === value;
                } else if (field.matches('[data-item-unit]')) {
                    units.push([field, value]);
                } else {
                    field.value = value;
                }
            });
        });
        form.querySelectorAll('[data-item-product]').forEach((product) => product.dispatchEvent(new Event('change', { bubbles: true })));
        units.forEach(([field, value]) => {
            field.value = value;
        });
    };

    const draft = read();
    if (draft && form.dataset.draftRestore !== 'false') {
        apply(draft.values);
        const notice = document.createElement('p');
        notice.className = 'notice';
        const savedAt = new Date(draft.savedAt).toLocaleString('id-ID', { dateStyle: 'short', timeStyle: 'short' });
        notice.textContent = `Isian yang belum disimpan dipulihkan (${savedAt}). `;
        const reset = document.createElement('button');
        reset.type = 'button';
        reset.className = 'small secondary';
        reset.textContent = 'Mulai dari kosong';
        reset.addEventListener('click', () => {
            localStorage.removeItem(storageKey);
            location.assign(location.pathname);
        });
        notice.append(reset);
        form.before(notice);
    }
    if (form.dataset.draftPrefill) {
        apply(JSON.parse(form.dataset.draftPrefill));
        save();
    }

    form.addEventListener('input', save);
    form.addEventListener('change', save);
    form.addEventListener('click', (event) => {
        if (event.target.closest('[data-remove], [data-add]')) {
            save();
        }
    });
    form.addEventListener('submit', () => {
        clearTimeout(timer);
        localStorage.removeItem(storageKey);
    });
});

// Daftar order: centang order untuk memunculkan tombol Repeat order dan Hapus.
// Didelegasikan ke document karena hasil daftar diganti oleh pencarian langsung.
document.addEventListener('change', (event) => {
    if (!event.target.matches('[data-bulk-select]')) {
        return;
    }
    const form = document.getElementById(event.target.getAttribute('form'));
    const checked = document.querySelectorAll(`[data-bulk-select][form="${form.id}"]:checked`).length;
    form.querySelector('[data-bulk-bar]').hidden = checked === 0;
    form.querySelector('[data-bulk-count]').textContent = checked;
});
document.addEventListener('click', (event) => {
    const button = event.target.closest('form[data-bulk-form] button[name="action"]');
    if (!button) {
        return;
    }
    if (button.dataset.bulkConfirm) {
        button.form.dataset.confirm = button.dataset.bulkConfirm;
    } else {
        delete button.form.dataset.confirm;
    }
});

// Detail order: data dan item diedit langsung; tombol simpan muncul setelah ada perubahan.
document.querySelectorAll('form[data-inline-edit]').forEach((form) => {
    const bar = form.querySelector('[data-inline-save]');
    const show = () => { bar.hidden = false; };
    form.addEventListener('input', show);
    form.addEventListener('change', (event) => {
        show();
        if (event.target.matches('[data-remove-item]')) {
            event.target.closest('tr').classList.toggle('is-removed', event.target.checked);
        }
    });
    form.addEventListener('reset', () => {
        setTimeout(() => {
            bar.hidden = true;
            form.querySelectorAll('tr.is-removed').forEach((row) => row.classList.remove('is-removed'));
        });
    });
});

// Tombol yang membuka/menutup panel, mis. "Tambah item".
document.addEventListener('click', (event) => {
    const toggle = event.target.closest('[data-toggle-panel]');
    if (!toggle) {
        return;
    }
    const panel = document.getElementById(toggle.dataset.togglePanel);
    panel.hidden = !panel.hidden;
    document.querySelectorAll(`[data-toggle-panel="${panel.id}"][aria-expanded]`).forEach((button) => button.setAttribute('aria-expanded', String(!panel.hidden)));
    if (!panel.hidden) {
        panel.querySelector('select, input:not([type=hidden])')?.focus();
    }
});

// Work order: target terisi otomatis dari sisa target item yang dipilih.
document.querySelectorAll('form[data-work-order-form]').forEach((form) => {
    const item = form.querySelector('[data-work-item]');
    const target = form.querySelector('[data-work-target]');
    let touched = target.value !== '';
    target.addEventListener('input', () => { touched = true; });
    const fill = () => {
        if (!touched) {
            target.value = item.selectedOptions[0]?.dataset.remaining || '';
        }
    };
    item.addEventListener('change', () => { touched = false; fill(); });
    fill();
});

// Detail order: klik produk untuk mengubah satu baris item (produk, jumlah, satuan, harga).
document.addEventListener('click', (event) => {
    const toggle = event.target.closest('[data-line-toggle]');
    if (!toggle) {
        return;
    }
    const id = toggle.dataset.lineToggle;
    const view = document.querySelector(`[data-line-view="${id}"]`);
    const edit = document.querySelector(`[data-line-edit="${id}"]`);
    const opening = edit.hidden;
    document.querySelectorAll('[data-line-edit]').forEach((row) => { row.hidden = true; });
    document.querySelectorAll('[data-line-view]').forEach((row) => { row.hidden = false; });
    if (opening) {
        view.hidden = true;
        edit.hidden = false;
        edit.querySelector('[data-line-product]:not(:disabled), input[name="units"]')?.focus();
    } else {
        edit.querySelector('form').reset();
        view.querySelector('[data-line-toggle]')?.focus();
    }
});
document.querySelectorAll('form[data-line-form]').forEach((form) => {
    const product = form.querySelector('[data-line-product]');
    const unit = form.querySelector('[data-line-unit]');
    const price = form.querySelector('[data-line-price]');
    const filterUnits = () => {
        unit.querySelectorAll('option[data-product]').forEach((option) => {
            option.hidden = option.dataset.product !== product.value;
            if (option.hidden && option.selected) {
                unit.value = 'pcs';
            }
        });
    };
    product.addEventListener('change', () => {
        unit.value = 'pcs';
        price.value = product.selectedOptions[0]?.dataset.price || 0;
        filterUnits();
    });
    filterUnits();
});

// Detail order: nominal pembayaran mengikuti sisa invoice yang dipilih.
document.querySelectorAll('[data-payment-invoice]').forEach((invoice) => {
    const amount = invoice.form.querySelector('[data-payment-amount]');
    invoice.addEventListener('change', () => { amount.value = invoice.selectedOptions[0]?.dataset.outstanding || ''; });
});

// Popup dokumen order (Produksi, Surat jalan, Invoice, Pembayaran) dibuka dari tombol pintar / tombol aksi utama.
(() => {
    const openDialog = (id, panelId = null) => {
        const dialog = document.getElementById(id);
        if (!(dialog instanceof HTMLDialogElement)) {
            return false;
        }
        if (!dialog.open) {
            dialog.showModal();
        }
        if (panelId) {
            const panel = document.getElementById(panelId);
            if (panel && panel.hidden) {
                panel.hidden = false;
                document.querySelectorAll(`[data-toggle-panel="${panelId}"][aria-expanded]`).forEach((button) => button.setAttribute('aria-expanded', 'true'));
            }
            panel?.querySelector('select, input:not([type=hidden])')?.focus();
        }
        return true;
    };
    document.addEventListener('click', (event) => {
        const opener = event.target.closest('[data-open-dialog]');
        if (opener) {
            openDialog(opener.dataset.openDialog, opener.dataset.openPanel || null);
            return;
        }
        if (event.target.closest('[data-close-dialog]')) {
            event.target.closest('dialog')?.close();
            return;
        }
        if (event.target instanceof HTMLDialogElement && event.target.classList.contains('doc-dialog')) {
            const box = event.target.getBoundingClientRect();
            if (event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom) {
                event.target.close();
            }
        }
        const anchor = event.target.closest('a[href^="#order-"]');
        if (anchor && openDialog(anchor.getAttribute('href').slice(1))) {
            event.preventDefault();
        }
    });
    const auto = document.querySelector('dialog.doc-dialog[data-autoopen]');
    if (auto) {
        openDialog(auto.id);
    } else if (location.hash.startsWith('#order-')) {
        openDialog(location.hash.slice(1));
    }
})();

// Form produk: nama yang disimpan = nama + jenis cup + ukuran.
document.querySelectorAll('form[data-product-form]').forEach((form) => {
    const preview = form.querySelector('[data-name-preview]');
    const parts = [...form.querySelectorAll('[data-name-part]')];
    const update = () => {
        const name = parts.map((input) => input.value.trim()).filter(Boolean).join(' ').replace(/\s+/g, ' ');
        preview.textContent = name || '—';
    };
    parts.forEach((input) => input.addEventListener('input', update));
});

// Row action menus sit inside scrolling tables, so their panel is placed next to the button on screen and closes on
// an outside click, Escape, scrolling, or when another menu opens.
(() => {
    const place = (menu) => {
        const panel = menu.querySelector('.row-menu-panel');
        const button = menu.querySelector('summary');
        if (!panel || !button) return;
        const rect = button.getBoundingClientRect();
        panel.style.visibility = 'hidden';
        panel.style.top = '0px';
        panel.style.left = '0px';
        const width = panel.offsetWidth;
        const height = panel.offsetHeight;
        const below = rect.bottom + 6 + height <= window.innerHeight;
        panel.style.top = `${below ? rect.bottom + 6 : Math.max(8, rect.top - height - 6)}px`;
        panel.style.left = `${Math.max(8, Math.min(rect.right - width, window.innerWidth - width - 8))}px`;
        panel.style.visibility = '';
    };
    const closeAll = (except) => document.querySelectorAll('details.row-menu[open]').forEach((menu) => {
        if (menu !== except) menu.open = false;
    });
    document.addEventListener('toggle', (event) => {
        const menu = event.target;
        if (!(menu instanceof HTMLDetailsElement) || !menu.classList.contains('row-menu') || !menu.open) return;
        closeAll(menu);
        place(menu);
    }, true);
    document.addEventListener('click', (event) => {
        if (!event.target.closest('details.row-menu')) closeAll(null);
    });
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') return;
        const open = document.querySelector('details.row-menu[open]');
        if (open) {
            open.open = false;
            open.querySelector('summary')?.focus();
        }
    });
    window.addEventListener('scroll', () => closeAll(null), true);
    window.addEventListener('resize', () => closeAll(null));
})();

// Product page stock figures: the total and the usable stock are typed in on their own; only warn when usable > total.
document.addEventListener('input', (event) => {
    const field = event.target;
    if (!(field instanceof HTMLInputElement) || !field.dataset.stock) return;
    const total = field.form?.querySelector('[data-stock="total"]');
    const available = field.form?.querySelector('[data-stock="available"]');
    if (!total || !available) return;
    const value = (input) => Math.max(0, parseInt(input.value || '0', 10) || 0);
    const tooMuch = value(available) > value(total);
    available.setCustomValidity(tooMuch ? 'Stok bisa dipakai tidak boleh lebih dari stok keseluruhan.' : '');
    if (tooMuch) available.setAttribute('aria-invalid', 'true'); else available.removeAttribute('aria-invalid');
    const help = field.form.querySelector('[data-stock-help]');
    if (help) help.classList.toggle('field-error', tooMuch);
});


// Foldable list filters: on phones only the search box shows; the other filters sit behind one "Filter" button
// that says how many are in use.
(() => {
    const phone = window.matchMedia('(max-width: 780px)');
    document.querySelectorAll('form.filters').forEach((form) => {
        const labels = [...form.querySelectorAll(':scope > label')];
        if (labels.length < 2 || !labels[0].querySelector('input[name="q"]')) return;
        const rest = labels.slice(1);
        const used = rest.filter((label) => [...label.querySelectorAll('input, select')].some((field) => field.value !== '')).length;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'secondary filter-toggle';
        button.textContent = used ? `Filter (${used})` : 'Filter';
        button.setAttribute('aria-expanded', 'false');
        button.addEventListener('click', () => {
            const open = form.classList.toggle('is-open');
            button.setAttribute('aria-expanded', String(open));
        });
        labels[0].after(button);
        const sync = () => {
            form.classList.toggle('is-foldable', phone.matches);
            button.hidden = !phone.matches;
        };
        sync();
        phone.addEventListener('change', sync);
    });
})();

// Folded optional fields open by themselves when something inside is already filled (e.g. a restored draft).
document.querySelectorAll('details[data-more-fields]').forEach((details) => {
    const filled = [...details.querySelectorAll('input, select, textarea')]
        .some((field) => (field.type === 'checkbox' ? field.checked : field.value.trim() !== ''));
    if (filled) details.open = true;
});

// Mobile "Menu" tab: opens the full menu as a sheet above the bottom navigation.
(() => {
    const toggle = document.querySelector('[data-menu-toggle]');
    if (!toggle) return;
    const body = document.body;
    const backdrop = document.querySelector('[data-menu-close]');
    const label = toggle.querySelector('[data-menu-label]');
    const still = window.matchMedia('(prefers-reduced-motion: reduce)');
    let closing = 0;
    const set = (open) => {
        if (open === body.classList.contains('menu-open') && !body.classList.contains('menu-closing')) return;
        window.clearTimeout(closing);
        toggle.setAttribute('aria-expanded', String(open));
        if (label) label.textContent = open ? 'Tutup' : 'Menu';
        if (open) {
            body.classList.remove('menu-closing');
            backdrop?.removeAttribute('hidden');
            body.classList.add('menu-open');
            return;
        }
        if (still.matches) {
            body.classList.remove('menu-open');
            backdrop?.setAttribute('hidden', '');
            return;
        }
        body.classList.add('menu-closing');
        closing = window.setTimeout(() => {
            body.classList.remove('menu-open', 'menu-closing');
            backdrop?.setAttribute('hidden', '');
        }, 200);
    };
    toggle.addEventListener('click', () => set(!body.classList.contains('menu-open') || body.classList.contains('menu-closing')));
    document.querySelector('[data-menu-close]')?.addEventListener('click', () => set(false));
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape') set(false); });
})();

// Order notifications (Web Push): the bell in the account area turns them on or off for this device.
(() => {
    const body = document.body;
    const button = document.querySelector('[data-push-toggle]');
    if (!button || !body.dataset.pushKey) return;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const iosBrowser = /iPhone|iPad|iPod/.test(navigator.userAgent) && !window.navigator.standalone;
    const supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
    if (!supported && !iosBrowser) return;
    button.hidden = false;
    const keyBytes = (() => {
        const base64 = body.dataset.pushKey.replace(/-/g, '+').replace(/_/g, '/');
        const raw = atob(base64 + '='.repeat((4 - (base64.length % 4)) % 4));
        return Uint8Array.from(raw, (char) => char.charCodeAt(0));
    })();
    const send = (url, method, data) => fetch(url, {
        method, credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
        body: JSON.stringify(data),
    });
    const show = (on) => {
        button.classList.toggle('is-on', on);
        button.setAttribute('aria-pressed', String(on));
        const label = on ? 'Notifikasi order aktif di perangkat ini' : 'Aktifkan notifikasi order';
        button.setAttribute('aria-label', label);
        button.dataset.tooltip = on ? 'Notifikasi aktif' : 'Aktifkan notifikasi';
    };
    let registration = null;
    const ready = supported
        ? navigator.serviceWorker.register(body.dataset.pushWorker).then(async (reg) => {
            registration = reg;
            const current = await reg.pushManager.getSubscription();
            if (current && Notification.permission === 'granted') {
                show(true);
                send(body.dataset.pushSubscribe, 'POST', { endpoint: current.endpoint, device: navigator.userAgent });
            } else {
                show(false);
            }
        }).catch(() => { button.hidden = true; })
        : Promise.resolve();
    button.addEventListener('click', async () => {
        if (!supported) {
            window.alert('Di iPhone/iPad: buka menu Bagikan lalu pilih "Tambah ke Layar Utama", kemudian buka CONTOH dari ikon itu dan tekan tombol lonceng lagi.');
            return;
        }
        await ready;
        if (!registration) return;
        const current = await registration.pushManager.getSubscription();
        if (current) {
            if (!window.confirm('Matikan notifikasi order di perangkat ini?')) return;
            await send(body.dataset.pushSubscribe, 'DELETE', { endpoint: current.endpoint });
            await current.unsubscribe();
            show(false);
            return;
        }
        const permission = await Notification.requestPermission();
        if (permission !== 'granted') {
            window.alert('Izin notifikasi ditolak. Aktifkan lewat pengaturan situs di browser bila ingin menerima notifikasi.');
            return;
        }
        try {
            const subscription = await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes });
            const response = await send(body.dataset.pushSubscribe, 'POST', { endpoint: subscription.endpoint, device: navigator.userAgent });
            if (!response.ok) throw new Error('save');
            show(true);
            send(body.dataset.pushTest, 'POST', {});
        } catch (error) {
            window.alert('Notifikasi belum bisa diaktifkan di perangkat ini. Coba lagi nanti.');
        }
    });
})();

// Product picker: type part of a product name and matching products appear right away.
// The original <select> stays in the form (other scripts listen to its change events); this only drives it.
(() => {
    const normalize = (text) => text.toLocaleLowerCase('id').normalize('NFKD').replace(/[\u0300-\u036f]/g, '');
    let uid = 0;

    const enhance = (select) => {
        if (select.dataset.picker || select.closest('template')) {
            return;
        }
        select.dataset.picker = 'on';
        const id = `product-pick-${++uid}`;
        const wrap = document.createElement('div');
        wrap.className = 'product-pick';
        const input = document.createElement('input');
        input.type = 'text';
        input.autocomplete = 'off';
        input.spellcheck = false;
        input.placeholder = 'Ketik nama produk…';
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('aria-controls', id);
        const list = document.createElement('ul');
        list.id = id;
        list.className = 'product-pick-list';
        list.setAttribute('role', 'listbox');
        list.hidden = true;
        select.classList.add('product-pick-native');
        select.tabIndex = -1;
        select.setAttribute('aria-hidden', 'true');
        select.after(wrap);
        wrap.append(input, list);

        const options = () => [...select.options].filter((option) => option.value !== '');
        const selectedText = () => (select.value ? select.selectedOptions[0]?.textContent.trim() ?? '' : '');
        let active = -1;
        let shown = [];

        const close = () => {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            active = -1;
        };
        const highlight = (index) => {
            const items = [...list.children];
            items.forEach((item, i) => item.setAttribute('aria-selected', i === index ? 'true' : 'false'));
            active = index;
            if (items[index]) {
                input.setAttribute('aria-activedescendant', items[index].id);
                items[index].scrollIntoView({ block: 'nearest' });
            }
        };
        const render = () => {
            const words = normalize(input.value.trim()).split(/\s+/).filter(Boolean);
            shown = options().filter((option) => {
                const name = normalize(option.textContent);
                return words.every((word) => name.includes(word));
            }).slice(0, 60);
            list.replaceChildren(...(shown.length ? shown.map((option, index) => {
                const item = document.createElement('li');
                item.id = `${id}-${index}`;
                item.setAttribute('role', 'option');
                item.textContent = option.textContent.trim();
                item.addEventListener('mousedown', (event) => event.preventDefault());
                item.addEventListener('click', () => choose(option));
                return item;
            }) : [Object.assign(document.createElement('li'), { className: 'product-pick-empty', textContent: 'Produk tidak ditemukan' })]));
            list.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            highlight(shown.length ? 0 : -1);
        };
        const choose = (option) => {
            select.value = option.value;
            input.value = option.textContent.trim();
            input.setCustomValidity('');
            close();
            select.dispatchEvent(new Event('change', { bubbles: true }));
        };

        input.value = selectedText();
        input.addEventListener('focus', () => input.select());
        input.addEventListener('input', () => {
            if (select.value && input.value.trim() !== selectedText()) {
                select.value = '';
                select.dispatchEvent(new Event('change', { bubbles: true }));
            }
            render();
        });
        input.addEventListener('click', () => { if (list.hidden) render(); });
        input.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                if (list.hidden) {
                    render();
                    return;
                }
                const step = event.key === 'ArrowDown' ? 1 : -1;
                highlight(Math.max(0, Math.min(shown.length - 1, active + step)));
            } else if (event.key === 'Enter' && !list.hidden && shown[active]) {
                event.preventDefault();
                choose(shown[active]);
            } else if (event.key === 'Escape' && !list.hidden) {
                event.preventDefault();
                close();
            }
        });
        input.addEventListener('blur', () => {
            close();
            const exact = options().find((option) => normalize(option.textContent.trim()) === normalize(input.value.trim()));
            if (!select.value && exact) {
                choose(exact);
            } else {
                input.value = selectedText();
            }
        });
        select.addEventListener('change', () => {
            if (document.activeElement !== input) {
                input.value = selectedText();
            }
        });
        select.addEventListener('invalid', (event) => {
            event.preventDefault();
            input.setCustomValidity('Pilih produk dari daftar.');
            input.reportValidity();
        });
    };

    const pickers = 'select[data-item-product], select[data-line-product]:not(:disabled)';
    const scan = (root) => root.querySelectorAll?.(pickers).forEach(enhance);
    scan(document);
    new MutationObserver((records) => records.forEach((record) => record.addedNodes.forEach((node) => {
        if (node.nodeType === 1) {
            if (node.matches(pickers)) {
                enhance(node);
            }
            scan(node);
        }
    }))).observe(document.body, { childList: true, subtree: true });
})();

// Pembukuan: on a narrow screen the tab bar scrolls, so bring the open book's tab into view.
document.querySelector('.books-tabs [aria-current="page"]')?.scrollIntoView({ block: 'nearest', inline: 'center' });

// Live reports: while the page is open and visible, reload the figures every 30 seconds and when the tab comes
// back into view, so the numbers always match the latest transactions without a manual refresh.
(() => {
    const region = document.querySelector('[data-live-refresh]');
    if (!region) return;
    let busy = false;
    const refresh = async () => {
        // Skip while a live search is loading, so a search result is never overwritten by older figures.
        if (busy || document.visibilityState !== 'visible' || region.hasAttribute('aria-busy')) return;
        busy = true;
        const url = window.location.href;
        try {
            const response = await fetch(url, { headers: { Accept: 'text/html' }, credentials: 'same-origin', cache: 'no-store' });
            if (!response.ok || response.redirected) return;
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const fresh = page.querySelector('[data-live-refresh]');
            if (!fresh || url !== window.location.href || region.hasAttribute('aria-busy')) return;
            region.replaceChildren(...fresh.childNodes);
            if (fresh.dataset.liveSearchResults !== undefined) region.dataset.liveSearchResults = fresh.dataset.liveSearchResults;
            const stamp = document.querySelector('[data-live-time]');
            const freshStamp = page.querySelector('[data-live-time]');
            if (stamp && freshStamp && !region.contains(stamp)) stamp.textContent = freshStamp.textContent;
        } catch {
            // Offline or server busy: keep the figures on screen and try again on the next tick.
        } finally {
            busy = false;
        }
    };
    window.setInterval(refresh, 30000);
    document.addEventListener('visibilitychange', refresh);
})();

// "Cara pakai" closes when the person clicks elsewhere or presses Escape.
document.addEventListener('click', (event) => {
    document.querySelectorAll('details.page-guide[open]').forEach((guide) => {
        if (!guide.contains(event.target)) guide.open = false;
    });
});
document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    const guide = document.querySelector('details.page-guide[open]');
    if (guide) {
        guide.open = false;
        guide.querySelector('summary')?.focus();
    }
});
